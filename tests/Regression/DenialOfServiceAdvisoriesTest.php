<?php

declare(strict_types=1);

namespace GraphQL\Tests\Regression;

use GraphQL\Error\Error;
use GraphQL\Error\FormattedError;
use GraphQL\Error\SyntaxError;
use GraphQL\GraphQL;
use GraphQL\Language\Parser;
use GraphQL\Language\Source;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use GraphQL\Utils\BuildSchema;
use GraphQL\Utils\Utils;
use GraphQL\Validator\DocumentValidator;
use GraphQL\Validator\Rules\NoFragmentCycles;
use GraphQL\Validator\Rules\OverlappingFieldsCanBeMerged;
use GraphQL\Validator\Rules\QueryComplexity;
use GraphQL\Validator\Rules\QueryDepth;
use PHPUnit\Framework\TestCase;
use function array_fill;
use function array_keys;
use function array_map;
use function count;
use function end;
use function implode;
use function json_decode;
use function range;
use function str_repeat;
use function strlen;

/**
 * Regression tests for the denial-of-service fixes backported from webonyx/graphql-php 15.43 to 15.53.
 */
class DenialOfServiceAdvisoriesTest extends TestCase
{
    /**
     * GHSA-3q8h-w9h9-m9mh: dedenting a block string ran in quadratic time.
     */
    public function testBlockStringWithLongIndentationIsDedentedInLinearTime() : void
    {
        $spaces   = str_repeat(' ', 200000);
        $document = Parser::parse('{ f(a: """' . "\n" . $spaces . "x\n" . $spaces . ' y' . '""") }');

        $value = $document->definitions[0]->selectionSet->selections[0]->arguments[0]->value->value;
        self::assertSame("x\n y", $value);
    }

    public function testBlockStringWithManyBlankLinesKeepsItsValue() : void
    {
        $document = Parser::parse('{ f(a: """' . str_repeat("\n", 100000) . '  a' . "\n  b" . str_repeat("\n  ", 100000) . '""") }');

        $value = $document->definitions[0]->selectionSet->selections[0]->arguments[0]->value->value;
        self::assertSame("a\nb", $value);
    }

    /**
     * GHSA-f74w-4g25-pc7p: locating an error built a list of every line terminator before it.
     */
    public function testSourceLocationsAfterManyLineTerminators() : void
    {
        $source = new Source(str_repeat("\n", 100000) . '{ a }');

        $location = $source->getLocation(100002);
        self::assertSame(100001, $location->line);
        self::assertSame(3, $location->column);
    }

    public function testSourceLocationsWithEveryLineTerminator() : void
    {
        $source = new Source("a\r\nb\rc" . json_decode('" "') . "d\ne");

        $expected = [
            0 => [1, 1],
            1 => [1, 2],
            2 => [2, 1],
            3 => [2, 1],
            5 => [3, 1],
            7 => [4, 1],
            9 => [5, 1],
        ];
        foreach ($expected as $position => [$line, $column]) {
            $location = $source->getLocation($position);
            self::assertSame([$line, $column], [$location->line, $location->column], 'position ' . $position);
        }
    }

    public function testSourceLocationsInAnyOrderAcrossCheckpoints() : void
    {
        $source = new Source(str_repeat("é\n", 20000));

        foreach ([39999, 7, 20001, 0, 12345, 39998, 4096, 4097, 8192] as $position) {
            $location = $source->getLocation($position);
            self::assertSame(
                [(int) ($position / 2) + 1, $position % 2 + 1],
                [$location->line, $location->column],
                'position ' . $position
            );
        }
    }

    public function testPrintErrorReadsOnlyThePrintedLines() : void
    {
        $source = new Source(str_repeat("\n", 200000) . "{ x }\n{ y }");
        $error  = new Error('Bad', null, $source, [200002]);

        $printed = FormattedError::printError($error);

        self::assertStringContainsString('GraphQL request (200001:3)', $printed);
        self::assertStringContainsString('200001: { x }', $printed);
        self::assertStringContainsString('200002: { y }', $printed);
    }

