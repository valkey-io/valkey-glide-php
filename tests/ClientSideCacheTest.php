<?php

defined('VALKEY_GLIDE_PHP_TESTRUN') or die("Use TestValkeyGlide.php to run tests!\n");

require_once __DIR__ . "/ValkeyGlideBaseTest.php";
require_once __DIR__ . "/../ClientSideCache.php";
require_once __DIR__ . "/../ClientSideCacheBuilder.php";

use ValkeyGlide\Cache\ClientSideCache;

/**
 * Client-Side Cache Test
 * Tests client-side caching configuration, metrics, and behavior.
 */
class ClientSideCacheTest extends ValkeyGlideBaseTest
{
    /* Default cache configuration values */
    private const DEFAULT_MAX_CACHE_KB = 1;
    private const DEFAULT_ENTRY_TTL_MS = 60000;
    private const LARGE_MAX_CACHE_KB   = 1024;

    /* TTL for expiration tests (short enough to test within sleep) */
    private const SHORT_TTL_MS         = 2000;
    private const TTL_EXPIRY_WAIT_SECS = 3;

    /* Value size used to force eviction in a 1 KB cache */
    private const EVICTION_VALUE_SIZE  = 250;

    /* Frequency counts for LFU eviction test */
    private const LFU_HIGH_FREQUENCY   = 5;
    private const LFU_MEDIUM_FREQUENCY = 2;

    /* Number of keys for multi-key tests */
    private const MULTI_KEY_COUNT      = 3;

    /* Invalid eviction policy value for validation test */
    private const INVALID_EVICTION_POLICY = 99;

    /* Database the select() and server-assisted tests switch to, unused by other tests */
    private const CACHE_DB = 12;
    /* Database the server-assisted flush test writes to, unused by other tests */
    private const FLUSH_DB = 11;

    /* How long to wait for a server invalidation push to arrive */
    private const INVALIDATION_WAIT_US = 2000000;
    private const INVALIDATION_POLL_US = 10000;

    public function __construct($host, $port, $auth, $tls)
    {
        parent::__construct($host, $port, $auth, $tls);
    }

    /**
     * Helper to create a connected client with client-side cache enabled.
     */
    protected function newCachedInstance(array $cacheConfig, ?int $databaseId = null): ValkeyGlide
    {
        $client = new ValkeyGlide();
        $addresses = [[
            'host' => $this->getHost(),
            'port' => $this->getPort()
        ]];

        if ($this->getTLS()) {
            $client->connect(
                addresses: $addresses,
                use_tls: true,
                advanced_config: ['tls_config' => ['use_insecure_tls' => true]],
                database_id: $databaseId,
                client_side_cache: $cacheConfig
            );
        } else {
            $client->connect(
                addresses: $addresses,
                database_id: $databaseId,
                client_side_cache: $cacheConfig
            );
        }

        if ($this->getAuth()) {
            $this->assertTrue($client->auth($this->getAuth()));
        }

        return $client;
    }

    /**
     * Helper to build a ClientSideCache config with common defaults.
     *
     * @param int $maxCacheKb     Maximum cache size in KB.
     * @param int $entryTtlMs     Entry TTL in milliseconds.
     * @param bool $enableMetrics Whether to enable metrics.
     * @param int|null $evictionPolicy Eviction policy constant, or null for default.
     * @return ClientSideCache
     */
    protected function buildCache(
        int $maxCacheKb = self::DEFAULT_MAX_CACHE_KB,
        int $entryTtlMs = self::DEFAULT_ENTRY_TTL_MS,
        bool $enableMetrics = true,
        ?int $evictionPolicy = null,
        bool $serverAssisted = false
    ): ClientSideCache {
        $builder = ClientSideCache::builder()
            ->maxCacheKb($maxCacheKb)
            ->entryTtlMs($entryTtlMs)
            ->enableMetrics($enableMetrics)
            ->serverAssisted($serverAssisted);

        if ($evictionPolicy !== null) {
            $builder->evictionPolicy($evictionPolicy);
        }

        return $builder->build();
    }

