#include "php.h"
#include "php_ini.h"

#ifndef VALKEY_GLIDE_COMMON_H
#define VALKEY_GLIDE_COMMON_H

/* Deliberately no <ctype.h>: isgraph()/isprint() are locale-dependent and would
 * accept 0xA0-0xFF under a non-C LC_CTYPE, breaking the exact charset parity with
 * glide-core that validate_printable_ascii() below depends on. Use explicit byte
 * ranges instead. */
#include <stdio.h>
#include <sys/types.h>
#include <unistd.h>
#include <zend_smart_str.h>

#include "include/glide_bindings.h"
#include "valkey_glide_address_resolver.h"
#include "valkey_glide_credential_provider.h"

/**
 * Validate that a client metadata string (lib_name or client_info_tag) contains
 * only the characters glide-core accepts inside a single metadata field:
 * 0x21..0x27 and 0x2A..0x7E — printable ASCII excluding space, '(' and ')'.
 *
 * This is the per-field subset of the grammar enforced by glide-core's
 * validate_effective_lib_name() on the *composed* name. Parentheses are
 * excluded here because the binding itself introduces the only permitted pair
 * when composing "<base>(<tag>)"; a field that carried its own parenthesis
 * would compose into a name core rejects, so rejecting it early keeps this
 * check from accepting values that would fail downstream.
 *
 * Empty is NOT handled here: callers treat an empty field as absent (matching
 * core, where an empty effective name is treated as absent rather than an
 * error), so this function is only invoked for non-empty values.
 *
 * Rejects embedded NUL bytes, control characters, space, DEL (0x7f), any
 * non-ASCII (e.g. UTF-8) byte, and parentheses. Rejecting these before request
 * composition also prevents an embedded NUL from silently truncating the value
 * when it is later passed through strlen()/snprintf() during serialization.
 *
 * Returns 0 when every byte is acceptable, -1 otherwise.
 */
static inline int validate_printable_ascii(const char* s, size_t len) {
    for (size_t i = 0; i < len; i++) {
        unsigned char c = (unsigned char) s[i];
        if (c < 0x21 || c > 0x7e || c == '(' || c == ')') {
            return -1;
        }
    }
    return 0;
}

/*
 * Single source of truth for the PHP binding's default library name. Used by
 * the lib-name resolver so the default identity is defined in exactly one place
 * (no drift versus values hardcoded at composition sites).
 */
#define VALKEY_GLIDE_LIB_NAME "GlidePHP"

/**
 * Validate the client metadata fields (lib_name and client_info_tag) that a
 * constructor received. This is a deliberate fail-early path in front of
 * glide-core's validate_effective_lib_name(): core is the authority on the
 * composed name, but validating per field here lets the error name the
 * offending parameter, which core (seeing only the composed string) cannot do.
 *
 * An empty (zero-length) field is treated as ABSENT, not as an error, matching
 * core's behaviour where an empty effective library name is treated as absent —
 * so an empty client_info_tag yields no "(tag)" suffix rather than throwing.
 *
 * Non-empty fields must satisfy validate_printable_ascii, whose accepted set is
 * the per-field subset of core's grammar (0x21-0x27, 0x2A-0x7E: printable ASCII
 * excluding space, '(' and ')'). Keeping the two in step is what stops this
 * check from accepting a value core would later reject.
 *
 * Returns NULL when both fields are acceptable, otherwise a ready-to-throw error
 * message naming the offending field. Centralizing this here removes the
 * copy-pasted validation block that previously lived at every constructor entry
 * point (standalone, cluster, and both mock constructors).
 */
static inline const char* client_metadata_validation_error(const char* lib_name,
                                                           size_t      lib_name_len,
                                                           const char* client_info_tag,
                                                           size_t      client_info_tag_len) {
    if (lib_name != NULL && lib_name_len > 0 &&
        validate_printable_ascii(lib_name, lib_name_len) != 0) {
        return "lib_name must contain only printable ASCII characters from '!' through '~', "
               "excluding spaces and parentheses";
    }
    if (client_info_tag != NULL && client_info_tag_len > 0 &&
        validate_printable_ascii(client_info_tag, client_info_tag_len) != 0) {
        return "client_info_tag must contain only printable ASCII characters from '!' through '~', "
               "excluding spaces and parentheses";
    }
    return NULL;
}