    /**
     * GHSA-xvw9-jpc5-m6cj: directive locations and arguments were looked up in lists.
     */
    public function testRequestDefinedDirectivesWithManyLocationsAndArguments() : void
    {
        $schema = BuildSchema::build('type Query { ok: String }');
        $count  = 5000;
        $fields = implode(' ', array_map(static function (int $i) : string {
            return 'f' . $i . ': ok @d(z: 1)';
        }, range(1, $count)));
        $query  = 'directive @d(' . str_repeat('a: ID ', $count) . 'z: ID) on ' . str_repeat('QUERY | ', $count) . 'FIELD '
            . '{ ' . $fields . ' }';

        $errors = DocumentValidator::validate($schema, Parser::parse($query));

        foreach ($errors as $error) {
            self::assertStringNotContainsString('Unknown argument', $error->getMessage());
            self::assertStringNotContainsString('may not be used on', $error->getMessage());
        }
    }

    /**
     * GHSA-x958-wpc5-3pwf: suggestion lists compared oversized names with every candidate.
     */
    public function testSuggestionListSkipsCandidatesOfVeryDifferentLength() : void
    {
        self::assertSame([], Utils::suggestionList(str_repeat('a', 1000000), ['aa', 'ab']));
        self::assertSame(['green'], Utils::suggestionList('gree', ['green', 'blue']));
    }

    /**
     * GHSA-x56v-c3qc-pvvr: validation collected an unbounded number of errors.
     */
    public function testValidationStopsAfterMaxErrors() : void
    {
        $schema = BuildSchema::build('type Query { ok: String }');
        $query  = Parser::parse('{ ' . implode(' ', array_map(static function (int $i) : string {
            return 'f' . $i;
        }, range(1, 150))) . ' }');

        $errors = DocumentValidator::validate($schema, $query);
        self::assertCount(DocumentValidator::DEFAULT_MAX_ERRORS + 1, $errors);
        self::assertSame('Too many validation errors, error limit reached. Validation aborted.', end($errors)->getMessage());

        $errors = DocumentValidator::validate($schema, $query, null, null, ['maxErrors' => 10]);
        self::assertCount(11, $errors);
    }

    /**
     * GHSA-xm5x-qq66-pr94: variable coercion created one error per invalid list item.
     */
    public function testVariableCoercionStopsAfterMaxErrors() : void
    {
        $schema = new Schema([
            'query' => new ObjectType([
                'name'   => 'Query',
                'fields' => [
                    'f' => [
                        'type' => Type::string(),
                        'args' => ['a' => Type::listOf(Type::nonNull(Type::int()))],
                    ],
                ],
            ]),
        ]);

        $result = GraphQL::executeQuery($schema, 'query($a: [Int!]) { f(a: $a) }', null, null, ['a' => array_fill(0, 1000, 'x')]);

        self::assertCount(51, $result->errors);
        self::assertSame(
            'Too many errors processing variables, error limit reached. Execution aborted.',
            end($result->errors)->getMessage()
        );
        self::assertLessThan(1300, strlen($result->errors[0]->getMessage()));
    }

    private static function fanOutDocument(int $levels, int $fanOut, string $leaf) : string
    {
        $query = 'query { ...F' . $levels . " }\nfragment F0 on Query { " . $leaf . " }\n";
        for ($i = 1; $i <= $levels; $i++) {
            $query .= 'fragment F' . $i . ' on Query {' . str_repeat(' ...F' . ($i - 1), $fanOut) . " }\n";
        }

        return $query;
    }

    /**
     * GHSA-49ch-qr58-h58v: QueryComplexity and QueryDepth walked a fragment again on every spread.
     */
    public function testQueryComplexityComputesEachFragmentOnce() : void
    {
        $schema = BuildSchema::build('type Query { a: String }');
        $errors = DocumentValidator::validate(
            $schema,
            Parser::parse(self::fanOutDocument(12, 4, 'a')),
            [new QueryComplexity(1000)]
        );

        self::assertCount(1, $errors);
        self::assertSame(QueryComplexity::maxQueryComplexityErrorMessage(1000, 16777216), $errors[0]->getMessage());
    }

