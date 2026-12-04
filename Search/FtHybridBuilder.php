<?php

/** Copyright Valkey GLIDE Project Contributors - SPDX Identifier: Apache-2.0 */

declare(strict_types=1);

namespace ValkeyGlide\Search;

/**
 * Builder for FT.HYBRID commands (valkey-search 1.3.0).
 *
 * FT.HYBRID fuses a text/tag/numeric SEARCH arm with a vector VSIM arm
 * into one ranked result. Both arms are mandatory; COMBINE, LOAD and the
 * aggregate-style pipeline clauses (FILTER, LIMIT, GROUPBY, SORTBY,
 * APPLY) are optional and behave the same as in FT.AGGREGATE.
 *
 * Usage:
 *   $client->ftHybrid(
 *       (new FtHybridBuilder())
 *           ->index('idx')
 *           ->search('@title:wireless')
 *           ->vsim('vec', '$q', k: 10)
 *           ->params(['q' => $queryVectorBytes])
 *           ->combineRrf(constant: 60.0)
 *           ->limit(0, 10)
 *   );
 *
 * @see \ValkeyGlide::ftHybrid()
 * @see https://valkey.io/commands/ft.hybrid/
 */
class FtHybridBuilder
{
    use FtPipelineClauses;

    private ?string $indexName = null;

    /* SEARCH arm */
    private ?string $searchQuery = null;
    private ?string $searchYieldScoreAs = null;

    /* VSIM arm */
    private ?string $vsimField = null;
    private ?string $vsimParamRef = null;
    private ?int $vsimK = null;
    private ?int $vsimEfRuntime = null;
    private ?string $vsimYieldScoreAs = null;
    private ?array $vsimFilter = null;

    /* COMBINE */
    private ?array $combine = null;

    /* Aggregate-suffix tail */
    private bool $loadAll = false;
    private ?array $loadFields = null;
    private array $clauseTokens = [];
    private ?array $withCursor = null;
    private ?int $timeout = null;
    private ?array $params = null;

    /** Set the index name. */
    public function index(string $name): self
    {
        $this->indexName = $name;
        return $this;
    }

    /**
     * Set the SEARCH arm: an ordinary (non-vector) FT.SEARCH-style
     * text/tag/numeric query. A vector query (e.g. a `=>[KNN ...]`
     * clause) is rejected by the server here; use vsim() for the
     * vector half.
     *
     * @param string|null $yieldScoreAs Expose this arm's score under
     *                                   this column name.
     */
    public function search(string $query, ?string $yieldScoreAs = null): self
    {
        $this->searchQuery = $query;
        $this->searchYieldScoreAs = $yieldScoreAs;
        return $this;
    }

    /**
     * Set the VSIM arm: a vector similarity search against a vector
     * field.
     *
     * The query vector is passed as a `$name` reference to an entry in
     * params(), as valkey-search requires; it cannot be written inline.
     *
     * @param string       $field       Vector field identifier, without
     *                                   the leading `@`.
     * @param string       $paramRef    A `$name` string (including the
     *                                   leading `$`) naming the params()
     *                                   entry that holds the query vector
     *                                   bytes.
     * @param int|null     $k           Nearest-neighbour count.
     *                                   Omitting the whole KNN block (k
     *                                   and efRuntime both null) defaults
     *                                   to 10 server-side.
     * @param int|null     $efRuntime   HNSW search-time effort. Only
     *                                   valid with the KNN block written.
     * @param string|null  $yieldScoreAs Expose this arm's score (the
     *                                   vector distance) under this
     *                                   column name.
     * @param array|null   $filter      A pre-filter built with
     *                                   vsimFilter().
     *
     * @throws \ValkeyGlideException if `$paramRef` does not start with `$`.
     */
    public function vsim(
        string $field,
        string $paramRef,
        ?int $k = null,
        ?int $efRuntime = null,
        ?string $yieldScoreAs = null,
        ?array $filter = null
    ): self {
        if (!str_starts_with($paramRef, '$')) {
            throw new \ValkeyGlideException("FtHybridBuilder::vsim: paramRef must start with '$'");
        }
        $this->vsimField = $field;
        $this->vsimParamRef = $paramRef;
        $this->vsimK = $k;
        $this->vsimEfRuntime = $efRuntime;
        $this->vsimYieldScoreAs = $yieldScoreAs;
        $this->vsimFilter = $filter;
        return $this;
    }

