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

class ValkeyGlide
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
     *
     * @var int
     * @cvalue VALKEY_GLIDE_NOT_FOUND
     *
     */
    public const VALKEY_GLIDE_NOT_FOUND = UNKNOWN;

    /**
     *
     * @var int
     * @cvalue VALKEY_GLIDE_STRING
     *
     */
    public const VALKEY_GLIDE_STRING = UNKNOWN;

    /**
     *
     * @var int
     * @cvalue VALKEY_GLIDE_SET
     *
     */
    public const VALKEY_GLIDE_SET = UNKNOWN;

    /**
     *
     * @var int
     * @cvalue VALKEY_GLIDE_LIST
     *
     */
    public const VALKEY_GLIDE_LIST = UNKNOWN;

    /**
     *
     * @var int
     * @cvalue VALKEY_GLIDE_ZSET
     *
     */
    public const VALKEY_GLIDE_ZSET = UNKNOWN;

    /**
     *
     * @var int
     * @cvalue VALKEY_GLIDE_HASH
     *
     */
    public const VALKEY_GLIDE_HASH = UNKNOWN;

    /**
     *
     * @var int
     * @cvalue VALKEY_GLIDE_STREAM
     *
     */
    public const VALKEY_GLIDE_STREAM = UNKNOWN;

          /**
           *  @var int
           * Always get from primary, in order to get the freshest data.
           */
    public const  READ_FROM_PRIMARY = 0;

          /**
           *  @var int
           * Spread the requests between all replicas in a round robin manner.
           * If no replica is available, route the requests to the primary.
           */
    public const  READ_FROM_PREFER_REPLICA = 1;

          /**
           *  @var int
           * Spread the read requests between replicas in the same client's AZ (Availability zone)
           * in a round robin manner, falling back to other replicas or the primary if needed.
           */
    public const  READ_FROM_AZ_AFFINITY = 2;

          /**
           *  @var int
           * Spread the read requests among nodes within the client's Availability Zone (AZ)
           * in a round robin manner, prioritizing local replicas, then the local primary,
           * and falling back to any replica or the primary if needed.
           */
    public const  READ_FROM_AZ_AFFINITY_REPLICAS_AND_PRIMARY = 3;

          /**
           *  @var int
           * Spread the read requests equally among all nodes (primary and replicas) within the
           * client's Availability Zone (AZ) in a round robin manner, falling back to a round robin
           * across all nodes if no node in the client's AZ is available.
           *
           * Requires `client_az` to be set on the client configuration. Connecting with this
           * strategy and a missing or whitespace-only `client_az` throws a ValkeyGlideException.
           */
    public const  READ_FROM_AZ_AFFINITY_ALL_NODES = 4;

          /**
           *  @var int
           * Default node discovery mode. Verifies node roles via INFO REPLICATION and uses
           * only the provided addresses.
           */
    public const  NODE_DISCOVERY_MODE_STANDARD = 0;

          /**
           *  @var int
           * Skips role detection entirely. Trusts the provided addresses as-is; the first
           * address is treated as the primary. Use when connecting through a proxy (e.g. Envoy,
           * HAProxy) that does not support INFO, or when the topology is known and static.
           * Note: Do not set client_name when using this mode with a proxy.
           */
    public const  NODE_DISCOVERY_MODE_STATIC = 1;

          /**
           *  @var int
           * Auto-discovers the full topology (primary + all replicas) from any single starting
           * node (primary or replica). Provide any single node address and the client will find
           * and connect to all other nodes.
           */
    public const  NODE_DISCOVERY_MODE_DISCOVER_ALL = 2;

    /**
     * @var string
     * COPY command option key for replacing existing destination key
     */
    public const COPY_REPLACE = 'REPLACE';

    /**
     * @var string
     * COPY command option key for specifying destination database
     */
    public const COPY_DB = 'DB';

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
     * @var string
     * IAM config key for a custom credential provider: a callable returning
     * ['accessKeyId' => string, 'secretAccessKey' => string,
     *  'sessionToken' => ?string, 'expiresAt' => ?int (Unix epoch milliseconds, null for no
     *  expiry)].
     * Without it the default AWS credential chain is used.
     */
    public const IAM_CONFIG_CREDENTIAL_PROVIDER = 'credentialProvider';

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
     *
     * @var string
     *
     */
    public const BEFORE = "before";

    /**
     *
     * @var string
     *
     */
    public const AFTER = "after";

    /**
     *
     * @var string
     *
     */
    public const LEFT = "left";

    /**
     *
     * @var string
     *
     */
    public const RIGHT = "right";

    /**
     *
     * @var int
     * @cvalue MULTI
     *
     */
    public const MULTI = UNKNOWN;

    /**
     *
     * @var int
     * @cvalue PIPELINE
     *
     */
    public const PIPELINE = UNKNOWN;

    /**
     * Register PHPRedis compatibility aliases.
     *
     * Creates class aliases to make Valkey GLIDE compatible with PHPRedis:
     * - Redis -> ValkeyGlide
     * - RedisCluster -> ValkeyGlideCluster
     * - RedisException -> ValkeyGlideException
     *
     * @return bool True on success, false if aliases already exist
     *
     * @example
     * ValkeyGlide::registerPHPRedisAliases();
     * $redis = new Redis(); // Now works!
     */
    public static function registerPHPRedisAliases(): bool
    {
    }

    /**
     * Create a new ValkeyGlide instance.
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
     * Runtime option: return a Lua nil (or false) from eval(), evalsha(), eval_ro(),
     * evalsha_ro() and a nil inside a table returned by fcall() and fcall_ro() as
     * false, as PHPRedis does (GLIDE-only, off by default; setOption() takes a bool).
     * Off, they return null and raise E_DEPRECATED when a result holds a nil; false
     * becomes the default in 2.0. ValkeyGlideCluster has no such option and keeps
     * null, as PHPRedis RedisCluster does.
     *
     * @var int
     * @cvalue VALKEY_GLIDE_OPT_SCRIPT_NIL_AS_FALSE
     */
    public const OPT_SCRIPT_NIL_AS_FALSE = UNKNOWN;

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
     * OPT_SCAN value (GLIDE only, not in PHPRedis): scan(), sScan(), hScan()
     * and zScan() return false for the finished "0" iterator and leave it
     * unchanged, as PHPRedis does, so a loop that stops on false ends after
     * the last page. Pass null to start a new scan.
     *
     * TODO(#572): in 2.0 this is the only behaviour and the constant is removed.
     *
     * @var int
     * @cvalue VALKEY_GLIDE_SCAN_FINISHED_FALSE
     *
     */
    public const SCAN_FINISHED_FALSE = UNKNOWN;

    /**
     * OPT_SCAN value (GLIDE only, the default): a finished "0" iterator starts
     * a new scan and raises E_DEPRECATED. Its value is 8, so it is not one of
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
     * Create a new ValkeyGlide instance with the provided configuration.
     *
     * The constructor creates an unconnected client instance.
     * Use the connect() method to establish a connection to the Valkey server.
     *
     * @example
     * $client = new ValkeyGlide();
     * $client->connect(addresses: [['host' => 'localhost', 'port' => 6379]]);
     */
    public function __construct()
    {
    }

    /**
     * Establishes connection to a Valkey server.
     *
     * All parameters are optional and nullable. Use named parameters to specify only what you need.
     *
     * @param string|null $host Hostname
     * @param int|null $port Port number (default: 6379, used with $host)
     * @param float|null $timeout Request timeout in seconds, in place of $request_timeout
     *                           (PHPRedis-style; unlike PHPRedis, not the connection timeout)
     * @param string|null $persistent_id Keep the client open after the request ends and reuse it
     *                                   in later requests of the same worker process (e.g.
     *                                   PHP-FPM) that use the same ID and configuration. See
     *                                   "Persistent Clients" in the README for when a kept
     *                                   client is reused or closed. An empty string is ignored,
     *                                   as in PHPRedis (use pconnect() for a persistent client
     *                                   without an ID).
     * @param int|null $retry_interval Retry interval in milliseconds (not implemented)
     * @param float|null $read_timeout Read timeout in seconds (not implemented)
     * @param array|null $addresses Server addresses array: [['host' => 'x', 'port' => y], ...] (ValkeyGlide-style)
     * @param bool|null $use_tls Enable TLS/SSL (default: false)
     * @param array|null $credentials Authentication: ['username' => 'x', 'password' => 'y'] or IAM config:
     *                                ['username' => 'x', 'iamConfig' => ['clusterName' => ..., 'region' => ...,
     *                                'service' => ..., 'refreshIntervalSeconds' => ..., 'credentialProvider' => ...]].
     *                                The optional credentialProvider is a callable returning
     *                                ['accessKeyId' => string, 'secretAccessKey' => string,
     *                                'sessionToken' => ?string, 'expiresAt' => ?int (Unix epoch ms)]
     *                                instead of the default AWS credential chain. It is called on connect,
     *                                before a command once half the refresh interval has passed (or the
     *                                credentials expire within one interval), while subscribe(),
     *                                psubscribe() or ssubscribe() waits for messages, and by
     *                                refreshIamToken(). It is not called while the script is otherwise
     *                                idle: the core then signs new tokens with the last credentials until
     *                                they expire. Each renewal also signs a new token at once, so a
     *                                reconnect after the script resumes uses the new credentials. Inside
     *                                the provider, multi(), pipeline() and setOption(OPT_SLAVE_FAILOVER)
     *                                are refused. A client with a credential
     *                                provider is never persistent and cannot use address_resolver.
     * @param int|null $read_from Read strategy: READ_FROM_PRIMARY, READ_FROM_PREFER_REPLICA, etc. (default: READ_FROM_PRIMARY)
     * @param int|null $request_timeout Request timeout in milliseconds
     * @param array|null $reconnect_strategy Reconnection configuration
     * @param int|null $database_id Database number (0-15 for standalone)
     * @param string|null $client_name Client identifier for debugging
     * @param string|null $client_az Availability zone for routing
     * @param array|null $advanced_config Advanced TLS/connection settings.
     *                                    TLS options under the 'tls_config' key:
     *                                    ['tls_config' => [
     *                                        'root_certs' => string,        // PEM CA certificate(s)
     *                                        'use_insecure_tls' => bool,    // Skip certificate verification
     *                                        // Byte-based mTLS (static): inline PEM bytes.
     *                                        'client_cert' => string,       // PEM client certificate bytes
     *                                        'client_key' => string,        // PEM client private key bytes
     *                                        // Path-based mTLS (with automatic reload): file paths read by the core.
     *                                        'client_cert_path' => string,  // Path to PEM client certificate file
     *                                        'client_key_path' => string,   // Path to PEM client private key file
     *                                        'cert_reload_interval_seconds' => int, // Optional reload cadence (path-based only)
     *                                    ]]
     *                                    For mutual TLS (mTLS), provide EITHER byte-based (client_cert + client_key)
     *                                    OR path-based (client_cert_path + client_key_path) credentials — the two
     *                                    modes are mutually exclusive, and each requires both of its fields.
     *                                    Path-based mTLS lets the core read and periodically reload the files so a
     *                                    rotated certificate is adopted on the next reconnect; 'cert_reload_interval_seconds'
     *                                    overrides the reload cadence and is only valid with path-based mTLS.
     *                                    mTLS is only supported via this 'tls_config' path; client certificates
     *                                    provided through the $context stream context are not used.
     * @param bool|null $lazy_connect Defer connection until first command (default: false)
     * @param resource|array|null $context Stream context resource or array for TLS configuration.
     *                                     Supports 'verify_peer' and 'cafile' SSL options. Note: mutual TLS
     *                                     (client certificate/key) is not supported here; use $advanced_config's
     *                                     'tls_config' instead.
     * @param array|null $compression Compression configuration array with the following keys:
     *                                   - 'enabled' (bool): Whether compression is enabled (default: false).
     *                                   - 'backend' (int): COMPRESSION_BACKEND_ZSTD or COMPRESSION_BACKEND_LZ4 (default: ZSTD).
     *                                   - 'compression_level' (int, optional): Backend compression level (default: the backend default).
     *                                   - 'min_compression_size' (int): Minimum value size in bytes to compress (default: 64, minimum: 6).
     *                                   - 'max_decompressed_size' (int, optional): Maximum decompressed size in bytes (default: 512 MB).
     *                                   Example: ['enabled' => true, 'backend' => COMPRESSION_BACKEND_ZSTD, 'compression_level' => 3, 'min_compression_size' => 64]
     * @param array|null $client_side_cache Client-side cache configuration array from ClientSideCache::toArray():
     *                                      ['cache_id' => string, 'max_cache_kb' => int, 'entry_ttl_ms' => int,
     *                                       'eviction_policy' => ?int, 'enable_metrics' => bool,
     *                                       'server_assisted' => bool]
     * @param callable|null $address_resolver Custom address resolver callback:
     *                                        fn(string $host, int $port): array returning
     *                                        ['host' => string, 'port' => int]. It is only called
     *                                        on the PHP thread, while connecting.
     * @param array|null $circuit_breaker Circuit breaker configuration:
     *                                    ['window_size_ms' => int, 'failure_rate_threshold' => float,
     *                                     'min_errors' => int, 'open_timeout_ms' => int,
     *                                     'count_timeouts' => bool, 'consecutive_successes' => int]
     * @param int|null $node_discovery_mode Standalone node discovery strategy (standalone only):
     *                                      NODE_DISCOVERY_MODE_STANDARD (default),
     *                                      NODE_DISCOVERY_MODE_STATIC, or
     *                                      NODE_DISCOVERY_MODE_DISCOVER_ALL
     * @param string|null $lib_name Override the library name sent via CLIENT SETINFO LIB-NAME (default: "GlidePHP").
     *      An empty string (or null) is treated as UNSET, yielding the default. A non-empty value
     *      must contain only printable ASCII, excluding space, '(' and ')' (^[\x21-\x27\x2A-\x7E]+$).
     *      Parentheses are reserved: the binding itself adds the single "(tag)" pair when composing
     *      "<lib_name>(<client_info_tag>)". Use client_info_tag to get a parenthesised suffix.
     * @param string|null $client_info_tag Tag appended to the resolved library name as "<resolved-lib-name>(tag)"
     *      for framework attribution (e.g. "GlidePHP(tag)" by default, or "<lib_name>(tag)" when lib_name is set).
     *      An empty string (or null) is treated as UNSET, so no "(tag)" suffix is added. A non-empty value
     *      must contain only printable ASCII, excluding space, '(' and ')' (^[\x21-\x27\x2A-\x7E]+$).
     * @param bool|null $search_coordinator Has no effect on a standalone client (default: false). See
     *      ValkeyGlideCluster::__construct().
     * @return bool True on successful connection, false on failure
     *
     * @throws ValkeyGlideException If conflicting parameters are specified or connection fails
     *
     * @see https://github.com/valkey-io/valkey-glide/blob/main/glide-core/src/request_type.rs compression_behavior()
     * @see https://github.com/valkey-io/valkey-glide/blob/main/glide-core/src/request_type.rs compression_incompatibility_reason()
     *
     * @example Connect with parameters
     * $client = new ValkeyGlide();
     * $client->connect(addresses: [['host' => 'localhost', 'port' => 6379]], use_tls: true);
     *
     * @example Default connection
     * $client = new ValkeyGlide();
     * $client->connect();  // Connects to localhost:6379
     */
    public function connect(
        ?string $host = null,
        ?int $port = null,
        ?float $timeout = null,
        ?string $persistent_id = null,
        ?int $retry_interval = null,
        ?float $read_timeout = null,
        ?array $addresses = null,
        ?bool $use_tls = null,
        ?array $credentials = null,
        ?int $read_from = null,
        ?int $request_timeout = null,
        ?array $reconnect_strategy = null,
        ?int $database_id = null,
        ?string $client_name = null,
        ?string $client_az = null,
        ?array $advanced_config = null,
        ?bool $lazy_connect = null,
        resource|array|null $context = null,
        ?array $compression = null,
        ?array $client_side_cache = null,
        ?callable $address_resolver = null,
        ?array $circuit_breaker = null,
        ?int $node_discovery_mode = null,
        ?string $lib_name = null,
        ?string $client_info_tag = null,
        ?bool $search_coordinator = null,
    ): bool;

    /**
     * Connect with a persistent client: same as connect(), but the client is
     * kept open after the request and reused by later requests in this worker
     * process that use the same persistent_id (default: none) and
     * configuration. The client is not kept when valkey_glide.max_persistent_clients
     * is 0. See "Persistent Clients" in the README.
     *
     * The parameters, return value and exceptions are identical to connect(),
     * except that an empty persistent_id is not ignored: it is the same as none.
     *
     * @see ValkeyGlide::connect
     */
    public function pconnect(
        ?string $host = null,
        ?int $port = null,
        ?float $timeout = null,
        ?string $persistent_id = null,
        ?int $retry_interval = null,
        ?float $read_timeout = null,
        ?array $addresses = null,
        ?bool $use_tls = null,
        ?array $credentials = null,
        ?int $read_from = null,
        ?int $request_timeout = null,
        ?array $reconnect_strategy = null,
        ?int $database_id = null,
        ?string $client_name = null,
        ?string $client_az = null,
        ?array $advanced_config = null,
        ?bool $lazy_connect = null,
        resource|array|null $context = null,
        ?array $compression = null,
        ?array $client_side_cache = null,
        ?callable $address_resolver = null,
        ?array $circuit_breaker = null,
        ?int $node_discovery_mode = null,
        ?string $lib_name = null,
        ?string $client_info_tag = null,
        ?bool $search_coordinator = null,
    ): bool;

    public function __destruct();

    /**
     * Set a client option.
     *
     * @param int $option The option to set (e.g., ValkeyGlide::OPT_REPLY_LITERAL)
     * @param mixed $value The value to set for the option
     * @return bool True on success, false on failure
     */
    public function setOption(int $option, mixed $value): bool;

    /**
     * Get a client option value.
     *
     * @param int $option The option to get (e.g., ValkeyGlide::OPT_REPLY_LITERAL)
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
     * Get the last error message returned by the server, if any.
     *
     * The message is recorded when a command fails and returns false; it is
     * overwritten by subsequent errors and is not cleared by successful
     * commands. Use clearLastError() to reset it.
     *
     * @return string|null The last error message, or NULL if there is no error
     */
    public function getLastError(): ?string;

    /**
     * Clear the last error message, if any.
     *
     * @return bool Always true
     */
    public function clearLastError(): bool;

    /**
     * Append data to a ValkeyGlide STRING key.
     *
     * Not supported when compression is enabled.
     *
     * @param string $key   The key in question
     * @param mixed $value  The data to append to the key.
     *
     * @return ValkeyGlide|int|false The new string length of the key or false on failure.
     *
     * @see https://valkey.io/commands/append
     * @see https://glide.valkey.io/concepts/client-features/compression/
     *
     * @example
     * $valkey_glide->set('foo', 'hello);
     * $valkey_glide->append('foo', 'world');
     */
    public function append(string $key, mixed $value): ValkeyGlide|int|false;

    /**
     * Count the number of set bits in a ValkeyGlide string.
     *
     * Not supported when compression is enabled.
     *
     * @see https://valkey.io/commands/bitcount/
     * @see https://glide.valkey.io/concepts/client-features/compression/
     *
     * @param string $key     The key in question (must be a string key)
     * @param int    $start   The index where ValkeyGlide should start counting.  If omitted it
     *                        defaults to zero, which means the start of the string.
     * @param int    $end     The index where ValkeyGlide should stop counting.  If omitted it
     *                        defaults to -1, meaning the very end of the string.
     *
     * @param bool   $bybit   Whether or not ValkeyGlide should treat $start and $end as bit
     *                        positions, rather than bytes.
     *
     * @return ValkeyGlide|int|false The number of bits set in the requested range.
     *
     */
    public function bitcount(string $key, int $start = 0, int $end = -1, bool $bybit = false): ValkeyGlide|int|false;

    /**
     * Perform a bitwise operation between one or more string keys and store the result.
     *
     * Not supported when compression is enabled.
     *
     * @see https://valkey.io/commands/bitop/
     * @see https://glide.valkey.io/concepts/client-features/compression/
     *
     * @param string $operation   The operation to perform: AND, OR, XOR or NOT.
     * @param string $deskey      The key in which to store the result.
     * @param string $srckey      The first source key.
     * @param string $other_keys  Additional source keys passed in a variadic fashion.
     *
     * @return ValkeyGlide|int|false The size of the string stored in the destination key, or false on failure.
     *
     * @example $valkey_glide->bitop('AND', 'dest', 'key1', 'key2');
     */
    public function bitop(string $operation, string $deskey, string $srckey, string ...$other_keys): ValkeyGlide|int|false;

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
     *
     * @return ValkeyGlide|int|false The position of the first set or unset bit.
     **/
    public function bitpos(string $key, bool $bit, int $start = 0, int $end = -1, bool $bybit = false): ValkeyGlide|int|false;

    /**
     * Pop an element off the beginning of a ValkeyGlide list or lists, potentially blocking up to a specified
     * timeout.  This method may be called in two distinct ways, of which examples are provided below.
     *
     * @see https://valkey.io/commands/blpop/
     *
     * @param string|array     $key_or_keys    This can either be a string key or an array of one or more
     *                                         keys.
     * @param string|float|int $timeout_or_key If the previous argument was a string key, this can either
     *                                         be an additional key, or the timeout you wish to send to
     *                                         the command.
     *
     * @return ValkeyGlide|array|null|false Can return various things depending on command and data in ValkeyGlide.
     *
     * @example
     * $valkey_glide->blPop('list1', 'list2', 'list3', 1.5);
     * $relay->blPop(['list1', 'list2', 'list3'], 1.5);
     */
    public function blPop(string|array $key_or_keys, string|float|int $timeout_or_key, mixed ...$extra_args): ValkeyGlide|array|null|false;

    /**
     * Pop an element off of the end of a ValkeyGlide list or lists, potentially blocking up to a specified timeout.
     * The calling convention is identical to ValkeyGlide::blPop() so see that documentation for more details.
     *
     * @see https://valkey.io/commands/brpop/
     * @see ValkeyGlide::blPop()
     *
     */
    public function brPop(string|array $key_or_keys, string|float|int $timeout_or_key, mixed ...$extra_args): ValkeyGlide|array|null|false;

    /**
     * POP the maximum scoring element off of one or more sorted sets, blocking up to a specified
     * timeout if no elements are available.
     *
     * Following are examples of the two main ways to call this method.
     *
     * **NOTE**:  We recommend calling this function with an array and a timeout as the other strategy
     *            may be deprecated in future versions of PhpValkeyGlide
     *
     * @see https://valkey.io/commands/bzpopmax
     *
     * @param string|array $key_or_keys    Either a string key or an array of one or more keys.
     * @param string|int  $timeout_or_key  If the previous argument was an array, this argument
     *                                     must be a timeout value.  Otherwise it could also be
     *                                     another key.
     * @param mixed       $extra_args      Can consist of additional keys, until the last argument
     *                                     which needs to be a timeout.
     *
     * @return ValkeyGlide|array|false The popped elements.
     *
     * @example
     * $valkey_glide->bzPopMax('key1', 'key2', 'key3', 1.5);
     * $valkey_glide->bzPopMax(['key1', 'key2', 'key3'], 1.5);
     */
    public function bzPopMax(string|array $key, string|int $timeout_or_key, mixed ...$extra_args): ValkeyGlide|array|false;

    /**
     * POP the minimum scoring element off of one or more sorted sets, blocking up to a specified timeout
     * if no elements are available
     *
     * This command is identical in semantics to bzPopMax so please see that method for more information.
     *
     * @see https://valkey.io/commands/bzpopmin
     * @see ValkeyGlide::bzPopMax()
     *
     */
    public function bzPopMin(string|array $key, string|int $timeout_or_key, mixed ...$extra_args): ValkeyGlide|array|false;

    /**
     * POP one or more elements from one or more sorted sets, blocking up to a specified amount of time
     * when no elements are available.
     *
     * @param float  $timeout How long to block if there are no element available
     * @param array  $keys    The sorted sets to pop from
     * @param string $from    The string 'MIN' or 'MAX' (case insensitive) telling ValkeyGlide whether you wish to
     *                        pop the lowest or highest scoring members from the set(s).
     * @param int    $count   Pop up to how many elements.
     *
     * @return ValkeyGlide|array|null|false This function will return an array of popped elements, or false
     *                                depending on whether any elements could be popped within the
     *                                specified timeout.
     *
     */
    public function bzmpop(float $timeout, array $keys, string $from, int $count = 1): ValkeyGlide|array|null|false;

    /**
     * POP one or more of the highest or lowest scoring elements from one or more sorted sets.
     *
     * @see https://valkey.io/commands/zmpop
     *
     * @param array  $keys  One or more sorted sets
     * @param string $from  The string 'MIN' or 'MAX' (case insensitive) telling ValkeyGlide whether you want to
     *                      pop the lowest or highest scoring elements.
     * @param int    $count Pop up to how many elements at once.
     *
     * @return ValkeyGlide|array|null|false An array of popped elements or false if none could be popped.
     */
    public function zmpop(array $keys, string $from, int $count = 1): ValkeyGlide|array|null|false;

    /**
     * Pop one or more elements from one or more ValkeyGlide LISTs, blocking up to a specified timeout when
     * no elements are available.
     *
     * @see https://valkey.io/commands/blmpop
     *
     * @param float  $timeout The number of seconds ValkeyGlide will block when no elements are available.
     * @param array  $keys    One or more ValkeyGlide LISTs to pop from.
     * @param string $from    The string 'LEFT' or 'RIGHT' (case insensitive), telling ValkeyGlide whether
     *                        to pop elements from the beginning or end of the LISTs.
     * @param int    $count   Pop up to how many elements at once.
     *
     * @return ValkeyGlide|array|null|false One or more elements popped from the list(s) or false if all LISTs
     *                                were empty.
     */
    public function blmpop(float $timeout, array $keys, string $from, int $count = 1): ValkeyGlide|array|null|false;

    /**
     * Pop one or more elements off of one or more ValkeyGlide LISTs.
     *
     * @see https://valkey.io/commands/lmpop
     *
     * @param array  $keys  An array with one or more ValkeyGlide LIST key names.
     * @param string $from  The string 'LEFT' or 'RIGHT' (case insensitive), telling ValkeyGlide whether to pop\
     *                      elements from the beginning or end of the LISTs.
     * @param int    $count The maximum number of elements to pop at once.
     *
     * @return ValkeyGlide|array|null|false One or more elements popped from the LIST(s) or false if all the LISTs
     *                                were empty.
     *
     */
    public function lmpop(array $keys, string $from, int $count = 1): ValkeyGlide|array|null|false;

    public function client(string $opt, mixed ...$args): mixed;

    public function close(): bool;

    /**
     * Get compression and connection statistics for this client.
     *
     * Returns runtime metrics about compression effectiveness and client connections.
     * Statistics are global across all clients in the process.
     *
     * @return array Associative array with the following keys:
     *   - total_connections: Total number of connections opened to Valkey
     *   - total_clients: Total number of GLIDE clients created
     *   - total_values_compressed: Count of values successfully compressed
     *   - total_values_decompressed: Count of values successfully decompressed
     *   - total_original_bytes: Total bytes of original data before compression
     *   - total_bytes_compressed: Total bytes after compression
     *   - total_bytes_decompressed: Total bytes after decompression
     *   - compression_skipped_count: Number of times compression was skipped (value too small)
     *
     *   Persistent-client counters, for this process only (this thread in a ZTS build). A forked
     *   child starts with its parent's values, and its persistent_clients_kept includes inherited
     *   clients it cannot use until they are replaced or evicted. All but persistent_clients_kept
     *   only increase:
     *   - persistent_clients_kept: Persistent clients currently kept (idle or in use)
     *   - persistent_clients_created: New clients kept as persistent clients
     *   - persistent_clients_reused: Times a kept client was reused instead of connecting
     *   - persistent_clients_busy: Times a kept client was busy (in use by another object), so a
     *     client that is not kept was used instead
     *   - persistent_clients_not_kept: New clients not kept because valkey_glide.max_persistent_clients
     *     was reached and every kept client was in use
     *   - persistent_clients_evicted: Idle clients closed to make room at valkey_glide.max_persistent_clients
     *   - persistent_clients_closed: Kept clients closed by close()
     *   - persistent_clients_discarded_state: Kept clients closed at the end of a request that changed
     *     connection state (reset(), subscribe(), raw SELECT or AUTH, ...)
     *   - persistent_clients_discarded_restore: Kept clients closed because UNWATCH or selecting the
     *     configured database again failed at the end of a request
     *   - persistent_clients_discarded_fork: Kept clients dropped (replaced, or removed at the limit)
     *     because they were inherited through fork()
     *
     * @example
     * $stats = $client->getStatistics();
     * echo "Compression ratio: " . ($stats['total_original_bytes'] / $stats['total_bytes_compressed']) . ":1\n";
     * echo "Space saved: " . ($stats['total_original_bytes'] - $stats['total_bytes_compressed']) . " bytes\n";
     */
    public function getStatistics(): array;

    /**
     * Get the cache hit rate (hits / total requests).
     *
     * @return float The cache hit rate as a float between 0.0 and 1.0.
     * @throws ValkeyGlideException If client-side caching is not enabled or metrics tracking is disabled.
     */
    public function getCacheHitRate(): float;

    /**
     * Get the cache miss rate (misses / total requests).
     *
     * @return float The cache miss rate as a float between 0.0 and 1.0.
     * @throws ValkeyGlideException If client-side caching is not enabled or metrics tracking is disabled.
     */
    public function getCacheMissRate(): float;

    /**
     * Get the current number of entries in the client-side cache.
     *
     * @return int The number of entries in the cache.
     * @throws ValkeyGlideException If client-side caching is not enabled.
     */
    public function getCacheEntryCount(): int;

    /**
     * Get the total number of entries evicted from the client-side cache due to memory constraints.
     *
     * @return int The number of evictions.
     * @throws ValkeyGlideException If client-side caching is not enabled or metrics tracking is disabled.
     */
    public function getCacheEvictions(): int;

    /**
     * Get the total number of entries removed from the client-side cache due to TTL expiration.
     *
     * @return int The number of expirations.
     * @throws ValkeyGlideException If client-side caching is not enabled or metrics tracking is disabled.
     */
    public function getCacheExpirations(): int;

    /**
     * Get the total number of cache lookups (hits + misses).
     *
     * @return int The total number of lookups.
     * @throws ValkeyGlideException If client-side caching is not enabled or metrics tracking is disabled.
     */
    public function getCacheTotalLookups(): int;

    /**
     * Set the OpenTelemetry sample percentage at runtime.
     *
     * @param int $percentage The sample percentage (0-100)
     * @throws Exception if OpenTelemetry is not initialized or percentage is invalid
     */
    public static function setOtelSamplePercentage(int $percentage): void;

    /**
     * Get the current OpenTelemetry sample percentage.
     *
     * @return int|null The sample percentage (0-100), or null if not initialized
     */
    public static function getOtelSamplePercentage(): ?int;

    /**
     * Update the connection password.
     *
     * @param string $password The new password to set
     * @param bool $immediateAuth If true, re-authenticate immediately after updating password
     * @return string Returns "OK" on success
     * @throws Exception if the operation fails or IAM authentication is enabled
     */
    public function updateConnectionPassword(string $password, bool $immediateAuth = false): string;

    /**
     * Clear the connection password.
     *
     * @param bool $immediateAuth If true, re-authenticate immediately after clearing password
     * @return string Returns "OK" on success
     * @throws Exception if the operation fails or IAM authentication is enabled
     */
    public function clearConnectionPassword(bool $immediateAuth = false): string;

    /**
     * Manually refresh the IAM authentication token.
     *
     * This method triggers an immediate refresh of the IAM authentication token.
     * It is only available when the client was created with IAM authentication enabled.
     * With a custom credential provider, the provider is called first and the new
     * token is signed with the credentials it returns; a provider failure throws.
     *
     * @return string Returns "OK" on success
     * @throws Exception if IAM authentication is not enabled or the operation fails
     *
     * @example
     * $client = new ValkeyGlide();
     * $client->connect(
     *     addresses: [['host' => 'localhost', 'port' => 6379]],
     *     credentials: [
     *         'username' => 'default',
     *         'iamConfig' => [
     *             'clusterName' => 'my-cluster',
     *             'region' => 'us-east-1',
     *             'service' => ValkeyGlide::IAM_SERVICE_ELASTICACHE,
     *             'refreshIntervalSeconds' => 300
     *         ]
     *     ]
     * );
     * $client->refreshIamToken();
     */
    public function refreshIamToken(): string;

    /**
     *  Execute the ValkeyGlide CONFIG command in a variety of ways.
     *
     *  What the command does in particular depends on the `$operation` qualifier.
     *  Operations that PhpValkeyGlide supports are: RESETSTAT, REWRITE, GET, and SET.
     *
     * @param string $operation The CONFIG operation to execute (e.g. GET, SET, REWRITE).
     * @param array|string|null $key_or_settings One or more keys or values.
     * @param mixed $value The value if this is a `CONFIG SET` operation. Scalars are accepted
     *                     and converted to strings.
     * @see https://valkey.io/commands/config
     *
     * @example
     * $valkey_glide->config('GET', 'timeout');
     * $valkey_glide->config('GET', ['timeout', 'databases']);
     * $valkey_glide->config('SET', 'timeout', 30);
     * $valkey_glide->config('SET', ['timeout' => 30, 'loglevel' => 'warning']);
     */
    public function config(string $operation, array|string|null $key_or_settings = null, mixed $value = null): mixed;

    /**
     * Make a copy of a key.
     *
     * $valkey_glide = new ValkeyGlide(['host' => 'localhost']);
     *
     * @param string $src     The key to copy
     * @param string $dst     The name of the new key created from the source key.
     * @param array  $options An array with modifiers on how COPY should operate.
     *                        <code>
     *                        $options = [
     *                            ValkeyGlide::COPY_REPLACE => true|false # Whether to replace an existing key.
     *                            ValkeyGlide::COPY_DB => int             # Copy key to specific database.
     *                        ];
     *                        // Or using string keys:
     *                        $options = [
     *                            'REPLACE' => true|false # Whether to replace an existing key.
     *                            'DB' => int             # Copy key to specific database.
     *                        ];
     *                        </code>
     *
     * @return ValkeyGlide|bool True if the copy was completed and false if not.
     *
     * @see https://valkey.io/commands/copy
     *
     * @example
     * $valkey_glide->pipeline()
     *       ->select(1)
     *       ->del('newkey')
     *       ->select(0)
     *       ->del('newkey')
     *       ->mset(['source1' => 'value1', 'exists' => 'old_value'])
     *       ->exec();
     *
     * var_dump($valkey_glide->copy('source1', 'newkey'));
     * var_dump($valkey_glide->copy('source1', 'newkey', [ValkeyGlide::COPY_DB => 1]));
     * var_dump($valkey_glide->copy('source1', 'exists'));
     * var_dump($valkey_glide->copy('source1', 'exists', [ValkeyGlide::COPY_REPLACE => true]));
     */
    public function copy(string $src, string $dst, ?array $options = null): ValkeyGlide|bool;

    /**
     * Return the number of keys in the currently selected ValkeyGlide database.
     *
     * @see https://valkey.io/commands/dbsize
     *
     * @return ValkeyGlide|int The number of keys or false on failure.
     *
     * @example
     * $valkey_glide = new ValkeyGlide(['host' => 'localhost']);
     * $valkey_glide->flushdb();
     * $valkey_glide->set('foo', 'bar');
     * var_dump($valkey_glide->dbsize());
     * $valkey_glide->mset(['a' => 'a', 'b' => 'b', 'c' => 'c', 'd' => 'd']);
     * var_dump($valkey_glide->dbsize());
     */
    public function dbSize(): ValkeyGlide|int|false;

    /**
     * Decrement a ValkeyGlide integer by 1 or a provided value.
     *
     * Not supported when compression is enabled.
     *
     * @param string $key The key to decrement
     * @param int    $by  How much to decrement the key.  Note that if this value is
     *                    not sent or is set to `1`, PhpValkeyGlide will actually invoke
     *                    the 'DECR' command.  If it is any value other than `1`
     *                    PhpValkeyGlide will actually send the `DECRBY` command.
     *
     * @return ValkeyGlide|int|false The new value of the key or false on failure.
     *
     * @see https://valkey.io/commands/decr
     * @see https://valkey.io/commands/decrby
     * @see https://glide.valkey.io/concepts/client-features/compression/
     *
     * @example $valkey_glide->decr('counter');
     * @example $valkey_glide->decr('counter', 2);
     */
    public function decr(string $key, int $by = 1): ValkeyGlide|int|false;

    /**
     * Decrement a Valkey integer by a value
     *
     * Not supported when compression is enabled.
     *
     * @param string $key   The integer key to decrement.
     * @param int    $value How much to decrement the key.
     *
     * @return ValkeyGlide|int|false The new value of the key or false on failure.
     *
     * @see https://valkey.io/commands/decrby
     * @see https://glide.valkey.io/concepts/client-features/compression/
     *
     * @example $valkey_glide->decrby('counter', 1);
     * @example $valkey_glide->decrby('counter', 2);
     */
    public function decrBy(string $key, int $value): ValkeyGlide|int|false;

    /**
     * Delete one or more keys from ValkeyGlide.
     *
     * This method can be called in two distinct ways.  The first is to pass a single array
     * of keys to delete, and the second is to pass N arguments, all names of keys.  See
     * below for an example of both strategies.
     *
     * @param array|string $key_or_keys Either an array with one or more key names or a string with
     *                                  the name of a key.
     * @param string       $other_keys  One or more additional keys passed in a variadic fashion.
     *
     * @return ValkeyGlide|int|false The number of keys that were deleted
     *
     * @see https://valkey.io/commands/del
     *
     * @example $valkey_glide->del('key:0', 'key:1');
     * @example $valkey_glide->del(['key:2', 'key:3', 'key:4']);
     */
    public function del(array|string $key, string ...$other_keys): ValkeyGlide|int|false;

    /**
     * Deletes a string key if its value meets the given condition.
     *
     * Not supported when compression is enabled.
     *
     * @param string     $key     The key to delete.
     * @param array|null $options The required condition: `['IFEQ' => $value]` deletes the key
     *                            only if its value equals `$value`, `['IFNE' => $value]` only if
     *                            it differs. `$value` must be a string.
     *
     * @return ValkeyGlide|int|false 1 if the key was deleted, 0 if not, or false on failure.
     *
     * @since Valkey 9.2.0
     *
     * @see https://valkey.io/commands/delex/
     * @see https://glide.valkey.io/concepts/client-features/compression/
     *
     * @example $valkey_glide->delex('foo', ['IFEQ' => 'bar']);
     */
    public function delex(string $key, ?array $options = null): ValkeyGlide|int|false;

    /**
     * Deletes a string key if its value equals the given comparison value.
     *
     * Not supported when compression is enabled.
     *
     * @param string $key   The key to delete.
     * @param string $value The comparison value. The key is only deleted if its current value
     *                       matches exactly.
     *
     * @return ValkeyGlide|bool `true` if `key` was deleted, or `false` if `key` did not exist, its
     *                           value did not match `value`, or the command failed (e.g. compression
     *                           is enabled).
     *
     * @since Valkey 9.0
     *
     * @see https://valkey.io/commands/delifeq/
     * @see https://glide.valkey.io/concepts/client-features/compression/
     *
     * @example
     * $valkey_glide->set('foo', 'bar');
     * $valkey_glide->delIfEq('foo', 'bar'); // true, key is deleted
     */
    public function delIfEq(string $key, string $value): ValkeyGlide|bool;

    /**
     * Discard a transaction currently in progress.
     *
     * @return ValkeyGlide|bool  True if we could discard the transaction.
     *
     * @example
     * $valkey_glide->set('foo', 'bar');
     * $valkey_glide->discard();
     */
    public function discard(): ValkeyGlide|bool;

    /**
     * Dump ValkeyGlide' internal binary representation of a key.
     *
     * <code>
     * $valkey_glide->zRange('new-zset', 0, -1, true);
     * </code>
     *
     * @param string $key The key to dump.
     *
     * @return ValkeyGlide|string A binary string representing the key's value.
     *
     * @see https://valkey.io/commands/dump
     *
     * @example
     * $valkey_glide->zadd('zset', 0, 'zero', 1, 'one', 2, 'two');
     * $binary = $valkey_glide->dump('zset');
     * $valkey_glide->restore('new-zset', 0, $binary);
     */
    public function dump(string $key): ValkeyGlide|string|false;

    /**
     * Have ValkeyGlide repeat back an arbitrary string to the client.
     *
     * @param string $str The string to echo
     *
     * @return ValkeyGlide|string|false The string sent to ValkeyGlide or false on failure.
     *
     * @see https://valkey.io/commands/echo
     *
     * @example $valkey_glide->echo('Hello, World');
     */
    public function echo(string $str): ValkeyGlide|string|false;

    /**
     * Execute a Lua script on the Valkey server.
     *
     * @see https://valkey.io/commands/eval/
     *
     * @param string $script   A string containing the Lua script
     * @param array  $args     An array of arguments to pass to this script
     * @param int    $num_keys How many of the arguments are keys.  This is needed
     *                         as Valkey distinguishes between key name arguments
     *                         and other data.
     *
     * @return mixed Lua scripts may return arbitrary data so this method can return
     *               strings, arrays, nested arrays, etc. A Lua nil or false is returned
     *               as null, including inside a returned table, with an E_DEPRECATED
     *               notice; with OPT_SCRIPT_NIL_AS_FALSE it is false, as PHPRedis Redis
     *               returns it. eval_ro(), evalsha() and evalsha_ro() return the same way.
     *               ValkeyGlideCluster returns null with no notice, as PHPRedis
     *               RedisCluster does.
     */
    public function eval(string $script, array $args = [], int $num_keys = 0): mixed;

    /**
     * Execute a LUA script on the server but instead of sending the script, send
     * the SHA1 hash of the script.
     *
     * @param string $sha1 The SHA1 hash of the lua code.  Note that the script
     *                           must already exist on the server, either having been
     *                           loaded with `SCRIPT LOAD` or having been executed directly
     *                           with `EVAL` first.
     * @param array  $args       Arguments to send to the script.
     * @param int    $num_keys   The number of arguments that are keys
     *
     * @return mixed Returns whatever the specific script does.
     *
     * @see https://valkey.io/commands/evalsha/
     * @see ValkeyGlide::eval();
     *
     */
    public function evalsha(string $sha1, array $args = [], int $num_keys = 0): mixed;

    /**
     * Execute a read-only Lua script on the server.
     *
     * @param string $script   A string containing the LUA script
     * @param array  $args     An array of arguments to pass to this script
     * @param int    $num_keys How many of the arguments are keys.
     *
     * @return mixed Lua scripts may return arbitrary data so this method can return
     *               strings, arrays, nested arrays, etc.
     *
     * @see https://valkey.io/commands/eval_ro/
     * @see ValkeyGlide::eval();
     */
    public function eval_ro(string $script, array $args = [], int $num_keys = 0): mixed;

    /**
     * Execute a read-only Lua script on the server using SHA1 hash.
     *
     * @param string $sha1     The SHA1 hash of the lua code.
     * @param array  $args     Arguments to send to the script.
     * @param int    $num_keys The number of arguments that are keys
     *
     * @return mixed Returns whatever the specific script does.
     *
     * @see https://valkey.io/commands/evalsha_ro/
     * @see ValkeyGlide::evalsha();
     */
    public function evalsha_ro(string $sha1, array $args = [], int $num_keys = 0): mixed;

    /**
     * Execute either a MULTI or PIPELINE block and return the array of replies.
     *
     * @return ValkeyGlide|array|false The array of pipeline'd or multi replies or false on failure.
     *
     * @see https://valkey.io/commands/exec
     * @see https://valkey.io/commands/multi
     * @see ValkeyGlide::pipeline()
     * @see ValkeyGlide::multi()
     *
     * @example
     * $res = $valkey_glide->multi()
     *              ->set('foo', 'bar')
     *              ->get('foo')
     *              ->del('list')
     *              ->rpush('list', 'one', 'two', 'three')
     *              ->exec();
     */
    public function exec(): ValkeyGlide|array|false;

    /**
     * Test if one or more keys exist.
     *
     * @param mixed $key         Either an array of keys or a string key
     * @param mixed $other_keys  If the previous argument was a string, you may send any number of
     *                           additional keys to test.
     *
     * @return ValkeyGlide|int|bool    The number of keys that do exist and false on failure
     *
     * @see https://valkey.io/commands/exists
     *
     * @example $valkey_glide->exists(['k1', 'k2', 'k3']);
     * @example $valkey_glide->exists('k4', 'k5', 'notakey');
     */
    public function exists(mixed $key, mixed ...$other_keys): ValkeyGlide|int|bool;

    /**
     * Sets an expiration in seconds on the key in question.  If connected to
     * valkey-server >= 7.0.0 you may send an additional "mode" argument which
     * modifies how the command will execute.
     *
     * @param string      $key  The key to set an expiration on.
     * @param int         $timeout  The number of seconds after which key will be automatically deleted.
     * @param string|null $mode  A two character modifier that changes how the
     *                      command works.
     *                      <code>
     *                      NX - Set expiry only if key has no expiry
     *                      XX - Set expiry only if key has an expiry
     *                      LT - Set expiry only when new expiry is < current expiry
     *                      GT - Set expiry only when new expiry is > current expiry
     *                      </code>
     *
     * @return ValkeyGlide|bool True if an expiration was set and false otherwise.
     * @see https://valkey.io/commands/expire
     *
     */
    public function expire(string $key, int $timeout, ?string $mode = null): ValkeyGlide|bool;

    /*
     * Set a key's expiration to a specific Unix timestamp in seconds.
     *
     * If connected to ValkeyGlide >= 7.0.0 you can pass an optional 'mode' argument.
     * @see ValkeyGlide::expire() For a description of the mode argument.
     *
     * @param string $key The key to set an expiration on.
     *
     * @return ValkeyGlide|bool True if an expiration was set, false if not.
     *
     */

    /**
     * Set a key to expire at an exact unix timestamp.
     *
     * @param string      $key The key to set an expiration on.
     * @param int         $timestamp The unix timestamp to expire at.
     * @param string|null $mode An option 'mode' that modifies how the command acts (see {@link ValkeyGlide::expire}).
     * @return ValkeyGlide|bool True if an expiration was set, false if not.
     *
     * @see https://valkey.io/commands/expireat
     * @see https://valkey.io/commands/expire
     * @see ValkeyGlide::expire()
     */
    public function expireAt(string $key, int $timestamp, ?string $mode = null): ValkeyGlide|bool;

    /**
     * Get the expiration of a given key as a unix timestamp
     *
     * @param string $key      The key to check.
     *
     * @return ValkeyGlide|int|false The timestamp when the key expires, or -1 if the key has no expiry
     *                         and -2 if the key doesn't exist.
     *
     * @see https://valkey.io/commands/expiretime
     *
     * @example
     * $valkey_glide->setEx('mykey', 60, 'myval');
     * $valkey_glide->expiretime('mykey');
     */
    public function expiretime(string $key): ValkeyGlide|int|false;

    /**
     * Get the expiration timestamp of a given ValkeyGlide key but in milliseconds.
     *
     * @see https://valkey.io/commands/pexpiretime
     * @see ValkeyGlide::expiretime()
     *
     * @param string $key      The key to check
     *
     * @return ValkeyGlide|int|false The expiration timestamp of this key (in milliseconds) or -1 if the
     *                         key has no expiration, and -2 if it does not exist.
     */
    public function pexpiretime(string $key): ValkeyGlide|int|false;

    /**
     * Invoke a function.
     *
     * @param string $fn    The name of the function
     * @param array  $keys  Optional list of keys
     * @param array  $args  Optional list of args
     *
     * @return mixed        Function may return arbitrary data so this method can return
     *                      strings, arrays, nested arrays, etc. A Lua nil or false is
     *                      returned as false. A nil inside a returned table is null, with
     *                      an E_DEPRECATED notice; with OPT_SCRIPT_NIL_AS_FALSE it is false,
     *                      as in PHPRedis. fcall_ro() returns the same way. On
     *                      ValkeyGlideCluster a nil inside a table is null with no notice,
     *                      as eval() returns it there.
     *
     * @see https://valkey.io/commands/fcall
     */
    public function fcall(string $fn, array $keys = [], array $args = []): mixed;

    /**
     * This is a read-only variant of the FCALL command that cannot execute commands that modify data.
     *
     * @param string $fn    The name of the function
     * @param array  $keys  Optional list of keys
     * @param array  $args  Optional list of args
     *
     * @return mixed        Function may return arbitrary data so this method can return
     *                      strings, arrays, nested arrays, etc.
     *
     * @see https://valkey.io/commands/fcall_ro
     */
    public function fcall_ro(string $fn, array $keys = [], array $args = []): mixed;

    /**
     * Deletes every key in all ValkeyGlide databases
     *
     * @param  bool  $sync Whether to perform the task in a blocking or non-blocking way.
     * @return bool
     *
     * @see https://valkey.io/commands/flushall
     */
    public function flushAll(?bool $sync = null): ValkeyGlide|bool;

    /**
     * Deletes all the keys of the currently selected database.
     *
     * @param  bool  $sync Whether to perform the task in a blocking or non-blocking way.
     * @return bool
     *
     * @see https://valkey.io/commands/flushdb
     */
    public function flushDB(?bool $sync = null): ValkeyGlide|bool;

    /**
     * Asynchronously saves the dataset to disk in the background.
     *
     * When called without a mode argument, initiates a background save immediately.
     * When called with "SCHEDULE", schedules a background save to run when possible.
     * When called with "CANCEL", aborts all in-progress and scheduled background saves (Valkey 8.1+).
     *
     * @param  string|null  $mode  Optional mode: null for default, "SCHEDULE" to schedule,
     *                             or "CANCEL" to abort (requires Valkey 8.1+).
     * @return ValkeyGlide|bool|string  Returns true on success, false on failure.
     *                                  With OPT_REPLY_LITERAL enabled, returns the status string instead.
     *
     * @see https://valkey.io/commands/bgsave
     */
    public function bgSave(?string $mode = null): ValkeyGlide|bool|string;

    /**
     * Initiates a background rewrite of the append-only file (AOF).
     *
     * The server will fork a child process to rewrite the AOF in the background.
     * The response indicates whether the rewrite was started or scheduled.
     *
     * @return ValkeyGlide|bool|string  Returns true on success, false on failure.
     *                                  With OPT_REPLY_LITERAL enabled, returns the status string instead.
     *
     * @see https://valkey.io/commands/bgrewriteaof
     */
    public function bgRewriteAof(): ValkeyGlide|bool|string;

    /**
     * Synchronously saves the dataset to disk (blocking).
     *
     * This command blocks the server until the save is complete. For a non-blocking
     * alternative, use {@see bgSave()}.
     *
     * @return ValkeyGlide|bool|string  Returns true on success, false on failure.
     *                                  With OPT_REPLY_LITERAL enabled, returns "OK" on success,
     *                                  false on failure.
     *
     * @see https://valkey.io/commands/save
     */
    public function save(): ValkeyGlide|bool|string;

    /**
     * Returns the Unix timestamp of the last successful save to disk.
     *
     * @return ValkeyGlide|int|false  The Unix timestamp of the last successful DB save,
     *                                or false on failure.
     *
     * @see https://valkey.io/commands/lastsave
     *
     * @example $timestamp = $valkey_glide->lastSave();
     */
    public function lastSave(): ValkeyGlide|int|false;

    /**
     * Functions is an API for managing code to be executed on the server.
     *
     * @param string $operation         The subcommand you intend to execute.  Valid options are as follows
     *                                  'LOAD'      - Create a new library with the given library name and code.
     *                                                Replace an existing library with
     *                                                function('load', 'REPLACE', $code), as in PHPRedis
     *                                                (REPLACE in any case), or function('load', $code, true).
     *                                  'DELETE'    - Delete the given library.
     *                                  'LIST'      - Return general information on all the libraries
     *                                  'STATS'     - Return information about the current function running
     *                                  'KILL'      - Kill the current running function
     *                                  'FLUSH'     - Delete all the libraries
     *                                  'DUMP'      - Return a serialized payload representing the current libraries
     *                                  'RESTORE'   - Restore the libraries represented by the given payload
     * @param member $args              Additional arguments
     *
     * @return ValkeyGlide|bool|string|array  Depends on subcommand.
     *
     * @see https://valkey.io/commands/function
     */
    public function function(string $operation, mixed ...$args): ValkeyGlide|bool|string|array;

    /**
     * Add one or more members to a geospacial sorted set
     *
     * @param string $key The sorted set to add data to.
     * @param float  $lng The longitude of the first member
     * @param float  $lat The latitude of the first member.
     * @param member $other_triples_and_options You can continue to pass longitude, latitude, and member
     *               arguments to add as many members as you wish.  Optionally, the final argument may be
     *               a string with options for the command @see ValkeyGlide documentation for the options.
     *
     * @return ValkeyGlide|int|false The number of added elements is returned.  If the 'CH' option is specified,
     *                         the return value is the number of members *changed*.
     *
     * @example $valkey_glide->geoAdd('cities', -121.8374, 39.7284, 'Chico', -122.03218, 37.322, 'Cupertino');
     * @example $valkey_glide->geoadd('cities', -121.837478, 39.728494, 'Chico', ['XX', 'CH']);
     *
     * @see https://valkey.io/commands/geoadd
     */

    public function geoadd(string $key, float $lng, float $lat, string $member, mixed ...$other_triples_and_options): ValkeyGlide|int|false;

    /**
     * Get the distance between two members of a geospacially encoded sorted set.
     *
     * @param string $key  The Sorted set to query.
     * @param string $src  The first member.
     * @param string $dst  The second member.
     * @param string $unit Which unit to use when computing distance, defaulting to meters.
     *                     <code>
     *                     M  - meters
     *                     KM - kilometers
     *                     FT - feet
     *                     MI - miles
     *                     </code>
     *
     * @return ValkeyGlide|float|false The calculated distance in whichever units were specified or false
     *                           if one or both members did not exist.
     *
     * @example $valkey_glide->geodist('cities', 'Chico', 'Cupertino', 'mi');
     *
     * @see https://valkey.io/commands/geodist
     */
    public function geodist(string $key, string $src, string $dst, ?string $unit = null): ValkeyGlide|float|false;

    /**
     * Retrieve one or more GeoHash encoded strings for members of the set.
     *
     * @param string $key           The key to query
     * @param string $member        The first member to request
     * @param string $other_members One or more additional members to request.
     *
     * @return ValkeyGlide|array|false    An array of GeoHash encoded values.
     *
     * @see https://valkey.io/commands/geohash
     * @see https://en.wikipedia.org/wiki/Geohash
     *
     * @example $valkey_glide->geohash('cities', 'Chico', 'Cupertino');
     */
    public function geohash(string $key, string $member, string ...$other_members): ValkeyGlide|array|false;

    /**
     * Return the longitude and latitude for one or more members of a geospacially encoded sorted set.
     *
     * @param string $key           The set to query.
     * @param string $member        The first member to query.
     * @param string $other_members One or more members to query.
     *
     * @return An array of longitude and latitude pairs.
     *
     * @see https://valkey.io/commands/geopos
     *
     * @example $valkey_glide->geopos('cities', 'Seattle', 'New York');
     */
    public function geopos(string $key, string $member, string ...$other_members): ValkeyGlide|array|false;

    /**
     * Search a geospacial sorted set for members in various ways.
     *
     * @param string          $key      The set to query.
     * @param array|string    $position Either a two element array with longitude and latitude, or
     *                                  a string representing a member of the set.
     * @param array|int|float $shape    Either a number representine the radius of a circle to search, or
     *                                  a two element array representing the width and height of a box
     *                                  to search.
     * @param string          $unit     The unit of our shape.  See {@link ValkeyGlide::geodist} for possible units.
     * @param array           $options  @see {@link ValkeyGlide::georadius} for options.  Note that the `STORE`
     *                                  options are not allowed for this command.
     */
    public function geosearch(string $key, array|string $position, array|int|float $shape, string $unit, array $options = []): array;

    /**
     * Search a geospacial sorted set for members within a given area or range, storing the results into
     * a new set.
     *
     * @param string $dst The destination where results will be stored.
     * @param string $src The key to query.
     * @param array|string    $position Either a two element array with longitude and latitude, or
     *                                  a string representing a member of the set.
     * @param array|int|float $shape    Either a number representine the radius of a circle to search, or
     *                                  a two element array representing the width and height of a box
     *                                  to search.
     * @param string          $unit     The unit of our shape.  See {@link ValkeyGlide::geodist} for possible units.
     * @param array           $options
     *                        <code>
     *                        $options = [
     *                            'ASC' | 'DESC',  # The sort order of returned members
     *                            'WITHDIST'       # Also store distances.
     *
     *                            # Limit to N returned members.  Optionally a two element array may be
     *                            # passed as the `LIMIT` argument, and the `ANY` argument.
     *                            'COUNT' => [<int>], or [<int>, <bool>]
     *                        ];
     *                        </code>
     */
    public function geosearchstore(string $dst, string $src, array|string $position, array|int|float $shape, string $unit, array $options = []): ValkeyGlide|array|int|false;

    /**
     * Retrieve a string keys value.
     *
     * @param  string  $key The key to query
     * @return mixed   The keys value or false if it did not exist.
     *
     * @see https://valkey.io/commands/get
     *
     * @example $valkey_glide->get('foo');
     */
    public function get(string $key): mixed;

    /**
     * Get the bit at a given index in a string key.
     *
     * Not supported when compression is enabled.
     *
     * @param string $key The key to query.
     * @param int    $idx The Nth bit that we want to query.
     *
     * @example $valkey_glide->getbit('bitmap', 1337);
     *
     * @see https://valkey.io/commands/getbit
     * @see https://glide.valkey.io/concepts/client-features/compression/
     */
    public function getBit(string $key, int $idx): ValkeyGlide|int|false;

    /**
     * Get the value of a key and optionally set it's expiration.
     *
     * @param string $key    The key to query
     * @param array $options Options to modify how the command works.
     *                       <code>
     *                       $options = [
     *                           'EX'     => <seconds>      # Expire in N seconds
     *                           'PX'     => <milliseconds> # Expire in N milliseconds
     *                           'EXAT'   => <timestamp>    # Expire at a unix timestamp (in seconds)
     *                           'PXAT'   => <mstimestamp>  # Expire at a unix timestamp (in milliseconds);
     *                           'PERSIST'                  # Remove any configured expiration on the key.
     *                       ];
     *                       </code>
     *                       Option names are case-insensitive.
     *
     * @return ValkeyGlide|string|bool The key's value or false if it didn't exist.
     *
     * @see https://valkey.io/commands/getex
     *
     * @example $valkey_glide->getEx('mykey', ['EX' => 60]);
     */
    public function getEx(string $key, array $options = []): ValkeyGlide|string|bool;

    /**
     * Get a key from ValkeyGlide and delete it in an atomic operation.
     *
     * @param string $key The key to get/delete.
     * @return ValkeyGlide|string|bool The value of the key or false if it didn't exist.
     *
     * @see https://valkey.io/commands/getdel
     *
     * @example $valkey_glide->getdel('token:123');
     */
    public function getDel(string $key): ValkeyGlide|string|bool;

    /**
     * Retrieve a substring of a string by index.
     *
     * Not supported when compression is enabled.
     *
     * @param string $key   The string to query.
     * @param int    $start The zero-based starting index.
     * @param int    $end   The zero-based ending index.
     *
     * @return ValkeyGlide|string|false The substring or false on failure.
     *
     * @see https://valkey.io/commands/getrange
     * @see https://glide.valkey.io/concepts/client-features/compression/
     *
     * @example
     * $valkey_glide->set('silly-word', 'Supercalifragilisticexpialidocious');
     * echo $valkey_glide->getRange('silly-word', 0, 4) . "\n";
     */
    public function getRange(string $key, int $start, int $end): ValkeyGlide|string|false;

    /**
     * Get the longest common subsequence between two string keys.
     *
     * Not supported when compression is enabled.
     *
     * @param string $key1    The first key to check
     * @param string $key2    The second key to check
     * @param array  $options An optional array of modifiers for the command.
     *
     *                        <code>
     *                        $options = [
     *                            'MINMATCHLEN'  => int  # Exclude matching substrings that are less than this value
     *
     *                            'WITHMATCHLEN' => bool # Whether each match should also include its length.
     *
     *                            'LEN'                  # Return the length of the longest subsequence
     *
     *                            'IDX'                  # Each returned match will include the indexes where the
     *                                                   # match occurs in each string.
     *                        ];
     *                        </code>
     *
     *                        NOTE:  'LEN' cannot be used with 'IDX'.
     *
     * @return ValkeyGlide|string|array|int|false Various reply types depending on options.
     *
     * @see https://valkey.io/commands/lcs
     * @see https://glide.valkey.io/concepts/client-features/compression/
     *
     * @example
     * $valkey_glide->set('seq1', 'gtaggcccgcacggtctttaatgtatccctgtttaccatgccatacctgagcgcatacgc');
     * $valkey_glide->set('seq2', 'aactcggcgcgagtaccaggccaaggtcgttccagagcaaagactcgtgccccgctgagc');
     * echo $valkey_glide->lcs('seq1', 'seq2') . "\n";
     */
    public function lcs(string $key1, string $key2, ?array $options = null): ValkeyGlide|string|array|int|false;

    /**
     * Sets a key and returns any previously set value, if the key already existed.
     *
     * @param string $key The key to set.
     * @param mixed $value The value to set the key to.
     *
     * @return ValkeyGlide|string|false The old value of the key or false if it didn't exist.
     *
     * @see https://valkey.io/commands/getset
     *
     * @example
     * $valkey_glide->getset('captain', 'Pike');
     * $valkey_glide->getset('captain', 'Kirk');
     */
    public function getset(string $key, mixed $value): ValkeyGlide|string|false;

    /**
     * Remove one or more fields from a hash.
     *
     * @param string $key          The hash key in question.
     * @param string $field        The first field to remove
     * @param string $other_fields One or more additional fields to remove.
     *
     * @return ValkeyGlide|int|false     The number of fields actually removed.
     *
     * @see https://valkey.io/commands/hdel
     *
     * @example $valkey_glide->hDel('communication', 'Alice', 'Bob');
     */
    public function hDel(string $key, string $field, string ...$other_fields): ValkeyGlide|int|false;

    /**
     * Checks whether a field exists in a hash.
     *
     * @param string $key   The hash to query.
     * @param string $field The field to check
     *
     * @return ValkeyGlide|bool   True if it exists, false if not.
     *
     * @see https://valkey.io/commands/hexists
     *
     * @example $valkey_glide->hExists('communication', 'Alice');
     */
    public function hExists(string $key, string $field): ValkeyGlide|bool;

    public function hGet(string $key, string $member): mixed;

    /**
     * Atomically get and delete one or more fields from a hash.
     *
     * The specified fields are returned and then removed from the hash. When the
     * hash's last field is removed, the key itself is deleted.
     *
     * @param string $key    The hash key in question.
     * @param array  $fields Array of field names to get and delete.
     *
     * @return ValkeyGlide|array|false A map of each requested field to its value, with
     *                                 false for any field that did not exist, or false on failure.
     *
     * @see https://valkey.io/commands/hgetdel
     *
     * @example $valkey_glide->hGetDel('communication', ['Alice', 'Bob']);
     */
    public function hGetDel(string $key, array $fields): ValkeyGlide|array|false;

    /**
     * Read every field and value from a hash.
     *
     * @param string $key The hash to query.
     * @return ValkeyGlide|array<string|int, mixed>|false All fields and values or false if the key didn't exist.
     *
     * @see https://valkey.io/commands/hgetall
     *
     * @example $valkey_glide->hgetall('myhash');
     */
    public function hGetAll(string $key): ValkeyGlide|array|false;

    /**
     * Increment a hash field's value by an integer
     *
     * @param string $key   The hash to modify
     * @param string $field The field to increment
     * @param int    $value How much to increment the value.
     *
     * @return ValkeyGlide|int|false The new value of the field.
     *
     * @see https://valkey.io/commands/hincrby
     *
     * @example
     * $valkey_glide->hMSet('player:1', ['name' => 'Alice', 'score' => 0]);
     * $valkey_glide->hincrby('player:1', 'score', 10);
     *
     */
    public function hIncrBy(string $key, string $field, int $value): ValkeyGlide|int|false;

    /**
     * Increment a hash field by a floating point value
     *
     * @param string $key The hash with the field to increment.
     * @param string $field The field to increment.
     *
     * @return ValkeyGlide|float|false The field value after incremented.
     *
     * @see https://valkey.io/commands/hincrbyfloat
     *
     * @example
     * $valkey_glide->hincrbyfloat('numbers', 'tau', 2 * 3.1415926);
     */
    public function hIncrByFloat(string $key, string $field, float $value): ValkeyGlide|float|false;

    /**
     * Retrieve all of the fields of a hash.
     *
     * @param string $key The hash to query.
     *
     * @return ValkeyGlide|list<string>|false The fields in the hash or false if the hash doesn't exist.
     *
     * @see https://valkey.io/commands/hkeys
     *
     * @example $valkey_glide->hkeys('myhash');
     */
    public function hKeys(string $key): ValkeyGlide|array|false;

    /**
     * Get the number of fields in a hash.
     *
     * @see https://valkey.io/commands/hlen
     *
     * @param string $key The hash to check.
     *
     * @return ValkeyGlide|int|false The number of fields or false if the key didn't exist.
     *
     * @example $valkey_glide->hlen('myhash');
     */
    public function hLen(string $key): ValkeyGlide|int|false;

    /**
     * Get one or more fields from a hash.
     *
     * @param string $key    The hash to query.
     * @param array  $fields One or more fields to query in the hash.
     *
     * @return ValkeyGlide|array|false The fields and values or false if the key didn't exist.
     *
     * @see https://valkey.io/commands/hmget
     *
     * @example $valkey_glide->hMGet('player:1', ['name', 'score']);
     */
    public function hMget(string $key, array $fields): ValkeyGlide|array|false;

    /**
     * Add or update one or more hash fields and values
     *
     * @param string $key        The hash to create/update
     * @param array  $fieldvals  An associative array with fields and their values.
     *
     * @return ValkeyGlide|bool True if the operation was successful
     *
     * @see https://valkey.io/commands/hmset
     *
     * @example $valkey_glide->hmset('updates', ['status' => 'starting', 'elapsed' => 0]);
     */
    public function hMset(string $key, array $fieldvals): ValkeyGlide|bool;

    /**
     * Get one or more random field from a hash.
     *
     * @param string $key     The hash to query.
     * @param array  $options An array of options to modify how the command behaves.
     *
     *                        <code>
     *                        $options = [
     *                            'COUNT'      => int  # An optional number of fields to return. A
     *                                                 # negative count may return the same field
     *                                                 # more than once (not with WITHVALUES, as
     *                                                 # fields are array keys), and 0 means no
     *                                                 # count.
     *                            'WITHVALUES' => bool # Also return the field values.
     *                        ];
     *                        </code>
     *
     *                        Option names are case-insensitive, and 'WITHVALUES' can also be
     *                        passed on its own, e.g. ['WITHVALUES'].
     *
     * @return ValkeyGlide|array|string|false A single random field if there is no COUNT (or a
     *                                       COUNT of 0) and WITHVALUES is not set, or false if
     *                                       the hash doesn't exist. Otherwise an array of fields, or of field =>
     *                                       value pairs with WITHVALUES, which is empty if the
     *                                       hash doesn't exist.
     *
     * @see https://valkey.io/commands/hrandfield
     *
     * @example $valkey_glide->hrandfield('settings');
     * @example $valkey_glide->hrandfield('settings', ['count' => 2, 'withvalues' => true]);
     */
    public function hRandField(string $key, ?array $options = null): ValkeyGlide|string|array|false;

    /**
     * Add or update one or more hash fields and values.
     *
     * @param string $key             The hash to create/update.
     * @param mixed $fields_and_vals Field-value pairs or associative array
     *
     * @return ValkeyGlide|int|false The number of fields that were added, or false on failure.
     *
     * @see https://valkey.io/commands/hset/
     *
     * @example $valkey_glide->hSet('player:1', 'name', 'Kim', 'score', 78);
     * @example $valkey_glide->hSet('player:1', ['name' => 'Kim', 'score' => 78]);
     */
    public function hSet(string $key, mixed ...$fields_and_vals): ValkeyGlide|int|false;

    /**
     * Set a hash field and value, but only if that field does not exist
     *
     * @param string $key   The hash to update.
     * @param string $field The value to set.
     *
     * @return ValkeyGlide|bool True if the field was set and false if not.
     *
     * @see https://valkey.io/commands/hsetnx
     *
     * @example
     * $valkey_glide->hsetnx('player:1', 'lock', 'enabled');
     * $valkey_glide->hsetnx('player:1', 'lock', 'enabled');
     */
    public function hSetNx(string $key, string $field, mixed $value): ValkeyGlide|bool;

    /**
     * Get the string length of a hash field
     *
     * @param string $key   The hash to query.
     * @param string $field The field to query.
     *
     * @return ValkeyGlide|int|false The string length of the field or false.
     *
     * @example
     * $valkey_glide = new ValkeyGlide(['host' => 'localhost']);
     * $valkey_glide->del('hash');
     * $valkey_glide->hmset('hash', ['50bytes' => str_repeat('a', 50)]);
     * $valkey_glide->hstrlen('hash', '50bytes');
     *
     * @see https://valkey.io/commands/hstrlen
     */
    public function hStrLen(string $key, string $field): ValkeyGlide|int|false;

    /**
     * Get all of the values from a hash.
     *
     * @param string $key The hash to query.
     *
     * @return ValkeyGlide|list<mixed>|false The values from the hash.
     *
     * @see https://valkey.io/commands/hvals
     *
     * @example $valkey_glide->hvals('player:1');
     */
    public function hVals(string $key): ValkeyGlide|array|false;

    /**
     * Set one or more hash fields with optional expiration and conditions.
     *
     * @see https://valkey.io/commands/hsetex/
     *
     * @param string     $key    The key of the hash.
     * @param array      $fields The fields to set, as field => value.
     * @param array|null $expiry Optional expiration and conditions:
     *                           - 'EX', 'PX', 'EXAT' or 'PXAT' => int: expiry. At most one of
     *                             these or 'KEEPTTL'.
     *                           - 'KEEPTTL': keep the fields' existing TTL.
     *                           - 'FNX' / 'FXX': set only if none / all of the fields exist.
     *                           - 'NX' / 'XX': set only if the key does not / does exist
     *                             (Valkey 9.1+).
     *                           Invalid entries return false without sending the command.
     *
     * The legacy form hSetEx($key, $seconds, $mode, $field, $value, ...) is deprecated.
     * See https://github.com/valkey-io/valkey-glide-php/issues/491
     *
     * @return ValkeyGlide|int|false 1 if the fields were set, 0 if a condition prevented it,
     *                               or false on failure.
     *
     * @example
     * $client->hSetEx('profile', ['token' => 'abc123'], ['EX' => 60]);
     * $client->hSetEx('profile', ['token' => 'abc123'], ['PX' => 60000, 'FNX']);
     * $client->hSetEx('profile', ['token' => 'abc123'], ['XX', 'KEEPTTL']);
     *
     * TODO(#491): narrow to hSetEx(string $key, array $fields, ?array $expiry = null).
     */
    public function hSetEx(string $key, array|int $fields, array|string|null $expiry = null, mixed ...$legacy_fields_and_vals): ValkeyGlide|int|false;
    /**
     * Deprecated. See https://github.com/valkey-io/valkey-glide-php/issues/491
     * Use hSetEx($key, [$field => $value, ...], ['PX' => $milliseconds]).
     *
     * @see https://valkey.io/commands/hsetex/
     *
     * @param string $key The key of the hash.
     * @param int $milliseconds The expiration time in milliseconds.
     * @param string|null $mode Optional field condition: 'NX' or 'XX'.
     * @param string $field The field name.
     * @param mixed $value The field value.
     * @param mixed $fields_and_vals Additional field-value pairs.
     *
     * @return ValkeyGlide|int|false 1 if the fields were set, 0 if a condition prevented it, or false on failure.
     *
     * TODO(#491): remove hPSetEx.
     */
    public function hPSetEx(string $key, int $milliseconds, ?string $mode, string $field, mixed $value, mixed ...$fields_and_vals): ValkeyGlide|int|false;

    /**
     * Get hash field values with optional expiration settings.
     *
     * @see https://valkey.io/commands/hgetex/
     *
     * @param string $key The key of the hash.
     * @param array $fields Array of field names to retrieve.
     * @param array|null $options Optional expiration settings.
     *                           <code>
     *                           $options = [
     *                               'EX'      => <seconds>      # Expire in N seconds
     *                               'PX'      => <milliseconds> # Expire in N milliseconds
     *                               'EXAT'    => <timestamp>    # Expire at a unix timestamp (in seconds)
     *                               'PXAT'    => <mstimestamp>  # Expire at a unix timestamp (in milliseconds)
     *                               'PERSIST' => true           # Remove any configured expiration on the fields
     *                           ];
     *                           </code>
     *                           Option names are case-insensitive.
     *
     * @return ValkeyGlide|array|false Returns an associative array of field-value pairs, with false for a
     *                                 field that does not exist, or false on failure.
     */
    public function hGetEx(string $key, array $fields, ?array $options = null): ValkeyGlide|array|false;

    /**
     * Set an expiration time (in seconds) on one or more fields of a given hash key.
     * Similar to expire but for hash fields.
     *
     * @see https://valkey.io/commands/hexpire/
     *
     * @param string $key The key of the hash.
     * @param int $seconds The expiration time in seconds.
     * @param string|null $mode Optional condition (NX, XX, GT, LT).
     * @param string $field The field name.
     * @param string $other_fields Additional field names.
     *
     * @return ValkeyGlide|array|false Returns an array indicating the result for each field, or false on failure.
     *
     * @example $valkey_glide->hExpire('player:1', 3600, 'score', 'level');
     */
    public function hExpire(string $key, int $seconds, ?string $mode, string $field, string ...$other_fields): ValkeyGlide|array|false;

    /**
     * Set an expiration time (in milliseconds) on one or more fields of a given hash key.
     * Similar to pexpire but for hash fields.
     *
     * @see https://valkey.io/commands/hexpire/
     *
     * @param string $key The key of the hash.
     * @param int $milliseconds The expiration time in milliseconds.
     * @param string|null $mode Optional condition (NX, XX, GT, LT).
     * @param string $field The field name.
     * @param string $other_fields Additional field names.
     *
     * @return ValkeyGlide|array|false Returns an array indicating the result for each field, or false on failure.
     *
     * @example $valkey_glide->hPExpire('player:1', 3600000, 'score', 'level');
     */
    public function hPExpire(string $key, int $milliseconds, ?string $mode, string $field, string ...$other_fields): ValkeyGlide|array|false;

    /**
     * Sets the expiration time for hash fields using Unix timestamp in seconds.
     *
     * @see https://valkey.io/commands/hexpireat/
     *
     * @param string $key The key of the hash.
     * @param int $unix_timestamp The expiration time as Unix timestamp in seconds.
     * @param string|null $mode Optional condition (NX, XX, GT, LT).
     * @param string $field The field name.
     * @param string $other_fields Additional field names.
     * @return ValkeyGlide|array|false Returns an array of expiration results, or false on failure.
     */
    public function hExpireAt(string $key, int $unix_timestamp, ?string $mode, string $field, string ...$other_fields): ValkeyGlide|array|false;

    /**
     * Set an expiration time (unix timestamp in milliseconds) on one or more fields of a given hash key.
     * Similar to pexpireAt but for hash fields.
     *
     * @see https://valkey.io/commands/hexpireat/
     *
     * @param string $key The key of the hash.
     * @param int $unix_timestamp_ms The expiration time as unix timestamp in milliseconds.
     * @param string|null $mode Optional condition (NX, XX, GT, LT).
     * @param string $field The field name.
     * @param string $other_fields Additional field names.
     *
     * @return ValkeyGlide|array|false Returns an array indicating the result for each field, or false on failure.
     *
     * @example $valkey_glide->hPExpireAt('player:1', 1640995200000, 'score', 'level');
     */
    public function hPExpireAt(string $key, int $unix_timestamp_ms, ?string $mode, string $field, string ...$other_fields): ValkeyGlide|array|false;

    /**
     * Remove the expiration time from one or more fields of a given hash key.
     * Similar to persist but for hash fields.
     *
     * @param string $key The key of the hash.
     * @param string $field The field name.
     * @param string $other_fields Additional field names.
     *
     * @return ValkeyGlide|array|false Returns an array indicating the result for each field, or false on failure.
     *
     * @example $valkey_glide->hPersist('player:1', 'score', 'level');
     */

    /**
     * Get the remaining time to live (in seconds) of one or more fields of a given hash key.
     * Similar to ttl but for hash fields.
     *
     * @see https://valkey.io/commands/httl/
     *
     * @param string $key The key of the hash.
     * @param string $field The field name.
     * @param string $other_fields Additional field names.
     *
     * @return ValkeyGlide|array|false Returns an array with TTL values for each field, or false on failure.
     *
     * @example $valkey_glide->hTtl('player:1', 'score', 'level');
     */
    public function hTtl(string $key, string $field, string ...$other_fields): ValkeyGlide|array|false;

    /**
     * Get the remaining time to live (in milliseconds) of one or more fields of a given hash key.
     * Similar to pttl but for hash fields.
     *
     * @see https://valkey.io/commands/httl/
     *
     * @param string $key The key of the hash.
     * @param string $field The field name.
     * @param string $other_fields Additional field names.
     *
     * @return ValkeyGlide|array|false Returns an array with TTL values in milliseconds for each field, or false on failure.
     *
     * @example $valkey_glide->hPTtl('player:1', 'score', 'level');
     */
    public function hPTtl(string $key, string $field, string ...$other_fields): ValkeyGlide|array|false;

    /**
     * Get the expiration time (unix timestamp in seconds) of one or more fields of a given hash key.
     * Similar to expireTime but for hash fields.
     *
     * @see https://valkey.io/commands/hexpiretime/
     *
     * @param string $key The key of the hash.
     * @param string $field The field name.
     * @param string $other_fields Additional field names.
     *
     * @return ValkeyGlide|array|false Returns an array with expiration timestamps for each field, or false on failure.
     *
     * @example $valkey_glide->hExpireTime('player:1', 'score', 'level');
     */
    public function hExpireTime(string $key, string $field, string ...$other_fields): ValkeyGlide|array|false;

    /**
     * Get the expiration time (unix timestamp in milliseconds) of one or more fields of a given hash key.
     * Similar to pexpireTime but for hash fields.
     *
     * @see https://valkey.io/commands/hexpiretime/
     *
     * @param string $key The key of the hash.
     * @param string $field The field name.
     * @param string $other_fields Additional field names.
     *
     * @return ValkeyGlide|array|false Returns an array with expiration timestamps in milliseconds for each field, or false on failure.
     *
     * @example $valkey_glide->hPExpireTime('player:1', 'score', 'level');
     */
    public function hPExpireTime(string $key, string $field, string ...$other_fields): ValkeyGlide|array|false;

    /**
     * Remove the expiration time from one or more fields of a given hash key.
     * Similar to persist but for hash fields.
     *
     * @see https://valkey.io/commands/hpersist/
     *
     * @param string $key The key of the hash.
     * @param string $field The field name.
     * @param string $other_fields Additional field names.
     *
     * @return ValkeyGlide|array|false Returns an array indicating the result for each field, or false on failure.
     *
     * @example $valkey_glide->hPersist('player:1', 'score', 'level');
     */
    public function hPersist(string $key, string $field, string ...$other_fields): ValkeyGlide|array|false;

    /**
     * Iterate over the fields and values of a hash in an incremental fashion.
     *
     * @see https://valkey.io/commands/hscan
     * @see https://valkey.io/commands/scan
     *
     * @param string $key       The hash to query.
     * @param int    $iterator  The scan iterator, which should be initialized to NULL before the first call.
     *                          This value will be updated after every call to hscan, until it reaches zero
     *                          meaning the scan is complete.  Calling hscan() again with the "0" iterator
     *                          starts a new scan and raises E_DEPRECATED; with OPT_SCAN set to
     *                          SCAN_FINISHED_FALSE it returns false and leaves the iterator unchanged
     *                          instead.  Pass NULL to start a new scan.  An int 0 is treated as a finished
     *                          scan; other ints are rejected with a warning.
     * @param string|null $pattern An optional glob-style pattern to filter fields with.
     * @param int    $count     An optional hint to ValkeyGlide about how many fields and values to return per HSCAN.
     *
     * @throws ValkeyGlideException In multi() or pipeline(), where SCAN commands can't be
     *                              queued. The batch stays open: call exec() or discard().
     *
     * @return array|bool An array with a subset of fields and values, or false on failure, which also
     *                    sets the iterator to "0".  With OPT_SCAN set to SCAN_FINISHED_FALSE, hscan()
     *                    also returns false for the finished "0" iterator.
     *
     * @example
     * $valkey_glide = new ValkeyGlide(['host' => 'localhost']);
     *
     * $valkey_glide->del('big-hash');
     *
     * for ($i = 0; $i < 1000; $i++) {
     *     $fields["field:$i"] = "value:$i";
     * }
     *
     * $valkey_glide->hmset('big-hash', $fields);
     *
     * $it = null;
     *
     * // Scan the hash but limit it to fields that match '*:1?3'.  The scan is finished when the
     * // iterator is "0".  False means the page failed, which also sets the iterator to "0".
     * do {
     *     $fields = $valkey_glide->hscan('big-hash', $it, '*:1?3');
     *     if ($fields === false) {
     *         break;
     *     }
     *
     *     foreach ($fields as $field => $value) {
     *         echo "[$field] => $value\n";
     *     }
     * } while ($it != "0");
     */
    public function hscan(string $key, null|string &$iterator, ?string $pattern = null, int $count = 0): array|bool;

    /**
     * Increment a key's value, optionally by a specific amount.
     *
     * Not supported when compression is enabled.
     *
     * @see https://valkey.io/commands/incr
     * @see https://valkey.io/commands/incrby
     * @see https://glide.valkey.io/concepts/client-features/compression/
     *
     * @param string $key The key to increment
     * @param int    $by  An optional amount to increment by.
     *
     * @return ValkeyGlide|int|false  The new value of the key after incremented.
     *
     * @example $valkey_glide->incr('mycounter');
     * @example $valkey_glide->incr('mycounter', 10);
     */
    public function incr(string $key, int $by = 1): ValkeyGlide|int|false;

    /**
     * Increment a key by a specific integer value
     *
     * Not supported when compression is enabled.
     *
     * @see https://valkey.io/commands/incrby
     * @see https://glide.valkey.io/concepts/client-features/compression/
     *
     * @param string $key   The key to increment.
     * @param int    $value The amount to increment.
     *
     * @example
     * $valkey_glide->set('primes', 2);
     * $valkey_glide->incrby('primes', 1);
     * $valkey_glide->incrby('primes', 2);
     * $valkey_glide->incrby('primes', 2);
     * $valkey_glide->incrby('primes', 4);
     */
    public function incrBy(string $key, int $value): ValkeyGlide|int|false;

    /**
     * Increment a numeric key by a floating point value.
     *
     * Not supported when compression is enabled.
     *
     * @param string $key The key to increment
     * @param floag $value How much to increment (or decrement) the value.
     *
     * @return ValkeyGlide|float|false The new value of the key or false if the key didn't contain a string.
     *
     * @see https://valkey.io/commands/incrbyfloat
     * @see https://glide.valkey.io/concepts/client-features/compression/
     *
     * @example
     * $valkey_glide->incrbyfloat('tau', 3.1415926);
     * $valkey_glide->incrbyfloat('tau', 3.1415926);
     */
    public function incrByFloat(string $key, float $value): ValkeyGlide|float|false;

    /**
     * Retrieve information about the connected valkey-server.  If no arguments are passed to
     * this function, Valkey will return every info field.  Alternatively you may pass a specific
     * section you want returned (e.g. 'server', or 'memory') to receive only information pertaining
     * to that section.
     *
     * If connected to ValkeyGlide server >= 7.0.0 you may pass multiple optional sections.
     *
     * @see https://valkey.io/commands/info/
     *
     * @param string $sections Optional section(s) you wish ValkeyGlide server to return.
     *
     * @return ValkeyGlide|array|false
     */
    public function info(string ...$sections): ValkeyGlide|array|false;

    /**
     * @param mixed $elements
     * @return ValkeyGlide|int|false
     */
    public function lInsert(string $key, string $pos, mixed $pivot, mixed $value);

    /**
     * Retrieve the length of a list.
     *
     * @param string $key The list
     *
     * @return ValkeyGlide|int|false The number of elements in the list or false on failure.
     */
    public function lLen(string $key): ValkeyGlide|int|false;

    /**
     * Move an element from one list into another.
     *
     * @param string $src       The source list.
     * @param string $dst       The destination list
     * @param string $wherefrom Where in the source list to retrieve the element.  This can be either
     *                          - `ValkeyGlide::LEFT`, or `ValkeyGlide::RIGHT`.
     * @param string $whereto   Where in the destination list to put the element.  This can be either
     *                          - `ValkeyGlide::LEFT`, or `ValkeyGlide::RIGHT`.
     * @return ValkeyGlide|string|false The element removed from the source list.
     *
     * @example
     * $valkey_glide->rPush('numbers', 'one', 'two', 'three');
     * $valkey_glide->lMove('numbers', 'odds', ValkeyGlide::LEFT, ValkeyGlide::LEFT);
     */
    public function lMove(string $src, string $dst, string $wherefrom, string $whereto): ValkeyGlide|string|false;

    /**
     * Move an element from one list to another, blocking up to a timeout until an element is available.
     *
     * @param string $src       The source list
     * @param string $dst       The destination list
     * @param string $wherefrom Where in the source list to extract the element.
     *                          - `ValkeyGlide::LEFT`, or `ValkeyGlide::RIGHT`.
     * @param string $whereto   Where in the destination list to put the element.
     *                          - `ValkeyGlide::LEFT`, or `ValkeyGlide::RIGHT`.
     * @param float $timeout    How long to block for an element.
     *
     * @return ValkeyGlide|string|false;
     *
     * @example
     * @valkey->lPush('numbers', 'one');
     * @valkey->blmove('numbers', 'odds', ValkeyGlide::LEFT, ValkeyGlide::LEFT 1.0);
     * // This call will block, if no additional elements are in 'numbers'
     * @valkey->blmove('numbers', 'odds', ValkeyGlide::LEFT, ValkeyGlide::LEFT, 1.0);
     */
    public function blmove(string $src, string $dst, string $wherefrom, string $whereto, float $timeout): ValkeyGlide|string|false;

    /**
     * Pop one or more elements off a list.
     *
     * @param string $key   The list to pop from.
     * @param int    $count Optional number of elements to remove.  By default one element is popped.
     * @return ValkeyGlide|null|bool|int|array Will return the element(s) popped from the list or false/NULL
     *                                   if none was removed.
     *
     * @see https://valkey.io/commands/lpop
     *
     * @example $valkey_glide->lpop('mylist');
     * @example $valkey_glide->lpop('mylist', 4);
     */
    public function lPop(string $key, int $count = 0): ValkeyGlide|bool|string|array;

    /**
     * Retrieve the index of an element in a list.
     *
     * @param string $key     The list to query.
     * @param mixed  $value   The value to search for.
     * @param array  $options Options to configure how the command operates
     *                        <code>
     *                        $options = [
     *                            # How many matches to return.  By default a single match is returned.
     *                            # If count is set to zero, it means unlimited.
     *                            'COUNT' => <num-matches>
     *
     *                            # Specify which match you want returned.  `RANK` 1 means "the first match"
     *                            # 2 means the second, and so on.  If passed as a negative number the
     *                            # RANK is computed right to left, so a `RANK` of -1 means "the last match".
     *                            'RANK'  => <rank>
     *
     *                            # This argument allows you to limit how many elements ValkeyGlide will search before
     *                            # returning.  This is useful to prevent ValkeyGlide searching very long lists while
     *                            # blocking the client.
     *                            'MAXLEN => <max-len>
     *                        ];
     *                        </code>
     *
     * @return ValkeyGlide|null|bool|int|array Returns one or more of the matching indexes, or null/false if none were found.
     */
    public function lPos(string $key, mixed $value, ?array $options = null): ValkeyGlide|null|bool|int|array;

    /**
     * Prepend one or more elements to a list.
     *
     * @param string      $key       The list to prepend.
     * @param mixed       $elements  One or more elements to prepend.
     *
     * @return ValkeyGlide|int The new length of the list after prepending.
     *
     * @see https://valkey.io/commands/lpush
     *
     * @example $valkey_glide->lPush('mylist', 'cat', 'bear', 'aligator');
     */
    public function lPush(string $key, mixed ...$elements): ValkeyGlide|int|false;

    /**
     * Append one or more elements to a list.
     *
     * @param string $key      The list to append to.
     * @param mixed  $elements one or more elements to append.
     *
     * @return ValkeyGlide|int|false The new length of the list
     *
     * @see https://valkey.io/commands/rpush
     *
     * @example $valkey_glide->rPush('mylist', 'xray', 'yankee', 'zebra');
     */
    public function rPush(string $key, mixed ...$elements): ValkeyGlide|int|false;

    /**
     * Prepend an element to a list but only if the list exists
     *
     * @param string $key   The key to prepend to.
     * @param mixed  $value The value to prepend.
     *
     * @return ValkeyGlide|int|false The new length of the list.
     *
     */
    public function lPushx(string $key, mixed $value): ValkeyGlide|int|false;

    /**
     * Append an element to a list but only if the list exists
     *
     * @param string $key   The key to prepend to.
     * @param mixed  $value The value to prepend.
     *
     * @return ValkeyGlide|int|false The new length of the list.
     *
     */
    public function rPushx(string $key, mixed $value): ValkeyGlide|int|false;

    /**
     * Set a list element at an index to a specific value.
     *
     * @param string $key   The list to modify.
     * @param int    $index The position of the element to change.
     * @param mixed  $value The new value.
     *
     * @return ValkeyGlide|bool True if the list was modified.
     *
     * @see https://valkey.io/commands/lset
     */
    public function lSet(string $key, int $index, mixed $value): ValkeyGlide|bool;

        /**
     * Get the element of a list by its index.
     *
     * @param string $key   The key to query
     * @param int    $index The index to check.
     * @return mixed The index or NULL/false if the element was not found.
     */
    public function lindex(string $key, int $index): mixed;

    /**
     * Retrieve elements from a list.
     *
     * @param string $key   The list to query.
     * @param int    $start The beginning index to retrieve.  This number can be negative
     *                      meaning start from the end of the list.
     * @param int    $end   The end index to retrieve.  This can also be negative to start
     *                      from the end of the list.
     *
     * @return ValkeyGlide|array|false The range of elements between the indexes.
     *
     * @example $valkey_glide->lrange('mylist', 0, -1);  // the whole list
     * @example $valkey_glide->lrange('mylist', -2, -1); // the last two elements in the list.
     */
    public function lrange(string $key, int $start, int $end): ValkeyGlide|array|false;

    /**
     * Remove one or more matching elements from a list.
     *
     * @param string $key   The list to truncate.
     * @param mixed  $value The value to remove.
     * @param int    $count How many elements matching the value to remove.
     *
     * @return ValkeyGlide|int|false The number of elements removed.
     *
     * @see https://valkey.io/commands/lrem
     */
    public function lrem(string $key, mixed $value, int $count = 0): ValkeyGlide|int|false;

    /**
     * Trim a list to a subrange of elements.
     *
     * @param string $key   The list to trim
     * @param int    $start The starting index to keep
     * @param int    $end   The ending index to keep.
     *
     * @return ValkeyGlide|bool true if the list was trimmed.
     *
     * @example $valkey_glide->ltrim('mylist', 0, 3);  // Keep the first four elements
     */
    public function ltrim(string $key, int $start, int $end): ValkeyGlide|bool;

    /**
     * Get one or more string keys.
     *
     * @param array $keys The keys to retrieve
     * @return ValkeyGlide|array|false an array of keys with their values.
     *
     * @example $valkey_glide->mget(['key1', 'key2']);
     */
    public function mget(array $keys): ValkeyGlide|array|false;

    /**
     * Move a key to a different database on the same Valkey instance.
     *
     * @param string $key The key to move
     * @return ValkeyGlide|bool True if the key was moved
     */
    public function move(string $key, int $index): ValkeyGlide|bool;

    /**
     * Atomically transfers one or more keys from the connected instance to a destination instance.
     *
     * On success, the keys are deleted from the source instance (unless COPY is set).
     * The command is atomic and blocks both instances during the transfer.
     *
     * @param string       $host        The destination host.
     * @param int          $port        The destination port.
     * @param string|array $key         The key to migrate, or an array of keys for multi-key migration.
     * @param int          $dstdb       The destination database index.
     * @param int          $timeout     The maximum idle time in milliseconds for the transfer.
     * @param bool         $copy        If true, do not remove the key(s) from the source instance.
     * @param bool         $replace     If true, replace existing key(s) on the destination instance.
     * @param mixed        $credentials Optional authentication: a string password, or
     *                                  an array [username, password] for AUTH2.
     *
     * @return ValkeyGlide|bool|string  Returns true on success, false on failure.
     *                                  With OPT_REPLY_LITERAL enabled, returns "OK" or "NOKEY" on success,
     *                                  false on failure.
     *
     * @see https://valkey.io/commands/migrate
     */
    public function migrate(
        string $host,
        int $port,
        string|array $key,
        int $dstdb,
        int $timeout,
        bool $copy = false,
        bool $replace = false,
        mixed $credentials = null
    ): ValkeyGlide|bool|string;

    /**
     * Set one or more string keys.
     *
     * @param array $key_values An array with keys and their values.
     * @return ValkeyGlide|bool True if the keys could be set.
     *
     * @see https://valkey.io/commands/mset
     *
     * @example $valkey_glide->mSet(['foo' => 'bar', 'baz' => 'bop']);
     */
    public function mset(array $key_values): ValkeyGlide|bool;

    /**
     * Set one or more string keys but only if none of the key exist.
     *
     * @param array $key_values An array of keys with their values.
     *
     * @return ValkeyGlide|bool True if the keys were set and false if not.
     *
     * @see https://valkey.io/commands/msetnx
     *
     * @example $valkey_glide->msetnx(['foo' => 'bar', 'baz' => 'bop']);
     */
    public function msetnx(array $key_values): ValkeyGlide|bool;

    /**
     * Begin a transaction.
     *
     * @param int $value  The type of transaction to start.  This can either be `ValkeyGlide::MULTI` or
     *                    `ValkeyGlide::PIPELINE'.
     *
     * @return ValkeyGlide|bool True if the transaction could be started.
     *
     * @see https://valkey.io/commands/multi
     *
     * @example
     * $valkey_glide->multi();
     * $valkey_glide->set('foo', 'bar');
     * $valkey_glide->get('foo');
     * $valkey_glide->exec();
     */
    public function multi(int $value = ValkeyGlide::MULTI): bool|ValkeyGlide;

    public function object(string $subcommand, string $key): ValkeyGlide|int|string|false;

      /**
     * Remove the expiration from a key.
     *
     * @param string $key The key to operate against.
     *
     * @return ValkeyGlide|bool True if a timeout was removed and false if it was not or the key didn't exist.
     */
    public function persist(string $key): ValkeyGlide|bool;

    /**
     *  Sets an expiration in milliseconds on a given key.  If connected to ValkeyGlide >= 7.0.0
     *  you can pass an optional mode argument that modifies how the command will execute.
     *
     *  @see ValkeyGlide::expire() for a description of the mode argument.
     *
     *  @param string      $key  The key to set an expiration on.
     *  @param int         $timeout  The number of milliseconds after which key will be automatically deleted.
     *  @param string|null $mode  A two character modifier that changes how the
     *                       command works.
     *
     *  @return ValkeyGlide|bool   True if an expiry was set on the key, and false otherwise.
     */
    public function pexpire(string $key, int $timeout, ?string $mode = null): bool;

    /**
     * Set a key's expiration to a specific Unix Timestamp in milliseconds.  If connected to
     * ValkeyGlide >= 7.0.0 you can pass an optional 'mode' argument.
     *
     * @see ValkeyGlide::expire() For a description of the mode argument.
     *
     *  @param string      $key  The key to set an expiration on.
     *  @param int         $timestamp The unix timestamp to expire at.
     *  @param string|null $mode A two character modifier that changes how the
     *                       command works.
     *
     *  @return ValkeyGlide|bool   True if an expiration was set on the key, false otherwise.
     */
    public function pexpireAt(string $key, int $timestamp, ?string $mode = null): ValkeyGlide|bool;

    /**
     * Add one or more elements to a ValkeyGlide HyperLogLog key
     *
     * @see https://valkey.io/commands/pfadd
     *
     * @param string $key      The key in question.
     *
     * @param array  $elements One or more elements to add.
     *
     * @return ValkeyGlide|int Returns 1 if the set was altered, and zero if not.
     */
    public function pfadd(string $key, array $elements): ValkeyGlide|int;

    /**
     * Retrieve the cardinality of a ValkeyGlide HyperLogLog key.
     *
     * @see https://valkey.io/commands/pfcount
     *
     * @param string $key_or_keys Either one key or an array of keys
     *
     * @return ValkeyGlide|int The estimated cardinality of the set.
     */
    public function pfcount(array|string $key_or_keys): ValkeyGlide|int|false;

    /**
     * Merge one or more source HyperLogLog sets into a destination set.
     *
     * @see https://valkey.io/commands/pfmerge
     *
     * @param string $dst     The destination key.
     * @param array  $srckeys One or more source keys.
     *
     * @return ValkeyGlide|bool Always returns true.
     */
    public function pfmerge(string $dst, array $srckeys): ValkeyGlide|bool;

    /**
     * PING the Valkey server with an optional string argument.
     *
     * @see https://valkey.io/commands/ping
     *
     * @param string $message An optional string message that ValkeyGlide will reply with, if passed.
     *
     * @return ValkeyGlide|string|false If passed no message, this command will simply return `true`.
     *                            If a message is passed, it will return the message.
     *
     * @example $valkey_glide->ping();
     * @example $valkey_glide->ping('beep boop');
     */
    public function ping(?string $message = null): ValkeyGlide|string|bool;

    /**
     * Suspend all clients for the specified timeout.
     *
     * All subsequent commands from all clients will be blocked until the timeout expires
     * or CLIENT UNPAUSE is called.
     *
     * @param int         $timeout  The time in milliseconds to pause clients.
     * @param string|null $mode     Optional pause mode: "ALL" (default) pauses all commands,
     *                              "WRITE" pauses only write commands (reads still allowed).
     *
     * @return ValkeyGlide|bool|string  Returns true on success, false on failure.
     *                                  With OPT_REPLY_LITERAL enabled, returns "OK" on success,
     *                                  false on failure.
     *
     * @see https://valkey.io/commands/client-pause
     */
    public function clientPause(int $timeout, ?string $mode = null): ValkeyGlide|bool|string;

    /**
     * Resume processing commands on all clients that were paused by CLIENT PAUSE.
     *
     * @return ValkeyGlide|bool|string  Returns true on success, false on failure.
     *                                  With OPT_REPLY_LITERAL enabled, returns "OK" on success,
     *                                  false on failure.
     *
     * @see https://valkey.io/commands/client-unpause
     */
    public function clientUnpause(): ValkeyGlide|bool|string;

    /**
     * Returns information about the current connection's server-assisted client-side caching state.
     *
     * @return ValkeyGlide|array|false  Returns an associative array with:
     *                                  - "flags" (array): A list of strings representing active tracking flags
     *                                    (e.g., ["off"], ["on", "bcast"]).
     *                                  - "redirect" (int): Client ID for redirection, or -1 if not set.
     *                                  - "prefixes" (array): A list of strings representing key prefixes being
     *                                    tracked. Empty array (not null) when no prefixes are tracked.
     *                                  Returns false on failure.
     *
     * @see https://valkey.io/commands/client-trackinginfo
     */
    public function clientTrackingInfo(): ValkeyGlide|array|false;

    /**
     * Reset the connection's server-side context.
     *
     * @return ValkeyGlide|bool|string  Returns true on success, false on failure.
     *                                  With OPT_REPLY_LITERAL enabled, returns "RESET" on success,
     *                                  false on failure.
     *
     * @see https://valkey.io/commands/reset
     */
    public function reset(): ValkeyGlide|bool|string;

    /**
     * Returns a report about memory problems detected by the server.
     *
     * @return ValkeyGlide|string|false  Returns the memory diagnostic report string.
     *                                   Returns false on failure.
     *
     * @see https://valkey.io/commands/memory-doctor
     */
    public function memoryDoctor(): ValkeyGlide|string|false;

    /**
     * Returns the internal statistics of the memory allocator.
     *
     * @return ValkeyGlide|string|false  Returns the memory allocator statistics string.
     *                                   Returns false on failure.
     *
     * @see https://valkey.io/commands/memory-malloc-stats
     */
    public function memoryMallocStats(): ValkeyGlide|string|false;

    /**
     * Makes the server a replica of the specified primary, or promotes it to a primary.
     *
     * When called with a host and port, the server begins replicating from the specified primary.
     * When called with no arguments (or null host), sends REPLICAOF NO ONE to promote
     * the server to a primary by stopping replication.
     *
     * @param string|null $host The hostname of the primary to replicate, or null to stop replication.
     * @param int         $port The port of the primary to replicate.
     *
     * @return ValkeyGlide|bool|string  Returns true on success, false on failure.
     *                                  With OPT_REPLY_LITERAL enabled, returns "OK" on success,
     *                                  false on failure.
     *
     * @throws ValkeyGlideException If the host is an empty string.
     *
     * @see https://valkey.io/commands/replicaof
     */
    public function replicaof(?string $host = null, int $port = 6379): ValkeyGlide|bool|string;

    /**
     * Starts a coordinated failover from the connected primary to one of its replicas.
     *
     * @param array|null $to Target replica as ['host' => string, 'port' => int], or null for auto-selection.
     * @param bool       $abort If true, aborts an in-progress failover.
     * @param int        $timeout Timeout in milliseconds. 0 means no timeout.
     *
     * @return ValkeyGlide|bool|string  Returns true on success, false on failure.
     *                                  With OPT_REPLY_LITERAL enabled, returns "OK" on success,
     *                                  false on failure.
     *
     * @throws ValkeyGlideException If conflicting parameters are specified (e.g. abort with to/timeout)
     *                              or if the 'to' array is malformed.
     *
     * @see https://valkey.io/commands/failover
     */
    public function failover(?array $to = null, bool $abort = false, int $timeout = 0): ValkeyGlide|bool|string;

    /**
     * Starts a coordinated failover from the connected primary to one of its replicas.
     *
     * @param array|null $to Target replica as ['host' => string, 'port' => int], or null for auto-selection.
     * @param bool       $abort If true, aborts an in-progress failover.
     * @param int        $timeout Timeout in milliseconds. 0 means no timeout.
     *
     * @return ValkeyGlide|bool|string  Returns true on success, false on failure.
     *                                  With OPT_REPLY_LITERAL enabled, returns "OK" on success,
     *                                  false on failure.
     *
     * @see https://valkey.io/commands/memory-purge
     */
    public function memoryPurge(): ValkeyGlide|bool|string;

    /**
     * Returns detailed memory consumption statistics of the server.
     *
     * @return ValkeyGlide|array|false  Returns an associative array containing memory usage statistics.
     *                                  Returns false on failure.
     *
     * @see https://valkey.io/commands/memory-stats
     */
    public function memoryStats(): ValkeyGlide|array|false;

    /**
     * Returns the latency spike time series for the specified event.
     *
     * @param string $event The name of the event to get latency history for.
     *
     * @return ValkeyGlide|array|false  Returns an array of [timestamp, duration_ms] pairs,
     *                                  or an empty array if the event does not exist.
     *                                  Returns false on failure.
     *
     * @see https://valkey.io/commands/latency-history
     */
    public function latencyHistory(string $event): ValkeyGlide|array|false;

    /**
     * Reports the latest latency events logged by the server.
     *
     * @return ValkeyGlide|array|false  Returns an array of [event_name, timestamp, duration_ms, max_duration_ms]
     *                                  entries for each event that has recorded latency spikes.
     *                                  Returns false on failure.
     *
     * @see https://valkey.io/commands/latency-latest
     */
    public function latencyLatest(): ValkeyGlide|array|false;

    /**
     * Resets the latency spike time series for the specified events, or all events if none specified.
     *
     * @return ValkeyGlide|int|false  Returns the number of events that were reset.
     *                                Returns false on failure.
     *
     * @see https://valkey.io/commands/latency-reset
     */
    public function latencyReset(string ...$events): ValkeyGlide|int|false;

    /**
     * Enter into pipeline mode.
     *
     * Pipeline mode is the highest performance way to send many commands to ValkeyGlide
     * as they are aggregated into one stream of commands and then all sent at once
     * when the user calls ValkeyGlide::exec().
     *
     * NOTE:  That this is shorthand for ValkeyGlide::multi(ValkeyGlide::PIPELINE)
     *
     * @return ValkeyGlide The Valkey object is returned, to facilitate method chaining.
     *
     * @example
     * $valkey_glide->pipeline()
     *       ->set('foo', 'bar')
     *       ->del('mylist')
     *       ->rpush('mylist', 'a', 'b', 'c')
     *       ->exec();
     */
    public function pipeline(): bool|ValkeyGlide;

    /**
     * Set a key with an expiration time in milliseconds
     *
     * @param string $key    The key to set
     * @param int    $expire The TTL to set, in milliseconds.
     * @param mixed  $value  The value to set the key to.
     *
     * @return ValkeyGlide|bool True if the key could be set.
     *
     * @example $valkey_glide->psetex('mykey', 1000, 'myval');
     */
    public function psetex(string $key, int $expire, mixed $value): ValkeyGlide|bool;

    /**
     * Subscribe to one or more glob-style patterns
     *
     * @param array     $patterns One or more patterns to subscribe to.
     * @param callable  $cb       A callback with the following prototype:
     *
     *                            <code>
     *                            function ($valkey_glide, $channel, $message, $pattern) { }
     *                            </code>
     *
     *                            $pattern is the subscribed pattern that matched, and $channel
     *                            the channel the message was published to. With
     *                            OPT_PSUBSCRIBE_PHPREDIS_ORDER set, the callback gets the
     *                            PHPRedis order instead:
     *
     *                            <code>
     *                            function ($valkey_glide, $pattern, $channel, $message) { }
     *                            </code>
     *
     *                            Without that option, psubscribe() raises E_DEPRECATED: the
     *                            PHPRedis order becomes the only one in 2.0.
     *
     * @see https://valkey.io/commands/psubscribe
     *
     * @example
     * $valkey_glide->setOption(ValkeyGlide::OPT_PSUBSCRIBE_PHPREDIS_ORDER, true);
     * $valkey_glide->psubscribe(['news.*'], function ($valkey_glide, $pattern, $channel, $message) {
     *     echo "[$pattern] $channel: $message\n";
     * });
     *
     * @return bool True if we were subscribed.
     */
    public function psubscribe(array $patterns, callable $cb): bool;

    /**
     * Get a keys time to live in milliseconds.
     *
     * @param string $key The key to check.
     *
     * @return ValkeyGlide|int|false The key's TTL or one of two special values if it has none.
     *                         <code>
     *                         -1 - The key has no TTL.
     *                         -2 - The key did not exist.
     *                         </code>
     *
     * @see https://valkey.io/commands/pttl
     *
     * @example $valkey_glide->pttl('ttl-key');
     */
    public function pttl(string $key): ValkeyGlide|int|false;

    /**
     * Publish a message to a pubsub channel
     *
     * @see https://valkey.io/commands/publish
     *
     * @param string $channel The channel to publish to.
     * @param string $message The message itself.
     *
     * @return ValkeyGlide|int The number of subscribed clients to the given channel.
     */
    public function publish(string $channel, string $message): int;

    /**
     * Inspect the state of the Pub/Sub subsystem.
     *
     * PHPRedis-compatible generic entry point for the PUBSUB command family.
     *
     * @param string $command The PUBSUB subcommand (case-insensitive). One of:
     *                        <code>"channels"</code>, <code>"numsub"</code>, <code>"numpat"</code>,
     *                        <code>"shardchannels"</code>, <code>"shardnumsub"</code>.
     * @param mixed  $arg     Depends on the subcommand:
     *                        <code>
     *                        channels / shardchannels - optional glob-style pattern string.
     *                        numsub / shardnumsub      - array of channel names.
     *                        numpat                    - no argument.
     *                        </code>
     *
     * @return mixed For <code>channels</code>/<code>shardchannels</code> an array of active
     *               channels; for <code>numsub</code>/<code>shardnumsub</code> a flat array of
     *               channel/count pairs; for <code>numpat</code> an integer.
     *
     * @see https://valkey.io/commands/pubsub-shardchannels/
     * @see https://valkey.io/commands/pubsub-shardnumsub/
     *
     * @example $valkey_glide->pubsub('shardchannels', 'news.*');
     */
    public function pubsub(string $command, mixed $arg = null): mixed;

    /**
     * Unsubscribe from one or more channels by pattern
     *
     * @see https://valkey.io/commands/punsubscribe
     * @see https://valkey.io/commands/subscribe
     * @see ValkeyGlide::subscribe()
     *
     * @param array $patterns One or more glob-style patterns of channel names.
     *
     * @return ValkeyGlide|array|bool  The array of subscribed patterns or false on failure.
     */
    public function punsubscribe(?array $patterns = null): bool;

    /**
     * Pop one or more elements from the end of a list.
     *
     * @param string $key   A Valkey LIST key name.
     * @param int    $count The maximum number of elements to pop at once.
     *                      NOTE:  The `count` argument requires ValkeyGlide >= 6.2.0
     *
     * @return ValkeyGlide|array|string|bool One or more popped elements or false if all were empty.
     *
     * @see https://valkey.io/commands/rpop
     *
     * @example $valkey_glide->rPop('mylist');
     * @example $valkey_glide->rPop('mylist', 4);
     */
    public function rPop(string $key, int $count = 0): ValkeyGlide|array|string|bool;

    /**
     * Return a random key from the current database
     *
     * @see https://valkey.io/commands/randomkey
     *
     * @return ValkeyGlide|string|false A random key name or false if no keys exist
     *
     */
    public function randomKey(): ValkeyGlide|string|false;

    /**
     * Execute any arbitrary ValkeyGlide command by name.
     *
     * @param string $command The command to execute
     * @param mixed  $args    One or more arguments to pass to the command.
     *
     * @return mixed Can return any number of things depending on command executed.
     *
     * @example $valkey_glide->rawCommand('del', 'mystring', 'mylist');
     * @example $valkey_glide->rawCommand('set', 'mystring', 'myvalue');
     * @example $valkey_glide->rawCommand('rpush', 'mylist', 'one', 'two', 'three');
     */
    public function rawcommand(string $command, mixed ...$args): mixed;

    /**
     * Unconditionally rename a key from $old_name to $new_name
     *
     * @see https://valkey.io/commands/rename
     *
     * @param string $old_name The original name of the key
     * @param string $new_name The new name for the key
     *
     * @return ValkeyGlide|bool True if the key was renamed or false if not.
     */
    public function rename(string $old_name, string $new_name): ValkeyGlide|bool;

    /**
     * Renames $key_src to $key_dst but only if newkey does not exist.
     *
     * @see https://valkey.io/commands/renamenx
     *
     * @param string $key_src The source key name
     * @param string $key_dst The destination key name.
     *
     * @return ValkeyGlide|bool True if the key was renamed, false if not.
     *
     * @example
     * $valkey_glide->set('src', 'src_key');
     * $valkey_glide->set('existing-dst', 'i_exist');
     *
     * $valkey_glide->renamenx('src', 'dst');
     * $valkey_glide->renamenx('dst', 'existing-dst');
     */
    public function renameNx(string $key_src, string $key_dst): ValkeyGlide|bool;

    /**
     * Restore a key by the binary payload generated by the DUMP command.
     *
     * @param string $key     The name of the key you wish to create.
     * @param int    $ttl     What ValkeyGlide should set the key's TTL (in milliseconds) to once it is created.
     *                        Zero means no TTL at all.
     * @param string $value   The serialized binary value of the string (generated by DUMP).
     * @param array  $options An array of additional options that modifies how the command operates.
     *
     *                        <code>
     *                        $options = [
     *                            'ABSTTL'          # If this is present, the `$ttl` provided by the user should
     *                                              # be an absolute timestamp, in milliseconds()
     *
     *                            'REPLACE'         # This flag instructs ValkeyGlide to store the key even if a key with
     *                                              # that name already exists.
     *
     *                            'IDLETIME' => int # Tells ValkeyGlide to set the keys internal 'idletime' value to a
     *                                              # specific number (see the ValkeyGlide command OBJECT for more info).
     *                            'FREQ'     => int # Tells ValkeyGlide to set the keys internal 'FREQ' value to a specific
     *                                              # number (this relates to ValkeyGlide' LFU eviction algorithm).
     *                        ];
     *                        </code>
     *
     * @return ValkeyGlide|bool     True if the key was stored, false if not.
     *
     * @see https://valkey.io/commands/restore
     * @see https://valkey.io/commands/dump
     * @see ValkeyGlide::dump()
     *
     * @example
     * $valkey_glide->sAdd('captains', 'Janeway', 'Picard', 'Sisko', 'Kirk', 'Archer');
     * $serialized = $valkey_glide->dump('captains');
     *
     * $valkey_glide->restore('captains-backup', 0, $serialized);
     */
    public function restore(string $key, int $ttl, string $value, ?array $options = null): ValkeyGlide|bool;

    /**
     * Add one or more values to a ValkeyGlide SET key.
     *
     * @param string $key           The key name
     * @param mixed  $member        A value to add to the set.
     * @param mixed  $other_members One or more additional values to add
     *
     * @return ValkeyGlide|int|false The number of values added to the set.
     *
     * @see https://valkey.io/commands/sadd
     *
     * @example
     * $valkey_glide->del('myset');
     *
     * $valkey_glide->sadd('myset', 'foo', 'bar', 'baz');
     * $valkey_glide->sadd('myset', 'foo', 'new');
     */
    public function sAdd(string $key, mixed $value, mixed ...$other_values): ValkeyGlide|int|false;

    /**
     * Given one or more ValkeyGlide SETS, this command returns all of the members from the first
     * set that are not in any subsequent set.
     *
     * @param string $key        The first set
     * @param string $other_keys One or more additional sets
     *
     * @return ValkeyGlide|array|false Returns the elements from keys 2..N that don't exist in the
     *                           first sorted set, or false on failure.
     *
     * @see https://valkey.io/commands/sdiff
     *
     * @example
     * $valkey_glide->pipeline()
     *       ->del('set1', 'set2', 'set3')
     *       ->sadd('set1', 'apple', 'banana', 'carrot', 'date')
     *       ->sadd('set2', 'carrot')
     *       ->sadd('set3', 'apple', 'carrot', 'eggplant')
     *       ->exec();
     *
     * $valkey_glide->sdiff('set1', 'set2', 'set3');
     */
    public function sDiff(string $key, string ...$other_keys): ValkeyGlide|array|false;

    /**
     * This method performs the same operation as SDIFF except it stores the resulting diff
     * values in a specified destination key.
     *
     * @see https://valkey.io/commands/sdiffstore
     * @see ValkeyGlide::sdiff()
     *
     * @param string $dst The key where to store the result
     * @param string $key The first key to perform the DIFF on
     * @param string $other_keys One or more additional keys.
     *
     * @return ValkeyGlide|int|false The number of values stored in the destination set or false on failure.
     */
    public function sDiffStore(string $dst, string $key, string ...$other_keys): ValkeyGlide|int|false;

    /**
     * Given one or more ValkeyGlide SET keys, this command will return all of the elements that are
     * in every one.
     *
     * @see https://valkey.io/commands/sinter
     *
     * @param string $key        The first SET key to intersect.
     * @param string $other_keys One or more ValkeyGlide SET keys.
     *
     * @example
     * <code>
     * $valkey_glide->pipeline()
     *       ->del('alice_likes', 'bob_likes', 'bill_likes')
     *       ->sadd('alice_likes', 'asparagus', 'broccoli', 'carrot', 'potato')
     *       ->sadd('bob_likes', 'asparagus', 'carrot', 'potato')
     *       ->sadd('bill_likes', 'broccoli', 'potato')
     *       ->exec();
     *
     * var_dump($valkey_glide->sinter('alice_likes', 'bob_likes', 'bill_likes'));
     * </code>
     */
    public function sInter(array|string $key, string ...$other_keys): ValkeyGlide|array|false;

    /**
     * Compute the intersection of one or more sets and return the cardinality of the result.
     *
     * @param array $keys  One or more set key names.
     * @param int   $limit A maximum cardinality to return.  This is useful to put an upper bound
     *                     on the amount of work ValkeyGlide will do.
     *
     * @return ValkeyGlide|int|false The
     *
     * @see https://valkey.io/commands/sintercard
     *
     * @example
     * <code>
     * $valkey_glide->sAdd('set1', 'apple', 'pear', 'banana', 'carrot');
     * $valkey_glide->sAdd('set2', 'apple',         'banana');
     * $valkey_glide->sAdd('set3',          'pear', 'banana');
     *
     * $valkey_glide->sInterCard(['set1', 'set2', 'set3']);
     * </code>
     */
    public function sintercard(array $keys, int $limit = -1): ValkeyGlide|int|false;

    /**
     * Perform the intersection of one or more ValkeyGlide SETs, storing the result in a destination
     * key, rather than returning them.
     *
     * @param array|string $key_or_keys Either a string key, or an array of keys (with at least two
     *                                  elements, consisting of the destination key name and one
     *                                  or more source keys names.
     * @param string       $other_keys  If the first argument was a string, subsequent arguments should
     *                                  be source key names.
     *
     * @return ValkeyGlide|int|false          The number of values stored in the destination key or false on failure.
     *
     * @see https://valkey.io/commands/sinterstore
     * @see ValkeyGlide::sinter()
     * <code>
     * @example $valkey_glide->sInterStore(['dst', 'src1', 'src2', 'src3']);
     * @example $valkey_glide->sInterStore('dst', 'src1', 'src'2', 'src3');
     * </code>
     */
    public function sInterStore(array|string $key, string ...$other_keys): ValkeyGlide|int|false;

    /**
     * Retrieve every member from a set key.
     *
     * @param string $key The set name.
     *
     * @return ValkeyGlide|array|false Every element in the set or false on failure.
     *
     * @see https://valkey.io/commands/smembers
     *
     * @example
     * $valkey_glide->sAdd('tng-crew', ...['Picard', 'Riker', 'Data', 'Worf', 'La Forge', 'Troi', 'Crusher', 'Broccoli']);
     * $valkey_glide->sMembers('tng-crew');
     */
    public function sMembers(string $key): ValkeyGlide|array|false;

    /**
     * Check if one or more values are members of a set.
     *
     * @see https://valkey.io/commands/smismember
     * @see https://valkey.io/commands/smember
     * @see ValkeyGlide::smember()
     *
     * @param string $key           The set to query.
     * @param string $member        The first value to test if exists in the set.
     * @param string $other_members Any number of additional values to check.
     *
     * @return ValkeyGlide|array|false An array of integers representing whether each passed value
     *                           was a member of the set.
     *
     * @example
     * $valkey_glide->sAdd('ds9-crew', ...["Sisko", "Kira", "Dax", "Worf", "Bashir", "O'Brien"]);
     * $members = $valkey_glide->sMIsMember('ds9-crew', ...['Sisko', 'Picard', 'Data', 'Worf']);
     */
    public function sMisMember(string $key, string $member, string ...$other_members): ValkeyGlide|array|false;

    /**
     * Pop a member from one set and push it onto another.  This command will create the
     * destination set if it does not currently exist.
     *
     * @see https://valkey.io/commands/smove
     *
     * @param string $src   The source set.
     * @param string $dst   The destination set.
     * @param mixed  $value The member you wish to move.
     *
     * @return ValkeyGlide|bool   True if the member was moved, and false if it wasn't in the set.
     *
     * @example
     * $valkey_glide->sAdd('numbers', 'zero', 'one', 'two', 'three', 'four');
     * $valkey_glide->sMove('numbers', 'evens', 'zero');
     * $valkey_glide->sMove('numbers', 'evens', 'two');
     * $valkey_glide->sMove('numbers', 'evens', 'four');
     */
    public function sMove(string $src, string $dst, mixed $value): ValkeyGlide|bool;

    /**
     * Remove one or more elements from a set.
     *
     * @see https://valkey.io/commands/spop
     *
     * @param string $key    The set in question.
     * @param int    $count  An optional number of members to pop.   This defaults to
     *                       removing one element.
     *
     * @example
     * $valkey_glide->del('numbers', 'evens');
     * $valkey_glide->sAdd('numbers', 'zero', 'one', 'two', 'three', 'four');
     * $valkey_glide->sPop('numbers');
     */
    public function sPop(string $key, int $count = 0): ValkeyGlide|string|array|false;

    /**
     * Retrieve one or more random members of a set.
     *
     * @param string $key   The set to query.
     * @param int    $count An optional count of members to return.
     *
     *                      If this value is positive, ValkeyGlide will return *up to* the requested
     *                      number but with unique elements that will never repeat.  This means
     *                      you may receive fewer then `$count` replies.
     *
     *                      If the number is negative, ValkeyGlide will return the exact number requested
     *                      but the result may contain duplicate elements.
     *
     * @return ValkeyGlide|array|string|false One or more random members or false on failure.
     *
     * @see https://valkey.io/commands/srandmember
     *
     * @example $valkey_glide->sRandMember('myset');
     * @example $valkey_glide->sRandMember('myset', 10);
     * @example $valkey_glide->sRandMember('myset', -10);
     */
    public function sRandMember(string $key, int $count = 0): mixed;

    /**
     * Returns the union of one or more ValkeyGlide SET keys.
     *
     * @see https://valkey.io/commands/sunion
     *
     * @param string $key         The first SET to do a union with
     * @param string $other_keys  One or more subsequent keys
     *
     * @return ValkeyGlide|array|false  The union of the one or more input sets or false on failure.
     *
     * @example $valkey_glide->sunion('set1', 'set2');
     */
    public function sUnion(string $key, string ...$other_keys): ValkeyGlide|array|false;

    /**
     * Perform a union of one or more ValkeyGlide SET keys and store the result in a new set
     *
     * @see https://valkey.io/commands/sunionstore
     * @see ValkeyGlide::sunion()
     *
     * @param string $dst        The destination key
     * @param string $key        The first source key
     * @param string $other_keys One or more additional source keys
     *
     * @return ValkeyGlide|int|false   The number of elements stored in the destination SET or
     *                           false on failure.
     */
    public function sUnionStore(string $dst, string $key, string ...$other_keys): ValkeyGlide|int|false;

       /**
     * Incrementally scan the ValkeyGlide keyspace, with optional pattern and type matching.
     *
     * A note about ValkeyGlide::SCAN_NORETRY and ValkeyGlide::SCAN_RETRY.
     *
     * For convenience, PhpValkeyGlide can retry SCAN commands itself when ValkeyGlide returns an empty array of
     * keys with a nonzero iterator.  This can happen when matching against a pattern that very few
     * keys match inside a key space with a great many keys.  The following example demonstrates how
     * to use ValkeyGlide::scan() with the option disabled and enabled.
     *
     * @param string    $iterator The cursor returned by ValkeyGlide for every subsequent call to SCAN.  On
     *                         the initial invocation of the call, it should be initialized by the
     *                         caller to NULL.  Each time SCAN is invoked, the iterator will be
     *                         updated to a new number, until finally ValkeyGlide will set the value to
     *                         "0", indicating that the scan is complete.  Calling scan() again with
     *                         the "0" iterator starts a new scan and raises E_DEPRECATED; with
     *                         OPT_SCAN set to SCAN_FINISHED_FALSE it returns false and leaves the
     *                         iterator unchanged instead.  Pass NULL to start a new scan.  An int 0
     *                         is treated as a finished scan; other ints are rejected with a warning.
     *
     * @param string|null $pattern An optional glob-style pattern for matching key names.  If passed as
     *                         NULL, it is the equivalent of sending '*' (match every key).
     *
     * @param int    $count    A hint to Valkey that tells it how many keys to return in a single
     *                         call to SCAN.  The larger the number, the longer ValkeyGlide may block
     *                         clients while iterating the key space.
     *
     * @param string $type     An optional argument to specify which key types to scan (e.g.
     *                         'STRING', 'LIST', 'SET')
     *
     * @throws ValkeyGlideException In multi() or pipeline(), where SCAN commands can't be
     *                              queued. The batch stays open: call exec() or discard().
     *
     * @return array|false     An array of keys, or false on failure, which also sets the iterator to
     *                         "0".  With OPT_SCAN set to SCAN_FINISHED_FALSE, scan() also returns
     *                         false for the finished "0" iterator.  Note that it is possible for
     *                         ValkeyGlide to return zero keys before having scanned the entire key
     *                         space, so the caller should instead continue to SCAN until the iterator
     *                         is "0".
     *
     * @see https://valkey.io/commands/scan
     *
     * @example
     * $valkey_glide = new ValkeyGlide(['host' => 'localhost']);
     *
     *
     * $it = null;
     *
     * // Without ValkeyGlide::SCAN_RETRY a page may be empty while the iterator is nonzero.  The scan
     * // is finished when the iterator is "0".  False means the page failed, which also sets the
     * // iterator to "0".
     * do {
     *     $keys = $valkey_glide->scan($it, '*zorg*');
     *     if ($keys === false) {
     *         break;
     *     }
     *
     *     foreach ($keys as $key) {
     *         echo "KEY: $key\n";
     *     }
     * } while ($it != "0");
     *
     * $it = null;
     *
     * // When ValkeyGlide::SCAN_RETRY is enabled, we will never receive an empty array of keys when
     * // the iterator is nonzero.  The same loop works.
     * $valkey_glide->setOption(ValkeyGlide::OPT_SCAN, ValkeyGlide::SCAN_RETRY);
     * do {
     *     $keys = $valkey_glide->scan($it, '*zorg*');
     *     if ($keys === false) {
     *         break;
     *     }
     *
     *     foreach ($keys as $key) {
     *         echo "KEY: $key\n";
     *     }
     * } while ($it != "0");
     */
    public function scan(null|string &$iterator, ?string $pattern = null, int $count = 0, ?string $type = null): array|false;

    /**
     * Retrieve the number of members in a ValkeyGlide set.
     *
     * @param string $key The set to get the cardinality of.
     *
     * @return ValkeyGlide|int|false The cardinality of the set or false on failure.
     *
     * @see https://valkey.io/commands/scard
     *
     * @example $valkey_glide->scard('set');
     */
    public function scard(string $key): ValkeyGlide|int|false;

    /**
     * TODO: Provide support for OK string https://github.com/valkey-io/valkey-glide-php/issues/118
     */

    /**
     * Check if scripts exist in the script cache by their SHA1 digests.
     *
     * @see https://valkey.io/commands/script-exists
     *
     * @param array $sha1s Array of SHA1 digests to check
     *
     * @return ValkeyGlide|array|false Array of booleans indicating existence
     */
    public function scriptExists(array $sha1s): ValkeyGlide|array|false;

    /**
     * Flush the Lua scripts cache.
     *
     * @see https://valkey.io/commands/script-flush
     *
     * @param string|null $mode Optional flush mode: "SYNC" or "ASYNC"
     *
     * @return bool True on success
     */
    public function scriptFlush(?string $mode = null): bool;

    /**
     * Kill the currently executing Lua script.
     *
     * @see https://valkey.io/commands/script-kill
     *
     * @return bool True on success
     */
    public function scriptKill(): bool;

    /**
     * Show the source code of a script by its SHA1 digest.
     *
     * @see https://valkey.io/commands/script-show
     *
     * @param string $sha1 The SHA1 digest of the script
     *
     * @return ValkeyGlide|string|false The script source code
     */
    public function scriptShow(string $sha1): ValkeyGlide|string|false;

    /**
     * Execute a generic SCRIPT command.
     *
     * This method provides a unified interface for all SCRIPT operations.
     * It accepts an operation string and variable arguments.
     *
     * @param string $operation The SCRIPT operation to execute (FLUSH, KILL, EXISTS, SHOW, LOAD)
     * @param member $args Variable arguments for the operation
     *
     * @return ValkeyGlide|bool|string|array The result depends on the operation
     *
     * @see https://valkey.io/commands/script
     */
    public function script(string $operation, mixed ...$args): ValkeyGlide|bool|string|array;

    /**
     * Load a function library to Valkey.
     *
     * @see https://valkey.io/commands/function-load
     *
     * @param string $code The source code implementing the library
     * @param bool $replace Whether to overwrite existing library with same name
     *
     * @return ValkeyGlide|string|false The library name that was loaded
     */
    public function functionLoad(string $code, bool $replace = false): ValkeyGlide|string|false;

    /**
     * List function libraries.
     *
     * @param string|null $library_name Optional pattern for matching library names
     * @see https://valkey.io/commands/function-list
     *
     * @return ValkeyGlide|array|false Array of library information
     */
    public function functionList(?string $library_name = null): ValkeyGlide|array|false;

    /**
     * Delete all function libraries.
     *
     * @see https://valkey.io/commands/function-flush
     *
     * @return ValkeyGlide|bool Returns true on success
     */
    public function functionFlush(): ValkeyGlide|bool;

    /**
     * Delete a function library.
     *
     * @see https://valkey.io/commands/function-delete
     *
     * @param string $library_name The library name to delete
     *
     * @return ValkeyGlide|bool Returns true on success
     */
    public function functionDelete(string $library_name): ValkeyGlide|bool;

    /**
     * Return serialized payload of all loaded libraries.
     *
     * @see https://valkey.io/commands/function-dump
     *
     * @return ValkeyGlide|string|false The serialized payload
     */
    public function functionDump(): ValkeyGlide|string|false;

    /**
     * Restore libraries from serialized payload.
     *
     * @see https://valkey.io/commands/function-restore
     *
     * @param string $payload The serialized data from functionDump
     *
     * @return ValkeyGlide|bool Returns true on success
     */
    public function functionRestore(string $payload): ValkeyGlide|bool;

    /**
     * Kill currently executing function.
     *
     * @see https://valkey.io/commands/function-kill
     *
     * @return ValkeyGlide|bool Returns true on success
     */
    public function functionKill(): ValkeyGlide|bool;

    /**
     * Get information about currently running function and available engines.
     *
     * @see https://valkey.io/commands/function-stats
     *
     * @return ValkeyGlide|array|false Function execution statistics
     */
    public function functionStats(): ValkeyGlide|array|false;

    /**
     * Select a specific ValkeyGlide database.
     *
     * @param int $db The database to select.  Note that by default ValkeyGlide has 16 databases (0-15).
     *
     * @return ValkeyGlide|bool true on success and false on failure
     *
     * @see https://valkey.io/commands/select
     *
     * @example $valkey_glide->select(1);
     */
    public function select(int $db): ValkeyGlide|bool;

    /**
     * Create or set a ValkeyGlide STRING key to a value.
     *
     * @param string    $key     The key name to set.
     * @param mixed     $value   The value to set the key to.
     * @param array|int $options Either an array with options for how to perform the set or an
     *                           integer with an expiration.  If an expiration is set PhpValkeyGlide
     *                           will actually send the `SETEX` command.
     *
     * OPTION                         DESCRIPTION
     * ------------                   --------------------------------------------------------------
     * ['EX' => 60]                   expire 60 seconds.
     * ['PX' => 6000]                 expire in 6000 milliseconds.
     * ['EXAT' => time() + 10]        expire in 10 seconds.
     * ['PXAT' => time()*1000 + 1000] expire in 1 second.
     * ['KEEPTTL']                    ValkeyGlide will not update the key's current TTL.
     * ['XX']                         Only set the key if it already exists.
     * ['NX']                         Only set the key if it doesn't exist.
     * ['GET']                        Instead of returning `+OK` return the previous value of the
     *                                key or NULL if the key didn't exist.
     * ['IFEQ' => 'value']            Only set the key if its current value equals `value`.
     *                                Since Valkey 8.1.0. Does not set a missing key. `value`
     *                                must be a string. Not supported when compression is enabled.
     * ['IFNE' => 'value']            Only set the key if its current value differs from `value`.
     *                                Since Valkey 9.2.0. Sets a missing key. `value` must be a
     *                                string. Not supported when compression is enabled.
     *
     * IFEQ and IFNE can't be combined; the server rejects the command. Unknown options are
     * deprecated: they are ignored and emit `E_DEPRECATED`.
     *
     * @return ValkeyGlide|string|bool True if the key was set or false on failure.
     *
     * @see https://valkey.io/commands/set
     * @see https://valkey.io/commands/setex
     * @see https://glide.valkey.io/concepts/client-features/compression/
     *
     * @example $valkey_glide->set('key', 'value');
     * @example $valkey_glide->set('key', 'new', ['IFNE' => 'old']);
     * @example $valkey_glide->set('key', 'expires_in_60_seconds', 60);
     */
    public function set(string $key, mixed $value, mixed $options = null): ValkeyGlide|string|bool;

    /**
     * Set a specific bit in a ValkeyGlide string to zero or one
     *
     * Not supported when compression is enabled.
     *
     * @see https://valkey.io/commands/setbit
     * @see https://glide.valkey.io/concepts/client-features/compression/
     *
     * @param string $key    The ValkeyGlide STRING key to modify
     * @param bool   $value  Whether to set the bit to zero or one.
     *
     * @return ValkeyGlide|int|false The original value of the bit or false on failure.
     *
     * @example
     * $valkey_glide->set('foo', 'bar');
     * $valkey_glide->setbit('foo', 7, 1);
     */
    public function setBit(string $key, int $idx, bool $value): ValkeyGlide|int|false;

    /**
     * Update or append to a ValkeyGlide string at a specific starting index
     *
     * Not supported when compression is enabled.
     *
     * @see https://valkey.io/commands/setrange
     * @see https://glide.valkey.io/concepts/client-features/compression/
     *
     * @param string $key    The key to update
     * @param int    $index  Where to insert the provided value
     * @param string $value  The value to copy into the string.
     *
     * @return ValkeyGlide|int|false The new length of the string or false on failure
     *
     * @example
     * $valkey_glide->set('message', 'Hello World');
     * $valkey_glide->setRange('message', 6, 'ValkeyGlide');
     */
    public function setRange(string $key, int $index, string $value): ValkeyGlide|int|false;

    /**
     * Set a ValkeyGlide STRING key with a specific expiration in seconds.
     *
     * @param string $key     The name of the key to set.
     * @param int    $expire  The key's expiration in seconds.
     * @param mixed  $value   The value to set the key.
     *
     * @return ValkeyGlide|bool True on success or false on failure.
     *
     * @example $valkey_glide->setex('60s-ttl', 60, 'some-value');
     */
    public function setex(string $key, int $expire, mixed $value);

    /**
     * Set a key to a value, but only if that key does not already exist.
     *
     * @see https://valkey.io/commands/setnx
     *
     * @param string $key   The key name to set.
     * @param mixed  $value What to set the key to.
     *
     * @return ValkeyGlide|bool Returns true if the key was set and false otherwise.
     *
     * @example $valkey_glide->setnx('existing-key', 'existing-value');
     * @example $valkey_glide->setnx('new-key', 'new-value');
     */
    public function setnx(string $key, mixed $value): ValkeyGlide|bool;

    /**
     * Check whether a given value is the member of a ValkeyGlide SET.
     *
     * @param string $key   The Valkey set to check.
     * @param mixed  $value The value to test.
     *
     * @return ValkeyGlide|bool True if the member exists and false if not.
     *
     * @example $valkey_glide->sismember('myset', 'mem1', 'mem2');
     */
    public function sismember(string $key, mixed $value): ValkeyGlide|bool;

    /**
     * Returns whether a given value is a member of a set,
     * or null if the key does not exist.
     *
     * @see https://valkey.io/commands/sismember/
     *
     * @since Valkey 9.2
     *
     * @param string $key   The Valkey set to check.
     * @param mixed  $value The value to test.
     *
     * @return ValkeyGlide|bool|null True if the member exists, false if the key exists but the
     *                               member does not, null if the key does not exist.
     *
     * @example $valkey_glide->sIsMemberIfExists('myset', 'mem1');
     */
    public function sIsMemberIfExists(string $key, mixed $value): ValkeyGlide|bool|null;

    /**
     * Update one or more keys last modified metadata.
     *
     * @see https://valkey.io/commands/touch/
     *
     * @param array|string $key    Either the first key or if passed as the only argument
     *                             an array of keys.
     * @param string $more_keys    One or more keys to send to the command.
     *
     * @return ValkeyGlide|int|false     This command returns the number of keys that exist and
     *                             had their last modified time reset
     */
    public function touch(array|string $key_or_array, string ...$more_keys): ValkeyGlide|int|false;

    /**
     * Sort the contents of a ValkeyGlide key in various ways.
     *
     * @see https://valkey.io/commands/sort/
     *
     * @param string $key     The key you wish to sort
     * @param array  $options Various options controlling how you would like the
     *                        data sorted.  See blow for a detailed description
     *                        of this options array.
     *
     * @return mixed This command can either return an array with the sorted data
     *               or the number of elements placed in a destination set when
     *               using the STORE option.
     *
     * @example
     * $options = [
     *     'SORT'  => 'ASC'|| 'DESC' // Sort in descending or descending order.
     *     'ALPHA' => true || false  // Whether to sort alphanumerically.
     *     'LIMIT' => [0, 10]        // Return a subset of the data at offset, count
     *     'BY'    => 'weight_*'     // For each element in the key, read data from the
     *                                  external key weight_* and sort based on that value.
     *     'GET'   => 'weight_*'     // For each element in the source key, retrieve the
     *                                  data from key weight_* and return that in the result
     *                                  rather than the source keys' element.  This can
     *                                  be used in combination with 'BY'
     * ];
     */
    public function sort(string $key, ?array $options = null): mixed;

    /**
     * This is simply a read-only variant of the sort command
     *
     * @see ValkeyGlide::sort()
     */
    public function sort_ro(string $key, ?array $options = null): mixed;

    /**
     * Remove one or more values from a ValkeyGlide SET key.
     *
     * @see https://valkey.io/commands/srem
     *
     * @param string $key         The ValkeyGlide SET key in question.
     * @param mixed  $value       The first value to remove.
     * @param mixed  $more_values One or more additional values to remove.
     *
     * @return ValkeyGlide|int|false    The number of values removed from the set or false on failure.
     *
     * @example $valkey_glide->sRem('set1', 'mem1', 'mem2', 'not-in-set');
     */
    public function srem(string $key, mixed $value, mixed ...$other_values): ValkeyGlide|int|false;

    /**
     * Scan the members of a Valkey SET key.
     *
     * @see https://valkey.io/commands/sscan
     * @see https://valkey.io/commands/scan
     *
     * @param string $key       The ValkeyGlide SET key in question.
     * @param string $iterator  A reference to an iterator which should be initialized to NULL that
     *                          PhpValkeyGlide will update with the value returned from ValkeyGlide after each
     *                          subsequent call to SSCAN.  Once this cursor is "0" you know all
     *                          members have been traversed.  Calling sscan() again with the "0" iterator
     *                          starts a new scan and raises E_DEPRECATED; with OPT_SCAN set to
     *                          SCAN_FINISHED_FALSE it returns false and leaves the iterator unchanged
     *                          instead.  Pass NULL to start a new scan.  An int 0 is treated as a finished
     *                          scan; other ints are rejected with a warning.
     * @param string|null $pattern An optional glob style pattern to match against, so ValkeyGlide only
     *                          returns the subset of members matching this pattern.
     * @param int    $count     A hint to ValkeyGlide as to how many members it should scan in one command
     *                          before returning members for that iteration.
     *
     * @throws ValkeyGlideException In multi() or pipeline(), where SCAN commands can't be
     *                              queued. The batch stays open: call exec() or discard().
     *
     * @return array|false An array of members, or false on failure, which also sets the iterator to
     *                     "0".  With OPT_SCAN set to SCAN_FINISHED_FALSE, sscan() also returns false for
     *                     the finished "0" iterator.
     *
     * @example
     * $valkey_glide->del('myset');
     * for ($i = 0; $i < 10000; $i++) {
     *     $valkey_glide->sAdd('myset', "member:$i");
     * }
     * $valkey_glide->sadd('myset', 'foofoo');
     *
     * $scanned = 0;
     * $it = null;
     *
     * // Without ValkeyGlide::SCAN_RETRY we may receive empty results and
     * // a nonzero iterator.  The scan is finished when the iterator is "0".
     * // False means the page failed, which also sets the iterator to "0".
     * do {
     *     // Scan members containing '5'
     *     $members = $valkey_glide->sscan('myset', $it, '*5*');
     *     if ($members === false) {
     *         break;
     *     }
     *
     *     foreach ($members as $member) {
     *          echo "NORETRY: $member\n";
     *          $scanned++;
     *     }
     * } while ($it != "0");
     * echo "TOTAL: $scanned\n";
     *
     * $scanned = 0;
     * $it = null;
     *
     * // With ValkeyGlide::SCAN_RETRY PhpValkeyGlide will never return an empty array
     * // when the cursor is non-zero.  The same loop works.
     * $valkey_glide->setOption(ValkeyGlide::OPT_SCAN, ValkeyGlide::SCAN_RETRY);
     * do {
     *     $members = $valkey_glide->sscan('myset', $it, '*5*');
     *     if ($members === false) {
     *         break;
     *     }
     *
     *     foreach ($members as $member) {
     *         echo "RETRY: $member\n";
     *         $scanned++;
     *     }
     * } while ($it != "0");
     */
    public function sscan(string $key, null|string &$iterator, ?string $pattern = null, int $count = 0): array|false;

    /**
     * Subscribes the client to the specified shard channels.
     *
     * @param array    $channels One or more channel names.
     * @param callable $cb       The callback PhpValkeyGlide will invoke when we receive a message
     *                           from one of the subscribed channels.
     *
     * @return bool True on success, false on faiilure.  Note that this command will block the
     *              client in a subscribe loop, waiting for messages to arrive.
     *
     * @see https://valkey.io/commands/ssubscribe
     *
     * @example
     * $valkey_glide = new ValkeyGlide(['host' => 'localhost']);
     *
     * $valkey_glide->ssubscribe(['channel-1', 'channel-2'], function ($valkey_glide, $channel, $message) {
     *     echo "[$channel]: $message\n";
     *
     *     // Unsubscribe from the message channel when we read 'quit'
     *     if ($message == 'quit') {
     *         echo "Unsubscribing from '$channel'\n";
     *         $valkey_glide->sunsubscribe([$channel]);
     *     }
     * });
     *
     * // Once we read 'quit' from both channel-1 and channel-2 the subscribe loop will be
     * // broken and this command will execute.
     * echo "Subscribe loop ended\n";
     */
    /* TODO public function ssubscribe(array $channels, callable $cb): bool; */

    /**
     * Retrieve the length of a ValkeyGlide STRING key.
     *
     * Not supported when compression is enabled.
     *
     * @param string $key The key we want the length of.
     *
     * @return ValkeyGlide|int|false The length of the string key if it exists, zero if it does not, and
     *                         false on failure.
     *
     * @see https://valkey.io/commands/strlen
     * @see https://glide.valkey.io/concepts/client-features/compression/
     *
     * @example $valkey_glide->strlen('mykey');
     */
    public function strlen(string $key): ValkeyGlide|int|false;

    /**
     * Subscribe to one or more ValkeyGlide pubsub channels.
     *
     * @param array    $channels One or more channel names.
     * @param callable $cb       The callback PhpValkeyGlide will invoke when we receive a message
     *                           from one of the subscribed channels.
     *
     * @return bool True on success, false on faiilure.  Note that this command will block the
     *              client in a subscribe loop, waiting for messages to arrive.
     *
     * @see https://valkey.io/commands/subscribe
     *
     * @example
     * $valkey_glide = new ValkeyGlide(['host' => 'localhost']);
     *
     * $valkey_glide->subscribe(['channel-1', 'channel-2'], function ($valkey_glide, $channel, $message) {
     *     echo "[$channel]: $message\n";
     *
     *     // Unsubscribe from the message channel when we read 'quit'
     *     if ($message == 'quit') {
     *         echo "Unsubscribing from '$channel'\n";
     *         $valkey_glide->unsubscribe([$channel]);
     *     }
     * });
     *
     * // Once we read 'quit' from both channel-1 and channel-2 the subscribe loop will be
     * // broken and this command will execute.
     * echo "Subscribe loop ended\n";
     */
    public function subscribe(array $channels, callable $cb): bool;

    /**
     * Unsubscribes the client from the given shard channels,
     * or from all of them if none is given.
     *
     * @param array $channels One or more channels to unsubscribe from.
     * @return ValkeyGlide|array|bool The array of unsubscribed channels.
     *
     * @see https://valkey.io/commands/sunsubscribe
     * @see ValkeyGlide::ssubscribe()
     *
     * @example
     * $valkey_glide->ssubscribe(['channel-1', 'channel-2'], function ($valkey_glide, $channel, $message) {
     *     if ($message == 'quit') {
     *         echo "$channel => 'quit' detected, unsubscribing!\n";
     *         $valkey_glide->sunsubscribe([$channel]);
     *     } else {
     *         echo "$channel => $message\n";
     *     }
     * });
     *
     * echo "We've unsubscribed from both channels, exiting\n";
     */
    /* TODO public function sunsubscribe(array $channels): ValkeyGlide|array|bool; */

    /**
     * Retrieve the server time from the connected ValkeyGlide instance.
     *
     * @see https://valkey.io/commands/time
     *
     * @return A two element array consisting of a Unix Timestamp and the number of microseconds
     *         elapsed since the second.
     *
     * @example $valkey_glide->time();
     */
    public function time(): ValkeyGlide|array;

    /**
     * Returns Valkey's LOLWUT output.
     *
     * When provided, $version is sent as `VERSION <version>`. The optional $parameters
     * are appended as the command's numeric parameters. Their supported count and meaning
     * depend on the selected version and the server version.
     *
     * @param int|null   $version    Optional LOLWUT version.
     * @param array|null $parameters Optional integer parameters.
     *
     * @return ValkeyGlide|string|false The LOLWUT output, or false on failure.
     *
     * @see https://valkey.io/commands/lolwut
     *
     * @example $valkey_glide->lolwut(6, [50, 20]);
     */
    public function lolwut(?int $version = null, ?array $parameters = null): ValkeyGlide|string|false;

    /**
     * Get the amount of time a ValkeyGlide key has before it will expire, in seconds.
     *
     * @param string $key      The Key we want the TTL for.
     * @return ValkeyGlide|int|false (a) The number of seconds until the key expires, or -1 if the key has
     *                         no expiration, and -2 if the key does not exist.  In the event of an
     *                         error, this command will return false.
     *
     * @see https://valkey.io/commands/ttl
     *
     * @example $valkey_glide->ttl('mykey');
     */
    public function ttl(string $key): ValkeyGlide|int|false;

    /**
     * Get the type of a given ValkeyGlide key.
     *
     * @see https://valkey.io/commands/type
     *
     * @param  string $key     The key to check
     * @return ValkeyGlide|int|false The ValkeyGlide type constant or false on failure.
     *
     * The ValkeyGlide class defines several type constants that correspond with ValkeyGlide key types.
     *
     *     ValkeyGlide::VALKEY_GLIDE_NOT_FOUND
     *     ValkeyGlide::VALKEY_GLIDE_STRING
     *     ValkeyGlide::VALKEY_GLIDE_SET
     *     ValkeyGlide::VALKEY_GLIDE_LIST
     *     ValkeyGlide::VALKEY_GLIDE_ZSET
     *     ValkeyGlide::VALKEY_GLIDE_HASH
     *     ValkeyGlide::VALKEY_GLIDE_STREAM
     *
     * @example
     * foreach ($valkey_glide->keys('*') as $key) {
     *     echo "$key => " . $valkey_glide->type($key) . "\n";
     * }
     */
    public function type(string $key): ValkeyGlide|int|false;

    /**
     * Delete one or more keys from the ValkeyGlide database.  Unlike this operation, the actual
     * deletion is asynchronous, meaning it is safe to delete large keys without fear of
     * ValkeyGlide blocking for a long period of time.
     *
     * @param array|string $key_or_keys Either an array with one or more keys or a string with
     *                                  the first key to delete.
     * @param string       $other_keys  If the first argument passed to this method was a string
     *                                  you may pass any number of additional key names.
     *
     * @return ValkeyGlide|int|false The number of keys deleted or false on failure.
     *
     * @see https://valkey.io/commands/unlink
     * @see https://valkey.io/commands/del
     * @see ValkeyGlide::del()
     *
     * @example $valkey_glide->unlink('key1', 'key2', 'key3');
     * @example $valkey_glide->unlink(['key1', 'key2', 'key3']);
     */
    public function unlink(array|string $key, string ...$other_keys): ValkeyGlide|int|false;

    /**
     * Unsubscribe from one or more subscribed channels.
     *
     * @param array $channels One or more channels to unsubscribe from.
     * @return ValkeyGlide|array|bool The array of unsubscribed channels.
     *
     * @see https://valkey.io/commands/unsubscribe
     * @see ValkeyGlide::subscribe()
     *
     * @example
     * $valkey_glide->subscribe(['channel-1', 'channel-2'], function ($valkey_glide, $channel, $message) {
     *     if ($message == 'quit') {
     *         echo "$channel => 'quit' detected, unsubscribing!\n";
     *         $valkey_glide->unsubscribe([$channel]);
     *     } else {
     *         echo "$channel => $message\n";
     *     }
     * });
     *
     * echo "We've unsubscribed from both channels, exiting\n";
     */
    public function unsubscribe(?array $channels = null): bool;

    /**
     * Remove any previously WATCH'ed keys in a transaction.
     *
     * @see https://valkey.io/commands/unwatch
     * @see https://valkey.io/commands/unwatch
     * @see ValkeyGlide::watch()
     *
     * @return True on success and false on failure.
     */
    public function unwatch(): ValkeyGlide|bool;

    /**
     * Watch one or more keys for conditional execution of a transaction.
     *
     * @param array|string $key_or_keys  Either an array with one or more key names, or a string key name
     * @param string       $other_keys   If the first argument was passed as a string, any number of additional
     *                                   string key names may be passed variadically.
     * @return ValkeyGlide|bool
     *
     *
     * @see https://valkey.io/commands/watch
     * @see https://valkey.io/commands/unwatch
     *
     * @example
     * $valkey_glide1 = new ValkeyGlide(['host' => 'localhost']);
     * $valkey_glide2 = new ValkeyGlide(['host' => 'localhost']);
     *
     * // Start watching 'incr-key'
     * $valkey_glide1->watch('incr-key');
     *
     * // Retrieve its value.
     * $val = $valkey_glide1->get('incr-key');
     *
     * // A second client modifies 'incr-key' after we read it.
     * $valkey_glide2->set('incr-key', 0);
     *
     * // Because another client changed the value of 'incr-key' after we read it, this
     * // is no longer a proper increment operation, but because we are `WATCH`ing the
     * // key, this transaction will fail and we can try again.
     * //
     * // If were to comment out the above `$valkey_glide2->set('incr-key', 0)` line the
     * // transaction would succeed.
     * $valkey_glide1->multi();
     * $valkey_glide1->set('incr-key', $val + 1);
     * $res = $valkey_glide1->exec();
     *
     * // bool(false)
     * var_dump($res);
     */
    public function watch(array|string $key, string ...$other_keys): ValkeyGlide|bool;

    /**
     * Block the client up to the provided timeout until a certain number of replicas have confirmed
     * receiving them.
     *
     * @see https://valkey.io/commands/wait
     *
     * @param int $numreplicas The number of replicas we want to confirm write operations
     * @param int $timeout     How long to wait (zero meaning forever).
     *
     * @return ValkeyGlide|int|false The number of replicas that have confirmed or false on failure.
     *
     */
    public function wait(int $numreplicas, int $timeout): int|false;

    /**
     * Acknowledge one or more messages that are pending (have been consumed using XREADGROUP but
     * not yet acknowledged by XACK.)
     *
     * @param string $key   The stream to query.
     * @param string $group The consumer group to use.
     * @param array  $ids   An array of stream entry IDs.
     *
     * @return int|false The number of acknowledged messages
     *
     * @see https://valkey.io/commands/xack
     * @see https://valkey.io/commands/xreadgroup
     * @see ValkeyGlide::xack()
     *
     * @example
     * $valkey_glide->xAdd('ships', '*', ['name' => 'Enterprise']);
     * $valkey_glide->xAdd('ships', '*', ['name' => 'Defiant']);
     *
     * $valkey_glide->xGroup('CREATE', 'ships', 'Federation', '0-0');
     *
     * // Consume a single message with the consumer group 'Federation'
     * $ship = $valkey_glide->xReadGroup('Federation', 'Picard', ['ships' => '>'], 1);
     *
     * /* Retrieve the ID of the message we read.
     * assert(isset($ship['ships']));
     * $id = key($ship['ships']);
     *
     * // The message we just read is now pending.
     * $res = $valkey_glide->xPending('ships', 'Federation'));
     * var_dump($res);
     *
     * // We can tell ValkeyGlide we were able to process the message by using XACK
     * $res = $valkey_glide->xAck('ships', 'Federation', [$id]);
     * assert($res === 1);
     *
     * // The message should no longer be pending.
     * $res = $valkey_glide->xPending('ships', 'Federation');
     * var_dump($res);
     */
    public function xack(string $key, string $group, array $ids): int|false;

    /**
     * Append a message to a stream.
     *
     * @param string $key        The stream name.
     * @param string $id         The ID for the message we want to add.  This can be the special value '*'
     *                           which means ValkeyGlide will generate the ID that appends the message to the
     *                           end of the stream.  It can also be a value in the form <ms>-* which will
     *                           generate an ID that appends to the end of entries with the same <ms> value
     *                           (if any exist).
     * @param int    $maxlen     If specified ValkeyGlide will append the new message but trim any number of the
     *                           oldest messages in the stream until the length is <= $maxlen.
     * @param bool   $approx     Used in conjunction with `$maxlen`, this flag tells ValkeyGlide to trim the stream
     *                           but in a more efficient way, meaning the trimming may not be exactly to
     *                           `$maxlen` values.
     * @param bool   $nomkstream If passed as `TRUE`, the stream must exist for ValkeyGlide to append the message.
     *
     * @see https://valkey.io/commands/xadd
     *
     * @example $valkey_glide->xAdd('ds9-season-1', '1-1', ['title' => 'Emissary Part 1']);
     * @example $valkey_glide->xAdd('ds9-season-1', '1-2', ['title' => 'A Man Alone']);
     */
    public function xadd(string $key, string $id, array $values, int $maxlen = 0, bool $approx = false, bool $nomkstream = false): ValkeyGlide|string|false;

    /**
     * This command allows a consumer to claim pending messages that have been idle for a specified period of time.
     * Its purpose is to provide a mechanism for picking up messages that may have had a failed consumer.
     *
     * @see https://valkey.io/commands/xautoclaim
     * @see https://valkey.io/commands/xclaim
     * @see https://valkey.io/docs/data-types/streams-tutorial/
     *
     * @param string $key      The stream to check.
     * @param string $group    The consumer group to query.
     * @param string $consumer Which consumer to check.
     * @param int    $min_idle The minimum time in milliseconds for the message to have been pending.
     * @param string $start    The minimum message id to check.
     * @param int    $count    An optional limit on how many messages are returned.
     * @param bool   $justid   If the client only wants message IDs and not all of their data.
     *
     * @return ValkeyGlide|array|bool An array of pending IDs or false if there are none, or on failure.
     *
     * @example
     * $valkey_glide->xGroup('CREATE', 'ships', 'combatants', '0-0', true);
     *
     * $valkey_glide->xAdd('ships', '1424-74205', ['name' => 'Defiant']);
     *
     * // Consume the ['name' => 'Defiant'] message
     * $msgs = $valkey_glide->xReadGroup('combatants', "Jem'Hadar", ['ships' => '>'], 1);
     *
     * // The "Jem'Hadar" consumer has the message presently
     * $pending = $valkey_glide->xPending('ships', 'combatants');
     * var_dump($pending);
     *
     * // Assume control of the pending message with a different consumer.
     * $res = $valkey_glide->xAutoClaim('ships', 'combatants', 'Sisko', 0, '0-0');
     *
     * // Now the 'Sisko' consumer owns the message
     * $pending = $valkey_glide->xPending('ships', 'combatants');
     * var_dump($pending);
     */
    public function xautoclaim(string $key, string $group, string $consumer, int $min_idle, string $start, int $count = -1, bool $justid = false): ValkeyGlide|bool|array;

    /**
     * This method allows a consumer to take ownership of pending stream entries, by ID.  Another
     * command that does much the same thing but does not require passing specific IDs is `ValkeyGlide::xAutoClaim`.
     *
     * @see https://valkey.io/commands/xclaim
     * @see https://valkey.io/commands/xautoclaim.
     *
     * @param string $key            The stream we wish to claim messages for.
     * @param string $group          Our consumer group.
     * @param string $consumer       Our consumer.
     * @param int    $min_idle_time  The minimum idle-time in milliseconds a message must have for ownership to be transferred.
     * @param array  $options        An options array that modifies how the command operates.
     *
     *                               <code>
     *                               # Following is an options array describing every option you can pass.  Note that
     *                               # 'IDLE', and 'TIME' are mutually exclusive.
     *                               $options = [
     *                                   'IDLE'       => 3            # Set the idle time of the message to a 3.  By default
     *                                                                # the idle time is set to zero.
     *                                   'TIME'       => 1000*time()  # Same as IDLE except it takes a unix timestamp in
     *                                                                # milliseconds.
     *                                   'RETRYCOUNT' => 0            # Set the retry counter to zero.  By default XCLAIM
     *                                                                # doesn't modify the counter.
     *                                   'FORCE'                      # Creates the pending message entry even if IDs are
     *                                                                # not already
     *                                                                # in the PEL with another client.
     *                                   'JUSTID'                     # Return only an array of IDs rather than the messages
     *                                                                # themselves.
     *                               ];
     *                               </code>
     *
     * @return ValkeyGlide|array|bool      An array of claimed messages or false on failure.
     *
     * @example
     * $valkey_glide->xGroup('CREATE', 'ships', 'combatants', '0-0', true);
     *
     * $valkey_glide->xAdd('ships', '1424-74205', ['name' => 'Defiant']);
     *
     * // Consume the ['name' => 'Defiant'] message
     * $msgs = $valkey_glide->xReadGroup('combatants', "Jem'Hadar", ['ships' => '>'], 1);
     *
     * // The "Jem'Hadar" consumer has the message presently
     * $pending = $valkey_glide->xPending('ships', 'combatants');
     * var_dump($pending);
     *
     * assert($pending && isset($pending[1]));
     *
     * // Claim the message by ID.
     * $claimed = $valkey_glide->xClaim('ships', 'combatants', 'Sisko', 0, [$pending[1]], ['JUSTID']);
     * var_dump($claimed);
     *
     * // Now the 'Sisko' consumer owns the message
     * $pending = $valkey_glide->xPending('ships', 'combatants');
     * var_dump($pending);
     */
    public function xclaim(string $key, string $group, string $consumer, int $min_idle, array $ids, array $options): ValkeyGlide|array|bool;

    /**
     * Remove one or more specific IDs from a stream.
     *
     * @param string $key The stream to modify.
     * @param array $ids One or more message IDs to remove.
     *
     * @return ValkeyGlide|int|false The number of messages removed or false on failure.
     *
     * @example $valkey_glide->xDel('stream', ['1-1', '2-1', '3-1']);
     */
    public function xdel(string $key, array $ids): ValkeyGlide|int|false;

    /**
     * XGROUP
     *
     * Perform various operation on consumer groups for a particular ValkeyGlide STREAM.  What the command does
     * is primarily based on which operation is passed.
     *
     * @see https://valkey.io/commands/xgroup/
     *
     * @param string $operation      The subcommand you intend to execute.  Valid options are as follows
     *                               'HELP'           - ValkeyGlide will return information about the command
     *                                                  Requires: none
     *                               'CREATE'         - Create a consumer group.
     *                                                  Requires:  Key, group, consumer.
     *                               'SETID'          - Set the ID of an existing consumer group for the stream.
     *                                                  Requires:  Key, group, id.
     *                               'CREATECONSUMER' - Create a new consumer group for the stream.  You must
     *                                                  also pass key, group, and the consumer name you wish to
     *                                                  create.
     *                                                  Requires:  Key, group, consumer.
     *                               'DELCONSUMER'    - Delete a consumer from group attached to the stream.
     *                                                  Requires:  Key, group, consumer.
     *                               'DESTROY'        - Delete a consumer group from a stream.
     *                                                  Requires:  Key, group.
     * @param string $key            The STREAM we're operating on.
     * @param string $group          The consumer group we want to create/modify/delete.
     * @param string $id_or_consumer The STREAM id (e.g. '$') or consumer group.  See the operation section
     *                               for information about which to send.
     * @param bool   $mkstream       This flag may be sent in combination with the 'CREATE' operation, and
     *                               cause ValkeyGlide to also create the STREAM if it doesn't currently exist.
     *
     * @param bool   $entriesread    Allows you to set ValkeyGlide' 'entries-read' STREAM value.  This argument is
     *                               only relevant to the 'CREATE' and 'SETID' operations.
     *                               Note:  Requires ValkeyGlide >= 7.0.0.
     *
     * @return mixed                 This command return various results depending on the operation performed.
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
     * Retrieve information about a stream key.
     *
     * @param string $operation The specific info operation to perform.
     * @param string $arg1      The first argument (depends on operation)
     * @param string $arg2      The second argument
     * @param int    $count     The COUNT argument to `XINFO STREAM`
     *
     * @return mixed This command can return different things depending on the operation being called.
     *
     * @see https://valkey.io/commands/xinfo
     *
     * @example $valkey_glide->xInfo('CONSUMERS', 'stream');
     * @example $valkey_glide->xInfo('GROUPS', 'stream');
     * @example $valkey_glide->xInfo('STREAM', 'stream');
     */
    public function xinfo(string $operation, ?string $arg1 = null, ?string $arg2 = null, int $count = -1): mixed;

    /**
     * Get the number of messages in a ValkeyGlide STREAM key.
     *
     * @param string $key The Stream to check.
     *
     * @return ValkeyGlide|int|false The number of messages or false on failure.
     *
     * @see https://valkey.io/commands/xlen
     *
     * @example $valkey_glide->xLen('stream');
     */
    public function xlen(string $key): ValkeyGlide|int|false;

    /**
     * Interact with stream messages that have been consumed by a consumer group but not yet
     * acknowledged with XACK.
     *
     * @see https://valkey.io/commands/xpending
     * @see https://valkey.io/commands/xreadgroup
     *
     * @param string $key      The stream to inspect.
     * @param string $group    The user group we want to see pending messages from.
     * @param string $start    The minimum ID to consider.
     * @param string $string   The maximum ID to consider.
     * @param string $count    Optional maximum number of messages to return.
     * @param string $consumer If provided, limit the returned messages to a specific consumer.
     *
     * @return ValkeyGlide|array|false The pending messages belonging to the stream or false on failure.
     *
     */
    public function xpending(string $key, string $group, ?string $start = null, ?string $end = null, int $count = -1, ?string $consumer = null): ValkeyGlide|array|false;

    /**
     * Get a range of entries from a STREAM key.
     *
     * @param string $key   The stream key name to list.
     * @param string $start The minimum ID to return.
     * @param string $end   The maximum ID to return.
     * @param int    $count An optional maximum number of entries to return.
     *
     * @return ValkeyGlide|array|bool The entries in the stream within the requested range or false on failure.
     *
     * @see https://valkey.io/commands/xrange
     *
     * @example $valkey_glide->xRange('stream', '0-1', '0-2');
     * @example $valkey_glide->xRange('stream', '-', '+');
     */
    public function xrange(string $key, string $start, string $end, int $count = -1): ValkeyGlide|array|bool;

    /**
     * Consume one or more unconsumed elements in one or more streams.
     *
     * @param array $streams An associative array with stream name keys and minimum id values.
     * @param int   $count   An optional limit to how many entries are returned *per stream*
     * @param int   $block   An optional maximum number of milliseconds to block the caller if no
     *                       data is available on any of the provided streams.
     *
     * @return ValkeyGlide|array|bool An array of read elements or false if there aren't any.
     *
     * @see https://valkey.io/commands/xread
     *
     * @example
     * $valkey_glide->xAdd('s03', '3-1', ['title' => 'The Search, Part I']);
     * $valkey_glide->xAdd('s03', '3-2', ['title' => 'The Search, Part II']);
     * $valkey_glide->xAdd('s03', '3-3', ['title' => 'The House Of Quark']);
     * $valkey_glide->xAdd('s04', '4-1', ['title' => 'The Way of the Warrior']);
     * $valkey_glide->xAdd('s04', '4-3', ['title' => 'The Visitor']);
     * $valkey_glide->xAdd('s04', '4-4', ['title' => 'Hippocratic Oath']);
     *
     * $valkey_glide->xRead(['s03' => '3-2', 's04' => '4-1']);
     */
    public function xread(array $streams, int $count = -1, int $block = -1): ValkeyGlide|array|bool;

    /**
     * Read one or more messages using a consumer group.
     *
     * @param string $group     The consumer group to use.
     * @param string $consumer  The consumer to use.
     * @param array  $streams   An array of stream names and message IDs
     * @param int    $count     Optional maximum number of messages to return
     * @param int    $block     How long to block if there are no messages available.
     *
     * @return ValkeyGlide|array|bool Zero or more unread messages or false on failure.
     *
     * @see https://valkey.io/commands/xreadgroup
     *
     * @example
     * $valkey_glide->xGroup('CREATE', 'episodes', 'ds9', '0-0', true);
     *
     * $valkey_glide->xAdd('episodes', '1-1', ['title' => 'Emissary: Part 1']);
     * $valkey_glide->xAdd('episodes', '1-2', ['title' => 'A Man Alone']);
     *
     * $messages = $valkey_glide->xReadGroup('ds9', 'sisko', ['episodes' => '>']);
     *
     * // After having read the two messages, add another
     * $valkey_glide->xAdd('episodes', '1-3', ['title' => 'Emissary: Part 2']);
     *
     * // Acknowledge the first two read messages
     * foreach ($messages as $stream => $stream_messages) {
     *     $ids = array_keys($stream_messages);
     *     $valkey_glide->xAck('stream', 'ds9', $ids);
     * }
     *
     * // We can now pick up where we left off, and will only get the final message
     * $msgs = $valkey_glide->xReadGroup('ds9', 'sisko', ['episodes' => '>']);
     */
    public function xreadgroup(string $group, string $consumer, array $streams, int $count = 1, int $block = 1): ValkeyGlide|array|bool;

    /**
     * Get a range of entries from a STREAM key in reverse chronological order.
     *
     * @param string $key   The stream key to query.
     * @param string $end   The maximum message ID to include.
     * @param string $start The minimum message ID to include.
     * @param int    $count An optional maximum number of messages to include.
     *
     * @return ValkeyGlide|array|bool The entries within the requested range, from newest to oldest.
     *
     * @see https://valkey.io/commands/xrevrange
     * @see https://valkey.io/commands/xrange
     *
     * @example $valkey_glide->xRevRange('stream', '0-2', '0-1');
     * @example $valkey_glide->xRevRange('stream', '+', '-');
     */
    public function xrevrange(string $key, string $end, string $start, int $count = -1): ValkeyGlide|array|bool;

    /**
     * Truncate a STREAM key in various ways.
     *
     * @param string $key       The STREAM key to trim.
     * @param string $threshold This can either be a maximum length, or a minimum id.
     *                          MAXLEN - An integer describing the maximum desired length of the stream after the command.
     *                          MINID  - An ID that will become the new minimum ID in the stream, as ValkeyGlide will trim all
     *                                   messages older than this ID.
     * @param bool   $approx    Whether Valkey is allowed to do an approximate trimming of the stream.  This is
     *                          more efficient for ValkeyGlide given how streams are stored internally.
     * @param bool   $minid     When set to `true`, users should pass a minimum ID to the `$threshold` argument.
     * @param int    $limit     An optional upper bound on how many entries to trim during the command.
     *
     * @return ValkeyGlide|int|false  The number of entries deleted from the stream.
     *
     * @see https://valkey.io/commands/xtrim
     *
     * @example $valkey_glide->xTrim('stream', 3);
     * @example $valkey_glide->xTrim('stream', '2-1', false, true);
     */
    public function xtrim(string $key, string $threshold, bool $approx = false, bool $minid = false, int $limit = -1): ValkeyGlide|int|false;

    /**
     * Add one or more elements and scores to a ValkeyGlide sorted set.
     *
     * @param string       $key                  The sorted set in question.
     * @param array|float  $score_or_options     Either the score for the first element, or an array of options.
     *                                           <code>
     *                                            $options = [
     *                                                'NX',       # Only update elements that already exist
     *                                                'NX',       # Only add new elements but don't update existing ones.
     *
     *                                                'LT'        # Only update existing elements if the new score is
     *                                                            # less than the existing one.
     *                                                'GT'        # Only update existing elements if the new score is
     *                                                            # greater than the existing one.
     *
     *                                                'CH'        # Instead of returning the number of elements added,
     *                                                            # ValkeyGlide will return the number Of elements that were
     *                                                            # changed in the operation.
     *
     *                                                'INCR'      # Instead of setting each element to the provide score,
     *                                                            # increment the element by the
     *                                                            # provided score, much like ZINCRBY.  When this option
     *                                                            # is passed, you may only send a single score and member.
     *                                            ];
     *
     *                                            Note:  'GX', 'LT', and 'NX' cannot be passed together, and PhpValkeyGlide
     *                                                   will send whichever one is last in the options array.
     *
     * @param mixed        $more_scores_and_mems A variadic number of additional scores and members.
     *
     * @return ValkeyGlide|int|false The return value varies depending on the options passed.
     *
     * Following is information about the options that may be passed as the second argument:
     *
     * @see https://valkey.io/commands/zadd
     *
     * @example $valkey_glide->zadd('zs', 1, 'first', 2, 'second', 3, 'third');
     * @example $valkey_glide->zAdd('zs', ['XX'], 8, 'second', 99, 'new-element');
     */
    public function zAdd(string $key, array|float $score_or_options, mixed ...$more_scores_and_mems): ValkeyGlide|int|float|false;

    /**
     * Return the number of elements in a sorted set.
     *
     * @param string $key The sorted set to retrieve cardinality from.
     *
     * @return ValkeyGlide|int|false The number of elements in the set or false on failure
     *
     * @see https://valkey.io/commands/zcard
     *
     * @example $valkey_glide->zCard('zs');
     */
    public function zCard(string $key): ValkeyGlide|int|false;

    /**
     * Count the number of members in a sorted set with scores inside a provided range.
     *
     * @param string $key The sorted set to check.
     * @param int|string $min The minimum score to include in the count
     * @param int|string $max The maximum score to include in the count
     *
     * NOTE:  In addition to a floating point score you may pass the special values of '-inf' and
     *        '+inf' meaning negative and positive infinity, respectively.
     *
     * @see https://valkey.io/commands/zcount
     *
     * @example $valkey_glide->zCount('fruit-rankings', '0', '+inf');
     * @example $valkey_glide->zCount('fruit-rankings', 50, 60);
     * @example $valkey_glide->zCount('fruit-rankings', '-inf', 0);
     */
    public function zCount(string $key, int|string $start, int|string $end): ValkeyGlide|int|false;

    /**
     * Create or increment the score of a member in a ValkeyGlide sorted set
     *
     * @param string $key   The sorted set in question.
     * @param float  $value How much to increment the score.
     *
     * @return ValkeyGlide|float|false The new score of the member or false on failure.
     *
     * @see https://valkey.io/commands/zincrby
     *
     * @example $valkey_glide->zIncrBy('zs', 5.0, 'bananas');
     * @example $valkey_glide->zIncrBy('zs', 2.0, 'eggplants');
     */
    public function zIncrBy(string $key, float $value, mixed $member): ValkeyGlide|float|false;

    /**
     * Count the number of elements in a sorted set whose members fall within the provided
     * lexographical range.
     *
     * @param string $key The sorted set to check.
     * @param string $min The minimum matching lexographical string
     * @param string $max The maximum matching lexographical string
     *
     * @return ValkeyGlide|int|false The number of members that fall within the range or false on failure.
     *
     * @see https://valkey.io/commands/zlexcount
     *
     * @example
     * $valkey_glide->zAdd('captains', 0, 'Janeway', 0, 'Kirk', 0, 'Picard', 0, 'Sisko', 0, 'Archer');
     * $valkey_glide->zLexCount('captains', '[A', '[S');
     */
    public function zLexCount(string $key, string $min, string $max): ValkeyGlide|int|false;

    /**
     * Retrieve the score of one or more members in a sorted set.
     *
     * @see https://valkey.io/commands/zmscore
     *
     * @param string $key           The sorted set
     * @param mixed  $member        The first member to return the score from
     * @param mixed  $other_members One or more additional members to return the scores of.
     *
     * @return ValkeyGlide|array|false An array of the scores of the requested elements.
     *
     * @example
     * $valkey_glide->zAdd('zs', 0, 'zero', 1, 'one', 2, 'two', 3, 'three');
     *
     * $valkey_glide->zMScore('zs', 'zero', 'two');
     * $valkey_glide->zMScore('zs', 'one', 'not-a-member');
     */
    public function zMscore(string $key, mixed $member, mixed ...$other_members): ValkeyGlide|array|false;

    /**
     * Pop one or more of the highest scoring elements from a sorted set.
     *
     * @param string $key   The sorted set to pop elements from.
     * @param int    $count An optional count of elements to pop.
     *
     * @return ValkeyGlide|array|false All of the popped elements with scores or false on failure
     *
     * @see https://valkey.io/commands/zpopmax
     *
     * @example
     * $valkey_glide->zAdd('zs', 0, 'zero', 1, 'one', 2, 'two', 3, 'three');
     *
     * $valkey_glide->zPopMax('zs');
     * $valkey_glide->zPopMax('zs', 2);.
     */
    public function zPopMax(string $key, ?int $count = null): ValkeyGlide|array|false;

    /**
     * Pop one or more of the lowest scoring elements from a sorted set.
     *
     * @param string $key   The sorted set to pop elements from.
     * @param int    $count An optional count of elements to pop.
     *
     * @return ValkeyGlide|array|false The popped elements with their scores or false on failure.
     *
     * @see https://valkey.io/commands/zpopmin
     *
     * @example
     * $valkey_glide->zAdd('zs', 0, 'zero', 1, 'one', 2, 'two', 3, 'three');
     *
     * $valkey_glide->zPopMin('zs');
     * $valkey_glide->zPopMin('zs', 2);
     */
    public function zPopMin(string $key, ?int $count = null): ValkeyGlide|array|false;

    /**
     * Retrieve a range of elements of a sorted set between a start and end point.
     * How the command works in particular is greatly affected by the options that
     * are passed in.
     *
     * @param string          $key     The sorted set in question.
     * @param mixed           $start   The starting index we want to return.
     * @param mixed           $end     The final index we want to return.
     *
     * @param array|bool|null $options This value may either be an array of options to pass to
     *                                 the command, or for historical purposes a boolean which
     *                                 controls just the 'WITHSCORES' option.
     *                                 <code>
     *                                 $options = [
     *                                     'WITHSCORES' => true,     # Return both scores and members.
     *                                     'LIMIT'      => [10, 10], # Start at offset 10 and return 10 elements.
     *                                     'REV'                     # Return the elements in reverse order
     *                                     'BYSCORE',                # Treat `start` and `end` as scores instead
     *                                     'BYLEX'                   # Treat `start` and `end` as lexicographical values.
     *                                 ];
     *                                 </code>
     *
     *                                 Note:  'BYLEX' and 'BYSCORE' are mutually exclusive.
     *
     *
     * @return ValkeyGlide|array|false  An array with matching elements or false on failure.
     *
     * @see https://valkey.io/commands/zrange/
     * @category zset
     *
     * @example $valkey_glide->zRange('zset', 0, -1);
     * @example $valkey_glide->zRange('zset', '-inf', 'inf', ['byscore']);
     */
    public function zRange(string $key, string|int $start, string|int $end, array|bool|null $options = null): ValkeyGlide|array|false;

    /**
     * Retrieve a range of elements from a sorted set by legographical range.
     *
     * @param string $key    The sorted set to retrieve elements from
     * @param string $min    The minimum legographical value to return
     * @param string $max    The maximum legographical value to return
     * @param int    $offset An optional offset within the matching values to return
     * @param int    $count  An optional count to limit the replies to (used in conjunction with offset)
     *
     * @return ValkeyGlide|array|false An array of matching elements or false on failure.
     *
     * @see https://valkey.io/commands/zrangebylex
     *
     * @example
     * $valkey_glide = new ValkeyGlide(['host' => 'localhost']);
     * $valkey_glide->zAdd('captains', 0, 'Janeway', 0, 'Kirk', 0, 'Picard', 0, 'Sisko', 0, 'Archer');
     *
     * $valkey_glide->zRangeByLex('captains', '[A', '[S');
     * $valkey_glide->zRangeByLex('captains', '[A', '[S', 2, 2);
     */
    public function zRangeByLex(string $key, string $min, string $max, int $offset = -1, int $count = -1): ValkeyGlide|array|false;

    /**
     * Retrieve a range of members from a sorted set by their score.
     *
     * @param string $key     The sorted set to query.
     * @param string $start   The minimum score of elements that ValkeyGlide should return.
     * @param string $end     The maximum score of elements that ValkeyGlide should return.
     * @param array  $options Options that change how ValkeyGlide will execute the command.
     *
     *                        OPTION       TYPE            MEANING
     *                        'WITHSCORES' bool            Whether to also return scores.
     *                        'LIMIT'      [offset, count] Limit the reply to a subset of elements.
     *
     * @return ValkeyGlide|array|false The number of matching elements or false on failure.
     *
     * @see https://valkey.io/commands/zrangebyscore
     *
     * @example $valkey_glide->zRangeByScore('zs', 20, 30, ['WITHSCORES' => true]);
     * @example $valkey_glide->zRangeByScore('zs', 20, 30, ['WITHSCORES' => true, 'LIMIT' => [5, 5]]);
     */
    public function zRangeByScore(string $key, string $start, string $end, array $options = []): ValkeyGlide|array|false;

    /**
     * This command is similar to ZRANGE except that instead of returning the values directly
     * it will store them in a destination key provided by the user
     *
     * @param string           $dstkey  The key to store the resulting element(s)
     * @param string           $srckey  The source key with element(s) to retrieve
     * @param string           $start   The starting index to store
     * @param string           $end     The ending index to store
     * @param array|bool|null  $options Our options array that controls how the command will function.
     *
     * @return ValkeyGlide|int|false The number of elements stored in $dstkey or false on failure.
     *
     * @see https://valkey.io/commands/zrange/
     * @see ValkeyGlide::zRange
     * @category zset
     *
     * See {@link ValkeyGlide::zRange} for a full description of the possible options.
     */
    public function zrangestore(
        string $dstkey,
        string $srckey,
        string $start,
        string $end,
        array|bool|null $options = null
    ): ValkeyGlide|int|false;

    /**
     * Retrieve one or more random members from a ValkeyGlide sorted set.
     *
     * @param string $key     The sorted set to pull random members from.
     * @param array  $options One or more options that determine exactly how the command operates.
     *
     *                        OPTION       TYPE     MEANING
     *                        'COUNT'      int      The number of random members to return.
     *                        'WITHSCORES' bool     Whether to return scores and members instead of
     *
     * @return ValkeyGlide|string|array One or more random elements.
     *
     * @see https://valkey.io/commands/zrandmember
     *
     * @example $valkey_glide->zRandMember('zs', ['COUNT' => 2, 'WITHSCORES' => true]);
     */
    public function zRandMember(string $key, ?array $options = null): ValkeyGlide|string|array;

    /**
     * Get the rank of a member of a sorted set, by score.
     *
     * @param string $key     The sorted set to check.
     * @param mixed  $member The member to test.
     *
     * @return ValkeyGlide|int|false The rank of the requested member.
     * @see https://valkey.io/commands/zrank
     *
     * @example $valkey_glide->zRank('zs', 'zero');
     * @example $valkey_glide->zRank('zs', 'three');
     */
    public function zRank(string $key, mixed $member): ValkeyGlide|int|false;

    /**
     * Remove one or more members from a ValkeyGlide sorted set.
     *
     * @param mixed $key           The sorted set in question.
     * @param mixed $member        The first member to remove.
     * @param mixed $other_members One or more members to remove passed in a variadic fashion.
     *
     * @return ValkeyGlide|int|false The number of members that were actually removed or false on failure.
     *
     * @see https://valkey.io/commands/zrem
     *
     * @example $valkey_glide->zRem('zs', 'mem:0', 'mem:1', 'mem:2', 'mem:6', 'mem:7', 'mem:8', 'mem:9');
     */
    public function zRem(mixed $key, mixed $member, mixed ...$other_members): ValkeyGlide|int|false;

    /**
     * Remove zero or more elements from a ValkeyGlide sorted set by legographical range.
     *
     * @param string $key The sorted set to remove elements from.
     * @param string $min The start of the lexographical range to remove.
     * @param string $max The end of the lexographical range to remove
     *
     * @return ValkeyGlide|int|false The number of elements removed from the set or false on failure.
     *
     * @see https://valkey.io/commands/zremrangebylex
     * @see ValkeyGlide::zrangebylex()
     *
     * @example $valkey_glide->zRemRangeByLex('zs', '[a', '(b');
     * @example $valkey_glide->zRemRangeByLex('zs', '(banana', '(eggplant');
     */
    public function zRemRangeByLex(string $key, string $min, string $max): ValkeyGlide|int|false;

    /**
     * Remove one or more members of a sorted set by their rank.
     *
     * @param string $key    The sorted set where we want to remove members.
     * @param int    $start  The rank when we want to start removing members
     * @param int    $end    The rank we want to stop removing membersk.
     *
     * @return ValkeyGlide|int|false The number of members removed from the set or false on failure.
     *
     * @see https://valkey.io/commands/zremrangebyrank
     *
     * @example $valkey_glide->zRemRangeByRank('zs', 0, 3);
     */
    public function zRemRangeByRank(string $key, int $start, int $end): ValkeyGlide|int|false;

    /**
     * Remove one or more members of a sorted set by their score.
     *
     * @param string $key    The sorted set where we want to remove members.
     * @param int    $start  The lowest score to remove.
     * @param int    $end    The highest score to remove.
     *
     * @return ValkeyGlide|int|false The number of members removed from the set or false on failure.
     *
     * @see https://valkey.io/commands/zremrangebyrank
     *
     * @example
     * $valkey_glide->zAdd('zs', 2, 'two', 4, 'four', 6, 'six');
     * $valkey_glide->zRemRangeByScore('zs', 2, 4);
     */
    public function zRemRangeByScore(string $key, string $start, string $end): ValkeyGlide|int|false;

     /**
     * List elements from a ValkeyGlide sorted set by score, highest to lowest
     *
     * @param string $key     The sorted set to query.
     * @param string $max     The highest score to include in the results.
     * @param string $min     The lowest score to include in the results.
     * @param array  $options An options array that modifies how the command executes.
     *
     *                        <code>
     *                        $options = [
     *                            'WITHSCORES' => true|false # Whether or not to return scores
     *                            'LIMIT' => [offset, count] # Return a subset of the matching members
     *                        ];
     *                        </code>
     *
     *                        NOTE:  For legacy reason, you may also simply pass `true` for the
     *                               options argument, to mean `WITHSCORES`.
     *
     * @return ValkeyGlide|array|false The matching members in reverse order of score or false on failure.
     *
     * @see https://valkey.io/commands/zrevrangebyscore
     *
     * @example
     * $valkey_glide->zadd('oldest-people', 122.4493, 'Jeanne Calment', 119.2932, 'Kane Tanaka',
     *                               119.2658, 'Sarah Knauss',   118.7205, 'Lucile Randon',
     *                               117.7123, 'Nabi Tajima',    117.6301, 'Marie-Louise Meilleur',
     *                               117.5178, 'Violet Brown',   117.3753, 'Emma Morano',
     *                               117.2219, 'Chiyo Miyako',   117.0740, 'Misao Okawa');
     *
     * $valkey_glide->zRevRangeByScore('oldest-people', 122, 119);
     * $valkey_glide->zRevRangeByScore('oldest-people', 'inf', 118);
     * $valkey_glide->zRevRangeByScore('oldest-people', '117.5', '-inf', ['LIMIT' => [0, 1]]);
     */
    public function zRevRangeByScore(string $key, string $max, string $min, array|bool $options = []): ValkeyGlide|array|false;

    /**
    * Retrieve a member of a sorted set by reverse rank.
    *
    * @param string $key      The sorted set to query.
    * @param mixed  $member   The member to look up.
    *
    * @return ValkeyGlide|int|false The reverse rank (the rank if counted high to low) of the member or
    *                         false on failure.
    * @see https://valkey.io/commands/zrevrank
    *
    * @example
    * $valkey_glide->zAdd('ds9-characters', 10, 'Sisko', 9, 'Garak', 8, 'Dax', 7, 'Odo');
    *
    * $valkey_glide->zrevrank('ds9-characters', 'Sisko');
    * $valkey_glide->zrevrank('ds9-characters', 'Garak');
    */
    public function zRevRank(string $key, mixed $member): ValkeyGlide|int|false;

    /**
     * Get the score of a member of a sorted set.
     *
     * @param string $key    The sorted set to query.
     * @param mixed  $member The member we wish to query.
     *
     * @return The score of the requested element or false if it is not found.
     *
     * @see https://valkey.io/commands/zscore
     *
     * @example
     * $valkey_glide->zAdd('telescopes', 11.9, 'LBT', 10.4, 'GTC', 10, 'HET');
     * $valkey_glide->zScore('telescopes', 'LBT');
     */
    public function zScore(string $key, mixed $member): ValkeyGlide|float|false;

    /**
     * Given one or more sorted set key names, return every element that is in the first
     * set but not any of the others.
     *
     * @param array $keys    One or more sorted sets.
     * @param array $options An array which can contain ['WITHSCORES' => true] if you want ValkeyGlide to
     *                       return members and scores.
     *
     * @return ValkeyGlide|array|false An array of members or false on failure.
     *
     * @see https://valkey.io/commands/zdiff
     *
     * @example
     * $valkey_glide->zAdd('primes', 1, 'one', 3, 'three', 5, 'five');
     * $valkey_glide->zAdd('evens', 2, 'two', 4, 'four');
     * $valkey_glide->zAdd('mod3', 3, 'three', 6, 'six');
     *
     * $valkey_glide->zDiff(['primes', 'evens', 'mod3']);
     */
    public function zdiff(array $keys, ?array $options = null): ValkeyGlide|array|false;

    /**
     * Store the difference of one or more sorted sets in a destination sorted set.
     *
     * See {@link ValkeyGlide::zdiff} for a more detailed description of how the diff operation works.
     *
     * @param string $key  The destination set name.
     * @param array  $keys One or more source key names
     *
     * @return ValkeyGlide|int|false The number of elements stored in the destination set or false on
     *                         failure.
     *
     * @see https://valkey.io/commands/zdiff
     * @see ValkeyGlide::zdiff()
     */
    public function zdiffstore(string $dst, array $keys): ValkeyGlide|int|false;

    /**
     * Compute the intersection of one or more sorted sets and return the members
     *
     * @param array $keys    One or more sorted sets.
     * @param array $weights An optional array of weights to be applied to each set when performing
     *                       the intersection.
     * @param array $options Options for how ValkeyGlide should combine duplicate elements when performing the
     *                       intersection.  See ValkeyGlide::zunion() for details.
     *
     * @return ValkeyGlide|array|false All of the members that exist in every set.
     *
     * @see https://valkey.io/commands/zinter
     *
     * @example
     * $valkey_glide->zAdd('TNG', 2, 'Worf', 2.5, 'Data', 4.0, 'Picard');
     * $valkey_glide->zAdd('DS9', 2.5, 'Worf', 3.0, 'Kira', 4.0, 'Sisko');
     *
     * $valkey_glide->zInter(['TNG', 'DS9']);
     * $valkey_glide->zInter(['TNG', 'DS9'], NULL, ['withscores' => true]);
     * $valkey_glide->zInter(['TNG', 'DS9'], NULL, ['withscores' => true, 'aggregate' => 'max']);
     */
    public function zinter(array $keys, ?array $weights = null, ?array $options = null): ValkeyGlide|array|false;

    /**
     * Similar to ZINTER but instead of returning the intersected values, this command returns the
     * cardinality of the intersected set.
     *
     * @see https://valkey.io/commands/zintercard
     * @see https://valkey.io/commands/zinter
     * @see ValkeyGlide::zinter()
     *
     * @param array $keys   One or more sorted set key names.
     * @param int   $limit  An optional upper bound on the returned cardinality.  If set to a value
     *                      greater than zero, ValkeyGlide will stop processing the intersection once the
     *                      resulting cardinality reaches this limit.
     *
     * @return ValkeyGlide|int|false The cardinality of the intersection or false on failure.
     *
     * @example
     * $valkey_glide->zAdd('zs1', 1, 'one', 2, 'two', 3, 'three', 4, 'four');
     * $valkey_glide->zAdd('zs2', 2, 'two', 4, 'four');
     *
     * $valkey_glide->zInterCard(['zs1', 'zs2']);
     */
    public function zintercard(array $keys, int $limit = -1): ValkeyGlide|int|false;

    /**
     * Compute the intersection of one or more sorted sets storing the result in a new sorted set.
     *
     * @param string $dst       The destination sorted set to store the intersected values.
     * @param array  $keys      One or more sorted set key names.
     * @param array  $weights   An optional array of floats to weight each passed input set.
     * @param string $aggregate An optional aggregation method to use.
     *
     *                          'SUM' - Store sum of all intersected members (this is the default).
     *                          'MIN' - Store minimum value for each intersected member.
     *                          'MAX' - Store maximum value for each intersected member.
     *
     * @return ValkeyGlide|int|false  The total number of members writtern to the destination set or false on failure.
     *
     * @see https://valkey.io/commands/zinterstore
     * @see https://valkey.io/commands/zinter
     *
     * @example
     * $valkey_glide->zAdd('zs1', 3, 'apples', 2, 'pears');
     * $valkey_glide->zAdd('zs2', 4, 'pears', 3, 'bananas');
     * $valkey_glide->zAdd('zs3', 2, 'figs', 3, 'pears');
     *
     * $valkey_glide->zInterStore('fruit-sum', ['zs1', 'zs2', 'zs3']);
     * $valkey_glide->zInterStore('fruit-max', ['zs1', 'zs2', 'zs3'], NULL, 'MAX');
     */
    public function zinterstore(string $dst, array $keys, ?array $weights = null, ?string $aggregate = null): ValkeyGlide|int|false;

    /**
     * Scan the members of a sorted set incrementally, using a cursor
     *
     * @param string $key        The sorted set to scan.
     * @param string $iterator   A reference to an iterator that should be initialized to NULL initially, that
     *                           will be updated after each subsequent call to ZSCAN.  Once the iterator
     *                           has returned to "0" the scan is complete.  Calling zscan() again with the
     *                           "0" iterator starts a new scan and raises E_DEPRECATED; with OPT_SCAN set
     *                           to SCAN_FINISHED_FALSE it returns false and leaves the iterator unchanged
     *                           instead.  Pass NULL to start a new scan.  An int 0 is treated as a finished
     *                           scan; other ints are rejected with a warning.
     * @param string|null $pattern An optional glob-style pattern that limits which members are returned during
     *                           the scanning process.
     * @param int    $count      A hint for ValkeyGlide that tells it how many elements it should test before returning
     *                           from the call.  The higher the more work ValkeyGlide may do in any one given call to
     *                           ZSCAN potentially blocking for longer periods of time.
     *
     * @throws ValkeyGlideException In multi() or pipeline(), where SCAN commands can't be
     *                              queued. The batch stays open: call exec() or discard().
     *
     * @return array|false An array of elements, or false on failure, which also sets the iterator to
     *                     "0".  With OPT_SCAN set to SCAN_FINISHED_FALSE, zscan() also returns false for
     *                     the finished "0" iterator.
     *
     * @see https://valkey.io/commands/zscan
     * @see https://valkey.io/commands/scan
     * @see ValkeyGlide::scan()
     *
     * NOTE:  See ValkeyGlide::scan() for detailed example code on how to call SCAN like commands.
     *
     */
    public function zscan(string $key, null|string &$iterator, ?string $pattern = null, int $count = 0): array|false;

    /**
     * Retrieve the union of one or more sorted sets
     *
     * @param array $keys     One or more sorted set key names
     * @param array $weights  An optional array with floating point weights used when performing the union.
     *                        Note that if this argument is passed, it must contain the same number of
     *                        elements as the $keys array.
     * @param array $options  An array that modifies how this command functions.
     *
     *                        <code>
     *                        $options = [
     *                            # By default when members exist in more than one set ValkeyGlide will SUM
     *                            # total score for each match.  Instead, it can return the AVG, MIN,
     *                            # or MAX value based on this option.
     *                            'AGGREGATE' => 'sum' | 'min' | 'max'
     *
     *                            # Whether ValkeyGlide should also return each members aggregated score.
     *                            'WITHSCORES' => true | false
     *                        ]
     *                        </code>
     *
     * @return ValkeyGlide|array|false The union of each sorted set or false on failure
     *
     * @example
     * $valkey_glide->del('store1', 'store2', 'store3');
     * $valkey_glide->zAdd('store1', 1, 'apples', 3, 'pears', 6, 'bananas');
     * $valkey_glide->zAdd('store2', 3, 'apples', 5, 'coconuts', 2, 'bananas');
     * $valkey_glide->zAdd('store3', 2, 'bananas', 6, 'apples', 4, 'figs');
     *
     * $valkey_glide->zUnion(['store1', 'store2', 'store3'], NULL, ['withscores' => true]);
     * $valkey_glide->zUnion(['store1', 'store3'], [2, .5], ['withscores' => true]);
     * $valkey_glide->zUnion(['store1', 'store3'], [2, .5], ['withscores' => true, 'aggregate' => 'MIN']);
     */
    public function zunion(array $keys, ?array $weights = null, ?array $options = null): ValkeyGlide|array|false;

    /**
     * Perform a union on one or more ValkeyGlide sets and store the result in a destination sorted set.
     *
     * @param string $dst       The destination set to store the union.
     * @param array  $keys      One or more input keys on which to perform our union.
     * @param array  $weights   An optional weights array used to weight each input set.
     * @param string $aggregate An optional modifier in how ValkeyGlide will combine duplicate members.
     *                          Valid:  'MIN', 'MAX', 'SUM'.
     *
     * @return ValkeyGlide|int|false The number of members stored in the destination set or false on failure.
     *
     * @see https://valkey.io/commands/zunionstore
     * @see ValkeyGlide::zunion()
     *
     * @example
     * $valkey_glide->zAdd('zs1', 1, 'one', 3, 'three');
     * $valkey_glide->zAdd('zs1', 2, 'two', 4, 'four');
     * $valkey_glide->zadd('zs3', 1, 'one', 7, 'five');
     *
     * $valkey_glide->zUnionStore('dst', ['zs1', 'zs2', 'zs3']);
     */
    public function zunionstore(string $dst, array $keys, ?array $weights = null, ?string $aggregate = null): ValkeyGlide|int|false;

    /**
     * Set the JSON value at the specified path stored at key.
     *
     * @see https://valkey.io/commands/json.set
     *
     * @param string      $key   The key of the JSON document.
     * @param string      $path  The path within the JSON document where the value will be set.
     * @param string      $value The value to set at the specific path, in JSON formatted string.
     * @param string|null $condition Optional condition: 'NX' (only if not exists) or 'XX' (only if exists).
     *
     * @return ValkeyGlide|bool|null True if the value is successfully set. Null if the condition is not met.
     *                               False on failure.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"a": 1, "b": 2}');
     * $valkey_glide->jsonSet('doc', '$.a', '3', 'XX');
     */
    public function jsonSet(string $key, string $path, string $value, ?string $condition = null): ValkeyGlide|bool|null;

    /**
     * Retrieve the JSON value at the specified path(s) stored at key.
     *
     * @see https://valkey.io/commands/json.get
     *
     * @param string       $key     The key of the JSON document.
     * @param string|array $paths   Optional. A path or array of paths within the JSON document.
     *                              If not provided, returns the entire document.
     *                              Supports JSONPath (starting with '$') and legacy path syntax.
     * @param array|null   $options Optional. Formatting options array with keys: 'indent', 'newline', 'space'.
     *                              Use JsonGetOptions::builder()->...->toArray() or pass an array directly.
     *
     * @return ValkeyGlide|string|false|null The JSON string representation of the value(s) at the path(s).
     *                                       Null if the key doesn't exist. False on failure.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"a": 1, "b": 2}');
     * $valkey_glide->jsonGet('doc');              // '{"a":1,"b":2}'
     * $valkey_glide->jsonGet('doc', '$.a');       // '[1]'
     * $valkey_glide->jsonGet('doc', ['$.a', '$.b']); // '{"$.a":[1],"$.b":[2]}'
     * $valkey_glide->jsonGet('doc', '$', ['indent' => '  ', 'newline' => "\n", 'space' => ' ']);
     * $valkey_glide->jsonGet('doc', '$', JsonGetOptions::builder()->indent('  ')->newline("\n")->space(' ')->toArray());
     */
    public function jsonGet(string $key, string|array $paths = '$', ?array $options = null): ValkeyGlide|string|false|null;

    /**
     * Delete the JSON value at the specified path stored at key.
     *
     * @see https://valkey.io/commands/json.del
     *
     * @param string $key  The key of the JSON document.
     * @param string $path Optional. The path within the JSON document. If not provided, deletes the entire document.
     *
     * @return ValkeyGlide|int|false The number of paths deleted. 0 if the key or path doesn't exist. False on failure.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"a": 1, "nested": {"a": 2}}');
     * $valkey_glide->jsonDel('doc', '$..a'); // 2
     * $valkey_glide->jsonDel('doc');         // 1 (deletes entire doc)
     */
    public function jsonDel(string $key, string $path = ''): ValkeyGlide|int|false;

    /**
     * Delete the JSON value at the specified path. Alias for jsonDel.
     *
     * @see https://valkey.io/commands/json.forget
     * @see ValkeyGlide::jsonDel()
     *
     * @param string $key  The key of the JSON document.
     * @param string $path Optional. The path within the JSON document.
     *
     * @return ValkeyGlide|int|false The number of paths deleted. 0 if the key or path doesn't exist. False on failure.
     */
    public function jsonForget(string $key, string $path = ''): ValkeyGlide|int|false;

    /**
     * Clear arrays/objects at the specified path. Numeric values are set to 0.
     *
     * @see https://valkey.io/commands/json.clear
     *
     * @param string $key  The key of the JSON document.
     * @param string $path Optional. The path within the JSON document. Defaults to root.
     *
     * @return ValkeyGlide|int|false The number of values cleared. 0 if already empty. False on failure.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"a": 1, "b": [1, 2, 3]}');
     * $valkey_glide->jsonClear('doc', '$.*'); // 2
     */
    public function jsonClear(string $key, string $path = ''): ValkeyGlide|int|false;

    /**
     * Retrieve JSON values at the specified path from multiple keys.
     *
     * @see https://valkey.io/commands/json.mget
     *
     * @param array  $keys The keys of the JSON documents.
     * @param string $path The path within the JSON documents.
     *
     * @return ValkeyGlide|array|false An array of JSON strings for each key. Null elements for keys that don't exist.
     *
     * @example
     * $valkey_glide->jsonSet('doc1', '$', '{"a": 1}');
     * $valkey_glide->jsonSet('doc2', '$', '{"a": 2}');
     * $valkey_glide->jsonMGet(['doc1', 'doc2', 'missing'], '$.a'); // ['[1]', '[2]', null]
     */
    public function jsonMGet(array $keys, string $path): ValkeyGlide|array|false;

    /**
     * Report the type of the JSON value at the specified path.
     *
     * @see https://valkey.io/commands/json.type
     *
     * @param string $key  The key of the JSON document.
     * @param string $path Optional. The path within the JSON document.
     *
     * @return ValkeyGlide|array|string|false|null For JSONPath: array of type strings. For legacy path: a type string.
     *                                             Null if the key doesn't exist. False on failure.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"a": 1, "b": "hello"}');
     * $valkey_glide->jsonType('doc', '$.a'); // ['integer']
     */
    public function jsonType(string $key, string $path = ''): ValkeyGlide|array|string|false|null;

    /**
     * Increment the numeric value at the specified path by the given number.
     *
     * @see https://valkey.io/commands/json.numincrby
     *
     * @param string $key    The key of the JSON document.
     * @param string $path   The path within the JSON document.
     * @param float  $number The number to increment by.
     *
     * @return ValkeyGlide|string|false|null A string representation of the new value(s). Null for non-numeric paths.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"a": 1}');
     * $valkey_glide->jsonNumIncrBy('doc', '$.a', 10); // '[11]'
     */
    public function jsonNumIncrBy(string $key, string $path, float $number): ValkeyGlide|string|false|null;

    /**
     * Multiply the numeric value at the specified path by the given number.
     *
     * @see https://valkey.io/commands/json.nummultby
     *
     * @param string $key    The key of the JSON document.
     * @param string $path   The path within the JSON document.
     * @param float  $number The number to multiply by.
     *
     * @return ValkeyGlide|string|false|null A string representation of the new value(s). Null for non-numeric paths.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"a": 2}');
     * $valkey_glide->jsonNumMultBy('doc', '$.a', 5); // '[10]'
     */
    public function jsonNumMultBy(string $key, string $path, float $number): ValkeyGlide|string|false|null;

    /**
     * Toggle a boolean value at the specified path.
     *
     * @see https://valkey.io/commands/json.toggle
     *
     * @param string $key  The key of the JSON document.
     * @param string $path Optional. The path within the JSON document.
     *
     * @return ValkeyGlide|array|bool|false|null For JSONPath: array of booleans. For legacy path: the toggled value.
     *                                           Null for non-boolean paths. False on failure.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"flag": true}');
     * $valkey_glide->jsonToggle('doc', '$.flag'); // [false]
     */
    public function jsonToggle(string $key, string $path = ''): ValkeyGlide|array|bool|false|null;

    /**
     * Append a string to the string value at the specified path.
     *
     * @see https://valkey.io/commands/json.strappend
     *
     * @param string $key         The key of the JSON document.
     * @param string $pathOrValue When 3 args: the path. When 2 args: the JSON string to append.
     * @param string $value       Optional. The JSON-encoded string to append (e.g., '"baz"').
     *
     * @return ValkeyGlide|array|int|false|null For JSONPath: array of new string lengths. For legacy path: the new length.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"a": "foo"}');
     * $valkey_glide->jsonStrAppend('doc', '$.a', '"bar"'); // [6]
     */
    public function jsonStrAppend(string $key, string $pathOrValue, string $value = ''): ValkeyGlide|array|int|false|null;

    /**
     * Return the length of the string at the specified path.
     *
     * @see https://valkey.io/commands/json.strlen
     *
     * @param string $key  The key of the JSON document.
     * @param string $path Optional. The path within the JSON document.
     *
     * @return ValkeyGlide|array|int|false|null For JSONPath: array of lengths. For legacy path: the string length.
     *                                          Null if the key doesn't exist. False on failure.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"a": "hello"}');
     * $valkey_glide->jsonStrLen('doc', '$.a'); // [5]
     */
    public function jsonStrLen(string $key, string $path = ''): ValkeyGlide|array|int|false|null;

    /**
     * Return the number of keys in the object at the specified path.
     *
     * @see https://valkey.io/commands/json.objlen
     *
     * @param string $key  The key of the JSON document.
     * @param string $path Optional. The path within the JSON document.
     *
     * @return ValkeyGlide|array|int|false|null For JSONPath: array of object sizes. For legacy path: the object size.
     *                                          Null if the key doesn't exist. False on failure.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"a": 1, "b": 2}');
     * $valkey_glide->jsonObjLen('doc'); // 2
     */
    public function jsonObjLen(string $key, string $path = ''): ValkeyGlide|array|int|false|null;

    /**
     * Return the key names in the object at the specified path.
     *
     * @see https://valkey.io/commands/json.objkeys
     *
     * @param string $key  The key of the JSON document.
     * @param string $path Optional. The path within the JSON document.
     *
     * @return ValkeyGlide|array|false|null For JSONPath: nested array of key names. For legacy path: array of key names.
     *                                      Null if the key doesn't exist. False on failure.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"a": 1, "b": 2}');
     * $valkey_glide->jsonObjKeys('doc'); // ['a', 'b']
     */
    public function jsonObjKeys(string $key, string $path = ''): ValkeyGlide|array|false|null;

    /**
     * Return the JSON document in RESP format.
     *
     * @see https://valkey.io/commands/json.resp
     *
     * @param string $key  The key of the JSON document.
     * @param string $path Optional. The path within the JSON document.
     *
     * @return ValkeyGlide|array|false|null The RESP representation. Null if the key doesn't exist. False on failure.
     */
    public function jsonResp(string $key, string $path = ''): ValkeyGlide|array|false|null;

    /**
     * Report memory usage in bytes for the JSON value.
     *
     * @see https://valkey.io/commands/json.debug-memory
     *
     * @param string $key  The key of the JSON document.
     * @param string $path Optional. The path within the JSON document.
     *
     * @return ValkeyGlide|array|int|false|null Memory usage in bytes. Null if the key doesn't exist. False on failure.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"a": 1}');
     * $valkey_glide->jsonDebugMemory('doc'); // e.g., 72
     */
    public function jsonDebugMemory(string $key, string $path = ''): ValkeyGlide|array|int|false|null;

    /**
     * Report the number of fields in the JSON value.
     *
     * @see https://valkey.io/commands/json.debug-fields
     *
     * @param string $key  The key of the JSON document.
     * @param string $path Optional. The path within the JSON document.
     *
     * @return ValkeyGlide|array|int|false|null Number of fields. Null if the key doesn't exist. False on failure.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"a": 1, "b": [1, 2, 3]}');
     * $valkey_glide->jsonDebugFields('doc'); // 6
     */
    public function jsonDebugFields(string $key, string $path = ''): ValkeyGlide|array|int|false|null;

    /**
     * Append one or more values to the JSON array at the specified path.
     *
     * @see https://valkey.io/commands/json.arrappend
     *
     * @param string $key    The key of the JSON document.
     * @param string $path   The path to the array within the JSON document.
     * @param string $values The JSON values to append.
     *
     * @return ValkeyGlide|array|int|false For JSONPath: array of new lengths. For legacy path: the new length.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"a": [1, 2]}');
     * $valkey_glide->jsonArrAppend('doc', '$.a', '3', '4'); // [4]
     */
    public function jsonArrAppend(string $key, string $path, string ...$values): ValkeyGlide|array|int|false;

    /**
     * Insert one or more values into the array before the given index.
     *
     * @see https://valkey.io/commands/json.arrinsert
     *
     * @param string $key       The key of the JSON document.
     * @param string $path      The path to the array within the JSON document.
     * @param int    $index     The array index before which values are inserted.
     * @param string $values The JSON values to insert.
     *
     * @return ValkeyGlide|array|int|false For JSONPath: array of new lengths. For legacy path: the new length.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"a": [1, 2, 3]}');
     * $valkey_glide->jsonArrInsert('doc', '$.a', 1, '"x"'); // [4]
     */
    public function jsonArrInsert(string $key, string $path, int $index, string ...$values): ValkeyGlide|array|int|false;

    /**
     * Search for the first occurrence of a scalar value in the array.
     *
     * @see https://valkey.io/commands/json.arrindex
     *
     * @param string $key    The key of the JSON document.
     * @param string $path   The path to the array within the JSON document.
     * @param string $scalar The JSON scalar value to search for.
     * @param int    $start  Optional. Start index (inclusive). Default 0.
     * @param int    $end    Optional. End index (exclusive). Default 0 (end of array).
     *
     * @return ValkeyGlide|array|int|false For JSONPath: array of indices (-1 if not found). For legacy path: the index.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"a": [1, 2, 3, 2]}');
     * $valkey_glide->jsonArrIndex('doc', '$.a', '2'); // [1]
     */
    public function jsonArrIndex(string $key, string $path, string $scalar, int $start = 0, int $end = 0): ValkeyGlide|array|int|false;

    /**
     * Pop an element from the array.
     *
     * @see https://valkey.io/commands/json.arrpop
     *
     * @param string $key   The key of the JSON document.
     * @param string $path  Optional. The path to the array.
     * @param int    $index Optional. The index to pop. Default -1 (last element).
     *
     * @return ValkeyGlide|array|string|false|null For JSONPath: array of popped values. For legacy path: the popped value.
     *                                             Null if the array is empty. False on failure.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"a": [10, 20, 30]}');
     * $valkey_glide->jsonArrPop('doc', '$.a');    // ['30']
     * $valkey_glide->jsonArrPop('doc', '$.a', 0); // ['10']
     */
    public function jsonArrPop(string $key, string $path = '', int $index = -1): ValkeyGlide|array|string|false|null;

    /**
     * Trim the array to a subarray [start, end], both inclusive.
     *
     * @see https://valkey.io/commands/json.arrtrim
     *
     * @param string $key   The key of the JSON document.
     * @param string $path  The path to the array within the JSON document.
     * @param int    $start The start index (inclusive).
     * @param int    $end   The end index (inclusive).
     *
     * @return ValkeyGlide|array|int|false For JSONPath: array of new lengths. For legacy path: the new length.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"a": [1, 2, 3, 4, 5]}');
     * $valkey_glide->jsonArrTrim('doc', '$.a', 1, 3); // [3] (array becomes [2, 3, 4])
     */
    public function jsonArrTrim(string $key, string $path, int $start, int $end): ValkeyGlide|array|int|false;

    /**
     * Return the length of the array at the specified path.
     *
     * @see https://valkey.io/commands/json.arrlen
     *
     * @param string $key  The key of the JSON document.
     * @param string $path Optional. The path within the JSON document.
     *
     * @return ValkeyGlide|array|int|false|null For JSONPath: array of lengths. For legacy path: the length.
     *                                          Null if the key doesn't exist. False on failure.
     *
     * @example
     * $valkey_glide->jsonSet('doc', '$', '{"a": [1, 2, 3]}');
     * $valkey_glide->jsonArrLen('doc', '$.a'); // [3]
     */
    public function jsonArrLen(string $key, string $path = ''): ValkeyGlide|array|int|false|null;

    /**
     * Create a new search index.
     *
     * @param \ValkeyGlide\Search\FtCreateBuilder $builder A configured builder with index name, fields, and options.
     *
     * @return ValkeyGlide|string|false "OK" on success, false on failure.
     *
     * @see \ValkeyGlide\Search\FtCreateBuilder
     * @see https://valkey.io/commands/ft.create/
     *
     * @example
     * use ValkeyGlide\Search\{FtCreateBuilder, FtTextField, FtNumericField, FtVectorField};
     *
     * $client->ftCreate(
     *     (new FtCreateBuilder())
     *         ->index('myindex')
     *         ->on('HASH')
     *         ->prefix(['product:'])
     *         ->addField(new FtTextField('title'))
     *         ->addField(new FtNumericField('price'))
     *         ->addField(FtVectorField::hnsw('embedding', 1536, 'COSINE')->m(40))
     * );
     */
    public function ftCreate(\ValkeyGlide\Search\FtCreateBuilder $builder): ValkeyGlide|string|false;

    /**
     * Drop an existing search index.
     *
     * @param string $index The name of the index to drop.
     *
     * @return ValkeyGlide|string|false "OK" on success, false on failure.
     *
     * @see https://valkey.io/commands/ft.dropindex/
     */
    public function ftDropIndex(string $index): ValkeyGlide|string|false;

    /**
     * Return a list of all existing search index names.
     *
     * @return ValkeyGlide|array|false Array of index name strings, or false on failure.
     *
     * @see https://valkey.io/commands/ft._list/
     */
    public function ftList(): ValkeyGlide|array|false;

    /**
     * Execute a search query against an index.
     *
     * @param \ValkeyGlide\Search\FtSearchBuilder $builder A configured search builder.
     *
     * @return ValkeyGlide|array|false The search result, or false on failure.
     *
     * @see \ValkeyGlide\Search\FtSearchBuilder
     * @see https://valkey.io/commands/ft.search/
     *
     * @example
     * use ValkeyGlide\Search\FtSearchBuilder;
     *
     * $client->ftSearch(
     *     (new FtSearchBuilder())
     *         ->index('myindex')
     *         ->query('@title:hello')
     *         ->sortBy('price', 'ASC')
     *         ->limit(0, 10)
     * );
     */
    public function ftSearch(\ValkeyGlide\Search\FtSearchBuilder $builder): ValkeyGlide|array|false;

    /**
     * Run an aggregation pipeline against an index.
     *
     * @param \ValkeyGlide\Search\FtAggregateBuilder $builder A configured aggregate builder.
     *
     * @return ValkeyGlide|array|false Array of result rows, or false on failure.
     *
     * @see \ValkeyGlide\Search\FtAggregateBuilder
     * @see https://valkey.io/commands/ft.aggregate/
     *
     * @example
     * use ValkeyGlide\Search\{FtAggregateBuilder, FtReducer};
     *
     * $client->ftAggregate(
     *     (new FtAggregateBuilder())
     *         ->index('idx')
     *         ->query('*')
     *         ->load(['__key'])
     *         ->groupBy(['@condition'], [
     *             FtReducer::count()->as('total'),
     *         ])
     * );
     */
    public function ftAggregate(\ValkeyGlide\Search\FtAggregateBuilder $builder): ValkeyGlide|array|false;

    /**
     * Return information and statistics about an index.
     *
     * @param string $index   The name of the index to inspect.
     * @param array  $options Optional associative array of info options.
     *                        <code>
     *                        $options = [
     *                            'scope'         => 'LOCAL',    # 'LOCAL', 'PRIMARY', or 'CLUSTER'
     *                            'ALLSHARDS'     => true,       # query all shards (cluster mode)
     *                            'SOMESHARDS'    => true,       # query subset of shards (cluster mode)
     *                            'CONSISTENT'    => true,       # require consistent results (cluster mode)
     *                            'INCONSISTENT'  => true,       # allow inconsistent results (cluster mode)
     *                        ];
     *                        </code>
     *
     * @return ValkeyGlide|array|false Associative array of index info, or false on failure.
     *
     * @see https://valkey.io/commands/ft.info/
     *
     * @example
     * $info = $client->ftInfo('myindex');
     * echo $info['index_name'];
     *
     * @example
     * $info = $client->ftInfo('myindex', ['scope' => 'LOCAL']);
     */
    public function ftInfo(string $index, ?array $options = null): ValkeyGlide|array|false;

    /**
     * Add an alias to an existing index.
     *
     * ftAliasAdd() is deprecated: valkey-search 1.3 does not implement the FT.ALIAS* commands, so the
     * server rejects them. The call emits E_DEPRECATED. See https://github.com/valkey-io/valkey-glide-php/issues/512
     *
     * @param string $alias The alias name to add.
     * @param string $index The index to associate the alias with.
     *
     * @return ValkeyGlide|string|false "OK" on success, false on failure.
     *
     * TODO(#512): remove ftAliasAdd().
     */
    public function ftAliasAdd(string $alias, string $index): ValkeyGlide|string|false;

    /**
     * Remove an alias from an index.
     *
     * ftAliasDel() is deprecated: valkey-search 1.3 does not implement the FT.ALIAS* commands, so the
     * server rejects them. The call emits E_DEPRECATED. See https://github.com/valkey-io/valkey-glide-php/issues/512
     *
     * @param string $alias The alias name to remove.
     *
     * @return ValkeyGlide|string|false "OK" on success, false on failure.
     *
     * TODO(#512): remove ftAliasDel().
     */
    public function ftAliasDel(string $alias): ValkeyGlide|string|false;

    /**
     * Update an existing alias to point to a different index.
     *
     * ftAliasUpdate() is deprecated: valkey-search 1.3 does not implement the FT.ALIAS* commands, so the
     * server rejects them. The call emits E_DEPRECATED. See https://github.com/valkey-io/valkey-glide-php/issues/512
     *
     * @param string $alias The alias name to update.
     * @param string $index The new index to associate the alias with.
     *
     * @return ValkeyGlide|string|false "OK" on success, false on failure.
     *
     * TODO(#512): remove ftAliasUpdate().
     */
    public function ftAliasUpdate(string $alias, string $index): ValkeyGlide|string|false;

    /**
     * Return a map of all aliases to their associated index names.
     *
     * ftAliasList() is deprecated: valkey-search 1.3 does not implement the FT.ALIAS* commands, so the
     * server rejects them. The call emits E_DEPRECATED. See https://github.com/valkey-io/valkey-glide-php/issues/512
     *
     * @return ValkeyGlide|array|false Associative array of alias => index, or false on failure.
     *
     * TODO(#512): remove ftAliasList().
     */
    public function ftAliasList(): ValkeyGlide|array|false;

    /**
     * Run a fused text + vector similarity query against an index (valkey-search 1.3.0).
     *
     * Sent as a custom command until the typed request types from valkey-glide#7456 are
     * available ([#490](https://github.com/valkey-io/valkey-glide-php/issues/490)).
     *
     * @param \ValkeyGlide\Search\FtHybridBuilder $builder A configured hybrid builder.
     *
     * @return ValkeyGlide|array|false The hybrid result, or `[rows, cursor_id]` when
     *                                 the builder requests a paged reply via withCursor().
     *
     * @see \ValkeyGlide\Search\FtHybridBuilder
     * @see https://valkey.io/commands/ft.hybrid/
     *
     * @example
     * use ValkeyGlide\Search\FtHybridBuilder;
     *
     * $client->ftHybrid(
     *     (new FtHybridBuilder())
     *         ->index('idx')
     *         ->search('@title:wireless')
     *         ->vsim('vec', '$q', k: 10)
     *         ->params(['q' => $queryVectorBytes])
     *         ->combineRrf(constant: 60.0)
     *         ->limit(0, 10)
     * );
     */
    public function ftHybrid(\ValkeyGlide\Search\FtHybridBuilder $builder): ValkeyGlide|array|false;

    /**
     * Fetch the next page of a cursor opened by `ftAggregate()`/`ftHybrid()`'s
     * `withCursor()` option (valkey-search 1.3.0). The cluster client always routes it to
     * the PRIMARY of the index's slot, regardless of its ReadFrom configuration. A
     * standalone client follows its ReadFrom configuration: with `READ_FROM_PREFER_REPLICA`
     * or an AZ-affinity strategy the cursor can be opened on a replica, and this call then
     * fails with `Cursor: not found`. Use `READ_FROM_PRIMARY` for cursor queries on a
     * standalone client; see valkey-glide#7860.
     *
     * @param string   $index    The index the cursor was opened against.
     * @param int      $cursorId The cursor ID returned by the paged query.
     * @param int|null $count    Rows to return from this page; defaults to the cursor's
     *                           own COUNT if omitted.
     *
     * @return ValkeyGlide|array|false `[rows, cursor_id]`; `cursor_id` is `0` once exhausted.
     *
     * @see https://valkey.io/commands/ft.cursor/
     */
    public function ftCursorRead(string $index, int $cursorId, ?int $count = null): ValkeyGlide|array|false;

    /**
     * Discard a cursor opened by `ftAggregate()`/`ftHybrid()`'s `withCursor()` option
     * before it would otherwise expire (valkey-search 1.3.0). The cluster client always
     * routes it to the PRIMARY of the index's slot. A standalone client follows its ReadFrom
     * configuration, so with a replica strategy it fails with `Cursor: not found` (use
     * `READ_FROM_PRIMARY` for cursor queries on a standalone client).
     *
     * @param string $index    The index the cursor was opened against.
     * @param int    $cursorId The cursor ID to discard.
     *
     * @return ValkeyGlide|bool True on success.
     *
     * @see https://valkey.io/commands/ft.cursor/
     */
    public function ftCursorDel(string $index, int $cursorId): ValkeyGlide|bool;
}

class ValkeyGlideException extends RuntimeException
{
}

class CircuitBreakerException extends ValkeyGlideException
{
}