    public function testQueryDepthComputesEachFragmentOnce() : void
    {
        $schema = BuildSchema::build('type Query { a: String q: Query }');

        $errors = DocumentValidator::validate(
            $schema,
            Parser::parse(self::fanOutDocument(12, 4, 'q { q { a } }')),
            [new QueryDepth(10)]
        );
        self::assertSame([], $errors);

        $spread  = DocumentValidator::validate(
            $schema,
            Parser::parse('query { q { ...F2 } } fragment F1 on Query { q { q { a } } } fragment F2 on Query { q { ...F1 ...F1 } }'),
            [new QueryDepth(1)]
        );
        $inlined = DocumentValidator::validate(
            $schema,
            Parser::parse('query { q { q { q { q { a } } } } }'),
            [new QueryDepth(1)]
        );
        self::assertCount(1, $spread);
        self::assertSame($inlined[0]->getMessage(), $spread[0]->getMessage());
    }

    private static function complexitySchema() : Schema
    {
        return new Schema([
            'query' => new ObjectType([
                'name'   => 'Query',
                'fields' => [
                    'cheap'     => ['type' => Type::string()],
                    'expensive' => [
                        'type'       => Type::string(),
                        'complexity' => static function () : int {
                            return 1000;
                        },
                    ],
                ],
            ]),
        ]);
    }

    /**
     * GHSA-g978-23cc-2hqm: variable defaults of another operation applied to QueryComplexity.
     */
    public function testQueryComplexityUsesTheVariablesOfEachOperation() : void
    {
        $query = 'query A($on: Boolean = true) { expensive @include(if: $on) } '
            . 'query B($on: Boolean = false) { cheap }';

        $result = GraphQL::executeQuery(self::complexitySchema(), $query, null, null, [], 'A', null, [new QueryComplexity(100)]);
        self::assertNull($result->data);
        self::assertSame(QueryComplexity::maxQueryComplexityErrorMessage(100, 1000), $result->errors[0]->getMessage());

        $errors = DocumentValidator::validate(self::complexitySchema(), Parser::parse($query), [new QueryComplexity(100)]);
        self::assertCount(1, $errors);
    }

    /**
     * GHSA-7xh5-44rv-4vr4: QueryComplexity analyzed, and coerced variables for, every operation.
     */
    public function testQueryComplexityAnalyzesOnlyTheExecutedOperation() : void
    {
        $query = 'query cheap { cheap } query costly { expensive }';
        $rule  = new QueryComplexity(100);

        $result = GraphQL::executeQuery(self::complexitySchema(), $query, null, null, [], 'cheap', null, [$rule]);
        self::assertSame([], $result->errors);
        self::assertSame(['cheap' => null], $result->data);

        $result = GraphQL::executeQuery(self::complexitySchema(), $query, null, null, [], 'costly', null, [$rule]);
        self::assertSame(QueryComplexity::maxQueryComplexityErrorMessage(100, 1000), $result->errors[0]->getMessage());

        // Validating directly, without an operation to execute, still analyzes every operation.
        $errors = DocumentValidator::validate(self::complexitySchema(), Parser::parse($query), [$rule]);
        self::assertCount(1, $errors);
    }

    private static function fragmentChain(int $length, string $prefix, string $type, string $leaf, bool $nestInField = false) : string
    {
        $query = '';
        for ($i = 0; $i < $length; $i++) {
            $spread = '...' . $prefix . ($i + 1);
            $query .= 'fragment ' . $prefix . $i . ' on ' . $type . ' { ' . ($nestInField ? 'a { ' . $spread . ' }' : $spread) . " }\n";
        }

        return $query . 'fragment ' . $prefix . $length . ' on ' . $type . ' { ' . $leaf . " }\n";
    }

    /**
     * GHSA-8vf2-xc29-jgjh and GHSA-h682-28vx-h9ff: fragments were followed again for every operation.
     */
    public function testOperationsSharingAFragmentChainValidateOnce() : void
    {
        $schema     = BuildSchema::build('type Query { a: String }');
        $operations = implode(' ', array_map(static function (int $i) : string {
            return 'query q' . $i . ' { ...P0 }';
        }, range(1, 200)));
        $document   = Parser::parse($operations . ' ' . self::fragmentChain(200, 'P', 'Query', 'a'));

        self::assertSame([], DocumentValidator::validate($schema, $document));

        $errors = DocumentValidator::validate($schema, $document, null, null, ['maxFragmentWork' => 100]);
        self::assertSame('Fragment work limit reached. Validation aborted.', end($errors)->getMessage());
    }

