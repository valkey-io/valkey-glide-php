<?php

/**
 * @generate-function-entries
 * @generate-legacy-arginfo
 * @generate-class-entries
 */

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

/**
 * Routes: methods that take a $route accept
 * - "randomNode", "allPrimaries" or "allNodes";
 * - a key name, or ['type' => 'primarySlotKey' or 'slotKey', 'key' => ...], for the node owning that key's slot;
 * - ['type' => 'routeByAddress', 'host' => ..., 'port' => ...] or, as in PHPRedis, [host, port] (a string and an
 *   int, as _masters() returns), for a specific node. The address must be one the client is connected to.
 */
class ValkeyGlideCluster
{
    /**
     * Hash field condition constants
     * @var string
     */
    public const CONDITION_NX = "NX";  // Only if field doesn't exist

    /**
     * @var string
     */
    public const CONDITION_XX = "XX";  // Only if field exists

    /**
     * Time unit constants for hash field expiration
     * @var string
     */
    public const TIME_UNIT_SECONDS = "EX";           // Expire in seconds

    /**
     * @var string
     */
    public const TIME_UNIT_MILLISECONDS = "PX";      // Expire in milliseconds

    /**
     * @var string
     */
    public const TIME_UNIT_TIMESTAMP_SECONDS = "EXAT";   // Expire at timestamp (seconds)

    /**
     * @var string
     */
    public const TIME_UNIT_TIMESTAMP_MILLISECONDS = "PXAT"; // Expire at timestamp (milliseconds)

    /**
     * IAM Authentication Constants
     */

    /**
     * @var string
     * IAM service type for AWS ElastiCache
     */
    public const IAM_SERVICE_ELASTICACHE = 'Elasticache';

    /**
     * @var string
     * IAM service type for AWS MemoryDB
     */
    public const IAM_SERVICE_MEMORYDB = 'MemoryDB';

    /**
     * @var string
     * IAM config key for cluster name
     */
    public const IAM_CONFIG_CLUSTER_NAME = 'clusterName';

    /**
     * @var string
     * IAM config key for AWS region
     */
    public const IAM_CONFIG_REGION = 'region';

    /**
     * @var string
     * IAM config key for service type
     */
    public const IAM_CONFIG_SERVICE = 'service';

    /**
     * @var string
     * IAM config key for token refresh interval in seconds
     */
    public const IAM_CONFIG_REFRESH_INTERVAL = 'refreshIntervalSeconds';

    /**
     * Compression Backend Constants
     */

    /**
     * @var int
     * Use ZSTD compression backend (better compression ratio)
     */
    public const COMPRESSION_BACKEND_ZSTD = 0;

    /**
     * @var int
     * Use LZ4 compression backend (faster compression/decompression)
     */
    public const COMPRESSION_BACKEND_LZ4 = 1;

    /**
     * @var string
     * Advanced config key for refresh topology from initial nodes option
     */
    public const ADVANCED_CONFIG_REFRESH_TOPOLOGY_FROM_INITIAL_NODES = 'refresh_topology_from_initial_nodes';

                    /**
                   *  @var int
         * Enables the periodic checks with the default configurations: the core checks the
         * cluster topology every 60 seconds. To set another interval, pass
         * ['duration_in_sec' => int] as $periodic_checks.
         */
    public const   PERIODIC_CHECK_ENABLED_DEFAULT_CONFIGS = 0;

        /**
         *   @var int
         * Disables the periodic checks.
         */
    public const    PERIODIC_CHECK_DISABLED = 1;

    /**
     * Runtime option: Return "OK" string instead of true for OK responses
     * When enabled, commands that return "+OK" from Valkey will return the string "OK"
     * instead of boolean true (the default behavior).
     * The value is 8, the same as PHPRedis. The previous value 1 (PHPRedis OPT_SERIALIZER) is
     * deprecated: setOption() still accepts it with a bool value and emits E_DEPRECATED, and
     * getOption(1) returns this setting with E_DEPRECATED, unless OPT_REPORT_SERIALIZER is on and
     * the setting wasn't turned on through option 1.
     *
     * @var int
     * @cvalue VALKEY_GLIDE_OPT_REPLY_LITERAL
     *
     */
    public const OPT_REPLY_LITERAL = UNKNOWN;

    /**
     * Runtime option: value compression (PHPRedis OPT_COMPRESSION).
     * GLIDE never compresses values as PHPRedis does, so COMPRESSION_NONE is the
     * only value: setOption() accepts it and returns false for any other, and
     * getOption() returns it. The `compression` connection option is separate:
     * there the core compresses the values of SET-family commands in its own
     * format and decompresses GET-family replies, and neither option changes the
     * other. _pack() and the arguments of other commands, such as eval(), are not
     * compressed.
     *
     * @var int
     * @cvalue VALKEY_GLIDE_OPT_COMPRESSION
     *
     */
    public const OPT_COMPRESSION = UNKNOWN;

    /**
     * OPT_COMPRESSION value: values are not compressed by the PHPRedis layer.
     *
     * @var int
     * @cvalue VALKEY_GLIDE_COMPRESSION_NONE
     *
     */
    public const COMPRESSION_NONE = UNKNOWN;

    /**
     * Runtime option: Key prefix (PHPRedis OPT_PREFIX).
     * When set, the prefix is prepended to every key argument, including keys of
     * multi-key commands, the KEYS portion of FCALL/EVAL/EVALSHA, the KEYS
     * pattern, and commands queued in multi() or pipeline(). Replies are not
     * changed, so key names returned by the server include the prefix.
     * Setting an empty string removes the prefix.
     *
     * @var int
     * @cvalue VALKEY_GLIDE_OPT_PREFIX
     *
     */
    public const OPT_PREFIX = UNKNOWN;

    /**
     * Runtime option: SCAN behaviour (PHPRedis OPT_SCAN).
     * Accepts SCAN_RETRY, SCAN_NORETRY, SCAN_PREFIX, SCAN_NOPREFIX, and the
     * GLIDE-only SCAN_FINISHED_FALSE or SCAN_FINISHED_RESTART; the retry,
     * prefix and finished settings are independent, so set them with one
     * setOption() call each. getOption() returns a bitmask of SCAN_RETRY,
     * SCAN_PREFIX and SCAN_FINISHED_FALSE (0 by default), not a setOption() value.
     *
     * @var int
     * @cvalue VALKEY_GLIDE_OPT_SCAN
     *
     */
    public const OPT_SCAN = UNKNOWN;

    /**
     * Runtime option: throw ValkeyGlideException when a request times out or loses
     * its connection (GLIDE-only, off by default; setOption() takes a bool).
     * The code is the core's error type: 2 for a timeout, 3 for a lost connection.
     * Off, or for any other error, the command returns false and getLastError()
     * holds the error. Commands that already throw (publish(), fcall(), ...) keep
     * their exception and get that code.
     * On, a command on a closed or never-connected client also throws
     * ValkeyGlideException ("Client is closed" or "Client is not connected", code 0).
     * Off, it returns what it did before (false for most commands) and raises
     * E_DEPRECATED: a later major release throws.
     * Methods that already throw there (getCache*(), updateConnectionPassword(),
     * the pub/sub methods, ...) keep their exception and get no notice.
     * TODO(#574): throws whatever the option in 2.0.
     *
     * @var int
     * @cvalue VALKEY_GLIDE_OPT_THROW_ON_IO_ERROR
     */
    public const OPT_THROW_ON_IO_ERROR = UNKNOWN;

    /**
     * Runtime option: call psubscribe() callbacks as ($client, $pattern, $channel,
     * $message), the PHPRedis order (GLIDE-only, off by default; setOption() takes a
     * bool). Off, they are called as ($client, $channel, $message, $pattern) and
     * psubscribe() raises E_DEPRECATED. The order is taken when psubscribe() is called.
     * subscribe() and ssubscribe() callbacks are not affected.
     *
     * @var int
     * @cvalue VALKEY_GLIDE_OPT_PSUBSCRIBE_PHPREDIS_ORDER
     */
    public const OPT_PSUBSCRIBE_PHPREDIS_ORDER = UNKNOWN;

    /**
     * Runtime option: make getOption(1), PHPRedis OPT_SERIALIZER, return 0
     * (PHPRedis SERIALIZER_NONE: GLIDE never serializes values) instead of the
     * deprecated OPT_REPLY_LITERAL bool (GLIDE-only, off by default; setOption()
     * takes a bool).
     *
     * Off, getOption(1) returns the OPT_REPLY_LITERAL setting and emits
     * E_DEPRECATED: it will return 0 by default in the next major release, which
     * also defines OPT_SERIALIZER and SERIALIZER_NONE and removes this option.
     * They are not defined before then: Laravel's PhpRedis connection checks
     * defined('Redis::OPT_SERIALIZER') and would then compare the bool with
     * SERIALIZER_NONE for a client aliased with registerPHPRedisAliases().
     * setOption(1, 0) returns true and setOption(1, <other int>) false either way;
     * setOption(1, bool) is the deprecated OPT_REPLY_LITERAL alias. While
     * OPT_REPLY_LITERAL was turned on through setOption(1, true), getOption(1)
     * returns true with E_DEPRECATED whatever this option is.
     *
     * Turn it on when the PHPRedis extension is also loaded and code compares
     * getOption(Redis::OPT_SERIALIZER) with Redis::SERIALIZER_NONE strictly, as
     * Laravel's PhpRedis connection does: with the bool, Laravel takes the client
     * for one with an active serializer and stores arrays as "Array".
     *
     * @var int
     * @cvalue VALKEY_GLIDE_OPT_REPORT_SERIALIZER
     */
    public const OPT_REPORT_SERIALIZER = UNKNOWN;

    /**
     * OPT_SCAN value: return empty SCAN pages to the caller (default).
     *
     * @var int
     * @cvalue VALKEY_GLIDE_SCAN_NORETRY
     *
     */
    public const SCAN_NORETRY = UNKNOWN;

    /**
     * OPT_SCAN value: keep scanning until a page has elements or the scan
     * completes, so SCAN, SSCAN, HSCAN and ZSCAN never return an empty page
     * mid-scan.
     *
     * @var int
     * @cvalue VALKEY_GLIDE_SCAN_RETRY
     *
     */
    public const SCAN_RETRY = UNKNOWN;

    /**
     * OPT_SCAN value: prefix the SCAN MATCH pattern with OPT_PREFIX.
     *
     * @var int
     * @cvalue VALKEY_GLIDE_SCAN_PREFIX
     *
     */
    public const SCAN_PREFIX = UNKNOWN;

