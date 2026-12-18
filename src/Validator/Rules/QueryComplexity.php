<?php

declare(strict_types=1);

namespace GraphQL\Validator\Rules;

use GraphQL\Error\Error;
use GraphQL\Executor\Values;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\FragmentSpreadNode;
use GraphQL\Language\AST\InlineFragmentNode;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\NodeKind;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\AST\SelectionSetNode;
use GraphQL\Language\AST\VariableDefinitionNode;
use GraphQL\Language\Visitor;
use GraphQL\Type\Definition\Directive;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Validator\ValidationContext;
use SplObjectStorage;
use function array_map;
use function call_user_func_array;
use function count;
use function implode;
use function max;
use function method_exists;
use function sprintf;

/**
 * Rejects operations whose complexity exceeds a maximum.
 *
 * The complexity of each fragment is computed once per operation, so a fragment spread many times,
 * or a chain of fragments that each spread the previous one several times, costs no more than
 * the size of the document. Each operation is analyzed with its own variable definitions,
 * coerced once. When the operation to execute is known (setOperationName(), which
 * GraphQL::executeQuery() calls), only that operation is analyzed.
 */
class QueryComplexity extends QuerySecurityRule
{
    /** @var int */
    private $maxQueryComplexity;

    /** @var mixed[]|null */
    private $rawVariableValues = [];

    /**
     * False while no operation was selected: every operation of the document is analyzed.
     *
     * @var string|false|null
     */
    private $operationName = false;

    /** @var SplObjectStorage<OperationDefinitionNode, VariableDefinitionNode[]> */
    private $variableDefs;

    /** @var OperationDefinitionNode|null */
    private $currentOperation;

    /** @var SplObjectStorage<FieldNode, FieldDefinition|null> */
    private $fieldDefs;

    /** @var VariableDefinitionNode[] Variable definitions of the operation being analyzed */
    private $operationVariableDefs = [];

    /** @var mixed[]|null Coerced variable values of the operation being analyzed */
    private $variableValues;

    /** @var int[] Complexity of each fragment in the operation being analyzed */
    private $fragmentComplexities = [];

    /** @var bool[] Fragments whose complexity is being computed */
    private $fragmentsInProgress = [];

    /** @var ValidationContext */
    private $context;

    /** @var int */
    private $complexity;

    public function __construct($maxQueryComplexity)
    {
        $this->setMaxQueryComplexity($maxQueryComplexity);
    }

    public function getVisitor(ValidationContext $context)
    {
        $this->context          = $context;
        $this->variableDefs     = new SplObjectStorage();
        $this->fieldDefs        = new SplObjectStorage();
        $this->currentOperation = null;
        $this->complexity       = 0;

        return $this->invokeIfNeeded(
            $context,
            [
                NodeKind::OPERATION_DEFINITION => [
                    'enter' => function (OperationDefinitionNode $operation) {
                        $this->currentOperation         = $operation;
                        $this->variableDefs[$operation] = [];
                    },
                    'leave' => function () {
                        $this->currentOperation = null;
                    },
                ],
                NodeKind::VARIABLE_DEFINITION  => function (VariableDefinitionNode $def) {
                    if ($this->currentOperation !== null) {
                        $defs                                       = $this->variableDefs[$this->currentOperation];
                        $defs[]                                     = $def;
                        $this->variableDefs[$this->currentOperation] = $defs;
                    }

                    return Visitor::skipNode();
                },
                NodeKind::FIELD                => function (FieldNode $field) use ($context) {
                    // The definition as seen where the field is written, also inside fragment definitions.
                    $this->fieldDefs[$field] = $context->getFieldDef();
                },
                NodeKind::DOCUMENT             => [
                    // Runs once the fragment definitions, which may follow the operations, were visited too.
                    'leave' => function (DocumentNode $document) use ($context) {
                        if (! empty($context->getErrors())) {
                            return;
                        }

                        foreach ($this->operationsToAnalyze($document) as $operation) {
                            $this->operationVariableDefs = $this->variableDefs->contains($operation)
                                ? $this->variableDefs[$operation]
                                : [];
                            $this->variableValues        = null;
                            $this->fragmentComplexities  = [];
                            $this->fragmentsInProgress   = [];

                            $this->complexity = $this->fieldComplexity($operation);

                            if ($this->getQueryComplexity() <= $this->getMaxQueryComplexity()) {
                                continue;
                            }

                            $context->reportError(
                                new Error(self::maxQueryComplexityErrorMessage(
                                    $this->getMaxQueryComplexity(),
                                    $this->getQueryComplexity()
                                ))
                            );

                            return;
                        }
                    },
                ],
            ]
        );
    }

    /**
     * @return OperationDefinitionNode[]
     */
    private function operationsToAnalyze(DocumentNode $document)
    {
        $operations = [];
        foreach ($document->definitions as $definition) {
            if (! ($definition instanceof OperationDefinitionNode)) {
                continue;
            }

            $operations[] = $definition;
        }

        if ($this->operationName === false) {
            return $operations;
        }

        if ($this->operationName === null) {
            // Execution runs an unnamed request only when the document holds a single operation.
            return count($operations) === 1 ? $operations : [];
        }

        foreach ($operations as $operation) {
            if ($operation->name !== null && $operation->name->value === $this->operationName) {
                return [$operation];
            }
        }

        return [];
    }

    private function fieldComplexity($node, $complexity = 0)
    {
        if (isset($node->selectionSet) && $node->selectionSet instanceof SelectionSetNode) {
            foreach ($node->selectionSet->selections as $childNode) {
                $complexity = $this->nodeComplexity($childNode, $complexity);
            }
        }

        return $complexity;
    }

