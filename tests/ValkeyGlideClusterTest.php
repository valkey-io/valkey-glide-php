<?php

defined('VALKEY_GLIDE_PHP_TESTRUN') or die("Use TestValkeyGlide.php to run tests!\n");
/*
* --------------------------------------------------------------------
*                   The PHP License, version 3.01
* Copyright (c) 1999 - 2010 The PHP Group. All rights reserved.
* --------------------------------------------------------------------
*
* Redistribution and use in source and binary forms, with or without
* modification, is permitted provided that the following conditions
* are met:
*
*   1. Redistributions of source code must retain the above copyright
*      notice, this list of conditions and the following disclaimer.
*
*  2. Redistributions in binary form must reproduce the above copyright
*      notice, this list of conditions and the following disclaimer in
*      the documentation and/or other materials provided with the
*      distribution.
*
*   3. The name "PHP" must not be used to endorse or promote products
*      derived from this software without prior written permission. For
*      written permission, please contact group@php.net.
*
*   4. Products derived from this software may not be called "PHP", nor
*      may "PHP" appear in their name, without prior written permission
*      from group@php.net.  You may indicate that your software works in
*      conjunction with PHP by saying "Foo for PHP" instead of calling
*      it "PHP Foo" or "phpfoo"
*
*   5. The PHP Group may publish revised and/or new versions of the
*      license from time to time. Each version will be given a
*      distinguishing version number.
*      Once covered code has been published under a particular version
*      of the license, you may always continue to use it under the terms
*      of that version. You may also choose to use such covered code
*      under the terms of any subsequent version of the license
*      published by the PHP Group. No one other than the PHP Group has
*      the right to modify the terms applicable to covered code created
*      under this License.
*
*   6. Redistributions of any form whatsoever must retain the following
*      acknowledgment:
*      "This product includes PHP software, freely available from
*      <http://www.php.net/software/>".
*
* THIS SOFTWARE IS PROVIDED BY THE PHP DEVELOPMENT TEAM ``AS IS'' AND
* ANY EXPRESSED OR IMPLIED WARRANTIES, INCLUDING, BUT NOT LIMITED TO,
* THE IMPLIED WARRANTIES OF MERCHANTABILITY AND FITNESS FOR A
* PARTICULAR PURPOSE ARE DISCLAIMED.  IN NO EVENT SHALL THE PHP
* DEVELOPMENT TEAM OR ITS CONTRIBUTORS BE LIABLE FOR ANY DIRECT,
* INDIRECT, INCIDENTAL, SPECIAL, EXEMPLARY, OR CONSEQUENTIAL DAMAGES
* (INCLUDING, BUT NOT LIMITED TO, PROCUREMENT OF SUBSTITUTE GOODS OR
* SERVICES; LOSS OF USE, DATA, OR PROFITS; OR BUSINESS INTERRUPTION)
* HOWEVER CAUSED AND ON ANY THEORY OF LIABILITY, WHETHER IN CONTRACT,
* STRICT LIABILITY, OR TORT (INCLUDING NEGLIGENCE OR OTHERWISE)
* ARISING IN ANY WAY OUT OF THE USE OF THIS SOFTWARE, EVEN IF ADVISED
* OF THE POSSIBILITY OF SUCH DAMAGE.
*
* --------------------------------------------------------------------
*
* This software consists of voluntary contributions made by many
* individuals on behalf of the PHP Group.
*
* The PHP Group can be contacted via Email at group@php.net.
*
* For more information on the PHP Group and the PHP project,
* please see <http://www.php.net>.
*
* PHP includes the Zend Engine, freely available at
* <http://www.zend.com>.
*/

require_once __DIR__ . "/ValkeyGlideTest.php";
require_once __DIR__ . '/TestConstants.php';
require_once __DIR__ . "/ValkeyGlideClusterClientTrait.php";

/**
 * Most ValkeyGlideCluster tests should work the same as the standard ValkeyGlide object
 * so we only override specific functions where the prototype is different or
 * where we're validating specific cluster mechanisms
 */
class ValkeyGlideClusterTest extends ValkeyGlideTest
{
    use ValkeyGlideClusterClientTrait;

    private array $valkey_glide_types = [
        ValkeyGlide::VALKEY_GLIDE_STRING,
        ValkeyGlide::VALKEY_GLIDE_SET,
        ValkeyGlide::VALKEY_GLIDE_LIST,
        ValkeyGlide::VALKEY_GLIDE_ZSET,
        ValkeyGlide::VALKEY_GLIDE_HASH
    ];


    private static bool $debug_logged = false;
    private static bool $version_logged = false;

    protected static array $seeds = [];
    private static string $seed_source = '';

    /* Tests we'll skip all together in the context of ValkeyGlideCluster.  The
     * ValkeyGlideCluster class doesn't implement specialized (non-redis) commands
     * such as sortAsc, or sortDesc and other commands such as SELECT are
     * simply invalid in ValkeyGlide Cluster */
    public function testPipelinePublish()
    {
        $this->markTestSkipped();
    }
    public function testSortAsc()
    {
        $this->markTestSkipped();
    }
    public function testSortDesc()
    {
        $this->markTestSkipped();
    }
    public function testWait()
    {
        $this->markTestSkipped();
    }

    public function testReplicaofAndReplicaofNoOne()
    {
        $this->markTestSkipped('REPLICAOF not supported in cluster mode');
    }

    public function testReplicaofWithReplyLiteral()
    {
        $this->markTestSkipped('REPLICAOF not supported in cluster mode');
    }

    public function testFailoverNoReplicasReturnsFalse()
    {
        $this->markTestSkipped('FAILOVER not supported in cluster mode');
    }

    public function testFailoverNoReplicasWithReplyLiteral()
    {
        $this->markTestSkipped('FAILOVER not supported in cluster mode');
    }

    public function testFailoverAbortNoFailoverInProgress()
    {
        $this->markTestSkipped('FAILOVER not supported in cluster mode');
    }

    public function testFailoverSucceeds()
    {
        $this->markTestSkipped('FAILOVER not supported in cluster mode');
    }

    public function testRefreshTopologyFromInitialNodesIgnoredInStandalone()
    {
        $this->markTestSkipped('Standalone client only');
    }

    public function testSelect()
    {
        $this->assertFalse(@$this->valkey_glide->select(-1));
        $this->assertTrue($this->valkey_glide->select(0));
    }

    public function testMove()
    {
        // Basic MOVE method availability test
        $key = '{key}test_move_' . uniqid();
        $this->valkey_glide->set($key, 'test_value');

        // MOVE should return boolean (may be false if multi-database not supported)
        $result = $this->valkey_glide->move($key, 1);
        $this->assertIsBool($result);

        // Clean up
        $this->valkey_glide->del($key);
    }

    public function testReconnectSelect()
    {
        $this->markTestSkipped();
    }

    /* These 'directed node' commands work differently in ValkeyGlideCluster:
       they take a routing configuration as the first argument. */
    public function testConfig()
    {
        /* CONFIG GET against a single node returns a flat associative array */
        $cfg = $this->valkey_glide->config('randomNode', 'GET', 'timeout');
        $this->assertArrayKey($cfg, 'timeout');
        $sec = $cfg['timeout'];

        /* CONFIG SET routed to all nodes, verified via a single-node GET.
           Restore the original value in a finally block so a mid-test failure
           does not leave the cluster with a modified timeout. */
        try {
            $this->assertTrue($this->valkey_glide->config('allNodes', 'SET', 'timeout', $sec + 30));
            $cfg = $this->valkey_glide->config('randomNode', 'GET', 'timeout');
            $this->assertArrayKey($cfg, 'timeout', function ($v) use ($sec) {
                return $v == $sec + 30;
            });
        } finally {
            $this->assertTrue($this->valkey_glide->config('allNodes', 'SET', 'timeout', $sec));
        }
        $cfg = $this->valkey_glide->config('randomNode', 'GET', 'timeout');
        $this->assertArrayKey($cfg, 'timeout', function ($v) use ($sec) {
            return $v == $sec;
        });

        /* CONFIG GET with a wildcard pattern */
        $files = $this->valkey_glide->config('randomNode', 'GET', '*file');
        $this->assertTrue(is_array($files) && isset($files['pidfile']) && isset($files['logfile']));

        /* CONFIG GET routed to multiple nodes returns a per-node map:
           { node_address => { parameter => value } } */
        $multi = $this->valkey_glide->config('allPrimaries', 'GET', 'maxclients');
        $this->assertIsArray($multi);
        $this->assertGT(0, count($multi));
        foreach ($multi as $nodeAddress => $nodeConfig) {
            $this->assertIsString($nodeAddress);
            $this->assertStringContains(':', $nodeAddress);
            $this->assertArrayKey($nodeConfig, 'maxclients');
        }

        /* CONFIG RESETSTAT routed to all primaries */
        $this->assertTrue($this->valkey_glide->config('allPrimaries', 'RESETSTAT'));

        /* CONFIG REWRITE.  We don't care if it actually succeeds (it fails when the
           server was started without a config file), only that it be attempted and
           return a boolean. */
        $res = $this->valkey_glide->config('allPrimaries', 'REWRITE');
        $this->assertIsBool($res);

        /* Ensure invalid operations and malformed calls are rejected */
        foreach (['notacommand', 'get', 'set'] as $cmd) {
            $this->assertFalse(@$this->valkey_glide->config('randomNode', $cmd));
        }
        $this->assertFalse(@$this->valkey_glide->config('allNodes', 'set', 'foo'));

        if (! $this->minVersionCheck('7.0.0')) {
            return;
        }

        /* Multiple-parameter CONFIG GET (server 7.0+) against a single node */
        $settings = $this->valkey_glide->config(
            'randomNode',
            'get',
            ['timeout', 'databases', 'set-max-intset-entries']
        );
        $this->assertTrue(is_array($settings) && isset($settings['timeout']) &&
                          isset($settings['databases']) && isset($settings['set-max-intset-entries']));

        if (! is_array($settings) || ! isset($settings['timeout']) || ! isset($settings['set-max-intset-entries'])) {
            return;
        }

        list($timeout, $max_intset) = [$settings['timeout'], $settings['set-max-intset-entries']];

        $original = ['timeout' => $timeout, 'set-max-intset-entries' => $max_intset];
        $modified = ['timeout' => $timeout + 30, 'set-max-intset-entries' => $max_intset + 128];

        /* Multiple-parameter CONFIG SET (server 7.0+) routed to all nodes.
           Always restore the original values via a finally block. */
        try {
            $this->assertTrue($this->valkey_glide->config('allNodes', 'set', $modified));
            $vals = $this->valkey_glide->config('randomNode', 'get', array_keys($modified));
            $this->assertEqualsWeak($vals, $modified, true);
        } finally {
            $this->assertTrue($this->valkey_glide->config('allNodes', 'set', $original));
        }
        $vals = $this->valkey_glide->config('randomNode', 'get', array_keys($original));
        $this->assertEqualsWeak($vals, $original, true);

        /* Make sure malformed multiple get/set calls are caught */
        $this->assertFalse(@$this->valkey_glide->config('randomNode', 'get', []));
        $this->assertFalse(@$this->valkey_glide->config('allNodes', 'set', []));
        $this->assertFalse(@$this->valkey_glide->config('allNodes', 'set', [0, 1, 2]));
    }

    public function testFlushDB()
    {
        $key = "key:0";
        $this->assertTrue($this->valkey_glide->flushdb($key));
        $this->assertTrue($this->valkey_glide->flushdb($key, null));
        $this->assertTrue($this->valkey_glide->flushdb($key, false));
        $this->assertTrue($this->valkey_glide->flushdb($key, true));
    }