    /**
     * GHSA-5g6h-mm4j-65qm: NoFragmentCycles recursed once per fragment spread.
     */
    public function testNoFragmentCyclesFollowsLongChainsWithoutRecursion() : void
    {
        $schema   = BuildSchema::build('type Query { a: String }');
        $document = Parser::parse('{ ...P0 } ' . self::fragmentChain(20000, 'P', 'Query', 'a'), ['recursionLimit' => 0]);

        self::assertSame([], DocumentValidator::validate($schema, $document, [new NoFragmentCycles()]));
    }

    /**
     * GHSA-p6cx-pg5p-h3wc: each fragment cycle error held the whole spread path, without a bound.
     */
    public function testFragmentCycleErrorsAreBounded() : void
    {
        $schema = BuildSchema::build('type Query { a: String }');
        $length = 3000;
        $query  = '';
        for ($i = 0; $i < $length; $i++) {
            $query .= 'fragment P' . $i . ' on Query { ...P' . ($i + 1) . ($i >= $length - 100 ? ' ...P0' : '') . " }\n";
        }
        $query .= 'fragment P' . $length . " on Query { a }\n";

        $errors = DocumentValidator::validate(
            $schema,
            Parser::parse($query, ['recursionLimit' => 0]),
            [new NoFragmentCycles()]
        );

        self::assertLessThanOrEqual(DocumentValidator::DEFAULT_MAX_ERRORS + 1, count($errors));
        self::assertSame('Fragment work limit reached. Validation aborted.', end($errors)->getMessage());
        self::assertLessThan(2100, strlen($errors[0]->getMessage()));
    }

    /**
     * GHSA-vfv6-vf9f-x8h6: every pair of fields with the same name and other arguments kept a conflict.
     */
    public function testOverlappingFieldsStopsAfterMaxConflicts() : void
    {
        $schema = BuildSchema::build('type Query { f(x: String): String }');
        $fields = static function (int $count) : string {
            return '{ ' . implode(' ', array_map(static function (int $i) : string {
                return 'f(x: "' . $i . '")';
            }, range(1, $count))) . ' }';
        };
        $rules  = [new OverlappingFieldsCanBeMerged()];

        // 14 fields make 91 pairs, 15 make 105: the first is below the limit of 100 conflicts.
        self::assertCount(91, DocumentValidator::validate($schema, Parser::parse($fields(14)), $rules));

        $errors = DocumentValidator::validate($schema, Parser::parse($fields(3000)), $rules);
        self::assertCount(1, $errors);
        self::assertSame('Field conflict limit reached. Validation aborted.', $errors[0]->getMessage());

        $errors = DocumentValidator::validate($schema, Parser::parse($fields(14)), $rules, null, ['maxFieldConflicts' => 10]);
        self::assertCount(1, $errors);
        self::assertSame('Field conflict limit reached. Validation aborted.', $errors[0]->getMessage());

        // The limits start again with each validation.
        self::assertCount(1, DocumentValidator::validate($schema, Parser::parse($fields(2)), $rules));
    }

    /**
     * GHSA-vfv6-vf9f-x8h6: conflicts between two selection sets of the same field.
     */
    public function testOverlappingFieldsStopsAfterMaxConflictsBetweenSelectionSets() : void
    {
        $schema = BuildSchema::build('type Query { n: Query f(x: String): String }');
        $side   = static function (int $from) : string {
            return 'n { ... on Query { ' . implode(' ', array_map(static function (int $i) : string {
                return 'f(x: "' . $i . '")';
            }, range($from, $from + 400))) . ' } }';
        };

        $errors = DocumentValidator::validate(
            $schema,
            Parser::parse('{ ' . $side(0) . ' ' . $side(1000) . ' }'),
            [new OverlappingFieldsCanBeMerged()]
        );
        self::assertCount(1, $errors);
        self::assertSame('Field conflict limit reached. Validation aborted.', $errors[0]->getMessage());
    }

