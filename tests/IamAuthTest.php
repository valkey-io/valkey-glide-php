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

require_once __DIR__ . "/ValkeyGlideBaseTest.php";

/**
 * IAM Authentication Tests for ValkeyGlide PHP
 *
 * These tests verify IAM authentication functionality using mock AWS credentials.
 * They test both basic IAM authentication automatic token refresh at configured
 * intervals.
 *
 * Based on IAM_AUTH_TEST_PORTING_GUIDE.md
 *
 * Copyright Valkey GLIDE Project Contributors - SPDX Identifier: Apache-2.0
 */
class IamAuthTest extends ValkeyGlideBaseTest
{
    private $originalEnvVars = [];

    public function setUp(): void
    {
        // Save original AWS environment variables
        $this->originalEnvVars = [
            'AWS_ACCESS_KEY_ID' => getenv('AWS_ACCESS_KEY_ID'),
            'AWS_SECRET_ACCESS_KEY' => getenv('AWS_SECRET_ACCESS_KEY'),
            'AWS_SESSION_TOKEN' => getenv('AWS_SESSION_TOKEN')
        ];
    }

    private function restoreEnvironmentVariables()
    {
        foreach ($this->originalEnvVars as $key => $value) {
            if ($value !== false) {
                putenv("$key=$value");
            } else {
                // Unset the environment variable if it didn't exist originally
                putenv($key);
            }
        }
    }

    /**
     * Set mock AWS credentials in the environment.
     */
    private function setMockAwsCredentials()
    {
        putenv('AWS_ACCESS_KEY_ID=test_access_key');
        putenv('AWS_SECRET_ACCESS_KEY=test_secret_key');
        putenv('AWS_SESSION_TOKEN=test_session_token');
    }

    /**
     * Create a ValkeyGlide client configured with IAM authentication.
     *
     * @param int $refreshIntervalSeconds IAM token refresh interval in seconds
     * @param int|null $connectionTimeout Connection timeout in milliseconds (optional)
     * @return ValkeyGlide
     */
    private function createIamClient(int $refreshIntervalSeconds, ?int $connectionTimeout = null): ValkeyGlide
    {
        $client = new ValkeyGlide();

        // IAM auth requires TLS (an IAM token must never traverse plaintext), so
        // connect over the TLS-enabled server with the test CA cert.
        $connectArgs = [
            'addresses' => [self::TLS_ADDRESS_STANDALONE],
            'use_tls' => true,
            'advanced_config' => [
                'tls_config' => ['root_certs' => file_get_contents(self::TLS_CERTIFICATE_PATH)]
            ],
            'credentials' => [
                'username' => 'default',
                'iamConfig' => [
                    'clusterName' => 'test-cluster',
                    'region' => 'us-east-1',
                    'service' => ValkeyGlide::IAM_SERVICE_ELASTICACHE,
                    'refreshIntervalSeconds' => $refreshIntervalSeconds
                ]
            ]
        ];

        if ($connectionTimeout !== null) {
            $connectArgs['advanced_config']['connection_timeout'] = $connectionTimeout;
        }

        $client->connect(...$connectArgs);

        return $client;
    }

    /**
     * Test 1: Basic IAM Authentication with Mock Credentials
     *
     * Purpose: Verify client can connect and operate using IAM authentication
     * with mock AWS credentials.
     *
     * Test Steps:
     * 1. Set mock AWS credentials
     * 2. Create IAM configuration with 5 second refresh interval
     * 3. Create client with IAM authentication (use_tls=false for local testing)
     * 4. Verify connection with PING command
     * 5. Test basic operations (SET/GET)
     * 6. Verify operations still work after token refresh
     */
    public function testIamAuthenticationWithMockCredentials()
    {
        $this->skipIfTlsDisabled();

        try {
            $this->setMockAwsCredentials();

            $client = $this->createIamClient(
                refreshIntervalSeconds: 5,
                connectionTimeout: 5000
            );

            // Verify connection with PING
            $this->assertConnected($client);

            // Test basic operations (SET/GET)
            $client->set('iam_test_key', 'iam_test_value');
            $value = $client->get('iam_test_key');
            $this->assertEquals('iam_test_value', $value);

            // Manually refresh IAM token
            $client->refreshIamToken();

            // Verify operations still work after token refresh
            $this->assertConnected($client);
            $client->set('iam_test_key2', 'iam_test_value2');
            $value2 = $client->get('iam_test_key2');
            $this->assertEquals('iam_test_value2', $value2);

            // Cleanup
            $client->del('iam_test_key', 'iam_test_key2');
            $client->close();
        } finally {
            $this->restoreEnvironmentVariables();
        }
    }

    /**
     * Test 2: Automatic IAM Token Refresh
     *
     * Purpose: Verify client automatically refreshes IAM tokens at configured intervals.
     *
     * Test Steps:
     * 1. Set mock AWS credentials
     * 2. Create IAM configuration with very short refresh interval (2 seconds)
     * 3. Create client with IAM authentication
     * 4. Verify initial connection with PING
     * 5. Wait for automatic token refresh (sleep 3 seconds)
     * 6. Verify client still works after automatic refresh
     */
    public function testAutomaticIamTokenRefresh()
    {
        $this->skipIfTlsDisabled();

        try {
            $this->setMockAwsCredentials();

            $client = $this->createIamClient(refreshIntervalSeconds: 2);

            // Verify initial connection with PING
            $this->assertConnected($client);

            // Test initial operation
            $client->set('auto_refresh_test', 'initial_value');
            $value = $client->get('auto_refresh_test');
            $this->assertEquals('initial_value', $value);

            // Wait for automatic token refresh
            sleep(3);

            // Verify client still works after automatic refresh
            $this->assertConnected($client);

            $client->set('auto_refresh_test', 'refreshed_value');
            $value = $client->get('auto_refresh_test');
            $this->assertEquals('refreshed_value', $value);

            // Cleanup
            $client->del('auto_refresh_test');
            $client->close();
        } finally {
            $this->restoreEnvironmentVariables();
        }
    }

    /**
     * Test 3: IAM Authentication Requires TLS
     *
     * Purpose: Verify that configuring IAM authentication without TLS is
     * rejected at client creation, so an IAM token is never sent over a
     * plaintext connection.
     *
     * Needs no TLS server: the guard fails closed before any connection, so
     * this runs in plain CI without skipIfTlsDisabled().
     */
    public function testIamAuthenticationRequiresTls()
    {
        try {
            $this->setMockAwsCredentials();

            $client = new ValkeyGlide();

            try {
                $client->connect(
                    addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
                    use_tls: false,
                    credentials: [
                        'username' => 'default',
                        'iamConfig' => [
                            'clusterName' => 'test-cluster',
                            'region' => 'us-east-1',
                            'service' => ValkeyGlide::IAM_SERVICE_ELASTICACHE,
                            'refreshIntervalSeconds' => 5
                        ]
                    ]
                );
                $this->assertTrue(false, 'Expected IAM-without-TLS to be rejected at client creation');
            } catch (ValkeyGlideException $e) {
                $this->assertStringContains('IAM authentication requires TLS', $e->getMessage());
            }
        } finally {
            $this->restoreEnvironmentVariables();
        }
    }

