<?php

declare(strict_types=1);

namespace GraphQL\Validator;

use GraphQL\Error\Error;
use GraphQL\Error\InvariantViolation;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\FragmentDefinitionNode;
use GraphQL\Language\AST\FragmentSpreadNode;
use GraphQL\Language\AST\HasSelectionSet;
use GraphQL\Language\AST\InlineFragmentNode;
use GraphQL\Language\AST\NodeKind;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\AST\SelectionSetNode;
use GraphQL\Language\AST\VariableNode;
use GraphQL\Language\Parser;
use GraphQL\Language\Visitor;
use GraphQL\Type\Definition\CompositeType;
use GraphQL\Type\Definition\EnumType;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\InputType;
use GraphQL\Type\Definition\ListOfType;
use GraphQL\Type\Definition\NonNull;
use GraphQL\Type\Definition\OutputType;
use GraphQL\Type\Definition\ScalarType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use GraphQL\Utils\TypeInfo;
use SplObjectStorage;
use function array_keys;
use function array_merge;
use function array_pop;
use function assert;
use function count;
use function implode;

/**
 * An instance of this class is passed as the "this" context to all validators,
 * allowing access to commonly useful contextual information from within a
 * validation rule.
 */
class ValidationContext extends ASTValidationContext
{
    /** @var TypeInfo */
    private $typeInfo;

    /** @var FragmentDefinitionNode[]|null */
    private $fragments;

    /** @var SplObjectStorage */
    private $fragmentSpreads;

    /** @var FragmentDefinitionNode[][] Keyed by the names an operation spreads directly, in order */
    private $recursivelyReferencedFragments = [];

    /** @var mixed[][][] Keyed like $recursivelyReferencedFragments */
    private $recursiveFragmentVariableUsages = [];

    /** @var SplObjectStorage */
    private $variableUsages;

    /** @var SplObjectStorage */
    private $recursiveVariableUsages;

    /** @var int */
    private $maxErrors;

    /** @var int */
    private $remainingFragmentWork;

    /** @var int */
    private $remainingFieldComparisonWork;

    /** @var int */
    private $remainingFieldConflicts;

    /** @var int */
    private $fieldComparisonDepth = 0;

    /** @var bool */
    private $aborted = false;

    /**
     * @param mixed[] $options Validation options:
     *   maxErrors       (int) validation stops with an extra error once this many errors are reported,
     *                   default DocumentValidator::DEFAULT_MAX_ERRORS (100)
     *   maxFragmentWork (int) validation stops once its rules spend more than this many units following
     *                   fragments, default DocumentValidator::DEFAULT_MAX_FRAGMENT_WORK (50000)
     *   maxFieldComparisonWork (int) validation stops once comparing fields and fragments spends more than
     *                   this many units, default DocumentValidator::DEFAULT_MAX_FIELD_COMPARISON_WORK (1000000)
     *   maxFieldConflicts (int) validation stops with an extra error once this many conflicting fields are
     *                   found, default DocumentValidator::DEFAULT_MAX_FIELD_CONFLICTS (100)
     */
    public function __construct(Schema $schema, DocumentNode $ast, TypeInfo $typeInfo, array $options = [])
    {
        parent::__construct($ast, $schema);
        $this->typeInfo                = $typeInfo;
        $this->fragmentSpreads         = new SplObjectStorage();
        $this->variableUsages          = new SplObjectStorage();
        $this->recursiveVariableUsages = new SplObjectStorage();
        $this->maxErrors               = (int) ($options['maxErrors'] ?? DocumentValidator::DEFAULT_MAX_ERRORS);
        $this->remainingFragmentWork   = (int) ($options['maxFragmentWork'] ?? DocumentValidator::DEFAULT_MAX_FRAGMENT_WORK);

        $this->remainingFieldComparisonWork = (int) ($options['maxFieldComparisonWork'] ?? DocumentValidator::DEFAULT_MAX_FIELD_COMPARISON_WORK);
        $this->remainingFieldConflicts      = (int) ($options['maxFieldConflicts'] ?? DocumentValidator::DEFAULT_MAX_FIELD_CONFLICTS);
    }

    /**
     * Records a validation error. Once maxErrors errors are recorded, records one more error saying so
     * and aborts validation: every Error keeps a backtrace, so an unbounded number of them lets a small
     * document use memory that grows faster than its size.
     *
     * @throws ValidationAborted
     */
    public function reportError(Error $error)
    {
        if ($this->aborted) {
            // A rule swallowed the abort; stop again instead of collecting more errors.
            throw new ValidationAborted();
        }

        if (count($this->errors) >= $this->maxErrors) {
            $this->abort(new Error('Too many validation errors, error limit reached. Validation aborted.'));
        }

        $this->errors[] = $error;
    }

