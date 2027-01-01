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
require_once __DIR__ . "/../vendor/autoload.php";
require_once __DIR__ . "/Connection_request/AuthenticationInfo.php";
require_once __DIR__ . "/Connection_request/ClientCircuitBreakerConfig.php";
require_once __DIR__ . "/Connection_request/CompressionBackend.php";
require_once __DIR__ . "/Connection_request/CompressionConfig.php";
require_once __DIR__ . "/Connection_request/ClientCertReloadConfig.php";
require_once __DIR__ . "/Connection_request/ConnectionRequest.php";
require_once __DIR__ . "/Connection_request/ConnectionRetryStrategy.php";
require_once __DIR__ . "/Connection_request/NodeAddress.php";
require_once __DIR__ . "/Connection_request/NodeDiscoveryMode.php";
require_once __DIR__ . "/Connection_request/PeriodicChecksDisabled.php";
require_once __DIR__ . "/Connection_request/PeriodicChecksManualInterval.php";
require_once __DIR__ . "/Connection_request/ProtocolVersion.php";
require_once __DIR__ . "/Connection_request/PubSubChannelsOrPatterns.php";
require_once __DIR__ . "/Connection_request/PubSubChannelType.php";
require_once __DIR__ . "/Connection_request/PubSubSubscriptions.php";
require_once __DIR__ . "/Connection_request/ReadFrom.php";
require_once __DIR__ . "/Connection_request/TlsMode.php";
require_once __DIR__ . "/GPBMetadata/ConnectionRequest.php";

/**
 * ValkeyGlide Base Test Class
 * Abstract base class providing infrastructure methods for ValkeyGlide tests
 * Contains no actual test methods - only setup and helper functionality
 */
class ConnectionRequestTest extends \TestSuite
{
    /** Internal helper function to call from C to deserialize the message to a ConnectionRequest object */
    public static function deserialize($data): \Connection_request\ConnectionRequest
    {
        $connection_request = new \Connection_request\ConnectionRequest();
        $connection_request->mergeFromString($data);
        return $connection_request;
    }

    public function setUp(): void
    {
        // No-op.
    }

    public function testStandaloneBasicConstructor()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor([
            ['host' => 'localhost', 'port' => 8080]
        ]);

        $this->assertFalse($request->getClusterModeEnabled());

        $addresses = $request->getAddresses();
        $this->assertEquals(1, count($addresses));