    /**
     * Assert that all metrics-dependent methods throw on the given client.
     *
     * @param ValkeyGlide $client The client to test.
     * @param string $pattern     Regex pattern to match against the exception message.
     */
    protected function assertAllMetricsThrow(ValkeyGlide $client, string $pattern): void
    {
        $metricsMethods = [
            'getCacheHitRate',
            'getCacheMissRate',
            'getCacheTotalLookups',
            'getCacheEvictions',
            'getCacheExpirations',
        ];

        foreach ($metricsMethods as $method) {
            $this->assertThrowsMatch(null, function () use ($client, $method) {
                $client->$method();
            }, $pattern);
        }
    }

    /**
     * Test basic cache hit/miss behavior with metrics tracking.
     */
    public function testBasicCacheHitWithMetrics()
    {
        $cache = $this->buildCache();
        $client = $this->newCachedInstance($cache->toArray());

        $this->assertTrue($client->set('cache_test_key', 'cache_test_value'));

        // First GET - cache miss
        $this->assertEquals('cache_test_value', $client->get('cache_test_key'));
        $this->assertEquals(1, $client->getCacheEntryCount());

        // Second and third GET - cache hits
        $this->assertEquals('cache_test_value', $client->get('cache_test_key'));
        $this->assertEquals('cache_test_value', $client->get('cache_test_key'));

        // Verify metrics: 1 miss + 2 hits = 3 total, hit rate ~66.67%
        $hitRate = $client->getCacheHitRate();
        $missRate = $client->getCacheMissRate();
        $totalLookups = $client->getCacheTotalLookups();

        $this->assertBetween($hitRate, 0.60, 0.70);
        $this->assertBetween($missRate, 0.30, 0.40);
        // Rates should sum to ~1.0
        $this->assertBetween($hitRate + $missRate, 0.99, 1.01);
        $this->assertEquals(3, $totalLookups);

        $client->close();
    }

    /**
     * Test that cache works but metrics throw when disabled.
     */
    public function testCacheWithoutMetrics()
    {
        $cache = $this->buildCache(enableMetrics: false);
        $client = $this->newCachedInstance($cache->toArray());

        $this->assertTrue($client->set('key', 'value'));
        $this->assertEquals('value', $client->get('key'));
        $this->assertEquals('value', $client->get('key'));

        // Metrics should throw
        $this->assertAllMetricsThrow($client, '/metrics/i');

        // Entry count should still work
        $this->assertEquals(1, $client->getCacheEntryCount());

        $client->close();
    }

    /**
     * Test that NIL values are not cached.
     */
    public function testCacheNilValuesNotCached()
    {
        $cache = $this->buildCache();
        $client = $this->newCachedInstance($cache->toArray());

        $this->assertFalse($client->get('nonexistent_key'));
        $this->assertEquals(0, $client->getCacheEntryCount());

        $this->assertFalse($client->get('nonexistent_key'));

        $missRate = $client->getCacheMissRate();
        $this->assertBetween($missRate, 0.99, 1.01);
        $this->assertEquals(2, $client->getCacheTotalLookups());

        $client->close();
    }

    /**
     * Test that cache entries expire after TTL.
     */
    public function testCacheTtlExpiration()
    {
        $cache = $this->buildCache(entryTtlMs: self::SHORT_TTL_MS);
        $client = $this->newCachedInstance($cache->toArray());

        $this->assertTrue($client->set('ttl_key', 'ttl_value'));
        $this->assertEquals('ttl_value', $client->get('ttl_key'));
        $this->assertEquals(1, $client->getCacheEntryCount());

        // Second GET - from cache
        $this->assertEquals('ttl_value', $client->get('ttl_key'));

        // Wait for TTL to expire
        sleep(self::TTL_EXPIRY_WAIT_SECS);

        // GET after expiration - should fetch from server again
        $this->assertEquals('ttl_value', $client->get('ttl_key'));

        $this->assertEquals(1, $client->getCacheExpirations());
        $this->assertEquals(3, $client->getCacheTotalLookups());

        $client->close();
    }