    /**
     * OPT_SCAN value: send the SCAN MATCH pattern unchanged (default).
     *
     * @var int
     * @cvalue VALKEY_GLIDE_SCAN_NOPREFIX
     *
     */
    public const SCAN_NOPREFIX = UNKNOWN;

    /**
     * OPT_SCAN value (GLIDE only, not in PHPRedis): sScan(), hScan() and
     * zScan() return false for the finished "0" iterator and leave it
     * unchanged, as PHPRedis does, so a loop that stops on false ends after
     * the last page. Pass null to start a new scan. It does not apply to
     * scan(), which takes a ClusterScanCursor: stop when
     * ClusterScanCursor::isFinished() returns true.
     *
     * TODO(#572): in 2.0 this is the only behaviour and the constant is removed.
     *
     * @var int
     * @cvalue VALKEY_GLIDE_SCAN_FINISHED_FALSE
     *
     */
    public const SCAN_FINISHED_FALSE = UNKNOWN;

    /**
     * OPT_SCAN value (GLIDE only, the default): for sScan(), hScan() and
     * zScan(), a finished "0" iterator starts a new scan and raises
     * E_DEPRECATED. Its value is 8, so it is not one of
     * the bitmasks getOption() returns.
     *
     * TODO(#572): removed in 2.0, where a finished "0" iterator returns false.
     *
     * @var int
     * @cvalue VALKEY_GLIDE_SCAN_FINISHED_RESTART
     *
     */
    public const SCAN_FINISHED_RESTART = UNKNOWN;

    /**
     * Runtime option: read routing, same as PHPRedis RedisCluster::OPT_SLAVE_FAILOVER. Takes one
     * of the FAILOVER_* constants. GLIDE fixes read routing when the client is created, so
     * changing the mode recreates the client (a reconnect unless `lazy_connect` is set).
     * The database, credentials, client name and protocol set by select(), reset(),
     * updateConnectionPassword() or a raw SELECT, AUTH, HELLO, CLIENT SETNAME or RESET are carried
     * over. Other connection state is not, so the change fails (returns false, see
     * getLastError()) while keys are watched, inside MULTI or a
     * pipeline, while subscribed, and on a persistent client (`$persistent`), which later requests
     * reuse with the routing it was created with. EXEC only ends the watch on the node it ran on,
     * so call unwatch() after a transaction before changing the mode. Setting a mode whose routing
     * is already in use does nothing. Overrides the constructor's `read_from`: an AZ affinity
     * strategy reports the nearest mode (FAILOVER_DISTRIBUTE_SLAVES or FAILOVER_DISTRIBUTE), and
     * any change replaces it.
     *
     * @var int
     * @cvalue VALKEY_GLIDE_OPT_SLAVE_FAILOVER
     */
    public const OPT_SLAVE_FAILOVER = UNKNOWN;

    /**
     * OPT_SLAVE_FAILOVER mode: read from the primary (read_from PRIMARY).
     *
     * @var int
     * @cvalue VALKEY_GLIDE_FAILOVER_NONE
     */
    public const FAILOVER_NONE = UNKNOWN;

    /**
     * OPT_SLAVE_FAILOVER mode: read from the primary (read_from PRIMARY). This approximates the
     * PHPRedis behaviour: PHPRedis retries a failed read on a replica, while GLIDE retries on the
     * new primary once the topology refresh finds it, so this behaves as FAILOVER_NONE.
     *
     * @var int
     * @cvalue VALKEY_GLIDE_FAILOVER_ERROR
     */
    public const FAILOVER_ERROR = UNKNOWN;

    /**
     * OPT_SLAVE_FAILOVER mode: spread reads across the primary and replicas (core ReadFrom
     * AllNodes).
     *
     * @var int
     * @cvalue VALKEY_GLIDE_FAILOVER_DISTRIBUTE
     */
    public const FAILOVER_DISTRIBUTE = UNKNOWN;

    /**
     * OPT_SLAVE_FAILOVER mode: read from replicas, falling back to the primary when a shard has
     * none (read_from PREFER_REPLICA).
     *
     * @var int
     * @cvalue VALKEY_GLIDE_FAILOVER_DISTRIBUTE_SLAVES
     */
    public const FAILOVER_DISTRIBUTE_SLAVES = UNKNOWN;