    /**
     * Test 4: refreshIntervalSeconds Is Optional
     *
     * Purpose: Verify that an IAM client can be created without
     * refreshIntervalSeconds, which the README documents as optional
     * (default 300 seconds). The extension sends 0 for an omitted interval,
     * which the core rejects unless the build maps it back to unset.
     *
     * Needs no TLS server: with lazy_connect the client is created
     * without connecting, so this runs in plain CI.
     */
    public function testIamRefreshIntervalIsOptional()
    {
        try {
            $this->setMockAwsCredentials();

            $client = new ValkeyGlide();
            $client->connect(
                addresses: [self::TLS_ADDRESS_STANDALONE],
                use_tls: true,
                credentials: [
                    'username' => 'default',
                    'iamConfig' => [
                        'clusterName' => 'test-cluster',
                        'region' => 'us-east-1',
                        'service' => ValkeyGlide::IAM_SERVICE_ELASTICACHE,
                    ]
                ],
                advanced_config: ['tls_config' => ['use_insecure_tls' => true]],
                lazy_connect: true
            );
            $this->assertTrue($client->close());
        } finally {
            $this->restoreEnvironmentVariables();
        }
    }

    /*
     * Credentials a custom credential provider returns in these tests. The local
     * server accepts any token for the default user, so the tests check how the
     * provider is called, not the signature.
     */
    private const PROVIDER_CREDENTIALS = [
        'accessKeyId' => 'provider_access_key',
        'secretAccessKey' => 'provider_secret_key',
        'sessionToken' => 'provider_session_token',
    ];

    /**
     * Connect arguments for a TLS client using $provider as its credential provider.
     */
    private function credentialProviderArgs(mixed $provider, int $refreshIntervalSeconds = 300, bool $cluster = false): array
    {
        return [
            'addresses' => [$cluster ? self::TLS_ADDRESS_CLUSTER : self::TLS_ADDRESS_STANDALONE],
            'use_tls' => true,
            'advanced_config' => [
                'tls_config' => ['root_certs' => file_get_contents(self::TLS_CERTIFICATE_PATH)]
            ],
            'credentials' => [
                'username' => 'default',
                'iamConfig' => [
                    ValkeyGlide::IAM_CONFIG_CLUSTER_NAME => 'test-cluster',
                    ValkeyGlide::IAM_CONFIG_REGION => 'us-east-1',
                    ValkeyGlide::IAM_CONFIG_SERVICE => ValkeyGlide::IAM_SERVICE_ELASTICACHE,
                    ValkeyGlide::IAM_CONFIG_REFRESH_INTERVAL => $refreshIntervalSeconds,
                    ValkeyGlide::IAM_CONFIG_CREDENTIAL_PROVIDER => $provider,
                ]
            ]
        ];
    }

    /**
     * Connect a standalone client with $provider. Without TLS the provider is still
     * called and validated first, so rejection tests run in plain CI.
     */
    private function connectWithProvider(mixed $provider, int $refreshIntervalSeconds = 300): ValkeyGlide
    {
        $client = new ValkeyGlide();
        $client->connect(...$this->credentialProviderArgs($provider, $refreshIntervalSeconds));
        return $client;
    }

    public function testCredentialProviderUsedOnConnect()
    {
        $this->skipIfTlsDisabled();

        $calls = 0;
        $client = $this->connectWithProvider(function () use (&$calls) {
            $calls++;
            return self::PROVIDER_CREDENTIALS;
        });

        $this->assertEquals(1, $calls);
        $this->assertConnected($client);
        $client->set('iam_provider_key', 'value');
        $this->assertEquals('value', $client->get('iam_provider_key'));
        $client->del('iam_provider_key');
        $client->close();
    }

    public function testCredentialProviderOptionalFields()
    {
        $this->skipIfTlsDisabled();

        // No session token, and an expiry far enough away not to force a refresh
        $client = $this->connectWithProvider(fn () => [
            'accessKeyId' => 'provider_access_key',
            'secretAccessKey' => 'provider_secret_key',
            'sessionToken' => null,
            'expiresAt' => (time() + 3600) * 1000,
        ]);
        $this->assertConnected($client);
        $client->close();
    }

    public function testCredentialProviderNonAsciiCredentials()
    {
        $this->skipIfTlsDisabled();

        $client = $this->connectWithProvider(fn () => [
            'accessKeyId' => "cl\u{00E9}",
            'secretAccessKey' => "secret \u{1F511}",
        ]);
        $this->assertConnected($client);
        $client->close();
    }

    public function testCredentialProviderLargeSessionToken()
    {
        $this->skipIfTlsDisabled();

        // Larger than the core's first 2048-byte buffer: the core asks again with a larger one
        $credentials = self::PROVIDER_CREDENTIALS;
        $credentials['sessionToken'] = str_repeat('t', 5000);
        $client = $this->connectWithProvider(fn () => $credentials);
        $this->assertConnected($client);
        $client->close();

        // The largest accessKeyId and sessionToken the core can sign into its URL
        $credentials['sessionToken'] = str_repeat('t', 60 * 1024 - strlen($credentials['accessKeyId']));
        $client = $this->connectWithProvider(fn () => $credentials);
        $this->assertConnected($client);
        $client->close();
    }

    public function testRefreshIamTokenCallsCredentialProvider()
    {
        $this->skipIfTlsDisabled();

        $calls = 0;
        $client = $this->connectWithProvider(function () use (&$calls) {
            $calls++;
            return self::PROVIDER_CREDENTIALS;
        });

        $client->refreshIamToken();
        $this->assertEquals(2, $calls);
        $this->assertConnected($client);
        $client->close();
    }

    public function testRefreshIamTokenCredentialProviderFailureThrows()
    {
        $this->skipIfTlsDisabled();

        $calls = 0;
        $client = $this->connectWithProvider(function () use (&$calls) {
            if (++$calls > 1) {
                throw new RuntimeException('vault unavailable');
            }
            return self::PROVIDER_CREDENTIALS;
        });

        try {
            $client->refreshIamToken();
            $this->fail('Expected refreshIamToken() to throw');
        } catch (ValkeyGlideException $exception) {
            $this->assertStringContains('credentialProvider threw an exception', $exception->getMessage());
            $this->assertTrue($exception->getPrevious() instanceof RuntimeException);
        }
        // The client keeps working with the token it has
        $this->assertConnected($client);
        $client->close();
    }

    public function testCredentialProviderRefreshedBeforeCommand()
    {
        $this->skipIfTlsDisabled();

        $calls = 0;
        $client = $this->connectWithProvider(function () use (&$calls) {
            $calls++;
            return self::PROVIDER_CREDENTIALS;
        }, refreshIntervalSeconds: 2);
        $this->assertEquals(1, $calls);

        // Due after half the refresh interval: the next command calls the provider first
        usleep(1200000);
        $this->assertConnected($client);
        $this->assertEquals(2, $calls);
        $client->close();
    }

    public function testCredentialProviderRenewedBeforeExpiry()
    {
        $this->skipIfTlsDisabled();

        $calls = 0;
        $client = $this->connectWithProvider(function () use (&$calls) {
            $calls++;
            // The first credentials expire within one refresh interval, the next ones much later
            $expiresIn = $calls === 1 ? 60000 : 3600000;
            return self::PROVIDER_CREDENTIALS + ['expiresAt' => (int) (microtime(true) * 1000) + $expiresIn];
        });

        // Credentials that expire within one refresh interval are due long before half of it
        usleep(1200000);
        $this->assertConnected($client);
        $this->assertEquals(2, $calls);

        // The new credentials are far from expiring, and half the interval is 150 s away
        $this->assertConnected($client);
        $this->assertEquals(2, $calls);
        $client->close();
    }