    /**
     * Test caching of multiple keys.
     */
    public function testCacheMultipleKeys()
    {
        $cache = $this->buildCache();
        $client = $this->newCachedInstance($cache->toArray());

        for ($i = 1; $i <= self::MULTI_KEY_COUNT; $i++) {
            $this->assertTrue($client->set("key{$i}", "value{$i}"));
        }

        // GET each key twice (miss + hit)
        for ($i = 1; $i <= self::MULTI_KEY_COUNT; $i++) {
            $this->assertEquals("value{$i}", $client->get("key{$i}"));
            $this->assertEquals("value{$i}", $client->get("key{$i}"));
        }

        $this->assertEquals(self::MULTI_KEY_COUNT, $client->getCacheEntryCount());

        // MULTI_KEY_COUNT misses + MULTI_KEY_COUNT hits = 50% hit rate
        $hitRate = $client->getCacheHitRate();
        $this->assertBetween($hitRate, 0.45, 0.55);
        $this->assertEquals(self::MULTI_KEY_COUNT * 2, $client->getCacheTotalLookups());

        $client->close();
    }

    /**
     * Test that without cache, metrics are not available.
     */
    public function testNoCacheMetrics()
    {
        $client = $this->newInstance();

        $this->assertTrue($client->set('key', 'value'));
        $this->assertEquals('value', $client->get('key'));

        // All metrics (including entry count) should throw when cache is not configured
        $this->assertAllMetricsThrow($client, '/not enabled/i');

        $this->assertThrowsMatch(null, function () use ($client) {
            $client->getCacheEntryCount();
        }, '/not enabled/i');

        $client->close();
    }

    /**
     * Test LRU eviction policy.
     */
    public function testCacheEvictionPolicyLru()
    {
        $cache = $this->buildCache(evictionPolicy: ClientSideCache::EVICTION_LRU);
        $client = $this->newCachedInstance($cache->toArray());

        $value = str_repeat('x', self::EVICTION_VALUE_SIZE);

        for ($i = 1; $i <= self::MULTI_KEY_COUNT; $i++) {
            $this->assertTrue($client->set("lru_key{$i}", $value));
            $this->assertEquals($value, $client->get("lru_key{$i}"));
        }

        $this->assertEquals(self::MULTI_KEY_COUNT, $client->getCacheEntryCount());

        // Access key1 to make it recently used
        $this->assertEquals($value, $client->get('lru_key1'));

        // Add 2 more keys - should evict key2 and key3
        for ($i = 4; $i <= 5; $i++) {
            $this->assertTrue($client->set("lru_key{$i}", $value));
            $this->assertEquals($value, $client->get("lru_key{$i}"));
        }

        $this->assertEquals(2, $client->getCacheEvictions());

        $client->close();
    }

    /**
     * Test LFU eviction policy.
     */
    public function testCacheEvictionPolicyLfu()
    {
        $cache = $this->buildCache(evictionPolicy: ClientSideCache::EVICTION_LFU);
        $client = $this->newCachedInstance($cache->toArray());

        $value = str_repeat('x', self::EVICTION_VALUE_SIZE);

        // key1: high frequency
        $this->assertTrue($client->set('key1', $value));
        for ($j = 0; $j < self::LFU_HIGH_FREQUENCY; $j++) {
            $this->assertEquals($value, $client->get('key1'));
        }

        // key2: medium frequency
        $this->assertTrue($client->set('key2', $value));
        for ($j = 0; $j < self::LFU_MEDIUM_FREQUENCY; $j++) {
            $this->assertEquals($value, $client->get('key2'));
        }

        // key3: low frequency
        $this->assertTrue($client->set('key3', $value));
        $this->assertEquals($value, $client->get('key3'));

        $this->assertEquals(self::MULTI_KEY_COUNT, $client->getCacheEntryCount());

        // key4 should trigger eviction of key3 (lowest frequency)
        $this->assertTrue($client->set('key4', $value));
        $this->assertEquals($value, $client->get('key4'));

        $this->assertEquals(self::MULTI_KEY_COUNT, $client->getCacheEntryCount());
        $this->assertEquals(1, $client->getCacheEvictions());

        $client->close();
    }