    /**
     * Create a new ValkeyGlideCluster instance with the provided configuration.
     * Supports both PHPRedis RedisCluster-style and ValkeyGlide-style parameters.
     *
     * PHPRedis RedisCluster-style parameters (positions 0-6):
     * @param string|null $name                 Cluster name (not used, for compatibility only).
     * @param array|null $seeds                 Seed nodes array [['host' => 'x', 'port' => y], ...].
     * @param float|null $timeout               Connection timeout in seconds, in place of
     *                                          $advanced_config['connection_timeout']. 0 keeps
     *                                          $advanced_config['connection_timeout'] if it is set,
     *                                          or else the default (2 s).
     * @param float|null $read_timeout          Read timeout in seconds, in place of $request_timeout.
     *                                          0 keeps the default request timeout (5 s).
     * @param bool|null $persistent             Keep the client open after the request ends and reuse
     *                                          it in later requests of the same worker process (e.g.
     *                                          PHP-FPM) that use the same configuration. See
     *                                          "Persistent Clients" in the README for when a kept
     *                                          client is reused or closed.
     * @param mixed $auth                       Authentication, in place of $credentials: a password,
     *                                          [password], [user, password] (a null user means none),
     *                                          ['user' => ..., 'pass' => ...], or a $credentials array.
     *                                          false, [null] or [false] means no credentials; a user
     *                                          with no password throws.
     * @param resource|array|null $context      Stream context resource or array. Supports 'verify_peer'
     *                                          and 'cafile' SSL options. Note: mutual TLS (client
     *                                          certificate/key) is not supported here; use $advanced_config's
     *                                          'tls_config' instead.
     *
     * ValkeyGlide-style parameters (positions 7-18):
     * @param array|null $addresses             Array of server addresses [['host' => '127.0.0.1', 'port' => 7001], ...].
     * @param bool|null $use_tls                Whether to use TLS encryption.
     * @param array|null $credentials           Authentication credentials. Can be either:
     *                                          - Password auth: ['password' => 'xxx', 'username' => 'yyy']
     *                                          - IAM auth: ['username' => 'yyy', 'iamConfig' => [
     *                                              ValkeyGlide::IAM_CONFIG_CLUSTER_NAME => 'my-cluster',
     *                                              ValkeyGlide::IAM_CONFIG_REGION => 'us-east-1',
     *                                              ValkeyGlide::IAM_CONFIG_SERVICE => ValkeyGlide::IAM_SERVICE_ELASTICACHE,
     *                                              ValkeyGlide::IAM_CONFIG_REFRESH_INTERVAL => 300 // optional, defaults to 300
     *                                            ]]
     *                                          Note: username is REQUIRED for IAM authentication.
     * @param int|null $read_from               Read strategy for the client (default: READ_FROM_PRIMARY).
     * @param int|null $request_timeout         Request timeout in milliseconds.
     * @param array|null $reconnect_strategy    Reconnection strategy ['num_of_retries' => 3, 'factor' => 2,
     *                                          'exponent_base' => 10, 'jitter_percent' => 15].
     * @param string|null $client_name          Client name identifier.
     * @param array|int|null $periodic_checks   Periodic cluster topology checks:
     *                                          - null or PERIODIC_CHECK_ENABLED_DEFAULT_CONFIGS: check every
     *                                            60 seconds (the core's default).
     *                                          - PERIODIC_CHECK_DISABLED: no periodic checks.
     *                                          - ['duration_in_sec' => 300]: check at this interval, in seconds.
     *                                            Must be a positive integer no greater than 4294967295.
     * @param string|null $client_az            Client availability zone.
     * @param array|null $advanced_config       Advanced configuration options:
     *                                          - 'connection_timeout' => 5000 (milliseconds)
     *                                          - 'tls_config' => [
     *                                                'root_certs' => string,       // PEM CA certificate(s)
     *                                                'use_insecure_tls' => false,  // Skip certificate verification
     *                                                // Byte-based mTLS (static): inline PEM bytes.
     *                                                'client_cert' => string,      // PEM client certificate bytes
     *                                                'client_key' => string,       // PEM client private key bytes
     *                                                // Path-based mTLS (with automatic reload): file paths read by the core.
     *                                                'client_cert_path' => string, // Path to PEM client certificate file
     *                                                'client_key_path' => string,  // Path to PEM client private key file
     *                                                'cert_reload_interval_seconds' => int, // Optional reload cadence (path-based only)
     *                                            ]
     *                                            For mutual TLS (mTLS), provide EITHER byte-based (client_cert + client_key)
     *                                            OR path-based (client_cert_path + client_key_path) credentials — the two
     *                                            modes are mutually exclusive, and each requires both of its fields.
     *                                            Path-based mTLS lets the core read and periodically reload the files;
     *                                            'cert_reload_interval_seconds' overrides the cadence and is path-based only.
     *                                            mTLS is only supported via this 'tls_config' path;
     *                                            client certificates provided through the $context stream context are not used.
     *                                          - 'refresh_topology_from_initial_nodes' => false (default: false)
     *                                            When true, topology updates use only initial nodes instead of internal cluster view.
     *                                          - 'otel' => OpenTelemetryConfig::builder()
     *                                                        ->traces(TracesConfig::builder()
     *                                                          ->endpoint('grpc://localhost:4317')
     *                                                          ->samplePercentage(1)
     *                                                          ->build())
     *                                                        ->metrics(MetricsConfig::builder()
     *                                                          ->endpoint('grpc://localhost:4317')
     *                                                          ->build())
     *                                                        ->flushIntervalMs(5000)
     *                                                        ->build()
     * @param bool|null $lazy_connect           Whether to use lazy connection.
     * @param int|null $database_id             Index of the logical database to connect to. Must be non-negative
     *                                          and within the range supported by the server configuration.
     *                                          For cluster mode, requires Valkey 9.0+ with cluster-databases > 1.
     *                                          If not specified, defaults to database 0.
     * @param array|null $compression           Compression configuration array with the following keys:
     *                                          - 'enabled' (bool): Whether compression is enabled (default: false).
     *                                          - 'backend' (int): COMPRESSION_BACKEND_ZSTD or COMPRESSION_BACKEND_LZ4 (default: ZSTD).
     *                                          - 'compression_level' (int, optional): Backend compression level (default: the backend default).
     *                                          - 'min_compression_size' (int): Minimum value size in bytes to compress (default: 64, minimum: 6).
     *                                          - 'max_decompressed_size' (int, optional): Maximum decompressed size in bytes (default: 512 MB).
     *                                          Example: ['enabled' => true, 'backend' => COMPRESSION_BACKEND_ZSTD, 'compression_level' => 3, 'min_compression_size' => 64]
     * @param array|null $client_side_cache     Client-side cache configuration array from ClientSideCache::toArray():
     *                                          ['cache_id' => string, 'max_cache_kb' => int, 'entry_ttl_ms' => int,
     *                                          'eviction_policy' => ?int, 'enable_metrics' => bool,
     *                                          'server_assisted' => bool]
     * @param callable|null $address_resolver   Custom address resolver callback:
     *                                          fn(string $host, int $port): array returning
     *                                          ['host' => string, 'port' => int]. It is only called
     *                                          on the PHP thread, while the client is constructed.
     *                                          Reconnects and topology refreshes in the background
     *                                          reuse those results; an address first seen later
     *                                          (for example a node added after construction) is
     *                                          used unresolved until the client is recreated.
     * @param array|null $circuit_breaker       Circuit breaker configuration:
     *                                          ['window_size_ms' => int, 'failure_rate_threshold' => float,
     *                                           'min_errors' => int, 'open_timeout_ms' => int,
     *                                           'count_timeouts' => bool, 'consecutive_successes' => int]
     * @param string|null $lib_name             Override the library name sent via CLIENT SETINFO LIB-NAME (default: "GlidePHP").
     *                                          An empty string (or null) is treated as UNSET, yielding the
     *                                          default. A non-empty value must contain only printable ASCII,
     *                                          excluding space, '(' and ')'
     *                                          (^[\x21-\x27\x2A-\x7E]+$). Parentheses are reserved: the binding
     *                                          itself adds the single "(tag)" pair when composing
     *                                          "<lib_name>(<client_info_tag>)". Use client_info_tag for a
     *                                          parenthesised suffix.
     * @param string|null $client_info_tag      Tag appended to the resolved library name as "<resolved-lib-name>(tag)"
     *                                          for framework attribution (e.g. "GlidePHP(tag)" by default, or
     *                                          "<lib_name>(tag)" when lib_name is set). An empty string (or null)
     *                                          is treated as UNSET, so no "(tag)" suffix is added. A non-empty
     *                                          value must contain only printable ASCII, excluding space, '('
     *                                          and ')' (^[\x21-\x27\x2A-\x7E]+$).
     * @param bool|null $search_coordinator     Spread ftSearch() and ftAggregate() across shards (default:
     *                                          false). When true, they (other than with WITHCURSOR)
     *                                          go to a random slot, and $read_from picks the node
     *                                          within that shard. rawcommand() keeps the route the caller gives
     *                                          it, so FT.SEARCH and FT.AGGREGATE sent through it are
     *                                          not spread. Requires the valkey-search coordinator to be enabled
     *                                          on every shard; a shard without it fails the query with an
     *                                          "Index not found" error.
     * @param int|null $recovery_requests_queue_size Maximum number of requests the core buffers while the
     *                                          cluster connection recovers (reconnect or slot refresh); they
     *                                          are retried once recovery completes. Requests beyond the cap
     *                                          fail immediately with "Connection in recovery". null keeps
     *                                          the core default (1000); 0 disables the queue, so requests
     *                                          fail fast during recovery instead of waiting up to the request
     *                                          timeout. Must be between 0 and 4294967294. A PHP client sends
     *                                          one request at a time, so 0 is the setting that changes
     *                                          behaviour. When the core falls back to reconnecting to the
     *                                          initial nodes, requests fail fast whatever this setting is,
     *                                          and requests already buffered fail too.
     * @param bool|null $disable_management_connections Keep one connection per node instead of two
     *                                          (default: false). By default the core opens a user
     *                                          connection and a separate management connection, which
     *                                          carries only topology queries, to every node. When true,
     *                                          it opens the user connection only and sends topology
     *                                          queries (CLUSTER SLOTS for periodic checks and slot
     *                                          refreshes) on it, each bounded by the connection timeout
     *                                          ($advanced_config['connection_timeout'], or the
     *                                          PHPRedis-style $timeout). A topology query waits behind a
     *                                          blocking command (for example BLPOP) on the same node: a
     *                                          periodic check or slot refresh that queries that node
     *                                          waits up to the connection timeout while holding the
     *                                          refresh lock, so a refresh triggered by MOVED can be
     *                                          delayed, and only the other queried nodes' answers are
     *                                          used (a periodic check on a 3-node cluster queries one
     *                                          node, so that check finds no topology). Until the queued
     *                                          query completes, later checks skip that node. Best
     *                                          suited to clients that don't run blocking commands, or
     *                                          that keep the connection timeout short.
     *
     * Note: Cannot mix PHPRedis-style parameters with $addresses, or with the ValkeyGlide-style
     * parameter they stand in for ($timeout with $advanced_config['connection_timeout'],
     * $read_timeout with $request_timeout, $auth with $credentials).
     *
     * @see https://github.com/valkey-io/valkey-glide/blob/main/glide-core/src/request_type.rs compression_behavior()
     * @see https://github.com/valkey-io/valkey-glide/blob/main/glide-core/src/request_type.rs compression_incompatibility_reason()
     */
    public function __construct(
        ?string $name = null,
        ?array $seeds = null,
        ?float $timeout = null,
        ?float $read_timeout = null,
        ?bool $persistent = null,
        mixed $auth = null,
        resource|array|null $context = null,
        ?array $addresses = null,
        ?bool $use_tls = null,
        ?array $credentials = null,
        ?int $read_from = null,
        ?int $request_timeout = null,
        ?array $reconnect_strategy = null,
        ?string $client_name = null,
        array|int|null $periodic_checks = null,
        ?string $client_az = null,
        ?array $advanced_config = null,
        ?bool $lazy_connect = null,
        ?int $database_id = null,
        ?array $compression = null,
        ?array $client_side_cache = null,
        ?callable $address_resolver = null,
        ?array $circuit_breaker = null,
        ?string $lib_name = null,
        ?string $client_info_tag = null,
        ?bool $search_coordinator = null,
        ?int $recovery_requests_queue_size = null,
        ?bool $disable_management_connections = null,
    ) {
    }

    /**
     * Set a client option.
     *
     * @param int $option The option to set: ValkeyGlideCluster::OPT_REPLY_LITERAL or
     *                    ValkeyGlideCluster::OPT_SLAVE_FAILOVER
     * @param mixed $value The value to set for the option
     * @return bool True on success, false on failure
     */
    public function setOption(int $option, mixed $value): bool;

    /**
     * Get a client option value.
     *
     * @param int $option The option to get: ValkeyGlideCluster::OPT_REPLY_LITERAL or
     *                    ValkeyGlideCluster::OPT_SLAVE_FAILOVER
     * @return mixed The option value, or false if the option is not set or invalid
     */
    public function getOption(int $option): mixed;

    /**
     * Prepend the OPT_PREFIX key prefix to a key.
     *
     * @param string $key The key to prefix
     * @return string The prefixed key, or the key unchanged when no prefix is set
     */
    public function _prefix(string $key): string; // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore

    /**
     * Serialize a value as PHPRedis does with SERIALIZER_NONE, the only serializer
     * GLIDE has: a string is returned unchanged, an array as "Array", an object as
     * "Object", and any other value with PHP's string conversion.
     *
     * @param mixed $value The value to serialize
     * @return string The serialized value
     */
    public function _serialize(mixed $value): string; // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore

    /**
     * Unserialize a value as PHPRedis does with SERIALIZER_NONE: the value is
     * returned unchanged.
     *
     * @param string $value The value to unserialize
     * @return mixed The value
     */
    public function _unserialize(string $value): mixed; // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore

    /**
     * Serialize, then compress a value as PHPRedis does with SERIALIZER_NONE and
     * COMPRESSION_NONE: the same as _serialize(). The `compression` connection
     * option does not apply.
     *
     * @param mixed $value The value to pack
     * @return string The packed value
     */
    public function _pack(mixed $value): string; // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore

    /**
     * Uncompress, then unserialize a value as PHPRedis does with SERIALIZER_NONE and
     * COMPRESSION_NONE: the value is returned unchanged.
     *
     * @param string $value The value to unpack
     * @return mixed The value
     */
    public function _unpack(string $value): mixed; // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore

    /**
     * List the cluster's primaries, as PHPRedis RedisCluster::_masters() does.
     *
     * Each primary is a [host, port] pair (a string and an int) with the address the client routes
     * to, so a pair can be passed as the $route of a routed command such as flushDB(), dbSize(),
     * info(), ping() or rawcommand() to run it on that primary. An IPv6 host is listed without
     * brackets ('::1'), as PHPRedis lists it. The list is ordered by host and then port.
     *
     * Unlike PHPRedis, which reads its cached slot map, this sends TIME to every primary the client
     * has a connection to and lists the addresses that the core keys the replies by:
     * - A primary without a live connection (during a reconnect or failover) is left out, so the
     *   list can be shorter than the cluster's set of primaries.
     * - The request needs permission to run TIME (ACL category @fast) on every primary.
     * - If the request fails, it returns false and getLastError() holds the error. A foreach over
     *   that false only warns and runs nothing.
     * An address that is not "host:port" with a port in 1..65535 is left out.
     *
     * @return array|false A list of [host, port] pairs, or false if the request fails.
     *
     * @example
     * foreach ($cluster->_masters() as $primary) {
     *     $cluster->flushDB($primary);
     * }
     */
    public function _masters(): array|false; // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore

    /**
     * @see ValkeyGlide::getLastError()
     */
    public function getLastError(): ?string;

    /**
     * @see ValkeyGlide::clearLastError()
     */
    public function clearLastError(): bool;

    /**
     * @see ValkeyGlide::append()
     */
    public function append(string $key, mixed $value): ValkeyGlideCluster|bool|int;

    /**
     * @see ValkeyGlide::bitcount
     */
    public function bitcount(string $key, int $start = 0, int $end = -1, bool $bybit = false): ValkeyGlideCluster|bool|int;

    /**
     * @see ValkeyGlide::bitop
     */
    public function bitop(string $operation, string $deskey, string $srckey, string ...$otherkeys): ValkeyGlideCluster|bool|int;

