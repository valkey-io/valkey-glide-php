<?php

defined('VALKEY_GLIDE_PHP_TESTRUN') or die("Use TestValkeyGlide.php to run tests!\n");

require_once __DIR__ . "/TestSuite.php";
require_once __DIR__ . "/../vendor/autoload.php";

use ValkeyGlide\Search\FtAggregateBuilder;
use ValkeyGlide\Search\FtHybridBuilder;
use ValkeyGlide\Search\FtNumericField;
use ValkeyGlide\Search\FtReducer;
use ValkeyGlide\Search\FtSearchBuilder;
use ValkeyGlide\Search\FtTagField;
use ValkeyGlide\Search\FtTextField;
use ValkeyGlide\Search\LoadField;

/**
 * Client-side validation of the FT.* builders (valkey-search 1.3.0 options).
 *
 * None of these tests talks to a server, so they run in every CI job and
 * locally without a search module. The server-backed behaviour is covered
 * by ValkeyGlideSearchTest and ValkeyGlideClusterSearchTest, which skip on
 * a module older than 1.3.0.
 */
class FtBuilderValidationTest extends TestSuite
{
    private function hybrid(): FtHybridBuilder
    {
        return (new FtHybridBuilder())->index('idx')->search('hello');
    }

    public function testVsimStoresVectorFieldAndParam(): void
    {
        $options = $this->hybrid()->vsim('vec', '$q')->toArray();
        $this->assertEquals('vec', $options['vsim']['vectorField']);
        $this->assertEquals('$q', $options['vsim']['vectorParam']);
    }

    public function testHybridKeepsParamsOutOfClauseTokens(): void
    {
        $options = $this->hybrid()
            ->vsim('vec', '$q', k: 5)
            ->params(['q' => 'abc', 'n' => 10])
            ->filter('@price > 10')
            ->toArray();
        $this->assertEquals(['FILTER', '@price > 10'], $options['clauseTokens']);
        $this->assertEquals(['q' => 'abc', 'n' => 10], $options['params']);
    }

    public function testHybridLoadAcceptsOnlyStringsAndLoadFields(): void
    {
        $this->assertThrowsMatch(
            null,
            fn() => $this->hybrid()->load(['a', new LoadField('b', 'bb'), ['as' => 'orphan']]),
            '/must be a string or a LoadField/'
        );
    }

    public function testAggregateLoadDeprecatesOtherEntryTypes(): void
    {
        $aggregate = (new FtAggregateBuilder())->index('idx')->query('*')
            ->load(['a', new LoadField('b', 'bb')])->toArray();
        $this->assertEquals(['LOAD', '4', 'a', 'b', 'AS', 'bb'], array_slice($aggregate['options'], 0, 6));

        $deprecations = [];
        set_error_handler(function (int $errno, string $msg) use (&$deprecations) {
            $deprecations[] = $msg;
            return true;
        }, E_USER_DEPRECATED);
        try {
            $options = (new FtAggregateBuilder())->index('idx')->query('*')->load(['a', 7])->toArray();
        } finally {
            restore_error_handler();
        }
        $this->assertEquals(1, count($deprecations));
        $this->assertTrue(str_contains($deprecations[0], 'FtAggregateBuilder::load()'));
        $this->assertEquals(['LOAD', '2', 'a', 7], array_slice($options['options'], 0, 4));
    }

    public function testWithSortKeysWithoutSortByIsDeprecated(): void
    {
        $deprecations = [];
        set_error_handler(function (int $errno, string $msg) use (&$deprecations) {
            $deprecations[] = $msg;
            return true;
        }, E_USER_DEPRECATED);
        try {
            $options = (new FtSearchBuilder())->index('idx')->query('*')->withSortKeys()->toArray();
        } finally {
            restore_error_handler();
        }
        $this->assertEquals(1, count($deprecations));
        $this->assertTrue(str_contains($deprecations[0], 'withSortKeys() without sortBy() is deprecated'));
        $this->assertTrue($options['options']['WITHSORTKEYS']);
    }