    /**
     * After a failed renewal the next call waits longer than the minimum gap, so a provider that
     * is down does not delay every command. The provider records when it ran: a stalled test
     * machine can only make a later call legitimate, never a premature one.
     */
    public function testCredentialProviderBacksOffAfterFailure()
    {
        $this->skipIfTlsDisabled();
        $starts = [];
        $ends = [];
        // Call 1 is the connect. Calls 2 and 3 fail and the rest succeed. Each credential set expires
        // within the refresh interval, so a renewal is due again as soon as the wait allows
        $client = $this->connectWithProvider(function () use (&$starts, &$ends) {
            $starts[] = hrtime(true);
            $ends[] = hrtime(true);
            if (count($starts) === 2 || count($starts) === 3) {
                throw new RuntimeException('vault unavailable');
            }
            return self::PROVIDER_CREDENTIALS + ['expiresAt' => (int) (microtime(true) * 1000) + 60000];
        });
        $deadline = hrtime(true) + 15e9;
        while (count($starts) < 5 && hrtime(true) < $deadline) {
            $this->assertConnected($client);
            usleep(100000);
        }
        $this->assertCount(5, $starts, 'The provider was not called again after each wait');
        $wait = fn (int $call) => ($starts[$call] - $ends[$call - 1]) / 1e9;
        // 2 s after the first failure, 4 s after the second
        $this->assertTrue($wait(2) >= 1.95, "The provider was called again after {$wait(2)} s");
        $this->assertTrue($wait(3) >= 3.95, "The provider was called again after {$wait(3)} s");
        // A success resets the wait to the minimum of 1 s, not the 4 s it would be without the reset
        $this->assertTrue($wait(4) >= 0.95 && $wait(4) < 3, "The provider was called again after {$wait(4)} s");
        $client->close();
    }

    /**
     * The refresh interval counts from when the credentials are published, not from when the
     * call started: a provider slower than half the interval is not called before every command.
     * The provider records when it ran, so a stalled test machine cannot cause a false failure.
     */
    public function testCredentialProviderIntervalStartsWhenCredentialsArePublished()
    {
        $this->skipIfTlsDisabled();

        $started = [];
        $returned = [];
        $client = $this->connectWithProvider(function () use (&$started, &$returned) {
            $started[] = hrtime(true);
            if (count($started) > 1) {
                usleep(1200000);
            }
            $returned[] = hrtime(true);
            return self::PROVIDER_CREDENTIALS;
        }, refreshIntervalSeconds: 2);

        usleep(1100000);
        $this->assertConnected($client);
        $this->assertConnected($client);

        $this->assertTrue(count($started) >= 2);
        // Half the interval is 1 s, counted from when the second call returned
        if (count($started) >= 3) {
            $waited = ($started[2] - $returned[1]) / 1e9;
            $this->assertTrue($waited >= 0.95, "The provider was called again after $waited s");
        }
        $client->close();
    }

    public function testCredentialProviderSlowCallIsNotRenewedAgainAtOnce()
    {
        $this->skipIfTlsDisabled();
        $calls = 0;
        // Each call takes longer than the minimum wait, and its credentials expire within the
        // refresh interval, so a renewal is due as soon as the wait allows
        $client = $this->connectWithProvider(function () use (&$calls) {
            $calls++;
            usleep(1100000);
            return self::PROVIDER_CREDENTIALS + ['expiresAt' => (int) (microtime(true) * 1000) + 60000];
        });
        $this->assertConnected($client);
        $this->assertConnected($client);
        $this->assertEquals(1, $calls, 'The provider was called again right after a slow call');
        $client->close();
    }
    public function testCredentialProviderClosingItsClientDuringPubSubIntrospection()
    {
        $this->skipIfTlsDisabled();

        // pubsub() subcommands send through two paths; each finishes on the client it started with
        foreach (['channels', 'numpat', 'numsub'] as $subcommand) {
            $client = null;
            $calls = 0;
            $client = $this->connectWithProvider(function () use (&$client, &$calls) {
                if (++$calls === 2) {
                    $client->close();
                }
                return self::PROVIDER_CREDENTIALS;
            }, refreshIntervalSeconds: 2);
            // Due after half the refresh interval
            usleep(1100000);
            $result = $subcommand === 'numsub'
                ? $client->pubsub('numsub', ['iam_provider_channel'])
                : $client->pubsub($subcommand);
            $this->assertEquals(2, $calls, "The provider did not run before pubsub('$subcommand')");
            $this->assertTrue(is_array($result) || is_int($result), "pubsub('$subcommand') did not finish");
            $this->assertFalse($client->ping());
        }
    }

    public function testCredentialProviderSuspendedInFiberDoesNotBlockOtherCode()
    {
        $this->skipIfTlsDisabled();

        $calls = 0;
        $client = $this->connectWithProvider(function () use (&$calls) {
            if (++$calls === 2) {
                Fiber::suspend();
            }
            return self::PROVIDER_CREDENTIALS;
        });
        $other = $this->connectWithProvider(fn () => self::PROVIDER_CREDENTIALS);
        $fiber = new Fiber(fn () => $client->refreshIamToken());
        $fiber->start();
        $this->assertTrue($fiber->isSuspended());

        // Code in this Fiber is not inside the suspended callable
        $key = 'iam_provider_fiber_' . uniqid();
        $this->assertTrue(is_object($other->multi()), (string) $other->getLastError());
        $other->set($key, 'value');
        $this->assertEquals([true], $other->exec());
        $other->del($key);
        // The suspended provider is not called again meanwhile
        $this->assertThrowsMatch(null, fn () => $client->refreshIamToken(), '/cannot be called now/');

        $fiber->resume();
        $this->assertTrue($fiber->isTerminated());
        $this->assertEquals(2, $calls);
        $this->assertConnected($client);
        $client->close();
        $other->close();
    }

    public function testCredentialProviderFailureAfterConnectKeepsClient()
    {
        $this->skipIfTlsDisabled();

        $calls = 0;
        $client = $this->connectWithProvider(function () use (&$calls) {
            if (++$calls > 1) {
                throw new RuntimeException('vault unavailable');
            }
            return self::PROVIDER_CREDENTIALS;
        }, refreshIntervalSeconds: 2);

        // The refresh before the command fails: the command still runs, nothing is thrown
        usleep(1200000);
        $this->assertConnected($client);
        $this->assertEquals(2, $calls);
        $client->close();
    }