    private function nodeComplexity(Node $node, $complexity = 0)
    {
        switch ($node->kind) {
            case NodeKind::FIELD:
                /** @var FieldNode $node */
                // default values
                $args         = [];
                $complexityFn = FieldDefinition::DEFAULT_COMPLEXITY_FN;

                $fieldDef = $this->fieldDefs->contains($node) ? $this->fieldDefs[$node] : null;

                if ($fieldDef instanceof FieldDefinition) {
                    if ($this->directiveExcludesField($node)) {
                        break;
                    }
                }

                // calculate children complexity if needed
                $childrenComplexity = 0;

                // node has children?
                if (isset($node->selectionSet)) {
                    $childrenComplexity = $this->fieldComplexity($node);
                }

                if ($fieldDef instanceof FieldDefinition) {
                    $args = $this->buildFieldArguments($node, $fieldDef);
                    //get complexity fn using fieldDef complexity
                    if (method_exists($fieldDef, 'getComplexityFn')) {
                        $complexityFn = $fieldDef->getComplexityFn();
                    }
                }

                // A negative result would let one field hide the cost of others.
                $complexity += max(0, call_user_func_array($complexityFn, [$childrenComplexity, $args]));
                break;

            case NodeKind::INLINE_FRAGMENT:
                /** @var InlineFragmentNode $node */
                // node has children?
                if (isset($node->selectionSet)) {
                    $complexity = $this->fieldComplexity($node, $complexity);
                }
                break;

            case NodeKind::FRAGMENT_SPREAD:
                /** @var FragmentSpreadNode $node */
                $fragment = $this->getFragment($node);

                if ($fragment !== null) {
                    $complexity += $this->fragmentComplexity($fragment->name->value, $fragment);
                }
                break;
        }

        return $complexity;
    }

    /**
     * Computes the complexity of a fragment once per operation. A fragment that is spread
     * inside itself counts nothing the second time, as NoFragmentCycles rejects such documents.
     */
    private function fragmentComplexity(string $name, Node $fragment)
    {
        if (isset($this->fragmentComplexities[$name])) {
            return $this->fragmentComplexities[$name];
        }

        if (isset($this->fragmentsInProgress[$name])) {
            return 0;
        }

        $this->fragmentsInProgress[$name] = true;
        $complexity                       = $this->fieldComplexity($fragment);
        unset($this->fragmentsInProgress[$name]);

        return $this->fragmentComplexities[$name] = $complexity;
    }

    private function directiveExcludesField(FieldNode $node)
    {
        foreach ($node->directives as $directiveNode) {
            if ($directiveNode->name->value === 'deprecated') {
                return false;
            }
            $variableValues = $this->getVariableValues();
            if ($directiveNode->name->value === 'include') {
                $directive = Directive::includeDirective();
                /** @var bool $directiveArgsIf */
                $directiveArgsIf = Values::getArgumentValues($directive, $directiveNode, $variableValues)['if'];

                return ! $directiveArgsIf;
            }
            $directive       = Directive::skipDirective();
            $directiveArgsIf = Values::getArgumentValues($directive, $directiveNode, $variableValues);

            return $directiveArgsIf['if'];
        }
    }

    /**
     * Coerces the request variables against the variable definitions of the operation being
     * analyzed, once per operation. Definitions of other operations, whose defaults could differ,
     * never apply.
     *
     * @return mixed[]
     *
     * @throws Error
     */
    private function getVariableValues()
    {
        if ($this->variableValues !== null) {
            return $this->variableValues;
        }

        [$errors, $variableValues] = Values::getVariableValues(
            $this->context->getSchema(),
            $this->operationVariableDefs,
            $this->getRawVariableValues()
        );

        if (! empty($errors)) {
            throw new Error(implode(
                "\n\n",
                array_map(
                    static function ($error) {
                        return $error->getMessage();
                    },
                    $errors
                )
            ));
        }

        return $this->variableValues = $variableValues;
    }

    public function getRawVariableValues()
    {
        return $this->rawVariableValues;
    }

    /**
     * @param mixed[]|null $rawVariableValues
     */
    public function setRawVariableValues(?array $rawVariableValues = null)
    {
        $this->rawVariableValues = $rawVariableValues ?: [];
    }

    /**
     * Analyzes only the operation that will be executed: the one with this name, or the only
     * operation of the document when the name is null.
     */
    public function setOperationName(?string $operationName)
    {
        $this->operationName = $operationName;
    }

    /**
     * Analyzes every operation of the document again, as when no operation was selected.
     */
    public function resetOperationName()
    {
        $this->operationName = false;
    }

    private function buildFieldArguments(FieldNode $node, FieldDefinition $fieldDef)
    {
        return Values::getArgumentValues($fieldDef, $node, $this->getVariableValues());
    }

    public function getQueryComplexity()
    {
        return $this->complexity;
    }

    public function getMaxQueryComplexity()
    {
        return $this->maxQueryComplexity;
    }

    /**
     * Set max query complexity. If equal to 0 no check is done. Must be greater or equal to 0.
     */
    public function setMaxQueryComplexity($maxQueryComplexity)
    {
        $this->checkIfGreaterOrEqualToZero('maxQueryComplexity', $maxQueryComplexity);

        $this->maxQueryComplexity = (int) $maxQueryComplexity;
    }

    public static function maxQueryComplexityErrorMessage($max, $count)
    {
        return sprintf('Max query complexity should be %d but got %d.', $max, $count);
    }

    protected function isEnabled()
    {
        return $this->getMaxQueryComplexity() !== self::DISABLED;
    }
}
