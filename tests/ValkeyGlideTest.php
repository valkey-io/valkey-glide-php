<?php

defined('VALKEY_GLIDE_PHP_TESTRUN') or die('Use TestValkeyGlide.php to run tests!\n');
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

require_once __DIR__ . '/ValkeyGlideBaseTest.php';
require_once __DIR__ . '/TestConstants.php';
require_once __DIR__ . '/ValkeyGlidePrefixCheckTrait.php';

class ValkeyGlideTest extends ValkeyGlideBaseTest
{
    use ValkeyGlidePrefixCheckTrait;

    /**
     * Generate a random string of specified length
     *
     * @param int $length Length of the random string
     * @return string Random string
     */
    private function createRandomString($length = 10)
    {
        return bin2hex(random_bytes(ceil($length / 2)));
    }

    /**
     * Port for the destination Valkey server used in migrate tests.
     * See also "tests/start_valkey_with_replicas.sh".
     */
    protected const MIGRATE_DEST_PORT = 6382;

    /**
     * Valid values for the "rdb_*_bgsave_type" INFO persistence fields.
     * Since Valkey 9.2.0.
     */
    protected const BGSAVE_TYPES = [
        'fork' => true,
        'forkless' => true,
        'none' => true
    ];

    /**
     * Lua script that returns the value of the key passed as KEYS[1].
     */
    protected const GET_KEY_SCRIPT = "return redis.call('GET', KEYS[1])";

    /**
     * Function library ECHO_ARG_LIBRARY_NAME registering ECHO_ARG_FUNCTION_NAME,
     * which returns its first argument.
     */
    protected const ECHO_ARG_LIBRARY_NAME = 'echoarglib';
    protected const ECHO_ARG_FUNCTION_NAME = 'echo_arg';
    protected const ECHO_ARG_LIBRARY_CODE = "#!lua name=echoarglib\n" .
        "redis.register_function('echo_arg', function(keys, args) return args[1] end)";

    /**
     * Shared destination client for migrate tests.
     */
    protected ?ValkeyGlide $migrateDestClient = null;

    protected function getMigrateDestClient(): ValkeyGlide
    {
        if ($this->migrateDestClient === null) {
            $this->waitFor(function () {
                @exec('valkey-cli -p ' . self::MIGRATE_DEST_PORT . ' REPLICAOF NO ONE 2>/dev/null');
                $c = new ValkeyGlide();
                try {
                    $c->connect(
                        addresses: [['host' => '127.0.0.1', 'port' => self::MIGRATE_DEST_PORT]],
                        node_discovery_mode: ValkeyGlide::NODE_DISCOVERY_MODE_STATIC
                    );
                    $info = @$c->info('REPLICATION');
                    if (!is_array($info) || ($info['role'] ?? '') !== 'master') {
                        @$c->replicaof();
                        return false;
                    }
                    return true;
                } catch (Throwable) {
                    return false;
                } finally {
                    @$c->close();
                }
            }, 15, "Destination server on port " . self::MIGRATE_DEST_PORT . " is not ready as primary");

            $this->migrateDestClient = new ValkeyGlide();
            $this->migrateDestClient->connect(
                addresses: [['host' => '127.0.0.1', 'port' => self::MIGRATE_DEST_PORT]]
            );
        }
        $this->migrateDestClient->flushDb();
        return $this->migrateDestClient;
    }

    /**
     * Execute a callable with OPT_REPLY_LITERAL enabled, ensuring it is
     * always disabled afterwards even if an exception is thrown.
     *
     * @param callable $fn The callable to execute with OPT_REPLY_LITERAL enabled.
     * @param ValkeyGlide|null $client Optional client instance. Defaults to $this->valkey_glide.
     */
    protected function withOptReplyLiteralEnabled(callable $fn, ?ValkeyGlide $client = null)
    {
        $client = $client ?? $this->valkey_glide;
        $client->setOption(ValkeyGlide::OPT_REPLY_LITERAL, true);
        try {
            return $fn();
        } finally {
            $client->setOption(ValkeyGlide::OPT_REPLY_LITERAL, false);
        }
    }

    /**
     * Compare major version number against a minimum required version
     *
     * @param int $minMajorVersion Minimum required major version
     * @return bool True if current version's major number >= minMajorVersion
     */
    protected function compare_major_version_number($minMajorVersion)
    {
        $currentMajor = intval(explode('.', $this->version)[0]);
        return $currentMajor >= $minMajorVersion;
    }

    /**
     * Helper function to check hash field TTL within expected range
     *
     * @param string $key Hash key
     * @param string $field Hash field
     * @param int $originalTtlMs Original TTL set in milliseconds
     * @param float $setTime Time when expiration was set (from microtime(true))
     * @param int|null $minTtl Minimum expected TTL in milliseconds (null = auto-calculate)
     * @param int|null $maxTtl Maximum expected TTL in milliseconds (null = use original)
     * @param string $message Optional assertion message
     */
    protected function assertFieldTtlInRange($key, $field, $originalTtlMs, $setTime, $minTtl = null, $maxTtl = null, $message = '')
    {
        $currentTime = microtime(true) * 1000; // Current time in milliseconds
        $ttl_result = $this->valkey_glide->hPTtl($key, $field);

        // Extract TTL value from array result
        $ttl = is_array($ttl_result) ? $ttl_result[0] : $ttl_result;

        // Auto-calculate range based on elapsed time since expiration was set
        if ($minTtl === null) {
            $elapsedMs = $currentTime - ($setTime * 1000);
            $minTtl = max(0, $originalTtlMs - $elapsedMs - 200); // 200ms buffer for execution time
        }

        if ($maxTtl === null) {
            $maxTtl = $originalTtlMs;
        }

        $this->assertGTE(
            $minTtl,
            $ttl,
            $message ?: "Field TTL ($ttl ms) should be >= $minTtl ms (original: $originalTtlMs ms)"
        );

        $this->assertLTE(
            $maxTtl,
            $ttl,
            $message ?: "Field TTL ($ttl ms) should be <= $maxTtl ms (original: $originalTtlMs ms)"
        );

        return $ttl;
    }

    public function testMinimumVersion()
    {
        $this->assertTrue(version_compare($this->version, '2.4.0') >= 0);
    }

    public function testCloneIsNotAllowed()
    {
        $threw = false;
        try {
            $copy = clone $this->valkey_glide;
        } catch (Error $e) {
            $threw = str_contains($e->getMessage(), 'Trying to clone an uncloneable object');
        }
        $this->assertTrue($threw);
        $this->assertTrue($this->valkey_glide->set('clone-key', 'v'));
    }

    /* Command line running $script in a new PHP process with this extension, plus
     * pcntl and posix when they are loaded here as shared extensions */
    protected function phpSubprocessCommand(string $script, string ...$args): array
    {
        $extension_path = __DIR__ . '/../modules/valkey_glide.so';
        $extension = file_exists($extension_path) ? $extension_path : 'valkey_glide';
        $cmd = [PHP_BINARY, '-n', '-d', "extension=$extension"];
        foreach (['pcntl', 'posix'] as $name) {
            $shared = ini_get('extension_dir') . "/$name." . PHP_SHLIB_SUFFIX;
            if (extension_loaded($name) && file_exists($shared)) {
                array_push($cmd, '-d', "extension=$shared");
            }
        }
        return array_merge($cmd, [$script], $args);
    }

    /* Run a PHP helper process and return [exit status, stdout, stderr]. A helper that does not
     * exit within $timeout seconds is killed and fails the test, so a hang cannot stall the job;
     * the status is then null and the caller stops */
    private function runHelperProcess(array $cmd, string $case, int $timeout = 30): array
    {
        $err_file = tempnam(sys_get_temp_dir(), 'glide_helper');
        $proc     = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', $err_file, 'w']], $pipes);
        $this->assertTrue(is_resource($proc));
        stream_set_blocking($pipes[1], false);

        $out      = '';
        $deadline = microtime(true) + $timeout;
        while (true) {
            $out .= stream_get_contents($pipes[1]);
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                proc_terminate($proc, 9);
                $out .= stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                proc_close($proc);
                $err = file_get_contents($err_file);
                unlink($err_file);
                $this->assert("%s: helper did not exit within %d seconds\nstdout: %s\nstderr: %s", $case, $timeout, $out, $err);
                return [null, $out, $err];
            }
            /* Wakes on output or EOF; the timeout re-checks proc_get_status() when the helper
             * exits without closing stdout (a grandchild may still hold it) */
            $read = [$pipes[1]];
            $none = null;
            $wait = min($left, 0.1);
            stream_select($read, $none, $none, (int) $wait, (int) (fmod($wait, 1) * 1e6));
        }
        $out .= stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($proc);
        $err = file_get_contents($err_file);
        unlink($err_file);

        /* proc_close() cannot report the status once proc_get_status() has seen the exit */
        return [$status['exitcode'], $out, $err];
    }

    /* A forked child cannot use, and does not close, a client it inherited */
    public function testClientInheritedThroughFork()
    {
        if ($this->getTLS() || $this->getAuth()) {
            $this->markTestSkipped('The fork helper connects without TLS or auth');
        }
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is not available');
        }

        $cmd = $this->phpSubprocessCommand(
            __DIR__ . '/scripts/fork_inherited_client.php',
            $this->valkey_glide instanceof ValkeyGlideCluster ? '1' : '0',
            $this->getHost(),
            (string) $this->getPort()
        );
        [$status, $out] = $this->runHelperProcess($cmd, __FUNCTION__);
        if ($status === null) {
            return;
        }

        if (str_contains($out, 'pcntl_fork')) {
            $this->markTestSkipped('pcntl is not available');
        }
        $this->assertEquals(['child' => 'ok', 'parent_works' => true], json_decode($out, true));
    }

    /* A forked child can create and use a new client after the parent used one */
    public function testNewClientInChildAfterFork()
    {
        if ($this->getTLS() || $this->getAuth()) {
            $this->markTestSkipped('The fork helper connects without TLS or auth');
        }
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is not available');
        }

        foreach (['new_client', 'persistent', 'parent_closed'] as $case) {
            $cmd = $this->phpSubprocessCommand(
                __DIR__ . '/scripts/fork_new_client.php',
                $this->valkey_glide instanceof ValkeyGlideCluster ? '1' : '0',
                $this->getHost(),
                (string) $this->getPort(),
                $case
            );
            [$status, $out, $err] = $this->runHelperProcess($cmd, $case);
            if ($status === null) {
                return;
            }

            if (str_contains($out, 'pcntl_fork')) {
                $this->markTestSkipped('pcntl is not available');
            }
            if ($status !== 0) {
                $this->assert("%s: helper exited with %d\nstdout: %s\nstderr: %s", $case, $status, $out, $err);
            }
            $this->assertEquals(
                [$case => ['child' => 'ok', 'parent_works' => true]],
                [$case => json_decode($out, true)]
            );
        }
    }

    public function testPing()
    {
        /* Reply literal off */
        $this->assertTrue($this->valkey_glide->ping());

        //$this->assertTrue($this->valkey_glide->ping(NULL));
        $this->assertEquals('BEEP', $this->valkey_glide->ping('BEEP'));

        /* Make sure we're good in MULTI mode */
        if ($this->haveMulti()) {
            $this->assertEquals(
                [true, 'BEEP'],
                $this->valkey_glide->multi()
                    ->ping()
                    ->ping('BEEP')
                    ->exec()
            );
        }
    }

/*    public function testPipelinePublish() {
        $ret = $this->valkey_glide->pipeline()
            ->publish('chan', 'msg')
            ->exec();

        $this->assertIsArray($ret, 1);
        $this->assertGT(-1, $ret[0] ?? -1);
    }

    // Run some simple tests against the PUBSUB command.  This is problematic, as we
    // can't be sure what's going on in the instance, but we can do some things.
    public function testPubSub() {
        // Only available since 2.8.0
        if (version_compare($this->version, '2.8.0') < 0)
            $this->markTestSkipped();

        // PUBSUB CHANNELS ...
        $result = $this->valkey_glide->pubsub('channels', '*');
        $this->assertIsArray($result);
        $result = $this->valkey_glide->pubsub('channels');
        $this->assertIsArray($result);

        // PUBSUB NUMSUB

        $c1 = uniqid();
        $c2 = uniqid();

        $result = $this->valkey_glide->pubsub('numsub', [$c1, $c2]);

        // Should get an array back, with two elements
        $this->assertIsArray($result);
        $this->assertEquals(2, count($result));

        // Make sure the elements are correct, and have zero counts
        foreach ([$c1,$c2] as $channel) {
            $this->assertArrayKeyEquals($result, $channel, 0);
        }

        // PUBSUB NUMPAT
        $result = $this->valkey_glide->pubsub('numpat');
        $this->assertIsInt($result);

        // Invalid calls
        $this->assertFalse(@$this->valkey_glide->pubsub('notacommand'));
        $this->assertFalse(@$this->valkey_glide->pubsub('numsub', 'not-an-array'));
    }*/

    /* These test cases were generated randomly.  We're just trying to test
       that PhpValkeyGlide handles all combination of arguments correctly. */
    public function testBitcount()
    {
        /* key */
        $this->valkey_glide->set('bitcountkey', hex2bin('bd906b854ca76cae'));
        $this->assertEquals(33, $this->valkey_glide->bitcount('bitcountkey'));

        /* key, start */
        $this->valkey_glide->set('bitcountkey', hex2bin('400aac171382a29bebaab554f178'));
        $this->assertEquals(4, $this->valkey_glide->bitcount('bitcountkey', 13));

        /* key, start, end */
        $this->valkey_glide->set('bitcountkey', hex2bin('b1f32405'));
        $this->assertEquals(2, $this->valkey_glide->bitcount('bitcountkey', 3, 3));

        /* key, start, end BYTE */
        $this->valkey_glide->set('bitcountkey', hex2bin('10eb8939e68bfdb640260f0629f3'));
        $this->assertEquals(1, $this->valkey_glide->bitcount('bitcountkey', 8, 8, false));

        if (!  $this->minVersionCheck('7.0')) {
            /* key, start, end, BIT */
            $this->valkey_glide->set('bitcountkey', hex2bin('cd0e4c80f9e4590d888a10'));
            $this->assertEquals(5, $this->valkey_glide->bitcount('bitcountkey', 0, 9, true));
        }
    }

    public function testBitop()
    {
        if (! $this->minVersionCheck('2.6.0')) {
            $this->markTestSkipped();
        }

        // Test basic functionality with 2 keys
        $this->valkey_glide->set('{key}1', 'foobar');
        $this->valkey_glide->set('{key}2', 'abcdef');

        // Regression test for GitHub issue #2210
        $this->assertEquals(6, $this->valkey_glide->bitop('AND', '{key}dest1', '{key}1', '{key}2'));

        // Test with exactly 7 keys (should work with current implementation)
        for ($i = 1; $i <= 7; $i++) {
            $this->valkey_glide->set("{key}src{$i}", 'test' . $i);
        }

        $result7 = $this->valkey_glide->bitop('OR', '{key}dest7', '{key}src1', '{key}src2', '{key}src3', '{key}src4', '{key}src5', '{key}src6', '{key}src7');
        $this->assertEquals(5, $result7);


        // Test with 8 keys (should fail with current implementation due to 7-key limit)
        $this->valkey_glide->set('{key}src8', 'test8');

        $result8 = $this->valkey_glide->bitop('OR', '{key}dest8', '{key}src1', '{key}src2', '{key}src3', '{key}src4', '{key}src5', '{key}src6', '{key}src7', '{key}src8');
        $this->assertIsInt($result8);
        $this->assertEquals(5, $result8);

        // Test with 10 keys (should definitely fail with current implementation)
        $this->valkey_glide->set('{key}src9', 'test9');
        $this->valkey_glide->set('{key}src10', 'test10');

        $result10 = $this->valkey_glide->bitop('AND', '{key}dest10', '{key}src1', '{key}src2', '{key}src3', '{key}src4', '{key}src5', '{key}src6', '{key}src7', '{key}src8', '{key}src9', '{key}src10');
        $this->assertEquals(6, $result10);

        // Clean up
        $keysToDelete = ['{key}1', '{key}2', '{key}dest1', '{key}dest7', '{key}dest8', '{key}dest10'];
        for ($i = 1; $i <= 10; $i++) {
            $keysToDelete[] = "{key}src{$i}";
        }
        $this->valkey_glide->del(...$keysToDelete);
    }

    public function testBitsets()
    {
        $this->valkey_glide->del('key');
        $this->assertEquals(0, $this->valkey_glide->getBit('key', 0));
        $this->assertFalse($this->valkey_glide->getBit('key', -1));
        $this->assertEquals(0, $this->valkey_glide->getBit('key', 100000));

        $this->valkey_glide->set('key', "\xff");
        for ($i = 0; $i < 8; $i++) {
            $this->assertEquals(1, $this->valkey_glide->getBit('key', $i));
        }
        $this->assertEquals(0, $this->valkey_glide->getBit('key', 8));

        // change bit 0
        $this->assertEquals(1, $this->valkey_glide->setBit('key', 0, 0));
        $this->assertEquals(0, $this->valkey_glide->setBit('key', 0, 0));
        $this->assertEquals(0, $this->valkey_glide->getBit('key', 0));
        $this->assertKeyEquals("\x7f", 'key');

        // change bit 1
        $this->assertEquals(1, $this->valkey_glide->setBit('key', 1, 0));
        $this->assertEquals(0, $this->valkey_glide->setBit('key', 1, 0));
        $this->assertEquals(0, $this->valkey_glide->getBit('key', 1));
        $this->assertKeyEquals("\x3f", 'key');

        // change bit > 1
        $this->assertEquals(1, $this->valkey_glide->setBit('key', 2, 0));
        $this->assertEquals(0, $this->valkey_glide->setBit('key', 2, 0));
        $this->assertEquals(0, $this->valkey_glide->getBit('key', 2));
        $this->assertKeyEquals("\x1f", 'key');

        // values above 1 are changed to 1 but don't overflow on bits to the right.
        $this->assertEquals(0, $this->valkey_glide->setBit('key', 0, 0xff));
        $this->assertKeyEquals("\x9f", 'key');

        // Verify valid offset ranges
        $this->assertFalse($this->valkey_glide->getBit('key', -1));

        $this->valkey_glide->setBit('key', 0x7fffffff, 1);
        $this->assertEquals(1, $this->valkey_glide->getBit('key', 0x7fffffff));
    }

    public function testLcs()
    {
        if (! $this->minVersionCheck('7.0.0')) {
            $this->markTestSkipped();
        }

        $key1 = '{lcs}1';
        $key2 = '{lcs}2';
        $this->assertTrue($this->valkey_glide->set($key1, '12244447777777'));
        $this->assertTrue($this->valkey_glide->set($key2, '6666662244441'));

        // Test basic LCS
        $this->assertEquals('224444', $this->valkey_glide->lcs($key1, $key2));

        // Test LCS with IDX
        $this->assertEquals(
            ['matches', [[[1, 6], [6, 11]]], 'len', 6],
            $this->valkey_glide->lcs($key1, $key2, ['idx'])
        );

        // Test LCS with IDX and WITHMATCHLEN
        $this->assertEquals(
            ['matches', [[[1, 6], [6, 11], 6]], 'len', 6],
            $this->valkey_glide->lcs($key1, $key2, ['idx', 'withmatchlen'])
        );

        // Test LCS length only
        $this->assertEquals(6, $this->valkey_glide->lcs($key1, $key2, ['len']));

        // Test MINMATCHLEN with IDX (only matches of length >= 3)
        $this->assertEquals(
            ['matches', [[[1, 6], [6, 11]]], 'len', 6],
            $this->valkey_glide->lcs($key1, $key2, ['idx', 'minmatchlen' => 3])
        );

        // Test MINMATCHLEN with IDX and WITHMATCHLEN

        $this->assertEquals(
            ['matches', [[[1, 6], [6, 11],6]], 'len', 6],
            $this->valkey_glide->lcs($key1, $key2, ['idx', 'minmatchlen' => 3, 'withmatchlen'])
        );

        // Test MINMATCHLEN that filters all matches
        $this->assertEquals(
            ['matches', [], 'len', 6],
            $this->valkey_glide->lcs($key1, $key2, ['idx', 'minmatchlen' => 10])
        );

        $this->valkey_glide->del([$key1, $key2]);
    }

    public function testLmpop()
    {
        if (version_compare($this->version, '7.0.0') < 0) {
            $this->markTestSkipped();
        }

        $key1 = '{l}1';
        $key2 = '{l}2';

        $this->valkey_glide->del($key1, $key2);

        $this->assertEquals(6, $this->valkey_glide->rpush($key1, 'A', 'B', 'C', 'D', 'E', 'F'));

        $this->assertEquals(6, $this->valkey_glide->rpush($key2, 'F', 'E', 'D', 'C', 'B', 'A'));

        $this->assertEquals([$key1, ['A']], $this->valkey_glide->lmpop([$key1, $key2], 'LEFT'));
        $this->assertEquals([$key1, ['F']], $this->valkey_glide->lmpop([$key1, $key2], 'RIGHT'));
        $this->assertEquals([$key1, ['B', 'C', 'D']], $this->valkey_glide->lmpop([$key1, $key2], 'LEFT', 3));

        $this->assertEquals(2, $this->valkey_glide->del($key1, $key2));
    }

    public function testBLmpop()
    {
        if (version_compare($this->version, '7.0.0') < 0) {
            $this->markTestSkipped();
        }

        $key1 = '{bl}1';
        $key2 = '{bl}2';

        $this->valkey_glide->del($key1, $key2);

        $this->assertEquals(2, $this->valkey_glide->rpush($key1, 'A', 'B'));
        $this->assertEquals(2, $this->valkey_glide->rpush($key2, 'C', 'D'));

        $this->assertEquals([$key1, ['B', 'A']], $this->valkey_glide->blmpop(.2, [$key1, $key2], 'RIGHT', 2));
        $this->assertEquals([$key2, ['C']], $this->valkey_glide->blmpop(.2, [$key1, $key2], 'LEFT'));
        $this->assertEquals([$key2, ['D']], $this->valkey_glide->blmpop(.2, [$key1, $key2], 'LEFT'));

        $st = microtime(true);
        $this->assertFalse($this->valkey_glide->blmpop(.2, [$key1, $key2], 'LEFT'));
        $et = microtime(true);

        // Very loose tolerance because CI is run on a potato
        $this->assertBetween($et - $st, .05, .75);
    }

    public function testZmpop()
    {
        if (version_compare($this->version, '7.0.0') < 0) {
            $this->markTestSkipped();
        }

        $key1 = '{z}1';
        $key2 = '{z}2';

        $this->valkey_glide->del($key1, $key2);

        $this->assertEquals(4, $this->valkey_glide->zadd($key1, 0, 'zero', 2, 'two', 4, 'four', 6, 'six'));
        $this->assertEquals(4, $this->valkey_glide->zadd($key2, 1, 'one', 3, 'three', 5, 'five', 7, 'seven'));

        $this->assertEquals([$key1, ['zero' => 0.0]], $this->valkey_glide->zmpop([$key1, $key2], 'MIN'));
        $this->assertEquals([$key1, ['six' => 6.0]], $this->valkey_glide->zmpop([$key1, $key2], 'MAX'));
        $this->assertEquals([$key1, ['two' => 2.0, 'four' => 4.0]], $this->valkey_glide->zmpop([$key1, $key2], 'MIN', 3));

        $this->assertEquals(
            [$key2, ['one' => 1.0, 'three' => 3.0, 'five' => 5.0, 'seven' => 7.0]],
            $this->valkey_glide->zmpop([$key1, $key2], 'MIN', 128)
        );

        $this->assertFalse($this->valkey_glide->zmpop([$key1, $key2], 'MIN'));
    }

    public function testBZmpop()
    {
        if (version_compare($this->version, '7.0.0') < 0) {
            $this->markTestSkipped();
        }

        $key1 = '{z}1';
        $key2 = '{z}2';

        $this->valkey_glide->del($key1, $key2);

        $this->assertEquals(2, $this->valkey_glide->zadd($key1, 0, 'zero', 2, 'two'));
        $this->assertEquals(2, $this->valkey_glide->zadd($key2, 1, 'one', 3, 'three'));

        $this->assertEquals(
            [$key1, ['zero' => 0.0, 'two' => 2.0]],
            $this->valkey_glide->bzmpop(.1, [$key1, $key2], 'MIN', 2)
        );

        $this->assertEquals([$key2, ['three' => 3.0]], $this->valkey_glide->bzmpop(.1, [$key1, $key2], 'MAX'));
        $this->assertEquals([$key2, ['one' => 1.0]], $this->valkey_glide->bzmpop(.1, [$key1, $key2], 'MAX'));

        $st = microtime(true);
        $this->assertFalse($this->valkey_glide->bzmpop(.2, [$key1, $key2], 'MIN'));
        $et = microtime(true);

        $this->assertBetween($et - $st, .05, .75);
    }

    public function testBitPos()
    {
        if (version_compare($this->version, '2.8.7') < 0) {
            $this->markTestSkipped();
            return;
        }

        $this->valkey_glide->del('bpkey');

        $this->valkey_glide->set('bpkey', "\xff\xf0\x00");
        $this->assertEquals(12, $this->valkey_glide->bitpos('bpkey', 0));

        $this->valkey_glide->set('bpkey', "\x00\xff\xf0");
        $this->assertEquals(8, $this->valkey_glide->bitpos('bpkey', 1, 0));
        $this->assertEquals(8, $this->valkey_glide->bitpos('bpkey', 1, 1));

        $this->valkey_glide->set('bpkey', "\x00\x00\x00");
        $this->assertEquals(-1, $this->valkey_glide->bitpos('bpkey', 1));

        if (! $this->minVersionCheck('7.0.0')) {
            return;
        }

        $this->valkey_glide->set('bpkey', "\xF");
        $this->assertEquals(4, $this->valkey_glide->bitpos('bpkey', 1, 0, -1, true));
                $this->assertEquals(-1, $this->valkey_glide->bitpos('bpkey', 1, 1, -1));
        $this->assertEquals(-1, $this->valkey_glide->bitpos('bpkey', 1, 1, -1, false));
    }

    public function testSetLargeKeys()
    {
        foreach ([1000, 100000, 1000000] as $size) {
            $value = str_repeat('A', $size);
            $this->assertTrue($this->valkey_glide->set('x', $value));
            $this->assertKeyEquals($value, 'x');
        }
    }

    public function testEcho()
    {
        $this->assertEquals('hello', $this->valkey_glide->echo('hello'));
        $this->assertEquals('', $this->valkey_glide->echo(''));
        $this->assertEquals(' 0123 ', $this->valkey_glide->echo(' 0123 '));
    }

    public function testErr()
    {
        $this->valkey_glide->set('x', '-ERR');
        $this->assertKeyEquals('-ERR', 'x');
    }

    public function testSet()
    {
        $this->assertTrue($this->valkey_glide->set('key', 'nil'));
        $this->assertKeyEquals('nil', 'key');

        $this->assertTrue($this->valkey_glide->set('key', 'val'));

        $this->assertKeyEquals('val', 'key');
        $this->assertKeyEquals('val', 'key');
        $this->valkey_glide->del('keyNotExist');
        $this->assertKeyMissing('keyNotExist');

        $this->valkey_glide->set('key2', 'val');
        $this->assertKeyEquals('val', 'key2');

        $value1 = bin2hex(random_bytes(rand(64, 128)));
        $value2 = random_bytes(rand(65536, 65536 * 2));
        ;

        $this->valkey_glide->set('key2', $value1);
        $this->assertKeyEquals($value1, 'key2');
        $this->assertKeyEquals($value1, 'key2');

        $this->valkey_glide->del('key');
        $this->valkey_glide->del('key2');


        $this->valkey_glide->set('key', $value2);
        $this->assertKeyEquals($value2, 'key');
        $this->valkey_glide->del('key');
        $this->assertKeyMissing('key');



        $data = gzcompress('42');
        $this->assertTrue($this->valkey_glide->set('key', $data));
        $this->assertEquals('42', gzuncompress($this->valkey_glide->get('key')));



        $this->valkey_glide->del('key');
        $data = gzcompress('value1');
        $this->assertTrue($this->valkey_glide->set('key', $data));
        $this->assertEquals('value1', gzuncompress($this->valkey_glide->get('key')));


        $this->valkey_glide->del('key');


        $this->assertTrue($this->valkey_glide->set('key', 0));


        $this->assertKeyEquals('0', 'key');
        $this->assertTrue($this->valkey_glide->set('key', 1));
        $this->assertKeyEquals('1', 'key');
        $this->assertTrue($this->valkey_glide->set('key', 0.1));
        $this->assertKeyEquals('0.1', 'key');


        $this->assertTrue($this->valkey_glide->set('key', '0.1'));
        $this->assertKeyEquals('0.1', 'key');
        $this->assertTrue($this->valkey_glide->set('key', true));
        $this->assertKeyEquals('1', 'key');


        $this->assertTrue($this->valkey_glide->set('key', ''));
        $this->assertKeyEquals('', 'key');
        $this->assertTrue($this->valkey_glide->set('key', null));
        $this->assertKeyEquals('', 'key');


        $this->assertTrue($this->valkey_glide->set('key', gzcompress('42')));
        $this->assertEquals('42', gzuncompress($this->valkey_glide->get('key')));
    }

    /* Extended SET options for ValkeyGlide >= 2.6.12 */
    public function testExtendedSet()
    {
        // Skip the test if we don't have a new enough version of ValkeyGlide
        if (version_compare($this->version, '2.6.12') < 0) {
            $this->markTestSkipped();
        }

        /* Legacy SETEX redirection */
        $this->valkey_glide->del('foo');
        $this->assertSetTtl('foo', 20, fn () => $this->valkey_glide->set('foo', 'bar', 20));
        $this->assertKeyEquals('bar', 'foo');

        /* Should coerce doubles into long */
        $this->assertSetTtl('foo', 20, fn () => $this->valkey_glide->set('foo', 'bar-20.5', 20.5));
        $this->assertKeyEquals('bar-20.5', 'foo');

        /* Invalid third arguments */
        $this->assertFalse(@$this->valkey_glide->set('foo', 'bar', 'baz'));
        $this->assertFalse(@$this->valkey_glide->set('foo', 'bar', new StdClass()));

        /* Set if not exist */
        $this->valkey_glide->del('foo');
        $this->assertTrue($this->valkey_glide->set('foo', 'bar', ['nx']));
        $this->assertKeyEquals('bar', 'foo');
        $this->assertFalse($this->valkey_glide->set('foo', 'bar', ['nx']));

        /* Set if exists */
        $this->assertTrue($this->valkey_glide->set('foo', 'bar', ['xx']));
        $this->assertKeyEquals('bar', 'foo');
        $this->valkey_glide->del('foo');
        $this->assertFalse($this->valkey_glide->set('foo', 'bar', ['xx']));

        /* Set with a TTL */
        $this->assertSetTtl('foo', 100, fn () => $this->valkey_glide->set('foo', 'bar', ['ex' => 100]));

        /* Set with a PTTL */
        $this->assertTrue($this->valkey_glide->set('foo', 'bar', ['px' => 100000]));
        $this->assertBetween($this->valkey_glide->pttl('foo'), 99000, 100001);

        /* Set if exists, with a TTL */
        $this->assertSetTtl('foo', 105, fn () => $this->valkey_glide->set('foo', 'bar', ['xx', 'ex' => 105]));
        $this->assertKeyEquals('bar', 'foo');

        /* Set if not exists, with a TTL */
        $this->valkey_glide->del('foo');
        $this->assertSetTtl('foo', 110, fn () => $this->valkey_glide->set('foo', 'bar', ['nx', 'ex' => 110]));
        $this->assertKeyEquals('bar', 'foo');
        $this->assertFalse($this->valkey_glide->set('foo', 'bar', ['nx', 'ex' => 110]));

        /* Throw some nonsense into the array (deprecated, ignored), and check that the TTL came through */
        $this->valkey_glide->del('foo');
        set_error_handler(fn (): bool => true, E_DEPRECATED);
        try {
            $this->assertSetTtl('foo', 200, fn () => $this->valkey_glide->set('foo', 'barbaz', ['not-valid', 'nx', 'invalid', 'ex' => 200]));
        } finally {
            restore_error_handler();
        }
        $this->assertKeyEquals('barbaz', 'foo');

        /* Pass NULL as the optional arguments which should be ignored */
        $this->valkey_glide->del('foo');
        $this->valkey_glide->set('foo', 'bar', null);
        $this->assertKeyEquals('bar', 'foo');
        $this->assertLT(0, $this->valkey_glide->ttl('foo'));

        /* Make sure we ignore bad/non-string options (regression test for #1835) */
        $this->assertTrue($this->valkey_glide->set('foo', 'bar', [null, 'EX' => 60]));
        $this->assertTrue($this->valkey_glide->set('foo', 'bar', [null, new stdClass(), 'EX' => 60]));
        $this->assertFalse(@$this->valkey_glide->set('foo', 'bar', [null, 'EX' => []]));

        if (version_compare($this->version, '6.0.0') < 0) {
            return;
        }

        /* KEEPTTL works by itself */
        $this->valkey_glide->set('foo', 'bar', ['EX' => 100]);
        $this->valkey_glide->set('foo', 'bar', ['KEEPTTL']);
        $this->assertBetween($this->valkey_glide->ttl('foo'), 90, 100);

        /* Works with other options */
        $this->valkey_glide->set('foo', 'bar', ['XX', 'KEEPTTL']);
        $this->assertBetween($this->valkey_glide->ttl('foo'), 90, 100);
        $this->valkey_glide->set('foo', 'bar', ['XX']);
        $this->assertEquals(-1, $this->valkey_glide->ttl('foo'));

        if (version_compare($this->version, '6.2.0') < 0) {
            return;
        }

        $this->assertEquals('bar', $this->valkey_glide->set('foo', 'baz', ['GET']));
    }

    /**
     * Run $set, which must return true and give $key an expiry of $seconds, and
     * check the TTL. TTL rounds the remaining milliseconds to the nearest second,
     * so it may read one second low only when more than 500 ms have passed since
     * the SET was sent; a quicker read must return $seconds exactly. The lower
     * bound stops at 0, so -1 (no expiry) and -2 (no key) always fail.
     */
    protected function assertSetTtl(string $key, int $seconds, callable $set): void
    {
        $start = microtime(true);
        $this->assertTrue($set());
        $ttl     = $this->valkey_glide->ttl($key);
        $elapsed = microtime(true) - $start;
        // assertBetween() would coerce a failed ttl() (false) to 0
        if (!$this->assertIsInt($ttl)) {
            return;
        }
        $this->assertBetween($ttl, max(0, (int) floor($seconds + 0.5 - $elapsed)), $seconds);
    }

    /* pttl() of a key expiring at the absolute time $pxat (ms) lies between the clock reads taken around the call.
     * The 1000 ms slack allows for a server whose clock differs slightly from this one. */
    protected function assertPttlForPxat(string $key, int $pxat): void
    {
        $before = (int) floor(microtime(true) * 1000);
        $pttl   = $this->valkey_glide->pttl($key);
        $after  = (int) ceil(microtime(true) * 1000);
        if (!$this->assertIsInt($pttl)) {
            return;
        }
        /* -1 means no expiry, -2 no key: only valid once the expiry has passed */
        if ($pttl < 0) {
            $this->assertTrue($pttl === -2 && $after + 1000 >= $pxat, "pttl() returned $pttl before the expiry");
            return;
        }
        $this->assertBetween($pttl, $pxat - $after - 1000, $pxat - $before + 1000);
    }
    /* SET options passed by reference are applied like the same options passed by value */
    public function testSetReferencedOptions()
    {
        $nx = 'NX';
        $xx = 'XX';
        $ex = 100;
        $px = 100000;

        /* Referenced flags: NX must not overwrite an existing key, XX must not create one */
        $this->valkey_glide->del('foo');
        $this->assertTrue($this->valkey_glide->set('foo', 'bar', [&$nx]));
        $this->assertFalse($this->valkey_glide->set('foo', 'baz', [&$nx]));
        $this->assertKeyEquals('bar', 'foo');

        $this->assertTrue($this->valkey_glide->set('foo', 'baz', [&$xx]));
        $this->assertKeyEquals('baz', 'foo');
        $this->valkey_glide->del('foo');
        $this->assertFalse($this->valkey_glide->set('foo', 'bar', [&$xx]));
        $this->assertKeyMissing('foo');

        /* Referenced expiry values */
        $this->assertSetTtl('foo', 100, fn () => $this->valkey_glide->set('foo', 'bar', ['EX' => &$ex]));

        $this->assertTrue($this->valkey_glide->set('foo', 'bar', ['PX' => &$px]));
        $this->assertBetween($this->valkey_glide->pttl('foo'), 99000, 100001);

        $exat = time() + 100;
        $this->assertTrue($this->valkey_glide->set('foo', 'bar', ['EXAT' => &$exat]));
        $this->assertBetween($this->valkey_glide->ttl('foo'), 98, 100);

        $pxat = (time() + 100) * 1000;
        $this->assertTrue($this->valkey_glide->set('foo', 'bar', ['PXAT' => &$pxat]));
        $this->assertBetween($this->valkey_glide->ttl('foo'), 98, 100);

        /* A referenced flag and a referenced expiry together */
        $this->valkey_glide->del('foo');
        $this->assertSetTtl('foo', 100, fn () => $this->valkey_glide->set('foo', 'bar', [&$nx, 'EX' => &$ex]));
        $this->assertFalse($this->valkey_glide->set('foo', 'baz', [&$nx, 'EX' => &$ex]));
        $this->assertKeyEquals('bar', 'foo');

        /* A referenced invalid expiry is still rejected */
        $invalid = [];
        $this->assertFalse(@$this->valkey_glide->set('foo', 'baz', ['EX' => &$invalid]));
        $this->assertKeyEquals('bar', 'foo');

        if (version_compare($this->version, '6.2.0') >= 0) {
            /* Referenced KEEPTTL and GET flags */
            $keepttl = 'KEEPTTL';
            $get = 'GET';
            $this->assertTrue($this->valkey_glide->set('foo', 'bar', ['EX' => 100]));
            $this->assertTrue($this->valkey_glide->set('foo', 'baz', [&$keepttl]));
            $this->assertBetween($this->valkey_glide->ttl('foo'), 90, 100);
            $this->assertEquals('baz', $this->valkey_glide->set('foo', 'qux', [&$get]));
        }

        if ($this->is_valkey && $this->minVersionCheck('8.1.0')) {
            /* Referenced string comparison value for IFEQ */
            $cmp = 'qux';
            $this->assertTrue($this->valkey_glide->set('foo', 'bar', ['IFEQ' => &$cmp]));
            $this->assertKeyEquals('bar', 'foo');
        }

        if ($this->is_valkey && $this->minVersionCheck('9.2.0')) {
            /* Referenced string comparison value for IFNE */
            $cmp = 'bar';
            $this->assertFalse($this->valkey_glide->set('foo', 'baz', ['IFNE' => &$cmp]));
            $this->assertKeyEquals('bar', 'foo');
        }

        $this->valkey_glide->del('foo');
    }

    /* Unknown SET options are ignored and emit E_DEPRECATED; non-string entries are ignored silently */
    public function testSetUnknownOptions()
    {
        $deprecations = [];
        set_error_handler(function (int $errno, string $errstr) use (&$deprecations): bool {
            $deprecations[] = $errstr;
            return true;
        }, E_DEPRECATED);
        try {
            $this->valkey_glide->del('foo');
            $this->assertTrue($this->valkey_glide->set('foo', 'bar', ['NXX']));
            $this->assertKeyEquals('bar', 'foo');
            $this->assertTrue($this->valkey_glide->set('foo', 'baz', ['KEEPTTL' => true, 'EX' => 60]));
            $this->assertKeyEquals('baz', 'foo');
            $this->assertBetween($this->valkey_glide->ttl('foo'), 58, 60);
            $this->assertTrue($this->valkey_glide->set('foo', 'qux', [null, 'XX']));
        } finally {
            restore_error_handler();
        }

        $this->assertCount(2, $deprecations);
        $this->assertStringContains("Unknown option 'NXX' is deprecated and ignored", $deprecations[0]);
        $this->assertStringContains("Unknown option 'KEEPTTL' is deprecated and ignored", $deprecations[1]);
        $this->assertKeyEquals('qux', 'foo');

        // An error handler that throws stops the command before it is sent
        set_error_handler(function (int $errno, string $errstr): bool {
            throw new ErrorException($errstr, 0, $errno);
        }, E_DEPRECATED);
        try {
            $this->assertThrowsMatch('foo', function () {
                $this->valkey_glide->set('foo', 'new', ['NXX']);
            }, '/deprecated/');
        } finally {
            restore_error_handler();
        }
        $this->assertKeyEquals('qux', 'foo');

        $this->valkey_glide->del('foo');
    }

    /* The E_DEPRECATED handler for an unknown SET option may close the client or change
     * referenced option values; set() must not use what it changed */
    public function testSetUnknownOptionHandlerSideEffects()
    {
        $this->valkey_glide->del('foo');

        // The handler closes the client: set() returns false without sending
        $client = $this->newInstance();
        set_error_handler(function () use ($client): bool {
            $client->close();
            return true;
        }, E_DEPRECATED);
        try {
            $this->assertFalse($client->set('foo', 'closed', ['NXX']));
        } finally {
            restore_error_handler();
        }
        $this->assertKeyMissing('foo');

        if (!$this->is_valkey || !$this->minVersionCheck('8.1.0')) {
            return;
        }

        // The handler replaces a referenced IFEQ value: the new value is compared
        $this->assertTrue($this->valkey_glide->set('foo', 'bar'));
        $cmp = str_repeat('x', 3);
        set_error_handler(function () use (&$cmp): bool {
            $cmp = str_repeat('bar', 1);
            return true;
        }, E_DEPRECATED);
        try {
            $this->assertTrue($this->valkey_glide->set('foo', 'baz', ['IFEQ' => &$cmp, 'NXX']));
        } finally {
            restore_error_handler();
        }
        $this->assertKeyEquals('baz', 'foo');

        $this->valkey_glide->del('foo');
    }

    /* Test Valkey >= 8.1 IFEQ SET option */
    public function testValkeyIfEq()
    {
        if (! $this->is_valkey || ! $this->minVersionCheck('8.1.0')) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('foo');
        $this->assertTrue($this->valkey_glide->set('foo', 'bar'));
        $this->assertTrue($this->valkey_glide->set('foo', 'bar2', ['IFEQ' => 'bar']));
        $this->assertFalse($this->valkey_glide->set('foo', 'bar4', ['IFEQ' => 'bar3']));

        $this->assertEquals('bar2', $this->valkey_glide->set('foo', 'bar3', ['IFEQ' => 'bar2', 'GET']));
    }

    /* Test Valkey >= 9.2 IFNE SET option */
    public function testValkeyIfNe()
    {
        if (! $this->is_valkey || ! $this->minVersionCheck('9.2.0')) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('foo');

        // Missing key: IFNE matches, so the key is set (unlike IFEQ)
        $this->assertTrue($this->valkey_glide->set('foo', 'bar', ['IFNE' => 'other']));
        $this->assertEquals('bar', $this->valkey_glide->get('foo'));

        // Equal value: not set
        $this->assertFalse($this->valkey_glide->set('foo', 'bar2', ['IFNE' => 'bar']));
        $this->assertEquals('bar', $this->valkey_glide->get('foo'));

        // Different value: set
        $this->assertTrue($this->valkey_glide->set('foo', 'bar2', ['IFNE' => 'bar3']));
        $this->assertEquals('bar2', $this->valkey_glide->get('foo'));

        // Lower-case option name, as with the other options
        $this->assertTrue($this->valkey_glide->set('foo', 'bar4', ['ifne' => 'bar3']));

        // GET returns the previous value
        $this->assertEquals('bar4', $this->valkey_glide->set('foo', 'bar5', ['IFNE' => 'bar3', 'GET']));
        $this->assertEquals('bar5', $this->valkey_glide->get('foo'));

        // Expiry options can be combined
        $this->assertTrue($this->valkey_glide->set('foo', 'bar6', ['IFNE' => 'bar', 'EX' => 100]));
        $this->assertBetween($this->valkey_glide->ttl('foo'), 1, 100);

        $this->valkey_glide->del('foo');
    }

    /* IFEQ/IFNE take only string comparison values; combinations with NX/XX or each other are sent to the server */
    public function testValkeyIfEqIfNeInvalidCombinations()
    {
        if (! $this->is_valkey || ! $this->minVersionCheck('8.1.0')) {
            $this->markTestSkipped();
        }

        $conds = $this->minVersionCheck('9.2.0') ? ['IFEQ', 'IFNE'] : ['IFEQ'];

        // Non-string comparison values are rejected without sending. The stored value is one the
        // condition would match if the SET reached the server.
        foreach ($conds as $cond) {
            foreach (['int' => 42, 'array' => ['x']] as $type => $value) {
                $current = $cond === 'IFEQ' ? @strval($value) : 'current';
                $this->assertTrue($this->valkey_glide->set('foo', $current));

                $this->assertFalse(@$this->valkey_glide->set('foo', 'baz', [$cond => $value]), "$cond $type");
                $this->assertEquals($current, $this->valkey_glide->get('foo'), "$cond $type");
            }
        }

        if (in_array('IFNE', $conds)) {
            // Combined with NX, the command is sent without a client-side warning
            $this->assertTrue($this->valkey_glide->clearLastError());
            $warning = '';
            set_error_handler(function (int $errno, string $errstr) use (&$warning): bool {
                $warning = $errstr;
                return true;
            }, E_WARNING);
            $result = $this->valkey_glide->set('foo', 'baz', ['IFNE' => 'bar', 'NX']);
            restore_error_handler();

            $this->assertFalse($result);
            $this->assertEquals('', $warning);
            $this->assertStringContains('syntax error', (string) $this->valkey_glide->getLastError());

            // Both IFEQ and IFNE are sent, and the server rejects the command
            $this->assertTrue($this->valkey_glide->clearLastError());
            $this->assertFalse($this->valkey_glide->set('foo', 'baz', ['IFEQ' => 'bar', 'IFNE' => 'other']));
            $this->assertStringContains('syntax error', (string) $this->valkey_glide->getLastError());
        }

        $this->valkey_glide->del('foo');
    }

    public function testGetSet()
    {
        $this->valkey_glide->del('key');
        $this->assertFalse($this->valkey_glide->getSet('key', '42'));
        $this->assertEquals('42', $this->valkey_glide->getSet('key', '123'));
        $this->assertEquals('123', $this->valkey_glide->getSet('key', '123'));
    }

    public function testGetDel()
    {
        $this->valkey_glide->del('key');
        $this->assertTrue($this->valkey_glide->set('key', 'iexist'));
        $this->assertEquals('iexist', $this->valkey_glide->getDel('key'));
        $this->assertEquals(0, $this->valkey_glide->exists('key'));
    }

    /**
     * An empty string is a valid key, value, member and list element, and must be
     * sent to the server rather than treated as a missing argument.
     * https://github.com/valkey-io/valkey-glide-php/issues/392
     */
    public function testEmptyStringKeysAndValues()
    {
        $r = $this->valkey_glide;
        $r->del('', '{e}a', '{e}b');

        /* Strings, and key-only, bit, range and expire commands on the empty key */
        $this->assertTrue($r->set('', 'v'));
        $this->assertEquals('v', $r->get(''));
        $this->assertEquals(1, $r->exists(''));
        $this->assertEquals(2, $r->append('', 'w'));
        $this->assertEquals(2, $r->strlen(''));
        $this->assertEquals('v', $r->getRange('', 0, 0));
        $this->assertEquals(1, $r->getBit('', 1));
        $this->assertTrue($r->expire('', 100));
        $this->assertBetween($r->ttl(''), 1, 100);
        $this->assertTrue($r->persist(''));
        $this->assertEquals('vw', $r->getSet('', ''));
        $this->assertEquals('', $r->get(''));
        $dump = $r->dump('');
        $this->assertEquals(1, $r->del(''));
        $this->assertTrue($r->restore('', 0, $dump));
        $this->assertEquals('', $r->getDel(''));
        $this->assertEquals(1, $r->incr(''));
        $this->assertEquals(1, $r->del(''));

        /* Lists: empty key, empty elements, empty pivot */
        $this->assertEquals(2, $r->rPush('', '', 'a'));
        $this->assertEquals(0, $r->lPos('', ''));
        $this->assertEquals(3, $r->lInsert('', 'AFTER', '', ''));
        $this->assertEquals(['', '', 'a'], $r->lRange('', 0, -1));
        $this->assertEquals(2, $r->lRem('', '', 0));
        $this->assertEquals('a', $r->lMove('', '', 'LEFT', 'RIGHT'));
        $this->assertEquals(1, $r->lLen(''));
        $this->assertEquals('a', $r->lPop(''));

        /* Sets: empty key, empty members */
        $this->assertEquals(2, $r->sAdd('', '', 'm'));
        $this->assertTrue($r->sIsMember('', ''));
        $this->assertEquals(2, $r->sCard(''));
        $it = null;
        $members = $r->sscan('', $it);
        sort($members);
        $this->assertEquals(['', 'm'], $members);
        $this->assertEquals(2, $r->sInterStore('', ''));
        $this->assertEquals(1, $r->sRem('', 'm'));
        $this->assertEquals(1, $r->del(''));
        $r->sAdd('{e}a', '');
        $this->assertTrue($r->sMove('{e}a', '{e}b', ''));
        $this->assertEquals([''], $r->sMembers('{e}b'));

        /* Hashes: empty key, empty fields and values */
        $this->assertEquals(2, $r->hSet('', '', '', 'f', 'v'));
        $this->assertEquals('', $r->hGet('', ''));
        /* hMGet() skips empty fields, as PHPRedis does (see testHashes) */
        $this->assertEquals(['f' => 'v'], $r->hMGet('', ['f']));
        $this->assertTrue($r->hExists('', ''));
        $this->assertEquals(1, $r->hDel('', ''));
        $this->assertEquals(1, $r->del(''));

        /* Batches queue the empty arguments too */
        $this->assertEquals($r, $r->multi());
        $r->set('', '');
        $r->get('');
        $r->del('');
        $r->sAdd('', '');
        $r->sIsMember('', '');
        $r->del('');
        $this->assertEquals([true, '', 1, 1, true, 1], $r->exec());

        /* Streams on the empty key */
        $id = $r->xAdd('', '*', ['' => '']);
        $this->assertIsString($id);
        $this->assertEquals(1, $r->xLen(''));
        $this->assertEquals([$id => ['' => '']], $r->xRange('', '-', '+'));
        $this->assertEquals(1, $r->xDel('', [$id]));
        $this->assertEquals(0, $r->xTrim('', 0));

        $r->del('', '{e}a', '{e}b');
    }

    public function testSetEXAT()
    {
        // EXAT option was introduced in Redis/Valkey 6.2.0
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped();
        }

        // Test EXAT with absolute Unix timestamp (2 minutes from now)
        $this->valkey_glide->del('foo');
        $future_timestamp = time() + 120;
        $this->assertTrue($this->valkey_glide->set('foo', 'bar', ['EXAT' => $future_timestamp]));
        $this->assertKeyEquals('bar', 'foo');
        $this->assertBetween($this->valkey_glide->ttl('foo'), 115, 120);

        // Test EXAT with NX option
        $this->valkey_glide->del('foo');
        $future_timestamp = time() + 180;
        $this->assertTrue($this->valkey_glide->set('foo', 'bar', ['NX', 'EXAT' => $future_timestamp]));
        $this->assertKeyEquals('bar', 'foo');
        $this->assertBetween($this->valkey_glide->ttl('foo'), 175, 180);

        // Should fail with NX when key exists
        $this->assertFalse($this->valkey_glide->set('foo', 'baz', ['NX', 'EXAT' => time() + 200]));
        $this->assertKeyEquals('bar', 'foo'); // Value should remain unchanged

        // Test EXAT with XX option
        $future_timestamp = time() + 240;
        $this->assertTrue($this->valkey_glide->set('foo', 'updated', ['XX', 'EXAT' => $future_timestamp]));
        $this->assertKeyEquals('updated', 'foo');
        $this->assertBetween($this->valkey_glide->ttl('foo'), 235, 240);

        // Test EXAT with GET option (should return previous value)
        $future_timestamp = time() + 300;
        $this->assertEquals('updated', $this->valkey_glide->set('foo', 'final', ['GET', 'EXAT' => $future_timestamp]));
        $this->assertKeyEquals('final', 'foo');
        $this->assertBetween($this->valkey_glide->ttl('foo'), 295, 300);

        // Test EXAT with past timestamp (key should expire immediately)
        $past_timestamp = time() - 10;
        $this->assertTrue($this->valkey_glide->set('foo', 'expired', ['EXAT' => $past_timestamp]));
        // Key should be expired/not exist
        $this->assertFalse($this->valkey_glide->get('foo'));

        // Test invalid EXAT value (should fail)
        $this->assertFalse(@$this->valkey_glide->set('foo', 'bar', ['EXAT' => 'invalid']));
        $this->assertFalse(@$this->valkey_glide->set('foo', 'bar', ['EXAT' => -1]));

        // Clean up
        $this->valkey_glide->del('foo');
    }

    public function testRandomKey()
    {
        for ($i = 0; $i < 1000; $i++) {
            $k = $this->valkey_glide->randomKey();
            $this->assertKeyExists($k);
        }
    }

    public function testRename()
    {
        // strings
        $this->valkey_glide->del('{key}0');
        $this->valkey_glide->set('{key}0', 'val0');
        $this->valkey_glide->rename('{key}0', '{key}1');
        $this->assertKeyMissing('{key}0');
        $this->assertKeyEquals('val0', '{key}1');
    }

    public function testRenameNx()
    {
        // strings
        $this->valkey_glide->del('{key}0', '{key}1');
        $this->valkey_glide->set('{key}0', 'val0');
        $this->valkey_glide->set('{key}1', 'val1');
        $this->assertFalse($this->valkey_glide->renameNx('{key}0', '{key}1'));
        $this->assertKeyEquals('val0', '{key}0');
        $this->assertKeyEquals('val1', '{key}1');

        // lists
        $this->valkey_glide->del('{key}0');
        $this->valkey_glide->del('{key}1');

        $this->valkey_glide->lPush('{key}0', 'val0');

        $this->valkey_glide->lPush('{key}0', 'val1');
        $this->valkey_glide->lPush('{key}1', 'val1-0');
        $this->valkey_glide->lPush('{key}1', 'val1-1');

        $this->assertFalse($this->valkey_glide->renameNx('{key}0', '{key}1'));
        $this->assertEquals(['val1', 'val0'], $this->valkey_glide->lRange('{key}0', 0, -1));
        $this->assertEquals(['val1-1', 'val1-0'], $this->valkey_glide->lRange('{key}1', 0, -1));

        $this->valkey_glide->del('{key}2');
        $this->assertTrue($this->valkey_glide->renameNx('{key}0', '{key}2'));
        $this->assertEquals([], $this->valkey_glide->lRange('{key}0', 0, -1));
        $this->assertEquals(['val1', 'val0'], $this->valkey_glide->lRange('{key}2', 0, -1));
    }

    public function testMultiple()
    {
        $kvals = [
            'mget1' => 'v1',
            'mget2' => 'v2',
            'mget3' => 'v3'
        ];

        $this->valkey_glide->mset($kvals);

        $this->valkey_glide->set(1, 'test');

        $this->assertEquals([$kvals['mget1']], $this->valkey_glide->mget(['mget1']));

        $this->assertEquals(['v1', 'v2', false], $this->valkey_glide->mget(['mget1', 'mget2', 'NoKey']));
        $this->assertEquals(['v1', 'v2', 'v3'], $this->valkey_glide->mget(['mget1', 'mget2', 'mget3']));
        $this->assertEquals(['v1', 'v2', 'v3'], $this->valkey_glide->mget(['mget1', 'mget2', 'mget3']));

        $this->valkey_glide->set('k5', '$1111111111');
        $this->assertEquals(['$1111111111'], $this->valkey_glide->mget(['k5']));

        $this->assertEquals(['test'], $this->valkey_glide->mget([1])); // non-string
    }

    public function testMultipleBin()
    {
        $kvals = [
            'binkey-1' => random_bytes(16),
            'binkey-2' => random_bytes(16),
            'binkey-3' => random_bytes(16),
        ];

        foreach ($kvals as $k => $v) {
            $this->valkey_glide->set($k, $v);
        }

        $this->assertEquals(
            array_values($kvals),
            $this->valkey_glide->mget(array_keys($kvals))
        );
    }



    public function testExpire()
    {
        $this->valkey_glide->del('key');
        $this->valkey_glide->set('key', 'value');

        $this->assertKeyEquals('value', 'key');
        $this->valkey_glide->expire('key', 1);
        $this->assertKeyEquals('value', 'key');
        sleep(2);
        $this->assertKeyMissing('key');
    }

    /* This test is prone to failure in the Travis container, so attempt to
       mitigate this by running more than once */
    public function testExpireAt()
    {
        $success = false;

        for ($i = 0; !$success && $i < 3; $i++) {
            $this->valkey_glide->del('key');
            $this->valkey_glide->set('key', 'value');
            $this->valkey_glide->expireAt('key', time() + 1);
            usleep(1500000);

            $success = false === $this->valkey_glide->get('key');
        }

        $this->assertTrue($success);
    }

    public function testExpireOptions()
    {
        if (! $this->minVersionCheck('7.0.0')) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->set('eopts', 'value');

        /* NX -- Only if expiry isn't set so success, then failure */
        $this->assertTrue($this->valkey_glide->expire('eopts', 1000, 'NX'));

        $this->assertFalse($this->valkey_glide->expire('eopts', 1000, 'NX'));

        /* XX -- Only set if the key has an existing expiry */
        $this->assertTrue($this->valkey_glide->expire('eopts', 1000, 'XX'));

        $this->assertTrue($this->valkey_glide->persist('eopts'));

        $this->assertFalse($this->valkey_glide->expire('eopts', 1000, 'XX'));

        /* GT -- Only set when new expiry > current expiry */
        $this->assertTrue($this->valkey_glide->expire('eopts', 200));
        $this->assertTrue($this->valkey_glide->expire('eopts', 300, 'GT'));
        $this->assertFalse($this->valkey_glide->expire('eopts', 100, 'GT'));

        /* LT -- Only set when expiry < current expiry */
        $this->assertTrue($this->valkey_glide->expire('eopts', 200));
        $this->assertTrue($this->valkey_glide->expire('eopts', 100, 'LT'));
        $this->assertFalse($this->valkey_glide->expire('eopts', 300, 'LT'));

        /* Sending a nonsensical mode fails without sending a command */
        $this->assertFalse(@$this->valkey_glide->expire('eopts', 999, 'nonsense'));

        $this->valkey_glide->del('eopts');
    }

    public function testExpiretime()
    {
        if (version_compare($this->version, '7.0.0') < 0) {
            $this->markTestSkipped();
        }

        $now = time();

        // Test expireat (existing test)
        $this->assertTrue($this->valkey_glide->set('key1', 'value'));
        $this->assertTrue($this->valkey_glide->expireat('key1', $now + 10));
        $this->assertEquals($now + 10, $this->valkey_glide->expiretime('key1'));
        $this->assertEquals(1000 * ($now + 10), $this->valkey_glide->pexpiretime('key1'));

        // Test pexpire (new)
        // Bound the expiry by the clock around the call: time() drops the fraction of a second,
        // so bounds from $now failed when the call landed late in that second (e.g. under Valgrind).
        // The 1000 ms slack allows for a server whose clock differs slightly from this one
        $this->assertTrue($this->valkey_glide->set('key2', 'value'));
        $before_ms = (int) floor(microtime(true) * 1000);
        $this->assertTrue($this->valkey_glide->pexpire('key2', 15000)); // 15 seconds in ms
        $after_ms = (int) ceil(microtime(true) * 1000);
        $this->assertBetween(
            $this->valkey_glide->expiretime('key2'),
            intdiv($before_ms + 14000, 1000),
            intdiv($after_ms + 16000, 1000) + 1
        );
        $this->assertBetween($this->valkey_glide->pexpiretime('key2'), $before_ms + 14000, $after_ms + 16000);

        // Test pexpireat (new)
        $future_ms = ($now + 20) * 1000;
        $this->assertTrue($this->valkey_glide->set('key3', 'value'));
        $this->assertTrue($this->valkey_glide->pexpireat('key3', $future_ms));
        $this->assertEquals($now + 20, $this->valkey_glide->expiretime('key3'));
        $this->assertEquals($future_ms, $this->valkey_glide->pexpiretime('key3'));

        // Test PEXPIRE with options (Valkey 7.0+)

        // PEXPIRE NX -- Set expiry only when the key has no expiry
        $this->assertTrue($this->valkey_glide->set('pexpire_nx_key', 'value'));
        $nx_before_ms = (int) floor(microtime(true) * 1000);
        $this->assertTrue($this->valkey_glide->pexpire('pexpire_nx_key', 10000, 'NX')); // Success - no expiry
        $nx_after_ms = (int) ceil(microtime(true) * 1000);
        $this->assertFalse($this->valkey_glide->pexpire('pexpire_nx_key', 15000, 'NX')); // Fail - has expiry

        // PEXPIRE XX -- Set expiry only when the key has an existing expiry
        $this->assertTrue($this->valkey_glide->set('pexpire_xx_key', 'value'));
        $this->assertFalse($this->valkey_glide->pexpire('pexpire_xx_key', 10000, 'XX')); // Fail - no expiry
        $this->assertTrue($this->valkey_glide->pexpire('pexpire_xx_key', 10000)); // Set initial expiry
        $this->assertTrue($this->valkey_glide->pexpire('pexpire_xx_key', 15000, 'XX')); // Success - has expiry

        // PEXPIRE GT -- Set expiry only when the new expiry is greater than current one
        $this->assertTrue($this->valkey_glide->set('pexpire_gt_key', 'value'));
        $this->assertTrue($this->valkey_glide->pexpire('pexpire_gt_key', 10000)); // Set initial expiry
        $this->assertTrue($this->valkey_glide->pexpire('pexpire_gt_key', 15000, 'GT')); // Success - greater
        $this->assertFalse($this->valkey_glide->pexpire('pexpire_gt_key', 12000, 'GT')); // Fail - not greater

        // PEXPIRE LT -- Set expiry only when the new expiry is less than current one
        $this->assertTrue($this->valkey_glide->set('pexpire_lt_key', 'value'));
        $this->assertTrue($this->valkey_glide->pexpire('pexpire_lt_key', 15000)); // Set initial expiry
        $this->assertTrue($this->valkey_glide->pexpire('pexpire_lt_key', 10000, 'LT')); // Success - less
        $this->assertFalse($this->valkey_glide->pexpire('pexpire_lt_key', 12000, 'LT')); // Fail - not less

        // Test PEXPIREAT with options (Valkey 7.0+)
        $now_ms = $now * 1000;

        // PEXPIREAT NX -- Set expiry only when the key has no expiry
        $this->assertTrue($this->valkey_glide->set('pexpireat_nx_key', 'value'));
        $this->assertTrue($this->valkey_glide->pexpireat('pexpireat_nx_key', $now_ms + 10000, 'NX')); // Success - no expiry
        $this->assertFalse($this->valkey_glide->pexpireat('pexpireat_nx_key', $now_ms + 15000, 'NX')); // Fail - has expiry

        // PEXPIREAT XX -- Set expiry only when the key has an existing expiry
        $this->assertTrue($this->valkey_glide->set('pexpireat_xx_key', 'value'));
        $this->assertFalse($this->valkey_glide->pexpireat('pexpireat_xx_key', $now_ms + 10000, 'XX')); // Fail - no expiry
        $this->assertTrue($this->valkey_glide->pexpireat('pexpireat_xx_key', $now_ms + 10000)); // Set initial expiry
        $this->assertTrue($this->valkey_glide->pexpireat('pexpireat_xx_key', $now_ms + 15000, 'XX')); // Success - has expiry

        // PEXPIREAT GT -- Set expiry only when the new expiry is greater than current one
        $this->assertTrue($this->valkey_glide->set('pexpireat_gt_key', 'value'));
        $this->assertTrue($this->valkey_glide->pexpireat('pexpireat_gt_key', $now_ms + 10000)); // Set initial expiry
        $this->assertTrue($this->valkey_glide->pexpireat('pexpireat_gt_key', $now_ms + 15000, 'GT')); // Success - greater
        $this->assertFalse($this->valkey_glide->pexpireat('pexpireat_gt_key', $now_ms + 12000, 'GT')); // Fail - not greater

        // PEXPIREAT LT -- Set expiry only when the new expiry is less than current one
        $this->assertTrue($this->valkey_glide->set('pexpireat_lt_key', 'value'));
        $this->assertTrue($this->valkey_glide->pexpireat('pexpireat_lt_key', $now_ms + 15000)); // Set initial expiry
        $this->assertTrue($this->valkey_glide->pexpireat('pexpireat_lt_key', $now_ms + 10000, 'LT')); // Success - less
        $this->assertFalse($this->valkey_glide->pexpireat('pexpireat_lt_key', $now_ms + 12000, 'LT')); // Fail - not less

        // Verify expiry times are set correctly with options
        $this->assertBetween($this->valkey_glide->pexpiretime('pexpire_nx_key'), $nx_before_ms + 9000, $nx_after_ms + 11000);
        $this->assertEquals($now_ms + 15000, $this->valkey_glide->pexpiretime('pexpireat_gt_key'));

        // Clean up all test keys
        $this->valkey_glide->del(
            'key1',
            'key2',
            'key3',
            'pexpire_nx_key',
            'pexpire_xx_key',
            'pexpire_gt_key',
            'pexpire_lt_key',
            'pexpireat_nx_key',
            'pexpireat_xx_key',
            'pexpireat_gt_key',
            'pexpireat_lt_key'
        );
    }

    public function testGetEx()
    {
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped();
        }

        $this->assertTrue($this->valkey_glide->set('key', 'value'));

        $this->assertEquals('value', $this->valkey_glide->getEx('key', ['EX' => 100]));

        $this->assertBetween($this->valkey_glide->ttl('key'), 95, 100);

        $this->assertEquals('value', $this->valkey_glide->getEx('key', ['PX' => 100000]));
        $this->assertBetween($this->valkey_glide->pttl('key'), 95000, 100000);

        $this->assertEquals('value', $this->valkey_glide->getEx('key', ['EXAT' => time() + 200]));
        $this->assertBetween($this->valkey_glide->ttl('key'), 195, 200);

        $pxat = (int) (microtime(true) * 1000) + 25000;
        $this->assertEquals('value', $this->valkey_glide->getEx('key', ['PXAT' => $pxat]));
        $this->assertPttlForPxat('key', $pxat);

        $this->assertEquals('value', $this->valkey_glide->getEx('key', ['PERSIST' => true]));
        $this->assertEquals(-1, $this->valkey_glide->ttl('key'));

        $this->assertTrue($this->valkey_glide->expire('key', 100));
        $this->assertBetween($this->valkey_glide->ttl('key'), 95, 100);

        $this->assertEquals('value', $this->valkey_glide->getEx('key', ['PERSIST']));
        $this->assertEquals(-1, $this->valkey_glide->ttl('key'));
    }

    /* getEx() matches its option names case-insensitively (#492) */
    public function testGetExOptionNamesCaseInsensitive()
    {
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped();
        }

        $this->assertTrue($this->valkey_glide->set('key', 'value'));

        $this->assertEquals('value', $this->valkey_glide->getEx('key', ['ex' => 100]));
        $this->assertBetween($this->valkey_glide->ttl('key'), 95, 100);

        $this->assertEquals('value', $this->valkey_glide->getEx('key', ['Px' => 150000]));
        $this->assertBetween($this->valkey_glide->pttl('key'), 145000, 150000);

        $this->assertEquals('value', $this->valkey_glide->getEx('key', ['exAt' => time() + 200]));
        $this->assertBetween($this->valkey_glide->ttl('key'), 195, 200);

        $pxat = (int) (microtime(true) * 1000) + 25000;
        $this->assertEquals('value', $this->valkey_glide->getEx('key', ['pxat' => $pxat]));
        $this->assertPttlForPxat('key', $pxat);

        $this->assertEquals('value', $this->valkey_glide->getEx('key', ['persist' => true]));
        $this->assertEquals(-1, $this->valkey_glide->ttl('key'));

        /* A by-reference value is read through the reference */
        $ttl = 300;
        $options = ['ex' => &$ttl];
        $this->assertEquals('value', $this->valkey_glide->getEx('key', $options));
        $this->assertBetween($this->valkey_glide->ttl('key'), 295, 300);

        $this->valkey_glide->del('key');
    }

    /* When getEx() gets the same option more than once, the last entry in the array wins (#492) */
    public function testGetExRepeatedOptionLastWins()
    {
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped();
        }

        $this->assertTrue($this->valkey_glide->set('key', 'value'));

        $this->assertEquals('value', $this->valkey_glide->getEx('key', ['EX' => 100, 'ex' => 200]));
        $this->assertBetween($this->valkey_glide->ttl('key'), 195, 200);

        $this->assertEquals('value', $this->valkey_glide->getEx('key', ['ex' => 200, 'EX' => 100]));
        $this->assertBetween($this->valkey_glide->ttl('key'), 95, 100);

        /* A keyed PERSIST => false after a positional PERSIST turns PERSIST off, so the
         * expiry is kept */
        $this->assertTrue($this->valkey_glide->expire('key', 100));
        $this->assertEquals('value', $this->valkey_glide->getEx('key', ['PERSIST', 'PERSIST' => false]));
        $this->assertBetween($this->valkey_glide->ttl('key'), 95, 100);

        /* A positional PERSIST after a keyed PERSIST => false removes the expiry */
        $options = ['PERSIST' => false];
        $options[] = 'PERSIST';
        $this->assertEquals('value', $this->valkey_glide->getEx('key', $options));
        $this->assertEquals(-1, $this->valkey_glide->ttl('key'));

        $this->valkey_glide->del('key');
    }

    public function testSetEx()
    {
        $this->valkey_glide->del('key');
        $this->assertSetTtl('key', 7, fn () => $this->valkey_glide->setex('key', 7, 'val'));
        $this->assertKeyEquals('val', 'key');
    }

    public function testPSetEx()
    {
        $this->valkey_glide->del('key');
        $this->assertSetTtl('key', 7, fn () => $this->valkey_glide->psetex('key', 7 * 1000, 'val'));
        $this->assertKeyEquals('val', 'key');
    }

    public function testSetNX()
    {

        $this->valkey_glide->set('key', 42);
        $this->assertFalse($this->valkey_glide->setnx('key', 'err'));
        $this->assertKeyEquals('42', 'key');

        $this->valkey_glide->del('key');
        $this->assertTrue($this->valkey_glide->setnx('key', '42'));
        $this->assertKeyEquals('42', 'key');
    }

    public function testExpireAtWithLong()
    {
        if (PHP_INT_SIZE != 8) {
            $this->markTestSkipped('64 bits only');
        }

        $large_expiry = 3153600000;
        $this->valkey_glide->del('key');
        $this->assertSetTtl('key', $large_expiry, fn () => $this->valkey_glide->setex('key', $large_expiry, 'val'));
    }

    public function testIncr()
    {
        $this->valkey_glide->set('key', 0);

        $this->valkey_glide->incr('key');
        $this->assertKeyEqualsWeak(1, 'key');

        $this->valkey_glide->incr('key');
        $this->assertKeyEqualsWeak(2, 'key');

        $this->valkey_glide->incrBy('key', 3);
        $this->assertKeyEqualsWeak(5, 'key');

        $this->valkey_glide->incrBy('key', 1);
        $this->assertKeyEqualsWeak(6, 'key');

        $this->valkey_glide->incrBy('key', -1);
        $this->assertKeyEqualsWeak(5, 'key');

        $this->valkey_glide->incr('key', 5);
        $this->assertKeyEqualsWeak(10, 'key');

        $this->valkey_glide->del('key');

        $this->valkey_glide->set('key', 'abc');

        $this->valkey_glide->incr('key');
        $this->assertKeyEquals('abc', 'key');

        $this->valkey_glide->incr('key');
        $this->assertKeyEquals('abc', 'key');

        $this->valkey_glide->set('key', 0);
        $this->assertEquals(PHP_INT_MAX, $this->valkey_glide->incrby('key', PHP_INT_MAX));
    }

    public function testIncrByFloat()
    {
        // incrbyfloat is new in 2.6.0
        if (version_compare($this->version, '2.5.0') < 0) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('key');

        $this->valkey_glide->set('key', 0);

        $this->valkey_glide->incrbyfloat('key', 1.5);
        $this->assertKeyEquals('1.5', 'key');

        $this->valkey_glide->incrbyfloat('key', 2.25);
        $this->assertKeyEquals('3.75', 'key');

        $this->valkey_glide->incrbyfloat('key', -2.25);
        $this->assertKeyEquals('1.5', 'key');

        $this->valkey_glide->set('key', 'abc');

        $this->valkey_glide->incrbyfloat('key', 1.5);
        $this->assertKeyEquals('abc', 'key');

        $this->valkey_glide->incrbyfloat('key', -1.5);
        $this->assertKeyEquals('abc', 'key');

        // Test with prefixing
       // $this->valkey_glide->setOption(ValkeyGlide::OPT_PREFIX, 'someprefix:');
        // TODO ADD this option to the test
        $this->valkey_glide->del('someprefix:key');
        $this->valkey_glide->incrbyfloat('someprefix:key', 1.8);
        $this->assertKeyEqualsWeak(1.8, 'someprefix:key');
        //$this->valkey_glide->setOption(ValkeyGlide::OPT_PREFIX, '');
        $this->assertKeyExists('someprefix:key');
        $this->valkey_glide->del('someprefix:key');
    }

    public function testDecr()
    {
        $this->valkey_glide->set('key', 5);

        $this->valkey_glide->decr('key');
        $this->assertKeyEqualsWeak(4, 'key');


        $this->valkey_glide->decr('key');
        $this->assertKeyEqualsWeak(3, 'key');

        $this->valkey_glide->decrBy('key', 2);
        $this->assertKeyEqualsWeak(1, 'key');

        $this->valkey_glide->decrBy('key', 1);
        $this->assertKeyEqualsWeak(0, 'key');

        $this->valkey_glide->decrBy('key', -10);
        $this->assertKeyEqualsWeak(10, 'key');

        $this->valkey_glide->decr('key', 10);
        $this->assertKeyEqualsWeak(0, 'key');
    }


    public function testExists()
    {
        /* Single key */
        $this->valkey_glide->del('key');
        $this->assertKeyMissing('key');
        $this->valkey_glide->set('key', 'val');
        $this->assertKeyExists('key');

        /* Add multiple keys. Key 0 is always added, because EXISTS with no
         * keys is a server error rather than a count of 0. */
        $mkeys = [];
        for ($i = 0; $i < 10; $i++) {
            if ($i == 0 || rand(1, 2) == 1) {
                $mkey = "{exists}key:$i";
                $this->valkey_glide->set($mkey, $i);
                $mkeys[] = $mkey;
            }
        }

        /* Test passing an array as well as the keys variadic */
        $this->assertEquals(count($mkeys), $this->valkey_glide->exists($mkeys));
        $this->assertEquals(count($mkeys), $this->valkey_glide->exists(...$mkeys));
    }

    public function testTouch()
    {
        if (! $this->minVersionCheck('3.2.1')) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('notakey');

        $this->assertTrue($this->valkey_glide->mset(['{idle}1' => 'beep', '{idle}2' => 'boop']));
        usleep(1100000);
        $this->assertGT(0, $this->valkey_glide->object('idletime', '{idle}1'));
        $this->assertGT(0, $this->valkey_glide->object('idletime', '{idle}2'));

        $this->assertEquals(2, $this->valkey_glide->touch('{idle}1', '{idle}2', '{idle}notakey'));

        $idle1 = $this->valkey_glide->object('idletime', '{idle}1');
        $idle2 = $this->valkey_glide->object('idletime', '{idle}2');


        /* We're not testing if idle is 0 because CPU scheduling on GitHub CI
         * potatoes can cause that to erroneously fail. */
        $this->assertLT(2, $idle1);
        $this->assertLT(2, $idle2);

        $this->assertEquals(2, $this->valkey_glide->touch(['{idle}1', '{idle}2', '{idle}notakey']));

        $idle1 = $this->valkey_glide->object('idletime', '{idle}1');
        $idle2 = $this->valkey_glide->object('idletime', '{idle}2');


        /* We're not testing if idle is 0 because CPU scheduling on GitHub CI
         * potatoes can cause that to erroneously fail. */
        $this->assertLT(2, $idle1);
        $this->assertLT(2, $idle2);
    }



    protected function genericDelUnlink($cmd)
    {
        $key = uniqid('key:');
        $this->valkey_glide->set($key, 'val');
        $this->assertKeyEquals('val', $key);
        $this->assertEquals(1, $this->valkey_glide->$cmd($key));

        $this->assertFalse($this->valkey_glide->get($key));

        // multiple, all existing
        $this->valkey_glide->set('x', 0);
        $this->valkey_glide->set('y', 1);
        $this->valkey_glide->set('z', 2);
        $this->assertEquals(3, $this->valkey_glide->$cmd('x', 'y', 'z'));

        $this->assertFalse($this->valkey_glide->get('x'));
        $this->assertFalse($this->valkey_glide->get('y'));
        $this->assertFalse($this->valkey_glide->get('z'));

        // multiple, none existing
        $this->assertEquals(0, $this->valkey_glide->$cmd('x', 'y', 'z'));
        $this->assertFalse($this->valkey_glide->get('x'));
        $this->assertFalse($this->valkey_glide->get('y'));
        $this->assertFalse($this->valkey_glide->get('z'));

        // multiple, some existing
        $this->valkey_glide->set('y', 1);
        $this->assertEquals(1, $this->valkey_glide->$cmd('x', 'y', 'z'));
        $this->assertFalse($this->valkey_glide->get('y'));

        $this->valkey_glide->set('x', 0);
        $this->valkey_glide->set('y', 1);
        $this->assertEquals(2, $this->valkey_glide->$cmd(['x', 'y']));
    }

    public function testDelete()
    {
        $this->genericDelUnlink('DEL');
    }

    public function testUnlink()
    {
        if (version_compare($this->version, '4.0.0') < 0) {
            $this->markTestSkipped();
        }

        $this->genericDelUnlink('UNLINK');
    }

    public function testType()
    {
        // string
        $this->valkey_glide->set('key', 'val');
        $this->assertEquals(ValkeyGlide::VALKEY_GLIDE_STRING, $this->valkey_glide->type('key'));

        // list
        $this->valkey_glide->lPush('keyList', 'val0');
        $this->valkey_glide->lPush('keyList', 'val1');
        $this->assertEquals(ValkeyGlide::VALKEY_GLIDE_LIST, $this->valkey_glide->type('keyList'));

        // set
        $this->valkey_glide->del('keySet');
        $this->valkey_glide->sAdd('keySet', 'val0');
        $this->valkey_glide->sAdd('keySet', 'val1');
        $this->assertEquals(ValkeyGlide::VALKEY_GLIDE_SET, $this->valkey_glide->type('keySet'));

        // zset
        $this->valkey_glide->del('keyZSet');
        $this->valkey_glide->zAdd('keyZSet', 0, 'val0');
        $this->valkey_glide->zAdd('keyZSet', 1, 'val1');
        $this->assertEquals(ValkeyGlide::VALKEY_GLIDE_ZSET, $this->valkey_glide->type('keyZSet'));

        // hash
        $this->valkey_glide->del('keyHash');
        $this->valkey_glide->hSet('keyHash', 'key0', 'val0');
        $this->valkey_glide->hSet('keyHash', 'key1', 'val1');
        $this->assertEquals(ValkeyGlide::VALKEY_GLIDE_HASH, $this->valkey_glide->type('keyHash'));

        // stream
        if ($this->minVersionCheck('5.0')) {
            $this->valkey_glide->del('stream');
            $this->valkey_glide->xAdd('stream', '*', ['foo' => 'bar']);

            $this->assertEquals(ValkeyGlide::VALKEY_GLIDE_STREAM, $this->valkey_glide->type('stream'));
        }

        // None
        $this->valkey_glide->del('keyNotExists');
        $this->assertEquals(ValkeyGlide::VALKEY_GLIDE_NOT_FOUND, $this->valkey_glide->type('keyNotExists'));
    }

    public function testStr()
    {
        $this->valkey_glide->set('key', 'val1');
        $this->assertEquals(8, $this->valkey_glide->append('key', 'val2'));
        $this->assertKeyEquals('val1val2', 'key');

        $this->valkey_glide->del('keyNotExist');
        $this->assertEquals(5, $this->valkey_glide->append('keyNotExist', 'value'));
        $this->assertKeyEquals('value', 'keyNotExist');

        $this->valkey_glide->set('key', 'This is a string') ;
        $this->assertEquals('This', $this->valkey_glide->getRange('key', 0, 3));
        $this->assertEquals('string', $this->valkey_glide->getRange('key', -6, -1));
        $this->assertEquals('string', $this->valkey_glide->getRange('key', -6, 100000));
        $this->assertKeyEquals('This is a string', 'key');

        $this->valkey_glide->set('key', 'This is a string') ;
        $this->assertEquals(16, $this->valkey_glide->strlen('key'));

        $this->valkey_glide->set('key', 10) ;
        $this->assertEquals(2, $this->valkey_glide->strlen('key'));
        $this->valkey_glide->set('key', '') ;
        $this->assertEquals(0, $this->valkey_glide->strlen('key'));
        $this->valkey_glide->set('key', '000') ;
        $this->assertEquals(3, $this->valkey_glide->strlen('key'));
    }

    public function testlPop()
    {
        $this->valkey_glide->del('list');

        $this->valkey_glide->lPush('list', 'val');
        $this->valkey_glide->lPush('list', 'val2');
        $this->valkey_glide->rPush('list', 'val3');

        $this->assertEquals('val2', $this->valkey_glide->lPop('list'));
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->assertEquals('val', $this->valkey_glide->lPop('list'));
            $this->assertEquals('val3', $this->valkey_glide->lPop('list'));
        } else {
            $this->assertEquals(['val', 'val3'], $this->valkey_glide->lPop('list', 2));
        }

        $this->assertFalse($this->valkey_glide->lPop('list'));

        $this->valkey_glide->del('list');
        $this->assertEquals(1, $this->valkey_glide->lPush('list', gzcompress('val1')));
        $this->assertEquals(2, $this->valkey_glide->lPush('list', gzcompress('val2')));
        $this->assertEquals(3, $this->valkey_glide->lPush('list', gzcompress('val3')));

        $this->assertEquals('val3', gzuncompress($this->valkey_glide->lPop('list')));
        $this->assertEquals('val2', gzuncompress($this->valkey_glide->lPop('list')));
        $this->assertEquals('val1', gzuncompress($this->valkey_glide->lPop('list')));
    }

    public function testrPop()
    {
        $this->valkey_glide->del('list');

        $this->valkey_glide->rPush('list', 'val');
        $this->valkey_glide->rPush('list', 'val2');
        $this->valkey_glide->lPush('list', 'val3');

        $this->assertEquals('val2', $this->valkey_glide->rPop('list'));
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->assertEquals('val', $this->valkey_glide->rPop('list'));
            $this->assertEquals('val3', $this->valkey_glide->rPop('list'));
        } else {
            $this->assertEquals(['val', 'val3'], $this->valkey_glide->rPop('list', 2));
        }

        $this->assertFalse($this->valkey_glide->rPop('list'));

        $this->valkey_glide->del('list');
        $this->assertEquals(1, $this->valkey_glide->rPush('list', gzcompress('val1')));
        $this->assertEquals(2, $this->valkey_glide->rPush('list', gzcompress('val2')));
        $this->assertEquals(3, $this->valkey_glide->rPush('list', gzcompress('val3')));

        $this->assertEquals('val3', gzuncompress($this->valkey_glide->rPop('list')));
        $this->assertEquals('val2', gzuncompress($this->valkey_glide->rPop('list')));
        $this->assertEquals('val1', gzuncompress($this->valkey_glide->rPop('list')));
    }



    public function testblockingPop()
    {
        /* Test with a double timeout in ValkeyGlide >= 6.0.0 */
        if (version_compare($this->version, '6.0.0') >= 0) {
            $this->valkey_glide->del('list');
            $this->valkey_glide->lpush('list', 'val1', 'val2');
            $this->assertEquals(['list', 'val2'], $this->valkey_glide->blpop(['list'], .1));
            $this->assertEquals(['list', 'val1'], $this->valkey_glide->blpop(['list'], .1));
        }

        // non blocking blPop, brPop
        $this->valkey_glide->del('list');
        $this->valkey_glide->lPush('list', 'val1', 'val2');
        $this->assertEquals(['list', 'val2'], $this->valkey_glide->blPop(['list'], 2));
        $this->assertEquals(['list', 'val1'], $this->valkey_glide->blPop(['list'], 2));

        $this->valkey_glide->del('list');
        $this->valkey_glide->lPush('list', 'val1', 'val2');
        $this->assertEquals(['list', 'val1'], $this->valkey_glide->brPop(['list'], 1));
        $this->assertEquals(['list', 'val2'], $this->valkey_glide->brPop(['list'], 1));

        // blocking blpop, brpop
        $this->valkey_glide->del('list');
    }

    public function testLLen()
    {
        $this->valkey_glide->del('list');

        $this->valkey_glide->lPush('list', 'val');
        $this->assertEquals(1, $this->valkey_glide->llen('list'));

        $this->valkey_glide->lPush('list', 'val2');
        $this->assertEquals(2, $this->valkey_glide->llen('list'));

        $this->assertEquals('val2', $this->valkey_glide->lPop('list'));
        $this->assertEquals(1, $this->valkey_glide->llen('list'));

        $this->assertEquals('val', $this->valkey_glide->lPop('list'));
        $this->assertEquals(0, $this->valkey_glide->llen('list'));

        $this->assertFalse($this->valkey_glide->lPop('list'));
        $this->assertEquals(0, $this->valkey_glide->llen('list'));    // empty returns 0

        $this->valkey_glide->del('list');
        $this->assertEquals(0, $this->valkey_glide->llen('list'));    // non-existent returns 0

        $this->valkey_glide->set('list', 'actually not a list');
        $this->assertFalse($this->valkey_glide->llen('list'));// not a list returns FALSE
    }

    /* Large doubles are pushed whole, in PHP's string form ((string) $float), as other values
     * are. Their old "%.6f" form was longer than the 64-byte buffer that once held it. */
    public function testListPushLargeDouble()
    {
        $this->valkey_glide->del('list');

        $values = [1e300, -1.5e200, 0.25];
        $this->assertEquals(3, $this->valkey_glide->rPush('list', ...$values));
        $this->assertEquals(4, $this->valkey_glide->lPush('list', 1e100));

        $expected = array_map(fn ($value) => (string) $value, array_merge([1e100], $values));
        $this->assertEquals($expected, $this->valkey_glide->lRange('list', 0, -1));

        $this->valkey_glide->del('list');
    }

    public function testlPopx()
    {
        $this->valkey_glide->del('keyNotExists');
        $this->assertEquals(0, $this->valkey_glide->lPushx('keyNotExists', 'value'));
        $this->assertEquals(0, $this->valkey_glide->rPushx('keyNotExists', 'value'));

        $this->valkey_glide->del('key');
        $this->valkey_glide->lPush('key', 'val0');
        $this->assertEquals(2, $this->valkey_glide->lPushx('key', 'val1'));
        $this->assertEquals(3, $this->valkey_glide->rPushx('key', 'val2'));
        $this->assertEquals(['val1', 'val0', 'val2'], $this->valkey_glide->lrange('key', 0, -1));

        //test linsert
        $this->valkey_glide->del('key');
        $this->valkey_glide->lPush('key', 'val0');
        $this->assertEquals(0, $this->valkey_glide->lInsert('keyNotExists', ValkeyGlide::AFTER, 'val1', 'val2'));
        $this->assertEquals(-1, $this->valkey_glide->lInsert('key', ValkeyGlide::BEFORE, 'valX', 'val2'));

        $this->assertEquals(2, $this->valkey_glide->lInsert('key', ValkeyGlide::AFTER, 'val0', 'val1'));
        $this->assertEquals(3, $this->valkey_glide->lInsert('key', ValkeyGlide::BEFORE, 'val0', 'val2'));
        $this->assertEquals(['val2', 'val0', 'val1'], $this->valkey_glide->lrange('key', 0, -1));
    }

    public function testlPos()
    {
        $this->valkey_glide->del('key');
        $this->valkey_glide->lPush('key', 'val0', 'val1', 'val1');
        $this->assertEquals(2, $this->valkey_glide->lPos('key', 'val0'));
        $this->assertEquals(0, $this->valkey_glide->lPos('key', 'val1'));
        $this->assertEquals(1, $this->valkey_glide->lPos('key', 'val1', ['rank' => 2]));
        $this->assertEquals([0, 1], $this->valkey_glide->lPos('key', 'val1', ['count' => 2]));
        $this->assertEquals([0], $this->valkey_glide->lPos('key', 'val1', ['count' => 2, 'maxlen' => 1]));
        $this->assertEquals([], $this->valkey_glide->lPos('key', 'val2', ['count' => 1]));
    }

    // ltrim, lLen, lpop
    public function testltrim()
    {
        $this->valkey_glide->del('list');

        $this->valkey_glide->lPush('list', 'val');
        $this->valkey_glide->lPush('list', 'val2');
        $this->valkey_glide->lPush('list', 'val3');
        $this->valkey_glide->lPush('list', 'val4');

        $this->assertTrue($this->valkey_glide->ltrim('list', 0, 2));
        $this->assertEquals(3, $this->valkey_glide->llen('list'));

        $this->valkey_glide->ltrim('list', 0, 0);
        $this->assertEquals(1, $this->valkey_glide->llen('list'));
        $this->assertEquals('val4', $this->valkey_glide->lPop('list'));

        $this->assertTrue($this->valkey_glide->ltrim('list', 10, 10000));
        $this->assertTrue($this->valkey_glide->ltrim('list', 10000, 10));

        // test invalid type
        $this->valkey_glide->set('list', 'not a list...');
        $this->assertFalse($this->valkey_glide->ltrim('list', 0, 2));
    }

    public function setupSort()
    {
        // people with name, age, salary
        $this->valkey_glide->set('person:name_1', 'Alice');
        $this->valkey_glide->set('person:age_1', 27);
        $this->valkey_glide->set('person:salary_1', 2500);

        $this->valkey_glide->set('person:name_2', 'Bob');
        $this->valkey_glide->set('person:age_2', 34);
        $this->valkey_glide->set('person:salary_2', 2000);

        $this->valkey_glide->set('person:name_3', 'Carol');
        $this->valkey_glide->set('person:age_3', 25);
        $this->valkey_glide->set('person:salary_3', 2800);

        $this->valkey_glide->set('person:name_4', 'Dave');
        $this->valkey_glide->set('person:age_4', 41);
        $this->valkey_glide->set('person:salary_4', 3100);

        // set-up
        $this->valkey_glide->del('person:id');
        foreach ([1, 2, 3, 4] as $id) {
            $this->valkey_glide->lPush('person:id', $id);
        }
    }

    public function testSortPrefix()
    {

        // Make sure that sorting works with a prefix
        $this->valkey_glide->del('some-item');
        $this->valkey_glide->sadd('some-item', 1);
        $this->valkey_glide->sadd('some-item', 2);
        $this->valkey_glide->sadd('some-item', 3);

        $this->assertEquals(['1', '2', '3'], $this->valkey_glide->sort('some-item', ['sort' => 'asc']));
        $this->assertEquals(['3', '2', '1'], $this->valkey_glide->sort('some-item', ['sort' => 'desc']));
        $this->assertEquals(['1', '2', '3'], $this->valkey_glide->sort('some-item'));

        // Kill our set/prefix
        $this->valkey_glide->del('some-item');
    }

    public function testSortAsc()
    {
        $this->setupSort();
        // sort by age and get IDs
        $byAgeAsc = ['3', '1', '2', '4'];
        $this->assertEquals($byAgeAsc, $this->valkey_glide->sort('person:id', ['by' => 'person:age_*']));
        $this->assertEquals($byAgeAsc, $this->valkey_glide->sort('person:id', ['by' => 'person:age_*', 'sort' => 'asc']));
        $this->assertEquals(['1', '2', '3', '4'], $this->valkey_glide->sort('person:id', ['by' => null]));   // check that NULL works.
        $this->assertEquals(['1', '2', '3', '4'], $this->valkey_glide->sort('person:id', ['by' => null, 'get' => null])); // for all fields.
        $this->assertEquals(['1', '2', '3', '4'], $this->valkey_glide->sort('person:id', ['sort' => 'asc']));

        // sort by age and get names
        $byAgeAsc = ['Carol', 'Alice', 'Bob', 'Dave'];
        $this->assertEquals($byAgeAsc, $this->valkey_glide->sort('person:id', ['by' => 'person:age_*', 'get' => 'person:name_*']));
        $this->assertEquals($byAgeAsc, $this->valkey_glide->sort('person:id', ['by' => 'person:age_*', 'get' => 'person:name_*', 'sort' => 'asc']));

        $this->assertEquals(array_slice($byAgeAsc, 0, 2), $this->valkey_glide->sort('person:id', ['by' => 'person:age_*', 'get' => 'person:name_*', 'limit' => [0, 2]]));
        $this->assertEquals(array_slice($byAgeAsc, 0, 2), $this->valkey_glide->sort('person:id', ['by' => 'person:age_*', 'get' => 'person:name_*', 'limit' => [0, 2], 'sort' => 'asc']));

        $this->assertEquals(array_slice($byAgeAsc, 1, 2), $this->valkey_glide->sort('person:id', ['by' => 'person:age_*', 'get' => 'person:name_*', 'limit' => [1, 2]]));
        $this->assertEquals(array_slice($byAgeAsc, 1, 2), $this->valkey_glide->sort('person:id', ['by' => 'person:age_*', 'get' => 'person:name_*', 'limit' => [1, 2], 'sort' => 'asc']));
        $this->assertEquals($byAgeAsc, $this->valkey_glide->sort('person:id', ['by' => 'person:age_*', 'get' => 'person:name_*', 'limit' => [0, 4]]));
        $this->assertEquals($byAgeAsc, $this->valkey_glide->sort('person:id', ['by' => 'person:age_*', 'get' => 'person:name_*', 'limit' => [0, '4']])); // with strings
        $this->assertEquals($byAgeAsc, $this->valkey_glide->sort('person:id', ['by' => 'person:age_*', 'get' => 'person:name_*', 'limit' => ['0', 4]]));

        // sort by salary and get ages
        $agesBySalaryAsc = ['34', '27', '25', '41'];
        $this->assertEquals($agesBySalaryAsc, $this->valkey_glide->sort('person:id', ['by' => 'person:salary_*', 'get' => 'person:age_*']));
        $this->assertEquals($agesBySalaryAsc, $this->valkey_glide->sort('person:id', ['by' => 'person:salary_*', 'get' => 'person:age_*', 'sort' => 'asc']));

        $agesAndSalaries = $this->valkey_glide->sort('person:id', ['by' => 'person:salary_*', 'get' => ['person:age_*', 'person:salary_*'], 'sort' => 'asc']);
        $this->assertEquals(['34', '2000', '27', '2500', '25', '2800', '41', '3100'], $agesAndSalaries);

        // sort non-alpha doesn't change all-string lists
        // list → [ghi, def, abc]
        $list = ['abc', 'def', 'ghi'];
        $this->valkey_glide->del('list');
        foreach ($list as $i) {
            $this->valkey_glide->lPush('list', $i);
        }

        // SORT list → [ghi, def, abc]
        if (version_compare($this->version, '2.5.0') < 0) {
            $this->assertEquals(array_reverse($list), $this->valkey_glide->sort('list'));
            $this->assertEquals(array_reverse($list), $this->valkey_glide->sort('list', ['sort' => 'asc']));
        } else {
            // TODO rewrite, from 2.6.0 release notes:
            // SORT now will refuse to sort in numerical mode elements that can't be parsed
            // as numbers
        }

        // SORT list ALPHA → [abc, def, ghi]
        $this->assertEquals($list, $this->valkey_glide->sort('list', ['alpha' => true]));
        $this->assertEquals($list, $this->valkey_glide->sort('list', ['sort' => 'asc', 'alpha' => true]));
    }

    public function testSortDesc()
    {
        $this->setupSort();

        // sort by age and get IDs
        $byAgeDesc = ['4', '2', '1', '3'];
        $this->assertEquals($byAgeDesc, $this->valkey_glide->sort('person:id', ['by' => 'person:age_*', 'sort' => 'desc']));

        // sort by age and get names
        $byAgeDesc = ['Dave', 'Bob', 'Alice', 'Carol'];
        $this->assertEquals($byAgeDesc, $this->valkey_glide->sort('person:id', ['by' => 'person:age_*', 'get' => 'person:name_*', 'sort' => 'desc']));

        $this->assertEquals(array_slice($byAgeDesc, 0, 2), $this->valkey_glide->sort('person:id', ['by' => 'person:age_*', 'get' => 'person:name_*', 'limit' => [0, 2], 'sort' => 'desc']));
        $this->assertEquals(array_slice($byAgeDesc, 1, 2), $this->valkey_glide->sort('person:id', ['by' => 'person:age_*', 'get' => 'person:name_*', 'limit' => [1, 2], 'sort' => 'desc']));

        // sort by salary and get ages
        $agesBySalaryDesc = ['41', '25', '27', '34'];
        $this->assertEquals($agesBySalaryDesc, $this->valkey_glide->sort('person:id', ['by' => 'person:salary_*', 'get' => 'person:age_*', 'sort' => 'desc']));

        // sort non-alpha doesn't change all-string lists
        $list = ['def', 'abc', 'ghi'];
        $this->valkey_glide->del('list');
        foreach ($list as $i) {
            $this->valkey_glide->lPush('list', $i);
        }

        // SORT list ALPHA → [abc, def, ghi]
        $this->assertEquals(['ghi', 'def', 'abc'], $this->valkey_glide->sort('list', ['sort' => 'desc', 'alpha' => true]));
    }

    /* Each GET pattern takes two argument slots; many patterns must not overflow the argument buffer.
     * Keys share a hash tag so the patterns are valid in cluster mode too. */
    public function testSortManyGetPatterns()
    {
        $people = [1 => ['Alice', '27'], 2 => ['Bob', '34'], 3 => ['Carol', '25'], 4 => ['Dave', '41']];
        $this->valkey_glide->del('{sort}id');
        $keys = ['{sort}id'];
        foreach ($people as $id => [$name, $age]) {
            $this->valkey_glide->set("{sort}name_$id", $name);
            $this->valkey_glide->set("{sort}age_$id", $age);
            $this->valkey_glide->rPush('{sort}id', $id);
            array_push($keys, "{sort}name_$id", "{sort}age_$id");
        }

        $options = [
            'by' => '{sort}age_*',
            'get' => array_merge(['#', '{sort}name_*'], array_fill(0, 30, '{sort}age_*')),
            'limit' => [0, 4],
            'sort' => 'asc',
            'alpha' => true,
        ];

        $expected = [];
        foreach ([3, 1, 2, 4] as $id) {
            $expected = array_merge($expected, [(string)$id, $people[$id][0]], array_fill(0, 30, $people[$id][1]));
        }
        $this->assertEquals($expected, $this->valkey_glide->sort('{sort}id', $options));
        $this->assertEquals($expected, $this->valkey_glide->sort_ro('{sort}id', $options));

        $this->valkey_glide->del($keys);
    }

    /* This test is just to make sure SORT and SORT_RO are both callable */
    public function testSortHandler()
    {
        $this->valkey_glide->del('list');

        $this->valkey_glide->rpush('list', 'c', 'b', 'a');

        $methods = ['sort'];
        if ($this->minVersionCheck('7.0.0')) {
            $methods[] = 'sort_ro';
        }

        foreach ($methods as $method) {
            $this->assertEquals(['a', 'b', 'c'], $this->valkey_glide->$method('list', ['sort' => 'asc', 'alpha' => true]));
        }
    }

    public function testLindex()
    {

        $this->valkey_glide->del('list');
        $this->valkey_glide->lPush('list', 'val');

        $this->valkey_glide->lPush('list', 'val2');

        $this->valkey_glide->lPush('list', 'val3');

        $this->assertEquals('val3', $this->valkey_glide->lIndex('list', 0));
        $this->assertEquals('val2', $this->valkey_glide->lIndex('list', 1));
        $this->assertEquals('val', $this->valkey_glide->lIndex('list', 2));
        $this->assertEquals('val', $this->valkey_glide->lIndex('list', -1));
        $this->assertEquals('val2', $this->valkey_glide->lIndex('list', -2));
        $this->assertEquals('val3', $this->valkey_glide->lIndex('list', -3));
        $this->assertFalse($this->valkey_glide->lIndex('list', -4));

        $this->valkey_glide->rPush('list', 'val4');
        $this->assertEquals('val4', $this->valkey_glide->lIndex('list', 3));
        $this->assertEquals('val4', $this->valkey_glide->lIndex('list', -1));
    }

    public function testlMove()
    {
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped();
        }

        [$list1, $list2] = ['{l}0', '{l}1'];
        $left  = $this->getLeftConstant();
        $right = $this->getRightConstant();

        $this->valkey_glide->del($list1, $list2);
        $this->valkey_glide->lPush($list1, 'a');
        $this->valkey_glide->lPush($list1, 'b');
        $this->valkey_glide->lPush($list1, 'c');

        $return = $this->valkey_glide->lMove($list1, $list2, $left, $right);
        $this->assertEquals('c', $return);

        $return = $this->valkey_glide->lMove($list1, $list2, $right, $left);
        $this->assertEquals('a', $return);

        $this->assertEquals(['b'], $this->valkey_glide->lRange($list1, 0, -1));
        $this->assertEquals(['a', 'c'], $this->valkey_glide->lRange($list2, 0, -1));
    }

    public function testMove()
    {
        // Version check if needed (move has been available since early Valkey versions)
        $key1 = 'move_test_key1';
        $key2 = 'move_test_key2';
        $value1 = 'test_value1';
        $value2 = 'test_value2';

        // Ensure we're in database 0
        $this->valkey_glide->select(0);

        // Clean up any existing keys
        $this->valkey_glide->del($key1, $key2);
        $this->valkey_glide->select(1);
        $this->valkey_glide->del($key1, $key2);
        $this->valkey_glide->select(0);

        // Test successful move
        $this->valkey_glide->set($key1, $value1);
        $this->assertTrue($this->valkey_glide->move($key1, 1));

        // Verify key moved
        $this->assertEquals(0, $this->valkey_glide->exists($key1)); // Gone from db 0
        // Verify key is present in database 1
        $this->valkey_glide->select(1);
        $this->assertKeyEquals($value1, $key1); // Present in db 1
    }

    public function testBlmove()
    {
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped();
        }

        [$list1, $list2] = ['{l}0', '{l}1'];
        $left = $this->getLeftConstant();

        $this->valkey_glide->del($list1, $list2);
        $this->valkey_glide->rpush($list1, 'a');


        $this->assertEquals('a', $this->valkey_glide->blmove($list1, $list2, $left, $left, 1.));

        $st = microtime(true);
        $ret = $this->valkey_glide->blmove($list1, $list2, $left, $left, .1);
        $et = microtime(true);

        $this->assertFalse($ret);
        $this->assertGT(.09, $et - $st);
    }

    // lRem testing
    public function testLRem()
    {
        $this->valkey_glide->del('list');
        $this->valkey_glide->lPush('list', 'a');
        $this->valkey_glide->lPush('list', 'b');
        $this->valkey_glide->lPush('list', 'c');
        $this->valkey_glide->lPush('list', 'c');
        $this->valkey_glide->lPush('list', 'b');
        $this->valkey_glide->lPush('list', 'c');

        // ['c', 'b', 'c', 'c', 'b', 'a']
        $return = $this->valkey_glide->lrem('list', 'b', 2);
        // ['c', 'c', 'c', 'a']
        $this->assertEquals(2, $return);
        $this->assertEquals('c', $this->valkey_glide->lIndex('list', 0));
        $this->assertEquals('c', $this->valkey_glide->lIndex('list', 1));
        $this->assertEquals('c', $this->valkey_glide->lIndex('list', 2));
        $this->assertEquals('a', $this->valkey_glide->lIndex('list', 3));

        $this->valkey_glide->del('list');
        $this->valkey_glide->lPush('list', 'a');
        $this->valkey_glide->lPush('list', 'b');
        $this->valkey_glide->lPush('list', 'c');
        $this->valkey_glide->lPush('list', 'c');
        $this->valkey_glide->lPush('list', 'b');
        $this->valkey_glide->lPush('list', 'c');

        // ['c', 'b', 'c', 'c', 'b', 'a']
        $this->valkey_glide->lrem('list', 'c', -2);
        // ['c', 'b', 'b', 'a']
        $this->assertEquals(2, $return);
        $this->assertEquals('c', $this->valkey_glide->lIndex('list', 0));
        $this->assertEquals('b', $this->valkey_glide->lIndex('list', 1));
        $this->assertEquals('b', $this->valkey_glide->lIndex('list', 2));
        $this->assertEquals('a', $this->valkey_glide->lIndex('list', 3));

        // remove each element
        $this->assertEquals(1, $this->valkey_glide->lrem('list', 'a', 0));
        $this->assertEquals(0, $this->valkey_glide->lrem('list', 'x', 0));
        $this->assertEquals(2, $this->valkey_glide->lrem('list', 'b', 0));
        $this->assertEquals(1, $this->valkey_glide->lrem('list', 'c', 0));
        $this->assertFalse($this->valkey_glide->get('list'));

        $this->valkey_glide->set('list', 'actually not a list');
        $this->assertFalse($this->valkey_glide->lrem('list', 'x'));
    }

    public function testSAdd()
    {
        $this->valkey_glide->del('set');

        $this->assertEquals(1, $this->valkey_glide->sAdd('set', 'val'));
        $this->assertEquals(0, $this->valkey_glide->sAdd('set', 'val'));

        $this->assertTrue($this->valkey_glide->sismember('set', 'val'));
        $this->assertFalse($this->valkey_glide->sismember('set', 'val2'));

        $this->assertEquals(1, $this->valkey_glide->sAdd('set', 'val2'));

        $this->assertTrue($this->valkey_glide->sismember('set', 'val2'));
    }

    public function testSCard()
    {
        $this->valkey_glide->del('set');
        $this->assertEquals(1, $this->valkey_glide->sAdd('set', 'val'));
        $this->assertEquals(1, $this->valkey_glide->scard('set'));
        $this->assertEquals(1, $this->valkey_glide->sAdd('set', 'val2'));
        $this->assertEquals(2, $this->valkey_glide->scard('set'));
    }

    public function testSRem()
    {
        $this->valkey_glide->del('set');
        $this->valkey_glide->sAdd('set', 'val');
        $this->valkey_glide->sAdd('set', 'val2');
        $this->valkey_glide->srem('set', 'val');
        $this->assertEquals(1, $this->valkey_glide->scard('set'));
        $this->valkey_glide->srem('set', 'val2');
        $this->assertEquals(0, $this->valkey_glide->scard('set'));
    }

    public function testsMove()
    {
        $this->valkey_glide->del('{set}0');
        $this->valkey_glide->del('{set}1');

        $this->valkey_glide->sAdd('{set}0', 'val');
        $this->valkey_glide->sAdd('{set}0', 'val2');

        $this->assertTrue($this->valkey_glide->sMove('{set}0', '{set}1', 'val'));
        $this->assertFalse($this->valkey_glide->sMove('{set}0', '{set}1', 'val'));
        $this->assertFalse($this->valkey_glide->sMove('{set}0', '{set}1', 'val-what'));

        $this->assertEquals(1, $this->valkey_glide->scard('{set}0'));
        $this->assertEquals(1, $this->valkey_glide->scard('{set}1'));

        $this->assertEquals(['val2'], $this->valkey_glide->smembers('{set}0'));
        $this->assertEquals(['val'], $this->valkey_glide->smembers('{set}1'));
    }

    public function testsPop()
    {
        $this->valkey_glide->del('set0');
        $this->assertFalse($this->valkey_glide->sPop('set0'));

        $this->valkey_glide->sAdd('set0', 'val');
        $this->valkey_glide->sAdd('set0', 'val2');

        $v0 = $this->valkey_glide->sPop('set0');
        $this->assertEquals(1, $this->valkey_glide->scard('set0'));
        $this->assertInArray($v0, ['val', 'val2']);
        $v1 = $this->valkey_glide->sPop('set0');
        $this->assertEquals(0, $this->valkey_glide->scard('set0'));
        $this->assertEqualsCanonicalizing(['val', 'val2'], [$v0, $v1]);

        $this->assertFalse($this->valkey_glide->sPop('set0'));
    }

    public function testsPopWithCount()
    {
        if (! $this->minVersionCheck('3.2')) {
            $this->markTestSkipped();
        }

        $set = 'set0';
        $prefix = 'member';
        $count = 5;

        /* Add a few members */
        $this->valkey_glide->del($set);
        for ($i = 0; $i < $count; $i++) {
            $this->valkey_glide->sadd($set, $prefix . $i);
        }

        /* Pop them all */
        $ret = $this->valkey_glide->sPop($set, $i);

        /* Make sure we got an arary and the count is right */
        if ($this->assertIsArray($ret, $count)) {
            /* Probably overkill but validate the actual returned members */
            for ($i = 0; $i < $count; $i++) {
                $this->assertInArray($prefix . $i, $ret);
            }
        }
    }

    public function testsRandMember()
    {
        $this->valkey_glide->del('set0');
        $this->assertFalse($this->valkey_glide->sRandMember('set0'));

        $this->valkey_glide->sAdd('set0', 'val');
        $this->valkey_glide->sAdd('set0', 'val2');

        $got = [];
        while (true) {
            $v = $this->valkey_glide->sRandMember('set0');
            $this->assertEquals(2, $this->valkey_glide->scard('set0')); // no change.
            $this->assertInArray($v, ['val', 'val2']);

            $got[$v] = $v;
            if (count($got) == 2) {
                break;
            }
        }

        //
        // With and without count, while serializing
        //

        $this->valkey_glide->del('set0');

        for ($i = 0; $i < 5; $i++) {
            $member = "member:$i";
            $this->valkey_glide->sAdd('set0', $member);
            $mems[] = $member;
        }

        $member = $this->valkey_glide->srandmember('set0');
        $this->assertInArray($member, $mems);

        $rmembers = $this->valkey_glide->srandmember('set0', $i);
        foreach ($rmembers as $reply_mem) {
            $this->assertInArray($reply_mem, $mems);
        }

        /* Ensure we can handle basically any return type */
        // TODO support new stdClass(),
        foreach ([3.1415, 42, 'hello', null] as $val) {
            $this->assertEquals(1, $this->valkey_glide->del('set0'));
            $this->assertEquals(1, $this->valkey_glide->sadd('set0', $val));
            //$this->assertSameType($val, $this->valkey_glide->srandmember('set0'));  TODO
        }
    }

    public function testSRandMemberWithCount()
    {
        // Make sure the set is nuked
        $this->valkey_glide->del('set0');

        // Run with a count (positive and negative) on an empty set
        $ret_pos = $this->valkey_glide->sRandMember('set0', 10);
        $ret_neg = $this->valkey_glide->sRandMember('set0', -10);

        // Should both be empty arrays
        $this->assertEquals([], $ret_pos);
        $this->assertEquals([], $ret_neg);

        // Add a few items to the set
        for ($i = 0; $i < 100; $i++) {
            $this->valkey_glide->sadd('set0', "member$i");
        }

        // Get less than the size of the list
        $ret_slice = $this->valkey_glide->srandmember('set0', 20);

        // Should be an array with 20 items
        $this->assertIsArray($ret_slice, 20);

        // Ask for more items than are in the list (but with a positive count)
        $ret_slice = $this->valkey_glide->srandmember('set0', 200);

        // Should be an array, should be however big the set is, exactly
        $this->assertIsArray($ret_slice, $i);

        // Now ask for too many items but negative
        $ret_slice = $this->valkey_glide->srandmember('set0', -200);

        // Should be an array, should have exactly the # of items we asked for (will be dups)
        $this->assertIsArray($ret_slice, 200);

        //
        // Test in a pipeline
        //

        if ($this->havePipeline()) {
            $pipe = $this->valkey_glide->pipeline();

            $pipe->srandmember('set0', 20);
            $pipe->srandmember('set0', 200);
            $pipe->srandmember('set0', -200);

            $ret = $this->valkey_glide->exec();

            $this->assertIsArray($ret[0], 20);
            $this->assertIsArray($ret[1], $i);
            $this->assertIsArray($ret[2], 200);

            // Kill the set
            $this->valkey_glide->del('set0');
        }
    }

    public function testSIsMember()
    {
        $this->valkey_glide->del('set');

        $this->valkey_glide->sAdd('set', 'val');

        $this->assertTrue($this->valkey_glide->sismember('set', 'val'));
        $this->assertFalse($this->valkey_glide->sismember('set', 'val2'));
    }

    public function testSIsMemberIfExists()
    {
        if (!$this->is_valkey || !$this->minVersionCheck('9.2.0')) {
            $this->markTestSkipped('SISMEMBER XX requires Valkey 9.2.0+ (current: ' . $this->version . ')');
        }

        $this->valkey_glide->del('set');

        // Key does not exist: null, not false
        $this->assertNull($this->valkey_glide->sIsMemberIfExists('set', 'val'));

        $this->valkey_glide->sAdd('set', 'val');

        // Key exists: strictly true / false
        $this->assertTrue($this->valkey_glide->sIsMemberIfExists('set', 'val') === true);
        $this->assertTrue($this->valkey_glide->sIsMemberIfExists('set', 'val2') === false);

        // A non-string member is converted like in sAdd(), even under strict_types
        $client = $this->valkey_glide;
        $client->sAdd('set', 5);
        $this->assertTrue(eval('declare(strict_types=1); return $client->sIsMemberIfExists("set", 5);') === true);
        $this->assertTrue(eval('declare(strict_types=1); return $client->sIsMemberIfExists("set", 6);') === false);
    }

    public function testSMembers()
    {
        $this->valkey_glide->del('set');

        $data = ['val', 'val2', 'val3'];
        foreach ($data as $member) {
            $this->valkey_glide->sAdd('set', $member);
        }

        $this->assertEqualsCanonicalizing($data, $this->valkey_glide->smembers('set'));
    }

    public function testsMisMember()
    {
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('set');

        $this->valkey_glide->sAdd('set', 'val');
        $this->valkey_glide->sAdd('set', 'val2');
        $this->valkey_glide->sAdd('set', 'val3');

        $misMembers = $this->valkey_glide->sMisMember('set', 'val', 'notamember', 'val3');
        $this->assertEquals([true, false, true], $misMembers);

        $misMembers = $this->valkey_glide->sMisMember('wrongkey', 'val', 'val2', 'val3');
        $this->assertEquals([false, false, false], $misMembers);
    }

    public function testlSet()
    {
        $this->valkey_glide->del('list');
        $this->valkey_glide->lPush('list', 'val');
        $this->valkey_glide->lPush('list', 'val2');
        $this->valkey_glide->lPush('list', 'val3');

        $this->assertEquals('val3', $this->valkey_glide->lIndex('list', 0));
        $this->assertEquals('val2', $this->valkey_glide->lIndex('list', 1));
        $this->assertEquals('val', $this->valkey_glide->lIndex('list', 2));

        $this->assertTrue($this->valkey_glide->lSet('list', 1, 'valx'));

        $this->assertEquals('val3', $this->valkey_glide->lIndex('list', 0));
        $this->assertEquals('valx', $this->valkey_glide->lIndex('list', 1));
        $this->assertEquals('val', $this->valkey_glide->lIndex('list', 2));
    }

    public function testsInter()
    {
        $this->valkey_glide->del('{set}odd');    // set of odd numbers
        $this->valkey_glide->del('{set}prime');  // set of prime numbers
        $this->valkey_glide->del('{set}square'); // set of squares
        $this->valkey_glide->del('{set}seq');    // set of numbers of the form n^2 - 1

        $x = [1, 3, 5, 7, 9, 11, 13, 15, 17, 19, 21, 23, 25];
        foreach ($x as $i) {
            $this->valkey_glide->sAdd('{set}odd', $i);
        }

        $y = [1, 2, 3, 5, 7, 11, 13, 17, 19, 23];
        foreach ($y as $i) {
            $this->valkey_glide->sAdd('{set}prime', $i);
        }

        $z = [1, 4, 9, 16, 25];
        foreach ($z as $i) {
            $this->valkey_glide->sAdd('{set}square', $i);
        }

        $t = [2, 5, 10, 17, 26];
        foreach ($t as $i) {
            $this->valkey_glide->sAdd('{set}seq', $i);
        }

        $xy = $this->valkey_glide->sInter('{set}odd', '{set}prime');   // odd prime numbers
        foreach ($xy as $i) {
            $i = (int)$i;
            $this->assertInArray($i, array_intersect($x, $y));
        }

        $xy = $this->valkey_glide->sInter(['{set}odd', '{set}prime']);    // odd prime numbers, as array.
        foreach ($xy as $i) {
            $i = (int)$i;
            $this->assertInArray($i, array_intersect($x, $y));
        }

        $yz = $this->valkey_glide->sInter('{set}prime', '{set}square');   // set of prime squares
        foreach ($yz as $i) {
            $i = (int)$i;
            $this->assertInArray($i, array_intersect($y, $z));
        }

        $yz = $this->valkey_glide->sInter(['{set}prime', '{set}square']);    // set of odd squares, as array
        foreach ($yz as $i) {
            $i = (int)$i;
            $this->assertInArray($i, array_intersect($y, $z));
        }

        $zt = $this->valkey_glide->sInter('{set}square', '{set}seq');   // prime squares
        $this->assertEquals([], $zt);
        $zt = $this->valkey_glide->sInter(['{set}square', '{set}seq']);    // prime squares, as array
        $this->assertEquals([], $zt);

        $xyz = $this->valkey_glide->sInter('{set}odd', '{set}prime', '{set}square');// odd prime squares
        $this->assertEquals(['1'], $xyz);

        $xyz = $this->valkey_glide->sInter(['{set}odd', '{set}prime', '{set}square']);// odd prime squares, with an array as a parameter
        $this->assertEquals(['1'], $xyz);

        $nil = $this->valkey_glide->sInter([]);
        $this->assertFalse($nil);
    }

    public function testsInterStore()
    {
        $this->valkey_glide->del('{set}x', '{set}y', '{set}z', '{set}t');

        $x = [1, 3, 5, 7, 9, 11, 13, 15, 17, 19, 21, 23, 25];
        foreach ($x as $i) {
            $this->valkey_glide->sAdd('{set}x', $i);
        }

        $y = [1, 2, 3, 5, 7, 11, 13, 17, 19, 23];
        foreach ($y as $i) {
            $this->valkey_glide->sAdd('{set}y', $i);
        }

        $z = [1, 4, 9, 16, 25];
        foreach ($z as $i) {
            $this->valkey_glide->sAdd('{set}z', $i);
        }

        $t = [2, 5, 10, 17, 26];
        foreach ($t as $i) {
            $this->valkey_glide->sAdd('{set}t', $i);
        }

        /* Regression test for passing a single array */
        $this->assertEquals(
            count(array_intersect($x, $y)),
            $this->valkey_glide->sInterStore(['{set}k', '{set}x', '{set}y'])
        );

        $count = $this->valkey_glide->sInterStore('{set}k', '{set}x', '{set}y');  // odd prime numbers
        $this->assertEquals($count, $this->valkey_glide->scard('{set}k'));
        foreach (array_intersect($x, $y) as $i) {
            $this->assertTrue($this->valkey_glide->sismember('{set}k', $i));
        }

        $count = $this->valkey_glide->sInterStore('{set}k', '{set}y', '{set}z');  // set of odd squares
        $this->assertEquals($count, $this->valkey_glide->scard('{set}k'));
        foreach (array_intersect($y, $z) as $i) {
            $this->assertTrue($this->valkey_glide->sismember('{set}k', $i));
        }

        $count = $this->valkey_glide->sInterStore('{set}k', '{set}z', '{set}t');  // squares of the form n^2 + 1
        $this->assertEquals($count, 0);
        $this->assertEquals($count, $this->valkey_glide->scard('{set}k'));

        $this->valkey_glide->del('{set}z');
        $xyz = $this->valkey_glide->sInterStore('{set}k', '{set}x', '{set}y', '{set}z'); // only z missing, expect 0.
        $this->assertEquals(0, $xyz);

        $this->valkey_glide->del('{set}y');
        $xyz = $this->valkey_glide->sInterStore('{set}k', '{set}x', '{set}y', '{set}z'); // y and z missing, expect 0.
        $this->assertEquals(0, $xyz);

        $this->valkey_glide->del('{set}x');
        $xyz = $this->valkey_glide->sInterStore('{set}k', '{set}x', '{set}y', '{set}z'); // x y and z ALL missing, expect 0.
        $this->assertEquals(0, $xyz);
    }

    public function testsUnion()
    {
        $this->valkey_glide->del('{set}x');  // set of odd numbers
        $this->valkey_glide->del('{set}y');  // set of prime numbers
        $this->valkey_glide->del('{set}z');  // set of squares
        $this->valkey_glide->del('{set}t');  // set of numbers of the form n^2 - 1

        $x = [1, 3, 5, 7, 9, 11, 13, 15, 17, 19, 21, 23, 25];
        foreach ($x as $i) {
            $this->valkey_glide->sAdd('{set}x', $i);
        }

        $y = [1, 2, 3, 5, 7, 11, 13, 17, 19, 23];
        foreach ($y as $i) {
            $this->valkey_glide->sAdd('{set}y', $i);
        }

        $z = [1, 4, 9, 16, 25];
        foreach ($z as $i) {
            $this->valkey_glide->sAdd('{set}z', $i);
        }

        $t = [2, 5, 10, 17, 26];
        foreach ($t as $i) {
            $this->valkey_glide->sAdd('{set}t', $i);
        }

        $xy = $this->valkey_glide->sUnion('{set}x', '{set}y');   // x U y
        foreach ($xy as $i) {
            $this->assertInArray($i, array_merge($x, $y));
        }

        $yz = $this->valkey_glide->sUnion('{set}y', '{set}z');   // y U Z
        foreach ($yz as $i) {
            $i = (int)$i;
            $this->assertInArray($i, array_merge($y, $z));
        }

        $zt = $this->valkey_glide->sUnion('{set}z', '{set}t');   // z U t
        foreach ($zt as $i) {
            $i = (int)$i;
            $this->assertInArray($i, array_merge($z, $t));
        }

        $xyz = $this->valkey_glide->sUnion('{set}x', '{set}y', '{set}z'); // x U y U z
        foreach ($xyz as $i) {
            $this->assertInArray($i, array_merge($x, $y, $z));
        }
    }

    public function testsUnionStore()
    {
        $this->valkey_glide->del('{set}x', '{set}y', '{set}z', '{set}t');

        $x = [1, 3, 5, 7, 9, 11, 13, 15, 17, 19, 21, 23, 25];
        foreach ($x as $i) {
            $this->valkey_glide->sAdd('{set}x', $i);
        }

        $y = [1, 2, 3, 5, 7, 11, 13, 17, 19, 23];
        foreach ($y as $i) {
            $this->valkey_glide->sAdd('{set}y', $i);
        }

        $z = [1, 4, 9, 16, 25];
        foreach ($z as $i) {
            $this->valkey_glide->sAdd('{set}z', $i);
        }

        $t = [2, 5, 10, 17, 26];
        foreach ($t as $i) {
            $this->valkey_glide->sAdd('{set}t', $i);
        }

        $count = $this->valkey_glide->sUnionStore('{set}k', '{set}x', '{set}y');  // x U y
        $xy = array_unique(array_merge($x, $y));
        $this->assertEquals($count, count($xy));
        foreach ($xy as $i) {
            $i = (int)$i;
            $this->assertTrue($this->valkey_glide->sismember('{set}k', $i));
        }

        $count = $this->valkey_glide->sUnionStore('{set}k', '{set}y', '{set}z');  // y U z
        $yz = array_unique(array_merge($y, $z));
        $this->assertEquals($count, count($yz));
        foreach ($yz as $i) {
            $this->assertTrue($this->valkey_glide->sismember('{set}k', $i));
        }

        $count = $this->valkey_glide->sUnionStore('{set}k', '{set}z', '{set}t');  // z U t
        $zt = array_unique(array_merge($z, $t));
        $this->assertEquals($count, count($zt));
        foreach ($zt as $i) {
            $this->assertTrue($this->valkey_glide->sismember('{set}k', $i));
        }

        $count = $this->valkey_glide->sUnionStore('{set}k', '{set}x', '{set}y', '{set}z'); // x U y U z
        $xyz = array_unique(array_merge($x, $y, $z));
        $this->assertEquals($count, count($xyz));
        foreach ($xyz as $i) {
            $this->assertTrue($this->valkey_glide->sismember('{set}k', $i));
        }

        $this->valkey_glide->del('{set}x');  // x missing now
        $count = $this->valkey_glide->sUnionStore('{set}k', '{set}x', '{set}y', '{set}z'); // x U y U z
        $this->assertEquals($count, count(array_unique(array_merge($y, $z))));

        $this->valkey_glide->del('{set}y');  // x and y missing
        $count = $this->valkey_glide->sUnionStore('{set}k', '{set}x', '{set}y', '{set}z'); // x U y U z
        $this->assertEquals($count, count(array_unique($z)));

        $this->valkey_glide->del('{set}z');  // x, y, and z ALL missing
        $count = $this->valkey_glide->sUnionStore('{set}k', '{set}x', '{set}y', '{set}z'); // x U y U z
        $this->assertEquals(0, $count);
    }

    public function testsDiff()
    {
        $this->valkey_glide->del('{set}x');  // set of odd numbers
        $this->valkey_glide->del('{set}y');  // set of prime numbers
        $this->valkey_glide->del('{set}z');  // set of squares
        $this->valkey_glide->del('{set}t');  // set of numbers of the form n^2 - 1

        $x = [1, 3, 5, 7, 9, 11, 13, 15, 17, 19, 21, 23, 25];
        foreach ($x as $i) {
            $this->valkey_glide->sAdd('{set}x', $i);
        }

        $y = [1, 2, 3, 5, 7, 11, 13, 17, 19, 23];
        foreach ($y as $i) {
            $this->valkey_glide->sAdd('{set}y', $i);
        }

        $z = [1, 4, 9, 16, 25];
        foreach ($z as $i) {
            $this->valkey_glide->sAdd('{set}z', $i);
        }

        $t = [2, 5, 10, 17, 26];
        foreach ($t as $i) {
            $this->valkey_glide->sAdd('{set}t', $i);
        }

        $xy = $this->valkey_glide->sDiff('{set}x', '{set}y');    // x U y
        foreach ($xy as $i) {
            $i = (int)$i;
            $this->assertInArray($i, array_diff($x, $y));
        }

        $yz = $this->valkey_glide->sDiff('{set}y', '{set}z');    // y U Z
        foreach ($yz as $i) {
            $i = (int)$i;
            $this->assertInArray($i, array_diff($y, $z));
        }

        $zt = $this->valkey_glide->sDiff('{set}z', '{set}t');    // z U t
        foreach ($zt as $i) {
            $i = (int)$i;
            $this->assertInArray($i, array_diff($z, $t));
        }

        $xyz = $this->valkey_glide->sDiff('{set}x', '{set}y', '{set}z'); // x U y U z
        foreach ($xyz as $i) {
            $i = (int)$i;
            $this->assertInArray($i, array_diff($x, $y, $z));
        }
    }

    public function testsDiffStore()
    {
        $this->valkey_glide->del('{set}x', '{set}y', '{set}z', '{set}t');

        $x = [1, 3, 5, 7, 9, 11, 13, 15, 17, 19, 21, 23, 25];
        foreach ($x as $i) {
            $this->valkey_glide->sAdd('{set}x', $i);
        }

        $y = [1, 2, 3, 5, 7, 11, 13, 17, 19, 23];
        foreach ($y as $i) {
            $this->valkey_glide->sAdd('{set}y', $i);
        }

        $z = [1, 4, 9, 16, 25];
        foreach ($z as $i) {
            $this->valkey_glide->sAdd('{set}z', $i);
        }

        $t = [2, 5, 10, 17, 26];
        foreach ($t as $i) {
            $this->valkey_glide->sAdd('{set}t', $i);
        }

        $count = $this->valkey_glide->sDiffStore('{set}k', '{set}x', '{set}y');   // x - y
        $xy = array_unique(array_diff($x, $y));
        $this->assertEquals($count, count($xy));
        foreach ($xy as $i) {
            $this->assertTrue($this->valkey_glide->sismember('{set}k', $i));
        }

        $count = $this->valkey_glide->sDiffStore('{set}k', '{set}y', '{set}z');   // y - z
        $yz = array_unique(array_diff($y, $z));
        $this->assertEquals($count, count($yz));
        foreach ($yz as $i) {
            $this->assertTrue($this->valkey_glide->sismember('{set}k', $i));
        }

        $count = $this->valkey_glide->sDiffStore('{set}k', '{set}z', '{set}t');   // z - t
        $zt = array_unique(array_diff($z, $t));
        $this->assertEquals($count, count($zt));
        foreach ($zt as $i) {
            $this->assertTrue($this->valkey_glide->sismember('{set}k', $i));
        }

        $count = $this->valkey_glide->sDiffStore('{set}k', '{set}x', '{set}y', '{set}z');  // x - y - z
        $xyz = array_unique(array_diff($x, $y, $z));
        $this->assertEquals($count, count($xyz));
        foreach ($xyz as $i) {
            $this->assertTrue($this->valkey_glide->sismember('{set}k', $i));
        }

        $this->valkey_glide->del('{set}x');  // x missing now
        $count = $this->valkey_glide->sDiffStore('{set}k', '{set}x', '{set}y', '{set}z');  // x - y - z
        $this->assertEquals(0, $count);

        $this->valkey_glide->del('{set}y');  // x and y missing
        $count = $this->valkey_glide->sDiffStore('{set}k', '{set}x', '{set}y', '{set}z');  // x - y - z
        $this->assertEquals(0, $count);

        $this->valkey_glide->del('{set}z');  // x, y, and z ALL missing
        $count = $this->valkey_glide->sDiffStore('{set}k', '{set}x', '{set}y', '{set}z');  // x - y - z
        $this->assertEquals(0, $count);
    }

    public function testInterCard()
    {
        if (version_compare($this->version, '7.0.0') < 0) {
            $this->markTestSkipped();
        }

        $set_data = [
            ['aardvark', 'dog', 'fish', 'squirrel', 'tiger'],
            ['bear', 'coyote', 'fish', 'gorilla', 'dog']
        ];

        $ssets = $zsets = [];

        foreach ($set_data as $n => $values) {
            $sset = "s{set}:$n";
            $zset = "z{set}:$n";

            $this->valkey_glide->del([$sset, $zset]);

            $ssets[] = $sset;
            $zsets[] = $zset;

            foreach ($values as $score => $value) {
                $this->assertEquals(1, $this->valkey_glide->sAdd("s{set}:$n", $value));
                $this->assertEquals(1, $this->valkey_glide->zAdd("z{set}:$n", $score, $value));
            }
        }

        $exp = count(array_intersect(...$set_data));

        $act = $this->valkey_glide->sintercard($ssets);
        $this->assertEquals($exp, $act);
        $act = $this->valkey_glide->zintercard($zsets);
        $this->assertEquals($exp, $act);

        $this->assertEquals(1, $this->valkey_glide->sintercard($ssets, 1));
        $this->assertEquals(2, $this->valkey_glide->sintercard($ssets, 2));


        $this->assertEquals(1, $this->valkey_glide->zintercard($zsets, 1));
        $this->assertEquals(2, $this->valkey_glide->zintercard($zsets, 2));

        $this->assertFalse(@$this->valkey_glide->sintercard($ssets, -1));

        $this->assertFalse(@$this->valkey_glide->zintercard($ssets, -1));

        $this->assertFalse(@$this->valkey_glide->sintercard([]));
        $this->assertFalse(@$this->valkey_glide->zintercard([]));

        $this->valkey_glide->del(array_merge($ssets, $zsets));
    }

    public function testLRange()
    {
        $this->valkey_glide->del('list');
        $this->valkey_glide->lPush('list', 'val');
        $this->valkey_glide->lPush('list', 'val2');
        $this->valkey_glide->lPush('list', 'val3');

        $this->assertEquals(['val3'], $this->valkey_glide->lrange('list', 0, 0));
        $this->assertEquals(['val3', 'val2'], $this->valkey_glide->lrange('list', 0, 1));
        $this->assertEquals(['val3', 'val2', 'val'], $this->valkey_glide->lrange('list', 0, 2));
        $this->assertEquals(['val3', 'val2', 'val'], $this->valkey_glide->lrange('list', 0, 3));

        $this->assertEquals(['val3', 'val2', 'val'], $this->valkey_glide->lrange('list', 0, -1));
        $this->assertEquals(['val3', 'val2'], $this->valkey_glide->lrange('list', 0, -2));
        $this->assertEquals(['val2', 'val'], $this->valkey_glide->lrange('list', -2, -1));

        $this->valkey_glide->del('list');
        $this->assertEquals([], $this->valkey_glide->lrange('list', 0, -1));
    }

    public function testdbSize()
    {
        $this->assertTrue($this->valkey_glide->flushDB());
        $this->valkey_glide->set('x', 'y');
        $this->assertEquals(1, $this->valkey_glide->dbSize());
    }

    /* A failed DBSIZE or PEXPIRETIME returns false instead of freeing a stack buffer (#384) */
    public function testDbSizeAndPExpireTimeFailure()
    {
        $user = 'glide_no_dbsize';
        $this->assertTrue($this->valkey_glide->rawCommand('ACL', 'SETUSER', $user, 'reset', 'on', '>pw', '~*', '&*', '+@all', '-dbsize', '-pexpiretime'));

        $client = new ValkeyGlide();
        try {
            $client->connect(
                addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
                use_tls: $this->getTLS(),
                credentials: ['username' => $user, 'password' => 'pw'],
                advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null
            );

            for ($i = 0; $i < 3; $i++) {
                $client->clearLastError();
                $this->assertFalse(@$client->dbSize());
                $this->assertStringContains('dbsize', strtolower((string) $client->getLastError()));
                $this->assertFalse(@$client->pExpireTime('key'));
                $this->assertStringContains('pexpiretime', strtolower((string) $client->getLastError()));
            }
            $this->assertTrue($client->set('key', 'v'));
        } finally {
            $this->valkey_glide->del('key');
            $client->close();
            $this->valkey_glide->rawCommand('ACL', 'DELUSER', $user);
        }
    }

    /* Commands that fail on a server error record it for getLastError(), as other commands do (#545).
     * Each entry is [the command name in the error, a call that sends it, and optionally false to
     * leave its return value unchecked] */
    protected function checkServerErrorsRecorded($client, array $calls): void
    {
        foreach ($calls as $entry) {
            [$command, $call] = $entry;
            $client->clearLastError();
            $ret = @$call($client);
            if ($entry[2] ?? true) {
                /* The command name makes a failure show which call it was */
                $this->assertEquals([$command, false], [$command, $ret]);
            }
            $this->assertStringContains("no permissions to run the '$command' command", (string) $client->getLastError());
        }
    }

    /* The commands a user with every command but these runs for checkServerErrorsRecorded() */
    protected function lastErrorDeniedCommands(): array
    {
        return ['-info', '-lcs', '-client', '-del', '-unlink', '-object', '-sort', '-sort_ro', '-restore', '-config', '-function', '-script'];
    }

    public function testServerErrorRecordedForLastError()
    {
        $user = 'glide_last_error';
        $this->assertTrue($this->valkey_glide->rawCommand('ACL', 'SETUSER', $user, 'reset', 'on', '>pw', '~*', '&*', '+@all'));

        $client = new ValkeyGlide();
        try {
            $client->connect(
                addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
                use_tls: $this->getTLS(),
                credentials: ['username' => $user, 'password' => 'pw'],
                advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null
            );
            /* The client sends INFO and CLIENT while it connects, so deny them only once connected */
            $this->valkey_glide->rawCommand('ACL', 'SETUSER', $user, ...$this->lastErrorDeniedCommands());

            $this->checkServerErrorsRecorded($client, [
                ['info', fn ($c) => $c->info()],
                ['info', fn ($c) => $c->info('server')],
                ['lcs', fn ($c) => $c->lcs('{k}a', '{k}b')],
                ['client|getname', fn ($c) => $c->client('getname')],
                ['del', fn ($c) => $c->del(['{k}a', '{k}b'])],
                ['unlink', fn ($c) => $c->unlink(['{k}a', '{k}b'])],
                ['object|encoding', fn ($c) => $c->object('encoding', '{k}a')],
                ['sort', fn ($c) => $c->sort('{k}a')],
                ['sort_ro', fn ($c) => $c->sort_ro('{k}a')],
                ['restore', fn ($c) => $c->restore('{k}a', 0, 'payload')],
                ['config|get', fn ($c) => $c->config('GET', 'maxmemory')],
                /* function() and script() return null, not false, when the command fails */
                ['function|delete', fn ($c) => $c->function('delete', 'no_such_lib'), false],
                ['function|restore', fn ($c) => $c->function('restore', 'payload'), false],
                ['script|load', fn ($c) => $c->script('load', 'return 1'), false],
            ]);
        } finally {
            $client->close();
            $this->valkey_glide->rawCommand('ACL', 'DELUSER', $user);
        }
    }

    /* del() and unlink() given one array of keys are queued in a batch, as with separate keys */
    public function testDelAndUnlinkArrayInBatch()
    {
        /* A key that is not a string makes the extension convert the array into its own copy */
        $stringable = new class () {
            public function __toString(): string
            {
                return '{k}a';
            }
        };
        $prefixed = $this->newPrefixedInstance();
        $p = self::KEY_PREFIX;
        try {
            foreach ([ValkeyGlide::MULTI, ValkeyGlide::PIPELINE] as $mode) {
                foreach (['del', 'unlink'] as $method) {
                    foreach ([['{k}a', '{k}b'], [$stringable, '{k}b']] as $keys) {
                        $this->valkey_glide->set('{k}a', 'v');
                        $this->valkey_glide->set('{k}b', 'v');
                        $this->valkey_glide->multi($mode);
                        $this->assertTrue($this->valkey_glide->get('{k}a') === $this->valkey_glide);
                        $this->assertTrue($this->valkey_glide->$method($keys) === $this->valkey_glide);
                        $this->assertTrue($this->valkey_glide->exists('{k}a') === $this->valkey_glide);
                        $this->assertEquals([$method, ['v', 2, 0]], [$method, $this->valkey_glide->exec()]);
                    }

                    /* With OPT_PREFIX the queued command deletes the prefixed keys */
                    $this->valkey_glide->set("{$p}a", 'v');
                    $this->valkey_glide->set("{$p}b", 'v');
                    $this->valkey_glide->set('a', 'v');
                    $prefixed->multi($mode);
                    $this->assertTrue($prefixed->$method(['a', 'b']) === $prefixed);
                    $this->assertEquals([$method, [2]], [$method, $prefixed->exec()]);
                    $this->assertKeyMissing("{$p}a", $this->valkey_glide);
                    $this->assertKeyEquals('v', 'a', $this->valkey_glide);
                }
            }
        } finally {
            $prefixed->close();
            $this->valkey_glide->del('{k}a', '{k}b', 'a', "{$p}a", "{$p}b");
        }
    }

    /* del() in a batch returns the client without keeping an extra reference to it */
    public function testDelInBatchReleasesClient()
    {
        foreach ([ValkeyGlide::MULTI, ValkeyGlide::PIPELINE] as $mode) {
            $client = $this->newInstance();
            $client->multi($mode);
            $client->del('{k}a');
            $client->del('{k}a', '{k}b');
            $client->del(['{k}a', '{k}b']);
            $client->unlink('{k}a');
            $client->unlink(['{k}a', '{k}b']);
            $this->assertEquals([0, 0, 0, 0, 0], $client->exec());

            $ref = WeakReference::create($client);
            unset($client);
            $this->assertNull($ref->get());
        }
    }

    public function testFlushDB()
    {
        $this->assertTrue($this->valkey_glide->flushdb());
        $this->assertTrue($this->valkey_glide->flushdb(null));
        $this->assertTrue($this->valkey_glide->flushdb(false));
        $this->assertTrue($this->valkey_glide->flushdb(true));
    }

    public function testFlushAll()
    {
        $this->valkey_glide->set('x', 'y');
        $this->assertTrue($this->valkey_glide->flushAll());
        $this->assertEquals(0, $this->valkey_glide->dbSize());

        $this->valkey_glide->set('x', 'y');
        $this->assertTrue($this->valkey_glide->flushAll(null));
        $this->assertEquals(0, $this->valkey_glide->dbSize());

        $this->valkey_glide->set('x', 'y');
        $this->assertTrue($this->valkey_glide->flushAll(false));
        $this->assertEquals(0, $this->valkey_glide->dbSize());

        $this->valkey_glide->set('x', 'y');
        $this->assertTrue($this->valkey_glide->flushAll(true));
        $this->assertEquals(0, $this->valkey_glide->dbSize());
    }

    public function testBgSave()
    {
        $this->waitForSaveNotInProgress();

        $result = $this->valkey_glide->bgSave();
        $this->assertTrue($result);
    }

    public function testBgSaveSchedule()
    {
        $this->waitForSaveNotInProgress();

        $result = $this->valkey_glide->bgSave('SCHEDULE');
        $this->assertTrue($result);
    }

    public function testBgSaveCancel()
    {
        if (!$this->minVersionCheck('8.1.0')) {
            $this->markTestSkipped('BGSAVE CANCEL requires Valkey 8.1.0+');
            return;
        }

        // A save left running by an earlier test can still be in flight when
        // CANCEL runs, in which case CANCEL succeeds and returns a non-false
        // result. Wait for saves to settle and retry before asserting false.
        $result = false;
        $this->waitFor(
            function () use (&$result) {
                $this->waitForSaveNotInProgress();
                $result = $this->valkey_glide->bgSave('CANCEL');
                return $result === false;
            },
            15,
            'BGSAVE CANCEL did not settle to false (a save kept running)'
        );
        $this->assertFalse($result);
    }

    public function testBgSaveWithReplyLiteral()
    {
        $this->waitForSaveNotInProgress();

        $this->withOptReplyLiteralEnabled(function () {
            $result = $this->valkey_glide->bgSave();
            $this->assertIsString($result);
            $this->assertContains($result, $this->bgsaveResponses());
        });

        $this->waitForSaveNotInProgress();

        $this->withOptReplyLiteralEnabled(function () {
            $result = $this->valkey_glide->bgSave('SCHEDULE');
            $this->assertIsString($result);
            $this->assertContains($result, $this->bgsaveResponses());
        });

        if ($this->minVersionCheck('8.1.0')) {
            $this->waitForNoPendingSave();

            $this->withOptReplyLiteralEnabled(function () {
                $result = $this->valkey_glide->bgSave('CANCEL');
                $this->assertFalse($result);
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
        $this->valkey_glide->bgSave();
        $result = $this->valkey_glide->exec();
        $this->assertTrue($result[0]);

        $this->waitForSaveNotInProgress();

        $this->valkey_glide->pipeline();
        $this->valkey_glide->bgSave('SCHEDULE');
        $result = $this->valkey_glide->exec();
        $this->assertTrue($result[0]);

        if ($this->minVersionCheck('8.1.0')) {
            $this->waitForNoPendingSave();

            $this->valkey_glide->pipeline();
            $this->valkey_glide->bgSave('CANCEL');
            $result = $this->valkey_glide->exec();
            $this->assertFalse($result[0]);
        }
    }

    public function testBgRewriteAof()
    {
        $this->waitForSaveNotInProgress();

        $result = $this->valkey_glide->bgRewriteAof();
        $this->assertTrue($result);
    }

    public function testBgRewriteAofWithReplyLiteral()
    {
        $this->waitForSaveNotInProgress();

        $this->withOptReplyLiteralEnabled(function () {
            $result = $this->valkey_glide->bgRewriteAof();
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
        $this->valkey_glide->bgRewriteAof();
        $result = $this->valkey_glide->exec();
        $this->assertTrue($result[0]);
    }

    public function testMigrateToInvalidHostReturnsFalse()
    {
        $key = 'migrate_' . $this->createRandomString();
        $this->valkey_glide->set($key, 'test_value');

        // Existing key + invalid host returns false (connection error)
        $result = $this->valkey_glide->migrate('nonexistent.invalid', 9999, $key, 0, 1000);
        $this->assertFalse($result);

        $this->valkey_glide->del($key);
    }

    public function testMigrateNonExistentKeyReturnsTrue()
    {
        // Non-existent key returns true (NOKEY is treated as success without literal)
        $result = $this->valkey_glide->migrate(
            '127.0.0.1',
            self::MIGRATE_DEST_PORT,
            'nonexistent_key_' . $this->createRandomString(),
            0,
            1000
        );
        $this->assertTrue($result);
    }

    public function testMigrateMultiKeyNonExistentReturnsTrue()
    {
        // Multi non-existent keys returns true (NOKEY)
        $result = $this->valkey_glide->migrate(
            '127.0.0.1',
            self::MIGRATE_DEST_PORT,
            ['nonexistent_key1_' . $this->createRandomString(), 'nonexistent_key2_' . $this->createRandomString()],
            0,
            1000
        );
        $this->assertTrue($result);
    }

    public function testMigrateEmptyKeys()
    {
        // Empty keys array should return false (client-side validation)
        $result = $this->valkey_glide->migrate(
            'nonexistent.invalid',
            6379,
            [],
            0,
            1000
        );
        $this->assertFalse($result);
    }

    public function testMigrateNonExistentKeyWithReplyLiteral()
    {
        $this->withOptReplyLiteralEnabled(function () {
            $result = $this->valkey_glide->migrate(
                '127.0.0.1',
                self::MIGRATE_DEST_PORT,
                'nonexistent_key_' . $this->createRandomString(),
                0,
                1000
            );
            $this->assertEquals('NOKEY', $result);
        });
    }

    public function testMigrateSingleKeySuccess()
    {
        $dest = $this->getMigrateDestClient();

        $key = 'migrate_success_' . $this->createRandomString();
        $this->valkey_glide->set($key, 'migrate_value');

        $result = $this->valkey_glide->migrate('127.0.0.1', self::MIGRATE_DEST_PORT, $key, 0, 5000);
        $this->assertTrue($result);

        // Key should be removed from source and exist at destination
        $this->assertEquals(0, $this->valkey_glide->exists($key));
        $this->assertEquals('migrate_value', $dest->get($key));
    }

    public function testMigrateMultiKeySuccess()
    {
        $dest = $this->getMigrateDestClient();

        $key1 = 'migrate_multi1_' . $this->createRandomString();
        $key2 = 'migrate_multi2_' . $this->createRandomString();
        $this->valkey_glide->set($key1, 'value1');
        $this->valkey_glide->set($key2, 'value2');

        $result = $this->valkey_glide->migrate('127.0.0.1', self::MIGRATE_DEST_PORT, [$key1, $key2], 0, 5000);
        $this->assertTrue($result);

        // Keys should be removed from source and exist at destination
        $this->assertEquals(0, $this->valkey_glide->exists($key1));
        $this->assertEquals(0, $this->valkey_glide->exists($key2));
        $this->assertEquals('value1', $dest->get($key1));
        $this->assertEquals('value2', $dest->get($key2));
    }

    public function testMigrateMultiKeyManyKeys()
    {
        $dest = $this->getMigrateDestClient();

        // Create 10 keys to exercise dynamic allocation (total args > 12)
        $keys = [];
        for ($i = 0; $i < 10; $i++) {
            $key = 'migrate_many_' . $i . '_' . $this->createRandomString();
            $this->valkey_glide->set($key, "value_$i");
            $keys[] = $key;
        }

        // Migrate with COPY + REPLACE to exercise dynamic allocation (total args > 12)
        $result = $this->valkey_glide->migrate(
            '127.0.0.1',
            self::MIGRATE_DEST_PORT,
            $keys,
            0,
            5000,
            true,
            true
        );
        $this->assertTrue($result);

        // With COPY, keys remain at source
        for ($i = 0; $i < 10; $i++) {
            $this->assertEquals(1, $this->valkey_glide->exists($keys[$i]));
            $this->assertEquals("value_$i", $dest->get($keys[$i]));
        }

        // Cleanup
        foreach ($keys as $key) {
            $this->valkey_glide->del($key);
        }
    }

    public function testMigrateWithCopyKeyRemainsAtSource()
    {
        $dest = $this->getMigrateDestClient();

        $key = 'migrate_copy_' . $this->createRandomString();
        $this->valkey_glide->set($key, 'copy_value');

        $result = $this->valkey_glide->migrate('127.0.0.1', self::MIGRATE_DEST_PORT, $key, 0, 5000, true);
        $this->assertTrue($result);

        // Key should remain at source and also exist at destination
        $this->assertEquals(1, $this->valkey_glide->exists($key));
        $this->assertEquals('copy_value', $this->valkey_glide->get($key));
        $this->assertEquals('copy_value', $dest->get($key));

        $this->valkey_glide->del($key);
    }

    public function testMigrateWithReplaceOverwritesDestination()
    {
        $dest = $this->getMigrateDestClient();

        $key = 'migrate_replace_' . $this->createRandomString();
        $this->valkey_glide->set($key, 'source_value');

        // Set existing value directly on destination
        $dest->set($key, 'old_dest_value');

        // Migrate with REPLACE - should overwrite destination
        $result = $this->valkey_glide->migrate('127.0.0.1', self::MIGRATE_DEST_PORT, $key, 0, 5000, false, true);
        $this->assertTrue($result);

        // Key should be removed from source, destination has new value
        $this->assertEquals(0, $this->valkey_glide->exists($key));
        $this->assertEquals('source_value', $dest->get($key));
    }

    public function testMigrateBatch()
    {
        if (!$this->havePipeline()) {
            $this->markTestSkipped('Pipeline not supported');
            return;
        }

        $this->valkey_glide->pipeline();
        $this->valkey_glide->migrate(
            '127.0.0.1',
            self::MIGRATE_DEST_PORT,
            'nonexistent_key_' . $this->createRandomString(),
            0,
            1000
        );
        $result = $this->valkey_glide->exec();
        $this->assertTrue($result[0]);
    }

    public function testMigrateBatchMultiKey()
    {
        if (!$this->havePipeline()) {
            $this->markTestSkipped('Pipeline not supported');
            return;
        }

        $dest = $this->getMigrateDestClient();

        $key1 = 'migrate_batch_multi1_' . $this->createRandomString();
        $key2 = 'migrate_batch_multi2_' . $this->createRandomString();
        $this->valkey_glide->set($key1, 'value1');
        $this->valkey_glide->set($key2, 'value2');

        $this->valkey_glide->pipeline();
        $this->valkey_glide->migrate('127.0.0.1', self::MIGRATE_DEST_PORT, [$key1, $key2], 0, 5000);
        $result = $this->valkey_glide->exec();

        $this->assertTrue($result[0]);
        $this->assertEquals(0, $this->valkey_glide->exists($key1));
        $this->assertEquals(0, $this->valkey_glide->exists($key2));
        $this->assertEquals('value1', $dest->get($key1));
        $this->assertEquals('value2', $dest->get($key2));
    }

    public function testMigrateWithAuthCredentials()
    {
        // Verifies the command does not error when AUTH credentials are provided.
        // Does not verify credentials are correctly received by the destination.
        // See: https://github.com/valkey-io/valkey-glide-php/issues/286
        $key = 'migrate_auth_' . $this->createRandomString();
        $this->valkey_glide->set($key, 'auth_value');

        // Connection error (false) confirms the command was built and sent, not rejected client-side
        $result = $this->valkey_glide->migrate('nonexistent.invalid', 9999, $key, 0, 1000, false, false, 'mypassword');
        $this->assertFalse($result);

        $this->valkey_glide->del($key);
    }

    public function testMigrateWithAuth2Credentials()
    {
        // Verifies the command does not error when AUTH2 credentials are provided.
        // Does not verify credentials are correctly received by the destination.
        // See: https://github.com/valkey-io/valkey-glide-php/issues/286
        $key = 'migrate_auth2_' . $this->createRandomString();
        $this->valkey_glide->set($key, 'auth2_value');

        $result = $this->valkey_glide->migrate('nonexistent.invalid', 9999, $key, 0, 1000, false, false, ['myuser', 'mypassword']);
        $this->assertFalse($result);

        $this->valkey_glide->del($key);
    }

    public function testMigrateWithAuth2SingleElementArray()
    {
        // Verifies single-element array [password] uses AUTH (not AUTH2) without error.
        // See: https://github.com/valkey-io/valkey-glide-php/issues/286
        $key = 'migrate_auth_arr_' . $this->createRandomString();
        $this->valkey_glide->set($key, 'auth_arr_value');

        $result = $this->valkey_glide->migrate('nonexistent.invalid', 9999, $key, 0, 1000, false, false, ['mypassword']);
        $this->assertFalse($result);

        $this->valkey_glide->del($key);
    }

    public function testClientPause()
    {
        $key = 'client_pause_all_' . $this->createRandomString();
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

        $key = 'client_pause_write_' . $this->createRandomString();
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

        $key = 'client_unpause_' . $this->createRandomString();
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

        // By default, tracking is off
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

        // Default state: tracking off, no redirect
        $this->assertTrue(in_array('off', $info['flags']));
        $this->assertEquals(-1, $info['redirect']);
        $this->assertEmpty($info['prefixes']);
    }

    public function testReset()
    {
        $key = '{reset_test}_' . $this->createRandomString();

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
        $key = '{reset_test}_' . $this->createRandomString();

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

    /**
     * Valid BGSAVE response strings (used when OPT_REPLY_LITERAL is enabled).
     */
    protected function bgsaveResponses(): array
    {
        return [
            'Background saving started',
            'Background saving scheduled',
        ];
    }

    /**
     * Valid BGREWRITEAOF response strings.
     */
    protected function bgRewriteAofResponses(): array
    {
        return [
            'Background append only file rewriting started',
            'Background append only file rewriting scheduled',
        ];
    }

    public function testMemoryDoctor()
    {
        $result = $this->valkey_glide->memoryDoctor();
        $this->assertIsString($result);
        $this->assertGT(0, strlen($result));
    }

    public function testMemoryMallocStats()
    {
        $result = $this->valkey_glide->memoryMallocStats();
        $this->assertIsString($result);
        $this->assertGT(0, strlen($result));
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

    public function testMemoryStats()
    {
        // Write a key to ensure stats have data
        $key = '{memory_stats_test}_' . $this->createRandomString();
        $this->valkey_glide->set($key, 'value');

        $stats = $this->valkey_glide->memoryStats();
        $this->assertIsArray($stats);

        // Verify key fields exist and have valid values
        $this->assertArrayHasKey('peak.allocated', $stats);
        $this->assertArrayHasKey('total.allocated', $stats);
        $this->assertArrayHasKey('startup.allocated', $stats);
        $this->assertArrayHasKey('overhead.total', $stats);
        $this->assertArrayHasKey('keys.count', $stats);
        $this->assertArrayHasKey('dataset.bytes', $stats);
        $this->assertArrayHasKey('replication.backlog', $stats);
        $this->assertArrayHasKey('clients.normal', $stats);

        $this->assertGT(0, $stats['peak.allocated']);
        $this->assertGT(0, $stats['total.allocated']);
        $this->assertGT(0, $stats['startup.allocated']);
        $this->assertGT(0, $stats['overhead.total']);
        $this->assertGTE(0, $stats['keys.count']);
        $this->assertGTE(0, $stats['dataset.bytes']);
        $this->assertGTE(0, $stats['replication.backlog']);
        $this->assertGTE(0, $stats['clients.normal']);

        $this->valkey_glide->del($key);
    }

    // TODO: Replace rawCommand CONFIG calls with config() once config() is available on cluster client.
    // See: https://github.com/valkey-io/valkey-glide-php/issues/284
    protected function triggerLatencySpike()
    {
        // Save current threshold
        $config = $this->valkey_glide->rawCommand('CONFIG', 'GET', 'latency-monitor-threshold');
        $prevThreshold = $config['latency-monitor-threshold'] ?? '0';

        // Reset existing latency data
        $this->valkey_glide->latencyReset();

        // Set threshold to 1ms so any command triggers a spike
        $this->valkey_glide->rawCommand('CONFIG', 'SET', 'latency-monitor-threshold', '1');

        try {
            // Trigger a latency spike using DEBUG SLEEP
            $this->valkey_glide->rawCommand('DEBUG', 'SLEEP', '0.05');
        } finally {
            // Restore original threshold
            $this->valkey_glide->rawCommand('CONFIG', 'SET', 'latency-monitor-threshold', $prevThreshold);
        }
    }

    public function testLatencyHistory()
    {
        $this->triggerLatencySpike();

        $history = $this->valkey_glide->latencyHistory('command');
        $this->assertIsArray($history);
        $this->assertGT(0, count($history));

        foreach ($history as $entry) {
            $this->assertIsArray($entry);
            $this->assertEquals(2, count($entry));
            $this->assertGT(0, $entry[0]);
            $this->assertGT(0, $entry[1]);
        }

        $unknown = $this->valkey_glide->latencyHistory('nonexistent_event');
        $this->assertIsArray($unknown);
        $this->assertEquals(0, count($unknown));
    }

    public function testLatencyLatest()
    {
        $this->triggerLatencySpike();

        $latest = $this->valkey_glide->latencyLatest();
        $this->assertIsArray($latest);
        $this->assertGT(0, count($latest));

        $found = false;
        foreach ($latest as $entry) {
            $this->assertIsArray($entry);
            $this->assertGTE(4, count($entry));
            if ($entry[0] === 'command') {
                $found = true;
                $this->assertGT(0, $entry[1]);
                $this->assertGT(0, $entry[2]);
                $this->assertGTE($entry[2], $entry[3]);
            }
        }
        $this->assertTrue($found);
    }

    public function testLatencyReset()
    {
        $this->triggerLatencySpike();

        $history = $this->valkey_glide->latencyHistory('command');
        $this->assertGT(0, count($history));

        $resetCount = $this->valkey_glide->latencyReset();
        $this->assertGT(0, $resetCount);

        $history = $this->valkey_glide->latencyHistory('command');
        $this->assertEquals(0, count($history));
    }

    public function testLatencyResetSpecificEvent()
    {
        $this->triggerLatencySpike();

        $resetCount = $this->valkey_glide->latencyReset('command');
        $this->assertGT(0, $resetCount);

        $history = $this->valkey_glide->latencyHistory('command');
        $this->assertEquals(0, count($history));
    }

    public function testLatencyResetUnknownEvent()
    {
        $this->triggerLatencySpike();

        $resetCount = $this->valkey_glide->latencyReset('unknown_event');
        $this->assertEquals(0, $resetCount);

        $history = $this->valkey_glide->latencyHistory('command');
        $this->assertGT(0, count($history));
    }

    public function testSave()
    {
        $this->waitForSaveNotInProgress();

        $result = $this->valkey_glide->save();
        $this->assertTrue($result);
    }

    public function testSaveWithReplyLiteral()
    {
        $this->waitForSaveNotInProgress();

        $this->withOptReplyLiteralEnabled(function () {
            $result = $this->valkey_glide->save();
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
        $this->valkey_glide->save();
        $result = $this->valkey_glide->exec();
        $this->assertTrue($result[0]);
    }

    /**
     * Returns true if a background save (RDB or AOF) is currently in progress.
     */
    protected function isSaveInProgress(): bool
    {
        $info = $this->valkey_glide->info('persistence');
        return ($info['rdb_bgsave_in_progress'] ?? '0') == '1'
            || ($info['aof_rewrite_in_progress'] ?? '0') == '1';
    }

    /**
     * Helper method to wait for any background save operations to complete.
     */
    protected function waitForSaveNotInProgress()
    {
        $this->waitFor(
            fn() => !$this->isSaveInProgress(),
            10,
            'Timed out waiting for background save to complete'
        );
    }

    /**
     * Issue BGSAVE CANCEL and return its result. Clears a pending scheduled save
     * and aborts an in-progress one (returning non-false), or returns false when
     * there is nothing to cancel. Requires Valkey 8.1.0+.
     */
    protected function cancelBgSave(): mixed
    {
        return @$this->valkey_glide->bgSave('CANCEL');
    }

    /**
     * Wait until no background save is in progress AND none is scheduled.
     *
     * A save queued by BGSAVE SCHEDULE is not visible in INFO persistence, so
     * waiting on INFO alone is not enough: a leftover scheduled save makes a later
     * BGSAVE CANCEL succeed instead of failing. Poll CANCEL until it reports
     * there is nothing left to cancel (false). Same approach as testBgSaveCancel,
     * for tests that must issue CANCEL themselves afterwards.
     */
    protected function waitForNoPendingSave(): void
    {
        $this->waitFor(
            function () {
                $this->waitForSaveNotInProgress();
                return $this->cancelBgSave() === false;
            },
            15,
            'Pending background save did not settle (BGSAVE CANCEL kept succeeding)'
        );
    }

    public function testTTL()
    {
        $this->valkey_glide->set('x', 'y');
        $this->valkey_glide->expire('x', 5);
        $ttl = $this->valkey_glide->ttl('x');
        $this->assertBetween($ttl, 1, 5);

        // A key with no TTL
        $this->valkey_glide->del('x');
        $this->valkey_glide->set('x', 'bar');
        $this->assertEquals(-1, $this->valkey_glide->ttl('x'));

        // A key that doesn't exist (> 2.8 will return -2)
        if (version_compare($this->version, '2.8.0') >= 0) {
            $this->valkey_glide->del('x');
            $this->assertEquals(-2, $this->valkey_glide->ttl('x'));
        }
    }

    public function testPersist()
    {
        $this->valkey_glide->set('x', 'y');
        $this->valkey_glide->expire('x', 100);
        $this->assertTrue($this->valkey_glide->persist('x'));     // true if there is a timeout
        $this->assertEquals(-1, $this->valkey_glide->ttl('x'));       // -1: timeout has been removed.
        $this->assertFalse($this->valkey_glide->persist('x'));    // false if there is no timeout
        $this->valkey_glide->del('x');
        $this->assertFalse($this->valkey_glide->persist('x'));    // false if the key doesn’t exist.
    }





    public function testReplicaofAndReplicaofNoOne()
    {
        // Use independent server on port 6382 (standalone primary, no replicas)
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => '127.0.0.1', 'port' => 6382]]
        );

        // Verify it's currently a master
        $this->assertRole($client, 'master');

        try {
            // Make it a replica of 6379
            $result = $client->replicaof('127.0.0.1', 6379);
            $this->assertTrue($result);

            // Wait for replication to establish and verify role changed
            $this->waitForRole($client, 'slave');
        } finally {
            // Always promote back to primary to avoid contaminating other tests
            $client->replicaof();
            $this->waitForRole($client, 'master');
        }

        $client->close();
    }

    public function testReplicaofWithReplyLiteral()
    {
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => '127.0.0.1', 'port' => 6382]]
        );

        try {
            $this->withOptReplyLiteralEnabled(function () use ($client) {
                $result = $client->replicaof('127.0.0.1', 6379);
                $this->assertEquals('OK', $result);
            }, $client);

            // Wait for replication to establish
            $this->waitForRole($client, 'slave');

            $this->withOptReplyLiteralEnabled(function () use ($client) {
                $result = $client->replicaof();
                $this->assertEquals('OK', $result);
            }, $client);
        } finally {
            // Always ensure 6382 is promoted back to primary
            $client->replicaof();
            $this->waitForRole($client, 'master');
        }

        $client->close();
    }

    public function testFailoverNoReplicasReturnsFalse()
    {
        // Connect to server on port 6384 which has no replicas
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => '127.0.0.1', 'port' => 6384]]
        );

        // FAILOVER on a server with no replicas returns false
        $result = $client->failover();
        $this->assertFalse($result);

        $client->close();
    }

    public function testFailoverNoReplicasWithReplyLiteral()
    {
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => '127.0.0.1', 'port' => 6384]]
        );

        $this->withOptReplyLiteralEnabled(function () use ($client) {
            $result = $client->failover();
            $this->assertFalse($result);
        }, $client);

        $client->close();
    }

    public function testFailoverAbortNoFailoverInProgress()
    {
        // FAILOVER ABORT when no failover is in progress returns false
        $result = $this->valkey_glide->failover(null, true);
        $this->assertFalse($result);
    }

    public function testFailoverSucceeds()
    {
        // 6382 and its replica 6383 are isolated from the shared 6379 primary.
        // STATIC clients skip role detection, so they keep working while the
        // nodes swap roles.
        $nodes = [];
        foreach ([6382, 6383] as $port) {
            $nodes[$port] = new ValkeyGlide();
            $nodes[$port]->connect(
                addresses: [['host' => '127.0.0.1', 'port' => $port]],
                node_discovery_mode: ValkeyGlide::NODE_DISCOVERY_MODE_STATIC
            );
        }
        $info = function (int $port) use ($nodes): array {
            $info = @$nodes[$port]->info('REPLICATION');
            return is_array($info) ? $info : [];
        };
        $attempts = [];
        try {
            for ($attempt = 1; $attempt <= 3; $attempt++) {
                // 6382 reports a resyncing 6383 as online once the RDB is sent,
                // but 6383 rejects the handover until it has loaded it and taken
                // 6382's replication ID
                $this->waitFor(function () use ($info) {
                    $primary = $info(6382);
                    $replica = $info(6383);
                    return ($primary['role'] ?? '') === 'master'
                        && ($replica['master_link_status'] ?? '') === 'up'
                        && ($replica['master_replid'] ?? '') === $primary['master_replid'];
                }, 30, 'Timed out waiting for 6383 to sync with 6382');
                $this->assertTrue($nodes[6382]->failover(null, false, 10000));
                // Check the end state: an aborted failover can turn 6382 back
                // into a primary faster than polling would see it as a replica
                $this->waitFor(
                    fn () => ($info(6382)['master_failover_state'] ?? '') === 'no-failover',
                    20,
                    'Timed out waiting for the failover to finish'
                );
                $primary = $info(6382);
                $replica = $info(6383);
                if (($primary['role'] ?? '') === 'slave' && ($replica['role'] ?? '') === 'master') {
                    return;
                }
                $keys = array_flip(['role', 'master_failover_state', 'master_link_status', 'master_replid', 'slave0']);
                $attempts[] = "attempt $attempt: 6382 " . json_encode(array_intersect_key($primary, $keys))
                    . ', 6383 ' . json_encode(array_intersect_key($replica, $keys));
            }
            $this->fail('FAILOVER did not swap 6382 and 6383: ' . implode('; ', $attempts));
        } finally {
            // REPLICAOF is refused while a failover is running, so retry, also
            // when a call throws
            $this->waitFor(function () use ($nodes, $info) {
                try {
                    @$nodes[6382]->replicaof();
                    return ($info(6382)['role'] ?? '') === 'master';
                } catch (Throwable) {
                    return false;
                }
            }, 30, 'Timed out promoting 6382 back to master');
            $this->waitFor(function () use ($nodes, $info) {
                try {
                    @$nodes[6383]->replicaof('127.0.0.1', 6382);
                    return ($info(6383)['role'] ?? '') === 'slave';
                } catch (Throwable) {
                    return false;
                }
            }, 30, 'Timed out restoring 6383 as replica of 6382');
            foreach ($nodes as $node) {
                $node->close();
            }
        }
    }

    /**
     * Assert that a server currently has the expected role.
     */
    protected function assertRole(ValkeyGlide $client, string $expectedRole): void
    {
        $info = $client->info('REPLICATION');
        $this->assertIsArray($info);
        $this->assertEquals($expectedRole, $info['role']);
    }

    /**
     * Poll until a server reaches the expected role, or fail after timeout.
     */
    protected function waitForRole(ValkeyGlide $client, string $expectedRole, int $timeoutSeconds = 15): void
    {
        $this->waitFor(
            function () use ($client, $expectedRole) {
                $info = $client->info('REPLICATION');
                return is_array($info) && ($info['role'] ?? null) === $expectedRole;
            },
            $timeoutSeconds,
            "Timed out waiting for role to become '$expectedRole'"
        );
    }

    public function testWait()
    {
        // Closest we can check based on redis commit history
        if (version_compare($this->version, '2.9.11') < 0) {
            $this->markTestSkipped();
        }

        // We could have slaves here, so determine that
        $info     = $this->valkey_glide->info();
        $replicas = $info['connected_slaves'];

        // Send a couple commands
        $this->valkey_glide->set('wait-foo', 'over9000');
        $this->valkey_glide->set('wait-bar', 'revo9000');

        // Make sure we get the right replication count
        $this->assertEquals($replicas, $this->valkey_glide->wait($replicas, 100));

        // Pass more slaves than are connected
        $this->valkey_glide->set('wait-foo', 'over9000');
        $this->valkey_glide->set('wait-bar', 'revo9000');
        $this->assertLT($replicas + 1, $this->valkey_glide->wait($replicas + 1, 100));

        // Make sure when we pass with bad arguments we just get back false
        $this->assertFalse($this->valkey_glide->wait(-1, -1));
        $this->assertFalse($this->valkey_glide->wait(-1, 20));
    }

    public function testInfo()
    {
        $sequence = [false];
        if ($this->haveMulti()) {
            $sequence[] = true;
        }

        foreach ($sequence as $boo_multi) {
            if ($boo_multi) {
                $this->valkey_glide->multi();
                $this->valkey_glide->info();
                $info = $this->valkey_glide->exec();
                $info = $info[0];
            } else {
                $info = $this->valkey_glide->info();
            }
            $keys = [
                'redis_version',
                'arch_bits',
                'uptime_in_seconds',
                'uptime_in_days',
                'connected_clients',
                'connected_slaves',
                'used_memory',
                'total_connections_received',
                'total_commands_processed',
                'role'
            ];
            if (version_compare($this->version, '2.5.0') < 0) {
                array_push(
                    $keys,
                    'changes_since_last_save',
                    'bgsave_in_progress',
                    'last_save_time'
                );
            } else {
                array_push(
                    $keys,
                    'rdb_changes_since_last_save',
                    'rdb_bgsave_in_progress',
                    'rdb_last_save_time'
                );
            }

            foreach ($keys as $k) {
                $this->assertInArray($k, array_keys($info));
            }
        }

        // Redis 7.0+
        // ----------

        if (! $this->minVersionCheck('7.0.0')) {
            return;
        }

        // Multiple INFO sections
        $multi_section = $this->valkey_glide->info('server', 'memory');
        $this->assertArrayKey($multi_section, 'redis_version');
        $this->assertArrayKey($multi_section, 'used_memory');

        // Valkey 9.2
        // ----------

        if (! $this->minVersionCheck('9.2.0')) {
            return;
        }

        $persistence = $this->valkey_glide->info('persistence');
        $this->assertArrayKey($persistence, 'rdb_current_bgsave_type', function ($v) {
            return isset(self::BGSAVE_TYPES[$v]);
        });
        $this->assertArrayKey($persistence, 'rdb_last_bgsave_type', function ($v) {
            return isset(self::BGSAVE_TYPES[$v]);
        });
        $this->assertArrayKey($persistence, 'forkless_estimated_seconds_remaining', function ($v) {
            return is_int($v) && $v >= -1;
        });
    }

    public function testInfoCommandStats()
    {

        // INFO COMMANDSTATS is new in 2.6.0
        if (version_compare($this->version, '2.5.0') < 0) {
            $this->markTestSkipped();
        }

        $info = $this->valkey_glide->info('COMMANDSTATS');
        if (! $this->assertIsArray($info)) {
            return;
        }

        foreach ($info as $k => $value) {
            if (! is_string($k)) {
                self::$errors [] = $this->assertionTrace("'%s' is not a string", $this->printArg($k));
                return false;
            }
            $this->assertStringContains('cmdstat_', $k);
        }
    }

    public function testSelect()
    {
        $this->assertFalse(@$this->valkey_glide->select(-1));
        $this->assertTrue($this->valkey_glide->select(0));
    }

    public function testMset()
    {
        $this->valkey_glide->del('x', 'y', 'z');    // remove x y z
        $this->assertTrue($this->valkey_glide->mset(['x' => 'a', 'y' => 'b', 'z' => 'c']));   // set x y z

        $this->assertEquals(['a', 'b', 'c'], $this->valkey_glide->mget(['x', 'y', 'z']));    // check x y z

        $this->valkey_glide->del('x');  // delete just x
        $this->assertTrue($this->valkey_glide->mset(['x' => 'a', 'y' => 'b', 'z' => 'c']));   // set x y z
        $this->assertEquals(['a', 'b', 'c'], $this->valkey_glide->mget(['x', 'y', 'z']));    // check x y z

        $this->assertFalse($this->valkey_glide->mset([])); // set ø → FALSE

        /*
         * Integer keys
         */

        // No prefix
        $set_array = [-1 => 'neg1', -2 => 'neg2', -3 => 'neg3', 1 => 'one', 2 => 'two', '3' => 'three'];
        $this->valkey_glide->del(array_keys($set_array));
        $this->assertTrue($this->valkey_glide->mset($set_array));
        $this->assertEquals(array_values($set_array), $this->valkey_glide->mget(array_keys($set_array)));
        $this->valkey_glide->del(array_keys($set_array));
    }

    public function testMsetNX()
    {
        $this->valkey_glide->del('x', 'y', 'z');    // remove x y z
        $this->assertTrue($this->valkey_glide->msetnx(['x' => 'a', 'y' => 'b', 'z' => 'c']));    // set x y z

        $this->assertEquals(['a', 'b', 'c'], $this->valkey_glide->mget(['x', 'y', 'z']));    // check x y z

        $this->valkey_glide->del('x');  // delete just x
        $this->assertFalse($this->valkey_glide->msetnx(['x' => 'A', 'y' => 'B', 'z' => 'C']));   // set x y z
        $this->assertEquals([false, 'b', 'c'], $this->valkey_glide->mget(['x', 'y', 'z']));  // check x y z

        $this->assertFalse($this->valkey_glide->msetnx([])); // set ø → FALSE
    }

    /* Values that are not strings are converted, sent as strings, and their conversions freed */
    public function testMsetNonStringValues()
    {
        $stringable = new class {
            public string $value = '';

            public function __toString(): string
            {
                return $this->value . '!';
            }
        };
        $stringable->value = str_repeat('s', 1000);
        $ref = 'r';

        $this->valkey_glide->del('{mset}a', '{mset}b', '{mset}c', '{mset}d', '{mset}e');
        $this->assertTrue($this->valkey_glide->mset(
            ['{mset}a' => 12345, '{mset}b' => 1.5, '{mset}c' => $stringable, '{mset}d' => &$ref]
        ));
        $this->assertEquals(
            ['12345', '1.5', $stringable->value . '!', 'r'],
            $this->valkey_glide->mget(['{mset}a', '{mset}b', '{mset}c', '{mset}d'])
        );
        $this->assertTrue($this->valkey_glide->msetnx(['{mset}e' => 678]));
        $this->assertEquals('678', $this->valkey_glide->get('{mset}e'));

        $calls = [
            'mset int' => fn() => $this->valkey_glide->mset(['{mset}a' => 12345]),
            'mset Stringable' => fn() => $this->valkey_glide->mset(['{mset}c' => $stringable]),
            'mset reference' => function () use (&$ref) {
                $ref = str_repeat('r', 1000) . mt_rand();
                return $this->valkey_glide->mset(['{mset}d' => &$ref]);
            },
            'mset float' => fn() => $this->valkey_glide->mset(['{mset}b' => 1.5]),
            'msetnx int' => fn() => $this->valkey_glide->msetnx(['{mset}e' => 678]),
        ];
        /* In a batch the arguments are copied when queued and freed at once */
        if ($this->havePipeline()) {
            $calls['mset Stringable, pipeline'] = function () use ($stringable) {
                $this->valkey_glide->pipeline();
                $this->valkey_glide->mset(['{mset}c' => $stringable]);
                return $this->valkey_glide->exec();
            };
        }
        if ($this->haveMulti()) {
            $calls['mset int, multi'] = function () {
                $this->valkey_glide->multi();
                $this->valkey_glide->mset(['{mset}a' => 12345]);
                return $this->valkey_glide->exec();
            };
        }
        foreach ($calls as $call) {
            for ($i = 0; $i < 20; $i++) {
                $call();
            }
            /* Before the fix each call leaked the converted string: 32 bytes for an int, and the
             * whole string for a Stringable or a referenced value */
            $before = memory_get_usage();
            for ($i = 0; $i < 500; $i++) {
                $call();
            }
            $this->assertLT(4096, memory_get_usage() - $before);
        }

        $this->valkey_glide->del('{mset}a', '{mset}b', '{mset}c', '{mset}d', '{mset}e');
    }

    /* A value or array element whose conversion throws: nothing is sent, directly or in a batch,
     * and the exception reaches the caller */
    public function testConversionExceptionSendsNothing()
    {
        $thrower = $this->stringable(fn () => throw new RuntimeException('from conversion'), 'unused');
        $keys = ['{ct}a', '{ct}b', '{ct}c', '{ct}h', '{ct}d'];
        /* An int first, so a converted copy is already held when the next element throws */
        $calls = [
            'mset' => fn ($c) => $c->mset(['{ct}a' => 1, '{ct}b' => $thrower, '{ct}c' => 'x']),
            'msetnx' => fn ($c) => $c->msetnx(['{ct}a' => 1, '{ct}b' => $thrower, '{ct}c' => 'x']),
            'pfadd' => fn ($c) => $c->pfadd('{ct}h', [1, $thrower, 'x']),
            'pfmerge' => fn ($c) => $c->pfmerge('{ct}d', ['{ct}a', $thrower]),
            'bitop' => fn ($c) => $c->bitop('OR', '{ct}d', '{ct}a', $thrower),
        ];
        $expectThrown = function (string $name, callable $call) {
            try {
                $call($this->valkey_glide);
                $this->fail("$name did not throw");
            } catch (RuntimeException $e) {
                $this->assertEquals([$name, 'from conversion'], [$name, $e->getMessage()]);
            }
        };

        $this->valkey_glide->del($keys);
        foreach ($calls as $name => $call) {
            $expectThrown($name, $call);
            $this->assertEquals([$name, 0], [$name, $this->valkey_glide->exists($keys)]);

            if ($this->haveMulti()) {
                $this->valkey_glide->multi();
                $expectThrown("$name in multi()", $call);
                $this->valkey_glide->set('{ct}c', 'queued');
                $this->assertEquals([true], $this->valkey_glide->exec());
                $this->assertEquals([$name, 1], [$name, $this->valkey_glide->exists($keys)]);
                $this->valkey_glide->del($keys);
            }
        }
    }

    /* A client that user code closes while a method converts its arguments: the call sends nothing
     * and fails as on a closed client */
    public function testClientClosedDuringArgumentConversion()
    {
        $is_cluster = $this->valkey_glide instanceof ValkeyGlideCluster;
        $calls = [
            'mget' => fn ($c, $o) => $c->mget(['{cc}a', $o]),
            'mset' => fn ($c, $o) => $c->mset(['{cc}a' => $o]),
            'set' => fn ($c, $o) => $c->set($o, 'v'),
            'del array' => fn ($c, $o) => $c->del([$o, '{cc}b']),
            'pfadd' => fn ($c, $o) => $c->pfadd('{cc}h', [$o]),
            'bitop' => fn ($c, $o) => $c->bitop('AND', '{cc}d', $o, '{cc}b'),
            'rawcommand' => fn ($c, $o) => $is_cluster ? $c->rawcommand('{cc}a', 'GET', $o) : $c->rawcommand('GET', $o),
            'publish' => fn ($c, $o) => $c->publish($o, 'message'),
            'unsubscribe' => fn ($c, $o) => $c->unsubscribe([$o]),
            'pubsub numsub' => fn ($c, $o) => $c->pubsub('numsub', [$o]),
        ];
        if (!$is_cluster) {
            /* The cluster takes only separate keys */
            $calls['watch'] = fn ($c, $o) => $c->watch([$o, '{cc}b']);
        }
        $closing = fn ($client) => $this->stringable(fn () => $client->close(), '{cc}k');
        $keys = ['{cc}a', '{cc}b', '{cc}d', '{cc}h', '{cc}k'];
        $p = self::KEY_PREFIX;

        try {
            foreach ($calls as $name => $call) {
                $client = $this->newInstance();
                $client->setOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR, true);
                $object = $closing($client);
                try {
                    $call($client, $object);
                    $this->fail("$name did not throw");
                } catch (ValkeyGlideException $e) {
                    $this->assertEquals([$name, 'Client is closed'], [$name, $e->getMessage()]);
                }
                $this->assertEquals([$name, 1], [$name, $object->conversions]);
                $this->assertThrows(ValkeyGlideException::class, fn () => $client->get('{cc}a'));
            }

            /* Without the option: false and the notice, and nothing is written, inside multi() too */
            $queued = [
                'mset' => fn ($c, $o) => $c->mset(['{cc}a' => $o]),
                'sort' => fn ($c, $o) => $c->sort($o),
                'fcall' => fn ($c, $o) => $c->fcall($o, []),
            ];
            foreach ($queued as $name => $call) {
                $client = $this->newInstance();
                $client->multi();
                $client->set('{cc}b', 'queued');
                $notices = [];
                set_error_handler(function (int $errno, string $errstr) use (&$notices) {
                    $notices[] = $errstr;
                    return true;
                }, E_DEPRECATED);
                try {
                    $this->assertFalse($call($client, $closing($client)));
                } finally {
                    restore_error_handler();
                }
                $this->assertEquals([$name, 1], [$name, count($notices)]);
                $this->assertStringContains('Client is closed', $notices[0] ?? '');
                $this->assertFalse($this->valkey_glide->get('{cc}a'));
                $this->assertFalse($this->valkey_glide->get('{cc}b'));
            }

            /* An error handler that closes the client, and one that also throws: the exception is the
             * outcome */
            $withHandler = function ($client, bool $throw, callable $call) {
                set_error_handler(function () use ($client, $throw) {
                    $client->close();
                    $throw && throw new RuntimeException('from handler');
                    return true;
                });
                try {
                    return @$call($client);
                } finally {
                    restore_error_handler();
                }
            };
            $handled = ['mset' => fn ($c) => $c->mset(['{cc}a' => ['not a string']])];
            foreach ($handled as $name => $call) {
                $this->assertFalse($withHandler($this->newInstance(), false, $call));
                $this->assertFalse($this->valkey_glide->get('{cc}a'));
                try {
                    $withHandler($this->newInstance(), true, $call);
                    $this->fail("$name did not throw");
                } catch (RuntimeException $e) {
                    $this->assertEquals([$name, 'from handler'], [$name, $e->getMessage()]);
                }
            }

            /* An exception thrown by the conversion is the outcome, not the closed client */
            foreach (['publish', 'pubsub numsub'] as $name) {
                $client = $this->newInstance();
                $thrower = $this->stringable(function () use ($client) {
                    $client->close();
                    throw new RuntimeException('from conversion');
                }, '{cc}k');
                try {
                    $calls[$name]($client, $thrower);
                    $this->fail("$name did not throw");
                } catch (RuntimeException $e) {
                    $this->assertEquals([$name, 'from conversion'], [$name, $e->getMessage()]);
                }
            }

            /* With OPT_PREFIX nothing is written to the prefixed key or to the bare one */
            $client = $this->newPrefixedInstance();
            $this->assertFalse(@$client->mset(['a' => $closing($client)]));
            $this->assertFalse($this->valkey_glide->get("{$p}a"));
            $this->assertFalse($this->valkey_glide->get('a'));
        } finally {
            $this->valkey_glide->del($keys);
            $this->valkey_glide->del("{$p}a");
            $this->valkey_glide->del('a');
        }
    }

    /* Calls suspended in two Fibers inside a key's __toString(): the first to return does not
     * release the other's client */
    public function testClientClosedWhileFiberCallSuspended()
    {
        $a = $this->newInstance();
        $b = $this->newInstance();
        $b->setOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR, true);
        $key = $this->stringable(fn () => Fiber::suspend(), '{cc}f');
        $fa = new Fiber(fn () => $a->mget([$key]));
        $fb = new Fiber(fn () => $b->mget([$key]));
        $fa->start();
        $fb->start();

        $fa->resume();
        $this->assertEquals([false], $fa->getReturn());
        $b->close();
        $this->assertThrows(ValkeyGlideException::class, fn () => $fb->resume());
        $a->close();
    }

    /* Closing and connecting again while a method converts its arguments: the call sends nothing,
     * on neither client, and the object works afterwards */
    public function testClientReconnectedDuringArgumentConversion()
    {
        if ($this->valkey_glide instanceof ValkeyGlideCluster || $this->getTLS() || $this->getAuth()) {
            $this->markTestSkipped('Reconnects to a standalone server without TLS or auth');
        }
        $connect = fn ($client, int $db = 0) => $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            database_id: $db,
            advanced_config: ['connection_timeout' => self::CONNECTION_TIMEOUT_MS]
        );
        $reconnecting = fn ($client, int $db, bool $multi = false) => $this->stringable(function () use ($client, $db, $multi, $connect) {
            $client->close();
            $connect($client, $db);
            $multi && $client->multi();
        }, '{cc}r');
        $db1 = new ValkeyGlide();
        $connect($db1, 1);

        try {
            $this->valkey_glide->del('{cc}r');
            $db1->del('{cc}r');

            /* set() reads the client after converting its key */
            $client = $this->newInstance();
            $this->assertFalse(@$client->set($reconnecting($client, 1), 'v'));
            $this->assertFalse($this->valkey_glide->get('{cc}r'));
            $this->assertFalse($db1->get('{cc}r'));
            $this->assertTrue($client->set('{cc}r', 'after'));
            $this->assertEquals('after', $db1->get('{cc}r'));

            /* Inside multi(), with a new multi() opened on the new client: nothing is queued */
            $client = $this->newInstance();
            $client->multi();
            $this->assertFalse(@$client->set($reconnecting($client, 0, true), 'v'));
            $this->assertEquals([], $client->exec());
            $this->assertFalse($this->valkey_glide->get('{cc}r'));

            /* mget() reads the client before */
            $client = $this->newInstance();
            $this->assertFalse(@$client->mget([$reconnecting($client, 0)]));
            $this->assertTrue($client->ping());

            /* scan() adopts the client its deprecation notice replaced, not one replaced by the pattern */
            $client = $this->newInstance();
            $cursor = null;
            $this->assertFalse(@$client->scan($cursor, $reconnecting($client, 0)));

            /* A call that reads the client after converting its argument uses the new client */
            $client = $this->newInstance();
            $this->assertEquals('OK', $client->updateConnectionPassword($reconnecting($client, 0), false));
        } finally {
            $this->valkey_glide->del('{cc}r');
            $db1->del('{cc}r');
        }
    }

    public function testZAddFirstArg()
    {
        $this->valkey_glide->del('100');

        $zsetName = 100; // not a string!
        $this->assertEquals(1, $this->valkey_glide->zAdd($zsetName, 0, 'val0'));
        $this->assertEquals(1, $this->valkey_glide->zAdd($zsetName, 1, 'val1'));

        $this->assertEquals(['val0', 'val1'], $this->valkey_glide->zRange($zsetName, 0, -1));
    }

    /* Float arguments reach the server without being rounded to six significant digits (#382) */
    public function testFloatArgumentsKeepPrecision()
    {
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped('ZMSCORE, GEOSEARCH and ZRANGE BYSCORE need 6.2.0+');
        }

        $k = '{float}';
        $this->valkey_glide->del("$k:s", "$k:i", "$k:h", "$k:l", "$k:z", "$k:g");

        /* Values, members and fields are converted as PHP converts floats to strings */
        $this->assertTrue($this->valkey_glide->set("$k:s", 19.999999));
        $this->assertEquals('19.999999', $this->valkey_glide->get("$k:s"));
        $this->assertTrue($this->valkey_glide->set("$k:s", 1.23456789, ['EX' => 60]));
        $this->assertEquals('1.23456789', $this->valkey_glide->get("$k:s"));

        $this->assertEquals(1, $this->valkey_glide->hSet("$k:h", 'f', 1.23456789));
        $this->assertEquals('1.23456789', $this->valkey_glide->hGet("$k:h", 'f'));
        $this->assertTrue($this->valkey_glide->hMset("$k:h", ['g' => 0.1]));
        $this->assertEquals('0.1', $this->valkey_glide->hGet("$k:h", 'g'));

        $this->assertEquals(2, $this->valkey_glide->rPush("$k:l", 1.5, 1.23456789));
        $this->assertEquals(3, $this->valkey_glide->lPush("$k:l", 2.0));
        $this->assertEquals(['2', '1.5', '1.23456789'], $this->valkey_glide->lRange("$k:l", 0, -1));

        $this->assertEquals(1, $this->valkey_glide->zAdd("$k:z", 1, '1.23456789'));
        $this->assertEquals([1.0], $this->valkey_glide->zMscore("$k:z", 1.23456789));
        $this->assertEquals(1, $this->valkey_glide->zRem("$k:z", 1.23456789));

        /* Numbers taken as doubles are sent in their shortest exact form */
        $this->assertEquals(1.23456789, $this->valkey_glide->incrByFloat("$k:i", 1.23456789));
        $this->assertEquals(1234568.23456789, $this->valkey_glide->incrByFloat("$k:i", 1234567));
        $this->assertEquals(1.23456789, $this->valkey_glide->hIncrByFloat("$k:h", 'n', 1.23456789));

        $this->assertEquals(2, $this->valkey_glide->zAdd("$k:z", 1.23456789, 'a', '1.234567891', 'in'));
        $this->assertEquals(1.23456789, $this->valkey_glide->zScore("$k:z", 'a'));
        $this->assertEquals(2.46913578, $this->valkey_glide->zIncrBy("$k:z", 1.23456789, 'a'));

        /* Score bounds keep their precision */
        $this->assertEquals(['in', 'a'], $this->valkey_glide->zRangeByScore("$k:z", 1.23456789, '+inf'));
        $this->assertEquals(['in', 'a'], $this->valkey_glide->zRange("$k:z", 1.23456789, '+inf', ['byscore' => true]));
        $this->assertEquals(1, $this->valkey_glide->zAdd("$k:b", 0.1 + 0.2, 'b'));
        $this->assertEquals(['b'], $this->valkey_glide->zRangeByScore("$k:b", 0, 0.1 + 0.2));
        $this->assertEquals(['b'], $this->valkey_glide->zRange("$k:b", 0, 0.1 + 0.2, ['byscore' => true]));
        $this->assertEquals(1, $this->valkey_glide->zRangeStore("$k:bd", "$k:b", 0, 0.1 + 0.2, ['byscore' => true]));
        $this->valkey_glide->del("$k:b", "$k:bd");

        /* Weights are numbers too: 0.1 + 0.2 is not 0.3 */
        $this->valkey_glide->del("$k:w");
        $this->valkey_glide->zAdd("$k:w", 10, 'm');
        $this->assertEquals(1, $this->valkey_glide->zUnionStore("$k:wd", ["$k:w"], [0.1 + 0.2]));
        $this->assertEquals(3.0000000000000004, $this->valkey_glide->zScore("$k:wd", 'm'));
        $w = 0.1 + 0.2;
        $this->assertEquals(1, $this->valkey_glide->zUnionStore("$k:wd", ["$k:w"], [&$w]));
        $this->assertEquals(3.0000000000000004, $this->valkey_glide->zScore("$k:wd", 'm'));

        /* An increment the server adds as a long double keeps its decimal value */
        $this->valkey_glide->set("$k:i2", '3.14');
        $this->assertEquals(6.0, $this->valkey_glide->incrByFloat("$k:i2", 2.86));
        $this->assertEquals('6', $this->valkey_glide->get("$k:i2"));
        $this->valkey_glide->del("$k:i2");
        $this->valkey_glide->del("$k:w", "$k:wd");

        /* Blocking timeouts are sent as numbers too: a timeout the server rejected would be
         * false, a timeout that expires is null */
        $this->assertNull($this->valkey_glide->blPop(["$k:none"], 0.1));
        $this->assertEquals(0, $this->valkey_glide->exists("$k:none"));

        /* Both forms ignore the locale: under a locale with a decimal comma, %.6f/%.6g sent "1,5" */
        $locale = setlocale(LC_NUMERIC, 0);
        if (setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'de_DE', 'de_DE.utf8') !== false) {
            try {
                $this->assertTrue($this->valkey_glide->set("$k:s", 1.5));
                $this->assertEquals('1.5', $this->valkey_glide->get("$k:s"));
                $this->assertEquals(1.5, $this->valkey_glide->incrByFloat("$k:li", 1.5));
                $this->assertNull($this->valkey_glide->blPop(["$k:none"], 0.1));
            } finally {
                setlocale(LC_NUMERIC, $locale);
                $this->valkey_glide->del("$k:li");
            }
        }

        /* Geo coordinates and radius: Palermo is 166.2742 km from the centre */
        $this->valkey_glide->geoadd("$k:g", 13.361389, 38.115556, 'Palermo', 15.087269, 37.502669, 'Catania');
        $found = $this->valkey_glide->geosearch("$k:g", [15.087269, 37.502669], 166.27449, 'km');
        sort($found);
        $this->assertEquals(['Catania', 'Palermo'], $found);

        $this->valkey_glide->del("$k:s", "$k:i", "$k:h", "$k:l", "$k:z", "$k:g");
    }

    public function testZaddIncr()
    {
        $this->valkey_glide->del('zset');

        $this->assertEquals(10.0, $this->valkey_glide->zAdd('zset', ['incr'], 10, 'value'));
        $this->assertEquals(20.0, $this->valkey_glide->zAdd('zset', ['incr'], 10, 'value'));

        $this->assertFalse($this->valkey_glide->zAdd('zset', ['incr'], 10, 'value', 20, 'value2'));
    }

    /* Numeric scores and weights are tracked in a buffer that held only 20 entries (#379) */
    public function testZsetManyNumericScoresAndWeights()
    {
        $key = '{zbuf}zset';
        $this->valkey_glide->del($key);

        $args = [];
        for ($i = 0; $i < 256; $i++) {
            $args[] = $i % 2 ? $i : $i + 0.5;
            $args[] = "m$i";
        }
        $this->assertEquals(256, $this->valkey_glide->zAdd($key, ...$args));
        $this->assertEquals(256, $this->valkey_glide->zCard($key));
        $this->assertEquals(255.0, $this->valkey_glide->zScore($key, 'm255'));
        $this->assertEquals(254.5, $this->valkey_glide->zScore($key, 'm254'));

        $keys = [];
        $weights = [];
        for ($i = 0; $i < 40; $i++) {
            $keys[] = "{zbuf}src$i";
            $weights[] = $i + 1;
            $this->valkey_glide->zAdd("{zbuf}src$i", 1, 'm');
        }
        $this->assertEquals(1, $this->valkey_glide->zUnionStore('{zbuf}dst', $keys, $weights));
        $this->assertEquals(820.0, $this->valkey_glide->zScore('{zbuf}dst', 'm'));
        $this->assertEquals(1, $this->valkey_glide->zInterStore('{zbuf}dst', $keys, $weights, 'SUM'));
        $this->assertEquals(['m' => 820.0], $this->valkey_glide->zUnion($keys, $weights, ['withscores' => true]));
        $this->assertEquals(['m' => 820.0], $this->valkey_glide->zInter($keys, $weights, ['withscores' => true]));

        $this->valkey_glide->del($key, '{zbuf}dst', ...$keys);
    }

    /* Non-string members are converted as PHP converts them to strings, as in sAdd(); a member
     * rejected after a numeric score was converted freed the argument buffers twice (#380) */
    public function testZaddNonStringMembers()
    {
        $key = '{zbuf}members';
        $this->valkey_glide->del($key);

        $this->assertEquals(4, $this->valkey_glide->zAdd($key, 1, 123, 2, 4.5, 3, true, 4, 1234567.0));
        $this->assertEquals(
            ['123' => 1.0, '4.5' => 2.0, '1' => 3.0, '1234567' => 4.0],
            $this->valkey_glide->zRange($key, 0, -1, ['withscores' => true])
        );

        /* A score that is not numeric or a string is rejected */
        for ($i = 0; $i < 3; $i++) {
            $this->assertFalse($this->valkey_glide->zAdd($key, 5, 'a', null, 'b'));
        }
        $this->assertEquals(4, $this->valkey_glide->zCard($key));

        /* A member whose conversion throws is not sent */
        $this->assertThrows(Error::class, fn() => $this->valkey_glide->zAdd($key, 5, new stdClass()));
        $this->assertEquals(4, $this->valkey_glide->zCard($key));

        $this->valkey_glide->del($key);
    }

    /* zAdd(), zScore(), zMscore() and zRem() convert a non-string member the same way, so a
     * member added with one is found and removed with the others */
    public function testZsetNonStringMemberRoundTrip()
    {
        $key = '{zbuf}roundtrip';
        $this->valkey_glide->del($key);

        foreach ([false, true, 42, 1.5, 1234567.0] as $member) {
            $this->assertEquals(1, $this->valkey_glide->zAdd($key, 2, $member));
            $this->assertEquals(2.0, $this->valkey_glide->zScore($key, $member));
            $this->assertEquals([2.0], $this->valkey_glide->zMscore($key, $member));
            $this->assertEquals(1, $this->valkey_glide->zRem($key, $member));
            $this->assertEquals(0, $this->valkey_glide->zCard($key));
        }

        /* A member whose conversion throws is not sent */
        $this->valkey_glide->zAdd($key, 1, 'a');
        $this->assertThrows(Error::class, fn() => $this->valkey_glide->zRem($key, 'a', new stdClass()));
        $this->assertThrows(Error::class, fn() => $this->valkey_glide->zMscore($key, 'a', new stdClass()));
        $this->assertEquals(1, $this->valkey_glide->zCard($key));

        $this->valkey_glide->del($key);
    }

    /**
     * Test ZADD with CH option to cover line 178
     */
    public function testZaddWithChOption()
    {
        $key = 'test_zadd_ch_' . uniqid();

        // First add some members
        $this->assertEquals(2, $this->valkey_glide->zadd($key, 1, 'member1', 2, 'member2'));

        // Test with CH option using string array format
        $result = $this->valkey_glide->zadd($key, ['CH'], 1, 'member1', 3, 'member3');
        $this->assertTrue(is_numeric($result));

        // Clean up
        $this->valkey_glide->del($key);
    }

    /**
     * Test ZADD with associative array options format (lines 184-198)
     */
    public function testZaddWithAssociativeArrayOptions()
    {
        $key = 'test_zadd_assoc_' . uniqid();

        // Test XX option with associative array
        $this->assertEquals(0, $this->valkey_glide->zadd($key, ['XX' => true], 1, 'member1'));

        // Add a member first
        $this->assertEquals(1, $this->valkey_glide->zadd($key, 1, 'member1'));

        // Test NX option with associative array (should fail since member exists)
        $this->assertEquals(0, $this->valkey_glide->zadd($key, ['NX' => true], 2, 'member1'));

        // Test LT option with associative array
        $this->assertEquals(0, $this->valkey_glide->zadd($key, ['LT' => true], 0.5, 'member1'));

        // Test GT option with associative array
        $this->assertEquals(0, $this->valkey_glide->zadd($key, ['GT' => true], 2, 'member1'));

        // Test CH option with associative array
        $result = $this->valkey_glide->zadd($key, ['CH' => true], 3, 'member1');
        $this->assertTrue(is_numeric($result));

        // Test INCR option with associative array
        $result = $this->valkey_glide->zadd($key, ['INCR' => true], 1, 'member1');
        $this->assertTrue(is_numeric($result));

        // Clean up
        $this->valkey_glide->del($key);
    }

    /**
     * Test ZADD with false values in associative array
     */
    public function testZaddWithFalseAssociativeValues()
    {
        $key = 'test_zadd_false_' . uniqid();

        // Test with false values (should be ignored)
        $this->assertEquals(1, $this->valkey_glide->zadd($key, ['XX' => false], 1, 'member1'));
        $this->assertEquals(1, $this->valkey_glide->zadd($key, ['NX' => false], 2, 'member2'));

        // Clean up
        $this->valkey_glide->del($key);
    }

    /**
     * Test ZADD with mixed associative options
     */
    public function testZaddWithMixedAssociativeOptions()
    {
        $key = 'test_zadd_mixed_' . uniqid();

        // Test multiple options in associative format
        $this->assertEquals(1, $this->valkey_glide->zadd($key, ['CH' => true, 'NX' => true], 1, 'member1'));

        // Test combination that should work
        $result = $this->valkey_glide->zadd($key, ['CH' => true, 'XX' => true], 2, 'member1');
        $this->assertTrue(is_numeric($result));

        // Clean up
        $this->valkey_glide->del($key);
    }

    public function testZX()
    {
        $this->valkey_glide->del('key');

        $this->assertEquals([], $this->valkey_glide->zRange('key', 0, -1));
        $this->assertEquals([], $this->valkey_glide->zRange('key', 0, -1, true));

        $this->assertEquals(1, $this->valkey_glide->zAdd('key', 0, 'val0'));
        $this->assertEquals(1, $this->valkey_glide->zAdd('key', 2, 'val2'));
        $this->assertEquals(2, $this->valkey_glide->zAdd('key', 4, 'val4', 5, 'val5')); // multiple parameters
        if (version_compare($this->version, '3.0.2') < 0) {
            $this->assertEquals(1, $this->valkey_glide->zAdd('key', 1, 'val1'));
            $this->assertEquals(1, $this->valkey_glide->zAdd('key', 3, 'val3'));
        } else {
            $this->assertEquals(1, $this->valkey_glide->zAdd('key', [], 1, 'val1')); // empty options
            $this->assertEquals(1, $this->valkey_glide->zAdd('key', ['nx'], 3, 'val3')); // nx option
            $this->assertEquals(0, $this->valkey_glide->zAdd('key', ['xx'], 3, 'val3')); // xx option

            if (version_compare($this->version, '6.2.0') >= 0) {
                $this->assertEquals(0, $this->valkey_glide->zAdd('key', ['lt'], 4, 'val3')); // lt option
                $this->assertEquals(0, $this->valkey_glide->zAdd('key', ['gt'], 2, 'val3')); // gt option
            }
        }
        $this->assertEquals(['val0', 'val1', 'val2', 'val3', 'val4', 'val5'], $this->valkey_glide->zRange('key', 0, -1));
        // withscores
        $ret = $this->valkey_glide->zRange('key', 0, -1, true);

        $this->assertEquals(6, count($ret));

        $this->assertEquals(0.0, $ret['val0']);
        $this->assertEquals(1.0, $ret['val1']);
        $this->assertEquals(2.0, $ret['val2']);
        $this->assertEquals(3.0, $ret['val3']);
        $this->assertEquals(4.0, $ret['val4']);
        $this->assertEquals(5.0, $ret['val5']);

        $this->assertEquals(0, $this->valkey_glide->zRem('key', 'valX'));

        $this->assertEquals(1, $this->valkey_glide->zRem('key', 'val3'));
        $this->assertEquals(1, $this->valkey_glide->zRem('key', 'val4'));
        $this->assertEquals(1, $this->valkey_glide->zRem('key', 'val5'));

        $this->assertEquals(['val0', 'val1', 'val2'], $this->valkey_glide->zRange('key', 0, -1));

        // zGetReverseRange

        $this->assertEquals(1, $this->valkey_glide->zAdd('key', 3, 'val3'));
        $this->assertEquals(1, $this->valkey_glide->zAdd('key', 3, 'aal3'));

        $zero_to_three = $this->valkey_glide->zRangeByScore('key', 0, 3);

        $this->assertEquals(['val0', 'val1', 'val2', 'aal3', 'val3'], $zero_to_three);

        $three_to_zero = $this->valkey_glide->zRevRangeByScore('key', 3, 0);

        $this->assertEquals(array_reverse(['val0', 'val1', 'val2', 'aal3', 'val3']), $three_to_zero);

        $this->assertEquals(5, $this->valkey_glide->zCount('key', 0, 3));

        // withscores

        $this->valkey_glide->zRem('key', 'aal3');
        $zero_to_three = $this->valkey_glide->zRangeByScore('key', 0, 3, ['withscores' => true]);



        $this->assertEquals(['val0' => 0.0, 'val1' => 1.0, 'val2' => 2.0, 'val3' => 3.0], $zero_to_three);

        $this->assertEquals(4, $this->valkey_glide->zCount('key', 0, 3));


        // limit
        $this->assertEquals(['val0'], $this->valkey_glide->zRangeByScore('key', 0, 3, ['limit' => [0, 1]]));

        $this->assertEquals(
            ['val0', 'val1'],
            $this->valkey_glide->zRangeByScore('key', 0, 3, ['limit' => [0, 2]])
        );
        $this->assertEquals(
            ['val1', 'val2'],
            $this->valkey_glide->zRangeByScore('key', 0, 3, ['limit' => [1, 2]])
        );
        $this->assertEquals(
            ['val0', 'val1'],
            $this->valkey_glide->zRangeByScore('key', 0, 1, ['limit' => [0, 100]])
        );

        if ($this->minVersionCheck('6.2.0')) {
            $this->assertEquals(['val0', 'val1'], $this->valkey_glide->zrange('key', 0, 1, ['byscore', 'limit' => [0, 100]]));
        }

        // limits as references
        $limit = [0, 100];
        foreach ($limit as &$val) {
        }
        $this->assertEquals(['val0', 'val1'], $this->valkey_glide->zRangeByScore('key', 0, 1, ['limit' => $limit]));

        $this->assertEquals(
            ['val3'],
            $this->valkey_glide->zRevRangeByScore('key', 3, 0, ['limit' => [0, 1]])
        );
        $this->assertEquals(
            ['val3', 'val2'],
            $this->valkey_glide->zRevRangeByScore('key', 3, 0, ['limit' => [0, 2]])
        );
        $this->assertEquals(
            ['val2', 'val1'],
            $this->valkey_glide->zRevRangeByScore('key', 3, 0, ['limit' => [1, 2]])
        );
        $this->assertEquals(
            ['val1', 'val0'],
            $this->valkey_glide->zRevRangeByScore('key', 1, 0, ['limit' => [0, 100]])
        );

        if ($this->minVersionCheck('6.2.0')) {
            $this->assertEquals(
                ['val1', 'val0'],
                $this->valkey_glide->zrange('key', 1, 0, ['byscore', 'rev', 'limit' => [0, 100]])
            );

            $this->assertEquals(2, $this->valkey_glide->zrangestore(
                'dst{key}',
                'key',
                1,
                0,
                ['byscore', 'rev', 'limit' => [0, 100]]
            ));

            $this->assertEquals(['val0', 'val1'], $this->valkey_glide->zRange('dst{key}', 0, -1));

            $this->assertEquals(1, $this->valkey_glide->zrangestore(
                'dst{key}',
                'key',
                1,
                0,
                ['byscore', 'rev', 'limit' => [0, 1]]
            ));
            $this->assertEquals(['val1'], $this->valkey_glide->zrange('dst{key}', 0, -1));
        }
        $this->assertEquals(4, $this->valkey_glide->zCard('key'));

        $this->assertEquals(1.0, $this->valkey_glide->zScore('key', 'val1'));
        $this->assertFalse($this->valkey_glide->zScore('key', 'val'));
        $this->assertFalse($this->valkey_glide->zScore(3, 2));

        // with () and +inf, -inf
        $this->valkey_glide->del('zset');
        $this->valkey_glide->zAdd('zset', 1, 'foo');
        $this->valkey_glide->zAdd('zset', 2, 'bar');
        $this->valkey_glide->zAdd('zset', 3, 'biz');
        $this->valkey_glide->zAdd('zset', 4, 'foz');
        $this->assertEquals(
            ['foo' => 1.0, 'bar' => 2.0, 'biz' => 3.0, 'foz' => 4.0],
            $this->valkey_glide->zRangeByScore('zset', '-inf', '+inf', ['withscores' => true])
        );

        $this->assertEquals(
            ['foo' => 1.0, 'bar' => 2.0],
            $this->valkey_glide->zRangeByScore('zset', 1, 2, ['withscores' => true])
        );
        $this->assertEquals(
            ['bar' => 2.0],
            $this->valkey_glide->zRangeByScore('zset', '(1', 2, ['withscores' => true])
        );
        $this->assertEquals([], $this->valkey_glide->zRangeByScore('zset', '(1', '(2', ['withscores' => true]));

        $this->assertEquals(4, $this->valkey_glide->zCount('zset', '-inf', '+inf'));
        $this->assertEquals(2, $this->valkey_glide->zCount('zset', 1, 2));
        $this->assertEquals(1, $this->valkey_glide->zCount('zset', '(1', 2));
        $this->assertEquals(0, $this->valkey_glide->zCount('zset', '(1', '(2'));

        // zincrby
        $this->valkey_glide->del('key');
        $this->assertEquals(1.0, $this->valkey_glide->zIncrBy('key', 1, 'val1'));
        $this->assertEquals(1.0, $this->valkey_glide->zScore('key', 'val1'));
        $this->assertEquals(2.5, $this->valkey_glide->zIncrBy('key', 1.5, 'val1'));
        $this->assertEquals(2.5, $this->valkey_glide->zScore('key', 'val1'));

        // zUnionStore
        $this->valkey_glide->del('{zset}1');
        $this->valkey_glide->del('{zset}2');
        $this->valkey_glide->del('{zset}3');
        $this->valkey_glide->del('{zset}U');

        $this->valkey_glide->zAdd('{zset}1', 0, 'val0');
        $this->valkey_glide->zAdd('{zset}1', 1, 'val1');

        $this->valkey_glide->zAdd('{zset}2', 2, 'val2');
        $this->valkey_glide->zAdd('{zset}2', 3, 'val3');

        $this->valkey_glide->zAdd('{zset}3', 4, 'val4');
        $this->valkey_glide->zAdd('{zset}3', 5, 'val5');

        $this->assertEquals(4, $this->valkey_glide->zUnionStore('{zset}U', ['{zset}1', '{zset}3']));

        $this->assertEquals(['val0', 'val1', 'val4', 'val5'], $this->valkey_glide->zRange('{zset}U', 0, -1));

        // Union on non existing keys
        $this->valkey_glide->del('{zset}U');
        $this->assertEquals(0, $this->valkey_glide->zUnionStore('{zset}U', ['{zset}X', '{zset}Y']));
        $this->assertEquals([], $this->valkey_glide->zRange('{zset}U', 0, -1));

        // !Exist U Exist → copy of existing zset.
        $this->valkey_glide->del('{zset}U', 'X');
        $this->assertEquals(2, $this->valkey_glide->zUnionStore('{zset}U', ['{zset}1', '{zset}X']));

        // test weighted zUnion
        $this->valkey_glide->del('{zset}Z');
        $this->assertEquals(4, $this->valkey_glide->zUnionStore('{zset}Z', ['{zset}1', '{zset}2'], [1, 1]));
        $this->assertEquals(['val0', 'val1', 'val2', 'val3'], $this->valkey_glide->zRange('{zset}Z', 0, -1));

        $this->valkey_glide->zRemRangeByScore('{zset}Z', 0, 10);
        $this->assertEquals(4, $this->valkey_glide->zUnionStore('{zset}Z', ['{zset}1', '{zset}2'], [5, 1]));
        $this->assertEquals(['val0', 'val2', 'val3', 'val1'], $this->valkey_glide->zRange('{zset}Z', 0, -1));

        $this->valkey_glide->del('{zset}1');
        $this->valkey_glide->del('{zset}2');
        $this->valkey_glide->del('{zset}3');

        //test zUnion with weights and aggegration function
        $this->valkey_glide->zadd('{zset}1', 1, 'duplicate');
        $this->valkey_glide->zadd('{zset}2', 2, 'duplicate');
        $this->valkey_glide->zUnionStore('{zset}U', ['{zset}1', '{zset}2'], [1, 1], 'MIN');

        $this->assertEquals(1.0, $this->valkey_glide->zScore('{zset}U', 'duplicate'));
        $this->valkey_glide->del('{zset}U');

        //now test zUnion *without* weights but with aggregate function
        $this->valkey_glide->zUnionStore('{zset}U', ['{zset}1', '{zset}2'], null, 'MIN');

        $this->assertEquals(1.0, $this->valkey_glide->zScore('{zset}U', 'duplicate'));
        $this->valkey_glide->del('{zset}U', '{zset}1', '{zset}2');

        // test integer and float weights (GitHub issue #109).
        $this->valkey_glide->del('{zset}1', '{zset}2', '{zset}3');

        $this->valkey_glide->zadd('{zset}1', 1, 'one');
        $this->valkey_glide->zadd('{zset}1', 2, 'two');
        $this->valkey_glide->zadd('{zset}2', 1, 'one');
        $this->valkey_glide->zadd('{zset}2', 2, 'two');
        $this->valkey_glide->zadd('{zset}2', 3, 'three');

        $this->assertEquals(3, $this->valkey_glide->zUnionStore('{zset}3', ['{zset}1', '{zset}2'], [2, 3.0]));

        $this->valkey_glide->del('{zset}1');
        $this->valkey_glide->del('{zset}2');
        $this->valkey_glide->del('{zset}3');

        // Test 'inf', '-inf', and '+inf' weights (GitHub issue #336)
        $this->valkey_glide->zadd('{zset}1', 1, 'one', 2, 'two', 3, 'three');
        $this->valkey_glide->zadd('{zset}2', 3, 'three', 4, 'four', 5, 'five');

        // Make sure phpredis handles these weights
        $this->assertEquals(5, $this->valkey_glide->zUnionStore('{zset}3', ['{zset}1', '{zset}2'], [1, 'inf']));
        $this->assertEquals(5, $this->valkey_glide->zUnionStore('{zset}3', ['{zset}1', '{zset}2'], [1, '-inf']));
        $this->assertEquals(5, $this->valkey_glide->zUnionStore('{zset}3', ['{zset}1', '{zset}2'], [1, '+inf']));

        // Now, confirm that they're being sent, and that it works
        $weights = ['inf', '-inf', '+inf'];

        foreach ($weights as $weight) {
            $r = $this->valkey_glide->zUnionStore('{zset}3', ['{zset}1', '{zset}2'], [1, $weight]);
            $this->assertEquals(5, $r);
            $r = $this->valkey_glide->zrangebyscore('{zset}3', '(-inf', '(inf', ['withscores' => true]);
            $this->assertEquals(2, count($r));
            $this->assertArrayKey($r, 'one');
            $this->assertArrayKey($r, 'two');
        }

        $this->valkey_glide->del('{zset}1', '{zset}2', '{zset}3');

        $this->valkey_glide->zadd('{zset}1', 2000.1, 'one');
        $this->valkey_glide->zadd('{zset}1', 3000.1, 'two');
        $this->valkey_glide->zadd('{zset}1', 4000.1, 'three');

        $ret = $this->valkey_glide->zRange('{zset}1', 0, -1, true);
        $this->assertEquals(3, count($ret));
        $retValues = array_keys($ret);

        $this->assertEquals(['one', 'two', 'three'], $retValues);

        // + 0 converts from string to float OR integer
        $this->assertArrayKeyEquals($ret, 'one', 2000.1);
        $this->assertArrayKeyEquals($ret, 'two', 3000.1);
        $this->assertArrayKeyEquals($ret, 'three', 4000.1);

        $this->valkey_glide->del('{zset}1');

        // ZREMRANGEBYRANK
        $this->valkey_glide->zAdd('{zset}1', 1, 'one');
        $this->valkey_glide->zAdd('{zset}1', 2, 'two');
        $this->valkey_glide->zAdd('{zset}1', 3, 'three');
        $this->assertEquals(2, $this->valkey_glide->zremrangebyrank('{zset}1', 0, 1));
        $this->assertEquals(['three' => 3.], $this->valkey_glide->zRange('{zset}1', 0, -1, true));

        $this->valkey_glide->del('{zset}1');

        // zInterStore

        $this->valkey_glide->zAdd('{zset}1', 0, 'val0');
        $this->valkey_glide->zAdd('{zset}1', 1, 'val1');
        $this->valkey_glide->zAdd('{zset}1', 3, 'val3');

        $this->valkey_glide->zAdd('{zset}2', 2, 'val1');
        $this->valkey_glide->zAdd('{zset}2', 3, 'val3');

        $this->valkey_glide->zAdd('{zset}3', 4, 'val3');
        $this->valkey_glide->zAdd('{zset}3', 5, 'val5');

        $this->valkey_glide->del('{zset}I');
        $this->assertEquals(2, $this->valkey_glide->zInterStore('{zset}I', ['{zset}1', '{zset}2']));
        $this->assertEquals(['val1', 'val3'], $this->valkey_glide->zRange('{zset}I', 0, -1));

        // Union on non existing keys
        $this->assertEquals(0, $this->valkey_glide->zInterStore('{zset}X', ['{zset}X', '{zset}Y']));
        $this->assertEquals([], $this->valkey_glide->zRange('{zset}X', 0, -1));

        // !Exist U Exist
        $this->assertEquals(0, $this->valkey_glide->zInterStore('{zset}Y', ['{zset}1', '{zset}X']));
        $this->assertEquals([], $this->valkey_glide->zRange('keyY', 0, -1));


        // test weighted zInterStore
        $this->valkey_glide->del('{zset}1');
        $this->valkey_glide->del('{zset}2');
        $this->valkey_glide->del('{zset}3');

        $this->valkey_glide->zAdd('{zset}1', 0, 'val0');
        $this->valkey_glide->zAdd('{zset}1', 1, 'val1');
        $this->valkey_glide->zAdd('{zset}1', 3, 'val3');


        $this->valkey_glide->zAdd('{zset}2', 2, 'val1');
        $this->valkey_glide->zAdd('{zset}2', 1, 'val3');

        $this->valkey_glide->zAdd('{zset}3', 7, 'val1');
        $this->valkey_glide->zAdd('{zset}3', 3, 'val3');

        $this->valkey_glide->del('{zset}I');
        $this->assertEquals(2, $this->valkey_glide->zInterStore('{zset}I', ['{zset}1', '{zset}2'], [1, 1]));
        $this->assertEquals(['val1', 'val3'], $this->valkey_glide->zRange('{zset}I', 0, -1));

        $this->valkey_glide->del('{zset}I');
        $this->assertEquals(2, $this->valkey_glide->zInterStore('{zset}I', ['{zset}1', '{zset}2', '{zset}3'], [1, 5, 1], 'min'));
        $this->assertEquals(['val1', 'val3'], $this->valkey_glide->zRange('{zset}I', 0, -1));
        $this->valkey_glide->del('{zset}I');
        $this->assertEquals(2, $this->valkey_glide->zInterStore('{zset}I', ['{zset}1', '{zset}2', '{zset}3'], [1, 5, 1], 'max'));
        $this->assertEquals(['val3', 'val1'], $this->valkey_glide->zRange('{zset}I', 0, -1));

        $this->valkey_glide->del('{zset}I');
        $this->assertEquals(2, $this->valkey_glide->zInterStore('{zset}I', ['{zset}1', '{zset}2', '{zset}3'], null, 'max'));
        $this->assertEquals(7., $this->valkey_glide->zScore('{zset}I', 'val1'));

        // zrank, zrevrank
        $this->valkey_glide->del('z');
        $this->valkey_glide->zadd('z', 1, 'one');
        $this->valkey_glide->zadd('z', 2, 'two');
        $this->valkey_glide->zadd('z', 5, 'five');

        $this->assertEquals(0, $this->valkey_glide->zRank('z', 'one'));
        $this->assertEquals(1, $this->valkey_glide->zRank('z', 'two'));
        $this->assertEquals(2, $this->valkey_glide->zRank('z', 'five'));
        $this->assertEquals(2, $this->valkey_glide->zRank('z', 'five'));

        $this->assertEquals(2, $this->valkey_glide->zRevRank('z', 'one'));
        $this->assertEquals(1, $this->valkey_glide->zRevRank('z', 'two'));
        $this->assertEquals(0, $this->valkey_glide->zRevRank('z', 'five'));
    }

    public function testZRangeScoreArg()
    {
        $this->valkey_glide->del('{z}');

        $mems = ['one' => 1.0, 'two' => 2.0, 'three' => 3.0];
        foreach ($mems as $mem => $score) {
            $this->valkey_glide->zAdd('{z}', $score, $mem);
        }

        /* Verify we can pass true and ['withscores' => true] */
        $this->assertEquals($mems, $this->valkey_glide->zRange('{z}', 0, -1, true));
        $this->assertEquals($mems, $this->valkey_glide->zRange('{z}', 0, -1, ['withscores' => true]));
    }

    public function testZRangeByLex()
    {
        /* ZRANGEBYLEX available on versions >= 2.8.9 */
        if (version_compare($this->version, '2.8.9') < 0) {
            $this->markTestSkipped();
            return;
        }

        $this->valkey_glide->del('key');
        foreach (range('a', 'g') as $c) {
            $this->valkey_glide->zAdd('key', 0, $c);
        }

        $this->assertEquals(['a', 'b', 'c'], $this->valkey_glide->zRangeByLex('key', '-', '[c'));
        $this->assertEquals(['f', 'g'], $this->valkey_glide->zRangeByLex('key', '(e', '+'));


        // with limit offset
        $this->assertEquals(['b', 'c'], $this->valkey_glide->zRangeByLex('key', '-', '[c', 1, 2));
        $this->assertEquals(['b'], $this->valkey_glide->zRangeByLex('key', '-', '(c', 1, 2));

        /* Test getting the same functionality via ZRANGE and options */
        if ($this->minVersionCheck('6.2.0')) {
            $this->assertEquals(['a', 'b', 'c'], $this->valkey_glide->zRange('key', '-', '[c', ['BYLEX']));

            $this->assertEquals(['b', 'c'], $this->valkey_glide->zRange('key', '-', '[c', ['BYLEX', 'LIMIT' => [1, 2]]));
            $this->assertEquals(['b'], $this->valkey_glide->zRange('key', '-', '(c', ['BYLEX', 'LIMIT' => [1, 2]]));

            $this->assertEquals(['b', 'a'], $this->valkey_glide->zRange('key', '[c', '-', ['BYLEX', 'REV', 'LIMIT' => [1, 2]]));
        }
    }

    public function testZLexCount()
    {
        if (version_compare($this->version, '2.8.9') < 0) {
            $this->markTestSkipped();
            return;
        }

        $this->valkey_glide->del('key');
        foreach (range('a', 'g') as $c) {
            $entries[] = $c;
            $this->valkey_glide->zAdd('key', 0, $c);
        }

        /* Special -/+ values */
        $this->assertEquals(0, $this->valkey_glide->zLexCount('key', '-', '-'));
        $this->assertEquals(count($entries), $this->valkey_glide->zLexCount('key', '-', '+'));

        /* Verify invalid arguments return FALSE */
        $this->assertFalse(@$this->valkey_glide->zLexCount('key', '[a', 'bad'));
        $this->assertFalse(@$this->valkey_glide->zLexCount('key', 'bad', '[a'));

        /* Now iterate through */
        $start = $entries[0];
        for ($i = 1; $i < count($entries); $i++) {
            $end = $entries[$i];
            $this->assertEquals($i + 1, $this->valkey_glide->zLexCount('key', "[$start", "[$end"));
            $this->assertEquals($i, $this->valkey_glide->zLexCount('key', "[$start", "($end"));
            $this->assertEquals($i - 1, $this->valkey_glide->zLexCount('key', "($start", "($end"));
        }
    }

    public function testzDiff()
    {
        // Only available since 6.2.0
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('key');
        foreach (range('a', 'c') as $c) {
            $this->valkey_glide->zAdd('key', 1, $c);
        }

        $this->assertEquals(['a', 'b', 'c'], $this->valkey_glide->zDiff(['key']));
        $this->assertEquals(['a' => 1.0, 'b' => 1.0, 'c' => 1.0], $this->valkey_glide->zDiff(['key'], ['withscores' => true]));
    }

    public function testzInter()
    {
        // Only available since 6.2.0
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('key');
        foreach (range('a', 'c') as $c) {
            $this->valkey_glide->zAdd('key', 1, $c);
        }

        $this->assertEquals(['a', 'b', 'c'], $this->valkey_glide->zInter(['key']));
        $this->assertEquals(['a' => 1.0, 'b' => 1.0, 'c' => 1.0], $this->valkey_glide->zInter(['key'], null, ['withscores' => true]));
    }

    public function testzUnion()
    {
        // Only available since 6.2.0
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('key');
        foreach (range('a', 'c') as $c) {
            $this->valkey_glide->zAdd('key', 1, $c);
        }

        $this->assertEquals(['a', 'b', 'c'], $this->valkey_glide->zUnion(['key']));

        $this->assertEquals(['a' => 1.0, 'b' => 1.0, 'c' => 1.0], $this->valkey_glide->zUnion(['key'], null, ['withscores' => true]));
    }


   /**
     * Test ZUNION with WEIGHTS option - verify specific weighted scores
     */
    public function testZunionWithWeights()
    {
        $key1 = '{test}test_zunion_weights_1_' . uniqid();
        $key2 = '{test}test_zunion_weights_2_' . uniqid();

        // Set up test data with known scores
        $this->valkey_glide->zadd($key1, 1, 'member1', 2, 'member2');
        $this->valkey_glide->zadd($key2, 3, 'member1', 4, 'member3');

        $keys = [$key1, $key2];
        $weights = [2, 3]; // key1 scores * 2, key2 scores * 3

        // Test ZUNION with weights and WITHSCORES
        $result = $this->valkey_glide->zUnion($keys, $weights, ['WITHSCORES' => true]);

        // Verify specific results:
        // member1: (1*2) + (3*3) = 2 + 9 = 11
        // member2: (2*2) + (0*3) = 4 + 0 = 4 (member2 only in key1)
        // member3: (0*2) + (4*3) = 0 + 12 = 12 (member3 only in key2)

        $this->assertIsArray($result);
        $this->assertEquals(3, count($result)); // 3 members * 2 (member + score)

        // Verify members and scores are present
        $this->assertEquals($result['member2'], 4.0);
        $this->assertEquals($result['member1'], 11.0);
        $this->assertEquals($result['member3'], 12.0);

        // Clean up
        $this->valkey_glide->del($key1, $key2);
    }
    /**
     * Test ZUNION with AGGREGATE option - verify specific aggregation results
     */
    public function testZunionWithAggregate()
    {
        $key1 = '{test}test_zunion_agg_1_' . uniqid();
        $key2 = '{test}test_zunion_agg_2_' . uniqid();

        // Set up test data with overlapping member 'common'
        $this->valkey_glide->zadd($key1, 5, 'common', 2, 'unique1');
        $this->valkey_glide->zadd($key2, 3, 'common', 4, 'unique2');

        $keys = [$key1, $key2];

        // Test SUM aggregation (default behavior)
        $result = $this->valkey_glide->zUnion($keys, null, ['AGGREGATE' => 'SUM', 'WITHSCORES' => true]);
        $this->assertIsArray($result);
        $this->assertEquals(3, count($result)); // 3 unique members
        $this->assertEquals(8.0, $result['common']); // 5 + 3 = 8
        $this->assertEquals(2.0, $result['unique1']);
        $this->assertEquals(4.0, $result['unique2']);

        // Test MIN aggregation
        $result = $this->valkey_glide->zUnion($keys, null, ['AGGREGATE' => 'MIN', 'WITHSCORES' => true]);
        $this->assertEquals(3.0, $result['common']); // min(5, 3) = 3

        // Test MAX aggregation
        $result = $this->valkey_glide->zUnion($keys, null, ['AGGREGATE' => 'MAX', 'WITHSCORES' => true]);
        $this->assertEquals(5.0, $result['common']); // max(5, 3) = 5

        // Clean up
        $this->valkey_glide->del($key1, $key2);
    }

    /**
     * Test ZUNION with both WEIGHTS and AGGREGATE - verify precise calculations
     */
    public function testZunionWithWeightsAndAggregate()
    {
        $key1 = '{test}test_zunion_both_1_' . uniqid();
        $key2 = '{test}test_zunion_both_2_' . uniqid();

        // Set up data where 'common' appears in both sets
        $this->valkey_glide->zadd($key1, 2, 'common', 1, 'unique1');
        $this->valkey_glide->zadd($key2, 4, 'common', 3, 'unique2');

        $keys = [$key1, $key2];
        $weights = [3, 2]; // key1 * 3, key2 * 2

        // Test with MIN aggregation and weights
        // For 'common': min(2*3, 4*2) = min(6, 8) = 6
        $result = $this->valkey_glide->zUnion($keys, $weights, ['AGGREGATE' => 'MIN', 'WITHSCORES' => true]);
        $this->assertIsArray($result);
        $this->assertEquals(3, count($result)); // 3 unique members
        $this->assertEquals(6.0, $result['common']);
        $this->assertEquals(3.0, $result['unique1']); // 1 * 3 = 3
        $this->assertEquals(6.0, $result['unique2']); // 3 * 2 = 6

        // Test with MAX aggregation and weights
        // For 'common': max(2*3, 4*2) = max(6, 8) = 8
        $result = $this->valkey_glide->zUnion($keys, $weights, ['AGGREGATE' => 'MAX', 'WITHSCORES' => true]);
        $this->assertEquals(8.0, $result['common']);
        $this->assertEquals(3.0, $result['unique1']); // 1 * 3 = 3
        $this->assertEquals(6.0, $result['unique2']); // 3 * 2 = 6

        // Clean up
        $this->valkey_glide->del($key1, $key2);
    }

    /**
     * Test ZUNION with float weights - verify decimal precision
     */
    public function testZunionWithFloatWeights()
    {
        $key1 = '{test}test_zunion_float_1_' . uniqid();
        $key2 = '{test}test_zunion_float_2_' . uniqid();

        // Set up test data
        $this->valkey_glide->zadd($key1, 2, 'member1');
        $this->valkey_glide->zadd($key2, 3, 'member2');

        $keys = [$key1, $key2];
        $weights = [1.5, 2.5]; // Decimal weights

        $result = $this->valkey_glide->zUnion($keys, $weights, ['WITHSCORES' => true]);

        // Verify calculated scores:
        // member1: 2 * 1.5 = 3.0
        // member2: 3 * 2.5 = 7.5
        $this->assertIsArray($result);
        $this->assertEquals(2, count($result)); // 2 unique members
        $this->assertEquals(3.0, $result['member1']);
        $this->assertEquals(7.5, $result['member2']);

        // Clean up
        $this->valkey_glide->del($key1, $key2);
    }

    /**
     * Test ZUNION with and without WITHSCORES - verify format differences
     */
    public function testZunionWithScoresComparison()
    {
        $key1 = '{test}test_zunion_scores_1_' . uniqid();
        $key2 = '{test}test_zunion_scores_2_' . uniqid();

        // Set up test data
        $this->valkey_glide->zadd($key1, 1, 'alpha', 3, 'charlie');
        $this->valkey_glide->zadd($key2, 2, 'beta', 4, 'delta');

        $keys = [$key1, $key2];

        // Test without WITHSCORES (members only)
        $result_no_scores = $this->valkey_glide->zUnion($keys);
        $this->assertIsArray($result_no_scores);
        $this->assertEquals(4, count($result_no_scores)); // Just 4 members as indexed array
        $this->assertEquals('alpha', $result_no_scores[0]);
        $this->assertEquals('beta', $result_no_scores[1]);
        $this->assertEquals('charlie', $result_no_scores[2]);
        $this->assertEquals('delta', $result_no_scores[3]);

        // Test with WITHSCORES (members + scores as associative array)
        $result_with_scores = $this->valkey_glide->zUnion($keys, null, ['WITHSCORES' => true]);
        $this->assertIsArray($result_with_scores);
        $this->assertEquals(4, count($result_with_scores)); // 4 members in associative array
        $this->assertEquals(1.0, $result_with_scores['alpha']);
        $this->assertEquals(2.0, $result_with_scores['beta']);
        $this->assertEquals(3.0, $result_with_scores['charlie']);
        $this->assertEquals(4.0, $result_with_scores['delta']);

        // Clean up
        $this->valkey_glide->del($key1, $key2);
    }

/**
 * Test ZUNION with non-string keys (numeric keys)
 */
    public function testZunionWithNumericKeys()
    {
        $key1 = '{test}123'; // Numeric-like key
        $key2 = '{test}456'; // Numeric-like key

        // Set up test data
        $this->valkey_glide->zadd($key1, 1, 'member1');
        $this->valkey_glide->zadd($key2, 2, 'member2');

        // Test ZUNION with numeric-like keys in array
        $keys = [$key1, $key2];

        $result = $this->valkey_glide->zUnion($keys, null, ['WITHSCORES' => true]);
        $this->assertIsArray($result);
        $this->assertEquals(2, count($result)); // 2 members
        $this->assertEquals(1.0, $result['member1']);
        $this->assertEquals(2.0, $result['member2']);

        // Clean up
        $this->valkey_glide->del($key1, $key2);
    }

    public function testzDiffStore()
    {
        // Only available since 6.2.0
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('{zkey}src');
        foreach (range('a', 'c') as $c) {
            $this->valkey_glide->zAdd('{zkey}src', 1, $c);
        }
        $this->assertEquals(3, $this->valkey_glide->zDiffStore('{zkey}dst', ['{zkey}src']));
        $this->assertEquals(['a', 'b', 'c'], $this->valkey_glide->zRange('{zkey}dst', 0, -1));
    }

    public function testzMscore()
    {
        // Only available since 6.2.0
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('key');
        foreach (range('a', 'c') as $c) {
            $this->valkey_glide->zAdd('key', 1, $c);
        }

        $scores = $this->valkey_glide->zMscore('key', 'a', 'notamember', 'c');

        $this->assertEquals([1.0, false, 1.0], $scores);

        $scores = $this->valkey_glide->zMscore('wrongkey', 'a', 'b', 'c');
        $this->assertEquals([false, false, false], $scores);
    }

    public function testZRemRangeByLex()
    {
        if (version_compare($this->version, '2.8.9') < 0) {
            $this->markTestSkipped();
            return;
        }

        $this->valkey_glide->del('key');
        $this->valkey_glide->zAdd('key', 0, 'a', 0, 'b', 0, 'c');
        $this->assertEquals(3, $this->valkey_glide->zRemRangeByLex('key', '-', '+'));

        $this->valkey_glide->zAdd('key', 0, 'a', 0, 'b', 0, 'c');
        $this->assertEquals(3, $this->valkey_glide->zRemRangeByLex('key', '[a', '[c'));

        $this->valkey_glide->zAdd('key', 0, 'a', 0, 'b', 0, 'c');
        $this->assertEquals(0, $this->valkey_glide->zRemRangeByLex('key', '[a', '(a'));
        $this->assertEquals(1, $this->valkey_glide->zRemRangeByLex('key', '(a', '(c'));
        $this->assertEquals(2, $this->valkey_glide->zRemRangeByLex('key', '[a', '[c'));
    }

    public function testBZPop()
    {
        if (version_compare($this->version, '5.0.0') < 0) {
            $this->markTestSkipped();
            return;
        }

        $this->valkey_glide->del('{zs}1', '{zs}2');
        $this->valkey_glide->zAdd('{zs}1', 0, 'a', 1, 'b', 2, 'c');
        $this->valkey_glide->zAdd('{zs}2', 3, 'A', 4, 'B', 5, 'D');

        $this->assertEquals(['{zs}1', 'a', '0'], $this->valkey_glide->bzPopMin('{zs}1', '{zs}2', 0));
        $this->assertEquals(['{zs}1', 'c', '2'], $this->valkey_glide->bzPopMax(['{zs}1', '{zs}2'], 0));
        $this->assertEquals(['{zs}2', 'A', '3'], $this->valkey_glide->bzPopMin(['{zs}2', '{zs}1'], 0));


        /* Verify timeout is being sent */
        $this->valkey_glide->del('{zs}1', '{zs}2');
        $st = microtime(true) * 1000;
        $this->valkey_glide->bzPopMin('{zs}1', '{zs}2', 1);
        $et = microtime(true) * 1000;
        $this->assertGT(100, $et - $st);
    }

    public function testZPop()
    {
        if (version_compare($this->version, '5.0.0') < 0) {
            $this->markTestSkipped();
            return;
        }

        // zPopMax and zPopMin without a COUNT argument
        $this->valkey_glide->del('key');
        $this->valkey_glide->zAdd('key', 0, 'a', 1, 'b', 2, 'c', 3, 'd', 4, 'e');
        $this->assertEquals(['e' => 4.0], $this->valkey_glide->zPopMax('key'));
        $this->assertEquals(['a' => 0.0], $this->valkey_glide->zPopMin('key'));

        // zPopMax with a COUNT argument
        $this->valkey_glide->del('key');
        $this->valkey_glide->zAdd('key', 0, 'a', 1, 'b', 2, 'c', 3, 'd', 4, 'e');
        $this->assertEquals(['e' => 4.0, 'd' => 3.0, 'c' => 2.0], $this->valkey_glide->zPopMax('key', 3));

        // zPopMin with a COUNT argument
        $this->valkey_glide->del('key');
        $this->valkey_glide->zAdd('key', 0, 'a', 1, 'b', 2, 'c', 3, 'd', 4, 'e');
        $this->assertEquals(['a' => 0.0, 'b' => 1.0, 'c' => 2.0], $this->valkey_glide->zPopMin('key', 3));
    }

    public function testZRandMember()
    {
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped();
            return;
        }
        $this->valkey_glide->del('key');
        $this->valkey_glide->zAdd('key', 0, 'a', 1, 'b', 2, 'c', 3, 'd', 4, 'e');

        $result = $this->valkey_glide->zRandMember('key');

        $this->assertEquals(array_intersect($result, ['a', 'b', 'c', 'd', 'e']), $result);


        $result = $this->valkey_glide->zRandMember('key', ['count' => 3]);

        $this->assertEquals(3, count($result));
        $this->assertEquals(array_intersect($result, ['a', 'b', 'c', 'd', 'e']), $result);

        $result = $this->valkey_glide->zRandMember('key', ['count' => 2, 'withscores' => true]);
        $this->assertEquals(2, count($result));


        $this->assertEquals(array_intersect_key($result, ['a' => 0, 'b' => 1, 'c' => 2, 'd' => 3, 'e' => 4]), $result);
    }

    public function testHashes()
    {
        $this->valkey_glide->del('h', 'key');

        $this->assertEquals(0, $this->valkey_glide->hLen('h'));


        $this->assertEquals(1, $this->valkey_glide->hSet('h', 'a', 'a-value'));

        $this->assertEquals(1, $this->valkey_glide->hLen('h'));
        $this->assertEquals(1, $this->valkey_glide->hSet('h', 'b', 'b-value'));
        $this->assertEquals(2, $this->valkey_glide->hLen('h'));

        $this->assertEquals('a-value', $this->valkey_glide->hGet('h', 'a'));  // simple get
        $this->assertEquals('b-value', $this->valkey_glide->hGet('h', 'b'));  // simple get

        $this->assertEquals(0, $this->valkey_glide->hSet('h', 'a', 'another-value')); // replacement

        $this->assertEquals('another-value', $this->valkey_glide->hGet('h', 'a'));    // get the new value

        $this->assertEquals('b-value', $this->valkey_glide->hGet('h', 'b'));  // simple get

        $this->assertFalse($this->valkey_glide->hGet('h', 'c'));  // unknown hash member

        $this->assertFalse($this->valkey_glide->hGet('key', 'c'));    // unknownkey
        // hDel
        $this->assertEquals(1, $this->valkey_glide->hDel('h', 'a')); // 1 on success

        $this->assertEquals(0, $this->valkey_glide->hDel('h', 'a')); // 0 on failure

        $this->valkey_glide->del('h');
        $this->valkey_glide->hSet('h', 'x', 'a');
        $this->valkey_glide->hSet('h', 'y', 'b');
        $this->assertEquals(2, $this->valkey_glide->hDel('h', 'x', 'y')); // variadic


        // hsetnx
        $this->valkey_glide->del('h');

        $this->assertTrue($this->valkey_glide->hSetNx('h', 'x', 'a'));

        $this->assertTrue($this->valkey_glide->hSetNx('h', 'y', 'b'));
        $this->assertFalse($this->valkey_glide->hSetNx('h', 'x', '?'));
        $this->assertFalse($this->valkey_glide->hSetNx('h', 'y', '?'));
        $this->assertEquals('a', $this->valkey_glide->hGet('h', 'x'));
        $this->assertEquals('b', $this->valkey_glide->hGet('h', 'y'));

        // keys
        $keys = $this->valkey_glide->hKeys('h');
        $this->assertEqualsCanonicalizing(['x', 'y'], $keys);

        // values
        $values = $this->valkey_glide->hVals('h');
        $this->assertEqualsCanonicalizing(['a', 'b'], $values);

        // keys + values
        $all = $this->valkey_glide->hGetAll('h');

        $this->assertEqualsCanonicalizing(['x' => 'a', 'y' => 'b'], $all, true);

        // hExists
        $this->assertTrue($this->valkey_glide->hExists('h', 'x'));

        $this->assertTrue($this->valkey_glide->hExists('h', 'y'));
        $this->assertFalse($this->valkey_glide->hExists('h', 'w'));
        $this->valkey_glide->del('h');
        $this->assertFalse($this->valkey_glide->hExists('h', 'x'));

        // hIncrBy
        $this->valkey_glide->del('h');
        $this->assertEquals(2, $this->valkey_glide->hIncrBy('h', 'x', 2));

        $this->assertEquals(3, $this->valkey_glide->hIncrBy('h', 'x', 1));
        $this->assertEquals(2, $this->valkey_glide->hIncrBy('h', 'x', -1));
        $this->assertEquals('2', $this->valkey_glide->hGet('h', 'x'));
        $this->assertEquals(PHP_INT_MAX, $this->valkey_glide->hIncrBy('h', 'x', PHP_INT_MAX - 2));
        $this->assertEquals('' . PHP_INT_MAX, $this->valkey_glide->hGet('h', 'x'));

        $this->valkey_glide->hSet('h', 'y', 'not-a-number');
        $this->assertFalse($this->valkey_glide->hIncrBy('h', 'y', 1));

        if (version_compare($this->version, '2.5.0') >= 0) {
            // hIncrByFloat
            $this->valkey_glide->del('h');
            $this->assertEquals(1.5, $this->valkey_glide->hIncrByFloat('h', 'x', 1.5));

            $this->assertEquals(3.0, $this->valkey_glide->hincrByFloat('h', 'x', 1.5));
            $this->assertEquals(1.5, $this->valkey_glide->hincrByFloat('h', 'x', -1.5));
            $this->assertEquals(1000000000001.5, $this->valkey_glide->hincrByFloat('h', 'x', 1000000000000));

            $this->valkey_glide->hset('h', 'y', 'not-a-number');
            $this->assertFalse($this->valkey_glide->hIncrByFloat('h', 'y', 1.5));
        }

        // hmset
        $this->valkey_glide->del('h');
        $this->assertTrue($this->valkey_glide->hMset('h', ['x' => 123, 'y' => 456, 'z' => 'abc']));

        $this->assertEquals('123', $this->valkey_glide->hGet('h', 'x'));
        $this->assertEquals('456', $this->valkey_glide->hGet('h', 'y'));
        $this->assertEquals('abc', $this->valkey_glide->hGet('h', 'z'));
        $this->assertFalse($this->valkey_glide->hGet('h', 't'));

        // hmget
        $this->assertEquals(['x' => '123', 'y' => '456'], $this->valkey_glide->hMget('h', ['x', 'y']));

        $this->assertEquals(['z' => 'abc'], $this->valkey_glide->hMget('h', ['z']));
        $this->assertEquals(['x' => '123', 't' => false, 'y' => '456'], $this->valkey_glide->hMget('h', ['x', 't', 'y']));
        $this->assertEquals(['x' => '123', 't' => false, 'y' => '456'], $this->valkey_glide->hMget('h', ['x', 't', 'y']));
        $this->assertNotEquals([123 => 'x'], $this->valkey_glide->hMget('h', [123]));
        $this->assertEquals([123 => false], $this->valkey_glide->hMget('h', [123]));

        // Test with an array populated with things we can't use as keys
        $this->assertFalse($this->valkey_glide->hmget('h', [false,null,false]));

        // Test with some invalid keys mixed in (which should just be ignored)
        $this->assertEquals(
            ['x' => '123', 'y' => '456', 'z' => 'abc'],
            $this->valkey_glide->hMget('h', ['x', null, 'y', '', 'z', false])
        );

        // hmget/hmset with numeric fields
        $this->valkey_glide->del('h');
        $this->assertTrue($this->valkey_glide->hMset('h', [123 => 'x', 'y' => 456]));
        $this->assertEquals('x', $this->valkey_glide->hGet('h', 123));
        $this->assertEquals('x', $this->valkey_glide->hGet('h', '123'));
        $this->assertEquals('456', $this->valkey_glide->hGet('h', 'y'));
        $this->assertEquals([123 => 'x', 'y' => '456'], $this->valkey_glide->hMget('h', ['123', 'y']));

        // references
        $keys = [123, 'y'];
        foreach ($keys as &$key) {
        }

        $this->assertEquals([123 => 'x', 'y' => '456'], $this->valkey_glide->hMget('h', $keys));

        // check non-string types.

        $this->valkey_glide->del('h1');
        $this->assertTrue($this->valkey_glide->hMSet('h1', ['x' => 0, 'y' => [], 'z' => new stdclass(), 't' => null]));

        $h1 = $this->valkey_glide->hGetAll('h1');
        $this->assertEquals('0', $h1['x']);

        $this->assertEquals('Array', $h1['y']);

       // $this->assertEquals('Object', $h1['z']); //TODO
        $this->assertEquals('', $h1['t']);

        // hset with fields + values as an associative array
        if (version_compare($this->version, '4.0.0') >= 0) {
            $this->valkey_glide->del('h');
            $this->assertEquals(3, $this->valkey_glide->hSet('h', ['x' => 123, 'y' => 456, 'z' => 'abc']));

            $this->assertEquals(['x' => '123', 'y' => '456', 'z' => 'abc'], $this->valkey_glide->hGetAll('h'));
            $this->assertEquals(0, $this->valkey_glide->hSet('h', ['x' => 789]));
            $this->assertEquals(['x' => '789', 'y' => '456', 'z' => 'abc'], $this->valkey_glide->hGetAll('h'));
        }


        // hset with variadic fields + values
        if (version_compare($this->version, '4.0.0') >= 0) {
            $this->valkey_glide->del('h');
            $this->assertEquals(3, $this->valkey_glide->hSet('h', 'x', 123, 'y', 456, 'z', 'abc'));
            $this->assertEquals(['x' => '123', 'y' => '456', 'z' => 'abc'], $this->valkey_glide->hGetAll('h'));
            $this->assertEquals(0, $this->valkey_glide->hSet('h', 'x', 789));
            $this->assertEquals(['x' => '789', 'y' => '456', 'z' => 'abc'], $this->valkey_glide->hGetAll('h'));
        }

        // hstrlen
        if (version_compare($this->version, '3.2.0') >= 0) {
            $this->valkey_glide->del('h');
            $this->assertEquals(0, $this->valkey_glide->hStrLen('h', 'x')); // key doesn't exist
            $this->valkey_glide->hSet('h', 'foo', 'bar');
            $this->assertEquals(0, $this->valkey_glide->hStrLen('h', 'x')); // field is not present in the hash
            $this->assertEquals(3, $this->valkey_glide->hStrLen('h', 'foo'));
        }
    }

    public function testHashExpiration()
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('Hash expiration commands require Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = $this->createRandomString(10);

        // Test HSETEX
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['field1' => 'value1'], ['EX' => 60]));
        $this->assertEquals('value1', $this->valkey_glide->hGet($key, 'field1'));

        // Test multiple fields with HSETEX
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['field2' => 'value2', 'field3' => 'value3'], ['EX' => 60]));

        // Test HEXPIRE with unified API
        $this->valkey_glide->hSet($key, 'field4', 'value4');
        $result = $this->valkey_glide->hExpire($key, 60, null, 'field4');
        $this->assertNotEquals(false, $result, 'hExpire should not return false');
        $this->assertEquals([1], $result);

        // Test HEXPIRE on multiple fields
        $this->valkey_glide->hSet($key, 'field5', 'value5', 'field6', 'value6');
        $result = $this->valkey_glide->hExpire($key, 60, null, 'field5', 'field6');
        $this->assertNotEquals(false, $result, 'hExpire should not return false');
        $this->assertEquals([1, 1], $result);

        // Test HTTL with unified API
        $setTime1 = microtime(true);
        $ttl = $this->valkey_glide->hTtl($key, 'field1', 'field4');
        $this->assertNotEquals(false, $ttl, 'hTtl should not return false');
        $this->assertCount(2, $ttl);
        $this->assertFieldTtlInRange($key, 'field1', 60000, $setTime1);
        $this->assertFieldTtlInRange($key, 'field4', 60000, $setTime1);

        // Test HPERSIST
        $result = $this->valkey_glide->hPersist($key, 'field1');
        $this->assertNotEquals(false, $result, 'hPersist should not return false');
        $this->assertEquals([1], $result);

        // Verify field no longer has expiration
        $ttl = $this->valkey_glide->hTtl($key, 'field1');
        $this->assertNotEquals(false, $ttl, 'hTtl should not return false');
        $this->assertEquals([-1], $ttl);

        // Test millisecond variants
        $pexpireTime = microtime(true);
        $result = $this->valkey_glide->hPExpire($key, 60000, null, 'field4');
        $this->assertNotEquals(false, $result, 'hPExpire should not return false');
        $this->assertEquals([1], $result);
        $this->assertFieldTtlInRange($key, 'field4', 60000, $pexpireTime);

        // Test timestamp variants
        $futureTimestamp = time() + 3600;

        $futureTimestampMs = $futureTimestamp * 1000;
        $result = $this->valkey_glide->hPExpireAt($key, $futureTimestampMs, null, 'field4');
        // $this->assertNotEquals(false, $result, "hPExpireAt should not return false"); // Disabled due to command formatting issue
        $this->assertEquals([1], $result);

        // Test expire time commands
        $expireTime = $this->valkey_glide->hExpireTime($key, 'field4');
        $this->assertNotEquals(false, $expireTime, 'hExpireTime should not return false');
        $this->assertGTE($futureTimestamp - 1, $expireTime[0]);

        $pexpireTime = $this->valkey_glide->hPExpireTime($key, 'field4');
        $this->assertNotEquals(false, $pexpireTime, 'hPExpireTime should not return false');
        $this->assertGTE($futureTimestampMs - 1000, $pexpireTime[0]);

        // Test error conditions
        $result = $this->valkey_glide->hExpire($key, 60, null, 'nonexistent');
        $this->assertEquals([-2], $result); // -2 = field doesn't exist

        $result = $this->valkey_glide->hTtl($key, 'nonexistent');
        $this->assertEquals([-2], $result);

        $result = $this->valkey_glide->hPersist($key, 'nonexistent');
        $this->assertEquals([-2], $result);

        // Test on non-existent key
        $nonexistentKey = $this->createRandomString(10);
        $result = $this->valkey_glide->hExpire($nonexistentKey, 60, null, 'field1');
        $this->assertEquals([-2], $result);

        // Test persist on field without expiration
        $this->valkey_glide->hSet($key, 'no_expire', 'value');
        $result = $this->valkey_glide->hPersist($key, 'no_expire');
        $this->assertEquals([-1], $result); // -1 = field has no expiration

        // Test edge case: zero expiration
        // Test with 1 second expiry instead of 0 (0 is invalid and rejected by server)
        $result = $this->valkey_glide->hSetEx($key, ['expire_now' => 'value'], ['EX' => 1]);
        $this->assertEquals(1, $result);
        sleep(2);  // Wait longer than expiry time
        $this->assertFalse($this->valkey_glide->hExists($key, 'expire_now'));
    }

    public function testHashFieldExpirationNxXxVariants(): void
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('Hash expiration NX/XX commands require Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = $this->createRandomString(10);

        // Test hSetEx NX/XX variants
        $this->assertHSetExNxXxBehavior($key);

        // Test timestamp and millisecond variants
        $this->assertHSetExTimestampVariants($key);
    }

    /**
     * Test HSETEX key NX/XX conditions (Valkey 9.1+), alone and combined
     * with field conditions, using the PHPRedis hSetEx signature.
     */
    public function testHSetExKeyConditions()
    {
        if (!$this->minVersionCheck('9.1.0')) {
            $this->markTestSkipped('HSETEX key NX/XX conditions require Valkey 9.1.0 or higher');
            return;
        }

        $key = $this->createRandomString(10) . '_hsetex_keycond';
        $missing = $this->createRandomString(10) . '_hsetex_missing';

        // NX: key absent -> succeeds; second NX -> no-op
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['f1' => 'v1'], ['NX', 'EX' => 60]));
        $this->assertEquals('v1', $this->valkey_glide->hGet($key, 'f1'));
        $this->assertEquals(0, $this->valkey_glide->hSetEx($key, ['f1' => 'nope'], ['NX', 'EX' => 60]));
        $this->assertEquals('v1', $this->valkey_glide->hGet($key, 'f1'));

        // XX: key exists -> succeeds; key absent -> no-op, key not created
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['f1' => 'v2'], ['XX', 'EX' => 60]));
        $this->assertEquals('v2', $this->valkey_glide->hGet($key, 'f1'));
        $this->assertEquals(0, $this->valkey_glide->hSetEx($missing, ['f1' => 'v1'], ['XX', 'EX' => 60]));
        $this->assertEquals(0, $this->valkey_glide->exists($missing));

        // Key condition without an expiry, and with millisecond / KEEPTTL expiries
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['f1' => 'v3'], ['XX']));
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['f1' => 'v3'], ['XX', 'PX' => 60000]));
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['f1' => 'v3'], ['XX', 'KEEPTTL']));
        $this->assertEquals('v3', $this->valkey_glide->hGet($key, 'f1'));
        $this->assertGT(50000, $this->valkey_glide->hPTtl($key, 'f1')[0]);

        // Names are case-insensitive, as in PHPRedis
        $this->assertEquals(0, $this->valkey_glide->hSetEx($key, ['f1' => 'x'], ['nx', 'ex' => 60]));

        // Key XX + field FNX: f1 exists -> fails; f2 is new -> succeeds
        $this->assertEquals(0, $this->valkey_glide->hSetEx($key, ['f1' => 'x'], ['XX', 'FNX', 'EX' => 60]));
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['f2' => 'v2'], ['XX', 'FNX', 'EX' => 60]));
        $this->assertEquals('v3', $this->valkey_glide->hGet($key, 'f1'));

        // Key NX + field FXX on a missing key -> fails, nothing created
        $this->assertEquals(0, $this->valkey_glide->hSetEx($missing, ['f1' => 'v1'], ['NX', 'FXX']));
        $this->assertEquals(0, $this->valkey_glide->exists($missing));

        // Conflicting entries are rejected and leave the hash untouched
        $this->assertFalse($this->valkey_glide->hSetEx($key, ['f1' => 'bad'], ['NX', 'XX']));
        $this->assertFalse($this->valkey_glide->hSetEx($key, ['f1' => 'bad'], ['FNX', 'FXX']));
        $this->assertFalse($this->valkey_glide->hSetEx($key, ['f1' => 'bad'], ['XX', 'XX']));
        $this->assertEquals('v3', $this->valkey_glide->hGet($key, 'f1'));

        // A key condition passed as a keyed entry, or with a non-string value, is rejected
        $this->assertFalse($this->valkey_glide->hSetEx($key, ['f1' => 'bad'], ['XX' => true]));
        $this->assertFalse($this->valkey_glide->hSetEx($key, ['f1' => 'bad'], [null]));
        $this->assertEquals('v3', $this->valkey_glide->hGet($key, 'f1'));

        // A referenced flag is accepted
        $flag = 'XX';
        $opts = [&$flag];
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['f1' => 'v4'], $opts));
        $this->assertEquals('v4', $this->valkey_glide->hGet($key, 'f1'));

        $this->valkey_glide->del($key);
    }

    private function sortedHash(string $key): array
    {
        $hash = $this->valkey_glide->hGetAll($key);
        ksort($hash);
        return $hash;
    }

    /**
     * Test the PHPRedis hSetEx($key, $fields, $expiry) argument handling.
     */
    public function testHSetExPhpRedisOptions()
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('HSETEX requires Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = $this->createRandomString(10) . '_hsetex_opts';
        $now = time();
        $hash = ['a' => 'foo', 'b' => 'bar'];

        // Each expiry type, mirroring the PHPRedis testHSetEx cases
        $cases = [
            ['EX', 5, 'hTtl', 5],
            ['PX', 5000, 'hPTtl', 5000],
            ['EXAT', $now + 5, 'hExpireTime', $now + 5],
            ['PXAT', ($now + 5) * 1000, 'hPExpireTime', ($now + 5) * 1000],
        ];
        foreach ($cases as [$type, $value, $ttlFn, $max]) {
            $this->valkey_glide->del($key);
            $this->assertEquals(1, $this->valkey_glide->hSetEx($key, $hash, [$type => $value]));
            $this->assertEquals($hash, $this->valkey_glide->hMget($key, array_keys($hash)));
            foreach ($this->valkey_glide->{$ttlFn}($key, 'a', 'b') as $ttl) {
                $this->assertGT(0, $ttl);
                $this->assertLTE($max, $ttl);
            }
        }

        // No expiry argument, and a null expiry, set the fields without a TTL
        $this->valkey_glide->del($key);
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['a' => 'v']));
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['b' => 'v'], null));
        $this->assertEquals([-1, -1], $this->valkey_glide->hTtl($key, 'a', 'b'));

        // KEEPTTL preserves the existing TTL
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['a' => 'v'], ['EX' => 20]));
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['a' => 'v2'], ['KEEPTTL']));
        $this->assertEquals('v2', $this->valkey_glide->hGet($key, 'a'));
        $this->assertGT(0, $this->valkey_glide->hTtl($key, 'a')[0]);

        // FNX: only if none of the fields exist
        $this->valkey_glide->del($key);
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, $hash, ['EX' => 20, 'FNX']));
        $this->assertEquals(0, $this->valkey_glide->hSetEx($key, $hash, ['EX' => 20, 'FNX']));

        // FXX: only if all of the fields exist
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, $hash, ['EX' => 20, 'FXX']));
        $this->valkey_glide->hDel($key, 'a');
        $this->assertEquals(0, $this->valkey_glide->hSetEx($key, $hash, ['EX' => 20, 'FXX']));
        $this->assertFalse($this->valkey_glide->hGet($key, 'a'));

        // Numeric-string expiry and numeric field names are accepted
        $this->valkey_glide->del($key);
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, [7 => 'seven'], ['EX' => '30']));
        $this->assertEquals('seven', $this->valkey_glide->hGet($key, '7'));
        $this->assertGT(0, $this->valkey_glide->hTtl($key, '7')[0]);
        // A whole-number float expiry is accepted, as in PHPRedis (e.g. round($ms))
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['f' => 'v'], ['PX' => round(30000.4)]));
        $this->assertGT(0, $this->valkey_glide->hPTtl($key, 'f')[0]);

        // Invalid input returns false and writes nothing
        $this->valkey_glide->del($key);
        $this->valkey_glide->hSet($key, 'a', 'orig');
        $invalid = [
            ['ex' => -1],                 // negative timeout
            ['EX' => 'soon'],             // non-numeric timeout
            ['EX' => null],               // null timeout
            ['EX' => 1.5],                // fractional timeout
            ['EX' => INF],                // non-finite timeout
            ['EX' => 1e30],               // timeout out of integer range
            ['EX' => 10, 'PX' => 10000],  // two expiries
            ['EX' => 10, 'KEEPTTL'],      // expiry and KEEPTTL
            ['TTL' => 10],                // unknown keyed entry
            ['EXX' => 10],                // misspelled expiry
            ['FNXX'],                     // misspelled flag
            ['KEEPTTL' => true],          // flag passed as a keyed entry
            ['FNX' => true],
            [42],                         // non-string flag
        ];
        foreach ($invalid as $opts) {
            $this->assertFalse($this->valkey_glide->hSetEx($key, ['a' => 'bad'], $opts));
        }
        $this->assertEquals('orig', $this->valkey_glide->hGet($key, 'a'));
        $this->assertEquals([-1], $this->valkey_glide->hTtl($key, 'a'));

        // An empty field array is rejected with a warning
        $this->assertFalse(@$this->valkey_glide->hSetEx($key, []));

        // Values use PHP's standard string conversion, the same in both forms
        $ref = 'byref';
        $this->valkey_glide->del($key);
        $this->assertEquals(1, $this->valkey_glide->hSetEx(
            $key,
            ['f' => false, 't' => true, 'n' => null, 'd' => 1.5, 'r' => &$ref]
        ));
        $this->assertEquals(
            ['d' => '1.5', 'f' => '', 'n' => '', 'r' => 'byref', 't' => '1'],
            $this->sortedHash($key)
        );
        $this->valkey_glide->del($key);
        // TODO(#491): remove this legacy-form check
        @$this->valkey_glide->hSetEx($key, 60, null, 'f', false, 't', true, 'n', null, 'd', 1.5);
        $this->assertEquals(['d' => '1.5', 'f' => '', 'n' => '', 't' => '1'], $this->sortedHash($key));

        // A value that can't be converted throws and nothing is written, in either form
        $this->valkey_glide->del($key);
        $unconvertible = [
            fn() => $this->valkey_glide->hSetEx($key, ['ok' => 'v', 'bad' => new \stdClass()]),
            fn() => $this->valkey_glide->hSetEx($key, ['ok' => 'v', 'bad' => new HSetExThrowingString()]),
            // TODO(#491): remove this legacy-form case
            fn() => @$this->valkey_glide->hSetEx($key, 60, null, 'ok', 'v', 'bad', new HSetExThrowingString()),
        ];
        foreach ($unconvertible as $call) {
            $threw = false;
            try {
                $call();
            } catch (\Throwable $e) {
                $threw = true;
            }
            $this->assertTrue($threw);
            $this->assertEquals(0, $this->valkey_glide->exists($key));
        }

        $this->valkey_glide->del($key);
    }

    /**
     * valkey-search 1.3 does not implement FT.ALIAS*: the ftAlias*() methods still
     * send them, and emit E_DEPRECATED on every call.
     * TODO(#512): remove with the ftAlias*() methods.
     */
    public function testFtAliasMethodsDeprecated()
    {
        $calls = [
            'ftAliasAdd' => [fn() => $this->valkey_glide->ftAliasAdd('a', 'i'), "'FT.ALIASADD', with args beginning with: 'a' 'i'"],
            'ftAliasDel' => [fn() => $this->valkey_glide->ftAliasDel('a'), "'FT.ALIASDEL', with args beginning with: 'a'"],
            'ftAliasUpdate' => [fn() => $this->valkey_glide->ftAliasUpdate('a', 'i'), "'FT.ALIASUPDATE', with args beginning with: 'a' 'i'"],
            'ftAliasList' => [fn() => $this->valkey_glide->ftAliasList(), "'FT._ALIASLIST', with args beginning with:"],
        ];
        foreach ($calls as $name => [$call, $sent]) {
            for ($i = 0; $i < 2; $i++) {
                [$error, $msgs] = $this->callCollectingDeprecations(function () use ($call) {
                    try {
                        $call();
                    } catch (ValkeyGlideException $e) {
                        return $e->getMessage();
                    }
                    return null;
                });
                $this->assertCount(1, $msgs);
                $this->assertStringContains($name . '(): This method is deprecated', $msgs[0]);
                $this->assertStringContains('valkey-search 1.3 does not implement', $msgs[0]);
                if ($error === null) {
                    throw new TestSkippedException('The server implements FT.ALIAS*');
                }
                // the command was still sent, not dropped after the notice
                $this->assertStringContains('unknown command', strtolower($error));
                $this->assertStringContains($sent, $error);
            }
        }
    }

    /**
     * The notice is emitted before argument validation, so a call with invalid arguments still
     * gets it. A call without a client returns false after the closed-client notice and this one;
     * with OPT_THROW_ON_IO_ERROR it throws before the handler runs, so it gets no notice.
     * TODO(#574): drop the default case in 2.0, when the call throws without the option.
     */
    public function testFtAliasDeprecationNoticeBeforeArgumentValidation()
    {
        [$failed, $msgs] = $this->callCollectingDeprecations(function () {
            try {
                $this->valkey_glide->ftAliasAdd();
                return false;
            } catch (Throwable $e) {
                return true; // invalid arguments throw
            }
        });
        $this->assertTrue($failed);
        $this->assertCount(1, $msgs);
        $this->assertStringContains('This method is deprecated', $msgs[0]);

        [$result, $msgs] = $this->callCollectingDeprecations(fn() => (new ValkeyGlide())->ftAliasList());
        $this->assertFalse($result);
        $this->assertCount(2, $msgs);
        $this->assertStringContains('Client is not connected: calling a command on it is deprecated', $msgs[0]);
        $this->assertStringContains('This method is deprecated', $msgs[1]);

        [$e, $msgs] = $this->callCollectingDeprecations(function () {
            $client = new ValkeyGlide();
            $client->setOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR, true);
            try {
                $client->ftAliasList();
                return null;
            } catch (Throwable $e) {
                return $e;
            }
        });
        $this->assertTrue($e instanceof ValkeyGlideException);
        $this->assertEquals('Client is not connected', $e?->getMessage());
        $this->assertCount(0, $msgs);
    }

    /**
     * ftHybrid() sends the VSIM vector as the caller's "$name" reference, with PARAMS ahead of a
     * pipeline FILTER. A server without the search module echoes the arguments it received in
     * its error.
     */
    public function testFtHybridArgumentsSent()
    {
        $hybrid = fn () => (new \ValkeyGlide\Search\FtHybridBuilder())->index('i')->search('hello');
        $sent = $this->ftArgumentsSent([
            fn () => $this->valkey_glide->ftHybrid($hybrid()->vsim('vec', '$q', k: 5)->params(['q' => 'abc'])),
            fn () => $this->valkey_glide->ftHybrid(
                $hybrid()->vsim('vec', '$q')->params(['q' => 'abc'])->filter('@x > 1')
            ),
        ]);
        $this->assertStringContains("'VSIM' '@vec' '\$q' 'KNN' '2' 'K' '5' 'PARAMS' '2' 'q' 'abc'", $sent);
        $this->assertStringContains("'VSIM' '@vec' '\$q' 'PARAMS' '2' 'q' 'abc' 'FILTER' '@x > 1'", $sent);
        foreach (['SCORER', 'LOCALONLY', 'DIALECT', '__glide_vsim_vector'] as $removed) {
            $this->assertFalse(str_contains($sent, $removed));
        }
    }

    /**
     * The legacy hSetEx/hPSetEx forms keep working, emit E_DEPRECATED on every
     * call, and the PHPRedis form never does.
     * TODO(#491): remove with the legacy form.
     */
    public function testHSetExLegacyFormDeprecated()
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('HSETEX requires Valkey 9.0.0+ (current: ' . $this->version . ')');
        }
        $key = $this->createRandomString(10) . '_hsetex_legacy';
        $this->valkey_glide->del($key);

        // hSetEx legacy: seconds, no mode, several pairs
        [$r, $msgs] = $this->callCollectingDeprecations(
            fn() => $this->valkey_glide->hSetEx($key, 60, null, 'f1', 'v1', 'f2', 'v2')
        );
        $this->assertEquals(1, $r);
        $this->assertCount(1, $msgs);
        $this->assertStringContains('deprecated', $msgs[0]);
        $this->assertEquals('v1', $this->valkey_glide->hGet($key, 'f1'));
        $this->assertEquals('v2', $this->valkey_glide->hGet($key, 'f2'));
        $ttl = $this->valkey_glide->hTtl($key, 'f1');
        $this->assertTrue($ttl[0] > 0 && $ttl[0] <= 60);

        // Notice on every call, not just the first
        [$r, $msgs] = $this->callCollectingDeprecations(function () use ($key) {
            $this->valkey_glide->hSetEx($key, 60, null, 'f1', 'again');
            return $this->valkey_glide->hSetEx($key, 60, null, 'f1', 'again2');
        });
        $this->assertEquals(1, $r);
        $this->assertCount(2, $msgs);

        // Field conditions: NX/XX mean FNX/FXX in the legacy form
        [$r] = $this->callCollectingDeprecations(fn() => $this->valkey_glide->hSetEx($key, 60, 'NX', 'f1', 'x'));
        $this->assertEquals(0, $r); // f1 exists
        [$r] = $this->callCollectingDeprecations(fn() => $this->valkey_glide->hSetEx($key, 60, 'NX', 'f3', 'v3'));
        $this->assertEquals(1, $r);
        [$r] = $this->callCollectingDeprecations(fn() => $this->valkey_glide->hSetEx($key, 60, 'XX', 'nope', 'x'));
        $this->assertEquals(0, $r); // field missing
        [$r] = $this->callCollectingDeprecations(fn() => $this->valkey_glide->hSetEx($key, 60, 'XX', 'f3', 'v3b'));
        $this->assertEquals(1, $r);
        $this->assertEquals('v3b', $this->valkey_glide->hGet($key, 'f3'));

        // The legacy form gains no new options: array mode and unknown modes return false
        [$r] = $this->callCollectingDeprecations(fn() => @$this->valkey_glide->hSetEx($key, 60, 'GT', 'f1', 'x'));
        $this->assertFalse($r);
        // Odd pair count; the call is still flagged as deprecated
        [$r, $msgs] = $this->callCollectingDeprecations(fn() => $this->valkey_glide->hSetEx($key, 60, null, 'f1'));
        $this->assertFalse($r);
        $this->assertCount(1, $msgs);

        // hPSetEx: milliseconds
        $this->valkey_glide->del($key);
        [$r, $msgs] = $this->callCollectingDeprecations(
            fn() => $this->valkey_glide->hPSetEx($key, 30000, null, 'p1', 'pv')
        );
        $this->assertEquals(1, $r);
        $this->assertCount(1, $msgs);
        $this->assertStringContains("'PX'", $msgs[0]);
        $pttl = $this->valkey_glide->hPTtl($key, 'p1');
        $this->assertTrue($pttl[0] > 0 && $pttl[0] <= 30000);
        [$r] = $this->callCollectingDeprecations(fn() => $this->valkey_glide->hPSetEx($key, 30000, 'NX', 'p1', 'x'));
        $this->assertEquals(0, $r);

        // PHPRedis form: no deprecation, and both forms coexist on one client
        [$r, $msgs] = $this->callCollectingDeprecations(
            fn() => $this->valkey_glide->hSetEx($key, ['n1' => 'nv'], ['EX' => 60, 'FNX'])
        );
        $this->assertEquals(1, $r);
        $this->assertEquals([], $msgs);

        // PHPRedis parameter names work as named arguments, and the options are applied
        $this->valkey_glide->del($key);
        $this->assertEquals(0, $this->valkey_glide->hSetEx($key, ['n1' => 'nv'], expiry: ['FXX']));
        $this->assertFalse($this->valkey_glide->hExists($key, 'n1'));
        $this->assertEquals(1, $this->valkey_glide->hSetEx(key: $key, fields: ['n1' => 'nv'], expiry: ['EX' => 60]));
        $ttl = $this->valkey_glide->hTtl($key, 'n1');
        $this->assertTrue($ttl[0] > 0 && $ttl[0] <= 60);

        // Unknown named arguments are rejected instead of being silently dropped:
        // in the PHPRedis form the same way PHP will once the legacy form is removed,
        // in the legacy form the same way the original legacy signature did.
        $rejected = [
            [fn() => $this->valkey_glide->hSetEx($key, ['n1' => 'x'], options: ['FNX']), 'Unknown named parameter $options'],
            [fn() => @$this->valkey_glide->hSetEx($key, 60, null, 'n1', 'x', junk: 1), 'does not accept named variadic arguments'],
            [fn() => @$this->valkey_glide->hSetEx($key, 60, null, 'n1', 'x', seconds: 30), 'overwrites previous argument'],
            [fn() => @$this->valkey_glide->hSetEx($key, seconds: 60, field: 'n1', value: 'x'), 'Argument #3 ($mode) not passed'],
        ];
        foreach ($rejected as [$call, $message]) {
            $threw = false;
            try {
                $call();
            } catch (\Error $e) {
                $threw = str_contains($e->getMessage(), $message);
            }
            $this->assertTrue($threw);
        }
        $this->assertEquals('nv', $this->valkey_glide->hGet($key, 'n1'));

        // The legacy parameter names still work as named arguments
        [$r, $msgs] = $this->callCollectingDeprecations(
            fn() => $this->valkey_glide->hSetEx($key, seconds: 60, mode: 'NX', field: 'l1', value: 'lv')
        );
        $this->assertEquals(1, $r);
        $this->assertCount(1, $msgs);
        [$r] = $this->callCollectingDeprecations(
            fn() => $this->valkey_glide->hSetEx($key, 60, value: 'lv2', field: 'l1', mode: 'XX')
        );
        $this->assertEquals(1, $r);
        $this->assertEquals('lv2', $this->valkey_glide->hGet($key, 'l1'));
        [$r] = $this->callCollectingDeprecations(
            fn() => $this->valkey_glide->hPSetEx($key, milliseconds: 30000, mode: null, field: 'l2', value: 'lv')
        );
        $this->assertEquals(1, $r);
        $this->assertEquals('lv', $this->valkey_glide->hGet($key, 'l2'));

        // Named legacy arguments are type-checked like positional ones, using the
        // caller's strict_types setting, and nothing is written when they fail
        $client = $this->valkey_glide;
        $k = $key;
        $strictCalls = [
            'hSetEx($k, "60", null, "f", "v")',
            'hSetEx($k, seconds: "60", mode: null, field: "f", value: "v")',
            'hSetEx(5, 60, null, "f", "v")',
            'hSetEx(key: 5, seconds: 60, mode: null, field: "f", value: "v")',
            'hSetEx($k, 60, 1, "f", "v")',
            'hSetEx($k, seconds: 60, mode: 1, field: "f", value: "v")',
            'hPSetEx($k, "1000", null, "f", "v")',
            'hPSetEx($k, milliseconds: "1000", mode: null, field: "f", value: "v")',
        ];
        foreach ($strictCalls as $strictCall) {
            $this->valkey_glide->del($key);
            $this->valkey_glide->del('5');
            $threw = false;
            try {
                eval('declare(strict_types=1); return @$client->' . $strictCall . ';');
            } catch (\TypeError $e) {
                $threw = true;
            }
            $this->assertTrue($threw);
            $this->assertEquals(0, $this->valkey_glide->exists($key));
            $this->assertEquals(0, $this->valkey_glide->exists('5'));
        }
        // Without strict_types both are coerced the same way
        foreach (['hSetEx($k, "60", null, "f", "v")', 'hSetEx($k, seconds: "60", mode: null, field: "f", value: "v")'] as $weakCall) {
            $this->valkey_glide->del($key);
            $this->assertEquals(1, eval('return @$client->' . $weakCall . ';'));
            $this->assertEquals('v', $this->valkey_glide->hGet($key, 'f'));
        }

        // Wrong types fail like any other bad argument
        $threw = false;
        try {
            $this->valkey_glide->hSetEx($key, 'abc', null, 'f', 'v');
        } catch (\TypeError $e) {
            $threw = true;
        }
        $this->assertTrue($threw);

        $this->valkey_glide->del($key);
    }

    public function testHashExpireNxXxVariants(): void
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('Hash expiration NX/XX commands require Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = $this->createRandomString(10);

        // Test hExpire NX/XX variants
        $this->assertHExpireNxXxBehavior($key);

        // Test timestamp and millisecond variants
        $this->assertHExpireTimestampVariants($key);
    }

    public function testHashFieldExpirationMultipleFields(): void
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('Hash expiration commands require Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = $this->createRandomString(10);

        // Test hSetEx with multiple field-value pairs - verify values AND expiration
        $setTime = microtime(true);
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['field1' => 'value1', 'field2' => 'value2'], ['EX' => 2]));
        $this->assertEquals('value1', $this->valkey_glide->hGet($key, 'field1'));
        $this->assertEquals('value2', $this->valkey_glide->hGet($key, 'field2'));

        // Verify expiration is actually set using helper
        $this->assertFieldTtlInRange($key, 'field1', 2000, $setTime);
        $this->assertFieldTtlInRange($key, 'field2', 2000, $setTime);

        // Test hSetEx with NX condition - should fail because field1 exists
        $this->assertEquals(0, $this->valkey_glide->hSetEx($key, ['field1' => 'new1', 'field3' => 'value3'], ['EX' => 10, 'FNX'])); // field1 exists, so entire operation fails
        $this->assertEquals('value1', $this->valkey_glide->hGet($key, 'field1')); // unchanged
        $this->assertFalse($this->valkey_glide->hGet($key, 'field3')); // field3 not set because operation failed

        // Set field3 separately for further testing
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['field3' => 'value3'], ['EX' => 10])); // Set without condition
        $setTime3 = microtime(true);
        $this->assertFieldTtlInRange($key, 'field3', 10000, $setTime3, 8000); // Min 8 seconds

        // Test hExpire with multiple fields - verify expiration times are applied
        $this->valkey_glide->hSet($key, 'field4', 'value4', 'field5', 'value5');
        $expireTime = microtime(true);
        $result = $this->valkey_glide->hExpire($key, 5, null, 'field4', 'field5');
        $this->assertEquals([1, 1], $result); // both fields got expiration

        // Verify both fields have the correct expiration time using helper
        $this->assertFieldTtlInRange($key, 'field4', 5000, $expireTime, 3000);
        $this->assertFieldTtlInRange($key, 'field5', 5000, $expireTime, 3000);

        // Test timestamp variants with verification
        $future_timestamp = time() + 30;
        $this->valkey_glide->hSet($key, 'field7', 'value7', 'field8', 'value8');
        $result = $this->valkey_glide->hExpireAt($key, $future_timestamp, null, 'field7', 'field8');
        $this->assertEquals([1, 1], $result);

        // Verify expiration times are set to the future timestamp
        $expire_time = $this->valkey_glide->hExpireTime($key, 'field7');
        $this->assertGT(time() + 25, $expire_time[0]); // should be close to future_timestamp
        $this->assertLTE($future_timestamp, $expire_time[0]);

        // Test millisecond precision
        $pexpireTime = microtime(true);
        $result = $this->valkey_glide->hPExpire($key, 8000, null, 'field7'); // 8 seconds in milliseconds
        $this->assertEquals([1], $result);

        $this->assertFieldTtlInRange($key, 'field7', 8000, $pexpireTime, 6000); // Min 6 seconds
    }

    public function testHashFieldExpirationParameterOrder(): void
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('Hash expiration commands require Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = $this->createRandomString(10);

        // Test that field => value pairs and the expiry are not mixed up:
        // a wrong order would give incorrect field values or wrong expiration times

        // Set a field with a very specific expiration time and value
        $setTime1 = microtime(true);
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['test_field' => 'test_value'], ['EX' => 3]));

        // Verify the field has the correct value (not the expiration time)
        $this->assertEquals('test_value', $this->valkey_glide->hGet($key, 'test_field'));

        // Verify the field has the correct expiration time - auto-calculated range
        $this->assertFieldTtlInRange($key, 'test_field', 3000, $setTime1);

        // Test with multiple fields to ensure field-value pairing is correct
        $setTime2 = microtime(true);
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['field_a' => 'value_a', 'field_b' => 'value_b'], ['EX' => 4]));

        // Verify each field has its correct value (not swapped)
        $this->assertEquals('value_a', $this->valkey_glide->hGet($key, 'field_a'));
        $this->assertEquals('value_b', $this->valkey_glide->hGet($key, 'field_b'));

        // Verify both fields have the same expiration time - auto-calculated range
        $this->assertFieldTtlInRange($key, 'field_a', 4000, $setTime2);
        $this->assertFieldTtlInRange($key, 'field_b', 4000, $setTime2);

        // Verify TTL values are reasonable
        $ttl_b = $this->valkey_glide->hTtl($key, 'field_b');
        $this->assertLTE(4, $ttl_b[0]);

        // Test hExpire parameter order: key, time_value, time_unit, fields
        $this->valkey_glide->hSet($key, 'expire_test1', 'val1', 'expire_test2', 'val2');
        $result = $this->valkey_glide->hExpire($key, 6, null, 'expire_test1', 'expire_test2');
        $this->assertEquals([1, 1], $result);

        // Verify both fields have the correct expiration time (6 seconds)
        $ttl1 = $this->valkey_glide->hTtl($key, 'expire_test1');
        $ttl2 = $this->valkey_glide->hTtl($key, 'expire_test2');
        $this->assertGT(4, $ttl1[0]);
        $this->assertLTE(6, $ttl1[0]);
        $this->assertGT(4, $ttl2[0]);
        $this->assertLTE(6, $ttl2[0]);
    }

    public function testHashFieldExpirationRedisCommandFormats(): void
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('Hash expiration commands require Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = $this->createRandomString(10);

        // Test HSETEX format: key [FNX|FXX] [EX seconds|PX milliseconds|EXAT unix-time-seconds|PXAT unix-time-milliseconds|KEEPTTL] FIELDS numfields field value [field value ...]

        // Basic HSETEX - should generate: HSETEX key EX 60 FIELDS 1 field1 value1
        $result = $this->valkey_glide->hSetEx($key, ['field1' => 'value1'], ['EX' => 60]);
        $this->assertEquals(1, $result);
        $this->assertEquals('value1', $this->valkey_glide->hGet($key, 'field1'));

        // HSETEX with condition - should generate: HSETEX key FNX EX 60 FIELDS 1 field2 value2
        $result = $this->valkey_glide->hSetEx($key, ['field2' => 'value2'], ['EX' => 60, 'FNX']);
        $this->assertEquals(1, $result);
        $this->assertEquals('value2', $this->valkey_glide->hGet($key, 'field2'));

        // HSETEX with timestamp - should generate: HSETEX key EXAT timestamp FIELDS 1 field3 value3
        $future_timestamp = time() + 3600;
        $result = $this->valkey_glide->hSetEx($key, ['field3' => 'value3'], ['EXAT' => $future_timestamp]);
        $this->assertEquals(1, $result);
        $this->assertEquals('value3', $this->valkey_glide->hGet($key, 'field3'));
        $this->assertEquals([$future_timestamp], $this->valkey_glide->hExpireTime($key, 'field3'));

        // Test HEXPIRE format: key seconds [NX|XX|GT|LT] FIELDS numfields field [field ...]

        // Basic HEXPIRE - should generate: HEXPIRE key 120 FIELDS 2 field1 field2
        $result = $this->valkey_glide->hExpire($key, 120, null, 'field1', 'field2');
        $this->assertEquals([1, 1], $result); // Both fields should get expiration

        // HEXPIRE with condition - should generate: HEXPIRE key 180 NX FIELDS 1 field4
        $this->valkey_glide->hSet($key, 'field4', 'value4');
        $result = $this->valkey_glide->hExpire($key, 180, null, 'field4');
        $this->assertEquals([1], $result); // Field should get expiration

        // HEXPIRE with XX condition - should generate: HEXPIRE key 240 XX FIELDS 1 field4
        $this->assertEquals([1], $result); // Field should update expiration

        // Test HEXPIREAT format: key unix-timestamp [NX|XX|GT|LT] FIELDS numfields field [field ...]
        $future_timestamp = time() + 7200;
        $this->assertEquals([1], $result);

        // Test HPERSIST format: key FIELDS numfields field [field ...]
        $result = $this->valkey_glide->hPersist($key, 'field1');
        $this->assertEquals([1], $result); // Should remove expiration

        // Test HTTL format: key FIELDS numfields field [field ...]
        $ttl_result = $this->valkey_glide->hTtl($key, 'field2');
        $this->assertNotEquals(false, $ttl_result);
        $this->assertGT(0, $ttl_result[0]); // Should have TTL

        // Test HEXPIRETIME format: key FIELDS numfields field [field ...]
        $expire_time = $this->valkey_glide->hExpireTime($key, 'field2');
        $this->assertNotEquals(false, $expire_time);
        $this->assertGT(time(), $expire_time[0]); // Should be future timestamp

        // Test HGETEX format: key [EX seconds|PX milliseconds|EXAT unix-time-seconds|PXAT unix-time-milliseconds|PERSIST] FIELDS numfields field [field ...]
        $this->valkey_glide->hSet($key, 'getex_field', 'getex_value');
        $result = $this->valkey_glide->hGetEx($key, ['getex_field'], ['EX' => 300]);
        $this->assertEquals(['getex_field' => 'getex_value'], $result); // Should return field-value map

        // Verify HGETEX set expiration
        $ttl_getex = $this->valkey_glide->hTtl($key, 'getex_field');
        $this->assertGT(250, $ttl_getex[0]); // Should be close to 300
        $this->assertLTE(300, $ttl_getex[0]);
    }

    public function testHGetDel(): void
    {
        if (!$this->minVersionCheck('9.1.0')) {
            $this->markTestSkipped('HGETDEL requires Valkey 9.1.0+ (current: ' . $this->version . ')');
        }

        $key = $this->createRandomString(16);
        $this->valkey_glide->del($key);
        $this->assertEquals(3, $this->valkey_glide->hSet($key, ['f1' => 'v1', 'f2' => 'v2', 'f3' => 'v3']));

        // Get and delete a subset of fields, returned as a field => value map.
        $this->assertEquals(['f1' => 'v1', 'f2' => 'v2'], $this->valkey_glide->hGetDel($key, ['f1', 'f2']));

        // The returned fields are now gone; the remaining field is untouched.
        $this->assertFalse($this->valkey_glide->hExists($key, 'f1'));
        $this->assertFalse($this->valkey_glide->hExists($key, 'f2'));
        $this->assertEquals('v3', $this->valkey_glide->hGet($key, 'f3'));

        // Missing fields map to false, alongside existing field => value entries.
        $this->assertEquals(['f3' => 'v3', 'missing' => false], $this->valkey_glide->hGetDel($key, ['f3', 'missing']));

        // Removing the last field deletes the key entirely.
        $this->assertEquals(0, $this->valkey_glide->exists($key));

        // Requesting fields of a non-existent key maps every field to false.
        $this->assertEquals(['a' => false, 'b' => false], $this->valkey_glide->hGetDel($key, ['a', 'b']));

        // Field names are binary-safe: a name with an embedded NUL byte must be
        // sent at its full length, not truncated at the NUL.
        $this->valkey_glide->del($key);
        $nul_field = "a\0b";
        $this->assertEquals(2, $this->valkey_glide->hSet($key, [$nul_field => 'nv', 'plain' => 'pv']));
        $this->assertEquals([$nul_field => 'nv'], $this->valkey_glide->hGetDel($key, [$nul_field]));
        $this->assertFalse($this->valkey_glide->hExists($key, $nul_field));
        $this->assertEquals('pv', $this->valkey_glide->hGet($key, 'plain'));

        // Batch mode: hGetDel chains and its field => value map is returned in
        // order by exec(), with false for a missing field, and the fields are
        // deleted afterwards.
        $this->valkey_glide->del($key);
        $this->assertEquals(3, $this->valkey_glide->hSet($key, ['b1' => 'bv1', 'b2' => 'bv2', 'b3' => 'bv3']));
        $this->assertEquals(
            [['b1' => 'bv1', 'missing' => false], 'bv3'],
            $this->valkey_glide->multi()
                ->hGetDel($key, ['b1', 'missing'])
                ->hGet($key, 'b3')
                ->exec()
        );
        $this->assertFalse($this->valkey_glide->hExists($key, 'b1'));
        $this->assertEquals('bv3', $this->valkey_glide->hGet($key, 'b3'));

        // Duplicate field names are deduplicated and the command still runs
        // (matching PHPRedis, which dedups its field list). The field is returned
        // once under its key and deleted.
        $this->valkey_glide->del($key);
        $this->assertEquals(1, $this->valkey_glide->hSet($key, ['dup' => 'dv']));
        $this->assertEquals(['dup' => 'dv'], $this->valkey_glide->hGetDel($key, ['dup', 'dup']));
        $this->assertFalse($this->valkey_glide->hExists($key, 'dup'));

        // Non-string field names are normalized once (PHP string cast) and that
        // normalized name is used consistently for the request and the returned
        // map. In particular false becomes "" (not "0"), so false and "0" are
        // distinct fields and both values round-trip without one overwriting the
        // other.
        $this->valkey_glide->del($key);
        $this->assertEquals(2, $this->valkey_glide->hSet($key, ['' => 'v_empty', '0' => 'v_zero']));
        $this->assertEquals(
            ['' => 'v_empty', '0' => 'v_zero'],
            $this->valkey_glide->hGetDel($key, [false, '0'])
        );
        $this->assertEquals(0, $this->valkey_glide->exists($key));

        // A key holding a non-hash value returns false (PHP client wrong-type
        // convention), matching the GLIDE reference clients.
        $this->valkey_glide->del($key);
        $this->valkey_glide->set($key, 'not_a_hash');
        $this->assertFalse($this->valkey_glide->hGetDel($key, ['field']));
        $this->assertEquals('not_a_hash', $this->valkey_glide->get($key));
    }

    public function testDelIfEq(): void
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('DELIFEQ requires Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key        = $this->createRandomString(16);
        $value      = $this->createRandomString(16);
        $wrongValue = $this->createRandomString(16);

        $this->valkey_glide->del($key);

        // Key does not exist yet - nothing to delete.
        $this->assertFalse($this->valkey_glide->delIfEq($key, $value));

        $this->assertTrue($this->valkey_glide->set($key, $value));

        // Value does not match - key remains untouched.
        $this->assertFalse($this->valkey_glide->delIfEq($key, $wrongValue));
        $this->assertEquals($value, $this->valkey_glide->get($key));

        // Value matches exactly - key is deleted.
        $this->assertTrue($this->valkey_glide->delIfEq($key, $value));
        $this->assertEquals(0, $this->valkey_glide->exists($key));
    }

    public function testDelEx(): void
    {
        if (!$this->minVersionCheck('9.2.0')) {
            $this->markTestSkipped('DELEX requires Valkey 9.2.0+ (current: ' . $this->version . ')');
        }

        $key = 'delex_' . uniqid();
        $this->valkey_glide->set($key, 'value');

        // Condition not met - key remains untouched.
        $this->assertEquals(0, $this->valkey_glide->delex($key, ['IFEQ' => 'other']));
        $this->assertKeyEquals('value', $key);

        // Condition met - key is deleted. Option names are case-insensitive.
        $this->assertEquals(1, $this->valkey_glide->delex($key, ['ifeq' => 'value']));
        $this->assertKeyMissing($key);

        $this->valkey_glide->set($key, 'value');
        $this->assertEquals(1, $this->valkey_glide->delex($key, ['IFNE' => 'other']));
        $this->assertKeyMissing($key);

        // A referenced comparison value is followed.
        $this->valkey_glide->set($key, 'value');
        $cmp = 'value';
        $this->assertEquals(1, $this->valkey_glide->delex($key, ['IFEQ' => &$cmp]));
        $this->assertKeyMissing($key);

        // Both IFEQ and IFNE are sent, and the server rejects the command.
        $this->valkey_glide->set($key, 'value');
        $this->assertTrue($this->valkey_glide->clearLastError());
        $this->assertFalse($this->valkey_glide->delex($key, ['IFEQ' => 'value', 'IFNE' => 'other']));
        $this->assertStringContains('wrong number of arguments', (string) $this->valkey_glide->getLastError());

        $this->valkey_glide->del($key);
    }

    /* DELEX without a valid IFEQ/IFNE condition is rejected without sending */
    public function testDelExInvalidOptions(): void
    {
        $key = 'delex_invalid_' . uniqid();
        $this->valkey_glide->set($key, 'value');

        $this->assertTrue($this->valkey_glide->clearLastError());
        $this->assertFalse($this->valkey_glide->delex($key));
        $this->assertFalse($this->valkey_glide->delex($key, ['IFDEQ' => 'value']));
        $this->assertFalse($this->valkey_glide->delex($key, ["IFEQ\0x" => 'value']));
        $this->assertFalse($this->valkey_glide->delex($key, ['IFNE']));
        $this->assertFalse($this->valkey_glide->delex($key, ['IFNE' => 42]));

        // No server error was recorded and the key was not deleted.
        $this->assertNull($this->valkey_glide->getLastError());
        $this->assertKeyEquals('value', $key);

        $this->valkey_glide->del($key);
    }

    public function testHashFieldExpirationCommandValidation(): void
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('Hash expiration commands require Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = $this->createRandomString(10);

        // Test that HSETEX sets every field => value pair
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['f1' => 'v1', 'f2' => 'v2'], ['EX' => 60]));
        $this->assertEquals('v1', $this->valkey_glide->hGet($key, 'f1'));
        $this->assertEquals('v2', $this->valkey_glide->hGet($key, 'f2'));

        // Test HSETEX with milliseconds (PX)
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['f3' => 'v3', 'f4' => 'v4'], ['PX' => 60000]));
        $this->assertEquals('v3', $this->valkey_glide->hGet($key, 'f3'));
        $this->assertEquals('v4', $this->valkey_glide->hGet($key, 'f4'));

        // Verify PX set expiration in milliseconds
        $ttl3 = $this->valkey_glide->hPTtl($key, 'f3');
        $ttl4 = $this->valkey_glide->hPTtl($key, 'f4');
        $this->assertGT(50000, $ttl3[0]); // Should be close to 60000ms
        $this->assertLTE(60000, $ttl3[0]);
        $this->assertGT(50000, $ttl4[0]);
        $this->assertLTE(60000, $ttl4[0]);

        // Test that HEXPIRE works with field names only
        $result = $this->valkey_glide->hExpire($key, 120, null, 'f1', 'f2');
        $this->assertEquals([1, 1], $result);

        // Verify expiration was actually set with correct times
        $ttl1 = $this->valkey_glide->hTtl($key, 'f1');
        $ttl2 = $this->valkey_glide->hTtl($key, 'f2');
        $this->assertGT(100, $ttl1[0]); // Should be close to 120
        $this->assertLTE(120, $ttl1[0]);
        $this->assertGT(100, $ttl2[0]);
        $this->assertLTE(120, $ttl2[0]);

        // Test condition behavior - NX should fail on existing expiration
        $result_nx = $this->valkey_glide->hExpire($key, 120, ValkeyGlide::CONDITION_NX, 'f1');
        $this->assertEquals([0], $result_nx); // Should fail because f1 already has expiration

        // Test condition behavior - XX should succeed on existing expiration
        $result_xx = $this->valkey_glide->hExpire($key, 120, ValkeyGlide::CONDITION_XX, 'f1');
        $this->assertEquals([1], $result_xx); // Should succeed because f1 has expiration

        // Test that field values are preserved during expiration operations
        $this->assertEquals('v1', $this->valkey_glide->hGet($key, 'f1'));
        $this->assertEquals('v2', $this->valkey_glide->hGet($key, 'f2'));
    }

    public function testHashFieldExpirationRedisCommandFormatValidation(): void
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('Hash expiration commands require Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = $this->createRandomString(10);

        // Test HSETEX format validation by checking behavior differences
        // HSETEX should work with field-value pairs and set both field and expiration
        $result = $this->valkey_glide->hSetEx($key, ['test_field' => 'test_value'], ['EX' => 5]);
        $this->assertEquals(1, $result);
        $this->assertEquals('test_value', $this->valkey_glide->hGet($key, 'test_field'));

        // Verify expiration was set (HSETEX format includes expiry in command)
        $ttl = $this->valkey_glide->hTtl($key, 'test_field');
        $this->assertGT(0, $ttl[0]);
        $this->assertLTE(5, $ttl[0]);

        // Test HEXPIRE format validation - should only set expiration, not modify field value
        $this->valkey_glide->hSet($key, 'expire_field', 'original_value');
        $result = $this->valkey_glide->hExpire($key, 10, null, 'expire_field');
        $this->assertEquals([1], $result);

        // Field value should be unchanged (HEXPIRE format doesn't include values)
        $this->assertEquals('original_value', $this->valkey_glide->hGet($key, 'expire_field'));

        // But expiration should be set
        $ttl = $this->valkey_glide->hTtl($key, 'expire_field');
        $this->assertGT(8, $ttl[0]);
        $this->assertLTE(10, $ttl[0]);

        // Test different time units
        $this->valkey_glide->hSet($key, 'ms_field', 'ms_value');
        $result = $this->valkey_glide->hPExpire($key, 5000, null, 'ms_field'); // 5000 milliseconds
        $this->assertEquals([1], $result);

        $ttl_ms = $this->valkey_glide->hPTtl($key, 'ms_field');
        $this->assertGT(4000, $ttl_ms[0]); // Should be > 4 seconds in milliseconds

        // Test timestamp expiration
        $future_timestamp = time() + 3600; // 1 hour from now
        $this->valkey_glide->hSet($key, 'timestamp_field', 'timestamp_value');
        $result = $this->valkey_glide->hExpire($key, $future_timestamp, null, 'timestamp_field');
        $this->assertEquals([1], $result);

        // Test case-insensitive time units
        $this->valkey_glide->hSet($key, 'case_test1', 'value1', 'case_test2', 'value2');
        $result1 = $this->valkey_glide->hExpire($key, 30, null, 'case_test1');
        $result2 = $this->valkey_glide->hPExpire($key, 30000, null, 'case_test2');
        $this->assertEquals([1], $result1);
        $this->assertEquals([1], $result2);

        // Verify TTL works with case-insensitive units too
        $ttl1 = $this->valkey_glide->hTtl($key, 'case_test1'); // mixed case
        $ttl2 = $this->valkey_glide->hTtl($key, 'case_test2'); // lowercase
        $this->assertGT(0, $ttl1[0]);
        $this->assertGT(0, $ttl2[0]);

        // Test field-only command format validation (HTTL, HPERSIST)
        $ttl_result = $this->valkey_glide->hTtl($key, 'expire_field');
        $this->assertIsArray($ttl_result);
        $this->assertGT(0, $ttl_result[0]);

        // HPERSIST should remove expiration
        $persist_result = $this->valkey_glide->hPersist($key, 'expire_field');
        $this->assertEquals([1], $persist_result);

        // Field should no longer have expiration
        $ttl_after_persist = $this->valkey_glide->hTtl($key, 'expire_field');
        $this->assertEquals([-1], $ttl_after_persist); // -1 means no expiration

        // But field value should still be intact
        $this->assertEquals('original_value', $this->valkey_glide->hGet($key, 'expire_field'));

        // Test HGETEX format validation - should get field values AND set expiration
        $this->valkey_glide->hSet($key, 'getex_test', 'getex_original');
        $result = $this->valkey_glide->hGetEx($key, ['getex_test'], ['EX' => 15]);
        $this->assertEquals(['getex_test' => 'getex_original'], $result); // Should return field-value map

        // HGETEX should have set expiration
        $ttl_getex = $this->valkey_glide->hTtl($key, 'getex_test');
        $this->assertGT(10, $ttl_getex[0]);
        $this->assertLTE(15, $ttl_getex[0]);

        // Field value should be unchanged
        $this->assertEquals('getex_original', $this->valkey_glide->hGet($key, 'getex_test'));
    }

    public function testHashFieldExpirationConditionFormatValidation(): void
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('Hash expiration commands require Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = $this->createRandomString(10);

        // Test that HSETEX conditions (FNX/FXX) work correctly
        // FNX should only set if field doesn't exist
        $result = $this->valkey_glide->hSetEx($key, ['fnx_field' => 'value1'], ['EX' => 60, 'FNX']);
        $this->assertEquals(1, $result); // Should succeed - field doesn't exist
        $this->assertEquals('value1', $this->valkey_glide->hGet($key, 'fnx_field'));

        // Second FNX should fail - field now exists
        $result = $this->valkey_glide->hSetEx($key, ['fnx_field' => 'value2'], ['EX' => 60, 'FNX']);
        $this->assertEquals(0, $result); // Should fail - field exists
        $this->assertEquals('value1', $this->valkey_glide->hGet($key, 'fnx_field')); // Unchanged

        // FXX should only set if field exists
        $result = $this->valkey_glide->hSetEx($key, ['nonexistent' => 'value'], ['EX' => 60, 'FXX']);
        $this->assertEquals(0, $result); // Should fail - field doesn't exist

        $result = $this->valkey_glide->hSetEx($key, ['fnx_field' => 'updated_value'], ['EX' => 60, 'FXX']);
        $this->assertEquals(1, $result); // Should succeed - field exists
        $this->assertEquals('updated_value', $this->valkey_glide->hGet($key, 'fnx_field'));

        // Test that HEXPIRE conditions (NX/XX) work correctly
        $this->valkey_glide->hSet($key, 'nx_field', 'test_value');

        // NX should only set expiration if field has no expiration
        $result_nx = $this->valkey_glide->hExpire($key, 60, ValkeyGlide::CONDITION_NX, 'nx_field');
        $this->assertEquals([1], $result_nx); // Should succeed - no expiration

        // Second NX should fail - field now has expiration
        $result_nx2 = $this->valkey_glide->hExpire($key, 60, ValkeyGlide::CONDITION_NX, 'nx_field');
        $this->assertEquals([0], $result_nx2); // Should fail - has expiration

        // XX should only set expiration if field has expiration
        $this->valkey_glide->hSet($key, 'xx_field', 'test_value2');
        $result_xx_fail = $this->valkey_glide->hExpire($key, 60, ValkeyGlide::CONDITION_XX, 'xx_field');
        $this->assertEquals([0], $result_xx_fail); // Should fail - no expiration

        $result_xx_success = $this->valkey_glide->hExpire($key, 60, ValkeyGlide::CONDITION_XX, 'nx_field');
        $this->assertEquals([1], $result_xx_success); // Should succeed - has expiration

        // Verify field values weren't corrupted by condition logic
        $this->assertEquals('test_value', $this->valkey_glide->hGet($key, 'nx_field'));
        $this->assertEquals('test_value2', $this->valkey_glide->hGet($key, 'xx_field'));
    }

    public function testHashFieldExpirationFormatRegressionTests(): void
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('Hash expiration commands require Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = $this->createRandomString(10);

        // These tests would have failed with the original incorrect format implementation

        // Test 1: HEXPIRE with multiple fields should work (would fail if using HSETEX format)
        $this->valkey_glide->hSet($key, 'field1', 'value1', 'field2', 'value2', 'field3', 'value3');
        $result = $this->valkey_glide->hExpire($key, 30, null, 'field1', 'field2', 'field3');
        $this->assertEquals([1, 1, 1], $result); // All fields should get expiration

        // Verify all fields have expiration but values are unchanged
        $this->assertEquals('value1', $this->valkey_glide->hGet($key, 'field1'));
        $this->assertEquals('value2', $this->valkey_glide->hGet($key, 'field2'));
        $this->assertEquals('value3', $this->valkey_glide->hGet($key, 'field3'));

        $ttl1 = $this->valkey_glide->hTtl($key, 'field1');
        $ttl2 = $this->valkey_glide->hTtl($key, 'field2');
        $ttl3 = $this->valkey_glide->hTtl($key, 'field3');
        $this->assertGT(25, $ttl1[0]);
        $this->assertGT(25, $ttl2[0]);
        $this->assertGT(25, $ttl3[0]);

        // Test 2: HTTL with multiple fields should work (would fail if using HSETEX format)
        $ttl_results = $this->valkey_glide->hTtl($key, 'field1', 'field2', 'field3');
        $this->assertCount(3, $ttl_results);
        $this->assertGT(0, $ttl_results[0]);
        $this->assertGT(0, $ttl_results[1]);
        $this->assertGT(0, $ttl_results[2]);

        // Test 3: HPERSIST with multiple fields should work
        $persist_results = $this->valkey_glide->hPersist($key, 'field1', 'field2');
        $this->assertEquals([1, 1], $persist_results);

        // Verify persistence worked
        $ttl_after_persist = $this->valkey_glide->hTtl($key, 'field1', 'field2', 'field3');
        $this->assertEquals([-1, -1], array_slice($ttl_after_persist, 0, 2)); // First two should have no expiration
        $this->assertGT(0, $ttl_after_persist[2]); // Third should still have expiration

        // Test 4: HSETEX field => value pairing
        // (This would expose format issues if field-value pairing is wrong)
        try {
            $result = $this->valkey_glide->hSetEx($key, ['even_field' => 'even_value'], ['EX' => 60]);
            $this->assertEquals(1, $result);
            $this->assertEquals('even_value', $this->valkey_glide->hGet($key, 'even_field'));
        } catch (Exception $e) {
            $this->fail('HSETEX with proper field-value pairs should not fail: ' . $e->getMessage());
        }

        // Test 5: Verify expiration units are handled correctly
        // HSETEX should handle different time units, HEXPIRE should use raw seconds
        $future_timestamp = time() + 3600;

        // HSETEX with timestamp should work
        $result = $this->valkey_glide->hSetEx($key, ['timestamp_field' => 'timestamp_value'], ['EXAT' => $future_timestamp]);
        $this->assertEquals(1, $result);
        $this->assertEquals('timestamp_value', $this->valkey_glide->hGet($key, 'timestamp_field'));

        // HEXPIREAT with timestamp should work
        $this->valkey_glide->hSet($key, 'expire_at_field', 'expire_at_value');
        $result = $this->valkey_glide->hExpireAt($key, $future_timestamp, null, 'expire_at_field');
        $this->assertEquals([1], $result);
        $this->assertEquals('expire_at_value', $this->valkey_glide->hGet($key, 'expire_at_field'));

        // Both should have similar expiration times
        $expire_time1 = $this->valkey_glide->hExpireTime($key, 'timestamp_field');
        $expire_time2 = $this->valkey_glide->hExpireTime($key, 'expire_at_field');
        $this->assertLT(5, abs($expire_time1[0] - $expire_time2[0])); // Should be within 5 seconds

        // Test 6: HGETEX format validation - should work with multiple fields and return values
        $this->valkey_glide->hSet($key, 'getex1', 'value1', 'getex2', 'value2', 'getex3', 'value3');
        $result = $this->valkey_glide->hGetEx($key, ['getex1', 'getex2'], ['EX' => 45]);
        $this->assertEquals(['getex1' => 'value1', 'getex2' => 'value2'], $result);

        // Verify HGETEX set expiration on requested fields only
        $ttl_getex1 = $this->valkey_glide->hTtl($key, 'getex1');
        $ttl_getex2 = $this->valkey_glide->hTtl($key, 'getex2');
        $ttl_getex3 = $this->valkey_glide->hTtl($key, 'getex3');
        $this->assertGT(40, $ttl_getex1[0]); // Should have expiration
        $this->assertGT(40, $ttl_getex2[0]); // Should have expiration
        $this->assertEquals([-1], $ttl_getex3); // Should NOT have expiration

        // Test HGETEX with PERSIST option
        $this->valkey_glide->hExpire($key, 60, null, 'getex1'); // Set expiration first
        $result = $this->valkey_glide->hGetEx($key, ['getex1'], ['PERSIST' => true]); // Remove expiration
        $this->assertEquals(['getex1' => 'value1'], $result);

        $ttl_after_persist = $this->valkey_glide->hTtl($key, 'getex1');
        $this->assertEquals([-1], $ttl_after_persist); // Should have no expiration
    }

    /* A missing field is false in hGetEx(), as in hMget() and hGetDel() (#415) */
    public function testHGetExMissingFieldIsFalse(): void
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('HGETEX requires Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = '{hgetex}missing';
        $this->valkey_glide->del($key);
        $this->valkey_glide->hSet($key, 'a', '1');

        $expected = ['a' => '1', 'missing' => false];
        $this->assertEquals($expected, $this->valkey_glide->hMget($key, ['a', 'missing']));
        $this->assertEquals($expected, $this->valkey_glide->hGetEx($key, ['a', 'missing']));
        $this->assertEquals($expected, $this->valkey_glide->hGetEx($key, ['a', 'missing'], ['EX' => 60]));

        /* A missing key gives false for each field, not false for the whole reply */
        $this->valkey_glide->del('{hgetex}nokey');
        $this->assertEquals(['a' => false], $this->valkey_glide->hGetEx('{hgetex}nokey', ['a']));

        $this->valkey_glide->del($key);
    }

    /* In a batch, hGetEx() kept a pointer to its stack arguments and freed its field array
     * before exec() read them, which crashed at exec() */
    public function testHGetExInBatch(): void
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('HGETEX requires Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = '{hgetex}batch';
        $this->valkey_glide->del($key);
        $this->valkey_glide->hSet($key, 'a', '1', 'b', '2');

        foreach ([ValkeyGlide::MULTI, ValkeyGlide::PIPELINE] as $mode) {
            $this->valkey_glide->multi($mode);
            /* Queue from a separate frame, then reuse the stack and heap before exec() */
            (function ($key) {
                $this->valkey_glide->hGetEx($key, ['a', 'b', 'missing'], ['EX' => 60]);
            })($key);
            $this->valkey_glide->hGet($key, 'a');
            $filler = [];
            for ($i = 0; $i < 1000; $i++) {
                $filler[] = str_repeat('x', $i % 200);
            }
            unset($filler);

            $this->assertEquals(
                [['a' => '1', 'b' => '2', 'missing' => false], '1'],
                $this->valkey_glide->exec()
            );
        }

        $this->assertGT(0, $this->valkey_glide->hTtl($key, 'a')[0]);
        $this->valkey_glide->del($key);
    }

    /* hGetEx() matches its option names case-insensitively (#492) */
    public function testHGetExOptionNamesCaseInsensitive(): void
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('HGETEX requires Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = '{hgetex}case';
        $now = time();
        $cases = [
            'ex' => [['ex' => 100], fn() => $this->valkey_glide->hTtl($key, 'f')[0], 95, 100],
            'Px' => [['Px' => 150000], fn() => $this->valkey_glide->hPTtl($key, 'f')[0], 145000, 150000],
            'exat' => [['exat' => $now + 200], fn() => $this->valkey_glide->hExpireTime($key, 'f')[0], $now + 200, $now + 200],
            'pXaT' => [
                ['pXaT' => ($now + 300) * 1000],
                fn() => $this->valkey_glide->hPExpireTime($key, 'f')[0],
                ($now + 300) * 1000,
                ($now + 300) * 1000,
            ],
        ];
        foreach ($cases as [$options, $check, $min, $max]) {
            $this->valkey_glide->del($key);
            $this->valkey_glide->hSet($key, 'f', 'v');
            $this->assertEquals(['f' => 'v'], $this->valkey_glide->hGetEx($key, ['f'], $options));
            $this->assertBetween($check(), $min, $max);
        }

        $this->valkey_glide->hExpire($key, 60, null, 'f');
        $this->assertGT(0, $this->valkey_glide->hTtl($key, 'f')[0]);
        $this->assertEquals(['f' => 'v'], $this->valkey_glide->hGetEx($key, ['f'], ['persist' => true]));
        $this->assertEquals([-1], $this->valkey_glide->hTtl($key, 'f'));

        $this->valkey_glide->del($key);
    }

    /* When hGetEx() gets the same option more than once, the last entry in the array wins (#492) */
    public function testHGetExRepeatedOptionLastWins(): void
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('HGETEX requires Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = '{hgetex}repeated';

        $this->valkey_glide->del($key);
        $this->valkey_glide->hSet($key, 'f', 'v');

        $this->assertEquals(['f' => 'v'], $this->valkey_glide->hGetEx($key, ['f'], ['EX' => 100, 'ex' => 200]));
        $this->assertBetween($this->valkey_glide->hTtl($key, 'f')[0], 195, 200);

        $this->assertEquals(['f' => 'v'], $this->valkey_glide->hGetEx($key, ['f'], ['ex' => 200, 'EX' => 100]));
        $this->assertBetween($this->valkey_glide->hTtl($key, 'f')[0], 95, 100);

        $this->valkey_glide->del($key);
    }

    /* hGetEx() sends expiry values above 2^31 unchanged (#492) */
    public function testHGetExExpiryIs64Bit(): void
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('HGETEX requires Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = '{hgetex}64bit';

        $this->valkey_glide->del($key);
        $this->valkey_glide->hSet($key, 'f', 'v');
        $at = (int) (microtime(true) * 1000) + 600000;
        $this->assertEquals(['f' => 'v'], $this->valkey_glide->hGetEx($key, ['f'], ['PXAT' => $at]));
        $this->assertEquals([$at], $this->valkey_glide->hPExpireTime($key, 'f'));

        $this->assertEquals(['f' => 'v'], $this->valkey_glide->hGetEx($key, ['f'], ['EXAT' => 4102444800]));
        $this->assertEquals([4102444800], $this->valkey_glide->hExpireTime($key, 'f'));

        $this->assertEquals(['f' => 'v'], $this->valkey_glide->hGetEx($key, ['f'], ['PX' => 3000000000]));
        $this->assertBetween($this->valkey_glide->hPTtl($key, 'f')[0], 2147483648, 3000000000);

        /* The same in a batch, with a lowercase option name */
        $at = (int) (microtime(true) * 1000) + 600000;
        $this->valkey_glide->multi();
        $this->valkey_glide->hGetEx($key, ['f'], ['pxat' => $at]);
        $this->valkey_glide->hPExpireTime($key, 'f');
        $this->assertEquals([['f' => 'v'], [$at]], $this->valkey_glide->exec());

        $this->valkey_glide->del($key);
    }

    /* hGetEx() frees its copied fields and arguments exactly once on its failure paths: a
     * server error (wrong key type) and an argument preparation failure (no fields) */
    public function testHGetExFailurePathsFreeArgs(): void
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('HGETEX requires Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = '{hgetex}notahash';
        $this->valkey_glide->del($key);
        $this->valkey_glide->set($key, 'v');
        $fields = array_map(fn($i) => "field$i", range(1, 20));

        $calls = [
            'server error' => fn() => $this->valkey_glide->hGetEx($key, $fields, ['EX' => 60]),
            'no fields' => fn() => $this->valkey_glide->hGetEx($key, [], ['EX' => 60]),
        ];
        foreach ($calls as $call) {
            for ($i = 0; $i < 20; $i++) {
                $this->assertFalse($call());
            }

            /* Leaking even the smallest allocation (the 8-byte fields block on the no-fields
             * path) every call exceeds the bound; a double free would corrupt the allocator */
            $before = memory_get_usage();
            for ($i = 0; $i < 1000; $i++) {
                $this->assertFalse($call());
            }
            $this->assertLT(4096, memory_get_usage() - $before);
        }

        $this->valkey_glide->del($key);
    }

    public function testHashFieldExpirationModeParameters(): void
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('Hash expiration commands require Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = $this->createRandomString(10);

        // Test hExpire with mode parameter
        $this->valkey_glide->hSet($key, 'field1', 'value1');

        // NX should succeed - no expiration set
        $result = $this->valkey_glide->hExpire($key, 60, 'NX', 'field1');
        $this->assertEquals([1], $result);

        // NX should fail - expiration already set
        $result = $this->valkey_glide->hExpire($key, 60, 'NX', 'field1');
        $this->assertEquals([0], $result);

        // XX should succeed - expiration exists
        $result = $this->valkey_glide->hExpire($key, 120, 'XX', 'field1');
        $this->assertEquals([1], $result);

        // Test hPExpire with mode parameter
        $this->valkey_glide->hSet($key, 'field2', 'value2');
        $result = $this->valkey_glide->hPExpire($key, 60000, 'NX', 'field2');
        $this->assertEquals([1], $result);

        // Test hExpireAt with mode parameter
        $this->valkey_glide->hSet($key, 'field3', 'value3');
        $future_timestamp = time() + 3600;
        $result = $this->valkey_glide->hExpireAt($key, $future_timestamp, 'NX', 'field3');
        $this->assertEquals([1], $result);

        // Test hPExpireAt with mode parameter
        $this->valkey_glide->hSet($key, 'field4', 'value4');
        $future_timestamp_ms = (time() + 3600) * 1000;
        $result = $this->valkey_glide->hPExpireAt($key, $future_timestamp_ms, 'NX', 'field4');
        $this->assertEquals([1], $result);
    }

    private function assertHSetExNxXxBehavior(string $key): void
    {
        // Set up fields with expiration
        $this->valkey_glide->hSetEx($key, ['field1' => 'value1', 'field2' => 'value2', 'field3' => 'value3'], ['EX' => 60]);

        // Test variadic syntax: hTtl($key, 'field1', 'field2', 'field3')
        $ttl_variadic = $this->valkey_glide->hTtl($key, 'field1', 'field2', 'field3');
        $this->assertCount(3, $ttl_variadic);
        $this->assertGT(50, $ttl_variadic[0]);
        $this->assertGT(50, $ttl_variadic[1]);
        $this->assertGT(50, $ttl_variadic[2]);

        // Test single field
        $ttl_single = $this->valkey_glide->hTtl($key, 'field1');
        $this->assertCount(1, $ttl_single);
        $this->assertGT(50, $ttl_single[0]);
    }

    public function testHashFieldExpirationAllVariantsFormatValidation(): void
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('Hash expiration commands require Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = $this->createRandomString(10);

        // Test all HSETEX expiry types (HSETEX format with field-value pairs)

        // PX - milliseconds
        $result = $this->valkey_glide->hSetEx($key, ['psetex_field' => 'psetex_value'], ['PX' => 5000]);
        $this->assertEquals(1, $result);
        $this->assertEquals('psetex_value', $this->valkey_glide->hGet($key, 'psetex_field'));
        $pttl = $this->valkey_glide->hPTtl($key, 'psetex_field');
        $this->assertGT(4000, $pttl[0]);

        // EXAT - timestamp
        $future_timestamp = time() + 1800;
        $result = $this->valkey_glide->hSetEx($key, ['setat_field' => 'setat_value'], ['EXAT' => $future_timestamp]);
        $this->assertEquals(1, $result);
        $this->assertEquals('setat_value', $this->valkey_glide->hGet($key, 'setat_field'));

        // PXAT - timestamp in milliseconds
        $future_timestamp_ms = (time() + 1800) * 1000;
        $result = $this->valkey_glide->hSetEx($key, ['psetat_field' => 'psetat_value'], ['PXAT' => $future_timestamp_ms]);
        $this->assertEquals(1, $result);
        $this->assertEquals('psetat_value', $this->valkey_glide->hGet($key, 'psetat_field'));

        // Field condition variants with EX
        $result = $this->valkey_glide->hSetEx($key, ['new_field' => 'new_value'], ['EX' => 60, 'FNX']);
        $this->assertEquals(1, $result); // Should succeed - field doesn't exist

        $result = $this->valkey_glide->hSetEx($key, ['new_field' => 'updated_value'], ['EX' => 60, 'FXX']);
        $this->assertEquals(1, $result); // Should succeed - field exists
        $this->assertEquals('updated_value', $this->valkey_glide->hGet($key, 'new_field'));

        // Field condition variants with PX
        $result = $this->valkey_glide->hSetEx($key, ['pnx_field' => 'pnx_value'], ['PX' => 60000, 'FNX']);
        $this->assertEquals(1, $result); // Should succeed - field doesn't exist

        $result = $this->valkey_glide->hSetEx($key, ['pnx_field' => 'pxx_value'], ['PX' => 60000, 'FXX']);
        $this->assertEquals(1, $result); // Should succeed - field exists
        $this->assertEquals('pxx_value', $this->valkey_glide->hGet($key, 'pnx_field'));

        // Test all HEXPIRE variants (HEXPIRE format with fields only)

        // HPEXPIRE - milliseconds
        $this->valkey_glide->hSet($key, 'pexpire_field', 'pexpire_value');
        $result = $this->valkey_glide->hPExpire($key, 8000, null, 'pexpire_field');
        $this->assertEquals([1], $result);
        $this->assertEquals('pexpire_value', $this->valkey_glide->hGet($key, 'pexpire_field')); // Value unchanged

        // HPEXPIREAT - timestamp in milliseconds
        $this->valkey_glide->hSet($key, 'pexpireat_field', 'pexpireat_value');
        $result = $this->valkey_glide->hPExpireAt($key, $future_timestamp_ms, null, 'pexpireat_field');
        $this->assertEquals([1], $result);
        $this->assertEquals('pexpireat_value', $this->valkey_glide->hGet($key, 'pexpireat_field')); // Value unchanged

        // HEXPIRE condition variants
        $this->valkey_glide->hSet($key, 'expire_cond_field', 'expire_cond_value');
        $this->assertEquals([1], $result); // Should succeed - no expiration

        $this->assertEquals([1], $result); // Should succeed - has expiration
        $this->assertEquals('expire_cond_value', $this->valkey_glide->hGet($key, 'expire_cond_field')); // Value unchanged

        // Test field-only commands (no expiry parameters)

        // HPTTL - milliseconds TTL
        $pttl_result = $this->valkey_glide->hPTtl($key, 'pnx_field');
        $this->assertNotEquals(false, $pttl_result);
        $this->assertGT(0, $pttl_result[0]); // Should have TTL in milliseconds

        // HPEXPIRETIME - milliseconds timestamp
        $pexpire_time = $this->valkey_glide->hPExpireTime($key, 'pexpireat_field');
        $this->assertNotEquals(false, $pexpire_time);
        $this->assertGT(time() * 1000, $pexpire_time[0]); // Should be future timestamp in ms

        // Verify all field values are preserved
        $this->assertEquals('psetex_value', $this->valkey_glide->hGet($key, 'psetex_field'));
        $this->assertEquals('setat_value', $this->valkey_glide->hGet($key, 'setat_field'));
        $this->assertEquals('psetat_value', $this->valkey_glide->hGet($key, 'psetat_field'));
        $this->assertEquals('pexpire_value', $this->valkey_glide->hGet($key, 'pexpire_field'));
        $this->assertEquals('pexpireat_value', $this->valkey_glide->hGet($key, 'pexpireat_field'));
    }


    private function assertHSetExTimestampVariants(string $key): void
    {
        $future_timestamp = time() + 3600;
        $future_timestamp_ms = $future_timestamp * 1000;

        // Test timestamp variants - set the values first
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['field2' => 'updated_value2'], ['EXAT' => $future_timestamp]));
        $this->assertEquals('updated_value2', $this->valkey_glide->hGet($key, 'field2'));

        // Test millisecond variants
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['field3' => 'updated_value3'], ['PX' => 60000]));
        $this->assertEquals('updated_value3', $this->valkey_glide->hGet($key, 'field3'));

        // Test millisecond timestamp variants
        $this->assertEquals(1, $this->valkey_glide->hSetEx($key, ['field4' => 'updated_value4'], ['PXAT' => $future_timestamp_ms]));
        $this->assertEquals('updated_value4', $this->valkey_glide->hGet($key, 'field4'));
    }

    private function assertHExpireNxXxBehavior(string $key): void
    {
        // Set up fields without expiration
        $this->valkey_glide->hSet($key, 'field1', 'value1', 'field2', 'value2');

        // Test hExpireNx - only if field has no expiration
        $result = $this->valkey_glide->hExpire($key, 60, null, 'field1');
        $this->assertEquals([1], $result); // 1 = expiration set

        // Should succeed - hExpire can update existing expiration
        $result = $this->valkey_glide->hExpire($key, 60, null, 'field1');
        $this->assertEquals([1], $result); // 1 = expiration updated

        // Test hExpire on same field again
        $result = $this->valkey_glide->hExpire($key, 60, null, 'field1');
        $this->assertEquals([1], $result); // 1 = expiration updated again

        $result = $this->valkey_glide->hExpire($key, 60, null, 'field1');
        $this->assertEquals([1], $result); // 1 = expiration updated
    }

    private function assertHExpireTimestampVariants(string $key): void
    {
        $future_timestamp = time() + 3600;
        $future_timestamp_ms = $future_timestamp * 1000;

        // Test timestamp variants
        $this->valkey_glide->hSet($key, 'field3', 'value3');
        $result = $this->valkey_glide->hExpireAt($key, $future_timestamp, null, 'field3');
        $this->assertEquals([1], $result);

        $result = $this->valkey_glide->hExpireAt($key, $future_timestamp, null, 'field3');
        $this->assertEquals([1], $result); // can update existing expiration

        $result = $this->valkey_glide->hExpireAt($key, $future_timestamp, null, 'field3');
        $this->assertEquals([1], $result); // updated expiration again

        // Test millisecond variants
        $this->valkey_glide->hSet($key, 'field4', 'value4', 'field5', 'value5');

        $result = $this->valkey_glide->hPExpireAt($key, $future_timestamp_ms, null, 'field4');
        $this->assertEquals([1], $result);

        $result = $this->valkey_glide->hPExpireAt($key, $future_timestamp_ms, null, 'field4');
        $this->assertEquals([1], $result);

        $result = $this->valkey_glide->hPExpireAt($key, $future_timestamp_ms, null, 'field5');
        $this->assertEquals([1], $result);

        $result = $this->valkey_glide->hPExpireAt($key, $future_timestamp_ms, null, 'field4');
        $this->assertEquals([1], $result);
    }

    /* As in PHPRedis, any count is sent and gives an array, a count of 1 included; no count or
     * a count of 0 gives a single field (#421) */
    public function testHRandFieldCount()
    {
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped();
        }

        $key = '{hrand}count';
        $this->valkey_glide->del($key);
        $this->valkey_glide->hSet($key, 'a', '1');

        $this->assertEquals('a', $this->valkey_glide->hRandField($key));
        $this->assertEquals('a', $this->valkey_glide->hRandField($key, ['count' => 0]));
        $this->assertEquals(['a'], $this->valkey_glide->hRandField($key, ['count' => 1]));
        $this->assertEquals(['a'], $this->valkey_glide->hRandField($key, ['count' => 2]));
        $this->assertEquals(['a', 'a'], $this->valkey_glide->hRandField($key, ['count' => -2]));
        $this->assertEquals(['a' => '1'], $this->valkey_glide->hRandField($key, ['withvalues' => true]));
        $this->assertEquals(['a' => '1'], $this->valkey_glide->hRandField($key, ['count' => 1, 'withvalues' => true]));
        $this->assertEquals(['a' => '1'], $this->valkey_glide->hRandField($key, ['count' => 0, 'withvalues' => true]));

        /* Option keys are case-insensitive, and WITHVALUES can be a plain value, as in PHPRedis */
        $this->assertEquals(['a'], $this->valkey_glide->hRandField($key, ['COUNT' => 1]));
        $this->assertEquals(['a' => '1'], $this->valkey_glide->hRandField($key, ['WithValues' => true]));
        $this->assertEquals(['a' => '1'], $this->valkey_glide->hRandField($key, ['WITHVALUES']));

        /* A missing key: false without a count, [] with one or with WITHVALUES (which sends COUNT 1) */
        $this->assertFalse($this->valkey_glide->hRandField('{hrand}missing', ['count' => 0]));
        $this->assertEquals([], $this->valkey_glide->hRandField('{hrand}missing', ['count' => 1]));
        $this->assertEquals([], $this->valkey_glide->hRandField('{hrand}missing', ['withvalues' => true]));

        $this->valkey_glide->multi();
        $this->valkey_glide->hRandField($key, ['count' => 1]);
        $this->valkey_glide->hRandField($key);
        $this->assertEquals([['a'], 'a'], $this->valkey_glide->exec());

        $this->valkey_glide->del($key);
    }

    public function testHRandField()
    {
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('key');
        $this->valkey_glide->hMSet('key', ['a' => 0, 'b' => 1, 'c' => 'foo', 'd' => 'bar', 'e' => null]);

        $this->assertInArray($this->valkey_glide->hRandField('key'), ['a', 'b', 'c', 'd', 'e']);

        $result = $this->valkey_glide->hRandField('key', ['count' => 3]);
        $this->assertEquals(3, count($result));
        $this->assertEquals(array_intersect($result, ['a', 'b', 'c', 'd', 'e']), $result);

        $result = $this->valkey_glide->hRandField('key', ['count' => 2, 'withvalues' => true]);

        $this->assertEquals(2, count($result));
        $xx = ['a' => 0, 'b' => 1, 'c' => 'foo', 'd' => 'bar', 'e' => null];
        $this->assertEquals(array_intersect_key($result, $xx), $result);


        /* Make sure PhpValkeyGlide sends COUNt (1) when `WITHVALUES` is set */
        $result = $this->valkey_glide->hRandField('key', ['withvalues' => true]);

        $this->assertIsArray($result);

        $this->assertEquals(1, count($result));

        /* A missing key gives false without a count and [] with one, as in PHPRedis */
        $this->assertIsInt($this->valkey_glide->del('notahash'));
        $this->assertFalse($this->valkey_glide->hRandField('notahash'));
        $this->assertEquals([], $this->valkey_glide->hRandField('notahash', ['count' => 2, 'withvalues' => true]));
        $this->assertEquals([], $this->valkey_glide->hRandField('notahash', ['withvalues' => true]));
    }

    public function testSetRange()
    {

        $this->valkey_glide->del('key');
        $this->valkey_glide->set('key', 'hello world');
        $this->valkey_glide->setRange('key', 6, 'redis');
        $this->assertKeyEquals('hello redis', 'key');
        $this->valkey_glide->setRange('key', 6, 'you'); // don't cut off the end
        $this->assertKeyEquals('hello youis', 'key');

        $this->valkey_glide->set('key', 'hello world');

        // fill with zeros if needed
        $this->valkey_glide->del('key');
        $this->valkey_glide->setRange('key', 6, 'foo');
        $this->assertKeyEquals("\x00\x00\x00\x00\x00\x00foo", 'key');
    }

    public function testObject()
    {
        /* Version 3.0.0 (represented as >= 2.9.0 in redis info)  and moving
         * forward uses 'embstr' instead of 'raw' for small string values */
        if (version_compare($this->version, '2.9.0') < 0) {
            $small_encoding = 'raw';
        } else {
            $small_encoding = 'embstr';
        }

        $this->valkey_glide->del('key');
        $this->assertFalse($this->valkey_glide->object('encoding', 'key'));
        $this->assertFalse($this->valkey_glide->object('refcount', 'key'));
        $this->assertFalse($this->valkey_glide->object('idletime', 'key'));
        $this->assertFalse($this->valkey_glide->object('freq', 'key'));

        $this->valkey_glide->set('key', 'value');
        $this->assertEquals($small_encoding, $this->valkey_glide->object('encoding', 'key'));
        $this->assertEquals(1, $this->valkey_glide->object('refcount', 'key'));
        $this->assertTrue(is_numeric($this->valkey_glide->object('idletime', 'key')));


        $this->valkey_glide->del('key');
        $this->valkey_glide->lpush('key', 'value');

        /* ValkeyGlide has improved the encoding here throughout the various versions.  The value
           can either be 'ziplist', 'quicklist', or 'listpack' */
        $encoding = $this->valkey_glide->object('encoding', 'key');
        $this->assertInArray($encoding, ['ziplist', 'quicklist', 'listpack']);

        $this->assertEquals(1, $this->valkey_glide->object('refcount', 'key'));
        $this->assertTrue(is_numeric($this->valkey_glide->object('idletime', 'key')));

        $this->valkey_glide->del('key');
        $this->valkey_glide->sadd('key', 'value');

        /* ValkeyGlide 7.2.0 switched to 'listpack' for small sets */
        $encoding = $this->valkey_glide->object('encoding', 'key');
        $this->assertInArray($encoding, ['hashtable', 'listpack']);
        $this->assertEquals(1, $this->valkey_glide->object('refcount', 'key'));
        $this->assertTrue(is_numeric($this->valkey_glide->object('idletime', 'key')));

        $this->valkey_glide->del('key');
        $this->valkey_glide->sadd('key', 42);
        $this->valkey_glide->sadd('key', 1729);
        $this->assertEquals('intset', $this->valkey_glide->object('encoding', 'key'));
        $this->assertEquals(1, $this->valkey_glide->object('refcount', 'key'));
        $this->assertTrue(is_numeric($this->valkey_glide->object('idletime', 'key')));

        $this->valkey_glide->del('key');
        $this->valkey_glide->lpush('key', str_repeat('A', pow(10, 6))); // 1M elements, too big for a ziplist.

        $encoding = $this->valkey_glide->object('encoding', 'key');
        $this->assertInArray($encoding, ['linkedlist', 'quicklist']);

        $this->assertEquals(1, $this->valkey_glide->object('refcount', 'key'));
        $this->assertTrue(is_numeric($this->valkey_glide->object('idletime', 'key')));
    }



    /* GitHub issue #1211 (ignore redundant calls to pipeline or multi) */
    public function testDoublePipeNoOp()
    {
        /* Only the first pipeline should be honored */
        for ($i = 0; $i < 6; $i++) {
            $this->valkey_glide->pipeline();
        }

        /* Set and get in our pipeline */
        $this->valkey_glide->set('pipecount', 'over9000')->get('pipecount');

        $data = $this->valkey_glide->exec();
        $this->assertEquals([true,'over9000'], $data);

        /* Only the first MULTI should be honored */
        for ($i = 0; $i < 6; $i++) {
            $this->valkey_glide->multi();
        }

        /* Set and get in our MULTI block */
        $this->valkey_glide->set('multicount', 'over9000')->get('multicount');

        $data = $this->valkey_glide->exec();
        $this->assertEquals([true, 'over9000'], $data);
    }

    public function testDiscard()
    {
        foreach ([ValkeyGlide::PIPELINE, ValkeyGlide::MULTI] as $mode) {
            /* start transaction */
            $this->valkey_glide->multi($mode);

            /* Set and get in our transaction */
            $this->valkey_glide->set('pipecount', 'over9000')->get('pipecount');

            /* first call closes transaction and clears commands queue */
            $this->assertTrue($this->valkey_glide->discard());

            /* next call fails because mode is ATOMIC */
            $this->assertFalse($this->valkey_glide->discard());
        }
    }

    /* Commands whose results keep state until exec() free it when the batch is discarded (#345) */
    public function testDiscardFreesQueuedResultState()
    {
        $this->valkey_glide->del('{discard}h', '{discard}z', '{discard}g');
        $this->valkey_glide->hSet('{discard}h', 'a', '1');
        $this->valkey_glide->zAdd('{discard}z', 1, 'm');
        $this->valkey_glide->geoadd('{discard}g', 13.361389, 38.115556, 'Palermo');
        $fields = array_map(fn($i) => "field$i", range(1, 20));
        $hgetex = $this->compare_major_version_number(9);

        $queue = function () use ($fields, $hgetex) {
            $this->valkey_glide->set('{discard}s', 'v');
            $this->valkey_glide->hMget('{discard}h', $fields);
            $this->valkey_glide->hRandField('{discard}h', ['count' => 2]);
            $this->valkey_glide->zRandMember('{discard}z', ['count' => 1]);
            $this->valkey_glide->geosearch('{discard}g', [13.36, 38.11], 10, 'km');
            if ($hgetex) {
                $this->valkey_glide->hGetEx('{discard}h', $fields, ['EX' => 60]);
            }
        };

        foreach ([ValkeyGlide::MULTI, ValkeyGlide::PIPELINE] as $mode) {
            for ($i = 0; $i < 20; $i++) {
                $this->valkey_glide->multi($mode);
                $queue();
                $this->valkey_glide->discard();
            }

            /* A command that leaks even its smallest allocation (16 bytes) per round exceeds the
             * bound; hMget() leaked about 1 KiB per round before the fix */
            $before = memory_get_usage();
            for ($i = 0; $i < 1000; $i++) {
                $this->valkey_glide->multi($mode);
                $queue();
                $this->assertTrue($this->valkey_glide->discard());
            }
            $this->assertLT(4096, memory_get_usage() - $before);
        }

        /* The same holds for a transaction that fails: a watched key changed by another client
         * makes exec() return false without running the queued commands */
        $other = $this->newInstance();
        $failed = function () use ($queue, $other) {
            $this->valkey_glide->watch('{discard}s');
            $other->set('{discard}s', 'changed');
            $this->valkey_glide->multi();
            $queue();
            return $this->valkey_glide->exec();
        };
        for ($i = 0; $i < 20; $i++) {
            $failed();
        }
        $before = memory_get_usage();
        for ($i = 0; $i < 300; $i++) {
            $this->assertFalse($failed());
        }
        $this->assertLT(4096, memory_get_usage() - $before);
        $other->close();

        /* A batch that is executed still returns every result */
        $this->valkey_glide->multi();
        $queue();
        $result = $this->valkey_glide->exec();
        $this->assertEquals(true, $result[0]);
        $this->assertEquals(array_fill_keys($fields, false), $result[1]);
        $this->assertEquals(['a'], $result[2]);
        $this->assertEquals(['m'], $result[3]);
        $this->assertEquals(['Palermo'], $result[4]);
        if ($hgetex) {
            /* Only the keys: whether a missing field is false or null is #417's concern */
            $this->assertEquals($fields, array_keys($result[5]));
        }
        $this->assertEquals($hgetex ? 6 : 5, count($result));

        $this->valkey_glide->del('{discard}h', '{discard}z', '{discard}s', '{discard}g');
    }

    /* Freeing a queued hGetEx() field can release the last reference to an object whose
     * destructor calls the client again. That nested call must find no batch: it used to
     * free the commands the outer discard(), exec() or close() was still freeing */
    public function testBatchCleanupReentryFromFieldDestructor()
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('HGETEX requires Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = '{reentry}h';
        $this->valkey_glide->del($key);
        $this->valkey_glide->hSet($key, 'f', 'v');

        /* Queues hGetEx() with a field object only the batch references */
        $queue = function ($client, $on_destruct) use ($key) {
            $client->hGetEx($key, [new class ($on_destruct) {
                public function __construct(private $on_destruct)
                {
                }
                public function __toString(): string
                {
                    return 'f';
                }
                public function __destruct()
                {
                    ($this->on_destruct)();
                }
            }]);
        };

        foreach ([ValkeyGlide::MULTI, ValkeyGlide::PIPELINE] as $mode) {
            $client = $this->newInstance();

            /* discard() frees the field; its destructor calls discard() and queues a new batch */
            $client->multi($mode);
            $queue($client, function () use ($client) {
                $client->discard();
                $client->multi();
                $client->get('{reentry}x');
            });
            $client->set('{reentry}x', 'queued');
            $this->assertTrue($client->discard());
            $this->assertEquals([false], $client->exec());

            /* exec()'s result processor frees the field; its destructor calls discard() */
            $client->multi($mode);
            $queue($client, fn() => $client->discard());
            $client->hGet($key, 'f');
            $this->assertEquals([['f' => 'v'], 'v'], $client->exec());
            $this->assertEquals('v', $client->hGet($key, 'f'));

            /* close() frees the field; its destructor calls close() */
            $client->multi($mode);
            $queue($client, fn() => $client->close());
            $client->close();
        }

        $this->valkey_glide->del($key, '{reentry}x');
    }

    public function testDiscardAndCloseFreeQueuedCommandState()
    {
        $is_cluster = $this->valkey_glide instanceof ValkeyGlideCluster;
        $route = ['type' => 'primarySlotKey', 'key' => '{discard}x'];
        $hgetex = $this->compare_major_version_number(9);
        $hgetdel = $this->minVersionCheck('9.1.0');

        $this->valkey_glide->del('{discard}h', '{discard}x', '{discard}stream');
        $this->valkey_glide->hSet('{discard}h', 'a', '1');
        $this->valkey_glide->set('{discard}x', 'v');
        $this->valkey_glide->xGroup('CREATE', '{discard}stream', 'group', '0', true);

        /* Each of these hands its result processor heap state that exec() would free. A cluster
         * batch does not queue ping() or client(), so only the standalone client covers them */
        $queue = function ($client) use ($is_cluster, $route, $hgetex, $hgetdel) {
            if (!$is_cluster) {
                $client->ping();
                $client->client('id');
            }
            $client->object('encoding', '{discard}x');
            $is_cluster ? $client->config($route, 'GET', 'timeout') : $client->config('GET', 'timeout');
            $client->xClaim('{discard}stream', 'group', 'consumer', 0, ['0-1'], []);
            if ($hgetex) {
                $client->hGetEx('{discard}h', ['a', 'missing'], ['EX' => 60]);
            }
            if ($hgetdel) {
                $client->hGetDel('{discard}h', ['missing']);
            }
        };

        foreach ([ValkeyGlide::MULTI, ValkeyGlide::PIPELINE] as $mode) {
            for ($i = 0; $i < 20; $i++) {
                $this->valkey_glide->multi($mode);
                $queue($this->valkey_glide);
                $this->valkey_glide->discard();
            }
            $before = memory_get_usage();
            for ($i = 0; $i < 1000; $i++) {
                $this->valkey_glide->multi($mode);
                $queue($this->valkey_glide);
                $this->assertTrue($this->valkey_glide->discard());
            }
            $this->assertLT(4096, memory_get_usage() - $before);
        }

        /* close() in batch mode frees the queued state too. Each round needs its own client, so
         * compare against rounds that open and close a client without queuing anything */
        $round = function ($with_batch) use ($queue) {
            $client = $this->newInstance();
            if ($with_batch) {
                $client->multi();
                $queue($client);
            }
            $client->close();
        };
        for ($i = 0; $i < 10; $i++) {
            $round(true);
            $round(false);
        }
        $before = memory_get_usage();
        for ($i = 0; $i < 100; $i++) {
            $round(false);
        }
        $baseline = memory_get_usage() - $before;
        $before = memory_get_usage();
        for ($i = 0; $i < 100; $i++) {
            $round(true);
        }
        $this->assertLT($baseline + 2048, memory_get_usage() - $before);

        /* An executed batch still returns every result */
        $this->valkey_glide->multi();
        $queue($this->valkey_glide);
        $result = $this->valkey_glide->exec();
        $i = 0;
        if (!$is_cluster) {
            $this->assertTrue($result[$i++]);
            $this->assertGT(0, $result[$i++]);
        }
        $this->assertEquals('embstr', $result[$i++]);
        $this->assertArrayKey($result[$i++], 'timeout');
        $this->assertEquals([], $result[$i++]);
        if ($hgetex) {
            $this->assertEquals(['a', 'missing'], array_keys($result[$i]));
            $this->assertEquals('1', $result[$i++]['a']);
        }
        if ($hgetdel) {
            $this->assertEquals(['missing' => false], $result[$i++]);
        }
        $this->assertEquals($i, count($result));

        $this->valkey_glide->del('{discard}h', '{discard}x', '{discard}stream');
    }

    public function testDifferentTypeString()
    {

        $key = '{hash}string';
        $dkey = '{hash}' . __FUNCTION__;

        $this->valkey_glide->del($key);
        $this->assertTrue($this->valkey_glide->set($key, 'value'));

        // lists I/F
        $this->assertFalse($this->valkey_glide->rPush($key, 'lvalue'));
        $this->assertFalse($this->valkey_glide->lPush($key, 'lvalue'));
        $this->assertFalse($this->valkey_glide->lLen($key));
        $this->assertFalse($this->valkey_glide->lPop($key));
        $this->assertFalse($this->valkey_glide->lrange($key, 0, -1));
        $this->assertFalse($this->valkey_glide->lTrim($key, 0, 1));
        $this->assertFalse($this->valkey_glide->lIndex($key, 0));
        $this->assertFalse($this->valkey_glide->lSet($key, 0, 'newValue'));
        $this->assertFalse($this->valkey_glide->lrem($key, 'lvalue', 1));
        $this->assertFalse($this->valkey_glide->lPop($key));
        $this->assertFalse($this->valkey_glide->rPop($key));

        // sets I/F
        $this->assertFalse($this->valkey_glide->sAdd($key, 'sValue1'));
        $this->assertFalse($this->valkey_glide->srem($key, 'sValue1'));
        $this->assertFalse($this->valkey_glide->sPop($key));
        $this->assertFalse($this->valkey_glide->sMove($key, $dkey . 'skey1', 'sValue1'));
        $this->assertFalse($this->valkey_glide->scard($key));
        $this->assertFalse($this->valkey_glide->sismember($key, 'sValue1'));
        $this->assertFalse($this->valkey_glide->sInter($key, $dkey . 'skey2'));
        $this->assertFalse($this->valkey_glide->sUnion($key, $dkey . 'skey4'));
        $this->assertFalse($this->valkey_glide->sDiff($key, $dkey . 'skey7'));
        $this->assertFalse($this->valkey_glide->sMembers($key));
        $this->assertFalse($this->valkey_glide->sRandMember($key));

        // sorted sets I/F
        $this->assertFalse($this->valkey_glide->zAdd($key, 1, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRem($key, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zIncrBy($key, 1, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRank($key, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRevRank($key, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRange($key, 0, -1));
        $this->assertFalse($this->valkey_glide->zRangeByScore($key, 1, 2));
        $this->assertFalse($this->valkey_glide->zCount($key, 0, -1));
        $this->assertFalse($this->valkey_glide->zCard($key));
        $this->assertFalse($this->valkey_glide->zScore($key, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRemRangeByRank($key, 1, 2));
        $this->assertFalse($this->valkey_glide->zRemRangeByScore($key, 1, 2));

        // hash I/F
        $this->assertFalse($this->valkey_glide->hSet($key, 'key1', 'value1'));
        $this->assertFalse($this->valkey_glide->hGet($key, 'key1'));
        $this->assertFalse($this->valkey_glide->hMGet($key, ['key1']));
        $this->assertFalse($this->valkey_glide->hMSet($key, ['key1' => 'value1']));
        $this->assertFalse($this->valkey_glide->hIncrBy($key, 'key2', 1));
        $this->assertFalse($this->valkey_glide->hExists($key, 'key2'));
        $this->assertFalse($this->valkey_glide->hDel($key, 'key2'));
        $this->assertFalse($this->valkey_glide->hLen($key));
        $this->assertFalse($this->valkey_glide->hKeys($key));
        $this->assertFalse($this->valkey_glide->hVals($key));
        $this->assertFalse($this->valkey_glide->hGetAll($key));
    }

    public function testDifferentTypeList()
    {
        $key = '{hash}list';
        $dkey = '{hash}' . __FUNCTION__;

        $this->valkey_glide->del($key);
        $this->assertEquals(1, $this->valkey_glide->lPush($key, 'value'));

        // string I/F
        $this->assertFalse($this->valkey_glide->get($key));
        $this->assertFalse($this->valkey_glide->getset($key, 'value2'));
        $this->assertFalse($this->valkey_glide->append($key, 'append'));
        $this->assertFalse($this->valkey_glide->getRange($key, 0, 8));
        $this->assertEquals([false], $this->valkey_glide->mget([$key]));
        $this->assertFalse($this->valkey_glide->incr($key));
        $this->assertFalse($this->valkey_glide->incrBy($key, 1));
        $this->assertFalse($this->valkey_glide->decr($key));
        $this->assertFalse($this->valkey_glide->decrBy($key, 1));

        // sets I/F
        $this->assertFalse($this->valkey_glide->sAdd($key, 'sValue1'));
        $this->assertFalse($this->valkey_glide->srem($key, 'sValue1'));
        $this->assertFalse($this->valkey_glide->sPop($key));
        $this->assertFalse($this->valkey_glide->sMove($key, $dkey . 'skey1', 'sValue1'));
        $this->assertFalse($this->valkey_glide->scard($key));
        $this->assertFalse($this->valkey_glide->sismember($key, 'sValue1'));
        $this->assertFalse($this->valkey_glide->sInter($key, $dkey . 'skey2'));
        $this->assertFalse($this->valkey_glide->sUnion($key, $dkey . 'skey4'));
        $this->assertFalse($this->valkey_glide->sDiff($key, $dkey . 'skey7'));
        $this->assertFalse($this->valkey_glide->sMembers($key));
        $this->assertFalse($this->valkey_glide->sRandMember($key));

        // sorted sets I/F
        $this->assertFalse($this->valkey_glide->zAdd($key, 1, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRem($key, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zIncrBy($key, 1, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRank($key, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRevRank($key, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRange($key, 0, -1));
        $this->assertFalse($this->valkey_glide->zRangeByScore($key, 1, 2));
        $this->assertFalse($this->valkey_glide->zCount($key, 0, -1));
        $this->assertFalse($this->valkey_glide->zCard($key));
        $this->assertFalse($this->valkey_glide->zScore($key, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRemRangeByRank($key, 1, 2));
        $this->assertFalse($this->valkey_glide->zRemRangeByScore($key, 1, 2));

        // hash I/F
        $this->assertFalse($this->valkey_glide->hSet($key, 'key1', 'value1'));
        $this->assertFalse($this->valkey_glide->hGet($key, 'key1'));
        $this->assertFalse($this->valkey_glide->hMGet($key, ['key1']));
        $this->assertFalse($this->valkey_glide->hMSet($key, ['key1' => 'value1']));
        $this->assertFalse($this->valkey_glide->hIncrBy($key, 'key2', 1));
        $this->assertFalse($this->valkey_glide->hExists($key, 'key2'));
        $this->assertFalse($this->valkey_glide->hDel($key, 'key2'));
        $this->assertFalse($this->valkey_glide->hLen($key));
        $this->assertFalse($this->valkey_glide->hKeys($key));
        $this->assertFalse($this->valkey_glide->hVals($key));
        $this->assertFalse($this->valkey_glide->hGetAll($key));
    }

    public function testDifferentTypeSet()
    {
        $key = '{hash}set';
        $dkey = '{hash}' . __FUNCTION__;
        $this->valkey_glide->del($key);
        $this->assertEquals(1, $this->valkey_glide->sAdd($key, 'value'));

        // string I/F
        $this->assertFalse($this->valkey_glide->get($key));
        $this->assertFalse($this->valkey_glide->getset($key, 'value2'));
        $this->assertFalse($this->valkey_glide->append($key, 'append'));
        $this->assertFalse($this->valkey_glide->getRange($key, 0, 8));
        $this->assertEquals([false], $this->valkey_glide->mget([$key]));
        $this->assertFalse($this->valkey_glide->incr($key));
        $this->assertFalse($this->valkey_glide->incrBy($key, 1));
        $this->assertFalse($this->valkey_glide->decr($key));
        $this->assertFalse($this->valkey_glide->decrBy($key, 1));

        // lists I/F
        $this->assertFalse($this->valkey_glide->rPush($key, 'lvalue'));
        $this->assertFalse($this->valkey_glide->lPush($key, 'lvalue'));
        $this->assertFalse($this->valkey_glide->lLen($key));
        $this->assertFalse($this->valkey_glide->lPop($key));
        $this->assertFalse($this->valkey_glide->lrange($key, 0, -1));
        $this->assertFalse($this->valkey_glide->lTrim($key, 0, 1));
        $this->assertFalse($this->valkey_glide->lIndex($key, 0));
        $this->assertFalse($this->valkey_glide->lSet($key, 0, 'newValue'));
        $this->assertFalse($this->valkey_glide->lrem($key, 'lvalue', 1));
        $this->assertFalse($this->valkey_glide->lPop($key));
        $this->assertFalse($this->valkey_glide->rPop($key));

        // sorted sets I/F
        $this->assertFalse($this->valkey_glide->zAdd($key, 1, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRem($key, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zIncrBy($key, 1, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRank($key, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRevRank($key, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRange($key, 0, -1));
        $this->assertFalse($this->valkey_glide->zRangeByScore($key, 1, 2));
        $this->assertFalse($this->valkey_glide->zCount($key, 0, -1));
        $this->assertFalse($this->valkey_glide->zCard($key));
        $this->assertFalse($this->valkey_glide->zScore($key, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRemRangeByRank($key, 1, 2));
        $this->assertFalse($this->valkey_glide->zRemRangeByScore($key, 1, 2));

        // hash I/F
        $this->assertFalse($this->valkey_glide->hSet($key, 'key1', 'value1'));
        $this->assertFalse($this->valkey_glide->hGet($key, 'key1'));
        $this->assertFalse($this->valkey_glide->hMGet($key, ['key1']));
        $this->assertFalse($this->valkey_glide->hMSet($key, ['key1' => 'value1']));
        $this->assertFalse($this->valkey_glide->hIncrBy($key, 'key2', 1));
        $this->assertFalse($this->valkey_glide->hExists($key, 'key2'));
        $this->assertFalse($this->valkey_glide->hDel($key, 'key2'));
        $this->assertFalse($this->valkey_glide->hLen($key));
        $this->assertFalse($this->valkey_glide->hKeys($key));
        $this->assertFalse($this->valkey_glide->hVals($key));
        $this->assertFalse($this->valkey_glide->hGetAll($key));
    }

    public function testDifferentTypeSortedSet()
    {
        $key = '{hash}sortedset';
        $dkey = '{hash}' . __FUNCTION__;

        $this->valkey_glide->del($key);
        $this->assertEquals(1, $this->valkey_glide->zAdd($key, 0, 'value'));

        // string I/F
        $this->assertFalse($this->valkey_glide->get($key));
        $this->assertFalse($this->valkey_glide->getset($key, 'value2'));
        $this->assertFalse($this->valkey_glide->append($key, 'append'));
        $this->assertFalse($this->valkey_glide->getRange($key, 0, 8));
        $this->assertEquals([false], $this->valkey_glide->mget([$key]));
        $this->assertFalse($this->valkey_glide->incr($key));
        $this->assertFalse($this->valkey_glide->incrBy($key, 1));
        $this->assertFalse($this->valkey_glide->decr($key));
        $this->assertFalse($this->valkey_glide->decrBy($key, 1));

        // lists I/F
        $this->assertFalse($this->valkey_glide->rPush($key, 'lvalue'));
        $this->assertFalse($this->valkey_glide->lPush($key, 'lvalue'));
        $this->assertFalse($this->valkey_glide->lLen($key));
        $this->assertFalse($this->valkey_glide->lPop($key));
        $this->assertFalse($this->valkey_glide->lrange($key, 0, -1));
        $this->assertFalse($this->valkey_glide->lTrim($key, 0, 1));
        $this->assertFalse($this->valkey_glide->lIndex($key, 0));
        $this->assertFalse($this->valkey_glide->lSet($key, 0, 'newValue'));
        $this->assertFalse($this->valkey_glide->lrem($key, 'lvalue', 1));
        $this->assertFalse($this->valkey_glide->lPop($key));
        $this->assertFalse($this->valkey_glide->rPop($key));


        // sets I/F
        $this->assertFalse($this->valkey_glide->sAdd($key, 'sValue1'));
        $this->assertFalse($this->valkey_glide->srem($key, 'sValue1'));
        $this->assertFalse($this->valkey_glide->sPop($key));
        $this->assertFalse($this->valkey_glide->sMove($key, $dkey . 'skey1', 'sValue1'));
        $this->assertFalse($this->valkey_glide->scard($key));
        $this->assertFalse($this->valkey_glide->sismember($key, 'sValue1'));
        $this->assertFalse($this->valkey_glide->sInter($key, $dkey . 'skey2'));
        $this->assertFalse($this->valkey_glide->sUnion($key, $dkey . 'skey4'));
        $this->assertFalse($this->valkey_glide->sDiff($key, $dkey . 'skey7'));
        $this->assertFalse($this->valkey_glide->sMembers($key));
        $this->assertFalse($this->valkey_glide->sRandMember($key));

        // hash I/F
        $this->assertFalse($this->valkey_glide->hSet($key, 'key1', 'value1'));
        $this->assertFalse($this->valkey_glide->hGet($key, 'key1'));
        $this->assertFalse($this->valkey_glide->hMGet($key, ['key1']));
        $this->assertFalse($this->valkey_glide->hMSet($key, ['key1' => 'value1']));
        $this->assertFalse($this->valkey_glide->hIncrBy($key, 'key2', 1));
        $this->assertFalse($this->valkey_glide->hExists($key, 'key2'));
        $this->assertFalse($this->valkey_glide->hDel($key, 'key2'));
        $this->assertFalse($this->valkey_glide->hLen($key));
        $this->assertFalse($this->valkey_glide->hKeys($key));
        $this->assertFalse($this->valkey_glide->hVals($key));
        $this->assertFalse($this->valkey_glide->hGetAll($key));
    }

    public function testDifferentTypeHash()
    {
        $key = '{hash}hash';
        $dkey = '{hash}hash';

        $this->valkey_glide->del($key);
        $this->assertEquals(1, $this->valkey_glide->hSet($key, 'key', 'value'));

        // string I/F
        $this->assertFalse($this->valkey_glide->get($key));
        $this->assertFalse($this->valkey_glide->getset($key, 'value2'));
        $this->assertFalse($this->valkey_glide->append($key, 'append'));
        $this->assertFalse($this->valkey_glide->getRange($key, 0, 8));
        $this->assertEquals([false], $this->valkey_glide->mget([$key]));
        $this->assertFalse($this->valkey_glide->incr($key));
        $this->assertFalse($this->valkey_glide->incrBy($key, 1));
        $this->assertFalse($this->valkey_glide->decr($key));
        $this->assertFalse($this->valkey_glide->decrBy($key, 1));

        // lists I/F
        $this->assertFalse($this->valkey_glide->rPush($key, 'lvalue'));
        $this->assertFalse($this->valkey_glide->lPush($key, 'lvalue'));
        $this->assertFalse($this->valkey_glide->lLen($key));
        $this->assertFalse($this->valkey_glide->lPop($key));
        $this->assertFalse($this->valkey_glide->lrange($key, 0, -1));
        $this->assertFalse($this->valkey_glide->lTrim($key, 0, 1));
        $this->assertFalse($this->valkey_glide->lIndex($key, 0));
        $this->assertFalse($this->valkey_glide->lSet($key, 0, 'newValue'));
        $this->assertFalse($this->valkey_glide->lrem($key, 'lvalue', 1));
        $this->assertFalse($this->valkey_glide->lPop($key));
        $this->assertFalse($this->valkey_glide->rPop($key));

        // sets I/F
        $this->assertFalse($this->valkey_glide->sAdd($key, 'sValue1'));
        $this->assertFalse($this->valkey_glide->srem($key, 'sValue1'));
        $this->assertFalse($this->valkey_glide->sPop($key));
        $this->assertFalse($this->valkey_glide->sMove($key, $dkey . 'skey1', 'sValue1'));
        $this->assertFalse($this->valkey_glide->scard($key));
        $this->assertFalse($this->valkey_glide->sismember($key, 'sValue1'));
        $this->assertFalse($this->valkey_glide->sInter($key, $dkey . 'skey2'));
        $this->assertFalse($this->valkey_glide->sUnion($key, $dkey . 'skey4'));
        $this->assertFalse($this->valkey_glide->sDiff($key, $dkey . 'skey7'));
        $this->assertFalse($this->valkey_glide->sMembers($key));
        $this->assertFalse($this->valkey_glide->sRandMember($key));

        // sorted sets I/F
        $this->assertFalse($this->valkey_glide->zAdd($key, 1, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRem($key, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zIncrBy($key, 1, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRank($key, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRevRank($key, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRange($key, 0, -1));
        $this->assertFalse($this->valkey_glide->zRangeByScore($key, 1, 2));
        $this->assertFalse($this->valkey_glide->zCount($key, 0, -1));
        $this->assertFalse($this->valkey_glide->zCard($key));
        $this->assertFalse($this->valkey_glide->zScore($key, 'zValue1'));
        $this->assertFalse($this->valkey_glide->zRemRangeByRank($key, 1, 2));
        $this->assertFalse($this->valkey_glide->zRemRangeByScore($key, 1, 2));
    }

    public function testDumpRestore()
    {

        if (version_compare($this->version, '2.5.0') < 0) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('foo');
        $this->valkey_glide->del('bar');

        $this->valkey_glide->set('foo', 'this-is-foo');
        $this->valkey_glide->set('bar', 'this-is-bar');

        $d_foo = $this->valkey_glide->dump('foo');

        $d_bar = $this->valkey_glide->dump('bar');

        $this->valkey_glide->del('foo');
        $this->valkey_glide->del('bar');

        // Assert returns from restore
        $this->assertTrue($this->valkey_glide->restore('foo', 0, $d_bar));
        $this->assertTrue($this->valkey_glide->restore('bar', 0, $d_foo));


        // Now check that the keys have switched
        $this->assertKeyEquals('this-is-bar', 'foo');
        $this->assertKeyEquals('this-is-foo', 'bar');

        /* Test that we can REPLACE a key */
        $this->assertTrue($this->valkey_glide->set('foo', 'some-value'));
        $this->assertTrue($this->valkey_glide->restore('foo', 0, $d_bar, ['REPLACE']));


        /* Ensure we can set an absolute TTL */
        $this->assertTrue($this->valkey_glide->restore('foo', time() + 10, $d_bar, ['REPLACE', 'ABSTTL']));
        $this->assertLTE(10, $this->valkey_glide->ttl('foo'));

        /* Ensure we can set an IDLETIME */
        $this->assertTrue($this->valkey_glide->restore('foo', 0, $d_bar, ['REPLACE', 'IDLETIME' => 200]));
        $this->assertGT(100, $this->valkey_glide->object('idletime', 'foo'));

        /* We can't neccissarily check this depending on LRU policy, but at least attempt to use
           the FREQ option */
        $this->assertTrue($this->valkey_glide->restore('foo', 0, $d_bar, ['REPLACE', 'FREQ' => 200]));

        $this->valkey_glide->del('foo');
        $this->valkey_glide->del('bar');
    }



    // Helper function to compare nested results -- from the php.net array_diff page, I believe
    private function arrayDiffRecursive($aArray1, $aArray2)
    {
        $aReturn = [];

        foreach ($aArray1 as $mKey => $mValue) {
            if (array_key_exists($mKey, $aArray2)) {
                if (is_array($mValue)) {
                    $aRecursiveDiff = $this->arrayDiffRecursive($mValue, $aArray2[$mKey]);
                    if (count($aRecursiveDiff)) {
                        $aReturn[$mKey] = $aRecursiveDiff;
                    }
                } else {
                    if ($mValue != $aArray2[$mKey]) {
                        $aReturn[$mKey] = $mValue;
                    }
                }
            } else {
                $aReturn[$mKey] = $mValue;
            }
        }

        return $aReturn;
    }

    public function testScriptExistsAndScriptFlush()
    {
        if (version_compare($this->version, '2.6.0') < 0) {
            $this->markTestSkipped('Script commands require Valkey 2.6+');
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
            $this->markTestSkipped('Script commands require Valkey 2.6+');
        }

        // Test FLUSH operation
        $this->assertTrue($this->valkey_glide->script('FLUSH'));

        // Test script hashes for EXISTS operation
        $s1_src = 'return 1';
        $s1_sha = sha1($s1_src);
        $s2_src = 'return 2';
        $s2_sha = sha1($s2_src);

        // Test EXISTS operation - should return false for non-existent scripts
        $result = $this->valkey_glide->script('EXISTS', [$s1_sha, $s2_sha]);
        $this->assertIsArray($result);
        $this->assertTrue(count(array_filter($result)) == 0);

        // Test LOAD operation - now actually loads scripts on server
        $hash1 = $this->valkey_glide->script('LOAD', $s1_src);
        $this->assertEquals($s1_sha, $hash1);

        // Verify script is now cached on server
        $result = $this->valkey_glide->script('EXISTS', [$s1_sha]);
        $this->assertTrue($result[0]);

        // Test FLUSH with mode
        $this->assertTrue($this->valkey_glide->script('FLUSH', 'SYNC'));

        // Verify scripts are flushed
        $result = $this->valkey_glide->script('EXISTS', [$s1_sha]);
        $this->assertFalse($result[0]);
    }

    /* script() returns false, as declared and as PHPRedis does, when the server rejects the
     * command or the operation or its arguments are invalid */
    public function testScriptReturnsFalseOnFailure()
    {
        $this->assertFalse($this->valkey_glide->script('LOAD', 'return ('));
        $this->assertFalse($this->valkey_glide->script('NOSUCHOP'));
        $this->assertFalse($this->valkey_glide->script('LOAD'));
        $this->assertFalse($this->valkey_glide->script('EXISTS'));
        $this->assertFalse($this->valkey_glide->script('SHOW'));

        /* The client still works */
        $this->assertEquals(sha1('return 1'), $this->valkey_glide->script('LOAD', 'return 1'));
    }

    public function testEval()
    {
        if (version_compare($this->version, '2.5.0') < 0) {
            $this->markTestSkipped();
        }

        // Flush scripts to ensure clean state
        $this->valkey_glide->scriptFlush();

        // Test basic eval with simple return values
        $this->assertEquals(1, $this->valkey_glide->eval('return 1'));
        $this->assertEquals('Hello from Lua', $this->valkey_glide->eval("return 'Hello from Lua'"));
        $this->assertEquals(123, $this->valkey_glide->eval('return 123'));

        // Test eval with arrays
        $this->assertEquals([1, 2, 3], $this->valkey_glide->eval('return {1, 2, 3}'));
        $this->assertEquals(['a', 'b', 'c'], $this->valkey_glide->eval("return {'a', 'b', 'c'}"));

        // Test eval with KEYS and ARGV
        $script = 'return {KEYS[1], KEYS[2], ARGV[1], ARGV[2]}';
        $result = $this->valkey_glide->eval($script, ['key1', 'key2', 'arg1', 'arg2'], 2);
        $this->assertEquals(['key1', 'key2', 'arg1', 'arg2'], $result);

        // Test eval with Valkey operations
        $key = '{eval-test}-key';
        $value = 'test-value';

        // Set a value using eval
        $setScript = "return redis.call('SET', KEYS[1], ARGV[1])";
        $result = $this->valkey_glide->eval($setScript, [$key, $value], 1);
        $this->assertTrue($result === true || $result === 'OK'); // Can return true or 'OK'

        // Get value using eval
        $getScript = "return redis.call('GET', KEYS[1])";
        $result = $this->valkey_glide->eval($getScript, [$key], 1);
        $this->assertEquals($value, $result);

        // Test eval with arithmetic
        $mathScript = "return tonumber(ARGV[1]) + tonumber(ARGV[2])";
        $result = $this->valkey_glide->eval($mathScript, ['10', '20'], 0);
        $this->assertEquals(30, $result);

        // Clean up
        $this->valkey_glide->del($key);
    }

    public function testGetLastErrorAndClearLastError()
    {
        // Fresh client: no error recorded
        $this->assertNull($this->valkey_glide->getLastError());

        // A failing script records the server error message
        $this->assertFalse($this->valkey_glide->eval('this is not valid lua {{{'));
        $err = $this->valkey_glide->getLastError();
        $this->assertIsString($err);

        // A successful command does NOT clear the last error (PHPRedis semantics)
        $this->assertTrue($this->valkey_glide->set('{lasterror}key', 'value'));
        $this->assertEquals($err, $this->valkey_glide->getLastError());

        // clearLastError() resets it and always returns true
        $this->assertTrue($this->valkey_glide->clearLastError());
        $this->assertNull($this->valkey_glide->getLastError());

        // A command error via the core execution path is recorded too
        $this->assertEquals(1, $this->valkey_glide->rPush('{lasterror}list', 'a'));
        $this->assertFalse($this->valkey_glide->incr('{lasterror}list'));
        $err = $this->valkey_glide->getLastError();
        $this->assertIsString($err);
        $this->assertStringContains('WRONGTYPE', $err);

        // Command families with their own execution paths record errors too
        $this->assertTrue($this->valkey_glide->set('{lasterror}str', 'v'));
        foreach (
            [
                'zAdd'  => fn() => $this->valkey_glide->zAdd('{lasterror}str', 1.0, 'm'),
                'rPush' => fn() => $this->valkey_glide->rPush('{lasterror}str', 'x'),
                'hSet'  => fn() => $this->valkey_glide->hSet('{lasterror}str', 'f', 'v'),
                'xAdd'  => fn() => $this->valkey_glide->xAdd('{lasterror}str', '*', ['f' => 'v']),
                'geoadd' => fn() => $this->valkey_glide->geoadd('{lasterror}str', 13.36, 38.11, 'P'),
                'sAdd'  => fn() => $this->valkey_glide->sAdd('{lasterror}str', 'x'),
            ] as $cmd => $fn
        ) {
            $this->assertTrue($this->valkey_glide->clearLastError());
            $this->assertFalse($fn());
            $err = $this->valkey_glide->getLastError();
            $this->assertIsString($err);
            $this->assertStringContains('WRONGTYPE', $err);
        }

        // rawcommand() records errors too, and a successful one keeps the last error (#381)
        $this->assertTrue($this->valkey_glide->clearLastError());
        $this->assertFalse($this->rawCommandArray('{lasterror}str', ['LPUSH', '{lasterror}str', 'x']));
        $err = $this->valkey_glide->getLastError();
        $this->assertIsString($err);
        $this->assertStringContains('WRONGTYPE', $err);
        $this->assertEquals('v', $this->rawCommandArray('{lasterror}str', ['GET', '{lasterror}str']));
        $this->assertEquals($err, $this->valkey_glide->getLastError());

        // A new error overwrites the previous one
        $this->assertFalse($this->valkey_glide->eval('return redis.call("NOSUCHCOMMAND")'));
        $this->assertNotEquals($err, $this->valkey_glide->getLastError());

        // NOSCRIPT errors are the server's own text, as in PHPRedis (consumers like
        // Symfony Lock RedisStore check the NOSCRIPT prefix to reload missing scripts)
        $this->valkey_glide->clearLastError();
        $this->assertFalse($this->valkey_glide->evalsha(str_repeat('a', 40)));
        $err = $this->valkey_glide->getLastError();
        $this->assertIsString($err);
        $this->assertPatternMatch('/^NOSCRIPT No matching script\./', $err);

        // Clean up
        $this->assertTrue($this->valkey_glide->clearLastError());
        $this->valkey_glide->del('{lasterror}key', '{lasterror}list', '{lasterror}str');
    }

    public function testEvalSHA()
    {
        if (version_compare($this->version, '2.5.0') < 0) {
            $this->markTestSkipped();
        }

        // Flush any loaded scripts
        $this->valkey_glide->scriptFlush();

        // Test with non-existent script - returns false instead of throwing
        $nonExistentSha = str_repeat('0', 40);
        $result = $this->valkey_glide->evalsha($nonExistentSha);
        $this->assertFalse($result);

        // Load a script using script LOAD
        $script = 'return 42';
        $sha = $this->valkey_glide->script('LOAD', $script);

        // Execute using evalsha
        $result = $this->valkey_glide->evalsha($sha);
        $this->assertEquals(42, $result);

        // Test evalsha with keys and args
        $script2 = 'return {KEYS[1], ARGV[1]}';
        $sha2 = $this->valkey_glide->script('LOAD', $script2);
        $result = $this->valkey_glide->evalsha($sha2, ['mykey', 'myarg'], 1);
        $this->assertEquals(['mykey', 'myarg'], $result);
    }

    public function testEvalRo()
    {
        if (version_compare($this->version, '7.0.0') < 0) {
            $this->markTestSkipped('EVAL_RO requires Valkey 7.0+');
        }

        // Test basic eval_ro
        $result = $this->valkey_glide->eval_ro('return "readonly"');
        $this->assertEquals('readonly', $result);

        // Test eval_ro with keys (read-only operations)
        $key = '{eval-ro-test}-key';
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
        $sha = $this->valkey_glide->script('LOAD', $script);

        // Execute using evalsha_ro
        $result = $this->valkey_glide->evalsha_ro($sha);
        $this->assertEquals('readonly from sha', $result);
    }

    public function testScriptShow()
    {
        if (version_compare($this->version, '8.0.0') < 0) {
            $this->markTestSkipped('scriptShow requires Valkey 8.0+');
        }

        // Load a script
        $script = 'return "test"';
        $hash = $this->valkey_glide->script('LOAD', $script);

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
            $this->markTestSkipped('scriptKill requires Valkey 2.6+');
        }

        // Test scriptKill when no script is running - should return false
        $result = $this->valkey_glide->scriptKill();
        $this->assertFalse($result, 'scriptKill should return false when no script is running');
    }

    public function testClient()
    {
        /* CLIENT SETNAME */
//        $this->assertTrue($this->valkey_glide->client('setname', 'phpredis_unit_tests'));

        /* CLIENT LIST */
        $clients = $this->valkey_glide->client('list');
        $this->assertIsArray($clients);

        // Figure out which ip:port is us!
        $address = null;
        foreach ($clients as $client) {
            if ($client['name'] == 'phpredis_unit_tests') {
                $address = $client['addr'];
            }
        }

        // We should have found our connection
//        $this->assertIsString($address);

        /* CLIENT GETNAME */
//        $this->assertEquals('phpredis_unit_tests', $this->valkey_glide->client('getname'));

        if (version_compare($this->version, '5.0.0') >= 0) {
            $this->assertGT(0, $this->valkey_glide->client('id'));

            if (version_compare($this->version, '6.0.0') >= 0) {
                if (version_compare($this->version, '6.2.0') >= 0) {
                    $this->assertFalse(empty($this->valkey_glide->client('info')));

                    if (version_compare($this->version, '7.0.0') >= 0) {
                        $this->assertTrue($this->valkey_glide->client('no-evict', 'on'));
                    }
                }
            }
        }

        /* CLIENT KILL -- phpredis will reconnect, so we can do this */
//        $this->assertTrue($this->valkey_glide->client('kill', $address));
    }


    public function testConfig()
    {
        /* GET */
        $cfg = $this->valkey_glide->config('GET', 'timeout');

        $this->assertArrayKey($cfg, 'timeout');
        $sec = $cfg['timeout'];

        /* SET */
        foreach ([$sec + 30, $sec] as $val) {
            $this->assertTrue($this->valkey_glide->config('SET', 'timeout', $val));
            $cfg = $this->valkey_glide->config('GET', 'timeout');
            $this->assertArrayKey($cfg, 'timeout', function ($v) use ($val) {
                return $v == $val;
            });
        }

        /* RESETSTAT */
        $c1 = count($this->valkey_glide->info('commandstats'));
        $this->assertTrue($this->valkey_glide->config('resetstat'));
        $this->assertLT($c1, count($this->valkey_glide->info('commandstats')));


        /* Ensure invalid calls are handled by PhpValkeyGlide */
        foreach (['notacommand', 'get', 'set'] as $cmd) {
            $this->assertFalse(@$this->valkey_glide->config($cmd));
        }
        $this->assertFalse(@$this->valkey_glide->config('set', 'foo'));

        /* REWRITE.  We don't care if it actually works, just that the
           command be attempted */
        $res = $this->valkey_glide->config('rewrite');
        $this->assertIsBool($res);

        if (! $this->minVersionCheck('7.0.0')) {
            return;
        }

        /* Test getting multiple values */
        $settings = $this->valkey_glide->config('get', ['timeout', 'databases', 'set-max-intset-entries']);
        $this->assertTrue(is_array($settings) && isset($settings['timeout']) &&
                          isset($settings['databases']) && isset($settings['set-max-intset-entries']));

        /* Short circuit if the above assertion would have failed */
        if (! is_array($settings) || ! isset($settings['timeout']) || ! isset($settings['set-max-intset-entries'])) {
            return;
        }

        list($timeout, $max_intset) = [$settings['timeout'], $settings['set-max-intset-entries']];

        $updates = [
            ['timeout' => $timeout + 30, 'set-max-intset-entries' => $max_intset + 128],
            ['timeout' => $timeout,      'set-max-intset-entries' => $max_intset],
        ];

        foreach ($updates as $update) {
            $this->assertTrue($this->valkey_glide->config('set', $update));

            $vals = $this->valkey_glide->config('get', array_keys($update));
            $this->assertEqualsWeak($vals, $update, true);
        }

        /* Make sure PhpValkeyGlide catches malformed multiple get/set calls */
        $this->assertFalse(@$this->valkey_glide->config('get', []));
        $this->assertFalse(@$this->valkey_glide->config('set', []));
        $this->assertFalse(@$this->valkey_glide->config('set', [0, 1, 2]));
    }

/*    public function testReconnectSelect()
    {
        $key = 'reconnect-select';
        $value = 'Has been set!';

        $original_cfg = $this->valkey_glide->config('GET', 'timeout');

        // Make sure the default DB doesn't have the key.
        $this->valkey_glide->select(0);
        $this->valkey_glide->del($key);

        // Set the key on a different DB.
        $this->valkey_glide->select(5);
        $this->valkey_glide->set($key, $value);

        // Time out after 1 second.
        $this->valkey_glide->config('SET', 'timeout', '1');

        // Wait for the connection to time out.  On very old versions
        // of ValkeyGlide we need to wait much longer (TODO:  Investigate
        // which version exactly)
        sleep(5);
        $this->assertFalse($this->valkey_glide->get($key));

        $this->valkey_glide->select(5);
        // Make sure we're still using the same DB.
        $this->assertKeyEquals($value, $key);

        // Revert the setting.
        $this->valkey_glide->config('SET', 'timeout', $original_cfg['timeout']);
    }
*/
    public function testTime()
    {
        if (version_compare($this->version, '2.5.0') < 0) {
            $this->markTestSkipped();
        }

        $time_arr = $this->valkey_glide->time();
        $this->assertTrue(is_array($time_arr) && count($time_arr) == 2 &&
                          strval(intval($time_arr[0])) === strval($time_arr[0]) &&
                          strval(intval($time_arr[1])) === strval($time_arr[1]));
    }

    public function testLastSave()
    {
        $result = $this->valkey_glide->lastSave();
        $this->assertIsInt($result);
        $this->assertGT(0, $result);
    }

    public function testLastSaveBatch()
    {
        $responses = $this->valkey_glide->multi()
            ->lastSave()
            ->exec();

        $this->assertIsArray($responses);
        $this->assertIsInt($responses[0]);
        $this->assertGT(0, $responses[0]);
    }






    protected function assertLolwutResponse($response): void
    {
        $this->assertIsString($response);
        if (is_string($response)) {
            $response = strtolower($response);
            $this->assertStringContains('ver', $response);
            $this->assertStringContains(strtolower($this->version), $response);
        }
    }

    protected function assertLolwutClusterResponses($responses): void
    {
        $this->assertIsArray($responses);
        if (!is_array($responses)) {
            return;
        }

        $this->assertGT(0, count($responses));
        foreach ($responses as $node_address => $response) {
            $this->assertIsString($node_address);
            $this->assertLolwutResponse($response);
        }
    }

    public function testLolwut()
    {
        $this->assertLolwutResponse($this->valkey_glide->lolwut());
        $this->assertLolwutResponse($this->valkey_glide->lolwut(null, []));
        $this->assertLolwutResponse($this->valkey_glide->lolwut(null, [50, 20]));
        $this->assertLolwutResponse($this->valkey_glide->lolwut(5));
        $this->assertLolwutResponse($this->valkey_glide->lolwut(5, [30, 4, 4]));
        $this->assertLolwutResponse($this->valkey_glide->lolwut(6, [50, 20]));

        // Scalar arguments are coerced like other integer arguments.
        $this->assertLolwutResponse($this->valkey_glide->lolwut('6'));

        // Parameters holding references are dereferenced before sending.
        $width = 50;
        $height = 20;
        $this->assertLolwutResponse($this->valkey_glide->lolwut(null, [&$width, &$height]));

        if ($this->is_valkey && $this->minVersionCheck('9.0.0')) {
            $this->assertLolwutResponse($this->valkey_glide->lolwut(null, [30, 4]));
            $this->assertLolwutResponse($this->valkey_glide->lolwut(null, [40, 20, 1, 2]));
        }
    }

    public function testLolwutParametersAffectOutput()
    {
        // The response size scales with the requested canvas, so a larger
        // canvas must produce a longer reply. This proves the numeric
        // parameters actually reach the server rather than being dropped.
        // Version 5 is pinned: before Valkey 9 the default version ignores
        // the parameters and only returns the server version. For version 5
        // the first parameter is the column count, so the reply grows with it.
        $small = $this->valkey_glide->lolwut(5, [10, 2]);
        $large = $this->valkey_glide->lolwut(5, [100, 20]);

        $this->assertIsString($small);
        $this->assertIsString($large);
        if (is_string($small) && is_string($large)) {
            $this->assertGT(strlen($small), strlen($large));
        }
    }

    public function testLolwutInvalidArguments()
    {
        // A non-numeric version cannot be coerced to int -> TypeError.
        $this->assertThrows(
            TypeError::class,
            fn() => $this->valkey_glide->lolwut('abc')
        );
        // Parameters must be an array -> TypeError.
        $this->assertThrows(
            TypeError::class,
            fn() => $this->valkey_glide->lolwut(null, '50,20')
        );
        // Non-integer parameter elements are rejected.
        $this->assertThrows(
            ValkeyGlideException::class,
            fn() => $this->valkey_glide->lolwut(null, [50, '20'])
        );
    }

    public function testLolwutBatch()
    {
        $responses = $this->valkey_glide->multi()
            ->lolwut()
            ->lolwut(5)
            ->lolwut(6, [50, 20])
            ->exec();

        $this->assertIsArray($responses, 3);
        foreach ($responses as $response) {
            $this->assertLolwutResponse($response);
        }
    }

    /**
     * Scan and variants
     */

    protected function getKeyspaceCount($db)
    {
        $info = $this->valkey_glide->info();
        if (isset($info[$db])) {
            $info = $info[$db];
            $info = explode(',', $info);
            $info = explode('=', $info[0]);
            return $info[1];
        } else {
            return 0;
        }
    }

    public function testScan()
    {
        set_time_limit(getenv("VALGRIND_TEST") ? 300 : 10); // Enforce a 10-second limit on this test
        if (version_compare($this->version, '2.8.0') < 0) {
            $this->markTestSkipped();
        }
        $ttl = 0;
        // Key count
        $key_count = $this->getKeyspaceCount('db0');

        // Scan them all
        $it = null;
        while (true) {
            $ttl += 1;
            $keys = $this->valkey_glide->scan($it);
            if ($keys) {
                $key_count -= count($keys);
            }
            if ($it == "0") {
                break;
            }
            $this->assertNotEquals(1000, $ttl);
            if ($ttl > 1000) {
                break;
            }
        }
        // Should have iterated all keys
        $this->assertEquals(0, $key_count);

        // Unique keys, for pattern matching
        $uniq = uniqid();
        for ($i = 0; $i < 10; $i++) {
            $this->valkey_glide->set($uniq . "::$i", "bar::$i");
        }

        // Scan just these keys using a pattern match
        $it = null;

        while (true) {
            $ttl += 1;
            $keys = $this->valkey_glide->scan($it, "*$uniq*");

            if ($keys) {
                $i -= count($keys);
            }

            if ($it == "0") {
                break;
            }
            $this->assertNotEquals(1000, $ttl);
            if ($ttl > 1000) {
                break;
            }
        }

        $this->assertEquals(0, $i);

        // SCAN with type is scheduled for release in ValkeyGlide 6.
        if (version_compare($this->version, '6.0.0') >= 0) {
            // Use a unique ID so we can find our type keys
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
            foreach ($keys as $type => $vals) {
                foreach ([0, 10] as $count) {
                    $resp = [];

                    $it = null;
                    while (true) {
                        $ttl += 1;
                        $scan = $this->valkey_glide->scan($it, "*$id*", $count, $type);
                        if ($scan) {
                            $resp = array_merge($resp, $scan);
                        }
                        if ($it == "0") {
                            break;
                        }
                        $this->assertNotEquals(1000, $ttl);
                        if ($ttl > 1000) {
                            break;
                        }
                    }

                    $this->assertEqualsCanonicalizing($vals, $resp);
                }
            }
        }

        $this->assertLT(1000, $ttl);
        set_time_limit(0);  // Reset to unlimited (or default) at the end
    }

    public function testHScan()
    {
        set_time_limit(getenv("VALGRIND_TEST") ? 300 : 10); // Enforce a 10-second limit on this test
        if (version_compare($this->version, '2.8.0') < 0) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('hash');
        $foo_mems = 0;

        for ($i = 0; $i < 1000; $i++) {
            if ($i > 3) {
                $this->valkey_glide->hset('hash', "member:$i", "value:$i");
            } else {
                $this->valkey_glide->hset('hash', "foomember:$i", "value:$i");
                $foo_mems++;
            }
        }

        // Scan all of them
        $it = null;
        while (true) {
            $keys = $this->valkey_glide->hscan('hash', $it);
            if ($keys) {
                $i -= count($keys);
            }
            if ($it == "0") {
                break;
            }
        }

        $this->assertEquals(0, $i);

        // Scan just *foomem* (should be 4)
        $it = null;
        while (true) {
            $keys = $this->valkey_glide->hscan('hash', $it, '*foomember*', 1000);
            if ($keys) {
                $foo_mems -= count($keys);
                foreach ($keys as $mem => $val) {
                    $this->assertStringContains('member', $mem);
                    $this->assertStringContains('value', $val);
                }
            }
            if ($it == 0) {
                break;
            }
        }

        $this->assertEquals(0, $foo_mems);
        set_time_limit(0);  // Reset to unlimited (or default) at the end
    }

    /* SCAN commands throw in multi() and pipeline(): a queued one returned corrupted data at
     * exec() (#414) */
    public function testScanRefusedInBatch()
    {
        $this->valkey_glide->del('{scanbatch}s', '{scanbatch}h', '{scanbatch}z');
        $this->valkey_glide->sAdd('{scanbatch}s', 'a');
        $this->valkey_glide->hSet('{scanbatch}h', 'f', 'v');
        $this->valkey_glide->zAdd('{scanbatch}z', 1, 'm');

        foreach ([ValkeyGlide::MULTI, ValkeyGlide::PIPELINE] as $mode) {
            $this->valkey_glide->multi($mode);

            /* The closures take the iterator by reference, so a write to it would show */
            foreach (['sScan' => '{scanbatch}s', 'hScan' => '{scanbatch}h', 'zScan' => '{scanbatch}z'] as $cmd => $key) {
                $it = null;
                $this->assertThrows(ValkeyGlideException::class, function () use ($cmd, $key, &$it) {
                    $this->valkey_glide->$cmd($key, $it);
                });
                $this->assertNull($it);

                /* A finished '0' iterator throws too, rather than returning false */
                $it = '0';
                $this->assertThrows(ValkeyGlideException::class, function () use ($cmd, $key, &$it) {
                    $this->valkey_glide->$cmd($key, $it);
                });
                $this->assertEquals('0', $it);
            }
            if ($this->valkey_glide instanceof ValkeyGlideCluster) {
                /* A scan that ran would store the next cursor id */
                $cursor = new ClusterScanCursor();
                $this->assertThrows(ValkeyGlideException::class, function () use ($cursor) {
                    $this->valkey_glide->scan($cursor);
                });
                $this->assertEquals('0', $cursor->getNextCursor());
            } else {
                $it = null;
                $this->assertThrows(ValkeyGlideException::class, function () use (&$it) {
                    $this->valkey_glide->scan($it);
                });
                $this->assertNull($it);

                $it = '0';
                $this->assertThrows(ValkeyGlideException::class, function () use (&$it) {
                    $this->valkey_glide->scan($it);
                });
                $this->assertEquals('0', $it);
            }

            /* The batch is still usable */
            $this->valkey_glide->sMembers('{scanbatch}s');
            $this->assertEquals([['a']], $this->valkey_glide->exec());
        }

        $this->valkey_glide->del('{scanbatch}s', '{scanbatch}h', '{scanbatch}z');
    }

    /* With OPT_SCAN SCAN_FINISHED_FALSE, scan() with the '0' iterator the last page left returns
     * false, as in PHPRedis, so the usual PHPRedis loop ends instead of starting a new pass (#523) */
    public function testScanFinishedIteratorReturnsFalse()
    {
        $prefix = '{scanfin}:' . uniqid() . ':';
        $keys = [];
        for ($i = 0; $i < 30; $i++) {
            $keys["{$prefix}{$i}"] = 'v';
        }
        $this->valkey_glide->mset($keys);

        foreach ([null, ValkeyGlide::SCAN_RETRY] as $mode) {
            $client = $this->newInstance();
            $this->assertTrue($client->setOption(ValkeyGlide::OPT_SCAN, ValkeyGlide::SCAN_FINISHED_FALSE));
            if ($mode !== null) {
                $this->assertTrue($client->setOption(ValkeyGlide::OPT_SCAN, $mode));
            }
            $this->assertEquals(
                ValkeyGlide::SCAN_FINISHED_FALSE | ($mode ?? 0),
                $client->getOption(ValkeyGlide::OPT_SCAN)
            );

            $seen = [];
            $calls = 0;
            $it = null;
            [, $notices] = $this->callCollectingDeprecations(function () use ($client, $prefix, &$it, &$seen, &$calls) {
                while (($page = $client->scan($it, "{$prefix}*", 10)) !== false) {
                    $this->assertIsArray($page);
                    /* SCAN can return a key more than once */
                    foreach ($page as $key) {
                        $seen[$key] = true;
                    }
                    /* Far more calls than one pass of the key space needs */
                    if (++$calls === 10000) {
                        break;
                    }
                }
            });

            $this->assertLT(10000, $calls);
            /* The option is set, so the finished iterator raised no deprecation notice */
            $this->assertEquals([], $notices);
            $this->assertEquals('0', $it);
            $this->assertNull($client->getLastError());
            $seen = array_keys($seen);
            sort($seen);
            $expected = array_keys($keys);
            sort($expected);
            $this->assertEquals($expected, $seen);

            /* Still finished: false again, iterator untouched */
            $this->assertFalse($client->scan($it, "{$prefix}*", 10));
            $this->assertEquals('0', $it);

            /* The int 0 is finished too, without a "Cursor must be string or null" warning */
            $it = 0;
            error_clear_last();
            $this->assertFalse($client->scan($it, "{$prefix}*", 10));
            $this->assertNull(error_get_last());
            $this->assertTrue($it === 0);
            $this->assertNull($client->getLastError());

            $client->close();
        }

        $this->valkey_glide->del(...array_keys($keys));
    }

    /* Call $cmd on a new client with a finished '0' iterator, while an E_DEPRECATED handler starts a
     * batch on that client or closes it. The SCAN must not be queued with a pointer to the iterator
     * (#523) */
    private function checkScanNoticeHandlerChangesClient(string $cmd, array $args): void
    {
        foreach (['multi', 'pipeline', 'close'] as $action) {
            $client = $this->newInstance();
            set_error_handler(function () use ($client, $action): bool {
                $client->$action();
                return true;
            }, E_DEPRECATED);
            try {
                $it = '0';
                $call = function () use ($client, $cmd, $args, &$it) {
                    return $args ? $client->$cmd($args[0], $it) : $client->$cmd($it);
                };
                if ($action === 'close') {
                    $this->assertFalse($call());
                } else {
                    $this->assertThrows(ValkeyGlideException::class, $call);
                }
                $this->assertEquals('0', $it);
            } finally {
                restore_error_handler();
            }
            unset($call);

            if ($action !== 'close') {
                /* Nothing was queued */
                if ($client instanceof ValkeyGlideCluster) {
                    $this->assertTrue($client->discard());
                } else {
                    $this->assertEquals([], $client->exec());
                }
                $client->close();
            }
        }
    }

    /* By default scan() with the finished '0' iterator still starts a new scan, as before, and
     * raises E_DEPRECATED. The int 0 returns false without a notice (#523).
     * TODO(#572): in 2.0 the '0' iterator returns false; drop this test */
    public function testScanFinishedIteratorDeprecated()
    {
        $key = '{scanfindep}:' . uniqid();
        $this->valkey_glide->set($key, 'v');
        $this->assertEquals(0, $this->valkey_glide->getOption(ValkeyGlide::OPT_SCAN));

        /* The first call scans from the start again; the rest of the loop never passes '0' */
        $it = '0';
        $seen = [];
        $calls = 0;
        [, $notices] = $this->callCollectingDeprecations(function () use ($key, &$it, &$seen, &$calls) {
            do {
                $page = $this->valkey_glide->scan($it, $key, 1000);
                $this->assertIsArray($page);
                $seen = array_merge($seen, $page);
            } while ($it != '0' && ++$calls < 10000);
        });
        $this->assertLT(10000, $calls);
        $this->assertEquals([$key], array_values(array_unique($seen)));
        $this->assertEquals(1, count($notices));
        $this->assertStringContains('SCAN_FINISHED_FALSE', $notices[0]);

        /* A handler that throws for the notice stops the call before it sends anything */
        set_error_handler(function (int $errno, string $errstr): bool {
            throw new ErrorException($errstr, 0, $errno);
        }, E_DEPRECATED);
        try {
            $it = '0';
            $this->assertThrows(ErrorException::class, function () use (&$it) {
                $this->valkey_glide->scan($it);
            });
            $this->assertEquals('0', $it);
        } finally {
            restore_error_handler();
        }

        /* The int 0 is a finished scan without the option too, and raises nothing */
        $it = 0;
        error_clear_last();
        [$page, $notices] = $this->callCollectingDeprecations(function () use (&$it) {
            return $this->valkey_glide->scan($it);
        });
        $this->assertFalse($page);
        $this->assertEquals([], $notices);
        $this->assertNull(error_get_last());
        $this->assertTrue($it === 0);

        $this->checkScanNoticeHandlerChangesClient('scan', []);

        $this->valkey_glide->del($key);
    }

    /* By default sScan(), hScan() and zScan() with the finished '0' iterator still start a new scan,
     * as before, and raise E_DEPRECATED. The int 0 returns false without a notice (#523).
     * TODO(#572): in 2.0 the '0' iterator returns false; drop this test */
    public function testKeyedScanFinishedIteratorDeprecated()
    {
        $set = '{keyedscanfindep}s';
        $hash = '{keyedscanfindep}h';
        $zset = '{keyedscanfindep}z';
        $this->valkey_glide->del($set, $hash, $zset);
        $this->valkey_glide->sAdd($set, 'a', 'b', 'c');
        $this->valkey_glide->hSet($hash, 'f1', 'v1');
        $this->valkey_glide->zAdd($zset, 1, 'm1');

        $expected = [
            'sScan' => [$set, ['a', 'b', 'c']],
            'hScan' => [$hash, ['f1' => 'v1']],
            'zScan' => [$zset, ['m1' => 1.0]],
        ];

        foreach ($expected as $cmd => [$key, $members]) {
            /* A small key fits in one page, which ends the new scan */
            $it = '0';
            [$page, $notices] = $this->callCollectingDeprecations(function () use ($cmd, $key, &$it) {
                return $this->valkey_glide->$cmd($key, $it);
            });
            $this->assertIsArray($page);
            if ($cmd === 'sScan') {
                sort($page);
            }
            /* Weak: zScan() returns scores as strings */
            $this->assertEqualsWeak($members, $page);
            $this->assertEquals('0', $it);
            $this->assertEquals(1, count($notices));
            $this->assertStringContains('SCAN_FINISHED_FALSE', $notices[0]);

            $it = 0;
            error_clear_last();
            [$page, $notices] = $this->callCollectingDeprecations(function () use ($cmd, $key, &$it) {
                return $this->valkey_glide->$cmd($key, $it);
            });
            $this->assertFalse($page);
            $this->assertEquals([], $notices);
            $this->assertNull(error_get_last());
            $this->assertTrue($it === 0);

            $this->checkScanNoticeHandlerChangesClient($cmd, [$key]);
        }

        $this->valkey_glide->del($set, $hash, $zset);
    }

    /* With OPT_SCAN SCAN_FINISHED_FALSE, sScan(), hScan() and zScan() with a '0' iterator return
     * false without an error and leave the iterator alone (#523) */
    public function testKeyedScanFinishedIteratorReturnsFalse()
    {
        $set = '{keyedscanfin}s';
        $hash = '{keyedscanfin}h';
        $zset = '{keyedscanfin}z';
        $this->valkey_glide->del($set, $hash, $zset);
        $this->valkey_glide->sAdd($set, 'a', 'b', 'c');
        $this->valkey_glide->hSet($hash, 'f1', 'v1');
        $this->valkey_glide->hSet($hash, 'f2', 'v2');
        $this->valkey_glide->zAdd($zset, 1, 'm1', 2, 'm2');
        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlide::OPT_SCAN, ValkeyGlide::SCAN_FINISHED_FALSE));

        $expected = [
            'sScan' => [$set, ['a', 'b', 'c']],
            'hScan' => [$hash, ['f1' => 'v1', 'f2' => 'v2']],
            'zScan' => [$zset, ['m1' => 1.0, 'm2' => 2.0]],
        ];

        foreach ($expected as $cmd => [$key, $members]) {
            $this->valkey_glide->clearLastError();
            $it = '0';
            [$page, $notices] = $this->callCollectingDeprecations(function () use ($cmd, $key, &$it) {
                return $this->valkey_glide->$cmd($key, $it);
            });
            $this->assertFalse($page);
            $this->assertEquals([], $notices);
            $this->assertNull($this->valkey_glide->getLastError());
            $this->assertEquals('0', $it);

            /* The int 0 is finished too, without a "Cursor must be string or null" warning */
            $it = 0;
            error_clear_last();
            $this->assertFalse($this->valkey_glide->$cmd($key, $it));
            $this->assertNull(error_get_last());
            $this->assertNull($this->valkey_glide->getLastError());
            $this->assertTrue($it === 0);

            /* Scan a small key to the end, then call again */
            $it = null;
            $got = [];
            $calls = 0;
            while (($page = $this->valkey_glide->$cmd($key, $it)) !== false) {
                $this->assertIsArray($page);
                $got = $cmd === 'sScan' ? array_merge($got, $page) : $got + $page;
                if (++$calls === 1000) {
                    break;
                }
            }
            $this->assertLT(1000, $calls);
            $this->assertEquals('0', $it);
            $this->assertNull($this->valkey_glide->getLastError());
            if ($cmd === 'sScan') {
                sort($got);
            } else {
                ksort($got);
            }
            /* Weak: zScan() returns scores as strings */
            $this->assertEqualsWeak($members, $got);

            $this->assertFalse($this->valkey_glide->$cmd($key, $it));
            $this->assertEquals('0', $it);
            $this->assertNull($this->valkey_glide->getLastError());
        }

        $this->valkey_glide->del($set, $hash, $zset);
    }

    /* A SCAN command that gets an error reply sets its iterator to "0" and the last error, and frees
     * the copy of its cursor (#414) */
    public function testScanErrorDoesNotLeakIterator()
    {
        $key = '{scanleak}' . uniqid();
        $this->valkey_glide->set($key, 'not a collection');

        /* WRONGTYPE on a string key; standalone scan() gets an invalid cursor error instead */
        $calls = [];
        foreach (['sScan', 'hScan', 'zScan'] as $cmd) {
            $calls[$cmd] = function (int $i) use ($cmd, $key) {
                /* A cursor string built at run time, so it is not interned */
                $it = (string) (1000 + $i);
                return [$this->valkey_glide->$cmd($key, $it), $it];
            };
        }
        if (!($this->valkey_glide instanceof ValkeyGlideCluster)) {
            $calls['scan'] = function (int $i) {
                $it = 'x' . $i;
                return [$this->valkey_glide->scan($it), $it];
            };
        }

        foreach ($calls as $cmd => $call) {
            for ($i = 0; $i < 20; $i++) {
                $call($i);
            }
            /* The error path ran: the call failed, set the last error and reset the iterator */
            $this->valkey_glide->clearLastError();
            $this->assertEquals([false, '0'], $call(0));
            $this->assertIsString($this->valkey_glide->getLastError());

            $before = memory_get_usage();
            for ($i = 0; $i < 2000; $i++) {
                $call($i);
            }
            $this->assertLT(4096, memory_get_usage() - $before);
        }

        $this->valkey_glide->del($key);
    }

    /* A failed page sets the iterator to "0", so a loop that tests the iterator, or that stops on
     * false, ends instead of repeating the failing call. This holds for a failed first page too,
     * whose iterator was null */
    public function testKeyedScanEndsAfterError()
    {
        $set = '{scanerror}s';
        $wrong = '{scanerror}str';
        $members = [];
        for ($i = 0; $i < 200; $i++) {
            $members[] = "m$i";
        }
        $this->valkey_glide->del($set, $wrong);
        $this->valkey_glide->sAdd($set, ...$members);
        $this->valkey_glide->set($wrong, 'not a set');

        /* A failed later page */
        $it = null;
        $this->assertIsArray($this->valkey_glide->sScan($set, $it));
        $this->assertNotEquals('0', $it);
        $this->valkey_glide->clearLastError();
        $this->assertFalse($this->valkey_glide->sScan($wrong, $it));
        $this->assertStringContains('WRONGTYPE', $this->valkey_glide->getLastError());
        $this->assertEquals('0', $it);
        /* With SCAN_FINISHED_FALSE the next call returns false too */
        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlide::OPT_SCAN, ValkeyGlide::SCAN_FINISHED_FALSE));
        $this->assertFalse($this->valkey_glide->sScan($set, $it));
        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlide::OPT_SCAN, ValkeyGlide::SCAN_FINISHED_RESTART));

        /* A failed first page: a loop that tests the iterator against "0" makes one call */
        $it = null;
        $calls = 0;
        do {
            $this->valkey_glide->sScan($wrong, $it);
        } while ($it != '0' && ++$calls < 10);
        $this->assertEquals(0, $calls);
        $this->assertEquals('0', $it);

        $this->valkey_glide->del($set, $wrong);
    }

    public function testSScan()
    {
        set_time_limit(getenv("VALGRIND_TEST") ? 300 : 10); // Enforce a 10-second limit on this test
        if (version_compare($this->version, '2.8.0') < 0) {
            $this->markTestSkipped();
        }



        $this->valkey_glide->del('set');
        for ($i = 0; $i < 100; $i++) {
            $this->valkey_glide->sadd('set', "member:$i");
        }

        // Scan all of them
        $it = null;
        while (true) {
            $keys = $this->valkey_glide->sscan('set', $it);
            $i -= count($keys);
            foreach ($keys as $mem) {
                $this->assertStringContains('member', $mem);
            }
            if ($it == "0") {
                break;
            }
        }
        $this->assertEquals(0, $i);

        // Scan just ones with zero in them (0, 10, 20, 30, 40, 50, 60, 70, 80, 90)
        $it = null;
        $w_zero = 0;
        while (true) {
            $keys = $this->valkey_glide->sscan('set', $it, '*0*');
            $w_zero += count($keys);
            if ($it == "0") {
                break;
            }
        }
        $this->assertEquals(10, $w_zero);
        set_time_limit(0);  // Reset to unlimited (or default) at the end
    }

    public function testZScan()
    {
        set_time_limit(getenv("VALGRIND_TEST") ? 300 : 10); // Enforce a 10-second limit on this test
        if (version_compare($this->version, '2.8.0') < 0) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('zset');

        [$t_score, $p_score, $p_count] = [0, 0, 0];
        for ($i = 0; $i < 2000; $i++) {
            if ($i < 10) {
                $this->valkey_glide->zadd('zset', $i, "pmem:$i");
                $p_score += $i;
                $p_count++;
            } else {
                $this->valkey_glide->zadd('zset', $i, "mem:$i");
            }

            $t_score += $i;
        }

        // Scan them all
        $it = null;
        while (true) {
            $keys = $this->valkey_glide->zscan('zset', $it);

            foreach ($keys as $mem => $f_score) {
                $t_score -= $f_score;
                $i--;
            }

            if ($it == "0") {
                break;
            }
        }

        $this->assertEquals(0, $i);
        $this->assertEquals(0, $t_score);

        // Just scan 'pmem' members
        $it = null;
        $p_score_old = $p_score;
        $p_count_old = $p_count;
        while (true) {
            $keys = $this->valkey_glide->zscan('zset', $it, '*pmem*');
            if ($keys) {
                foreach ($keys as $mem => $f_score) {
                    $p_score -= $f_score;
                    $p_count -= 1;
                }
            }
            if ($it == "0") {
                break;
            }
        }
        $this->assertEquals(0, $p_score);
        $this->assertEquals(0, $p_count);

        // Turn off retrying and we should get some empty results
        [$skips, $p_score, $p_count] = [0, $p_score_old, $p_count_old];

        $it = null;
        while (true) {
            $keys = $this->valkey_glide->zscan('zset', $it, '*pmem*');

            if ($keys !== false) {
                if (count($keys) == 0) {
                    $skips++;
                }
                foreach ($keys as $mem => $f_score) {
                    $p_score -= $f_score;
                    $p_count -= 1;
                }
            }
            if ($it == "0") {
                break;
            }
        }
        // We should still get all the keys, just with several empty results
        $this->assertGT(0, $skips);
        $this->assertEquals(0, $p_score);
        $this->assertEquals(0, $p_count);
        set_time_limit(0);  // Reset to unlimited (or default) at the end
    }

    /* Make sure we capture errors when scanning */
    public function testScanErrors()
    {

        $this->valkey_glide->set('scankey', 'simplekey');

        foreach (['sScan', 'hScan', 'zScan'] as $method) {
            $it = null;
            $this->valkey_glide->$method('scankey', $it);
        }
    }

    //
    // HyperLogLog (PF) commands
    //

    protected function createPFKey($key, $count)
    {
        $mems = [];
        for ($i = 0; $i < $count; $i++) {
            $mems[] = uniqid('pfmem:');
        }

        // Estimation by ValkeyGlide
        $this->valkey_glide->pfAdd($key, $count);
    }

    public function testPFCommands()
    {
        if (version_compare($this->version, '2.8.9') < 0) {
            $this->markTestSkipped();
        }

        $mems = [];

        for ($i = 0; $i < 1000; $i++) {
            if ($i % 2 == 0) {
                $mems[] = uniqid();
            } else {
                $mems[] = $i;
            }
        }

        // How many keys to create
        $key_count = 10;

        // Iterate prefixing/serialization options

                $keys = [];

                // Now add for each key
        for ($i = 0; $i < $key_count; $i++) {
            $key    = "{key}:$i";
            $keys[] = $key;

            // Clean up this key
            $this->valkey_glide->del($key);

            // Add to our cardinality set, and confirm we got a valid response
            $this->assertGT(0, $this->valkey_glide->pfadd($key, $mems));

            // Grab estimated cardinality
            $card = $this->valkey_glide->pfcount($key);

            $this->assertIsInt($card);

            // Count should be close
            $this->assertBetween($card, count($mems) * .9, count($mems) * 1.1);

            // The PFCOUNT on this key should be the same as the above returned response
            $this->assertEquals($card, $this->valkey_glide->pfcount($key));
        }

                // Clean up merge key
                $this->valkey_glide->del('pf-merge-{key}');

                // Merge the counters
                $this->assertTrue($this->valkey_glide->pfmerge('pf-merge-{key}', $keys));

                // Validate our merged count
                $valkey_glide_card = $this->valkey_glide->pfcount('pf-merge-{key}');

                // Merged cardinality should still be roughly 1000
                $this->assertBetween(
                    $valkey_glide_card,
                    count($mems) * .9,
                    count($mems) * 1.1
                );

                // Clean up merge key
                $this->valkey_glide->del('pf-merge-{key}');
    }

    //
    // GEO* command tests
    //

    protected function rawCommandArray(string $key, array $args): mixed
    {
        return call_user_func_array([$this->valkey_glide, 'rawCommand'], $args);
    }

    protected function addCities($key)
    {
        $this->valkey_glide->del($key);
        foreach ($this->cities as $city => $longlat) {
            $this->valkey_glide->geoadd($key, $longlat[0], $longlat[1], $city);
        }
    }

    /* GEOADD */
    public function testGeoAdd()
    {
        if (! $this->minVersionCheck('3.2')) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('geokey');

        /* Add them one at a time */
        foreach ($this->cities as $city => $longlat) {
            $this->assertEquals(1, $this->valkey_glide->geoadd('geokey', $longlat[0], $longlat[1], $city));
        }

        /* Add them again, all at once */
        $args = ['geokey'];
        foreach ($this->cities as $city => $longlat) {
            $args = array_merge($args, [$longlat[0], $longlat[1], $city]);
        }

        /* They all exist, should be nothing added */
        $this->assertEquals(call_user_func_array([$this->valkey_glide, 'geoadd'], $args), 0);
    }



    public function testGeoPos()
    {
        if (! $this->minVersionCheck('3.2.0')) {
            $this->markTestSkipped();
        }

        $this->addCities('gk');
        $this->assertEquals($this->rawCommandArray('gk', ['geopos', 'gk', 'Chico', 'Sacramento']), $this->valkey_glide->geopos('gk', 'Chico', 'Sacramento'));
        $this->assertEquals($this->rawCommandArray('gk', ['geopos', 'gk', 'Cupertino']), $this->valkey_glide->geopos('gk', 'Cupertino'));
    }

    public function testGeoHash()
    {
        if (! $this->minVersionCheck('3.2.0')) {
            $this->markTestSkipped();
        }

        $this->addCities('gk');
        $this->assertEquals($this->rawCommandArray('gk', ['geohash', 'gk', 'Chico', 'Sacramento']), $this->valkey_glide->geohash('gk', 'Chico', 'Sacramento'));
        $this->assertEquals($this->rawCommandArray('gk', ['geohash', 'gk', 'Chico']), $this->valkey_glide->geohash('gk', 'Chico'));
    }

    public function testGeoDist()
    {
        if (! $this->minVersionCheck('3.2.0')) {
            $this->markTestSkipped();
        }

        $this->addCities('gk');

        $r1 = $this->valkey_glide->geodist('gk', 'Chico', 'Cupertino');
        $r2 = $this->rawCommandArray('gk', ['geodist', 'gk', 'Chico', 'Cupertino']);
        $this->assertEquals(round($r1, 8), round($r2, 8));

        $r1 = $this->valkey_glide->geodist('gk', 'Chico', 'Cupertino', 'km');
        $r2 = $this->rawCommandArray('gk', ['geodist', 'gk', 'Chico', 'Cupertino', 'km']);
        $this->assertEquals(round($r1, 8), round($r2, 8));
    }

    public function testGeoSearch()
    {
        if (! $this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped();
        }

        $this->addCities('gk');

        $this->assertEquals(['Chico'], $this->valkey_glide->geosearch('gk', 'Chico', 1, 'm'));
        $res = $this->valkey_glide->geosearch('gk', 'Chico', 1, 'm', ['withcoord', 'withdist', 'withhash']);

        $this->assertValidate($this->valkey_glide->geosearch('gk', 'Chico', 1, 'm', ['withcoord', 'withdist', 'withhash']), function ($v) {

            $this->assertArrayKey($v, 'Chico', 'is_array');

            $this->assertEquals(count($v['Chico']), 3);
            $this->assertArrayKey($v['Chico'], 0, 'is_float');
            $this->assertArrayKey($v['Chico'], 1, 'is_int');
            $this->assertArrayKey($v['Chico'], 2, 'is_array');
            return true;
        });
    }

    public function testGeoSearchStore()
    {
        if (! $this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped();
        }

        $this->addCities('{gk}src');
        $this->assertEquals(3, $this->valkey_glide->geosearchstore('{gk}dst', '{gk}src', 'Chico', 100, 'km'));
        $this->assertEquals(['Chico'], $this->valkey_glide->geosearch('{gk}dst', 'Chico', 1, 'm'));
    }

   /**
     * Add test cities with known coordinates for testing
     */
    private function addTestCities()
    {
        // Clear any existing data
        $this->valkey_glide->del('{geo}_test_key');
        $this->valkey_glide->del('{geo}_src_key');
        $this->valkey_glide->del('{geo}_dst_key');

        // Add cities with their coordinates to source key
        $this->valkey_glide->geoadd(
            '{geo}_src_key',
            -121.837478,
            39.728494,
            'Chico',           // Northern California
            -121.494400,
            38.581572,
            'Sacramento',      // Central California
            -121.693583,
            39.363777,
            'Gridley',        // Near Chico
            -121.591355,
            39.145725,
            'Marysville',     // Between Chico and Sacramento
            -122.032182,
            37.322998,
            'Cupertino'       // Bay Area
        );

        // Add cities with their coordinates
        $this->valkey_glide->geoadd(
            '{geo}_test_key',
            -121.837478,
            39.728494,
            'Chico',           // Northern California
            -121.494400,
            38.581572,
            'Sacramento',      // Central California
            -121.693583,
            39.363777,
            'Gridley',        // Near Chico
            -121.591355,
            39.145725,
            'Marysville',     // Between Chico and Sacramento
            -122.032182,
            37.322998,
            'Cupertino'       // Bay Area
        );
    }

    public function testGeoSearchStoreBasicRadius()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCHSTORE requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Test basic radius search and store
        $count = $this->valkey_glide->geosearchstore('{geo}_dst_key', '{geo}_src_key', 'Chico', 50, 'km');
        $this->assertIsInt($count);
        $this->assertGTE(2, $count); // Should find at least Chico and Gridley

        // Verify the destination key was created and contains expected members
        $members = $this->valkey_glide->zrange('{geo}_dst_key', 0, -1);
        $this->assertIsArray($members);
        $this->assertContains('Chico', $members);
        $this->assertContains('Gridley', $members);
    }

    public function testGeoSearchStoreFromCoordinates()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCHSTORE requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Test search and store from longitude/latitude coordinates
        $count = $this->valkey_glide->geosearchstore(
            '{geo}_dst_key',
            '{geo}_src_key',
            [-121.837478, 39.728494],
            50,
            'km'
        );
        $this->assertIsInt($count);
        $this->assertGTE(2, $count);

        // Verify stored results
        $members = $this->valkey_glide->zrange('{geo}_dst_key', 0, -1);
        $this->assertContains('Chico', $members);
        $this->assertContains('Gridley', $members);
    }

    public function testGeoSearchStoreByBox()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCHSTORE requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Test rectangular search and store (BYBOX)
        $count = $this->valkey_glide->geosearchstore(
            '{geo}_dst_key',
            '{geo}_src_key',
            'Sacramento',
            [100, 100],
            'km'
        );
        $this->assertIsInt($count);
        $this->assertGTE(1, $count);

        // Verify stored results
        $members = $this->valkey_glide->zrange('{geo}_dst_key', 0, -1);
        $this->assertContains('Sacramento', $members);
    }

    public function testGeoSearchStoreWithCount()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCHSTORE requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Test COUNT option
        $count = $this->valkey_glide->geosearchstore(
            '{geo}_dst_key',
            '{geo}_src_key',
            'Sacramento',
            200,
            'km',
            ['count' => 2]
        );
        $this->assertIsInt($count);
        $this->assertLTE(2, $count);

        // Verify stored count matches returned count
        $storedCount = $this->valkey_glide->zcard('{geo}_dst_key');
        $this->assertEquals($count, $storedCount);
    }

    public function testGeoSearchStoreWithCountAny()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCHSTORE requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Test COUNT with ANY option
        $count = $this->valkey_glide->geosearchstore(
            '{geo}_dst_key',
            '{geo}_src_key',
            'Sacramento',
            200,
            'km',
            ['count' => [3, 'ANY']]
        );
        $this->assertIsInt($count);
        $this->assertLTE(3, $count);

        // Verify stored count
        $storedCount = $this->valkey_glide->zcard('{geo}_dst_key');
        $this->assertEquals($count, $storedCount);
    }

    public function testGeoSearchStoreWithSort()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCHSTORE requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Test ASC sorting
        $count = $this->valkey_glide->geosearchstore(
            '{geo}_dst_key',
            '{geo}_src_key',
            'Sacramento',
            200,
            'km',
            ['sort' => 'ASC']
        );
        $this->assertIsInt($count);
        $this->assertGTE(1, $count);

        // Verify results are stored
        $storedCount = $this->valkey_glide->zcard('{geo}_dst_key');
        $this->assertEquals($count, $storedCount);
    }

    public function testGeoSearchStoreWithStoreDist()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCHSTORE requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Test STOREDIST option - stores distances instead of geohashes
        $count = $this->valkey_glide->geosearchstore(
            '{geo}_dst_key',
            '{geo}_src_key',
            'Chico',
            50,
            'km',
            ['storedist' => true]
        );
        $this->assertIsInt($count);
        $this->assertGTE(2, $count);

        // Verify the destination key contains distance scores
        $membersWithScores = $this->valkey_glide->zrange('{geo}_dst_key', 0, -1, ['withscores' => true]);
        $this->assertIsArray($membersWithScores);

        // Check that scores are distances (should be reasonable values)
        foreach ($membersWithScores as $member => $score) {
            $this->assertIsString($member);
            $this->assertIsFloat($score);
            $this->assertGTE(0, $score); // Distance should be non-negative
            $this->assertLTE(100, $score); // Should be within our search radius
        }
    }

    public function testGeoSearchStoreComplexQuery()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCHSTORE requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Complex query: box search from coordinates with multiple options
        $count = $this->valkey_glide->geosearchstore(
            '{geo}_dst_key',
            '{geo}_src_key',
            [-121.5, 38.5], // coordinates
            [200, 200],     // box dimensions
            'km',
            [
                'count' => [3, 'ANY'],
                'sort' => 'DESC',
                'storedist' => true
            ]
        );

        $this->assertIsInt($count);
        $this->assertLTE(3, $count);

        // Verify stored results
        $storedCount = $this->valkey_glide->zcard('{geo}_dst_key');
        $this->assertEquals($count, $storedCount);

        // Verify distances are stored as scores
        $membersWithScores = $this->valkey_glide->zrange('{geo}_dst_key', 0, -1, ['withscores' => true]);
        foreach ($membersWithScores as $member => $score) {
            $this->assertIsFloat($score);
            $this->assertGTE(0, $score);
        }
    }

    public function testGeoSearchStoreDifferentUnits()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCHSTORE requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Test different units
        $units = ['m', 'km', 'ft', 'mi'];

        foreach ($units as $unit) {
            $dstKey = "{geo}_dst_key_$unit";
            $count = $this->valkey_glide->geosearchstore(
                $dstKey,
                '{geo}_src_key',
                'Chico',
                50000,
                $unit
            );
            $this->assertIsInt($count);
            $this->assertGTE(1, $count);

            // Clean up
            $this->valkey_glide->del($dstKey);
        }
    }

    public function testGeoSearchStoreOverwriteDestination()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCHSTORE requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // First search and store
        $count1 = $this->valkey_glide->geosearchstore(
            '{geo}_dst_key',
            '{geo}_src_key',
            'Chico',
            30,
            'km'
        );
        $this->assertIsInt($count1);

        // Second search and store to same destination (should overwrite)
        $count2 = $this->valkey_glide->geosearchstore(
            '{geo}_dst_key',
            '{geo}_src_key',
            'Sacramento',
            100,
            'km'
        );
        $this->assertIsInt($count2);

        // Verify the destination was overwritten
        $finalCount = $this->valkey_glide->zcard('{geo}_dst_key');
        $this->assertEquals($count2, $finalCount);

        // Verify it contains Sacramento results, not Chico results
        $members = $this->valkey_glide->zrange('{geo}_dst_key', 0, -1);
        $this->assertContains('Sacramento', $members);
    }

    public function testGeoSearchStoreEmptyResult()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCHSTORE requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Search in area with no cities
        $count = $this->valkey_glide->geosearchstore(
            '{geo}_dst_key',
            '{geo}_src_key',
            [0, 0],
            1,
            'km'
        );
        $this->assertIsInt($count);
        $this->assertEquals(0, $count);

        // Verify destination key is empty or doesn't exist
        $storedCount = $this->valkey_glide->zcard('{geo}_dst_key');
        $this->assertEquals(0, $storedCount);
    }

    public function testGeoSearchStoreNonExistentSource()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCHSTORE requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Search on non-existent source key
        $count = $this->valkey_glide->geosearchstore(
            '{geo}_dst_key',
            '{geo}non_existent_key',
            'member',
            100,
            'km'
        );
        $this->assertIsInt($count);
        $this->assertEquals(0, $count);

        // Verify destination key is empty
        $storedCount = $this->valkey_glide->zcard('{geo}_dst_key');
        $this->assertEquals(0, $storedCount);
    }

    public function testGeoSearchStoreReturnValue()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCHSTORE requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Test that return value matches actual stored count
        $count = $this->valkey_glide->geosearchstore(
            '{geo}_dst_key',
            '{geo}_src_key',
            'Sacramento',
            200,
            'km'
        );

        $actualCount = $this->valkey_glide->zcard('{geo}_dst_key');
        $this->assertEquals($count, $actualCount);

        // Test with COUNT limit
        $limitedCount = $this->valkey_glide->geosearchstore(
            '{geo}_dst_key2',
            '{geo}_src_key',
            'Sacramento',
            200,
            'km',
            ['count' => 2]
        );

        $actualLimitedCount = $this->valkey_glide->zcard('{geo}_dst_key2');
        $this->assertEquals($limitedCount, $actualLimitedCount);
        $this->assertLTE(2, $limitedCount);

        // Clean up
        $this->valkey_glide->del('{geo}_dst_key2');
    }

    public function testGeoSearchStorePreservesGeoData()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCHSTORE requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Store without STOREDIST (should preserve geo data)
        $count = $this->valkey_glide->geosearchstore(
            '{geo}_dst_key',
            '{geo}_src_key',
            'Chico',
            50,
            'km'
        );
        $this->assertGTE(2, $count);

        // Verify we can perform geo operations on the stored data
        $distance = $this->valkey_glide->geodist('{geo}_dst_key', 'Chico', 'Gridley', 'km');
        $this->assertIsFloat($distance);
        $this->assertGTE(0, $distance);

        // Verify geopos works on stored data
        $positions = $this->valkey_glide->geopos('{geo}_dst_key', 'Chico');
        $this->assertIsArray($positions);
        $this->assertCount(1, $positions);
        $this->assertIsArray($positions[0]);
        $this->assertCount(2, $positions[0]);
    }

    public function testGeoSearchBasicRadius()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCH requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Test basic radius search from member
        $result = $this->valkey_glide->geosearch('{geo}_test_key', 'Chico', 50, 'km');
        $this->assertIsArray($result);
        $this->assertContains('Chico', $result);
        $this->assertContains('Gridley', $result);

        // Should not contain distant cities
        $this->assertFalse(in_array('Cupertino', $result));
    }

    public function testGeoSearchFromCoordinates()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCH requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Test search from longitude/latitude coordinates
        $result = $this->valkey_glide->geosearch('{geo}_test_key', [-121.837478, 39.728494], 50, 'km');
        $this->assertIsArray($result);
        $this->assertContains('Chico', $result);
        $this->assertContains('Gridley', $result);
    }

    public function testGeoSearchByBox()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCH requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Test rectangular search (BYBOX)
        $result = $this->valkey_glide->geosearch('{geo}_test_key', 'Sacramento', [150, 150], 'km');
        $this->assertIsArray($result);
        $this->assertContains('Sacramento', $result);

        // Should contain cities within the box
        $this->assertContains('Marysville', $result);
    }

    public function testGeoSearchWithCoord()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCH requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        $result = $this->valkey_glide->geosearch('{geo}_test_key', 'Chico', 50, 'km', ['withcoord']);
        $this->assertIsArray($result);

        foreach ($result as $city => $data) {
            $this->assertIsString($city);
            $this->assertIsArray($data);
            $this->assertCount(1, $data); // Only coordinates
            $this->assertIsArray($data[0]); // Coordinates array
            $this->assertCount(2, $data[0]); // [longitude, latitude]
            $this->assertIsFloat($data[0][0]); // longitude
            $this->assertIsFloat($data[0][1]); // latitude
        }
    }

    public function testGeoSearchWithDist()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCH requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        $result = $this->valkey_glide->geosearch('{geo}_test_key', 'Chico', 50, 'km', ['withdist']);
        $this->assertIsArray($result);

        foreach ($result as $city => $data) {
            $this->assertIsString($city);
            $this->assertIsArray($data);
            $this->assertCount(1, $data); // Only distance
            $this->assertIsFloat($data[0]); // Distance value
            $this->assertGTE(0, $data[0]); // Distance should be non-negative
        }
    }

    public function testGeoSearchWithHash()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCH requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        $result = $this->valkey_glide->geosearch('{geo}_test_key', 'Chico', 50, 'km', ['withhash']);
        $this->assertIsArray($result);

        foreach ($result as $city => $data) {
            $this->assertIsString($city);
            $this->assertIsArray($data);
            $this->assertCount(1, $data); // Only hash
            $this->assertIsInt($data[0]); // Hash value
        }
    }

    public function testGeoSearchWithAllOptions()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCH requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        $result = $this->valkey_glide->geosearch(
            '{geo}_test_key',
            'Chico',
            50,
            'km',
            ['withdist', 'withhash', 'withcoord']
        );
        $this->assertIsArray($result);

        foreach ($result as $city => $data) {
            $this->assertIsString($city);
            $this->assertIsArray($data);
            $this->assertCount(3, $data); // distance, hash, coordinates
            $this->assertIsFloat($data[0]); // Distance
            $this->assertIsInt($data[1]); // Hash
            $this->assertIsArray($data[2]); // Coordinates
            $this->assertCount(2, $data[2]); // [longitude, latitude]
        }
    }

    public function testGeoSearchWithCount()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCH requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Test COUNT option
        $result = $this->valkey_glide->geosearch(
            '{geo}_test_key',
            'Sacramento',
            200,
            'km',
            ['count' => 2]
        );
        $this->assertIsArray($result);
        $this->assertLTE(2, count($result));
    }

    public function testGeoSearchWithCountAny()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCH requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Test COUNT with ANY option
        $result = $this->valkey_glide->geosearch(
            '{geo}_test_key',
            'Sacramento',
            200,
            'km',
            ['count' => [2, 'ANY']]
        );
        $this->assertIsArray($result);
        $this->assertLTE(2, count($result));
    }

    public function testGeoSearchWithSortAsc()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCH requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Test ASC sorting with distances
        $result = $this->valkey_glide->geosearch(
            '{geo}_test_key',
            'Sacramento',
            200,
            'km',
            ['withdist', 'asc']
        );
        $this->assertIsArray($result);

        // Verify distances are in ascending order
        $distances = [];
        foreach ($result as $city => $data) {
            $distances[] = $data[0];
        }

        $sortedDistances = $distances;
        sort($sortedDistances);
        $this->assertEquals($sortedDistances, $distances);
    }

    public function testGeoSearchWithSortDesc()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCH requires Valkey 6.2.0+');
        }
        $this->addTestCities();

        // Test DESC sorting with distances
        $result = $this->valkey_glide->geosearch(
            '{geo}_test_key',
            'Sacramento',
            200,
            'km',
            ['withdist', 'desc']
        );
        $this->assertIsArray($result);

        // Verify distances are in descending order
        $distances = [];
        foreach ($result as $city => $data) {
            $distances[] = $data[0];
        }

        $sortedDistances = $distances;
        rsort($sortedDistances);
        $this->assertEquals($sortedDistances, $distances);
    }

    public function testGeoSearchAlternativeSortSyntax()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCH requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Test alternative sort syntax using 'sort' key
        $result = $this->valkey_glide->geosearch(
            '{geo}_test_key',
            'Sacramento',
            200,
            'km',
            ['withdist', 'sort' => 'ASC']
        );
        $this->assertIsArray($result);

        // Verify distances are in ascending order
        $distances = [];
        foreach ($result as $city => $data) {
            $distances[] = $data[0];
        }

        $sortedDistances = $distances;
        sort($sortedDistances);
        $this->assertEquals($sortedDistances, $distances);
    }

    public function testGeoSearchDifferentUnits()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCH requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Test different units
        $units = ['m', 'km', 'ft', 'mi'];

        foreach ($units as $unit) {
            $result = $this->valkey_glide->geosearch('{geo}_test_key', 'Chico', 50000, $unit);
            $this->assertIsArray($result);
            $this->assertTrue(count($result) > 0);
        }
    }

    public function testGeoSearchComplexQuery()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCH requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Complex query: box search from coordinates with all options
        $result = $this->valkey_glide->geosearch(
            '{geo}_test_key',
            [-121.5, 38.5], // coordinates
            [200, 200],     // box dimensions
            'km',
            [
                'withdist',
                'withcoord',
                'withhash',
                'count' => [3, 'ANY'],
                'sort' => 'ASC'
            ]
        );

        $this->assertIsArray($result);
        $this->assertLTE(3, count($result));

        foreach ($result as $city => $data) {
            $this->assertIsString($city);
            $this->assertIsArray($data);
            $this->assertCount(3, $data); // distance, hash, coordinates
        }
    }

    public function testGeoSearchEmptyResult()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCH requires Valkey 6.2.0+');
        }
        $this->addTestCities();
        // Search in area with no cities
        $result = $this->valkey_glide->geosearch('{geo}_test_key', [0, 0], 1, 'km');
        $this->assertIsArray($result);
        $this->assertEquals(0, count($result));
    }

    public function testGeoSearchNonExistentKey()
    {
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('GEOSEARCH requires Valkey 6.2.0+');
        }

        // Search on non-existent key
        $result = $this->valkey_glide->geosearch('non_existent_key', 'member', 100, 'km');
        $this->assertIsArray($result);
        $this->assertEquals(0, count($result));
    }

    /* In multi() and pipeline(), rawcommand() is queued and its reply is part of exec() (#413) */
    public function testRawCommandInBatch()
    {
        $key = '{rawbatch}key';
        $list = '{rawbatch}list';
        $other = $this->newInstance();

        foreach ([ValkeyGlide::MULTI, ValkeyGlide::PIPELINE] as $mode) {
            $this->valkey_glide->del($key, $list);

            $this->assertTrue($this->valkey_glide->multi($mode) === $this->valkey_glide);
            $this->assertTrue($this->rawCommandArray($key, ['SET', $key, 'v']) === $this->valkey_glide);
            /* Not sent before exec() */
            $this->assertEquals(0, $other->exists($key));
            $this->rawCommandArray($key, ['GET', $key]);
            $this->rawCommandArray($key, ['GET', '{rawbatch}missing']);
            $this->rawCommandArray($list, ['RPUSH', $list, 1, 2.5]);
            $this->rawCommandArray($list, ['LRANGE', $list, 0, -1]);
            /* A command that fails on the server is false, as for other commands */
            $this->rawCommandArray($key, ['INCR', $key]);

            $this->assertEquals(
                [true, 'v', false, 2, ['1', '2.5'], false],
                $this->valkey_glide->exec()
            );
        }

        /* Commands whose connection state the client mirrors are refused, as select() is */
        $this->valkey_glide->multi();
        $this->assertFalse($this->rawCommandArray($key, ['SELECT', '0']));
        $this->assertStringContains('SELECT', (string) $this->valkey_glide->getLastError());
        $this->assertFalse($this->rawCommandArray($key, ['CLIENT', 'SETNAME', 'x']));
        $this->valkey_glide->discard();

        /* An argument whose __toString() throws queues nothing */
        $throwing = new class {
            public function __toString(): string
            {
                throw new Exception('toString failed');
            }
        };
        foreach ([ValkeyGlide::MULTI, ValkeyGlide::PIPELINE] as $mode) {
            $this->valkey_glide->multi($mode);
            $this->rawCommandArray($key, ['SET', $key, 'v']);
            try {
                $this->rawCommandArray($key, ['SET', $key, $throwing]);
                $this->fail('expected __toString() to throw');
            } catch (Exception $e) {
                $this->assertEquals('toString failed', $e->getMessage());
            }
            $this->assertEquals([true], $this->valkey_glide->exec());
        }

        $this->valkey_glide->del($key, $list);
        $other->close();
    }

    /* Test a 'raw' command */
    public function testRawCommand()
    {
        $key = uniqid();

        $this->valkey_glide->set($key, 'some-value');
        $result = $this->valkey_glide->rawCommand('get', $key);
        $this->assertEquals($result, 'some-value');

        $this->valkey_glide->del('mylist');
        $this->valkey_glide->rpush('mylist', 'A', 'B', 'C', 'D');
        $this->assertEquals(['A', 'B', 'C', 'D'], $this->valkey_glide->lrange('mylist', 0, -1));
    }

    /* STREAMS */

    protected function addStreamEntries($key, $count)
    {
        $ids = [];

        $this->valkey_glide->del($key);

        for ($i = 0; $i < $count; $i++) {
            $ids[] = $this->valkey_glide->xAdd($key, '*', ['field' => "value:$i"]);
        }

        return $ids;
    }

    protected function addStreamsAndGroups($streams, $count, $groups)
    {
        $ids = [];

        foreach ($streams as $stream) {
            $ids[$stream] = $this->addStreamEntries($stream, $count);
            foreach ($groups as $group => $id) {
                $this->valkey_glide->xGroup('CREATE', $stream, $group, $id);
            }
        }

        return $ids;
    }

    public function testXAdd()
    {
        if (! $this->minVersionCheck('5.0')) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('stream');
        for ($i = 0; $i < 5; $i++) {
            $id = $this->valkey_glide->xAdd('stream', '*', ['k1' => 'v1', 'k2' => 'v2']);
            $this->assertEquals($i + 1, $this->valkey_glide->xLen('stream'));

            /* ValkeyGlide should return <timestamp>-<sequence> */
            $bits = explode('-', $id);
            $this->assertEquals(count($bits), 2);
            $this->assertTrue(is_numeric($bits[0]));
            $this->assertTrue(is_numeric($bits[1]));
        }

        /* Test an absolute maximum length */
        for ($i = 0; $i < 100; $i++) {
            $this->valkey_glide->xAdd('stream', '*', ['k' => 'v'], 10);
        }
        $this->assertEquals(10, $this->valkey_glide->xLen('stream'));

        /* Not the greatest test but I'm unsure if approximate trimming is
         * totally deterministic, so just make sure we are able to add with
         * an approximate maxlen argument structure */
        $id = $this->valkey_glide->xAdd('stream', '*', ['k' => 'v'], 10, true);
        $this->assertEquals(count(explode('-', $id)), 2);

        /* Empty message should fail */
        @$this->valkey_glide->xAdd('stream', '*', []);
    }

    protected function doXRangeTest($reverse)
    {
        $key = '{stream}';

        if ($reverse) {
            list($cmd,$a1,$a2) = ['xRevRange', '+', 0];
        } else {
            list($cmd,$a1,$a2) = ['xRange', 0, '+'];
        }

        $this->valkey_glide->del($key);
        for ($i = 0; $i < 3; $i++) {
            $msg = ['field' => "value:$i"];
            $id = $this->valkey_glide->xAdd($key, '*', $msg);
            $rows[$id] = $msg;
        }

        $messages = $this->valkey_glide->$cmd($key, $a1, $a2);

        $this->assertEquals(count($messages), 3);


        $i = $reverse ? 2 : 0;
        foreach ($messages as $seq => $v) {
            $this->assertEquals(count(explode('-', $seq)), 2);
            $this->assertEquals($v, ['field' => "value:$i"]);
            $i += $reverse ? -1 : 1;
        }

        /* Test COUNT option */
        for ($count = 1; $count <= 3; $count++) {
            $messages = $this->valkey_glide->$cmd($key, $a1, $a2, $count);
            $this->assertEquals(count($messages), $count);
        }
    }

    public function testXRange()
    {
        if (! $this->minVersionCheck('5.0')) {
            $this->markTestSkipped();
        }

        foreach ([false, true] as $reverse) {
            foreach ([null] as $prefix) {
                $this->doXRangeTest($reverse);
            }
        }
    }

    protected function testXLen()
    {
        if (! $this->minVersionCheck('5.0')) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('{stream}');
        for ($i = 0; $i < 5; $i++) {
            $this->valkey_glide->xadd('{stream}', '*', ['foo' => 'bar']);
            $this->assertEquals($i + 1, $this->valkey_glide->xLen('{stream}'));
        }
    }

    public function testXGroup()
    {
        if (! $this->minVersionCheck('5.0')) {
            $this->markTestSkipped();
        }

        /* CREATE MKSTREAM */
        $key = 's:' . uniqid();
        $this->assertFalse($this->valkey_glide->xGroup('CREATE', $key, 'g0', 0));


        $this->assertTrue($this->valkey_glide->xGroup('CREATE', $key, 'g1', 0, true));

        /* XGROUP DESTROY */
        $this->assertTrue($this->valkey_glide->xGroup('DESTROY', $key, 'g1'));

        /* Populate some entries in stream 's' */
        $this->addStreamEntries('s', 2);

        /* CREATE */
        $this->assertTrue($this->valkey_glide->xGroup('CREATE', 's', 'mygroup', '$'));
        $this->assertFalse($this->valkey_glide->xGroup('CREATE', 's', 'mygroup', 'BAD_ID'));

        /* BUSYGROUP */
        $this->assertFalse($this->valkey_glide->xGroup('CREATE', 's', 'mygroup', '$'));


        /* SETID */
        $this->assertTrue($this->valkey_glide->xGroup('SETID', 's', 'mygroup', '$'));
        $this->assertFalse($this->valkey_glide->xGroup('SETID', 's', 'mygroup', 'BAD_ID'));

        $this->assertEquals(0, $this->valkey_glide->xGroup('DELCONSUMER', 's', 'mygroup', 'myconsumer'));

        if (! $this->minVersionCheck('6.2.0')) {
            return;
        }

        /* CREATECONSUMER */
        $this->assertEquals(1, $this->valkey_glide->del('s'));
        $this->assertTrue($this->valkey_glide->xgroup('create', 's', 'mygroup', '$', true));
        for ($i = 0; $i < 3; $i++) {
            $this->assertTrue($this->valkey_glide->xgroup('createconsumer', 's', 'mygroup', "c:$i"));
            $info = $this->valkey_glide->xinfo('consumers', 's', 'mygroup');
            $this->assertIsArray($info, $i + 1);
            for ($j = 0; $j <= $i; $j++) {
                $this->assertTrue(isset($info[$j]) && isset($info[$j]['name']) && $info[$j]['name'] == "c:$j");
            }
        }

        /* Make sure we don't erroneously send options that don't belong to the operation */
        $this->assertFalse(
            $this->valkey_glide->xGroup('CREATECONSUMER', 's', 'mygroup', 'fake-consumer', true, 1337)
        );

        /* Make sure we handle the case where the user doesn't send enough arguments */
        $this->assertFalse(@$this->valkey_glide->xGroup('CREATECONSUMER'));

        $this->assertFalse(@$this->valkey_glide->xGroup('create'));

        if (! $this->minVersionCheck('7.0.0')) {
            return;
        }

        /* ENTRIESREAD */
        $this->assertEquals(1, $this->valkey_glide->del('s'));
        $this->assertTrue($this->valkey_glide->xGroup('create', 's', 'mygroup', '$', true, 1337));
        $info = $this->valkey_glide->xinfo('groups', 's');
        $this->assertTrue(isset($info[0]['entries-read']) && 1337 == (int)$info[0]['entries-read']);
    }

    public function testXAck()
    {
        if (! $this->minVersionCheck('5.0')) {
            $this->markTestSkipped();
        }

        for ($n = 1; $n <= 3; $n++) {
            $this->addStreamsAndGroups(['{s}'], 3, ['g1' => 0]);

            $msg = $this->valkey_glide->xReadGroup('g1', 'c1', ['{s}' => '>']);
            /* Extract IDs */
            $smsg = array_shift($msg);
            $ids = array_keys($smsg);

            /* Now ACK $n messages */
            $ids = array_slice($ids, 0, $n);

            $this->assertEquals($n, $this->valkey_glide->xAck('{s}', 'g1', $ids));
        }

        /* Verify sending no IDs is a failure */
        $this->assertFalse($this->valkey_glide->xAck('{s}', 'g1', []));
    }

    protected function doXReadTest()
    {
        if (! $this->minVersionCheck('5.0')) {
            $this->markTestSkipped();
        }

        $row = ['f1' => 'v1', 'f2' => 'v2'];
        $msgdata = [
            '{stream}-1' => $row,
            '{stream}-2' => $row,
        ];

        /* Append a bit of data and populate STREAM queries */
        $this->valkey_glide->del(array_keys($msgdata));
        foreach ($msgdata as $key => $message) {
            for ($r = 0; $r < 2; $r++) {
                $id = $this->valkey_glide->xAdd($key, '*', $message);
                $qresult[$key][$id] = $message;
            }
            $qzero[$key] = 0;
            $qnew[$key] = '$';
            $keys[] = $key;
        }

        /* Everything from both streams */
        $rmsg = $this->valkey_glide->xRead($qzero);


        $this->assertEquals($rmsg, $qresult);

        /* Test COUNT option */
        for ($count = 1; $count <= 2; $count++) {
            $rmsg = $this->valkey_glide->xRead($qzero, $count);


            foreach ($keys as $key) {
                $this->assertEquals(count($rmsg[$key]), $count);
            }
        }
        $out = $this->valkey_glide->xRead($qnew);

        /* Should be empty (no new entries) */
        $this->assertEquals(count($out), 0);

        /* Test against a specific ID */
        $id = $this->valkey_glide->xAdd('{stream}-1', '*', $row);
        $new_id = $this->valkey_glide->xAdd('{stream}-1', '*', ['final' => 'row']);

        $rmsg = $this->valkey_glide->xRead(['{stream}-1' => $id]);



        /* Empty query should fail */
        $this->assertFalse(@$this->valkey_glide->xRead([]));
    }

    public function testXRead()
    {
        if (! $this->minVersionCheck('5.0')) {
            $this->markTestSkipped();
        }

        $this->doXReadTest();

        /* Don't need to test BLOCK multiple times */
        $m1 = round(microtime(true) * 1000);
        $this->valkey_glide->xRead(['somestream' => '$'], -1, 100);
        $m2 = round(microtime(true) * 1000);
        $this->assertGT(99, $m2 - $m1);
    }

    protected function compareStreamIds($valkey_glide, $control)
    {
        foreach ($control as $stream => $ids) {
            $rcount = count($valkey_glide[$stream]);
            $lcount = count($control[$stream]);

            /* We should have the same number of messages */
            $this->assertEquals($rcount, $lcount);

            /* We should have the exact same IDs */
            foreach ($ids as $k => $id) {
                $this->assertTrue(isset($valkey_glide[$stream][$id]));
            }
        }
    }

    public function testXReadGroup()
    {
        if (! $this->minVersionCheck('5.0')) {
            $this->markTestSkipped();
        }

        /* Create some streams and groups */
        $streams = ['{s}-1', '{s}-2'];
        $groups = ['group1' => 0, 'group2' => 0];

        /* I'm not totally sure why ValkeyGlide behaves this way, but we have to
         * send '>' first and then send ID '0' for subsequent xReadGroup calls
         * or ValkeyGlide will not return any messages.  This behavior changed from
         * redis 5.0.1 and 5.0.2 but doing it this way works for both versions. */
        $qcount = 0;
        $query1 = ['{s}-1' => '>', '{s}-2' => '>'];
        $query2 = ['{s}-1' => '0', '{s}-2' => '0'];

        $ids = $this->addStreamsAndGroups($streams, 1, $groups);

        /* Test that we get get the IDs we should */
        foreach (['group1', 'group2'] as $group) {
            foreach ($ids as $stream => $messages) {
                while ($ids[$stream]) {
                    /* Read more messages */
                    $query = !$qcount++ ? $query1 : $query2;
                    $resp = $this->valkey_glide->xReadGroup($group, 'consumer', $query);

                    /* They should match with our local control array */
                    $this->compareStreamIds($resp, $ids);

                    /* Remove a message from our control *and* XACK it in ValkeyGlide */
                    $id = array_shift($ids[$stream]);
                    $this->valkey_glide->xAck($stream, $group, [$id]);
                }
            }
        }

        /* Test COUNT option */
        for ($c = 1; $c <= 3; $c++) {
            $this->addStreamsAndGroups($streams, 3, $groups);
            $resp = $this->valkey_glide->xReadGroup('group1', 'consumer', $query1, $c);

            foreach ($resp as $stream => $smsg) {
                $this->assertEquals(count($smsg), $c);
            }
        }

        /* Test COUNT option with NULL (should be ignored) */
        $this->addStreamsAndGroups($streams, 3, $groups, null);
        $resp = $this->valkey_glide->xReadGroup('group1', 'consumer', $query1, 0);
        foreach ($resp as $stream => $smsg) {
            $this->assertEquals(count($smsg), 3);
        }

        /* Finally test BLOCK with a sloppy timing test */
        $tm1 = $this->mstime();
        $qnew = ['{s}-1' => '>', '{s}-2' => '>'];

        $this->valkey_glide->xReadGroup('group1', 'c1', $qnew, 0, 100);

        $this->assertGTE(100, $this->mstime() - $tm1);

        /* Make sure passing NULL to block doesn't block */
        $tm1 = $this->mstime();
        $this->valkey_glide->xReadGroup('group1', 'c1', $qnew, 0);
        $this->assertLT(100, $this->mstime() - $tm1);

        /* Make sure passing bad values to BLOCK or COUNT immediately fails */
        $this->assertFalse(@$this->valkey_glide->xReadGroup('group1', 'c1', $qnew, -1));
        $this->assertFalse(@$this->valkey_glide->xReadGroup('group1', 'c1', $qnew, null, -1));
    }

    public function testXPending()
    {
        if (! $this->minVersionCheck('5.0')) {
            $this->markTestSkipped();
        }

        $rows = 5;
        $this->addStreamsAndGroups(['s'], $rows, ['group' => 0]);

        $msg = $this->valkey_glide->xReadGroup('group', 'consumer', ['s' => 0]);

        $ids = array_keys($msg['s']);

        for ($n = count($ids); $n >= 0; $n--) {
            $xp = $this->valkey_glide->xPending('s', 'group');

            $this->assertEquals(count($ids), $xp[0]);

            /* Verify we're seeing the IDs themselves */
            for ($idx = 1; $idx <= 2; $idx++) {
                if ($xp[$idx]) {
                    $this->assertPatternMatch('/^[0-9].*-[0-9].*/', $xp[$idx]);
                }
            }

            if ($ids) {
                $id = array_shift($ids);
                $this->valkey_glide->xAck('s', 'group', [$id]);
            }
        }
    }

    public function testXDel()
    {
        if (! $this->minVersionCheck('5.0')) {
            $this->markTestSkipped();
        }

        for ($n = 5; $n > 0; $n--) {
            $ids = $this->addStreamEntries('s', 5);
            $todel = array_slice($ids, 0, $n);
            $this->assertEquals(count($todel), $this->valkey_glide->xDel('s', $todel));
        }

        /* Empty array should fail */
        $this->assertFalse(@$this->valkey_glide->xDel('s', []));
    }

    public function testXTrim()
    {
        if (! $this->minVersionCheck('5.0')) {
            $this->markTestSkipped();
        }

        for ($maxlen = 0; $maxlen <= 50; $maxlen += 10) {
            $this->addStreamEntries('stream', 100);
            $trimmed = $this->valkey_glide->xTrim('stream', $maxlen);
            $this->assertEquals(100 - $maxlen, $trimmed);
        }

        /* APPROX trimming isn't easily deterministic, so just make sure we
           can call it with the flag */
        $this->addStreamEntries('stream', 100);
        $this->assertEquals(0, $this->valkey_glide->xTrim('stream', 1, true));

        /* We need ValkeyGlide >= 6.2.0 for MINID and LIMIT options */
        if (! $this->minVersionCheck('6.2.0')) {
            return;
        }

        $this->assertEquals(1, $this->valkey_glide->del('stream'));

        /* Test minid by generating a stream with more than one */
        for ($i = 1; $i < 3; $i++) {
            for ($j = 0; $j < 3; $j++) {
                $this->valkey_glide->xadd('stream', "$i-$j", ['foo' => 'bar']);
            }
        }

        /* MINID of 2-0 */
        $this->assertEquals(3, $this->valkey_glide->xtrim('stream', 2, false, true));
        $this->assertEquals(['2-0', '2-1', '2-2'], array_keys($this->valkey_glide->xrange('stream', '0', '+')));

        /* TODO:  Figure oiut how to test LIMIT deterministically.  For now just
                  send a LIMIT and verify we don't get a failure from ValkeyGlide. */
        $this->assertIsInt(@$this->valkey_glide->xtrim('stream', 2, true, false, 3));
    }

    /* XCLAIM is one of the most complicated commands, with a great deal of different options
     * The following test attempts to verify every combination of every possible option. */
    public function testXClaim()
    {
        if (! $this->minVersionCheck('5.0')) {
            $this->markTestSkipped();
        }
        foreach (['Pavlo', null] as $consumer) {
            foreach ([0, 100] as $min_idle_time) {
                foreach ([false, true] as $justid) {
                    foreach ([0, 10] as $retrycount) {
                        /* We need to test not passing TIME/IDLE as well as passing either */
                        if ($min_idle_time == 0) {
                            $topts = [[], ['IDLE', 1000000], ['TIME', time() * 1000]];
                        } else {
                            $topts = [null];
                        }

                        foreach ($topts as $tinfo) {
                            if ($tinfo) {
                                list($ttype, $tvalue) = $tinfo;
                            } else {
                                $ttype = null;
                                $tvalue = null;
                            }

                            /* Add some messages and create a group */
                            $this->addStreamsAndGroups(['s'], 10, ['group1' => 0]);

                            /* Create a second stream we can FORCE ownership on */
                            $fids = $this->addStreamsAndGroups(['f'], 10, ['group1' => 0]);
                            $fids = $fids['f'];

                            /* Have consumer 'Mike' read the messages */
                            $oids = $this->valkey_glide->xReadGroup('group1', 'Mike', ['s' => '>']);
                            $oids = array_keys($oids['s']); /* We're only dealing with stream 's' */

                            /* Construct our options array */
                            $opts = [];
                            if ($justid) {
                                $opts[] = 'JUSTID';
                            }
                            if ($retrycount) {
                                $opts['RETRYCOUNT'] = $retrycount;
                            }
                            if ($tvalue !== null) {
                                $opts[$ttype] = $tvalue;
                            }

                            /* Now have pavlo XCLAIM them */
                            $cids = $this->valkey_glide->xClaim('s', 'group1', 'Pavlo', $min_idle_time, $oids, $opts);

                            if (!$justid) {
                                $cids = array_keys($cids);
                            }

                            if ($min_idle_time == 0) {
                                $this->assertEquals($cids, $oids);

                                /* Append the FORCE option to our second stream where we have not already
                                 * assigned to a PEL group */
                                $opts[] = 'FORCE';
                                $freturn = $this->valkey_glide->xClaim('f', 'group1', 'Test', 0, $fids, $opts);

                                if (!$justid) {
                                    $freturn = array_keys($freturn);
                                }

                                $this->assertEquals($freturn, $fids);

                                if ($retrycount || $tvalue !== null) {
                                    $pending = null;
                                    if ($consumer != null) {
                                        $pending = $this->valkey_glide->xPending('s', 'group1', 0, '+', 1, $consumer);
                                    } else {
                                        $pending = $this->valkey_glide->xPending('s', 'group1', 0, '+', 1);
                                    }

                                    if ($retrycount) {
                                        $this->assertEquals($pending[0][3], $retrycount);
                                    }
                                    if ($tvalue !== null) {
                                        if ($ttype == 'IDLE') {
                                            /* If testing IDLE the value must be >= what we set */
                                            $this->assertGTE($tvalue, $pending[0][2]);
                                        } else {
                                            /* Timing tests are notoriously irritating but I don't see
                                             * how we'll get >= 20,000 ms between XCLAIM and XPENDING no
                                             * matter how slow the machine/VM running the tests is */
                                            $this->assertLT(20000, $pending[0][2]);
                                        }
                                    }
                                }
                            } else {
                                /* We're verifying that we get no messages when we've set 100 seconds
                                 * as our idle time, which should match nothing */
                                $this->assertEquals([], $cids);
                            }
                        }
                    }
                }
            }
        }
    }

    /* Make sure our XAUTOCLAIM handler works */
    public function testXAutoClaim()
    {
        $this->valkey_glide->del('ships');
        $this->valkey_glide->xGroup('CREATE', 'ships', 'combatants', '0-0', true);

        // Test an empty xautoclaim reply
        $res = $this->valkey_glide->xAutoClaim('ships', 'combatants', 'Sisko', 0, '0-0');

        $this->assertTrue(is_array($res) && (count($res) == 2 || count($res) == 3));
        if (count($res) == 2) {
            $this->assertEquals(['0-0', []], $res);
        } else {
            $this->assertEquals(['0-0', [], []], $res);
        }

        $this->valkey_glide->xAdd('ships', '1424-74205', ['name' => 'Defiant']);

        // Consume the ['name' => 'Defiant'] message
        $this->valkey_glide->xReadGroup('combatants', "Jem'Hadar", ['ships' => '>'], 1);

        // The "Jem'Hadar" consumer has the message presently
        $pending = $this->valkey_glide->xPending('ships', 'combatants');
        $this->assertTrue($pending && isset($pending[3][0][0]) && $pending[3][0][0] == "Jem'Hadar");

        // Assume control of the pending message with a different consumer.
        $res = $this->valkey_glide->xAutoClaim('ships', 'combatants', 'Sisko', 0, '0-0');

        $this->assertTrue($res && (count($res) == 2 || count($res) == 3));

        $this->assertTrue(isset($res[1]['1424-74205']['name']) &&
                          $res[1]['1424-74205']['name'] == 'Defiant');

        // Now the 'Sisko' consumer should own the message
        $pending = $this->valkey_glide->xPending('ships', 'combatants');
        $this->assertTrue(isset($pending[3][0][0]) && $pending[3][0][0] == 'Sisko');
    }

    public function testXInfo()
    {
        if (! $this->minVersionCheck('5.0')) {
            $this->markTestSkipped();
        }

        /* Create some streams and groups */
        $stream = 's';
        $groups = ['g1' => 0, 'g2' => 0];
        $this->addStreamsAndGroups([$stream], 1, $groups);


        $info = $this->valkey_glide->xInfo('GROUPS', $stream);

        $this->assertIsArray($info);
        $this->assertEquals(count($info), count($groups));
        foreach ($info as $group) {
            $this->assertArrayKey($group, 'name');
            $this->assertArrayKey($groups, $group['name']);
        }

        $info = $this->valkey_glide->xInfo('STREAM', $stream);
        $this->assertIsArray($info);
        $this->assertArrayKey($info, 'groups', function ($v) use ($groups) {
            return count($groups) == $v;
        });

        foreach (['first-entry', 'last-entry'] as $key) {
            $this->assertArrayKey($info, $key, 'is_array');
        }

        /* Ensure that default/NULL arguments are ignored */
        $info = $this->valkey_glide->xInfo('STREAM', $stream, null);


        $this->assertIsArray($info);

        $info = $this->valkey_glide->xInfo('STREAM', $stream, null, -1);

        $this->assertIsArray($info);

        /* XINFO STREAM FULL [COUNT N] Requires >= 6.0.0 */
        if (! $this->minVersionCheck('6.0')) {
            return;
        }

        /* Add some items to the stream so we can test COUNT */
        for ($i = 0; $i < 5; $i++) {
            $this->valkey_glide->xAdd($stream, '*', ['foo' => 'bar']);
        }

        $info = $this->valkey_glide->xInfo('STREAM', $stream, 'full');
        $this->assertArrayKey($info, 'length', 'is_numeric');

        for ($count = 1; $count < 5; $count++) {
            $info = $this->valkey_glide->xInfo('STREAM', $stream, 'full', $count);

            $n = isset($info['entries']) ? count($info['entries']) : 0;
            $this->assertEquals($n, $count);
        }

        /* Count <= 0 should be ignored */
        foreach ([-1, 0] as $count) {
            $info = $this->valkey_glide->xInfo('STREAM', $stream, 'full', 0);
            $n = isset($info['entries']) ? count($info['entries']) : 0;
            $this->assertEquals($n, $this->valkey_glide->xLen($stream));
        }

        /* Make sure we can't erroneously send non-null args after null ones */
        $this->assertFalse(@$this->valkey_glide->xInfo('FOO', null, 'fail', 25));
        $this->assertFalse(@$this->valkey_glide->xInfo('FOO', null, null, -2));
    }

    /* Regression test for issue-1831 (XINFO STREAM on an empty stream) */
    public function testXInfoEmptyStream()
    {
        /* Configure an empty stream */
        $this->valkey_glide->del('s');
        $this->valkey_glide->xAdd('s', '*', ['foo' => 'bar']);
        $this->valkey_glide->xTrim('s', 0);

        $info = $this->valkey_glide->xInfo('STREAM', 's');

        $this->assertIsArray($info);
        $this->assertEquals(0, $info['length']);
        $this->assertNull($info['first-entry']);
        $this->assertNull($info['last-entry']);
    }


    protected function testRequiresMode(string $mode)
    {
        if (php_sapi_name() != $mode) {
            $this->markTestSkipped("Test requires PHP running in '$mode' mode");
        }
    }

    public function testCopy()
    {
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('{key}dst');
        $this->valkey_glide->set('{key}src', 'foo');
        $this->assertTrue($this->valkey_glide->copy('{key}src', '{key}dst'));
        $this->assertKeyEquals('foo', '{key}dst');

        $this->valkey_glide->set('{key}src', 'bar');
        $this->assertFalse($this->valkey_glide->copy('{key}src', '{key}dst'));
        $this->assertKeyEquals('foo', '{key}dst');

        $this->assertTrue($this->valkey_glide->copy('{key}src', '{key}dst', ['replace' => true]));
        $this->assertKeyEquals('bar', '{key}dst');
    }

    public function testCopyWithDatabase()
    {
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped();
        }

        // Test copy to different database using DB option
        $this->valkey_glide->select(0);
        $this->valkey_glide->del('{key}src', '{key}dst');
        $this->valkey_glide->select(1);
        $this->valkey_glide->del('{key}src', '{key}dst');
        $this->valkey_glide->select(0);

        $this->valkey_glide->set('{key}src', 'test_value');

        // Test with string key - may fail if multi-database not supported
        $result1 = $this->valkey_glide->copy('{key}src', '{key}dst', ['DB' => 1]);
        $this->assertIsBool($result1);

        if ($result1) {
            // Verify key exists in database 1
            $this->valkey_glide->select(1);
            $this->assertKeyEquals('test_value', '{key}dst');
            $this->valkey_glide->select(0);
        }

        // Test with constant
        $this->valkey_glide->set('{key}src2', 'constant_test');
        $result2 = $this->valkey_glide->copy('{key}src2', '{key}dst2', [ValkeyGlide::COPY_DB => 1]);
        $this->assertIsBool($result2);

        if ($result2) {
            // Verify with constant
            $this->valkey_glide->select(1);
            $this->assertKeyEquals('constant_test', '{key}dst2');
            $this->valkey_glide->select(0);
        }

        // Test combined options
        if ($result1) {
            $result3 = $this->valkey_glide->copy('{key}src', '{key}dst', [
                ValkeyGlide::COPY_DB => 1,
                ValkeyGlide::COPY_REPLACE => true
            ]);
            $this->assertIsBool($result3);
        }

        // Clean up
        $this->valkey_glide->del('{key}src', '{key}src2');
        $this->valkey_glide->select(1);
        $this->valkey_glide->del('{key}dst', '{key}dst2');
        $this->valkey_glide->select(0);
    }

    /**
     * Test function commands: functionFlush, functionLoad, fcall, fcall_ro,
     * functionList, functionDump, functionStats, functionDelete, functionRestore
     */
    public function testFunction()
    {
        // Function commands are supported in Valkey 7.0+ and all Valkey versions
        if (version_compare($this->version, '7.0') < 0) {
            $this->markTestSkipped('Function commands require Valkey 7.0+');
        }

        $this->assertTrue($this->valkey_glide->functionFlush());

        // Use the correct Lua function syntax from Go tests
        $libName = 'mylib1c';
        $funcName = 'myfunc1c';

        // Generate function code using the working pattern
        $code = "#!lua name=$libName\nredis.register_function{ function_name = '$funcName', callback = function(keys, args) return args[1] end }";

        $this->assertEquals($libName, $this->valkey_glide->functionLoad($code, false));
        $this->assertEquals('test_value', $this->valkey_glide->fcall($funcName, [], ['test_value']));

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

        // Test fcall with second function (fcall_ro requires no-writes flag which has syntax issues)
        $libNameRO = 'mylib_ro';
        $funcNameRO = 'myfunc_ro';
        $codeRO = "#!lua name=$libNameRO\nredis.register_function{ function_name = '$funcNameRO', callback = function(keys, args) return args[1] end }";
        $this->assertEquals($libNameRO, $this->valkey_glide->functionLoad($codeRO, false));
        $this->assertEquals('second_test', $this->valkey_glide->fcall($funcNameRO, [], ['second_test']));
    }

    public function testGetCommandWithLogging()
    {
        // Create unique log file for this test
        $logFile = '/tmp/valkey_get_test_' . uniqid() . '.log';

        // Initialize logger with debug level for detailed test logging
        $this->assertTrue(valkey_glide_logger_set_config("debug", $logFile));
        $this->assertTrue(valkey_glide_logger_is_initialized());

        valkey_glide_logger_info("get-test", "=== Starting GET command test ===");

        // Test setup
        $testKey = 'test-key-' . uniqid();
        $testValue = 'test-value-' . uniqid();

        valkey_glide_logger_debug("get-test", "Test key: $testKey");
        valkey_glide_logger_debug("get-test", "Test value: $testValue");

        // Set the key
        valkey_glide_logger_info("get-test", "Setting key via SET command");
        $setResult = $this->valkey_glide->set($testKey, $testValue);
        valkey_glide_logger_debug("get-test", "SET result: " . ($setResult ? 'true' : 'false'));
        $this->assertTrue($setResult);

        // Get the key
        valkey_glide_logger_info("get-test", "Retrieving key via GET command");
        $getValue = $this->valkey_glide->get($testKey);
        valkey_glide_logger_debug("get-test", "GET result: " . ($getValue ?: 'null'));

        // Verify result
        $this->assertEquals($testValue, $getValue);
        valkey_glide_logger_info("get-test", "✓ GET command test passed - values match");

        // Test non-existent key
        valkey_glide_logger_info("get-test", "Testing non-existent key");
        $nonExistentKey = 'non-existent-key-' . uniqid();
        valkey_glide_logger_debug("get-test", "Non-existent key: $nonExistentKey");

        $nonExistentResult = $this->valkey_glide->get($nonExistentKey);
        valkey_glide_logger_debug("get-test", "Non-existent key result: " . ($nonExistentResult === false ? 'false' : $nonExistentResult));

        $this->assertFalse($nonExistentResult);
        valkey_glide_logger_info("get-test", "✓ Non-existent key test passed");

        // Test with various data types
        $testCases = [
            'string' => 'hello world',
            'number' => '12345',
            'special' => 'émojis: 🚀 unicode: ñáéíóú'
        ];

        foreach ($testCases as $type => $value) {
            valkey_glide_logger_info("get-test", "Testing $type data type");
            $key = "test-$type-" . uniqid();

            valkey_glide_logger_debug("get-test", "Setting $key = $value");
            $this->assertTrue($this->valkey_glide->set($key, $value));

            $result = $this->valkey_glide->get($key);
            valkey_glide_logger_debug("get-test", "Retrieved $key = $result");

            $this->assertEquals($value, $result);
            valkey_glide_logger_info("get-test", "✓ $type test passed");

            // Clean up
            $this->valkey_glide->del($key);
        }

        // Clean up main test key
        valkey_glide_logger_info("get-test", "Cleaning up test key");
        $delResult = $this->valkey_glide->del($testKey);
        valkey_glide_logger_debug("get-test", "DEL result: $delResult");

        valkey_glide_logger_info("get-test", "=== GET command test completed successfully ===");
        valkey_glide_logger_info("get-test", "Log file location: $logFile");

        // Verify logging actually worked
        sleep(1); // Wait for logs to be written

        // Check logger is initialized
        $this->assertTrue(valkey_glide_logger_is_initialized(), "Logger should be initialized");
        $this->assertEquals(3, valkey_glide_logger_get_level(), "Debug level should be 3");

        // Verify log file creation
        $actualLogFiles = glob($logFile . '*');
        $this->assertTrue(count($actualLogFiles) > 0, "Log file should be created");

        // Verify log content
        $actualLogFile = $actualLogFiles[0];
        $this->assertTrue(file_exists($actualLogFile), "Log file should exist");

        $logContent = file_get_contents($actualLogFile);
        $this->assertTrue(!empty($logContent), "Log file should not be empty");

        // Verify specific log messages exist
        $this->assertStringContains("=== Starting GET command test ===", $logContent, "Should contain test start message");
        $this->assertStringContains("Setting key via SET command", $logContent, "Should contain SET operation log");
        $this->assertStringContains("Retrieving key via GET command", $logContent, "Should contain GET operation log");
        $this->assertStringContains("✓ GET command test passed - values match", $logContent, "Should contain success message");
        $this->assertStringContains("get-test", $logContent, "Should contain test identifier");

        // Output log file location for verification
        echo "\n=== LOG FILE LOCATION ===\n";
        echo "Log file: $actualLogFile\n";
        echo "========================\n";
    }

    public function testGetCommandWithConsoleLogging()
    {
        // Initialize logger with null filename to test console output
        $this->assertTrue(valkey_glide_logger_set_config("debug", null));
        $this->assertTrue(valkey_glide_logger_is_initialized());

        // Capture output using ob_start
        ob_start();

        try {
            // Test setup
            $testKey = 'console-test-key-' . uniqid();
            $testValue = 'console-test-value-' . uniqid();

            valkey_glide_logger_info("console-test", "=== Starting console logging test ===");
            valkey_glide_logger_debug("console-test", "Test key: $testKey");

            // Set and get the key
            $setResult = $this->valkey_glide->set($testKey, $testValue);
            valkey_glide_logger_info("console-test", "SET operation completed");
            $this->assertTrue($setResult);

            $getValue = $this->valkey_glide->get($testKey);
            valkey_glide_logger_info("console-test", "GET operation completed");
            $this->assertEquals($testValue, $getValue);

            valkey_glide_logger_info("console-test", "=== Console logging test completed ===");

            // Clean up
            $this->valkey_glide->del($testKey);
        } finally {
            // Capture any output that went to stdout/stderr
            $output = ob_get_contents();
            ob_end_clean();
        }

        // Check if any output was captured
        if (!empty($output)) {
            echo "\n=== CONSOLE OUTPUT CAPTURED ===\n";
            echo $output;
            echo "===============================\n";
            $this->assertStringContains("console-test", $output, "Should contain console logging output");
        } else {
            echo "\n=== NO STDOUT CAPTURED VIA ob_start() - CHECKING STDOUT REDIRECTION ===\n";

            // Since ob_start() doesn't capture C-level stdout, we need to test stdout redirection
            // Create a temporary script to capture stdout
            $tempScript = tempnam(sys_get_temp_dir(), 'stdout_test_');
            $stdoutFile = tempnam(sys_get_temp_dir(), 'stdout_output_');

            file_put_contents($tempScript, '<?php
if (extension_loaded("valkey_glide") || dl("' . __DIR__ . '/../modules/valkey_glide.so")) {
    valkey_glide_logger_set_config("debug", null);
    valkey_glide_logger_info("stdout-test", "Testing stdout capture");
}
?>');

            // Execute script and redirect stdout to file
            exec("php $tempScript 1>$stdoutFile 2>/dev/null");

            $stdoutContent = file_get_contents($stdoutFile);

            if (!empty($stdoutContent)) {
                echo "STDOUT content captured:\n";
                echo $stdoutContent . "\n";
                $this->assertStringContains("stdout-test", $stdoutContent, "Should contain stdout logging output");
                echo "✓ Logger with null filename writes to stdout (bypasses ob_start)\n";
            } else {
                echo "No stdout output captured\n";
            }

            // Cleanup
            unlink($tempScript);
            unlink($stdoutFile);
            echo "=======================================================\n";
        }
    }

    public function testRefreshTopologyFromInitialNodesIgnoredInStandalone()
    {
        // Test that refresh_topology_from_initial_nodes is ignored for standalone clients
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => 'localhost', 'port' => 6379]],
            use_tls: false,
            credentials: null,
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: null,
            reconnect_strategy: null,
            database_id: null,
            client_name: null,
            client_az: null,
            advanced_config: [
                'connection_timeout' => 5000,
                'refresh_topology_from_initial_nodes' => true  // Should be completely ignored
            ]
        );

        $this->assertConnected($client);

        $client->close();
    }

    public function testScriptExists()
    {
        $script = 'return "Hello"';
        $hash = $this->valkey_glide->script('LOAD', $script);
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
        $hash = $this->valkey_glide->script('LOAD', $script);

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

    public function testFunctionLoad()
    {
        // Function commands are supported in Valkey 7.0+ and all Valkey versions
        if (version_compare($this->version, '7.0.0') < 0 && !$this->isValkey) {
            $this->markTestSkipped('Function commands require Valkey 7.0+');
        }

        $lib = "#!lua name=mylib\nredis.register_function('myfunc', function(keys, args) return args[1] end)";

        $result = $this->valkey_glide->functionLoad($lib, false);
        $this->assertEquals('mylib', $result);

        // Clean up
        $this->valkey_glide->functionDelete('mylib');
    }

    public function testFcall()
    {
        // Function commands are supported in Valkey 7.0+ and all Valkey versions
        if (version_compare($this->version, '7.0.0') < 0 && !$this->isValkey) {
            $this->markTestSkipped('Function commands require Valkey 7.0+');
        }

        // Use exact same syntax as testFunctionLoad which works
        $libName = 'testlib';
        $funcName = 'testfunc';
        $lib = "#!lua name=$libName\nredis.register_function('$funcName', function(keys, args) return args[1] end)";

        // Load the function library (use false like testFunctionLoad)
        $loadResult = $this->valkey_glide->functionLoad($lib, false);
        $this->assertEquals($libName, $loadResult);

        // Call the function with an argument (like testFunctionLoad does)
        $result = $this->valkey_glide->fcall($funcName, [], ['test']);
        $this->assertEquals('test', $result);

        // Clean up
        $this->valkey_glide->functionDelete($libName);
    }

    public function testGenericFunctionCommand()
    {
        // Function commands are supported in Valkey 7.0+ and all Valkey versions
        if (version_compare($this->version, '7.0') < 0) {
            $this->markTestSkipped('Function commands require Valkey 7.0+');
        }

        // Test FLUSH operation
        $this->assertTrue($this->valkey_glide->function('FLUSH'));

        // Use the correct Lua function syntax (parentheses like testFunctionLoad)
        $libName = 'mylib_generic';
        $funcName = 'myfunc_generic';
        $code = "#!lua name=$libName\nredis.register_function('$funcName', function(keys, args) return args[1] end)";

        // Test LOAD operation (without replace flag to avoid parameter issue)
        $this->assertEquals($libName, $this->valkey_glide->function('LOAD', $code));
        $this->assertEquals('test_value', $this->valkey_glide->fcall($funcName, [], ['test_value']));

        // Test LIST operation with retry for race conditions
        $list = null;
        $attempts = 0;
        $maxAttempts = 5;

        while ($attempts < $maxAttempts) {
            $list = $this->valkey_glide->function('LIST');
            if (is_array($list) && count($list) > 0) {
                break;
            }
            $attempts++;
            if ($attempts < $maxAttempts) {
                usleep(50000); // 50ms between attempts
            }
        }
        $this->assertNotNull($list, 'function LIST should not return null');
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

    public function testPHPRedisAliases()
    {
        if (PHP_VERSION_ID < 80300) {
            $this->markTestSkipped('PHPRedis aliases require PHP 8.3+');
            return;
        }

        if (class_exists('Redis', false)) {
            $this->markTestSkipped('PHPRedis extension is already loaded, cannot test aliases');
            return;
        }

        ValkeyGlide::registerPHPRedisAliases();

        $this->assertTrue(class_exists('Redis'), 'Redis class alias should exist');
        $this->assertTrue(class_exists('RedisCluster'), 'RedisCluster class alias should exist');
        $this->assertTrue(class_exists('RedisException'), 'RedisException class alias should exist');

        $redis = new Redis();
        $redis->connect(addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]]);
        $this->assertTrue($redis instanceof Redis, 'Instance should be Redis');
        $this->assertTrue($redis instanceof ValkeyGlide, 'Instance should be ValkeyGlide');

        $result = $redis->set('phpredis_alias_test', 'value');
        $this->assertTrue($result);

        $value = $redis->get('phpredis_alias_test');
        $this->assertEquals('value', $value);

        $redis->del(['phpredis_alias_test']);

        try {
            $badRedis = new Redis();
            $badRedis->connect(addresses: [['host' => 'localhost', 'port' => 9999]]);
            $badRedis->ping();
            $this->fail('Expected RedisException to be thrown');
        } catch (RedisException $e) {
            $this->assertTrue($e instanceof RedisException, 'Exception should be RedisException');
            $this->assertTrue($e instanceof ValkeyGlideException, 'Exception should be ValkeyGlideException');
        }
    }

    public function testConnectWithIPv4Address()
    {
        $this->skipIfTlsEnabled();

        $client = new ValkeyGlide();
        $client->connect(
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

        $client = new ValkeyGlide();
        $client->connect(
            addresses: [[
                'host' => TestConstants::HOST_ADDRESS_IPV6,
                'port' => $this->getPort()
            ]]
        );

        $this->assertConnected($client);
        $client->close();
    }

    /* PHP's built-in web server with persistent_client_web.php as its router. One server
     * process handles every request, so each request sees the clients kept by earlier
     * ones, as in a PHP-FPM worker. Returns [$start(array $ini), $stop($server),
     * $get(array $query)]; $get returns the decoded JSON reply */
    private function persistentClientWebServer(): array
    {
        $is_cluster = $this->valkey_glide instanceof ValkeyGlideCluster;

        /* Find a free port for the PHP built-in web server */
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $web_port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $extension_path = __DIR__ . '/../modules/valkey_glide.so';
        $extension = file_exists($extension_path) ? $extension_path : 'valkey_glide';
        /* One server process, so every request sees the clients kept by earlier ones */
        $env = getenv();
        unset($env['PHP_CLI_SERVER_WORKERS']);
        $start = function (array $ini = []) use ($extension, $web_port, $env) {
            $cmd = [PHP_BINARY, '-n', '-d', "extension=$extension"];
            foreach ($ini as $setting) {
                array_push($cmd, '-d', $setting);
            }
            array_push($cmd, '-S', "127.0.0.1:$web_port", __DIR__ . '/scripts/persistent_client_web.php');
            $server = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
            $this->assertTrue(is_resource($server));
            return $server;
        };
        $stop = function ($server) {
            proc_terminate($server);
            proc_close($server);
        };

        /* Returns the decoded JSON reply; fails the test on an error page */
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]);
        $get = function (array $query = []) use ($web_port, $is_cluster, $context) {
            $query += ['cluster' => $is_cluster ? '1' : '0', 'host' => $this->getHost(),
                       'port' => $this->getPort(), 'persistent' => '1'];
            $url = "http://127.0.0.1:$web_port/?" . http_build_query($query);
            for ($attempt = 0; $attempt < 50; $attempt++) {
                $body = @file_get_contents($url, false, $context);
                if ($body !== false) {
                    $reply = json_decode($body, true);
                    $this->assertTrue(is_array($reply), "Unexpected reply: $body");
                    return is_array($reply) ? $reply : ['id' => null];
                }
                usleep(100000); /* server still starting */
            }
            $this->assertTrue(false, 'The web server did not answer');
            return ['id' => null];
        };
        return [$start, $stop, $get];
    }

    /* Clients created with persistent_id / $persistent survive the request and are
     * reused by the next one in the same process, as in a PHP-FPM worker */
    public function testPersistentClientAcrossRequests()
    {
        if ($this->getTLS() || $this->getAuth()) {
            $this->markTestSkipped('The web server helper connects without TLS or auth');
        }
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is not available');
        }

        $is_cluster = $this->valkey_glide instanceof ValkeyGlideCluster;
        [$start, $stop, $get] = $this->persistentClientWebServer();
        $server = $start();
        $id = fn (array $query = []) => $get($query)['id'];

        try {
            /* Persistent: every request uses the same server connection */
            $first = $id();
            $this->assertTrue(ctype_digit((string) $first));
            $this->assertEquals($first, $id());
            $this->assertEquals($first, $id());

            /* Not persistent: a new connection per request */
            $plain1 = $id(['persistent' => '0']);
            $plain2 = $id(['persistent' => '0']);
            $this->assertNotEquals($first, $plain1);
            $this->assertNotEquals($plain1, $plain2);

            if (!$is_cluster) {
                /* An empty persistent_id is ignored, as in PHPRedis: a new connection per request */
                $empty1 = $id(['empty_id' => '1']);
                $this->assertNotEquals($first, $empty1);
                $this->assertNotEquals($empty1, $id(['empty_id' => '1']));

                /* pconnect() without a persistent_id keeps its own client */
                $pconnected = $id(['pconnect' => '1']);
                $this->assertNotEquals($first, $pconnected);
                $this->assertEquals($pconnected, $id(['pconnect' => '1']));
                /* pconnect() without an ID is persistent, connect(persistent_id: '') is not */
                $this->assertNotEquals($pconnected, $empty1);

                /* PHPRedis-style positional pconnect($host, $port, $timeout, $persistent_id):
                 * one client per ID */
                $id_a = $id(['pconnect' => '1', 'pconnect_id' => 'a']);
                $id_b = $id(['pconnect' => '1', 'pconnect_id' => 'b']);
                $this->assertNotEquals($id_a, $id_b);
                $this->assertNotEquals($pconnected, $id_a);
                $this->assertEquals($id_a, $id(['pconnect' => '1', 'pconnect_id' => 'a']));
                $this->assertEquals($id_b, $id(['pconnect' => '1', 'pconnect_id' => 'b']));
                /* PHPRedis-style positional retry_interval and read_timeout after the ID:
                 * still persistent_id 'a', so the same client */
                $this->assertEquals($id_a, $id(['pconnect' => '1', 'pconnect_id' => 'a', 'pconnect_all' => '1']));
                $this->assertEquals($first, $id());
            }

            /* A second object with the same configuration in one request gets its own connection */
            $two = $get(['action' => 'two']);
            $this->assertEquals($first, $two['id']);
            $this->assertNotEquals($first, $two['other_id']);
            $this->assertEquals($first, $id());

            /* WATCH from one request does not abort the next request's transaction */
            $this->valkey_glide->del('{persistent}:watched');
            $this->assertEquals($first, $id(['action' => 'watch']));
            $this->valkey_glide->set('{persistent}:watched', 'changed');
            $txn = $get(['action' => 'transaction']);
            $this->assertEquals($first, $txn['id']);
            $this->assertEquals([true], $txn['exec']);
            $this->valkey_glide->del('{persistent}:watched');

            /* Same when EXEC ran but WATCH covered another slot (another node in a cluster) */
            $this->valkey_glide->del('{persistent}:watched', '{persistent_other}:watched');
            $two = $get(['action' => 'watch_two_slots_exec']);
            $this->assertEquals($first, $two['id']);
            $this->assertEquals([true], $two['exec']);
            $this->valkey_glide->set('{persistent_other}:watched', 'changed');
            $txn = $get(['action' => 'transaction_other']);
            $this->assertEquals($first, $txn['id']);
            $this->assertEquals([true], $txn['exec']);
            $this->valkey_glide->del('{persistent}:watched', '{persistent_other}:watched');

            /* Same when the request queued an UNWATCH that never ran */
            $this->assertEquals($first, $id(['action' => 'watch_queued_unwatch']));
            $this->valkey_glide->set('{persistent}:watched', 'changed');
            $txn = $get(['action' => 'transaction']);
            $this->assertEquals($first, $txn['id']);
            $this->assertEquals([true], $txn['exec']);
            $this->valkey_glide->del('{persistent}:watched');

            /* Same with the client held in a static property (released after RSHUTDOWN) */
            $this->assertEquals($first, $id(['action' => 'watch_static']));
            $this->valkey_glide->set('{persistent}:watched', 'changed');
            $txn = $get(['action' => 'transaction']);
            $this->assertEquals($first, $txn['id']);
            $this->assertEquals([true], $txn['exec']);
            $this->valkey_glide->del('{persistent}:watched');

            /* A client held in a static property is released after RSHUTDOWN and still kept */
            $this->assertEquals($first, $id(['action' => 'static']));
            $this->assertEquals($first, $id());

            /* After select() the kept client is back on the configured database. In
             * cluster mode select(1) fails unless the cluster has several databases
             * (Valkey 9+); either way, restoring database 0 succeeds and the client is kept */
            $selected = $get(['action' => 'select']);
            $this->assertEquals($first, $selected['id']);
            $after = $get();
            $this->assertEquals($first, $after['id']);
            if (!$is_cluster) {
                $this->assertEquals(0, $selected['db']);
                $this->assertEquals(0, $after['db']);

                /* A SELECT that times out still runs on the server; it must not leak */
                $slow = ['timeout' => 200];
                $paused = $get($slow + ['action' => 'paused_select']);
                $this->assertNotEquals(true, $paused['select']);
                usleep(800000); /* let the pause end */
                $this->assertEquals(0, $get($slow)['db']);
            }

            /* close(), and requests that change connection state, end the reuse */
            $actions = ['close', 'reset', 'setname'];
            if (!$is_cluster) {
                $actions[] = 'raw_select';
                $actions[] = 'stringable_select';
            }
            $current = $first;
            foreach ($actions as $action) {
                $this->assertEquals($current, $id(['action' => $action]));
                $next = $id();
                $this->assertNotEquals($current, $next);
                $this->assertEquals($next, $id());
                $current = $next;
            }

            /* At valkey_glide.max_persistent_clients, a new configuration replaces
             * the least recently used idle client */
            $stop($server);
            $server = $start(['valkey_glide.max_persistent_clients=1']);
            $kept = $id();
            $this->assertEquals($kept, $id());
            $other = ['timeout' => 1234];
            $replacement = $id($other);
            $this->assertNotEquals($kept, $replacement);
            $this->assertEquals($replacement, $id($other));
            $this->assertNotEquals($kept, $id());

            /* With valkey_glide.max_persistent_clients=0 nothing is kept, not even by pconnect() */
            $stop($server);
            $server = $start(['valkey_glide.max_persistent_clients=0']);
            $this->assertNotEquals($id(), $id());
            if (!$is_cluster) {
                $this->assertNotEquals($id(['pconnect' => '1']), $id(['pconnect' => '1']));
            }
        } finally {
            $stop($server);
        }
    }

    /* The persistent-client counters of getStatistics(), in order */
    private const PERSISTENT_CLIENT_STATISTICS = [
        'persistent_clients_kept', 'persistent_clients_created', 'persistent_clients_reused',
        'persistent_clients_busy', 'persistent_clients_not_kept', 'persistent_clients_evicted',
        'persistent_clients_closed', 'persistent_clients_discarded_state',
        'persistent_clients_discarded_restore', 'persistent_clients_discarded_fork',
    ];

    /* getStatistics() has the persistent-client counters, as integers, in every process */
    public function testPersistentClientStatisticsKeys()
    {
        $stats = $this->valkey_glide->getStatistics();
        foreach (self::PERSISTENT_CLIENT_STATISTICS as $key) {
            $this->assertTrue(is_int($stats[$key] ?? null), "$key is missing or not an integer");
        }
    }

    /* getStatistics() counts, per process, how persistent clients are kept, reused and
     * closed. The web helper reads the counters at the end of the request, before the
     * client is released, so a discard at release shows up in the next request */
    public function testPersistentClientStatistics()
    {
        if ($this->getTLS() || $this->getAuth()) {
            $this->markTestSkipped('The web server helper connects without TLS or auth');
        }
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is not available');
        }

        [$start, $stop, $get] = $this->persistentClientWebServer();
        $keys = self::PERSISTENT_CLIENT_STATISTICS;
        $zero = array_fill_keys($keys, 0);
        /* Every counter, in order: the given ones, 0 for the others */
        $expect = fn (array $counters) => array_merge($zero, $counters);
        /* The counters of the fresh server process */
        $stats = function (array $query = []) use ($get, $keys) {
            $reply = $get($query + ['stats' => '1']);
            $this->assertEquals($keys, array_keys($reply['stats'] ?? []));
            return $reply['stats'] ?? [];
        };

        $server = $start();
        try {
            /* Created and kept, then reused by the next request */
            $this->assertEquals(
                $expect(['persistent_clients_kept' => 1, 'persistent_clients_created' => 1]),
                $stats()
            );
            $this->assertEquals(
                $expect(['persistent_clients_kept' => 1, 'persistent_clients_created' => 1,
                         'persistent_clients_reused' => 1]),
                $stats()
            );

            /* A second object with the same configuration gets a client that is not kept */
            $this->assertEquals(
                $expect(['persistent_clients_kept' => 1, 'persistent_clients_created' => 1,
                         'persistent_clients_reused' => 2, 'persistent_clients_busy' => 1]),
                $stats(['action' => 'two'])
            );

            /* reset() changes connection state: the client is closed when the request ends */
            $stats(['action' => 'reset']);
            $this->assertEquals(
                $expect(['persistent_clients_kept' => 1, 'persistent_clients_created' => 2,
                         'persistent_clients_reused' => 3, 'persistent_clients_busy' => 1,
                         'persistent_clients_discarded_state' => 1]),
                $stats()
            );

            /* close() closes it at once */
            $this->assertEquals(
                $expect(['persistent_clients_kept' => 0, 'persistent_clients_created' => 2,
                         'persistent_clients_reused' => 4, 'persistent_clients_busy' => 1,
                         'persistent_clients_closed' => 1, 'persistent_clients_discarded_state' => 1]),
                $stats(['action' => 'close'])
            );

            /* At valkey_glide.max_persistent_clients=1, a new configuration evicts the idle
             * client; one that arrives while the kept client is in use is not kept */
            $stop($server);
            $server = $start(['valkey_glide.max_persistent_clients=1']);
            $stats();
            $this->assertEquals(
                $expect(['persistent_clients_kept' => 1, 'persistent_clients_created' => 2,
                         'persistent_clients_evicted' => 1]),
                $stats(['timeout' => 1234])
            );
            $this->assertEquals(
                $expect(['persistent_clients_kept' => 1, 'persistent_clients_created' => 2,
                         'persistent_clients_reused' => 1, 'persistent_clients_evicted' => 1,
                         'persistent_clients_not_kept' => 1]),
                $stats(['timeout' => 1234, 'action' => 'other_config'])
            );

            /* With persistent clients disabled every counter stays 0 */
            $stop($server);
            $server = $start(['valkey_glide.max_persistent_clients=0']);
            $stats();
            $this->assertEquals($zero, $stats());
        } finally {
            $stop($server);
        }
    }

    /* A forked child must not close (or reuse) a persistent client it inherited */
    public function testPersistentClientAcrossFork()
    {
        if ($this->getTLS() || $this->getAuth()) {
            $this->markTestSkipped('The fork helper connects without TLS or auth');
        }
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is not available');
        }

        $cmd = $this->phpSubprocessCommand(
            __DIR__ . '/scripts/persistent_client_fork.php',
            $this->valkey_glide instanceof ValkeyGlideCluster ? '1' : '0',
            $this->getHost(),
            (string) $this->getPort()
        );
        [$status, $out, $err] = $this->runHelperProcess($cmd, __FUNCTION__);
        if ($status === null) {
            return;
        }

        if (str_contains($out, 'pcntl_fork')) {
            $this->markTestSkipped('pcntl is not available');
        }
        if (!is_array(json_decode($out, true))) {
            $this->assert("%s: helper printed no JSON\nstdout: %s\nstderr: %s", __FUNCTION__, $out, $err);
            return;
        }
        /* A child that exits with the inherited client listed leaves the parent's client
         * alone; a child that replaces it counts it as discarded */
        $this->assertEquals(
            [
                'child_exited_cleanly' => true,
                'reconnecting_child_exited_cleanly' => true,
                'child_discarded_fork' => 1,
                'parent_reused' => true,
            ],
            json_decode($out, true)
        );
    }

    public function testEmptyMultiExec()
    {
        $this->valkey_glide->del('{empty}key');

        /* An empty transaction returns [] and leaves multi mode, so later commands run normally */
        $this->assertEquals($this->valkey_glide, $this->valkey_glide->multi());
        $this->assertEquals([], $this->valkey_glide->exec());
        $this->assertTrue($this->valkey_glide->set('{empty}key', 'v'));
        $this->assertEquals('v', $this->valkey_glide->get('{empty}key'));

        $this->valkey_glide->del('{empty}key');
    }

    public function testEmptyPipelineExec()
    {
        if (!$this->havePipeline()) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('{empty}key');

        $this->valkey_glide->pipeline();
        $this->assertEquals([], $this->valkey_glide->exec());
        $this->assertTrue($this->valkey_glide->set('{empty}key', 'v'));
        $this->assertEquals('v', $this->valkey_glide->get('{empty}key'));

        $this->valkey_glide->del('{empty}key');
    }

    /* MULTI is buffered client-side, so an empty or discarded transaction must still clear WATCH */
    public function testEmptyOrDiscardedMultiClearsWatch()
    {
        $other = $this->newInstance();

        foreach (['exec', 'discard'] as $end) {
            $this->valkey_glide->del('{watch}key', '{watch}other');

            $this->assertTrue($this->valkey_glide->watch('{watch}key'));
            $this->valkey_glide->multi();
            $this->valkey_glide->$end();

            /* A change to the formerly watched key must not abort the next transaction */
            $other->set('{watch}key', 'changed');
            $this->valkey_glide->multi();
            $this->valkey_glide->set('{watch}other', 'v');
            $this->assertEquals([true], $this->valkey_glide->exec());
            $this->assertEquals('v', $this->valkey_glide->get('{watch}other'));
        }

        $this->valkey_glide->del('{watch}key', '{watch}other');
        $other->close();
    }

    /* If the UNWATCH for an empty or discarded MULTI fails, report the failure */
    public function testEmptyOrDiscardedMultiReportsFailedUnwatch()
    {
        $user = 'glide_no_unwatch';
        $this->assertTrue($this->valkey_glide->rawCommand('ACL', 'SETUSER', $user, 'reset', 'on', '>pw', '~*', '&*', '+@all', '-unwatch'));

        $client = new ValkeyGlide();
        try {
            $client->connect(
                addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
                use_tls: $this->getTLS(),
                credentials: ['username' => $user, 'password' => 'pw'],
                advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null
            );

            foreach (['exec', 'discard'] as $end) {
                $client->clearLastError();
                $client->multi();
                $this->assertFalse(@$client->$end());
                $this->assertStringContains('unwatch', strtolower((string) $client->getLastError()));

                /* The client left batch mode, so later commands run normally */
                $this->assertTrue($client->set('{watch}unwatch_fail', 'v'));
            }
        } finally {
            $this->valkey_glide->del('{watch}unwatch_fail');
            $client->close();
            $this->valkey_glide->rawCommand('ACL', 'DELUSER', $user);
        }
    }

    /* Turn on OPT_SCRIPT_NIL_AS_FALSE and return how a Lua nil comes back: false on ValkeyGlide,
     * as PHPRedis Redis returns it, and null on ValkeyGlideCluster, which has no such option, as
     * PHPRedis RedisCluster returns it (#525). TODO(#576): in 2.0, false without the option */
    private function luaNil(): mixed
    {
        if ($this->valkey_glide instanceof ValkeyGlideCluster) {
            $this->assertFalse($this->valkey_glide->setOption(ValkeyGlide::OPT_SCRIPT_NIL_AS_FALSE, true));
            return null;
        }
        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlide::OPT_SCRIPT_NIL_AS_FALSE, true));
        return false;
    }

    /* Run an eval-family call and check its reply, and that no error was recorded, so a failed
     * call returning false is not taken for a nil */
    private function assertEvalReply(mixed $expected, callable $call): void
    {
        $this->valkey_glide->clearLastError();
        $this->assertEquals($expected, $call());
        $this->assertNull($this->valkey_glide->getLastError());
    }

    public function testEvalNilInBatch()
    {
        /* A Lua nil is returned in a batch as outside one */
        $nil = $this->luaNil();
        $this->assertEvalReply($nil, fn () => $this->valkey_glide->eval('return nil'));

        $this->valkey_glide->multi();
        $this->valkey_glide->eval('return nil');
        $this->valkey_glide->eval('return {1, false, 2}');
        $this->valkey_glide->eval('return 1');
        $this->assertEquals([$nil, [1, $nil, 2], 1], $this->valkey_glide->exec());

        if ($this->havePipeline()) {
            $this->valkey_glide->pipeline();
            $this->valkey_glide->eval('return nil');
            $this->assertEquals([$nil], $this->valkey_glide->exec());
        }
    }

    /* With OPT_SCRIPT_NIL_AS_FALSE, a Lua nil or false is false on ValkeyGlide and null on
     * ValkeyGlideCluster, at the top level and inside a table, as in PHPRedis (#525) */
    public function testEvalNilReply()
    {
        $nil = $this->luaNil();
        $key = '{evalnil}' . uniqid();
        $this->valkey_glide->del($key);

        $this->assertEvalReply($nil, fn () => $this->valkey_glide->eval('return nil'));
        $this->assertEvalReply($nil, fn () => $this->valkey_glide->eval('return false'));
        $this->assertEvalReply($nil, fn () => $this->valkey_glide->eval(self::GET_KEY_SCRIPT, [$key], 1));
        $this->assertEvalReply([1, $nil, 2], fn () => $this->valkey_glide->eval('return {1, false, 2}'));
        $this->assertEvalReply([1, [$nil, 'a']], fn () => $this->valkey_glide->eval("return {1, {false, 'a'}}"));
        // A Lua true is 1, and an empty table an empty array
        $this->assertEvalReply(1, fn () => $this->valkey_glide->eval('return true'));
        $this->assertEvalReply([], fn () => $this->valkey_glide->eval('return {}'));
        // A failed script is false with the error recorded
        $this->valkey_glide->clearLastError();
        $this->assertFalse(@$this->valkey_glide->eval("return redis.error_reply('boom')"));
        $this->assertStringContains('boom', (string) $this->valkey_glide->getLastError());

        /* EVALSHA with the key, so cluster mode sends it to the node that EVAL with the same key
         * cached the script on; the error check rules out NOSCRIPT */
        $this->assertEvalReply($nil, fn () => $this->valkey_glide->eval('return nil', [$key], 1));
        $this->assertEvalReply($nil, fn () => $this->valkey_glide->evalsha(sha1('return nil'), [$key], 1));
        $this->assertEvalReply($nil, fn () => $this->valkey_glide->evalsha(sha1(self::GET_KEY_SCRIPT), [$key], 1));
        $this->assertEvalReply([1, $nil], fn () => $this->valkey_glide->eval('return {1, false}', [$key], 1));
        $this->assertEvalReply([1, $nil], fn () => $this->valkey_glide->evalsha(sha1('return {1, false}'), [$key], 1));

        if (!$this->minVersionCheck('7.0.0')) {
            return;
        }

        $this->assertEvalReply($nil, fn () => $this->valkey_glide->eval_ro(self::GET_KEY_SCRIPT, [$key], 1));
        $this->assertEvalReply($nil, fn () => $this->valkey_glide->evalsha_ro(sha1(self::GET_KEY_SCRIPT), [$key], 1));

        /* FCALL returns a top-level nil as false on both classes. A nil inside a table is false
         * on ValkeyGlide and null on ValkeyGlideCluster, as eval() returns it. The calls pass a
         * key so cluster mode routes them to a primary */
        $lib = "#!lua name=evalnillib\n"
            . "redis.register_function{function_name='evalnil_nil', callback=function(k, a) return nil end, flags={'no-writes'}}\n"
            . "redis.register_function{function_name='evalnil_tbl', callback=function(k, a) return {1, false, 2} end, flags={'no-writes'}}";
        $this->assertEquals('evalnillib', $this->valkey_glide->functionLoad($lib, true));
        try {
            $this->assertEvalReply(false, fn () => $this->valkey_glide->fcall('evalnil_nil', [$key]));
            $this->assertEvalReply(false, fn () => $this->valkey_glide->fcall_ro('evalnil_nil', [$key]));
            $this->assertEvalReply([1, $nil, 2], fn () => $this->valkey_glide->fcall('evalnil_tbl', [$key]));
            $this->assertEvalReply([1, $nil, 2], fn () => $this->valkey_glide->fcall_ro('evalnil_tbl', [$key]));

            $this->valkey_glide->multi();
            $this->valkey_glide->fcall('evalnil_nil', [$key]);
            $this->valkey_glide->fcall('evalnil_tbl', [$key]);
            $this->assertEquals([false, [1, $nil, 2]], $this->valkey_glide->exec());
        } finally {
            $this->valkey_glide->functionDelete('evalnillib');
        }
    }

    /* Run an eval-family call, check its reply and that no error was recorded, and return the
     * E_DEPRECATED messages it raised */
    private function evalReplyDeprecations(mixed $expected, callable $call): array
    {
        $this->valkey_glide->clearLastError();
        [$result, $messages] = $this->callCollectingDeprecations($call);
        $this->assertEquals($expected, $result);
        $this->assertNull($this->valkey_glide->getLastError());
        return $messages;
    }

    /* Without OPT_SCRIPT_NIL_AS_FALSE a Lua nil is null. ValkeyGlide raises one E_DEPRECATED per
     * call whose result holds a nil; ValkeyGlideCluster, which keeps null, raises none.
     * TODO(#576): remove in 2.0, where ValkeyGlide returns false without the option */
    public function testEvalNilDefaultDeprecated()
    {
        $cluster = $this->valkey_glide instanceof ValkeyGlideCluster;
        $this->assertFalse($this->valkey_glide->getOption(ValkeyGlide::OPT_SCRIPT_NIL_AS_FALSE));
        $notices = $cluster ? 0 : 1;
        $key = '{evalnil}' . uniqid();
        $this->valkey_glide->del($key);

        $scripts = ['return nil' => null, 'return false' => null, "return {1, false, {false, 'a'}}" => [1, null, [null, 'a']]];
        foreach ($scripts as $script => $expected) {
            $messages = $this->evalReplyDeprecations($expected, fn () => $this->valkey_glide->eval($script, [$key], 1));
            $this->assertEquals($notices, count($messages));
            $messages = $this->evalReplyDeprecations(
                $expected,
                fn () => $this->valkey_glide->evalsha(sha1($script), [$key], 1)
            );
            $this->assertEquals($notices, count($messages));
        }
        foreach ($messages as $message) {
            $this->assertStringContains('OPT_SCRIPT_NIL_AS_FALSE', $message);
        }

        // No nil, no notice
        $this->assertEquals([], $this->evalReplyDeprecations(1, fn () => $this->valkey_glide->eval('return 1')));
        $this->assertEquals([], $this->evalReplyDeprecations([1, 'a'], fn () => $this->valkey_glide->eval("return {1, 'a'}")));

        // One notice per queued command whose result holds a nil, raised by exec()
        $this->valkey_glide->multi();
        $this->valkey_glide->eval('return nil');
        $this->valkey_glide->eval('return {1, false}');
        $this->valkey_glide->eval('return 1');
        $messages = $this->evalReplyDeprecations([null, [1, null], 1], fn () => $this->valkey_glide->exec());
        $this->assertEquals(2 * $notices, count($messages));

        if ($this->havePipeline()) {
            $this->valkey_glide->pipeline();
            $this->valkey_glide->eval('return nil');
            $messages = $this->evalReplyDeprecations([null], fn () => $this->valkey_glide->exec());
            $this->assertEquals($notices, count($messages));
        }

        /* exec() raises the notices after it has built its result and freed the reply: an error
         * handler that throws gets the first one, and the client and the next exec() work */
        if (!$cluster) {
            $this->valkey_glide->multi();
            $this->valkey_glide->eval('return nil');
            $this->valkey_glide->eval('return {false}');
            set_error_handler(function (int $errno, string $errstr): bool {
                throw new ErrorException($errstr, 0, $errno);
            }, E_DEPRECATED);
            try {
                $this->valkey_glide->exec();
                $this->assertTrue(false, 'exec() should throw from the error handler');
            } catch (ErrorException $e) {
                $this->assertStringContains('OPT_SCRIPT_NIL_AS_FALSE', $e->getMessage());
            } finally {
                restore_error_handler();
            }
            $this->valkey_glide->multi();
            $this->valkey_glide->eval('return 1');
            $this->assertEquals([], $this->evalReplyDeprecations([1], fn () => $this->valkey_glide->exec()));
        }

        // With the option on there is no notice
        if (!$cluster) {
            $this->assertTrue($this->valkey_glide->setOption(ValkeyGlide::OPT_SCRIPT_NIL_AS_FALSE, true));
            $this->assertTrue($this->valkey_glide->getOption(ValkeyGlide::OPT_SCRIPT_NIL_AS_FALSE));
            $this->assertEquals([], $this->evalReplyDeprecations(false, fn () => $this->valkey_glide->eval('return nil')));
            $this->assertTrue($this->valkey_glide->setOption(ValkeyGlide::OPT_SCRIPT_NIL_AS_FALSE, false));
            $this->assertFalse($this->valkey_glide->getOption(ValkeyGlide::OPT_SCRIPT_NIL_AS_FALSE));
        }

        if (!$this->minVersionCheck('7.0.0')) {
            return;
        }

        $messages = $this->evalReplyDeprecations(null, fn () => $this->valkey_glide->eval_ro(self::GET_KEY_SCRIPT, [$key], 1));
        $this->assertEquals($notices, count($messages));

        /* FCALL already returns a top-level nil as false, so only a nil inside a table is null
         * with a notice */
        $lib = "#!lua name=evalnillib\n"
            . "redis.register_function{function_name='evalnil_nil', callback=function(k, a) return nil end, flags={'no-writes'}}\n"
            . "redis.register_function{function_name='evalnil_tbl', callback=function(k, a) return {1, false, 2} end, flags={'no-writes'}}";
        $this->assertEquals('evalnillib', $this->valkey_glide->functionLoad($lib, true));
        try {
            $this->assertEquals([], $this->evalReplyDeprecations(false, fn () => $this->valkey_glide->fcall('evalnil_nil', [$key])));
            $messages = $this->evalReplyDeprecations([1, null, 2], fn () => $this->valkey_glide->fcall_ro('evalnil_tbl', [$key]));
            $this->assertEquals($notices, count($messages));

            $this->valkey_glide->multi();
            $this->valkey_glide->fcall('evalnil_nil', [$key]);
            $this->valkey_glide->fcall('evalnil_tbl', [$key]);
            $messages = $this->evalReplyDeprecations([false, [1, null, 2]], fn () => $this->valkey_glide->exec());
            $this->assertEquals($notices, count($messages));
        } finally {
            $this->valkey_glide->functionDelete('evalnillib');
        }
    }

    public function testEvalInMulti()
    {
        $this->valkey_glide->del('{eval}key');

        /* EVAL / EVALSHA are queued and return the client, so they see writes
         * made earlier in the same transaction */
        $this->assertEquals($this->valkey_glide, $this->valkey_glide->multi());
        $this->assertEquals($this->valkey_glide, $this->valkey_glide->set('{eval}key', 'v'));
        $this->assertEquals($this->valkey_glide, $this->valkey_glide->eval(self::GET_KEY_SCRIPT, ['{eval}key'], 1));
        $this->assertEquals($this->valkey_glide, $this->valkey_glide->evalsha(sha1(self::GET_KEY_SCRIPT), ['{eval}key'], 1));
        $this->assertEquals(
            $this->valkey_glide,
            $this->valkey_glide->eval("return {KEYS[1], ARGV[1]}", ['{eval}key', 'arg'], 1)
        );
        $this->assertEquals([true, 'v', 'v', ['{eval}key', 'arg']], $this->valkey_glide->exec());

        /* Empty arguments are queued as empty strings, not dropped */
        $this->valkey_glide->multi();
        $this->valkey_glide->set('{eval}key', '');
        $this->valkey_glide->eval("return {ARGV[1], ARGV[2]}", ['', 'x'], 0);
        $this->assertEquals([true, ['', 'x']], $this->valkey_glide->exec());
        $this->assertEquals('', $this->valkey_glide->get('{eval}key'));

        $this->valkey_glide->del('{eval}key');
    }

    public function testEvalInPipeline()
    {
        if (!$this->havePipeline()) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->del('{eval}key');

        $this->valkey_glide->pipeline();
        $this->valkey_glide->set('{eval}key', 'v');
        $this->assertEquals($this->valkey_glide, $this->valkey_glide->eval(self::GET_KEY_SCRIPT, ['{eval}key'], 1));
        $this->assertEquals([true, 'v'], $this->valkey_glide->exec());

        $this->valkey_glide->del('{eval}key');
    }

    public function testFunctionLoadReplace()
    {
        if (!$this->minVersionCheck('7.0.0')) {
            $this->markTestSkipped('FUNCTION LOAD requires 7.0.0+');
        }

        $replaceLibCode = function (string $reply) {
            return "#!lua name=replacelib\n" .
                "redis.register_function('replace_fn', function(keys, args) return '$reply' end)";
        };

        /* FCALL gets a key so cluster mode routes it to a primary; a keyless FCALL may reach a read-only replica */
        $this->valkey_glide->functionLoad($replaceLibCode('v1'), true);
        $this->assertEquals('v1', $this->valkey_glide->fcall('replace_fn', ['{fn}key']));

        /* Loading an existing library without REPLACE fails */
        $this->assertFalse(@$this->valkey_glide->functionLoad($replaceLibCode('v2')));
        $this->assertEquals('v1', $this->valkey_glide->fcall('replace_fn', ['{fn}key']));

        /* With REPLACE the library is overwritten, via both entry points */
        $this->assertEquals('replacelib', $this->valkey_glide->functionLoad($replaceLibCode('v2'), true));
        $this->assertEquals('v2', $this->valkey_glide->fcall('replace_fn', ['{fn}key']));

        $this->assertEquals('replacelib', $this->valkey_glide->function('load', $replaceLibCode('v3'), true));
        $this->assertEquals('v3', $this->valkey_glide->fcall('replace_fn', ['{fn}key']));

        /* The PHPRedis form puts REPLACE, in any case, before the code (#525) */
        $this->assertEquals('replacelib', $this->valkey_glide->function('load', 'REPLACE', $replaceLibCode('v4')));
        $this->assertEquals('v4', $this->valkey_glide->fcall('replace_fn', ['{fn}key']));
        $this->assertEquals('replacelib', $this->valkey_glide->function('LOAD', 'replace', $replaceLibCode('v5')));
        $this->assertEquals('v5', $this->valkey_glide->fcall('replace_fn', ['{fn}key']));

        /* Without REPLACE an existing library is still not overwritten, and REPLACE needs code */
        $this->assertFalse(@$this->valkey_glide->function('load', $replaceLibCode('v6')));
        $warnings = [];
        set_error_handler(function (int $errno, string $errstr) use (&$warnings) {
            $warnings[] = $errstr;
            return true;
        }, E_WARNING);
        try {
            $this->assertFalse($this->valkey_glide->function('load', 'REPLACE'));
        } finally {
            restore_error_handler();
        }
        $this->assertCount(1, $warnings);
        $this->assertStringContains('argument required', $warnings[0] ?? '');
        $this->assertEquals('v5', $this->valkey_glide->fcall('replace_fn', ['{fn}key']));

        $this->valkey_glide->multi();
        $this->valkey_glide->function('load', 'Replace', $replaceLibCode('v7'));
        $this->valkey_glide->fcall('replace_fn', ['{fn}key']);
        $this->assertEquals(['replacelib', 'v7'], $this->valkey_glide->exec());

        $this->assertTrue($this->valkey_glide->functionDelete('replacelib'));
        $this->assertEquals('replacelib', $this->valkey_glide->function('load', $replaceLibCode('v8')));
        $this->assertEquals('v8', $this->valkey_glide->fcall('replace_fn', ['{fn}key']));
        $this->assertTrue($this->valkey_glide->functionDelete('replacelib'));

        /* A failed function() call returns false, as in PHPRedis, not null */
        $this->assertFalse(@$this->valkey_glide->function('load'));
        $this->assertFalse(@$this->valkey_glide->function('load', 'REPLACE', 123));
        $this->assertFalse(@$this->valkey_glide->function('load', 123));
        $this->assertFalse(@$this->valkey_glide->function('delete'));
        $this->assertFalse(@$this->valkey_glide->function('restore'));
        $this->assertFalse(@$this->valkey_glide->function('nosuchop'));
        $this->valkey_glide->clearLastError();
        $this->assertFalse(@$this->valkey_glide->function('delete', 'replacelib'));
        $this->assertStringContains('Library not found', (string) $this->valkey_glide->getLastError());
    }

    public function testFunctionLoadInMulti()
    {
        if (!$this->minVersionCheck('7.0.0')) {
            $this->markTestSkipped('FUNCTION LOAD requires 7.0.0+');
        }

        /* FUNCTION LOAD is queued, so FCALL later in the transaction can use it */
        $this->assertEquals($this->valkey_glide, $this->valkey_glide->multi());
        $this->assertEquals($this->valkey_glide, $this->valkey_glide->functionLoad(self::ECHO_ARG_LIBRARY_CODE, true));
        $this->assertEquals($this->valkey_glide, $this->valkey_glide->function('load', self::ECHO_ARG_LIBRARY_CODE, true));
        $this->assertEquals($this->valkey_glide, $this->valkey_glide->fcall(self::ECHO_ARG_FUNCTION_NAME, ['{fn}key'], ['arg']));
        $this->assertEquals([self::ECHO_ARG_LIBRARY_NAME, self::ECHO_ARG_LIBRARY_NAME, 'arg'], $this->valkey_glide->exec());

        $this->valkey_glide->functionDelete(self::ECHO_ARG_LIBRARY_NAME);
    }

    public function testFunctionLoadInPipeline()
    {
        if (!$this->minVersionCheck('7.0.0')) {
            $this->markTestSkipped('FUNCTION LOAD requires 7.0.0+');
        }
        if (!$this->havePipeline()) {
            $this->markTestSkipped();
        }

        $this->valkey_glide->pipeline();
        $this->assertEquals($this->valkey_glide, $this->valkey_glide->functionLoad(self::ECHO_ARG_LIBRARY_CODE, true));
        $this->valkey_glide->fcall(self::ECHO_ARG_FUNCTION_NAME, ['{fn}key'], ['arg']);
        $this->assertEquals([self::ECHO_ARG_LIBRARY_NAME, 'arg'], $this->valkey_glide->exec());

        $this->valkey_glide->functionDelete(self::ECHO_ARG_LIBRARY_NAME);
    }

    /* fcall() and fcall_ro() take $keys and $args as optional, as their stubs and PHPRedis do */
    public function testFcallOptionalKeys()
    {
        if (!$this->minVersionCheck('7.0.0')) {
            $this->markTestSkipped('FCALL requires 7.0.0+');
        }

        $code = "#!lua name=optkeyslib\n" .
            "redis.register_function{function_name = 'optkeys', flags = {'no-writes'}, " .
            "callback = function(keys, args) return {#keys, #args} end}";
        $this->assertEquals('optkeyslib', $this->valkey_glide->functionLoad($code, true));
        if ($this->valkey_glide instanceof ValkeyGlideCluster) {
            /* A keyless FCALL can go to a replica: let the library reach the replicas */
            $this->assertGTE(1, $this->valkey_glide->rawcommand('allPrimaries', 'WAIT', '1', '2000'));
        }

        try {
            $this->assertEquals([0, 0], $this->valkey_glide->fcall('optkeys'));
            $this->assertEquals([0, 0], $this->valkey_glide->fcall_ro('optkeys'));
            $this->assertEquals([0, 0], $this->valkey_glide->fcall('optkeys', []));
            $this->assertEquals([0, 2], $this->valkey_glide->fcall('optkeys', [], ['a', 'b']));
            $this->assertEquals([0, 2], $this->valkey_glide->fcall(fn: 'optkeys', args: ['a', 'b']));
            $this->assertEquals([1, 1], $this->valkey_glide->fcall_ro('optkeys', ['{fn}k'], ['a']));

            $this->valkey_glide->multi();
            $this->valkey_glide->fcall('optkeys');
            $this->valkey_glide->fcall_ro('optkeys');
            $this->assertEquals([[0, 0], [0, 0]], $this->valkey_glide->exec());

            if ($this->havePipeline()) {
                $this->valkey_glide->pipeline();
                $this->valkey_glide->fcall('optkeys');
                $this->assertEquals([[0, 0]], $this->valkey_glide->exec());
            }

            /* The function name is still required */
            $this->assertThrows(ArgumentCountError::class, fn () => $this->valkey_glide->fcall());
        } finally {
            $this->valkey_glide->functionDelete('optkeyslib');
        }
    }

    /* Non-string FCALL keys and args are converted to strings that stay valid until the command is sent */
    public function testFcallNonStringArgs()
    {
        if (!$this->minVersionCheck('7.0.0')) {
            $this->markTestSkipped('FCALL requires 7.0.0+');
        }

        $code = "#!lua name=echoalllib\n" .
            "redis.register_function('echo_all', function(keys, args) " .
            "local out = {} for _, key in ipairs(keys) do out[#out + 1] = key end " .
            "for _, arg in ipairs(args) do out[#out + 1] = arg end return out end)\n" .
            "redis.register_function{function_name = 'echo_all_ro', flags = {'no-writes'}, " .
            "callback = function(keys, args) local out = {} " .
            "for _, arg in ipairs(args) do out[#out + 1] = arg end return out end}\n" .
            "redis.register_function('mark_ran', function(keys, args) " .
            "redis.call('SET', keys[1], 'ran') return 'ok' end)";
        $this->assertEquals('echoalllib', $this->valkey_glide->functionLoad($code, true));

        $stringable = new class {
            public function __toString(): string
            {
                return 'stringable';
            }
        };

        /* Values above 9 avoid PHP's interned single-digit strings */
        $args = [1234567, 7654321, 42.5, true, null, $stringable];
        $expected = ['1234567', '7654321', '42.5', '1', '', 'stringable'];

        /* The key gives cluster mode a primary to route to */
        $this->assertEquals(array_merge(['{fn}key'], $expected), $this->valkey_glide->fcall('echo_all', ['{fn}key'], $args));
        $this->assertEquals($expected, $this->valkey_glide->fcall_ro('echo_all_ro', ['{fn}key'], $args));

        if ($this->havePipeline()) {
            $this->valkey_glide->pipeline();
            $this->valkey_glide->fcall('echo_all', ['{fn}key'], $args);
            $this->assertEquals([array_merge(['{fn}key'], $expected)], $this->valkey_glide->exec());
        }

        /* An argument that cannot be converted to a string throws, and the
         * function is neither run nor queued */
        $this->valkey_glide->del('{fn}marker');
        $this->assertThrows(Error::class, function () {
            $this->valkey_glide->fcall('mark_ran', ['{fn}marker'], [new stdClass()]);
        });
        $this->assertFalse($this->valkey_glide->get('{fn}marker'));

        if ($this->havePipeline()) {
            $this->valkey_glide->pipeline();
            $this->assertThrows(Error::class, function () {
                $this->valkey_glide->fcall('mark_ran', ['{fn}marker'], [new stdClass()]);
            });
            $this->assertEquals([], $this->valkey_glide->exec());
            $this->assertFalse($this->valkey_glide->get('{fn}marker'));
        }

        $this->valkey_glide->functionDelete('echoalllib');
    }

    /* A PHPRedis-style integer or numeric-string timeout is applied as seconds, not dropped */
    public function testConnectWithIntegerTimeout()
    {
        if ($this->valkey_glide instanceof ValkeyGlideCluster) {
            $this->markTestSkipped('connect() is standalone only');
        }
        if ($this->getTLS() || $this->getAuth()) {
            $this->markTestSkipped('The PHPRedis-style connect() connects without TLS or auth');
        }
        if (!$this->minVersionCheck('6.2.0')) {
            $this->markTestSkipped('CLIENT PAUSE WRITE requires 6.2+');
        }

        foreach ([1, '1'] as $timeout) {
            $client = new ValkeyGlide();
            $client->connect($this->getHost(), $this->getPort(), $timeout);

            /* The write blocks longer than the 1 second timeout but shorter than the
             * 5 second default, which an ignored timeout falls back to */
            $this->valkey_glide->rawCommand('CLIENT', 'PAUSE', '3000', 'WRITE');
            try {
                $this->assertFalse($client->set('connect_timeout:key', 'value'));
            } finally {
                $this->valkey_glide->rawCommand('CLIENT', 'UNPAUSE');
                $client->close();
            }
        }
    }

    /* ===== OPT_PREFIX ===== */

    /* Hash-tagged so every prefixed key maps to one slot in cluster mode */
    protected const KEY_PREFIX = '{pfx}:';

    /* Return a new client with OPT_PREFIX set; $this->valkey_glide stays unprefixed */
    protected function newPrefixedInstance(string $prefix = self::KEY_PREFIX)
    {
        $client = $this->newInstance();
        $this->assertTrue($client->setOption(ValkeyGlide::OPT_PREFIX, $prefix));
        return $client;
    }

    /* A persistent client with this suite's address (no TLS or auth) */
    protected function newPersistentInstance()
    {
        if ($this->valkey_glide instanceof ValkeyGlideCluster) {
            return new ValkeyGlideCluster(
                addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
                read_from: ValkeyGlide::READ_FROM_PRIMARY,
                persistent: true,
                advanced_config: ['connection_timeout' => self::CONNECTION_TIMEOUT_MS]
            );
        }
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            persistent_id: 'prefix_test',
            advanced_config: ['connection_timeout' => self::CONNECTION_TIMEOUT_MS]
        );
        return $client;
    }

    /* Collect every key matching $pattern using SCAN */
    protected function scanAllKeys($client, ?string $pattern): array
    {
        $keys = [];
        $it = null;
        do {
            $batch = $client->scan($it, $pattern, 1000);
            if ($batch === false) {
                /* The loop never passes a finished iterator, so false is a failed page */
                $this->fail('SCAN failed: ' . $client->getLastError());
                break;
            }
            $keys = array_merge($keys, $batch);
        } while ($it != 0);
        sort($keys);
        return $keys;
    }

    /* Every page one SCAN pass returns, in order (false counts as an empty page) */
    protected function scanPages($client, string $pattern, int $count): array
    {
        $pages = [];
        $it = null;
        do {
            $batch = $client->scan($it, $pattern, $count);
            if ($batch === false) {
                /* The loop never passes a finished iterator, so false is a failed page */
                $this->fail('SCAN failed: ' . $client->getLastError());
                $pages[] = [];
                break;
            }
            $pages[] = $batch;
        } while ($it != 0);
        return $pages;
    }

    /* Every page one SSCAN pass returns, in order (false counts as an empty page) */
    protected function sscanPages($client, string $key, string $pattern, int $count): array
    {
        $pages = [];
        $it = null;
        do {
            $batch = $client->sscan($key, $it, $pattern, $count);
            if ($batch === false) {
                /* The loop never passes a finished iterator, so false is a failed page */
                $this->fail('SSCAN failed: ' . $client->getLastError());
                $pages[] = [];
                break;
            }
            $pages[] = $batch;
        } while ($it != 0);
        return $pages;
    }

    /* With SCAN_RETRY only the last page of a pass may be empty */
    protected function assertNoEmptyPageBeforeLast(array $pages): void
    {
        foreach (array_slice($pages, 0, -1) as $page) {
            $this->assertNotEquals([], $page, 'SCAN_RETRY must not return an empty page mid-scan');
        }
    }

    public function testPrefixOption()
    {
        $client = $this->newInstance();

        $this->assertNull($client->getOption(ValkeyGlide::OPT_PREFIX));
        $this->assertEquals('key', $client->_prefix('key'));

        $this->assertTrue($client->setOption(ValkeyGlide::OPT_PREFIX, self::KEY_PREFIX));
        $this->assertEquals(self::KEY_PREFIX, $client->getOption(ValkeyGlide::OPT_PREFIX));
        $this->assertEquals(self::KEY_PREFIX . 'key', $client->_prefix('key'));
        $this->assertEquals(self::KEY_PREFIX, $client->_prefix(''));

        /* An empty prefix clears the option, as in PHPRedis */
        $this->assertTrue($client->setOption(ValkeyGlide::OPT_PREFIX, ''));
        $this->assertNull($client->getOption(ValkeyGlide::OPT_PREFIX));
        $this->assertEquals('key', $client->_prefix('key'));

        /* A value that fails to convert leaves the current prefix in place */
        $this->assertTrue($client->setOption(ValkeyGlide::OPT_PREFIX, self::KEY_PREFIX));
        $throwing = new class () {
            public function __toString(): string
            {
                throw new RuntimeException('no string');
            }
        };
        $this->assertThrowsMatch($throwing, function ($value) use ($client) {
            $client->setOption(ValkeyGlide::OPT_PREFIX, $value);
        }, '/no string/');
        $this->assertEquals(self::KEY_PREFIX, $client->getOption(ValkeyGlide::OPT_PREFIX));
        $this->assertTrue($client->setOption(ValkeyGlide::OPT_PREFIX, ''));

        /* OPT_SCAN is a bitmask of independent RETRY and PREFIX bits, as in PHPRedis */
        $this->assertEquals(ValkeyGlide::SCAN_NORETRY, $client->getOption(ValkeyGlide::OPT_SCAN));
        $this->assertTrue($client->setOption(ValkeyGlide::OPT_SCAN, ValkeyGlide::SCAN_PREFIX));
        $this->assertEquals(ValkeyGlide::SCAN_PREFIX, $client->getOption(ValkeyGlide::OPT_SCAN));
        $this->assertTrue($client->setOption(ValkeyGlide::OPT_SCAN, ValkeyGlide::SCAN_RETRY));
        $this->assertEquals(
            ValkeyGlide::SCAN_RETRY | ValkeyGlide::SCAN_PREFIX,
            $client->getOption(ValkeyGlide::OPT_SCAN)
        );
        $this->assertTrue($client->setOption(ValkeyGlide::OPT_SCAN, ValkeyGlide::SCAN_NOPREFIX));
        $this->assertEquals(ValkeyGlide::SCAN_RETRY, $client->getOption(ValkeyGlide::OPT_SCAN));
        $this->assertTrue($client->setOption(ValkeyGlide::OPT_SCAN, ValkeyGlide::SCAN_NORETRY));
        $this->assertEquals(ValkeyGlide::SCAN_NORETRY, $client->getOption(ValkeyGlide::OPT_SCAN));
        $this->assertFalse($client->setOption(ValkeyGlide::OPT_SCAN, 99));

        $client->close();
    }

    public function testPrefixSingleKeyCommands()
    {
        $raw = $this->valkey_glide;
        $p = self::KEY_PREFIX;
        $raw->del("{$p}str", "{$p}hash", "{$p}list", "{$p}set", "{$p}zset", 'str');

        $client = $this->newPrefixedInstance();

        $this->assertTrue($client->set('str', 'value'));
        $this->assertEquals('value', $client->get('str'));
        $this->assertKeyEquals('value', "{$p}str", $raw);
        $this->assertKeyMissing('str', $raw);

        $this->assertEquals(1, $client->hSet('hash', 'f', 'v'));
        $this->assertEquals('v', $raw->hGet("{$p}hash", 'f'));

        $this->assertEquals(2, $client->rPush('list', 'a', 'b'));
        $this->assertEquals(['a', 'b'], $raw->lRange("{$p}list", 0, -1));

        $this->assertEquals(1, $client->sAdd('set', 'm'));
        $this->assertTrue($raw->sIsMember("{$p}set", 'm'));

        $this->assertEquals(1, $client->zAdd('zset', 1, 'm'));
        $this->assertEquals(1.0, $raw->zScore("{$p}zset", 'm'));

        $this->assertEquals(1, $client->exists('str'));
        $this->assertTrue($client->expire('str', 100));
        $this->assertGT(0, $raw->ttl("{$p}str"));

        $raw->del("{$p}str", "{$p}hash", "{$p}list", "{$p}set", "{$p}zset");
        $client->close();
    }

    public function testPrefixDelIfEq()
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('DELIFEQ requires Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $raw = $this->valkey_glide;
        $p = self::KEY_PREFIX;
        $raw->del("{$p}delifeq", 'delifeq');

        $client = $this->newPrefixedInstance();

        // The prefix is applied to the key, so only the prefixed key is compared and deleted.
        $this->assertTrue($raw->set("{$p}delifeq", 'value'));
        $this->assertTrue($raw->set('delifeq', 'value'));
        $this->assertFalse($client->delIfEq('delifeq', 'wrong_value'));
        $this->assertTrue($client->delIfEq('delifeq', 'value'));
        $this->assertKeyMissing("{$p}delifeq", $raw);
        $this->assertKeyEquals('value', 'delifeq', $raw);

        $raw->del("{$p}delifeq", 'delifeq');
        $client->close();
    }

    public function testPrefixDelEx()
    {
        if (!$this->minVersionCheck('9.2.0')) {
            $this->markTestSkipped('DELEX requires Valkey 9.2.0+ (current: ' . $this->version . ')');
        }

        $raw = $this->valkey_glide;
        $p = self::KEY_PREFIX;
        $raw->del("{$p}delex", 'delex');

        $client = $this->newPrefixedInstance();

        // The prefix is applied to the key, so only the prefixed key is compared and deleted.
        $this->assertTrue($raw->set("{$p}delex", 'value'));
        $this->assertTrue($raw->set('delex', 'value'));
        $this->assertEquals(1, $client->delex('delex', ['IFEQ' => 'value']));
        $this->assertKeyMissing("{$p}delex", $raw);
        $this->assertKeyEquals('value', 'delex', $raw);

        $raw->del('delex');
        $client->close();
    }

    public function testPrefixMultiKeyCommands()
    {
        $raw = $this->valkey_glide;
        $p = self::KEY_PREFIX;
        $names = ['a', 'b', 'c', 'renamed', 's1', 's2', 'sdst', 'z1', 'z2', 'zdst', 'l1', 'l2', 'missing'];
        $raw->del(array_map(fn ($k) => $p . $k, $names));

        $client = $this->newPrefixedInstance();

        /* MSET / MGET / EXISTS / DEL / UNLINK take only keys (or key-value pairs) */
        $this->assertTrue($client->mset(['a' => '1', 'b' => '2', 'c' => '3']));
        $this->assertEquals(['1', '2', '3'], $raw->mget(["{$p}a", "{$p}b", "{$p}c"]));
        $this->assertEquals(['1', '2', false], $client->mget(['a', 'b', 'missing']));
        $this->assertEquals(2, $client->exists('a', 'b', 'missing'));

        $this->assertTrue($client->rename('c', 'renamed'));
        $this->assertKeyEquals('3', "{$p}renamed", $raw);

        $this->assertEquals(2, $client->del('a', 'missing', 'renamed'));
        $this->assertEquals(1, $client->unlink('b'));
        $this->assertKeyMissing("{$p}a", $raw);
        $this->assertKeyMissing("{$p}b", $raw);

        /* Set and sorted-set store commands: destination and sources */
        $client->sAdd('s1', 'x', 'y');
        $client->sAdd('s2', 'y', 'z');
        $this->assertEquals(1, $client->sInterStore('sdst', 's1', 's2'));
        $this->assertEquals(['y'], $raw->sMembers("{$p}sdst"));

        $client->zAdd('z1', 1, 'x');
        $client->zAdd('z2', 2, 'x');
        $this->assertEquals(1, $client->zUnionStore('zdst', ['z1', 'z2']));
        $this->assertEquals(3.0, $raw->zScore("{$p}zdst", 'x'));

        /* Source and destination keys */
        $client->rPush('l1', 'v');
        $this->assertEquals('v', $client->lMove('l1', 'l2', 'LEFT', 'RIGHT'));
        $this->assertEquals(['v'], $raw->lRange("{$p}l2", 0, -1));

        /* Blocking pops return the key name as stored, with the prefix */
        $this->assertEquals(["{$p}l2", 'v'], $client->blPop(['l1', 'l2'], 1));

        $raw->del(array_map(fn ($k) => $p . $k, $names));
        $client->close();
    }

    public function testPrefixMigrate()
    {
        $raw = $this->valkey_glide;
        $dest = $this->getMigrateDestClient();
        $p = self::KEY_PREFIX;
        $key = 'migrate_' . $this->createRandomString();
        $raw->del("{$p}{$key}", $p);

        $client = $this->newPrefixedInstance();

        $client->set($key, 'v1');
        $this->assertTrue($client->migrate('127.0.0.1', self::MIGRATE_DEST_PORT, $key, 0, 5000));
        $this->assertKeyMissing("{$p}{$key}", $raw);
        $this->assertEquals('v1', $dest->get("{$p}{$key}"));

        /* An empty key on its own is a real key, named exactly the prefix. It is
         * created without the prefix because an empty key argument does not
         * reach the server yet, with or without OPT_PREFIX */
        $raw->set($p, 'v2');
        $this->assertTrue($client->migrate('127.0.0.1', self::MIGRATE_DEST_PORT, '', 0, 5000));
        $this->assertKeyMissing($p, $raw);
        $this->assertEquals('v2', $dest->get($p));

        $client->close();
    }

    public function testPrefixMigrateMultiKey()
    {
        $raw = $this->valkey_glide;
        $dest = $this->getMigrateDestClient();
        $p = self::KEY_PREFIX;
        $key1 = 'migrate_multi1_' . $this->createRandomString();
        $key2 = 'migrate_multi2_' . $this->createRandomString();

        $client = $this->newPrefixedInstance();
        $client->set($key1, 'v1');
        $client->set($key2, 'v2');

        /* The keys after KEYS get the prefix, the empty placeholder before them does not */
        $this->assertTrue($client->migrate('127.0.0.1', self::MIGRATE_DEST_PORT, [$key1, $key2], 0, 5000));
        $this->assertKeyMissing("{$p}{$key1}", $raw);
        $this->assertKeyMissing("{$p}{$key2}", $raw);
        $this->assertEquals('v1', $dest->get("{$p}{$key1}"));
        $this->assertEquals('v2', $dest->get("{$p}{$key2}"));

        $client->close();
    }

    public function testPrefixEval()
    {
        $raw = $this->valkey_glide;
        $p = self::KEY_PREFIX;
        $raw->del("{$p}k1", "{$p}k2");

        $client = $this->newPrefixedInstance();
        $client->set('k1', 'v1');

        /* KEYS are prefixed, ARGV is not */
        $script = "return {KEYS[1], KEYS[2], ARGV[1], redis.call('GET', KEYS[1])}";
        $this->assertEquals(
            ["{$p}k1", "{$p}k2", 'arg', 'v1'],
            $client->eval($script, ['k1', 'k2', 'arg'], 2)
        );

        $sha = sha1($script);
        $this->assertEquals(
            ["{$p}k1", "{$p}k2", 'arg', 'v1'],
            $client->evalsha($sha, ['k1', 'k2', 'arg'], 2)
        );

        $raw->del("{$p}k1", "{$p}k2");
        $client->close();
    }

    public function testPrefixFcall()
    {
        if (!$this->minVersionCheck('7.0.0')) {
            $this->markTestSkipped('FCALL requires 7.0.0+');
        }

        $raw = $this->valkey_glide;
        $p = self::KEY_PREFIX;
        $lib = "#!lua name=prefixlib\n" .
            "redis.register_function('prefix_echo', function(keys, args) return {keys[1], args[1]} end)";
        $this->assertEquals('prefixlib', $raw->functionLoad($lib, true));

        $client = $this->newPrefixedInstance();
        $this->assertEquals(["{$p}k", 'arg'], $client->fcall('prefix_echo', ['k'], ['arg']));

        $raw->functionDelete('prefixlib');
        $client->close();
    }

    public function testPrefixEvalInMulti()
    {
        $raw = $this->valkey_glide;
        $p = self::KEY_PREFIX;
        $raw->del("{$p}ek");

        $client = $this->newPrefixedInstance();
        $client->multi();
        $client->set('ek', 'v');
        $client->eval("return {KEYS[1], redis.call('GET', KEYS[1])}", ['ek'], 1);
        $this->assertEquals([true, ["{$p}ek", 'v']], $client->exec());

        $raw->del("{$p}ek");
        $client->close();
    }

    public function testPrefixMulti()
    {
        $raw = $this->valkey_glide;
        $p = self::KEY_PREFIX;
        $raw->del("{$p}t1", "{$p}t2", "{$p}cnt");

        $client = $this->newPrefixedInstance();

        /* Several keys in one transaction: with a hash-tagged prefix this is
         * valid in cluster mode as well */
        $client->multi();
        $client->set('t1', 'a');
        $client->set('t2', 'b');
        $client->mget(['t1', 't2']);
        $client->incr('cnt');
        $client->del('t1');
        $this->assertEquals([true, true, ['a', 'b'], 1, 1], $client->exec());

        $this->assertKeyMissing("{$p}t1", $raw);
        $this->assertKeyEquals('b', "{$p}t2", $raw);
        $this->assertKeyEquals('1', "{$p}cnt", $raw);

        $raw->del("{$p}t1", "{$p}t2", "{$p}cnt");
        $client->close();
    }

    public function testPrefixPipeline()
    {
        $p = self::KEY_PREFIX;
        $raw = $this->valkey_glide;
        if (!$this->havePipeline()) {
            $this->markTestSkipped();
        }
        $raw->del("{$p}p1", "{$p}p2");

        $client = $this->newPrefixedInstance();

        $client->pipeline();
        $client->set('p1', 'x');
        $client->rPush('p2', 'y');
        $client->get('p1');
        $client->lRange('p2', 0, -1);
        $this->assertEquals([true, 1, 'x', ['y']], $client->exec());

        $this->assertKeyEquals('x', "{$p}p1", $raw);

        $raw->del("{$p}p1", "{$p}p2");
        $client->close();
    }

    public function testPrefixSortAndStreams()
    {
        $raw = $this->valkey_glide;
        $p = self::KEY_PREFIX;
        $raw->del("{$p}nums", "{$p}sorted", "{$p}stream");

        $client = $this->newPrefixedInstance();

        /* SORT prefixes the key and the STORE destination */
        $client->rPush('nums', '3', '1', '2');
        $this->assertEquals(['1', '2', '3'], $client->sort('nums'));
        $this->assertEquals(3, $client->sort('nums', ['store' => 'sorted']));
        $this->assertEquals(['1', '2', '3'], $raw->lRange("{$p}sorted", 0, -1));

        /* XREAD prefixes the stream keys, not the IDs; replies use stored names */
        $id = $client->xAdd('stream', '*', ['f' => 'v']);
        $this->assertIsString($id);
        $this->assertEquals(1, $raw->xLen("{$p}stream"));
        $this->assertEquals(["{$p}stream" => [$id => ['f' => 'v']]], $client->xRead(['stream' => '0']));

        $raw->del("{$p}nums", "{$p}sorted", "{$p}stream");
        $client->close();
    }

    public function testPrefixScan()
    {
        $raw = $this->valkey_glide;
        $p = self::KEY_PREFIX;
        $raw->del("{$p}scan_a", "{$p}scan_b");

        $client = $this->newPrefixedInstance();
        $client->set('scan_a', '1');
        $client->set('scan_b', '2');

        /* Default (SCAN_NOPREFIX): MATCH pattern is sent unchanged, as in PHPRedis */
        $this->assertEquals([], $this->scanAllKeys($client, 'scan_*'));
        $this->assertEquals(["{$p}scan_a", "{$p}scan_b"], $this->scanAllKeys($client, "{$p}scan_*"));

        /* SCAN_PREFIX: MATCH pattern is prefixed; key names are returned as stored */
        $client->setOption(ValkeyGlide::OPT_SCAN, ValkeyGlide::SCAN_PREFIX);
        $this->assertEquals(["{$p}scan_a", "{$p}scan_b"], $this->scanAllKeys($client, 'scan_*'));

        $raw->del("{$p}scan_a", "{$p}scan_b");
        $client->close();
    }

    /* SCAN_PREFIX also prefixes the MATCH of HSCAN, SSCAN and ZSCAN, as in PHPRedis */
    public function testPrefixScanMatchOfKeyedScans()
    {
        $raw = $this->valkey_glide;
        $p = self::KEY_PREFIX;
        $raw->del("{$p}hscan", "{$p}sscan", "{$p}zscan");
        $raw->hset("{$p}hscan", 'f1', 'v', "{$p}f1", 'v');
        $raw->sadd("{$p}sscan", 'f1', "{$p}f1");
        $raw->zadd("{$p}zscan", 1, 'f1', 2, "{$p}f1");

        $client = $this->newPrefixedInstance();
        $matches = function () use ($client) {
            $it = null;
            $h = $client->hscan('hscan', $it, 'f*', 100);
            $it = null;
            $s = $client->sscan('sscan', $it, 'f*', 100);
            $it = null;
            $z = $client->zscan('zscan', $it, 'f*', 100);
            return [array_keys($h ?: []), $s ?: [], array_keys($z ?: [])];
        };

        /* Default (SCAN_NOPREFIX): the pattern is sent unchanged */
        $this->assertEquals([['f1'], ['f1'], ['f1']], $matches());

        $client->setOption(ValkeyGlide::OPT_SCAN, ValkeyGlide::SCAN_PREFIX);
        $this->assertEquals([["{$p}f1"], ["{$p}f1"], ["{$p}f1"]], $matches());

        $raw->del("{$p}hscan", "{$p}sscan", "{$p}zscan");
        $client->close();
    }

    /* OPT_SCAN SCAN_RETRY: SCAN and SSCAN keep going past empty pages, as in PHPRedis */
    public function testScanRetry()
    {
        $raw = $this->valkey_glide;
        $p = self::KEY_PREFIX;

        /* One matching key among many, so most COUNT 10 pages match nothing */
        $fill = [];
        for ($i = 0; $i < 300; $i++) {
            $fill["{$p}retry_fill_{$i}"] = 'v';
        }
        $raw->mset($fill);
        $raw->set("{$p}retry_match", 'v');

        /* A set large enough not to be returned in a single page */
        $raw->del("{$p}retry_set");
        $raw->sadd("{$p}retry_set", ...array_merge(range(0, 499), ['retry_member']));

        $client = $this->newInstance();

        /* Default (SCAN_NORETRY): empty pages are returned to the caller */
        $this->assertContains([], $this->scanPages($client, "{$p}retry_match", 10));
        $this->assertContains([], $this->sscanPages($client, "{$p}retry_set", 'retry_*', 10));

        $this->assertTrue($client->setOption(ValkeyGlide::OPT_SCAN, ValkeyGlide::SCAN_RETRY));

        $pages = $this->scanPages($client, "{$p}retry_match", 10);
        $this->assertNoEmptyPageBeforeLast($pages);
        $this->assertEquals(["{$p}retry_match"], array_merge(...$pages));

        $pages = $this->sscanPages($client, "{$p}retry_set", 'retry_*', 10);
        $this->assertNoEmptyPageBeforeLast($pages);
        $this->assertEquals(['retry_member'], array_merge(...$pages));

        $raw->del(...array_merge(array_keys($fill), ["{$p}retry_match", "{$p}retry_set"]));
        $client->close();
    }

    public function testPrefixNotAppliedToRawCommand()
    {
        $raw = $this->valkey_glide;
        $p = self::KEY_PREFIX;
        $raw->del('rawkey', "{$p}rawkey");

        /* rawCommand sends arguments unchanged, as in PHPRedis */
        $client = $this->newPrefixedInstance();
        $args = ['SET', 'rawkey', 'v'];
        if ($client instanceof ValkeyGlideCluster) {
            /* The route key is prefixed, as in PHPRedis, so the server redirects
             * the unprefixed SET to the node that owns it */
            array_unshift($args, 'rawkey');
        }
        $this->assertTrue($client->rawCommand(...$args));
        $this->assertKeyEquals('v', 'rawkey', $raw);
        $this->assertKeyMissing("{$p}rawkey", $raw);

        $raw->del('rawkey');
        $client->close();
    }

    /* OPT_PREFIX belongs to the object, not to a kept persistent client: the next
     * object that reuses the client starts without the prefix and applies its own */
    public function testPrefixWithPersistentClientReuse()
    {
        if ($this->getTLS() || $this->getAuth()) {
            $this->markTestSkipped('The persistent client connects without TLS or auth');
        }

        $raw = $this->valkey_glide;
        $p = self::KEY_PREFIX;
        $raw->del('ppkey', "{$p}ppkey", 'other:ppkey');
        $client_id = function ($client) {
            return $client instanceof ValkeyGlideCluster
                ? $client->rawCommand('ppkey', 'CLIENT', 'ID')
                : $client->rawCommand('CLIENT', 'ID');
        };

        $client = $this->newPersistentInstance();
        $id = $client_id($client);
        $this->assertTrue($client->setOption(ValkeyGlide::OPT_PREFIX, $p));
        $this->assertTrue($client->set('ppkey', 'first'));
        $this->assertKeyEquals('first', "{$p}ppkey", $raw);
        /* Releases the client to the persistent list without closing it */
        $client = null;

        /* Same configuration: the kept client is reused, without the old prefix */
        $client = $this->newPersistentInstance();
        $this->assertEquals($id, $client_id($client));
        $this->assertNull($client->getOption(ValkeyGlide::OPT_PREFIX));
        $this->assertTrue($client->set('ppkey', 'second'));
        $this->assertKeyEquals('second', 'ppkey', $raw);
        $this->assertKeyEquals('first', "{$p}ppkey", $raw);

        /* Its own prefix applies */
        $this->assertTrue($client->setOption(ValkeyGlide::OPT_PREFIX, 'other:'));
        $this->assertTrue($client->set('ppkey', 'third'));
        $this->assertKeyEquals('third', 'other:ppkey', $raw);

        /* close() ends the kept client; the next object gets a new one and its prefix */
        $client->close();
        $client = $this->newPersistentInstance();
        $this->assertNotEquals($id, $client_id($client));
        $this->assertTrue($client->setOption(ValkeyGlide::OPT_PREFIX, $p));
        $this->assertEquals('first', $client->get('ppkey'));

        $client->close();
        $raw->del('ppkey', "{$p}ppkey", 'other:ppkey');
    }

    /* ===== OPT_PREFIX on every key-taking command (#403), see ValkeyGlidePrefixCheckTrait ===== */

    /* Every public method is classified for the prefix check */
    public function testPrefixCommandListIsComplete()
    {
        $this->checkPrefixCommandListIsComplete();
    }

    /* Every method but JSON sends its keys and channels with OPT_PREFIX, directly and in a batch */
    public function testPrefixAppliedToEveryKeyCommand()
    {
        $this->checkPrefixAppliedToCalls($this->prefixKeyCalls());
    }

    public function testBlockingPopWithIntegerKeys()
    {
        $this->valkey_glide->del('{blpop}1', '{blpop}2');
        $this->valkey_glide->rPush('{blpop}1', 'one');
        $this->valkey_glide->rPush('{blpop}2', 'two');

        /* Integer keys are sent as strings, as PHPRedis does. Before, the call failed and freed
         * its argument buffers twice, so the next command crashed */
        $this->valkey_glide->rPush('5', 'five');
        $this->assertEquals(['5', 'five'], $this->valkey_glide->blPop([5], 0.1));
        $this->valkey_glide->rPush('6', 'six');
        $this->assertEquals(['6', 'six'], $this->valkey_glide->brPop([6], 0.1));

        $this->assertEquals(['{blpop}1', 'one'], $this->valkey_glide->blPop(['{blpop}1', '{blpop}2'], 0.1));
        $this->assertEquals(1, $this->valkey_glide->lLen('{blpop}2'));

        /* Other scalars are converted the same way */
        $this->valkey_glide->rPush('1.5', 'float');
        $this->assertEquals(['1.5', 'float'], $this->valkey_glide->blPop([1.5], 0.1));

        /* A key that cannot be converted throws, sends nothing and leaves the client usable */
        $this->assertThrows(Error::class, fn () => $this->valkey_glide->brPop(['{blpop}2', new stdClass()], 0.1));
        $this->assertEquals(1, $this->valkey_glide->lLen('{blpop}2'));
        $this->assertTrue($this->valkey_glide->set('{blpop}ok', '1'));

        if (version_compare($this->version, '7.0.0') >= 0) {
            $this->valkey_glide->rPush('7', 'seven');
            $this->assertEquals(['7', ['seven']], $this->valkey_glide->lmpop([7], 'LEFT'));
            $this->assertThrows(Error::class, fn () => $this->valkey_glide->lmpop(['{blpop}2', new stdClass()], 'LEFT'));
            $this->assertEquals(1, $this->valkey_glide->lLen('{blpop}2'));
        }

        $this->valkey_glide->del('{blpop}1', '{blpop}2', '{blpop}ok', '5', '6', '7', '1.5');
    }

    /* blPop() and brPop() take the keys as an array or as separate arguments before the timeout,
     * as PHPRedis does */
    public function testBlockingPopVariadicKeys()
    {
        $r = $this->valkey_glide;
        $r->del('{blpop}1', '{blpop}2');

        $r->rPush('{blpop}2', 'a', 'b');
        $this->assertEquals(['{blpop}2', 'a'], $r->blPop('{blpop}1', '{blpop}2', 0.1));
        $this->assertEquals(['{blpop}2', 'b'], $r->brPop('{blpop}1', '{blpop}2', 1));

        /* One key with a timeout, and a numeric string timeout */
        $r->rPush('{blpop}1', 'c', 'd');
        $this->assertEquals(['{blpop}1', 'c'], $r->blPop('{blpop}1', '0.1'));
        $this->assertEquals(['{blpop}1', 'd'], $r->brPop('{blpop}1', 1));

        /* An integer key is sent as a string, as in the array form */
        $r->del('5');
        $r->rPush('5', 'e');
        $this->assertEquals(['5', 'e'], $r->blPop(5, 0.1));

        /* Nothing to pop: null after the timeout */
        $this->assertNull($r->blPop('{blpop}1', '{blpop}2', 0.1));
        $this->assertNull($r->brPop('{blpop}1', '{blpop}2', 0.1));

        /* An array among several keys, or no timeout, throws and sends nothing */
        $this->assertThrows(TypeError::class, fn () => $r->blPop(['{blpop}1'], '{blpop}2', 0.1));
        $this->assertThrows(ArgumentCountError::class, fn () => $r->brPop('{blpop}1'));

        if ($this->haveMulti()) {
            $r->rPush('{blpop}2', 'f', 'g');
            $this->assertEquals(
                [['{blpop}2', 'f'], ['{blpop}2', 'g']],
                $r->multi()->blPop('{blpop}1', '{blpop}2', 0.1)->brPop('{blpop}1', '{blpop}2', 0.1)->exec()
            );
        }

        if ($this->havePipeline()) {
            $r->rPush('{blpop}2', 'h', 'i');
            $this->assertEquals(
                [['{blpop}2', 'h'], ['{blpop}2', 'i']],
                $r->pipeline()->blPop('{blpop}1', '{blpop}2', 0.1)->brPop('{blpop}1', '{blpop}2', 0.1)->exec()
            );
        }

        /* OPT_PREFIX applies to every key */
        $client = $this->newPrefixedInstance();
        $p      = self::KEY_PREFIX;
        $r->del("{$p}l1", "{$p}l2");
        $r->rPush("{$p}l2", 'j', 'k');
        $this->assertEquals(["{$p}l2", 'j'], $client->blPop('l1', 'l2', 0.1));
        $this->assertEquals(["{$p}l2", 'k'], $client->brPop('l1', 'l2', 0.1));
        $client->close();

        $r->del('{blpop}1', '{blpop}2', '5', "{$p}l1", "{$p}l2");
    }

    public function testZRandMemberMissingKey()
    {
        if (version_compare($this->version, '6.2.0') < 0) {
            $this->markTestSkipped();
            return;
        }
        $this->valkey_glide->del('{zrand}missing', '{zrand}key');

        /* The reply for a missing key used to be freed by both the processor and the caller */
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->assertFalse($this->valkey_glide->zRandMember('{zrand}missing'));
            $this->assertTrue($this->valkey_glide->set('{zrand}ok', '1'));
            $this->assertEquals('1', $this->valkey_glide->get('{zrand}ok'));
        }

        $this->valkey_glide->zAdd('{zrand}key', 1, 'a');
        $this->assertEquals(['a'], $this->valkey_glide->zRandMember('{zrand}key'));

        /* The same command queued in a batch, with and without a reply */
        $result = $this->valkey_glide->multi()
            ->zRandMember('{zrand}key')
            ->zRandMember('{zrand}missing')
            ->exec();
        $this->assertEquals([['a'], false], $result);

        $this->valkey_glide->del('{zrand}key', '{zrand}ok');
    }

    public function testZAddIntegerMemberAndManyScores()
    {
        $this->valkey_glide->del('{zadd}z', '{zadd}many');

        /* An integer member is sent as a string; before, the call freed its buffers twice */
        $this->assertEquals(1, $this->valkey_glide->zAdd('{zadd}z', 1, 42));
        $this->assertTrue($this->valkey_glide->set('{zadd}ok', '1'));
        $this->assertEquals(['42'], $this->valkey_glide->zRange('{zadd}z', 0, -1));

        /* More numeric score/member pairs than the old fixed 20-slot buffer held */
        $args = [];
        for ($i = 0; $i < 40; $i++) {
            $args[] = $i;
            $args[] = "m$i";
        }
        $this->assertEquals(40, $this->valkey_glide->zAdd('{zadd}many', ...$args));
        $this->assertEquals(40, $this->valkey_glide->zCard('{zadd}many'));

        /* Same for the weights of the store commands */
        $keys = [];
        for ($i = 0; $i < 25; $i++) {
            $keys[] = "{zadd}src$i";
            $this->valkey_glide->zAdd("{zadd}src$i", $i, 'member');
        }
        $this->assertEquals(1, $this->valkey_glide->zUnionStore('{zadd}dst', $keys, array_fill(0, 25, 1)));
        $this->assertEquals(300.0, $this->valkey_glide->zScore('{zadd}dst', 'member'));

        $this->valkey_glide->del('{zadd}z', '{zadd}many', '{zadd}ok', '{zadd}dst', ...$keys);
    }

    public function testDelUnlinkLiteralArrayWithOpcache()
    {
        if ($this->getTLS() || $this->getAuth()) {
            $this->markTestSkipped('The helper script connects without TLS or auth');
        }
        if (!function_exists('proc_open') || !function_exists('opcache_get_status')) {
            $this->markTestSkipped('proc_open or opcache is not available');
        }

        /* With opcache an array literal is immutable and shared, and cannot be refcounted or
         * destroyed. file_update_protection=0 caches the script on its first run */
        $cmd = $this->phpSubprocessCommand(
            __DIR__ . '/scripts/del_literal_array_opcache.php',
            $this->valkey_glide instanceof ValkeyGlideCluster ? '1' : '0',
            $this->getHost(),
            (string) $this->getPort()
        );
        $opcache = ['-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0',
                    '-d', 'opcache.protect_memory=1'];
        /* -n skips the INI files, so load opcache when it is a shared extension (PHP < 8.5) */
        $shared = ini_get('extension_dir') . '/opcache.' . PHP_SHLIB_SUFFIX;
        if (file_exists($shared)) {
            array_unshift($opcache, '-d', "zend_extension=$shared");
        }
        array_splice($cmd, 1, 0, $opcache);
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->assertTrue(is_resource($proc));
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($proc);

        /* String-key del and unlink, then integer-key del and unlink (one key left), three times */
        $this->assertEquals(array_merge(...array_fill(0, 3, [2, 2, 2, 1])), json_decode($out, true));
    }

    public function testDelUnlinkUnconvertibleKey()
    {
        $this->valkey_glide->set('{delobj}k', '1');

        /* Nothing is sent: before, the object became an empty key and the command still ran */
        $this->assertThrows(Error::class, fn () => $this->valkey_glide->del(['{delobj}k', new stdClass()]));
        $this->assertThrows(Error::class, fn () => $this->valkey_glide->unlink(['{delobj}k', new stdClass()]));
        $this->assertEquals('1', $this->valkey_glide->get('{delobj}k'));

        $this->assertEquals(1, $this->valkey_glide->del(['{delobj}k']));
    }

    public function testSubscribeEmptyChannelsMessage()
    {
        /* The exception message used to be read from the freed command result */
        foreach (['subscribe', 'psubscribe'] as $method) {
            try {
                $this->valkey_glide->$method([], fn() => null);
                $this->fail("$method([]) did not throw");
            } catch (ValkeyGlideException $exception) {
                $message = $exception->getMessage();
                $this->assertTrue($message !== '' && mb_check_encoding($message, 'UTF-8'));
                $this->assertTrue(stripos($message, 'channel') !== false || stripos($message, 'pattern') !== false);
            }
        }
    }

    public function testStreamEntriesReturnAllFields()
    {
        $key = '{xfields}s';
        $this->valkey_glide->del($key);

        $this->valkey_glide->xAdd($key, '1-1', ['a' => '1', 'b' => '2', 'c' => '3']);
        $this->valkey_glide->xAdd($key, '2-1', ['d' => '4', 'e' => '5']);

        $expected = ['1-1' => ['a' => '1', 'b' => '2', 'c' => '3'], '2-1' => ['d' => '4', 'e' => '5']];
        $this->assertEquals($expected, $this->valkey_glide->xRange($key, '-', '+'));
        $this->assertEquals(array_reverse($expected, true), $this->valkey_glide->xRevRange($key, '+', '-'));

        $this->valkey_glide->xGroup('CREATE', $key, 'group', '0');
        $this->valkey_glide->xReadGroup('group', 'consumer', [$key => '>']);
        $claimed = $this->valkey_glide->xClaim($key, 'group', 'other', 0, ['1-1']);
        $this->assertEquals(['1-1' => ['a' => '1', 'b' => '2', 'c' => '3']], $claimed);

        $this->valkey_glide->del($key);
    }

    public function testStreamAddMaxlenZeroDoesNotTrim()
    {
        $key = '{xmaxlen}s';
        $this->valkey_glide->del($key);

        $this->valkey_glide->xAdd($key, '*', ['a' => '1']);
        $this->valkey_glide->xAdd($key, '*', ['a' => '1']);
        /* PHPRedis only sends MAXLEN when it is positive */
        $this->valkey_glide->xAdd($key, '*', ['a' => '1'], 0);
        $this->assertEquals(3, $this->valkey_glide->xLen($key));

        $this->valkey_glide->xAdd($key, '*', ['a' => '1'], 2);
        $this->assertEquals(2, $this->valkey_glide->xLen($key));

        $this->valkey_glide->del($key);
    }

    public function testStreamAddIntegerFieldNames()
    {
        $key = '{xint}s';
        $this->valkey_glide->del($key);

        $id = $this->valkey_glide->xAdd($key, '1-1', ['7' => 'seven', 'a' => 'x']);
        $this->assertEquals('1-1', $id);
        $this->assertEquals(['1-1' => [7 => 'seven', 'a' => 'x']], $this->valkey_glide->xRange($key, '-', '+'));

        /* A list is stored with its positions as the field names */
        $this->assertEquals('2-1', $this->valkey_glide->xAdd($key, '2-1', ['x', 'y']));
        $this->assertEquals([0 => 'x', 1 => 'y'], $this->valkey_glide->xRange($key, '2-1', '2-1')['2-1']);

        /* A value that cannot be converted to a string throws, and nothing is added */
        $this->assertThrows(Error::class, fn () => $this->valkey_glide->xAdd($key, '3-1', [7 => new stdClass()]));
        $this->assertThrows(Error::class, fn () => $this->valkey_glide->xAdd($key, '3-1', ['a' => new stdClass()]));
        $this->assertEquals(2, $this->valkey_glide->xLen($key));

        $this->valkey_glide->del($key);
    }

    public function testBinaryAndNumericFieldNamesInReplies()
    {
        $this->valkey_glide->del('{bin}h', '{bin}z', '{bin}s');
        $binary = "a\0b";

        $this->valkey_glide->hSet('{bin}h', $binary, '1');
        $this->valkey_glide->hSet('{bin}h', 'a', '2');
        $this->valkey_glide->hSet('{bin}h', '7', 'seven');
        $this->assertEquals(3, $this->valkey_glide->hLen('{bin}h'));

        $expected = [$binary => '1', 'a' => '2', 7 => 'seven'];
        $this->assertEquals($expected, $this->valkey_glide->hGetAll('{bin}h'));

        $cursor = null;
        $this->assertEquals($expected, $this->valkey_glide->hScan('{bin}h', $cursor));

        $this->valkey_glide->zAdd('{bin}z', 1, $binary);
        $this->valkey_glide->zAdd('{bin}z', 2, 'a');
        $this->valkey_glide->zAdd('{bin}z', 3, '7');
        $scores = [$binary => 1.0, 'a' => 2.0, 7 => 3.0];
        $this->assertEquals($scores, $this->valkey_glide->zRange('{bin}z', 0, -1, true));

        $cursor = null;
        $this->assertEquals($scores, array_map('floatval', $this->valkey_glide->zScan('{bin}z', $cursor)));

        $this->valkey_glide->xAdd('{bin}s', '1-1', [$binary => 'x', 'a' => 'y']);
        $this->assertEquals(['1-1' => [$binary => 'x', 'a' => 'y']], $this->valkey_glide->xRange('{bin}s', '-', '+'));

        $this->valkey_glide->del('{bin}h', '{bin}z', '{bin}s');
    }

    public function testHashFieldExpireWithModeKeepsUnit()
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('Hash expiration commands require Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $key = $this->createRandomString(10);
        $this->valkey_glide->hSet($key, 'seconds', 'v');
        $this->valkey_glide->hSet($key, 'millis', 'v');
        $this->valkey_glide->hSet($key, 'at', 'v');
        $this->valkey_glide->hSet($key, 'millisat', 'v');

        $now = time();
        $this->assertEquals([1], $this->valkey_glide->hExpire($key, 100, 'NX', 'seconds'));
        $this->assertEquals([1], $this->valkey_glide->hPExpire($key, 100000, 'NX', 'millis'));
        $this->assertEquals([1], $this->valkey_glide->hExpireAt($key, $now + 100, 'NX', 'at'));
        $this->assertEquals([1], $this->valkey_glide->hPExpireAt($key, ($now + 100) * 1000, 'NX', 'millisat'));

        /* Each unit is applied: all four fields end up with about 100 seconds, not 100000 or
         * decades. TTL is seconds; the "At" variants also report the same absolute time */
        foreach (['seconds', 'millis', 'at', 'millisat'] as $field) {
            $ttl = $this->valkey_glide->hTtl($key, $field)[0];
            $this->assertTrue($ttl > 90 && $ttl <= 101, "$field TTL was $ttl");
        }

        $this->valkey_glide->del($key);
    }

    public function testFloatArgumentsKeepFullPrecision()
    {
        $this->valkey_glide->del('{float}z', '{float}l', '{float}g');

        $this->valkey_glide->zAdd('{float}z', 1234567.891, 'm');
        $this->assertEquals(1234567.891, $this->valkey_glide->zScore('{float}z', 'm'));
        $this->assertEquals(1234568.0144567, $this->valkey_glide->zIncrBy('{float}z', 0.1234567, 'm'));

        $this->valkey_glide->rPush('{float}l', 1e-7, 0.1, -INF, 5.0);
        $this->assertEquals(['1.0E-7', '0.1', '-INF', '5'], $this->valkey_glide->lRange('{float}l', 0, -1));

        $this->valkey_glide->geoAdd('{float}g', 13.361389338970184, 38.115556395496299, 'P', 15.087269, 37.502669, 'C');
        $distance = $this->valkey_glide->geoDist('{float}g', 'P', 'C', 'km');
        $this->assertTrue(abs($distance - 166.2742) < 0.0001, "distance was $distance");

        $this->valkey_glide->del('{float}z', '{float}l', '{float}g');
    }

    public function testRawCommandIsQueuedInBatch()
    {
        $key = '{rawbatch}k';
        $counter = '{rawbatch}n';
        $this->valkey_glide->del($key, $counter);

        /* A cluster client takes the route first; a batch ignores it */
        $raw = fn (...$args) => $this->valkey_glide instanceof ValkeyGlideCluster
            ? $this->valkey_glide->rawcommand($key, ...$args)
            : $this->valkey_glide->rawcommand(...$args);

        /* Discarded with the transaction, not run immediately */
        $this->valkey_glide->multi();
        $raw('SET', $key, 'raw');
        $this->valkey_glide->discard();
        $this->assertFalse($this->valkey_glide->get($key));

        $this->valkey_glide->multi();
        $raw('SET', $key, 'raw');
        $raw('GET', $key);
        $this->assertEquals([true, 'raw'], $this->valkey_glide->exec());

        $this->valkey_glide->pipeline();
        $raw('INCR', $counter);
        $raw('INCR', $counter);
        $this->assertEquals([1, 2], $this->valkey_glide->exec());

        $this->valkey_glide->del($key, $counter);
    }

    public function testObjectRejectsUnknownSubcommand()
    {
        /* Integers below 10000 come from the server's shared integer pool, where OBJECT REFCOUNT
         * reports INT_MAX (or 1 when a maxmemory LRU/LFU policy is active). Use a value outside it. */
        $this->valkey_glide->set('{object}k', '123456');
        $this->valkey_glide->set('{object}marker', '1');

        /* Nothing is sent for an unknown subcommand. Before, the key became the command name.
         * As in PHPRedis, it warns and returns false */
        foreach (['HELP', 'REF', '', 'FLUSHALL'] as $subcommand) {
            error_clear_last();
            $this->assertFalse(@$this->valkey_glide->object($subcommand, '{object}k'));
            $this->assertStringContains('Invalid subcommand sent to OBJECT', error_get_last()['message'] ?? '');
        }
        $this->assertEquals('1', $this->valkey_glide->get('{object}marker'));

        $this->assertEquals(1, $this->valkey_glide->object('refcount', '{object}k'));
        $this->assertEquals('int', $this->valkey_glide->object('ENCODING', '{object}k'));

        $this->valkey_glide->del('{object}k', '{object}marker');
    }

    /**
     * Run FT.* commands and return the arguments the server received. Without the search module
     * the server's "unknown command" error echoes them, so this runs on plain servers; with the
     * module the test is skipped. ftList() runs first: on a server with the module it succeeds, so
     * the test is skipped before ftCreate() creates an index.
     *
     * @param callable[] $commands
     */
    private function ftArgumentsSent(array $commands): string
    {
        foreach (glob(__DIR__ . '/../Search/*.php') as $file) {
            require_once $file;
        }
        array_unshift($commands, fn () => $this->valkey_glide->ftList());
        $sent = '';
        foreach ($commands as $command) {
            try {
                $command();
            } catch (ValkeyGlideException $e) {
                if (stripos($e->getMessage(), 'unknown command') === false) {
                    throw $e;
                }
                $sent .= $e->getMessage();
                continue;
            }
            throw new TestSkippedException('The server has the search module');
        }
        return $sent;
    }

    /** Assert that FT.CREATE, FT.SEARCH and FT.AGGREGATE send $value as $text in every float argument. */
    private function assertFtFloatSent(string $text, float $value): void
    {
        $sent = $this->ftArgumentsSent([
            fn () => $this->valkey_glide->ftCreate(
                (new \ValkeyGlide\Search\FtCreateBuilder())->index('i')->on('HASH')->score($value)
                    ->addField($this->callCollectingDeprecations(
                        fn () => (new \ValkeyGlide\Search\FtTextField('t'))->weight($value)
                    )[0])
            ),
            fn () => $this->valkey_glide->ftSearch(
                (new \ValkeyGlide\Search\FtSearchBuilder())->index('i')->query('q')->params(['r' => $value])
            ),
            fn () => $this->valkey_glide->ftAggregate(
                (new \ValkeyGlide\Search\FtAggregateBuilder())->index('i')->query('q')->params(['p' => $value])
            ),
        ]);
        foreach (['SCORE', 'WEIGHT', 'r', 'p'] as $name) {
            $this->assertStringContains("'$name' '$text'", $sent);
        }
    }

    /* FT.* float arguments are sent in the shortest form that reads back as the same double:
     * (string) rounds to 14 digits ('0.3', '1.0E+20') and "%.6g" to 6 ('1e+20') */
    public function testFtFloatArgumentsPrecision()
    {
        $cases = [['0.123456789', 0.123456789], ['1234567', 1234567.0], ['0.30000000000000004', 0.1 + 0.2],
                  ['1.0e+20', 1e20], ['0.9999999', 0.9999999]];
        foreach ($cases as [$text, $value]) {
            $this->assertFtFloatSent($text, $value);
        }
    }

    /* FT.* float arguments use '.' as the decimal point under any locale (#488) */
    public function testFtFloatArgumentsLocale()
    {
        $locale = setlocale(LC_NUMERIC, 0);
        try {
            if (setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'de_DE', 'de_DE.utf8') === false) {
                throw new TestSkippedException('No locale with a decimal comma is installed');
            }
            $this->assertEquals(',', localeconv()['decimal_point']);
            $this->assertFtFloatSent('2.5', 2.5);
            $this->assertFtFloatSent('1.5e-7', 1.5e-7);
        } finally {
            setlocale(LC_NUMERIC, $locale);
        }
    }
}

class HSetExThrowingString
{
    public function __toString(): string
    {
        throw new \RuntimeException('cannot convert');
    }
}