/* ValkeyGlidePHP version */
#define VALKEY_GLIDE_PHP_VERSION "1.3.0"

#define VALKEY_GLIDE_PHP_GET_OBJECT(class_entry, o) \
    (class_entry*) ((char*) o - offsetof(class_entry, std))
#define VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(class_entry, z) \
    VALKEY_GLIDE_PHP_GET_OBJECT(class_entry, Z_OBJ_P(z))

/* NULL check so Eclipse doesn't go crazy */
#ifndef NULL
#define NULL ((void*) 0)
#endif

/* We'll fallthrough if we want to */
#ifndef __has_attribute
#define __has_attribute(x) 0
#endif

/* ValkeyGlide data types for compatibility */
#define VALKEY_GLIDE_NOT_FOUND 0
#define VALKEY_GLIDE_STRING 1
#define VALKEY_GLIDE_SET 2
#define VALKEY_GLIDE_LIST 3
#define VALKEY_GLIDE_ZSET 4
#define VALKEY_GLIDE_HASH 5
#define VALKEY_GLIDE_STREAM 6

/* Transaction modes */
#define MULTI 0
#define PIPELINE 1

#define VALKEY_GLIDE_MAX_OPTIONS 64

/* ValkeyGlide Configuration Enums */
typedef enum {
    VALKEY_GLIDE_READ_FROM_PRIMARY                          = 0,
    VALKEY_GLIDE_READ_FROM_PREFER_REPLICA                   = 1,
    VALKEY_GLIDE_READ_FROM_AZ_AFFINITY                      = 2,
    VALKEY_GLIDE_READ_FROM_AZ_AFFINITY_REPLICAS_AND_PRIMARY = 3,
    VALKEY_GLIDE_READ_FROM_AZ_AFFINITY_ALL_NODES            = 4
} valkey_glide_read_from_t;

typedef enum {
    VALKEY_GLIDE_PERIODIC_CHECKS_ENABLED_DEFAULT = 0,
    VALKEY_GLIDE_PERIODIC_CHECKS_DISABLED        = 1
} valkey_glide_periodic_checks_status_t;

/* Controls how the client discovers node roles and topology in standalone mode. */
typedef enum {
    VALKEY_GLIDE_NODE_DISCOVERY_MODE_STANDARD     = 0,
    VALKEY_GLIDE_NODE_DISCOVERY_MODE_STATIC       = 1,
    VALKEY_GLIDE_NODE_DISCOVERY_MODE_DISCOVER_ALL = 2
} valkey_glide_node_discovery_mode_t;

/* ValkeyGlide Configuration Structures */
typedef struct {
    char* host;
    int   port;
} valkey_glide_node_address_t;

typedef enum {
    VALKEY_GLIDE_SERVICE_TYPE_ELASTICACHE = 0,
    VALKEY_GLIDE_SERVICE_TYPE_MEMORYDB    = 1
} valkey_glide_service_type_t;

typedef struct {
    char*                       cluster_name;
    char*                       region;
    valkey_glide_service_type_t service_type;
    int                         refresh_interval_seconds; /* 0 means use default (300s) */
    zval* credential_provider; /* PHP callable (borrowed), NULL for the default AWS chain */
} valkey_glide_iam_config_t;

typedef struct {
    char*                      password;
    char*                      username;   /* Optional for password auth, REQUIRED for IAM */
    valkey_glide_iam_config_t* iam_config; /* NULL if using password auth */
} valkey_glide_server_credentials_t;

/* Address Constants */
#define VALKEY_GLIDE_ADDRESS_HOST "host"
#define VALKEY_GLIDE_ADDRESS_PORT "port"

/* Authentication Constants */
#define VALKEY_GLIDE_AUTH_PASSWORD "password"
#define VALKEY_GLIDE_AUTH_USERNAME "username"
#define VALKEY_GLIDE_AUTH_IAM_CONFIG "iamConfig"

/* IAM Authentication Constants */
#define VALKEY_GLIDE_IAM_SERVICE_ELASTICACHE "Elasticache"
#define VALKEY_GLIDE_IAM_SERVICE_MEMORYDB "MemoryDB"
#define VALKEY_GLIDE_IAM_CONFIG_CLUSTER_NAME "clusterName"
#define VALKEY_GLIDE_IAM_CONFIG_REGION "region"
#define VALKEY_GLIDE_IAM_CONFIG_SERVICE "service"
#define VALKEY_GLIDE_IAM_CONFIG_REFRESH_INTERVAL "refreshIntervalSeconds"

