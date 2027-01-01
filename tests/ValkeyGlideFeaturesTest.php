<?php

defined('VALKEY_GLIDE_PHP_TESTRUN') or die("Use TestValkeyGlide.php to run tests!\n");

require_once __DIR__ . "/ValkeyGlideBaseTest.php";
require_once __DIR__ . "/ClientInfoParsingTrait.php";

use ValkeyGlide\OpenTelemetry\OpenTelemetryConfig;
use ValkeyGlide\OpenTelemetry\TracesConfig;

/**
 * ValkeyGlide Features Test
 * Tests various constructor options and features for standalone ValkeyGlide client
 */
class ValkeyGlideFeaturesTest extends ValkeyGlideBaseTest
{
    use ClientInfoParsingTrait;

    public function __construct($host, $port, $auth, $tls)
    {
        parent::__construct($host, $port, $auth, $tls);
    }

    public function testBasicConstructor()
    {
        // Skip this test on TLS servers because we need to use optional parameters
        // such as use_tls and advanced_config.
        if (!$this->getTLS()) {
            // Test creating ValkeyGlide with basic configuration
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: [
                ['host' => $this->getHost(), 'port' => $this->getPort()]
            ]);

            // Verify the connection works with a simple ping
            $this->assertTrue($valkey_glide->ping());

            // Clean up
            $valkey_glide->close();
        }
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
        $info_str = $this->valkey_glide->rawcommand("CLIENT", "INFO");
        $this->assertIsString($info_str);
        $this->assertEquals("GlidePHP", $this->getClientInfoField($info_str, "lib-name"));
        $expected_version = phpversion('valkey_glide');
        $this->assertTrue(str_contains($info_str, "lib-ver=" . $expected_version));
    }

    public function testClientInfoTagAppendsToLibName()
    {
        $addresses = [['host' => $this->getHost(), 'port' => $this->getPort()]];
        $client = new ValkeyGlide();
        $connectParams = ['addresses' => $addresses, 'client_info_tag' => 'my-framework:1.0'];
        if ($this->getTLS()) {
            $connectParams['use_tls'] = true;
            $connectParams['advanced_config'] = ['tls_config' => ['use_insecure_tls' => true]];
        }
        $client->connect(...$connectParams);
        $info_str = $client->rawcommand("CLIENT", "INFO");
        $this->assertIsString($info_str);
        $this->assertEquals("GlidePHP(my-framework:1.0)", $this->getClientInfoField($info_str, "lib-name"));
        $client->close();
    }

    public function testLibNameOverride()
    {
        $addresses = [['host' => $this->getHost(), 'port' => $this->getPort()]];
        $client = new ValkeyGlide();
        $connectParams = ['addresses' => $addresses, 'lib_name' => 'custom-lib'];
        if ($this->getTLS()) {
            $connectParams['use_tls'] = true;
            $connectParams['advanced_config'] = ['tls_config' => ['use_insecure_tls' => true]];
        }
        $client->connect(...$connectParams);
        $info_str = $client->rawcommand("CLIENT", "INFO");
        $this->assertIsString($info_str);
        $this->assertEquals("custom-lib", $this->getClientInfoField($info_str, "lib-name"));
        $client->close();
    }

    public function testLibNameWithClientInfoTag()
    {
        $addresses = [['host' => $this->getHost(), 'port' => $this->getPort()]];
        $client = new ValkeyGlide();
        $connectParams = ['addresses' => $addresses, 'lib_name' => 'custom', 'client_info_tag' => 'tag:2.0'];
        if ($this->getTLS()) {
            $connectParams['use_tls'] = true;
            $connectParams['advanced_config'] = ['tls_config' => ['use_insecure_tls' => true]];
        }
        $client->connect(...$connectParams);
        $info_str = $client->rawcommand("CLIENT", "INFO");
        $this->assertIsString($info_str);
        $this->assertEquals("custom(tag:2.0)", $this->getClientInfoField($info_str, "lib-name"));
        $client->close();
    }

    public function testClientInfoTagWhitespaceRejected()
    {
        $client = new ValkeyGlide();
        try {
            $client->connect(addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]], client_info_tag: 'has space');
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains("client_info_tag must contain only printable ASCII characters from '!' through '~'", $e->getMessage());
        }
    }

    public function testLibNameNonPrintableRejected()
    {
        $client = new ValkeyGlide();
        try {
            $client->connect(addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]], lib_name: "bad\x7f");
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains("lib_name must contain only printable ASCII characters from '!' through '~'", $e->getMessage());
        }
    }

    public function testConstructorWithSingleAddress()
    {
        // Test constructor with single address in proper array format
        $addresses = [
            ['host' => $this->getHost(), 'port' => $this->getPort()]
        ];

        if (!$this->getTLS()) {
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses);
        } else {
            $advancedConfig = [
                'tls_config' => ['use_insecure_tls' => true]
            ];
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: true, advanced_config: $advancedConfig);
        }
        $this->assertTrue($valkey_glide->ping());
        $valkey_glide?->close();
    }

    public function testConstructorWithMultipleAddresses()
    {
        // Test constructor with multiple addresses for failover
        $addresses = [
            ['host' => '127.0.0.1', 'port' => 6379],
            ['host' => '127.0.0.1', 'port' => 6380],
            ['host' => 'localhost', 'port' => 6381]
        ];

        if (!$this->getTLS()) {
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses);
            $this->assertTrue($valkey_glide->ping());
            $valkey_glide->close();
        }
    }

    public function testConstructorWithTlsDisabled()
    {
        if (!$this->getTLS()) {
            // Test constructor with TLS explicitly disabled
            $addresses = [
                ['host' => $this->getHost(), 'port' => $this->getPort()]
            ];

            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: false); // use_tls = false
            $this->assertTrue($valkey_glide->ping());
            $valkey_glide->close();
        }
    }

    public function testConstructorWithTlsEnabled()
    {
        if ($this->getTLS()) {
            // Test with TLS explicitly enabled. Also enable 1 minute timeout for valgrind runs.
            $addresses = [
                ['host' => $this->getHost(), 'port' => $this->getPort()]
            ];

            $advancedConfig = [
                'tls_config' => ['use_insecure_tls' => true],
                'connection_timeout' => 60000,
            ];
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: true, advanced_config: $advancedConfig);
            $this->assertTrue($valkey_glide->ping());
            $valkey_glide->close();
        }
    }

    public function testConstructorWithCredentials()
    {
        // Test constructor with credentials (if auth is configured)
        $addresses = [
            ['host' => $this->getHost(), 'port' => $this->getPort()]
        ];

        $auth = $this->getAuth();
        if ($auth) {
            $credentials = null;
            if (is_array($auth) && count($auth) > 1) {
                $credentials = ['username' => $auth[0], 'password' => $auth[1]];
            } elseif (is_array($auth)) {
                $credentials = ['password' => $auth[0]];
            } else {
                $credentials = ['password' => $auth];
            }

            if (!$this->getTLS()) {
                $valkey_glide = new ValkeyGlide();
                $valkey_glide->connect(addresses: $addresses, use_tls: $this->getTLS(), credentials: $credentials);
            } else {
                $advancedConfig = [
                    'tls_config' => ['use_insecure_tls' => true]
                ];
                $valkey_glide = new ValkeyGlide();
                $valkey_glide->connect(addresses: $addresses, use_tls: true, credentials: $credentials, advanced_config: $advancedConfig);
            }
            $this->assertTrue($valkey_glide->ping());
            $valkey_glide->close();
        } else {
            // Test with null credentials when no auth is configured
            if (!$this->getTLS()) {
                $valkey_glide = new ValkeyGlide();
                $valkey_glide->connect(addresses: $addresses, use_tls: $this->getTLS(), credentials: null);
            } else {
                $advancedConfig = [
                    'tls_config' => ['use_insecure_tls' => true]
                ];
                $valkey_glide = new ValkeyGlide();
                $valkey_glide->connect(addresses: $addresses, use_tls: true, credentials: null, advanced_config: $advancedConfig);
            }
            $this->assertTrue($valkey_glide->ping());
            $valkey_glide->close();
        }
    }

    /**
     * Test connection with invalid credentials
     */
    public function testConstructorInvalidAuth()
    {
        // Test constructor with credentials (if auth is configured)
        $addresses = [
            ['host' => $this->getHost(), 'port' => $this->getPort()]
        ];

        // Try to connect with incorrect auth
        $valkey_glide = null;
        try {
            $credentials = ['username' => 'invalid_user', 'password' => 'invalid_password'];
            if (!$this->getTLS()) {
                $valkey_glide = new ValkeyGlide();
                $valkey_glide->connect(addresses: $addresses, use_tls: $this->getTLS(), credentials: $credentials);
            } else {
                $advancedConfig = [
                    'tls_config' => ['use_insecure_tls' => true]
                ];
                $valkey_glide = new ValkeyGlide();
                $valkey_glide->connect(addresses: $addresses, use_tls: true, credentials: $credentials, advanced_config: $advancedConfig);
            }
            $this->fail("Should throw an exception when running commands with invalid authentication");
        } catch (Exception $e) {
            $this->assertStringContains("WRONGPASS", $e->getMessage(), "Exception should indicate authentication failure");
        } finally {
            // Clean up
            $valkey_glide?->close();
        }
    }

    public function testConstructorWithReadFromPrimary()
    {
        // Test constructor with READ_FROM_PRIMARY strategy
        $addresses = [
            ['host' => '127.0.0.1', 'port' => 6379],
            ['host' => '127.0.0.1', 'port' => 6380],
            ['host' => 'localhost', 'port' => 6381]
        ];

        if (!$this->getTLS()) {
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: $this->getTLS(), read_from: ValkeyGlide::READ_FROM_PRIMARY);
            $this->assertTrue($valkey_glide->ping());
            $valkey_glide->close();
        }
    }

    public function testConstructorWithReadFromPreferReplica()
    {
        // Test constructor with READ_FROM_PREFER_REPLICA strategy
        $addresses = [
            ['host' => '127.0.0.1', 'port' => 6379],
            ['host' => '127.0.0.1', 'port' => 6380],
            ['host' => 'localhost', 'port' => 6381]
        ];

        if (!$this->getTLS()) {
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: $this->getTLS(), read_from: ValkeyGlide::READ_FROM_PREFER_REPLICA);
            $this->assertTrue($valkey_glide->ping());
            $valkey_glide->close();
        }
    }

    public function testConstructorWithRequestTimeout()
    {
        // Test constructor with request timeout in milliseconds
        $addresses = [
            ['host' => $this->getHost(), 'port' => $this->getPort()]
        ];

        if (!$this->getTLS()) {
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: $this->getTLS(), read_from: ValkeyGlide::READ_FROM_PRIMARY, request_timeout: 5000); // 5 seconds.
        } else {
            $advancedConfig = [
                'tls_config' => ['use_insecure_tls' => true]
            ];
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: true, read_from: ValkeyGlide::READ_FROM_PRIMARY, request_timeout: 5000, advanced_config: $advancedConfig);
        }
        $this->assertTrue($valkey_glide->ping());
        // Clean up
        $valkey_glide?->close();
    }

    public function testConstructorWithRequestTimeoutExceeded()
    {
        // Test constructor with request timeout in milliseconds
        $addresses = [
            ['host' => $this->getHost(), 'port' => $this->getPort()]
        ];

        if (!$this->getTLS()) {
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: $this->getTLS(), read_from: ValkeyGlide::READ_FROM_PRIMARY, request_timeout: 10); // 10 milliseconds.
        } else {
            $advancedConfig = [
                'tls_config' => ['use_insecure_tls' => true]
            ];
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: true, read_from: ValkeyGlide::READ_FROM_PRIMARY, request_timeout: 10, advanced_config: $advancedConfig);
        }
        $res = $valkey_glide->rawcommand("DEBUG", "SLEEP", "2");

        // Sleep the test runner so that the server can finish the sleep command.
        sleep(2);
        // Clean up
        $valkey_glide?->close();

        // Validate that the debug command failed.
        $this->assertFalse($res);
    }

    public function testConstructorWithReconnectStrategy()
    {
        // Test constructor with reconnection strategy
        $addresses = [
            ['host' => $this->getHost(), 'port' => $this->getPort()]
        ];

        $reconnectStrategy = [
            'num_of_retries' => 3,
            'factor' => 2,
            'exponent_base' => 2
        ];

        if (!$this->getTLS()) {
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: $this->getTLS(), read_from: ValkeyGlide::READ_FROM_PRIMARY, request_timeout: 5000, reconnect_strategy: $reconnectStrategy);
        } else {
            $advancedConfig = [
                'tls_config' => ['use_insecure_tls' => true]
            ];
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: true, reconnect_strategy: $reconnectStrategy, advanced_config: $advancedConfig);
        }
        $this->assertTrue($valkey_glide->ping());
        $valkey_glide->close();
    }

    public function testConstructorWithDatabaseId()
    {
        // Test constructor with specific database ID
        $addresses = [
            ['host' => $this->getHost(), 'port' => $this->getPort()]
        ];

        // Test with database 0 (default)
        if (!$this->getTLS()) {
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: $this->getTLS(), read_from: ValkeyGlide::READ_FROM_PRIMARY, database_id: 0);
        } else {
            $advancedConfig = [
                'tls_config' => ['use_insecure_tls' => true]
            ];
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: true, database_id: 0, advanced_config: $advancedConfig);
        }
        $this->assertTrue($valkey_glide->ping());
        $this->assertStringContains("db=0", $valkey_glide->client("info"));
        $valkey_glide->close();

        // Test with database 1
        if (!$this->getTLS()) {
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: $this->getTLS(), read_from: ValkeyGlide::READ_FROM_PRIMARY, database_id: 1);
        } else {
            $advancedConfig = [
                'tls_config' => ['use_insecure_tls' => true]
            ];
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: true, database_id: 1, advanced_config: $advancedConfig);
        }
        $this->assertTrue($valkey_glide->ping());
        $this->assertStringContains("db=1", $valkey_glide->client("info"));
        $valkey_glide->close();
    }

    public function testConstructorWithClientName()
    {
        // Test constructor with client name identifier
        $addresses = [
            ['host' => $this->getHost(), 'port' => $this->getPort()]
        ];

        $clientName = 'test-client-' . uniqid();
        if (!$this->getTLS()) {
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: $this->getTLS(), read_from: ValkeyGlide::READ_FROM_PRIMARY, client_name: $clientName);
        } else {
            $advancedConfig = [
                'tls_config' => ['use_insecure_tls' => true]
            ];
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: true, client_name: $clientName, advanced_config: $advancedConfig);
        }

        $this->assertTrue($valkey_glide->ping());
        $this->assertStringContains("name=" . $clientName, $valkey_glide->client("info"));
        $valkey_glide->close();
    }

    public function testConstructorWithAdvancedConfig()
    {
        // Test constructor with advanced configuration
        $addresses = [
            ['host' => $this->getHost(), 'port' => $this->getPort()]
        ];

        if (!$this->getTLS()) {
            $advancedConfig = [
                'connection_timeout' => 5000,
                'socket_timeout' => 3000
            ];
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: $this->getTLS(), read_from: ValkeyGlide::READ_FROM_PRIMARY, advanced_config: $advancedConfig);
        } else {
            $advancedConfig = [
                'tls_config' => ['use_insecure_tls' => true],
                'connection_timeout' => 5000,
                'socket_timeout' => 3000
            ];
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: true, advanced_config: $advancedConfig);
        }
        $this->assertTrue($valkey_glide->ping());
        $valkey_glide->close();
    }

    public function testConstructorWithLazyConnect()
    {
        // Test constructor with lazy connection enabled
        $addresses = [
            ['host' => $this->getHost(), 'port' => $this->getPort()]
        ];

        $valkey_glide_lazy = null;
        $valkey_glide_monitoring = null;

        try {
            if (!$this->getTLS()) {
                // Create monitoring connection without lazy connection.
                $valkey_glide_monitoring = new ValkeyGlide();
                $valkey_glide_monitoring->connect(addresses: $addresses, use_tls: $this->getTLS(), read_from: ValkeyGlide::READ_FROM_PRIMARY, lazy_connect: true);
                $clients = $valkey_glide_monitoring->client('list');
                $client_count = count($clients);

                // Create the lazy connection.
                $valkey_glide_lazy = new ValkeyGlide();
                $valkey_glide_lazy->connect(addresses: $addresses, use_tls: $this->getTLS(), read_from: ValkeyGlide::READ_FROM_PRIMARY, lazy_connect: true);
            } else {
                $advancedConfig = [
                    'tls_config' => ['use_insecure_tls' => true]
                ];
                $valkey_glide_monitoring = new ValkeyGlide();
                $valkey_glide_monitoring->connect(addresses: $addresses, use_tls: true, advanced_config: $advancedConfig, lazy_connect: false);
                $clients = $valkey_glide_monitoring->client('list');
                $client_count = count($clients);

                // Create the lazy connection.
                $valkey_glide_lazy = new ValkeyGlide();
                $valkey_glide_lazy->connect(addresses: $addresses, use_tls: true, advanced_config: $advancedConfig, lazy_connect: true);
            }

            // The count should not change after creating the lazy connection.
            $clients = $valkey_glide_monitoring->client('list');
            $this->assertTrue(count($clients) == $client_count);

            // Issue a request with the lazy connection. Should make it active and increment the count.
            $this->assertTrue($valkey_glide_lazy->ping());
            $clients = $valkey_glide_monitoring->client('list');
            $this->assertTrue(count($clients) == $client_count + 1);
        } finally {
            $valkey_glide_monitoring?->close();
            $valkey_glide_lazy?->close();
        }
    }

    public function testConstructorWithAllParameters()
    {
        // Test constructor with all parameters specified
        $addresses = [
            ['host' => $this->getHost(), 'port' => $this->getPort()]
        ];

        $credentials = null;
        $auth = $this->getAuth();
        if ($auth) {
            if (is_array($auth) && count($auth) > 1) {
                $credentials = ['username' => $auth[0], 'password' => $auth[1]];
            } elseif (is_array($auth)) {
                $credentials = ['password' => $auth[0]];
            } else {
                $credentials = ['password' => $auth];
            }
        }

        $reconnectStrategy = [
            'num_of_retries' => 2,
            'factor' => 1.5
        ];

        if (!$this->getTLS()) {
            $advancedConfig = [
                'connection_timeout' => 4000
            ];
        } else {
            $advancedConfig = [
                'connection_timeout' => 4000,
                'tls_config' => ['use_insecure_tls' => true]
            ];
        }

        $valkey_glide = new ValkeyGlide();
        $valkey_glide->connect(
            addresses: $addresses,
            use_tls: $this->getTLS(),
            credentials: $credentials,
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: 3000,
            reconnect_strategy: $reconnectStrategy,
            database_id: 0,
            client_name: 'comprehensive-test-client',
            client_az: 'test-az',
            advanced_config: $advancedConfig,
            lazy_connect: false
        );

        $this->assertTrue($valkey_glide->ping());
        $valkey_glide->close();
    }

    public function testConstructorWithSearchCoordinatorIgnoredOnStandalone()
    {
        $connectParams = [
            'addresses' => [['host' => $this->getHost(), 'port' => $this->getPort()]],
            'search_coordinator' => true,
        ];
        $auth = $this->getAuth();
        if ($auth) {
            if (is_array($auth) && count($auth) > 1) {
                $connectParams['credentials'] = ['username' => $auth[0], 'password' => $auth[1]];
            } elseif (is_array($auth)) {
                $connectParams['credentials'] = ['password' => $auth[0]];
            } else {
                $connectParams['credentials'] = ['password' => $auth];
            }
        }
        if ($this->getTLS()) {
            $connectParams['use_tls'] = true;
            $connectParams['advanced_config'] = ['tls_config' => ['use_insecure_tls' => true]];
        }

        $valkey_glide = new ValkeyGlide();
        $this->assertTrue($valkey_glide->connect(...$connectParams));

        try {
            $this->assertTrue($valkey_glide->ping());
        } finally {
            $valkey_glide->close();
        }
    }

    public function testConnectWithInflightRequestsLimit()
    {
        $client = new ValkeyGlide();
        $this->connectLikeNewInstance($client, extra: ['inflight_requests_limit' => 1]);

        try {
            $key = 'inflight_requests_limit_' . uniqid();
            for ($i = 0; $i < 100; $i++) {
                $this->assertTrue($client->set($key, "v$i"));
                $this->assertEquals("v$i", $client->get($key));
            }
            $this->assertEquals(1, $client->del($key));
        } finally {
            $client->close();
        }
    }

    public function testConnectWithInflightRequestsLimitOutOfRange()
    {
        foreach (['connect', 'pconnect'] as $method) {
            foreach ([0, -1, 4294967296] as $limit) {
                $this->assertThrowsMatch(
                    $limit,
                    fn($limit) => $this->connectLikeNewInstance(
                        new ValkeyGlide(),
                        $method,
                        extra: ['inflight_requests_limit' => $limit]
                    ),
                    '/^inflight_requests_limit must be an integer between 1 and 4294967295\.$/'
                );
            }
        }
    }

    public function testPersistentClientKeyIncludesInflightRequestsLimit()
    {
        // A persistent client is only reused for the same inflight requests limit
        $persistent_id = 'inflight_requests_limit_' . uniqid();
        $new_client = function ($limit) use ($persistent_id) {
            $client = new ValkeyGlide();
            $extra = ['inflight_requests_limit' => $limit];
            $this->connectLikeNewInstance($client, 'pconnect', $persistent_id, $extra);
            return $client;
        };
        // Releasing the object keeps its client for the next connection
        $client_id = fn($limit) => $new_client($limit)->rawcommand('CLIENT', 'ID');

        $limits = [250, 500, null];
        try {
            $id = $client_id($limits[0]);
            $this->assertEquals($id, $client_id($limits[0]));
            $this->assertNotEquals($id, $client_id($limits[1]));
            $this->assertNotEquals($id, $client_id($limits[2]));
        } finally {
            foreach ($limits as $limit) {
                $new_client($limit)->close();
            }
        }
    }

    public function testConstructorWithAzAffinityReadStrategy()
    {
        // Test constructor with AZ affinity read strategies
        $addresses = [
            ['host' => $this->getHost(), 'port' => $this->getPort()]
        ];

        // Test READ_FROM_AZ_AFFINITY
        if (!$this->getTLS()) {
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: $this->getTLS(), read_from: ValkeyGlide::READ_FROM_AZ_AFFINITY, client_az: 'us-east-1a');
        } else {
            $advancedConfig = [
                'tls_config' => ['use_insecure_tls' => true]
            ];
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: true, read_from: ValkeyGlide::READ_FROM_AZ_AFFINITY, client_az: 'us-east-1a', advanced_config: $advancedConfig);
        }
        $this->assertTrue($valkey_glide->ping());
        $valkey_glide->close();

        // Test READ_FROM_AZ_AFFINITY_REPLICAS_AND_PRIMARY
        if (!$this->getTLS()) {
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: $this->getTLS(), read_from: ValkeyGlide::READ_FROM_AZ_AFFINITY_REPLICAS_AND_PRIMARY, client_az: 'us-east-1a');
        } else {
            $advancedConfig = [
                'tls_config' => ['use_insecure_tls' => true]
            ];
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: true, read_from: ValkeyGlide::READ_FROM_AZ_AFFINITY_REPLICAS_AND_PRIMARY, client_az: 'us-east-1a', advanced_config: $advancedConfig);
        }
        $this->assertTrue($valkey_glide->ping());
        $valkey_glide->close();
    }

    public function testConstructorWithComplexReconnectStrategies()
    {
        // Test constructor with various reconnect strategy configurations
        $addresses = [
            ['host' => $this->getHost(), 'port' => $this->getPort()]
        ];

        // Complex retry strategy
        $complexStrategy = [
            'num_of_retries' => 3,
            'factor' => 2.0,
            'exponent_base' => 1.5,
            'max_delay' => 10000
        ];
        if (!$this->getTLS()) {
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: $this->getTLS(), read_from: ValkeyGlide::READ_FROM_PRIMARY, request_timeout: null, reconnect_strategy: $complexStrategy);
        } else {
            $advanced_config = [
                'tls_config' => ['use_insecure_tls' => true]
            ];
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: true, reconnect_strategy: $complexStrategy, advanced_config: $advanced_config);
        }
        $this->assertTrue($valkey_glide->ping());
        $valkey_glide->close();
    }

    public function testConstructorBasicFunctionality()
    {
        // Test that constructor creates a working client that can perform basic operations
        $addresses = [
            ['host' => $this->getHost(), 'port' => $this->getPort()]
        ];

        if (!$this->getTLS()) {
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: $this->getTLS(), read_from: ValkeyGlide::READ_FROM_PRIMARY, request_timeout: 5000);
        } else {
            $advanced_config = [
                'tls_config' => ['use_insecure_tls' => true]
            ];
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses, use_tls: true, read_from:ValkeyGlide::READ_FROM_PRIMARY, request_timeout: 5000, advanced_config: $advanced_config);
        }

        // Test ping
        $this->assertTrue($valkey_glide->ping());

        // Test basic set/get operations
        $testKey = 'constructor_test_' . uniqid();
        $testValue = 'test_value_' . time();

        $this->assertTrue($valkey_glide->set($testKey, $testValue));
        $this->assertEquals($testValue, $valkey_glide->get($testKey));

        // Test key exists
        $this->assertEquals(1, $valkey_glide->exists($testKey));

        // Clean up
        $this->assertEquals(1, $valkey_glide->del($testKey));
        $valkey_glide->close();
    }

    public function testConstructorParameterValidation()
    {
        // Test constructor parameter validation and edge cases
        $addresses = [
            ['host' => $this->getHost(), 'port' => $this->getPort()]
        ];

        if (!$this->getTLS()) {
            // Test with minimal parameters (addresses only)
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(addresses: $addresses);
            $this->assertTrue($valkey_glide->ping());
            $valkey_glide->close();

            // Test with explicit defaults
            $valkey_glide = new ValkeyGlide();
            $valkey_glide->connect(
                addresses: $addresses,
                use_tls: false,
                credentials: null,
                read_from: ValkeyGlide::READ_FROM_PRIMARY,
                request_timeout: null,
                reconnect_strategy: null,
                database_id: null,
                client_name: null,
                client_az: null,
                advanced_config: null,
                lazy_connect: null
            );
            $this->assertTrue($valkey_glide->ping());
            $valkey_glide->close();
        }
    }

    // ===================================================================
    // PHPREDIS-STYLE CONNECTION TESTS
    // ===================================================================

    public function testPHPRedisStyleHostPort()
    {
        // PHPRedis-style connections are not supported with TLS.
        $this->skipIfTlsEnabled();

        // Test PHPRedis-compatible connection with host and port
        $client = new ValkeyGlide();
        $result = $client->connect($this->getHost(), $this->getPort());

        $this->assertTrue($result, 'connect() should return true');
        $this->assertTrue($client->ping(), 'PING should work after connection');

        // Test basic operations
        $client->set('phpredis_test', 'value');
        $value = $client->get('phpredis_test');
        $this->assertEquals('value', $value);

        $client->del(['phpredis_test']);
        $client->close();
    }

    public function testPHPRedisStyleWithTimeout()
    {
        // PHPRedis-style connections are not supported with TLS.
        $this->skipIfTlsEnabled();

        // Test PHPRedis-compatible connection with timeout parameter
        $client = new ValkeyGlide();
        $result = $client->connect($this->getHost(), $this->getPort(), 2.5);

        $this->assertTrue($result, 'connect() with timeout should return true');

        // Verify timeout is applied by doing operations
        $client->set('timeout_test', 'value');
        $value = $client->get('timeout_test');
        $this->assertEquals('value', $value);

        $client->del(['timeout_test']);
        $client->close();
    }

    public function testPHPRedisStyleConflictDetection()
    {
        // PHPRedis-style connections are not supported with TLS.
        $this->skipIfTlsEnabled();

        // Test that mixing PHPRedis and ValkeyGlide parameters is detected
        $client = new ValkeyGlide();

        try {
            // Try to specify both host and addresses - should fail
            $client->connect(
                $this->getHost(),
                addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]]
            );
            $this->fail('Should throw exception for conflicting parameters');
        } catch (Exception $e) {
            $this->assertStringContains('Cannot specify both', $e->getMessage(), 'Exception should mention parameter conflict');
        }
    }

    public function testPHPRedisStyleConnectTwiceThrows()
    {
        // PHPRedis-style connections are not supported with TLS.
        $this->skipIfTlsEnabled();
        if ($this->getAuth()) {
            $this->markTestSkipped('This test connects without credentials');
        }

        // A second connect() on a connected client throws and keeps the first connection (#177)
        $client = new ValkeyGlide();
        $this->assertTrue($client->connect($this->getHost(), $this->getPort()));

        try {
            $id = $client->rawcommand('CLIENT', 'ID');
            $this->assertIsInt($id);
            $this->assertThrowsMatch($client, function ($c) {
                $c->connect($this->getHost(), $this->getPort());
            }, '/already connected/');
            $this->assertEquals($id, $client->rawcommand('CLIENT', 'ID'));
        } finally {
            $client->close();
        }
    }

    public function testPHPRedisStyleConnectFailureThrows()
    {
        // A PHPRedis-style connect() to an unreachable host throws (#177)
        $client = new ValkeyGlide();
        try {
            $client->connect('nonexistent-host', 9999, 1.0);
            $this->fail('connect() to an unreachable host should throw');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains('nonexistent-host:9999', $e->getMessage());
        }
    }

    public function testPHPRedisStyleConnectFailureThrowsRedisException()
    {
        if (!class_exists('Redis', false)) {
            if (PHP_VERSION_ID < 80300) {
                $this->markTestSkipped('PHPRedis aliases require PHP 8.3+');
            }
            ValkeyGlide::registerPHPRedisAliases();
        }
        if (!is_a('Redis', ValkeyGlide::class, true)) {
            $this->markTestSkipped('PHPRedis extension is loaded, so Redis is not an alias');
        }

        // The same failure through the PHPRedis aliases is a RedisException (#177)
        $client = new Redis();
        try {
            $client->connect('nonexistent-host', 9999, 1.0);
            $this->fail('connect() to an unreachable host should throw');
        } catch (RedisException $e) {
            $this->assertStringContains('nonexistent-host:9999', $e->getMessage());
        }
    }

    // ===================================================================
    // LOGGER TESTS - Multi-level logging system integration tests
    // ===================================================================

    // Helper methods for logger testing
    private function createTempLogFile()
    {
        return sys_get_temp_dir() . '/valkey-glide-test-' . uniqid() . '.log';
    }

    private function verifyLogFileCreated($logFile)
    {
        $this->assertTrue(file_exists($logFile), "Log file should be created: $logFile");
        $this->assertTrue(is_readable($logFile), "Log file should be readable: $logFile");
        $this->assertGT(0, filesize($logFile), "Log file should contain data: $logFile");
    }

    private function verifyLogContains($logFile, $expectedMessage, $shouldContain = true)
    {
        $this->assertTrue(file_exists($logFile), "Log file must exist to verify content: $logFile");
        $content = file_get_contents($logFile);

        if ($shouldContain) {
            $this->assertStringContains($expectedMessage, $content);
        } else {
            // Since assertStringNotContains doesn't exist, we check that it's NOT found
            $this->assertTrue(strpos($content, $expectedMessage) === false, "Log should NOT contain: $expectedMessage");
        }
    }

    private function cleanupLogFile($logFile)
    {
        if (file_exists($logFile)) {
            unlink($logFile);
        }
    }

    private function findLogSuffix(string $baseFilePath): ?string
    {
        $dir = dirname($baseFilePath);
        $baseName = basename($baseFilePath);

        foreach (scandir($dir) as $file) {
            if (str_starts_with($file, $baseName) && $file !== $baseName) {
                return substr($file, strlen($baseName)); // Return the suffix
            }
        }

        return null; // No match found
    }

    public function testLoggerBasicFunctionality()
    {
        // Test comprehensive logger functionality with file output and verification
        $logFile = $this->createTempLogFile();

        try {
            // Initialize logger with info level and file output
            $this->assertTrue(valkey_glide_logger_set_config("info", $logFile));
            $this->assertTrue(valkey_glide_logger_is_initialized());
            $this->assertEquals(2, valkey_glide_logger_get_level()); // Info = 2

            // Test convenience functions at different levels
            $errorMsg = "Test error message - " . uniqid();
            $warnMsg = "Test warning message - " . uniqid();
            $infoMsg = "Test info message - " . uniqid();
            $debugMsg = "Test debug message - " . uniqid();

            valkey_glide_logger_error("basic-test", $errorMsg);
            valkey_glide_logger_warn("basic-test", $warnMsg);
            valkey_glide_logger_info("basic-test", $infoMsg);
            valkey_glide_logger_debug("basic-test", $debugMsg); // Should be filtered out

            // Test generic log function
            $genericErrorMsg = "Generic error - " . uniqid();
            $genericWarnMsg = "Generic warning - " . uniqid();
            $genericInfoMsg = "Generic info - " . uniqid();
            $genericDebugMsg = "Generic debug - " . uniqid();

            valkey_glide_logger_log("error", "basic-test", $genericErrorMsg);
            valkey_glide_logger_log("warn", "basic-test", $genericWarnMsg);
            valkey_glide_logger_log("info", "basic-test", $genericInfoMsg);
            valkey_glide_logger_log("debug", "basic-test", $genericDebugMsg); // Should be filtered out

            // Test parameter validation with special characters and edge cases
            $specialCharsMsg = "Message with émojis: 🚀 and unicode: ñáéíóú";
            $newlinesMsg = "Message with\nnewlines\nand\ttabs";
            $hierarchicalMsg = "Hierarchical identifier";
            $dotNotationMsg = "Dot notation identifier";

            valkey_glide_logger_info("special-chars", $specialCharsMsg);
            valkey_glide_logger_warn("newlines", $newlinesMsg);
            valkey_glide_logger_error("component:subcomponent", $hierarchicalMsg);
            valkey_glide_logger_error("component.method", $dotNotationMsg);

            // Test with empty parameters (should not crash)
            valkey_glide_logger_log("info", "", "Empty identifier");
            valkey_glide_logger_log("info", "test", "");

            // Give time for file writing
            usleep(200000); // 200ms
            $log_file_with_date = $logFile . $this->findLogSuffix($logFile);
            // Verify log file was created and contains data
            $this->verifyLogFileCreated($log_file_with_date);

            // Verify expected messages appear (info level and above)
            $this->verifyLogContains($log_file_with_date, $errorMsg, true);
            $this->verifyLogContains($log_file_with_date, $warnMsg, true);
            $this->verifyLogContains($log_file_with_date, $infoMsg, true);
            $this->verifyLogContains($log_file_with_date, $genericErrorMsg, true);
            $this->verifyLogContains($log_file_with_date, $genericWarnMsg, true);
            $this->verifyLogContains($log_file_with_date, $genericInfoMsg, true);
            $this->verifyLogContains($log_file_with_date, $specialCharsMsg, true);
            $this->verifyLogContains($log_file_with_date, $hierarchicalMsg, true);
            $this->verifyLogContains($log_file_with_date, $dotNotationMsg, true);

            // Verify debug messages are filtered out (should NOT appear)
            $this->verifyLogContains($log_file_with_date, $debugMsg, false);
            $this->verifyLogContains($log_file_with_date, $genericDebugMsg, false);
        } finally {
            $this->cleanupLogFile($log_file_with_date);
        }
    }

    public function testLoggerLevelFiltering()
    {
        // Test that log level filtering works correctly at info level
        $logFile = $this->createTempLogFile();

        try {
            // Initialize with info level
            $this->assertTrue(valkey_glide_logger_set_config("info", $logFile));
            $this->assertTrue(valkey_glide_logger_is_initialized());
            $this->assertEquals(2, valkey_glide_logger_get_level()); // Info = 2

            // Log messages at all levels with unique identifiers
            $errorMsg = "Error level message - " . uniqid();
            $warnMsg = "Warn level message - " . uniqid();
            $infoMsg = "Info level message - " . uniqid();
            $debugMsg = "Debug level message - " . uniqid();
            $traceMsg = "Trace level message - " . uniqid();

            valkey_glide_logger_log("error", "filter-test", $errorMsg);
            valkey_glide_logger_log("warn", "filter-test", $warnMsg);
            valkey_glide_logger_log("info", "filter-test", $infoMsg);
            valkey_glide_logger_log("debug", "filter-test", $debugMsg);
            valkey_glide_logger_log("trace", "filter-test", $traceMsg);

            // Test edge cases
            $emptyIdentifierMsg = "Empty identifier test";
            $debugEmptyMsg = "Debug with empty identifier (should be filtered)";

            valkey_glide_logger_log("info", "", $emptyIdentifierMsg);
            valkey_glide_logger_log("debug", "", $debugEmptyMsg);

            // Give time for file writing
            usleep(200000);

            // Verify file creation
            $log_file_with_date = $logFile . $this->findLogSuffix($logFile);
            $this->verifyLogFileCreated($log_file_with_date);

            // Verify info level and above appear (error=0, warn=1, info=2)
            $this->verifyLogContains($log_file_with_date, $errorMsg, true);
            $this->verifyLogContains($log_file_with_date, $warnMsg, true);
            $this->verifyLogContains($log_file_with_date, $infoMsg, true);
            $this->verifyLogContains($log_file_with_date, $emptyIdentifierMsg, true);

            // Verify below info level are filtered out (debug=3, trace=4)
            $this->verifyLogContains($log_file_with_date, $debugMsg, false);
            $this->verifyLogContains($log_file_with_date, $traceMsg, false);
            $this->verifyLogContains($log_file_with_date, $debugEmptyMsg, false);
        } finally {
            $this->cleanupLogFile($log_file_with_date);
        }
    }

    /**
     * Run a PHP snippet against the built extension in a separate process, so that a
     * crash in the logger cannot take the test runner down. Returns [exit code, output].
     */
    private function runLoggerScript(string $code, array $env = []): array
    {
        $so = dirname(__DIR__) . '/modules/valkey_glide.so';
        if (!is_file($so)) {
            $this->markTestSkipped('modules/valkey_glide.so not built');
            return [0, ''];
        }

        $script = tempnam(sys_get_temp_dir(), 'glide_logger_');
        file_put_contents($script, "<?php\n" . $code);
        $envPrefix = '';
        foreach ($env as $k => $v) {
            $envPrefix .= $k . '=' . escapeshellarg($v) . ' ';
        }
        $cmd = $envPrefix . escapeshellarg(PHP_BINARY) . ' -n -d extension=' . escapeshellarg($so)
            . ' ' . escapeshellarg($script) . ' 2>&1';
        exec($cmd, $lines, $exit);
        unlink($script);

        return [$exit, implode("\n", $lines)];
    }

    public function testLoggerSetConfigUnwritablePathReturnsFalse()
    {
        // A regular file used as a directory component makes the log directory uncreatable.
        $blocker = $this->createTempLogFile();
        file_put_contents($blocker, 'x');

        try {
            $path = $blocker . '/x.log';
            [$exit, $out] = $this->runLoggerScript(
                '$r = valkey_glide_logger_set_config("error", ' . var_export($path, true) . ');'
                . 'echo "RESULT:" . var_export($r, true) . "\n";'
                . 'echo "INIT:" . var_export(valkey_glide_logger_is_initialized(), true) . "\n";'
                . 'valkey_glide_logger_error("t", "first line after failed config");'
                . 'valkey_glide_logger_error("t", "second line after failed config");'
                . 'echo "ALIVE\n";'
            );

            $this->assertEquals(0, $exit);
            $this->assertStringContains('RESULT:false', $out);
            $this->assertStringContains('ALIVE', $out);
            $this->assertFalse(strpos($out, 'panicked') !== false);
        } finally {
            @unlink($blocker);
        }
    }

    public function testLoggerSetConfigRejectsBadPaths()
    {
        $dir = sys_get_temp_dir() . '/valkey-glide-test-dir-' . uniqid();
        mkdir($dir);

        try {
            $roDir = $dir . '/ro';
            mkdir($roDir, 0555);
            // Root ignores directory permissions, so only assert the read-only case when the
            // runner is confirmed to be non-root (unknown counts as possibly root).
            $confirmedNonRoot = function_exists('posix_geteuid') && posix_geteuid() !== 0;

            $cases = [
                'empty name' => '',
                'trailing slash' => $dir . '/sub/',
            ];
            if ($confirmedNonRoot) {
                $cases['read-only dir'] = $roDir . '/x.log';
            }

            foreach ($cases as $label => $path) {
                [$exit, $out] = $this->runLoggerScript(
                    '$r = valkey_glide_logger_set_config("error", ' . var_export($path, true) . ');'
                    . 'echo "RESULT:" . var_export($r, true);'
                    . 'valkey_glide_logger_error("t", "line");'
                    . 'echo "|ALIVE";'
                );
                $this->assertEquals(0, $exit);
                $this->assertStringContains('RESULT:false', $out);
                $this->assertStringContains('ALIVE', $out);
            }
            @chmod($roDir, 0755);
        } finally {
            @chmod($dir . '/ro', 0755);
            @rmdir($dir . '/ro');
            @rmdir($dir . '/sub');
            @rmdir($dir);
        }
    }

    public function testLoggerSetConfigRejectsReadOnlyExistingLogFile()
    {
        // The directory is writable, but the dated log file the core opens already exists
        // without write permission (e.g. owned by another user).
        if (!function_exists('posix_geteuid') || posix_geteuid() === 0) {
            $this->markTestSkipped('needs a confirmed non-root user (root ignores file permissions)');
            return;
        }

        $dir = sys_get_temp_dir() . '/valkey-glide-test-rofile-' . uniqid();
        mkdir($dir);
        $path = $dir . '/x.log';

        // The core names the file <path>.<UTC Y-m-d-H>; cover the next hour in case
        // the hour rolls over while the test runs.
        $files = [];
        foreach ([0, 3600] as $offset) {
            $f = $path . '.' . gmdate('Y-m-d-H', time() + $offset);
            file_put_contents($f, "existing\n");
            chmod($f, 0444);
            $files[] = $f;
        }

        try {
            [$exit, $out] = $this->runLoggerScript(
                '$r = valkey_glide_logger_set_config("error", ' . var_export($path, true) . ');'
                . 'echo "RESULT:" . var_export($r, true);'
                . 'valkey_glide_logger_error("t", "line");'
                . 'echo "|ALIVE";'
            );
            $this->assertEquals(0, $exit);
            $this->assertStringContains('RESULT:false', $out);
            $this->assertStringContains('ALIVE', $out);
            $this->assertFalse(strpos($out, 'panicked') !== false);
            // The existing file must be left untouched.
            $this->assertEquals("existing\n", file_get_contents($files[0]));
        } finally {
            foreach ($files as $f) {
                @chmod($f, 0644);
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    public function testLoggerSetConfigCreatesMissingDirectory()
    {
        // A not-yet-existing directory is still valid: the core creates it, so we must accept it.
        $dir = sys_get_temp_dir() . '/valkey-glide-test-new-' . uniqid() . '/nested';
        $path = $dir . '/x.log';

        try {
            [$exit, $out] = $this->runLoggerScript(
                '$r = valkey_glide_logger_set_config("error", ' . var_export($path, true) . ');'
                . 'echo "RESULT:" . var_export($r, true);'
                . 'valkey_glide_logger_error("t", "hello");'
                . 'echo "|ALIVE";'
            );
            $this->assertEquals(0, $exit);
            $this->assertStringContains('RESULT:true', $out);
            $this->assertStringContains('ALIVE', $out);
            $this->assertTrue(is_dir($dir));
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
            @rmdir(dirname($dir));
        }
    }

    public function testLoggerFailedSetConfigKeepsPreviousConfig()
    {
        $good = $this->createTempLogFile();
        $blocker = $this->createTempLogFile();
        file_put_contents($blocker, 'x');
        $bad = $blocker . '/x.log';

        try {
            [$exit, $out] = $this->runLoggerScript(
                'valkey_glide_logger_set_config("info", ' . var_export($good, true) . ');'
                . '$r = valkey_glide_logger_set_config("error", ' . var_export($bad, true) . ');'
                . 'echo "RESULT:" . var_export($r, true);'
                . 'echo "|INIT:" . var_export(valkey_glide_logger_is_initialized(), true);'
                . 'echo "|LEVEL:" . valkey_glide_logger_get_level();'
                . 'valkey_glide_logger_info("t", "still-logging-to-good-file");'
                . 'usleep(200000);'
            );
            $this->assertEquals(0, $exit);
            $this->assertStringContains('RESULT:false', $out);
            $this->assertStringContains('INIT:true', $out);
            $this->assertStringContains('LEVEL:2', $out);

            $logged = false;
            foreach (glob($good . '*') ?: [] as $f) {
                $logged = $logged || strpos(file_get_contents($f), 'still-logging-to-good-file') !== false;
                @unlink($f);
            }
            $this->assertTrue($logged);
        } finally {
            @unlink($blocker);
        }
    }

    public function testLoggerWithValkeyGlideIntegration()
    {
        // Test that ValkeyGlide client integration works with logger system
        $logFile = $this->createTempLogFile();

        try {
            // Initialize logger with info level to capture client logs
            $this->assertTrue(valkey_glide_logger_set_config("info", $logFile));
            $this->assertTrue(valkey_glide_logger_is_initialized());
            $this->assertEquals(2, valkey_glide_logger_get_level());

            $addresses = [
                ['host' => $this->getHost(), 'port' => $this->getPort()]
            ];

            // Log before client creation
            $preClientMsg = "Before client creation - " . uniqid();
            valkey_glide_logger_info("integration-test", $preClientMsg);

            // Create ValkeyGlide client (may trigger internal logging)
            if (!$this->getTLS()) {
                $valkey_glide = new ValkeyGlide();
                $valkey_glide->connect(addresses: $addresses);
            } else {
                $advancedConfig = [
                    'tls_config' => ['use_insecure_tls' => true]
                ];
                $valkey_glide = new ValkeyGlide();
                $valkey_glide->connect(addresses: $addresses, use_tls: true, advanced_config: $advancedConfig);
            }

            // Verify connection works
            $this->assertTrue($valkey_glide->ping());

            // Log after successful connection
            $postConnectionMsg = "ValkeyGlide client created and connected - " . uniqid();
            valkey_glide_logger_info("integration-test", $postConnectionMsg);

            // Perform some operations that might trigger logging
            $testKey = 'logger_integration_test_' . uniqid();
            $testValue = 'test_value_' . time();

            $this->assertTrue($valkey_glide->set($testKey, $testValue));
            $this->assertEquals($testValue, $valkey_glide->get($testKey));

            // Log after operations
            $postOpsMsg = "Operations completed successfully - " . uniqid();
            valkey_glide_logger_info("integration-test", $postOpsMsg);

            // Clean up test data
            $this->assertEquals(1, $valkey_glide->del($testKey));
            $valkey_glide->close();

            // Final log message
            $finalMsg = "Integration test completed - " . uniqid();
            valkey_glide_logger_info("integration-test", $finalMsg);

            // Give time for file writing
            usleep(200000);

            // Verify file creation and content
            $log_file_with_date = $logFile . $this->findLogSuffix($logFile);
            $this->verifyLogFileCreated($log_file_with_date);

            // Verify our PHP-level log messages appear
            $this->verifyLogContains($log_file_with_date, $preClientMsg, true);
            $this->verifyLogContains($log_file_with_date, $postConnectionMsg, true);
            $this->verifyLogContains($log_file_with_date, $postOpsMsg, true);
            $this->verifyLogContains($log_file_with_date, $finalMsg, true);

            // Verify integration-test identifier appears
            $this->verifyLogContains($log_file_with_date, "integration-test", true);
        } finally {
            $this->cleanupLogFile($log_file_with_date);
        }
    }

    public function testClientCreateDeleteLoop()
    {
        // Simple test that creates and deletes ValkeyGlide clients in a loop
        $loopCount = 100;
        $successCount = 0;
        $errorCount = 0;
        $startMemory = memory_get_usage(true);

        echo "Testing client create/delete loop with {$loopCount} iterations...\n";

        for ($i = 1; $i <= $loopCount; $i++) {
            try {
                // Create a new client using the base class method
                $client = $this->newInstance();

                // Verify the client works
                $this->assertTrue($client->ping(), "Client ping failed on iteration {$i}");

                // Close the client
                $client->close();

                // Explicitly unset to help with cleanup
                unset($client);

                $successCount++;

                // Log progress every 10 iterations
                if ($i % 10 == 0) {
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
        echo "Create/Delete Loop Test Results:\n";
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

    public function testOtelConfiguration()
    {
        $tracesFile = sys_get_temp_dir() . '/valkey_glide_traces_test.json';

        // Clean up any existing trace file
        if (file_exists($tracesFile)) {
            unlink($tracesFile);
        }

        // Test with 100% sampling to ensure spans are exported
        $otelConfig = OpenTelemetryConfig::builder()
            ->traces(TracesConfig::builder()
                ->endpoint('file://' . $tracesFile)
                ->build())
            ->flushIntervalMs(100)
            ->build();

        // Create client with OpenTelemetry configuration
        $client = new ValkeyGlide();
        $client->connect(
            addresses: $this->plaintextAddresses(),
            use_tls: false,
            credentials: null,
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: null,
            reconnect_strategy: null,
            client_name: 'otel-test-client',
            advanced_config: [
                'otel' => $otelConfig
            ]
        );

        // Test that default percentage is set to 1.
        $this->assertEquals(1, ValkeyGlide::getOtelSamplePercentage(), "Default sample percentage should be 1");

        ValkeyGlide::setOtelSamplePercentage(100);

        // Execute commands that should generate spans
        $client->set('otel:test', 'value');
        $value = $client->get('otel:test');
        $this->assertEquals('value', $value, "GET should return the set value with OpenTelemetry");

        $deleteResult = $client->del('otel:test');
        $this->assertGT(0, $deleteResult, "DEL should delete the key with OpenTelemetry");

        $client->close();

        // Wait for spans to be flushed
        usleep(500000); // 500ms

        // Verify spans were exported
        $this->assertTrue(file_exists($tracesFile), "Traces file should exist");
        $this->assertGT(0, filesize($tracesFile), "Traces file should not be empty");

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

        // Clean up before assertions
        if (file_exists($tracesFile)) {
            unlink($tracesFile);
        }

        // Verify expected span names are present
        $this->assertContains('SET', $spanNames, "Should have SET span");
        $this->assertContains('GET', $spanNames, "Should have GET span");
        $this->assertContains('DEL', $spanNames, "Should have DEL span");
    }

    public function testOtelSamplingPercentage()
    {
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

        $client = new ValkeyGlide();
        $client->connect(
            addresses: $this->plaintextAddresses(),
            use_tls: false,
            credentials: null,
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: null,
            reconnect_strategy: null,
            client_name: 'otel-sampling-test',
            advanced_config: [
                'otel' => $otelConfig
            ]
        );

        // Execute commands
        $client->set('otel:sampling:test', 'value');
        $client->get('otel:sampling:test');
        $client->del('otel:sampling:test');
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

    /**
     * The OpenTelemetry configuration is created once per process, so requests after
     * the one that created it must still be able to read and change it. The PHP
     * built-in web server runs each HTTP request as a separate PHP request in one
     * process. With the system allocator and allocation tracking, a silent request
     * shutdown frees (and scribbles over) request memory, so a configuration held in
     * request memory is read back as garbage or crashes the server.
     */
    public function testOtelConfigSurvivesRequestEnd()
    {
        if ($this->getTLS() || $this->getAuth()) {
            $this->markTestSkipped('The helper script connects without TLS or auth');
        }
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is not available');
        }

        $extension_path = __DIR__ . '/../modules/valkey_glide.so';
        $extension = file_exists($extension_path) ? $extension_path : 'valkey_glide';
        /* The core treats a file:// path without an extension as a directory */
        $tracesFile = sys_get_temp_dir() . '/valkey_glide_otel_multi_request_' . getmypid() . '.json';
        /* These must override inherited values: with Zend MM, or without tracking,
         * request memory stays readable after shutdown and the test cannot fail */
        $env = array_merge(getenv(), ['USE_ZEND_ALLOC' => '0', 'USE_TRACKED_ALLOC' => '1',
                                      'MallocScribble' => '1', 'MALLOC_PERTURB_' => '85']);

        /* Start the server on a free port. Another process can take the port
         * between the probe and php -S, so retry on a new port if this server
         * does not answer the readiness check */
        $request = function (int $port, int $step, int $timeout = 10) use ($tracesFile) {
            $query = http_build_query(['step' => $step, 'host' => $this->getHost(),
                                       'port' => $this->getPort(), 'traces' => $tracesFile]);
            $context = stream_context_create(['http' => ['timeout' => $timeout, 'ignore_errors' => true]]);
            return @file_get_contents("http://127.0.0.1:$port/?$query", false, $context);
        };
        $proc = null;
        $serverPort = 0;
        for ($attempt = 0; $attempt < 5 && !$proc; $attempt++) {
            $probe = stream_socket_server('tcp://127.0.0.1:0');
            $serverPort = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
            fclose($probe);

            /* report_memleaks=0 makes request shutdown "silent", which is when the
             * tracked allocator frees the request's remaining allocations */
            $cmd = [PHP_BINARY, '-n', '-d', 'report_memleaks=0', '-d', "extension=$extension",
                    '-S', "127.0.0.1:$serverPort", __DIR__ . '/scripts/otel_multi_request.php'];
            $candidate = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
            if (!is_resource($candidate)) {
                continue;
            }

            /* Wait until it answers, or exits because the port was taken */
            for ($wait = 0; $wait < 50; $wait++) {
                if (!proc_get_status($candidate)['running']) {
                    break;
                }
                if ($request($serverPort, 0, 1) === 'ready') {
                    $proc = $candidate;
                    break;
                }
                usleep(100000);
            }
            if (!$proc) {
                proc_terminate($candidate);
                proc_close($candidate);
            }
        }
        if (!$proc) {
            $this->fail('The PHP built-in web server did not start');
            return;
        }

        try {
            $this->assertEquals('percentage=42', $request($serverPort, 1));
            $this->assertEquals('before=42 percentage=100', $request($serverPort, 2));
            $this->assertEquals('percentage=100', $request($serverPort, 3));
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            @unlink($tracesFile);
        }
    }

    public function testOtelArrayConfigurationRejected()
    {
        // Test that array-based OpenTelemetry configuration is rejected
        $arrayConfig = [
            'traces' => [
                'endpoint' => 'file:///tmp/valkey_glide_traces.json',
                'sample_percentage' => 10
            ],
            'metrics' => [
                'endpoint' => 'file:///tmp/valkey_glide_metrics.json'
            ]
        ];

        try {
            $client = new ValkeyGlide();
            $client->connect(
                addresses: $this->plaintextAddresses(),
                use_tls: false,
                credentials: null,
                read_from: ValkeyGlide::READ_FROM_PRIMARY,
                request_timeout: null,
                reconnect_strategy: null,
                client_name: 'array-otel-test',
                advanced_config: [
                    'otel' => $arrayConfig
                ]
            );

            $this->fail("Array-based OpenTelemetry configuration should be rejected");
        } catch (Exception $e) {
            // Verify the error message indicates object is required
            $this->assertStringContains(
                "OpenTelemetryConfig object",
                $e->getMessage(),
                "Error should indicate OpenTelemetryConfig object is required"
            );
        }
    }

    public function testOtelWithoutConfiguration()
    {
        // Test that client works normally without OpenTelemetry configuration
        $client = new ValkeyGlide();
        $client->connect(
            addresses: $this->plaintextAddresses(),
            use_tls: false,
            credentials: null,
            read_from: ValkeyGlide::READ_FROM_PRIMARY,
            request_timeout: null,
            reconnect_strategy: null,
            client_name: 'no-otel-test'
        );

        // Operations should work normally without OpenTelemetry
        $client->set('no:otel:test', 'value');
        $value = $client->get('no:otel:test');
        $this->assertEquals('value', $value, "GET should return the set value");

        $deleteResult = $client->del('no:otel:test');
        $this->assertGT(0, $deleteResult, "DEL should delete the key");

        $client->close();
    }

    public function testOtelDefaultSamplePercentage()
    {
        // Test that sample percentage defaults to 1 in PHP builder
        $tracesConfig = TracesConfig::builder()
            ->endpoint('file:///tmp/test_traces.json')
            ->build();

        // Verify default sample percentage is 1
        $this->assertEquals(
            1,
            $tracesConfig->getSamplePercentage(),
            "Sample percentage should default to 1 when not specified"
        );
    }

    public function testOtelSetSamplePercentage()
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

        $client = new ValkeyGlide();
        $client->connect(
            addresses: $this->plaintextAddresses(),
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

    public function testOtelSetSamplePercentageValidation()
    {
        // Test that invalid percentage throws exception
        try {
            ValkeyGlide::setOtelSamplePercentage(101);
            $this->fail("Should throw exception for percentage > 100");
        } catch (Exception $e) {
            $this->assertStringContains(
                "0 and 100",
                $e->getMessage(),
                "Error should mention valid range"
            );
        }
    }

    public function testCompressionBasicZSTD()
    {
        // Test basic compression with ZSTD backend
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: $this->getTLS(),
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                'compression_level' => 3,
                'min_compression_size' => 64
            ]
        );

        $key = 'test_compression_zstd_' . uniqid();
        $data = str_repeat('A', 1000);

        $this->assertTrue($client->set($key, $data));
        $result = $client->get($key);
        $this->assertEquals($data, $result);

        $client->del($key);
        $client->close();
    }

    public function testCompressionBasicLZ4()
    {
        // Test basic compression with LZ4 backend
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: $this->getTLS(),
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_LZ4,
                'min_compression_size' => 64
            ]
        );

        $key = 'test_compression_lz4_' . uniqid();
        $data = str_repeat('B', 1000);

        $this->assertTrue($client->set($key, $data));
        $result = $client->get($key);
        $this->assertEquals($data, $result);

        $client->del($key);
        $client->close();
    }

    public function testCompressionStatistics()
    {
        // Test getStatistics() method
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: $this->getTLS(),
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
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

        $key = 'test_stats_' . uniqid();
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
        // Test with compression explicitly disabled
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: $this->getTLS(),
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
            compression: [
                'enabled' => false
            ]
        );

        $key = 'test_no_compression_' . uniqid();
        $data = str_repeat('D', 1000);

        $this->assertTrue($client->set($key, $data));
        $result = $client->get($key);
        $this->assertEquals($data, $result);

        $client->del($key);
        $client->close();
    }

    public function testCompressionInvalidMinSize()
    {
        // Test validation error for invalid min_compression_size
        try {
            $client = new ValkeyGlide();
            $client->connect(
                addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
                use_tls: $this->getTLS(),
                advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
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

    public function testCompressionEffectiveness()
    {
        // Test that compression actually reduces data size
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: $this->getTLS(),
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                'min_compression_size' => 64
            ]
        );

        $stats_before = $client->getStatistics();

        $key = 'test_effectiveness_' . uniqid();
        $data = str_repeat('compressible data pattern ', 100);
        $client->set($key, $data);

        $stats_after = $client->getStatistics();
        $original_bytes = $stats_after['total_original_bytes'] - $stats_before['total_original_bytes'];
        $compressed_bytes = $stats_after['total_bytes_compressed'] - $stats_before['total_bytes_compressed'];

        $this->assertTrue(
            $compressed_bytes < $original_bytes,
            "Compressed size ($compressed_bytes) should be less than original ($original_bytes)"
        );

        $client->del($key);
        $client->close();
    }

    public function testCompressionSkipsSmallValues()
    {
        // Test that values below min_compression_size are not compressed
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: $this->getTLS(),
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                'min_compression_size' => 256
            ]
        );

        $stats_before = $client->getStatistics();

        $key = 'test_small_' . uniqid();
        $small_data = 'short';
        $client->set($key, $small_data);

        $stats_after = $client->getStatistics();

        $this->assertEquals(
            $stats_before['total_values_compressed'],
            $stats_after['total_values_compressed'],
            'Small value should not be compressed'
        );

        $this->assertTrue(
            $stats_after['compression_skipped_count'] > $stats_before['compression_skipped_count'],
            'Skip count should increase'
        );

        $client->del($key);
        $client->close();
    }

    public function testCompressionMultiBackendDecompression()
    {
        // Test that any client can decompress data from any backend
        $key1 = 'test_zstd_' . uniqid();
        $key2 = 'test_lz4_' . uniqid();
        $data1 = str_repeat('ZSTD data ', 100);
        $data2 = str_repeat('LZ4 data ', 100);

        // Client 1: Write with ZSTD
        $client1 = new ValkeyGlide();
        $client1->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: $this->getTLS(),
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD
            ]
        );
        $client1->set($key1, $data1);
        $client1->close();

        // Client 2: Write with LZ4
        $client2 = new ValkeyGlide();
        $client2->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: $this->getTLS(),
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_LZ4
            ]
        );
        $client2->set($key2, $data2);
        $client2->close();

        // Client 3: Read both with ZSTD config (should decompress both)
        $client3 = new ValkeyGlide();
        $client3->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: $this->getTLS(),
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD
            ]
        );

        $this->assertEquals($data1, $client3->get($key1), 'Should decompress ZSTD data');
        $this->assertEquals($data2, $client3->get($key2), 'Should decompress LZ4 data');

        $client3->del($key1);
        $client3->del($key2);
        $client3->close();
    }

    public function testCompressionBackwardsCompatibility()
    {
        // Test that compression-enabled client can read uncompressed data
        $key = 'test_uncompressed_' . uniqid();
        $data = str_repeat('uncompressed data ', 100);

        // Write uncompressed data
        $client_no_compression = new ValkeyGlide();
        $client_no_compression->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: $this->getTLS(),
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null
        );
        $client_no_compression->set($key, $data);
        $client_no_compression->close();

        // Read with compression-enabled client
        $client_with_compression = new ValkeyGlide();
        $client_with_compression->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: $this->getTLS(),
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD
            ]
        );

        $this->assertEquals($data, $client_with_compression->get($key), 'Should read uncompressed data');

        $client_with_compression->del($key);
        $client_with_compression->close();
    }

    public function testCompressionValidZSTDLevels()
    {
        $validLevels = [1, 3, 10, 22, -5];
        foreach ($validLevels as $level) {
            $client = new ValkeyGlide();
            $client->connect(
                addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
                use_tls: $this->getTLS(),
                advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
                compression: [
                    'enabled' => true,
                    'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                    'compression_level' => $level,
                    'min_compression_size' => 64
                ]
            );

            $key = "zstd_level_{$level}_" . uniqid();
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

    public function testCompressionValidLZ4Levels()
    {
        $validLevels = [-128, -10, 0, 1, 6, 12];
        foreach ($validLevels as $level) {
            $client = new ValkeyGlide();
            $client->connect(
                addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
                use_tls: $this->getTLS(),
                advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
                compression: [
                    'enabled' => true,
                    'backend' => ValkeyGlide::COMPRESSION_BACKEND_LZ4,
                    'compression_level' => $level,
                    'min_compression_size' => 64
                ]
            );

            $key = "lz4_level_{$level}_" . uniqid();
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

    public function testCompressionInvalidZSTDLevels()
    {
        $invalidLevels = [23, 100, -200000];
        foreach ($invalidLevels as $level) {
            try {
                $client = new ValkeyGlide();
                $client->connect(
                    addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
                    use_tls: $this->getTLS(),
                    advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
                    compression: [
                        'enabled' => true,
                        'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                        'compression_level' => $level,
                        'min_compression_size' => 64
                    ]
                );
                $client->close();
                $this->fail("Invalid ZSTD level {$level} should throw exception");
            } catch (Exception $e) {
                $msg = strtolower($e->getMessage());
                $this->assertTrue(str_contains($msg, 'compression') || str_contains($msg, 'level'));
            }
        }
    }

    public function testCompressionInvalidLZ4Levels()
    {
        $invalidLevels = [13, 100, -129, -1000];
        foreach ($invalidLevels as $level) {
            try {
                $client = new ValkeyGlide();
                $client->connect(
                    addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
                    use_tls: $this->getTLS(),
                    advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
                    compression: [
                        'enabled' => true,
                        'backend' => ValkeyGlide::COMPRESSION_BACKEND_LZ4,
                        'compression_level' => $level,
                        'min_compression_size' => 64
                    ]
                );
                $client->close();
                $this->fail("Invalid LZ4 level {$level} should throw exception");
            } catch (Exception $e) {
                $msg = strtolower($e->getMessage());
                $this->assertTrue(str_contains($msg, 'compression') || str_contains($msg, 'level'));
            }
        }
    }

    public function testCompressionDataTypes()
    {
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: $this->getTLS(),
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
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
            $key = "datatype_{$type}_" . uniqid();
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

    public function testCompressionEmptyValue()
    {
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: $this->getTLS(),
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                'min_compression_size' => 64
            ]
        );

        $key = 'empty_' . uniqid();
        $stats_before = $client->getStatistics();

        $this->assertTrue($client->set($key, ''));
        $this->assertEquals('', $client->get($key));

        $stats_after = $client->getStatistics();
        $this->assertGT($stats_before['compression_skipped_count'], $stats_after['compression_skipped_count']);
        $this->assertEquals($stats_before['total_values_compressed'], $stats_after['total_values_compressed']);

        $client->del($key);
        $client->close();
    }

    public function testCompressionVeryLargeValue()
    {
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: $this->getTLS(),
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                'min_compression_size' => 64
            ]
        );

        $key = 'large_' . uniqid();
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

    public function testCompressionWithTTL()
    {
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: $this->getTLS(),
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                'min_compression_size' => 64
            ]
        );

        $key = 'ttl_' . uniqid();
        $data = str_repeat('test', 250);
        $stats_before = $client->getStatistics();

        $this->assertTrue($client->set($key, $data));
        $this->assertTrue($client->expire($key, 10));
        $this->assertEquals($data, $client->get($key));

        $ttl = $client->ttl($key);
        $this->assertGT(0, $ttl);
        $this->assertLTE(10, $ttl);

        $stats_after = $client->getStatistics();
        $this->assertGT($stats_before['total_values_compressed'], $stats_after['total_values_compressed']);

        $client->del($key);
        $client->close();
    }

    public function testCompressionBatchOperations()
    {
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: $this->getTLS(),
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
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
            $key = "batch_{$i}_" . uniqid();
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

    public function testCompressionBatchMixedSizes()
    {
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: $this->getTLS(),
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                'min_compression_size' => 64
            ]
        );

        $keys = [];
        $stats_before = $client->getStatistics();

        // Small values (below threshold)
        for ($i = 0; $i < 10; $i++) {
            $key = "small_{$i}_" . uniqid();
            $keys[] = $key;
            $client->set($key, 'tiny');
        }

        // Large values (above threshold)
        for ($i = 0; $i < 20; $i++) {
            $key = "large_{$i}_" . uniqid();
            $keys[] = $key;
            $client->set($key, str_repeat('data', 250));
        }

        $stats_after = $client->getStatistics();
        $skipped = $stats_after['compression_skipped_count'] - $stats_before['compression_skipped_count'];
        $compressed = $stats_after['total_values_compressed'] - $stats_before['total_values_compressed'];

        $this->assertEquals(10, $skipped);
        $this->assertEquals(20, $compressed);

        $client->del(...$keys);
        $client->close();
    }

    public function testCompressionLargeBatchPayload()
    {
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: $this->getTLS(),
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                'min_compression_size' => 64
            ]
        );

        $numKeys = 1000;
        $keys = [];
        $value = str_repeat('data', 250);
        $stats_before = $client->getStatistics();

        for ($i = 0; $i < $numKeys; $i++) {
            $key = "payload_{$i}_" . uniqid();
            $keys[] = $key;
            $client->set($key, $value);
        }

        $stats_after = $client->getStatistics();
        $compressed = $stats_after['total_values_compressed'] - $stats_before['total_values_compressed'];
        $this->assertEquals($numKeys, $compressed);

        $bytesOriginal = $stats_after['total_original_bytes'] - $stats_before['total_original_bytes'];
        $bytesCompressed = $stats_after['total_bytes_compressed'] - $stats_before['total_bytes_compressed'];
        $this->assertLTE($bytesOriginal, $bytesCompressed);

        // Sample verification
        for ($i = 0; $i < $numKeys; $i += 100) {
            $this->assertEquals($value, $client->get($keys[$i]));
        }

        $client->del(...$keys);
        $client->close();
    }

    public function testOptReplyLiteralConstant()
    {
        $this->assertTrue(defined('ValkeyGlide::OPT_REPLY_LITERAL'));
        $this->assertEquals(8, ValkeyGlide::OPT_REPLY_LITERAL); // Same as PHPRedis
    }

    public function testOptReplyLiteralLegacyValue()
    {
        // 1 was OPT_REPLY_LITERAL before it moved to the PHPRedis value 8. setOption() still accepts it
        // with a bool value and emits E_DEPRECATED; an int value is PHPRedis OPT_SERIALIZER. While
        // OPT_REPLY_LITERAL was turned on through option 1, getOption(1) answers true and emits
        // E_DEPRECATED; otherwise, with OPT_REPORT_SERIALIZER on, it answers SERIALIZER_NONE, so Laravel
        // never sees a serializer. testOptSerializerDefault covers OPT_REPORT_SERIALIZER off.
        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlide::OPT_REPORT_SERIALIZER, true));
        $deprecations = [];
        set_error_handler(function (int $errno, string $errstr) use (&$deprecations): bool {
            $deprecations[] = $errstr;
            return true;
        }, E_DEPRECATED);

        try {
            $this->assertTrue($this->valkey_glide->setOption(1, true));
            $this->assertTrue($this->valkey_glide->getOption(ValkeyGlide::OPT_REPLY_LITERAL));
            $this->assertEquals(1, count($deprecations));
            $this->assertTrue($this->valkey_glide->getOption(1));
            $this->assertEquals(2, count($deprecations));

            $this->assertFalse($this->valkey_glide->setOption(1, 1)); // Redis::SERIALIZER_PHP
            $this->assertTrue($this->valkey_glide->getOption(ValkeyGlide::OPT_REPLY_LITERAL));
            $this->assertTrue($this->valkey_glide->getOption(1));
            $this->assertEquals(3, count($deprecations));

            $this->assertTrue($this->valkey_glide->setOption(1, false));
            $this->assertFalse($this->valkey_glide->getOption(ValkeyGlide::OPT_REPLY_LITERAL));
            $this->assertTrue(0 === $this->valkey_glide->getOption(1));
            $this->assertEquals(4, count($deprecations));

            // Setting OPT_SERIALIZER, or OPT_REPLY_LITERAL through its PHPRedis value, ends the legacy use
            $this->assertTrue($this->valkey_glide->setOption(1, true));
            $this->assertTrue($this->valkey_glide->setOption(1, 0));
            $this->assertTrue($this->valkey_glide->getOption(ValkeyGlide::OPT_REPLY_LITERAL));
            $this->assertTrue(0 === $this->valkey_glide->getOption(1));

            $this->assertTrue($this->valkey_glide->setOption(1, true));
            $this->assertTrue($this->valkey_glide->setOption(ValkeyGlide::OPT_REPLY_LITERAL, false));
            $this->assertTrue(0 === $this->valkey_glide->getOption(1));

            $this->assertTrue($this->valkey_glide->setOption(1, true));
            $this->assertTrue($this->valkey_glide->setOption(1, null)); // null is 0, as in PHPRedis
            $this->assertTrue(0 === $this->valkey_glide->getOption(1));
            $this->assertEquals(7, count($deprecations));
        } finally {
            restore_error_handler();
            $this->valkey_glide->setOption(ValkeyGlide::OPT_REPLY_LITERAL, false);
            $this->valkey_glide->setOption(ValkeyGlide::OPT_REPORT_SERIALIZER, false);
        }
    }

    public function testOptSerializer()
    {
        // Option 1 is PHPRedis OPT_SERIALIZER and 0 is SERIALIZER_NONE, but neither constant is defined
        // until the next major release, when getOption(1) answers 0 by default.
        $this->assertFalse(defined('ValkeyGlide::OPT_SERIALIZER'));
        $this->assertFalse(defined('ValkeyGlide::SERIALIZER_NONE'));

        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlide::OPT_REPORT_SERIALIZER, true));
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
            $this->assertTrue($this->valkey_glide->setOption(ValkeyGlide::OPT_REPLY_LITERAL, true));
            $this->assertTrue(0 === $this->valkey_glide->getOption(1));
            $this->assertTrue($this->valkey_glide->getOption(ValkeyGlide::OPT_REPLY_LITERAL));

            $this->assertEquals([], $deprecations);
        } finally {
            restore_error_handler();
            $this->valkey_glide->setOption(ValkeyGlide::OPT_REPLY_LITERAL, false);
            $this->valkey_glide->setOption(ValkeyGlide::OPT_REPORT_SERIALIZER, false);
        }
    }

    public function testOptReportSerializer()
    {
        $this->assertEquals(102, ValkeyGlide::OPT_REPORT_SERIALIZER); // GLIDE-only
        $this->assertFalse($this->valkey_glide->getOption(ValkeyGlide::OPT_REPORT_SERIALIZER));

        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlide::OPT_REPORT_SERIALIZER, true));
        $this->assertTrue($this->valkey_glide->getOption(ValkeyGlide::OPT_REPORT_SERIALIZER));

        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlide::OPT_REPORT_SERIALIZER, false));
        $this->assertFalse($this->valkey_glide->getOption(ValkeyGlide::OPT_REPORT_SERIALIZER));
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
            $this->assertTrue($this->valkey_glide->setOption(ValkeyGlide::OPT_REPLY_LITERAL, true));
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
            $this->assertTrue($this->valkey_glide->setOption(ValkeyGlide::OPT_REPORT_SERIALIZER, true));
            $this->assertTrue(0 === $this->valkey_glide->getOption(1));
            $this->assertEquals(6, count($deprecations));
            $this->assertTrue($this->valkey_glide->setOption(ValkeyGlide::OPT_REPORT_SERIALIZER, false));
            $this->assertTrue(false === $this->valkey_glide->getOption(1));
            $this->assertEquals(7, count($deprecations));
        } finally {
            restore_error_handler();
            $this->valkey_glide->setOption(ValkeyGlide::OPT_REPLY_LITERAL, false);
            $this->valkey_glide->setOption(ValkeyGlide::OPT_REPORT_SERIALIZER, false);
        }

        // An error handler that throws on the notice makes getOption(1) throw
        set_error_handler(function (int $errno, string $errstr): bool {
            throw new ErrorException($errstr, 0, $errno);
        }, E_DEPRECATED);
        try {
            $this->assertThrowsMatch($this->valkey_glide, function (ValkeyGlide $client) {
                $client->getOption(1);
            }, '/will return 0/');
        } finally {
            restore_error_handler();
        }

        // The answer is the setting before the notice, even if the handler changes it
        $client = $this->valkey_glide;
        set_error_handler(function () use ($client): bool {
            $client->setOption(ValkeyGlide::OPT_REPLY_LITERAL, true);
            return true;
        }, E_DEPRECATED);
        try {
            $this->assertTrue(false === $client->getOption(1));
            $this->assertTrue($client->getOption(ValkeyGlide::OPT_REPLY_LITERAL));
        } finally {
            restore_error_handler();
            $client->setOption(ValkeyGlide::OPT_REPLY_LITERAL, false);
        }
    }

    public function testOptCompression()
    {
        $this->assertEquals(7, ValkeyGlide::OPT_COMPRESSION); // Same as PHPRedis
        $this->assertTrue(ValkeyGlide::COMPRESSION_NONE === 0); // Same as PHPRedis

        $this->assertTrue(ValkeyGlide::COMPRESSION_NONE === $this->valkey_glide->getOption(ValkeyGlide::OPT_COMPRESSION));
        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlide::OPT_COMPRESSION, ValkeyGlide::COMPRESSION_NONE));

        // GLIDE has no PHPRedis compression: 1 is Redis::COMPRESSION_LZF, 2 ZSTD, 3 LZ4
        foreach ([1, 2, 3] as $compression) {
            $this->assertFalse($this->valkey_glide->setOption(ValkeyGlide::OPT_COMPRESSION, $compression));
        }
        $this->assertTrue(ValkeyGlide::COMPRESSION_NONE === $this->valkey_glide->getOption(ValkeyGlide::OPT_COMPRESSION));
    }

    public function testLaravelPackingChecksWithAliasedClient()
    {
        // Laravel's PacksPhpRedisValues::serialized() and compressed(), with Redis aliased to ValkeyGlide
        // by registerPHPRedisAliases(). OPT_SERIALIZER is not defined, so serialized() stays false
        // without OPT_REPORT_SERIALIZER and without a deprecation notice, as before.
        $deprecations = [];
        set_error_handler(function (int $errno, string $errstr) use (&$deprecations): bool {
            $deprecations[] = $errstr;
            return true;
        }, E_DEPRECATED);

        try {
            $serialized = defined('ValkeyGlide::OPT_SERIALIZER') &&
                $this->valkey_glide->getOption(constant('ValkeyGlide::OPT_SERIALIZER')) !==
                constant('ValkeyGlide::SERIALIZER_NONE');
            $compressed = defined('ValkeyGlide::OPT_COMPRESSION') &&
                $this->valkey_glide->getOption(ValkeyGlide::OPT_COMPRESSION) !== ValkeyGlide::COMPRESSION_NONE;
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
        $credentials = null;
        if ($this->getAuth()) {
            $this->getAuthParts($user, $pass);
            $credentials = ['password' => $pass];
            if ($user) {
                $credentials['username'] = $user;
            }
        }
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: $this->getTLS(),
            credentials: $credentials,
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
            compression: ['enabled' => true, 'min_compression_size' => 64]
        );

        try {
            $this->assertTrue(ValkeyGlide::COMPRESSION_NONE === $client->getOption(ValkeyGlide::OPT_COMPRESSION));
            $this->assertFalse($client->setOption(ValkeyGlide::OPT_COMPRESSION, 2));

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
        $client->setOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR, true);
        $client->close();
        foreach (['_serialize', '_pack', '_unserialize', '_unpack'] as $method) {
            $this->assertTrue('value' === $client->$method('value'));
        }
    }

    public function testOptReplyLiteralLegacyValueThrowingHandler()
    {
        // An error handler that throws on the deprecation notice makes setOption(1, ...) throw, and the
        // setting must stay as it was.
        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlide::OPT_REPORT_SERIALIZER, true));
        set_error_handler(function (int $errno, string $errstr): bool {
            throw new ErrorException($errstr, 0, $errno);
        }, E_DEPRECATED);

        try {
            $this->assertThrowsMatch($this->valkey_glide, function (ValkeyGlide $client) {
                $client->setOption(1, true);
            }, '/Option 1 is deprecated/');
            $this->assertFalse($this->valkey_glide->getOption(ValkeyGlide::OPT_REPLY_LITERAL));
            $this->assertTrue(0 === $this->valkey_glide->getOption(1));

            // getOption(1) throws the same way while OPT_REPLY_LITERAL is on through option 1
            set_error_handler(fn (): bool => true, E_DEPRECATED);
            try {
                $this->assertTrue($this->valkey_glide->setOption(1, true));
            } finally {
                restore_error_handler();
            }
            $this->assertThrowsMatch($this->valkey_glide, function (ValkeyGlide $client) {
                $client->getOption(1);
            }, '/Option 1 is deprecated/');
        } finally {
            restore_error_handler();
            $this->valkey_glide->setOption(ValkeyGlide::OPT_REPLY_LITERAL, false);
            $this->valkey_glide->setOption(ValkeyGlide::OPT_REPORT_SERIALIZER, false);
        }
    }

    public function testSetOptionGetOption()
    {
        $this->assertFalse($this->valkey_glide->getOption(ValkeyGlide::OPT_REPLY_LITERAL));

        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlide::OPT_REPLY_LITERAL, true));
        $this->assertTrue($this->valkey_glide->getOption(ValkeyGlide::OPT_REPLY_LITERAL));

        $this->assertTrue($this->valkey_glide->setOption(ValkeyGlide::OPT_REPLY_LITERAL, false));
        $this->assertFalse($this->valkey_glide->getOption(ValkeyGlide::OPT_REPLY_LITERAL));
    }

    public function testSetOptionInvalidOption()
    {
        $this->assertFalse($this->valkey_glide->setOption(9999, true));
    }

    public function testGetOptionInvalidOption()
    {
        $this->assertFalse($this->valkey_glide->getOption(9999));
    }

    public function testOptReplyLiteralWithSet()
    {
        $key = 'test_opt_reply_literal_' . uniqid();

        try {
            $result = $this->valkey_glide->set($key, 'value1');
            $this->assertTrue($result);
            $this->assertIsBool($result);

            $this->valkey_glide->setOption(ValkeyGlide::OPT_REPLY_LITERAL, true);

            $result = $this->valkey_glide->set($key, 'value2');
            $this->assertEquals('OK', $result);
            $this->assertIsString($result);
            $this->assertEquals('value2', $this->valkey_glide->get($key));

            $this->valkey_glide->setOption(ValkeyGlide::OPT_REPLY_LITERAL, false);
            $result = $this->valkey_glide->set($key, 'value3');
            $this->assertTrue($result);
        } finally {
            $this->valkey_glide->setOption(ValkeyGlide::OPT_REPLY_LITERAL, false);
            $this->valkey_glide->del($key);
        }
    }

    public function testOptReplyLiteralWithMset()
    {
        $key1 = 'test_mset_opt_1_' . uniqid();
        $key2 = 'test_mset_opt_2_' . uniqid();

        try {
            $result = $this->valkey_glide->mset([$key1 => 'val1', $key2 => 'val2']);
            $this->assertTrue($result);

            $this->valkey_glide->setOption(ValkeyGlide::OPT_REPLY_LITERAL, true);

            $result = $this->valkey_glide->mset([$key1 => 'val3', $key2 => 'val4']);
            $this->assertEquals('OK', $result);
        } finally {
            $this->valkey_glide->setOption(ValkeyGlide::OPT_REPLY_LITERAL, false);
            $this->valkey_glide->del($key1, $key2);
        }
    }

    public function testOptReplyLiteralWithSetex()
    {
        $key = 'test_setex_opt_' . uniqid();

        try {
            $result = $this->valkey_glide->setex($key, 100, 'value1');
            $this->assertTrue($result);

            $this->valkey_glide->setOption(ValkeyGlide::OPT_REPLY_LITERAL, true);

            $result = $this->valkey_glide->setex($key, 100, 'value2');
            $this->assertEquals('OK', $result);
        } finally {
            $this->valkey_glide->setOption(ValkeyGlide::OPT_REPLY_LITERAL, false);
            $this->valkey_glide->del($key);
        }
    }

    // ==================== Compression Tests for Supported Commands ====================

    /**
     * Shared compression-enabled client for compression tests
     */
    private ?ValkeyGlide $compressedClient = null;

    /**
     * Get or create the shared compression-enabled standalone client
     */
    private function getCompressedClient(): ValkeyGlide
    {
        if ($this->compressedClient === null) {
            $this->compressedClient = new ValkeyGlide();
            $this->compressedClient->connect(
                addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
                use_tls: $this->getTLS(),
                advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null,
                compression: [
                    'enabled' => true,
                    'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                    'min_compression_size' => 64
                ]
            );
        }
        return $this->compressedClient;
    }

    public function testCompressionMsetMget()
    {
        $client = $this->getCompressedClient();
        $data = str_repeat('compressible_data_', 100);
        $key1 = 'compression_mset_1_' . uniqid();
        $key2 = 'compression_mset_2_' . uniqid();
        $key3 = 'compression_mset_3_' . uniqid();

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

    public function testCompressionMsetnx()
    {
        $client = $this->getCompressedClient();
        $data = str_repeat('msetnx_data_', 100);
        $key1 = 'compression_msetnx_1_' . uniqid();
        $key2 = 'compression_msetnx_2_' . uniqid();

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

            // MSETNX should fail if any key exists
            $key3 = 'compression_msetnx_3_' . uniqid();
            $result = $client->msetnx([
                $key1 => 'new_value',
                $key3 => $data . '_3'
            ]);
            $this->assertFalse($result);

            // Original value should be unchanged
            $this->assertEquals($data . '_1', $client->get($key1));
        } finally {
            $client->del($key1, $key2, $key3);
        }
    }

    public function testCompressionGetex()
    {
        $client = $this->getCompressedClient();
        $data = str_repeat('getex_data_', 100);
        $key = 'compression_getex_' . uniqid();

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

            // GETEX with PX option
            $result = $client->getex($key, ['PX' => 50000]);
            $this->assertEquals($data, $result);
            $this->assertBetween($client->pttl($key), 45000, 50000);

            // GETEX with PERSIST option
            $result = $client->getex($key, ['PERSIST' => true]);
            $this->assertEquals($data, $result);
            $this->assertEquals(-1, $client->ttl($key));
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionGetdel()
    {
        $client = $this->getCompressedClient();
        $data = str_repeat('getdel_data_', 100);
        $key = 'compression_getdel_' . uniqid();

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

    public function testCompressionSetexViaRawCommand()
    {
        $client = $this->getCompressedClient();
        $data = str_repeat('setex_data_', 100);
        $key = 'compression_setex_raw_' . uniqid();

        try {
            $stats_before = $client->getStatistics();

            // SETEX via rawCommand
            $result = $client->rawCommand('SETEX', $key, '10', $data);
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

    public function testCompressionPsetexViaRawCommand()
    {
        $client = $this->getCompressedClient();
        $data = str_repeat('psetex_data_', 100);
        $key = 'compression_psetex_raw_' . uniqid();

        try {
            $stats_before = $client->getStatistics();

            // PSETEX via rawCommand
            $result = $client->rawCommand('PSETEX', $key, '10000', $data);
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

    public function testCompressionSetnxViaRawCommand()
    {
        $client = $this->getCompressedClient();
        $data = str_repeat('setnx_data_', 100);
        $key = 'compression_setnx_raw_' . uniqid();

        try {
            $stats_before = $client->getStatistics();

            // SETNX via rawCommand (key doesn't exist)
            $result = $client->rawCommand('SETNX', $key, $data);
            $this->assertEquals(1, $result);

            $stats_after = $client->getStatistics();
            $this->assertGT(
                $stats_before['total_values_compressed'],
                $stats_after['total_values_compressed']
            );

            // Verify value
            $this->assertEquals($data, $client->get($key));

            // SETNX should fail if key exists
            $result = $client->rawCommand('SETNX', $key, 'new_value');
            $this->assertEquals(0, $result);

            // Original value unchanged
            $this->assertEquals($data, $client->get($key));
        } finally {
            $client->del($key);
        }
    }

    // ==================== Compression Tests for Blocked/Incompatible Commands ====================
    // These commands return false when compression is enabled (PHPRedis compatibility)

    public function testCompressionBlockedAppend()
    {
        $client = $this->getCompressedClient();
        $data = str_repeat('append_data_', 100);
        $key = 'compression_blocked_append_' . uniqid();

        try {
            $client->set($key, $data);
            $result = $client->append($key, ' suffix');
            $this->assertFalse($result, 'APPEND should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionBlockedDelIfEq()
    {
        if (!$this->compare_major_version_number(9)) {
            $this->markTestSkipped('DELIFEQ requires Valkey 9.0.0+ (current: ' . $this->version . ')');
        }

        $client = $this->getCompressedClient();
        // Keep the value below the compression threshold so a regression that removes the
        // compression guard would make DELIFEQ match and delete the key.
        $data = 'delifeq_data';
        $key = 'compression_blocked_delifeq_' . uniqid();

        try {
            $client->set($key, $data);
            $this->assertTrue($client->clearLastError());
            $result = $client->delIfEq($key, $data);
            $this->assertFalse($result, 'DELIFEQ should return false when compression is enabled');
            $this->assertStringContains('incompatible with compression', (string) $client->getLastError());
            $this->assertEquals($data, $client->get($key), 'DELIFEQ should not delete the key when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionBlockedDelEx()
    {
        if (!$this->minVersionCheck('9.2.0')) {
            $this->markTestSkipped('DELEX requires Valkey 9.2.0+ (current: ' . $this->version . ')');
        }

        $client = $this->getCompressedClient();
        // Keep the value below the compression threshold so a regression that removes the
        // compression guard would make DELEX match and delete the key.
        $data = 'delex_data';
        $key = 'compression_blocked_delex_' . uniqid();

        try {
            $client->set($key, $data);
            $this->assertTrue($client->clearLastError());
            $result = $client->delex($key, ['IFEQ' => $data]);
            $this->assertFalse($result, 'DELEX should return false when compression is enabled');
            $this->assertStringContains('incompatible with compression', (string) $client->getLastError());
            $this->assertEquals($data, $client->get($key), 'DELEX should not delete the key when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionBlockedSetIfEq()
    {
        if (!$this->is_valkey || !$this->minVersionCheck('8.1.0')) {
            $this->markTestSkipped('SET IFEQ requires Valkey 8.1.0+ (current: ' . $this->version . ')');
        }

        $client = $this->getCompressedClient();
        // Keep the value below the compression threshold so a regression that removes the
        // compression guard would make IFEQ match and overwrite the key.
        $data = 'setifeq_data';
        $key = 'compression_blocked_setifeq_' . uniqid();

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

    public function testCompressionBlockedSetIfNe()
    {
        if (!$this->is_valkey || !$this->minVersionCheck('9.2.0')) {
            $this->markTestSkipped('SET IFNE requires Valkey 9.2.0+ (current: ' . $this->version . ')');
        }

        $client = $this->getCompressedClient();

        // Compare against a different value, so a regression that removes the compression guard
        // would make IFNE match and overwrite the key.
        $data = 'setifne_data';
        $key = 'compression_blocked_setifne_' . uniqid();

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

    public function testCompressionBlockedGetrange()
    {
        $client = $this->getCompressedClient();
        $data = str_repeat('getrange_data_', 100);
        $key = 'compression_blocked_getrange_' . uniqid();

        try {
            $client->set($key, $data);
            $result = $client->getRange($key, 0, 10);
            $this->assertFalse($result, 'GETRANGE should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionBlockedSetrange()
    {
        $client = $this->getCompressedClient();
        $data = str_repeat('setrange_data_', 100);
        $key = 'compression_blocked_setrange_' . uniqid();

        try {
            $client->set($key, $data);
            $result = $client->setRange($key, 0, 'replaced');
            $this->assertFalse($result, 'SETRANGE should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionBlockedStrlen()
    {
        $client = $this->getCompressedClient();
        $data = str_repeat('strlen_data_', 100);
        $key = 'compression_blocked_strlen_' . uniqid();

        try {
            $client->set($key, $data);
            $result = $client->strlen($key);
            $this->assertFalse($result, 'STRLEN should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionBlockedIncr()
    {
        $client = $this->getCompressedClient();
        $key = 'compression_blocked_incr_' . uniqid();

        try {
            $client->set($key, '100');
            $result = $client->incr($key);
            $this->assertFalse($result, 'INCR should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionBlockedIncrby()
    {
        $client = $this->getCompressedClient();
        $key = 'compression_blocked_incrby_' . uniqid();

        try {
            $client->set($key, '100');
            $result = $client->incrBy($key, 10);
            $this->assertFalse($result, 'INCRBY should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionBlockedIncrbyfloat()
    {
        $client = $this->getCompressedClient();
        $key = 'compression_blocked_incrbyfloat_' . uniqid();

        try {
            $client->set($key, '100.5');
            $result = $client->incrByFloat($key, 1.5);
            $this->assertFalse($result, 'INCRBYFLOAT should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionBlockedDecr()
    {
        $client = $this->getCompressedClient();
        $key = 'compression_blocked_decr_' . uniqid();

        try {
            $client->set($key, '100');
            $result = $client->decr($key);
            $this->assertFalse($result, 'DECR should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionBlockedDecrby()
    {
        $client = $this->getCompressedClient();
        $key = 'compression_blocked_decrby_' . uniqid();

        try {
            $client->set($key, '100');
            $result = $client->decrBy($key, 10);
            $this->assertFalse($result, 'DECRBY should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionBlockedGetbit()
    {
        $client = $this->getCompressedClient();
        $key = 'compression_blocked_getbit_' . uniqid();

        try {
            $client->set($key, 'hello');
            $result = $client->getBit($key, 0);
            $this->assertFalse($result, 'GETBIT should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionBlockedSetbit()
    {
        $client = $this->getCompressedClient();
        $key = 'compression_blocked_setbit_' . uniqid();

        try {
            $client->set($key, 'hello');
            $result = $client->setBit($key, 7, 1);
            $this->assertFalse($result, 'SETBIT should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionBlockedBitcount()
    {
        $client = $this->getCompressedClient();
        $key = 'compression_blocked_bitcount_' . uniqid();

        try {
            $client->set($key, 'hello');
            $result = $client->bitCount($key);
            $this->assertFalse($result, 'BITCOUNT should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    // ==================== Blocked Commands via rawCommand ====================

    public function testCompressionBlockedIncrViaRawCommand()
    {
        $client = $this->getCompressedClient();
        $key = 'compression_blocked_incr_raw_' . uniqid();

        try {
            $client->set($key, '100');
            $result = $client->rawCommand('INCR', $key);
            $this->assertFalse($result, 'INCR via rawCommand should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionBlockedAppendViaRawCommand()
    {
        $client = $this->getCompressedClient();
        $data = str_repeat('append_raw_', 100);
        $key = 'compression_blocked_append_raw_' . uniqid();

        try {
            $client->set($key, $data);
            $result = $client->rawCommand('APPEND', $key, ' suffix');
            $this->assertFalse($result, 'APPEND via rawCommand should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    public function testCompressionBlockedStrlenViaRawCommand()
    {
        $client = $this->getCompressedClient();
        $data = str_repeat('strlen_raw_', 100);
        $key = 'compression_blocked_strlen_raw_' . uniqid();

        try {
            $client->set($key, $data);
            $result = $client->rawCommand('STRLEN', $key);
            $this->assertFalse($result, 'STRLEN via rawCommand should return false when compression is enabled');
        } finally {
            $client->del($key);
        }
    }

    // ==================== max_decompressed_size Tests ====================

    /**
     * Test that max_decompressed_size parameter is accepted in compression config
     */
    public function testCompressionMaxDecompressedSizeConfig()
    {
        // Test with explicit max_decompressed_size
        $client = new ValkeyGlide();
        $client->connect($this->getHost(), $this->getPort(), compression: [
            'enabled' => true,
            'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
            'min_compression_size' => 64,
            'max_decompressed_size' => 1024 * 1024 // 1MB
        ]);

        $key = 'compression_max_size_config_' . uniqid();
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
     * Test that max_decompressed_size works with LZ4 backend
     */
    public function testCompressionMaxDecompressedSizeLZ4()
    {
        $client = new ValkeyGlide();
        $client->connect($this->getHost(), $this->getPort(), compression: [
            'enabled' => true,
            'backend' => ValkeyGlide::COMPRESSION_BACKEND_LZ4,
            'min_compression_size' => 64,
            'max_decompressed_size' => 10 * 1024 * 1024 // 10MB
        ]);

        $key = 'compression_max_size_lz4_' . uniqid();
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
     * Test that max_decompressed_size defaults work (no explicit value)
     */
    public function testCompressionMaxDecompressedSizeDefault()
    {
        // Create client without explicit max_decompressed_size - should use default (512MB)
        $client = new ValkeyGlide();
        $client->connect($this->getHost(), $this->getPort(), compression: [
            'enabled' => true,
            'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
            'min_compression_size' => 64
            // max_decompressed_size not specified - uses default
        ]);

        $key = 'compression_max_size_default_' . uniqid();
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
     * Test max_decompressed_size with large value (within limit)
     */
    public function testCompressionMaxDecompressedSizeLargeValue()
    {
        $client = new ValkeyGlide();
        $client->connect($this->getHost(), $this->getPort(), compression: [
            'enabled' => true,
            'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
            'min_compression_size' => 64,
            'max_decompressed_size' => 5 * 1024 * 1024 // 5MB limit
        ]);

        $key = 'compression_max_size_large_' . uniqid();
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

    /* A client like newInstance()'s with a 150 ms request timeout */
    private function newClientWithShortTimeout(): ValkeyGlide
    {
        $credentials = null;
        if ($this->getAuth()) {
            $this->getAuthParts($user, $pass);
            $credentials = ['password' => $pass];
            if ($user) {
                $credentials['username'] = $user;
            }
        }
        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: (bool) $this->getTLS(),
            credentials: $credentials,
            request_timeout: 150,
            advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null
        );
        return $client;
    }

    /* The server's process id, to stop it so requests with a 150 ms timeout time out; skips the
     * test unless it runs on this host */
    private function stoppableServer(): array
    {
        $info = $this->valkey_glide->info('server');
        return $this->requireLocalServers(isset($info['process_id'])
            ? $this->localServerPids([(int) $info['tcp_port'] => (int) $info['process_id']])
            : null, 'the server');
    }

    public function testThrowOnIoErrorOption()
    {
        $client = $this->newInstance();
        $this->assertEquals(100, ValkeyGlide::OPT_THROW_ON_IO_ERROR);
        $this->assertFalse($client->getOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR));
        $this->assertTrue($client->setOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR, true));
        $this->assertTrue($client->getOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR));
        $this->assertTrue($client->setOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR, false));
        $this->assertFalse($client->getOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR));
        $client->close();
    }

    /* By default a timed-out request returns false and sets the last error (#523) */
    public function testIoErrorReturnsFalseByDefault()
    {
        $pids = $this->stoppableServer();
        $client = $this->newClientWithShortTimeout();
        try {
            $this->whileStopped($pids, function () use ($client) {
                $this->assertFalse($client->get('io_error_key'));
                $this->assertStringContains('timed out', $client->getLastError());
            });
        } finally {
            $client->close();
        }
    }

    /* With OPT_THROW_ON_IO_ERROR a timed-out request throws; server errors still return false */
    public function testThrowOnIoErrorThrowsOnTimeout()
    {
        $key = 'io_error_' . uniqid();
        $list = $key . ':list';
        $pids = $this->stoppableServer();
        $client = $this->newClientWithShortTimeout();
        $client->setOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR, true);
        try {
            $this->whileStopped($pids, function () use ($client, $key) {
                $this->assertThrowsTimeout(fn () => $client->set($key, 'while stopped'));
                $this->assertStringContains('timed out', $client->getLastError());
                $this->assertThrowsTimeout(fn () => $client->multi()->set($key, 'v')->get($key)->exec());
                /* A later call that sends no request does not throw for the earlier timeout */
                $this->assertIsArray($client->getStatistics());
            });
            $client->close();

            /* The timed-out set may still run once the server resumes; a server error reply is
             * not an I/O error */
            $other = $this->newInstance();
            $other->setOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR, true);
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
     * A nested call on the same object whose request times out throws inside it only: the outer
     * call, which made the nested call from its argument's __toString(), still returns its own
     * result. A subscribe callback cannot be the vehicle: it may send only unsubscribe commands,
     * and UNSUBSCRIBE is not subject to the request timeout.
     */
    public function testThrowOnIoErrorNestedCallKeepsOuterResult()
    {
        $key = 'io_error_nested_' . uniqid();
        $pids = $this->stoppableServer();
        $client = $this->newClientWithShortTimeout();
        $client->setOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR, true);
        $nested = null;
        $value = new class (function () use ($client, $key, $pids, &$nested) {
            $this->whileStopped($pids, function () use ($client, $key, &$nested) {
                try {
                    $client->get($key);
                } catch (ValkeyGlideException $e) {
                    $nested = $e;
                }
            });
            /* The outer mset() has a 150 ms timeout: wait until the resumed server answers */
            $this->valkey_glide->ping();
            return 'outer value';
        }) {
            public function __construct(private Closure $to_string)
            {
            }

            public function __toString(): string
            {
                return ($this->to_string)();
            }
        };
        try {
            $this->assertTrue($client->mset([$key => $value]));
            $this->assertTrue($nested instanceof ValkeyGlideException, 'The nested get() should throw');
            $this->assertStringContains('timed out', $nested?->getMessage() ?? '');
            $this->assertEquals(2, $nested?->getCode());
            $this->assertEquals('outer value', $this->valkey_glide->get($key));
        } finally {
            $client->close();
            $this->valkey_glide->del($key);
        }
    }

    /*
     * publish(), pubsub() and fcall() throw their own exception on any failure, whatever
     * OPT_THROW_ON_IO_ERROR says. With the option on, a timeout gives that exception the
     * Timeout error type (2) as its code; with the option off, and for other failures, the
     * code stays 0.
     */
    public function testThrowOnIoErrorSetsCodeOnCommandsThatThrow()
    {
        $channel = 'io_error_channel_' . uniqid();
        $pids = $this->stoppableServer();
        $client = $this->newClientWithShortTimeout();
        $client->setOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR, true);
        try {
            $this->whileStopped($pids, function () use ($client, $channel) {
                $this->assertThrowsTimeout(fn () => $client->publish($channel, 'message'));
                $this->assertThrowsTimeout(fn () => $client->pubsub('numsub', [$channel]));
                $this->assertThrowsTimeout(fn () => $client->fcall('io_error_no_such_function', []));
            });

            $client->setOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR, false);
            $this->whileStopped($pids, function () use ($client, $channel) {
                $this->assertThrowsWithCode(fn () => $client->publish($channel, 'message'), 0, 'timed out');
            });
            $client->close();

            /* With the option on, failures that record no I/O error keep code 0 */
            $other = $this->newInstance();
            $other->setOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR, true);
            try {
                $this->assertEquals(0, $other->publish($channel, 'message'));
                $this->assertThrowsWithCode(
                    fn () => $other->fcall('io_error_no_such_function', []),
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

    /* Connects $client the way newInstance() does, with connect() or pconnect() */
    private function connectLikeNewInstance(
        ValkeyGlide $client,
        string $method = 'connect',
        ?string $persistent_id = null,
        array $extra = []
    ): void {
        $credentials = null;
        if ($this->getAuth()) {
            $this->getAuthParts($user, $pass);
            $credentials = ['password' => $pass];
            if ($user) {
                $credentials['username'] = $user;
            }
        }
        $advanced = ['connection_timeout' => self::CONNECTION_TIMEOUT_MS];
        if ($this->getTLS()) {
            $advanced['tls_config'] = ['use_insecure_tls' => true];
        }
        $client->$method(
            ...$extra,
            persistent_id: $persistent_id,
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            use_tls: (bool) $this->getTLS(),
            credentials: $credentials,
            advanced_config: $advanced
        );
    }

    /*
     * With OPT_THROW_ON_IO_ERROR, a command on a closed client throws instead of returning false
     * like a cache miss (#523)
     */
    public function testCommandOnClosedClientThrows()
    {
        $key = 'closed_client_' . uniqid();
        $client = $this->newInstance();
        $client->setOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR, true);
        $this->assertTrue($client->set($key, 'before'));
        $this->assertTrue($client->close());

        $commands = [
            'get' => fn () => $client->get($key),
            'set' => fn () => $client->set($key, 'after'),
            'multi' => fn () => $client->multi(),
            'rawcommand' => fn () => $client->rawcommand('GET', $key),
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

        /* connect() makes the client usable again; the refused set wrote nothing */
        $this->connectLikeNewInstance($client);
        $this->assertEquals('before', $client->get($key));
        $this->assertEquals(1, $client->del($key));
        $client->close();
    }

    /* A pconnect() client closed by close() throws too, and pconnect() makes it usable again */
    public function testCommandOnClosedPersistentClientThrows()
    {
        $key = 'closed_persistent_' . uniqid();
        $persistent_id = 'closed_persistent_' . uniqid();
        $client = new ValkeyGlide();
        $client->setOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR, true);
        $this->connectLikeNewInstance($client, 'pconnect', $persistent_id);
        $this->assertTrue($client->set($key, 'before'));
        $this->assertTrue($client->close());
        $this->assertThrowsGlideException('Client is closed', fn () => $client->get($key));

        $this->connectLikeNewInstance($client, 'pconnect', $persistent_id);
        $this->assertEquals('before', $client->get($key));
        $this->assertEquals(1, $client->del($key));
        $client->close();
    }

    /*
     * A failed connect() after close() leaves the client closed: no connect has succeeded since
     * close(), so a command still throws "Client is closed", not "Client is not connected".
     */
    public function testCommandAfterFailedReconnectThrowsClosed()
    {
        $client = $this->newInstance();
        $client->setOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR, true);
        $this->assertTrue($client->close());

        $failed = false;
        try {
            $client->connect(
                addresses: [['host' => $this->getHost(), 'port' => 1]],
                advanced_config: ['connection_timeout' => 500]
            );
        } catch (ValkeyGlideException $e) {
            $failed = true;
        }
        $this->assertTrue($failed, 'connect() to a closed port must fail');
        $this->assertThrowsGlideException('Client is closed', fn () => $client->get('key'));
    }

    public function testCommandBeforeConnectThrows()
    {
        $client = new ValkeyGlide();
        $client->setOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR, true);
        $this->assertThrowsGlideException('Client is not connected', fn () => $client->get('key'));
        $this->assertNull($client->getLastError());
        $this->assertIsArray($client->getStatistics());

        /* close() without a connection marks the client closed */
        $this->assertTrue($client->close());
        $this->assertThrowsGlideException('Client is closed', fn () => $client->get('key'));
    }

    /* Every way of calling a method reaches the check, as with the fork guard */
    public function testCommandOnClosedClientThrowsOnEveryCallPath()
    {
        $client = new class () extends ValkeyGlide {
            public function get($key): mixed
            {
                return parent::get($key);
            }

            public function viaThis($key): mixed
            {
                return $this->exists($key);
            }
        };
        $this->connectLikeNewInstance($client);
        $client->setOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR, true);
        $callable = $client->get(...);
        $base_callable = $client->exists(...);
        $client->close();

        $calls = [
            'override' => fn () => $client->get('key'),
            'via $this' => fn () => $client->viaThis('key'),
            'call_user_func' => fn () => call_user_func([$client, 'get'], 'key'),
            'call_user_func base' => fn () => call_user_func([$client, 'exists'], 'key'),
            'call_user_func_array' => fn () => call_user_func_array([$client, 'exists'], ['key']),
            'reflection' => fn () => (new ReflectionMethod($client, 'exists'))->invoke($client, 'key'),
            'first-class callable' => fn () => $callable('key'),
            'first-class callable base' => fn () => $base_callable('key'),
            'Closure::fromCallable' => fn () => Closure::fromCallable([$client, 'exists'])('key'),
        ];
        foreach ($calls as $name => $call) {
            $this->assertThrowsGlideException('Client is closed', $call, $name);
        }
    }

    /*
     * Without OPT_THROW_ON_IO_ERROR, a command on a closed or never-connected client returns false
     * as before and raises E_DEPRECATED: a later major release throws.
     * TODO(#574): remove the *DeprecatedByDefault tests in 2.0.
     */
    public function testCommandOnClosedClientDeprecatedByDefault()
    {
        $key = 'closed_default_' . uniqid();
        $client = $this->newInstance();
        $this->assertFalse($client->getOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR));
        $this->assertTrue($client->set($key, 'before'));
        $this->assertTrue($client->close());

        [$result, $msgs] = $this->callCollectingDeprecations(fn () => $client->set($key, 'after'));
        $this->assertFalse($result);
        $this->assertCount(1, $msgs);
        $this->assertStringContains('Client is closed: calling a command on it is deprecated', $msgs[0]);
        $this->assertStringContains('OPT_THROW_ON_IO_ERROR', $msgs[0]);

        [$result, $msgs] = $this->callCollectingDeprecations(fn () => (new ValkeyGlide())->get($key));
        $this->assertFalse($result);
        $this->assertCount(1, $msgs);
        $this->assertStringContains('Client is not connected: calling a command on it is deprecated', $msgs[0]);

        /* An error handler that throws on the notice stops the call */
        set_error_handler(function ($errno, $errstr) {
            throw new ErrorException($errstr, 0, $errno);
        }, E_DEPRECATED);
        try {
            $client->get($key);
            $this->fail('The error handler must have thrown');
        } catch (ErrorException $e) {
            $this->assertStringContains('Client is closed', $e->getMessage());
        } finally {
            restore_error_handler();
        }

        /* The refused set wrote nothing */
        $this->connectLikeNewInstance($client);
        $this->assertEquals('before', $client->get($key));
        $this->assertEquals(1, $client->del($key));
        $client->close();
    }

    /* A destructor that closes its client and then uses it gets false, not an exception */
    public function testDestructorUsingClosedClientDeprecatedByDefault()
    {
        $state = new stdClass();
        $state->result = null;
        $owner = new class ($this->newInstance(), $state) {
            public function __construct(private ValkeyGlide $client, private stdClass $state)
            {
            }

            public function __destruct()
            {
                $this->client->close();
                $this->state->result = $this->client->del('closed_default_destructor');
            }
        };
        [, $msgs] = $this->callCollectingDeprecations(function () use (&$owner) {
            $owner = null;
        });
        $this->assertFalse($state->result);
        $this->assertCount(1, $msgs);
        $this->assertStringContains('Client is closed: calling a command on it is deprecated', $msgs[0]);
    }

    /* A shutdown function that uses a closed client gets false, not an uncaught exception */
    public function testShutdownFunctionUsingClosedClientDeprecatedByDefault()
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is not available');
        }
        $extension_path = __DIR__ . '/../modules/valkey_glide.so';
        $extension = file_exists($extension_path) ? $extension_path : 'valkey_glide';
        $code = '$c = new ValkeyGlide(); $c->close();'
            . ' register_shutdown_function(function () use ($c) { var_dump($c->get("k")); });';
        $cmd = [PHP_BINARY, '-n', '-d', "extension=$extension", '-d', 'display_errors=stdout',
                '-d', 'error_reporting=-1', '-r', $code];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->assertTrue(is_resource($proc));
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($proc);

        $this->assertEquals(0, $status, $out);
        $this->assertStringContains('Deprecated: ValkeyGlide::get(): Client is closed', $out);
        $this->assertStringContains('bool(false)', $out);
        $this->assertFalse(strpos($out, 'Fatal error'), $out);
    }

    /*
     * Methods that already threw without a client keep their own exception by default and get no
     * notice; with OPT_THROW_ON_IO_ERROR they throw "Client is closed" like the other commands.
     * TODO(#574): only the option-on half stays in 2.0.
     */
    public function testMethodsThatThrowOnClosedClientKeepTheirExceptionByDefault()
    {
        $client = $this->newInstance();
        $this->assertTrue($client->close());

        $calls = [
            'updateConnectionPassword' => [fn () => $client->updateConnectionPassword('password'),
                'Invalid client object or client connection handle is NULL'],
            'clearConnectionPassword' => [fn () => $client->clearConnectionPassword(),
                'Invalid client object or client connection handle is NULL'],
            'getCacheHitRate' => [fn () => $client->getCacheHitRate(),
                'Invalid client object or client connection handle is NULL'],
            'publish' => [fn () => $client->publish('closed_client_channel', 'message'), 'Client not connected'],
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

        $client->setOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR, true);
        foreach ($calls as $name => [$call]) {
            $this->assertThrowsGlideException('Client is closed', $call, $name);
        }
    }
}