    /**
     * Aborts validation once the fragment work of all rules exceeds the maxFragmentWork option.
     *
     * @throws ValidationAborted
     */
    public function spendFragmentWork(int $cost) : void
    {
        if (! $this->aborted && $cost <= $this->remainingFragmentWork) {
            $this->remainingFragmentWork -= $cost;

            return;
        }

        $this->abort(new Error('Fragment work limit reached. Validation aborted.'));
    }

    /**
     * Aborts validation once OverlappingFieldsCanBeMerged nests comparisons deeper than the parser
     * recursion limit, before the PHP call stack overflows.
     *
     * @throws ValidationAborted
     */
    public function enterFieldComparison() : void
    {
        if (! $this->aborted && $this->fieldComparisonDepth < Parser::DEFAULT_RECURSION_LIMIT) {
            ++$this->fieldComparisonDepth;

            return;
        }

        $this->abort(new Error('Field comparison depth limit reached. Validation aborted.'));
    }

    /**
     * Aborts validation once comparing fields for OverlappingFieldsCanBeMerged exceeds the
     * maxFieldComparisonWork option.
     *
     * @throws ValidationAborted
     */
    public function spendFieldComparisonWork(int $cost)
    {
        if (! $this->aborted && $cost <= $this->remainingFieldComparisonWork) {
            $this->remainingFieldComparisonWork -= $cost;

            return;
        }

        $this->abort(new Error('Field comparison work limit reached. Validation aborted.'));
    }

    /**
     * Aborts validation once OverlappingFieldsCanBeMerged finds more conflicts than the
     * maxFieldConflicts option.
     *
     * @param Node[] $nodes
     *
     * @throws ValidationAborted
     */
    public function countFieldConflict(array $nodes)
    {
        if (! $this->aborted && $this->remainingFieldConflicts > 0) {
            --$this->remainingFieldConflicts;

            return;
        }

        $this->abort(new Error('Field conflict limit reached. Validation aborted.', $nodes));
    }

    /**
     * Aborts validation when OverlappingFieldsCanBeMerged reaches its own comparison limit.
     *
     * @throws ValidationAborted
     */
    public function abortFieldComparison(Error $error)
    {
        $this->abort($error);
    }

    public function leaveFieldComparison() : void
    {
        --$this->fieldComparisonDepth;
    }

    /**
     * @throws ValidationAborted
     */
    private function abort(Error $error) : void
    {
        if (! $this->aborted) {
            $this->errors[] = $error;
            $this->aborted  = true;
        }

        throw new ValidationAborted();
    }

    /**
     * @return mixed[][] List of ['node' => VariableNode, 'type' => ?InputObjectType]
     */
    public function getRecursiveVariableUsages(OperationDefinitionNode $operation)
    {
        $usages = $this->recursiveVariableUsages[$operation] ?? null;

        if ($usages === null) {
            // Operations that spread the same fragments share the usages found in them.
            $key            = implode(',', $this->directlySpreadFragmentNames([$operation]));
            $fragmentUsages = $this->recursiveFragmentVariableUsages[$key] ?? null;
            if ($fragmentUsages === null) {
                $allUsages = [[]];
                foreach ($this->getRecursivelyReferencedFragments($operation) as $fragment) {
                    $fragmentVariableUsages = $this->getVariableUsages($fragment);
                    $this->spendFragmentWork(count($fragmentVariableUsages));
                    $allUsages[] = $fragmentVariableUsages;
                }
                $fragmentUsages                              = array_merge(...$allUsages);
                $this->recursiveFragmentVariableUsages[$key] = $fragmentUsages;
            }
            $this->spendFragmentWork(count($fragmentUsages));

            $usages                                    = array_merge($this->getVariableUsages($operation), $fragmentUsages);
            $this->recursiveVariableUsages[$operation] = $usages;
        }

        return $usages;
    }

    /**
     * @return mixed[][] List of ['node' => VariableNode, 'type' => ?InputObjectType]
     */
    private function getVariableUsages(HasSelectionSet $node)
    {
        $usages = $this->variableUsages[$node] ?? null;

        if ($usages === null) {
            $newUsages = [];
            $typeInfo  = new TypeInfo($this->schema);
            Visitor::visit(
                $node,
                Visitor::visitWithTypeInfo(
                    $typeInfo,
                    [
                        NodeKind::VARIABLE_DEFINITION => static function () : bool {
                            return false;
                        },
                        NodeKind::VARIABLE            => static function (VariableNode $variable) use (
                            &$newUsages,
                            $typeInfo
                        ) : void {
                            $newUsages[] = [
                                'node' => $variable,
                                'type' => $typeInfo->getInputType(),
                                'defaultValue' => $typeInfo->getDefaultValue(),
                            ];
                        },
                    ]
                )
            );
            $usages                      = $newUsages;
            $this->variableUsages[$node] = $usages;
        }

        return $usages;
    }

    /**
     * @return FragmentDefinitionNode[]
     *
     * @throws ValidationAborted
     */
    public function getRecursivelyReferencedFragments(OperationDefinitionNode $operation)
    {
        return $this->getRecursivelyReferencedFragmentsForOperations([$operation]);
    }