/* Connection Configuration Constants */
#define VALKEY_GLIDE_NUM_OF_RETRIES "num_of_retries"
#define VALKEY_GLIDE_FACTOR "factor"
#define VALKEY_GLIDE_EXPONENT_BASE "exponent_base"
#define VALKEY_GLIDE_JITTER_PERCENT "jitter_percent"
#define VALKEY_GLIDE_CONNECTION_TIMEOUT "connection_timeout"

#define VALKEY_GLIDE_DEFAULT_NUM_OF_RETRIES 5
#define VALKEY_GLIDE_DEFAULT_FACTOR 100
#define VALKEY_GLIDE_DEFAULT_EXPONENT_BASE 2
#define VALKEY_GLIDE_DEFAULT_JITTER_PERCENTAGE 20
#define VALKEY_GLIDE_DEFAULT_CONNECTION_TIMEOUT 2000

/* TLS Constants */
#define VALKEY_GLIDE_TLS_PREFIX "tls://"
#define VALKEY_GLIDE_SSL_PREFIX "ssl://"
#define VALKEY_GLIDE_SSL_OPTIONS "ssl"
#define VALKEY_GLIDE_VERIFY_PEER "verify_peer"
#define VALKEY_GLIDE_CAFILE "cafile"

#define VALKEY_GLIDE_USE_TLS "use_tls"
#define VALKEY_GLIDE_TLS_CONFIG "tls_config"
#define VALKEY_GLIDE_USE_INSECURE_TLS "use_insecure_tls"
#define VALKEY_GLIDE_ROOT_CERTS "root_certs"
#define VALKEY_GLIDE_CLIENT_CERT "client_cert"
#define VALKEY_GLIDE_CLIENT_KEY "client_key"
#define VALKEY_GLIDE_CLIENT_CERT_PATH "client_cert_path"
#define VALKEY_GLIDE_CLIENT_KEY_PATH "client_key_path"
#define VALKEY_GLIDE_CERT_RELOAD_INTERVAL "cert_reload_interval_seconds"

/* Maximum allowed size (in bytes) for a single certificate or private key.
 * Acts as a safeguard against accidentally loading oversized/incorrect files.
 * Matches the C# client's ConnectionConfiguration.CertificateMaxSize (10 MiB). */
#define VALKEY_GLIDE_CERTIFICATE_MAX_SIZE (10 * 1024 * 1024) /* 10 MiB */

/* Compression Constants */
#define VALKEY_GLIDE_COMPRESSION "compression"
#define VALKEY_GLIDE_COMPRESSION_ENABLED "enabled"
#define VALKEY_GLIDE_COMPRESSION_BACKEND "backend"
#define VALKEY_GLIDE_COMPRESSION_LEVEL "compression_level"
#define VALKEY_GLIDE_COMPRESSION_MIN_SIZE "min_compression_size"
#define VALKEY_GLIDE_COMPRESSION_MAX_DECOMPRESSED_SIZE "max_decompressed_size"

typedef enum {
    VALKEY_GLIDE_COMPRESSION_BACKEND_ZSTD = 0,
    VALKEY_GLIDE_COMPRESSION_BACKEND_LZ4  = 1
} valkey_glide_compression_backend_t;

typedef struct {
    uint32_t                           min_compression_size;
    uint64_t                           max_decompressed_size;
    int32_t                            compression_level;
    valkey_glide_compression_backend_t backend;
    bool                               enabled;
    bool has_compression_level;     /* true if user explicitly set compression_level */
    bool has_max_decompressed_size; /* true if user explicitly set max_decompressed_size */
} valkey_glide_compression_config_t;

/* Circuit breaker configuration */
#define VALKEY_GLIDE_CB_WINDOW_SIZE_MS "window_size_ms"
#define VALKEY_GLIDE_CB_FAILURE_RATE_THRESHOLD "failure_rate_threshold"
#define VALKEY_GLIDE_CB_MIN_ERRORS "min_errors"
#define VALKEY_GLIDE_CB_OPEN_TIMEOUT_MS "open_timeout_ms"
#define VALKEY_GLIDE_CB_COUNT_TIMEOUTS "count_timeouts"
#define VALKEY_GLIDE_CB_CONSECUTIVE_SUCCESSES "consecutive_successes"