    /**
     * Test the ClientSideCache builder validation.
     */
    public function testBuilderValidation()
    {
        // maxCacheKb must be positive
        $this->assertThrowsMatch(null, function () {
            ClientSideCache::builder()->maxCacheKb(0)->build();
        });

        // entryTtlMs must be non-negative
        $this->assertThrowsMatch(null, function () {
            ClientSideCache::builder()->maxCacheKb(self::DEFAULT_MAX_CACHE_KB)->entryTtlMs(-1)->build();
        });

        // entryTtlMs is required
        $this->assertThrowsMatch(null, function () {
            ClientSideCache::builder()->maxCacheKb(self::DEFAULT_MAX_CACHE_KB)->build();
        });

        // maxCacheKb is required
        $this->assertThrowsMatch(null, function () {
            ClientSideCache::builder()->entryTtlMs(self::DEFAULT_ENTRY_TTL_MS)->build();
        });

        // Invalid eviction policy
        $this->assertThrowsMatch(null, function () {
            ClientSideCache::builder()
                ->maxCacheKb(self::DEFAULT_MAX_CACHE_KB)
                ->entryTtlMs(self::DEFAULT_ENTRY_TTL_MS)
                ->evictionPolicy(self::INVALID_EVICTION_POLICY)
                ->build();
        });
    }

    /**
     * Test that cache IDs are unique across builder instances.
     */
    public function testUniqueCacheIds()
    {
        $cache1 = $this->buildCache();
        $cache2 = $this->buildCache();

        $id1 = $cache1->getCacheId();
        $id2 = $cache2->getCacheId();

        $this->assertNotEquals($id1, $id2);
    }

    /**
     * Test toArray() produces the expected structure.
     */
    public function testToArray()
    {
        $cache = $this->buildCache(
            maxCacheKb: self::LARGE_MAX_CACHE_KB,
            evictionPolicy: ClientSideCache::EVICTION_LFU
        );

        $arr = $cache->toArray();

        $this->assertArrayHasKey('cache_id', $arr);
        $this->assertEquals(self::LARGE_MAX_CACHE_KB, $arr['max_cache_kb']);
        $this->assertEquals(self::DEFAULT_ENTRY_TTL_MS, $arr['entry_ttl_ms']);
        $this->assertEquals(ClientSideCache::EVICTION_LFU, $arr['eviction_policy']);
        $this->assertTrue($arr['enable_metrics']);
        $this->assertFalse($arr['server_assisted']);

        $this->assertTrue($this->buildCache(serverAssisted: true)->toArray()['server_assisted']);
    }

    /**
     * Wait until $client's cache holds $expected entries, or the wait runs out.
     */
    protected function waitForCacheEntryCount(ValkeyGlide $client, int $expected): int
    {
        $waited = 0;
        while (($count = $client->getCacheEntryCount()) !== $expected && $waited < self::INVALIDATION_WAIT_US) {
            usleep(self::INVALIDATION_POLL_US);
            $waited += self::INVALIDATION_POLL_US;
        }
        return $count;
    }

    /**
     * GET each key until all of them are cached, or the wait runs out, and
     * return the number of cached entries. With BCAST tracking the SET that
     * stored a key also invalidates it, and when that push arrives after the
     * GET it cancels the GET's cache fill, so a single GET may not cache.
     *
     * @param array<string, string> $values Expected value for each key.
     */
    protected function fillCache(ValkeyGlide $client, array $values): int
    {
        $waited = 0;
        do {
            foreach ($values as $key => $value) {
                $this->assertEquals($value, $client->get($key));
            }
            $count = $client->getCacheEntryCount();
            if ($count === count($values)) {
                break;
            }
            usleep(self::INVALIDATION_POLL_US);
            $waited += self::INVALIDATION_POLL_US;
        } while ($waited < self::INVALIDATION_WAIT_US);
        return $count;
    }

    /**
     * Test that a write from another client evicts the cached entry when the
     * cache is server-assisted, so the next GET returns the new value.
     */
    public function testServerAssistedInvalidation()
    {
        $key = 'csc_server_assisted_' . uniqid();
        $cache = $this->buildCache(maxCacheKb: self::LARGE_MAX_CACHE_KB, serverAssisted: true);
        $client = $this->newCachedInstance($cache->toArray());
        $writer = $this->newInstance();

        $this->assertTrue($writer->set($key, 'old'));
        $this->assertEquals(1, $this->fillCache($client, [$key => 'old']));

        $this->assertTrue($writer->set($key, 'new'));
        $this->assertEquals(0, $this->waitForCacheEntryCount($client, 0));
        $this->assertEquals('new', $client->get($key));

        $writer->del($key);
        $writer->close();
        $client->close();
    }