    /**
     * Build a VSIM pre-filter, for the `$filter` argument of vsim().
     *
     * @param string      $expression Filter expression, in the same
     *                                 query language FT.SEARCH uses.
     * @param string|null $policy     'ADHOC' or 'BATCHES'. Required for
     *                                 the server to recognise POLICY at
     *                                 all -- the uncounted FILTER
     *                                 extension (no policy) can't carry
     *                                 one.
     */
    public static function vsimFilter(string $expression, ?string $policy = null): array
    {
        return ['expression' => $expression, 'policy' => $policy];
    }

    /**
     * Fuse the two arms using Reciprocal Rank Fusion.
     *
     * @param float|null  $constant     RRF constant. Must be non-negative.
     * @param int|null    $window       How many of each arm's results
     *                                   take part in fusion.
     * @param string|null $yieldScoreAs Expose the fused score under this
     *                                   column name instead of `__score`.
     */
    public function combineRrf(?float $constant = null, ?int $window = null, ?string $yieldScoreAs = null): self
    {
        if ($constant !== null && !is_finite($constant)) {
            throw new \ValkeyGlideException('FtHybridBuilder::combineRrf: constant must be a finite number');
        }
        if ($constant !== null && $constant < 0) {
            throw new \ValkeyGlideException('FtHybridBuilder::combineRrf: constant must not be negative');
        }
        $this->combine = [
            'method' => 'RRF',
            'constant' => $constant,
            'window' => $window,
            'yieldScoreAs' => $yieldScoreAs,
        ];
        return $this;
    }

    /**
     * Fuse the two arms linearly: `alpha * search_score + beta *
     * vsim_score`. Leaving both `$alpha` and `$beta` unset defaults them
     * to 0.3/0.7 server-side; setting exactly one without the other is
     * rejected by the server.
     */
    public function combineLinear(
        ?float $alpha = null,
        ?float $beta = null,
        ?int $window = null,
        ?string $yieldScoreAs = null
    ): self {
        if (($alpha === null) !== ($beta === null)) {
            throw new \ValkeyGlideException(
                'FtHybridBuilder::combineLinear: alpha and beta must both be set, or both left unset'
            );
        }
        if ($alpha !== null && !is_finite($alpha)) {
            throw new \ValkeyGlideException('FtHybridBuilder::combineLinear: alpha must be a finite number');
        }
        if ($beta !== null && !is_finite($beta)) {
            throw new \ValkeyGlideException('FtHybridBuilder::combineLinear: beta must be a finite number');
        }
        $this->combine = [
            'method' => 'LINEAR',
            'alpha' => $alpha,
            'beta' => $beta,
            'window' => $window,
            'yieldScoreAs' => $yieldScoreAs,
        ];
        return $this;
    }

    /**
     * Fuse the two arms using a caller-supplied expression (a
     * valkey-search extension to FT.HYBRID).
     *
     * @param string      $expr         Fusion expression, e.g.
     *                                   `'@__search_score + @__vector_score'`.
     * @param int|null    $window       Defaults to the widest window
     *                                   allowed if left unset.
     * @param string|null $yieldScoreAs Expose the fused score under this
     *                                   column name instead of `__score`.
     */
    public function combineFunction(string $expr, ?int $window = null, ?string $yieldScoreAs = null): self
    {
        $this->combine = [
            'method' => 'FUNCTION',
            'expr' => $expr,
            'window' => $window,
            'yieldScoreAs' => $yieldScoreAs,
        ];
        return $this;
    }

    /** Load every field declared in the index, plus both arms' score aliases. */
    public function loadAll(bool $loadAll = true): self
    {
        $this->loadAll = $loadAll;
        if ($loadAll) {
            $this->loadFields = null;
        }
        return $this;
    }