#define VALKEY_GLIDE_CB_DEFAULT_WINDOW_SIZE_MS 10000
#define VALKEY_GLIDE_CB_DEFAULT_FAILURE_RATE_THRESHOLD 0.5
#define VALKEY_GLIDE_CB_DEFAULT_MIN_ERRORS 50
#define VALKEY_GLIDE_CB_DEFAULT_OPEN_TIMEOUT_MS 5000
#define VALKEY_GLIDE_CB_DEFAULT_COUNT_TIMEOUTS false
#define VALKEY_GLIDE_CB_DEFAULT_CONSECUTIVE_SUCCESSES 3
#define VALKEY_GLIDE_ERROR_TYPE_CIRCUIT_BREAKER_OPEN 4
/* RequestErrorType codes of the core for an I/O failure (glide-core errors.rs) */
#define VALKEY_GLIDE_ERROR_TYPE_TIMEOUT 2
#define VALKEY_GLIDE_ERROR_TYPE_DISCONNECT 3

typedef struct {
    uint32_t window_size_ms;
    float    failure_rate_threshold;
    uint32_t min_errors;
    uint32_t open_timeout_ms;
    bool     count_timeouts;
    uint32_t consecutive_successes;
} valkey_glide_circuit_breaker_config_t;

/* Client-side cache configuration */
typedef struct {
    char*  cache_id;     /* Unique cache identifier */
    size_t cache_id_len; /* Length of cache_id */
    long   max_cache_kb; /* Maximum cache size in KB */
    long   entry_ttl_ms; /* TTL for entries in milliseconds, 0 = no expiration */
    int eviction_policy; /* Eviction policy: use CONNECTION_REQUEST__EVICTION_POLICY__* constants */
    bool has_eviction_policy; /* true if user explicitly set eviction_policy */
    bool enable_metrics;      /* Whether to enable cache metrics */
    bool server_assisted;     /* Invalidate entries via CLIENT TRACKING (RESP3 only) */
} valkey_glide_client_side_cache_config_t;

typedef struct {
    int num_of_retries;
    int factor;
    int exponent_base;
    int jitter_percent;
} valkey_glide_backoff_strategy_t;

typedef struct {
    uint8_t* root_certs;      /* Certificate data bytes */
    size_t   root_certs_len;  /* Length of certificate data */
    uint8_t* client_cert;     /* Client certificate data bytes (byte-based mTLS) */
    size_t   client_cert_len; /* Length of client certificate data */
    uint8_t* client_key;      /* Client private key data bytes (byte-based mTLS) */
    size_t   client_key_len;  /* Length of client private key data */
    char*   client_cert_path; /* Path to client certificate file (path-based mTLS); NULL if unset */
    char*   client_key_path;  /* Path to client private key file (path-based mTLS); NULL if unset */
    int64_t cert_reload_interval; /* Reload cadence in seconds; -1 = unset (core default) */
    bool    use_insecure_tls;     /* Whether to use insecure TLS (skips certificate verification) */
} valkey_glide_tls_advanced_configuration_t;

typedef struct {
    valkey_glide_tls_advanced_configuration_t* tls_config;         /* NULL if not set */
    int                                        connection_timeout; /* In milliseconds. */
} valkey_glide_advanced_base_client_configuration_t;

typedef struct {
    uint32_t duration_in_sec; /* Always positive */
} valkey_glide_periodic_checks_manual_interval_t;

typedef struct {
    valkey_glide_node_address_t*                       addresses;
    valkey_glide_server_credentials_t*                 credentials;        /* NULL if not set */
    valkey_glide_backoff_strategy_t*                   reconnect_strategy; /* NULL if not set */
    char*                                              client_name;        /* NULL if not set */
    char*                                              client_az;          /* NULL if not set */
    char*                                              lib_name;           /* NULL if not set */
    char*                                              client_info_tag;    /* NULL if not set */
    valkey_glide_advanced_base_client_configuration_t* advanced_config;    /* NULL if not set */
    valkey_glide_compression_config_t*                 compression_config; /* NULL if not set */
    valkey_glide_client_side_cache_config_t*           client_side_cache;  /* NULL if not set */
    valkey_glide_circuit_breaker_config_t*             circuit_breaker;    /* NULL if not set */
    valkey_glide_read_from_t                           read_from;
    valkey_glide_node_discovery_mode_t                 node_discovery_mode;
    int                                                addresses_count;
    int                                                request_timeout;         /* -1 if not set */
    int                                                inflight_requests_limit; /* -1 if not set */
    int                                                database_id;             /* -1 if not set */
    bool                                               use_tls;
    bool                                               lazy_connect; /* false if not set */
    bool                                               search_coordinator;
    zval*   address_resolver;             /* NULL if not set - PHP callable */
    int64_t recovery_requests_queue_size; /* -1 if not set; cluster only */
} valkey_glide_base_client_configuration_t;