    /**
     * Return the position of the first bit set to 0 or 1 in a string.
     *
     * Not supported when compression is enabled.
     *
     * @see https://valkey.io/commands/bitpos/
     * @see https://glide.valkey.io/concepts/client-features/compression/
     *
     * @param string $key   The key to check (must be a string)
     * @param bool   $bit   Whether to look for an unset (0) or set (1) bit.
     * @param int    $start Where in the string to start looking.
     * @param int    $end   Where in the string to stop looking.
     * @param bool   $bybit If true, ValkeyGlide will treat $start and $end as BIT values and not bytes, so if start
     *                      was 0 and end was 2, ValkeyGlide would only search the first two bits.
     */
    public function bitpos(string $key, bool $bit, int $start = 0, int $end = -1, bool $bybit = false): ValkeyGlideCluster|int|false;

    /**
     * See ValkeyGlide::blpop()
     */
    public function blPop(string|array $key, string|float|int $timeout_or_key, mixed ...$extra_args): ValkeyGlideCluster|array|null|false;

    /**
     * See ValkeyGlide::brpop()
     */
    public function brPop(string|array $key, string|float|int $timeout_or_key, mixed ...$extra_args): ValkeyGlideCluster|array|null|false;

    /**
     * Move an element from one list into another.
     *
     * @see ValkeyGlide::lmove
     */
    public function lMove(string $src, string $dst, string $wherefrom, string $whereto): ValkeyGlide|string|false;

    /**
     * Move an element from one list to another, blocking up to a timeout until an element is available.
     *
     * @see ValkeyGlide::blmove
     *
     */
    public function blmove(string $src, string $dst, string $wherefrom, string $whereto, float $timeout): ValkeyGlide|string|false;

    /**
     * @see ValkeyGlide::bzpopmax
     */
    public function bzPopMax(string|array $key, string|int $timeout_or_key, mixed ...$extra_args): array;

    /**
     * @see ValkeyGlide::bzpopmin
     */
    public function bzPopMin(string|array $key, string|int $timeout_or_key, mixed ...$extra_args): array;

    /**
     * @see ValkeyGlide::bzmpop
     */
    public function bzmpop(float $timeout, array $keys, string $from, int $count = 1): ValkeyGlideCluster|array|null|false;

    /**
     * @see ValkeyGlide::zmpop
     */
    public function zmpop(array $keys, string $from, int $count = 1): ValkeyGlideCluster|array|null|false;

    /**
     * @see ValkeyGlide::blmpop()
     */
    public function blmpop(float $timeout, array $keys, string $from, int $count = 1): ValkeyGlideCluster|array|null|false;

    /**
     * @see ValkeyGlide::lmpop()
     */
    public function lmpop(array $keys, string $from, int $count = 1): ValkeyGlideCluster|array|null|false;

    /**
     * @see ValkeyGlide::client
     * @param mixed $route The node(s) to run on; see the route forms in the class documentation.
     */
    public function client(mixed $route, string $subcommand, ?string $arg = null): array|string|bool;

    /**
     * @see ValkeyGlide::close
     */
    public function close(): bool;

    /**
     * Same keys as ValkeyGlide::getStatistics, including the persistent_clients_* counters,
     * which cover the persistent clients of both classes in this process (thread under ZTS).
     *
     * @see ValkeyGlide::getStatistics
     */
    public function getStatistics(): array;

    /**
     * @see ValkeyGlide::getCacheHitRate
     */
    public function getCacheHitRate(): float;

    /**
     * @see ValkeyGlide::getCacheMissRate
     */
    public function getCacheMissRate(): float;

    /**
     * @see ValkeyGlide::getCacheEntryCount
     */
    public function getCacheEntryCount(): int;

    /**
     * @see ValkeyGlide::getCacheEvictions
     */
    public function getCacheEvictions(): int;

    /**
     * @see ValkeyGlide::getCacheExpirations
     */
    public function getCacheExpirations(): int;

    /**
     * @see ValkeyGlide::getCacheTotalLookups
     */
    public function getCacheTotalLookups(): int;

    /**
     * @see ValkeyGlide::updateConnectionPassword
     */
    public function updateConnectionPassword(string $password, bool $immediateAuth = false): string;

    /**
     * @see ValkeyGlide::clearConnectionPassword
     */
    public function clearConnectionPassword(bool $immediateAuth = false): string;

    /**
     * @see ValkeyGlide::refreshIamToken()
     */
    public function refreshIamToken(): string;

    /**
     * Execute the ValkeyGlide CONFIG command against one or more cluster nodes.
     *
     * Works like {@see ValkeyGlide::config()} but takes a routing configuration as the
     * first argument. Supported operations are: GET, SET, RESETSTAT, and REWRITE.
     *
     * Response shape for CONFIG GET depends on the route:
     *   - A single-node route returns a flat associative array of `parameter => value`.
     *   - A multi-node route returns a per-node associative array keyed by node address,
     *     where each value is the associative array of `parameter => value` for that node.
     * CONFIG SET, RESETSTAT and REWRITE return true on success.
     *
     * @param mixed $route                     The routing configuration that determines which
     *                                         node(s) to send the command to (e.g. "randomNode",
     *                                         "allPrimaries", "allNodes", a key name for
     *                                         slot-based routing, or a routing array).
     * @param string $operation                The CONFIG operation to execute (GET, SET, REWRITE,
     *                                         RESETSTAT).
     * @param array|string|null $key_or_settings One or more keys (GET) or values/settings (SET).
     * @param mixed $value                     The value if this is a `CONFIG SET` operation.
     *                                         Scalars are accepted and converted to strings.
     * @return mixed For CONFIG GET: a flat associative array of `parameter => value` when a
     *               single-node route is used, or a per-node associative array keyed by node
     *               address (each value being that node's `parameter => value` map) when a
     *               multi-node route is used. For CONFIG SET, RESETSTAT and REWRITE: true on
     *               success and false on failure. In batch mode: the ValkeyGlideCluster instance
     *               for method chaining (the `$route` argument is ignored while batching, and the
     *               buffered command executes against glide-core's default routing at exec time).
     * @see https://valkey.io/commands/config
     * @see ValkeyGlide::config()
     *
     * @example
     * $cluster->config('randomNode', 'GET', 'timeout');
     * $cluster->config('allPrimaries', 'GET', ['timeout', 'maxmemory']);
     * $cluster->config('allNodes', 'SET', 'timeout', '30');
     * $cluster->config('allNodes', 'SET', ['timeout' => 30, 'loglevel' => 'warning']);
     * $cluster->config('allPrimaries', 'RESETSTAT');
     */
    public function config(mixed $route, string $operation, array|string|null $key_or_settings = null, mixed $value = null): mixed;

    /**
     * @param mixed $route         The routing configuration that determines which node(s) to send the
     *                             command to. Can be:
     *                             - string "randomNode" to route to a random node
     *                             - string "allPrimaries" to route to all primary nodes
     *                             - string "allNodes" to route to all nodes (primaries and replicas)
     *                             - string containing a key name for slot-based routing
     *                             - array ['type' => 'primarySlotKey', 'key' => 'keyName'] for slot key routing
     *                             - array ['type' => 'routeByAddress', 'host' => 'hostname', 'port' => port]
     *                               for specific node routing
     *                             - array [host, port] (a string and an int), as _masters() returns, for
     *                               specific node routing as in PHPRedis
     * @see ValkeyGlide::dbsize()
     */
    public function dbSize(mixed $route): ValkeyGlideCluster|int;

    /**
     * @see ValkeyGlide::select
     */
    public function select(int $db): ValkeyGlideCluster|bool;

    /**
     * Move a key to a different database on the same valkey instance.
     * This command is supported in cluster mode starting with Valkey 9.0.
     *
     * @param string $key The key to move
     * @param int $index The database index to move the key to
     * @return ValkeyGlideCluster|bool True if the key was moved
     */
    public function move(string $key, int $index): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::migrate
     *
     * Note: In cluster mode, only single-key migration is supported.
     */
    public function migrate(
        string $host,
        int $port,
        string $key,
        int $dstdb,
        int $timeout,
        bool $copy = false,
        bool $replace = false,
        mixed $credentials = null
    ): ValkeyGlideCluster|bool|string;

    /**
     * @see https://valkey.io/commands/copy
     */
    public function copy(string $src, string $dst, ?array $options = null): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::decr()
     */
    public function decr(string $key, int $by = 1): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::decrBy()
     */
    public function decrBy(string $key, int $value): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::del()
     */
    public function del(array|string $key, string ...$other_keys): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::delex()
     */
    public function delex(string $key, ?array $options = null): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::delIfEq()
     */
    public function delIfEq(string $key, string $value): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::discard
     */
    public function discard(): bool;

    /**
     * @see ValkeyGlide::dump
     */
    public function dump(string $key): ValkeyGlideCluster|string|false;

    /**
     * @see ValkeyGlide::echo()
     * @param mixed $route The node(s) to run on; see the route forms in the class documentation.
     */
    public function echo(mixed $route, string $msg): ValkeyGlideCluster|string|false;



    /**
     * @see ValkeyGlide::exec()
     */
    public function exec(): array|false;

    /**
     * @see ValkeyGlide::exists
     */
    public function exists(mixed $key, mixed ...$other_keys): ValkeyGlideCluster|int|bool;

    /**
     * @see ValkeyGlide::touch()
     */
    public function touch(mixed $key, mixed ...$other_keys): ValkeyGlideCluster|int|bool;

    /**
     * @see ValkeyGlide::expire
     */
    public function expire(string $key, int $timeout, ?string $mode = null): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::expireat
     */
    public function expireAt(string $key, int $timestamp, ?string $mode = null): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::expiretime()
     */
    public function expiretime(string $key): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::pexpiretime()
     */
    public function pexpiretime(string $key): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::flushall
     * @param mixed $route The node(s) to run on; see the route forms in the class documentation.
     */
    public function flushAll(mixed $route, bool $async = false): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::flushdb
     * @param mixed $route The node(s) to run on; see the route forms in the class documentation.
     */
    public function flushDB(mixed $route, bool $async = false): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::bgSave
     *
     * For multi-node routes, returns an associative array mapping node addresses to results.
     * For single-node routes, returns a scalar (bool or string).
     * @param mixed $route The node(s) to run on; see the route forms in the class documentation.
     */
    public function bgSave(mixed $route, ?string $mode = null): ValkeyGlideCluster|array|bool|string;

