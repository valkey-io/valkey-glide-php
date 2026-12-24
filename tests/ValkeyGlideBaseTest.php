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

require_once __DIR__ . "/TestSuite.php";

/**
 * ValkeyGlide Base Test Class
 * Abstract base class providing infrastructure methods for ValkeyGlide tests
 * Contains no actual test methods - only setup and helper functionality
 */
abstract class ValkeyGlideBaseTest extends TestSuite
{
    private static $debug_logged = false;
    private static $version_logged = false;

    /* Connection timeout (ms) for the suites' clients, set explicitly so the suites
     * don't depend on the default */
    protected const CONNECTION_TIMEOUT_MS = 2000;

    /* $pids (process ids by port), or null unless ps shows each as a server process on this host
     * listening on that port */
    protected function localServerPids(array $pids): ?array
    {
        if (!$pids || !function_exists('exec')) {
            return null;
        }
        foreach ($pids as $port => $pid) {
            $command = (string) exec('ps -o command= -p ' . (int) $pid);
            if (!str_contains($command, '-server') || !str_contains($command, ':' . $port)) {
                return null;
            }
        }
        return $pids;
    }

    /* $pids from localServerPids(), or skip the test when the servers are not on this host. On
     * GitHub Actions, where the servers always run on the runner, fail instead, so a missing ps
     * does not silently skip the test. */
    protected function requireLocalServers(?array $pids, string $what): array
    {
        if ($pids === null) {
            if (getenv('GITHUB_ACTIONS')) {
                throw new RuntimeException("$what must run on this host, and ps must see them");
            }
            $this->markTestSkipped("Needs $what to run on this host");
        }
        return $pids;
    }

    /* Run $fn while the processes are stopped with SIGSTOP, then resume them. A signalled process
     * stops asynchronously, so wait until ps reports each one as stopped. If one is not stopped
     * within a second, fail without running $fn and return null. */
    protected function whileStopped(array $pids, callable $fn): mixed
    {
        $list = implode(' ', $pids);
        /* If this process dies without running finally (SIGKILL, a fatal error, exit()), a
         * detached shell resumes the servers after 30 s; finally stops it once they are resumed.
         * $fn must finish well inside those 30 s */
        $guard = (int) exec("sh -c 'sleep 30; kill -CONT $list' > /dev/null 2>&1 & echo \$!");
        exec("kill -STOP $list", $output, $status);
        try {
            $deadline = hrtime(true) + 1_000_000_000;
            $running = $pids;
            while ($status === 0 && $running && hrtime(true) < $deadline) {
                usleep(1000);
                $running = array_filter($running, fn (int $pid) => !str_starts_with((string) exec("ps -o state= -p $pid"), 'T'));
            }
            return $this->assertEquals([], $running) ? $fn() : null;
        } finally {
            exec("kill -CONT $list");
            if ($guard > 0) {
                exec("kill $guard > /dev/null 2>&1");
            }
        }
    }

    /* Asserts that $call throws ValkeyGlideException for a request timeout: the core's message,
     * and its Timeout error type (2) as the code */
    protected function assertThrowsTimeout(callable $call): void
    {
        try {
            $call();
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains('timed out', $e->getMessage());
            $this->assertEquals(2, $e->getCode());
            return;
        }
        $this->fail('No ValkeyGlideException thrown');
    }

    /* Asserts that $call throws ValkeyGlideException with $code and a message containing
     * $message */
    protected function assertThrowsWithCode(callable $call, int $code, string $message): void
    {
        try {
            $call();
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($message, $e->getMessage());
            $this->assertEquals($code, $e->getCode());
            return;
        }
        $this->fail('No ValkeyGlideException thrown');
    }

    /* Asserts that $call throws a ValkeyGlideException (not any other Throwable) with $message */
    protected function assertThrowsGlideException(string $message, callable $call, string $what = ''): bool
    {
        try {
            $call();
        } catch (Throwable $e) {
            if (!$e instanceof ValkeyGlideException) {
                return $this->fail("$what: expected ValkeyGlideException, got " . get_class($e) . ': ' . $e->getMessage());
            }
            return $this->assertEquals($message, $e->getMessage());
        }
        return $this->fail("$what: no exception");
    }

    /**
     * Call $fn collecting E_DEPRECATED and E_USER_DEPRECATED messages; returns [result, messages].
     * The extension's C code raises E_DEPRECATED (php_error_docref); PHP code such as the Search
     * builders can only raise the E_USER_* levels (trigger_error), so both are collected.
     */
    protected function callCollectingDeprecations(callable $fn): array
    {
        $messages = [];
        set_error_handler(function ($errno, $errstr) use (&$messages) {
            $messages[] = $errstr;
            return true;
        }, E_DEPRECATED | E_USER_DEPRECATED);
        try {
            $result = $fn();
        } finally {
            restore_error_handler();
        }
        return [$result, $messages];
    }