typedef struct {
    valkey_glide_base_client_configuration_t base;
    valkey_glide_periodic_checks_manual_interval_t*
                                          periodic_checks_manual; /* NULL if using status */
    valkey_glide_periodic_checks_status_t periodic_checks_status;
    bool refresh_topology_from_initial_nodes; /* false if not set */
} valkey_glide_cluster_client_configuration_t;

/* Configuration parsing functions */
int parse_valkey_glide_client_configuration(zval*                                     config_obj,
                                            valkey_glide_base_client_configuration_t* config);
int parse_valkey_glide_cluster_client_configuration(
    zval* config_obj, valkey_glide_cluster_client_configuration_t* config);
void free_valkey_glide_client_configuration(valkey_glide_base_client_configuration_t* config);
void free_valkey_glide_cluster_client_configuration(
    valkey_glide_cluster_client_configuration_t* config);

typedef struct {
    zval*     addresses;
    zval*     credentials;
    zval*     reconnect_strategy;
    zval*     advanced_config;
    zval*     context;           /* Stream context for TLS */
    zval*     compression;       /* Compression configuration */
    zval*     client_side_cache; /* Client-side cache configuration */
    zval*     circuit_breaker;   /* Circuit breaker configuration */
    char*     client_name;
    char*     client_az;
    char*     lib_name;
    char*     client_info_tag;
    size_t    client_name_len;
    size_t    client_az_len;
    size_t    lib_name_len;
    size_t    client_info_tag_len;
    zend_long read_from;           /* PRIMARY by default */
    zend_long node_discovery_mode; /* STANDARD by default */
    zend_long request_timeout;
    zend_long database_id;
    zend_bool use_tls;
    zend_bool request_timeout_is_null;
    zend_bool lazy_connect;
    zend_bool lazy_connect_is_null;
    zend_bool search_coordinator;
    zend_bool search_coordinator_is_null;
    zend_long recovery_requests_queue_size; /* cluster only */
    zend_bool recovery_requests_queue_size_is_null;
    zend_bool database_id_is_null;
    zval*     address_resolver; /* PHP callable or NULL */
    /* Connection timeout in milliseconds from PHPRedis-style $timeout; it takes the place of
     * advanced_config['connection_timeout'] */
    zend_long connection_timeout;
    zend_bool connection_timeout_is_null;
} valkey_glide_php_common_constructor_params_t;

void valkey_glide_init_common_constructor_params(
    valkey_glide_php_common_constructor_params_t* params);
int  valkey_glide_cluster_map_phpredis_params(valkey_glide_php_common_constructor_params_t* params,
                                              zval*                                         seeds,
                                              double                                        timeout,
                                              zend_bool timeout_is_null,
                                              double    read_timeout,
                                              zend_bool read_timeout_is_null,
                                              zval*     auth,
                                              zval*     auth_storage);
int  valkey_glide_build_client_config_base(valkey_glide_php_common_constructor_params_t* params,
                                           valkey_glide_base_client_configuration_t*     config,
                                           bool                                          is_cluster);
void valkey_glide_cleanup_client_config(valkey_glide_base_client_configuration_t* config);

/* Parses ValkeyGlideCluster's $periodic_checks (an array sets the interval, an int is a
 * PERIODIC_CHECK_* constant); see valkey_glide_cluster.c */
int valkey_glide_cluster_parse_periodic_checks(
    HashTable*                                      interval_ht,
    zend_long                                       periodic_checks,
    zend_bool                                       periodic_checks_is_null,
    valkey_glide_cluster_client_configuration_t*    config,
    valkey_glide_periodic_checks_manual_interval_t* manual_storage);