    /**
     * @see ValkeyGlide::bgRewriteAof
     *
     * For multi-node routes, returns an associative array mapping node addresses to results.
     * For single-node routes, returns a scalar (bool or string).
     * @param mixed $route The node(s) to run on; see the route forms in the class documentation.
     */
    public function bgRewriteAof(mixed $route): ValkeyGlideCluster|array|bool|string;

    /**
     * @see ValkeyGlide::save
     * @param mixed $route The node(s) to run on; see the route forms in the class documentation.
     */
    public function save(mixed $route): ValkeyGlideCluster|bool|string;

    /**
     * Returns the Unix timestamp of the last successful save to disk.
     *
     * When $route is omitted or null, the command is sent to a random node and returns an integer.
     * The 'allNodes' and 'allPrimaries' routes return an associative array mapping node addresses
     * to integer timestamps.
     *
     * @param mixed $route Optional routing: 'allPrimaries', 'allNodes', 'randomNode',
     *                     or a specific node address.
     *
     * @return ValkeyGlideCluster|int|array|false An integer for a single-node route, an array
     *                                            keyed by node for a multi-node route, or false on failure.
     *
     * @see https://valkey.io/commands/lastsave
     */
    public function lastSave(mixed $route = null): ValkeyGlideCluster|int|array|false;

    /**
     * @see ValkeyGlide::geoadd
     */
    public function geoadd(string $key, float $lng, float $lat, string $member, mixed ...$other_triples_and_options): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::geodist
     */
    public function geodist(string $key, string $src, string $dest, ?string $unit = null): ValkeyGlideCluster|float|false;

    /**
     * @see ValkeyGlide::geohash
     */
    public function geohash(string $key, string $member, string ...$other_members): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::geopos
     */
    public function geopos(string $key, string $member, string ...$other_members): ValkeyGlideCluster|array|false;

    /**
     * @see https://valkey.io/commands/geosearch
     */
    public function geosearch(string $key, array|string $position, array|int|float $shape, string $unit, array $options = []): ValkeyGlideCluster|array;

    /**
     * @see https://valkey.io/commands/geosearchstore
     */
    public function geosearchstore(string $dst, string $src, array|string $position, array|int|float $shape, string $unit, array $options = []): ValkeyGlideCluster|array|int|false;

    /**
     * @see ValkeyGlide::get
     */
    public function get(string $key): mixed;

    /**
     * @see ValkeyGlide::getDel
     */
    public function getDel(string $key): mixed;

    /**
     * @see ValkeyGlide::getEx
     */
    public function getEx(string $key, array $options = []): ValkeyGlideCluster|string|false;

    /**
     * @see ValkeyGlide::getbit
     */
    public function getBit(string $key, int $idx): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::getrange
     */
    public function getRange(string $key, int $start, int $end): ValkeyGlideCluster|string|false;

    /**
     * @see ValkeyGlide::lcs
     */
    public function lcs(string $key1, string $key2, ?array $options = null): ValkeyGlideCluster|string|array|int|false;

    /**
     * @see ValkeyGlide::getset
     */
    public function getset(string $key, mixed $value): ValkeyGlideCluster|string|bool;

    /**
     * @see ValkeyGlide::hdel
     */
    public function hDel(string $key, string $member, string ...$other_members): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::hexists
     */
    public function hExists(string $key, string $member): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::hget
     */
    public function hGet(string $key, string $member): mixed;

    /**
     * @see ValkeyGlide::hgetall
     */
    public function hGetAll(string $key): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::hincrby
     */
    public function hIncrBy(string $key, string $member, int $value): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::hincrbyfloat
     */
    public function hIncrByFloat(string $key, string $member, float $value): ValkeyGlideCluster|float|false;

    /**
     * @see ValkeyGlide::hkeys
     */
    public function hKeys(string $key): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::hlen
     */
    public function hLen(string $key): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::hmget
     */
    public function hMget(string $key, array $keys): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::hmset
     */
    public function hMset(string $key, array $key_values): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::hscan
     *
     * @throws ValkeyGlideException In multi() or pipeline(), where SCAN commands can't be
     *                              queued. The batch stays open: call exec() or discard().
     */
    public function hscan(string $key, null|string &$iterator, ?string $pattern = null, int $count = 0): array|bool;

      /**
     * @see https://valkey.io/commands/hrandfield
     */
    public function hRandField(string $key, ?array $options = null): ValkeyGlideCluster|string|array|false;