    /**
     * The RediSearch-only builder methods keep working but emit E_USER_DEPRECATED
     * on every call.
     * TODO(#512): remove with the deprecated methods.
     */
    public function testRediSearchOnlyBuilderMethodsAreDeprecated(): void
    {
        // Each case reuses one object and calls the method twice: every call must warn, not
        // only the first call on an object
        $cases = [
            'FtSearchBuilder::dialect()' => [
                (new FtSearchBuilder())->index('i')->query('*'),
                fn($b) => $b->dialect(2),
            ],
            'FtAggregateBuilder::dialect()' => [
                (new FtAggregateBuilder())->index('i')->query('*'),
                fn($b) => $b->dialect(2),
            ],
            'FtTextField::sortable()' => [new FtTextField('t'), fn($f) => $f->sortable()],
            'FtTextField::weight()' => [new FtTextField('t'), fn($f) => $f->weight(1.0)],
            'FtTagField::sortable()' => [new FtTagField('t'), fn($f) => $f->sortable()],
            'FtNumericField::sortable()' => [new FtNumericField('n'), fn($f) => $f->sortable()],
        ];
        foreach ($cases as $label => [$object, $call]) {
            $deprecations = [];
            set_error_handler(function (int $errno, string $msg) use (&$deprecations) {
                $deprecations[] = $msg;
                return true;
            }, E_USER_DEPRECATED);
            try {
                $call($object);
                $call($object);
            } finally {
                restore_error_handler();
            }
            $this->assertEquals(2, count($deprecations), $label);
            foreach ($deprecations as $message) {
                $this->assertTrue(str_contains($message, $label), $label);
                $this->assertTrue(str_contains($message, 'removed in the next major release'), $label);
            }
        }
        $this->assertEquals(
            ['name' => 't', 'type' => 'TEXT', 'weight' => 1.0, 'sortable' => true],
            @(new FtTextField('t'))->weight(1.0)->sortable()->toArray()
        );
        $this->assertEquals(
            ['name' => 't', 'type' => 'TAG', 'sortable' => true],
            @(new FtTagField('t'))->sortable()->toArray()
        );
        $this->assertEquals(
            ['name' => 'n', 'type' => 'NUMERIC', 'sortable' => true],
            @(new FtNumericField('n'))->sortable()->toArray()
        );
        $this->assertEquals(['DIALECT', '2'], array_slice(
            @(new FtAggregateBuilder())->index('i')->query('*')->dialect(2)->toArray()['options'],
            0,
            2
        ));
        $this->assertEquals(2, @(new FtSearchBuilder())->index('i')->query('*')->dialect(2)->toArray()['options']['DIALECT']);
    }

    public function testCombineLinearRequiresAlphaAndBetweenTogether(): void
    {
        $this->assertThrowsMatch(null, fn() => $this->hybrid()->combineLinear(alpha: 0.5), '/both be set/');
        $this->assertThrowsMatch(null, fn() => $this->hybrid()->combineLinear(beta: 0.5), '/both be set/');
        $this->assertThrowsMatch(
            null,
            fn() => $this->hybrid()->combineLinear(alpha: NAN, beta: 0.5),
            '/alpha must be a finite/'
        );
        $this->assertThrowsMatch(
            null,
            fn() => $this->hybrid()->combineLinear(alpha: 0.5, beta: INF),
            '/beta must be a finite/'
        );
        $this->assertTrue($this->hybrid()->combineLinear() instanceof FtHybridBuilder);
        $this->assertTrue($this->hybrid()->combineLinear(alpha: 0.3, beta: 0.7) instanceof FtHybridBuilder);
    }

    public function testCombineRrfRejectsNonFiniteAndNegativeConstant(): void
    {
        $this->assertThrowsMatch(null, fn() => $this->hybrid()->combineRrf(constant: NAN), '/finite/');
        $this->assertThrowsMatch(null, fn() => $this->hybrid()->combineRrf(constant: INF), '/finite/');
        $this->assertThrowsMatch(null, fn() => $this->hybrid()->combineRrf(constant: -1.0), '/must not be negative/');
    }

    public function testEfRuntimeIsRejectedWithAdhocFilterPolicy(): void
    {
        $adhoc = FtHybridBuilder::vsimFilter('@a:{x}', policy: 'ADHOC');
        $builder = $this->hybrid()->vsim('vec', '$q', efRuntime: 50, filter: $adhoc);
        $this->assertThrowsMatch($builder, fn($b) => $b->toArray(), '/efRuntime is not supported/');

        $batches = FtHybridBuilder::vsimFilter('@a:{x}', policy: 'BATCHES');
        $ok = $this->hybrid()->vsim('vec', '$q', efRuntime: 50, filter: $batches)->toArray();
        $this->assertEquals(50, $ok['vsim']['efRuntime']);
    }