    /**
     * Test that without server assistance a write from another client leaves
     * the stale entry in the cache until its TTL runs out.
     */
    public function testTtlOnlyCacheKeepsStaleEntry()
    {
        $key = 'csc_ttl_only_' . uniqid();
        $cache = $this->buildCache(maxCacheKb: self::LARGE_MAX_CACHE_KB);
        $client = $this->newCachedInstance($cache->toArray());
        $writer = $this->newInstance();

        $this->assertTrue($writer->set($key, 'old'));
        $this->assertEquals('old', $client->get($key));
        $this->assertTrue($writer->set($key, 'new'));

        $this->assertEquals('old', $client->get($key));

        $writer->del($key);
        $writer->close();
        $client->close();
    }

    /**
     * Test that a write to the same key name in another database evicts the
     * cached entry: the server's tracking keyspace is not split by database.
     */
    public function testServerAssistedInvalidationIgnoresDatabase()
    {
        $key = 'csc_cross_db_' . uniqid();
        $cache = $this->buildCache(maxCacheKb: self::LARGE_MAX_CACHE_KB, serverAssisted: true);
        $client = $this->newCachedInstance($cache->toArray(), self::CACHE_DB);
        $writer = $this->newInstance();

        $this->assertTrue($client->set($key, 'cached'));
        $this->assertEquals(1, $this->fillCache($client, [$key => 'cached']));

        $this->assertTrue($writer->select(0));
        $this->assertTrue($writer->set($key, 'other database'));
        $this->assertEquals(0, $this->waitForCacheEntryCount($client, 0));
        $this->assertEquals('cached', $client->get($key));

        $writer->del($key);
        $client->del($key);
        $writer->close();
        $client->close();
    }

    /**
     * Test that flushing any database empties the whole cache.
     */
    public function testServerAssistedFlushEmptiesCache()
    {
        $prefix = 'csc_flush_' . uniqid();
        $cache = $this->buildCache(maxCacheKb: self::LARGE_MAX_CACHE_KB, serverAssisted: true);
        $client = $this->newCachedInstance($cache->toArray(), self::CACHE_DB);
        $writer = $this->newInstance();

        $values = [];
        for ($i = 0; $i < self::MULTI_KEY_COUNT; $i++) {
            $this->assertTrue($client->set("$prefix:$i", "value$i"));
            $values["$prefix:$i"] = "value$i";
        }
        $this->assertEquals(self::MULTI_KEY_COUNT, $this->fillCache($client, $values));

        $this->assertTrue($writer->select(self::FLUSH_DB));
        $this->assertTrue($writer->flushDB());
        $this->assertEquals(0, $this->waitForCacheEntryCount($client, 0));

        for ($i = 0; $i < self::MULTI_KEY_COUNT; $i++) {
            $client->del("$prefix:$i");
        }
        $writer->close();
        $client->close();
    }

    /**
     * Test that RESET, HELLO 2 and CLIENT TRACKING are refused on a
     * server-assisted client, and that invalidation keeps working after them.
     */
    public function testServerAssistedRefusesTrackingChanges()
    {
        $key = 'csc_refuse_' . uniqid();
        $cache = $this->buildCache(maxCacheKb: self::LARGE_MAX_CACHE_KB, serverAssisted: true);
        $client = $this->newCachedInstance($cache->toArray());
        $writer = $this->newInstance();

        $refused = [
            'reset()' => fn () => $client->reset(),
            'HELLO 2' => fn () => $client->rawcommand('HELLO', '2'),
            'HELLO 2 as an int' => fn () => $client->rawcommand('HELLO', 2),
            'CLIENT TRACKING OFF' => fn () => $client->rawcommand('CLIENT', 'TRACKING', 'OFF'),
            'client tracking off' => fn () => $client->rawcommand('client', 'tracking', 'off'),
        ];
        foreach ($refused as $call) {
            $client->clearLastError();
            $this->assertFalse($call());
            $this->assertStringContains('server-assisted', (string) $client->getLastError());
        }

        /* HELLO 3 keeps RESP3 and tracking, so it is allowed */
        $this->assertIsArray($client->rawcommand('HELLO', '3'));

        $this->assertTrue($writer->set($key, 'old'));
        $this->assertEquals(1, $this->fillCache($client, [$key => 'old']));
        $this->assertTrue($writer->set($key, 'new'));
        $this->assertEquals(0, $this->waitForCacheEntryCount($client, 0));
        $this->assertEquals('new', $client->get($key));

        $writer->del($key);
        $writer->close();
        $client->close();
    }