    /**
     * Load only the fields passed in `$fields`. Each entry is either a
     * plain field identifier (string) or a LoadField (renamed via AS --
     * valkey-search 1.3.0, requires search.emulate-release >= 1.3.0 to
     * take effect, see LoadField's docstring). Must NOT include either
     * arm's `yieldScoreAs` alias -- the server rejects that outright even
     * though the alias is otherwise freely reachable from every other
     * clause.
     *
     * @param array<string|LoadField> $fields
     *
     * @throws \ValkeyGlideException if an entry is neither a string nor a
     *         LoadField.
     */
    public function load(array $fields): self
    {
        $normalized = [];
        foreach ($fields as $field) {
            if ($field instanceof LoadField) {
                $tokens = $field->toTokens();
                $normalized[] = [
                    'field' => $tokens[0],
                    'as' => $tokens[2] ?? null,
                ];
            } elseif (is_string($field)) {
                $normalized[] = $field;
            } else {
                throw new \ValkeyGlideException('FtHybridBuilder::load: each field must be a string or a LoadField');
            }
        }
        $this->loadFields = $normalized;
        $this->loadAll = false;
        return $this;
    }

    /**
     * Request a paged reply instead of the whole result set at once.
     * See FtAggregateBuilder::withCursor() for the reply-shape and
     * cursor-routing notes, which apply identically here.
     */
    public function withCursor(?int $count = null, ?int $maxIdle = null): self
    {
        $this->withCursor = ['count' => $count, 'maxidle' => $maxIdle];
        return $this;
    }

    /** Override module timeout in milliseconds. */
    public function timeout(int $ms): self
    {
        $this->timeout = $ms;
        return $this;
    }

    /**
     * Set query parameters (key => value pairs), referenced as the `$name`
     * VSIM vector reference (see vsim()) or from an aggregate-clause expression (FILTER,
     * APPLY). Not substituted in the SEARCH arm's query text: that arm goes
     * through the same query pipeline as FT.SEARCH, where `$name`
     * substitutes only inside a KNN vector clause, which the SEARCH arm
     * does not have. A `$name` written directly into the SEARCH query is
     * either rejected outright or, for a TAG filter like `@tag:{$t}`,
     * silently matched against the literal text `$t`.
     */
    public function params(array $params): self
    {
        $this->params = $params;
        return $this;
    }

    /**
     * Convert the builder state into the arguments for ftHybrid().
     *
     * @internal Called by the C layer via ftHybrid().
     * @throws \ValkeyGlideException if required fields are missing or
     *         mutually exclusive options are combined.
     */
    public function toArray(): array
    {
        if ($this->indexName === null) {
            throw new \ValkeyGlideException('FtHybridBuilder: index name is required');
        }
        if ($this->searchQuery === null) {
            throw new \ValkeyGlideException('FtHybridBuilder: search() is required');
        }
        if ($this->vsimField === null) {
            throw new \ValkeyGlideException('FtHybridBuilder: vsim() is required');
        }
        if (
            $this->vsimFilter !== null
            && $this->vsimEfRuntime !== null
            && ($this->vsimFilter['policy'] ?? null) === 'ADHOC'
        ) {
            throw new \ValkeyGlideException(
                'FtHybridBuilder: efRuntime is not supported with filter policy=ADHOC'
            );
        }

        return [
            'index' => $this->indexName,
            'search' => [
                'query' => $this->searchQuery,
                'yieldScoreAs' => $this->searchYieldScoreAs,
            ],
            'vsim' => [
                'field' => $this->vsimField,
                'paramRef' => $this->vsimParamRef,
                'k' => $this->vsimK,
                'efRuntime' => $this->vsimEfRuntime,
                'yieldScoreAs' => $this->vsimYieldScoreAs,
                'filter' => $this->vsimFilter,
            ],
            'combine' => $this->combine,
            'loadAll' => $this->loadAll,
            'loadFields' => $this->loadFields,
            'clauseTokens' => $this->clauseTokens,
            'withCursor' => $this->withCursor,
            'timeout' => $this->timeout,
            'params' => $this->params,
        ];
    }

    protected function appendPipelineTokens(string ...$tokens): void
    {
        foreach ($tokens as $token) {
            $this->clauseTokens[] = $token;
        }
    }
}