    public function testHybridToArrayRequiresIndexSearchAndVsim(): void
    {
        $this->assertThrowsMatch(
            null,
            fn() => (new FtHybridBuilder())->search('x')->vsim('v', '$q')->toArray(),
            '/index name is required/'
        );
        $this->assertThrowsMatch(
            null,
            fn() => (new FtHybridBuilder())->index('i')->vsim('v', '$q')->toArray(),
            '/search\(\) is required/'
        );
        $this->assertThrowsMatch(
            null,
            fn() => (new FtHybridBuilder())->index('i')->search('x')->toArray(),
            '/vsim\(\) is required/'
        );
    }

    public function testFirstValueOrderRequiresBy(): void
    {
        $this->assertThrowsMatch(
            null,
            fn() => FtReducer::firstValue('@x', order: 'DESC'),
            '/order requires by/'
        );
        $this->assertTrue(FtReducer::firstValue('@x', by: '@y', order: 'DESC') instanceof FtReducer);
        $this->assertTrue(FtReducer::firstValue('@x') instanceof FtReducer);
    }

    public function testCountDistinctishAndQuantileTokens(): void
    {
        $this->assertEquals(
            ['COUNT_DISTINCTISH', '1', '@x', 'AS', 'n'],
            FtReducer::countDistinctish('@x')->as('n')->toTokens()
        );
        $this->assertEquals(['QUANTILE', '2', '@x', '0.5'], FtReducer::quantile('@x', 0.5)->toTokens());
        $this->assertEquals(['QUANTILE', '2', '@x', '0'], FtReducer::quantile('@x', 0)->toTokens());
        $this->assertEquals(['QUANTILE', '2', '@x', '1'], FtReducer::quantile('@x', 1)->toTokens());
        $this->assertEquals(['QUANTILE', '2', '@x', '0.0000001'], FtReducer::quantile('@x', 1.0e-7)->toTokens());
        $this->assertEquals(['QUANTILE', '2', '@x', '0.0000000000000001'], FtReducer::quantile('@x', 1.0e-16)->toTokens());
        $this->assertEquals(['QUANTILE', '2', '@x', '0.9999999999999999'], FtReducer::quantile('@x', 0.9999999999999999)->toTokens());
        $this->assertEquals(
            ['QUANTILE', '2', '@x', '0.99', 'AS', 'p99'],
            FtReducer::quantile('@x', 0.99)->as('p99')->toTokens()
        );
    }

    public function testQuantileMustBeBetweenZeroAndOne(): void
    {
        foreach ([-0.1, 1.1, 2, NAN, INF] as $bad) {
            $this->assertThrowsMatch(
                null,
                fn() => FtReducer::quantile('@x', $bad),
                '/quantile must be between 0 and 1/'
            );
        }
    }

    /**
     * FtAggregateBuilder and FtHybridBuilder share their pipeline clause
     * methods (FtPipelineClauses); both must emit the same tokens in the
     * same order.
     */
    public function testAggregateAndHybridEmitIdenticalPipelineTokens(): void
    {
        $apply = static function ($b) {
            return $b
                ->groupBy(['@a', '@b'], [FtReducer::count()->as('n'), FtReducer::sum('@x')])
                ->sortBy(['@n' => 'desc', '@a' => 'asc'], 5)
                ->apply('@n * 2', 'double')
                ->filter('@n > 1')
                ->limit(10, 20);
        };

        $aggregate = $apply((new FtAggregateBuilder())->index('idx')->query('*'))->toArray();
        $hybrid = $apply($this->hybrid()->vsim('vec', '$q'))->toArray();

        $this->assertEquals($aggregate['options'], $hybrid['clauseTokens']);
        $this->assertEquals(
            [
                'GROUPBY', '2', '@a', '@b',
                'REDUCE', 'COUNT', '0', 'AS', 'n',
                'REDUCE', 'SUM', '1', '@x',
                'SORTBY', '4', '@n', 'DESC', '@a', 'ASC', 'MAX', '5',
                'APPLY', '@n * 2', 'AS', 'double',
                'FILTER', '@n > 1',
                'LIMIT', '10', '20',
            ],
            $hybrid['clauseTokens']
        );
    }
}