    /**
     * Test that a client without server assistance can still run RESET.
     */
    public function testTtlOnlyCacheAllowsReset()
    {
        $cache = $this->buildCache();
        $client = $this->newCachedInstance($cache->toArray());

        $this->assertTrue($client->reset());

        $client->close();
    }

    /**
     * Connect a persistent client with the given cache configuration and run a
     * GET, then release the client for reuse. Returns the change in the
     * persistent_clients_reused counter.
     */
    protected function persistentCachedClientReuses(array $cacheConfig, ?callable $use = null): int
    {
        $before = $this->valkey_glide->getStatistics()['persistent_clients_reused'];
        $client = new ValkeyGlide();
        $client->connect(...$this->cachedConnectArguments($cacheConfig, 'client_side_cache_' . self::class));
        $client->get('csc_persistent_key');
        if ($use !== null) {
            $use($client);
        }
        $client = null;

        return $this->valkey_glide->getStatistics()['persistent_clients_reused'] - $before;
    }

    /**
     * Arguments for connect() with the test's address, credentials and TLS
     * settings and the given cache configuration, persistent if $persistentId
     * is given.
     */
    protected function cachedConnectArguments(array $cacheConfig, ?string $persistentId = null): array
    {
        $credentials = null;
        if ($this->getAuth()) {
            $this->getAuthParts($user, $pass);
            $credentials = ['password' => $pass];
            if ($user) {
                $credentials['username'] = $user;
            }
        }
        $arguments = [
            'addresses' => [['host' => $this->getHost(), 'port' => $this->getPort()]],
            'credentials' => $credentials,
            'client_side_cache' => $cacheConfig,
        ];
        if ($persistentId !== null) {
            $arguments['persistent_id'] = $persistentId;
        }
        if ($this->getTLS()) {
            $arguments['use_tls'] = true;
            $arguments['advanced_config'] = ['tls_config' => ['use_insecure_tls' => true]];
        }
        return $arguments;
    }

    /**
     * Test that a persistent client is reused when each request builds its own
     * ClientSideCache, which gets a new random cache ID, and not when the cache
     * settings change.
     */
    public function testPersistentClientReusedAcrossCacheBuilds()
    {
        $kb = self::LARGE_MAX_CACHE_KB + 1;
        $this->persistentCachedClientReuses($this->buildCache(maxCacheKb: $kb)->toArray());
        $this->assertEquals(1, $this->persistentCachedClientReuses($this->buildCache(maxCacheKb: $kb)->toArray()));

        $this->assertEquals(0, $this->persistentCachedClientReuses($this->buildCache(maxCacheKb: $kb + 1)->toArray()));
    }

    /**
     * Test that a persistent client with a cache that called select() is not
     * kept: its cache holds entries read from the other database, which the
     * next request would read.
     */
    public function testPersistentCachedClientNotKeptAfterSelect()
    {
        $key = 'csc_persistent_select_' . uniqid();
        $writer = $this->newInstance();
        $this->assertTrue($writer->set($key, 'configured database'));
        $this->assertTrue($writer->select(self::CACHE_DB));
        $this->assertTrue($writer->set($key, 'selected database'));

        $kb = self::LARGE_MAX_CACHE_KB + 3;
        $this->persistentCachedClientReuses(
            $this->buildCache(maxCacheKb: $kb)->toArray(),
            function (ValkeyGlide $client) use ($key) {
                $this->assertTrue($client->select(self::CACHE_DB));
                $this->assertEquals('selected database', $client->get($key));
            }
        );

        $read = null;
        $this->assertEquals(0, $this->persistentCachedClientReuses(
            $this->buildCache(maxCacheKb: $kb)->toArray(),
            function (ValkeyGlide $client) use ($key, &$read) {
                $read = $client->get($key);
            }
        ));
        $this->assertEquals('configured database', $read);

        $writer->del($key);
        $this->assertTrue($writer->select(0));
        $writer->del($key);
        $writer->close();
    }