    /**
     * GHSA-vfv6-vf9f-x8h6: fragments without conflicts are compared in pairs as well.
     */
    public function testOverlappingFieldsBoundsTheComparisonWork() : void
    {
        $schema    = BuildSchema::build('type Query { a: String }');
        $names     = range(1, 200);
        $document  = Parser::parse('{ ' . implode(' ', array_map(static function (int $i) : string {
            return '...F' . $i;
        }, $names)) . ' } ' . implode(' ', array_map(static function (int $i) : string {
            return 'fragment F' . $i . ' on Query { a }';
        }, $names)));
        $rules     = [new OverlappingFieldsCanBeMerged()];

        self::assertSame([], DocumentValidator::validate($schema, $document, $rules));

        $errors = DocumentValidator::validate($schema, $document, $rules, null, ['maxFieldComparisonWork' => 1000]);
        self::assertCount(1, $errors);
        self::assertSame('Field comparison work limit reached. Validation aborted.', $errors[0]->getMessage());
    }

    /**
     * GHSA-64g5-xmf8-4gxm: OverlappingFieldsCanBeMerged recursed once per nested fragment spread.
     */
    public function testOverlappingFieldsBoundsTheComparisonDepth() : void
    {
        $schema   = BuildSchema::build('type A { a: A f(x: Int): String } type Query { a: A }');
        $document = Parser::parse(
            '{ a { ...P0 ...Q0 } } '
            . self::fragmentChain(1000, 'P', 'A', 'f(x: 1)', true)
            . self::fragmentChain(1000, 'Q', 'A', 'f(x: 2)', true),
            ['recursionLimit' => 0]
        );

        $errors = DocumentValidator::validate($schema, $document, [new OverlappingFieldsCanBeMerged()]);

        self::assertSame('Field comparison depth limit reached. Validation aborted.', end($errors)->getMessage());
    }

    /**
     * GHSA-cm98-c8j7-cfgv: the executor and other helpers recursed once per fragment spread.
     */
    public function testParserCountsRecursionDepthThroughFragmentSpreads() : void
    {
        $chain = '{ ...P0 } ' . self::fragmentChain(300, 'P', 'Query', 'a');

        try {
            Parser::parse($chain);
            self::fail('Expected a syntax error');
        } catch (SyntaxError $error) {
            self::assertStringContainsString('Recursion depth limit of 256 exceeded', $error->getMessage());
        }

        self::assertCount(302, Parser::parse($chain, ['recursionLimit' => 0])->definitions);
        self::assertCount(102, Parser::parse('{ ...P0 } ' . self::fragmentChain(100, 'P', 'Query', 'a'))->definitions);
        self::assertCount(2, Parser::parse('fragment A on Query { ...B } fragment B on Query { ...A }')->definitions);
    }

    /**
     * GHSA-mv4h-fwrm-xmjg: ResolveInfo look-ahead folded a fragment again on every spread.
     */
    public function testLookAheadComputesEachFragmentOnce() : void
    {
        $selection = null;
        $plan      = null;
        $record    = new ObjectType([
            'name'   => 'Record',
            'fields' => [
                'a' => ['type' => Type::string()],
                'b' => ['type' => Type::string()],
            ],
        ]);
        $schema    = new Schema([
            'query' => new ObjectType([
                'name'   => 'Query',
                'fields' => [
                    'root' => [
                        'type'    => $record,
                        'resolve' => static function ($root, $args, $context, ResolveInfo $info) use (&$selection, &$plan) {
                            $selection = $info->getFieldSelection(2);
                            $plan      = $info->lookAhead()->queryPlan();

                            return [];
                        },
                    ],
                ],
            ]),
        ]);

        $query = '{ root { ...F16 b } } fragment F0 on Record { a }';
        for ($i = 1; $i <= 16; $i++) {
            $query .= ' fragment F' . $i . ' on Record {' . str_repeat(' ...F' . ($i - 1), 4) . ' }';
        }

        $result = GraphQL::executeQuery($schema, $query, null, null, null, null, null, []);

        self::assertSame([], $result->errors);
        self::assertSame(['a' => true, 'b' => true], $selection);
        self::assertSame(['a', 'b'], array_keys($plan));
    }
}
