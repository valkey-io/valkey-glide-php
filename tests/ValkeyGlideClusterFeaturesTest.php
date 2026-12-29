<?php

defined('VALKEY_GLIDE_PHP_TESTRUN') or die("Use TestValkeyGlide.php to run tests!\n");

require_once __DIR__ . "/ValkeyGlideClusterBaseTest.php";
require_once __DIR__ . "/ClientInfoParsingTrait.php";

use ValkeyGlide\OpenTelemetry\OpenTelemetryConfig;
use ValkeyGlide\OpenTelemetry\TracesConfig;

/**
 * ValkeyGlide Cluster Features Test
 * Tests various constructor options and features for ValkeyGlideCluster client
 */
class ValkeyGlideClusterFeaturesTest extends ValkeyGlideClusterBaseTest
{
    use ClientInfoParsingTrait;

    public function testBasicClusterConstructor()
    {
        // Test creating ValkeyGlideCluster with basic configuration
        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_PRIMARY
        );

        // Verify the connection works with a simple ping
        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));

        // Clean up
        $valkey_glide->close();
    }

    /**
     * R2-M-2: the lib-name assertion here is TAUTOLOGICAL and cannot fail. The
     * binding's default (VALKEY_GLIDE_LIB_NAME) and the Rust core's compile-time
     * GLIDE_NAME are both "GlidePHP", so this passes whether or not the binding
     * populated lib_name at all. Falsifiable coverage that the binding really
     * sends the field lives in testLibNameOverride (and testLibNameOverrideCluster),
     * which assert a value GLIDE_NAME cannot produce. Kept for the lib-ver check.
     */
    public function testClientLibNameAndVersion()
    {
        // Verify that CLIENT INFO reports the correct lib-name and lib-ver
        $info_str = $this->valkey_glide->rawcommand(
            ['type' => 'primarySlotKey', 'key' => 'test'],
            "CLIENT",
            "INFO"
        );
        $this->assertIsString($info_str);
        $this->assertEquals("GlidePHP", $this->getClientInfoField($info_str, "lib-name"));
        $expected_version = phpversion('valkey_glide');
        $this->assertTrue(str_contains($info_str, "lib-ver=" . $expected_version));
    }

    public function testClientInfoTagAppendsToLibNameCluster()
    {
        // Verify that CLIENT INFO shows composed lib-name with tag for cluster client
        $params = [
            'addresses'       => [['host' => $this->getHost(), 'port' => $this->getPort()]],
            'use_tls'         => $this->getTLS(),
            'credentials'     => $this->getAuth(),
            'read_from'       => ValkeyGlide::READ_FROM_PRIMARY,
            'client_info_tag' => 'my-framework:1.0',
        ];
        if ($this->getTLS()) {
            $params['advanced_config'] = ['tls_config' => ['use_insecure_tls' => true]];
        }
        $client = new ValkeyGlideCluster(...$params);
        $info_str = $client->rawcommand(
            ['type' => 'primarySlotKey', 'key' => 'test'],
            "CLIENT",
            "INFO"
        );
        $this->assertIsString($info_str);
        $this->assertEquals("GlidePHP(my-framework:1.0)", $this->getClientInfoField($info_str, "lib-name"));
        $client->close();
    }

    public function testLibNameWithClientInfoTagCluster()
    {
        // Verify that CLIENT INFO shows composed lib-name with custom lib_name and tag for cluster client
        $params = [
            'addresses'       => [['host' => $this->getHost(), 'port' => $this->getPort()]],
            'use_tls'         => $this->getTLS(),
            'credentials'     => $this->getAuth(),
            'read_from'       => ValkeyGlide::READ_FROM_PRIMARY,
            'lib_name'        => 'custom',
            'client_info_tag' => 'tag:2.0',
        ];
        if ($this->getTLS()) {
            $params['advanced_config'] = ['tls_config' => ['use_insecure_tls' => true]];
        }
        $client = new ValkeyGlideCluster(...$params);
        $info_str = $client->rawcommand(
            ['type' => 'primarySlotKey', 'key' => 'test'],
            "CLIENT",
            "INFO"
        );
        $this->assertIsString($info_str);
        $this->assertEquals("custom(tag:2.0)", $this->getClientInfoField($info_str, "lib-name"));
        $client->close();
    }

    /**
     * M-2: exercises the REAL cluster validation gate at valkey_glide_cluster.c:264.
     *
     * Previously the cluster gate was only reachable through the mock's separate
     * copy, so deleting or reordering the real gate left the suite green.
     *
     * R2-T-2: the constructor under test throws before
     * valkey_glide_cluster_create_connection(), so the REJECTION ITSELF needs no
     * reachable cluster -- but this class does: ValkeyGlideClusterBaseTest::setUp()
     * builds a live client before every test method.
     */
    public function testClusterClientInfoTagWhitespaceRejected()
    {
        try {
            new ValkeyGlideCluster(
                addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
                client_info_tag: 'has space'
            );
            $this->assertTrue(false, 'Expected ValkeyGlideException for whitespace in client_info_tag');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains("client_info_tag must contain only printable ASCII characters from '!' through '~'", $e->getMessage());
        }
    }

    public function testClusterLibNameNonPrintableRejected()
    {
        try {
            new ValkeyGlideCluster(
                addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
                lib_name: "bad\x7f"
            );
            $this->assertTrue(false, 'Expected ValkeyGlideException for non-printable byte in lib_name');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains("lib_name must contain only printable ASCII characters from '!' through '~'", $e->getMessage());
        }
    }

    /**
     * M-2: cluster twin for lib_name-only override, covering the have_tag == false
     * estrdup branch in valkey_glide_resolve_lib_name.
     */
    public function testLibNameOverrideCluster()
    {
        $params = [
            'addresses'   => [['host' => $this->getHost(), 'port' => $this->getPort()]],
            'use_tls'     => $this->getTLS(),
            'credentials' => $this->getAuth(),
            'read_from'   => ValkeyGlide::READ_FROM_PRIMARY,
            'lib_name'    => 'custom-lib',
        ];
        if ($this->getTLS()) {
            $params['advanced_config'] = ['tls_config' => ['use_insecure_tls' => true]];
        }
        $client = new ValkeyGlideCluster(...$params);
        $info_str = $client->rawcommand(
            ['type' => 'primarySlotKey', 'key' => 'test'],
            "CLIENT",
            "INFO"
        );
        $this->assertIsString($info_str);
        $this->assertEquals("custom-lib", $this->getClientInfoField($info_str, "lib-name"));
        $client->close();
    }

    // ==============================================
    // ADDRESSES PARAMETER TESTS
    // ==============================================

    public function testConstructorWithMultipleAddresses()
    {
        // Test with multiple cluster addresses
        $addresses = [
            ['host' => '127.0.0.1', 'port' => 7001],
            ['host' => '127.0.0.1', 'port' => 7002],
            ['host' => '127.0.0.1', 'port' => 7003]
        ];

        $valkey_glide = new ValkeyGlideCluster(addresses: $addresses, use_tls: false, credentials: $this->getAuth());
        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    // ==============================================
    // TLS PARAMETER TESTS
    // ==============================================

    public function testConstructorWithTlsDisabled()
    {
        // Test with TLS explicitly disabled
        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: $this->getAuth()
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    public function testConstructorWithTlsEnabled()
    {
        // Test with TLS explicitly enabled. Also enable 1 minute timeout for valgrind runs.
        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 8001]],
            use_tls:true, // use_tls enabled
            credentials: $this->getAuth(),
            advanced_config: [ 'tls_config' => ['use_insecure_tls' => true], 'connection_timeout' => 60000]
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    // ==============================================
    // CREDENTIALS PARAMETER TESTS
    // ==============================================

    public function testConstructorWithNullCredentials()
    {
        // Test with no credentials (null)
        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: null // no credentials
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    public function testConstructorWithPasswordCredentials()
    {
        // Test with password-only credentials
        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 5001]],
            use_tls: false,
            credentials: ['username' => '', 'password' => 'dummy_password'] // password credentials
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    public function testConstructorInvalidAuth()
    {
        // Test constructor with credentials (if auth is configured)
        $addresses = [
            [['host' => '127.0.0.1', 'port' => 5001]],
        ];

        // Try to connect with incorrect auth
        $valkey_glide = null;
        try {
            $credentials = ['username' => 'invalid_user', 'password' => 'invalid_password'];
            $valkey_glide = new ValkeyGlideCluster(addresses: $addresses, use_tls: false, credentials: $credentials);
            $this->fail("Should throw an exception when running commands with invalid authentication");
        } catch (Exception $e) {
            $this->assertStringContains("WRONGPASS", $e->getMessage(), "Exception should indicate authentication failure");
        } finally {
            // Clean up
            $valkey_glide?->close();
        }
    }

    // ==============================================
    // READ STRATEGY PARAMETER TESTS
    // ==============================================

    public function testConstructorWithReadFromPrimary()
    {
        // Test with READ_FROM_PRIMARY strategy
        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_PRIMARY
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    public function testConstructorWithReadFromPreferReplica()
    {
        // Test with READ_FROM_PREFER_REPLICA strategy
        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_PREFER_REPLICA
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    public function testConstructorWithReadFromAzAffinity()
    {
        // Test with READ_FROM_AZ_AFFINITY strategy
        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_AZ_AFFINITY,
            client_az: 'us-east-1a'
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    public function testConstructorWithReadFromAzAffinityReplicasAndPrimary()
    {
        // Test with READ_FROM_AZ_AFFINITY_REPLICAS_AND_PRIMARY strategy
        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_AZ_AFFINITY_REPLICAS_AND_PRIMARY,
            client_az: 'us-east-1a'
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    // ==============================================
    // REQUEST TIMEOUT PARAMETER TESTS
    // ==============================================

    public function testConstructorWithRequestTimeout()
    {
        // Test with 5 second timeout
        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: 5000 // 5 second timeout
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    public function testConstructorWithRequestTimeoutExceeded()
    {
        // Test with 1 second timeout
        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: 10 // 10 millisecond timeout
        );

        $res = $valkey_glide->rawcommand(['type' => 'primarySlotKey', 'key' => 'test'], "DEBUG", "SLEEP", "2");

        // Sleep the test runner so that the server can finish the sleep command.
        sleep(2);
        // Clean up
        $valkey_glide?->close();

        // Now evaluate the result of the DEBUG command (should have failed due to timeout).
        $this->assertFalse($res);
    }

    public function testConstructorWithLongTimeout()
    {
        // Test with 10 second timeout
        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: 10000 // 10 second timeout
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    /* A PHPRedis-style [user, password] or [user =>, pass =>] $auth authenticates (#454) */
    public function testPhpRedisStyleAuthList()
    {
        // The PHPRedis-style constructor connects without TLS
        $this->skipIfTlsEnabled();

        $user  = 'glide_phpredis_auth_list_' . uniqid();
        $admin = $this->newInstance();
        $seeds = $this->getClusterAddresses();

        try {
            $admin->rawcommand('allNodes', 'ACL', 'SETUSER', $user, 'on', '>user_pass', '~*', '&*', '+@all');

            foreach ([[$user, 'user_pass'], ['user' => $user, 'pass' => 'user_pass']] as $auth) {
                $client = new ValkeyGlideCluster(null, $seeds, auth: $auth);
                try {
                    $this->assertEquals($user, $client->rawcommand('test', 'ACL', 'WHOAMI'));
                } finally {
                    $client->close();
                }
            }

            // A wrong password is sent, not dropped, so the connection is refused
            $this->assertThrowsMatch($seeds, function ($seeds) use ($user) {
                new ValkeyGlideCluster(null, $seeds, auth: [$user, 'wrong_pass']);
            }, '/WRONGPASS/');
        } finally {
            try {
                $admin->rawcommand('allNodes', 'ACL', 'DELUSER', $user);
            } finally {
                $admin->close();
            }
        }
    }

    /* A PHPRedis-style password $auth authenticates as the default user, and false or [null]
     * means no credentials, as in PHPRedis (#454) */
    public function testPhpRedisStyleAuthPassword()
    {
        // The PHPRedis-style constructor connects without TLS
        $this->skipIfTlsEnabled();
        // The default user's password is set and then removed, which would break --auth runs
        if ($this->getAuth()) {
            $this->markTestSkipped('The default user already has a password');
        }

        $seeds = $this->getClusterAddresses();

        // These threw before. The default user has no password, so this shows they connect;
        // ConnectionRequestTest checks that no credentials are sent
        foreach ([false, [null]] as $auth) {
            $client = new ValkeyGlideCluster(null, $seeds, auth: $auth);
            try {
                $this->assertEquals('default', $client->rawcommand('test', 'ACL', 'WHOAMI'));
            } finally {
                $client->close();
            }
        }

        try {
            $this->valkey_glide->rawcommand('allNodes', 'ACL', 'SETUSER', 'default', '>default_password');

            $client = new ValkeyGlideCluster(null, $seeds, auth: 'default_password');
            try {
                $this->assertEquals('default', $client->rawcommand('test', 'ACL', 'WHOAMI'));
            } finally {
                $client->close();
            }

            $this->assertThrowsMatch($seeds, function ($seeds) {
                new ValkeyGlideCluster(null, $seeds, auth: 'wrong_pass');
            }, '/WRONGPASS/');
        } finally {
            $this->valkey_glide->rawcommand('allNodes', 'ACL', 'SETUSER', 'default', 'nopass');
        }
    }

    // ==============================================
    // RECONNECTION STRATEGY PARAMETER TESTS
    // ==============================================

    public function testConstructorWithSimpleReconnectStrategy()
    {
        // Test with simple reconnection strategy
        $reconnectStrategy = ['num_of_retries' => 5];

        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: null,
            reconnect_strategy: $reconnectStrategy
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    public function testConstructorWithComplexReconnectStrategy()
    {
        // Test with complex reconnection strategy
        $reconnectStrategy = [
            'num_of_retries' => 3,
            'factor' => 2,
            'exponent_base' => 1.5,
            'max_delay' => 5000
        ];

        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: null,
            reconnect_strategy: $reconnectStrategy
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    // ==============================================
    // CLIENT NAME PARAMETER TESTS
    // ==============================================

    public function testConstructorWithClientName()
    {
        // Test with custom client name

        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: null,
            reconnect_strategy: null,
            client_name: "test-cluster-client-"
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $this->assertStringContains("name=test-cluster-client-", $valkey_glide->client(['type' => 'primarySlotKey', 'key' => 'test'], "info"));
        $valkey_glide->close();
    }

    // ==============================================
    // PERIODIC CHECKS PARAMETER TESTS
    // ==============================================

    public function testConstructorWithPeriodicChecksEnabled()
    {
        // Test with periodic checks enabled (default)
        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: null,
            reconnect_strategy: null,
            client_name: null,
            periodic_checks: ValkeyGlideCluster::PERIODIC_CHECK_ENABLED_DEFAULT_CONFIGS
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    public function testConstructorWithPeriodicChecksDisabled()
    {
        // Test with periodic checks disabled
        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: null,
            reconnect_strategy: null,
            client_name: null,
            periodic_checks: ValkeyGlideCluster::PERIODIC_CHECK_DISABLED
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    public function testPersistentClientKeyIncludesPeriodicChecksInterval()
    {
        // A persistent client is only reused for the same periodic checks interval
        $new_client = function ($periodic_checks) {
            $params = [
                'addresses'       => [['host' => $this->getHost(), 'port' => $this->getPort()]],
                'use_tls'         => $this->getTLS(),
                'credentials'     => $this->getAuth(),
                'persistent'      => true,
                'periodic_checks' => $periodic_checks,
            ];
            if ($this->getTLS()) {
                $params['advanced_config'] = ['tls_config' => ['use_insecure_tls' => true]];
            }
            return new ValkeyGlideCluster(...$params);
        };
        // Releasing the object keeps its client for the next construction
        $client_id = fn($periodic_checks) => $new_client($periodic_checks)->rawcommand('test', 'CLIENT', 'ID');

        $configs = [['duration_in_sec' => 300], ['duration_in_sec' => 301], null];
        try {
            $id = $client_id($configs[0]);
            $this->assertEquals($id, $client_id($configs[0]));
            $this->assertNotEquals($id, $client_id($configs[1]));
            $this->assertNotEquals($id, $client_id($configs[2]));
        } finally {
            foreach ($configs as $periodic_checks) {
                $new_client($periodic_checks)->close();
            }
        }
    }

    public function testPersistentClientKeyIncludesRecoveryRequestsQueueSize()
    {
        // A persistent client is only reused for the same recovery requests queue size
        $new_client = function ($size) {
            $params = [
                'addresses'                    => $this->getClusterAddresses(),
                'use_tls'                      => $this->getTLS(),
                'credentials'                  => $this->getAuth(),
                'persistent'                   => true,
                'recovery_requests_queue_size' => $size,
            ];
            if ($this->getTLS()) {
                $params['advanced_config'] = ['tls_config' => ['use_insecure_tls' => true]];
            }
            return new ValkeyGlideCluster(...$params);
        };
        // Releasing the object keeps its client for the next construction
        $client_id = fn($size) => $new_client($size)->rawcommand('test', 'CLIENT', 'ID');

        $sizes = [0, 500, null];
        try {
            $id = $client_id($sizes[0]);
            $this->assertEquals($id, $client_id($sizes[0]));
            $this->assertNotEquals($id, $client_id($sizes[1]));
            $this->assertNotEquals($id, $client_id($sizes[2]));
        } finally {
            foreach ($sizes as $size) {
                $new_client($size)->close();
            }
        }
    }

    public function testPersistentClientKeyIncludesDisableManagementConnections()
    {
        // A persistent client is only reused for the same setting; null and false send the same
        // connection request, so they share one
        $new_client = function ($disable) {
            $params = [
                'addresses'                      => $this->getClusterAddresses(),
                'use_tls'                        => $this->getTLS(),
                'credentials'                    => $this->getAuth(),
                'persistent'                     => true,
                'disable_management_connections' => $disable,
            ];
            if ($this->getTLS()) {
                $params['advanced_config'] = ['tls_config' => ['use_insecure_tls' => true]];
            }
            return new ValkeyGlideCluster(...$params);
        };
        // Releasing the object keeps its client for the next construction
        $client_id = fn($disable) => $new_client($disable)->rawcommand('test', 'CLIENT', 'ID');

        try {
            $id = $client_id(true);
            $this->assertEquals($id, $client_id(true));
            $off = $client_id(null);
            $this->assertNotEquals($id, $off);
            $this->assertEquals($off, $client_id(false));
            $this->assertEquals($off, $client_id(null));
        } finally {
            foreach ([true, null] as $disable) {
                $new_client($disable)->close();
            }
        }
    }

    /**
     * Regression test for issue #344. With periodic checks enabled (the default) the
     * client used to send a manual interval of 0 seconds, so the core ran topology
     * checks back-to-back, flooding the cluster with CLUSTER SLOTS and burning CPU.
     * An idle client must not issue a stream of CLUSTER commands.
     */
    public function testPeriodicChecksEnabledDoesNotFloodClusterSlots()
    {
        $params = [
            'addresses'       => [['host' => $this->getHost(), 'port' => $this->getPort()]],
            'use_tls'         => $this->getTLS(),
            'credentials'     => $this->getAuth(),
            'read_from'       => ValkeyGlide::READ_FROM_PRIMARY,
            'periodic_checks' => ValkeyGlideCluster::PERIODIC_CHECK_ENABLED_DEFAULT_CONFIGS,
        ];
        if ($this->getTLS()) {
            $params['advanced_config'] = ['tls_config' => ['use_insecure_tls' => true]];
        }
        $valkey_glide = new ValkeyGlideCluster(...$params);
        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));

        $before = $this->countClusterCommandCalls($valkey_glide);
        sleep(2);
        $after = $this->countClusterCommandCalls($valkey_glide);
        $valkey_glide->close();

        // A failed sample must fail the test, not count as zero calls
        if (!$this->assertIsInt($before) || !$this->assertIsInt($after)) {
            return;
        }
        // The initial topology refresh already issued CLUSTER SLOTS, so a zero
        // baseline means the stats were not parsed and the test would be vacuous.
        $this->assertGT(0, $before);

        // With glide-core's 60 second default interval, this idle client should issue
        // no CLUSTER calls in the 2 second window. Commandstats is server-wide, though,
        // so periodic checks from other clients open on the shared test cluster can
        // also land in it.
        // Before the fix for https://github.com/valkey-io/valkey-glide-php/issues/344,
        // ValkeyGlideCluster sent a periodic check interval of 0 seconds whenever
        // periodic checks were enabled (the default), so the core re-ran topology
        // checks back-to-back: over 5,000 CLUSTER calls in these 2 seconds on a test
        // setup, and about 5% CPU per idle PHP process.
        // The threshold of 20 is not derived from a formula: it leaves room for the
        // other clients' checks and is still orders of magnitude below what the bug
        // produces, so the test fails if the interval regresses to 0.
        $this->assertLT(20, $after - $before);
    }

    /** Sums the call counts of every CLUSTER subcommand across all nodes, or returns null
     *  when the stats of any node are missing. */
    private function countClusterCommandCalls(ValkeyGlideCluster $client): ?int
    {
        $stats = $client->info('allNodes', 'commandstats');
        if (!is_array($stats) || !$stats) {
            return null;
        }
        $calls = 0;
        foreach ($stats as $node_info) {
            if (!is_array($node_info)) {
                return null;
            }
            foreach ($node_info as $key => $value) {
                if (strncmp($key, 'cmdstat_cluster', 15) !== 0) {
                    continue;
                }
                if (is_array($value)) {
                    $calls += (int) ($value['calls'] ?? 0);
                } elseif (preg_match('/calls=(\d+)/', (string) $value, $m)) {
                    $calls += (int) $m[1];
                }
            }
        }
        return $calls;
    }

    // ==============================================
    // CLIENT AVAILABILITY ZONE PARAMETER TESTS
    // ==============================================

    public function testConstructorWithClientAz()
    {
        // Test with client availability zone
        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: null,
            reconnect_strategy: null,
            client_name: null,
            periodic_checks: null,
            client_az: 'us-east-1a' // client availability zone
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    public function testConstructorWithDifferentClientAz()
    {
        // Test with different client availability zone
        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: null,
            reconnect_strategy: null,
            client_name: null,
            periodic_checks: null,
            client_az: 'eu-west-1b' // different client availability zone
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    // ==============================================
    // ADVANCED CONFIGURATION PARAMETER TESTS
    // ==============================================

    public function testConstructorWithAdvancedConfig()
    {
        // Test with advanced configuration
        $advancedConfig = [
            'connection_timeout' => 5000,
            'socket_timeout' => 3000
        ];

        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: null,
            reconnect_strategy: null,
            client_name: null,
            periodic_checks: null,
            client_az: null,
            advanced_config: $advancedConfig
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    // ==============================================
    // LAZY CONNECT PARAMETER TESTS
    // ==============================================

    public function testConstructorWithLazyConnectEnabled()
    {
        $valkey_glide_lazy = null;
        $valkey_glide_monitoring = null;

        try {
            $key =
            // Create monitoring client and get the initial count.
            $valkey_glide_monitoring = new ValkeyGlideCluster(
                addresses: [['host' => '127.0.0.1', 'port' => 7001]],
                use_tls: false,
                credentials: $this->getAuth(),
                read_from: ValkeyGlide::READ_FROM_PRIMARY,
                request_timeout: null,
                reconnect_strategy: null,
                client_name: null,
                periodic_checks: null,
                client_az: null,
                advanced_config: null,
                lazy_connect: false
            );
            $route = ['type' => 'primarySlotKey', 'key' => 'test'];
            $clients = $valkey_glide_monitoring->client($route, 'list');
            $client_count = count($clients);

            // Test with lazy connection enabled
            $valkey_glide_lazy = new ValkeyGlideCluster(
                addresses: [['host' => '127.0.0.1', 'port' => 7001]],
                use_tls: false,
                credentials: $this->getAuth(),
                read_from: ValkeyGlide::READ_FROM_PRIMARY,
                request_timeout: null,
                reconnect_strategy: null,
                client_name: null,
                periodic_checks: null,
                client_az: null,
                advanced_config: null,
                lazy_connect: true // lazy connect enabled
            );
            // Lazy connection should retain the same client count.
            $clients = $valkey_glide_monitoring->client($route, 'list');
            $this->assertTrue(count($clients) == $client_count);

            // Trigger activity on the lazy connection. Should increment the client count.
            $this->assertTrue($valkey_glide_lazy->ping(['type' => 'primarySlotKey', 'key' => 'test']));
            $clients = $valkey_glide_monitoring->client($route, 'list');
            $this->assertTrue(count($clients) > $client_count);
        } finally {
            $valkey_glide_lazy?->close();
            $valkey_glide_monitoring?->close();
        }
    }

    public function testConstructorWithSearchCoordinatorEnabled()
    {
        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            search_coordinator: true
        );

        try {
            $this->assertTrue($valkey_glide->set('search_coordinator_key', 'v'));
            $this->assertEquals('v', $valkey_glide->get('search_coordinator_key'));
            $valkey_glide->del('search_coordinator_key');
        } finally {
            $valkey_glide->close();
        }
    }

    public function testConstructorWithRecoveryRequestsQueueSize()
    {
        foreach ([0, 500] as $size) {
            $params = [
                'addresses'                    => $this->getClusterAddresses(),
                'use_tls'                      => $this->getTLS(),
                'credentials'                  => $this->getAuth(),
                'recovery_requests_queue_size' => $size,
            ];
            if ($this->getTLS()) {
                $params['advanced_config'] = ['tls_config' => ['use_insecure_tls' => true]];
            }
            $valkey_glide = new ValkeyGlideCluster(...$params);

            try {
                $key = "recovery_requests_queue_size_key_$size";
                $this->assertTrue($valkey_glide->set($key, 'v'));
                $this->assertEquals('v', $valkey_glide->get($key));
                $this->assertEquals(1, $valkey_glide->del($key));
            } finally {
                $valkey_glide->close();
            }
        }
    }

    public function testConstructorWithRecoveryRequestsQueueSizeOutOfRange()
    {
        foreach ([-1, 4294967295] as $size) {
            $this->assertThrowsMatch(
                $size,
                fn($size) => new ValkeyGlideCluster(
                    addresses: $this->getClusterAddresses(),
                    recovery_requests_queue_size: $size
                ),
                '/^recovery_requests_queue_size must be an integer between 0 and 4294967294\.$/'
            );
        }
    }

    public function testRecoveryRequestsQueueSizeReachesCore()
    {
        // The core logs the queue size it decoded at info level when it creates a client. This
        // catches a core built without the checked_sub(1) patch, which would log the size plus 1,
        // or log nothing for 0. null logs no size: the core then uses its default (1000).
        $log_file = sys_get_temp_dir() . '/valkey-glide-recovery-queue-' . uniqid() . '.log';
        $sizes = [0, 500, null];
        $tag = 'rrqs-' . uniqid();

        try {
            $this->assertTrue(valkey_glide_logger_set_config('info', $log_file));
            foreach ($sizes as $i => $size) {
                $params = [
                    'addresses'                    => $this->getClusterAddresses(),
                    'use_tls'                      => $this->getTLS(),
                    'credentials'                  => $this->getAuth(),
                    'client_name'                  => "$tag-$i",
                    'recovery_requests_queue_size' => $size,
                ];
                if ($this->getTLS()) {
                    $params['advanced_config'] = ['tls_config' => ['use_insecure_tls' => true]];
                }
                (new ValkeyGlideCluster(...$params))->close();
            }

            // The file appender adds a date suffix to the file name
            $content = '';
            for ($attempt = 0; $attempt < 20; $attempt++) {
                $content = implode('', array_map('file_get_contents', glob("$log_file*")));
                if (substr_count($content, "Client name: $tag-") >= count($sizes)) {
                    break;
                }
                usleep(100000);
            }

            $logged = [];
            foreach (explode('Connection configuration', $content) as $entry) {
                if (!preg_match("/Client name: $tag-(\\d+)/", $entry, $name)) {
                    continue;
                }
                // Upstream formats the line as "Recovery requests queue size: {}: N"
                $logged[(int) $name[1]] = preg_match('/Recovery requests queue size: (?:\{\}: )?(\d+)/', $entry, $m)
                    ? (int) $m[1]
                    : null;
            }
            ksort($logged);
            $this->assertEquals($sizes, $logged);
        } finally {
            // Back to the default (warn, console), so later tests don't log to a deleted file
            valkey_glide_logger_set_config('warn', null);
            foreach (glob("$log_file*") as $file) {
                unlink($file);
            }
        }
    }

    /**
     * Builds a cluster client for the disable_management_connections tests.
     */
    private function newManagementConnectionsClient(array $extra): ValkeyGlideCluster
    {
        $params = [
            'addresses'   => $this->getClusterAddresses(),
            'use_tls'     => $this->getTLS(),
            'credentials' => $this->getAuth(),
        ] + $extra;
        if ($this->getTLS()) {
            $params['advanced_config'] = ($params['advanced_config'] ?? []) +
                ['tls_config' => ['use_insecure_tls' => true]];
        }
        return new ValkeyGlideCluster(...$params);
    }

    /**
     * Sends a command to every node.
     *
     * @return array<string, string> The reply of each node, keyed by its address
     */
    private function rawcommandAllNodes(ValkeyGlideCluster $client, string ...$args): array
    {
        $reply = $client->rawcommand('allNodes', ...$args);
        $this->assertIsArray($reply);
        if (!array_is_list($reply)) {
            return $reply;
        }
        // rawcommand() returns a multi-node reply as a list of address, reply pairs
        $by_node = [];
        for ($i = 0; $i + 1 < count($reply); $i += 2) {
            $by_node[$reply[$i]] = $reply[$i + 1];
        }
        return $by_node;
    }

    /**
     * Parses CLIENT LIST output.
     *
     * @return array<int, array<string, string>> The fields of each connection, keyed by its ID
     */
    private function parseClientList(string $list): array
    {
        $connections = [];
        foreach (preg_split('/\R/', trim($list)) as $line) {
            $fields = [];
            foreach (explode(' ', $line) as $field) {
                [$k, $v] = array_pad(explode('=', $field, 2), 2, '');
                $fields[$k] = $v;
            }
            if (isset($fields['id'])) {
                $connections[(int) $fields['id']] = $fields;
            }
        }
        return $connections;
    }

    /**
     * Lists, on every node, the connections whose name is $name.
     *
     * @return array<string, array<int, array<string, string>>> The connections of each node,
     *                                                           keyed by node address, then by ID
     */
    private function namedConnections(ValkeyGlideCluster $observer, string $name): array
    {
        $by_node = [];
        foreach ($this->rawcommandAllNodes($observer, 'CLIENT', 'LIST') as $node => $list) {
            $by_node[$node] = array_filter(
                $this->parseClientList($list),
                fn($fields) => ($fields['name'] ?? '') === $name
            );
        }
        return $by_node;
    }

    /**
     * Returns "node/id" for every management connection on every node.
     *
     * @return string[]
     */
    private function managementConnectionIds(ValkeyGlideCluster $observer): array
    {
        $ids = [];
        foreach ($this->namedConnections($observer, 'glide_management_connection') as $node => $conns) {
            foreach (array_keys($conns) as $id) {
                $ids[] = "$node/$id";
            }
        }
        sort($ids);
        return $ids;
    }

    public function testDisableManagementConnectionsKeepsOneConnectionPerNode()
    {
        $observer = $this->newManagementConnectionsClient([
            'periodic_checks' => ValkeyGlideCluster::PERIODIC_CHECK_DISABLED,
        ]);

        try {
            $nodes = count($this->rawcommandAllNodes($observer, 'CLIENT', 'LIST'));
            // null and false keep a management connection per node
            foreach ([null, false, true] as $disable) {
                // The management connections of the observer and of earlier clients can still be
                // opening or closing: wait until two reads in a row agree
                $baseline = $this->managementConnectionIds($observer);
                $deadline = microtime(true) + 5;
                do {
                    usleep(200000);
                    $previous = $baseline;
                    $baseline = $this->managementConnectionIds($observer);
                } while ($baseline !== $previous && microtime(true) < $deadline);

                $name = 'dmc-' . uniqid();
                $client = $this->newManagementConnectionsClient([
                    'client_name'                    => $name,
                    'disable_management_connections' => $disable,
                ]);
                try {
                    $this->assertTrue($client->set("dmc_key_$name", 'v'));
                    $this->assertEquals('v', $client->get("dmc_key_$name"));
                    $this->assertEquals(1, $client->del("dmc_key_$name"));

                    // The client's management connections can open after the constructor returns
                    $expected = $disable ? 0 : $nodes;
                    $deadline = microtime(true) + 3;
                    do {
                        $named = array_map('count', $this->namedConnections($observer, $name));
                        $new = count(array_diff($this->managementConnectionIds($observer), $baseline));
                        if ($new === $expected && array_sum($named) === $nodes) {
                            break;
                        }
                        usleep(100000);
                    } while (microtime(true) < $deadline);
                    if ($disable) {
                        // Give a management connection the time it would take to show up
                        usleep(500000);
                        $new = count(array_diff($this->managementConnectionIds($observer), $baseline));
                    }

                    // One user connection, named after the client, on every node
                    $this->assertEquals(array_fill_keys(array_keys($named), 1), $named);
                    $this->assertEquals($expected, $new);
                } finally {
                    $client->close();
                }
            }
        } finally {
            $observer->close();
        }
    }

    public function testDisableManagementConnectionsSendsTopologyQueriesOnUserConnections()
    {
        // With the option on, periodic topology checks run on the client's own (named) connections,
        // so CLIENT LIST shows CLUSTER SLOTS as the last command of some of them. With it off they
        // run on the management connections, and the named connections never show it.
        $observer = $this->newManagementConnectionsClient([
            'periodic_checks' => ValkeyGlideCluster::PERIODIC_CHECK_DISABLED,
        ]);

        try {
            foreach ([true, false] as $disable) {
                $name = 'dmc-topology-' . uniqid();
                $client = $this->newManagementConnectionsClient([
                    'client_name'                    => $name,
                    'periodic_checks'                => ['duration_in_sec' => 1],
                    'disable_management_connections' => $disable,
                ]);
                try {
                    $this->assertTrue($client->set("dmc_topology_$name", 'v'));
                    $queried = 0;
                    $deadline = microtime(true) + 4;
                    do {
                        usleep(200000);
                        $queried = 0;
                        foreach ($this->namedConnections($observer, $name) as $conns) {
                            foreach ($conns as $fields) {
                                $queried += ($fields['cmd'] ?? '') === 'cluster|slots' ? 1 : 0;
                            }
                        }
                    } while (($disable ? $queried === 0 : true) && microtime(true) < $deadline);

                    if ($disable) {
                        $this->assertGT(0, $queried);
                    } else {
                        $this->assertEquals(0, $queried);
                    }
                    $this->assertEquals('v', $client->get("dmc_topology_$name"));
                    $this->assertEquals(1, $client->del("dmc_topology_$name"));
                } finally {
                    $client->close();
                }
            }
        } finally {
            $observer->close();
        }
    }

    public function testDisableManagementConnectionsWithBlockingCommand()
    {
        // A periodic check that picks the node a BLPOP blocks sends its CLUSTER SLOTS behind the
        // BLPOP on the same connection; the query times out after the connection timeout, and the
        // server runs it once the BLPOP returns. Each check queries random nodes, so the BLPOP is
        // repeated until a query has queued behind it. The BLPOP must not be interrupted, and no
        // connection of the client may be replaced.
        $observer = $this->newManagementConnectionsClient([
            'periodic_checks' => ValkeyGlideCluster::PERIODIC_CHECK_DISABLED,
        ]);
        $name = 'dmc-blocking-' . uniqid();
        $client = $this->newManagementConnectionsClient([
            'client_name'                    => $name,
            'periodic_checks'                => ['duration_in_sec' => 1],
            'disable_management_connections' => true,
            'advanced_config'                => ['connection_timeout' => 250],
        ]);
        $key = "dmc_blocking_$name";
        // The client's connection to the node that serves $key
        $blocked_connection = function () use ($observer, $name, $key): array {
            $conns = array_filter(
                $this->parseClientList($observer->rawcommand($key, 'CLIENT', 'LIST')),
                fn($fields) => ($fields['name'] ?? '') === $name
            );
            $this->assertEquals(1, count($conns));
            return reset($conns) ?: [];
        };
        $ids = fn() => array_map('array_keys', $this->namedConnections($observer, $name));

        try {
            $ids_before = $ids();
            $id_before = $blocked_connection()['id'] ?? null;
            $queued = false;
            for ($attempt = 0; $attempt < 10 && !$queued; $attempt++) {
                $start = microtime(true);
                $this->assertNull($client->blPop([$key], 2));
                $this->assertGTE(1.9, microtime(true) - $start);
                $queued = ($blocked_connection()['cmd'] ?? '') === 'cluster|slots';
            }
            $this->assertTrue($queued);
            $this->assertEquals($id_before, $blocked_connection()['id'] ?? null);
            $this->assertEquals($ids_before, $ids());

            $this->assertEquals(1, $client->rPush($key, 'v'));
            $this->assertEquals([$key, 'v'], $client->blPop([$key], 1));
        } finally {
            $client->close();
            $observer->close();
        }
    }

    public function testDisableManagementConnectionsRejectsNonBool()
    {
        foreach ([[], new stdClass()] as $value) {
            $threw = false;
            try {
                new ValkeyGlideCluster(
                    addresses: $this->getClusterAddresses(),
                    disable_management_connections: $value
                );
            } catch (TypeError $e) {
                $threw = str_contains($e->getMessage(), '$disable_management_connections');
            }
            $this->assertTrue($threw);
        }
    }

    public function testConstructorWithLazyConnectDisabled()
    {
        // Test with lazy connection disabled
        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: null,
            reconnect_strategy: null,
            client_name: null,
            periodic_checks: null,
            client_az: null,
            advanced_config: null,
            lazy_connect: false // lazy connect disabled
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    // ==============================================
    // COMBINED PARAMETER TESTS
    // ==============================================

    public function testConstructorWithAllParameters()
    {
        // Test with all parameters specified
        $addresses = [
            ['host' => '127.0.0.1', 'port' => 7001],
            ['host' => '127.0.0.1', 'port' => 7002]
        ];
        $credentials = $this->getAuth();
        $reconnectStrategy = ['num_of_retries' => 3, 'factor' => 2];
        $clientName = 'comprehensive-test-client';
        $advancedConfig = ['connection_timeout' => 5000];

        $valkey_glide = new ValkeyGlideCluster(
            addresses: $addresses,
            use_tls: false,
            credentials: $credentials,
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: 3000,
            reconnect_strategy: $reconnectStrategy,
            client_name: $clientName,
            periodic_checks: ValkeyGlideCluster::PERIODIC_CHECK_ENABLED_DEFAULT_CONFIGS,
            client_az: 'us-west-2a',
            advanced_config: $advancedConfig,
            lazy_connect: false
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));

        // Perform a basic operation to ensure everything works
        $key = 'test:comprehensive:' . uniqid();
        $this->assertTrue($valkey_glide->set($key, 'test-value'));
        $this->assertEquals('test-value', $valkey_glide->get($key));
        $valkey_glide->del($key);

        $valkey_glide->close();
    }

    public function testConstructorWithCommonConfiguration()
    {
        // Test with commonly used parameter combination
        $valkey_glide = new ValkeyGlideCluster(
            addresses: [['host' => '127.0.0.1', 'port' => 7001]],
            use_tls: false,                                      // use_tls
            credentials: $this->getAuth(),                          // credentials
            read_from: ValkeyGlide::READ_FROM_PREFER_REPLICA,     // read_from
            request_timeout: 5000,                                       // request_timeout
            reconnect_strategy: ['num_of_retries' => 5],                   // reconnect_strategy
            client_name: 'common-config-client'                      // client_name
        );

        $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        $valkey_glide->close();
    }

    // ==============================================
    // DATABASE_ID PARAMETER TESTS
    // ==============================================

    /**
     * Test that cluster constructor accepts database_id parameter
     */
    public function testClusterConstructorAcceptsDatabaseId(): void
    {
        $addresses = [['host' => 'localhost', 'port' => 7001]];

        // Test that constructor accepts all 12 parameters including database_id
        try {
            $valkey_glide = new ValkeyGlideCluster(
                addresses: $addresses,
                use_tls: false,
                credentials: null,
                read_from: ValkeyGlide::READ_FROM_PRIMARY,
                request_timeout: null,
                reconnect_strategy: null,
                client_name: null,
                periodic_checks: null,
                client_az: null,
                advanced_config: null,
                lazy_connect: null,
                database_id: 0
            );

            $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
            $valkey_glide->close();
        } catch (ArgumentCountError $e) {
            $this->fail('Constructor should accept database_id parameter: ' . $e->getMessage());
        } catch (Exception $e) {
            // Connection error is expected since no cluster is running
            $this->assertStringContains('Failed to create initial connections', $e->getMessage());
        }
    }

    /**
     * Test that cluster constructor works with null database_id (default)
     */
    public function testClusterConstructorWithNullDatabaseId(): void
    {
        try {
            $valkey_glide = new ValkeyGlideCluster(
                addresses: [['host' => '127.0.0.1', 'port' => 7001]],                          // addresses
                use_tls: false,                               // use_tls
                credentials: null,                                // credentials
                read_from: ValkeyGlide::READ_FROM_PRIMARY,     // read_from
                request_timeout: null,                                // request_timeout
                reconnect_strategy: null,                                // reconnect_strategy
                client_name: null,                                // client_name
                periodic_checks: null,                                // periodic_checks
                client_az: null,                                // client_az
                advanced_config: null,                                // advanced_config
                lazy_connect: null,                                // lazy_connect
                database_id: null                                 // database_id = null (default)
            );

            $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
            $valkey_glide->close();
        } catch (ArgumentCountError $e) {
            $this->fail('Constructor should accept null database_id: ' . $e->getMessage());
        } catch (Exception $e) {
            // Connection error is expected since no cluster is running
            $this->assertStringContains('Failed to create initial connections', $e->getMessage());
        }
    }

    /**
     * Test backward compatibility - constructor should work without database_id
     */
    public function testClusterConstructorBackwardCompatibility(): void
    {
        $addresses = [['host' => 'localhost', 'port' => 7001]];

        try {
            // Test with 11 parameters (without database_id) - should still work
            $valkey_glide = new ValkeyGlideCluster(
                addresses: $addresses,
                use_tls: false,
                credentials: null,
                read_from: ValkeyGlide::READ_FROM_PRIMARY,
                request_timeout: null,
                reconnect_strategy: null,
                client_name: null,
                periodic_checks: null,
                client_az: null,
                advanced_config: null,
                lazy_connect: null
                // database_id omitted - should default to null/0
            );

            $this->assertTrue($valkey_glide->ping(['type' => 'primarySlotKey', 'key' => 'test']));
            $valkey_glide->close();
        } catch (ArgumentCountError $e) {
            $this->fail('Constructor should work without database_id for backward compatibility: ' . $e->getMessage());
        } catch (Exception $e) {
            // Connection error is expected since no cluster is running
            $this->assertStringContains('Failed to create initial connections', $e->getMessage());
        }
    }

    /**
     * Test that constructor parameter count is correct
     */
    public function testClusterConstructorParameterCount(): void
    {
        $addresses = [['host' => 'localhost', 'port' => 7001]];

        try {
            $client = new ValkeyGlideCluster(
                addresses: $addresses,
                use_tls: false,
                credentials: null,
                read_from: ValkeyGlide::READ_FROM_PRIMARY,
                request_timeout: null,
                reconnect_strategy: null,
                client_name: null,
                periodic_checks: null,
                client_az: null,
                advanced_config: null,
                lazy_connect: null,
                database_id: 0
            );

            $this->assertTrue($client->ping(['type' => 'primarySlotKey', 'key' => 'test']));
            $client->close();
        } catch (Exception $e) {
            $this->fail('Constructor should accept all valid parameters: ' . $e->getMessage());
        }
    }

    public function testClusterClientCreateDeleteLoop()
    {
        // Simple test that creates and deletes ValkeyGlideCluster clients in a loop
        $loopCount = 500; // Fewer iterations for cluster due to overhead
        $successCount = 0;
        $errorCount = 0;
        $startMemory = memory_get_usage(true);

        echo "Testing cluster client create/delete loop with {$loopCount} iterations...\n";

        for ($i = 1; $i <= $loopCount; $i++) {
            try {
                // Create a new cluster client using the base class method
                $client = $this->newInstance();

                // Verify the client works with a cluster-specific ping
                $route = ['type' => 'primarySlotKey', 'key' => 'test'];
                $this->assertTrue($client->ping($route), "Cluster client ping failed on iteration {$i}");

                // Close the client
                $client->close();

                // Explicitly unset to help with cleanup
                unset($client);

                $successCount++;

                // Log progress every 5 iterations (fewer than standalone due to lower count)
                if ($i % 100 == 0) {
                    echo "Completed {$i}/{$loopCount} iterations...\n";
                }
            } catch (Exception $e) {
                $errorCount++;
                echo "Error on iteration {$i}: " . $e->getMessage() . "\n";

                // Continue with the test even if some iterations fail
                continue;
            }
        }

        $endMemory = memory_get_usage(true);
        $memoryGrowth = $endMemory - $startMemory;

        // Log final results
        echo "Cluster Create/Delete Loop Test Results:\n";
        echo "- Total iterations: {$loopCount}\n";
        echo "- Successful iterations: {$successCount}\n";
        echo "- Failed iterations: {$errorCount}\n";
        echo "- Memory growth: " . round($memoryGrowth / 1024, 2) . " KB\n";

        // Assert that most iterations were successful
        $successRate = $successCount / $loopCount;
        $this->assertTrue($successRate > 0.9, "Success rate should be > 90%, got " . round($successRate * 100, 1) . "%");

        // Warn if memory growth is significant
        if ($memoryGrowth > 5 * 1024 * 1024) { // More than 5MB
            echo "WARNING: Significant memory growth detected: " . round($memoryGrowth / 1024 / 1024, 2) . " MB\n";
        }
    }

    public function testOtelClusterConfiguration()
    {
        // Wait for any pending flushes from previous tests to complete
        usleep(300000); // 300ms

        // Use same file as standalone since OTEL can only be initialized once per process
        $tracesFile = sys_get_temp_dir() . '/valkey_glide_traces_test.json';

        // Clean up any existing trace file
        if (file_exists($tracesFile)) {
            unlink($tracesFile);
        }

        // Test with 100% sampling to ensure spans are exported
        $otelConfig = OpenTelemetryConfig::builder()
            ->traces(TracesConfig::builder()
                ->endpoint('file://' . $tracesFile)
                ->samplePercentage(100)
                ->build())
            ->flushIntervalMs(100)
            ->build();

        // Create cluster client with OpenTelemetry configuration
        $client = new ValkeyGlideCluster(
            addresses: [
                ['host' => 'localhost', 'port' => 7001],
                ['host' => 'localhost', 'port' => 7002],
                ['host' => 'localhost', 'port' => 7003]
            ],
            use_tls: false,
            credentials: null,
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: null,
            reconnect_strategy: null,
            client_name: 'otel-cluster-test',
            periodic_checks: null,
            client_az: null,
            advanced_config: [
                'otel' => $otelConfig
            ]
        );

        // Ensure 100% sampling (OTEL may already be initialized from previous tests)
        ValkeyGlide::setOtelSamplePercentage(100);

        // Execute commands that should generate spans
        $client->set('otel:cluster:test', 'value');
        $value = $client->get('otel:cluster:test');
        $this->assertEquals('value', $value, "GET should return the set value with OpenTelemetry");

        $deleteResult = $client->del('otel:cluster:test');
        $this->assertGT(0, $deleteResult, "DEL should delete the key with OpenTelemetry");

        $client->close();

        // Wait for spans to be flushed
        usleep(500000); // 500ms

        // Verify spans were exported
        $this->assertTrue(file_exists($tracesFile), "Traces file should exist");
        $this->assertGT(0, filesize($tracesFile), "Traces file should not be empty");

        // Additional delay to ensure all spans are fully written
        usleep(200000); // 200ms

        // Read and parse the traces file
        $tracesContent = file_get_contents($tracesFile);
        $this->assertGT(0, strlen($tracesContent), "Traces file should have content");

        // Parse JSON lines (each line is a separate JSON object)
        $lines = explode("\n", trim($tracesContent));
        $spanNames = [];

        foreach ($lines as $line) {
            if (empty($line)) {
                continue;
            }

            $span = json_decode($line, true);
            if ($span && isset($span['name'])) {
                $spanNames[] = $span['name'];
            }
        }

        // Verify expected span names are present
        $this->assertContains('SET', $spanNames, "Should have SET span");
        $this->assertContains('GET', $spanNames, "Should have GET span");
        $this->assertContains('DEL', $spanNames, "Should have DEL span");

        // Clean up after assertions
        if (file_exists($tracesFile)) {
            unlink($tracesFile);
        }
    }

    public function testOtelClusterSamplingPercentage()
    {
        // Use same file as standalone since OTEL can only be initialized once per process
        $tracesFile = sys_get_temp_dir() . '/valkey_glide_traces_sampling_test.json';

        // Clean up any existing trace file
        if (file_exists($tracesFile)) {
            unlink($tracesFile);
        }

        // Test with 0% sampling - no spans should be exported
        $otelConfig = OpenTelemetryConfig::builder()
            ->traces(TracesConfig::builder()
                ->endpoint('file://' . $tracesFile)
                ->samplePercentage(0)
                ->build())
            ->flushIntervalMs(100)
            ->build();

        $client = new ValkeyGlideCluster(
            addresses: [
                ['host' => 'localhost', 'port' => 7001],
                ['host' => 'localhost', 'port' => 7002],
                ['host' => 'localhost', 'port' => 7003]
            ],
            use_tls: false,
            credentials: null,
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: null,
            reconnect_strategy: null,
            client_name: 'otel-cluster-sampling-test',
            periodic_checks: null,
            client_az: null,
            advanced_config: [
                'otel' => $otelConfig
            ]
        );

        // Execute commands
        $client->set('otel:cluster:sampling:test', 'value');
        $client->get('otel:cluster:sampling:test');
        $client->del('otel:cluster:sampling:test');
        $client->close();

        // Wait for potential flush
        usleep(500000); // 500ms

        // Verify no spans were exported (file should not exist or be empty)
        if (file_exists($tracesFile)) {
            $fileSize = filesize($tracesFile);
            unlink($tracesFile);
            $this->assertEquals(0, $fileSize, "Traces file should be empty with 0% sampling");
        }
    }

    public function testOtelClusterArrayConfigurationRejected()
    {
        // Test that array-based OpenTelemetry configuration is rejected for cluster
        $arrayConfig = [
            'traces' => [
                'endpoint' => 'file:///tmp/valkey-cluster-traces.json',
                'sample_percentage' => 10
            ],
            'metrics' => [
                'endpoint' => 'file:///tmp/valkey-cluster-metrics.json'
            ]
        ];

        try {
            $client = new ValkeyGlideCluster(
                addresses: [
                    ['host' => 'localhost', 'port' => 7001],
                    ['host' => 'localhost', 'port' => 7002],
                    ['host' => 'localhost', 'port' => 7003]
                ],
                use_tls: false,
                credentials: null,
                read_from: ValkeyGlide::READ_FROM_PRIMARY,
                request_timeout: null,
                reconnect_strategy: null,
                client_name: 'array-otel-cluster-test',
                periodic_checks: null,
                client_az: null,
                advanced_config: [
                    'otel' => $arrayConfig
                ]
            );

            $this->fail("Array-based OpenTelemetry configuration should be rejected for cluster");
        } catch (Exception $e) {
            // Verify the error message indicates object is required
            $this->assertStringContains(
                "OpenTelemetryConfig object",
                $e->getMessage(),
                "Error should indicate OpenTelemetryConfig object is required"
            );
        }
    }

    public function testOtelClusterWithoutConfiguration()
    {
        // Test that cluster client works normally without OpenTelemetry configuration
        $client = new ValkeyGlideCluster(
            addresses: [
                ['host' => 'localhost', 'port' => 7001],
                ['host' => 'localhost', 'port' => 7002],
                ['host' => 'localhost', 'port' => 7003]
            ],
            use_tls: false,
            credentials: null,
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: null,
            reconnect_strategy: null,
            client_name: 'no-otel-cluster-test'
        );

        // Operations should work normally without OpenTelemetry
        $client->set('no:otel:cluster:test', 'value');
        $value = $client->get('no:otel:cluster:test');
        $this->assertEquals('value', $value, "GET should return the set value");

        $deleteResult = $client->del('no:otel:cluster:test');
        $this->assertGT(0, $deleteResult, "DEL should delete the key");

        $client->close();
    }

    public function testOtelClusterDefaultSamplePercentage()
    {
        // Test that sample percentage defaults to 1 in PHP builder
        $tracesConfig = TracesConfig::builder()
            ->endpoint('file:///tmp/test_cluster_traces.json')
            ->build();

        // Verify default sample percentage is 1
        $this->assertEquals(
            1,
            $tracesConfig->getSamplePercentage(),
            "Sample percentage should default to 1 when not specified"
        );
    }

    public function testOtelClusterSetSamplePercentage()
    {
        // Initialize OTEL by creating a client with OTEL config
        $tracesFile = sys_get_temp_dir() . '/valkey_glide_traces_test.json';
        $otelConfig = OpenTelemetryConfig::builder()
            ->traces(
                TracesConfig::builder()
                    ->endpoint('file://' . $tracesFile)
                    ->samplePercentage(100)
                    ->build()
            )
            ->flushIntervalMs(100)
            ->build();

        $client = new ValkeyGlideCluster(
            addresses: [
                ['host' => 'localhost', 'port' => 7001],
                ['host' => 'localhost', 'port' => 7002],
                ['host' => 'localhost', 'port' => 7003]
            ],
            use_tls: false,
            advanced_config: [
                'otel' => $otelConfig
            ]
        );
        $client->close();

        // Test setting sample percentage to 100%
        ValkeyGlide::setOtelSamplePercentage(100);
        $this->assertEquals(100, ValkeyGlide::getOtelSamplePercentage(), "Sample percentage should be 100");

        // Test setting sample percentage to 0%
        ValkeyGlide::setOtelSamplePercentage(0);
        $this->assertEquals(0, ValkeyGlide::getOtelSamplePercentage(), "Sample percentage should be 0");

        // Test setting sample percentage to a random value
        $randomPercentage = rand(1, 99);
        ValkeyGlide::setOtelSamplePercentage($randomPercentage);
        $this->assertEquals($randomPercentage, ValkeyGlide::getOtelSamplePercentage(), "Sample percentage should be $randomPercentage");
    }

    public function testCompressionBasicZSTD()
    {
        // Test basic compression with ZSTD backend in cluster mode
        $addresses = [['host' => 'localhost', 'port' => 7001]];
        $client = new ValkeyGlideCluster(
            addresses: $addresses,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                'compression_level' => 3,
                'min_compression_size' => 64
            ]
        );

        $key = 'test_cluster_compression_zstd_' . uniqid();
        $data = str_repeat('A', 1000);

        $this->assertTrue($client->set($key, $data));
        $result = $client->get($key);
        $this->assertEquals($data, $result);

        $client->del($key);
        $client->close();
    }

    public function testCompressionBasicLZ4()
    {
        // Test basic compression with LZ4 backend in cluster mode
        $addresses = [['host' => 'localhost', 'port' => 7001]];
        $client = new ValkeyGlideCluster(
            addresses: $addresses,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_LZ4,
                'min_compression_size' => 64
            ]
        );

        $key = 'test_cluster_compression_lz4_' . uniqid();
        $data = str_repeat('B', 1000);

        $this->assertTrue($client->set($key, $data));
        $result = $client->get($key);
        $this->assertEquals($data, $result);

        $client->del($key);
        $client->close();
    }

    public function testCompressionStatistics()
    {
        // Test getStatistics() method in cluster mode
        $addresses = [['host' => 'localhost', 'port' => 7001]];
        $client = new ValkeyGlideCluster(
            addresses: $addresses,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                'min_compression_size' => 64
            ]
        );

        $stats_before = $client->getStatistics();
        $this->assertIsArray($stats_before);
        $this->assertArrayHasKey('total_values_compressed', $stats_before);
        $this->assertArrayHasKey('total_original_bytes', $stats_before);
        $this->assertArrayHasKey('total_bytes_compressed', $stats_before);
        $this->assertArrayHasKey('compression_skipped_count', $stats_before);

        $key = 'test_cluster_stats_' . uniqid();
        $data = str_repeat('C', 1000);
        $client->set($key, $data);

        $stats_after = $client->getStatistics();
        $this->assertTrue(
            $stats_after['total_values_compressed'] >= $stats_before['total_values_compressed'],
            'Compression should have been applied'
        );

        $client->del($key);
        $client->close();
    }

    public function testCompressionDisabled()
    {
        // Test with compression explicitly disabled in cluster mode
        $addresses = [['host' => 'localhost', 'port' => 7001]];
        $client = new ValkeyGlideCluster(
            addresses: $addresses,
            compression: [
                'enabled' => false
            ]
        );

        $key = 'test_cluster_no_compression_' . uniqid();
        $data = str_repeat('D', 1000);

        $this->assertTrue($client->set($key, $data));
        $result = $client->get($key);
        $this->assertEquals($data, $result);

        $client->del($key);
        $client->close();
    }

    public function testCompressionInvalidMinSize()
    {
        // Test validation error for invalid min_compression_size in cluster mode
        $addresses = [['host' => 'localhost', 'port' => 7001]];
        try {
            $client = new ValkeyGlideCluster(
                addresses: $addresses,
                compression: [
                    'enabled' => true,
                    'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                    'min_compression_size' => 1  // Too small
                ]
            );
            $this->fail('Should throw exception for invalid min_compression_size');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains('min_compression_size must be at least', $e->getMessage());
        }
    }

    public function testCompressionClusterMultiSlot()
    {
        $addresses = [['host' => 'localhost', 'port' => 7001]];
        $client = new ValkeyGlideCluster(
            addresses: $addresses,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                'min_compression_size' => 64
            ]
        );

        $numKeys = 100;
        $keys = [];
        $stats_before = $client->getStatistics();

        for ($i = 0; $i < $numKeys; $i++) {
            $key = "multislot_{$i}_" . uniqid();
            $keys[] = $key;
            $data = str_repeat('data', 250);
            $this->assertTrue($client->set($key, $data));
        }

        $stats_after = $client->getStatistics();
        $compressed = $stats_after['total_values_compressed'] - $stats_before['total_values_compressed'];
        $this->assertEquals($numKeys, $compressed);

        $bytesOriginal = $stats_after['total_original_bytes'] - $stats_before['total_original_bytes'];
        $bytesCompressed = $stats_after['total_bytes_compressed'] - $stats_before['total_bytes_compressed'];
        $this->assertLTE($bytesOriginal, $bytesCompressed);

        $client->del(...$keys);
        $client->close();
    }

    public function testCompressionClusterValidZSTDLevels()
    {
        $validLevels = [1, 3, 10, 22];
        foreach ($validLevels as $level) {
            $addresses = [['host' => 'localhost', 'port' => 7001]];
            $client = new ValkeyGlideCluster(
                addresses: $addresses,
                compression: [
                    'enabled' => true,
                    'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                    'compression_level' => $level,
                    'min_compression_size' => 64
                ]
            );

            $key = "cluster_zstd_{$level}_" . uniqid();
            $data = str_repeat('test', 250);
            $stats_before = $client->getStatistics();

            $this->assertTrue($client->set($key, $data));
            $this->assertEquals($data, $client->get($key));

            $stats_after = $client->getStatistics();
            $this->assertGT($stats_before['total_values_compressed'], $stats_after['total_values_compressed']);

            $client->del($key);
            $client->close();
        }
    }

    public function testCompressionClusterValidLZ4Levels()
    {
        $validLevels = [0, 1, 6, 12];
        foreach ($validLevels as $level) {
            $addresses = [['host' => 'localhost', 'port' => 7001]];
            $client = new ValkeyGlideCluster(
                addresses: $addresses,
                compression: [
                    'enabled' => true,
                    'backend' => ValkeyGlide::COMPRESSION_BACKEND_LZ4,
                    'compression_level' => $level,
                    'min_compression_size' => 64
                ]
            );

            $key = "cluster_lz4_{$level}_" . uniqid();
            $data = str_repeat('test', 250);
            $stats_before = $client->getStatistics();

            $this->assertTrue($client->set($key, $data));
            $this->assertEquals($data, $client->get($key));

            $stats_after = $client->getStatistics();
            $this->assertGT($stats_before['total_values_compressed'], $stats_after['total_values_compressed']);

            $client->del($key);
            $client->close();
        }
    }

    public function testCompressionClusterInvalidLevels()
    {
        $invalidConfigs = [
            ['backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD, 'level' => 23],
            ['backend' => ValkeyGlide::COMPRESSION_BACKEND_LZ4, 'level' => 13]
        ];

        foreach ($invalidConfigs as $config) {
            try {
                $addresses = [['host' => 'localhost', 'port' => 7001]];
                $client = new ValkeyGlideCluster(
                    addresses: $addresses,
                    compression: [
                        'enabled' => true,
                        'backend' => $config['backend'],
                        'compression_level' => $config['level'],
                        'min_compression_size' => 64
                    ]
                );
                $client->close();
                $this->fail("Invalid level {$config['level']} should throw exception");
            } catch (Exception $e) {
                $msg = strtolower($e->getMessage());
                $this->assertTrue(str_contains($msg, 'compression') || str_contains($msg, 'level'));
            }
        }
    }

    public function testCompressionClusterBatchOperations()
    {
        $addresses = [['host' => 'localhost', 'port' => 7001]];
        $client = new ValkeyGlideCluster(
            addresses: $addresses,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                'min_compression_size' => 64
            ]
        );

        $numKeys = 100;
        $keys = [];
        $values = [];
        $stats_before = $client->getStatistics();

        for ($i = 0; $i < $numKeys; $i++) {
            $key = "cluster_batch_{$i}_" . uniqid();
            $value = str_repeat('data', 250);
            $keys[] = $key;
            $values[$key] = $value;
            $client->set($key, $value);
        }

        $stats_after = $client->getStatistics();
        $compressed = $stats_after['total_values_compressed'] - $stats_before['total_values_compressed'];
        $this->assertEquals($numKeys, $compressed);

        $bytesOriginal = $stats_after['total_original_bytes'] - $stats_before['total_original_bytes'];
        $bytesCompressed = $stats_after['total_bytes_compressed'] - $stats_before['total_bytes_compressed'];
        $this->assertLTE($bytesOriginal, $bytesCompressed);

        foreach ($keys as $key) {
            $this->assertEquals($values[$key], $client->get($key));
        }

        $client->del(...$keys);
        $client->close();
    }

    public function testCompressionClusterDataTypes()
    {
        $addresses = [['host' => 'localhost', 'port' => 7001]];
        $client = new ValkeyGlideCluster(
            addresses: $addresses,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                'min_compression_size' => 64
            ]
        );

        $testData = [
            'json' => json_encode(['id' => 123, 'name' => str_repeat('test', 50)]),
            'base64' => base64_encode(random_bytes(500))
        ];

        foreach ($testData as $type => $data) {
            $key = "cluster_datatype_{$type}_" . uniqid();
            $stats_before = $client->getStatistics();

            $this->assertTrue($client->set($key, $data));
            $this->assertEquals($data, $client->get($key));

            $stats_after = $client->getStatistics();
            $this->assertGT($stats_before['total_values_compressed'], $stats_after['total_values_compressed']);

            $bytesOriginal = $stats_after['total_original_bytes'] - $stats_before['total_original_bytes'];
            $bytesCompressed = $stats_after['total_bytes_compressed'] - $stats_before['total_bytes_compressed'];
            $this->assertLTE($bytesOriginal, $bytesCompressed);

            $client->del($key);
        }

        $client->close();
    }

    public function testCompressionClusterEmptyValue()
    {
        $addresses = [['host' => 'localhost', 'port' => 7001]];
        $client = new ValkeyGlideCluster(
            addresses: $addresses,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                'min_compression_size' => 64
            ]
        );

        $key = 'cluster_empty_' . uniqid();
        $stats_before = $client->getStatistics();

        $this->assertTrue($client->set($key, ''));
        $this->assertEquals('', $client->get($key));

        $stats_after = $client->getStatistics();
        $this->assertGT($stats_before['compression_skipped_count'], $stats_after['compression_skipped_count']);
        $this->assertEquals($stats_before['total_values_compressed'], $stats_after['total_values_compressed']);

        $client->del($key);
        $client->close();
    }

    public function testCompressionClusterVeryLargeValue()
    {
        $addresses = [['host' => 'localhost', 'port' => 7001]];
        $client = new ValkeyGlideCluster(
            addresses: $addresses,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                'min_compression_size' => 64
            ]
        );

        $key = 'cluster_large_' . uniqid();
        $data = str_repeat('A', 10 * 1024 * 1024); // 10MB
        $stats_before = $client->getStatistics();

        $this->assertTrue($client->set($key, $data));
        $this->assertEquals($data, $client->get($key));

        $stats_after = $client->getStatistics();
        $this->assertGT($stats_before['total_values_compressed'], $stats_after['total_values_compressed']);

        $bytesOriginal = $stats_after['total_original_bytes'] - $stats_before['total_original_bytes'];
        $bytesCompressed = $stats_after['total_bytes_compressed'] - $stats_before['total_bytes_compressed'];
        $this->assertLTE($bytesOriginal, $bytesCompressed);

        $client->del($key);
        $client->close();
    }

    public function testOptReplyLiteralConstant()
    {
        $this->assertTrue(defined('ValkeyGlideCluster::OPT_REPLY_LITERAL'));
        $this->assertEquals(8, ValkeyGlideCluster::OPT_REPLY_LITERAL); // Same as PHPRedis
    }

    public function testOptReplyLiteralLegacyValue()
    {
        // 1 was OPT_REPLY_LITERAL before it moved to the PHPRedis value 8. setOption() still accepts it
        // with a bool value and emits E_DEPRECATED; an int value is PHPRedis OPT_SERIALIZER. While
        // OPT_REPLY_LITERAL was turned on through option 1, getOption(1) answers true and emits
        // E_DEPRECATED; otherwise, with OPT_REPORT_SERIALIZER on, it answers SERIALIZER_NONE, so Laravel
        // never sees a serializer. testOptSerializerDefault covers OPT_REPORT_SERIALIZER off.
        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPORT_SERIALIZER, true));
        $deprecations = [];
        set_error_handler(function (int $errno, string $errstr) use (&$deprecations): bool {
            $deprecations[] = $errstr;
            return true;
        }, E_DEPRECATED);

        try {
            $this->assertTrue($this->valkey_glide->setOption(1, true));
            $this->assertTrue($this->valkey_glide->getOption(ValkeyGlideCluster::OPT_REPLY_LITERAL));
            $this->assertEquals(1, count($deprecations));
            $this->assertTrue($this->valkey_glide->getOption(1));
            $this->assertEquals(2, count($deprecations));

            $this->assertFalse($this->valkey_glide->setOption(1, 1)); // Redis::SERIALIZER_PHP
            $this->assertTrue($this->valkey_glide->getOption(ValkeyGlideCluster::OPT_REPLY_LITERAL));
            $this->assertTrue($this->valkey_glide->getOption(1));
            $this->assertEquals(3, count($deprecations));

            $this->assertTrue($this->valkey_glide->setOption(1, false));
            $this->assertFalse($this->valkey_glide->getOption(ValkeyGlideCluster::OPT_REPLY_LITERAL));
            $this->assertTrue(0 === $this->valkey_glide->getOption(1));
            $this->assertEquals(4, count($deprecations));

            // Setting OPT_SERIALIZER, or OPT_REPLY_LITERAL through its PHPRedis value, ends the legacy use
            $this->assertTrue($this->valkey_glide->setOption(1, true));
            $this->assertTrue($this->valkey_glide->setOption(1, 0));
            $this->assertTrue($this->valkey_glide->getOption(ValkeyGlideCluster::OPT_REPLY_LITERAL));
            $this->assertTrue(0 === $this->valkey_glide->getOption(1));

            $this->assertTrue($this->valkey_glide->setOption(1, true));
            $this->assertTrue($this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPLY_LITERAL, false));
            $this->assertTrue(0 === $this->valkey_glide->getOption(1));

            $this->assertTrue($this->valkey_glide->setOption(1, true));
            $this->assertTrue($this->valkey_glide->setOption(1, null)); // null is 0, as in PHPRedis
            $this->assertTrue(0 === $this->valkey_glide->getOption(1));
            $this->assertEquals(7, count($deprecations));
        } finally {
            restore_error_handler();
            $this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPLY_LITERAL, false);
            $this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPORT_SERIALIZER, false);
        }
    }

    public function testOptSerializer()
    {
        // Option 1 is PHPRedis OPT_SERIALIZER and 0 is SERIALIZER_NONE, but neither constant is defined
        // until the next major release, when getOption(1) answers 0 by default.
        $this->assertFalse(defined('ValkeyGlideCluster::OPT_SERIALIZER'));
        $this->assertFalse(defined('ValkeyGlideCluster::SERIALIZER_NONE'));

        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPORT_SERIALIZER, true));
        $deprecations = [];
        set_error_handler(function (int $errno, string $errstr) use (&$deprecations): bool {
            $deprecations[] = $errstr;
            return true;
        }, E_DEPRECATED);

        try {
            // getOption() answers with an int, which PHPRedis code compares strictly
            $this->assertTrue(0 === $this->valkey_glide->getOption(1));

            $this->assertTrue($this->valkey_glide->setOption(1, 0));
            $this->assertTrue(0 === $this->valkey_glide->getOption(1));

            // Values are converted to an int as in PHPRedis
            $this->assertTrue($this->valkey_glide->setOption(1, '0'));

            // GLIDE has no other serializer: 1 is Redis::SERIALIZER_PHP, 2 Redis::SERIALIZER_IGBINARY
            $this->assertFalse($this->valkey_glide->setOption(1, 1));
            $this->assertFalse($this->valkey_glide->setOption(1, 2));
            $this->assertTrue(0 === $this->valkey_glide->getOption(1));

            // OPT_REPLY_LITERAL set through its PHPRedis value does not change OPT_SERIALIZER
            $this->assertTrue($this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPLY_LITERAL, true));
            $this->assertTrue(0 === $this->valkey_glide->getOption(1));
            $this->assertTrue($this->valkey_glide->getOption(ValkeyGlideCluster::OPT_REPLY_LITERAL));

            $this->assertEquals([], $deprecations);
        } finally {
            restore_error_handler();
            $this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPLY_LITERAL, false);
            $this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPORT_SERIALIZER, false);
        }
    }

    public function testOptReportSerializer()
    {
        $this->assertEquals(102, ValkeyGlideCluster::OPT_REPORT_SERIALIZER); // GLIDE-only
        $this->assertFalse($this->valkey_glide->getOption(ValkeyGlideCluster::OPT_REPORT_SERIALIZER));

        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPORT_SERIALIZER, true));
        $this->assertTrue($this->valkey_glide->getOption(ValkeyGlideCluster::OPT_REPORT_SERIALIZER));

        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPORT_SERIALIZER, false));
        $this->assertFalse($this->valkey_glide->getOption(ValkeyGlideCluster::OPT_REPORT_SERIALIZER));
    }

    public function testOptSerializerDefault()
    {
        // With OPT_REPORT_SERIALIZER off, getOption(1) keeps answering the OPT_REPLY_LITERAL bool, and
        // emits E_DEPRECATED since it answers SERIALIZER_NONE in the next major release. Setting
        // OPT_SERIALIZER and OPT_REPLY_LITERAL (8) emits nothing.
        $deprecations = [];
        set_error_handler(function (int $errno, string $errstr) use (&$deprecations): bool {
            $deprecations[] = $errstr;
            return true;
        }, E_DEPRECATED);

        try {
            $this->assertTrue(false === $this->valkey_glide->getOption(1));
            $this->assertEquals(1, count($deprecations));
            $this->assertStringContains('OPT_REPORT_SERIALIZER', $deprecations[0]);

            $this->assertTrue($this->valkey_glide->setOption(1, 0));
            $this->assertTrue($this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPLY_LITERAL, true));
            $this->assertEquals(1, count($deprecations));
            $this->assertTrue(true === $this->valkey_glide->getOption(1));
            $this->assertEquals(2, count($deprecations));
            $this->assertStringContains('OPT_REPORT_SERIALIZER', $deprecations[1]);

            // While OPT_REPLY_LITERAL is on through option 1, the answer is true either way and the
            // notice is option 1's
            $this->assertTrue($this->valkey_glide->setOption(1, true));
            $this->assertTrue(true === $this->valkey_glide->getOption(1));
            $this->assertEquals(4, count($deprecations));
            $this->assertStringContains('Option 1 is deprecated', $deprecations[3]);

            $this->assertTrue($this->valkey_glide->setOption(1, false));
            $this->assertTrue(false === $this->valkey_glide->getOption(1));
            $this->assertEquals(6, count($deprecations));
            $this->assertStringContains('OPT_REPORT_SERIALIZER', $deprecations[5]);

            // No notice with OPT_REPORT_SERIALIZER on, and the bool again once it is off
            $this->assertTrue($this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPORT_SERIALIZER, true));
            $this->assertTrue(0 === $this->valkey_glide->getOption(1));
            $this->assertEquals(6, count($deprecations));
            $this->assertTrue($this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPORT_SERIALIZER, false));
            $this->assertTrue(false === $this->valkey_glide->getOption(1));
            $this->assertEquals(7, count($deprecations));
        } finally {
            restore_error_handler();
            $this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPLY_LITERAL, false);
            $this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPORT_SERIALIZER, false);
        }

        // An error handler that throws on the notice makes getOption(1) throw
        set_error_handler(function (int $errno, string $errstr): bool {
            throw new ErrorException($errstr, 0, $errno);
        }, E_DEPRECATED);
        try {
            $this->assertThrowsMatch($this->valkey_glide, function (ValkeyGlideCluster $client) {
                $client->getOption(1);
            }, '/will return 0/');
        } finally {
            restore_error_handler();
        }

        // The answer is the setting before the notice, even if the handler changes it
        $client = $this->valkey_glide;
        set_error_handler(function () use ($client): bool {
            $client->setOption(ValkeyGlideCluster::OPT_REPLY_LITERAL, true);
            return true;
        }, E_DEPRECATED);
        try {
            $this->assertTrue(false === $client->getOption(1));
            $this->assertTrue($client->getOption(ValkeyGlideCluster::OPT_REPLY_LITERAL));
        } finally {
            restore_error_handler();
            $client->setOption(ValkeyGlideCluster::OPT_REPLY_LITERAL, false);
        }
    }

    public function testOptCompression()
    {
        $this->assertEquals(7, ValkeyGlideCluster::OPT_COMPRESSION); // Same as PHPRedis
        $this->assertTrue(ValkeyGlideCluster::COMPRESSION_NONE === 0); // Same as PHPRedis

        $this->assertTrue(ValkeyGlideCluster::COMPRESSION_NONE === $this->valkey_glide->getOption(ValkeyGlideCluster::OPT_COMPRESSION));
        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlideCluster::OPT_COMPRESSION, ValkeyGlideCluster::COMPRESSION_NONE));

        // GLIDE has no PHPRedis compression: 1 is Redis::COMPRESSION_LZF, 2 ZSTD, 3 LZ4
        foreach ([1, 2, 3] as $compression) {
            $this->assertFalse($this->valkey_glide->setOption(ValkeyGlideCluster::OPT_COMPRESSION, $compression));
        }
        $this->assertTrue(ValkeyGlideCluster::COMPRESSION_NONE === $this->valkey_glide->getOption(ValkeyGlideCluster::OPT_COMPRESSION));
    }

    public function testLaravelPackingChecksWithAliasedClient()
    {
        // Laravel's PacksPhpRedisValues::serialized() and compressed(), with Redis aliased to ValkeyGlideCluster
        // by registerPHPRedisAliases(). OPT_SERIALIZER is not defined, so serialized() stays false
        // without OPT_REPORT_SERIALIZER and without a deprecation notice, as before.
        $deprecations = [];
        set_error_handler(function (int $errno, string $errstr) use (&$deprecations): bool {
            $deprecations[] = $errstr;
            return true;
        }, E_DEPRECATED);

        try {
            $serialized = defined('ValkeyGlideCluster::OPT_SERIALIZER') &&
                $this->valkey_glide->getOption(constant('ValkeyGlideCluster::OPT_SERIALIZER')) !==
                constant('ValkeyGlideCluster::SERIALIZER_NONE');
            $compressed = defined('ValkeyGlideCluster::OPT_COMPRESSION') &&
                $this->valkey_glide->getOption(ValkeyGlideCluster::OPT_COMPRESSION) !== ValkeyGlideCluster::COMPRESSION_NONE;
            $this->assertFalse($serialized);
            $this->assertFalse($compressed);
            $this->assertEquals([], $deprecations);
        } finally {
            restore_error_handler();
        }
    }

    public function testOptCompressionWithCompressionConnectionOption()
    {
        // The compression connection option is the core compressing SET-family values in its own
        // format. It does not change OPT_COMPRESSION or _pack(), which never compress.
        $client = new ValkeyGlideCluster(
            addresses: $this->getClusterAddresses(),
            use_tls: (bool) ($this->getTLS() ?? false),
            credentials: $this->getAuth(),
            compression: ['enabled' => true, 'min_compression_size' => 64]
        );

        try {
            $this->assertTrue(ValkeyGlideCluster::COMPRESSION_NONE === $client->getOption(ValkeyGlideCluster::OPT_COMPRESSION));
            $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_COMPRESSION, 2));

            $data = str_repeat('A', 1000);
            $this->assertEquals($data, $client->_pack($data));

            $key = 'test_opt_compression_' . uniqid();
            $this->assertTrue($client->set($key, $data));
            $this->assertEquals($data, $client->get($key));
            $client->del($key);
        } finally {
            $client->close();
        }
    }

    public function testSerializationHelpers()
    {
        // As PHPRedis with SERIALIZER_NONE and COMPRESSION_NONE
        foreach (['_serialize', '_pack'] as $method) {
            $this->assertTrue('value' === $this->valkey_glide->$method('value'));
            $this->assertTrue("bin\0ary" === $this->valkey_glide->$method("bin\0ary"));
            $this->assertTrue('' === $this->valkey_glide->$method(''));
            $this->assertTrue('42' === $this->valkey_glide->$method(42));
            $this->assertTrue('1.5' === $this->valkey_glide->$method(1.5));
            $this->assertTrue('1' === $this->valkey_glide->$method(true));
            $this->assertTrue('' === $this->valkey_glide->$method(false));
            $this->assertTrue('' === $this->valkey_glide->$method(null));
            $this->assertTrue('Array' === $this->valkey_glide->$method(['a' => 1]));
            $this->assertTrue('Object' === $this->valkey_glide->$method(new ArrayObject()));
        }

        foreach (['_unserialize', '_unpack'] as $method) {
            $this->assertTrue('value' === $this->valkey_glide->$method('value'));
            $this->assertTrue('a:0:{}' === $this->valkey_glide->$method('a:0:{}'));
            $this->assertTrue('42' === $this->valkey_glide->$method('42'));
            $this->assertTrue('' === $this->valkey_glide->$method(''));
        }

        // They do not use the connection, so they also work on a closed client
        $client = $this->newInstance();
        $client->setOption(ValkeyGlideCluster::OPT_THROW_ON_IO_ERROR, true);
        $client->close();
        foreach (['_serialize', '_pack', '_unserialize', '_unpack'] as $method) {
            $this->assertTrue('value' === $client->$method('value'));
        }
    }

    public function testOptReplyLiteralLegacyValueThrowingHandler()
    {
        // An error handler that throws on the deprecation notice makes setOption(1, ...) throw, and the
        // setting must stay as it was.
        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPORT_SERIALIZER, true));
        set_error_handler(function (int $errno, string $errstr): bool {
            throw new ErrorException($errstr, 0, $errno);
        }, E_DEPRECATED);

        try {
            $this->assertThrowsMatch($this->valkey_glide, function (ValkeyGlideCluster $client) {
                $client->setOption(1, true);
            }, '/Option 1 is deprecated/');
            $this->assertFalse($this->valkey_glide->getOption(ValkeyGlideCluster::OPT_REPLY_LITERAL));
            $this->assertTrue(0 === $this->valkey_glide->getOption(1));

            // getOption(1) throws the same way while OPT_REPLY_LITERAL is on through option 1
            set_error_handler(fn (): bool => true, E_DEPRECATED);
            try {
                $this->assertTrue($this->valkey_glide->setOption(1, true));
            } finally {
                restore_error_handler();
            }
            $this->assertThrowsMatch($this->valkey_glide, function (ValkeyGlideCluster $client) {
                $client->getOption(1);
            }, '/Option 1 is deprecated/');
        } finally {
            restore_error_handler();
            $this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPLY_LITERAL, false);
            $this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPORT_SERIALIZER, false);
        }
    }

    public function testClusterSetOptionGetOption()
    {
        $this->assertFalse($this->valkey_glide->getOption(ValkeyGlideCluster::OPT_REPLY_LITERAL));

        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPLY_LITERAL, true));
        $this->assertTrue($this->valkey_glide->getOption(ValkeyGlideCluster::OPT_REPLY_LITERAL));

        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPLY_LITERAL, false));
        $this->assertFalse($this->valkey_glide->getOption(ValkeyGlideCluster::OPT_REPLY_LITERAL));
    }

    public function testClusterOptReplyLiteralWithSet()
    {
        $key = 'test_cluster_opt_reply_literal_' . uniqid();

        try {
            $result = $this->valkey_glide->set($key, 'value1');
            $this->assertTrue($result);
            $this->assertIsBool($result);

            $this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPLY_LITERAL, true);

            $result = $this->valkey_glide->set($key, 'value2');
            $this->assertEquals('OK', $result);
            $this->assertIsString($result);
            $this->assertEquals('value2', $this->valkey_glide->get($key));

            $this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPLY_LITERAL, false);
            $result = $this->valkey_glide->set($key, 'value3');
            $this->assertTrue($result);
        } finally {
            $this->valkey_glide->setOption(ValkeyGlideCluster::OPT_REPLY_LITERAL, false);
            $this->valkey_glide->del($key);
        }
    }

    public function testOptSlaveFailoverConstants()
    {
        // Same values as PHPRedis RedisCluster, so code written for PHPRedis works unchanged
        $this->assertEquals(5, ValkeyGlideCluster::OPT_SLAVE_FAILOVER);
        $this->assertEquals(0, ValkeyGlideCluster::FAILOVER_NONE);
        $this->assertEquals(1, ValkeyGlideCluster::FAILOVER_ERROR);
        $this->assertEquals(2, ValkeyGlideCluster::FAILOVER_DISTRIBUTE);
        $this->assertEquals(3, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES);
    }

    /**
     * GET calls served so far by primaries and by replicas, from INFO commandstats on every node.
     * INFO allNodes answers [address, section, address, section, ...], keyed here by address.
     */
    private function getCallsByRole(ValkeyGlideCluster $client): array
    {
        $byNode = function (array $reply): array {
            $sections = [];
            for ($i = 0; $i + 1 < count($reply); $i += 2) {
                $sections[array_key_first($reply[$i]) . ':' . reset($reply[$i])] = $reply[$i + 1];
            }
            return $sections;
        };
        $stats = $byNode($client->info('allNodes', 'commandstats'));
        $roles = $byNode($client->info('allNodes', 'replication'));
        $calls = ['master' => 0, 'slave' => 0];
        foreach ($roles as $node => $replication) {
            $role = $replication['role'] ?? null;
            if (!isset($calls[$role])) {
                continue;
            }
            if (preg_match('/calls=(\d+)/', $stats[$node]['cmdstat_get'] ?? '', $m)) {
                $calls[$role] += (int) $m[1];
            }
        }
        return $calls;
    }

    private function readCallsByRole(ValkeyGlideCluster $client, string $key): array
    {
        $before = $this->getCallsByRole($client);
        for ($i = 0; $i < 20; $i++) {
            $client->get($key);
        }
        $after = $this->getCallsByRole($client);
        return ['master' => $after['master'] - $before['master'], 'slave' => $after['slave'] - $before['slave']];
    }

    public function testOptSlaveFailoverRoutesReads()
    {
        $client = $this->newInstance();
        $key    = 'test_opt_slave_failover_' . uniqid();

        try {
            $client->set($key, 'value');
            $this->assertEquals(ValkeyGlideCluster::FAILOVER_NONE, $client->getOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER));
            $this->assertEquals(['master' => 20, 'slave' => 0], $this->readCallsByRole($client, $key));

            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
            $this->assertEquals(ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES, $client->getOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER));
            $this->assertEquals(['master' => 0, 'slave' => 20], $this->readCallsByRole($client, $key));

            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE));
            $calls = $this->readCallsByRole($client, $key);
            $this->assertGT(0, $calls['master']);
            $this->assertGT(0, $calls['slave']);

            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_ERROR));
            $this->assertEquals(['master' => 20, 'slave' => 0], $this->readCallsByRole($client, $key));

            // Writes and the rest of the connection survive the recreated client
            $this->assertTrue($client->set($key, 'value2'));
            $this->assertEquals('value2', $client->get($key));
        } finally {
            $client->del($key);
            $client->close();
        }
    }

    public function testPhpRedisStyleConstructorReadsFromPrimary()
    {
        // PHPRedis RedisCluster reads from primaries until OPT_SLAVE_FAILOVER says otherwise
        $client = new ValkeyGlideCluster(null, [['host' => $this->getHost(), 'port' => $this->getPort()]], auth: $this->getAuth());
        $key    = 'test_phpredis_style_read_from_' . uniqid();

        try {
            $client->set($key, 'value');
            $this->assertEquals(ValkeyGlideCluster::FAILOVER_NONE, $client->getOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER));
            $this->assertEquals(['master' => 20, 'slave' => 0], $this->readCallsByRole($client, $key));
        } finally {
            $client->del($key);
            $client->close();
        }
    }

    /* PHPRedis RedisCluster-style constructor: $name is ignored, $seeds are the seed nodes (#177) */
    public function testPhpRedisStyleConstructorWithNameAndSeeds()
    {
        // The PHPRedis-style constructor connects without TLS
        $this->skipIfTlsEnabled();

        $seeds  = $this->getClusterAddresses();
        $key    = 'test_phpredis_style_seeds_' . uniqid();
        $client = new ValkeyGlideCluster('any-cluster-name', $seeds, auth: $this->getAuth());

        try {
            $this->assertTrue($client->set($key, 'value'));
            $this->assertEquals('value', $client->get($key));
        } finally {
            $client->del($key);
            $client->close();
        }
    }

    /* $read_timeout is the request timeout in seconds (#177) */
    public function testPhpRedisStyleReadTimeoutIsRequestTimeout()
    {
        // The PHPRedis-style constructor connects without TLS
        $this->skipIfTlsEnabled();

        $seeds = $this->getClusterAddresses();

        // A 150 ms DEBUG SLEEP finishes within a 500 ms $read_timeout...
        $control = new ValkeyGlideCluster(null, $seeds, read_timeout: 0.5, auth: $this->getAuth());
        try {
            $this->assertTrue($control->rawcommand('test', 'DEBUG', 'SLEEP', '0.15'));
        } finally {
            $control->close();
        }

        // ...but outlasts a 50 ms $read_timeout
        $client = new ValkeyGlideCluster(null, $seeds, read_timeout: 0.05, auth: $this->getAuth());
        try {
            $this->assertFalse($client->rawcommand('test', 'DEBUG', 'SLEEP', '0.15'));
            $this->assertStringContains('timed out', (string) $client->getLastError());
        } finally {
            $client->close();
            // Let the server finish sleeping before the next test
            usleep(200000);
        }
    }

    /* A keyed $auth array authenticates as that user, as $credentials does (#177) */
    public function testPhpRedisStyleAuthKeyedArray()
    {
        // The PHPRedis-style constructor connects without TLS
        $this->skipIfTlsEnabled();

        $user  = 'glide_phpredis_auth_' . uniqid();
        $admin = $this->newInstance();

        try {
            $admin->rawcommand('allNodes', 'ACL', 'SETUSER', $user, 'on', '>user_pass', '~*', '&*', '+@all');

            $seeds  = $this->getClusterAddresses();
            $client = new ValkeyGlideCluster(null, $seeds, auth: ['username' => $user, 'password' => 'user_pass']);
            try {
                $this->assertEquals($user, $client->rawcommand('test', 'ACL', 'WHOAMI'));
            } finally {
                $client->close();
            }
        } finally {
            try {
                $admin->rawcommand('allNodes', 'ACL', 'DELUSER', $user);
            } finally {
                $admin->close();
            }
        }
    }

    /* A NUL byte in a keyed $auth array is rejected, as in $credentials (#468) */
    public function testPhpRedisStyleAuthRejectsNulBytes()
    {
        $seeds = $this->getClusterAddresses();
        $auths = [
            'username' => ['username' => "user\0x", 'password' => 'pass'],
            'password' => ['username' => 'user', 'password' => "pass\0x"],
        ];
        foreach ($auths as $field => $auth) {
            $this->assertThrowsMatch(
                null,
                fn () => new ValkeyGlideCluster(null, $seeds, auth: $auth),
                "/Credential '$field' must not contain NUL bytes/"
            );
        }
    }

    /* PHPRedis-style parameters can't be combined with $addresses (#177) */
    public function testPhpRedisStyleConstructorConflicts()
    {
        $seeds = $this->getClusterAddresses();

        $conflicts = [
            '$seeds'        => fn() => new ValkeyGlideCluster(null, $seeds, addresses: $seeds),
            '$name'         => fn() => new ValkeyGlideCluster('name', addresses: $seeds),
            '$timeout'      => fn() => new ValkeyGlideCluster(timeout: 1.0, addresses: $seeds),
            '$read_timeout' => fn() => new ValkeyGlideCluster(read_timeout: 1.0, addresses: $seeds),
            '$auth'         => fn() => new ValkeyGlideCluster(auth: ['password' => 'x'], addresses: $seeds),
        ];
        foreach ($conflicts as $param => $construct) {
            try {
                $construct()->close();
                $this->fail("$param with \$addresses should throw");
            } catch (ValkeyGlideException $e) {
                $this->assertStringContains('PHPRedis-style and ValkeyGlide-style', $e->getMessage());
            }
        }
    }

    public function testOptSlaveFailoverRejected()
    {
        $client = $this->newInstance();

        try {
            // Unknown mode
            $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, 4));
            $this->assertNotNull($client->getLastError());
            $this->assertEquals(ValkeyGlideCluster::FAILOVER_NONE, $client->getOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER));

            // Current mode is a no-op
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));

            // Recreating the client would drop the queued commands
            $client->multi();
            $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
            $client->discard();
            $this->assertEquals(ValkeyGlideCluster::FAILOVER_NONE, $client->getOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER));
            $this->assertTrue($client->ping(['type' => 'primarySlotKey', 'key' => 'test']));

            // Recreating the client would drop the WATCH, so a later EXEC would not abort
            $key = 'test_opt_slave_failover_watch_' . uniqid();
            $this->assertTrue($client->watch($key));
            $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
            $this->assertTrue($client->unwatch());
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));

            // A WATCH or UNWATCH sent through rawcommand() is tracked too
            $this->assertTrue($client->rawcommand($key, 'watch', $key));
            $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));
            // An UNWATCH routed to one node may leave a watch on another primary in place
            $this->assertTrue($client->rawcommand($key, 'UNWATCH'));
            $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));
            $this->assertTrue($client->rawcommand('allPrimaries', 'UNWATCH'));
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));
            $this->assertTrue($client->rawcommand($key, 'WATCH', $key));
            $this->assertTrue($client->rawcommand('allNodes', 'unwatch'));
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));

            // discard() and an empty exec() of a MULTI send UNWATCH to every primary
            $this->assertTrue($client->watch($key));
            $client->multi();
            $client->unwatch();
            $this->assertTrue($client->discard());
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));
            $this->assertTrue($client->watch($key));
            $client->multi();
            $this->assertEquals([], $client->exec());
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));

            // A transaction rejected before EXEC leaves the WATCH in place
            $this->assertTrue($client->watch($key));
            $client->multi();
            $client->set('{slot_a}' . $key, 'value');
            $client->set('{slot_b}' . $key, 'value');
            try {
                $this->assertFalse($client->exec());
            } catch (ValkeyGlideException $e) {
            }
            $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));
            $this->assertTrue($client->unwatch());

            // A queued WATCH that is discarded never reaches the server
            $client->multi();
            $client->watch($key);
            $client->discard();
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));

            // EXEC ends the WATCH only on the node it ran on, so the change waits for unwatch()
            $this->assertTrue($client->watch($key));
            $client->multi();
            $client->set($key, 'value');
            $this->assertEquals([true], $client->exec());
            $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));
            $this->assertStringContains('unwatch()', $client->getLastError());
            $this->assertTrue($client->unwatch());
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));
            $client->del($key);
        } finally {
            $client->close();
        }

        // Closed, even for the current mode
        $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));
        $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
        $this->assertTrue(str_contains($client->getLastError(), 'closed'));
    }

    public function testOptSlaveFailoverKeepsWatchOnOtherPrimaries()
    {
        $client = $this->newInstance();
        $other = $this->newInstance();
        // Hash tags in slots served by different primaries ({a} is slot 15495, {b} slot 3300)
        $keyA = '{a}test_opt_slave_failover_' . uniqid();
        $keyB = '{b}test_opt_slave_failover_' . uniqid();

        try {
            // WATCH reaches both primaries; EXEC of a transaction on {a} ends only that watch
            $this->assertTrue($client->watch($keyA, $keyB));
            $client->multi();
            $client->set($keyA, 'value');
            $this->assertEquals([true], $client->exec());
            $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));

            // The watch on {b} is still active: a concurrent write aborts the next transaction
            $this->assertTrue($other->set($keyB, 'other'));
            $client->multi();
            $client->set($keyB, 'mine');
            $this->assertFalse($client->exec());
            $this->assertEquals('other', $other->get($keyB));

            $this->assertTrue($client->unwatch());
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
        } finally {
            $other->del($keyA, $keyB);
            $other->close();
            $client->close();
        }
    }

    /* A raw WATCH queued in a pipeline watches once the batch is sent, as watch() does, so it
     * blocks OPT_SLAVE_FAILOVER; a discarded one watches nothing (#413) */
    public function testOptSlaveFailoverAfterQueuedRawWatch()
    {
        $client = $this->newInstance();
        $key = '{a}test_opt_slave_failover_raw_watch_' . uniqid();

        try {
            $client->multi(ValkeyGlide::PIPELINE);
            $this->assertTrue($client->rawcommand($key, 'WATCH', $key) === $client);
            $this->assertTrue($client->discard());
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));

            $client->multi(ValkeyGlide::PIPELINE);
            $client->rawcommand($key, 'WATCH', $key);
            $this->assertEquals([true], $client->exec());
            $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
            $this->assertStringContains('watched', (string) $client->getLastError());
        } finally {
            $client->close();
        }
    }

    /* A raw UNWATCH queued in a pipeline ends the watches on every primary, as unwatch() does,
     * so OPT_SLAVE_FAILOVER is allowed again (#413) */
    public function testOptSlaveFailoverAfterQueuedRawUnwatch()
    {
        $client = $this->newInstance();
        // Hash tags in slots served by different primaries ({a} is slot 15495, {b} slot 3300)
        $keyA = '{a}test_opt_slave_failover_raw_unwatch_' . uniqid();
        $keyB = '{b}test_opt_slave_failover_raw_unwatch_' . uniqid();

        try {
            $this->assertTrue($client->watch($keyA, $keyB));
            $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));

            $client->multi(ValkeyGlide::PIPELINE);
            $this->assertTrue($client->rawcommand($keyA, 'UNWATCH') === $client);
            $this->assertEquals([true], $client->exec());
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));
        } finally {
            $client->close();
        }
    }

    /* A raw SUBSCRIBE that is queued and then discarded, or refused for its route, subscribes
     * to nothing, so it doesn't block OPT_SLAVE_FAILOVER (#413) */
    public function testOptSlaveFailoverAfterDiscardedRawSubscribe()
    {
        $client = $this->newInstance();
        $channel = 'test_opt_slave_failover_queued_sub_' . uniqid();

        try {
            foreach ([ValkeyGlide::MULTI, ValkeyGlide::PIPELINE] as $mode) {
                $client->multi($mode);
                $this->assertTrue($client->rawcommand($channel, 'SUBSCRIBE', $channel) === $client);
                $this->assertFalse($client->rawcommand('allPrimaries', 'SUBSCRIBE', $channel));
                $this->assertTrue($client->discard());
            }
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));
        } finally {
            $client->close();
        }
    }

    /* A queued raw SUBSCRIBE that is sent blocks OPT_SLAVE_FAILOVER, as an immediate one does */
    public function testOptSlaveFailoverRejectedAfterQueuedRawSubscribe()
    {
        $client = $this->newInstance();
        $channel = 'test_opt_slave_failover_sent_sub_' . uniqid();

        try {
            $client->multi(ValkeyGlide::PIPELINE);
            $client->rawcommand($channel, 'SUBSCRIBE', $channel);
            $client->exec();
            $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
            $this->assertStringContains('subscribed', (string) $client->getLastError());
        } finally {
            $client->close();
        }
    }

    public function testOptSlaveFailoverRejectedAfterRawSubscribe()
    {
        $client = $this->newInstance();
        $admin = $this->newInstance();
        $channel = 'test_opt_slave_failover_raw_sub_' . uniqid();

        try {
            // A SUBSCRIBE without a channel is rejected by the server and subscribes to nothing
            try {
                $client->rawcommand($channel, 'SUBSCRIBE');
            } catch (ValkeyGlideException $e) {
            }
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));

            // A raw SUBSCRIBE subscribes on the server even though the call reports false, and
            // recreating the client would drop that subscription
            try {
                $client->rawcommand($channel, 'SUBSCRIBE', $channel);
            } catch (ValkeyGlideException $e) {
            }
            $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
            $this->assertEquals(ValkeyGlideCluster::FAILOVER_NONE, $client->getOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER));

            // The call can return before the server registers the subscription
            $deadline = microtime(true) + 5;
            $numsub = $admin->rawcommand('allPrimaries', 'PUBSUB', 'NUMSUB', $channel);
            while ($numsub[1] == 0 && microtime(true) < $deadline) {
                usleep(10000);
                $numsub = $admin->rawcommand('allPrimaries', 'PUBSUB', 'NUMSUB', $channel);
            }
            $this->assertEquals([$channel, 1], $numsub);
        } finally {
            $client->close();
            $admin->close();
        }
    }

    public function testOptSlaveFailoverAfterReconstruct()
    {
        $client = $this->newInstance();
        $key = 'test_opt_slave_failover_reconstruct_' . uniqid();
        $reconstruct = fn () => $client->__construct(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_PRIMARY
        );

        try {
            // close() ends the WATCH, so the client constructed again can change the routing
            $this->assertTrue($client->watch($key));
            $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
            $client->close();
            $reconstruct();
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));

            // Likewise for a raw SUBSCRIBE, which otherwise blocks the change for good
            try {
                $client->rawcommand($key, 'SUBSCRIBE', $key);
            } catch (ValkeyGlideException $e) {
            }
            $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
            $client->close();
            $reconstruct();
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
        } finally {
            $client->close();
        }
    }

    public function testOptSlaveFailoverRejectedOnPersistentClient()
    {
        // Later requests reuse a persistent client expecting the routing it was created with. The
        // second pass reuses the client the first pass kept, which has no saved request.
        $client = null;
        try {
            for ($pass = 0; $pass < 2; $pass++) {
                $client = null; // keep the client for the next pass
                $client = new ValkeyGlideCluster(
                    addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
                    credentials: $this->getAuth(),
                    persistent: true,
                );
                $this->assertEquals(ValkeyGlideCluster::FAILOVER_NONE, $client->getOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER));
                $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_ERROR));
                $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
                $this->assertStringContains('persistent', $client->getLastError());
                $this->assertTrue($client->ping(['type' => 'primarySlotKey', 'key' => 'test']));
            }
        } finally {
            $client?->close();
        }
    }

    public function testOptSlaveFailoverRejectedOnPersistentAzClient()
    {
        // AZ affinity reports the nearest mode, but setting it would have to replace the routing
        $client = new ValkeyGlideCluster(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_AZ_AFFINITY,
            client_az: 'us-east-1a',
            persistent: true,
        );
        try {
            $this->assertEquals(ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES, $client->getOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER));
            $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
            $this->assertStringContains('persistent', $client->getLastError());
        } finally {
            $client->close();
        }
    }

    public function testOptSlaveFailoverUsesUpdatedPassword()
    {
        // A user that accepts only the new password once updateConnectionPassword() has run, so a
        // client recreated with the constructor's password would fail to authenticate
        $user = 'failover_test_' . uniqid();
        $this->valkey_glide->rawcommand('allNodes', 'ACL', 'SETUSER', $user, 'on', '>old_password', '~*', '&*', '+@all');
        $client = null;

        try {
            $client = new ValkeyGlideCluster(
                addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
                credentials: ['username' => $user, 'password' => 'old_password'],
            );
            $this->assertEquals('OK', $client->updateConnectionPassword('new_password', false));
            $this->valkey_glide->rawcommand('allNodes', 'ACL', 'SETUSER', $user, 'resetpass', '>new_password');

            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
            $this->assertTrue($client->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        } finally {
            $client?->close();
            $this->valkey_glide->rawcommand('allNodes', 'ACL', 'DELUSER', $user);
        }
    }

    public function testOptSlaveFailoverUsesPasswordFromFailedImmediateAuth()
    {
        // updateConnectionPassword() with immediate auth stores the password in the core before it
        // authenticates, so a recreated client must use it even though that authentication failed
        $user = 'failover_test_' . uniqid();
        $this->valkey_glide->rawcommand('allNodes', 'ACL', 'SETUSER', $user, 'on', '>old_password', '~*', '&*', '+@all');
        $client = null;

        try {
            $client = new ValkeyGlideCluster(
                addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
                credentials: ['username' => $user, 'password' => 'old_password'],
            );
            try {
                $client->updateConnectionPassword('new_password', true);
                $this->fail('Immediate auth with a password the server does not accept yet must fail');
            } catch (ValkeyGlideException $e) {
            }
            $this->valkey_glide->rawcommand('allNodes', 'ACL', 'SETUSER', $user, 'resetpass', '>new_password');

            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
            $this->assertTrue($client->ping(['type' => 'primarySlotKey', 'key' => 'test']));
        } finally {
            $client?->close();
            $this->valkey_glide->rawcommand('allNodes', 'ACL', 'DELUSER', $user);
        }
    }

    public function testOptSlaveFailoverReplacesAzAffinity()
    {
        $client = new ValkeyGlideCluster(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            credentials: $this->getAuth(),
            read_from: ValkeyGlide::READ_FROM_AZ_AFFINITY,
            client_az: 'us-east-1a'
        );

        try {
            // AZ affinity reports the nearest mode, and setting that mode still replaces it
            $this->assertEquals(ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES, $client->getOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER));
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE_SLAVES));
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));
            $key = 'test_opt_slave_failover_az_' . uniqid();
            $client->set($key, 'value');
            $this->assertEquals(['master' => 20, 'slave' => 0], $this->readCallsByRole($client, $key));
            $client->del($key);
        } finally {
            $client->close();
        }
    }

    public function testOptSlaveFailoverKeepsSelectedDatabase()
    {
        if (version_compare($this->version, '9.0.0') < 0) {
            $this->markTestSkipped('Multi-database operations in cluster mode require Valkey 9.0.0+');
        }

        $client = $this->newInstance();
        $key    = 'test_opt_slave_failover_db_' . uniqid();

        try {
            $this->assertTrue($client->select(2));
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE));

            // The recreated client writes to the selected database, not the constructor's
            $this->assertTrue($client->set($key, 'db2'));
            $this->assertFalse($this->valkey_glide->get($key));
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));
            $this->assertEquals('db2', $client->get($key));
        } finally {
            $client->del($key);
            $client->close();
        }
    }

    public function testOptSlaveFailoverKeepsRawConnectionState()
    {
        // AUTH, CLIENT SETNAME, HELLO and RESET are kept by the core for its reconnects, so the
        // recreated client must start with the user and name they set, not the constructor's
        $user   = 'failover_state_' . uniqid();
        $key    = 'test_opt_slave_failover_state_' . uniqid();
        $client = null;
        $default_password_set = false;
        $this->valkey_glide->rawcommand('allNodes', 'ACL', 'SETUSER', $user, 'on', '>state_password', '~*', '&*', '+@all');

        try {
            $client = $this->newInstance();
            $this->assertTrue($client->rawcommand('allNodes', 'AUTH', $user, 'state_password'));
            $this->assertTrue($client->rawcommand('allNodes', 'client', 'setname', 'raw_name'));
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE));
            $this->assertEquals($user, $client->rawcommand($key, 'ACL', 'WHOAMI'));
            $this->assertEquals('raw_name', $client->rawcommand($key, 'CLIENT', 'GETNAME'));

            $this->assertIsArray($client->rawcommand('allNodes', 'HELLO', '3', 'SETNAME', 'hello_name'));
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));
            $this->assertEquals('hello_name', $client->rawcommand($key, 'CLIENT', 'GETNAME'));
            $this->assertEquals($user, $client->rawcommand($key, 'ACL', 'WHOAMI'));

            // RESET drops the name; the core keeps the credentials
            $this->assertTrue($client->reset());
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE));
            $this->assertFalse($client->rawcommand($key, 'CLIENT', 'GETNAME'));
            $this->assertEquals($user, $client->rawcommand($key, 'ACL', 'WHOAMI'));

            // AUTH with only a password switches to the default user. The default user has no
            // password on the test servers, and AUTH needs one, so add it for this check. With
            // --auth it has one already, and the restore below would remove it: skip the check
            if (!$this->getAuth()) {
                $this->valkey_glide->rawcommand('allNodes', 'ACL', 'SETUSER', 'default', '>default_password');
                $default_password_set = true;
                $this->assertTrue($client->rawcommand('allNodes', 'AUTH', 'default_password'));
                $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_NONE));
                $this->assertEquals('default', $client->rawcommand($key, 'ACL', 'WHOAMI'));
            }
        } finally {
            $client?->close();
            if ($default_password_set) {
                $this->valkey_glide->rawcommand('allNodes', 'ACL', 'SETUSER', 'default', 'nopass');
            }
            $this->valkey_glide->rawcommand('allNodes', 'ACL', 'DELUSER', $user);
        }
    }

    public function testOptSlaveFailoverKeepsRawSelectedDatabase()
    {
        if (version_compare($this->version, '9.0.0') < 0) {
            $this->markTestSkipped('Multi-database operations in cluster mode require Valkey 9.0.0+');
        }

        $client = $this->newInstance();
        $key    = 'test_opt_slave_failover_raw_db_' . uniqid();

        try {
            $this->assertTrue($client->rawcommand('allPrimaries', 'select', 3));
            $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE));

            $this->assertTrue($client->set($key, 'db3'));
            $this->assertFalse($this->valkey_glide->get($key));
            $this->assertTrue($client->select(3));
            $this->assertEquals('db3', $client->get($key));
        } finally {
            $client->del($key);
            $client->close();
        }
    }

    // ==================== Compression Tests for Supported Commands ====================

    /**
     * Shared compression-enabled cluster client for compression tests
     */
    private ?ValkeyGlideCluster $compressedClusterClient = null;

    /**
     * Get or create the shared compression-enabled cluster client
     */
    private function getCompressedClusterClient(): ValkeyGlideCluster
    {
        if ($this->compressedClusterClient === null) {
            $addresses = [['host' => 'localhost', 'port' => 7001]];
            $this->compressedClusterClient = new ValkeyGlideCluster(
                addresses: $addresses,
                compression: [
                    'enabled' => true,
                    'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                    'min_compression_size' => 64
                ]
            );
        }
        return $this->compressedClusterClient;
    }

    public function testCompressionClusterMsetMget()
    {
        $client = $this->getCompressedClusterClient();
        $data = str_repeat('compressible_data_', 100);
        // Use hash tags to ensure keys are on the same slot
        $key1 = '{compression_mset}_1_' . uniqid();
        $key2 = '{compression_mset}_2_' . uniqid();
        $key3 = '{compression_mset}_3_' . uniqid();

        try {
            $stats_before = $client->getStatistics();

            // MSET with large values
            $result = $client->mset([
                $key1 => $data . '_1',
                $key2 => $data . '_2',
                $key3 => $data . '_3'
            ]);
            $this->assertTrue($result);

            $stats_after = $client->getStatistics();
            $compressed = $stats_after['total_values_compressed'] - $stats_before['total_values_compressed'];
            $this->assertEquals(3, $compressed, 'All 3 values should be compressed');

            // MGET should decompress correctly
            $values = $client->mget([$key1, $key2, $key3]);
            $this->assertEquals($data . '_1', $values[0]);
            $this->assertEquals($data . '_2', $values[1]);
            $this->assertEquals($data . '_3', $values[2]);
        } finally {
            $client->del($key1, $key2, $key3);
        }
    }

    public function testCompressionClusterMsetnx()
    {
        $client = $this->getCompressedClusterClient();
        $data = str_repeat('msetnx_data_', 100);
        // Use hash tags to ensure keys are on the same slot
        $key1 = '{compression_msetnx}_1_' . uniqid();
        $key2 = '{compression_msetnx}_2_' . uniqid();

        try {
            $stats_before = $client->getStatistics();

            // MSETNX with large values (keys don't exist)
            $result = $client->msetnx([
                $key1 => $data . '_1',
                $key2 => $data . '_2'
            ]);
            $this->assertTrue($result);

            $stats_after = $client->getStatistics();
            $compressed = $stats_after['total_values_compressed'] - $stats_before['total_values_compressed'];
            $this->assertEquals(2, $compressed, 'Both values should be compressed');

            // Verify values
            $this->assertEquals($data . '_1', $client->get($key1));
            $this->assertEquals($data . '_2', $client->get($key2));
        } finally {
            $client->del($key1, $key2);
        }
    }

    public function testCompressionClusterGetex()
    {
        $client = $this->getCompressedClusterClient();
        $data = str_repeat('getex_data_', 100);
        $key = 'compression_cluster_getex_' . uniqid();

        try {
            $stats_before = $client->getStatistics();

            // Set compressed value
            $client->set($key, $data);

            $stats_after_set = $client->getStatistics();
            $this->assertGT(
                $stats_before['total_values_compressed'],
                $stats_after_set['total_values_compressed']
            );

            // GETEX with EX option
            $result = $client->getex($key, ['EX' => 100]);
            $this->assertEquals($data, $result);
            $this->assertBetween($client->ttl($key), 95, 100);

            // GETEX with PERSIST option
            $result = $client->getex($key, ['PERSIST' => true]);
            $this->assertEquals($data, $result);
            $this->assertEquals(-1, $client->ttl($key));
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionClusterGetdel()
    {
        $client = $this->getCompressedClusterClient();
        $data = str_repeat('getdel_data_', 100);
        $key = 'compression_cluster_getdel_' . uniqid();

        try {
            $stats_before = $client->getStatistics();

            // Set compressed value
            $client->set($key, $data);

            $stats_after = $client->getStatistics();
            $this->assertGT(
                $stats_before['total_values_compressed'],
                $stats_after['total_values_compressed']
            );

            // GETDEL should return decompressed value and delete key
            $result = $client->getdel($key);
            $this->assertEquals($data, $result);

            // Key should be deleted
            $this->assertFalse($client->get($key));
            $this->assertEquals(0, $client->exists($key));
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionClusterSetexViaRawCommand()
    {
        $client = $this->getCompressedClusterClient();
        $data = str_repeat('setex_data_', 100);
        $key = 'compression_cluster_setex_raw_' . uniqid();

        try {
            $stats_before = $client->getStatistics();

            // SETEX via rawCommand
            $result = $client->rawCommand($key, 'SETEX', $key, '10', $data);
            $this->assertTrue($result);

            $stats_after = $client->getStatistics();
            $this->assertGT(
                $stats_before['total_values_compressed'],
                $stats_after['total_values_compressed']
            );

            // Verify value and TTL
            $this->assertEquals($data, $client->get($key));
            $this->assertBetween($client->ttl($key), 5, 10);
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionClusterPsetexViaRawCommand()
    {
        $client = $this->getCompressedClusterClient();
        $data = str_repeat('psetex_data_', 100);
        $key = 'compression_cluster_psetex_raw_' . uniqid();

        try {
            $stats_before = $client->getStatistics();

            // PSETEX via rawCommand
            $result = $client->rawCommand($key, 'PSETEX', $key, '10000', $data);
            $this->assertTrue($result);

            $stats_after = $client->getStatistics();
            $this->assertGT(
                $stats_before['total_values_compressed'],
                $stats_after['total_values_compressed']
            );

            // Verify value and TTL
            $this->assertEquals($data, $client->get($key));
            $this->assertBetween($client->pttl($key), 5000, 10000);
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionClusterSetnxViaRawCommand()
    {
        $client = $this->getCompressedClusterClient();
        $data = str_repeat('setnx_data_', 100);
        $key = 'compression_cluster_setnx_raw_' . uniqid();

        try {
            $stats_before = $client->getStatistics();

            // SETNX via rawCommand (key doesn't exist)
            $result = $client->rawCommand($key, 'SETNX', $key, $data);
            $this->assertEquals(1, $result);

            $stats_after = $client->getStatistics();
            $this->assertGT(
                $stats_before['total_values_compressed'],
                $stats_after['total_values_compressed']
            );

            // Verify value
            $this->assertEquals($data, $client->get($key));

            // SETNX should fail if key exists
            $result = $client->rawCommand($key, 'SETNX', $key, 'new_value');
            $this->assertEquals(0, $result);

            // Original value unchanged
            $this->assertEquals($data, $client->get($key));
        } finally {
            $client->del($key);
        }
    }

    // ==================== Compression Tests for Blocked/Incompatible Commands ====================
    // These commands return false when compression is enabled

    public function testCompressionClusterBlockedAppend()
    {
        $client = $this->getCompressedClusterClient();
        $data = str_repeat('append_data_', 100);
        $key = 'compression_cluster_blocked_append_' . uniqid();

        try {
            $client->set($key, $data);
            $result = $client->append($key, ' suffix');
            $this->assertFalse($result, 'APPEND should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionClusterBlockedSetIfEq()
    {
        if (!$this->is_valkey || !$this->minVersionCheck('8.1.0')) {
            $this->markTestSkipped('SET IFEQ requires Valkey 8.1.0+ (current: ' . $this->version . ')');
        }

        $client = $this->getCompressedClusterClient();
        // Keep the value below the compression threshold so a regression that removes the
        // compression guard would make IFEQ match and overwrite the key.
        $data = 'setifeq_data';
        $key = 'compression_cluster_blocked_setifeq_' . uniqid();

        try {
            $client->set($key, $data);
            $this->assertTrue($client->clearLastError());

            $result = $client->set($key, 'new_value', ['IFEQ' => $data]);

            $this->assertFalse($result, 'SET IFEQ should return false when compression is enabled');
            $this->assertStringContains('incompatible with compression', (string) $client->getLastError());
            $this->assertEquals($data, $client->get($key), 'SET IFEQ should not modify the key when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionClusterBlockedSetIfNe()
    {
        if (!$this->is_valkey || !$this->minVersionCheck('9.2.0')) {
            $this->markTestSkipped('SET IFNE requires Valkey 9.2.0+ (current: ' . $this->version . ')');
        }

        $client = $this->getCompressedClusterClient();

        // Compare against a different value, so a regression that removes the compression guard
        // would make IFNE match and overwrite the key.
        $data = 'setifne_data';
        $key = 'compression_cluster_blocked_setifne_' . uniqid();

        try {
            $client->set($key, $data);
            $this->assertTrue($client->clearLastError());

            $result = $client->set($key, 'new_value', ['IFNE' => 'other_value']);

            $this->assertFalse($result, 'SET IFNE should return false when compression is enabled');
            $this->assertStringContains('incompatible with compression', (string) $client->getLastError());
            $this->assertEquals($data, $client->get($key), 'SET IFNE should not modify the key when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionClusterBlockedGetrange()
    {
        $client = $this->getCompressedClusterClient();
        $data = str_repeat('getrange_data_', 100);
        $key = 'compression_cluster_blocked_getrange_' . uniqid();

        try {
            $client->set($key, $data);
            $result = $client->getRange($key, 0, 10);
            $this->assertFalse($result, 'GETRANGE should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionClusterBlockedSetrange()
    {
        $client = $this->getCompressedClusterClient();
        $data = str_repeat('setrange_data_', 100);
        $key = 'compression_cluster_blocked_setrange_' . uniqid();

        try {
            $client->set($key, $data);
            $result = $client->setRange($key, 0, 'replaced');
            $this->assertFalse($result, 'SETRANGE should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionClusterBlockedStrlen()
    {
        $client = $this->getCompressedClusterClient();
        $data = str_repeat('strlen_data_', 100);
        $key = 'compression_cluster_blocked_strlen_' . uniqid();

        try {
            $client->set($key, $data);
            $result = $client->strlen($key);
            $this->assertFalse($result, 'STRLEN should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionClusterBlockedIncr()
    {
        $client = $this->getCompressedClusterClient();
        $key = 'compression_cluster_blocked_incr_' . uniqid();

        try {
            $client->set($key, '100');
            $result = $client->incr($key);
            $this->assertFalse($result, 'INCR should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionClusterBlockedIncrby()
    {
        $client = $this->getCompressedClusterClient();
        $key = 'compression_cluster_blocked_incrby_' . uniqid();

        try {
            $client->set($key, '100');
            $result = $client->incrBy($key, 10);
            $this->assertFalse($result, 'INCRBY should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionClusterBlockedIncrbyfloat()
    {
        $client = $this->getCompressedClusterClient();
        $key = 'compression_cluster_blocked_incrbyfloat_' . uniqid();

        try {
            $client->set($key, '100.5');
            $result = $client->incrByFloat($key, 1.5);
            $this->assertFalse($result, 'INCRBYFLOAT should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionClusterBlockedDecr()
    {
        $client = $this->getCompressedClusterClient();
        $key = 'compression_cluster_blocked_decr_' . uniqid();

        try {
            $client->set($key, '100');
            $result = $client->decr($key);
            $this->assertFalse($result, 'DECR should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionClusterBlockedDecrby()
    {
        $client = $this->getCompressedClusterClient();
        $key = 'compression_cluster_blocked_decrby_' . uniqid();

        try {
            $client->set($key, '100');
            $result = $client->decrBy($key, 10);
            $this->assertFalse($result, 'DECRBY should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionClusterBlockedGetbit()
    {
        $client = $this->getCompressedClusterClient();
        $key = 'compression_cluster_blocked_getbit_' . uniqid();

        try {
            $client->set($key, 'hello');
            $result = $client->getBit($key, 0);
            $this->assertFalse($result, 'GETBIT should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionClusterBlockedSetbit()
    {
        $client = $this->getCompressedClusterClient();
        $key = 'compression_cluster_blocked_setbit_' . uniqid();

        try {
            $client->set($key, 'hello');
            $result = $client->setBit($key, 7, 1);
            $this->assertFalse($result, 'SETBIT should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionClusterBlockedBitcount()
    {
        $client = $this->getCompressedClusterClient();
        $key = 'compression_cluster_blocked_bitcount_' . uniqid();

        try {
            $client->set($key, 'hello');
            $result = $client->bitCount($key);
            $this->assertFalse($result, 'BITCOUNT should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    // ==================== Blocked Commands via rawCommand ====================

    public function testCompressionClusterBlockedIncrViaRawCommand()
    {
        $client = $this->getCompressedClusterClient();
        $key = 'compression_cluster_blocked_incr_raw_' . uniqid();

        try {
            $client->set($key, '100');
            $result = $client->rawCommand($key, 'INCR', $key);
            $this->assertFalse($result, 'INCR via rawCommand should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionClusterBlockedAppendViaRawCommand()
    {
        $client = $this->getCompressedClusterClient();
        $data = str_repeat('append_raw_', 100);
        $key = 'compression_cluster_blocked_append_raw_' . uniqid();

        try {
            $client->set($key, $data);
            $result = $client->rawCommand($key, 'APPEND', $key, ' suffix');
            $this->assertFalse($result, 'APPEND via rawCommand should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionClusterBlockedStrlenViaRawCommand()
    {
        $client = $this->getCompressedClusterClient();
        $data = str_repeat('strlen_raw_', 100);
        $key = 'compression_cluster_blocked_strlen_raw_' . uniqid();

        try {
            $client->set($key, $data);
            $result = $client->rawCommand($key, 'STRLEN', $key);
            $this->assertFalse($result, 'STRLEN via rawCommand should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    // ==================== max_decompressed_size Tests ====================

    /**
     * Test that max_decompressed_size parameter is accepted in cluster compression config
     */
    public function testCompressionClusterMaxDecompressedSizeConfig()
    {
        $client = new ValkeyGlideCluster(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: false,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlideCluster::COMPRESSION_BACKEND_ZSTD,
                'min_compression_size' => 64,
                'max_decompressed_size' => 1024 * 1024 // 1MB
            ]
        );

        $key = 'compression_cluster_max_size_config_' . uniqid();
        $value = str_repeat('A', 100);

        try {
            $this->assertTrue($client->set($key, $value));
            $this->assertEquals($value, $client->get($key));
        } finally {
            $client->del($key);
            $client->close();
        }
    }

    /**
     * Test that max_decompressed_size works with LZ4 backend in cluster mode
     */
    public function testCompressionClusterMaxDecompressedSizeLZ4()
    {
        $client = new ValkeyGlideCluster(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: false,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlideCluster::COMPRESSION_BACKEND_LZ4,
                'min_compression_size' => 64,
                'max_decompressed_size' => 10 * 1024 * 1024 // 10MB
            ]
        );

        $key = 'compression_cluster_max_size_lz4_' . uniqid();
        $value = str_repeat('B', 200);

        try {
            $this->assertTrue($client->set($key, $value));
            $this->assertEquals($value, $client->get($key));
        } finally {
            $client->del($key);
            $client->close();
        }
    }

    /**
     * Test that max_decompressed_size defaults work in cluster mode
     */
    public function testCompressionClusterMaxDecompressedSizeDefault()
    {
        $client = new ValkeyGlideCluster(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: false,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlideCluster::COMPRESSION_BACKEND_ZSTD,
                'min_compression_size' => 64
                // max_decompressed_size not specified - uses default
            ]
        );

        $key = 'compression_cluster_max_size_default_' . uniqid();
        $value = str_repeat('C', 150);

        try {
            $this->assertTrue($client->set($key, $value));
            $this->assertEquals($value, $client->get($key));
        } finally {
            $client->del($key);
            $client->close();
        }
    }

    /**
     * Test max_decompressed_size with large value in cluster mode
     */
    public function testCompressionClusterMaxDecompressedSizeLargeValue()
    {
        $client = new ValkeyGlideCluster(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: false,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlideCluster::COMPRESSION_BACKEND_ZSTD,
                'min_compression_size' => 64,
                'max_decompressed_size' => 5 * 1024 * 1024 // 5MB limit
            ]
        );

        $key = 'compression_cluster_max_size_large_' . uniqid();
        // Create a 1MB value (well within 5MB limit)
        $value = str_repeat('D', 1024 * 1024);

        try {
            $this->assertTrue($client->set($key, $value));
            $retrieved = $client->get($key);
            $this->assertEquals(strlen($value), strlen($retrieved));
            $this->assertEquals($value, $retrieved);
        } finally {
            $client->del($key);
            $client->close();
        }
    }

    /* A cluster client with a 150 ms request timeout. Periodic topology checks are off, so no
     * background request reaches the stopped primaries. */
    private function newClusterClientWithShortTimeout(): ValkeyGlideCluster
    {
        return new ValkeyGlideCluster(
            addresses: $this->getClusterAddresses(),
            use_tls: (bool) ($this->getTLS() ?? false),
            credentials: $this->getAuth(),
            request_timeout: 150,
            advanced_config: ['connection_timeout' => self::CONNECTION_TIMEOUT_MS],
            periodic_checks: ValkeyGlideCluster::PERIODIC_CHECK_DISABLED,
        );
    }

    /* The primaries' process ids, to stop them so requests time out; skips the test unless they
     * run on this host */
    private function stoppablePrimaries(): array
    {
        return $this->requireLocalServers($this->localPrimaryPids(), 'the cluster primaries');
    }

    public function testThrowOnIoErrorOption()
    {
        $client = $this->newClusterInstance();
        $this->assertEquals(100, ValkeyGlideCluster::OPT_THROW_ON_IO_ERROR);
        $this->assertFalse($client->getOption(ValkeyGlideCluster::OPT_THROW_ON_IO_ERROR));
        $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_THROW_ON_IO_ERROR, true));
        $this->assertTrue($client->getOption(ValkeyGlideCluster::OPT_THROW_ON_IO_ERROR));
        $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_THROW_ON_IO_ERROR, false));
        $this->assertFalse($client->getOption(ValkeyGlideCluster::OPT_THROW_ON_IO_ERROR));
        $client->close();
    }

    /* By default a timed-out request returns false and sets the last error (#523) */
    public function testIoErrorReturnsFalseByDefault()
    {
        $pids = $this->stoppablePrimaries();
        $route = ['type' => 'primarySlotKey', 'key' => '{io_error}'];
        $client = $this->newClusterClientWithShortTimeout();
        try {
            /* A stopped primary can't reply, so the request times out after 150 ms */
            $this->whileStopped($pids, function () use ($client, $route) {
                $this->assertFalse($client->rawcommand($route, 'PING'));
                $this->assertStringContains('timed out', $client->getLastError());
            });
        } finally {
            $client->close();
        }
    }

    /* With OPT_THROW_ON_IO_ERROR a timed-out request throws; server errors still return false */
    public function testThrowOnIoErrorThrowsOnTimeout()
    {
        $key = '{io_error}' . uniqid();
        $list = $key . ':list';
        $route = ['type' => 'primarySlotKey', 'key' => $key];
        $pids = $this->stoppablePrimaries();
        $client = $this->newClusterClientWithShortTimeout();
        $client->setOption(ValkeyGlideCluster::OPT_THROW_ON_IO_ERROR, true);
        try {
            $this->whileStopped($pids, function () use ($client, $route, $key) {
                $this->assertThrowsTimeout(fn () => $client->rawcommand($route, 'PING'));
                $this->assertStringContains('timed out', $client->getLastError());
                $this->assertThrowsTimeout(fn () => $client->set($key, 'while stopped'));
                $this->assertThrowsTimeout(fn () => $client->multi()->set($key, 'v')->get($key)->exec());
                /* A later call that sends no request does not throw for the earlier timeout */
                $this->assertIsArray($client->getStatistics());
            });
            $client->close();

            /* A server error reply is not an I/O error */
            $other = $this->newClusterInstance();
            $other->setOption(ValkeyGlideCluster::OPT_THROW_ON_IO_ERROR, true);
            try {
                $this->assertTrue($other->set($key, 'after'));
                $this->assertEquals('after', $other->get($key));
                $this->assertEquals(1, $other->rPush($list, 'a'));
                $this->assertFalse($other->get($list));
                $this->assertStringContains('WRONGTYPE', $other->getLastError());
            } finally {
                $other->close();
            }
        } finally {
            $client->close();
            $this->valkey_glide->del($key, $list);
        }
    }

    /*
     * spublish(), pubsub() and fcall() throw their own exception on any failure, whatever
     * OPT_THROW_ON_IO_ERROR says. With the option on, a timeout gives that exception the
     * Timeout error type (2) as its code; with the option off, and for other failures, the
     * code stays 0.
     */
    public function testThrowOnIoErrorSetsCodeOnCommandsThatThrow()
    {
        $key = '{io_error}' . uniqid();
        $channel = $key . ':channel';
        $pids = $this->stoppablePrimaries();
        $client = $this->newClusterClientWithShortTimeout();
        $client->setOption(ValkeyGlideCluster::OPT_THROW_ON_IO_ERROR, true);
        try {
            $this->whileStopped($pids, function () use ($client, $channel, $key) {
                $this->assertThrowsTimeout(fn () => $client->spublish($channel, 'message'));
                $this->assertThrowsTimeout(fn () => $client->pubsub('shardnumsub', [$channel]));
                $this->assertThrowsTimeout(fn () => $client->fcall('io_error_no_such_function', [$key]));
            });

            $client->setOption(ValkeyGlideCluster::OPT_THROW_ON_IO_ERROR, false);
            $this->whileStopped($pids, function () use ($client, $channel) {
                $this->assertThrowsWithCode(fn () => $client->spublish($channel, 'message'), 0, 'timed out');
            });
            $client->close();

            /* With the option on, failures that record no I/O error keep code 0 */
            $other = $this->newClusterInstance();
            $other->setOption(ValkeyGlideCluster::OPT_THROW_ON_IO_ERROR, true);
            try {
                $this->assertEquals(0, $other->spublish($channel, 'message'));
                $this->assertThrowsWithCode(
                    fn () => $other->fcall('io_error_no_such_function', [$key]),
                    0,
                    'Function not found'
                );
                $this->assertThrowsWithCode(
                    fn () => $other->pubsub('io_error_no_such_subcommand'),
                    0,
                    'Invalid PUBSUB subcommand'
                );
            } finally {
                $other->close();
            }
        } finally {
            $client->close();
        }
    }

    /*
     * With OPT_THROW_ON_IO_ERROR, a command on a closed client throws instead of returning false
     * like a cache miss (#523)
     */
    public function testCommandOnClosedClientThrows()
    {
        $key = '{closed_client}' . uniqid();
        $client = $this->newClusterInstance();
        $client->setOption(ValkeyGlideCluster::OPT_THROW_ON_IO_ERROR, true);
        $this->assertTrue($client->set($key, 'before'));
        $this->assertTrue($client->close());

        $commands = [
            'get' => fn () => $client->get($key),
            'set' => fn () => $client->set($key, 'after'),
            'multi' => fn () => $client->multi(),
            'rawcommand' => fn () => $client->rawcommand($key, 'GET', $key),
            'hScan' => function () use ($client, $key) {
                $it = null;
                return $client->hScan($key, $it);
            },
            'publish' => fn () => $client->publish('closed_client_channel', 'message'),
        ];
        foreach ($commands as $name => $command) {
            $this->assertThrowsGlideException('Client is closed', $command, $name);
        }

        /* These do not use the client */
        $this->assertTrue($client->close());
        $this->assertNull($client->getLastError());
        $this->assertTrue($client->clearLastError());
        $this->assertFalse($client->getOption(ValkeyGlide::OPT_REPLY_LITERAL));
        $this->assertTrue($client->setOption(ValkeyGlide::OPT_PREFIX, 'closed:'));
        $this->assertEquals('closed:k', $client->_prefix('k'));
        $this->assertTrue($client->setOption(ValkeyGlide::OPT_PREFIX, ''));
        $this->assertIsArray($client->getStatistics());

        /* Constructing the object again makes it usable; the refused set wrote nothing */
        $client->__construct(
            addresses: $this->getClusterAddresses(),
            use_tls: (bool) ($this->getTLS() ?? false),
            credentials: $this->getAuth(),
            advanced_config: ['connection_timeout' => self::CONNECTION_TIMEOUT_MS],
        );
        $this->assertEquals('before', $client->get($key));
        $this->assertEquals(1, $client->del($key));
        $client->close();
    }

    /* An object whose constructor never connected throws "Client is not connected" */
    public function testCommandBeforeConnectThrows()
    {
        $client = new class () extends ValkeyGlideCluster {
            public function __construct()
            {
                /* Does not call parent::__construct(), so there is no client */
            }
        };
        $client->setOption(ValkeyGlideCluster::OPT_THROW_ON_IO_ERROR, true);
        $this->assertThrowsGlideException('Client is not connected', fn () => $client->get('key'));
        $this->assertThrowsGlideException('Client is not connected', fn () => $client->ping('allPrimaries'));
        $this->assertNull($client->getLastError());
        $this->assertIsArray($client->getStatistics());
    }

    /*
     * Without OPT_THROW_ON_IO_ERROR, a command on a closed or never-connected client returns false
     * as before and raises E_DEPRECATED: a later major release throws.
     * TODO(#574): remove the *DeprecatedByDefault tests in 2.0.
     */
    public function testCommandOnClosedClientDeprecatedByDefault()
    {
        $key = '{closed_default}' . uniqid();
        $client = $this->newClusterInstance();
        $this->assertFalse($client->getOption(ValkeyGlideCluster::OPT_THROW_ON_IO_ERROR));
        $this->assertTrue($client->set($key, 'before'));
        $this->assertTrue($client->close());

        [$result, $msgs] = $this->callCollectingDeprecations(fn () => $client->set($key, 'after'));
        $this->assertFalse($result);
        $this->assertCount(1, $msgs);
        $this->assertStringContains('Client is closed: calling a command on it is deprecated', $msgs[0]);

        [$result, $msgs] = $this->callCollectingDeprecations(fn () => $client->ping('allPrimaries'));
        $this->assertFalse($result);
        $this->assertCount(1, $msgs);

        $unconnected = new class () extends ValkeyGlideCluster {
            public function __construct()
            {
                /* Does not call parent::__construct(), so there is no client */
            }
        };
        [$result, $msgs] = $this->callCollectingDeprecations(fn () => $unconnected->get($key));
        $this->assertFalse($result);
        $this->assertCount(1, $msgs);
        $this->assertStringContains('Client is not connected: calling a command on it is deprecated', $msgs[0]);

        /* The refused set wrote nothing */
        $client->__construct(
            addresses: $this->getClusterAddresses(),
            use_tls: (bool) ($this->getTLS() ?? false),
            credentials: $this->getAuth(),
            advanced_config: ['connection_timeout' => self::CONNECTION_TIMEOUT_MS],
        );
        $this->assertEquals('before', $client->get($key));
        $this->assertEquals(1, $client->del($key));
        $client->close();
    }

    /* A destructor that closes its client and then uses it gets false, not an exception */
    public function testDestructorUsingClosedClientDeprecatedByDefault()
    {
        $state = new stdClass();
        $state->result = null;
        $owner = new class ($this->newClusterInstance(), $state) {
            public function __construct(private ValkeyGlideCluster $client, private stdClass $state)
            {
            }

            public function __destruct()
            {
                $this->client->close();
                $this->state->result = $this->client->del('{closed_default}destructor');
            }
        };
        [, $msgs] = $this->callCollectingDeprecations(function () use (&$owner) {
            $owner = null;
        });
        $this->assertFalse($state->result);
        $this->assertCount(1, $msgs);
        $this->assertStringContains('Client is closed: calling a command on it is deprecated', $msgs[0]);
    }

    /*
     * Methods that already threw without a client keep their own exception by default and get no
     * notice; with OPT_THROW_ON_IO_ERROR they throw "Client is closed" like the other commands.
     * TODO(#574): only the option-on half stays in 2.0.
     */
    public function testMethodsThatThrowOnClosedClientKeepTheirExceptionByDefault()
    {
        $client = $this->newClusterInstance();
        $this->assertTrue($client->close());

        $calls = [
            'updateConnectionPassword' => [fn () => $client->updateConnectionPassword('password'),
                'Invalid client object or client connection handle is NULL'],
            'clearConnectionPassword' => [fn () => $client->clearConnectionPassword(),
                'Invalid client object or client connection handle is NULL'],
            'getCacheHitRate' => [fn () => $client->getCacheHitRate(),
                'Invalid client object or client connection handle is NULL'],
            'publish' => [fn () => $client->publish('closed_client_channel', 'message'), 'Client not connected'],
            'spublish' => [fn () => $client->spublish('closed_client_channel', 'message'), 'Client not connected'],
        ];
        foreach ($calls as $name => [$call, $message]) {
            [$e, $msgs] = $this->callCollectingDeprecations(function () use ($call) {
                try {
                    $call();
                    return null;
                } catch (Throwable $e) {
                    return $e;
                }
            });
            $this->assertTrue($e instanceof ValkeyGlideException, "$name must throw ValkeyGlideException");
            $this->assertEquals($message, $e?->getMessage());
            $this->assertCount(0, $msgs);
        }

        $client->setOption(ValkeyGlideCluster::OPT_THROW_ON_IO_ERROR, true);
        foreach ($calls as $name => [$call]) {
            $this->assertThrowsGlideException('Client is closed', $call, $name);
        }
    }
}