    /**
     * Connect a persistent client as the given ACL user with the given cache
     * configuration, GET $key, then release the client for reuse. Sets $value
     * to the GET result, or to 'denied' if the server refused it. Returns the
     * change in the persistent_clients_reused counter.
     */
    protected function persistentCachedReadAs(
        array $cacheConfig,
        string $user,
        string $pass,
        string $key,
        mixed &$value
    ): int {
        $before = $this->valkey_glide->getStatistics()['persistent_clients_reused'];
        $client = $this->connectCachedAs($cacheConfig, $user, $pass);
        try {
            $value = $client->get($key);
        } catch (ValkeyGlideException $e) {
            $value = 'denied';
        }
        $client = null;

        return $this->valkey_glide->getStatistics()['persistent_clients_reused'] - $before;
    }

    /**
     * Connect a client as the given ACL user with the given cache configuration,
     * persistent unless $persistent is false.
     */
    protected function connectCachedAs(
        array $cacheConfig,
        string $user,
        string $pass,
        bool $persistent = true
    ): ValkeyGlide {
        $arguments = [
            'addresses' => [['host' => $this->getHost(), 'port' => $this->getPort()]],
            'credentials' => ['username' => $user, 'password' => $pass],
            'client_side_cache' => $cacheConfig,
        ];
        if ($persistent) {
            $arguments['persistent_id'] = 'client_side_cache_acl_' . self::class;
        }
        if ($this->getTLS()) {
            $arguments['use_tls'] = true;
            $arguments['advanced_config'] = ['tls_config' => ['use_insecure_tls' => true]];
        }

        $client = new ValkeyGlide();
        $client->connect(...$arguments);
        return $client;
    }

    /**
     * Run $test with two ACL users: the first can read keys starting with
     * $key, the second can't.
     */
    protected function withTwoCacheUsers(callable $test): void
    {
        $suffix = uniqid();
        $key = 'csc_acl_' . $suffix;
        $userA = 'csc_a_' . $suffix;
        $userB = 'csc_b_' . $suffix;
        $this->valkey_glide->rawcommand('ACL', 'SETUSER', $userA, 'on', '>pass_a', "~$key*", '+@all');
        $this->valkey_glide->rawcommand('ACL', 'SETUSER', $userB, 'on', '>pass_b', '~csc_other_*', '+@all');
        try {
            $this->assertTrue($this->valkey_glide->set($key, 'user A data'));
            $test($key, $userA, $userB);
        } finally {
            $this->valkey_glide->del($key);
            $this->valkey_glide->rawcommand('ACL', 'DELUSER', $userA, $userB);
        }
    }

    /**
     * Test that persistent clients with different ACL users that used one
     * cache are not kept: a later request with its own cache would reuse them
     * and read the other user's values from the shared cache.
     */
    public function testPersistentClientsSharingCacheNotKept()
    {
        $this->withTwoCacheUsers(function (string $key, string $userA, string $userB) {
            $kb = self::LARGE_MAX_CACHE_KB + 5;
            $shared = $this->buildCache(maxCacheKb: $kb, entryTtlMs: 0)->toArray();
            $this->persistentCachedReadAs($shared, $userA, 'pass_a', $key, $value);
            $this->assertEquals('user A data', $value);
            $this->persistentCachedReadAs($shared, $userB, 'pass_b', $key, $value);

            /* The first request gets a new client, which the second reuses */
            foreach ([0, 1] as $reused) {
                $this->assertEquals($reused, $this->persistentCachedReadAs(
                    $this->buildCache(maxCacheKb: $kb, entryTtlMs: 0)->toArray(),
                    $userB,
                    'pass_b',
                    $key,
                    $value
                ));
                $this->assertFalse($value);
            }
        });
    }

    /**
     * Test that a kept client is closed when a client with another ACL user
     * uses its cache ID: the new client would share its cache.
     */
    public function testKeptClientClosedWhenItsCacheIdIsReused()
    {
        $this->withTwoCacheUsers(function (string $key, string $userA, string $userB) {
            $fixed = $this->buildCache(maxCacheKb: self::LARGE_MAX_CACHE_KB + 6, entryTtlMs: 0)->toArray();
            $fixed['cache_id'] = 'csc_fixed_' . uniqid();
            $this->persistentCachedReadAs($fixed, $userA, 'pass_a', $key, $value);
            $this->assertEquals('user A data', $value);

            $this->assertEquals(0, $this->persistentCachedReadAs($fixed, $userB, 'pass_b', $key, $value));
            $this->assertFalse($value);
            $this->assertEquals(0, $this->persistentCachedReadAs($fixed, $userB, 'pass_b', $key, $value));
            $this->assertFalse($value);
        });
    }