    /* _masters() lists the primaries as [host, port] pairs that work as routes, as in PHPRedis (#525) */
    public function testMasters()
    {
        $masters = $this->valkey_glide->_masters();
        $this->assertIsArray($masters);

        // The primaries CLUSTER NODES lists, as "host:port"
        $expected = [];
        foreach (explode("\n", $this->valkey_glide->rawcommand('randomNode', 'CLUSTER', 'NODES')) as $line) {
            $fields = explode(' ', $line);
            if (count($fields) > 7 && strpos($fields[2], 'master') !== false && strpos($fields[2], 'fail') === false) {
                $expected[] = explode('@', $fields[1])[0];
            }
        }
        $this->assertGT(0, count($expected));

        $actual = [];
        foreach ($masters as $master) {
            $this->assertTrue(is_array($master) && array_keys($master) === [0, 1]);
            $this->assertIsString($master[0]);
            $this->assertIsInt($master[1]);
            $actual[] = "{$master[0]}:{$master[1]}";
        }
        $this->assertEqualsCanonicalizing($expected, $actual);

        // Ordered by host, then port
        $sorted = $masters;
        usort($sorted, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $this->assertEquals($sorted, $masters);

        // Each pair routes to its own primary, as a routeByAddress array does
        $ids = [];
        foreach ($masters as [$host, $port]) {
            $this->assertEquals(['master'], array_slice($this->valkey_glide->rawcommand([$host, $port], 'ROLE'), 0, 1));
            $id = $this->valkey_glide->rawcommand([$host, $port], 'CLUSTER', 'MYID');
            $this->assertEquals(
                $id,
                $this->valkey_glide->rawcommand(['type' => 'routeByAddress', 'host' => $host, 'port' => $port], 'CLUSTER', 'MYID')
            );
            $ids[] = $id;
            $this->assertIsInt($this->valkey_glide->dbSize([$host, $port]));
            $this->assertTrue($this->valkey_glide->ping([$host, $port]));
            $this->assertIsArray($this->valkey_glide->info([$host, $port], 'server'));
        }
        $this->assertCount(count($masters), array_unique($ids));

        // Laravel's PhpRedisClusterConnection::flushdb() loop
        for ($i = 0; $i < 20; $i++) {
            $this->valkey_glide->set("masters:$i", 'v');
        }
        foreach ($this->valkey_glide->_masters() as $master) {
            $this->assertTrue($this->valkey_glide->flushDB($master));
        }
        $this->assertEquals(0, $this->valkey_glide->dbSize('allPrimaries'));
        for ($i = 0; $i < 20; $i++) {
            $this->valkey_glide->set("masters:$i", 'v');
        }
        foreach ($this->valkey_glide->_masters() as $master) {
            $this->assertTrue($this->valkey_glide->rawcommand($master, 'flushdb', 'async'));
        }
        $this->assertEquals(0, $this->valkey_glide->dbSize('allPrimaries'));

        // Elements held by reference work too
        [$refHost, $refPort] = $masters[0];
        $this->assertTrue($this->valkey_glide->ping([&$refHost, &$refPort]));
        $this->assertTrue($this->valkey_glide->ping(['type' => 'routeByAddress', 'host' => &$refHost, 'port' => &$refPort]));

        // An unknown node fails
        $this->assertFalse(@$this->valkey_glide->dbSize(['127.0.0.1', 1]));

        // OPT_PREFIX does not change the addresses, and a batch does not queue the request
        $this->valkey_glide->setOption(ValkeyGlide::OPT_PREFIX, 'masters:');
        try {
            $this->assertEquals($masters, $this->valkey_glide->_masters());
        } finally {
            $this->valkey_glide->setOption(ValkeyGlide::OPT_PREFIX, '');
        }
        foreach ([ValkeyGlide::MULTI, ValkeyGlide::PIPELINE] as $mode) {
            $this->valkey_glide->multi($mode);
            $this->assertEquals($masters, $this->valkey_glide->_masters());
            $this->valkey_glide->discard();
        }

        $client = $this->newInstance();
        $client->close();
        $this->assertFalse(@$client->_masters());
    }

    /* A [host, port] route needs an int port in 1..65535, and a refused one sets getLastError() */
    public function testNodeRoutePairPort()
    {
        [$host, $port] = $this->valkey_glide->_masters()[0];
        $error = 'Invalid route: port must be an integer between 1 and 65535';

        // 4294967296 + $port is $port when cut to 32 bits
        foreach ([4294967296 + $port, 65536, 0, -1, PHP_INT_MIN, (string) $port, (float) $port, null] as $bad) {
            $this->valkey_glide->clearLastError();
            $this->assertFalse(@$this->valkey_glide->dbSize([$host, $bad]));
            $this->assertEquals($error, $this->valkey_glide->getLastError());
        }

        // The host would be cut at a NUL byte
        foreach ([["$host\0.invalid", $port], ['type' => 'routeByAddress', 'host' => "$host\0", 'port' => $port]] as $bad) {
            $this->valkey_glide->clearLastError();
            $this->assertFalse(@$this->valkey_glide->dbSize($bad));
            $this->assertEquals('Invalid route: host must not contain a NUL byte', $this->valkey_glide->getLastError());
        }

        // An array that is no route form at all is reported too
        $this->valkey_glide->clearLastError();
        $this->assertFalse(@$this->valkey_glide->dbSize([$host]));
        $this->assertEquals('Invalid route', $this->valkey_glide->getLastError());

        $this->valkey_glide->clearLastError();
        $this->assertIsInt($this->valkey_glide->dbSize([$host, $port]));
        $this->assertNull($this->valkey_glide->getLastError());
    }

    /**
     * Test function commands: functionFlush, functionLoad, fcall, fcall_ro,
     * functionList, functionDump, functionStats, functionDelete, functionRestore
     */
    public function testFunction()
    {
        // Function commands are supported in Redis 7.0+ and all Valkey versions
        if (version_compare($this->version, '7.0') < 0) {
            $this->markTestSkipped('Function commands require Redis 7.0+ or Valkey');
        }

        $this->assertTrue($this->valkey_glide->functionFlush());

        // Use the correct Lua function syntax from Go tests
        $libName = 'mylib1c';
        $funcName = 'myfunc1c';

        // Generate function code using the working pattern with no-writes flag
        $code = "#!lua name=$libName\nredis.register_function{ function_name = '$funcName', callback = function(keys, args) return args[1] end, flags = { 'no-writes' } }";

        $this->assertEquals($libName, $this->valkey_glide->functionLoad($code, false));
        $this->assertEquals('test_value', $this->valkey_glide->fcall_ro($funcName, [], ['test_value']));

        // Test function list
        $list = $this->valkey_glide->functionList();
        $this->assertIsArray($list);
        $this->assertTrue(count($list) > 0);

        // Test function dump and restore
        $payload = $this->valkey_glide->functionDump();
        $this->assertIsString($payload);
        $this->assertTrue(!empty($payload));

        // Test function stats
        $stats = $this->valkey_glide->functionStats();
        $this->assertIsArray($stats);

        // Test replace functionality - should return false without replace flag
        $result = $this->valkey_glide->functionLoad($code, false);
        $this->assertFalse($result, 'Expected false for duplicate library load');

        // Test functionRestore after functionDelete
        $this->assertTrue($this->valkey_glide->functionDelete($libName));
        $this->assertTrue($this->valkey_glide->functionRestore($payload));

        // Test fcall_ro with read-only function (requires no-writes flag)
        $libNameRO = 'mylib_ro';
        $funcNameRO = 'myfunc_ro';
        $codeRO = "#!lua name=$libNameRO\nredis.register_function{ function_name = '$funcNameRO', callback = function(keys, args) return args[1] end, flags = { 'no-writes' } }";
        $this->assertEquals($libNameRO, $this->valkey_glide->functionLoad($codeRO, false));
        $this->assertEquals('second_test', $this->valkey_glide->fcall_ro($funcNameRO, [], ['second_test']));
    }

    public function testGenericFunctionCommand()
    {
        // Function commands are supported in Redis 7.0+ and all Valkey versions
        if (version_compare($this->version, '7.0') < 0) {
            $this->markTestSkipped('Function commands require Redis 7.0+ or Valkey');
        }

        // Test FLUSH operation
        $this->assertTrue($this->valkey_glide->function('FLUSH'));

        // Use the correct Lua function syntax (parentheses like testFunctionLoad)
        $libName = 'mylib_generic_cluster';
        $funcName = 'myfunc_generic_cluster';
        $code = "#!lua name=$libName\nredis.register_function('$funcName', function(keys, args) return args[1] end)";

        // Test LOAD operation (without replace flag to avoid parameter issue)
        $this->assertEquals($libName, $this->valkey_glide->function('LOAD', $code));

        // Test fcall - wrap in try-catch to handle read-only replica errors
        try {
            $this->assertEquals('test_value', $this->valkey_glide->fcall($funcName, [], ['test_value']));
        } catch (Exception $e) {
            // Skip if read-only replica error (case-insensitive check)
            if (stripos($e->getMessage(), 'readonly') !== false || stripos($e->getMessage(), 'ReadOnly') !== false) {
                $this->markTestSkipped('Skipping fcall test due to read-only replica: ' . $e->getMessage());
            } else {
                throw $e;
            }
        }

        // Test LIST operation
        $list = $this->valkey_glide->function('LIST');
        $this->assertIsArray($list);
        $this->assertTrue(count($list) > 0);

        // Test DUMP operation
        $payload = $this->valkey_glide->function('DUMP');
        $this->assertIsString($payload);
        $this->assertTrue(!empty($payload));

        // Test STATS operation
        $stats = $this->valkey_glide->function('STATS');
        $this->assertIsArray($stats);

        // Test DELETE operation
        $this->assertTrue($this->valkey_glide->function('DELETE', $libName));

        // Test RESTORE operation
        $this->assertTrue($this->valkey_glide->function('RESTORE', $payload));

        // Clean up
        $this->valkey_glide->function('DELETE', $libName);
    }







    /* Load our seeds on construction */
    public function __construct(string $host, ?int $port, string|array|null $auth, bool $tls)
    {
        parent::__construct($host, $port, $auth, $tls);
    }

    /* Override setUp to get info from a specific node */
    public function setUp(): void
    {
        $info           = $this->randomNodeInfo();
        $this->version  = $info['valkey_version'] ?? $info['redis_version'] ?? '0.0.0';

        $this->is_valkey = $this->detectValkey($info);

        // Debug: Show what keys are available in INFO response (only once per test suite)
        if (!self::$debug_logged) {
            echo "DEBUG: Available INFO keys: " . implode(', ', array_keys($info)) . "\n";
            if (isset($info['valkey_version'])) {
                echo "DEBUG: valkey_version found: " . $info['valkey_version'] . "\n";
            }
            if (isset($info['redis_version'])) {
                echo "DEBUG: redis_version found: " . $info['redis_version'] . "\n";
            }
            self::$debug_logged = true;
        }

        // Log server type and version for debugging (only once per test suite)
        if (!self::$version_logged) {
            $server_type = $this->is_valkey ? 'Valkey' : 'Redis';
            echo "Connected to $server_type server version: {$this->version}\n";
            self::$version_logged = true;
        }
    }

    /* Override newInstance as we want a ValkeyGlideCluster object with multi-database support */
    protected function newInstance(): ValkeyGlideCluster
    {
        return $this->newClusterInstance(0);
    }

    /* Override getPort to return cluster port */
    public function getPort(): int
    {
        return $this->getTLS() ? self::TLS_PORT_CLUSTER : self::CLUSTER_PORT;
    }

    /* Overrides for ValkeyGlideTest where the function signature is different.  This
     * is only true for a few commands, which by definition have to be directed
     * at a specific node */

    public function testPing()
    {
        for ($i = 0; $i < 20; $i++) {
            $this->assertTrue($this->valkey_glide->ping(['type' => 'primarySlotKey', 'key' => "key:$i"]));
            $this->assertEquals('BEEP', $this->valkey_glide->ping(['type' => 'primarySlotKey', 'key' => "key:$i"], 'BEEP'));
        }
    }

    public function testRandomKey()
    {
        /* Ensure some keys are present to test */
        for ($i = 0; $i < 1000; $i++) {
            if (rand(1, 2) == 1) {
                $this->valkey_glide->set("key:$i", "val:$i");
            }
        }

        for ($i = 0; $i < 1000; $i++) {
            $k = $this->valkey_glide->randomKey("key:$i");
            $this->assertEquals(1, $this->valkey_glide->exists($k));
        }
    }

    public function testEcho()
    {
        $this->assertEquals('hello', $this->valkey_glide->echo('echo1', 'hello'));
        $this->assertEquals('world', $this->valkey_glide->echo('echo2', 'world'));
        $this->assertEquals(' 0123 ', $this->valkey_glide->echo('echo3', " 0123 "));
    }

    /* Valkey 7.2 rejects every SORT GET and BY-with-pattern in cluster mode, even
     * when the pattern shares a hash tag with the key. Valkey 8.0 allows it. */
    public function testSortManyGetPatterns()
    {
        if (!$this->minVersionCheck('8.0.0')) {
            $this->markTestSkipped();
            return;
        }
        parent::testSortManyGetPatterns();
    }

    public function testSortPrefix()
    {
        $this->valkey_glide->del('some-prefix:some-item');
        $this->valkey_glide->sadd('some-prefix:some-item', 1);
        $this->valkey_glide->sadd('some-prefix:some-item', 2);
        $this->valkey_glide->sadd('some-prefix:some-item', 3);
        $this->assertEquals(['1', '2', '3'], $this->valkey_glide->sort('some-prefix:some-item'));

        // Kill our set/prefix
        $this->valkey_glide->del('some-prefix:some-item');
    }

    /* A key route is prefixed like a key, so the command reaches the node that owns the prefixed key */
    public function testPrefixRouteKey()
    {
        $raw = $this->valkey_glide;
        $p = self::KEY_PREFIX;
        $node = fn ($client, $route) => $client->rawcommand($route, 'CLUSTER', 'MYID');

        /* A key whose own slot lives on a different node than its prefixed form */
        $key = null;
        for ($i = 0; $i < 100 && $key === null; $i++) {
            if ($node($raw, "route_{$i}") !== $node($raw, "{$p}route_{$i}")) {
                $key = "route_{$i}";
            }
        }
        $this->assertNotNull($key);

        $client = $this->newPrefixedInstance();
        $expected = $node($raw, "{$p}{$key}");
        $this->assertEquals($expected, $node($client, $key));
        $this->assertEquals($expected, $node($client, ['type' => 'primarySlotKey', 'key' => $key]));
        $client->close();
    }

    /* A key route goes to the primary that owns the slot of the whole key, whatever bytes it holds (#586) */
    public function testBinaryKeyRoute()
    {
        $c = $this->valkey_glide;
        $ranges = $c->rawcommand('randomNode', 'CLUSTER', 'SLOTS');
        $owner = function ($key) use ($c, $ranges) {
            $slot = $c->rawcommand('randomNode', 'CLUSTER', 'KEYSLOT', $key);
            foreach ($ranges as $range) {
                if ($slot >= $range[0] && $slot <= $range[1]) {
                    return $range[2][2];
                }
            }
            return null;
        };

        /* A key that, with $prefix, is on a different node than the bytes before its NUL */
        $nulKey = function ($prefix) use ($owner) {
            for ($i = 0; $i < 100; $i++) {
                if ($owner("{$prefix}user\0{$i}") !== $owner("{$prefix}user")) {
                    return "user\0{$i}";
                }
            }
            return null;
        };
        $this->assertNotNull($nulKey(''));

        $keys = [$nulKey(''), "\0", "\xff", "\xff\0\xfe", "{a\0}b", '', '{a}x', '{}x', 'x{', 'x}{a}', 'a{b}c{d}', '{{a}}'];
        foreach ($keys as $key) {
            $expected = $owner($key);
            $this->assertIsString($expected);
            $this->assertEquals($expected, $c->rawcommand($key, 'CLUSTER', 'MYID'));
            $this->assertEquals($expected, $c->rawcommand(['type' => 'primarySlotKey', 'key' => $key], 'CLUSTER', 'MYID'));
        }

        /* Not KEY_PREFIX: its hash tag gives every key the same slot, which would hide a cut key */
        $prefix = 'pfx:';
        $keys[0] = $nulKey($prefix);
        $this->assertNotNull($keys[0]);
        $client = $this->newPrefixedInstance($prefix);
        foreach ($keys as $key) {
            $expected = $owner($prefix . $key);
            $this->assertEquals($expected, $client->rawcommand($key, 'CLUSTER', 'MYID'));
            $this->assertEquals($expected, $client->rawcommand(['type' => 'primarySlotKey', 'key' => $key], 'CLUSTER', 'MYID'));
        }
        $client->close();
    }

    protected function prefixUncheckedMethods(): array
    {
        return parent::prefixUncheckedMethods() + [
            'ssubscribe' => 'ValkeyGlideClusterPubSubTest::testPubSubShardPrefix',
            'sunsubscribe' => 'ValkeyGlideClusterPubSubTest::testPubSubShardPrefix',
        ];
    }

    protected function prefixKeyCalls(): array
    {
        return parent::prefixKeyCalls() + [
            'spublish' => fn ($c) => $c->spublish('channel', 'message'),
        ];
    }

    public function testDBSize()
    {
        for ($i = 0; $i < 10; $i++) {
            $key = "key:$i";
            $this->assertTrue($this->valkey_glide->flushdb($key));
            $this->valkey_glide->set($key, "val:$i");
            $this->assertEquals(1, $this->valkey_glide->dbsize($key));
        }
    }

    public function testFlushAll()
    {

        for ($i = 0; $i < 10; $i++) {
            $key = "key:$i";
            $this->assertTrue($this->valkey_glide->flushAll($key, true));
            $this->assertTrue($this->valkey_glide->flushAll($key));
            $this->assertEquals(0, $this->valkey_glide->dbsize($key));
            $this->valkey_glide->set($key, "val:$i");
            $this->assertEquals(1, $this->valkey_glide->dbsize($key));
        }
    }

    /**
     * Override for cluster - info() requires a route parameter and checks all nodes.
     * Replicas too: 'randomNode' can route BGSAVE to a replica, and a save left running
     * there makes a later 'randomNode' CANCEL succeed.
     */
    protected function isSaveInProgress(): bool
    {
        $info = $this->valkey_glide->info('allNodes', 'persistence');
        foreach ($info as $nodeInfo) {
            if (
                (isset($nodeInfo['rdb_bgsave_in_progress']) && $nodeInfo['rdb_bgsave_in_progress'] == '1')
                || (isset($nodeInfo['aof_rewrite_in_progress']) && $nodeInfo['aof_rewrite_in_progress'] == '1')
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Override for cluster - cancel pending/in-progress saves on every node.
     */
    protected function cancelBgSave(): mixed
    {
        return @$this->valkey_glide->bgSave('allNodes', 'CANCEL');
    }

    public function testBgSave()
    {
        $this->waitForSaveNotInProgress();

        $result = $this->valkey_glide->bgSave('allPrimaries');
        $this->assertIsArray($result);
        $this->assertGT(0, count($result));
        foreach ($result as $nodeAddress => $nodeResult) {
            $this->assertIsString($nodeAddress);
            $this->assertStringContains(':', $nodeAddress);
            $this->assertTrue($nodeResult);
        }

        $this->waitForSaveNotInProgress();

        $result = $this->valkey_glide->bgSave('randomNode');
        $this->assertTrue($result);
    }

    public function testBgSaveSchedule()
    {
        $this->waitForSaveNotInProgress();

        $result = $this->valkey_glide->bgSave('allPrimaries', 'SCHEDULE');
        $this->assertIsArray($result);
        $this->assertGT(0, count($result));
        foreach ($result as $nodeAddress => $nodeResult) {
            $this->assertIsString($nodeAddress);
            $this->assertStringContains(':', $nodeAddress);
            $this->assertTrue($nodeResult);
        }

        $this->waitForSaveNotInProgress();

        $result = $this->valkey_glide->bgSave('randomNode', 'SCHEDULE');
        $this->assertTrue($result);
    }

    public function testBgSaveCancel()
    {
        if (!$this->minVersionCheck('8.1.0')) {
            $this->markTestSkipped('BGSAVE CANCEL requires Valkey 8.1.0+');
            return;
        }

        // When no save is in progress, CANCEL returns false (not an array) even for
        // multi-node routes. This is because the glide-core's response aggregation
        // checks all node responses for errors before building the Map result. When
        // ALL nodes return a ServerError (no save in progress), the core collapses
        // them into a single command_error rather than returning a per-node Map.
        // This matches PHPRedis semantics where bgSave() returns false on failure.
        // A successful CANCEL (when a save IS in progress) would return an array
        // for multi-node routes since at least one node returns a success response.
        //
        // A background save left running by an earlier test (or started by the
        // engine itself) can still be in flight on some node when CANCEL runs,
        // in which case CANCEL legitimately succeeds there and the result is not
        // false. That is an inherent race rather than a failure, so wait for all
        // saves to settle and retry before asserting the "nothing to cancel" shape.
        $this->assertBgSaveCancelReturnsFalse('allPrimaries');
        $this->assertBgSaveCancelReturnsFalse('randomNode');
    }

    /**
     * Assert that CANCEL with no save in progress returns false, tolerating the
     * race where a prior save is still finishing on some cluster node.
     */
    protected function assertBgSaveCancelReturnsFalse(string $route): void
    {
        $result = false;
        $this->waitFor(
            function () use ($route, &$result) {
                $this->waitForSaveNotInProgress();
                $result = $this->valkey_glide->bgSave($route, 'CANCEL');
                return $result === false;
            },
            15,
            "BGSAVE CANCEL on '$route' did not settle to false (a save kept running)"
        );
        $this->assertFalse($result);
    }

    public function testBgSaveWithReplyLiteral()
    {
        $this->waitForSaveNotInProgress();

        $this->withOptReplyLiteralEnabled(function () {
            $result = $this->valkey_glide->bgSave('allPrimaries');
            $this->assertIsArray($result);
            foreach ($result as $nodeResult) {
                $this->assertIsString($nodeResult);
                $this->assertContains($nodeResult, $this->bgsaveResponses());
            }
        });

        $this->waitForSaveNotInProgress();

        $this->withOptReplyLiteralEnabled(function () {
            $result = $this->valkey_glide->bgSave('randomNode');
            $this->assertIsString($result);
            $this->assertContains($result, $this->bgsaveResponses());
        });

        $this->waitForSaveNotInProgress();

        $this->withOptReplyLiteralEnabled(function () {
            $result = $this->valkey_glide->bgSave('allPrimaries', 'SCHEDULE');
            $this->assertIsArray($result);
            foreach ($result as $nodeResult) {
                $this->assertIsString($nodeResult);
                $this->assertContains($nodeResult, $this->bgsaveResponses());
            }
        });

        $this->waitForSaveNotInProgress();

        $this->withOptReplyLiteralEnabled(function () {
            $result = $this->valkey_glide->bgSave('randomNode', 'SCHEDULE');
            $this->assertIsString($result);
            $this->assertContains($result, $this->bgsaveResponses());
        });

        if ($this->minVersionCheck('8.1.0')) {
            $this->waitForNoPendingSave();

            $this->withOptReplyLiteralEnabled(function () {
                $this->assertBgSaveCancelReturnsFalse('allPrimaries');
                $this->assertBgSaveCancelReturnsFalse('randomNode');
            });
        }
    }

    public function testBgSaveBatch()
    {
        if (!$this->havePipeline()) {
            $this->markTestSkipped('Pipeline not supported');
            return;
        }

        $this->waitForSaveNotInProgress();

        $this->valkey_glide->pipeline();
        $this->valkey_glide->bgSave('allPrimaries');
        $result = $this->valkey_glide->exec();
        $this->assertIsArray($result[0]);
        foreach ($result[0] as $nodeResult) {
            $this->assertTrue($nodeResult);
        }

        $this->waitForSaveNotInProgress();

        $this->valkey_glide->pipeline();
        $this->valkey_glide->bgSave('allPrimaries', 'SCHEDULE');
        $result = $this->valkey_glide->exec();
        $this->assertIsArray($result[0]);
        foreach ($result[0] as $nodeResult) {
            $this->assertTrue($nodeResult);
        }

        if ($this->minVersionCheck('8.1.0')) {
            $this->waitForNoPendingSave();

            $this->valkey_glide->pipeline();
            $this->valkey_glide->bgSave('allPrimaries', 'CANCEL');
            $result = $this->valkey_glide->exec();
            $this->assertFalse($result[0]);
        }
    }

    public function testBgRewriteAof()
    {
        $this->waitForSaveNotInProgress();

        $result = $this->valkey_glide->bgRewriteAof('allPrimaries');
        $this->assertIsArray($result);
        $this->assertGT(0, count($result));
        foreach ($result as $nodeAddress => $nodeResult) {
            $this->assertIsString($nodeAddress);
            $this->assertStringContains(':', $nodeAddress);
            $this->assertTrue($nodeResult);
        }
    }

    public function testBgRewriteAofWithRoute()
    {
        $this->waitForSaveNotInProgress();

        $result = $this->valkey_glide->bgRewriteAof('randomNode');
        $this->assertTrue($result);
    }

    public function testBgRewriteAofWithReplyLiteral()
    {
        $this->waitForSaveNotInProgress();

        $this->withOptReplyLiteralEnabled(function () {
            $result = $this->valkey_glide->bgRewriteAof('allPrimaries');
            $this->assertIsArray($result);
            foreach ($result as $nodeResult) {
                $this->assertIsString($nodeResult);
                $this->assertContains($nodeResult, $this->bgRewriteAofResponses());
            }
        });

        $this->waitForSaveNotInProgress();

        $this->withOptReplyLiteralEnabled(function () {
            $result = $this->valkey_glide->bgRewriteAof('randomNode');
            $this->assertIsString($result);
            $this->assertContains($result, $this->bgRewriteAofResponses());
        });
    }

    public function testBgRewriteAofBatch()
    {
        if (!$this->havePipeline()) {
            $this->markTestSkipped('Pipeline not supported');
            return;
        }

        $this->waitForSaveNotInProgress();

        $this->valkey_glide->pipeline();
        $this->valkey_glide->bgRewriteAof('allPrimaries');
        $result = $this->valkey_glide->exec();
        $this->assertIsArray($result[0]);
        foreach ($result[0] as $nodeResult) {
            $this->assertTrue($nodeResult);
        }
    }

    public function testMigrateMultiKeyNotSupported()
    {
        $this->markTestSkipped('Multi-key migration not supported in cluster mode');
    }

    public function testMigrateMultiKeyNonExistentReturnsTrue()
    {
        $this->markTestSkipped('Multi-key migration not supported in cluster mode');
    }

    public function testMigrateMultiKeySuccess()
    {
        $this->markTestSkipped('Multi-key migration not supported in cluster mode');
    }

    public function testMigrateMultiKeyManyKeys()
    {
        $this->markTestSkipped('Multi-key migration not supported in cluster mode');
    }

    public function testMigrateBatchMultiKey()
    {
        $this->markTestSkipped('Multi-key migration not supported in cluster mode');
    }

    public function testMigrateEmptyKeys()
    {
        $this->markTestSkipped('Multi-key migration not supported in cluster mode');
    }

    public function testPrefixMigrateMultiKey()
    {
        $this->markTestSkipped('Multi-key migration not supported in cluster mode');
    }

    public function testClientPause()
    {
        $key = '{client_pause_all}_' . uniqid();
        $this->valkey_glide->set($key, 'before');

        $pauseMs = 2000;
        $result = $this->valkey_glide->clientPause($pauseMs);
        $this->assertTrue($result);

        // Verify that reads are blocked until the pause expires
        $start = microtime(true);
        $value = $this->valkey_glide->get($key);
        $elapsed = (microtime(true) - $start) * 1000;

        $this->assertEquals('before', $value);
        $this->assertGTE($pauseMs * 0.8, $elapsed);

        $this->valkey_glide->del($key);
    }

    public function testClientPauseWithMode()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('CLIENT PAUSE WRITE requires 6.2.0+');
            return;
        }

        $key = '{client_pause_write}_' . uniqid();
        $this->valkey_glide->set($key, 'value');

        // Pause with WRITE mode - only writes are blocked, reads still allowed
        $pauseMs = 60000;
        $result = $this->valkey_glide->clientPause($pauseMs, 'WRITE');
        $this->assertTrue($result);

        try {
            // Reads should still work quickly during WRITE pause
            $start = microtime(true);
            $value = $this->valkey_glide->get($key);
            $elapsed = (microtime(true) - $start) * 1000;

            $this->assertEquals('value', $value);
            $this->assertLT($pauseMs, $elapsed);
        } finally {
            $this->valkey_glide->clientUnpause();
        }

        $this->valkey_glide->del($key);
    }

    public function testClientUnpause()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('CLIENT PAUSE WRITE requires 6.2.0+');
            return;
        }

        $key = '{client_unpause}_' . uniqid();
        $this->valkey_glide->set($key, 'before');

        // Pause writes for a long time
        $pauseMs = 60000;
        $this->valkey_glide->clientPause($pauseMs, 'WRITE');

        // Unpause should unblock immediately
        $result = $this->valkey_glide->clientUnpause();
        $this->assertTrue($result);

        // Verify writes work quickly after unpause
        $start = microtime(true);
        $this->valkey_glide->set($key, 'after');
        $elapsed = (microtime(true) - $start) * 1000;

        $this->assertLT($pauseMs, $elapsed);
        $this->assertEquals('after', $this->valkey_glide->get($key));

        $this->valkey_glide->del($key);
    }