    public function __construct($host, $port, $auth, $tls)
    {
        parent::__construct($host, $port, $auth, $tls);
    }

    /* City lat/long */
    protected $cities = [
        'Chico'         => [-121.837478, 39.728494],
        'Sacramento'    => [-121.494400, 38.581572],
        'Gridley'       => [-121.693583, 39.363777],
        'Marysville'    => [-121.591355, 39.145725],
        'Cupertino'     => [-122.032182, 37.322998]
    ];

    protected const STANDALONE_PORT = 6379;
    protected const CLUSTER_PORT = 7001;
    protected const AUTH_PORT_CLUSTER = 5001;
    // TLS configuration
    protected const TLS_PORT_STANDALONE = 6400;
    protected const TLS_ADDRESS_STANDALONE = [
        'host' => 'localhost',
        'port' => self::TLS_PORT_STANDALONE
    ];

    protected const TLS_PORT_CLUSTER = 8001;
    protected const TLS_ADDRESS_CLUSTER = [
        'host' => 'localhost',
        'port' => self::TLS_PORT_CLUSTER
    ];

    protected const TLS_CERTIFICATE_PATH   = __DIR__ . '/../valkey-glide/utils/tls_crts/ca.crt';

    // mTLS (client-cert-verifying) standalone server.
    // The generated server cert/key are signed by the same CA, so they double as
    // valid client credentials for the mTLS handshake.
    protected const MTLS_PORT_STANDALONE = 6405;
    protected const MTLS_ADDRESS_STANDALONE = [
        'host' => 'localhost',
        'port' => self::MTLS_PORT_STANDALONE
    ];
    protected const MTLS_PORT_CLUSTER = 8101;
    protected const MTLS_ADDRESS_CLUSTER = [
        'host' => 'localhost',
        'port' => self::MTLS_PORT_CLUSTER
    ];
    protected const TLS_CLIENT_CERT_PATH = __DIR__ . '/../valkey-glide/utils/tls_crts/server.crt';
    protected const TLS_CLIENT_KEY_PATH  = __DIR__ . '/../valkey-glide/utils/tls_crts/server.key';

    protected function getNilValue()
    {
        return false;
    }

    /* Overridable left/right constants */
    protected function getLeftConstant()
    {
        return ValkeyGlide::LEFT;
    }

    protected function getRightConstant()
    {
        return ValkeyGlide::RIGHT;
    }

    protected function detectValkey(array $info)
    {
        return isset($info['server_name']) && $info['server_name'] === 'valkey';
    }
    /* INFO of a random cluster node. A client whose first connection times out fails info() with false, so retry with a new client */
    protected function randomNodeInfo(int $attempts = 3): array
    {
        for ($i = 0; $i < $attempts; $i++) {
            $this->valkey_glide = $this->newInstance();
            $info               = $this->valkey_glide->info("randomNode");
            if (is_array($info)) {
                return $info;
            }
        }
        throw new Exception("Failed to get INFO from the cluster after $attempts attempts. Please ensure the cluster is running and accessible.");
    }

    protected function compare_major_version_number($minMajorVersion)
    {
        $currentMajor = intval(explode('.', $this->version)[0]);
        return $currentMajor >= $minMajorVersion;
    }