#if PHP_VERSION_ID < 80000
#define Z_PARAM_ARRAY_HT_OR_NULL(dest) Z_PARAM_ARRAY_HT_EX(dest, 1, 0)
#define Z_PARAM_STR_OR_NULL(dest) Z_PARAM_STR_EX(dest, 1, 0)
#define Z_PARAM_ZVAL_OR_NULL(dest) Z_PARAM_ZVAL_EX(dest, 1, 0)
#define Z_PARAM_BOOL_OR_NULL(dest, is_null) Z_PARAM_BOOL_EX(dest, is_null, 1, 0)
#endif

/**
 * Result processing callback type
 */

typedef int (*z_result_processor_t)(CommandResponse* response, void* output, zval* return_value);

/* Batch command structure for buffering commands - FFI aligned */
struct batch_command {
    uint8_t**            args;        /* FFI expects uint8_t** */
    uintptr_t*           arg_lengths; /* FFI expects uintptr_t* */
    void*                result_ptr;  /* Pointer to store result */
    z_result_processor_t process_result;
    /* Frees result_ptr when exec() does not pass it to process_result (discard(), a failed
     * exec(), close()). NULL when the command does not own result_ptr */
    void (*free_result)(void* result_ptr);
    uintptr_t        arg_count; /* FFI expects uintptr_t */
    enum RequestType request_type;
};

/* Client runtime options - matching PHPRedis behavior */
typedef enum {
    /* PHPRedis OPT_SERIALIZER; GLIDE only has SERIALIZER_NONE. A bool value is GLIDE's old,
     * deprecated value 1 of OPT_REPLY_LITERAL (now 8, as in PHPRedis). Remove that use in the next
     * major release. Not a class constant yet (see valkey_glide_get_option_1()). */
    VALKEY_GLIDE_OPT_SERIALIZER     = 1,
    VALKEY_GLIDE_OPT_PREFIX         = 2, /* Key prefix applied to every key argument */
    VALKEY_GLIDE_OPT_SCAN           = 4, /* SCAN behaviour: the SCAN_* bits */
    VALKEY_GLIDE_OPT_SLAVE_FAILOVER = 5, /* Cluster read routing; same value as PHPRedis */
    VALKEY_GLIDE_OPT_COMPRESSION    = 7, /* PHPRedis OPT_COMPRESSION; only COMPRESSION_NONE */
    VALKEY_GLIDE_OPT_REPLY_LITERAL  = 8, /* Return "OK" string instead of true for Ok responses */
    /* Throw on a request timeout or lost connection; GLIDE-only, far from PHPRedis's values */
    VALKEY_GLIDE_OPT_THROW_ON_IO_ERROR = 100,
    /* psubscribe() callbacks get ($client, $pattern, $channel, $message), as in PHPRedis;
     * GLIDE-only */
    VALKEY_GLIDE_OPT_PSUBSCRIBE_PHPREDIS_ORDER = 101,
    /* GLIDE-only: getOption(OPT_SERIALIZER) answers SERIALIZER_NONE instead of the deprecated
     * OPT_REPLY_LITERAL bool. TODO(#575): remove when that becomes the default. */
    VALKEY_GLIDE_OPT_REPORT_SERIALIZER = 102,
    /* Return a Lua nil from the script commands as false, as PHPRedis Redis does; GLIDE-only, and
     * ValkeyGlide only. TODO(#576): remove in 2.0, where false is the default */
    VALKEY_GLIDE_OPT_SCRIPT_NIL_AS_FALSE = 103,
} valkey_glide_option_t;

/* OPT_SERIALIZER and OPT_COMPRESSION values, numerically identical to PHPRedis. GLIDE never
 * serializes values, so SERIALIZER_NONE is the only serializer. It never compresses values as
 * PHPRedis does either: the compression connection option is the core compressing values of
 * SET-family commands in its own format, which _pack() and other commands' arguments don't get. */
#define VALKEY_GLIDE_SERIALIZER_NONE 0
#define VALKEY_GLIDE_COMPRESSION_NONE 0

/* Persistent client entry (valkey_glide_persistent.c) */
typedef struct valkey_glide_persistent_client valkey_glide_persistent_client_t;