    public function testClusterCredentialProvider()
    {
        $this->skipIfTlsDisabled();

        $calls = 0;
        $client = new ValkeyGlideCluster(...$this->credentialProviderArgs(function () use (&$calls) {
            $calls++;
            return self::PROVIDER_CREDENTIALS;
        }, cluster: true));
        $this->assertEquals(1, $calls);
        $this->assertConnected($client);

        $client->refreshIamToken();
        $this->assertEquals(2, $calls);
        $this->assertConnected($client);

        // OPT_SLAVE_FAILOVER recreates the core client, which must keep the provider
        $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE));
        $this->assertConnected($client);
        $client->refreshIamToken();
        $this->assertEquals(3, $calls);
        $client->close();
    }

    public function testClusterFailoverAfterCredentialsExpire()
    {
        $this->skipIfTlsDisabled();

        $calls = 0;
        $client = new ValkeyGlideCluster(...$this->credentialProviderArgs(function () use (&$calls) {
            $calls++;
            // Only the second credentials expire soon, so how long connecting takes does not matter
            $expiresIn = $calls === 2 ? 1500 : 3600000;
            return self::PROVIDER_CREDENTIALS + ['expiresAt' => (int) (microtime(true) * 1000) + $expiresIn];
        }, refreshIntervalSeconds: 2, cluster: true));

        // Due after half the refresh interval: this command renews, and the new credentials expire
        usleep(1200000);
        $this->assertConnected($client);
        $this->assertEquals(2, $calls);

        // The new core client signs a token at once: the expired credentials are renewed first
        usleep(2000000);
        $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE));
        $this->assertEquals(3, $calls);
        $this->assertConnected($client);
        $client->close();
    }

    public function testClusterCredentialsExpiringDuringResultDestructorAreNotInstalled()
    {
        $this->skipIfTlsDisabled();

        $calls = 0;
        $client = new ValkeyGlideCluster(...$this->credentialProviderArgs(function () use (&$calls) {
            if (++$calls === 1) {
                return self::PROVIDER_CREDENTIALS;
            }
            $slow = new class {
                public function __destruct()
                {
                    usleep(300000);
                }
            };
            return self::PROVIDER_CREDENTIALS + ['expiresAt' => (int) (microtime(true) * 1000) + 100, 'extra' => $slow];
        }, refreshIntervalSeconds: 2, cluster: true));

        // The renewal fails, so the recreated core client signs with the first credentials
        usleep(1200000);
        $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE));
        $this->assertEquals(2, $calls);
        $client->close();
    }

    /**
     * A command waiting on the provider has already chosen to run rather than be queued, and
     * holds the core client a failover change would replace.
     */
    public function testClusterCredentialProviderCannotStartBatchOrChangeFailover()
    {
        $this->skipIfTlsDisabled();

        // Seeded by another client: a command on the provider's client before the target one
        // could renew the credentials early, when connecting is slow
        $plain = $this->credentialProviderArgs(fn () => self::PROVIDER_CREDENTIALS, cluster: true);
        unset($plain['credentials']);
        $seed = new ValkeyGlideCluster(...$plain);
        $seed->set('iam_provider_refused', 'value');

        $calls = 0;
        $refused = [];
        $client = null;
        $client = new ValkeyGlideCluster(...$this->credentialProviderArgs(function () use (&$calls, &$client, &$refused) {
            if (++$calls === 2) {
                $refused['multi'] = [$client->multi(), $client->getLastError()];
                $refused['pipeline'] = [$client->pipeline(), $client->getLastError()];
                $refused['failover'] = [
                    $client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE),
                    $client->getLastError(),
                ];
            }
            return self::PROVIDER_CREDENTIALS;
        }, refreshIntervalSeconds: 2, cluster: true));

        usleep(1200000);
        $this->assertEquals('value', $client->get('iam_provider_refused'));
        $this->assertEquals(2, $calls);
        foreach (['multi', 'pipeline', 'failover'] as $call) {
            [$result, $error] = $refused[$call];
            $this->assertFalse($result, $call);
            $this->assertStringContains('inside a credentialProvider call', (string) $error);
        }
        $client->close();
        $seed->del('iam_provider_refused');
        $seed->close();
    }

    /**
     * The provider can discard, extend or close the batch that exec() is about to send.
     */
    public function testCredentialProviderChangesBatchDuringExec()
    {
        $this->skipIfTlsDisabled();

        foreach (['discard', 'queue', 'close'] as $action) {
            $calls = 0;
            $client = null;
            $client = $this->connectWithProvider(function () use (&$calls, &$client, $action) {
                if (++$calls === 2) {
                    if ($action === 'discard') {
                        $client->discard();
                    } elseif ($action === 'queue') {
                        for ($i = 0; $i < 50; $i++) {
                            $client->get("iam_provider_queued_$i");
                        }
                    } else {
                        $client->close();
                    }
                }
                return self::PROVIDER_CREDENTIALS;
            }, refreshIntervalSeconds: 2);

            $client->multi();
            $client->set('iam_provider_exec', 'value');
            $client->get('iam_provider_exec');
            usleep(1200000);
            $result = $client->exec();

            $this->assertEquals(2, $calls);
            if ($action === 'queue') {
                $this->assertTrue(is_array($result), $action);
                $this->assertEquals(52, is_array($result) ? count($result) : -1, $action);
                $client->del('iam_provider_exec');
                $client->close();
            } else {
                $this->assertFalse($result, $action);
            }
        }
    }

    /**
     * A destructor in the provider's result can close the client or throw; the command still runs.
     */
    public function testCredentialProviderResultDestructor()
    {
        $this->skipIfTlsDisabled();

        foreach ([false, true] as $throw) {
            $calls = 0;
            $client = null;
            $client = $this->connectWithProvider(function () use (&$calls, &$client, $throw) {
                if (++$calls !== 2) {
                    return self::PROVIDER_CREDENTIALS;
                }
                $closer = new class ($client, $throw) {
                    public function __construct(private ValkeyGlide $client, private bool $throw)
                    {
                    }
                    public function __destruct()
                    {
                        $this->client->close();
                        $this->client->close();
                        if ($this->throw) {
                            throw new RuntimeException('destructor');
                        }
                    }
                };
                return self::PROVIDER_CREDENTIALS + ['extra' => $closer];
            }, refreshIntervalSeconds: 2);

            usleep(1200000);
            $this->assertConnected($client);
            $this->assertEquals(2, $calls);
            // The client was closed once the command finished
            $this->assertFalse($client->ping());
        }
    }

    /**
     * The destructor of an exception the provider throws can throw too; the renewal still fails
     * quietly and nothing reaches the command.
     */
    public function testCredentialProviderExceptionWithThrowingDestructor()
    {
        $this->skipIfTlsDisabled();

        $calls = 0;
        $client = $this->connectWithProvider(function () use (&$calls) {
            if (++$calls === 2) {
                throw new class extends RuntimeException {
                    public function __destruct()
                    {
                        throw new LogicException('destructor');
                    }
                };
            }
            return self::PROVIDER_CREDENTIALS;
        }, refreshIntervalSeconds: 2);

        usleep(1200000);
        $thrown = null;
        try {
            $this->assertConnected($client);
        } catch (Throwable $exception) {
            $thrown = $exception->getMessage();
        }
        $this->assertTrue($thrown === null, "The command threw: $thrown");
        $this->assertEquals(2, $calls);
        $client->close();
    }

    /**
     * The provider closes its client, so the extension releases the callable, and its destructor
     * throws. The command that waited on the renewal still runs and does not get the exception.
     */
    public function testCredentialProviderCallableDestructorThrowingAfterClose()
    {
        $this->skipIfTlsDisabled();

        $provider = new class (self::PROVIDER_CREDENTIALS) {
            public ?ValkeyGlide $client = null;
            private int $calls = 0;
            public function __construct(private array $credentials)
            {
            }
            public function __invoke(): array
            {
                if (++$this->calls === 2) {
                    $this->client->close();
                }
                return $this->credentials;
            }
            public function __destruct()
            {
                throw new LogicException('destructor');
            }
        };
        $client = $this->connectWithProvider($provider, refreshIntervalSeconds: 2);
        $provider->client = $client;
        unset($provider);

        usleep(1200000);
        $thrown = null;
        $result = null;
        try {
            $result = $client->ping();
        } catch (Throwable $exception) {
            $thrown = $exception->getMessage();
        }
        $this->assertTrue($thrown === null, "The command threw: $thrown");
        $this->assertTrue($result);
        $this->assertFalse($client->ping());
    }

    public function testCredentialProviderPrivateMethodKeepsItsScope()
    {
        $this->skipIfTlsDisabled();

        // The callable is resolved where the client connects, not where it is called later
        $owner = new class {
            public int $calls = 0;
            private static int $staticCalls = 0;

            private function load(): array
            {
                $this->calls++;
                return ['accessKeyId' => 'provider_access_key', 'secretAccessKey' => 'provider_secret_key'];
            }

            private static function loadStatic(): array
            {
                self::$staticCalls++;
                return ['accessKeyId' => 'provider_access_key', 'secretAccessKey' => 'provider_secret_key'];
            }

            public static function staticCalls(): int
            {
                return self::$staticCalls;
            }

            public function connect(array $args, bool $static): ValkeyGlide
            {
                $args['credentials']['iamConfig'][ValkeyGlide::IAM_CONFIG_CREDENTIAL_PROVIDER] =
                    $static ? [self::class, 'loadStatic'] : [$this, 'load'];
                $client = new ValkeyGlide();
                $client->connect(...$args);
                return $client;
            }
        };

        $client = $owner->connect($this->credentialProviderArgs(null), false);
        $client->refreshIamToken();
        $this->assertEquals(2, $owner->calls);
        $client->close();

        $client = $owner->connect($this->credentialProviderArgs(null), true);
        $client->refreshIamToken();
        $this->assertEquals(2, $owner::staticCalls());
        $client->close();
    }

    public function testCredentialProviderReferencingItsClientIsCollected()
    {
        $this->skipIfTlsDisabled();

        $client = new ValkeyGlide();
        $args = $this->credentialProviderArgs(function () use ($client) {
            return self::PROVIDER_CREDENTIALS;
        });
        $client->connect(...$args);
        $reference = WeakReference::create($client);
        unset($client, $args);

        gc_collect_cycles();
        $this->assertTrue($reference->get() === null);
    }

    public function testCredentialProviderCallableThroughReferenceKeepsItsObject()
    {
        $this->skipIfTlsDisabled();

        // [&$target, 'load'] reaches the object only through a reference, which is reassigned below
        $log = new ArrayObject(['calls' => 0, 'destroyed' => false]);
        $target = new class ($log) {
            public function __construct(private ArrayObject $log)
            {
            }

            public function load(): array
            {
                $this->log['calls']++;
                return ['accessKeyId' => 'provider_access_key', 'secretAccessKey' => 'provider_secret_key'];
            }

            public function __destruct()
            {
                $this->log['destroyed'] = true;
            }
        };
        $client = $this->connectWithProvider([&$target, 'load']);
        $target = null;
        $this->assertFalse($log['destroyed'], 'The provider dropped the object it calls');
        $client->refreshIamToken();
        $this->assertEquals(2, $log['calls']);
        $client->close();
        $this->assertTrue($log['destroyed'], 'close() did not release the object');
    }

    public function testCredentialProviderObjectReferencingItsClientIsCollected()
    {
        $this->skipIfTlsDisabled();

        // An invokable object that holds its own client: the cycle runs through the object the
        // provider holds for the call
        $provider = new class {
            public ?ValkeyGlide $client = null;

            public function __invoke(): array
            {
                return ['accessKeyId' => 'provider_access_key', 'secretAccessKey' => 'provider_secret_key'];
            }
        };
        $client = $this->connectWithProvider($provider);
        $provider->client = $client;
        $reference = WeakReference::create($client);
        unset($client, $provider);
        gc_collect_cycles();
        $this->assertTrue($reference->get() === null);
    }

    public function testCredentialProviderReturningReference()
    {
        $this->skipIfTlsDisabled();

        $source = new class {
            public array $credentials = ['accessKeyId' => 'provider_access_key', 'secretAccessKey' => 'provider_secret_key'];
            public function &credentials(): array
            {
                return $this->credentials;
            }
        };
        $client = $this->connectWithProvider([$source, 'credentials']);
        $this->assertConnected($client);
        $client->close();
    }

    public function testCredentialProviderCannotConnectSameClientFromAutoloader()
    {
        $this->skipIfTlsDisabled();

        $class = 'IamProviderAutoloaded' . getmypid();
        $nested = null;
        $client = new ValkeyGlide();
        // Validating the callable autoloads its class
        $autoloader = function (string $name) use ($class, &$client, &$nested) {
            if ($name !== $class) {
                return;
            }
            try {
                $client->connect(
                    addresses: [self::TLS_ADDRESS_STANDALONE],
                    use_tls: true,
                    advanced_config: ['tls_config' => ['root_certs' => file_get_contents(self::TLS_CERTIFICATE_PATH)]]
                );
                $nested = 'connected';
            } catch (ValkeyGlideException $exception) {
                $nested = $exception->getMessage();
            }
            eval("class $class { public static function credentials(): array { return "
                . var_export(self::PROVIDER_CREDENTIALS, true) . "; } }");
        };
        spl_autoload_register($autoloader);
        try {
            $client->connect(...$this->credentialProviderArgs("$class::credentials"));
        } finally {
            spl_autoload_unregister($autoloader);
        }

        $this->assertEquals('Client is already connecting', $nested);
        $this->assertConnected($client);
        $client->close();
    }

    public function testCredentialProviderCannotReconnectWhileClosing()
    {
        $this->skipIfTlsDisabled();

        $provider = new class (self::PROVIDER_CREDENTIALS) {
            public ?ValkeyGlide $client = null;
            public array $reconnect = [];
            public ?string $result = null;
            public function __construct(private array $credentials)
            {
            }
            public function __invoke(): array
            {
                return $this->credentials;
            }
            public function __destruct()
            {
                try {
                    $this->client->connect(...$this->reconnect);
                    $this->result = 'connected';
                } catch (ValkeyGlideException $exception) {
                    $this->result = $exception->getMessage();
                }
            }
        };
        $client = $this->connectWithProvider($provider);
        $provider->client = $client;
        $provider->reconnect = [
            'addresses' => [self::TLS_ADDRESS_STANDALONE],
            'use_tls' => true,
            'advanced_config' => ['tls_config' => ['root_certs' => file_get_contents(self::TLS_CERTIFICATE_PATH)]],
        ];
        // Keep the provider object alive to read its result after close() destroys the callable
        $observer = WeakReference::create($provider);
        $result = &$provider->result;
        unset($provider);

        $client->close();
        $this->assertTrue($observer->get() === null);
        $this->assertEquals('Client is closing', $result);
        $this->assertFalse($client->ping());
    }

    /**
     * Freeing the provider during close() runs its callable's destructor, which must not
     * reconnect the object while close() still releases its resolver and saved request.
     */
    public function testCredentialProviderClosedDuringConnect()
    {
        $this->skipIfTlsDisabled();
        $client = new ValkeyGlide();
        $calls = 0;
        $args = $this->credentialProviderArgs(function () use (&$client, &$calls) {
            $calls++;
            $client->close();
            return self::PROVIDER_CREDENTIALS;
        });
        $this->assertThrowsMatch(null, fn () => $client->connect(...$args), '/closed while connecting/');
        $this->assertEquals(1, $calls);
        $this->assertFalse($client->ping());
        // The failed connect leaves the object usable
        $client->connect(...$this->credentialProviderArgs(fn () => self::PROVIDER_CREDENTIALS));
        $this->assertConnected($client);
    }
    public function testClusterCredentialProviderClosedDuringConnect()
    {
        $this->skipIfTlsDisabled();
        $client = (new ReflectionClass(ValkeyGlideCluster::class))->newInstanceWithoutConstructor();
        $args = $this->credentialProviderArgs(function () use (&$client) {
            $client->close();
            return self::PROVIDER_CREDENTIALS;
        }, cluster: true);
        $this->assertThrowsMatch(null, fn () => $client->__construct(...$args), '/closed while connecting/');
        $this->assertFalse($client->ping('allPrimaries'));
    }
    public function testCredentialProviderClosedDuringFailedConnect()
    {
        $client = new ValkeyGlide();
        $args = $this->credentialProviderArgs(function () use (&$client) {
            $client->close();
            return self::PROVIDER_CREDENTIALS;
        });
        // Nothing listens there, so the connection attempt fails after the provider returns
        $args['addresses'] = [['host' => '127.0.0.1', 'port' => 1]];
        $args['advanced_config']['connection_timeout'] = 500;
        $this->assertThrowsMatch(null, fn () => $client->connect(...$args), '/closed while connecting/');
        $this->assertFalse($client->ping());
    }

    public function testClusterCredentialProviderClosedDuringFailedConnect()
    {
        $client = (new ReflectionClass(ValkeyGlideCluster::class))->newInstanceWithoutConstructor();
        $args = $this->credentialProviderArgs(function () use (&$client) {
            $client->close();
            return self::PROVIDER_CREDENTIALS;
        }, cluster: true);
        $args['addresses'] = [['host' => '127.0.0.1', 'port' => 1]];
        $args['advanced_config']['connection_timeout'] = 500;
        $this->assertThrowsMatch(null, fn () => $client->__construct(...$args), '/closed while connecting/');
    }

    public function testClusterCredentialProviderCannotReconnectWhileClosing()
    {
        $this->skipIfTlsDisabled();

        $provider = new class (self::PROVIDER_CREDENTIALS) {
            public ?ValkeyGlideCluster $client = null;
            public array $reconnect = [];
            public ?string $result = null;
            public function __construct(private array $credentials)
            {
            }
            public function __invoke(): array
            {
                return $this->credentials;
            }
            public function __destruct()
            {
                try {
                    $this->client->__construct(...$this->reconnect);
                    $this->result = 'connected';
                } catch (ValkeyGlideException $exception) {
                    $this->result = $exception->getMessage();
                }
            }
        };
        $client = new ValkeyGlideCluster(...$this->credentialProviderArgs($provider, cluster: true));
        $provider->client = $client;
        $provider->reconnect = [
            'addresses' => [self::TLS_ADDRESS_CLUSTER],
            'use_tls' => true,
            'advanced_config' => ['tls_config' => ['root_certs' => file_get_contents(self::TLS_CERTIFICATE_PATH)]],
            'address_resolver' => fn (string $host, int $port): array => ['host' => $host, 'port' => $port],
        ];
        $result = &$provider->result;
        unset($provider);

        $client->close();
        $this->assertEquals('ValkeyGlideCluster is closing', $result);
        $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE));
        $this->assertEquals('OPT_SLAVE_FAILOVER: client is closed', $client->getLastError());
    }

    public function testClusterFailoverRejectsReconnectByCredentialProvider()
    {
        $this->skipIfTlsDisabled();

        $calls = 0;
        $client = null;
        $plain = $this->credentialProviderArgs(fn () => self::PROVIDER_CREDENTIALS, cluster: true);
        unset($plain['credentials']);
        $client = new ValkeyGlideCluster(...$this->credentialProviderArgs(function () use (&$calls, &$client, $plain) {
            if (++$calls === 2) {
                $client->close();
                $client->__construct(...$plain);
            }
            return self::PROVIDER_CREDENTIALS;
        }, refreshIntervalSeconds: 2, cluster: true));

        usleep(1200000);
        $this->assertFalse($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE));
        $this->assertEquals('OPT_SLAVE_FAILOVER: client was reconnected', $client->getLastError());
        // The replacement connection is left as it was
        $this->assertConnected($client);
        $client->close();
    }

    public function testClusterFailoverKeepsNameSetByCredentialProvider()
    {
        $this->skipIfTlsDisabled();

        $calls = 0;
        $client = null;
        $client = new ValkeyGlideCluster(...$this->credentialProviderArgs(function () use (&$calls, &$client) {
            if (++$calls === 2) {
                $client->rawcommand('allNodes', 'CLIENT', 'SETNAME', 'iam_provider_renamed');
            }
            return self::PROVIDER_CREDENTIALS;
        }, refreshIntervalSeconds: 2, cluster: true));

        usleep(1200000);
        $this->assertTrue($client->setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ValkeyGlideCluster::FAILOVER_DISTRIBUTE));
        $this->assertEquals(2, $calls);
        $this->assertEquals('iam_provider_renamed', $client->rawcommand('iam_provider_key', 'CLIENT', 'GETNAME'));
        $client->close();
    }

    /**
     * Read lines from the capture server until one starts with $prefix. Returns the rest of
     * that line, or null if none comes within $timeout seconds. The lines it passes are added
     * to $skipped.
     */
    private function readCaptureLine($stream, string $prefix, int $timeout = 10, string &$skipped = ''): ?string
    {
        // The stream is not blocking, so a line the child stops writing half way ends at the deadline
        $deadline = microtime(true) + $timeout;
        $line = '';
        while (microtime(true) < $deadline) {
            $read = [$stream];
            $write = $except = null;
            if (!stream_select($read, $write, $except, 0, 200000)) {
                continue;
            }
            $chunk = fgets($stream);
            if ($chunk === false) {
                if (feof($stream)) {
                    return null;
                }
                continue;
            }
            $line .= $chunk;
            if (!str_ends_with($line, "\n")) {
                continue;
            }
            if (str_starts_with($line, $prefix)) {
                return rtrim(substr($line, strlen($prefix)));
            }
            $skipped .= $line;
            $line = '';
        }
        return null;
    }

    /**
     * Start tests/scripts/credential_capture_server.php, a TLS endpoint that prints the IAM
     * tokens clients authenticate with. Returns the process, its pipes and its port, or null
     * after failing the test.
     */
    private function startCaptureServer(): ?array
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is not available');
        }
        $certificates = dirname(self::TLS_CERTIFICATE_PATH);
        $cmd = [
            PHP_BINARY,
            '-n',
            __DIR__ . '/scripts/credential_capture_server.php',
            "$certificates/server.crt",
            "$certificates/server.key",
        ];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        if (!is_resource($proc)) {
            $this->fail('Could not start the capture server process');
            return null;
        }
        stream_set_blocking($pipes[1], false);
        $output = '';
        $port = $this->readCaptureLine($pipes[1], 'PORT ', 10, $output);
        if ($port === null) {
            // The script may still be exiting: its status is only known once it has
            $status = proc_get_status($proc);
            for ($wait = 0; $status['running'] && $wait < 60; $wait++) {
                usleep(50000);
                $status = proc_get_status($proc);
            }
            $this->stopCaptureServer($proc, $pipes);
            // Status 77 is the script saying TLS is not available. Anything else is a broken fixture
            if ($status['exitcode'] === 77) {
                $this->markTestSkipped('TLS is not available to PHP');
            }
            $this->fail("The capture server did not start (exit status {$status['exitcode']}): $output");
            return null;
        }
        return [$proc, $pipes, (int) $port];
    }

    private function stopCaptureServer($proc, array $pipes): void
    {
        // The server exits when its stdin closes
        fclose($pipes[0]);
        $deadline = microtime(true) + 3;
        while (proc_get_status($proc)['running'] && microtime(true) < $deadline) {
            usleep(50000);
        }
        if (proc_get_status($proc)['running']) {
            proc_terminate($proc, 9);
        }
        fclose($pipes[1]);
        proc_close($proc);
    }

    /**
     * The query parameters of an IAM token, with their values as sent (still encoded).
     */
    private function tokenParameters(string $token): array
    {
        $params = [];
        foreach (explode('&', explode('/?', $token, 2)[1] ?? '') as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $params[$name] = $value;
        }
        return $params;
    }

    /**
     * Check that a token carries the access key ID, session token and signature of the
     * $number-th credentials the test provider returned: AKIATEST<n>, token<n> and secret<n>.
     */
    private function assertTokenSignedWithCredentials(string $token, int $number): void
    {
        $params = $this->tokenParameters($token);
        $this->assertEquals("AKIATEST$number", explode('/', rawurldecode($params['X-Amz-Credential'] ?? ''))[0]);
        $this->assertEquals("token$number", rawurldecode($params['X-Amz-Security-Token'] ?? ''));
        $this->assertEquals($this->expectedSignature($token, "secret$number"), $params['X-Amz-Signature'] ?? '');
    }

    /**
     * The X-Amz-Signature a token has when signed with $secret: AWS Signature Version 4 for a
     * query string request with an empty body.
     */
    private function expectedSignature(string $token, string $secret): string
    {
        $host = explode('/?', $token, 2)[0];
        $params = $this->tokenParameters($token);
        unset($params['X-Amz-Signature']);
        ksort($params, SORT_STRING);
        $canonicalQuery = implode('&', array_map(fn ($name) => "$name={$params[$name]}", array_keys($params)));
        $canonicalRequest = "GET\n/\n$canonicalQuery\nhost:$host\n\nhost\n" . hash('sha256', '');
        [, $date, $region, $service] = explode('/', rawurldecode($params['X-Amz-Credential']));
        $stringToSign = "AWS4-HMAC-SHA256\n{$params['X-Amz-Date']}\n$date/$region/$service/aws4_request\n"
            . hash('sha256', $canonicalRequest);
        $key = "AWS4$secret";
        foreach ([$date, $region, $service, 'aws4_request'] as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }
        return hash_hmac('sha256', $stringToSign, $key);
    }

    /**
     * The tokens the core sends are signed with the credentials the provider returned (access
     * key ID, session token and secret): when connecting, and when it reconnects after
     * refreshIamToken(). The test server accepts any token, so a stand-in server captures them.
     */
    public function testCredentialProviderSignsTokensWithItsCredentials()
    {
        $this->skipIfTlsDisabled();

        $server = $this->startCaptureServer();
        if ($server === null) {
            return;
        }
        [$proc, $pipes, $port] = $server;
        $client = null;
        try {
            $calls = 0;
            $args = $this->credentialProviderArgs(function () use (&$calls) {
                $calls++;
                return [
                    'accessKeyId' => "AKIATEST$calls",
                    'secretAccessKey' => "secret$calls",
                    'sessionToken' => "token$calls",
                ];
            });
            $args['addresses'] = [['host' => 'localhost', 'port' => $port]];
            $client = new ValkeyGlide();
            $client->connect(...$args);

            $this->assertTokenSignedWithCredentials((string) $this->readCaptureLine($pipes[1], 'AUTH '), 1);

            // The new token is kept for the next reconnect: drop the connection to see it
            $client->refreshIamToken();
            fwrite($pipes[0], "drop\n");
            $this->assertTrue($this->readCaptureLine($pipes[1], 'DROPPED') !== null);
            // The command that finds the connection dropped makes the core reconnect, and may fail
            $client->ping();
            $this->assertTokenSignedWithCredentials((string) $this->readCaptureLine($pipes[1], 'AUTH '), 2);
            $this->assertEquals(2, $calls);
        } finally {
            $client?->close();
            $this->stopCaptureServer($proc, $pipes);
        }
    }

    public function testCredentialProviderRenewalSignsNewTokenAtOnce()
    {
        $this->skipIfTlsDisabled();
        $server = $this->startCaptureServer();
        if ($server === null) {
            return;
        }
        [$proc, $pipes, $port] = $server;
        $client = null;
        try {
            $calls = 0;
            // Credentials expiring within the refresh interval are renewed before a command once the
            // 1 s minimum wait has passed. The default 300 s interval keeps the core's own refresh
            // timer from signing a token during the test
            $args = $this->credentialProviderArgs(function () use (&$calls) {
                $calls++;
                return [
                    'accessKeyId' => "AKIATEST$calls",
                    'secretAccessKey' => "secret$calls",
                    'sessionToken' => "token$calls",
                    'expiresAt' => (int) (microtime(true) * 1000) + 60000,
                ];
            });
            $args['addresses'] = [['host' => 'localhost', 'port' => $port]];
            $client = new ValkeyGlide();
            $client->connect(...$args);
            $this->assertTokenSignedWithCredentials((string) $this->readCaptureLine($pipes[1], 'AUTH '), 1);
            usleep(1100000);
            $client->ping();
            $this->assertEquals(2, $calls);
            // The reconnect sends a token signed with the renewed credentials, not the connect token
            fwrite($pipes[0], "drop\n");
            $this->assertTrue($this->readCaptureLine($pipes[1], 'DROPPED') !== null);
            $client->ping();
            $this->assertTokenSignedWithCredentials((string) $this->readCaptureLine($pipes[1], 'AUTH '), 2);
        } finally {
            $client?->close();
            $this->stopCaptureServer($proc, $pipes);
        }
    }

    /**
     * Run tests/scripts/credential_provider_scenario.php in its own process. Returns its exit
     * status and output, or fails if it does not finish within $timeout seconds.
     */
    private function runProviderScenario(string $scenario, int $timeout = 20): array
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is not available');
        }
        $extension_path = __DIR__ . '/../modules/valkey_glide.so';
        $extension = file_exists($extension_path) ? $extension_path : 'valkey_glide';
        // -n drops the parent's configuration, so pass on where a module given by name is found
        $cmd = [PHP_BINARY, '-n', '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', "extension=$extension",
                __DIR__ . '/scripts/credential_provider_scenario.php', $scenario,
                self::TLS_ADDRESS_STANDALONE['host'], (string) self::TLS_ADDRESS_STANDALONE['port'],
                self::TLS_CERTIFICATE_PATH];
        $env = getenv() + ['MallocScribble' => '1', 'MALLOC_PERTURB_' => '85'];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $env);
        if (!is_resource($proc)) {
            $this->fail("Could not start scenario $scenario");
            return [-1, ''];
        }
        stream_set_blocking($pipes[1], false);
        $out = '';
        $deadline = time() + $timeout;
        // Before PHP 8.3 only the first status after the exit has the exit code
        while (($status = proc_get_status($proc))['running'] && time() < $deadline) {
            $out .= stream_get_contents($pipes[1]);
            usleep(50000);
        }
        if ($status['running']) {
            proc_terminate($proc, 9);
        }
        $out .= stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($proc);
        $this->assertFalse($status['running'], "Scenario $scenario did not finish within {$timeout}s");
        return [$status['exitcode'], $out];
    }

    public function testCredentialProviderExitStopsScript()
    {
        $this->skipIfTlsDisabled();

        [$status, $out] = $this->runProviderScenario('exit');
        $this->assertEquals(3, $status);
        $this->assertStringContains("exiting\n", $out);
        $this->assertFalse(str_contains($out, 'continued'));
        // The command the renewal ran for was not sent
        $this->assertStringContains("key exists: 0\n", $out);
    }

    public function testCredentialProviderRenewedDuringSubscribe()
    {
        $this->skipIfTlsDisabled();

        [$status, $out] = $this->runProviderScenario('subscribe');
        $this->assertEquals(0, $status);
        $this->assertStringContains("subscribe returned true\n", $out);
        $this->assertStringContains("messages: renewed\n", $out);
        $this->assertStringContains("done\n", $out);
    }

    public function testCredentialProviderClosesClientDuringSubscribe()
    {
        $this->skipIfTlsDisabled();

        [$status, $out] = $this->runProviderScenario('subscribe_close');
        $this->assertEquals(0, $status);
        // The client was closed while subscribe() waited, which ends the wait
        $this->assertStringContains("subscribe returned true\n", $out);
        $this->assertStringContains("messages: \n", $out);
        $this->assertStringContains("done\n", $out);
    }

    public function testCredentialProviderCallableDestructorRunsCommand()
    {
        $this->skipIfTlsDisabled();

        [$status, $out] = $this->runProviderScenario('callable_destructor');
        $this->assertEquals(0, $status);
        $this->assertStringContains("other client ping: true\n", $out);
        $this->assertStringContains("set returned true\n", $out);
        // The destructor ran during the renewal, while the SET was still in progress
        $this->assertTrue(strpos($out, 'other client ping') < strpos($out, 'set returned'));
        $this->assertStringContains("done\n", $out);
    }

    public function testCredentialProviderExceptionDestructorClosesClient()
    {
        $this->skipIfTlsDisabled();

        [$status, $out] = $this->runProviderScenario('exception_destructor');
        $this->assertEquals(0, $status);
        $this->assertStringContains("ping returned true\n", $out);
        $this->assertStringContains("ping after: false\n", $out);
        $this->assertStringContains("done\n", $out);
    }

    public function testCredentialProviderTimeoutLeavesShutdownFunctionsWorking()
    {
        $this->skipIfTlsDisabled();
        [$status, $out] = $this->runProviderScenario('timeout_shutdown');
        $this->assertEquals(255, $status);
        $this->assertStringContains("looping\n", $out);
        $this->assertFalse(str_contains($out, 'continued'));
        // The callable that timed out no longer counts as running
        $this->assertStringContains("shutdown multi: ok\n", $out);
        $this->assertStringContains("shutdown refresh: 'OK'\n", $out);
    }

    public function testCredentialProviderFatalErrorStopsScript()
    {
        $this->skipIfTlsDisabled();

        [$status, $out] = $this->runProviderScenario('fatal');
        // A fatal error exits with 255; a crash at shutdown would end with a signal instead
        $this->assertEquals(255, $status);
        $this->assertStringContains("exhausting memory\n", $out);
        $this->assertFalse(str_contains($out, 'continued'));
    }

    /**
     * Invalid providers and results are rejected at connect, before any connection,
     * with messages that do not contain the credentials.
     */
    public function testCredentialProviderRejectsInvalidResults()
    {
        $valid = self::PROVIDER_CREDENTIALS;
        $cases = [
            'must return an array' => fn () => 'not an array',
            'accessKeyId must be a non-blank string' => fn () => ['secretAccessKey' => 'provider_secret_key'],
            'accessKeyId must be a non-blank string ' => fn () => ['accessKeyId' => '   '] + $valid,
            'accessKeyId must be a non-blank string  ' => fn () => ['accessKeyId' => 123] + $valid,
            'secretAccessKey must be a non-blank string' => fn () => ['secretAccessKey' => ''] + $valid,
            'sessionToken must be a string or null' => fn () => ['sessionToken' => 5] + $valid,
            'expiresAt must be an integer or null' => fn () => ['expiresAt' => '123'] + $valid,
            'have already expired' => fn () => ['expiresAt' => (time() - 60) * 1000] + $valid,
            'expiresAt must be a Unix time in milliseconds' => fn () => ['expiresAt' => 0] + $valid,
            'expiresAt must be a Unix time in milliseconds ' => fn () => ['expiresAt' => -1] + $valid,
            'accessKeyId must be valid UTF-8' => fn () => ['accessKeyId' => "key\xff"] + $valid,
            'secretAccessKey must be valid UTF-8' => fn () => ['secretAccessKey' => "\xc0\x80"] + $valid,
            'sessionToken must be valid UTF-8' => fn () => ['sessionToken' => "\xed\xa0\x80"] + $valid,
            'accessKeyId must be valid UTF-8 ' => fn () => ['accessKeyId' => "\xe0\x80\x80"] + $valid,
            'accessKeyId must be valid UTF-8  ' => fn () => ['accessKeyId' => "\xf4\x90\x80\x80"] + $valid,
            'accessKeyId must be a non-blank string   ' => fn () => ['accessKeyId' => "\u{00A0}\u{3000}"] + $valid,
            'exceed 1 MiB' => fn () => ['sessionToken' => str_repeat('t', 1024 * 1024 + 1)] + $valid,
            'too long to sign' => fn () => ['sessionToken' => str_repeat('t', 60 * 1024)] + $valid,
            // '+' takes three bytes URL-encoded
            'too long to sign ' => fn () => ['sessionToken' => str_repeat('+', 20475)] + $valid,
            'exceed 1 MiB ' => fn () => [
                'accessKeyId' => str_repeat('a', 400000),
                'secretAccessKey' => str_repeat('s', 400000),
                'sessionToken' => str_repeat('t', 400000),
            ],
        ];

        foreach ($cases as $expected => $provider) {
            try {
                $this->connectWithProvider($provider);
                $this->fail("Expected rejection: $expected");
            } catch (ValkeyGlideException $exception) {
                $this->assertStringContains(trim($expected), $exception->getMessage());
                $this->assertFalse(str_contains($exception->getMessage(), 'provider_secret_key'));
            }
        }
    }

    public function testCredentialProviderThrowingAtConnect()
    {
        try {
            $this->connectWithProvider(function () {
                throw new RuntimeException('vault unavailable');
            });
            $this->fail('Expected connect() to throw');
        } catch (ValkeyGlideException $exception) {
            $this->assertStringContains('credentialProvider threw an exception', $exception->getMessage());
            $previous = $exception->getPrevious();
            $this->assertTrue($previous instanceof RuntimeException);
            $this->assertEquals('vault unavailable', $previous?->getMessage());
        }
    }

    public function testCredentialProviderMustBeCallable()
    {
        $this->assertThrowsMatch(
            42,
            fn ($provider) => $this->connectWithProvider($provider),
            '/credentialProvider must be callable/'
        );
        $this->assertThrowsMatch(
            'no_such_function_for_credentials',
            fn ($provider) => $this->connectWithProvider($provider),
            '/credentialProvider must be callable/'
        );
    }

    public function testCredentialProviderMustBeInsideIamConfig()
    {
        $client = new ValkeyGlide();
        $this->assertThrowsMatch(
            null,
            fn () => $client->connect(
                addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
                credentials: [
                    'username' => 'default',
                    ValkeyGlide::IAM_CONFIG_CREDENTIAL_PROVIDER => fn () => self::PROVIDER_CREDENTIALS,
                ]
            ),
            '/credentialProvider must be set inside iamConfig/'
        );

        // Also next to a valid iamConfig
        $args = $this->credentialProviderArgs(fn () => self::PROVIDER_CREDENTIALS);
        $args['credentials'][ValkeyGlide::IAM_CONFIG_CREDENTIAL_PROVIDER] = fn () => self::PROVIDER_CREDENTIALS;
        $this->assertThrowsMatch(
            null,
            fn () => $client->connect(...$args),
            '/credentialProvider must be set inside iamConfig/'
        );
    }

    public function testCredentialProviderRejectedByMonitor()
    {
        $args = $this->credentialProviderArgs(fn () => self::PROVIDER_CREDENTIALS);
        $this->assertThrowsMatch(
            null,
            fn () => new ValkeyGlideMonitor(
                addresses: $args['addresses'],
                use_tls: true,
                credentials: $args['credentials']
            ),
            '/credentialProvider is not supported by ValkeyGlideMonitor/'
        );
    }

    public function testCredentialProviderWithAddressResolverRejected()
    {
        $calls = 0;
        $args = $this->credentialProviderArgs(function () use (&$calls) {
            $calls++;
            return self::PROVIDER_CREDENTIALS;
        });
        $args['address_resolver'] = fn ($host, $port) => ['host' => $host, 'port' => $port];

        $client = new ValkeyGlide();
        $this->assertThrowsMatch(
            null,
            fn () => $client->connect(...$args),
            '/cannot be combined with address_resolver/'
        );
        $this->assertEquals(0, $calls);
    }
}