    /**
     * @see ValkeyGlide::hset
     */
    public function hSet(string $key, string $member, mixed $value): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::hsetnx
     */
    public function hSetNx(string $key, string $member, mixed $value): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::hstrlen
     */
    public function hStrLen(string $key, string $field): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::hvals
     */
    public function hVals(string $key): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::hSetEx
     *
     * TODO(#491): narrow to hSetEx(string $key, array $fields, ?array $expiry = null).
     */
    public function hSetEx(string $key, array|int $fields, array|string|null $expiry = null, mixed ...$legacy_fields_and_vals): ValkeyGlideCluster|int|false;

    /**
     * Deprecated; use hSetEx with ['PX' => $milliseconds]. See https://github.com/valkey-io/valkey-glide-php/issues/491
     * @see ValkeyGlide::hPSetEx
     *
     * TODO(#491): remove hPSetEx.
     */
    public function hPSetEx(string $key, int $milliseconds, ?string $mode, string $field, mixed $value, mixed ...$fields_and_vals): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::hGetEx
     */
    public function hGetEx(string $key, array $fields, ?array $options = null): mixed;

    /**
     * @see ValkeyGlide::hGetDel
     */
    public function hGetDel(string $key, array $fields): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::hExpire
     */
    public function hExpire(string $key, int $seconds, ?string $mode, string $field, string ...$other_fields): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::hPExpireAt
     */
    public function hPExpireAt(string $key, int $unix_timestamp_ms, ?string $mode, string $field, string ...$other_fields): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::hPExpire
     */
    public function hPExpire(string $key, int $milliseconds, ?string $mode, string $field, string ...$other_fields): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::hExpireAt
     */
    public function hExpireAt(string $key, int $unix_timestamp, ?string $mode, string $field, string ...$other_fields): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::hTtl
     */
    public function hTtl(string $key, string $field, string ...$other_fields): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::hPTtl
     */
    public function hPTtl(string $key, string $field, string ...$other_fields): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::hExpireTime
     */
    public function hExpireTime(string $key, string $field, string ...$other_fields): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::hPExpireTime
     */
    public function hPExpireTime(string $key, string $field, string ...$other_fields): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::hPersist
     */
    public function hPersist(string $key, string $field, string ...$other_fields): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::incr
     */
    public function incr(string $key, int $by = 1): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::incrby
     */
    public function incrBy(string $key, int $value): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::incrbyfloat
     */
    public function incrByFloat(string $key, float $value): ValkeyGlideCluster|float|false;

    /**
     * Retrieve information about the connected valkey-server.  If no arguments are passed to
     * this function, valkey will return every info field.  Alternatively you may pass a specific
     * section you want returned (e.g. 'server', or 'memory') to receive only information pertaining
     * to that section.
     *
     * If connected to ValkeyGlide server >= 7.0.0 you may pass multiple optional sections.
     *
     * @see https://valkey.io/commands/info/
     *
     * @param mixed $route         The routing configuration that determines which node(s) to send the
     *                             command to. Can be:
     *                             - string "randomNode" to route to a random node
     *                             - string "allPrimaries" to route to all primary nodes
     *                             - string "allNodes" to route to all nodes (primaries and replicas)
     *                             - string containing a key name for slot-based routing
     *                             - array ['type' => 'primarySlotKey', 'key' => 'keyName'] for slot key routing
     *                             - array ['type' => 'routeByAddress', 'host' => 'hostname', 'port' => port]
     *                               for specific node routing
     *                             - array [host, port] (a string and an int), as _masters() returns, for
     *                               specific node routing as in PHPRedis
     * @param string $sections     Optional section(s) you wish ValkeyGlide server to return.
     *
     * @return ValkeyGlideCluster|array|false
     */
    public function info(mixed $route, string ...$sections): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::lindex
     */
    public function lindex(string $key, int $index): mixed;

    /**
     * @see ValkeyGlide::linsert
     */
    public function lInsert(string $key, string $pos, mixed $pivot, mixed $value): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::llen
     */
    public function lLen(string $key): ValkeyGlideCluster|int|bool;

    /**
     * @see ValkeyGlide::lpop
     */
    public function lPop(string $key, int $count = 0): ValkeyGlideCluster|bool|string|array;

    /**
     * @see ValkeyGlide::lpos
     */
    public function lPos(string $key, mixed $value, ?array $options = null): ValkeyGlide|null|bool|int|array;

    /**
     * @see ValkeyGlide::lpush
     */
    public function lPush(string $key, mixed $value, mixed ...$other_values): ValkeyGlideCluster|int|bool;

    /**
     * @see ValkeyGlide::lpushx
     */
    public function lPushx(string $key, mixed $value): ValkeyGlideCluster|int|bool;

    /**
     * @see ValkeyGlide::lrange
     */
    public function lrange(string $key, int $start, int $end): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::lrem
     */
    public function lrem(string $key, mixed $value, int $count = 0): ValkeyGlideCluster|int|bool;

    /**
     * @see ValkeyGlide::lset
     */
    public function lSet(string $key, int $index, mixed $value): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::ltrim
     */
    public function ltrim(string $key, int $start, int $end): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::mget
     */
    public function mget(array $keys): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::mset
     */
    public function mset(array $key_values): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::msetnx
     */
    public function msetnx(array $key_values): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::multi
     */
    public function multi(int $value = ValkeyGlide::MULTI): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::pipeline
     */
    public function pipeline(): bool|ValkeyGlideCluster;

    /**
     * @see ValkeyGlide::object
     */
    public function object(string $subcommand, string $key): ValkeyGlideCluster|int|string|false;

    /**
     * @see ValkeyGlide::persist
     */
    public function persist(string $key): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::pexpire
     */
    public function pexpire(string $key, int $timeout, ?string $mode = null): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::pexpireat
     */
    public function pexpireAt(string $key, int $timestamp, ?string $mode = null): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::pfadd()
     */
    public function pfadd(string $key, array $elements): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::pfcount()
     */
    public function pfcount(string $key): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::pfmerge()
     */
    public function pfmerge(string $key, array $keys): ValkeyGlideCluster|bool;

    /**
     * PING an instance in the valkey cluster.
     *
     * @see ValkeyGlide::ping()
     *
     * @param mixed $route         The routing configuration that determines which node(s) to send the
     *                             command to. Can be:
     *                             - string "randomNode" to route to a random node
     *                             - string "allPrimaries" to route to all primary nodes
     *                             - string "allNodes" to route to all nodes (primaries and replicas)
     *                             - string containing a key name for slot-based routing
     *                             - array ['type' => 'primarySlotKey', 'key' => 'keyName'] for slot key routing
     *                             - array ['type' => 'routeByAddress', 'host' => 'hostname', 'port' => port]
     *                               for specific node routing
     *                             - array [host, port] (a string and an int), as _masters() returns, for
     *                               specific node routing as in PHPRedis
     *
     * @param string       $message        An optional message to send.
     *
     * @return mixed This method always returns `true` if no message was sent, and the message itself
     *               if one was.
     */
    public function ping(mixed $route, ?string $message = null): mixed;

    /**
     * @see ValkeyGlide::clientPause
     */
    public function clientPause(int $timeout, ?string $mode = null): ValkeyGlideCluster|bool|string;

    /**
     * @see ValkeyGlide::clientUnpause
     */
    public function clientUnpause(): ValkeyGlideCluster|bool|string;

    /**
     * Returns information about the current connection's server-assisted client-side caching state.
     *
     * When $route is null or omitted, the command is sent to a random node and the result
     * is a flat associative array (single-node response).
     * When a single-node route is provided (e.g., 'randomNode' or a specific node address),
     * the result is the associative array directly.
     * When a multi-node route is used (e.g., 'allNodes' or 'allPrimaries'), the result is
     * an associative array keyed by node address, where each value is the tracking info for that node.
     *
     * @param mixed $route  Optional route parameter for cluster routing. Accepts 'randomNode',
     *                      'allNodes', 'allPrimaries', or a specific node address.
     *
     * @return ValkeyGlideCluster|array|false  Returns an associative array with:
     *                                         - "flags" (array): A list of strings representing active tracking flags.
     *                                         - "redirect" (int): Client ID for redirection, or -1.
     *                                         - "prefixes" (array): A list of strings representing key prefixes being
     *                                           tracked. Empty array (not null) when no prefixes are tracked.
     *                                         Returns false on failure.
     *
     * @see https://valkey.io/commands/client-trackinginfo
     */
    public function clientTrackingInfo(mixed $route = null): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::reset
     */
    public function reset(): ValkeyGlideCluster|bool|string;

    /**
     * @see ValkeyGlide::memoryDoctor
     *
     * @param mixed $route Optional routing: 'allPrimaries', 'allNodes', 'randomNode', or a specific node address.
     */
    public function memoryDoctor(mixed $route = null): ValkeyGlideCluster|string|array|false;

    /**
     * @see ValkeyGlide::memoryMallocStats
     *
     * @param mixed $route Optional routing: 'allPrimaries', 'allNodes', 'randomNode', or a specific node address.
     */
    public function memoryMallocStats(mixed $route = null): ValkeyGlideCluster|string|array|false;

    /**
     * @see ValkeyGlide::memoryPurge
     *
     * @param mixed $route Optional routing: 'allPrimaries', 'allNodes', 'randomNode', or a specific node address.
     */
    public function memoryPurge(mixed $route = null): ValkeyGlideCluster|bool|array|string;

    /**
     * @see ValkeyGlide::memoryStats
     *
     * @param mixed $route Optional routing: 'allPrimaries', 'allNodes', 'randomNode', or a specific node address.
     */
    public function memoryStats(mixed $route = null): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::latencyHistory
     *
     * @param mixed $route Optional routing: 'allPrimaries', 'allNodes', 'randomNode', or a specific node address.
     *                     If omitted, the command is routed to all primary nodes.
     *
     * @return ValkeyGlideCluster|array|false For a single-node route, returns a list of
     *                                        [timestamp, duration] entries. For 'allPrimaries',
     *                                        'allNodes', or the default route, returns an associative
     *                                        array that maps each node address to its list of entries.
     *                                        Returns false on failure.
     */
    public function latencyHistory(string $event, mixed $route = null): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::latencyLatest
     *
     * @param mixed $route Optional routing: 'allPrimaries', 'allNodes', 'randomNode', or a specific node address.
     *                     If omitted, the command is routed to all primary nodes.
     *
     * @return ValkeyGlideCluster|array|false For a single-node route, returns a list of
     *                                        [event, timestamp, latest latency, maximum latency]
     *                                        entries. For 'allPrimaries', 'allNodes', or the default
     *                                        route, returns an associative array that maps each node
     *                                        address to its list of entries. Returns false on failure.
     */
    public function latencyLatest(mixed $route = null): ValkeyGlideCluster|array|false;

    /**
     * Resets latency data on all primary nodes.
     *
     * @return ValkeyGlideCluster|int|false The sum of the numbers of events reset on all primary nodes.
     *                                      Returns false on failure.
     *
     * @see https://valkey.io/commands/latency-reset
     */
    public function latencyReset(string ...$events): ValkeyGlideCluster|int|false;

    /**
     * Resets latency data with explicit routing.
     *
     * @param mixed  $route  Routing: 'allPrimaries', 'allNodes', 'randomNode', or a specific node address.
     *
     * @return ValkeyGlideCluster|int|false The number of events reset. When the route targets multiple
     *                                      nodes, returns the sum of the per-node counts. Returns false
     *                                      on failure.
     *
     * @see https://valkey.io/commands/latency-reset
     */
    public function latencyResetWithRoute(mixed $route, string ...$events): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::psetex
     */
    public function psetex(string $key, int $timeout, string $value): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::psubscribe
     */
    public function psubscribe(array $patterns, callable $callback): bool;

    /**
     * @see ValkeyGlide::pttl
     */
    public function pttl(string $key): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::publish
     */
    public function publish(string $channel, string $message): int;

    /**
     * Inspect the state of the Pub/Sub subsystem.
     *
     * In addition to the standard subcommands, cluster clients support the sharded
     * introspection subcommands <code>"shardchannels"</code> and <code>"shardnumsub"</code>
     * (requires cluster mode and Valkey/Redis 7.0+). These are routed to all cluster nodes
     * and the per-node results are combined, so the result is a cluster-wide view of the
     * shard channels rather than a single node's context.
     *
     * @see ValkeyGlide::pubsub
     * @see https://valkey.io/commands/pubsub-shardchannels/
     * @see https://valkey.io/commands/pubsub-shardnumsub/
     */
    public function pubsub(string $command, mixed $arg = null): mixed;

    /**
     * @see ValkeyGlide::punsubscribe
     */
    public function punsubscribe(?array $patterns = null): bool;

    /**
     * @see ValkeyGlide::randomkey
     * @param mixed $route The node(s) to run on; see the route forms in the class documentation.
     */
    public function randomKey(mixed $route): ValkeyGlideCluster|bool|string;

    /**
     * @see ValkeyGlide::rawcommand
     * @param mixed $route The node(s) to run on; see the route forms in the class documentation.
     */
    public function rawcommand(mixed $route, string $command, mixed ...$args): mixed;

    /**
     * @see ValkeyGlide::rename
     */
    public function rename(string $key_src, string $key_dst): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::renamenx
     */
    public function renameNx(string $key, string $newkey): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::restore
     */
    public function restore(string $key, int $timeout, string $value, ?array $options = null): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::rpop()
     */
    public function rPop(string $key, int $count = 0): ValkeyGlideCluster|bool|string|array;

    /**
     * @see ValkeyGlide::rpush
     */
    public function rPush(string $key, mixed ...$elements): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::rpushx
     */
    public function rPushx(string $key, string $value): ValkeyGlideCluster|bool|int;

    /**
     * @see ValkeyGlide::sadd()
     */
    public function sAdd(string $key, mixed $value, mixed ...$other_values): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::scan
     *
     * @throws ValkeyGlideException In multi() or pipeline(), where SCAN commands can't be
     *                              queued. The batch stays open: call exec() or discard().
     */
    public function scan(ClusterScanCursor $iterator, ?string $pattern = null, int $count = 0, ?string $type = null): bool|array;

    /**
     * @see ValkeyGlide::scard
     */
    public function scard(string $key): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::script
     * @param mixed $route The node(s) to run on; see the route forms in the class documentation.
     */
    public function script(mixed $route, mixed ...$args): mixed;

    /**
     * @see ValkeyGlide::sdiff()
     */
    public function sDiff(string $key, string ...$other_keys): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::sdiffstore()
     */
    public function sDiffStore(string $dst, string $key, string ...$other_keys): ValkeyGlideCluster|int|false;

    /**
     * @see https://valkey.io/commands/set
     */
    public function set(string $key, mixed $value, mixed $options = null): ValkeyGlideCluster|string|bool;

    /**
     * @see ValkeyGlide::setbit
     */
    public function setBit(string $key, int $offset, bool $onoff): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::setex
     */
    public function setex(string $key, int $expire, mixed $value): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::setnx
     */
    public function setnx(string $key, mixed $value): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::setrange
     */
    public function setRange(string $key, int $offset, string $value): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::sinter()
     */
    public function sInter(array|string $key, string ...$other_keys): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::sintercard
     */
    public function sintercard(array $keys, int $limit = -1): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::sinterstore()
     */
    public function sInterStore(array|string $key, string ...$other_keys): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::sismember
     */
    public function sismember(string $key, mixed $value): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::sIsMemberIfExists
     */
    public function sIsMemberIfExists(string $key, mixed $value): ValkeyGlideCluster|bool|null;

    /**
     * @see ValkeyGlide::smismember
     */
    public function sMisMember(string $key, string $member, string ...$other_members): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::smembers()
     */
    public function sMembers(string $key): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::smove()
     */
    public function sMove(string $src, string $dst, string $member): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::sort()
     */
    public function sort(string $key, ?array $options = null): ValkeyGlideCluster|array|bool|int|string;

    /**
     * @see ValkeyGlide::sort_ro()
     */
    public function sort_ro(string $key, ?array $options = null): ValkeyGlideCluster|array|bool|int|string;

    /**
     * @see ValkeyGlide::spop
     */
    public function sPop(string $key, int $count = 0): ValkeyGlideCluster|string|array|false;

    /**
     * @see ValkeyGlide::srandmember
     */
    public function sRandMember(string $key, int $count = 0): ValkeyGlideCluster|string|array|false;

    /**
     * Posts a message to the given shard channel.
     *
     * The message is routed only to the primary that owns the channel's hash slot and is
     * propagated within that shard, rather than being broadcast to every node in the
     * cluster as with PUBLISH.
     *
     * @param string $channel The shard channel to publish to.
     * @param string $message The message to publish.
     *
     * @return int The number of shard subscribers that received the message.
     *
     * @see https://valkey.io/commands/spublish
     * @see ValkeyGlideCluster::ssubscribe()
     * @since Valkey 7.0.0.
     *
     * @example $valkey_glide_cluster->spublish('orders.{eu}', 'created');
     */
    public function spublish(string $channel, string $message): int;

    /**
     * @see ValkeyGlide::srem
     */
    public function srem(string $key, mixed $value, mixed ...$other_values): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::sscan
     *
     * @throws ValkeyGlideException In multi() or pipeline(), where SCAN commands can't be
     *                              queued. The batch stays open: call exec() or discard().
     */
    public function sscan(string $key, null|string &$iterator, ?string $pattern = null, int $count = 0): array|false;

    /**
     * Subscribes the client to the specified shard channels.
     *
     * Each shard channel is subscribed on the node that owns its hash slot, so all channels
     * in one call must hash to the same slot (use a hash tag such as <code>{news}.a</code>);
     * otherwise the server rejects the command with CROSSSLOT.
     *
     * With OPT_PREFIX set, the prefix is added to each channel, and the callback receives the
     * channel as the server sends it, prefix included. To unsubscribe, pass the unprefixed
     * channel names to sunsubscribe().
     *
     * @param array    $channels One or more shard channel names.
     * @param callable $cb       The callback invoked when a message arrives on one of the
     *                           subscribed shard channels, called as
     *                           <code>$cb($client, $channel, $message)</code>.
     *
     * @return bool True on success. Note that this command will block the client in a
     *              subscribe loop, waiting for messages to arrive, until every shard
     *              channel has been unsubscribed.
     *
     * @see https://valkey.io/commands/ssubscribe
     * @see ValkeyGlideCluster::sunsubscribe()
     * @since Valkey 7.0.0.
     *
     * @example
     * $valkey_glide_cluster->ssubscribe(['{news}.1', '{news}.2'], function ($client, $channel, $message) {
     *     echo "[$channel]: $message\n";
     *
     *     // Unsubscribe from the shard channel when we read 'quit'
     *     if ($message == 'quit') {
     *         $client->sunsubscribe([$channel]);
     *     }
     * });
     *
     * // Once we read 'quit' from both {news}.1 and {news}.2 the subscribe loop will be
     * // broken and this command will execute.
     * echo "Subscribe loop ended\n";
     */
    public function ssubscribe(array $channels, callable $cb): bool;

    /**
     * @see ValkeyGlide::strlen
     */
    public function strlen(string $key): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::subscribe
     */
    public function subscribe(array $channels, callable $cb): bool;

    /**
     * @see ValkeyGlide::sunion()
     */
    public function sUnion(string $key, string ...$other_keys): ValkeyGlideCluster|bool|array;

    /**
     * @see ValkeyGlide::sunionstore()
     */
    public function sUnionStore(string $dst, string $key, string ...$other_keys): ValkeyGlideCluster|int|false;

    /**
     * Unsubscribes the client from the given shard channels, or from all shard channels
     * if none are given. Intended to be called from within an ssubscribe() callback.
     *
     * @param array|null $channels One or more shard channels to unsubscribe from, or null
     *                             for all shard channels. With OPT_PREFIX set, pass the
     *                             unprefixed names given to ssubscribe(); the prefix is
     *                             added to each one.
     *
     * @return bool True on success.
     *
     * @see https://valkey.io/commands/sunsubscribe
     * @see ValkeyGlideCluster::ssubscribe()
     * @since Valkey 7.0.0.
     */
    public function sunsubscribe(?array $channels = null): bool;

    /**
     * @see ValkeyGlide::time
     * @param mixed $route The node(s) to run on; see the route forms in the class documentation.
     */
    public function time(mixed $route): ValkeyGlideCluster|bool|array;

    /**
     * @see ValkeyGlide::lolwut
     *
     * When $route is omitted or null, the command is sent to a random node and returns a string.
     * The 'allNodes' and 'allPrimaries' routes return an associative array mapping node addresses
     * to strings. A specific node address route returns a string.
     *
     * This command cannot be queued in cluster batch or pipeline mode because those modes cannot
     * preserve a per-command route; it returns false when called in either mode.
     *
     * @param int|null   $version    Optional LOLWUT version.
     * @param array|null $parameters Optional integer parameters.
     * @param mixed      $route      Optional routing: 'allPrimaries', 'allNodes', 'randomNode',
     *                               or a specific node address.
     *
     * @return ValkeyGlideCluster|string|array|false A string for a single-node route, an array
     *                                                keyed by node for a multi-node route, or false on failure.
     */
    public function lolwut(
        ?int $version = null,
        ?array $parameters = null,
        mixed $route = null
    ): ValkeyGlideCluster|string|array|false;

    /**
     * @see ValkeyGlide::ttl
     */
    public function ttl(string $key): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::type
     */
    public function type(string $key): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::unsubscribe
     */
    public function unsubscribe(?array $channels = null): bool;

    /**
     * @see ValkeyGlide::unlink
     */
    public function unlink(array|string $key, string ...$other_keys): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::unwatch
     */
    public function unwatch(): bool;

    /**
     * @see ValkeyGlide::watch
     */
    public function watch(string $key, string ...$other_keys): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::xack
     */
    public function xack(string $key, string $group, array $ids): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::xadd
     */
    public function xadd(string $key, string $id, array $values, int $maxlen = 0, bool $approx = false): ValkeyGlideCluster|string|false;

    /**
     * @see ValkeyGlide::xclaim
     */
    public function xclaim(string $key, string $group, string $consumer, int $min_iddle, array $ids, array $options): ValkeyGlideCluster|string|array|false;

    /**
     * @see ValkeyGlide::xdel
     */
    public function xdel(string $key, array $ids): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::xgroup
     */
    public function xgroup(
        string $operation,
        ?string $key = null,
        ?string $group = null,
        ?string $id_or_consumer = null,
        bool $mkstream = false,
        int $entries_read = -2
    ): mixed;

    /**
     * @see ValkeyGlide::xautoclaim
     */
    public function xautoclaim(string $key, string $group, string $consumer, int $min_idle, string $start, int $count = -1, bool $justid = false): ValkeyGlideCluster|bool|array;

    /**
     * @see ValkeyGlide::xinfo
     */
    public function xinfo(string $operation, ?string $arg1 = null, ?string $arg2 = null, int $count = -1): mixed;

    /**
     * @see ValkeyGlide::xlen
     */
    public function xlen(string $key): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::xpending
     */
    public function xpending(string $key, string $group, ?string $start = null, ?string $end = null, int $count = -1, ?string $consumer = null): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::xrange
     */
    public function xrange(string $key, string $start, string $end, int $count = -1): ValkeyGlideCluster|bool|array;

    /**
     * @see ValkeyGlide::xread
     */
    public function xread(array $streams, int $count = -1, int $block = -1): ValkeyGlideCluster|bool|array;

    /**
     * @see ValkeyGlide::xreadgroup
     */
    public function xreadgroup(string $group, string $consumer, array $streams, int $count = 1, int $block = 1): ValkeyGlideCluster|bool|array;

    /**
     * @see ValkeyGlide::xrevrange
     */
    public function xrevrange(string $key, string $start, string $end, int $count = -1): ValkeyGlideCluster|bool|array;

    /**
     * @see ValkeyGlide::xtrim
     */
    public function xtrim(string $key, int $maxlen, bool $approx = false, bool $minid = false, int $limit = -1): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::zadd
     */
    public function zAdd(string $key, array|float $score_or_options, mixed ...$more_scores_and_mems): ValkeyGlideCluster|int|float|false;

    /**
     * @see ValkeyGlide::zcard
     */
    public function zCard(string $key): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::zcount
     */
    public function zCount(string $key, string $start, string $end): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::zincrby
     */
    public function zIncrBy(string $key, float $value, string $member): ValkeyGlideCluster|float|false;

    /**
     * @see ValkeyGlide::zinterstore
     */
    public function zinterstore(string $dst, array $keys, ?array $weights = null, ?string $aggregate = null): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::zintercard
     */
    public function zintercard(array $keys, int $limit = -1): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::zlexcount
     */
    public function zLexCount(string $key, string $min, string $max): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::zpopmax
     */
    public function zPopMax(string $key, ?int $value = null): ValkeyGlideCluster|bool|array;

    /**
     * @see ValkeyGlide::zpopmin
     */
    public function zPopMin(string $key, ?int $value = null): ValkeyGlideCluster|bool|array;

    /**
     * @see ValkeyGlide::zrange
     */
    public function zRange(string $key, mixed $start, mixed $end, array|bool|null $options = null): ValkeyGlideCluster|array|bool;

    /**
     * @see ValkeyGlide::zrangestore
     */
    public function zrangestore(
        string $dstkey,
        string $srckey,
        int $start,
        int $end,
        array|bool|null $options = null
    ): ValkeyGlideCluster|int|false;

    /**
     * @see https://valkey.io/commands/zrandmember
     */
    public function zRandMember(string $key, ?array $options = null): ValkeyGlideCluster|string|array;

    /**
     * @see ValkeyGlide::zrangebylex
     */
    public function zRangeByLex(string $key, string $min, string $max, int $offset = -1, int $count = -1): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::zrangebyscore
     */
    public function zRangeByScore(string $key, string $start, string $end, array $options = []): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::zrank
     */
    public function zRank(string $key, mixed $member): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::zrem
     */
    public function zRem(string $key, string $value, string ...$other_values): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::zRemRangeByLex
     */
    public function zRemRangeByLex(string $key, string $min, string $max): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::zremrangebyrank
     */
    public function zRemRangeByRank(string $key, string $min, string $max): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::zRemRangeByScore
     */
    public function zRemRangeByScore(string $key, string $min, string $max): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::zrevrangebyscore
     */
    public function zRevRangeByScore(string $key, string $min, string $max, ?array $options = null): ValkeyGlideCluster|bool|array;

    /**
     * @see ValkeyGlide::zrevrank
     */
    public function zRevRank(string $key, mixed $member): ValkeyGlideCluster|int|false;

    /**
     * @see ValkeyGlide::zscan
     *
     * @throws ValkeyGlideException In multi() or pipeline(), where SCAN commands can't be
     *                              queued. The batch stays open: call exec() or discard().
     */
    public function zscan(string $key, null|string &$iterator, ?string $pattern = null, int $count = 0): bool|array;

    /**
     * @see ValkeyGlide::zScore
     */
    public function zScore(string $key, mixed $member): ValkeyGlideCluster|float|false;

    /**
     * @see https://valkey.io/commands/zmscore
     */
    public function zMscore(string $key, mixed $member, mixed ...$other_members): ValkeyGlide|array|false;

    /**
     * @see ValkeyGlide::zunionstore
     */
    public function zunionstore(string $dst, array $keys, ?array $weights = null, ?string $aggregate = null): ValkeyGlideCluster|int|false;

    /**
     * @see https://valkey.io/commands/zinter
     */
    public function zinter(array $keys, ?array $weights = null, ?array $options = null): ValkeyGlideCluster|array|false;

    /**
     * @see https://valkey.io/commands/zdiffstore
     */
    public function zdiffstore(string $dst, array $keys): ValkeyGlideCluster|int|false;

    /**
     * @see https://valkey.io/commands/zunion
     */
    public function zunion(array $keys, ?array $weights = null, ?array $options = null): ValkeyGlideCluster|array|false;

    /**
     * @see https://valkey.io/commands/zdiff
     */
    public function zdiff(array $keys, ?array $options = null): ValkeyGlideCluster|array|false;

    /**
     * A Lua nil or false is returned as null, including inside a returned table, as PHPRedis
     * RedisCluster does (ValkeyGlide with OPT_SCRIPT_NIL_AS_FALSE returns false). evalsha(),
     * eval_ro() and evalsha_ro() return the same way.
     *
     * @see ValkeyGlide::eval
     */
    public function eval(string $script, array $args = [], int $num_keys = 0): mixed;

    /**
     * @see ValkeyGlide::evalsha
     */
    public function evalsha(string $sha1, array $args = [], int $num_keys = 0): mixed;

    /**
     * @see ValkeyGlide::eval_ro
     */
    public function eval_ro(string $script, array $args = [], int $num_keys = 0): mixed;

    /**
     * @see ValkeyGlide::evalsha_ro
     */
    public function evalsha_ro(string $sha1, array $args = [], int $num_keys = 0): mixed;

    /**
     * A call with no keys goes to a random node, replicas included, so a function without the
     * `no-writes` flag can fail there, and a library loaded just before may not have reached
     * that replica yet. Pass a key to send the call to the primary that owns its slot.
     *
     * @see ValkeyGlide::fcall
     */
    public function fcall(string $fn, array $keys = [], array $args = []): mixed;

    /**
     * A call with no keys goes to a random node, replicas included, and a library loaded just
     * before may not have reached that replica yet. Pass a key to send the call to the primary
     * that owns its slot.
     *
     * @see ValkeyGlide::fcall_ro
     */
    public function fcall_ro(string $fn, array $keys = [], array $args = []): mixed;

    /**
     * @see ValkeyGlide::scriptExists
     */
    public function scriptExists(array $sha1s): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::scriptFlush
     */
    public function scriptFlush(?string $mode = null): bool;

    /**
     * @see ValkeyGlide::scriptKill
     */
    public function scriptKill(): bool;

    /**
     * @see ValkeyGlide::scriptShow
     */
    public function scriptShow(string $sha1): ValkeyGlideCluster|string|false;

    /**
     * @see ValkeyGlide::functionLoad
     */
    public function functionLoad(string $code, bool $replace = false): ValkeyGlideCluster|string|false;

    /**
     * List function libraries.
     *
     * @param string|null $library_name Optional pattern for matching library names
     * @see https://valkey.io/commands/function-list
     *
     * @return ValkeyGlideCluster|array|false Array of library information
     */
    public function functionList(?string $library_name = null): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::functionFlush
     */
    public function functionFlush(): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::functionDelete
     */
    public function functionDelete(string $library_name): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::functionDump
     */
    public function functionDump(): ValkeyGlideCluster|string|false;

    /**
     * @see ValkeyGlide::functionRestore
     */
    public function functionRestore(string $payload): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::functionKill
     */
    public function functionKill(): ValkeyGlideCluster|bool;

    /**
     * @see ValkeyGlide::functionStats
     */
    public function functionStats(): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::function
     */
    public function function(string $operation, mixed ...$args): mixed;

    /**
     * @see ValkeyGlide::jsonSet
     */
    public function jsonSet(string $key, string $path, string $value, ?string $condition = null): ValkeyGlideCluster|bool|null;

    /**
     * @see ValkeyGlide::jsonGet
     */
    public function jsonGet(string $key, string|array $paths = '$', ?array $options = null): ValkeyGlideCluster|string|false|null;

    /** @see ValkeyGlide::jsonDel */
    public function jsonDel(string $key, string $path = ''): ValkeyGlideCluster|int|false;

    /** @see ValkeyGlide::jsonForget */
    public function jsonForget(string $key, string $path = ''): ValkeyGlideCluster|int|false;

    /** @see ValkeyGlide::jsonClear */
    public function jsonClear(string $key, string $path = ''): ValkeyGlideCluster|int|false;

    /** @see ValkeyGlide::jsonMGet */
    public function jsonMGet(array $keys, string $path): ValkeyGlideCluster|array|false;

    /** @see ValkeyGlide::jsonType */
    public function jsonType(string $key, string $path = ''): ValkeyGlideCluster|array|string|false|null;

    /** @see ValkeyGlide::jsonNumIncrBy */
    public function jsonNumIncrBy(string $key, string $path, float $number): ValkeyGlideCluster|string|false|null;

    /** @see ValkeyGlide::jsonNumMultBy */
    public function jsonNumMultBy(string $key, string $path, float $number): ValkeyGlideCluster|string|false|null;

    /** @see ValkeyGlide::jsonToggle */
    public function jsonToggle(string $key, string $path = ''): ValkeyGlideCluster|array|bool|false|null;

    /** @see ValkeyGlide::jsonStrAppend */
    public function jsonStrAppend(string $key, string $pathOrValue, string $value = ''): ValkeyGlideCluster|array|int|false|null;

    /** @see ValkeyGlide::jsonStrLen */
    public function jsonStrLen(string $key, string $path = ''): ValkeyGlideCluster|array|int|false|null;

    /** @see ValkeyGlide::jsonObjLen */
    public function jsonObjLen(string $key, string $path = ''): ValkeyGlideCluster|array|int|false|null;

    /** @see ValkeyGlide::jsonObjKeys */
    public function jsonObjKeys(string $key, string $path = ''): ValkeyGlideCluster|array|false|null;

    /** @see ValkeyGlide::jsonResp */
    public function jsonResp(string $key, string $path = ''): ValkeyGlideCluster|array|false|null;

    /** @see ValkeyGlide::jsonDebugMemory */
    public function jsonDebugMemory(string $key, string $path = ''): ValkeyGlideCluster|array|int|false|null;

    /** @see ValkeyGlide::jsonDebugFields */
    public function jsonDebugFields(string $key, string $path = ''): ValkeyGlideCluster|array|int|false|null;

    /** @see ValkeyGlide::jsonArrAppend */
    public function jsonArrAppend(string $key, string $path, string ...$values): ValkeyGlideCluster|array|int|false;

    /** @see ValkeyGlide::jsonArrInsert */
    public function jsonArrInsert(string $key, string $path, int $index, string ...$values): ValkeyGlideCluster|array|int|false;

    /** @see ValkeyGlide::jsonArrIndex */
    public function jsonArrIndex(string $key, string $path, string $scalar, int $start = 0, int $end = 0): ValkeyGlideCluster|array|int|false;

    /** @see ValkeyGlide::jsonArrPop */
    public function jsonArrPop(string $key, string $path = '', int $index = -1): ValkeyGlideCluster|array|string|false|null;

    /** @see ValkeyGlide::jsonArrTrim */
    public function jsonArrTrim(string $key, string $path, int $start, int $end): ValkeyGlideCluster|array|int|false;

    /** @see ValkeyGlide::jsonArrLen */
    public function jsonArrLen(string $key, string $path = ''): ValkeyGlideCluster|array|int|false|null;

    /**
     * @see ValkeyGlide::ftCreate
     */
    public function ftCreate(\ValkeyGlide\Search\FtCreateBuilder $builder): ValkeyGlideCluster|string|false;

    /**
     * @see ValkeyGlide::ftDropIndex
     */
    public function ftDropIndex(string $index): ValkeyGlideCluster|string|false;

    /**
     * @see ValkeyGlide::ftList
     */
    public function ftList(): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::ftSearch
     */
    public function ftSearch(\ValkeyGlide\Search\FtSearchBuilder $builder): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::ftAggregate
     */
    public function ftAggregate(\ValkeyGlide\Search\FtAggregateBuilder $builder): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::ftInfo
     */
    public function ftInfo(string $index, ?array $options = null): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::ftAliasAdd
     *
     * ftAliasAdd() is deprecated. See https://github.com/valkey-io/valkey-glide-php/issues/512
     *
     * TODO(#512): remove ftAliasAdd().
     */
    public function ftAliasAdd(string $alias, string $index): ValkeyGlideCluster|string|false;

    /**
     * @see ValkeyGlide::ftAliasDel
     *
     * ftAliasDel() is deprecated. See https://github.com/valkey-io/valkey-glide-php/issues/512
     *
     * TODO(#512): remove ftAliasDel().
     */
    public function ftAliasDel(string $alias): ValkeyGlideCluster|string|false;

    /**
     * @see ValkeyGlide::ftAliasUpdate
     *
     * ftAliasUpdate() is deprecated. See https://github.com/valkey-io/valkey-glide-php/issues/512
     *
     * TODO(#512): remove ftAliasUpdate().
     */
    public function ftAliasUpdate(string $alias, string $index): ValkeyGlideCluster|string|false;

    /**
     * @see ValkeyGlide::ftAliasList
     *
     * ftAliasList() is deprecated. See https://github.com/valkey-io/valkey-glide-php/issues/512
     *
     * TODO(#512): remove ftAliasList().
     */
    public function ftAliasList(): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::ftHybrid
     */
    public function ftHybrid(\ValkeyGlide\Search\FtHybridBuilder $builder): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::ftCursorRead
     */
    public function ftCursorRead(string $index, int $cursorId, ?int $count = null): ValkeyGlideCluster|array|false;

    /**
     * @see ValkeyGlide::ftCursorDel
     */
    public function ftCursorDel(string $index, int $cursorId): ValkeyGlideCluster|bool;
}