/* OPT_SCAN values, numerically identical to PHPRedis. RETRY and PREFIX are
 * independent bits; NORETRY and NOPREFIX clear them. */
#define VALKEY_GLIDE_SCAN_NORETRY 0  /* Return empty pages to the caller (default) */
#define VALKEY_GLIDE_SCAN_RETRY 1    /* Keep scanning past empty pages */
#define VALKEY_GLIDE_SCAN_PREFIX 2   /* Prefix the SCAN MATCH pattern with OPT_PREFIX */
#define VALKEY_GLIDE_SCAN_NOPREFIX 3 /* Send the SCAN MATCH pattern unchanged (default) */
/* GLIDE only, not in PHPRedis: whether a finished "0" string iterator makes scan(), sScan(),
 * hScan() and zScan() return false. RESTART is 8, outside the getOption() bitmask, so it can't be
 * mistaken for a bitmask such as SCAN_RETRY | SCAN_FINISHED_FALSE (5).
 * TODO(#572): remove both in 2.0, where it always does */
#define VALKEY_GLIDE_SCAN_FINISHED_FALSE 4   /* Return false for a finished "0" iterator */
#define VALKEY_GLIDE_SCAN_FINISHED_RESTART 8 /* Start a new scan from "0", deprecated (default) */

/* OPT_SLAVE_FAILOVER modes - same values as PHPRedis RedisCluster::FAILOVER_* */
typedef enum {
    VALKEY_GLIDE_FAILOVER_NONE              = 0,
    VALKEY_GLIDE_FAILOVER_ERROR             = 1,
    VALKEY_GLIDE_FAILOVER_DISTRIBUTE        = 2,
    VALKEY_GLIDE_FAILOVER_DISTRIBUTE_SLAVES = 3
} valkey_glide_failover_t;

typedef struct {
    const void*           glide_client; /* Valkey Glide client pointer */
    struct batch_command* buffered_commands;
    size_t                command_count;
    size_t                command_capacity;
    int                   batch_type; /* ATOMIC, MULTI, or PIPELINE */
    bool                  is_in_batch_mode;
    bool                  is_watching; /* WATCH sent and not yet ended by EXEC or UNWATCH */
    bool raw_subscribed; /* SUBSCRIBE sent through rawcommand(), which keeps no unsubscribe count */

    /* Runtime options (like PHPRedis OPT_* settings) */
    bool         opt_reply_literal;  /* OPT_REPLY_LITERAL: return "OK" string instead of true */
    zend_string* prefix;             /* OPT_PREFIX: key prefix, NULL if unset */
    bool         scan_prefix;        /* OPT_SCAN SCAN_PREFIX: prefix the SCAN MATCH pattern */
    bool         scan_retry;         /* OPT_SCAN SCAN_RETRY: skip empty SCAN pages */
    bool         scan_false_at_end;  /* OPT_SCAN SCAN_FINISHED_FALSE: "0" iterator returns false */
    zend_long    opt_slave_failover; /* OPT_SLAVE_FAILOVER: cluster only, FAILOVER_* mode */
    bool read_from_az; /* read_from is an AZ strategy, which no FAILOVER_* mode matches exactly */
    bool server_assisted_cache; /* client_side_cache has server_assisted: keep CLIENT TRACKING on */
    /* OPT_REPLY_LITERAL was last set through the deprecated option 1, so getOption(1) answers
     * true instead of SERIALIZER_NONE while it is on */
    bool legacy_reply_literal;
    bool report_serializer; /* OPT_REPORT_SERIALIZER */

    /* Serialized connection request, kept so OPT_SLAVE_FAILOVER can recreate the client with a
     * different read_from. Cluster only; NULL for standalone clients. */
    uint8_t* connection_request;
    size_t   connection_request_len;

    AddressResolverCallback resolver_cb; /* NULL if no address resolver */

    /* Custom IAM credential provider (iamConfig credentialProvider), NULL if none */
    valkey_glide_credential_provider_t* credential_provider;

    /* Set while connect() (or the cluster constructor) or close() runs. PHP code that runs then
     * (credential provider, address resolver, autoloader, destructors) must not connect this
     * object again */
    bool connecting;
    bool closing;
    /* close() ran while connecting, before this object had a client to close */
    bool closed_while_connecting;

    /* Persistent client (persistent_id / $persistent), NULL if not persistent */
    valkey_glide_persistent_client_t* persistent;
    zend_string*                      persistent_key;
    bool  persistent_dirty;    /* request changed connection state (SELECT, ...): do not reuse */
    bool  persistent_watching; /* WATCH may be active: UNWATCH before the client is reused */
    bool  persistent_selected; /* select() was called: restore the configured database */
    char* cache_id; /* client-side cache ID the client uses (emalloc), NULL without a cache */
    /* Connection identity (SHA-256) of a new client between persistent_begin() and _store() */
    unsigned char persistent_identity[32];

    /* Last command error message (PHPRedis getLastError/clearLastError), NULL if none */
    zend_string* last_error;

    pid_t client_pid; /* process that created glide_client (fork detection) */
    bool  closed;     /* close() was called; read only while glide_client is NULL */

    bool throw_on_io_error;   /* OPT_THROW_ON_IO_ERROR */
    bool psubscribe_phpredis; /* OPT_PSUBSCRIBE_PHPREDIS_ORDER */
    bool script_nil_as_false; /* OPT_SCRIPT_NIL_AS_FALSE (ValkeyGlide only) */
    /* Queued script commands of the running exec() whose result held a nil, counted by their
     * result processors so exec() raises the deprecation notices after it frees the reply.
     * TODO(#576): remove in 2.0 */
    uint32_t script_nil_notices;
    /* Core error type (Timeout or Disconnect) and message of the last request of the current
     * method call that timed out or lost its connection; 0 and NULL if none. Captured when the
     * error is noted, so a later error recorded by a destructor or a deferred close cannot
     * change what the call throws. */
    uint8_t      pending_io_error;
    zend_string* pending_io_message;

    zend_object std; /* MUST be last - PHP allocates extra memory after this */
} valkey_glide_object;