    public function setUp(): void
    {
        $this->valkey_glide = $this->newInstance();
        $info = $this->valkey_glide->info();

        // Handle case where info() returns false (connection failed)
        if ($info === false) {
            throw new Exception("Failed to connect to Valkey/Redis server. Please ensure server is running and accessible.");
        }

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

    protected function minVersionCheck($version)
    {
        return version_compare($this->version, $version) >= 0;
    }

    protected function mstime()
    {
        return round(microtime(true) * 1000);
    }

    protected function getAuthParts(&$user, &$pass)
    {
        $user = $pass = null;

        $auth = $this->getAuth();
        if (! $auth) {
            return;
        }

        if (is_array($auth)) {
            if (count($auth) > 1) {
                list($user, $pass) = $auth;
            } else {
                $pass = $auth[0];
            }
        } else {
            $pass = $auth;
        }
    }

    protected function getAuthFragment()
    {
        $this->getAuthParts($user, $pass);

        if ($user && $pass) {
            return sprintf('auth[user]=%s&auth[pass]=%s', $user, $pass);
        } elseif ($pass) {
            return sprintf('auth[pass]=%s', $pass);
        } else {
            return '';
        }
    }

    /* For a client built without the fixture's TLS settings or credentials: the configured server,
     * or the default plaintext one when the run uses TLS or a password */
    protected function fixtureTlsConfig(): ?array
    {
        return $this->getTLS() ? ['tls_config' => ['root_certs' => $this->getCaCertificate()]] : null;
    }

    protected function plaintextAddresses(): array
    {
        $port = $this->getTLS() || $this->getAuth() ? self::STANDALONE_PORT : $this->getPort();
        return [['host' => $this->getHost(), 'port' => $port]];
    }

    protected function newInstance()
    {
        $client = new ValkeyGlide();

        $addresses = [[
            'host' => $this->getHost(),
            'port' => $this->getPort()
        ]];

        // Build credentials from auth if provided
        $credentials = null;
        if ($this->getAuth()) {
            $this->getAuthParts($user, $pass);
            $credentials = ['password' => $pass];
            if ($user) {
                $credentials['username'] = $user;
            }
        }

        // Connect with TLS if needed
        if ($this->getTLS()) {
            $client->connect(
                addresses: $addresses,
                use_tls: true,
                credentials: $credentials,
                advanced_config: [
                    'tls_config' => ['use_insecure_tls' => true],
                    'connection_timeout' => self::CONNECTION_TIMEOUT_MS,
                ]
            );
        } else {
            $client->connect(
                addresses: $addresses,
                credentials: $credentials,
                advanced_config: ['connection_timeout' => self::CONNECTION_TIMEOUT_MS]
            );
        }

        return $client;
    }

    /* An object that runs $onConvert when it is converted to a string, as a key or value does inside
     * a call, and converts to $value */
    protected function stringable(callable $onConvert, string $value = 'k')
    {
        return new class ($onConvert, $value) {
            public int $conversions = 0;

            public function __construct(private $onConvert, private string $value)
            {
            }

            public function __toString(): string
            {
                $this->conversions++;
                ($this->onConvert)();
                return $this->value;
            }
        };
    }

    public function tearDown()
    {
        if ($this->valkey_glide) {
            $this->valkey_glide->close();
        }
    }

    public function reset()
    {
        $this->setUp();
        $this->tearDown();
    }

    /* Helper function to determine if the class has pipeline support */
    protected function havePipeline()
    {
        return defined(get_class($this->valkey_glide) . '::PIPELINE');
    }

    protected function haveMulti()
    {
        return defined(get_class($this->valkey_glide) . '::MULTI');
    }

    /**
     * Asserts that the given client is connected.
     *
     * @param ValkeyGlide|ValkeyGlideCluster $client The client instance
     */
    protected function assertConnected(ValkeyGlide|ValkeyGlideCluster $client)
    {
        $result =
            $client instanceof ValkeyGlideCluster
            ? $client->ping('allPrimaries')
            : $client->ping();
        // ping() can return either 'PONG' or true depending on the implementation
        $this->assertTrue($result === 'PONG' || $result === true, "Expected 'PONG' or true, got: " . var_export($result, true));
    }

    /**
     * Marks the current test as skipped if TLS is disabled.
     */
    protected function skipIfTlsDisabled(): void
    {
        if (!$this->getTLS()) {
            $this->markTestSkipped('TLS is disabled');
        }
    }

    /**
     * Marks the current test as skipped if TLS is disabled or the mTLS
     * (client-cert-verifying) server on $port is not reachable.
     *
     * The mTLS servers are started with graceful failure in the test harness,
     * so skip rather than fail when the server did not come up (e.g. port in use).
     */
    protected function skipIfMtlsUnavailable(int $port): void
    {
        $this->skipIfTlsDisabled();

        $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 1.0);
        if ($conn === false) {
            $this->markTestSkipped("mTLS server on port {$port} is not available");
        }
        fclose($conn);
    }

    /**
     * Marks the current test as skipped if TLS is enabled.
     */
    protected function skipIfTlsEnabled(): void
    {
        if ($this->getTLS()) {
            $this->markTestSkipped('TLS is enabled');
        }
    }

    /**
     * Loads and returns the CA certificate for TLS tests.
     */
    protected function getCaCertificate(): string
    {
        return file_get_contents(self::TLS_CERTIFICATE_PATH);
    }

    /**
     * Skips the current test if DNS tests are not enabled.
     */
    protected function skipIfDnsNotEnabled(): void
    {
        if (!getenv('VALKEY_GLIDE_DNS_TESTS_ENABLED')) {
            $this->markTestSkipped('DNS tests are disabled. Set VALKEY_GLIDE_DNS_TESTS_ENABLED=1 to enable.');
        }
    }

    /**
     * Waits until the given condition callback returns true, polling every 100ms.
     *
     * @param callable $condition  A callback that returns true when the condition is met.
     * @param int      $timeoutSeconds  Maximum time to wait in seconds.
     * @param string   $message  Failure message if timeout is reached.
     */
    protected function waitFor(callable $condition, int $timeoutSeconds = 10, string $message = 'waitFor timed out'): void
    {
        $start = time();
        while (time() - $start < $timeoutSeconds) {
            if ($condition()) {
                return;
            }
            usleep(100000); // 100ms
        }
        $this->fail($message);
    }
}