    public function testClientPauseWithReplyLiteral()
    {
        $this->withOptReplyLiteralEnabled(function () {
            $result = $this->valkey_glide->clientPause(100);
            $this->assertIsString($result);
            $this->assertEquals('OK', $result);

            $result = $this->valkey_glide->clientUnpause();
            $this->assertIsString($result);
            $this->assertEquals('OK', $result);
        });
    }

    public function testClientPauseBatch()
    {
        if (!$this->havePipeline()) {
            $this->markTestSkipped('Pipeline not supported');
            return;
        }

        $this->valkey_glide->pipeline();
        $this->valkey_glide->clientPause(100);
        $this->valkey_glide->clientUnpause();
        $result = $this->valkey_glide->exec();
        $this->assertTrue($result[0]);
        $this->assertTrue($result[1]);
    }

    public function testClientTrackingInfoDefault()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('CLIENT TRACKINGINFO requires 6.2.0+');
            return;
        }

        // Default state
        $info = $this->valkey_glide->clientTrackingInfo();
        $this->assertIsArray($info);

        // Check structure
        $this->assertArrayHasKey('flags', $info);
        $this->assertArrayHasKey('redirect', $info);
        $this->assertArrayHasKey('prefixes', $info);

        // Validate types
        $this->assertIsArray($info['flags']);
        $this->assertTrue(is_int($info['redirect']) || is_long($info['redirect']));
        $this->assertIsArray($info['prefixes']);

        // Default: off, no redirect
        $this->assertTrue(in_array('off', $info['flags']));
        $this->assertEquals(-1, $info['redirect']);
        $this->assertEmpty($info['prefixes']);
    }

    public function testClientTrackingInfoWithRoute()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('CLIENT TRACKINGINFO requires 6.2.0+');
            return;
        }

        // With randomNode route
        $info = $this->valkey_glide->clientTrackingInfo('randomNode');
        $this->assertIsArray($info);
        $this->assertArrayHasKey('flags', $info);
        $this->assertArrayHasKey('redirect', $info);
        $this->assertArrayHasKey('prefixes', $info);
        $this->assertIsArray($info['flags']);
        $this->assertTrue(in_array('off', $info['flags']));
    }

    public function testClientTrackingInfoWithNullRoute()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('CLIENT TRACKINGINFO requires 6.2.0+');
            return;
        }

        // null route falls back to the single-node default (random node)
        $info = $this->valkey_glide->clientTrackingInfo(null);
        $this->assertIsArray($info);
        $this->assertArrayHasKey('flags', $info);
        $this->assertArrayHasKey('redirect', $info);
        $this->assertArrayHasKey('prefixes', $info);
    }

    public function testClientTrackingInfoWithAllNodesRoute()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('CLIENT TRACKINGINFO requires 6.2.0+');
            return;
        }

        // AllNodes route returns per-node map, each node should be off by default
        $result = $this->valkey_glide->clientTrackingInfo('allNodes');
        $this->assertIsArray($result);
        $this->assertGT(0, count($result));

        // Each entry should be a node with tracking info
        foreach ($result as $nodeAddress => $info) {
            $this->assertIsString($nodeAddress);
            $this->assertIsArray($info);
            $this->assertArrayHasKey('flags', $info);
            $this->assertArrayHasKey('redirect', $info);
            $this->assertArrayHasKey('prefixes', $info);
            $this->assertTrue(in_array('off', $info['flags']));
            $this->assertEquals(-1, $info['redirect']);
        }
    }

    public function testMemoryDoctor()
    {
        $result = $this->valkey_glide->memoryDoctor();
        // Cluster returns per-node array: {node_address => report_string}
        $this->assertIsArray($result);
        $this->assertGT(0, count($result));
        foreach ($result as $nodeAddress => $report) {
            $this->assertIsString($nodeAddress);
            $this->assertIsString($report);
            $this->assertGT(0, strlen($report));
        }
    }

    public function testMemoryMallocStats()
    {
        $result = $this->valkey_glide->memoryMallocStats();
        // Cluster returns per-node array: {node_address => stats_string}
        $this->assertIsArray($result);
        $this->assertGT(0, count($result));
        foreach ($result as $nodeAddress => $stats) {
            $this->assertIsString($nodeAddress);
            $this->assertIsString($stats);
            $this->assertGT(0, strlen($stats));
        }
    }

    public function testMemoryStats()
    {
        $key = '{memory_stats_test}_' . uniqid();
        $this->valkey_glide->set($key, 'value');

        $result = $this->valkey_glide->memoryStats();
        // Cluster returns per-node array: {node_address => stats_array}
        $this->assertIsArray($result);
        $this->assertGT(0, count($result));
        foreach ($result as $nodeAddress => $stats) {
            $this->assertIsString($nodeAddress);
            $this->assertIsArray($stats);
            $this->assertGT(0, $stats['peak.allocated']);
            $this->assertGT(0, $stats['total.allocated']);
        }

        $this->valkey_glide->del($key);
    }

    public function testMemoryPurge()
    {
        $result = $this->valkey_glide->memoryPurge();
        $this->assertTrue($result);
    }

    public function testMemoryPurgeWithReplyLiteral()
    {
        $this->withOptReplyLiteralEnabled(function () {
            $result = $this->valkey_glide->memoryPurge();
            $this->assertEquals('OK', $result);
        });
    }

    public function testMemoryDoctorWithRoute()
    {
        // Random node returns a single string
        $result = $this->valkey_glide->memoryDoctor('randomNode');
        $this->assertIsString($result);
        $this->assertGT(0, strlen($result));
    }

    public function testMemoryMallocStatsWithRoute()
    {
        // Random node returns a single string
        $result = $this->valkey_glide->memoryMallocStats('randomNode');
        $this->assertIsString($result);
        $this->assertGT(0, strlen($result));
    }

    public function testMemoryPurgeWithRoute()
    {
        // Random node returns scalar true
        $result = $this->valkey_glide->memoryPurge('randomNode');
        $this->assertTrue($result);
    }

    public function testMemoryStatsWithRoute()
    {
        $result = $this->valkey_glide->memoryStats('randomNode');
        $this->assertIsArray($result);
        $this->assertArrayHasKey('peak.allocated', $result);
        $this->assertGT(0, $result['peak.allocated']);
    }

    protected function triggerLatencySpike()
    {
        // Get current threshold from one node (all should have same value)
        $config = $this->valkey_glide->config('randomNode', 'GET', 'latency-monitor-threshold');
        $prevThreshold = $config['latency-monitor-threshold'] ?? '0';

        $this->valkey_glide->latencyReset();

        // Set threshold on all primaries so any node records spikes
        $this->valkey_glide->config('allPrimaries', 'SET', 'latency-monitor-threshold', '1');

        try {
            // DEBUG SLEEP on a random node — all nodes have threshold=1 so the spike is recorded
            $this->valkey_glide->rawCommand('randomNode', 'DEBUG', 'SLEEP', '0.05');
        } finally {
            $this->valkey_glide->config('allPrimaries', 'SET', 'latency-monitor-threshold', $prevThreshold);
        }
    }

    public function testLatencyHistory()
    {
        $this->triggerLatencySpike();

        // Default route returns per-node map: {node_address => [[timestamp, duration], ...]}
        $result = $this->valkey_glide->latencyHistory('command');
        $this->assertIsArray($result);
        $this->assertGT(0, count($result));
        // Verify at least one node has history entries
        $hasEntries = false;
        foreach ($result as $nodeAddress => $entries) {
            $this->assertIsString($nodeAddress);
            $this->assertIsArray($entries);
            if (count($entries) > 0) {
                $hasEntries = true;
                foreach ($entries as $entry) {
                    $this->assertIsArray($entry);
                    $this->assertEquals(2, count($entry));
                }
            }
        }
        $this->assertTrue($hasEntries);

        // Non-existent event — each node returns empty
        $unknown = $this->valkey_glide->latencyHistory('nonexistent_event', 'randomNode');
        $this->assertIsArray($unknown);
        $this->assertEquals(0, count($unknown));
    }

    public function testLatencyLatest()
    {
        $this->triggerLatencySpike();

        // Default route returns per-node map: {node_address => [[event, ts, dur, max], ...]}
        $result = $this->valkey_glide->latencyLatest();
        $this->assertIsArray($result);
        $this->assertGT(0, count($result));
        // Verify at least one node reports latency events
        $hasEntries = false;
        foreach ($result as $nodeAddress => $entries) {
            $this->assertIsString($nodeAddress);
            $this->assertIsArray($entries);
            if (count($entries) > 0) {
                $hasEntries = true;
            }
        }
        $this->assertTrue($hasEntries);
    }

    public function testLatencyReset()
    {
        $this->triggerLatencySpike();

        // Reset count is aggregated (Sum) across all primaries
        $result = $this->valkey_glide->latencyReset();
        $this->assertIsInt($result);
        $this->assertGT(0, $result);

        // After reset, every node's history should be empty
        $history = $this->valkey_glide->latencyHistory('command');
        $this->assertIsArray($history);
        foreach ($history as $nodeAddress => $entries) {
            $this->assertIsArray($entries);
            $this->assertEquals(0, count($entries));
        }
    }

    public function testLatencyResetSpecificEvent()
    {
        $this->triggerLatencySpike();

        $result = $this->valkey_glide->latencyReset('command');
        $this->assertIsInt($result);
        $this->assertGT(0, $result);

        // After reset, every node's history should be empty
        $history = $this->valkey_glide->latencyHistory('command');
        $this->assertIsArray($history);
        foreach ($history as $nodeAddress => $entries) {
            $this->assertIsArray($entries);
            $this->assertEquals(0, count($entries));
        }
    }

    public function testLatencyResetUnknownEvent()
    {
        $this->triggerLatencySpike();

        // Reset unknown event returns 0
        $result = $this->valkey_glide->latencyReset('unknown_event');
        $this->assertIsInt($result);
        $this->assertEquals(0, $result);

        // History for "command" should still have entries on at least one node
        $history = $this->valkey_glide->latencyHistory('command');
        $this->assertIsArray($history);
        $hasEntries = false;
        foreach ($history as $nodeAddress => $entries) {
            if (count($entries) > 0) {
                $hasEntries = true;
            }
        }
        $this->assertTrue($hasEntries);
    }

    public function testLatencyHistoryWithRoute()
    {
        $this->triggerLatencySpike();

        // randomNode returns a flat array of [timestamp, duration] pairs from one node
        $result = $this->valkey_glide->latencyHistory('command', 'randomNode');
        $this->assertIsArray($result);
        // Verify entries have correct shape if any exist
        foreach ($result as $entry) {
            $this->assertIsArray($entry);
            $this->assertEquals(2, count($entry));
            $this->assertGT(0, $entry[0]); // timestamp > 0
            $this->assertGT(0, $entry[1]); // duration > 0
        }
    }

    public function testLatencyLatestWithRoute()
    {
        $this->triggerLatencySpike();

        // randomNode returns a flat array of latest events from one node
        $result = $this->valkey_glide->latencyLatest('randomNode');
        $this->assertIsArray($result);
        // Verify entries have correct shape if any exist
        foreach ($result as $entry) {
            $this->assertIsArray($entry);
            $this->assertGTE(4, count($entry));
            $this->assertIsString($entry[0]); // event name
            $this->assertGT(0, $entry[1]);    // timestamp > 0
        }
    }

    public function testLatencyResetWithRoute()
    {
        $this->triggerLatencySpike();

        // randomNode returns an integer count from one node
        $result = $this->valkey_glide->latencyResetWithRoute('randomNode');
        $this->assertIsInt($result);
        $this->assertGTE(0, $result);
    }

    public function testLatencyHistoryWithNullRoute()
    {
        $this->triggerLatencySpike();

        // Explicit null should behave like an omitted route
        $result = $this->valkey_glide->latencyHistory('command', null);
        $this->assertIsArray($result);
        $this->assertGT(0, count($result));
    }

    public function testLatencyLatestWithNullRoute()
    {
        $this->triggerLatencySpike();

        // Explicit null should behave like an omitted route
        $result = $this->valkey_glide->latencyLatest(null);
        $this->assertIsArray($result);
        $this->assertGT(0, count($result));
    }

    public function testReset()
    {
        $key = '{reset_test}_' . uniqid();

        // Set initial value and WATCH the key
        $this->valkey_glide->set($key, 'initial');
        $this->valkey_glide->watch($key);

        // Modify the key (triggers the WATCH)
        $this->valkey_glide->set($key, 'modified');

        // RESET should clear the WATCH
        $result = $this->valkey_glide->reset();
        $this->assertTrue($result);

        // Start a transaction on the same key
        $this->valkey_glide->multi();
        $this->valkey_glide->set($key, 'in_transaction');
        $execResult = $this->valkey_glide->exec();

        // If RESET cleared the WATCH, EXEC succeeds.
        // If WATCH was still active, EXEC would return false (transaction aborted).
        $this->assertIsArray($execResult);
        $this->assertTrue($execResult[0]);

        // Cleanup
        $this->valkey_glide->del($key);
    }

    public function testResetWithReplyLiteral()
    {
        $key = '{reset_test}_' . uniqid();

        $this->valkey_glide->set($key, 'initial');
        $this->valkey_glide->watch($key);
        $this->valkey_glide->set($key, 'modified');

        $this->withOptReplyLiteralEnabled(function () use ($key) {
            $result = $this->valkey_glide->reset();
            $this->assertIsString($result);
            $this->assertEquals('RESET', $result);
        });

        // Verify RESET cleared the WATCH
        $this->valkey_glide->multi();
        $this->valkey_glide->set($key, 'in_transaction');
        $execResult = $this->valkey_glide->exec();
        $this->assertIsArray($execResult);
        $this->assertTrue($execResult[0]);

        $this->valkey_glide->del($key);
    }

    public function testResetBatch()
    {
        if (!$this->havePipeline()) {
            $this->markTestSkipped('Pipeline not supported');
            return;
        }

        $this->valkey_glide->pipeline();
        $this->valkey_glide->reset();
        $result = $this->valkey_glide->exec();
        $this->assertTrue($result[0]);
    }

    public function testSave()
    {
        $this->waitForSaveNotInProgress();

        $result = $this->valkey_glide->save('randomNode');
        $this->assertTrue($result);
    }

    public function testSaveWithRoute()
    {
        $this->waitForSaveNotInProgress();

        $result = $this->valkey_glide->save('allPrimaries');
        $this->assertTrue($result);
    }

    public function testSaveWithReplyLiteral()
    {
        $this->waitForSaveNotInProgress();

        $this->withOptReplyLiteralEnabled(function () {
            $result = $this->valkey_glide->save('randomNode');
            $this->assertIsString($result);
            $this->assertEquals('OK', $result);
        });
    }

    public function testSaveBatch()
    {
        if (!$this->havePipeline()) {
            $this->markTestSkipped('Pipeline not supported');
            return;
        }

        $this->waitForSaveNotInProgress();

        $this->valkey_glide->pipeline();
        $this->valkey_glide->save('randomNode');
        $result = $this->valkey_glide->exec();
        $this->assertTrue($result[0]);
    }

    public function testInfo()
    {
        $fields = [
            "redis_version", "arch_bits", "uptime_in_seconds", "uptime_in_days",
            "connected_clients", "connected_slaves", "used_memory",
            "total_connections_received", "total_commands_processed",
            "role"
        ];

        // Test 1: primarySlotKey routing (array format)
        for ($i = 0; $i < 3; $i++) {
            $info = $this->valkey_glide->info(['type' => 'primarySlotKey', 'key' => "test-key-$i"]);
            $this->assertIsArray($info);
            foreach ($fields as $field) {
                $this->assertArrayKey($info, $field);
            }
        }

        // Test 2: randomNode routing (string format)
        $randomNodeInfo = $this->valkey_glide->info("randomNode");
        $this->assertIsArray($randomNodeInfo);
        foreach ($fields as $field) {
            $this->assertArrayKey($randomNodeInfo, $field);
        }

        // Test 3: randomNode with specific section
        $randomNodeServerInfo = $this->valkey_glide->info("randomNode", "server");
        $this->assertIsArray($randomNodeServerInfo);
        $this->assertArrayKey($randomNodeServerInfo, "redis_version");

        // Test 4: allPrimaries routing
        $allPrimariesInfo = $this->valkey_glide->info("allPrimaries");
        $this->assertIsArray($allPrimariesInfo);
        $this->assertGT(0, count($allPrimariesInfo), "allPrimaries should return data from multiple nodes");

        // Test 5: allPrimaries with specific section
        $allPrimariesMemoryInfo = $this->valkey_glide->info("allPrimaries", "memory");
        $this->assertIsArray($allPrimariesMemoryInfo);
        $this->assertEquals(6, count($allPrimariesMemoryInfo), "Should have 12 entries (6 nodes * 2 entries each)");

        // Test 6: allNodes routing
        $allNodesInfo = $this->valkey_glide->info("allNodes", "cpu");
        $this->assertIsArray($allNodesInfo);
        $this->assertEquals(12, count($allNodesInfo), "Should have 12 entries (6 nodes * 2 entries each)");

        $nodesSeen = [];
        // Test each node entry
        foreach ($allNodesInfo as $index => $nodeInfo) {
            if ($index % 2 == 0) {
                $this->assertIsInt($nodeInfo['127.0.0.1'], "Port field should be an integer");
                $nodePort = $nodeInfo['127.0.0.1'];
                $this->assertFalse(array_key_exists($nodePort, $nodesSeen));
                $this->assertIsArray($nodeInfo, 1);
                $nodesSeen[$nodePort] = true;
            } else {
                // Should contain used_cpu_sys field (since we requested cpu section)
                $this->assertArrayKey($nodeInfo, 'used_cpu_sys');
            }
        }

        // Test 7: Simple key string routing (slot-based routing)
        $keyBasedInfo = $this->valkey_glide->info("simple-test-key");
        $this->assertIsArray($keyBasedInfo);
        foreach ($fields as $field) {
            $this->assertArrayKey($keyBasedInfo, $field);
        }

        // Test 8: Simple key string routing with section
        $keyBasedServerInfo = $this->valkey_glide->info("simple-test-key", "server");
        $this->assertIsArray($keyBasedServerInfo);
        $this->assertArrayKey($keyBasedServerInfo, "redis_version");

        // Test 9: routeByAddress routing (specific node)
        [$host, $port] = $this->valkey_glide->_masters()[0];
        $routeByAddressInfo = $this->valkey_glide->info(['type' => 'routeByAddress', 'host' => $host, 'port' => $port]);
        $this->assertIsArray($routeByAddressInfo);
        foreach ($fields as $field) {
            $this->assertArrayKey($routeByAddressInfo, $field);
        }

        // Test 10: routeByAddress with specific section
        $routeByAddressMemoryInfo = $this->valkey_glide->info(['type' => 'routeByAddress', 'host' => $host, 'port' => $port], "memory");
        $this->assertIsArray($routeByAddressMemoryInfo);
        $this->assertArrayKey($routeByAddressMemoryInfo, "used_memory");

        // Test 11: Multiple sections with different routing types
        $multiSectionInfo = $this->valkey_glide->info("randomNode", "server", "memory");
        $this->assertIsArray($multiSectionInfo);
        $this->assertArrayKey($multiSectionInfo, "redis_version");
        $this->assertArrayKey($multiSectionInfo, "used_memory");

        // Test 12: All sections (no section parameter)
        $allSectionsInfo = $this->valkey_glide->info("randomNode");
        $this->assertIsArray($allSectionsInfo);
        $this->assertGT(10, count($allSectionsInfo), "All sections should return many fields");

        // Valkey 9.2
        // ----------

        if (! $this->minVersionCheck('9.2.0')) {
            return;
        }

        $persistence = $this->valkey_glide->info("randomNode", "persistence");
        $this->assertArrayKey($persistence, 'rdb_current_bgsave_type', function ($v) {
            return isset(self::BGSAVE_TYPES[$v]);
        });
        $this->assertArrayKey($persistence, 'rdb_last_bgsave_type', function ($v) {
            return isset(self::BGSAVE_TYPES[$v]);
        });
        $this->assertArrayKey($persistence, 'forkless_estimated_seconds_remaining', function ($v) {
            return is_int($v) && $v >= -1;
        });

        $clusterInfo = $this->valkey_glide->info("randomNode", "cluster_info");
        $this->assertArrayKey($clusterInfo, 'cluster_io_main_thread_fallbacks', function ($v) {
            return is_int($v) && $v >= 0;
        });
    }

    public function testClient()
    {
        $key = 'key-' . rand(1, 100);

//        $this->assertTrue($this->valkey_glide->client($key, 'setname', 'cluster_tests'));

        $clients = $this->valkey_glide->client($key, 'list');
        $this->assertIsArray($clients);

        /* Find us in the list */
        $addr = null;
        foreach ($clients as $client) {
            if ($client['name'] == 'cluster_tests') {
                $addr = $client['addr'];
                break;
            }
        }

        /* We should be in there */
//        $this->assertIsString($addr);

        /* Kill our own client! */
//        $this->assertTrue($this->valkey_glide->client($key, 'kill', $addr));
    }

    public function testTime()
    {
        [$sec, $usec] = $this->valkey_glide->time(uniqid());
        $this->assertEquals(strval(intval($sec)), strval($sec));
        $this->assertEquals(strval(intval($usec)), strval($usec));
    }

    public function testLolwut()
    {
        $this->assertLolwutResponse($this->valkey_glide->lolwut());
        $this->assertLolwutResponse($this->valkey_glide->lolwut(null, null, null));
        $this->assertLolwutResponse($this->valkey_glide->lolwut(null, [], 'randomNode'));
        $this->assertLolwutResponse($this->valkey_glide->lolwut(5, null, 'randomNode'));
        $this->assertLolwutResponse($this->valkey_glide->lolwut(6, [50, 20], 'randomNode'));

        $this->assertLolwutClusterResponses(
            $this->valkey_glide->lolwut(null, [50, 20], 'allNodes')
        );
        $this->assertLolwutClusterResponses(
            $this->valkey_glide->lolwut(null, [50, 20], 'allPrimaries')
        );

        if ($this->is_valkey && $this->minVersionCheck('9.0.0')) {
            $this->assertLolwutClusterResponses(
                $this->valkey_glide->lolwut(null, [30, 4], 'allNodes')
            );
            $this->assertLolwutResponse(
                $this->valkey_glide->lolwut(null, [40, 20, 1, 2], 'randomNode')
            );
        }
    }

    public function testLolwutBatch()
    {
        if (!$this->havePipeline()) {
            $this->markTestSkipped('Pipeline not supported');
            return;
        }

        // Routeless LOLWUT can be queued in a cluster pipeline.
        $responses = $this->valkey_glide->multi()
            ->lolwut()
            ->lolwut(6, [50, 20])
            ->exec();

        $this->assertIsArray($responses, 2);
        foreach ($responses as $response) {
            $this->assertLolwutResponse($response);
        }

        // A routed LOLWUT cannot be queued in cluster batch mode.
        $this->valkey_glide->pipeline();
        try {
            $this->assertFalse($this->valkey_glide->lolwut(null, null, 'allNodes'));
        } finally {
            $this->assertTrue($this->valkey_glide->discard());
        }
    }

    public function testLastSave()
    {
        // Default (random node)
        $result = $this->valkey_glide->lastSave();
        $this->assertIsInt($result);
        $this->assertGT(0, $result);

        // Explicit null route
        $result = $this->valkey_glide->lastSave(null);
        $this->assertIsInt($result);
        $this->assertGT(0, $result);

        // randomNode route
        $result = $this->valkey_glide->lastSave('randomNode');
        $this->assertIsInt($result);
        $this->assertGT(0, $result);

        // allNodes route
        $result = $this->valkey_glide->lastSave('allNodes');
        $this->assertIsArray($result);
        $this->assertGT(0, count($result));
        foreach ($result as $node_address => $timestamp) {
            $this->assertIsString($node_address);
            $this->assertStringContains(':', $node_address);
            $this->assertIsInt($timestamp);
            $this->assertGT(0, $timestamp);
        }

        // allPrimaries route
        $result = $this->valkey_glide->lastSave('allPrimaries');
        $this->assertIsArray($result);
        $this->assertGT(0, count($result));
        foreach ($result as $node_address => $timestamp) {
            $this->assertIsString($node_address);
            $this->assertStringContains(':', $node_address);
            $this->assertIsInt($timestamp);
            $this->assertGT(0, $timestamp);
        }
    }

    public function testLastSaveBatch()
    {
        if (!$this->havePipeline()) {
            $this->markTestSkipped('Pipeline not supported');
            return;
        }

        $this->valkey_glide->pipeline();
        $this->valkey_glide->lastSave();
        $result = $this->valkey_glide->exec();
        $this->assertIsArray($result);
        $this->assertIsInt($result[0]);
        $this->assertGT(0, $result[0]);
    }

    public function testScan()
    {
        set_time_limit(getenv("VALGRIND_TEST") ? 300 : 10); // Enforce a 10-second limit on this test
        $key_count = 0;
        $scan_count = 0;

        /* Iterate over our masters, scanning each one */
        $key_count = $this->valkey_glide->dbsize("allPrimaries");
        /* Scan the keys here using ClusterScanCursor - create new cursor each iteration */
        $cursor = new ClusterScanCursor(); // Create fresh cursor each time
        while (true) {
            $keys = $this->valkey_glide->scan($cursor);
            if ($keys) {
                $scan_count += count($keys);
            }
            $new_cursor = new ClusterScanCursor($cursor->getNextCursor()); // Create a new cursor with the updated cursor ID
            $cursor = $new_cursor; // Update the cursor reference
            if ($cursor->isFinished()) {
                break;
            }
            // Cursor goes out of scope here, destructor should be called
        }


        /* Our total key count should match */
        $this->assertEquals($scan_count, $key_count);
        set_time_limit(0);  // Reset to unlimited (or default) at the end
    }

    public function testScanFinishedIteratorReturnsFalse()
    {
        /* Cluster scan() takes a ClusterScanCursor, not a string iterator; see testScan() */
        $this->markTestSkipped('Cluster scan() uses ClusterScanCursor');
    }

    public function testScanFinishedIteratorDeprecated()
    {
        /* Cluster scan() takes a ClusterScanCursor, not a string iterator; see testScan() */
        $this->markTestSkipped('Cluster scan() uses ClusterScanCursor');
    }

    public function testScanPattern()
    {
         return;//TODO
        $id = uniqid();

            $keys = [];
            // Create some simple keys and lists
        for ($i = 0; $i < 3; $i++) {
            $simple = "simple:{$id}:$i";
            $list = "list:{$id}:$i";

            $this->valkey_glide->set($simple, $i);
            $this->valkey_glide->del($list);
            $this->valkey_glide->rpush($list, ['foo']);

            $keys['STRING'][] = $simple;
            $keys['LIST'][] = $list;
        }

        // Make sure we can scan for specific types
        $cursor = new ClusterScanCursor(); // Create fresh cursor each time

        foreach ($keys as $type => $vals) {
            foreach ([0, 13] as $count) {
                $resp = [];

                while (true) {
                    $scan = $this->valkey_glide->scan($cursor, "*$id*", $count, $type);
                    if ($scan) {
                        $resp = array_merge($resp, $scan);
                    }
                    $new_cursor = new ClusterScanCursor($cursor->getNextCursor()); // Create a new cursor with the updated cursor ID
                    $cursor = $new_cursor; // Update the cursor reference
                    if ($cursor->isFinished()) {
                        break;
                    }
                }

                $this->assertEqualsCanonicalizing($vals, $resp);
            }
        }
    }

    // Run some simple tests against the PUBSUB command.  This is problematic, as we
    // can't be sure what's going on in the instance, but we can do some things.
    public function testPubSub()
    {
        $this->markTestSkipped();

        // PUBSUB CHANNELS ...
        $result = $this->valkey_glide->pubsub("somekey", "channels", "*");
        $this->assertIsArray($result);
        $result = $this->valkey_glide->pubsub("somekey", "channels");
        $this->assertIsArray($result);

        // PUBSUB NUMSUB

        $c1 = '{pubsub}-' . rand(1, 100);
        $c2 = '{pubsub}-' . rand(1, 100);

        $result = $this->valkey_glide->pubsub("{pubsub}", "numsub", $c1, $c2);

        // Should get an array back, with two elements
        $this->assertIsArray($result);
        $this->assertEquals(4, count($result));

        $zipped = [];
        for ($i = 0; $i <= count($result) / 2; $i += 2) {
            $zipped[$result[$i]] = $result[$i + 1];
        }
        $result = $zipped;

        // Make sure the elements are correct, and have zero counts
        foreach ([$c1,$c2] as $channel) {
            $this->assertArrayKey($result, $channel);
            $this->assertEquals(0, $result[$channel]);
        }

        // PUBSUB NUMPAT
        $result = $this->valkey_glide->pubsub("somekey", "numpat");
        $this->assertIsInt($result);

        // Invalid call
        $this->assertFalse($this->valkey_glide->pubsub("somekey", "notacommand"));
    }

    /* Unlike ValkeyGlide proper, MsetNX won't always totally fail if all keys can't
     * be set, but rather will only fail per-node when that is the case */
    public function testMSetNX()
    {
        $this->markTestSkipped();//TODO understand how to do it in GLIDE

        /* All of these keys should get set */
        $this->valkey_glide->del('x', 'y', 'z');
        $ret = $this->valkey_glide->msetnx(['x' => 'a', 'y' => 'b', 'z' => 'c']);
        $this->assertIsArray($ret);
        $this->assertEquals(array_sum($ret), count($ret));

        /* Delete one key */
        $this->valkey_glide->del('x');
        $ret = $this->valkey_glide->msetnx(['x' => 'a', 'y' => 'b', 'z' => 'c']);
        $this->assertIsArray($ret);
        $this->assertEquals(1, array_sum($ret));

        $this->assertFalse($this->valkey_glide->msetnx([])); // set ø → FALSE
    }

    /* Slowlog needs to take a key or [ip, port], to direct it to a node */
    public function testSlowlog()
    {
        $this->markTestSkipped();
        $key = uniqid() . '-' . rand(1, 1000);

        $this->assertIsArray($this->valkey_glide->slowlog($key, 'get'));
        $this->assertIsArray($this->valkey_glide->slowlog($key, 'get', 10));
        $this->assertIsInt($this->valkey_glide->slowlog($key, 'len'));
        $this->assertTrue($this->valkey_glide->slowlog($key, 'reset'));
        $this->assertFalse(@$this->valkey_glide->slowlog($key, 'notvalid'));
    }

    /* INFO COMMANDSTATS requires a key or ip:port for node direction */
    public function testInfoCommandStats()
    {
        $info = $this->valkey_glide->info("3", "COMMANDSTATS");

        $this->assertIsArray($info);
        if (is_array($info)) {
            foreach ($info as $k => $value) {
                $this->assertStringContains('cmdstat_', $k);
            }
        }
    }

    /* ValkeyGlideCluster will always respond with an array, even if transactions
     * failed, because the commands could be coming from multiple nodes */
    public function testFailedTransactions()
    {
        $this->valkey_glide->set('x', 42);

        // failed transaction
        $this->valkey_glide->watch('x');

        $r = $this->newInstance(); // new instance, modifying `x'.
        $r->incr('x');

        // This transaction should fail because the other client changed 'x'
        $ret = $this->valkey_glide->multi()->get('x')->exec();
        $this->assertEquals(false, $ret);
        // watch and unwatch
        $this->valkey_glide->watch(['x']);
        $r->incr('x'); // other instance
        $this->valkey_glide->unwatch(); // cancel transaction watch

        // This should succeed as the watch has been cancelled
        $ret = $this->valkey_glide->multi()->get('x')->exec();
        $this->assertEquals(['44'], $ret);
    }

    public function testDiscard()
    {
        $this->markTestSkipped();
        $this->valkey_glide->multi();
        $this->valkey_glide->set('pipecount', 'over9000');
        $this->valkey_glide->get('pipecount');

        $this->assertTrue($this->valkey_glide->discard());
    }

    public function testScriptExistsAndScriptFlush()
    {
        if (version_compare($this->version, '2.6.0') < 0) {
            $this->markTestSkipped('Script commands require Redis 2.6+');
        }

        $key = uniqid() . '-' . rand(1, 1000);

        // Flush any scripts we have
        $this->assertTrue($this->valkey_glide->scriptFlush());

        // Silly scripts to test against
        $s1_src = 'return 1';
        $s1_sha = sha1($s1_src);
        $s2_src = 'return 2';
        $s2_sha = sha1($s2_src);
        $s3_src = 'return 3';
        $s3_sha = sha1($s3_src);

        // None should exist
        $result = $this->valkey_glide->scriptExists([$s1_sha, $s2_sha, $s3_sha]);
        $this->assertIsArray($result);
        $this->assertTrue(is_array($result) && count(array_filter($result)) == 0);
    }

    public function testGenericScript()
    {
        if (version_compare($this->version, '2.6.0') < 0) {
            $this->markTestSkipped('Script commands require Redis 2.6+');
        }

        // Test FLUSH operation
        $this->assertTrue($this->valkey_glide->script(null, 'FLUSH'));

        // Test script hashes for EXISTS operation
        $s1_src = 'return 1';
        $s1_sha = sha1($s1_src);

        // Test EXISTS operation - should return false for non-existent scripts
        $result = $this->valkey_glide->script(null, 'EXISTS', [$s1_sha]);
        $this->assertIsArray($result);
        $this->assertFalse($result[0]);

        // Test LOAD operation - now actually loads scripts on server
        $hash1 = $this->valkey_glide->script(null, 'LOAD', $s1_src);
        $this->assertEquals($s1_sha, $hash1);

        // Verify script is now cached on server
        $result = $this->valkey_glide->script(null, 'EXISTS', [$s1_sha]);
        $this->assertTrue($result[0]);

        // Test FLUSH and verify scripts are flushed
        $this->assertTrue($this->valkey_glide->script(null, 'FLUSH'));
        $result = $this->valkey_glide->script(null, 'EXISTS', [$s1_sha]);
        $this->assertFalse($result[0]);
    }

    public function testScriptReturnsFalseOnFailure()
    {
        $this->assertFalse($this->valkey_glide->script('{k}', 'LOAD', 'return ('));
        $this->assertFalse($this->valkey_glide->script('{k}', 'NOSUCHOP'));
        $this->assertFalse($this->valkey_glide->script('{k}', 'LOAD'));
        $this->assertFalse($this->valkey_glide->script('{k}', 'EXISTS'));
        $this->assertFalse($this->valkey_glide->script('{k}'));

        /* The client still works */
        $this->assertEquals(sha1('return 1'), $this->valkey_glide->script('{k}', 'LOAD', 'return 1'));
    }

    public function testEvalSHA()
    {
        if (version_compare($this->version, '2.5.0') < 0) {
            $this->markTestSkipped();
        }

        $key = '{eval-test}-' . uniqid();

        // Flush any loaded scripts
        $this->valkey_glide->scriptFlush();

        // Test with non-existent script - returns false instead of throwing
        $nonExistentSha = str_repeat('0', 40);
        $result = $this->valkey_glide->evalsha($nonExistentSha, [$key], 1);
        $this->assertFalse($result);

        // Load a script using script LOAD
        $script = 'return 42';
        $sha = $this->valkey_glide->script(null, 'LOAD', $script);

        // Execute using evalsha
        $result = $this->valkey_glide->evalsha($sha);
        $this->assertEquals(42, $result);

        // Test evalsha with keys
        $script2 = 'return {KEYS[1], ARGV[1]}';
        $sha2 = $this->valkey_glide->script(null, 'LOAD', $script2);
        $result = $this->valkey_glide->evalsha($sha2, [$key, 'myarg'], 1);
        $this->assertEquals([$key, 'myarg'], $result);
    }

    public function testEval()
    {
        if (version_compare($this->version, '2.5.0') < 0) {
            $this->markTestSkipped();
        }

        // Flush scripts to ensure clean state
        $this->valkey_glide->scriptFlush();

        $key = '{eval-test}-' . uniqid();

        // Test basic eval
        $this->assertEquals(1, $this->valkey_glide->eval('return 1'));
        $this->assertEquals('Hello', $this->valkey_glide->eval("return 'Hello'"));

        // Test eval with keys and args
        $script = 'return {KEYS[1], ARGV[1]}';
        $result = $this->valkey_glide->eval($script, [$key, 'value'], 1);
        $this->assertEquals([$key, 'value'], $result);

        // Test eval with Valkey operations
        $setScript = "return redis.call('SET', KEYS[1], ARGV[1])";
        $result = $this->valkey_glide->eval($setScript, [$key, 'test-value'], 1);
        $this->assertTrue($result === true || $result === 'OK'); // Can return true or 'OK'

        $getScript = "return redis.call('GET', KEYS[1])";
        $result = $this->valkey_glide->eval($getScript, [$key], 1);
        $this->assertEquals('test-value', $result);

        $this->valkey_glide->del($key);
    }

    public function testEvalRo()
    {
        if (version_compare($this->version, '7.0.0') < 0) {
            $this->markTestSkipped('EVAL_RO requires Valkey 7.0+');
        }

        $key = '{eval-ro-test}-' . uniqid();

        // Test basic eval_ro
        $result = $this->valkey_glide->eval_ro('return "readonly"');
        $this->assertEquals('readonly', $result);

        // Test eval_ro with keys
        $this->valkey_glide->set($key, 'test-value');
        $script = "return redis.call('GET', KEYS[1])";
        $result = $this->valkey_glide->eval_ro($script, [$key], 1);
        $this->assertEquals('test-value', $result);

        $this->valkey_glide->del($key);
    }

    public function testEvalshaRo()
    {
        if (version_compare($this->version, '7.0.0') < 0) {
            $this->markTestSkipped('EVALSHA_RO requires Valkey 7.0+');
        }

        // Load a read-only script
        $script = 'return "readonly from sha"';
        $sha = $this->valkey_glide->script(null, 'LOAD', $script);

        // Execute using evalsha_ro
        $result = $this->valkey_glide->evalsha_ro($sha);
        $this->assertEquals('readonly from sha', $result);
    }

    public function testScriptShow()
    {
        if (version_compare($this->version, '8.0.0') < 0) {
            $this->markTestSkipped('scriptShow requires Redis 8.0+');
        }

        // Load a script
        $script = 'return "test"';
        $hash = $this->valkey_glide->script(null, 'LOAD', $script);

        // Show the script - returns the script source as a string
        $result = $this->valkey_glide->scriptShow($hash);
        $this->assertIsString($result);
        $this->assertEquals($script, $result);

        // Test non-existent script
        $nonExistentHash = str_repeat('0', 40);
        $result = $this->valkey_glide->scriptShow($nonExistentHash);
        $this->assertFalse($result);
    }

    public function testScriptKillThrowsException()
    {
        // Note: Testing actual script killing would require running a long script
        // in a separate connection, which is complex in PHP's synchronous model.
        if (version_compare($this->version, '2.6.0') < 0) {
            $this->markTestSkipped('scriptKill requires Redis 2.6+');
        }

        // Test scriptKill when no script is running - should throw NotBusy error
        // Test scriptKill when no script is running - should return false
        $result = $this->valkey_glide->scriptKill();
        $this->assertFalse($result, 'scriptKill should return false when no script is running');
    }

    public function testEvalBulkResponse()
    {
        // Eval and EvalSha are not supported in PHP for now because it requires code change in glide_core for Eval and EvalSha.
        // Remove this comment after Eval and EvalSha is supported and also uncomment the test below for the same.
        $this->markTestSkipped();

        $key1 = uniqid() . '-' . rand(1, 1000) . '{hash}';
        $key2 = uniqid() . '-' . rand(1, 1000) . '{hash}';

        $this->valkey_glide->scriptFlush();
        $this->valkey_glide->scriptFlush();

        $scr = "return {KEYS[1],KEYS[2]}";

        $result = $this->valkey_glide->eval($scr, [$key1, $key2], 2);

        $this->assertEquals($key1, $result[0]);
        $this->assertEquals($key2, $result[1]);
    }

    public function testEvalBulkResponseMulti()
    {
        // Eval and EvalSha are not supported in PHP for now because it requires code change in glide_core for Eval and EvalSha.
        // Remove this comment after Eval and EvalSha is supported and also uncomment the test below for the same.
        $this->markTestSkipped();

        $key1 = uniqid() . '-' . rand(1, 1000) . '{hash}';
        $key2 = uniqid() . '-' . rand(1, 1000) . '{hash}';

        $this->valkey_glide->scriptFlush();
        $this->valkey_glide->scriptFlush();

        $scr = "return {KEYS[1],KEYS[2]}";

        $this->valkey_glide->multi();
        $this->valkey_glide->eval($scr, [$key1, $key2], 2);

        $result = $this->valkey_glide->exec();

        $this->assertEquals($key1, $result[0][0]);
        $this->assertEquals($key2, $result[0][1]);
    }

    public function testEvalBulkEmptyResponse()
    {
        // Eval and EvalSha are not supported in PHP for now because it requires code change in glide_core for Eval and EvalSha.
        // Remove this comment after Eval and EvalSha is supported and also uncomment the test below for the same.
        $this->markTestSkipped();

        $key1 = uniqid() . '-' . rand(1, 1000) . '{hash}';
        $key2 = uniqid() . '-' . rand(1, 1000) . '{hash}';

        $this->valkey_glide->scriptFlush();
        $this->valkey_glide->scriptFlush();

        $scr = "for _,key in ipairs(KEYS) do redis.call('SET', key, 'value') end";

        $result = $this->valkey_glide->eval($scr, [$key1, $key2], 2);

        $this->assertNull($result);
    }

    public function testEvalBulkEmptyResponseMulti()
    {
        // Eval and EvalSha are not supported in PHP for now because it requires code change in glide_core for Eval and EvalSha.
        // Remove this comment after Eval and EvalSha is supported and also uncomment the test below for the same.
        $this->markTestSkipped();

        $key1 = uniqid() . '-' . rand(1, 1000) . '{hash}';
        $key2 = uniqid() . '-' . rand(1, 1000) . '{hash}';

        $this->valkey_glide->scriptFlush();
        $this->valkey_glide->scriptFlush();

        $scr = "for _,key in ipairs(KEYS) do redis.call('SET', key, 'value') end";

        $this->valkey_glide->multi();
        $this->valkey_glide->eval($scr, [$key1, $key2], 2);
        $result = $this->valkey_glide->exec();

        $this->assertNull($result[0]);
    }

    /* Cluster specific introspection stuff */
    public function testIntrospection()
    {
        $this->markTestSkipped();
        $primaries = $this->valkey_glide->_masters();
        $this->assertIsArray($primaries);

        foreach ($primaries as [$host, $port]) {
            $this->assertIsString($host);
            $this->assertIsInt($port);
        }
    }

    protected function keyTypeToString(int $key_type): string
    {
        switch ($key_type) {
            case ValkeyGlide::VALKEY_GLIDE_STRING:
                return "string";
            case ValkeyGlide::VALKEY_GLIDE_SET:
                return "set";
            case ValkeyGlide::VALKEY_GLIDE_LIST:
                return "list";
            case ValkeyGlide::VALKEY_GLIDE_ZSET:
                return "zset";
            case ValkeyGlide::VALKEY_GLIDE_HASH:
                return "hash";
            case ValkeyGlide::VALKEY_GLIDE_STREAM:
                return "stream";
            default:
                return "unknown($key_type)";
        }
    }

    protected function genKeyName(int $key_index, int $key_type): string
    {
        return sprintf('%s-%s', $this->keyTypeToString($key_type), $key_index);
    }

    protected function setKeyVals(int $key_index, int $key_type, array &$arr_ref): string
    {
        $key = $this->genKeyName($key_index, $key_type);

        $this->valkey_glide->del($key);

        $value = null;
        switch ($key_type) {
            case ValkeyGlide::VALKEY_GLIDE_STRING:
                $value = "$key-value";
                $this->valkey_glide->set($key, $value);
                break;
            case ValkeyGlide::VALKEY_GLIDE_SET:
                $value = [
                    "$key-mem1", "$key-mem2", "$key-mem3",
                    "$key-mem4", "$key-mem5", "$key-mem6"
                ];
                $args = $value;
                array_unshift($args, $key);
                call_user_func_array([$this->valkey_glide, 'sadd'], $args);
                break;
            case ValkeyGlide::VALKEY_GLIDE_HASH:
                $value = [
                    "$key-mem1" => "$key-val1",
                    "$key-mem2" => "$key-val2",
                    "$key-mem3" => "$key-val3"
                ];
                $this->valkey_glide->hmset($key, $value);
                break;
            case ValkeyGlide::VALKEY_GLIDE_LIST:
                $value = [
                    "$key-ele1", "$key-ele2", "$key-ele3",
                    "$key-ele4", "$key-ele5", "$key-ele6"
                ];
                $args = $value;
                array_unshift($args, $key);
                call_user_func_array([$this->valkey_glide, 'rpush'], $args);
                break;
            case ValkeyGlide::VALKEY_GLIDE_ZSET:
                $score = 1;
                $value = [
                    "$key-mem1" => 1, "$key-mem2" => 2,
                    "$key-mem3" => 3, "$key-mem3" => 3
                ];
                foreach ($value as $mem => $score) {
                    $this->valkey_glide->zadd($key, $score, $mem);
                }
                break;
        }

        /* Update our reference array so we can verify values */
        $arr_ref[$key] = $value;

        return $key;
    }

    /* Verify that our ZSET values are identical */
    protected function checkZSetEquality(array $a, array $b): void
    {
        /* If the count is off, the array keys are different or the sums are
         * different, we know there is something off */
        $boo_diff = count($a) != count($b) ||
            count(array_diff(array_keys($a), array_keys($b))) != 0 ||
            array_sum($a) != array_sum($b);

        if ($boo_diff) {
            $this->assertEquals($a, $b);
            return;
        }
    }

    protected function checkKeyValue(string $key, int $key_type, mixed $value): void
    {
        switch ($key_type) {
            case ValkeyGlide::VALKEY_GLIDE_STRING:
                $this->assertEquals($value, $this->valkey_glide->get($key));
                break;
            case ValkeyGlide::VALKEY_GLIDE_SET:
                $arr_r_values = $this->valkey_glide->sMembers($key);
                $arr_l_values = $value;
                sort($arr_r_values);
                sort($arr_l_values);
                $this->assertEquals($arr_r_values, $arr_l_values);
                break;
            case ValkeyGlide::VALKEY_GLIDE_LIST:
                $this->assertEquals($value, $this->valkey_glide->lrange($key, 0, -1));
                break;
            case ValkeyGlide::VALKEY_GLIDE_HASH:
                $this->assertEquals($value, $this->valkey_glide->hgetall($key));
                break;
            case ValkeyGlide::VALKEY_GLIDE_ZSET:
                $this->checkZSetEquality($value, $this->valkey_glide->zrange($key, 0, -1, true));
                break;
            default:
                throw new Exception("Unknown type " . $key_type);
        }
    }

    /* Test a 'raw' command */
    public function testRawCommand()
    {
        $this->valkey_glide->rawCommand('mykey', 'set', 'mykey', 'my-value');
        $this->assertEquals('my-value', $this->valkey_glide->get('mykey'));

        $this->valkey_glide->del('mylist');
        $this->valkey_glide->rpush('mylist', 'A', 'B', 'C', 'D');
        $this->assertEquals(['A', 'B', 'C', 'D'], $this->valkey_glide->lrange('mylist', 0, -1));
    }

    protected function rawCommandArray(string $key, array $args): mixed
    {
        array_unshift($args, $key);
        return call_user_func_array([$this->valkey_glide, 'rawCommand'], $args);
    }

    /* Constructing a connected cluster client again must not drop its client */
    public function testConstructWhenAlreadyConnected()
    {
        $client = $this->newInstance();
        $this->assertThrowsMatch($client, function ($c) {
            $c->__construct(addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]]);
        }, '/already connected/');
        $this->assertTrue($client->ping('{key}'));
        $client->close();
    }

    public function testDbSizeAndPExpireTimeFailure()
    {
        $this->markTestSkipped('Needs the same ACL user on every node');
    }

    /* A batch routes by keys, so a node route is refused for a queued rawcommand() (#413) */
    public function testRawCommandNodeRouteRefusedInBatch()
    {
        foreach ([ValkeyGlide::MULTI, ValkeyGlide::PIPELINE] as $mode) {
            $this->valkey_glide->multi($mode);
            $this->assertFalse($this->valkey_glide->rawcommand('allPrimaries', 'PING'));
            $this->assertStringContains('key route', (string) $this->valkey_glide->getLastError());
            $this->assertFalse($this->valkey_glide->rawcommand(['127.0.0.1', $this->getPort()], 'PING'));
            $this->assertFalse($this->valkey_glide->rawcommand(
                ['type' => 'routeByAddress', 'host' => '127.0.0.1', 'port' => $this->getPort()],
                'PING'
            ));
            /* Key routes queue, as a key string or as an array */
            $this->assertTrue($this->valkey_glide->rawcommand('{k}', 'PING') === $this->valkey_glide);
            foreach (['primarySlotKey', 'slotKey'] as $type) {
                $this->assertTrue(
                    $this->valkey_glide->rawcommand(['type' => $type, 'key' => '{k}'], 'PING') === $this->valkey_glide
                );
            }
            $this->assertEquals(['PONG', 'PONG', 'PONG'], $this->valkey_glide->exec());
        }
    }

    /* A queued rawcommand() goes to the node owning its own key, not the route's (#413).
     * Only the keyed case is checked: where a keyless command goes is up to the core */
    public function testRawCommandInBatchRoutedByCommandKey()
    {
        // Hash tags in slots served by different primaries ({a} is slot 15495, {b} slot 3300)
        $route = '{a}' . uniqid();
        $keyB = '{b}test_raw_batch_route_' . uniqid();
        $slotB = $this->valkey_glide->rawcommand($keyB, 'CLUSTER', 'KEYSLOT', $keyB);

        // The address of the primary owning the route's slot
        $routeNode = null;
        $nodes = $this->valkey_glide->rawcommand($route, 'CLUSTER', 'NODES');
        foreach (explode("\n", $nodes) as $line) {
            $fields = explode(' ', $line);
            if (count($fields) > 2 && strpos($fields[2], 'myself') !== false) {
                [$host, $port] = explode(':', explode('@', $fields[1])[0]);
                $routeNode = ['type' => 'routeByAddress', 'host' => $host, 'port' => (int) $port];
            }
        }
        $this->assertIsArray($routeNode);

        /* A command sent to the route's node would be redirected there, so the key would still
         * end up on its own node: check that the route's node replied no MOVED */
        $movedOnRouteNode = function () use ($routeNode) {
            $stats = $this->valkey_glide->rawcommand($routeNode, 'INFO', 'errorstats');
            return preg_match('/errorstat_MOVED:count=(\d+)/', $stats, $m) ? (int) $m[1] : 0;
        };

        try {
            foreach ([ValkeyGlide::MULTI, ValkeyGlide::PIPELINE] as $mode) {
                $this->valkey_glide->del($keyB);
                $keysInSlotB = $this->valkey_glide->rawcommand($keyB, 'CLUSTER', 'COUNTKEYSINSLOT', $slotB);
                $moved = $movedOnRouteNode();

                $this->valkey_glide->multi($mode);
                $this->assertTrue($this->valkey_glide->rawcommand($route, 'SET', $keyB, 'x') === $this->valkey_glide);
                $this->assertEquals([true], $this->valkey_glide->exec());

                $this->assertEquals('x', $this->valkey_glide->get($keyB));
                $this->assertEquals($keysInSlotB + 1, $this->valkey_glide->rawcommand($keyB, 'CLUSTER', 'COUNTKEYSINSLOT', $slotB));
                $this->assertEquals($moved, $movedOnRouteNode());
            }
        } finally {
            $this->valkey_glide->del($keyB);
        }
    }

    public function testEmptyOrDiscardedMultiReportsFailedUnwatch()
    {
        $this->markTestSkipped('Needs the same ACL user on every node');
    }

    public function testServerErrorRecordedForLastError()
    {
        $user = 'glide_last_error';
        $acl = fn (string ...$rules) => $this->valkey_glide->rawCommand('allNodes', 'ACL', 'SETUSER', $user, ...$rules);
        $acl('reset', 'on', '>pw', '~*', '&*', '+@all');
        $client = new ValkeyGlideCluster(
            addresses: $this->getClusterAddresses(),
            use_tls: (bool) ($this->getTLS() ?? false),
            credentials: ['username' => $user, 'password' => 'pw'],
        );
        try {
            $acl('-randomkey', ...$this->lastErrorDeniedCommands());

            $this->checkServerErrorsRecorded($client, [
                ['info', fn ($c) => $c->info('randomNode')],
                ['info', fn ($c) => $c->info('randomNode', 'server')],
                ['lcs', fn ($c) => $c->lcs('{k}a', '{k}b')],
                ['client|getname', fn ($c) => $c->client('randomNode', 'getname')],
                ['del', fn ($c) => $c->del(['{k}a', '{k}b'])],
                ['unlink', fn ($c) => $c->unlink(['{k}a', '{k}b'])],
                ['object|encoding', fn ($c) => $c->object('encoding', '{k}a')],
                ['sort', fn ($c) => $c->sort('{k}a')],
                ['sort_ro', fn ($c) => $c->sort_ro('{k}a')],
                ['restore', fn ($c) => $c->restore('{k}a', 0, 'payload')],
                ['config|get', fn ($c) => $c->config('randomNode', 'GET', 'maxmemory')],
                ['randomkey', fn ($c) => $c->randomKey('randomNode')],
                /* function() and script() return null, not false, when the command fails */
                ['function|delete', fn ($c) => $c->function('delete', 'no_such_lib'), false],
                ['function|restore', fn ($c) => $c->function('restore', 'payload'), false],
                ['script|load', fn ($c) => $c->script('randomNode', 'load', 'return 1'), false],
            ]);
        } finally {
            $client->close();
            $this->valkey_glide->rawCommand('allNodes', 'ACL', 'DELUSER', $user);
        }
    }

    /* Collect every key matching $pattern across all primaries using cluster SCAN */
    /* A failed SCAN (here an unknown cursor id) returns false; it used to
     * corrupt the heap by freeing a string literal */
    public function testScanInvalidCursor()
    {
        $this->assertFalse($this->valkey_glide->scan(new ClusterScanCursor('no-such-cursor-id')));
        $this->assertTrue($this->valkey_glide->ping('{key}'));
    }

    /* A failed page (here on an ACL error) returns false, records the error and hands back a
     * cursor that repeats the page */
    public function testScanErrorKeepsCursorResumable()
    {
        $user = 'glide_scan_error';
        $acl = fn (string ...$rules) => $this->valkey_glide->rawCommand('allNodes', 'ACL', 'SETUSER', $user, ...$rules);
        $acl('reset', 'on', '>pw', '~*', '&*', '+@all');
        [$pattern, $expected] = $this->createScanKeys();
        $client = new ValkeyGlideCluster(
            addresses: $this->getClusterAddresses(),
            use_tls: (bool) ($this->getTLS() ?? false),
            credentials: ['username' => $user, 'password' => 'pw'],
        );
        $withoutScan = function (callable $scan) use ($acl) {
            $acl('-scan');
            try {
                return $scan();
            } finally {
                $acl('+scan');
            }
        };
        try {
            /* A failed first page hands back "", which is not finished */
            $cursor = new ClusterScanCursor();
            $this->assertFalse($withoutScan(fn () => $client->scan($cursor, $pattern, 10)));
            $this->assertEquals('', $cursor->getNextCursor());
            $cursor = new ClusterScanCursor($cursor->getNextCursor());
            $this->assertFalse($cursor->isFinished());

            $this->checkScanRetriesFailedPage($client, $cursor, $pattern, $expected, $withoutScan, 'no permissions');

            /* Freeing a failed cursor without building a retry cursor from it removes its scan state */
            $cursor = new ClusterScanCursor();
            $client->scan($cursor, $pattern, 10);
            $id = $cursor->getNextCursor();
            $cursor = new ClusterScanCursor($id);
            $this->assertFalse($withoutScan(fn () => $client->scan($cursor, $pattern, 10)));
            unset($cursor);
            $this->assertFalse($client->scan(new ClusterScanCursor($id), $pattern, 10));
            $this->assertStringContains('does not exist', $client->getLastError());
        } finally {
            $this->valkey_glide->rawCommand('allNodes', 'ACL', 'DELUSER', $user);
            $this->valkey_glide->del($expected);
        }
    }

    /* A page that times out returns false, records the timeout and hands back a cursor that
     * repeats the page */
    public function testScanTimeoutKeepsCursorResumable()
    {
        $pids = $this->localPrimaryPids();
        if ($pids === null) {
            $this->markTestSkipped('Needs the cluster primaries to run on this host');
            return;
        }
        [$pattern, $expected] = $this->createScanKeys();
        $client = $this->newClientForStoppedPrimaries();
        try {
            /* Control: the same scan without a delay */
            $this->assertEquals($expected, array_values(array_unique($this->scanAllKeys($client, $pattern))));
            $this->assertNull($client->getLastError());

            /* Stopped primaries can't reply, so the page times out */
            $stopped = fn (callable $scan) => $this->whileStopped($pids, $scan);
            $this->checkScanRetriesFailedPage($client, new ClusterScanCursor(), $pattern, $expected, $stopped, 'timed out');
        } finally {
            $this->valkey_glide->del($expected);
        }
    }

    /* With OPT_THROW_ON_IO_ERROR a timed-out scan page throws, and the cursor still resumes it */
    public function testScanTimeoutThrowsWithThrowOnIoError()
    {
        $pids = $this->localPrimaryPids();
        if ($pids === null) {
            $this->markTestSkipped('Needs the cluster primaries to run on this host');
            return;
        }
        [$pattern, $expected] = $this->createScanKeys();
        $client = $this->newClientForStoppedPrimaries();
        $client->setOption(ValkeyGlideCluster::OPT_THROW_ON_IO_ERROR, true);
        try {
            $cursor = new ClusterScanCursor();
            $keys = $client->scan($cursor, $pattern, 10);
            $failedId = $cursor->getNextCursor();
            $cursor = new ClusterScanCursor($failedId);
            $this->assertFalse($cursor->isFinished());

            $thrown = null;
            try {
                $this->whileStopped($pids, fn () => $client->scan($cursor, $pattern, 10));
            } catch (ValkeyGlideException $e) {
                $thrown = $e;
            }
            $this->assertTrue($thrown !== null, 'The timed-out page must throw');
            $this->assertStringContains('timed out', $thrown?->getMessage() ?? '');
            /* The core's Timeout error type */
            $this->assertEquals(2, $thrown?->getCode());
            $this->assertEquals($failedId, $cursor->getNextCursor());

            $cursor = new ClusterScanCursor($cursor->getNextCursor());
            while (!$cursor->isFinished()) {
                $keys = array_merge($keys, $client->scan($cursor, $pattern, 10));
                $cursor = new ClusterScanCursor($cursor->getNextCursor());
            }
            sort($keys);
            $this->assertEquals($expected, array_values(array_unique($keys)));
        } finally {
            $this->valkey_glide->del($expected);
            $client->close();
        }
    }

    /* With SCAN_RETRY, a failed round after an empty one hands back the cursor of the failed round */
    public function testScanRetryFailureKeepsCursorResumable()
    {
        $pids = $this->localPrimaryPids();
        if ($pids === null) {
            $this->markTestSkipped('Needs the cluster primaries to run on this host');
            return;
        }
        $client = $this->newClientForStoppedPrimaries();
        $client->setOption(ValkeyGlide::OPT_SCAN, ValkeyGlide::SCAN_RETRY);

        /* A scan starts on the owner of slot 0 ({06S} hashes to it). Its keys need several SCAN
         * calls, so with a pattern matching none of them the first rounds are empty, and with every
         * other primary stopped, the round that moves on to the next primary times out. */
        $keys = [];
        for ($i = 0; $i < 100; $i++) {
            $keys[] = '{06S}' . uniqid() . ":$i";
        }
        $this->valkey_glide->mset(array_fill_keys($keys, 'v'));
        foreach ($this->valkey_glide->rawCommand('randomNode', 'CLUSTER', 'SLOTS') as $range) {
            if ($range[0] === 0) {
                unset($pids[$range[2][1]]);
            }
        }
        $pattern = uniqid('scan-retry-none:') . '*';
        try {
            $cursor = new ClusterScanCursor();
            $this->assertFalse($this->whileStopped($pids, fn () => $client->scan($cursor, $pattern, 10)));
            $this->assertStringContains('timed out', $client->getLastError());
            $next = $cursor->getNextCursor();
            $this->assertFalse(in_array($next, ['0', ''], true));

            /* The scan state of the failed round is kept, so the scan resumes from it */
            $this->assertEquals([], $client->scan(new ClusterScanCursor($next), $pattern, 10));
        } finally {
            $this->valkey_glide->del($keys);
        }
    }

    /* Create keys under a unique prefix, returning a pattern matching them and the sorted keys */
    protected function createScanKeys(): array
    {
        $prefix = 'scan-failure:' . uniqid() . ':';
        $keys = [];
        for ($i = 0; $i < 60; $i++) {
            $keys[] = $prefix . $i;
            $this->valkey_glide->set($prefix . $i, 'v');
        }
        sort($keys);
        return [$prefix . '*', $keys];
    }

    /* Scan a page from $cursor, make $failPage run the next one so it fails, then retry that
     * page from getNextCursor() and check the scan returns every key */
    protected function checkScanRetriesFailedPage(
        ValkeyGlideCluster $client,
        ClusterScanCursor $cursor,
        string $pattern,
        array $expected,
        callable $failPage,
        string $error
    ): void {
        $keys = $client->scan($cursor, $pattern, 10);
        $failedId = $cursor->getNextCursor();
        $cursor = new ClusterScanCursor($failedId);
        $this->assertFalse($cursor->isFinished());

        $client->clearLastError();
        $this->assertFalse($failPage(fn () => $client->scan($cursor, $pattern, 10)));
        $this->assertStringContains($error, $client->getLastError());
        $this->assertEquals($failedId, $cursor->getNextCursor());

        $cursor = new ClusterScanCursor($cursor->getNextCursor());
        while (!$cursor->isFinished()) {
            $keys = array_merge($keys, $client->scan($cursor, $pattern, 10));
            $cursor = new ClusterScanCursor($cursor->getNextCursor());
        }
        sort($keys);
        $this->assertEquals($expected, array_values(array_unique($keys)));
    }

    /* A client whose requests to a stopped primary time out after a second. Periodic topology
     * checks are off, so no background request reaches the stopped primaries. */
    protected function newClientForStoppedPrimaries(): ValkeyGlideCluster
    {
        return new ValkeyGlideCluster(
            addresses: $this->getClusterAddresses(),
            use_tls: (bool) ($this->getTLS() ?? false),
            credentials: $this->getAuth(),
            request_timeout: 1000,
            periodic_checks: ValkeyGlideCluster::PERIODIC_CHECK_DISABLED,
        );
    }

    protected function scanPages($client, string $pattern, int $count): array
    {
        $pages = [];
        $cursor = new ClusterScanCursor();
        do {
            $batch = $client->scan($cursor, $pattern, $count);
            $pages[] = is_array($batch) ? $batch : [];
            $cursor = new ClusterScanCursor($cursor->getNextCursor());
        } while (!$cursor->isFinished());
        return $pages;
    }

    protected function scanAllKeys($client, ?string $pattern): array
    {
        $keys = [];
        $cursor = new ClusterScanCursor();
        do {
            $batch = $client->scan($cursor, $pattern, 1000);
            if (is_array($batch)) {
                $keys = array_merge($keys, $batch);
            }
            $cursor = new ClusterScanCursor($cursor->getNextCursor());
        } while (!$cursor->isFinished());
        sort($keys);
        return $keys;
    }

    /* Test that rawCommand and EVAL can be configured to return simple string values */
    public function testReplyLiteral()
    {
        $this->markTestSkipped();

        $this->valkey_glide->setOption(ValkeyGlide::OPT_REPLY_LITERAL, false);
        $this->assertTrue($this->valkey_glide->rawCommand('foo', 'set', 'foo', 'bar'));
        $this->assertTrue($this->valkey_glide->eval("return redis.call('set', KEYS[1], 'bar')", ['foo'], 1));

        $rv = $this->valkey_glide->eval("return {redis.call('set', KEYS[1], 'bar'), redis.call('ping')}", ['foo'], 1);
        $this->assertEquals([true, true], $rv);

        $this->withOptReplyLiteralEnabled(function () {
            $this->assertEquals('OK', $this->valkey_glide->rawCommand('foo', 'set', 'foo', 'bar'));
            $this->assertEquals('OK', $this->valkey_glide->eval("return redis.call('set', KEYS[1], 'bar')", ['foo'], 1));

            $rv = $this->valkey_glide->eval("return {redis.call('set', KEYS[1], 'bar'), redis.call('ping')}", ['foo'], 1);
            $this->assertEquals(['OK', 'PONG'], $rv);
        });
    }

    public function testCopyCluster()
    {
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped('COPY command requires Valkey 6.2.0+');
        }

        $this->valkey_glide->del('{key}dst');
        $this->valkey_glide->set('{key}src', 'foo');
        $this->assertTrue($this->valkey_glide->copy('{key}src', '{key}dst'));
        $this->assertKeyEquals('foo', '{key}dst');

        $this->valkey_glide->set('{key}src', 'bar');
        $this->assertFalse($this->valkey_glide->copy('{key}src', '{key}dst'));
        $this->assertKeyEquals('foo', '{key}dst');

        $this->assertTrue($this->valkey_glide->copy('{key}src', '{key}dst', ['REPLACE' => true]));
        $this->assertKeyEquals('bar', '{key}dst');
    }

    public function testCopyClusterWithDatabase()
    {
        if (version_compare($this->version, '9.0.0') < 0) {
            $this->markTestSkipped('COPY with database ID in cluster mode requires Valkey 9.0.0+');
        }

        // Test copy to different database in cluster mode
        $this->valkey_glide->del('{key}src', '{key}dst');
        $this->valkey_glide->set('{key}src', 'cluster_test_value');

        // Test with string key
        $this->assertTrue($this->valkey_glide->copy('{key}src', '{key}dst', ['DB' => 1]));

        // Test with constant
        $this->valkey_glide->set('{key}src2', 'cluster_constant_test');
        $this->assertTrue($this->valkey_glide->copy('{key}src2', '{key}dst2', [ValkeyGlide::COPY_DB => 1]));

        // Test combined options
        $this->assertTrue($this->valkey_glide->copy('{key}src', '{key}dst', [
            ValkeyGlide::COPY_DB => 1,
            ValkeyGlide::COPY_REPLACE => true
        ]));
    }

    public function testSelectMultipleDatabase()
    {
        if (version_compare($this->version, '9.0.0') < 0) {
            $this->markTestSkipped('Multi-database operations in cluster mode require Valkey 9.0.0+');
        }

        // SELECT should work in Valkey 9.0+ clusters
        $this->assertTrue($this->valkey_glide->select(0));
        $this->assertTrue($this->valkey_glide->select(1));
        $this->assertTrue($this->valkey_glide->select(2));
        $this->assertTrue($this->valkey_glide->select(15));
        $this->assertFalse(@$this->valkey_glide->select(-1));
        $this->assertTrue($this->valkey_glide->select(0));
    }

    public function testDatabaseIsolation()
    {
        if (version_compare($this->version, '9.0.0') < 0) {
            $this->markTestSkipped('Multi-database operations in cluster mode require Valkey 9.0.0+');
        }

        $key = '{key}isolation_test_' . uniqid();

        $this->valkey_glide->select(0);
        $this->valkey_glide->set($key, 'value_db0');
        $this->valkey_glide->select(1);
        $this->valkey_glide->set($key, 'value_db1');

        $this->valkey_glide->select(0);
        $this->assertEquals('value_db0', $this->valkey_glide->get($key));
        $this->valkey_glide->select(1);
        $this->assertEquals('value_db1', $this->valkey_glide->get($key));

        // Clean up
        $this->valkey_glide->del($key);
        $this->valkey_glide->select(0);
        $this->valkey_glide->del($key);
    }

    public function testMoveMultiDatabase()
    {
        if (version_compare($this->version, '9.0.0') < 0) {
            $this->markTestSkipped('Multi-database MOVE in cluster mode requires Valkey 9.0.0+');
        }

        $key = '{key}move_test_' . uniqid();

        $this->valkey_glide->select(0);
        $this->valkey_glide->set($key, 'move_test_value');

        // In Valkey 9.0+, MOVE should succeed - failure indicates missing cluster-databases config
        $result = $this->valkey_glide->move($key, 1);
        $this->assertTrue($result, 'MOVE should succeed in Valkey 9.0+ cluster (ensure cluster-databases > 1 is configured)');

        // Verify MOVE worked correctly
        $this->assertEquals(0, $this->valkey_glide->exists($key)); // Should not exist in DB 0

        $this->valkey_glide->select(1);
        $this->assertEquals(1, $this->valkey_glide->exists($key)); // Should exist in DB 1
        $this->assertEquals('move_test_value', $this->valkey_glide->get($key));

        // Clean up
        $this->valkey_glide->del($key);
        $this->valkey_glide->select(0);
    }

    public function testCopyMultiDatabase()
    {
        if (version_compare($this->version, '9.0.0') < 0) {
            $this->markTestSkipped('Multi-database COPY in cluster mode requires Valkey 9.0.0+');
        }

        $srcKey = '{key}copy_src_' . uniqid();
        $dstKey = '{key}copy_dst_' . uniqid();

        $this->valkey_glide->select(0);
        $this->valkey_glide->set($srcKey, 'copy_test_value');

        // COPY with DB parameter should work in Valkey 9.0+ clusters
        $result = $this->valkey_glide->copy($srcKey, $dstKey, ['DB' => 1]);
        $this->assertTrue($result, 'COPY should succeed in Valkey 9.0+ cluster');

        // Verify COPY worked correctly
        $this->assertEquals('copy_test_value', $this->valkey_glide->get($srcKey)); // Original still exists

        $this->valkey_glide->select(1);
        $this->assertEquals('copy_test_value', $this->valkey_glide->get($dstKey)); // Copy exists

        // Clean up
        $this->valkey_glide->del($dstKey);
        $this->valkey_glide->select(0);
        $this->valkey_glide->del($srcKey);
    }

    public function testRefreshTopologyFromInitialNodesDefault()
    {
        // Test that refresh_topology_from_initial_nodes defaults to false when not specified
        $client = new ValkeyGlideCluster(
            addresses: $this->plaintextClusterAddresses(),
            use_tls: false,
            credentials: null,
            read_from: ValkeyGlide::READ_FROM_PREFER_REPLICA,
            request_timeout: null,
            reconnect_strategy: null,
            client_name: null,
            periodic_checks: ValkeyGlideCluster::PERIODIC_CHECK_ENABLED_DEFAULT_CONFIGS,
            client_az: null,
            advanced_config: ['connection_timeout' => 5000]
        );

        // Perform basic operation to verify client works
        $result = $client->ping(['type' => 'primarySlotKey', 'key' => 'test']);
        $this->assertTrue($result);

        $client->close();
    }

    public function testRefreshTopologyFromInitialNodesEnabled()
    {
        // Test that refresh_topology_from_initial_nodes can be set to true
        $client = new ValkeyGlideCluster(
            addresses: $this->plaintextClusterAddresses(),
            use_tls: false,
            credentials: null,
            read_from: ValkeyGlide::READ_FROM_PREFER_REPLICA,
            request_timeout: null,
            reconnect_strategy: null,
            client_name: null,
            periodic_checks: ValkeyGlideCluster::PERIODIC_CHECK_ENABLED_DEFAULT_CONFIGS,
            client_az: null,
            advanced_config: [
                'connection_timeout' => 5000,
                'refresh_topology_from_initial_nodes' => true
            ]
        );

        // Perform basic operation to verify client works
        $result = $client->ping(['type' => 'primarySlotKey', 'key' => 'test']);
        $this->assertTrue($result);

        $client->close();
    }

    public function testRefreshTopologyFromInitialNodesDisabled()
    {
        // Test that refresh_topology_from_initial_nodes can be explicitly set to false
        $client = new ValkeyGlideCluster(
            addresses: $this->plaintextClusterAddresses(),
            use_tls: false,
            credentials: null,
            read_from: ValkeyGlide::READ_FROM_PREFER_REPLICA,
            request_timeout: null,
            reconnect_strategy: null,
            client_name: null,
            periodic_checks: ValkeyGlideCluster::PERIODIC_CHECK_ENABLED_DEFAULT_CONFIGS,
            client_az: null,
            advanced_config: [
                'connection_timeout' => 5000,
                'refresh_topology_from_initial_nodes' => false
            ]
        );

        $this->assertConnected($client);

        $client->close();
    }

    public function testScriptExists()
    {
        $script = 'return "Hello"';
        $hash = $this->valkey_glide->script(null, 'LOAD', $script);
        $this->assertTrue(strlen($hash) === 40); // SHA1 hash length

        $result = $this->valkey_glide->scriptExists([$hash]);
        $this->assertTrue($result[0]);

        $nonExistentHash = str_repeat('0', 40);
        $result = $this->valkey_glide->scriptExists([$nonExistentHash]);
        $this->assertFalse($result[0]);
    }

    public function testScriptFlush()
    {
        // Load a script
        $script = 'return "test"';
        $hash = $this->valkey_glide->script(null, 'LOAD', $script);

        // Verify it exists
        $result = $this->valkey_glide->scriptExists([$hash]);
        $this->assertTrue($result[0]);

        // Flush scripts
        $result = $this->valkey_glide->scriptFlush();
        $this->assertTrue($result);

        // Verify script is gone
        $result = $this->valkey_glide->scriptExists([$hash]);
        $this->assertFalse($result[0]);
    }

    public function testFcall()
    {
        // Function commands are supported in Redis 7.0+ and all Valkey versions
        if (version_compare($this->version, '7.0.0') < 0 && !$this->isValkey) {
            $this->markTestSkipped('Function commands require Redis 7.0+ or Valkey');
        }

        // Use exact same syntax as testFunctionLoad which works
        $libName = 'testlib_cluster';
        $funcName = 'testfunc_cluster';
        $lib = "#!lua name=$libName\nredis.register_function('$funcName', function(keys, args) return args[1] end)";

        try {
            // Load the function library (use false like testFunctionLoad)
            $loadResult = $this->valkey_glide->functionLoad($lib, false);
            $this->assertEquals($libName, $loadResult);

            // Call the function with an argument (like testFunctionLoad does)
            $result = $this->valkey_glide->fcall($funcName, [], ['test_cluster']);
            $this->assertEquals('test_cluster', $result);

            // Clean up
            $this->valkey_glide->functionDelete($libName);
        } catch (Exception $e) {
            if (strpos($e->getMessage(), 'ReadOnly') !== false) {
                $this->markTestSkipped('Function commands require write access - cluster has read-only replicas');
            } else {
                throw $e;
            }
        }
    }

    public function testPHPRedisClusterAlias()
    {
        if (PHP_VERSION_ID < 80300) {
            $this->markTestSkipped('PHPRedis aliases require PHP 8.3+');
            return;
        }

        ValkeyGlide::registerPHPRedisAliases();

        $this->assertTrue(class_exists('RedisCluster'), 'RedisCluster class alias should exist');

        $cluster = new RedisCluster(addresses: $this->plaintextClusterAddresses());
        $this->assertTrue($cluster instanceof RedisCluster, 'Instance should be RedisCluster');
        $this->assertTrue($cluster instanceof ValkeyGlideCluster, 'Instance should be ValkeyGlideCluster');

        $result = $cluster->set('phpredis_cluster_alias_test', 'value');
        $this->assertTrue($result);

        $value = $cluster->get('phpredis_cluster_alias_test');
        $this->assertEquals('value', $value);

        $cluster->del(['phpredis_cluster_alias_test']);

        try {
            $badCluster = new RedisCluster(addresses: [['host' => 'localhost', 'port' => 9999]]);
            $badCluster->ping();
            $this->fail('Expected RedisException to be thrown');
        } catch (RedisException $e) {
            $this->assertTrue($e instanceof RedisException, 'Exception should be RedisException');
            $this->assertTrue($e instanceof ValkeyGlideException, 'Exception should be ValkeyGlideException');
        }
    }

    public function testConnectWithIPv4Address()
    {
        $this->skipIfTlsEnabled();

        $client = new ValkeyGlideCluster(
            addresses: [[
                'host' => TestConstants::HOST_ADDRESS_IPV4,
                'port' => $this->getPort()
            ]]
        );

        $this->assertConnected($client);
        $client->close();
    }

    public function testConnectWithIPv6Address()
    {
        $this->skipIfTlsEnabled();
        $this->markTestSkipped('IPv6 cluster connectivity has known issues with topology discovery');

        $client = new ValkeyGlideCluster(
            addresses: [[
                'host' => TestConstants::HOST_ADDRESS_IPV6,
                'port' => $this->getPort()
            ]]
        );

        $this->assertConnected($client);
        $client->close();
    }

    /**
     * Test that a server-assisted client-side cache is invalidated by writes
     * from another client on every shard, and that RESET is refused.
     */
    public function testClientSideCacheServerAssistedInvalidation()
    {
        $client = new ValkeyGlideCluster(
            addresses: $this->getClusterAddresses(),
            use_tls: (bool) ($this->getTLS() ?? false),
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            advanced_config: ['connection_timeout' => self::CONNECTION_TIMEOUT_MS],
            client_side_cache: [
                'cache_id' => 'cluster_server_assisted_' . uniqid(),
                'max_cache_kb' => 1024,
                'entry_ttl_ms' => 0,
                'server_assisted' => true,
            ],
        );
        $writer = $this->newInstance();

        /* Hash tags spread the keys over different slots */
        $keys = [];
        foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $tag) {
            $keys[] = '{' . $tag . '}csc_cluster_' . uniqid();
        }
        foreach ($keys as $key) {
            $this->assertTrue($writer->set($key, 'old'));
        }
        /* The SET's own invalidation can cancel the first GET's cache fill, so GET again
         * until every key is cached */
        for ($waited = 0; $waited < 200; $waited++) {
            foreach ($keys as $key) {
                $this->assertEquals('old', $client->get($key));
            }
            if ($client->getCacheEntryCount() === count($keys)) {
                break;
            }
            usleep(10000);
        }
        $this->assertEquals(count($keys), $client->getCacheEntryCount());

        foreach ($keys as $key) {
            $this->assertTrue($writer->set($key, 'new'));
        }
        for ($waited = 0; $client->getCacheEntryCount() > 0 && $waited < 200; $waited++) {
            usleep(10000);
        }
        $this->assertEquals(0, $client->getCacheEntryCount());
        foreach ($keys as $key) {
            $this->assertEquals('new', $client->get($key));
        }

        $client->clearLastError();
        $this->assertFalse($client->reset());
        $this->assertStringContains('server-assisted', (string) $client->getLastError());

        $writer->del(...$keys);
        $writer->close();
        $client->close();
    }

    /* A routeByAddress port must be in 1..65535, and a refused one sets getLastError() */
    public function testRouteByAddressPort()
    {
        $nodes = $this->valkey_glide->rawcommand('randomNode', 'CLUSTER', 'NODES');
        $this->assertEquals(1, preg_match('/ (\S+):(\d+)@\S+ \S*master /', $nodes, $match));
        $port  = (int) $match[2];
        $route = fn ($port) => ['type' => 'routeByAddress', 'host' => $match[1], 'port' => $port];

        // 4294967296 + $port is $port when cut to 32 bits. No port is converted, so none warns
        $object = new stdClass();
        $by_ref = $route(null);
        $by_ref['port'] = &$object;
        $bad_routes = array_map(
            $route,
            [4294967296 + $port, 65536, 0, -1, '65536', 65536.0, NAN, INF, 1e30, 'abc', "{$port}abc", null, [], $object]
        );
        $bad_routes[] = $by_ref;
        foreach ($bad_routes as $bad_route) {
            $this->valkey_glide->clearLastError();
            $warnings = [];
            set_error_handler(function (int $errno, string $errstr) use (&$warnings) {
                $warnings[] = $errstr;
                return true;
            });
            try {
                $this->assertFalse($this->valkey_glide->dbSize($bad_route));
            } finally {
                restore_error_handler();
            }
            $this->assertEquals([], $warnings);
            $this->assertEquals(
                'Invalid route: port must be an integer between 1 and 65535',
                $this->valkey_glide->getLastError()
            );
        }

        // The host would be cut at a NUL byte
        $this->valkey_glide->clearLastError();
        $this->assertFalse($this->valkey_glide->dbSize(['host' => "$match[1]\0.invalid"] + $route($port)));
        $this->assertEquals('Invalid route: host must not contain a NUL byte', $this->valkey_glide->getLastError());

        // Numeric strings and floats are still accepted
        $this->valkey_glide->clearLastError();
        foreach ([$port, (string) $port, (float) $port] as $good) {
            $this->assertIsInt($this->valkey_glide->dbSize($route($good)));
        }
        $this->assertNull($this->valkey_glide->getLastError());
    }
}