void valkey_glide_clear_batch_state(valkey_glide_object* valkey_glide);
void valkey_glide_batch_own_result(valkey_glide_object* valkey_glide,
                                   void*                result_ptr,
                                   void (*free_result)(void* result_ptr));
void valkey_glide_batch_efree_result(void* result_ptr);
void valkey_glide_set_last_error(valkey_glide_object* valkey_glide, const char* msg);
/* Throw and return true if connect() must not run on this object now: it is still connecting or
 * closing. class_name starts the message */
bool valkey_glide_connect_busy(valkey_glide_object* valkey_glide, const char* class_name);
/* The error connect() and the cluster constructor throw after close() ran during them */
#define VALKEY_GLIDE_CLOSED_WHILE_CONNECTING "Client was closed while connecting"
/* If close() ran during connect (inside the connection's credential provider), drop the new
 * client, throw and return true. Frees conn_resp, the resolver and the provider then */
bool valkey_glide_connect_cancelled(valkey_glide_object*                valkey_glide,
                                    const ConnectionResponse*           conn_resp,
                                    AddressResolverCallback             resolver_cb,
                                    valkey_glide_credential_provider_t* provider);
void valkey_glide_clear_last_error(valkey_glide_object* valkey_glide);
void valkey_glide_record_command_error(valkey_glide_object* valkey_glide, CommandResult* result);
void valkey_glide_note_io_error(const void* glide_client, CommandResult* result);

/* For convenience we store the salt as a printable hex string which requires 2
 * characters per byte + 1 for the NULL terminator */
#define REDIS_SALT_BYTES 32
#define REDIS_SALT_SIZE ((2 * REDIS_SALT_BYTES) + 1)

ZEND_BEGIN_MODULE_GLOBALS(redis)
char salt[REDIS_SALT_SIZE];
ZEND_END_MODULE_GLOBALS(redis)

ZEND_EXTERN_MODULE_GLOBALS(redis)
#define REDIS_G(v) ZEND_MODULE_GLOBALS_ACCESSOR(redis, v)

#ifdef ZTS
#include "TSRM.h"
#endif

PHP_MINIT_FUNCTION(redis);
PHP_MSHUTDOWN_FUNCTION(redis);
PHP_MINFO_FUNCTION(redis);

zend_class_entry* get_valkey_glide_ce(void);
zend_class_entry* get_valkey_glide_exception_ce(void);
zend_class_entry* get_valkey_glide_circuit_breaker_exception_ce(void);

zend_class_entry* get_valkey_glide_cluster_ce(void);

#endif  // VALKEY_GLIDE