    /**
     * Test that persistent clients with different ACL users that share one
     * cache while both are open are not kept.
     */
    public function testPersistentClientsSharingCacheWhileOpenNotKept()
    {
        $this->withTwoCacheUsers(function (string $key, string $userA, string $userB) {
            $kb = self::LARGE_MAX_CACHE_KB + 7;
            $shared = $this->buildCache(maxCacheKb: $kb, entryTtlMs: 0)->toArray();
            $a = $this->connectCachedAs($shared, $userA, 'pass_a');
            $this->assertEquals('user A data', $a->get($key));
            $b = $this->connectCachedAs($shared, $userB, 'pass_b');
            $b->get($key);
            $a = null;
            $b = null;

            $fresh = fn() => $this->buildCache(maxCacheKb: $kb, entryTtlMs: 0)->toArray();
            $this->assertEquals(0, $this->persistentCachedReadAs($fresh(), $userB, 'pass_b', $key, $value));
            $this->assertFalse($value);
            $this->assertEquals(0, $this->persistentCachedReadAs($fresh(), $userA, 'pass_a', $key, $value));
            $this->assertEquals('user A data', $value);
        });
    }

    /**
     * Test that a kept client is closed when a client that is not persistent,
     * with another ACL user, uses its cache ID.
     */
    public function testKeptClientClosedWhenUnkeptClientUsesItsCacheId()
    {
        $this->withTwoCacheUsers(function (string $key, string $userA, string $userB) {
            $fixed = $this->buildCache(maxCacheKb: self::LARGE_MAX_CACHE_KB + 8, entryTtlMs: 0)->toArray();
            $fixed['cache_id'] = 'csc_fixed_' . uniqid();
            $this->persistentCachedReadAs($fixed, $userA, 'pass_a', $key, $value);
            $this->assertEquals('user A data', $value);

            $b = $this->connectCachedAs($fixed, $userB, 'pass_b', false);
            $this->assertFalse($b->get($key));
            $b->close();

            $this->assertEquals(0, $this->persistentCachedReadAs($fixed, $userA, 'pass_a', $key, $value));
            $this->assertEquals('user A data', $value);
        });
    }

    /**
     * Test that a persistent client is not kept when another client with the
     * same configuration and cache changed database, with select() or a raw
     * SELECT: the shared cache holds the other database's values.
     */
    public function testPersistentClientNotKeptAfterSiblingSelect()
    {
        $key = 'csc_sibling_select_' . uniqid();
        $writer = $this->newInstance();
        $this->assertTrue($writer->set($key, 'configured database'));
        $this->assertTrue($writer->select(self::CACHE_DB));
        $this->assertTrue($writer->set($key, 'selected database'));

        $selects = [
            'select' => fn(ValkeyGlide $c) => $c->select(self::CACHE_DB),
            'rawcommand' => fn(ValkeyGlide $c) => $c->rawcommand('SELECT', (string) self::CACHE_DB),
        ];
        foreach ($selects as $name => $select) {
            $kb = self::LARGE_MAX_CACHE_KB + ($name === 'select' ? 9 : 10);
            $shared = $this->buildCache(maxCacheKb: $kb, entryTtlMs: 0)->toArray();
            /* Same configuration as the kept client, so only the database change marks the cache */
            $sibling = new ValkeyGlide();
            $sibling->connect(...$this->cachedConnectArguments($shared));
            $this->persistentCachedClientReuses($shared, function (ValkeyGlide $client) use ($sibling, $select, $key) {
                $this->assertTrue($select($sibling));
                $this->assertEquals('selected database', $sibling->get($key));
            });
            $sibling->close();

            $read = null;
            $this->assertEquals(0, $this->persistentCachedClientReuses(
                $this->buildCache(maxCacheKb: $kb, entryTtlMs: 0)->toArray(),
                function (ValkeyGlide $client) use ($key, &$read) {
                    $read = $client->get($key);
                }
            ), $name);
            $this->assertEquals('configured database', $read, $name);
        }

        $writer->del($key);
        $this->assertTrue($writer->select(0));
        $writer->del($key);
        $writer->close();
    }
}