    /**
     * Returns the fragments the given operations reference, directly or through other fragments.
     *
     * The result is shared between calls whose operations spread the same fragments directly,
     * so N operations that spread one long fragment chain cost one walk of the chain, not N.
     * Every call is charged to the maxFragmentWork budget.
     *
     * @param OperationDefinitionNode[] $operations
     *
     * @return FragmentDefinitionNode[]
     *
     * @throws ValidationAborted
     */
    public function getRecursivelyReferencedFragmentsForOperations(array $operations) : array
    {
        $rootNames = $this->directlySpreadFragmentNames($operations);
        $key       = implode(',', $rootNames);
        $fragments = $this->recursivelyReferencedFragments[$key] ?? null;

        if ($fragments === null) {
            $fragments      = [];
            $collectedNames = [];
            $nodesToVisit   = [];
            $namesToVisit   = $rootNames;
            $this->spendFragmentWork(count($rootNames));
            while (true) {
                if (count($namesToVisit) === 0) {
                    if (count($nodesToVisit) === 0) {
                        break;
                    }
                    $node         = array_pop($nodesToVisit);
                    $namesToVisit = [];
                    $spreads      = $this->getFragmentSpreads($node);
                    $this->spendFragmentWork(count($spreads));
                    foreach ($spreads as $spread) {
                        $namesToVisit[] = $spread->name->value;
                    }
                }

                foreach ($namesToVisit as $fragName) {
                    if ($collectedNames[$fragName] ?? false) {
                        continue;
                    }

                    $collectedNames[$fragName] = true;
                    $fragment                  = $this->getFragment($fragName);
                    if ($fragment === null) {
                        continue;
                    }

                    $fragments[]    = $fragment;
                    $nodesToVisit[] = $fragment;
                }
                $namesToVisit = [];
            }
            $this->recursivelyReferencedFragments[$key] = $fragments;
        }

        $this->spendFragmentWork(count($fragments));

        return $fragments;
    }

    /**
     * Names of the fragments the operations spread directly, in order of first appearance.
     *
     * @param OperationDefinitionNode[] $operations
     *
     * @return string[]
     */
    private function directlySpreadFragmentNames(array $operations) : array
    {
        $names = [];
        foreach ($operations as $operation) {
            foreach ($this->getFragmentSpreads($operation) as $spread) {
                $names[$spread->name->value] = true;
            }
        }

        return array_keys($names);
    }

    /**
     * @param OperationDefinitionNode|FragmentDefinitionNode $node
     *
     * @return FragmentSpreadNode[]
     */
    public function getFragmentSpreads(HasSelectionSet $node) : array
    {
        $spreads = $this->fragmentSpreads[$node] ?? null;
        if ($spreads === null) {
            $spreads = [];
            /** @var SelectionSetNode[] $setsToVisit */
            $setsToVisit = [$node->selectionSet];
            while (count($setsToVisit) > 0) {
                $set = array_pop($setsToVisit);

                foreach ($set->selections as $selection) {
                    if ($selection instanceof FragmentSpreadNode) {
                        $spreads[] = $selection;
                    } else {
                        assert($selection instanceof FieldNode || $selection instanceof InlineFragmentNode);
                        $selectionSet = $selection->selectionSet;
                        if ($selectionSet !== null) {
                            $setsToVisit[] = $selectionSet;
                        }
                    }
                }
            }
            $this->fragmentSpreads[$node] = $spreads;
        }

        return $spreads;
    }

    /**
     * @param string $name
     *
     * @return FragmentDefinitionNode|null
     */
    public function getFragment($name)
    {
        $fragments = $this->fragments;
        if ($fragments === null) {
            $fragments = [];
            foreach ($this->getDocument()->definitions as $statement) {
                if (! ($statement instanceof FragmentDefinitionNode)) {
                    continue;
                }

                $fragments[$statement->name->value] = $statement;
            }
            $this->fragments = $fragments;
        }

        return $fragments[$name] ?? null;
    }

    public function getType() : ?OutputType
    {
        return $this->typeInfo->getType();
    }

    /**
     * @return (CompositeType & Type) | null
     */
    public function getParentType() : ?CompositeType
    {
        return $this->typeInfo->getParentType();
    }

    /**
     * @return (Type & InputType) | null
     */
    public function getInputType() : ?InputType
    {
        return $this->typeInfo->getInputType();
    }

    /**
     * @return (Type&InputType)|null
     */
    public function getParentInputType() : ?InputType
    {
        return $this->typeInfo->getParentInputType();
    }

    /**
     * @return FieldDefinition
     */
    public function getFieldDef()
    {
        return $this->typeInfo->getFieldDef();
    }

    public function getDirective()
    {
        return $this->typeInfo->getDirective();
    }

    public function getArgument()
    {
        return $this->typeInfo->getArgument();
    }
}