        $address = $addresses[0];
        $this->assertEquals('localhost', $address->getHost());
        $this->assertEquals(8080, $address->getPort());
    }

    public function testStandaloneMultipleAddresses()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor([
            ['host' => 'localhost', 'port' => 8080],
            ['host' => '172.0.1.24', 'port' => 9000]]);

        $addresses = $request->getAddresses();
        $this->assertEquals(2, count($addresses));

        $address = $addresses[0];
        $this->assertEquals('localhost', $address->getHost());
        $this->assertEquals(8080, $address->getPort());

        $address = $addresses[1];
        $this->assertEquals('172.0.1.24', $address->getHost());
        $this->assertEquals(9000, $address->getPort());
    }

    public function testClusterBasicConstructor()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor([
            ['host' => 'localhost', 'port' => 8080]
        ]);
        $this->assertTrue($request->getClusterModeEnabled());

        $addresses = $request->getAddresses();
        $this->assertEquals(1, count($addresses));

        $address = $addresses[0];
        $this->assertEquals('localhost', $address->getHost());
        $this->assertEquals(8080, $address->getPort());
    }

    public function testClusterMultipleAddresses()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor([
            ['host' => 'localhost', 'port' => 8080],
            ['host' => '172.0.1.24', 'port' => 9000]]);

        $addresses = $request->getAddresses();
        $this->assertEquals(2, count($addresses));

        $address = $addresses[0];
        $this->assertEquals('localhost', $address->getHost());
        $this->assertEquals(8080, $address->getPort());

        $address = $addresses[1];
        $this->assertEquals('172.0.1.24', $address->getHost());
        $this->assertEquals(9000, $address->getPort());
    }

    public function testStandaloneCredentials()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(
            credentials: ['username' => 'user', 'password' => 'pass']
        );

        $authentication_info = $request->getAuthenticationInfo();
        $this->assertEquals('user', $authentication_info->getUsername());
        $this->assertEquals('pass', $authentication_info->getPassword());
    }

    public function testClusterCredentials()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(
            credentials: ['username' => 'user', 'password' => 'pass']
        );

        $authentication_info = $request->getAuthenticationInfo();
        $this->assertEquals('user', $authentication_info->getUsername());
        $this->assertEquals('pass', $authentication_info->getPassword());
    }

    /* PHPRedis RedisCluster-style $auth: a password, [password], [user, password] or
     * ['user' => ..., 'pass' => ...], and GLIDE's own credentials array (#454) */
    public function testClusterPhpRedisStyleAuth()
    {
        $cases = [
            ['pass', '', 'pass'],
            [['pass'], '', 'pass'],
            [['user', 'pass'], 'user', 'pass'],
            [['user' => 'user', 'pass' => 'pass'], 'user', 'pass'],
            /* As in PHPRedis, the user is index 0 or 'user' and the password index 1 or 'pass' */
            [[0 => 'user', 'pass' => 'pass'], 'user', 'pass'],
            [['username' => 'user', 'password' => 'pass'], 'user', 'pass'],
            [['password' => 'pass'], '', 'pass'],
            /* As in PHPRedis, a null or false user means none, and scalars are converted */
            [[null, 'pass'], '', 'pass'],
            [[false, 'pass'], '', 'pass'],
            [12345, '', '12345'],
            [['user', 12345], 'user', '12345'],
        ];
        foreach ($cases as [$auth, $user, $pass]) {
            $request = ClientConstructorMock::simulate_cluster_phpredis_constructor(auth: $auth);
            $info = $request->getAuthenticationInfo();
            $this->assertNotNull($info, 'auth ' . json_encode($auth));
            $this->assertEquals($user, $info->getUsername());
            $this->assertEquals($pass, $info->getPassword());
        }

        $this->assertNull(ClientConstructorMock::simulate_cluster_phpredis_constructor(seeds: [['host' => 'localhost', 'port' => 7001]])->getAuthenticationInfo());

        /* As in PHPRedis, false, or a null or false password with no user, means no credentials,
         * so an unset getenv() password connects without one */
        foreach ([false, [null], [false], [null, null], ['user' => false, 'pass' => null]] as $auth) {
            $request = ClientConstructorMock::simulate_cluster_phpredis_constructor(auth: $auth);
            $this->assertNull($request->getAuthenticationInfo(), 'auth ' . json_encode($auth));
        }
    }

    public function testClusterPhpRedisStyleAuthInvalid()
    {
        $invalid = [
            /* PHPRedis connects with a warning; a malformed array is rejected here instead */
            [], ['a', 'b', 'c'],
            [['nested']], ['user', ['nested']],
            /* A user with no password */
            ['user', null],
            /* GLIDE and PHPRedis keys mixed */
            ['user' => 'user', 'password' => 'pass'],
        ];
        foreach ($invalid as $auth) {
            $this->assertThrowsMatch($auth, function ($auth) {
                ClientConstructorMock::simulate_cluster_phpredis_constructor(auth: $auth);
            }, '/\$auth must be/');
        }
    }

    /* PHPRedis-style $timeout is the connection timeout and $read_timeout the request
     * timeout, both in seconds (#455) */
    public function testClusterPhpRedisStyleTimeouts()
    {
        $request = ClientConstructorMock::simulate_cluster_phpredis_constructor(timeout: 1.5, read_timeout: 0.25);
        $this->assertEquals(1500, $request->getConnectionTimeout());
        $this->assertEquals(250, $request->getRequestTimeout());

        /* A $timeout of 0 keeps the default connection timeout */
        $default = ClientConstructorMock::simulate_cluster_phpredis_constructor(seeds: [['host' => 'localhost', 'port' => 7001]])->getConnectionTimeout();
        $request = ClientConstructorMock::simulate_cluster_phpredis_constructor(timeout: 0.0);
        $this->assertEquals($default, $request->getConnectionTimeout());

        /* Under 1 ms still sets a timeout */
        $request = ClientConstructorMock::simulate_cluster_phpredis_constructor(timeout: 0.0004);
        $this->assertEquals(1, $request->getConnectionTimeout());

        foreach ([-1.0, INF, NAN, 3000000.0] as $timeout) {
            $this->assertThrowsMatch($timeout, function ($timeout) {
                ClientConstructorMock::simulate_cluster_phpredis_constructor(timeout: $timeout);
            }, '/\$timeout must be/');
        }

        /* $read_timeout gets the same checks: 0 keeps the default, under 1 ms sets 1 ms */
        $default = ClientConstructorMock::simulate_cluster_phpredis_constructor(seeds: [['host' => 'localhost', 'port' => 7001]])->getRequestTimeout();
        $request = ClientConstructorMock::simulate_cluster_phpredis_constructor(read_timeout: 0.0);
        $this->assertEquals($default, $request->getRequestTimeout());
        $request = ClientConstructorMock::simulate_cluster_phpredis_constructor(read_timeout: 0.0004);
        $this->assertEquals(1, $request->getRequestTimeout());

        foreach ([-1.0, INF, NAN, 3000000.0] as $read_timeout) {
            $this->assertThrowsMatch($read_timeout, function ($read_timeout) {
                ClientConstructorMock::simulate_cluster_phpredis_constructor(read_timeout: $read_timeout);
            }, '/\$read_timeout must be/');
        }
    }

    /* A PHPRedis-style parameter conflicts with the ValkeyGlide-style parameter it maps to */
    public function testClusterPhpRedisStyleConflicts()
    {
        $seeds = [['host' => 'localhost', 'port' => 7001]];
        $conflicts = [
            '/PHPRedis-style and ValkeyGlide-style/' => fn() => ClientConstructorMock::simulate_cluster_phpredis_constructor(seeds: $seeds, addresses: $seeds),
            "/'read_timeout' and 'request_timeout'/" => fn() => ClientConstructorMock::simulate_cluster_phpredis_constructor(read_timeout: 1.0, request_timeout: 500),
            "/'timeout' and advanced_config/"        => fn() => ClientConstructorMock::simulate_cluster_phpredis_constructor(timeout: 1.0, advanced_config: ['connection_timeout' => 500]),
            "/'auth' and 'credentials'/"             => fn() => ClientConstructorMock::simulate_cluster_phpredis_constructor(auth: 'pass', credentials: ['password' => 'pass']),
        ];
        foreach ($conflicts as $regex => $construct) {
            $this->assertThrowsMatch(null, fn() => $construct(), $regex);
        }

        /* A $timeout or $read_timeout of 0 has no effect, so it doesn't conflict */
        $request = ClientConstructorMock::simulate_cluster_phpredis_constructor(timeout: 0.0, advanced_config: ['connection_timeout' => 500]);
        $this->assertEquals(500, $request->getConnectionTimeout());
        $request = ClientConstructorMock::simulate_cluster_phpredis_constructor(read_timeout: 0.0, request_timeout: 500);
        $this->assertEquals(500, $request->getRequestTimeout());

        /* $timeout and $request_timeout set different timeouts, so they combine */
        $request = ClientConstructorMock::simulate_cluster_phpredis_constructor(timeout: 1.0, request_timeout: 500);
        $this->assertEquals(1000, $request->getConnectionTimeout());
        $this->assertEquals(500, $request->getRequestTimeout());
    }

    public function testStandaloneReadFrom()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(
            read_from: ValkeyGlide::READ_FROM_AZ_AFFINITY,
            client_az: 'us-east-1a'
        );
        $this->assertEquals(\Connection_request\ReadFrom::AZAffinity, $request->getReadFrom());
    }

    public function testClusterReadFrom()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(
            read_from: ValkeyGlide::READ_FROM_AZ_AFFINITY_REPLICAS_AND_PRIMARY,
            client_az: 'us-east-1a'
        );
        $this->assertEquals(\Connection_request\ReadFrom::AZAffinityReplicasAndPrimary, $request->getReadFrom());
    }

    public function testStandaloneReadFromAzAffinityAllNodes()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(
            read_from: ValkeyGlide::READ_FROM_AZ_AFFINITY_ALL_NODES,
            client_az: 'us-east-1a'
        );
        $this->assertEquals(\Connection_request\ReadFrom::AZAffinityAllNodes, $request->getReadFrom());
    }

    public function testClusterReadFromAzAffinityAllNodes()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(
            read_from: ValkeyGlide::READ_FROM_AZ_AFFINITY_ALL_NODES,
            client_az: 'us-east-1a'
        );
        $this->assertEquals(\Connection_request\ReadFrom::AZAffinityAllNodes, $request->getReadFrom());
    }

    public function testStandaloneAzAffinityAllNodesRequiresClientAz()
    {
        $this->assertThrowsMatch(
            null,
            function () {
                ClientConstructorMock::simulate_standalone_constructor(
                    read_from: ValkeyGlide::READ_FROM_AZ_AFFINITY_ALL_NODES
                );
            },
            '/client_az must be set when read_from is set to AZ_AFFINITY_ALL_NODES/'
        );
    }

    public function testClusterAzAffinityAllNodesRequiresClientAz()
    {
        $this->assertThrowsMatch(
            null,
            function () {
                ClientConstructorMock::simulate_cluster_constructor(
                    read_from: ValkeyGlide::READ_FROM_AZ_AFFINITY_ALL_NODES
                );
            },
            '/client_az must be set when read_from is set to AZ_AFFINITY_ALL_NODES/'
        );
    }

    /**
     * Every AZ-affinity strategy must require a client AZ, and each must report its own name in the
     * error. Mirrors the reference clients, which validate all three strategies rather than only the
     * newly added one, so a regression in any of them is caught here.
     */
    public function testAzAffinityStrategiesRequireClientAz()
    {
        $strategies = [
            ValkeyGlide::READ_FROM_AZ_AFFINITY                      => 'AZ_AFFINITY',
            ValkeyGlide::READ_FROM_AZ_AFFINITY_REPLICAS_AND_PRIMARY => 'AZ_AFFINITY_REPLICAS_AND_PRIMARY',
            ValkeyGlide::READ_FROM_AZ_AFFINITY_ALL_NODES           => 'AZ_AFFINITY_ALL_NODES',
        ];

        foreach ($strategies as $read_from => $name) {
            $pattern = '/client_az must be set when read_from is set to ' . preg_quote($name, '/') . '/';

            $this->assertThrowsMatch(
                null,
                function () use ($read_from) {
                    ClientConstructorMock::simulate_standalone_constructor(read_from: $read_from);
                },
                $pattern
            );

            $this->assertThrowsMatch(
                null,
                function () use ($read_from) {
                    ClientConstructorMock::simulate_cluster_constructor(read_from: $read_from);
                },
                $pattern
            );
        }
    }

    /**
     * Non-AZ strategies never require a client AZ. Confirms the validation is scoped to exactly the
     * AZ-affinity strategies and does not leak into the default/replica strategies.
     */
    public function testNonAzStrategiesDoNotRequireClientAz()
    {
        $strategies = [
            ValkeyGlide::READ_FROM_PRIMARY        => \Connection_request\ReadFrom::Primary,
            ValkeyGlide::READ_FROM_PREFER_REPLICA => \Connection_request\ReadFrom::PreferReplica,
        ];

        foreach ($strategies as $read_from => $expected) {
            $request = ClientConstructorMock::simulate_standalone_constructor(read_from: $read_from);
            $this->assertEquals($expected, $request->getReadFrom());
        }
    }

    /**
     * A client_az that is empty or whitespace-only is treated as absent. The core compares AZs with
     * exact equality and never trims, so a blank value would otherwise engage the strategy, match no
     * node, and silently fall back to routing across all nodes. Rejecting it surfaces the
     * misconfiguration at client creation instead.
     */
    public function testAzAffinityAllNodesRejectsBlankClientAz()
    {
        foreach (['', ' ', '   ', "\t", "\n", " \t\n "] as $blank) {
            $this->assertThrowsMatch(
                null,
                function () use ($blank) {
                    ClientConstructorMock::simulate_standalone_constructor(
                        read_from: ValkeyGlide::READ_FROM_AZ_AFFINITY_ALL_NODES,
                        client_az: $blank
                    );
                },
                '/client_az must be set when read_from is set to AZ_AFFINITY_ALL_NODES/'
            );
        }
    }

    /**
     * A client_az containing a NUL byte is rejected outright. The value reaches the core as a
     * NUL-terminated C string, so an embedded NUL would be silently truncated on the wire (e.g.
     * "us-east-1a\0x" would arrive as "us-east-1a"), changing AZ routing without the caller's
     * knowledge. A NUL is never part of a legitimate availability-zone name.
     */
    public function testClientAzRejectsNulBytes()
    {
        $nul_values = ["\0", "\0us-east-1a", " \0us-east-1a", "us-east-1a\0", "us-east-1a\0x"];

        foreach ($nul_values as $value) {
            $this->assertThrowsMatch(
                null,
                function () use ($value) {
                    ClientConstructorMock::simulate_standalone_constructor(
                        read_from: ValkeyGlide::READ_FROM_AZ_AFFINITY_ALL_NODES,
                        client_az: $value
                    );
                },
                '/client_az must not contain NUL bytes/'
            );
        }
    }

    /**
     * A credential containing a NUL byte is rejected. Credentials reach the core as NUL-terminated
     * C strings, so "abc\0def" would otherwise authenticate as "abc" (#468).
     */
    public function testCredentialsRejectNulBytes()
    {
        $credentials = [
            ["'username'", ['username' => "user\0x", 'password' => 'pass']],
            ["'password'", ['username' => 'user', 'password' => "pass\0x"]],
            ["'password'", ['password' => "\0"]],
            ["'clusterName'", ['username' => 'user', 'iamConfig' => ['clusterName' => "test\0x", 'region' => 'us-east-1']]],
            ["'region'", ['username' => 'user', 'iamConfig' => ['clusterName' => 'test', 'region' => "us-east-1\0x"]]],
        ];
        foreach ($credentials as [$key, $credential]) {
            foreach (['simulate_standalone_constructor', 'simulate_cluster_constructor'] as $constructor) {
                $this->assertThrowsMatch(
                    null,
                    fn () => ClientConstructorMock::$constructor(credentials: $credential),
                    "/Credential $key must not contain NUL bytes/"
                );
            }
        }

        /* Every PHPRedis-style cluster $auth form maps to the same credentials */
        $auths = [
            ["'password'", "pass\0x"],
            ["'password'", ["pass\0x"]],
            ["'username'", ["user\0x", 'pass']],
            ["'password'", ['user' => 'user', 'pass' => "pass\0x"]],
        ];
        foreach ($auths as [$key, $auth]) {
            $this->assertThrowsMatch(
                null,
                fn () => ClientConstructorMock::simulate_cluster_phpredis_constructor(auth: $auth),
                "/Credential $key must not contain NUL bytes/"
            );
        }
    }

    /**
     * A client_az with leading or trailing whitespace (e.g. "us-east-1a\n" from getenv or
     * file_get_contents) is rejected. It has content but would never match a node under the core's
     * exact-equality compare, silently falling back to reading across all nodes. Rejecting it
     * surfaces the misconfiguration at client creation instead.
     */
    public function testClientAzRejectsSurroundingWhitespace()
    {
        $padded = ["us-east-1a\n", " us-east-1a", "us-east-1a ", "\tus-east-1a", " us-east-1a "];

        foreach ($padded as $value) {
            $this->assertThrowsMatch(
                null,
                function () use ($value) {
                    ClientConstructorMock::simulate_standalone_constructor(
                        read_from: ValkeyGlide::READ_FROM_AZ_AFFINITY_ALL_NODES,
                        client_az: $value
                    );
                },
                '/client_az must not have leading or trailing whitespace/'
            );
        }
    }

    public function testStandaloneNodeDiscoveryModeDefault()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor();
        $this->assertEquals(\Connection_request\NodeDiscoveryMode::Standard, $request->getNodeDiscoveryMode());
    }

    public function testStandaloneNodeDiscoveryModeStandard()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(
            node_discovery_mode: ValkeyGlide::NODE_DISCOVERY_MODE_STANDARD
        );
        $this->assertEquals(\Connection_request\NodeDiscoveryMode::Standard, $request->getNodeDiscoveryMode());
    }

    public function testStandaloneNodeDiscoveryModeStatic()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(
            node_discovery_mode: ValkeyGlide::NODE_DISCOVERY_MODE_STATIC
        );
        $this->assertEquals(\Connection_request\NodeDiscoveryMode::PBStatic, $request->getNodeDiscoveryMode());
    }

    public function testStandaloneNodeDiscoveryModeDiscoverAll()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(
            node_discovery_mode: ValkeyGlide::NODE_DISCOVERY_MODE_DISCOVER_ALL
        );
        $this->assertEquals(\Connection_request\NodeDiscoveryMode::DiscoverAll, $request->getNodeDiscoveryMode());
    }

    public function testStandaloneNodeDiscoveryModeInvalidThrows()
    {
        $this->assertThrows(ValkeyGlideException::class, function () {
            ClientConstructorMock::simulate_standalone_constructor(node_discovery_mode: 99);
        });
    }

    public function testStandaloneRequestTimeout()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(request_timeout: 999);
        $this->assertEquals(999, $request->getRequestTimeout());
    }

    public function testClusterRequestTimeout()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(request_timeout: 999);
        $this->assertEquals(999, $request->getRequestTimeout());
    }

    public function testStandaloneReconnectStrategy()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(
            reconnect_strategy: ['num_of_retries' => 2, 'factor' => 3, 'exponent_base' => 7, 'jitter_percent' => 15]
        );

        $connection_retry_strategy = $request->getConnectionRetryStrategy();
        $this->assertEquals(2, $connection_retry_strategy->getNumberOfRetries());
        $this->assertEquals(3, $connection_retry_strategy->getFactor());
        $this->assertEquals(7, $connection_retry_strategy->getExponentBase());
        $this->assertEquals(15, $connection_retry_strategy->getJitterPercent());
    }

    public function testClusterReconnectStrategy()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(
            reconnect_strategy: ['num_of_retries' => 2, 'factor' => 3, 'exponent_base' => 7, 'jitter_percent' => 15]
        );

        $connection_retry_strategy = $request->getConnectionRetryStrategy();
        $this->assertEquals(2, $connection_retry_strategy->getNumberOfRetries());
        $this->assertEquals(3, $connection_retry_strategy->getFactor());
        $this->assertEquals(7, $connection_retry_strategy->getExponentBase());
        $this->assertEquals(15, $connection_retry_strategy->getJitterPercent());
    }

    public function testStandaloneClientName()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(client_name: 'foobar');
        $this->assertEquals('foobar', $request->getClientName());
    }

    public function testClusterClientName()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(client_name: 'foobar');
        $this->assertEquals('foobar', $request->getClientName());
    }

    public function testStandaloneClientAz()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(client_az: 'us-east-1');
        $this->assertEquals('us-east-1', $request->getClientAz());
    }

    public function testClusterClientAz()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(client_az: 'us-east-1');
        $this->assertEquals('us-east-1', $request->getClientAz());
    }

    /* Without a connection timeout, the default is 2 s, as in the core and the other
     * GLIDE clients */
    public function testDefaultConnectionTimeout()
    {
        $this->assertEquals(2000, ClientConstructorMock::simulate_standalone_constructor()->getConnectionTimeout());
        $this->assertEquals(2000, ClientConstructorMock::simulate_cluster_constructor()->getConnectionTimeout());
        $this->assertEquals(2000, ClientConstructorMock::simulate_cluster_phpredis_constructor(timeout: 0.0)->getConnectionTimeout());
    }

    /* The core defaults TCP_NODELAY to on; builds can't leave the field unset, so the extension
     * sends it */
    public function testTcpNodelayIsSet()
    {
        $this->assertTrue(ClientConstructorMock::simulate_standalone_constructor()->getTcpNodelay());
        $this->assertTrue(ClientConstructorMock::simulate_cluster_constructor()->getTcpNodelay());
    }

    public function testStandaloneAdvancedConfig()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(advanced_config: ['connection_timeout' => 999]);
        $this->assertEquals(999, $request->getConnectionTimeout());
    }

    public function testClusterAdvancedConfig()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(advanced_config: ['connection_timeout' => 999]);
        $this->assertEquals(999, $request->getConnectionTimeout());
    }

    public function testStandaloneLazyConnect()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(lazy_connect: true);
        $this->assertEquals(true, $request->getLazyConnect());
    }

    public function testClusterLazyConnect()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(lazy_connect: true);
        $this->assertEquals(true, $request->getLazyConnect());
    }

    public function testStandaloneSearchCoordinatorDefaultsToFalse()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor();
        $this->assertEquals(false, $request->getSearchCoordinator());
    }

    public function testStandaloneSearchCoordinator()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(search_coordinator: true);
        $this->assertEquals(true, $request->getSearchCoordinator());
    }

    public function testClusterSearchCoordinatorDefaultsToFalse()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor();
        $this->assertEquals(false, $request->getSearchCoordinator());
    }

    public function testClusterSearchCoordinator()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(search_coordinator: true);
        $this->assertEquals(true, $request->getSearchCoordinator());
    }

    public function testClusterSearchCoordinatorExplicitFalse()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(search_coordinator: false);
        $this->assertEquals(false, $request->getSearchCoordinator());
    }

    public function testClusterRecoveryRequestsQueueSizeDefaultsToUnset()
    {
        // A wire 0 leaves the core default (1000)
        $request = ClientConstructorMock::simulate_cluster_constructor();
        $this->assertEquals(0, $request->getRecoveryRequestsQueueSize());
        $request = ClientConstructorMock::simulate_cluster_constructor(recovery_requests_queue_size: null);
        $this->assertEquals(0, $request->getRecoveryRequestsQueueSize());
    }

    public function testClusterRecoveryRequestsQueueSize()
    {
        // The size is sent plus 1, so that 0 (queue disabled) differs from unset
        foreach ([500 => 501, 0 => 1, 4294967294 => 4294967295] as $size => $wire) {
            $request = ClientConstructorMock::simulate_cluster_constructor(recovery_requests_queue_size: $size);
            // The protobuf library reads a uint32 above 2^31 - 1 back as a negative int
            $this->assertEquals($wire, $request->getRecoveryRequestsQueueSize() & 0xFFFFFFFF);
        }
    }

    public function testClusterRecoveryRequestsQueueSizeOutOfRange()
    {
        foreach ([-1, 4294967295, PHP_INT_MIN, PHP_INT_MAX] as $size) {
            $this->assertThrowsMatch(
                $size,
                function ($size) {
                    ClientConstructorMock::simulate_cluster_constructor(recovery_requests_queue_size: $size);
                },
                '/^recovery_requests_queue_size must be an integer between 0 and 4294967294\.$/'
            );
        }
    }

    public function testInflightRequestsLimitDefaultsToUnset()
    {
        // A wire 0 leaves the core default (1000)
        foreach (['simulate_standalone_constructor', 'simulate_cluster_constructor'] as $method) {
            $request = ClientConstructorMock::$method();
            $this->assertEquals(0, $request->getInflightRequestsLimit());
            $request = ClientConstructorMock::$method(inflight_requests_limit: null);
            $this->assertEquals(0, $request->getInflightRequestsLimit());
        }
    }

    public function testInflightRequestsLimit()
    {
        foreach (['simulate_standalone_constructor', 'simulate_cluster_constructor'] as $method) {
            foreach ([1, 250, 4294967295] as $limit) {
                $request = ClientConstructorMock::$method(inflight_requests_limit: $limit);
                // The protobuf library reads a uint32 above 2^31 - 1 back as a negative int
                $this->assertEquals($limit, $request->getInflightRequestsLimit() & 0xFFFFFFFF);
            }
        }
    }

    public function testInflightRequestsLimitOutOfRange()
    {
        foreach (['simulate_standalone_constructor', 'simulate_cluster_constructor'] as $method) {
            foreach ([0, -1, 4294967296, PHP_INT_MIN, PHP_INT_MAX] as $limit) {
                $this->assertThrowsMatch(
                    $limit,
                    fn($limit) => ClientConstructorMock::$method(inflight_requests_limit: $limit),
                    '/^inflight_requests_limit must be an integer between 1 and 4294967295\.$/'
                );
            }
        }
    }

    public function testStandaloneDatabaseId()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(database_id: 7);
        $this->assertEquals(7, $request->getDatabaseId());
    }

    public function testClusterDatabaseId()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(database_id: 5);
        $this->assertEquals(5, $request->getDatabaseId());
    }

    public function testClusterDatabaseIdDefault()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor();
        $this->assertEquals(0, $request->getDatabaseId());
    }

    public function testStandaloneDatabaseIdNegative()
    {
        try {
            ClientConstructorMock::simulate_standalone_constructor(database_id: -1);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains('Database ID must be non-negative', $e->getMessage());
        }
    }

    public function testClusterDatabaseIdNegative()
    {
        try {
            ClientConstructorMock::simulate_cluster_constructor(database_id: -1);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains('Database ID must be non-negative', $e->getMessage());
        }
    }

    public function testClusterPeriodicChecksDisabled()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(
            periodic_checks: ValkeyGlideCluster::PERIODIC_CHECK_DISABLED
        );

        $this->assertTrue($request->hasPeriodicChecksDisabled());
        $this->assertFalse($request->hasPeriodicChecksManualInterval());
    }

    public function testClusterPeriodicChecksDefault()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(
            periodic_checks: ValkeyGlideCluster::PERIODIC_CHECK_ENABLED_DEFAULT_CONFIGS
        );

        // Neither oneof member is set, so the core applies its default interval.
        // Sending a manual interval of 0 seconds made the core run topology checks
        // back-to-back (issue #344).
        $this->assertFalse($request->hasPeriodicChecksDisabled());
        $this->assertFalse($request->hasPeriodicChecksManualInterval());
        $this->assertEquals('', $request->getPeriodicChecks());
    }

    public function testClusterPeriodicChecksNull()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(periodic_checks: null);

        $this->assertFalse($request->hasPeriodicChecksDisabled());
        $this->assertFalse($request->hasPeriodicChecksManualInterval());
        $this->assertEquals('', $request->getPeriodicChecks());
    }

    public function testClusterPeriodicChecksManualInterval()
    {
        foreach ([1, 300, 4294967295] as $interval) {
            $request = ClientConstructorMock::simulate_cluster_constructor(
                periodic_checks: ['duration_in_sec' => $interval]
            );

            $this->assertEquals('periodic_checks_manual_interval', $request->getPeriodicChecks());
            $this->assertFalse($request->hasPeriodicChecksDisabled());
            /* The protobuf runtime reads a uint32 above 2^31 - 1 as a negative int */
            $this->assertEquals($interval, $request->getPeriodicChecksManualInterval()->getDurationInSec() & 0xFFFFFFFF);
        }
    }

    /* An interval of 0 made the core run topology checks back-to-back (issue #344), and one
     * above the core's uint32 would wrap, so both are rejected rather than sent */
    public function testClusterPeriodicChecksManualIntervalInvalid()
    {
        $out_of_range = [
            ['duration_in_sec' => 0],
            ['duration_in_sec' => -1],
            ['duration_in_sec' => 4294967296],
            ['duration_in_sec' => PHP_INT_MAX],
        ];
        foreach ($out_of_range as $periodic_checks) {
            $this->assertThrowsMatch($periodic_checks, function ($periodic_checks) {
                ClientConstructorMock::simulate_cluster_constructor(periodic_checks: $periodic_checks);
            }, "/^periodic_checks 'duration_in_sec' must be a positive integer/");
        }

        $wrong_shape = [
            /* Not an integer */
            ['duration_in_sec' => '300'],
            ['duration_in_sec' => 300.0],
            ['duration_in_sec' => null],
            ['duration_in_sec' => true],
            /* Missing or extra keys */
            [],
            [300],
            ['duration' => 300],
            ['duration_in_sec' => 300, 'jitter' => 1],
        ];
        foreach ($wrong_shape as $periodic_checks) {
            $this->assertThrowsMatch($periodic_checks, function ($periodic_checks) {
                ClientConstructorMock::simulate_cluster_constructor(periodic_checks: $periodic_checks);
            }, "/^periodic_checks interval must be \\['duration_in_sec' => int\\]/");
        }
    }

    /* An integer other than the PERIODIC_CHECK_* constants is rejected, so an interval passed as
     * a bare integer does not silently fall back to the default */
    public function testClusterPeriodicChecksUnknownConstant()
    {
        foreach ([-1, 2, 60, 300] as $periodic_checks) {
            $this->assertThrowsMatch($periodic_checks, function ($periodic_checks) {
                ClientConstructorMock::simulate_cluster_constructor(periodic_checks: $periodic_checks);
            }, '/^periodic_checks must be ValkeyGlideCluster::PERIODIC_CHECK_ENABLED_DEFAULT_CONFIGS/');
        }
    }

    public function testStandalonePeriodicChecksNotSet()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor();

        $this->assertFalse($request->hasPeriodicChecksDisabled());
        $this->assertFalse($request->hasPeriodicChecksManualInterval());
        $this->assertEquals('', $request->getPeriodicChecks());
    }

    public function testClusterRefreshTopologyFromInitialNodesDefault()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor();
        $this->assertFalse($request->getRefreshTopologyFromInitialNodes());
    }

    public function testClusterRefreshTopologyFromInitialNodesEnabled()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(
            advanced_config: ['refresh_topology_from_initial_nodes' => true]
        );
        $this->assertTrue($request->getRefreshTopologyFromInitialNodes());
    }

    public function testClusterRefreshTopologyFromInitialNodesDisabled()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(
            advanced_config: ['refresh_topology_from_initial_nodes' => false]
        );
        $this->assertFalse($request->getRefreshTopologyFromInitialNodes());
    }

    public function testStandaloneRefreshTopologyFromInitialNodesIgnored()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(
            advanced_config: ['refresh_topology_from_initial_nodes' => true]
        );
        $this->assertFalse($request->getRefreshTopologyFromInitialNodes());
    }

    // ================================================================
    // Tls Tests
    // ================================================================

    // TlsMode Tests
    // -------------

    public function testTlsModeDefault()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor();
        $this->assertEquals(\Connection_request\TlsMode::NoTls, $request->getTlsMode());

        $request = ClientConstructorMock::simulate_cluster_constructor();
        $this->assertEquals(\Connection_request\TlsMode::NoTls, $request->getTlsMode());
    }

    public function testTlsModeUseTlsEnabled()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(use_tls: true);
        $this->assertEquals(\Connection_request\TlsMode::SecureTls, $request->getTlsMode());

        $request = ClientConstructorMock::simulate_cluster_constructor(use_tls: true);
        $this->assertEquals(\Connection_request\TlsMode::SecureTls, $request->getTlsMode());
    }

    public function testTlsModeUseTlsDisabled()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(use_tls: false);
        $this->assertEquals(\Connection_request\TlsMode::NoTls, $request->getTlsMode());

        $request = ClientConstructorMock::simulate_cluster_constructor(use_tls: false);
        $this->assertEquals(\Connection_request\TlsMode::NoTls, $request->getTlsMode());
    }

    public function testTlsModeStreamContext()
    {
        $stream_context = stream_context_create(['ssl' => ['option' => 'value']]);

        $request = ClientConstructorMock::simulate_standalone_constructor(context: $stream_context);
        $this->assertEquals(\Connection_request\TlsMode::SecureTls, $request->getTlsMode());

        $request = ClientConstructorMock::simulate_cluster_constructor(context: $stream_context);
        $this->assertEquals(\Connection_request\TlsMode::SecureTls, $request->getTlsMode());
    }

    public function testTlsModeStreamContextVerifyPeerEnabled()
    {
        $stream_context = stream_context_create(['ssl' => ['verify_peer' => true]]);

        $request = ClientConstructorMock::simulate_cluster_constructor(context: $stream_context);
        $this->assertEquals(\Connection_request\TlsMode::SecureTls, $request->getTlsMode());

        $request = ClientConstructorMock::simulate_cluster_constructor(context: $stream_context);
        $this->assertEquals(\Connection_request\TlsMode::SecureTls, $request->getTlsMode());
    }

    public function testTlsModeStreamContextVerifyPeerDisabled()
    {
        $stream_context = stream_context_create(['ssl' => ['verify_peer' => false]]);

        $request = ClientConstructorMock::simulate_standalone_constructor(context: $stream_context);
        $this->assertEquals(\Connection_request\TlsMode::InsecureTls, $request->getTlsMode());

        $request = ClientConstructorMock::simulate_standalone_constructor(context: $stream_context);
        $this->assertEquals(\Connection_request\TlsMode::InsecureTls, $request->getTlsMode());
    }

    public function testTlsModeTlsPrefix()
    {
        $host = 'localhost';
        $address = ['host' => 'tls://' . $host];

        $request = ClientConstructorMock::simulate_standalone_constructor([$address]);
        $this->assertEquals(\Connection_request\TlsMode::SecureTls, $request->getTlsMode());
        $this->assertEquals([$host], $this->get_addresses($request));

        $request = ClientConstructorMock::simulate_cluster_constructor([$address]);
        $this->assertEquals(\Connection_request\TlsMode::SecureTls, $request->getTlsMode());
        $this->assertEquals([$host], $this->get_addresses($request));
    }

    public function testTlsModeSslPrefix()
    {
        $host = 'localhost';
        $address = ['host' => 'ssl://' . $host];

        $request = ClientConstructorMock::simulate_standalone_constructor([$address]);
        $this->assertEquals(\Connection_request\TlsMode::SecureTls, $request->getTlsMode());
        $this->assertEquals([$host], $this->get_addresses($request));

        $request = ClientConstructorMock::simulate_cluster_constructor([$address]);
        $this->assertEquals(\Connection_request\TlsMode::SecureTls, $request->getTlsMode());
        $this->assertEquals([$host], $this->get_addresses($request));
    }

    public function testTlsModeAdvancedConfigUseInsecureTlsEnabled()
    {
        $advanced_config = ['tls_config' => ['use_insecure_tls' => true]];

        $request = ClientConstructorMock::simulate_standalone_constructor(use_tls: true, advanced_config: $advanced_config);
        $this->assertEquals(\Connection_request\TlsMode::InsecureTls, $request->getTlsMode());

        $request = ClientConstructorMock::simulate_cluster_constructor(use_tls: true, advanced_config: $advanced_config);
        $this->assertEquals(\Connection_request\TlsMode::InsecureTls, $request->getTlsMode());
    }

    public function testTlsModeAdvancedConfigUseInsecureTlsDisabled()
    {
        $advanced_config = ['tls_config' => ['use_insecure_tls' => false]];

        $request = ClientConstructorMock::simulate_standalone_constructor(use_tls: true, advanced_config: $advanced_config);
        $this->assertEquals(\Connection_request\TlsMode::SecureTls, $request->getTlsMode());

        $request = ClientConstructorMock::simulate_cluster_constructor(use_tls: true, advanced_config: $advanced_config);
        $this->assertEquals(\Connection_request\TlsMode::SecureTls, $request->getTlsMode());
    }

    public function testTlsModeAdvancedConfigUseInsecureTlsEnabledNoTls()
    {
        $advanced_config = ['tls_config' => ['use_insecure_tls' => true]];
        $expected_msg = 'Cannot configure insecure TLS when TLS is disabled.';

        try {
            ClientConstructorMock::simulate_standalone_constructor(advanced_config: $advanced_config);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertEquals($expected_msg, $e->getMessage());
        }

        try {
            ClientConstructorMock::simulate_cluster_constructor(advanced_config: $advanced_config);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertEquals($expected_msg, $e->getMessage());
        }
    }

    // RootCerts Tests
    // ---------------

    private const CERTIFICATE_DATA = "CERTIFICATE_DATA";

    public function testRootCertsDefault()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor();
        $this->assertEmpty($request->getRootCerts());

        $request = ClientConstructorMock::simulate_cluster_constructor();
        $this->assertEmpty($request->getRootCerts());
    }

    public function testRootCertsAdvancedConfig()
    {
        $advanced_config = ['tls_config' => ['root_certs' => self::CERTIFICATE_DATA]];

        $request = ClientConstructorMock::simulate_standalone_constructor(use_tls: true, advanced_config: $advanced_config);

        $root_certs = $request->getRootCerts();
        $this->assertEquals(1, $root_certs->count());
        $this->assertEquals(self::CERTIFICATE_DATA, $root_certs[0]);

        $request = ClientConstructorMock::simulate_cluster_constructor(use_tls: true, advanced_config: $advanced_config);

        $root_certs = $request->getRootCerts();
        $this->assertEquals(1, $root_certs->count());
        $this->assertEquals(self::CERTIFICATE_DATA, $root_certs[0]);
    }

    public function testRootCertsStreamContext()
    {
        $file_handle = tmpfile();
        fwrite($file_handle, self::CERTIFICATE_DATA);

        $file_path = stream_get_meta_data($file_handle)['uri'];
        $stream_context = stream_context_create(['ssl' => ['cafile' => $file_path]]);

        $request = ClientConstructorMock::simulate_standalone_constructor(use_tls: true, context: $stream_context);

        $root_certs = $request->getRootCerts();
        $this->assertEquals(1, $root_certs->count());
        $this->assertEquals(self::CERTIFICATE_DATA, $root_certs[0]);

        $request = ClientConstructorMock::simulate_cluster_constructor(use_tls: true, context: $stream_context);

        $root_certs = $request->getRootCerts();
        $this->assertEquals(1, $root_certs->count());
        $this->assertEquals(self::CERTIFICATE_DATA, $root_certs[0]);

        fclose($file_handle);
    }

    public function testRootCertStreamContextInvalidPath()
    {
        $stream_context = stream_context_create(['ssl' => ['cafile' => '/invalid/cert.pem']]);
        $expected_msg = 'Failed to load root certificate from file';

        try {
            ClientConstructorMock::simulate_standalone_constructor(use_tls: true, context: $stream_context);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }

        try {
            ClientConstructorMock::simulate_cluster_constructor(use_tls: true, context: $stream_context);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }
    }

    public function testRootCertsAdvancedConfigAndStreamContext()
    {
        $advanced_config = ['tls_config' => []];
        $stream_context = stream_context_create(['ssl' => ['option' => 'value']]);
        $expected_msg = 'At most one of stream context or advanced TLS config can be specified.';

        try {
            ClientConstructorMock::simulate_standalone_constructor(advanced_config: $advanced_config, context: $stream_context);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }

        try {
            ClientConstructorMock::simulate_cluster_constructor(advanced_config: $advanced_config, context: $stream_context);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }
    }

    // mTLS (client cert/key) Tests
    // -----------------------------

    private const CLIENT_CERT_DATA = "CLIENT_CERT_DATA";
    private const CLIENT_KEY_DATA  = "CLIENT_KEY_DATA";

    public function testClientAuthTlsDefault()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(use_tls: true);
        $this->assertEquals('', $request->getClientCert());
        $this->assertEquals('', $request->getClientKey());
        $this->assertEquals('', $request->getClientCertPath());
        $this->assertEquals('', $request->getClientKeyPath());
        $this->assertNull($request->getCertReload());

        $request = ClientConstructorMock::simulate_cluster_constructor(use_tls: true);
        $this->assertEquals('', $request->getClientCert());
        $this->assertEquals('', $request->getClientKey());
    }

    // Byte-based mTLS (client_cert / client_key inline PEM bytes)
    // ----------------------------------------------------------

    public function testClientAuthTlsByteMode()
    {
        $advanced_config = ['tls_config' => [
            'client_cert' => self::CLIENT_CERT_DATA,
            'client_key'  => self::CLIENT_KEY_DATA,
        ]];

        foreach (['simulate_standalone_constructor', 'simulate_cluster_constructor'] as $ctor) {
            $request = ClientConstructorMock::$ctor(use_tls: true, advanced_config: $advanced_config);
            $this->assertEquals(self::CLIENT_CERT_DATA, $request->getClientCert());
            $this->assertEquals(self::CLIENT_KEY_DATA, $request->getClientKey());
            // Byte mode must not set path/reload fields.
            $this->assertEquals('', $request->getClientCertPath());
            $this->assertEquals('', $request->getClientKeyPath());
            $this->assertNull($request->getCertReload());
        }
    }

    public function testClientAuthTlsByteModeWithRootCerts()
    {
        $advanced_config = ['tls_config' => [
            'root_certs'  => self::CERTIFICATE_DATA,
            'client_cert' => self::CLIENT_CERT_DATA,
            'client_key'  => self::CLIENT_KEY_DATA,
        ]];

        $request = ClientConstructorMock::simulate_standalone_constructor(
            use_tls: true,
            advanced_config: $advanced_config
        );
        $root_certs = $request->getRootCerts();
        $this->assertEquals(1, $root_certs->count());
        $this->assertEquals(self::CERTIFICATE_DATA, $root_certs[0]);
        $this->assertEquals(self::CLIENT_CERT_DATA, $request->getClientCert());
        $this->assertEquals(self::CLIENT_KEY_DATA, $request->getClientKey());
    }

    public function testClientAuthTlsByteCertWithoutKey()
    {
        $advanced_config = ['tls_config' => ['client_cert' => self::CLIENT_CERT_DATA]];
        $expected_msg = 'client_cert and client_key must be provided together';

        foreach (['simulate_standalone_constructor', 'simulate_cluster_constructor'] as $ctor) {
            try {
                ClientConstructorMock::$ctor(use_tls: true, advanced_config: $advanced_config);
                $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
            } catch (ValkeyGlideException $e) {
                $this->assertStringContains($expected_msg, $e->getMessage());
            }
        }
    }

    public function testClientAuthTlsByteKeyWithoutCert()
    {
        $advanced_config = ['tls_config' => ['client_key' => self::CLIENT_KEY_DATA]];
        $expected_msg = 'client_cert and client_key must be provided together';

        try {
            ClientConstructorMock::simulate_standalone_constructor(use_tls: true, advanced_config: $advanced_config);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }
    }

    public function testClientAuthTlsByteEmpty()
    {
        $advanced_config = ['tls_config' => [
            'client_cert' => '',
            'client_key'  => self::CLIENT_KEY_DATA,
        ]];
        $expected_msg = 'must not be empty';

        try {
            ClientConstructorMock::simulate_standalone_constructor(use_tls: true, advanced_config: $advanced_config);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }
    }

    public function testClientAuthTlsByteEmptyKey()
    {
        $advanced_config = ['tls_config' => [
            'client_cert' => self::CLIENT_CERT_DATA,
            'client_key'  => '',
        ]];
        $expected_msg = 'must not be empty';

        try {
            ClientConstructorMock::simulate_standalone_constructor(use_tls: true, advanced_config: $advanced_config);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }
    }

    public function testClientAuthTlsByteOversized()
    {
        $oversized = str_repeat('A', (10 * 1024 * 1024) + 1);
        $advanced_config = ['tls_config' => [
            'client_cert' => $oversized,
            'client_key'  => self::CLIENT_KEY_DATA,
        ]];
        $expected_msg = 'exceeds the maximum allowed size';

        try {
            ClientConstructorMock::simulate_standalone_constructor(use_tls: true, advanced_config: $advanced_config);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }
    }

    public function testClientAuthTlsByteOversizedKey()
    {
        $oversized = str_repeat('A', (10 * 1024 * 1024) + 1);
        $advanced_config = ['tls_config' => [
            'client_cert' => self::CLIENT_CERT_DATA,
            'client_key'  => $oversized,
        ]];
        $expected_msg = 'exceeds the maximum allowed size';

        try {
            ClientConstructorMock::simulate_standalone_constructor(use_tls: true, advanced_config: $advanced_config);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }
    }

    // Path-based mTLS (client_cert_path / client_key_path, native core reload)
    // -----------------------------------------------------------------------

    public function testClientAuthTlsPathMode()
    {
        // Paths are passed through unread; the core reads and reloads them.
        $advanced_config = ['tls_config' => [
            'client_cert_path' => '/etc/mtls/client-cert.pem',
            'client_key_path'  => '/etc/mtls/client-key.pem',
        ]];

        foreach (['simulate_standalone_constructor', 'simulate_cluster_constructor'] as $ctor) {
            $request = ClientConstructorMock::$ctor(use_tls: true, advanced_config: $advanced_config);
            $this->assertEquals('/etc/mtls/client-cert.pem', $request->getClientCertPath());
            $this->assertEquals('/etc/mtls/client-key.pem', $request->getClientKeyPath());
            // Path mode must not set the inline byte fields.
            $this->assertEquals('', $request->getClientCert());
            $this->assertEquals('', $request->getClientKey());
            // cert_reload is enabled by default in path mode, with no explicit interval.
            $reload = $request->getCertReload();
            $this->assertNotNull($reload);
            $this->assertTrue($reload->getEnabled());
            $this->assertEquals(0, $reload->getIntervalSeconds());
        }
    }

    public function testClientAuthTlsPathModeWithInterval()
    {
        $advanced_config = ['tls_config' => [
            'client_cert_path'            => '/etc/mtls/client-cert.pem',
            'client_key_path'             => '/etc/mtls/client-key.pem',
            'cert_reload_interval_seconds' => 60,
        ]];

        $request = ClientConstructorMock::simulate_standalone_constructor(
            use_tls: true,
            advanced_config: $advanced_config
        );
        $reload = $request->getCertReload();
        $this->assertNotNull($reload);
        $this->assertTrue($reload->getEnabled());
        $this->assertEquals(60, $reload->getIntervalSeconds());
    }

    public function testClientAuthTlsPathCertWithoutKey()
    {
        $advanced_config = ['tls_config' => ['client_cert_path' => '/etc/mtls/client-cert.pem']];
        $expected_msg = 'client_cert_path and client_key_path must be provided together';

        try {
            ClientConstructorMock::simulate_standalone_constructor(use_tls: true, advanced_config: $advanced_config);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }
    }

    public function testClientAuthTlsPathKeyWithoutCert()
    {
        $advanced_config = ['tls_config' => ['client_key_path' => '/etc/mtls/client-key.pem']];
        $expected_msg = 'client_cert_path and client_key_path must be provided together';

        try {
            ClientConstructorMock::simulate_standalone_constructor(use_tls: true, advanced_config: $advanced_config);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }
    }

    public function testClientAuthTlsPathEmpty()
    {
        $advanced_config = ['tls_config' => [
            'client_cert_path' => '',
            'client_key_path'  => '/etc/mtls/client-key.pem',
        ]];
        $expected_msg = 'must not be empty';

        try {
            ClientConstructorMock::simulate_standalone_constructor(use_tls: true, advanced_config: $advanced_config);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }
    }

    public function testClientAuthTlsPathEmptyKey()
    {
        $advanced_config = ['tls_config' => [
            'client_cert_path' => '/etc/mtls/client-cert.pem',
            'client_key_path'  => '',
        ]];
        $expected_msg = 'must not be empty';

        try {
            ClientConstructorMock::simulate_standalone_constructor(use_tls: true, advanced_config: $advanced_config);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }
    }

    // Mode exclusivity and interval validation
    // -----------------------------------------

    public function testClientAuthTlsPathAndByteMutuallyExclusive()
    {
        $advanced_config = ['tls_config' => [
            'client_cert'      => self::CLIENT_CERT_DATA,
            'client_key'       => self::CLIENT_KEY_DATA,
            'client_cert_path' => '/etc/mtls/client-cert.pem',
            'client_key_path'  => '/etc/mtls/client-key.pem',
        ]];
        $expected_msg = 'mutually exclusive';

        try {
            ClientConstructorMock::simulate_standalone_constructor(use_tls: true, advanced_config: $advanced_config);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }
    }

    public function testClientAuthTlsIntervalWithoutPathMode()
    {
        $advanced_config = ['tls_config' => [
            'client_cert'                  => self::CLIENT_CERT_DATA,
            'client_key'                   => self::CLIENT_KEY_DATA,
            'cert_reload_interval_seconds' => 60,
        ]];
        $expected_msg = 'cert_reload_interval_seconds may only be set when path-based mTLS';

        try {
            ClientConstructorMock::simulate_standalone_constructor(use_tls: true, advanced_config: $advanced_config);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }
    }

    public function testClientAuthTlsIntervalNotPositive()
    {
        $advanced_config = ['tls_config' => [
            'client_cert_path'            => '/etc/mtls/client-cert.pem',
            'client_key_path'             => '/etc/mtls/client-key.pem',
            'cert_reload_interval_seconds' => 0,
        ]];
        $expected_msg = 'cert_reload_interval_seconds must be positive';

        try {
            ClientConstructorMock::simulate_standalone_constructor(use_tls: true, advanced_config: $advanced_config);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }
    }

    public function testClientAuthTlsIntervalNegative()
    {
        $advanced_config = ['tls_config' => [
            'client_cert_path'            => '/etc/mtls/client-cert.pem',
            'client_key_path'             => '/etc/mtls/client-key.pem',
            'cert_reload_interval_seconds' => -1,
        ]];
        $expected_msg = 'cert_reload_interval_seconds must be positive';

        try {
            ClientConstructorMock::simulate_standalone_constructor(use_tls: true, advanced_config: $advanced_config);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }
    }

    public function testClientAuthTlsIntervalOverflow()
    {
        // Exceeds uint32 max (4294967295).
        $advanced_config = ['tls_config' => [
            'client_cert_path'            => '/etc/mtls/client-cert.pem',
            'client_key_path'             => '/etc/mtls/client-key.pem',
            'cert_reload_interval_seconds' => 4294967296,
        ]];
        $expected_msg = 'no greater than';

        try {
            ClientConstructorMock::simulate_standalone_constructor(use_tls: true, advanced_config: $advanced_config);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }
    }

    public function testClientAuthTlsWithTlsDisabled()
    {
        $expected_msg = 'Cannot configure mTLS client certificate when TLS is disabled.';

        // Byte mode with TLS disabled.
        $byte_config = ['tls_config' => [
            'client_cert' => self::CLIENT_CERT_DATA,
            'client_key'  => self::CLIENT_KEY_DATA,
        ]];
        foreach (['simulate_standalone_constructor', 'simulate_cluster_constructor'] as $ctor) {
            try {
                ClientConstructorMock::$ctor(advanced_config: $byte_config);
                $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
            } catch (ValkeyGlideException $e) {
                $this->assertEquals($expected_msg, $e->getMessage());
            }
        }

        // Path mode with TLS disabled.
        $path_config = ['tls_config' => [
            'client_cert_path' => '/etc/mtls/client-cert.pem',
            'client_key_path'  => '/etc/mtls/client-key.pem',
        ]];
        try {
            ClientConstructorMock::simulate_standalone_constructor(advanced_config: $path_config);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertEquals($expected_msg, $e->getMessage());
        }
    }

    public function testClientAuthTlsWrongTypedCredential()
    {
        // A non-string credential value must be rejected, not silently ignored.
        $advanced_config = ['tls_config' => [
            'client_cert' => 123,
            'client_key'  => self::CLIENT_KEY_DATA,
        ]];
        $expected_msg = 'must be strings';

        try {
            ClientConstructorMock::simulate_standalone_constructor(use_tls: true, advanced_config: $advanced_config);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }
    }

    public function testClientAuthTlsWrongTypedInterval()
    {
        // A non-integer cert_reload_interval_seconds must be rejected, not coerced.
        $advanced_config = ['tls_config' => [
            'client_cert_path'             => '/etc/mtls/client-cert.pem',
            'client_key_path'              => '/etc/mtls/client-key.pem',
            'cert_reload_interval_seconds' => '60',
        ]];
        $expected_msg = 'must be an integer';

        try {
            ClientConstructorMock::simulate_standalone_constructor(use_tls: true, advanced_config: $advanced_config);
            $this->assertTrue(false, 'Expected ValkeyGlideException was not thrown');
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains($expected_msg, $e->getMessage());
        }
    }

    // ================================================================
    // Compression Tests
    // ================================================================
    public function testCompressionStandaloneZstdDefault()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(
            compression: ['enabled' => true, 'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD]
        );

        $compression_config = $request->getCompressionConfig();
        $this->assertTrue($compression_config->getEnabled());
        $this->assertEquals(ValkeyGlide::COMPRESSION_BACKEND_ZSTD, $compression_config->getBackend());
        $this->assertEquals(0, $compression_config->getCompressionLevel());
        $this->assertEquals(64, $compression_config->getMinCompressionSize());
    }

    public function testCompressionClusterZstdDefault()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(
            compression: ['enabled' => true, 'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD]
        );

        $compression_config = $request->getCompressionConfig();
        $this->assertTrue($compression_config->getEnabled());
        $this->assertEquals(ValkeyGlide::COMPRESSION_BACKEND_ZSTD, $compression_config->getBackend());
        $this->assertEquals(0, $compression_config->getCompressionLevel());
        $this->assertEquals(64, $compression_config->getMinCompressionSize());
    }

    public function testCompressionStandaloneLZ4Default()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(
            compression: ['enabled' => true, 'backend' => ValkeyGlide::COMPRESSION_BACKEND_LZ4]
        );

        $compression_config = $request->getCompressionConfig();
        $this->assertTrue($compression_config->getEnabled());
        $this->assertEquals(ValkeyGlide::COMPRESSION_BACKEND_LZ4, $compression_config->getBackend());
        $this->assertEquals(0, $compression_config->getCompressionLevel());
        $this->assertEquals(64, $compression_config->getMinCompressionSize());
    }

    public function testCompressionClusterLZ4Default()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(
            compression: ['enabled' => true, 'backend' => ValkeyGlide::COMPRESSION_BACKEND_LZ4]
        );

        $compression_config = $request->getCompressionConfig();
        $this->assertTrue($compression_config->getEnabled());
        $this->assertEquals(ValkeyGlide::COMPRESSION_BACKEND_LZ4, $compression_config->getBackend());
        $this->assertEquals(0, $compression_config->getCompressionLevel());
        $this->assertEquals(64, $compression_config->getMinCompressionSize());
    }

    public function testCompressionStandaloneCustomConfig()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_ZSTD,
                'compression_level' => 10,
                'min_compression_size' => 512
            ]
        );

        $compression_config = $request->getCompressionConfig();
        $this->assertTrue($compression_config->getEnabled());
        $this->assertEquals(ValkeyGlide::COMPRESSION_BACKEND_ZSTD, $compression_config->getBackend());
        $this->assertEquals(10, $compression_config->getCompressionLevel());
        $this->assertEquals(512, $compression_config->getMinCompressionSize());
    }

    public function testCompressionClusterCustomConfig()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(
            compression: [
                'enabled' => true,
                'backend' => ValkeyGlide::COMPRESSION_BACKEND_LZ4,
                'compression_level' => 6,
                'min_compression_size' => 128
            ]
        );

        $compression_config = $request->getCompressionConfig();
        $this->assertTrue($compression_config->getEnabled());
        $this->assertEquals(ValkeyGlide::COMPRESSION_BACKEND_LZ4, $compression_config->getBackend());
        $this->assertEquals(6, $compression_config->getCompressionLevel());
        $this->assertEquals(128, $compression_config->getMinCompressionSize());
    }

    public function testCompressionStandaloneDisabled()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(
            compression: ['enabled' => false]
        );

        $compression_config = $request->getCompressionConfig();
        $this->assertFalse($compression_config->getEnabled());
    }

    public function testCompressionClusterDisabled()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(
            compression: ['enabled' => false]
        );

        $compression_config = $request->getCompressionConfig();
        $this->assertFalse($compression_config->getEnabled());
    }

    // ---- lib_name and client_info_tag tests ----

    public function testStandaloneLibNameOverride()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(lib_name: 'custom-lib');
        $this->assertEquals('custom-lib', $request->getLibName());
    }

    public function testClusterLibNameOverride()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(lib_name: 'custom-lib');
        $this->assertEquals('custom-lib', $request->getLibName());
    }

    public function testStandaloneClientInfoTag()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(client_info_tag: 'my-framework:1.0');
        $this->assertEquals('GlidePHP(my-framework:1.0)', $request->getLibName());
    }

    public function testClusterClientInfoTag()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(client_info_tag: 'my-framework:1.0');
        $this->assertEquals('GlidePHP(my-framework:1.0)', $request->getLibName());
    }

    public function testStandaloneLibNameWithTag()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(lib_name: 'custom', client_info_tag: 'tag:2.0');
        $this->assertEquals('custom(tag:2.0)', $request->getLibName());
    }

    public function testClusterLibNameWithTag()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(lib_name: 'custom', client_info_tag: 'tag:2.0');
        $this->assertEquals('custom(tag:2.0)', $request->getLibName());
    }

    public function testStandaloneLibNameDefault()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor();
        // When neither is set, the binding sends its own default identity.
        $this->assertEquals('GlidePHP', $request->getLibName());
    }

    public function testClusterLibNameDefault()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor();
        // When neither is set, the binding sends its own default identity.
        $this->assertEquals('GlidePHP', $request->getLibName());
    }

    /**
     * An empty value is treated as absent rather than an error, matching
     * glide-core's validate_effective_lib_name(). An empty client_info_tag must
     * therefore produce no "()" suffix, and an empty lib_name must fall back to
     * the binding default.
     */
    public function testStandaloneEmptyClientInfoTagTreatedAsAbsent()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(client_info_tag: '');
        $this->assertEquals('GlidePHP', $request->getLibName());
    }

    public function testClusterEmptyClientInfoTagTreatedAsAbsent()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(client_info_tag: '');
        $this->assertEquals('GlidePHP', $request->getLibName());
    }

    public function testStandaloneEmptyLibNameTreatedAsAbsent()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(lib_name: '');
        $this->assertEquals('GlidePHP', $request->getLibName());
    }

    public function testClusterEmptyLibNameTreatedAsAbsent()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(lib_name: '');
        $this->assertEquals('GlidePHP', $request->getLibName());
    }

    public function testStandaloneEmptyLibNameWithTagUsesDefaultBase()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(lib_name: '', client_info_tag: 'tag:2.0');
        $this->assertEquals('GlidePHP(tag:2.0)', $request->getLibName());
    }

    /** L-9: cluster twin for the empty-lib_name-plus-tag composition. */
    public function testClusterEmptyLibNameWithTagUsesDefaultBase()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(lib_name: '', client_info_tag: 'tag:2.0');
        $this->assertEquals('GlidePHP(tag:2.0)', $request->getLibName());
    }

    /**
     * M-3: guards the C validator's charset against glide-core's LIB_NAME_PATTERN
     * character class [\x21-\x27\x2A-\x7E] (glide-core/src/client/mod.rs).
     *
     * The entire safety argument for keeping the binding's per-field validator is
     * C-accept subset-of core-accept. That invariant spans a submodule boundary
     * bumped independently of this code, so prose comments alone cannot hold it.
     * If a core bump changes the grammar, this fails loudly here instead of
     * silently deferring rejection to connect time.
     *
     * 0x00 is excluded: a NUL cannot survive PHP -> C marshalling as data.
     */
    public function testMetadataCharsetParityWithGlideCore()
    {
        foreach (['lib_name', 'client_info_tag'] as $field) {
            for ($b = 0x01; $b <= 0xFF; $b++) {
                $ch          = chr($b);
                $coreAccepts = ($b >= 0x21 && $b <= 0x27) || ($b >= 0x2A && $b <= 0x7E);

                $rejected = false;
                try {
                    if ($field === 'lib_name') {
                        ClientConstructorMock::simulate_standalone_constructor(lib_name: $ch);
                    } else {
                        ClientConstructorMock::simulate_standalone_constructor(client_info_tag: $ch);
                    }
                } catch (ValkeyGlideException $e) {
                    $rejected = true;
                }

                $this->assertTrue(
                    $rejected === !$coreAccepts,
                    sprintf(
                        '%s byte 0x%02X: binding %s but core %s',
                        $field,
                        $b,
                        $rejected ? 'rejects' : 'accepts',
                        $coreAccepts ? 'accepts' : 'rejects'
                    )
                );
            }
        }
    }

    /**
     * Values that must be rejected for lib_name / client_info_tag.
     *
     * Note: the empty string is deliberately NOT listed here. An empty value is
     * treated as absent (matching glide-core's validate_effective_lib_name),
     * so it yields the default library name with no "(tag)" suffix rather than
     * an error. See testStandaloneEmptyClientInfoTagTreatedAsAbsent.
     *
     * Parentheses are rejected per field because the binding introduces the only
     * permitted "(tag)" pair when composing the effective name; a field carrying
     * its own parenthesis would compose into a name core rejects.
     */
    private function invalidMetadataValues(): array
    {
        return [
            'space'          => ['has space'],
            'tab'            => ["has\ttab"],
            'newline'        => ["has\nnewline"],
            'embedded_nul'   => ["framework\0suffix"],
            'control_bel'    => ["framework\x07"],
            'del'            => ["framework\x7f"],
            'non_ascii_utf8' => ['framework-é'],
            'open_paren'     => ['framework('],
            'close_paren'    => ['framework)'],
            'wrapped_parens' => ['(framework)'],
        ];
    }

    private function assertMetadataRejected(callable $construct, string $field, string $case = ''): void
    {
        $label = $case !== '' ? " (case '{$case}')" : '';
        try {
            $construct();
            // M-5: name the offending case. Without this the leaked-invalid-value
            // branch reported a bare "(false) !== (true)" with no case identity.
            $this->assertTrue(false, "{$field}{$label} was accepted but must be rejected");
        } catch (ValkeyGlideException $e) {
            $this->assertStringContains(
                $field . " must contain only printable ASCII characters from '!' through '~'",
                $e->getMessage()
            );
        }
    }

    public function testStandaloneLibNameInvalidRejected()
    {
        foreach ($this->invalidMetadataValues() as $case => $value) {
            $this->assertMetadataRejected(
                fn() => ClientConstructorMock::simulate_standalone_constructor(lib_name: $value[0]),
                'lib_name',
                (string) $case
            );
        }
    }

    public function testClusterLibNameInvalidRejected()
    {
        foreach ($this->invalidMetadataValues() as $case => $value) {
            $this->assertMetadataRejected(
                fn() => ClientConstructorMock::simulate_cluster_constructor(lib_name: $value[0]),
                'lib_name',
                (string) $case
            );
        }
    }

    public function testStandaloneClientInfoTagInvalidRejected()
    {
        foreach ($this->invalidMetadataValues() as $case => $value) {
            $this->assertMetadataRejected(
                fn() => ClientConstructorMock::simulate_standalone_constructor(client_info_tag: $value[0]),
                'client_info_tag',
                (string) $case
            );
        }
    }

    public function testClusterClientInfoTagInvalidRejected()
    {
        foreach ($this->invalidMetadataValues() as $case => $value) {
            $this->assertMetadataRejected(
                fn() => ClientConstructorMock::simulate_cluster_constructor(client_info_tag: $value[0]),
                'client_info_tag',
                (string) $case
            );
        }
    }

    // Helper methods
    // --------------

    /**
     * Returns host names from a connection request's addresses.
     *
     * @param \Connection_request\ConnectionRequest $request The connection request containing addresses.
     * @return string[] Host names extracted from the request's addresses.
     */
    private function get_addresses(\Connection_request\ConnectionRequest $request): array
    {
        return array_map(fn($a) => $a->getHost(), iterator_to_array($request->getAddresses()));
    }

    // ================================================================
    // Circuit Breaker Tests
    // ================================================================

    public function testCircuitBreakerStandaloneDefaults()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(
            circuit_breaker: []
        );

        $cb = $request->getClientCircuitBreaker();
        $this->assertNotNull($cb);
        $this->assertEquals(10000, $cb->getWindowSizeMs());
        $this->assertTrue(abs($cb->getFailureRateThreshold() - 0.5) < 0.001);
        $this->assertEquals(50, $cb->getMinErrors());
        $this->assertEquals(5000, $cb->getOpenTimeoutMs());
        $this->assertFalse($cb->getCountTimeouts());
        $this->assertEquals(3, $cb->getConsecutiveSuccesses());
    }

    public function testCircuitBreakerClusterDefaults()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(
            circuit_breaker: []
        );

        $cb = $request->getClientCircuitBreaker();
        $this->assertNotNull($cb);
        $this->assertEquals(10000, $cb->getWindowSizeMs());
        $this->assertTrue(abs($cb->getFailureRateThreshold() - 0.5) < 0.001);
        $this->assertEquals(50, $cb->getMinErrors());
        $this->assertEquals(5000, $cb->getOpenTimeoutMs());
        $this->assertFalse($cb->getCountTimeouts());
        $this->assertEquals(3, $cb->getConsecutiveSuccesses());
    }

    public function testCircuitBreakerStandaloneCustomValues()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor(
            circuit_breaker: [
                'window_size_ms' => 20000,
                'failure_rate_threshold' => 0.8,
                'min_errors' => 10,
                'open_timeout_ms' => 3000,
                'count_timeouts' => true,
                'consecutive_successes' => 5,
            ]
        );

        $cb = $request->getClientCircuitBreaker();
        $this->assertNotNull($cb);
        $this->assertEquals(20000, $cb->getWindowSizeMs());
        $this->assertTrue(abs($cb->getFailureRateThreshold() - 0.8) < 0.001);
        $this->assertEquals(10, $cb->getMinErrors());
        $this->assertEquals(3000, $cb->getOpenTimeoutMs());
        $this->assertTrue($cb->getCountTimeouts());
        $this->assertEquals(5, $cb->getConsecutiveSuccesses());
    }

    public function testCircuitBreakerClusterCustomValues()
    {
        $request = ClientConstructorMock::simulate_cluster_constructor(
            circuit_breaker: [
                'window_size_ms' => 15000,
                'failure_rate_threshold' => 0.3,
                'min_errors' => 25,
                'open_timeout_ms' => 10000,
                'count_timeouts' => true,
                'consecutive_successes' => 2,
            ]
        );

        $cb = $request->getClientCircuitBreaker();
        $this->assertNotNull($cb);
        $this->assertEquals(15000, $cb->getWindowSizeMs());
        $this->assertTrue(abs($cb->getFailureRateThreshold() - 0.3) < 0.001);
        $this->assertEquals(25, $cb->getMinErrors());
        $this->assertEquals(10000, $cb->getOpenTimeoutMs());
        $this->assertTrue($cb->getCountTimeouts());
        $this->assertEquals(2, $cb->getConsecutiveSuccesses());
    }

    public function testCircuitBreakerNotSetByDefault()
    {
        $request = ClientConstructorMock::simulate_standalone_constructor();

        $cb = $request->getClientCircuitBreaker();
        $this->assertNull($cb);
    }
}
