/* -*- Mode: C; tab-width: 4 -*- */
/** Copyright Valkey GLIDE Project Contributors - SPDX Identifier: Apache-2.0 */


#ifdef HAVE_CONFIG_H
#include "config.h"
#endif
#include "cluster_scan_cursor.h"          // Include ClusterScanCursor class
#include "cluster_scan_cursor_arginfo.h"  // Include ClusterScanCursor arginfo header
#include "common.h"
#include "include/glide_bindings.h"
#include "logger.h"          // Include logger functionality
#include "logger_arginfo.h"  // Include logger functions arginfo - MUST BE LAST for ext_functions
#include "valkey_glide_address_resolver.h"
#include "valkey_glide_arginfo.h"          // Include generated arginfo header
#include "valkey_glide_cluster_arginfo.h"  // Include generated arginfo header
#include "valkey_glide_commands_common.h"
#include "valkey_glide_core_common.h"
#include "valkey_glide_monitor.h"
#include "valkey_glide_monitor_common.h"
#include "valkey_glide_pubsub_common.h"
#include "valkey_glide_pubsub_introspection.h"

// FFI function declarations
extern struct CommandResult* command(const void*          client_adapter_ptr,
                                     uintptr_t            request_id,
                                     enum RequestType     command_type,
                                     unsigned long        arg_count,
                                     const uintptr_t*     args,
                                     const unsigned long* args_len,
                                     const uint8_t*       route_bytes,
                                     uintptr_t            route_bytes_len,
                                     uint64_t             span_ptr);

extern void free_command_result(struct CommandResult* command_result_ptr);

extern struct CommandResult* get_cache_metrics(const void* client_adapter_ptr,
                                               uintptr_t   request_id,
                                               int32_t     metrics_type);

#include "valkey_glide_otel.h"  // Include OTEL support
#include "valkey_glide_persistent.h"
#include "valkey_glide_prefix.h"

/* Enum support includes - must be BEFORE arginfo includes */
#if PHP_VERSION_ID >= 80100
#include "zend_API.h"
#include "zend_compile.h"
#include "zend_enum.h"
#include "zend_object_handlers.h"
#include "zend_objects.h"
#endif

#include <main/php_globals.h>
#include <php_streams.h>
#include <stdbool.h>
#include <zend_exceptions.h>

#include <ext/spl/spl_exceptions.h>
#include <ext/standard/file.h>
#include <ext/standard/info.h>

/* Include configuration parsing */
extern int parse_valkey_glide_client_configuration(
    zval* config_obj, valkey_glide_base_client_configuration_t* config);
extern void free_valkey_glide_client_configuration(
    valkey_glide_base_client_configuration_t* config);

void register_mock_constructor_class(void);

/* Default values for addresses */
static const char* const DEFAULT_HOST            = "localhost";
static const int         DEFAULT_PORT_STANDALONE = 6379;
static const int         DEFAULT_PORT_CLUSTER    = 7001;

/* TLS/SSL prefix constants */
static const char* const TLS_PREFIX     = "tls://";
static const char* const SSL_PREFIX     = "ssl://";
static const size_t      TLS_PREFIX_LEN = 6;
static const size_t      SSL_PREFIX_LEN = 6;

zend_class_entry* valkey_glide_ce;
zend_class_entry* valkey_glide_exception_ce;
zend_class_entry* valkey_glide_circuit_breaker_exception_ce;

zend_class_entry* valkey_glide_cluster_ce;

/* Handlers for ValkeyGlideCluster */
zend_object_handlers valkey_glide_cluster_object_handlers;
zend_object_handlers valkey_glide_object_handlers;

zend_class_entry* get_valkey_glide_ce(void) {
    return valkey_glide_ce;
}

zend_class_entry* get_valkey_glide_exception_ce(void) {
    return valkey_glide_exception_ce;
}

zend_class_entry* get_valkey_glide_circuit_breaker_exception_ce(void) {
    return valkey_glide_circuit_breaker_exception_ce;
}

zend_class_entry* get_valkey_glide_cluster_ce(void) {
    return valkey_glide_cluster_ce;
}

void free_valkey_glide_object(zend_object* object);
void free_valkey_glide_cluster_object(zend_object* object);
PHP_METHOD(ValkeyGlide, __construct);
PHP_METHOD(ValkeyGlideCluster, __construct);

// Use the generated method table from arginfo header
// const zend_function_entry valkey_glide_methods[] = {
//     PHP_ME(ValkeyGlide, __construct, arginfo_class_ValkeyGlide___construct, ZEND_ACC_PUBLIC |
//     ZEND_ACC_CTOR)
//         PHP_FE_END};
/* Report the credential provider callable and its object to the cycle collector: they are held
 * outside the object's properties, so a callable that captures its own client would otherwise
 * never be collected before request shutdown */
static HashTable* valkey_glide_get_gc(zend_object* object, zval** table, int* n) {
    valkey_glide_object* valkey_glide =
        (valkey_glide_object*) ((char*) object - offsetof(valkey_glide_object, std));
    zend_get_gc_buffer* buffer = zend_get_gc_buffer_create();
    valkey_glide_credential_provider_gc(valkey_glide->credential_provider, buffer);
    zend_get_gc_buffer_use(buffer, table, n);
    return zend_std_get_properties(object);
}

zend_object* create_valkey_glide_object(zend_class_entry* ce) {
    valkey_glide_object* valkey_glide =
        ecalloc(1, sizeof(valkey_glide_object) + zend_object_properties_size(ce));

    zend_object_std_init(&valkey_glide->std, ce);
    object_properties_init(&valkey_glide->std, ce);

    memcpy(&valkey_glide_object_handlers,
           zend_get_std_object_handlers(),
           sizeof(valkey_glide_object_handlers));
    valkey_glide_object_handlers.offset   = offsetof(valkey_glide_object, std);
    valkey_glide_object_handlers.free_obj = free_valkey_glide_object;
    valkey_glide_object_handlers.get_gc   = valkey_glide_get_gc;
    /* A copy would share the GLIDE client handle and batch state */
    valkey_glide_object_handlers.clone_obj = NULL;
    valkey_glide->std.handlers             = &valkey_glide_object_handlers;

    return &valkey_glide->std;
}

zend_object* create_valkey_glide_cluster_object(zend_class_entry* ce)  // TODO can b remoed
{
    valkey_glide_object* valkey_glide =
        ecalloc(1, sizeof(valkey_glide_object) + zend_object_properties_size(ce));

    zend_object_std_init(&valkey_glide->std, ce);
    object_properties_init(&valkey_glide->std, ce);

    memcpy(&valkey_glide_cluster_object_handlers,
           zend_get_std_object_handlers(),
           sizeof(valkey_glide_cluster_object_handlers));
    valkey_glide_cluster_object_handlers.offset   = offsetof(valkey_glide_object, std);
    valkey_glide_cluster_object_handlers.free_obj = free_valkey_glide_object;
    valkey_glide_cluster_object_handlers.get_gc   = valkey_glide_get_gc;
    /* A copy would share the GLIDE client handle and batch state */
    valkey_glide_cluster_object_handlers.clone_obj = NULL;
    valkey_glide->std.handlers                     = &valkey_glide_cluster_object_handlers;

    return &valkey_glide->std;
}

// Forward declarations for helper functions
static HashTable* _get_stream_context_ssl_options_ht(
    valkey_glide_php_common_constructor_params_t* params);
static HashTable* _get_advanced_config_ht(valkey_glide_php_common_constructor_params_t* params);
static HashTable* _get_advanced_tls_config_ht(valkey_glide_php_common_constructor_params_t* params);

static int  _determine_connection_timeout(valkey_glide_php_common_constructor_params_t* params);
static bool _determine_use_insecure_tls(valkey_glide_php_common_constructor_params_t* params);
static bool _determine_use_tls(valkey_glide_php_common_constructor_params_t* params);

static int _load_certificate_file(const char* path, uint8_t** data, size_t* length);

static valkey_glide_tls_advanced_configuration_t* _build_advanced_tls_config(
    valkey_glide_php_common_constructor_params_t* params, bool is_cluster);
static valkey_glide_advanced_base_client_configuration_t* _build_advanced_config(
    valkey_glide_php_common_constructor_params_t* params, bool is_cluster);

static void _initialize_open_telemetry(valkey_glide_php_common_constructor_params_t* params,
                                       bool                                          is_cluster);
static bool _load_data_from_file(const char* path, uint8_t** data, size_t* length);

void valkey_glide_init_common_constructor_params(
    valkey_glide_php_common_constructor_params_t* params) {
    params->addresses                  = NULL;
    params->use_tls                    = 0;
    params->credentials                = NULL;
    params->read_from                  = 0; /* PRIMARY by default */
    params->node_discovery_mode        = 0; /* STANDARD by default */
    params->request_timeout            = 0;
    params->request_timeout_is_null    = 1;
    params->reconnect_strategy         = NULL;
    params->client_name                = NULL;
    params->client_name_len            = 0;
    params->client_az                  = NULL;
    params->client_az_len              = 0;
    params->lib_name                   = NULL;
    params->lib_name_len               = 0;
    params->client_info_tag            = NULL;
    params->client_info_tag_len        = 0;
    params->advanced_config            = NULL;
    params->lazy_connect               = 0;
    params->lazy_connect_is_null       = 1;
    params->search_coordinator         = 0;
    params->search_coordinator_is_null = 1;
    params->database_id                = 0;
    params->database_id_is_null        = 1;
    params->connection_timeout         = 0;
    params->connection_timeout_is_null = 1;
    params->context                    = NULL;
    params->compression                = NULL;
    params->client_side_cache          = NULL;
    params->circuit_breaker            = NULL;
    params->address_resolver           = NULL;

    params->recovery_requests_queue_size         = 0;
    params->recovery_requests_queue_size_is_null = 1;
}

/* A credential string reaches the core as a NUL-terminated C string, so an embedded NUL would cut
 * it short on the wire ("abc\0def" authenticates as "abc"). Returns true, with an exception
 * thrown, if zv is a string holding a NUL byte; name is the key for the message. */
static bool credential_has_nul(zval* zv, const char* name) {
    if (Z_TYPE_P(zv) != IS_STRING || !memchr(Z_STRVAL_P(zv), '\0', Z_STRLEN_P(zv))) {
        return false;
    }
    char message[96];
    snprintf(message, sizeof(message), "Credential '%s' must not contain NUL bytes.", name);
    VALKEY_LOG_ERROR("valkey_glide_build_client_config_base", message);
    zend_throw_exception(get_valkey_glide_exception_ce(), message, 0);
    return true;
}

int valkey_glide_build_client_config_base(valkey_glide_php_common_constructor_params_t* params,
                                          valkey_glide_base_client_configuration_t*     config,
                                          bool is_cluster) {
    /* Basic configuration */
    config->request_timeout =
        params->request_timeout_is_null ? -1 : params->request_timeout; /* -1 means not set */
    config->client_name = params->client_name ? params->client_name : NULL;
    /* L-7: length-aware, matching this feature's "empty means absent" semantics
     * (and the adjacent client_az handling) rather than a no-op `p ? p : NULL`. */
    config->lib_name = (params->lib_name && params->lib_name_len > 0) ? params->lib_name : NULL;
    config->client_info_tag = (params->client_info_tag && params->client_info_tag_len > 0)
                                  ? params->client_info_tag
                                  : NULL;

    /* Set inflight requests limit to -1 (unset). A synchronous API does not need a request limit
       since it is effectively one-request-at-a-time. */
    config->inflight_requests_limit = -1;

    /* Recovery requests queue size: -1 (unset) keeps the core default. Cluster only. */
    config->recovery_requests_queue_size = -1;
    if (is_cluster && !params->recovery_requests_queue_size_is_null) {
        /* The upper bound leaves room for the +1 wire encoding in create_connection_request. */
        if (params->recovery_requests_queue_size < 0 ||
            (int64_t) params->recovery_requests_queue_size > (int64_t) UINT32_MAX - 1) {
            const char* error_message =
                "recovery_requests_queue_size must be an integer between 0 and 4294967294.";
            VALKEY_LOG_ERROR("valkey_glide_build_client_config_base", error_message);
            zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
            return FAILURE;
        }
        config->recovery_requests_queue_size = (int64_t) params->recovery_requests_queue_size;
    }

    /* Set client availability zone.
     *
     * The value is forwarded to the core as a NUL-terminated C string, so an embedded NUL would be
     * silently truncated on the wire (e.g. "us-east-1a\0x" would reach the core as "us-east-1a"),
     * changing AZ-based routing without the caller's knowledge. A NUL is never part of a legitimate
     * availability-zone name, so reject any value containing one.
     *
     * The core compares availability zones with exact equality and never trims. Therefore:
     *   - An empty or whitespace-only value is treated as absent (NULL); the AZ-affinity
     * requirement below then rejects it, surfacing the misconfiguration at client creation instead
     * of letting the strategy engage, match no node, and silently spread reads across all nodes.
     *   - A value with leading or trailing whitespace (e.g. "us-east-1a\n" from
     * getenv/file_get_contents) has content but would never match a node under the core's
     * exact-equality compare, producing the same silent all-nodes fallback. It is rejected rather
     * than forwarded. Only the borrowed PHP pointer is forwarded, never a copy, so client config
     * ownership is unchanged. */
    config->client_az = NULL;
    if (params->client_az && params->client_az_len > 0) {
        bool az_has_content = false;
        for (size_t az_i = 0; az_i < params->client_az_len; az_i++) {
            char az_ch = params->client_az[az_i];
            if (az_ch == '\0') {
                const char* az_error_message = "client_az must not contain NUL bytes.";
                VALKEY_LOG_ERROR("valkey_glide_build_client_config_base", az_error_message);
                zend_throw_exception(get_valkey_glide_exception_ce(), az_error_message, 0);
                return FAILURE;
            }
            if (az_ch != ' ' && az_ch != '\t' && az_ch != '\n' && az_ch != '\r' && az_ch != '\f' &&
                az_ch != '\v') {
                az_has_content = true;
            }
        }
        if (az_has_content) {
            char first_ch = params->client_az[0];
            char last_ch  = params->client_az[params->client_az_len - 1];
            bool is_space =
                (first_ch == ' ' || first_ch == '\t' || first_ch == '\n' || first_ch == '\r' ||
                 first_ch == '\f' || first_ch == '\v' || last_ch == ' ' || last_ch == '\t' ||
                 last_ch == '\n' || last_ch == '\r' || last_ch == '\f' || last_ch == '\v');
            if (is_space) {
                const char* az_error_message =
                    "client_az must not have leading or trailing whitespace.";
                VALKEY_LOG_ERROR("valkey_glide_build_client_config_base", az_error_message);
                zend_throw_exception(get_valkey_glide_exception_ce(), az_error_message, 0);
                return FAILURE;
            }
            config->client_az = params->client_az;
        }
    }

    /* Set lazy connect option */
    config->lazy_connect = params->lazy_connect_is_null ? false : params->lazy_connect;

    config->search_coordinator =
        params->search_coordinator_is_null ? false : params->search_coordinator;

    /* Set database_id */
    config->database_id =
        params->database_id_is_null ? -1 : params->database_id; /* -1 means not set */

    /* Map read_from enum value to client's ReadFrom enum */
    switch (params->read_from) {
        case 0: /* PRIMARY */
            config->read_from = VALKEY_GLIDE_READ_FROM_PRIMARY;
            break;
        case 1: /* PREFER_REPLICA */
            config->read_from = VALKEY_GLIDE_READ_FROM_PREFER_REPLICA;
            break;
        case 2: /* AZ_AFFINITY */
            config->read_from = VALKEY_GLIDE_READ_FROM_AZ_AFFINITY;
            break;
        case 3: /* AZ_AFFINITY_REPLICAS_AND_PRIMARY */
            config->read_from = VALKEY_GLIDE_READ_FROM_AZ_AFFINITY_REPLICAS_AND_PRIMARY;
            break;
        case 4: /* AZ_AFFINITY_ALL_NODES */
            config->read_from = VALKEY_GLIDE_READ_FROM_AZ_AFFINITY_ALL_NODES;
            break;
        default: {
            const char* error_message = "Invalid read_from value.";
            VALKEY_LOG_ERROR("valkey_glide_build_client_config_base", error_message);
            zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
            return FAILURE;
        }
    }

    /* AZ affinity read strategies require a client availability zone to be set. */
    if (!config->client_az) {
        const char* az_error_message = NULL;
        switch (config->read_from) {
            case VALKEY_GLIDE_READ_FROM_AZ_AFFINITY:
                az_error_message = "client_az must be set when read_from is set to AZ_AFFINITY";
                break;
            case VALKEY_GLIDE_READ_FROM_AZ_AFFINITY_REPLICAS_AND_PRIMARY:
                az_error_message =
                    "client_az must be set when read_from is set to "
                    "AZ_AFFINITY_REPLICAS_AND_PRIMARY";
                break;
            case VALKEY_GLIDE_READ_FROM_AZ_AFFINITY_ALL_NODES:
                az_error_message =
                    "client_az must be set when read_from is set to AZ_AFFINITY_ALL_NODES";
                break;
            default:
                break;
        }

        if (az_error_message) {
            VALKEY_LOG_ERROR("valkey_glide_build_client_config_base", az_error_message);
            zend_throw_exception(get_valkey_glide_exception_ce(), az_error_message, 0);
            return FAILURE;
        }
    }

    /* Map node_discovery_mode enum value to client's NodeDiscoveryMode enum */
    switch (params->node_discovery_mode) {
        case 0: /* STANDARD */
            config->node_discovery_mode = VALKEY_GLIDE_NODE_DISCOVERY_MODE_STANDARD;
            break;
        case 1: /* STATIC */
            config->node_discovery_mode = VALKEY_GLIDE_NODE_DISCOVERY_MODE_STATIC;
            break;
        case 2: /* DISCOVER_ALL */
            config->node_discovery_mode = VALKEY_GLIDE_NODE_DISCOVERY_MODE_DISCOVER_ALL;
            break;
        default: {
            const char* error_message = "Invalid node_discovery_mode value.";
            VALKEY_LOG_ERROR("valkey_glide_build_client_config_base", error_message);
            zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
            return FAILURE;
        }
    }

    /* Process addresses array - handle multiple addresses
     * Address array is non-empty - see ValkeyGlide::__construct */
    HashTable* addresses_ht  = Z_ARRVAL_P(params->addresses);
    zend_ulong num_addresses = zend_hash_num_elements(addresses_ht);

    /* Allocate addresses array */
    config->addresses       = ecalloc(num_addresses, sizeof(valkey_glide_node_address_t));
    config->addresses_count = num_addresses;

    /* Process each address */
    zend_ulong i = 0;
    zval*      addr_val;
    ZEND_HASH_FOREACH_VAL(addresses_ht, addr_val) {
        if (Z_TYPE_P(addr_val) == IS_ARRAY) {
            HashTable* addr_ht = Z_ARRVAL_P(addr_val);

            /* Extract host */
            config->addresses[i].host = (char*) DEFAULT_HOST;

            zval* host_val = zend_hash_str_find(
                addr_ht, VALKEY_GLIDE_ADDRESS_HOST, sizeof(VALKEY_GLIDE_ADDRESS_HOST) - 1);
            if (host_val && Z_TYPE_P(host_val) == IS_STRING) {
                const char* host = Z_STRVAL_P(host_val);

                /* Strip TLS/SSL prefix if present */
                if (strncmp(host, TLS_PREFIX, TLS_PREFIX_LEN) == 0) {
                    host += TLS_PREFIX_LEN;
                } else if (strncmp(host, SSL_PREFIX, SSL_PREFIX_LEN) == 0) {
                    host += SSL_PREFIX_LEN;
                }

                config->addresses[i].host = (char*) host;
            }

            /* Extract port */
            config->addresses[i].port = is_cluster ? DEFAULT_PORT_CLUSTER : DEFAULT_PORT_STANDALONE;

            zval* port_val = zend_hash_str_find(
                addr_ht, VALKEY_GLIDE_ADDRESS_PORT, sizeof(VALKEY_GLIDE_ADDRESS_PORT) - 1);
            if (port_val && Z_TYPE_P(port_val) == IS_LONG) {
                config->addresses[i].port = Z_LVAL_P(port_val);
            }

            i++;
        } else {
            /* Invalid address format */
            const char* error_message =
                "Invalid address format. Expected array with 'host' and 'port' keys.";
            VALKEY_LOG_ERROR("php_construct", error_message);
            zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
            valkey_glide_cleanup_client_config(config);
            return FAILURE;
        }
    }
    ZEND_HASH_FOREACH_END();

    /* Process credentials if provided */
    if (params->credentials && Z_TYPE_P(params->credentials) == IS_ARRAY) {
        HashTable* cred_ht = Z_ARRVAL_P(params->credentials);

        /* Allocate credentials structure */
        config->credentials             = ecalloc(1, sizeof(valkey_glide_server_credentials_t));
        config->credentials->iam_config = NULL;

        /* Check for username */
        zval* username_val = zend_hash_str_find(
            cred_ht, VALKEY_GLIDE_AUTH_USERNAME, sizeof(VALKEY_GLIDE_AUTH_USERNAME) - 1);
        if (username_val && credential_has_nul(username_val, VALKEY_GLIDE_AUTH_USERNAME)) {
            valkey_glide_cleanup_client_config(config);
            return FAILURE;
        }
        if (username_val && Z_TYPE_P(username_val) == IS_STRING) {
            config->credentials->username = Z_STRVAL_P(username_val);
        } else {
            config->credentials->username = NULL;
        }

        /* Check for password */
        zval* password_val = zend_hash_str_find(
            cred_ht, VALKEY_GLIDE_AUTH_PASSWORD, sizeof(VALKEY_GLIDE_AUTH_PASSWORD) - 1);
        if (password_val && credential_has_nul(password_val, VALKEY_GLIDE_AUTH_PASSWORD)) {
            valkey_glide_cleanup_client_config(config);
            return FAILURE;
        }
        if (password_val && Z_TYPE_P(password_val) == IS_STRING) {
            config->credentials->password = Z_STRVAL_P(password_val);
        } else {
            config->credentials->password = NULL;
        }

        /* Check for IAM config (mutually exclusive with password) */
        zval* iam_config_val = zend_hash_str_find(
            cred_ht, VALKEY_GLIDE_AUTH_IAM_CONFIG, sizeof(VALKEY_GLIDE_AUTH_IAM_CONFIG) - 1);
        if (zend_hash_str_exists(cred_ht,
                                 VALKEY_GLIDE_IAM_CONFIG_CREDENTIAL_PROVIDER,
                                 sizeof(VALKEY_GLIDE_IAM_CONFIG_CREDENTIAL_PROVIDER) - 1)) {
            valkey_glide_cleanup_client_config(config);
            zend_throw_exception(get_valkey_glide_exception_ce(),
                                 "credentialProvider must be set inside iamConfig",
                                 0);
            return FAILURE;
        }
        if (iam_config_val && Z_TYPE_P(iam_config_val) == IS_ARRAY) {
            HashTable* iam_ht = Z_ARRVAL_P(iam_config_val);

            /* Allocate IAM config structure */
            config->credentials->iam_config = ecalloc(1, sizeof(valkey_glide_iam_config_t));

            /* Parse cluster_name (required) */
            zval* cluster_name_val =
                zend_hash_str_find(iam_ht,
                                   VALKEY_GLIDE_IAM_CONFIG_CLUSTER_NAME,
                                   sizeof(VALKEY_GLIDE_IAM_CONFIG_CLUSTER_NAME) - 1);
            if (cluster_name_val &&
                credential_has_nul(cluster_name_val, VALKEY_GLIDE_IAM_CONFIG_CLUSTER_NAME)) {
                valkey_glide_cleanup_client_config(config);
                return FAILURE;
            }
            if (cluster_name_val && Z_TYPE_P(cluster_name_val) == IS_STRING) {
                config->credentials->iam_config->cluster_name = Z_STRVAL_P(cluster_name_val);
            } else {
                config->credentials->iam_config->cluster_name = NULL;
            }

            /* Parse region (required) */
            zval* region_val = zend_hash_str_find(
                iam_ht, VALKEY_GLIDE_IAM_CONFIG_REGION, sizeof(VALKEY_GLIDE_IAM_CONFIG_REGION) - 1);
            if (region_val && credential_has_nul(region_val, VALKEY_GLIDE_IAM_CONFIG_REGION)) {
                valkey_glide_cleanup_client_config(config);
                return FAILURE;
            }
            if (region_val && Z_TYPE_P(region_val) == IS_STRING) {
                config->credentials->iam_config->region = Z_STRVAL_P(region_val);
            } else {
                config->credentials->iam_config->region = NULL;
            }

            /* Parse service type (required) */
            zval* service_val = zend_hash_str_find(iam_ht,
                                                   VALKEY_GLIDE_IAM_CONFIG_SERVICE,
                                                   sizeof(VALKEY_GLIDE_IAM_CONFIG_SERVICE) - 1);
            if (service_val && Z_TYPE_P(service_val) == IS_STRING) {
                const char* service_str = Z_STRVAL_P(service_val);
                if (strcasecmp(service_str, VALKEY_GLIDE_IAM_SERVICE_MEMORYDB) == 0) {
                    config->credentials->iam_config->service_type =
                        VALKEY_GLIDE_SERVICE_TYPE_MEMORYDB;
                } else {
                    config->credentials->iam_config->service_type =
                        VALKEY_GLIDE_SERVICE_TYPE_ELASTICACHE;
                }
            } else {
                config->credentials->iam_config->service_type =
                    VALKEY_GLIDE_SERVICE_TYPE_ELASTICACHE;
            }

            /* Parse refresh interval (optional, defaults to 300 seconds) */
            zval* refresh_val =
                zend_hash_str_find(iam_ht,
                                   VALKEY_GLIDE_IAM_CONFIG_REFRESH_INTERVAL,
                                   sizeof(VALKEY_GLIDE_IAM_CONFIG_REFRESH_INTERVAL) - 1);
            if (refresh_val && Z_TYPE_P(refresh_val) == IS_LONG) {
                config->credentials->iam_config->refresh_interval_seconds = Z_LVAL_P(refresh_val);
            } else {
                config->credentials->iam_config->refresh_interval_seconds =
                    0; /* 0 means use default */
            }

            /* Parse the custom credential provider (optional, default AWS credential chain) */
            zval* provider_val =
                zend_hash_str_find_deref(iam_ht,
                                         VALKEY_GLIDE_IAM_CONFIG_CREDENTIAL_PROVIDER,
                                         sizeof(VALKEY_GLIDE_IAM_CONFIG_CREDENTIAL_PROVIDER) - 1);
            if (provider_val && Z_TYPE_P(provider_val) != IS_NULL) {
                if (!zend_is_callable(provider_val, 0, NULL)) {
                    valkey_glide_cleanup_client_config(config);
                    zend_throw_exception(get_valkey_glide_exception_ce(),
                                         "iamConfig credentialProvider must be callable",
                                         0);
                    return FAILURE;
                }
                if (params->address_resolver && !Z_ISNULL_P(params->address_resolver)) {
                    valkey_glide_cleanup_client_config(config);
                    zend_throw_exception(
                        get_valkey_glide_exception_ce(),
                        "iamConfig credentialProvider cannot be combined with address_resolver",
                        0);
                    return FAILURE;
                }
                config->credentials->iam_config->credential_provider = provider_val;
            }

            /* Clear password when using IAM */
            config->credentials->password = NULL;

            /* Validate that username is provided for IAM */
            if (!config->credentials->username) {
                valkey_glide_cleanup_client_config(config);
                zend_throw_exception(
                    get_valkey_glide_exception_ce(), "IAM authentication requires a username", 0);
                return FAILURE;
            }
        }
    } else {
        config->credentials = NULL;
    }

    /* Process reconnect strategy if provided */
    if (params->reconnect_strategy && Z_TYPE_P(params->reconnect_strategy) == IS_ARRAY) {
        HashTable* reconnect_ht = Z_ARRVAL_P(params->reconnect_strategy);

        /* Allocate reconnect strategy structure */
        config->reconnect_strategy = ecalloc(1, sizeof(valkey_glide_backoff_strategy_t));

        /* Check for num_of_retries */
        zval* retries_val = zend_hash_str_find(
            reconnect_ht, VALKEY_GLIDE_NUM_OF_RETRIES, strlen(VALKEY_GLIDE_NUM_OF_RETRIES));
        if (retries_val && Z_TYPE_P(retries_val) == IS_LONG) {
            config->reconnect_strategy->num_of_retries = Z_LVAL_P(retries_val);
        } else {
            config->reconnect_strategy->num_of_retries = VALKEY_GLIDE_DEFAULT_NUM_OF_RETRIES;
        }

        /* Check for factor */
        zval* factor_val =
            zend_hash_str_find(reconnect_ht, VALKEY_GLIDE_FACTOR, strlen(VALKEY_GLIDE_FACTOR));
        if (factor_val && Z_TYPE_P(factor_val) == IS_LONG) {
            config->reconnect_strategy->factor = Z_LVAL_P(factor_val);
        } else {
            config->reconnect_strategy->factor = VALKEY_GLIDE_DEFAULT_FACTOR;
        }

        /* Check for exponent_base */
        zval* exponent_val = zend_hash_str_find(
            reconnect_ht, VALKEY_GLIDE_EXPONENT_BASE, strlen(VALKEY_GLIDE_EXPONENT_BASE));
        if (exponent_val && Z_TYPE_P(exponent_val) == IS_LONG) {
            config->reconnect_strategy->exponent_base = Z_LVAL_P(exponent_val);
        } else {
            config->reconnect_strategy->exponent_base = VALKEY_GLIDE_DEFAULT_EXPONENT_BASE;
        }

        /* Check for jitter_percent - optional */
        zval* jitter_val = zend_hash_str_find(
            reconnect_ht, VALKEY_GLIDE_JITTER_PERCENT, strlen(VALKEY_GLIDE_JITTER_PERCENT));
        if (jitter_val && Z_TYPE_P(jitter_val) == IS_LONG) {
            config->reconnect_strategy->jitter_percent = Z_LVAL_P(jitter_val);
        } else {
            config->reconnect_strategy->jitter_percent = VALKEY_GLIDE_DEFAULT_JITTER_PERCENTAGE;
        }
    } else {
        config->reconnect_strategy = NULL;
    }

    config->use_tls         = _determine_use_tls(params);
    config->advanced_config = _build_advanced_config(params, is_cluster);

    /* If advanced config build failed (exception thrown), clean up and return */
    if (config->advanced_config == NULL && EG(exception)) {
        valkey_glide_cleanup_client_config(config);
        return FAILURE;
    }

    // Raise an exception if insecure TLS is requested but TLS is not enabled
    if (!config->use_tls && config->advanced_config && config->advanced_config->tls_config &&
        config->advanced_config->tls_config->use_insecure_tls) {
        VALKEY_LOG_ERROR("insecure_tls_with_tls_disabled",
                         "Cannot configure insecure TLS when TLS is disabled.");
        valkey_glide_cleanup_client_config(config);
        zend_throw_exception(get_valkey_glide_exception_ce(),
                             "Cannot configure insecure TLS when TLS is disabled.",
                             0);
        return FAILURE;
    }

    // Raise an exception if mTLS client credentials are provided but TLS is not enabled
    if (!config->use_tls && config->advanced_config && config->advanced_config->tls_config &&
        (config->advanced_config->tls_config->client_cert ||
         config->advanced_config->tls_config->client_key ||
         config->advanced_config->tls_config->client_cert_path ||
         config->advanced_config->tls_config->client_key_path)) {
        VALKEY_LOG_ERROR("mtls_with_tls_disabled",
                         "Cannot configure mTLS client certificate when TLS is disabled.");
        valkey_glide_cleanup_client_config(config);
        zend_throw_exception(get_valkey_glide_exception_ce(),
                             "Cannot configure mTLS client certificate when TLS is disabled.",
                             0);
        return FAILURE;
    }

    /* Process compression configuration if provided */
    if (params->compression && Z_TYPE_P(params->compression) == IS_ARRAY) {
        HashTable* compression_ht = Z_ARRVAL_P(params->compression);

        config->compression_config = ecalloc(1, sizeof(valkey_glide_compression_config_t));

        /* Parse enabled (default: false) */
        zval* enabled_zv                    = zend_hash_str_find(compression_ht,
                                              VALKEY_GLIDE_COMPRESSION_ENABLED,
                                              sizeof(VALKEY_GLIDE_COMPRESSION_ENABLED) - 1);
        config->compression_config->enabled = enabled_zv ? zend_is_true(enabled_zv) : false;

        /* Parse backend (default: ZSTD) */
        zval* backend_zv = zend_hash_str_find(compression_ht,
                                              VALKEY_GLIDE_COMPRESSION_BACKEND,
                                              sizeof(VALKEY_GLIDE_COMPRESSION_BACKEND) - 1);
        config->compression_config->backend =
            backend_zv ? (valkey_glide_compression_backend_t) zval_get_long(backend_zv)
                       : VALKEY_GLIDE_COMPRESSION_BACKEND_ZSTD;

        /* Parse compression_level (optional) */
        zval* level_zv                                    = zend_hash_str_find(compression_ht,
                                            VALKEY_GLIDE_COMPRESSION_LEVEL,
                                            sizeof(VALKEY_GLIDE_COMPRESSION_LEVEL) - 1);
        config->compression_config->has_compression_level = (level_zv != NULL);
        config->compression_config->compression_level     = level_zv ? zval_get_long(level_zv) : 0;

        /* Parse min_compression_size (default: 64) */
        zval* min_size_zv = zend_hash_str_find(compression_ht,
                                               VALKEY_GLIDE_COMPRESSION_MIN_SIZE,
                                               sizeof(VALKEY_GLIDE_COMPRESSION_MIN_SIZE) - 1);
        config->compression_config->min_compression_size =
            min_size_zv ? (uint32_t) zval_get_long(min_size_zv) : 64;

        /* Parse max_decompressed_size (optional, default handled by core) */
        zval* max_decompressed_zv =
            zend_hash_str_find(compression_ht,
                               VALKEY_GLIDE_COMPRESSION_MAX_DECOMPRESSED_SIZE,
                               sizeof(VALKEY_GLIDE_COMPRESSION_MAX_DECOMPRESSED_SIZE) - 1);
        config->compression_config->has_max_decompressed_size = (max_decompressed_zv != NULL);
        config->compression_config->max_decompressed_size =
            max_decompressed_zv ? (uint64_t) zval_get_long(max_decompressed_zv) : 0;

        /* Validate min_compression_size */
        uint32_t min_allowed = get_min_compressed_size();
        if (config->compression_config->min_compression_size < min_allowed) {
            char error_msg[256];
            snprintf(error_msg,
                     sizeof(error_msg),
                     "min_compression_size must be at least %u bytes",
                     min_allowed);
            valkey_glide_cleanup_client_config(config);
            zend_throw_exception(get_valkey_glide_exception_ce(), error_msg, 0);
            return FAILURE;
        }
    } else {
        config->compression_config = NULL;
    }

    /* Process client-side cache configuration if provided */
    if (params->client_side_cache && Z_TYPE_P(params->client_side_cache) == IS_ARRAY) {
        HashTable* cache_ht = Z_ARRVAL_P(params->client_side_cache);

        config->client_side_cache = ecalloc(1, sizeof(valkey_glide_client_side_cache_config_t));

        /* Parse cache_id (required) */
        zval* cache_id_zv = zend_hash_str_find(cache_ht, "cache_id", sizeof("cache_id") - 1);
        if (cache_id_zv && Z_TYPE_P(cache_id_zv) == IS_STRING) {
            config->client_side_cache->cache_id     = Z_STRVAL_P(cache_id_zv);
            config->client_side_cache->cache_id_len = Z_STRLEN_P(cache_id_zv);
        } else {
            efree(config->client_side_cache);
            config->client_side_cache = NULL;
            valkey_glide_cleanup_client_config(config);
            zend_throw_exception(
                get_valkey_glide_exception_ce(), "client_side_cache requires a cache_id", 0);
            return FAILURE;
        }

        /* Parse max_cache_kb (required) */
        zval* max_cache_kb_zv =
            zend_hash_str_find(cache_ht, "max_cache_kb", sizeof("max_cache_kb") - 1);
        if (max_cache_kb_zv) {
            config->client_side_cache->max_cache_kb = zval_get_long(max_cache_kb_zv);
        } else {
            efree(config->client_side_cache);
            config->client_side_cache = NULL;
            valkey_glide_cleanup_client_config(config);
            zend_throw_exception(
                get_valkey_glide_exception_ce(), "client_side_cache requires max_cache_kb", 0);
            return FAILURE;
        }

        /* Parse entry_ttl_ms (required, 0 = no expiration) */
        zval* ttl_zv = zend_hash_str_find(cache_ht, "entry_ttl_ms", sizeof("entry_ttl_ms") - 1);
        if (ttl_zv) {
            config->client_side_cache->entry_ttl_ms = zval_get_long(ttl_zv);
        } else {
            efree(config->client_side_cache);
            config->client_side_cache = NULL;
            valkey_glide_cleanup_client_config(config);
            zend_throw_exception(
                get_valkey_glide_exception_ce(), "client_side_cache requires entry_ttl_ms", 0);
            return FAILURE;
        }

        /* Parse eviction_policy (optional, default LRU) */
        zval* eviction_zv =
            zend_hash_str_find(cache_ht, "eviction_policy", sizeof("eviction_policy") - 1);
        if (eviction_zv) {
            config->client_side_cache->eviction_policy     = (int) zval_get_long(eviction_zv);
            config->client_side_cache->has_eviction_policy = true;
        } else {
            config->client_side_cache->eviction_policy = CONNECTION_REQUEST__EVICTION_POLICY__LRU;
            config->client_side_cache->has_eviction_policy = false;
        }

        /* Parse enable_metrics (optional, default false) */
        zval* metrics_zv =
            zend_hash_str_find(cache_ht, "enable_metrics", sizeof("enable_metrics") - 1);
        config->client_side_cache->enable_metrics = metrics_zv ? zend_is_true(metrics_zv) : false;

        /* Parse server_assisted (optional, default false) */
        zval* server_assisted_zv =
            zend_hash_str_find(cache_ht, "server_assisted", sizeof("server_assisted") - 1);
        config->client_side_cache->server_assisted =
            server_assisted_zv ? zend_is_true(server_assisted_zv) : false;
    } else {
        config->client_side_cache = NULL;
    }

    /* Process circuit breaker configuration if provided */
    if (params->circuit_breaker && Z_TYPE_P(params->circuit_breaker) == IS_ARRAY) {
        HashTable* cb_ht = Z_ARRVAL_P(params->circuit_breaker);

        config->circuit_breaker = ecalloc(1, sizeof(valkey_glide_circuit_breaker_config_t));

        /* Parse window_size_ms (optional, default 10000) */
        zval* window_zv = zend_hash_str_find(
            cb_ht, VALKEY_GLIDE_CB_WINDOW_SIZE_MS, sizeof(VALKEY_GLIDE_CB_WINDOW_SIZE_MS) - 1);
        config->circuit_breaker->window_size_ms = window_zv
                                                      ? (uint32_t) zval_get_long(window_zv)
                                                      : VALKEY_GLIDE_CB_DEFAULT_WINDOW_SIZE_MS;

        /* Parse failure_rate_threshold (optional, default 0.5) */
        zval* threshold_zv = zend_hash_str_find(cb_ht,
                                                VALKEY_GLIDE_CB_FAILURE_RATE_THRESHOLD,
                                                sizeof(VALKEY_GLIDE_CB_FAILURE_RATE_THRESHOLD) - 1);
        config->circuit_breaker->failure_rate_threshold =
            threshold_zv ? (float) zval_get_double(threshold_zv)
                         : VALKEY_GLIDE_CB_DEFAULT_FAILURE_RATE_THRESHOLD;

        /* Parse min_errors (optional, default 50) */
        zval* min_errors_zv = zend_hash_str_find(
            cb_ht, VALKEY_GLIDE_CB_MIN_ERRORS, sizeof(VALKEY_GLIDE_CB_MIN_ERRORS) - 1);
        config->circuit_breaker->min_errors = min_errors_zv
                                                  ? (uint32_t) zval_get_long(min_errors_zv)
                                                  : VALKEY_GLIDE_CB_DEFAULT_MIN_ERRORS;

        /* Parse open_timeout_ms (optional, default 5000) */
        zval* open_timeout_zv = zend_hash_str_find(
            cb_ht, VALKEY_GLIDE_CB_OPEN_TIMEOUT_MS, sizeof(VALKEY_GLIDE_CB_OPEN_TIMEOUT_MS) - 1);
        config->circuit_breaker->open_timeout_ms = open_timeout_zv
                                                       ? (uint32_t) zval_get_long(open_timeout_zv)
                                                       : VALKEY_GLIDE_CB_DEFAULT_OPEN_TIMEOUT_MS;

        /* Parse count_timeouts (optional, default false) */
        zval* count_timeouts_zv = zend_hash_str_find(
            cb_ht, VALKEY_GLIDE_CB_COUNT_TIMEOUTS, sizeof(VALKEY_GLIDE_CB_COUNT_TIMEOUTS) - 1);
        config->circuit_breaker->count_timeouts = count_timeouts_zv
                                                      ? zend_is_true(count_timeouts_zv)
                                                      : VALKEY_GLIDE_CB_DEFAULT_COUNT_TIMEOUTS;

        /* Parse consecutive_successes (optional, default 3) */
        zval* consecutive_zv =
            zend_hash_str_find(cb_ht,
                               VALKEY_GLIDE_CB_CONSECUTIVE_SUCCESSES,
                               sizeof(VALKEY_GLIDE_CB_CONSECUTIVE_SUCCESSES) - 1);
        config->circuit_breaker->consecutive_successes =
            consecutive_zv ? (uint32_t) zval_get_long(consecutive_zv)
                           : VALKEY_GLIDE_CB_DEFAULT_CONSECUTIVE_SUCCESSES;
    } else {
        config->circuit_breaker = NULL;
    }

    config->address_resolver = params->address_resolver;

    _initialize_open_telemetry(params, is_cluster);
    if (EG(exception)) {
        valkey_glide_cleanup_client_config(config);
        return FAILURE;
    }
    return SUCCESS;
}

const zend_function_entry valkey_glide_cluster_methods[] = {
    PHP_ME(ValkeyGlideCluster,
           __construct,
           arginfo_class_ValkeyGlideCluster___construct,
           ZEND_ACC_PUBLIC | ZEND_ACC_CTOR) PHP_FE_END};

/* valkey_glide.max_persistent_clients: persistent clients kept per process */
PHP_INI_BEGIN()
PHP_INI_ENTRY("valkey_glide.max_persistent_clients",
              VALKEY_GLIDE_DEFAULT_MAX_PERSISTENT_CLIENTS,
              PHP_INI_SYSTEM,
              NULL)
PHP_INI_END()

/**
 * PHP_MINIT_FUNCTION
 */
/* Fork guard: GLIDE's Rust runtime does not survive fork(), so a method called
 * on a client inherited from the parent process throws instead of using it.
 * Methods run through valkey_glide_fork_guard(), which then calls the original
 * handler. Wrapping the handlers (rather than an object handler such as
 * get_method) also covers call_user_func(), Reflection and closures. The same
 * wrapper checks a ValkeyGlide or ValkeyGlideCluster method called without a
 * client (after close() or before connecting): it throws with
 * OPT_THROW_ON_IO_ERROR, and otherwise raises E_DEPRECATED. */
#define FORK_GUARD_CLASSES 3
#define FORK_GUARD_MONITOR 2 /* index of ValkeyGlideMonitor */
static zend_class_entry* fork_guard_classes[FORK_GUARD_CLASSES];
/* Original handlers per class, keyed by method name as declared */
static HashTable fork_guard_handlers[FORK_GUARD_CLASSES];

/* Methods that do not use the client handle (or release it) stay callable */
static bool fork_guard_exempt(zend_string* name) {
    return zend_string_equals_literal_ci(name, "close") ||
           zend_string_equals_literal_ci(name, "__destruct") ||
           zend_string_equals_literal_ci(name, "getLastError") ||
           zend_string_equals_literal_ci(name, "clearLastError") ||
           zend_string_equals_literal_ci(name, "getOption") ||
           zend_string_equals_literal_ci(name, "setOption") ||
           zend_string_equals_literal_ci(name, "_prefix") ||
           zend_string_equals_literal_ci(name, "_serialize") ||
           zend_string_equals_literal_ci(name, "_unserialize") ||
           zend_string_equals_literal_ci(name, "_pack") ||
           zend_string_equals_literal_ci(name, "_unpack");
}

/* Wrapped methods that create the client or do not use it */
static bool wrapped_without_client(zend_string* name) {
    return zend_string_equals_literal_ci(name, "__construct") ||
           zend_string_equals_literal_ci(name, "connect") ||
           zend_string_equals_literal_ci(name, "pconnect") ||
           zend_string_equals_literal_ci(name, "getStatistics");
}

/* Methods that run without a client: the unwrapped ones above and wrapped_without_client(). Every
 * other method is checked on a closed or never-connected client. */
static bool closed_guard_exempt(zend_string* name) {
    return fork_guard_exempt(name) || wrapped_without_client(name);
}

/* Methods whose handler already throws its own ValkeyGlideException without a client. Without
 * OPT_THROW_ON_IO_ERROR they run as before and get no deprecation notice: they never returned
 * false. TODO(#574): remove with the notice in 2.0. */
static bool closed_guard_throws_own(zend_string* name) {
    return zend_string_equals_literal_ci(name, "getCacheHitRate") ||
           zend_string_equals_literal_ci(name, "getCacheMissRate") ||
           zend_string_equals_literal_ci(name, "getCacheEntryCount") ||
           zend_string_equals_literal_ci(name, "getCacheEvictions") ||
           zend_string_equals_literal_ci(name, "getCacheExpirations") ||
           zend_string_equals_literal_ci(name, "getCacheTotalLookups") ||
           zend_string_equals_literal_ci(name, "updateConnectionPassword") ||
           zend_string_equals_literal_ci(name, "clearConnectionPassword") ||
           zend_string_equals_literal_ci(name, "refreshIamToken") ||
           zend_string_equals_literal_ci(name, "subscribe") ||
           zend_string_equals_literal_ci(name, "psubscribe") ||
           zend_string_equals_literal_ci(name, "ssubscribe") ||
           zend_string_equals_literal_ci(name, "unsubscribe") ||
           zend_string_equals_literal_ci(name, "punsubscribe") ||
           zend_string_equals_literal_ci(name, "sunsubscribe") ||
           zend_string_equals_literal_ci(name, "publish") ||
           zend_string_equals_literal_ci(name, "spublish") ||
           zend_string_equals_literal_ci(name, "pubsub");
}

/* A handler that throws its own ValkeyGlideException for a failed request (publish(), pubsub(),
 * fcall(), the JSON and FT commands, ...) throws it with code 0. If that exception carries the
 * message of the request that timed out or lost its connection, give it the core's error type as
 * its code, as the wrapper's own exception has. Any other exception keeps its code. */
static void valkey_glide_io_error_set_code(zend_string* message, uint8_t type) {
    zend_object* ex = EG(exception);
    zval         rv;
    zval*        prop;

    if (!message || ex->ce != get_valkey_glide_exception_ce()) {
        return;
    }
    prop = zend_read_property_ex(zend_ce_exception, ex, ZSTR_KNOWN(ZEND_STR_CODE), 1, &rv);
    if (Z_TYPE_P(prop) != IS_LONG || Z_LVAL_P(prop) != 0) {
        return;
    }
    prop = zend_read_property_ex(zend_ce_exception, ex, ZSTR_KNOWN(ZEND_STR_MESSAGE), 1, &rv);
    if (Z_TYPE_P(prop) != IS_STRING || !zend_string_equals(Z_STR_P(prop), message)) {
        return;
    }
    zend_update_property_long(zend_ce_exception, ex, ZEND_STRL("code"), type);
}

/* Run a ValkeyGlide or ValkeyGlideCluster method. With OPT_THROW_ON_IO_ERROR, a request of the
 * call that timed out or lost its connection throws instead of returning the handler's result,
 * with the core's message and its error type (2 Timeout, 3 Disconnect) as the code. A handler
 * that already threw for that request keeps its exception, which gets the same code. A nested
 * call on the same object (from a resolver, destructor or pub/sub callback) gets its own error,
 * and the outer call's error is restored after it. */
static void valkey_glide_io_error_call(zif_handler handler, INTERNAL_FUNCTION_PARAMETERS) {
    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_GET_OBJECT(valkey_glide_object, Z_OBJ(EX(This)));
    uint8_t      outer_type          = valkey_glide->pending_io_error;
    zend_string* outer_message       = valkey_glide->pending_io_message;
    valkey_glide->pending_io_error   = 0;
    valkey_glide->pending_io_message = NULL;

    handler(INTERNAL_FUNCTION_PARAM_PASSTHRU);

    uint8_t      type                = valkey_glide->pending_io_error;
    zend_string* message             = valkey_glide->pending_io_message;
    valkey_glide->pending_io_error   = outer_type;
    valkey_glide->pending_io_message = outer_message;
    if (type && valkey_glide->throw_on_io_error) {
        if (EG(exception)) {
            valkey_glide_io_error_set_code(message, type);
        } else {
            zval_ptr_dtor(return_value);
            ZVAL_UNDEF(return_value);
            zend_throw_exception(get_valkey_glide_exception_ce(),
                                 message ? ZSTR_VAL(message) : "Request failed with an I/O error",
                                 type);
        }
    }
    if (message) {
        zend_string_release(message);
    }
}

static ZEND_NAMED_FUNCTION(valkey_glide_fork_guard) {
    zend_function* func  = EX(func);
    int            index = 0;
    /* Relies on scope being the native class that declared the method, which
     * holds for internal methods inherited by a user subclass too (their scope
     * stays ValkeyGlide/ValkeyGlideCluster); the subclass cases in
     * tests/scripts/fork_inherited_client.php guard this */
    while (index < FORK_GUARD_CLASSES && func->common.scope != fork_guard_classes[index]) {
        index++;
    }
    zif_handler handler = index < FORK_GUARD_CLASSES
                              ? (zif_handler) zend_hash_find_ptr(&fork_guard_handlers[index],
                                                                 func->common.function_name)
                              : NULL;
    if (!handler) {
        /* Unreachable unless a wrapped method's scope changed (see above) */
        zend_throw_error(
            NULL, "Valkey GLIDE: no handler for method %s", ZSTR_VAL(func->common.function_name));
        RETURN_THROWS();
    }

    /* Non-static methods only are wrapped, so $this is an instance of the class */
    zend_object* object = Z_OBJ(EX(This));
    bool         inherited;
    if (index == FORK_GUARD_MONITOR) {
        valkey_glide_monitor_object* monitor = VALKEY_GLIDE_MONITOR_GET_OBJECT(object);
        inherited = monitor->monitor_client_ptr && monitor->client_pid != getpid();
    } else {
        valkey_glide_object* valkey_glide =
            VALKEY_GLIDE_PHP_GET_OBJECT(valkey_glide_object, object);
        inherited = valkey_glide->glide_client && valkey_glide->client_pid != getpid();
        /* Without a client most handlers return false, which reads as a cache miss */
        if (!inherited && !valkey_glide->glide_client &&
            !closed_guard_exempt(func->common.function_name)) {
            const char* message =
                valkey_glide->closed ? VALKEY_GLIDE_CLOSED_ERROR : VALKEY_GLIDE_NOT_CONNECTED_ERROR;
            if (valkey_glide->throw_on_io_error) {
                /* The handler does not run, so a deprecated method gives no notice */
                zend_throw_exception(get_valkey_glide_exception_ce(), message, 0);
                RETURN_THROWS();
            }
            /* TODO(#574): throw by default in 2.0 and drop the notice */
            if (!closed_guard_throws_own(func->common.function_name)) {
                php_error_docref(NULL,
                                 E_DEPRECATED,
                                 "%s: calling a command on it is deprecated and throws "
                                 "ValkeyGlideException in a later major release; set "
                                 "OPT_THROW_ON_IO_ERROR to throw now",
                                 message);
            }
            if (EG(exception)) {
                RETURN_THROWS();
            }
        }
    }
    if (inherited) {
        zend_throw_exception(get_valkey_glide_exception_ce(), VALKEY_GLIDE_FORK_ERROR, 0);
        RETURN_THROWS();
    }

    if (index == FORK_GUARD_MONITOR) {
        handler(INTERNAL_FUNCTION_PARAM_PASSTHRU);
        return;
    }

    /* User code in the arguments may close or replace the client the handler holds */
    valkey_glide_object* valkey_glide = VALKEY_GLIDE_PHP_GET_OBJECT(valkey_glide_object, object);
    const void*          started =
        wrapped_without_client(func->common.function_name) ? NULL : valkey_glide->glide_client;
    valkey_glide_call_t* call = valkey_glide_call_push(valkey_glide, started);
    valkey_glide_io_error_call(handler, INTERNAL_FUNCTION_PARAM_PASSTHRU);
    bool blocked = valkey_glide_call_pop(call);
    if (blocked && !EG(exception)) {
        /* As for a call on a closed client; the methods that throw their own exception there
         * throw here too */
        if (valkey_glide->throw_on_io_error ||
            closed_guard_throws_own(func->common.function_name)) {
            zend_throw_exception(get_valkey_glide_exception_ce(), VALKEY_GLIDE_CLOSED_ERROR, 0);
        } else {
            zval_ptr_dtor(return_value);
            RETVAL_FALSE;
            php_error_docref(NULL,
                             E_DEPRECATED,
                             "%s: calling a command on it is deprecated and throws "
                             "ValkeyGlideException in a later major release; set "
                             "OPT_THROW_ON_IO_ERROR to throw now",
                             VALKEY_GLIDE_CLOSED_ERROR);
        }
    }
}

static bool fork_guard_wraps(zend_class_entry* ce, zend_function* func) {
    return func->type == ZEND_INTERNAL_FUNCTION && func->common.scope == ce &&
           !(func->common.fn_flags & ZEND_ACC_STATIC) &&
           !fork_guard_exempt(func->common.function_name);
}

static void fork_guard_wrap_class(int index, zend_class_entry* ce) {
    fork_guard_classes[index] = ce;
    zend_hash_init(&fork_guard_handlers[index], 0, NULL, NULL, 1);

    zend_function* func;
    ZEND_HASH_FOREACH_PTR(&ce->function_table, func) {
        if (!fork_guard_wraps(ce, func)) {
            continue;
        }
        /* A persistent copy of the name: opcache may move interned strings */
        zend_string* name = zend_string_init(
            ZSTR_VAL(func->common.function_name), ZSTR_LEN(func->common.function_name), 1);
        zend_hash_add_ptr(
            &fork_guard_handlers[index], name, (void*) func->internal_function.handler);
        zend_string_release_ex(name, 1);
        func->internal_function.handler = valkey_glide_fork_guard;
    }
    ZEND_HASH_FOREACH_END();
}

static void fork_guard_minit(void) {
    fork_guard_wrap_class(0, valkey_glide_ce);
    fork_guard_wrap_class(1, valkey_glide_cluster_ce);
    fork_guard_wrap_class(FORK_GUARD_MONITOR, valkey_glide_monitor_ce);
}

/* Restore the original handlers */
static void fork_guard_mshutdown(void) {
    for (int i = 0; i < FORK_GUARD_CLASSES; i++) {
        zend_class_entry* ce = fork_guard_classes[i];
        if (!ce) {
            continue;
        }
        zend_function* func;
        ZEND_HASH_FOREACH_PTR(&ce->function_table, func) {
            if (func->type == ZEND_INTERNAL_FUNCTION &&
                func->internal_function.handler == valkey_glide_fork_guard) {
                zif_handler handler = (zif_handler) zend_hash_find_ptr(&fork_guard_handlers[i],
                                                                       func->common.function_name);
                if (handler) {
                    func->internal_function.handler = handler;
                }
            }
        }
        ZEND_HASH_FOREACH_END();
        zend_hash_destroy(&fork_guard_handlers[i]);
        fork_guard_classes[i] = NULL;
    }
}

PHP_MINIT_FUNCTION(valkey_glide) {
    /* Initialize the logger system early to prevent crashes */
    int logger_result = valkey_glide_logger_init("warn", NULL);
    if (logger_result != 0) {
        /* Log initialization failed, but continue - logger will auto-init on first use */
        php_error_docref(
            NULL,
            E_WARNING,
            "Failed to initialize ValkeyGlide logger, will auto-initialize on first use");
    }
    valkey_glide_logger_debug("php_init", "Initializing Valkey Glide PHP extension");
    /* Shared by all threads; created once, before any request */
    init_pubsub_callbacks();
    REGISTER_INI_ENTRIES();
    valkey_glide_persistent_minit(module_number);
    /* ValkeyGlide class - use generated registration function */
    valkey_glide_ce = register_class_ValkeyGlide();

    /* ValkeyGlideCluster class - manual registration for now */

    valkey_glide_cluster_ce = register_class_ValkeyGlideCluster();

    /* Register ClusterScanCursor class */
    register_cluster_scan_cursor_class();

    /* Register ValkeyGlideMonitor + ValkeyGlideMonitorLine classes */
    register_valkey_glide_monitor_classes();

    /* Register mock constructor class used for testing only. */
    register_mock_constructor_class();

    /* After the classes above are registered */
    fork_guard_minit();

    /* ValkeyGlideException class */
    valkey_glide_exception_ce = register_class_ValkeyGlideException(spl_ce_RuntimeException);
    if (!valkey_glide_exception_ce) {
        php_error_docref(NULL, E_ERROR, "Failed to register ValkeyGlideException class");
        return FAILURE;
    }

    /* CircuitBreakerException class */
    valkey_glide_circuit_breaker_exception_ce =
        register_class_CircuitBreakerException(valkey_glide_exception_ce);
    if (!valkey_glide_circuit_breaker_exception_ce) {
        php_error_docref(NULL, E_ERROR, "Failed to register CircuitBreakerException class");
        return FAILURE;
    }

    /* Set object creation handlers */
    if (valkey_glide_ce) {
        valkey_glide_ce->create_object = create_valkey_glide_object;
    }
    if (valkey_glide_cluster_ce) {
        valkey_glide_cluster_ce->create_object = create_valkey_glide_cluster_object;
    }

    return SUCCESS;
}

PHP_MSHUTDOWN_FUNCTION(valkey_glide) {
    fork_guard_mshutdown();
    UNREGISTER_INI_ENTRIES();
    valkey_glide_pubsub_shutdown();
    valkey_glide_monitor_shutdown();
    valkey_glide_otel_shutdown();
    return SUCCESS;
}

PHP_RSHUTDOWN_FUNCTION(valkey_glide) {
    /* Clients still open (in static properties, for example) are freed after this */
    valkey_glide_resolver_request_shutdown();
    /* Credential provider callables are request memory; their clients get no new credentials */
    valkey_glide_credential_request_shutdown();
    /* Closes deferred by a resolver callable or a running call; request shutdown has reset the
     * callable count, and a bailout can leave calls behind */
    valkey_glide_calls_reset();
    valkey_glide_run_deferred_closes();
    /* Pub/sub callbacks registered by this request are request memory */
    valkey_glide_pubsub_request_shutdown();
    valkey_glide_prefix_shutdown();
    valkey_glide_persistent_request_shutdown();
    return SUCCESS;
}

/* Declare a hard dependency on ext/json: ValkeyGlideMonitorLine decodes MONITOR
 * argument arrays with php_json_decode, so json must initialize first. */
static const zend_module_dep valkey_glide_deps[] = {ZEND_MOD_REQUIRED("json") ZEND_MOD_END};

zend_module_entry valkey_glide_module_entry = {STANDARD_MODULE_HEADER_EX,
                                               NULL,
                                               valkey_glide_deps,
                                               "valkey_glide",
                                               ext_functions,
                                               PHP_MINIT(valkey_glide),
                                               PHP_MSHUTDOWN(valkey_glide),
                                               NULL,
                                               PHP_RSHUTDOWN(valkey_glide),
                                               NULL,
                                               VALKEY_GLIDE_PHP_VERSION,
                                               STANDARD_MODULE_PROPERTIES};

#ifdef COMPILE_DL_VALKEY_GLIDE
ZEND_GET_MODULE(valkey_glide)
#endif

/* Store the last command error message on the object (PHPRedis getLastError semantics):
 * a new error overwrites the previous one; successful commands do not clear it.
 *
 * glide-core (redis-rs) reformats server errors as
 * "An error was signalled by the server: - <ErrorKind>: <detail>", so strip the glide
 * prefix. glide-core returns a NOSCRIPT reply as the server's own text
 * ("NOSCRIPT <detail>"), which PHPRedis-compatible consumers pattern-match (e.g. Symfony
 * Lock RedisStore checks str_starts_with($err, 'NOSCRIPT') to reload missing scripts). */
void valkey_glide_set_last_error(valkey_glide_object* valkey_glide, const char* msg) {
    static const char server_prefix[] = "An error was signalled by the server: - ";

    if (!valkey_glide || !msg) {
        return;
    }

    if (strncmp(msg, server_prefix, sizeof(server_prefix) - 1) == 0) {
        msg += sizeof(server_prefix) - 1;
    }
    /* valkey_glide_note_io_error() and the command path can record the same error. Returning
     * early also matters when msg is last_error's own text: the release below would free it
     * before the copy (a use-after-free). */
    if (valkey_glide->last_error &&
        zend_string_equals_cstr(valkey_glide->last_error, msg, strlen(msg))) {
        return;
    }
    valkey_glide_clear_last_error(valkey_glide);
    valkey_glide->last_error = zend_string_init(msg, strlen(msg), 0);
}

void valkey_glide_clear_last_error(valkey_glide_object* valkey_glide) {
    if (valkey_glide && valkey_glide->last_error) {
        zend_string_release(valkey_glide->last_error);
        valkey_glide->last_error = NULL;
    }
}

/* Record the error carried by a CommandResult, if any. Shared by all command
 * execution paths that report failures by returning false. */
void valkey_glide_record_command_error(valkey_glide_object* valkey_glide, CommandResult* result) {
    if (valkey_glide && result && result->command_error) {
        valkey_glide_set_last_error(valkey_glide,
                                    result->command_error->command_error_message
                                        ? result->command_error->command_error_message
                                        : "Command execution failed");
    }
}

/* Called right after each FFI request a method makes for its caller: a request timeout or lost
 * connection marks the object that owns glide_client, so the method wrapper can throw for it
 * (OPT_THROW_ON_IO_ERROR), and sets its last error whichever path handles the result. Server
 * error replies have other codes and are left to the command path. */
void valkey_glide_note_io_error(const void* glide_client, CommandResult* result) {
    if (!result || !result->command_error) {
        return;
    }
    RequestErrorType type = result->command_error->command_error_type;
    if (type != VALKEY_GLIDE_ERROR_TYPE_TIMEOUT && type != VALKEY_GLIDE_ERROR_TYPE_DISCONNECT) {
        return;
    }
    /* NULL if a resolver callable closed the object while the request ran */
    valkey_glide_object* valkey_glide = valkey_glide_prefix_find_object(glide_client);
    if (!valkey_glide) {
        return;
    }
    valkey_glide_record_command_error(valkey_glide, result);
    /* The later of two failed requests of one call decides what it throws */
    if (valkey_glide->pending_io_message) {
        zend_string_release(valkey_glide->pending_io_message);
    }
    valkey_glide->pending_io_error = (uint8_t) type;
    valkey_glide->pending_io_message =
        valkey_glide->last_error ? zend_string_copy(valkey_glide->last_error) : NULL;
}

void free_valkey_glide_object(zend_object* object) {
    valkey_glide_object* valkey_glide = VALKEY_GLIDE_PHP_GET_OBJECT(valkey_glide_object, object);

    /* Free buffered batch commands if object is destroyed mid-batch */
    valkey_glide_clear_batch_state(valkey_glide);

    /* Free the last error message if set */
    valkey_glide_clear_last_error(valkey_glide);
    if (valkey_glide->pending_io_message) {
        zend_string_release(valkey_glide->pending_io_message);
        valkey_glide->pending_io_message = NULL;
    }

    if (valkey_glide->prefix) {
        zend_string_release(valkey_glide->prefix);
        valkey_glide->prefix = NULL;
    }

    /* Close the Valkey Glide client (freeing its address resolver), or keep a persistent one
     * for the next request */
    valkey_glide_release_client(valkey_glide, false);

    if (valkey_glide->connection_request) {
        efree(valkey_glide->connection_request);
        valkey_glide->connection_request = NULL;
    }

    /* Clean up the standard object */
    zend_object_std_dtor(&valkey_glide->std);
}

/**
 * Helper function to clean up client configuration structures
 */
void valkey_glide_cleanup_client_config(valkey_glide_base_client_configuration_t* config) {
    if (config->addresses) {
        efree(config->addresses);
        config->addresses = NULL;
    }

    if (config->credentials) {
        if (config->credentials->iam_config) {
            efree(config->credentials->iam_config);
            config->credentials->iam_config = NULL;
        }
        efree(config->credentials);
        config->credentials = NULL;
    }

    if (config->reconnect_strategy) {
        efree(config->reconnect_strategy);
        config->reconnect_strategy = NULL;
    }

    if (config->advanced_config) {
        if (config->advanced_config->tls_config) {
            if (config->advanced_config->tls_config->root_certs) {
                efree(config->advanced_config->tls_config->root_certs);
                config->advanced_config->tls_config->root_certs = NULL;
            }
            if (config->advanced_config->tls_config->client_cert) {
                efree(config->advanced_config->tls_config->client_cert);
                config->advanced_config->tls_config->client_cert = NULL;
            }
            if (config->advanced_config->tls_config->client_key) {
                efree(config->advanced_config->tls_config->client_key);
                config->advanced_config->tls_config->client_key = NULL;
            }
            if (config->advanced_config->tls_config->client_cert_path) {
                efree(config->advanced_config->tls_config->client_cert_path);
                config->advanced_config->tls_config->client_cert_path = NULL;
            }
            if (config->advanced_config->tls_config->client_key_path) {
                efree(config->advanced_config->tls_config->client_key_path);
                config->advanced_config->tls_config->client_key_path = NULL;
            }
            efree(config->advanced_config->tls_config);
            config->advanced_config->tls_config = NULL;
        }
        efree(config->advanced_config);
        config->advanced_config = NULL;
    }

    if (config->compression_config) {
        efree(config->compression_config);
        config->compression_config = NULL;
    }

    if (config->client_side_cache) {
        /* A client that was not created leaves no use of its cache ID behind */
        valkey_glide_client_cache_forget_unused(config->client_side_cache);
        efree(config->client_side_cache);
        config->client_side_cache = NULL;
    }

    if (config->circuit_breaker) {
        efree(config->circuit_breaker);
        config->circuit_breaker = NULL;
    }

    /* address_resolver is a borrowed reference from PHP, don't free it */
    config->address_resolver = NULL;
}

/**
 * PHP_MINFO_FUNCTION

PHP_MINFO_FUNCTION(redis)
{
    php_info_print_table_start();
    php_info_print_table_header(2, "Valkey Glide Support", "enabled");
    php_info_print_table_row(2, "Valkey Glide Version", VALKEY_GLIDE_PHP_VERSION);
    php_info_print_table_end();
} TODO
*/

/* {{{ proto ValkeyGlide ValkeyGlide::__construct()
    Creates a ValkeyGlide client instance. Use connect() to establish server connection.
 */
PHP_METHOD(ValkeyGlide, __construct) {
    ZEND_PARSE_PARAMETERS_START(0, 0)
    ZEND_PARSE_PARAMETERS_END_EX(RETURN_THROWS());
}
/* }}} */

/* {{{ Register PHPRedis compatibility aliases */
PHP_METHOD(ValkeyGlide, registerPHPRedisAliases) {
    ZEND_PARSE_PARAMETERS_START(0, 0)
    ZEND_PARSE_PARAMETERS_END_EX(RETURN_THROWS());

    // Check PHP version (requires 8.3+)
    if (PHP_VERSION_ID < 80300) {
        php_error_docref(
            NULL,
            E_WARNING,
            "PHPRedis compatibility aliases require PHP 8.3 or higher. Current version: %s",
            PHP_VERSION);
        RETURN_FALSE;
    }

    // Check if Redis class already exists
    if (zend_hash_str_exists(CG(class_table), "redis", sizeof("redis") - 1)) {
        php_error_docref(
            NULL,
            E_WARNING,
            "Redis class already exists. Cannot create PHPRedis compatibility aliases. "
            "PHPRedis may already be installed.");
        RETURN_FALSE;
    }

    // Get the ValkeyGlide class entry
    zend_class_entry* valkey_glide_ce = Z_OBJCE_P(ZEND_THIS);
    if (!valkey_glide_ce) {
        valkey_glide_ce =
            zend_hash_str_find_ptr(CG(class_table), "valkeyglide", sizeof("valkeyglide") - 1);
    }

    // Get ValkeyGlideCluster class entry
    zend_class_entry* valkey_glide_cluster_ce = zend_hash_str_find_ptr(
        CG(class_table), "valkeyglidecluster", sizeof("valkeyglidecluster") - 1);

    // Get ValkeyGlideException class entry
    zend_class_entry* valkey_glide_exception_ce = zend_hash_str_find_ptr(
        CG(class_table), "valkeyglideexception", sizeof("valkeyglideexception") - 1);

    if (!valkey_glide_ce || !valkey_glide_cluster_ce || !valkey_glide_exception_ce) {
        php_error_docref(NULL, E_WARNING, "Failed to find Valkey GLIDE classes");
        RETURN_FALSE;
    }

    // Register class aliases
    if (zend_register_class_alias_ex("Redis", sizeof("Redis") - 1, valkey_glide_ce, 0) != SUCCESS) {
        RETURN_FALSE;
    }

    if (zend_register_class_alias_ex(
            "RedisCluster", sizeof("RedisCluster") - 1, valkey_glide_cluster_ce, 0) != SUCCESS) {
        RETURN_FALSE;
    }

    if (zend_register_class_alias_ex(
            "RedisException", sizeof("RedisException") - 1, valkey_glide_exception_ce, 0) !=
        SUCCESS) {
        RETURN_FALSE;
    }

    RETURN_TRUE;
}
/* }}} */

/* {{{ Creates and establishes connection to Valkey server.
    Validates parameters, builds configuration, and initializes the client connection.
    Returns SUCCESS on successful connection, FAILURE otherwise. */
static int valkey_glide_create_connection(valkey_glide_object* valkey_glide,
                                          zval*                addresses,
                                          zend_bool            use_tls,
                                          zval*                credentials,
                                          zend_long            read_from,
                                          zval*                request_timeout_zval,
                                          zval*                reconnect_strategy,
                                          zval*                database_id_zval,
                                          char*                client_name,
                                          size_t               client_name_len,
                                          char*                client_az,
                                          size_t               client_az_len,
                                          char*                lib_name,
                                          size_t               lib_name_len,
                                          char*                client_info_tag,
                                          size_t               client_info_tag_len,
                                          zval*                advanced_config,
                                          zval*                lazy_connect_zval,
                                          zval*                context,
                                          zval*                compression,
                                          zval*                client_side_cache,
                                          zval*                address_resolver,
                                          zval*                circuit_breaker,
                                          zend_long            node_discovery_mode,
                                          zend_bool            search_coordinator,
                                          zend_bool            search_coordinator_is_null,
                                          const char*          persistent_id,
                                          size_t               persistent_id_len) {
    valkey_glide_php_common_constructor_params_t common_params;
    valkey_glide_init_common_constructor_params(&common_params);

    /* Check if already connected */
    if (valkey_glide->glide_client != NULL) {
        const char* error_message = "Client is already connected";
        VALKEY_LOG_ERROR("valkey_glide_create_connection", error_message);
        zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
        return FAILURE;
    }

    VALKEY_LOG_DEBUG("valkey_glide_create_connection", "Establishing server connection");

    /* Set parameters */
    common_params.addresses           = addresses;
    common_params.use_tls             = use_tls;
    common_params.credentials         = credentials;
    common_params.read_from           = read_from;
    common_params.node_discovery_mode = node_discovery_mode;

    if (request_timeout_zval != NULL && Z_TYPE_P(request_timeout_zval) != IS_NULL) {
        common_params.request_timeout         = Z_LVAL_P(request_timeout_zval);
        common_params.request_timeout_is_null = false;
    }

    common_params.reconnect_strategy = reconnect_strategy;

    if (database_id_zval != NULL && Z_TYPE_P(database_id_zval) != IS_NULL) {
        common_params.database_id         = Z_LVAL_P(database_id_zval);
        common_params.database_id_is_null = false;
    }

    common_params.client_name         = client_name;
    common_params.client_name_len     = client_name_len;
    common_params.client_az           = client_az;
    common_params.client_az_len       = client_az_len;
    common_params.lib_name            = lib_name;
    common_params.lib_name_len        = lib_name_len;
    common_params.client_info_tag     = client_info_tag;
    common_params.client_info_tag_len = client_info_tag_len;
    common_params.advanced_config     = advanced_config;

    if (lazy_connect_zval != NULL && Z_TYPE_P(lazy_connect_zval) != IS_NULL) {
        common_params.lazy_connect         = Z_TYPE_P(lazy_connect_zval) == IS_TRUE;
        common_params.lazy_connect_is_null = false;
    }

    common_params.search_coordinator         = search_coordinator;
    common_params.search_coordinator_is_null = search_coordinator_is_null;

    common_params.context           = context;
    common_params.compression       = compression;
    common_params.client_side_cache = client_side_cache;
    common_params.address_resolver  = address_resolver;
    common_params.circuit_breaker   = circuit_breaker;

    /* Default to localhost:6379 if no addresses provided */
    zval      addresses_array;
    zend_bool created_addresses = false;
    if (common_params.addresses == NULL) {
        array_init(&addresses_array);
        zval address_entry;
        array_init(&address_entry);
        add_assoc_string(&address_entry, "host", "localhost");
        add_assoc_long(&address_entry, "port", 6379);
        add_next_index_zval(&addresses_array, &address_entry);
        common_params.addresses = &addresses_array;
        created_addresses       = true;
    }

    /* Validate database_id range early */
    if (!common_params.database_id_is_null) {
        if (common_params.database_id < 0) {
            const char* error_message = "Database ID must be non-negative.";
            VALKEY_LOG_ERROR("valkey_glide_create_connection", error_message);
            zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
            if (created_addresses) {
                zval_ptr_dtor(&addresses_array);
            }
            return FAILURE;
        }
    }

    /* Validate addresses array */
    if (!common_params.addresses ||
        zend_hash_num_elements(Z_ARRVAL_P(common_params.addresses)) == 0) {
        const char* error_message = "Addresses array cannot be empty";
        VALKEY_LOG_ERROR("valkey_glide_create_connection", error_message);
        zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
        if (created_addresses) {
            zval_ptr_dtor(&addresses_array);
        }
        return FAILURE;
    }

    /* Build client configuration from individual parameters */
    valkey_glide_base_client_configuration_t client_config;
    memset(&client_config, 0, sizeof(client_config));

    /* Populate configuration parameters shared between client and cluster connections. */
    if (valkey_glide_build_client_config_base(&common_params, &client_config, false) == FAILURE) {
        if (created_addresses) {
            zval_ptr_dtor(&addresses_array);
        }
        return FAILURE;
    }
    valkey_glide->server_assisted_cache =
        client_config.client_side_cache && client_config.client_side_cache->server_assisted;

    /* With persistent_id, reuse a client this worker kept from an earlier request */
    zend_string* persistent_key = NULL;
    if (persistent_id) {
        bool attached = valkey_glide_persistent_begin(valkey_glide,
                                                      &client_config,
                                                      VALKEY_GLIDE_PERIODIC_CHECKS_DISABLED,
                                                      NULL,
                                                      false,
                                                      false,
                                                      persistent_id,
                                                      persistent_id_len,
                                                      &persistent_key);
        if (attached || EG(exception)) {
            if (created_addresses) {
                zval_ptr_dtor(&addresses_array);
            }
            valkey_glide_cleanup_client_config(&client_config);
            return attached ? SUCCESS : FAILURE;
        }
    } else if (!valkey_glide_client_cache_begin(
                   &client_config, VALKEY_GLIDE_PERIODIC_CHECKS_DISABLED, NULL, false, false)) {
        if (created_addresses) {
            zval_ptr_dtor(&addresses_array);
        }
        valkey_glide_cleanup_client_config(&client_config);
        return FAILURE;
    }

    /* Issue the connection request. */
    AddressResolverCallback             resolver_cb = NULL;
    valkey_glide_credential_provider_t* provider    = NULL;
    const ConnectionResponse*           conn_resp =
        create_glide_client(&client_config, &resolver_cb, &provider);

    /* Clean up temporary addresses array if we created it */
    if (created_addresses) {
        zval_ptr_dtor(&addresses_array);
    }

    /* No response: building the request failed (an exception is pending) */
    if (!conn_resp) {
        if (!EG(exception)) {
            zend_throw_exception(
                get_valkey_glide_exception_ce(), "Failed to build the connection request", 0);
        }
        valkey_glide_cleanup_client_config(&client_config);
        if (persistent_key) {
            zend_string_release(persistent_key);
        }
        return FAILURE;
    }

    if (conn_resp->connection_error_message) {
        VALKEY_LOG_ERROR("valkey_glide_create_connection", conn_resp->connection_error_message);
        /* A close() during connect (by the credential provider) decides the outcome */
        zend_throw_exception(get_valkey_glide_exception_ce(),
                             valkey_glide->closed_while_connecting
                                 ? VALKEY_GLIDE_CLOSED_WHILE_CONNECTING
                                 : conn_resp->connection_error_message,
                             0);
        valkey_glide_resolver_release(resolver_cb);
        free_connection_response((ConnectionResponse*) conn_resp);
        valkey_glide_cleanup_client_config(&client_config);
        if (persistent_key) {
            zend_string_release(persistent_key);
        }
        return FAILURE;
    }

    if (valkey_glide_connect_cancelled(valkey_glide, conn_resp, resolver_cb, provider)) {
        valkey_glide_cleanup_client_config(&client_config);
        if (persistent_key) {
            zend_string_release(persistent_key);
        }
        return FAILURE;
    }
    VALKEY_LOG_INFO("valkey_glide_create_connection", "ValkeyGlide client connected successfully");
    valkey_glide->glide_client        = conn_resp->conn_ptr;
    valkey_glide->client_pid          = getpid();
    valkey_glide->resolver_cb         = resolver_cb;
    valkey_glide->credential_provider = provider;
    valkey_glide_client_cache_attach(valkey_glide, client_config.client_side_cache);
    if (persistent_key) {
        valkey_glide_persistent_store(valkey_glide,
                                      persistent_key,
                                      client_config.database_id,
                                      client_config.client_side_cache);
    }
    valkey_glide_prefix_track_client(valkey_glide->glide_client, valkey_glide);

    free_connection_response((ConnectionResponse*) conn_resp);

    /* Clean up temporary configuration structures */
    valkey_glide_cleanup_client_config(&client_config);

    return SUCCESS;
}
/* }}} */

/* {{{ proto bool ValkeyGlide::connect(?string $host, ?int $port, ?float $timeout,
   ?string $persistent_id, ?int $retry_interval, ?float $read_timeout,
   ?array $addresses, ?bool $use_tls, ?array $credentials, ?int $read_from,
   ?int $request_timeout, ?array $reconnect_strategy, ?int $database_id,
   ?string $client_name, ?string $client_az, ?array $advanced_config,
   ?bool $lazy_connect, ?resource $context, ?array $client_side_cache)
   Establishes connection to Valkey server. Supports both PHPRedis-compatible
   (host/port) and ValkeyGlide-style (addresses array) parameters.
   Returns true on success, false on failure. */
/* Shared by connect() and pconnect(); `persistent` makes the client persistent
 * even without a persistent_id. */
static void valkey_glide_connect(INTERNAL_FUNCTION_PARAMETERS, bool persistent) {
    char*     host                       = NULL;
    size_t    host_len                   = 0;
    char*     persistent_id              = NULL;
    size_t    persistent_id_len          = 0;
    zval*     addresses                  = NULL;
    zval*     credentials                = NULL;
    zval*     port_zval                  = NULL;
    zval*     timeout_zval               = NULL;
    zval*     retry_interval_zval        = NULL;
    zval*     read_timeout_zval          = NULL;
    zval*     use_tls_zval               = NULL;
    zval*     read_from_zval             = NULL;
    zval*     request_timeout_zval       = NULL;
    zval*     reconnect_strategy         = NULL;
    zval*     database_id_zval           = NULL;
    char*     client_name                = NULL;
    size_t    client_name_len            = 0;
    char*     client_az                  = NULL;
    size_t    client_az_len              = 0;
    char*     lib_name                   = NULL;
    size_t    lib_name_len               = 0;
    char*     client_info_tag            = NULL;
    size_t    client_info_tag_len        = 0;
    zval*     advanced_config            = NULL;
    zval*     lazy_connect_zval          = NULL;
    zval*     context                    = NULL;
    zval*     compression                = NULL;
    zval*     client_side_cache          = NULL;
    zval*     address_resolver           = NULL;
    zval*     circuit_breaker            = NULL;
    zval*     node_discovery_mode_zval   = NULL;
    zend_bool search_coordinator         = 0;
    zend_bool search_coordinator_is_null = 1;

    ZEND_PARSE_PARAMETERS_START(0, 26)
    Z_PARAM_OPTIONAL
    Z_PARAM_STRING_OR_NULL(host, host_len)
    Z_PARAM_ZVAL_OR_NULL(port_zval)
    Z_PARAM_ZVAL_OR_NULL(timeout_zval)
    Z_PARAM_STRING_OR_NULL(persistent_id, persistent_id_len)
    Z_PARAM_ZVAL_OR_NULL(retry_interval_zval)
    Z_PARAM_ZVAL_OR_NULL(read_timeout_zval)
    Z_PARAM_ARRAY_OR_NULL(addresses)
    Z_PARAM_ZVAL_OR_NULL(use_tls_zval)
    Z_PARAM_ARRAY_OR_NULL(credentials)
    Z_PARAM_ZVAL_OR_NULL(read_from_zval)
    Z_PARAM_ZVAL_OR_NULL(request_timeout_zval)
    Z_PARAM_ARRAY_OR_NULL(reconnect_strategy)
    Z_PARAM_ZVAL_OR_NULL(database_id_zval)
    Z_PARAM_STRING_OR_NULL(client_name, client_name_len)
    Z_PARAM_STRING_OR_NULL(client_az, client_az_len)
    Z_PARAM_ARRAY_OR_NULL(advanced_config)
    Z_PARAM_ZVAL_OR_NULL(lazy_connect_zval)
    Z_PARAM_ZVAL_OR_NULL(context)
    Z_PARAM_ARRAY_OR_NULL(compression)
    Z_PARAM_ARRAY_OR_NULL(client_side_cache)
    Z_PARAM_ZVAL_OR_NULL(address_resolver)
    Z_PARAM_ARRAY_OR_NULL(circuit_breaker)
    Z_PARAM_ZVAL_OR_NULL(node_discovery_mode_zval)
    Z_PARAM_STRING_OR_NULL(lib_name, lib_name_len)
    Z_PARAM_STRING_OR_NULL(client_info_tag, client_info_tag_len)
    Z_PARAM_BOOL_OR_NULL(search_coordinator, search_coordinator_is_null)
    ZEND_PARSE_PARAMETERS_END_EX(RETURN_THROWS());

    if (persistent && persistent_id == NULL) {
        persistent_id     = "";
        persistent_id_len = 0;
    } else if (!persistent && persistent_id != NULL && persistent_id_len == 0) {
        /* PHPRedis ignores persistent_id in connect(), and callers written for
         * it pass "" for a non-persistent connection */
        persistent_id = NULL;
    }

    /* Apply defaults for nullable parameters */
    zend_long port = (port_zval && Z_TYPE_P(port_zval) != IS_NULL) ? Z_LVAL_P(port_zval) : 6379;
    double    timeout =
        (timeout_zval && Z_TYPE_P(timeout_zval) != IS_NULL) ? zval_get_double(timeout_zval) : 0.0;
    zend_bool use_tls = (use_tls_zval && Z_TYPE_P(use_tls_zval) != IS_NULL)
                            ? (Z_TYPE_P(use_tls_zval) == IS_TRUE)
                            : false;
    /* read_from and node_discovery_mode are declared as ?int in the public API.
     * Z_PARAM_ZVAL_OR_NULL accepts any type, so enforce the integer contract here
     * and reject non-null, non-integer values instead of misreading the zval union. */
    if (read_from_zval && Z_TYPE_P(read_from_zval) != IS_NULL &&
        Z_TYPE_P(read_from_zval) != IS_LONG) {
        zend_throw_exception(
            get_valkey_glide_exception_ce(), "read_from must be an integer or null.", 0);
        RETURN_FALSE;
    }
    if (node_discovery_mode_zval && Z_TYPE_P(node_discovery_mode_zval) != IS_NULL &&
        Z_TYPE_P(node_discovery_mode_zval) != IS_LONG) {
        zend_throw_exception(
            get_valkey_glide_exception_ce(), "node_discovery_mode must be an integer or null.", 0);
        RETURN_FALSE;
    }

    zend_long read_from = (read_from_zval && Z_TYPE_P(read_from_zval) != IS_NULL)
                              ? Z_LVAL_P(read_from_zval)
                              : VALKEY_GLIDE_READ_FROM_PRIMARY;
    zend_long node_discovery_mode =
        (node_discovery_mode_zval && Z_TYPE_P(node_discovery_mode_zval) != IS_NULL)
            ? Z_LVAL_P(node_discovery_mode_zval)
            : VALKEY_GLIDE_NODE_DISCOVERY_MODE_STANDARD;

    /* Validate conflicting parameters */
    if (host != NULL && addresses != NULL) {
        zend_throw_exception(get_valkey_glide_exception_ce(),
                             "Cannot specify both 'host' (PHPRedis parameter) and 'addresses' "
                             "(ValkeyGlide parameter)",
                             0);
        RETURN_FALSE;
    }

    if (timeout > 0.0 && request_timeout_zval != NULL &&
        Z_TYPE_P(request_timeout_zval) != IS_NULL) {
        zend_throw_exception(get_valkey_glide_exception_ce(),
                             "Cannot specify both 'timeout' (PHPRedis parameter) and "
                             "'request_timeout' (ValkeyGlide parameter)",
                             0);
        RETURN_FALSE;
    }

    {
        const char* metadata_error = client_metadata_validation_error(
            lib_name, lib_name_len, client_info_tag, client_info_tag_len);
        if (metadata_error != NULL) {
            zend_throw_exception(get_valkey_glide_exception_ce(), metadata_error, 0);
            RETURN_FALSE;
        }
    }

    /* Build addresses array host/port if provided */
    zval addresses_to_pass;
    if (host != NULL) {
        array_init(&addresses_to_pass);
        zval address_entry;
        array_init(&address_entry);
        add_assoc_string(&address_entry, "host", host);
        add_assoc_long(&address_entry, "port", port);
        add_next_index_zval(&addresses_to_pass, &address_entry);
        addresses = &addresses_to_pass;
    }

    /* Convert timeout to ValkeyGlide request_timeout if provided */
    zval converted_request_timeout;
    if (timeout > 0.0 &&
        (request_timeout_zval == NULL || Z_TYPE_P(request_timeout_zval) == IS_NULL)) {
        ZVAL_LONG(&converted_request_timeout, (zend_long) (timeout * 1000));
        request_timeout_zval = &converted_request_timeout;
    }

    /* Get the client object */
    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis());

    if (valkey_glide_connect_busy(valkey_glide, "Client")) {
        if (host != NULL) {
            zval_ptr_dtor(&addresses_to_pass);
        }
        RETURN_FALSE;
    }
    valkey_glide->connecting              = true;
    valkey_glide->closed_while_connecting = false;
    /* Establish connection with validated parameters */
    int result               = valkey_glide_create_connection(valkey_glide,
                                                addresses,
                                                use_tls,
                                                credentials,
                                                read_from,
                                                request_timeout_zval,
                                                reconnect_strategy,
                                                database_id_zval,
                                                client_name,
                                                client_name_len,
                                                client_az,
                                                client_az_len,
                                                lib_name,
                                                lib_name_len,
                                                client_info_tag,
                                                client_info_tag_len,
                                                advanced_config,
                                                lazy_connect_zval,
                                                context,
                                                compression,
                                                client_side_cache,
                                                address_resolver,
                                                circuit_breaker,
                                                node_discovery_mode,
                                                search_coordinator,
                                                search_coordinator_is_null,
                                                persistent_id,
                                                persistent_id_len);
    valkey_glide->connecting = false;

    /* Clean up temporary addresses array if we created it */
    if (host != NULL) {
        zval_ptr_dtor(&addresses_to_pass);
    }

    if (result == SUCCESS) {
        RETURN_TRUE;
    } else {
        RETURN_FALSE;
    }
}

PHP_METHOD(ValkeyGlide, connect) {
    valkey_glide_connect(INTERNAL_FUNCTION_PARAM_PASSTHRU, false);
}

/* {{{ proto boolean ValkeyGlide::pconnect(...)
   Same as connect(), with a persistent client (PHPRedis compatible). */
PHP_METHOD(ValkeyGlide, pconnect) {
    valkey_glide_connect(INTERNAL_FUNCTION_PARAM_PASSTHRU, true);
}
/* }}} */
/* }}} */

/* {{{ proto ValkeyGlide ValkeyGlide::__destruct()
    Public Destructor
 */
PHP_METHOD(ValkeyGlide, __destruct) {
    if (zend_parse_parameters_none() == FAILURE) {
        RETURN_FALSE;
    }
}
/* }}} */

/* Throw and return true if connect() must not run on this object now. See common.h */
bool valkey_glide_connect_busy(valkey_glide_object* valkey_glide, const char* class_name) {
    if (!valkey_glide->connecting && !valkey_glide->closing) {
        return false;
    }
    char message[64];
    snprintf(message,
             sizeof(message),
             "%s is %s",
             class_name,
             valkey_glide->connecting ? "already connecting" : "closing");
    zend_throw_exception(get_valkey_glide_exception_ce(), message, 0);
    return true;
}

/* {{{ proto boolean ValkeyGlide::close()
 */
PHP_METHOD(ValkeyGlide, close) {
    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis());
    bool closing          = valkey_glide->closing;
    valkey_glide->closing = true;
    if (valkey_glide->connecting) {
        valkey_glide->closed_while_connecting = true;
    }

    valkey_glide_clear_batch_state(valkey_glide);

    /* Read before valkey_glide_release_client() clears the handle */
    uintptr_t client_ptr = (uintptr_t) valkey_glide->glide_client;
    bool      owned      = client_ptr && valkey_glide->client_pid == getpid();
    /* Before the release: dropping the resolver callable can run a destructor that calls
     * this client, which must then report it closed */
    valkey_glide->closed = true;
    /* close() also closes a persistent client, as in PHPRedis >= 4.2 */
    valkey_glide_release_client(valkey_glide, true);
    /* The registry lock may have been held at fork() by a thread the child
     * does not have, so an inherited client leaves the registry alone */
    if (owned) {
        php_release_pubsub_callback(client_ptr);
    }

    valkey_glide->closing = closing;
    RETURN_TRUE;
}

/* {{{ proto array ValkeyGlide::getStatistics() */
GET_STATISTICS_METHOD_IMPL(ValkeyGlide)
/* }}} */

PHP_METHOD(ValkeyGlide, setOtelSamplePercentage) {
    zend_long percentage;

    ZEND_PARSE_PARAMETERS_START(1, 1)
    Z_PARAM_LONG(percentage)
    ZEND_PARSE_PARAMETERS_END();

    valkey_glide_otel_set_sample_percentage((uint32_t) percentage);
}
/* }}} */

PHP_METHOD(ValkeyGlide, getOtelSamplePercentage) {
    uint32_t percentage;

    if (valkey_glide_otel_get_sample_percentage(&percentage)) {
        RETURN_LONG((zend_long) percentage);
    }
    RETURN_NULL();
}
/* }}} */

/* {{{ proto string ValkeyGlide::updateConnectionPassword(string $password, bool $immediateAuth =
 * false)
 */
UPDATE_CONNECTION_PASSWORD_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* {{{ proto string ValkeyGlide::clearConnectionPassword(bool $immediateAuth = false)
 */
CLEAR_CONNECTION_PASSWORD_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* {{{ proto string ValkeyGlide::refreshIamToken()
 */
REFRESH_IAM_TOKEN_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* {{{ proto float ValkeyGlide::getCacheHitRate() */
GET_CACHE_HIT_RATE_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* {{{ proto float ValkeyGlide::getCacheMissRate() */
GET_CACHE_MISS_RATE_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* {{{ proto int ValkeyGlide::getCacheEntryCount() */
GET_CACHE_ENTRY_COUNT_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* {{{ proto int ValkeyGlide::getCacheEvictions() */
GET_CACHE_EVICTIONS_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* {{{ proto int ValkeyGlide::getCacheExpirations() */
GET_CACHE_EXPIRATIONS_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* {{{ proto int ValkeyGlide::getCacheTotalLookups() */
GET_CACHE_TOTAL_LOOKUPS_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* Basic method stubs - these need to be implemented with ValkeyGlide */

PHP_METHOD(ValkeyGlide, ssubscribe) { /* TODO: Implement */
}
PHP_METHOD(ValkeyGlide, subscribe) {
    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis());
    if (!valkey_glide->glide_client) {
        zend_throw_exception(get_valkey_glide_exception_ce(), "Client not connected", 0);
        RETURN_FALSE;
    }
    /* Subscriptions are connection state: do not hand the client to a later request */
    valkey_glide_mark_connection_state_changed(valkey_glide);
    valkey_glide_subscribe_impl(INTERNAL_FUNCTION_PARAM_PASSTHRU, valkey_glide->glide_client);
}

PHP_METHOD(ValkeyGlide, psubscribe) {
    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis());
    if (!valkey_glide->glide_client) {
        zend_throw_exception(get_valkey_glide_exception_ce(), "Client not connected", 0);
        RETURN_FALSE;
    }
    /* Subscriptions are connection state: do not hand the client to a later request */
    valkey_glide_mark_connection_state_changed(valkey_glide);
    valkey_glide_psubscribe_impl(INTERNAL_FUNCTION_PARAM_PASSTHRU, valkey_glide->glide_client);
}

PHP_METHOD(ValkeyGlide, unsubscribe) {
    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis());
    if (!valkey_glide->glide_client) {
        zend_throw_exception(get_valkey_glide_exception_ce(), "Client not connected", 0);
        RETURN_FALSE;
    }
    valkey_glide_unsubscribe_impl(INTERNAL_FUNCTION_PARAM_PASSTHRU, valkey_glide->glide_client);
}

PHP_METHOD(ValkeyGlide, punsubscribe) {
    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis());
    if (!valkey_glide->glide_client) {
        zend_throw_exception(get_valkey_glide_exception_ce(), "Client not connected", 0);
        RETURN_FALSE;
    }
    valkey_glide_punsubscribe_impl(INTERNAL_FUNCTION_PARAM_PASSTHRU, valkey_glide->glide_client);
}


PHP_METHOD(ValkeyGlide, publish) {
    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis());
    if (!valkey_glide->glide_client) {
        zend_throw_exception(get_valkey_glide_exception_ce(), "Client not connected", 0);
        RETURN_FALSE;
    }
    valkey_glide_publish_impl(INTERNAL_FUNCTION_PARAM_PASSTHRU, valkey_glide->glide_client);
}

PHP_METHOD(ValkeyGlide, pubsub) {
    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis());
    if (!valkey_glide->glide_client) {
        zend_throw_exception(get_valkey_glide_exception_ce(), "Client not connected", 0);
        RETURN_FALSE;
    }
    valkey_glide_pubsub_impl(INTERNAL_FUNCTION_PARAM_PASSTHRU, valkey_glide->glide_client);
}

/* Script commands */

/* {{{ proto array ValkeyGlide::scriptExists(array sha1s) */
SCRIPT_EXISTS_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* {{{ proto bool ValkeyGlide::scriptKill() */
SCRIPT_KILL_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* {{{ proto string ValkeyGlide::scriptShow(string sha1) */
SCRIPT_SHOW_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* {{{ proto string ValkeyGlide::scriptFlush([string mode]) */
SCRIPT_FLUSH_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* {{{ proto ValkeyGlide|bool|string|array ValkeyGlide::script(string operation, mixed ...$args) */
SCRIPT_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* {{{ proto mixed ValkeyGlide::fcall(string fn, [array keys], [array args]) */
FCALL_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* {{{ proto mixed ValkeyGlide::fcall_ro(string fn, [array keys], [array args]) */
FCALL_RO_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* {{{ proto mixed ValkeyGlide::eval(string script, [array args], [int num_keys]) */
EVAL_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* {{{ proto mixed ValkeyGlide::evalsha(string sha1, [array args], [int num_keys]) */
EVALSHA_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* {{{ proto mixed ValkeyGlide::eval_ro(string script, [array args], [int num_keys]) */
EVAL_RO_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* {{{ proto mixed ValkeyGlide::evalsha_ro(string sha1, [array args], [int num_keys]) */
EVALSHA_RO_METHOD_IMPL(ValkeyGlide)
/* }}} */

/* Function commands */
/* {{{ proto string ValkeyGlide::functionLoad(string code, [bool replace]) */
PHP_METHOD(ValkeyGlide, functionLoad) {
    execute_function_load_command(getThis(), ZEND_NUM_ARGS(), return_value, valkey_glide_ce);
}
/* }}} */

/* {{{ proto array ValkeyGlide::functionList([string library_name]) */
PHP_METHOD(ValkeyGlide, functionList) {
    execute_function_list_command(getThis(), ZEND_NUM_ARGS(), return_value, valkey_glide_ce);
}
/* }}} */

/* {{{ proto bool ValkeyGlide::functionFlush() */
PHP_METHOD(ValkeyGlide, functionFlush) {
    execute_function_flush_command(getThis(), ZEND_NUM_ARGS(), return_value, valkey_glide_ce);
}
/* }}} */

/* {{{ proto bool ValkeyGlide::functionDelete(string library_name) */
PHP_METHOD(ValkeyGlide, functionDelete) {
    execute_function_delete_command(getThis(), ZEND_NUM_ARGS(), return_value, valkey_glide_ce);
}
/* }}} */

/* {{{ proto string ValkeyGlide::functionDump() */
PHP_METHOD(ValkeyGlide, functionDump) {
    execute_function_dump_command(getThis(), ZEND_NUM_ARGS(), return_value, valkey_glide_ce);
}
/* }}} */

/* {{{ proto bool ValkeyGlide::functionRestore(string payload) */
PHP_METHOD(ValkeyGlide, functionRestore) {
    execute_function_restore_command(getThis(), ZEND_NUM_ARGS(), return_value, valkey_glide_ce);
}
/* }}} */

/* {{{ proto bool ValkeyGlide::functionKill() */
PHP_METHOD(ValkeyGlide, functionKill) {
    execute_function_kill_command(getThis(), ZEND_NUM_ARGS(), return_value, valkey_glide_ce);
}
/* }}} */

/* {{{ proto array ValkeyGlide::functionStats() */
PHP_METHOD(ValkeyGlide, functionStats) {
    execute_function_stats_command(getThis(), ZEND_NUM_ARGS(), return_value, valkey_glide_ce);
}
/* }}} */

/* {{{ proto ValkeyGlide|bool|string|array ValkeyGlide::function(string operation, mixed ...$args)
 */
PHP_METHOD(ValkeyGlide, function) {
    execute_function_command(getThis(), ZEND_NUM_ARGS(), return_value, valkey_glide_ce);
}
/* }}} */

/* ============================================================================
 * Logger PHP Functions - Bridge between PHP stub and C implementation
 * ============================================================================ */

/**
 * PHP function: valkey_glide_logger_init(?string $level = null, ?string $filename = null): bool
 */
PHP_FUNCTION(valkey_glide_logger_init) {
    char*  level        = NULL;
    size_t level_len    = 0;
    char*  filename     = NULL;
    size_t filename_len = 0;

    ZEND_PARSE_PARAMETERS_START(0, 2)
    Z_PARAM_OPTIONAL
    Z_PARAM_STRING_OR_NULL(level, level_len)
    Z_PARAM_STRING_OR_NULL(filename, filename_len)
    ZEND_PARSE_PARAMETERS_END();

    int result = valkey_glide_logger_init(level, filename);
    RETURN_BOOL(result == 0);
}

/**
 * PHP function: valkey_glide_logger_set_config(string $level, ?string $filename = null): bool
 */
PHP_FUNCTION(valkey_glide_logger_set_config) {
    char*  level;
    size_t level_len;
    char*  filename     = NULL;
    size_t filename_len = 0;

    ZEND_PARSE_PARAMETERS_START(1, 2)
    Z_PARAM_STRING(level, level_len)
    Z_PARAM_OPTIONAL
    Z_PARAM_STRING_OR_NULL(filename, filename_len)
    ZEND_PARSE_PARAMETERS_END();

    int result = valkey_glide_logger_set_config(level, filename);
    RETURN_BOOL(result == 0);
}

/**
 * PHP function: valkey_glide_logger_log(string $level, string $identifier, string $message): void
 */
PHP_FUNCTION(valkey_glide_logger_log) {
    char * level, *identifier, *message;
    size_t level_len, identifier_len, message_len;

    ZEND_PARSE_PARAMETERS_START(3, 3)
    Z_PARAM_STRING(level, level_len)
    Z_PARAM_STRING(identifier, identifier_len)
    Z_PARAM_STRING(message, message_len)
    ZEND_PARSE_PARAMETERS_END();

    valkey_glide_logger_log(level, identifier, message);
}

/**
 * PHP function: valkey_glide_logger_error(string $identifier, string $message): void
 */
PHP_FUNCTION(valkey_glide_logger_error) {
    char * identifier, *message;
    size_t identifier_len, message_len;

    ZEND_PARSE_PARAMETERS_START(2, 2)
    Z_PARAM_STRING(identifier, identifier_len)
    Z_PARAM_STRING(message, message_len)
    ZEND_PARSE_PARAMETERS_END();

    valkey_glide_logger_error(identifier, message);
}

/**
 * PHP function: valkey_glide_logger_warn(string $identifier, string $message): void
 */
PHP_FUNCTION(valkey_glide_logger_warn) {
    char * identifier, *message;
    size_t identifier_len, message_len;

    ZEND_PARSE_PARAMETERS_START(2, 2)
    Z_PARAM_STRING(identifier, identifier_len)
    Z_PARAM_STRING(message, message_len)
    ZEND_PARSE_PARAMETERS_END();

    valkey_glide_logger_warn(identifier, message);
}

/**
 * PHP function: valkey_glide_logger_info(string $identifier, string $message): void
 */
PHP_FUNCTION(valkey_glide_logger_info) {
    char * identifier, *message;
    size_t identifier_len, message_len;

    ZEND_PARSE_PARAMETERS_START(2, 2)
    Z_PARAM_STRING(identifier, identifier_len)
    Z_PARAM_STRING(message, message_len)
    ZEND_PARSE_PARAMETERS_END();

    valkey_glide_logger_info(identifier, message);
}

/**
 * PHP function: valkey_glide_logger_debug(string $identifier, string $message): void
 */
PHP_FUNCTION(valkey_glide_logger_debug) {
    char * identifier, *message;
    size_t identifier_len, message_len;

    ZEND_PARSE_PARAMETERS_START(2, 2)
    Z_PARAM_STRING(identifier, identifier_len)
    Z_PARAM_STRING(message, message_len)
    ZEND_PARSE_PARAMETERS_END();

    valkey_glide_logger_debug(identifier, message);
}

/**
 * PHP function: valkey_glide_logger_is_initialized(): bool
 */
PHP_FUNCTION(valkey_glide_logger_is_initialized) {
    ZEND_PARSE_PARAMETERS_START(0, 0)
    ZEND_PARSE_PARAMETERS_END();

    RETURN_BOOL(valkey_glide_logger_is_initialized());
}

/**
 * PHP function: valkey_glide_logger_get_level(): int
 */
PHP_FUNCTION(valkey_glide_logger_get_level) {
    ZEND_PARSE_PARAMETERS_START(0, 0)
    ZEND_PARSE_PARAMETERS_END();

    RETURN_LONG(valkey_glide_logger_get_level());
}


// Individual HFE methods that call unified layer

// HFE methods are implemented in valkey_z_php_methods.c

/**
 * Extracts the SSL options HashTable from a PHP stream context resource.
 * Returns NULL if no stream context is provided or no SSL options are configured.
 *
 * @param params Pointer to the common constructor parameters structure.
 * @return       Pointer to the SSL options HashTable, or NULL if not found.
 */
static HashTable* _get_stream_context_ssl_options_ht(
    valkey_glide_php_common_constructor_params_t* params) {
    if (!params->context)
        return NULL;

    // Handle array context
    if (Z_TYPE_P(params->context) == IS_ARRAY) {
        // Return the 'ssl' sub-array if it exists
        zval* ssl_options =
            zend_hash_str_find(Z_ARRVAL_P(params->context), "ssl", sizeof("ssl") - 1);
        if (ssl_options && Z_TYPE_P(ssl_options) == IS_ARRAY) {
            return Z_ARRVAL_P(ssl_options);
        }
        return NULL;
    }

    // Handle resource context (stream_context_create)
    if (Z_TYPE_P(params->context) != IS_RESOURCE)
        return NULL;

    void* resource =
        zend_fetch_resource_ex(params->context, "Stream-Context", php_le_stream_context());
    if (!resource)
        return NULL;

    php_stream_context* stream_ctx = (php_stream_context*) resource;
    if (Z_TYPE(stream_ctx->options) != IS_ARRAY)
        return NULL;

    zval* ssl_options = zend_hash_str_find(Z_ARRVAL(stream_ctx->options),
                                           VALKEY_GLIDE_SSL_OPTIONS,
                                           sizeof(VALKEY_GLIDE_SSL_OPTIONS) - 1);
    if (!ssl_options || Z_TYPE_P(ssl_options) != IS_ARRAY)
        return NULL;

    return Z_ARRVAL_P(ssl_options);
}

/**
 * Returns the advanced configuration hash table from the given constructor parameters.
 * Returns NULL if no advanced configuration is specified.
 *
 * @param params Pointer to the common constructor parameters structure.
 * @return       Pointer to the advanced configuration hash table, or NULL if not found.
 */
static HashTable* _get_advanced_config_ht(valkey_glide_php_common_constructor_params_t* params) {
    if (!params->advanced_config || Z_TYPE_P(params->advanced_config) != IS_ARRAY)
        return NULL;

    return Z_ARRVAL_P(params->advanced_config);
}

/**
 * Returns the advanced TLS configuration hash table from the given constructor parameters.
 * Returns NULL if no advanced TLS configuration is specified.
 *
 * @param params Pointer to the common constructor parameters structure.
 * @return       Pointer to the advanced TLS configuration hash table, or NULL if not found.
 */
static HashTable* _get_advanced_tls_config_ht(
    valkey_glide_php_common_constructor_params_t* params) {
    HashTable* advanced_config_ht = _get_advanced_config_ht(params);
    if (!advanced_config_ht) {
        return NULL;
    }

    zval* tls_config_val = zend_hash_str_find(
        advanced_config_ht, VALKEY_GLIDE_TLS_CONFIG, sizeof(VALKEY_GLIDE_TLS_CONFIG) - 1);
    if (!tls_config_val || Z_TYPE_P(tls_config_val) != IS_ARRAY) {
        return NULL;
    }

    return Z_ARRVAL_P(tls_config_val);
}

/**
 * Determines the connection timeout from the given constructor parameters.
 *
 * @param params Pointer to the common constructor parameters structure.
 * @return       Connection timeout in milliseconds.
 */
static int _determine_connection_timeout(valkey_glide_php_common_constructor_params_t* params) {
    if (!params->connection_timeout_is_null) {
        return (int) params->connection_timeout;
    }

    HashTable* advanced_config_ht = _get_advanced_config_ht(params);
    if (!advanced_config_ht) {
        return VALKEY_GLIDE_DEFAULT_CONNECTION_TIMEOUT;
    }

    zval* conn_timeout_val = zend_hash_str_find(advanced_config_ht,
                                                VALKEY_GLIDE_CONNECTION_TIMEOUT,
                                                sizeof(VALKEY_GLIDE_CONNECTION_TIMEOUT) - 1);
    if (!conn_timeout_val || Z_TYPE_P(conn_timeout_val) != IS_LONG) {
        return VALKEY_GLIDE_DEFAULT_CONNECTION_TIMEOUT;
    }

    return Z_LVAL_P(conn_timeout_val);
}

/**
 * Determines whether to use TLS from the given constructor parameters.
 *
 * @param params Pointer to the common constructor parameters structure.
 * @return       true if TLS should be used, false otherwise.
 */
static bool _determine_use_tls(valkey_glide_php_common_constructor_params_t* params) {
    // 1. Enable TLS if the 'use_tls' parameter is set to true.
    if (params->use_tls)
        return true;

    // 2. Enable TLS if the stream context is specified.
    if (_get_stream_context_ssl_options_ht(params))
        return true;

    // 3. Enable TLS if any address has a host that starts with "tls://" or "ssl://".
    HashTable* addresses_ht = Z_ARRVAL_P(params->addresses);

    zval* addr_val;
    ZEND_HASH_FOREACH_VAL(addresses_ht, addr_val) {
        if (Z_TYPE_P(addr_val) == IS_ARRAY) {
            HashTable* addr_ht  = Z_ARRVAL_P(addr_val);
            zval*      host_val = zend_hash_str_find(
                addr_ht, VALKEY_GLIDE_ADDRESS_HOST, sizeof(VALKEY_GLIDE_ADDRESS_HOST) - 1);

            if (host_val && Z_TYPE_P(host_val) == IS_STRING) {
                const char* host = Z_STRVAL_P(host_val);

                if (strncmp(host, TLS_PREFIX, TLS_PREFIX_LEN) == 0 ||
                    strncmp(host, SSL_PREFIX, SSL_PREFIX_LEN) == 0) {
                    return true;
                }
            }
        }
    }
    ZEND_HASH_FOREACH_END();

    return false;
}

/**
 * Builds the advanced TLS configuration from the given constructor parameters.
 * Returns NULL if no advanced TLS configuration is specified.
 *
 * @param params     Pointer to the common constructor parameters structure.
 * @param is_cluster Whether this is a cluster client
 * @return           Pointer to the constructed TLS advanced configuration structure.
 */
/**
 * Frees a TLS advanced configuration structure and any buffers it owns.
 */
static void _free_advanced_tls_config(valkey_glide_tls_advanced_configuration_t* tls_config) {
    if (!tls_config) {
        return;
    }
    if (tls_config->root_certs) {
        efree(tls_config->root_certs);
    }
    if (tls_config->client_cert) {
        efree(tls_config->client_cert);
    }
    if (tls_config->client_key) {
        efree(tls_config->client_key);
    }
    if (tls_config->client_cert_path) {
        efree(tls_config->client_cert_path);
    }
    if (tls_config->client_key_path) {
        efree(tls_config->client_key_path);
    }
    efree(tls_config);
}

/**
 * Parses and validates the mutual TLS (mTLS) configuration from the advanced TLS config array
 * into the given tls_config struct.
 *
 * Two mutually-exclusive modes are supported (matching the other GLIDE clients):
 *   - Byte-based: `client_cert` + `client_key` (inline PEM bytes).
 *   - Path-based: `client_cert_path` + `client_key_path` (+ optional
 * `cert_reload_interval_seconds`). The core reads the files and periodically reloads them.
 *
 * On validation failure, throws a ValkeyGlideException and returns false.
 *
 * @param advanced_tls_ht The tls_config hash table.
 * @param tls_config      The struct to populate.
 * @return true on success (including when no mTLS is configured), false if an exception was thrown.
 */
static bool _parse_mtls_config(HashTable*                                 advanced_tls_ht,
                               valkey_glide_tls_advanced_configuration_t* tls_config) {
    zval* cert_pem = zend_hash_str_find(
        advanced_tls_ht, VALKEY_GLIDE_CLIENT_CERT, sizeof(VALKEY_GLIDE_CLIENT_CERT) - 1);
    zval* key_pem = zend_hash_str_find(
        advanced_tls_ht, VALKEY_GLIDE_CLIENT_KEY, sizeof(VALKEY_GLIDE_CLIENT_KEY) - 1);
    zval* cert_path = zend_hash_str_find(
        advanced_tls_ht, VALKEY_GLIDE_CLIENT_CERT_PATH, sizeof(VALKEY_GLIDE_CLIENT_CERT_PATH) - 1);
    zval* key_path = zend_hash_str_find(
        advanced_tls_ht, VALKEY_GLIDE_CLIENT_KEY_PATH, sizeof(VALKEY_GLIDE_CLIENT_KEY_PATH) - 1);
    zval* interval_zv = zend_hash_str_find(advanced_tls_ht,
                                           VALKEY_GLIDE_CERT_RELOAD_INTERVAL,
                                           sizeof(VALKEY_GLIDE_CERT_RELOAD_INTERVAL) - 1);

    /* Reject wrong-typed values rather than silently treating them as absent:
     * credential fields must be strings and the reload interval must be an integer. */
    if ((cert_pem && Z_TYPE_P(cert_pem) != IS_STRING) ||
        (key_pem && Z_TYPE_P(key_pem) != IS_STRING) ||
        (cert_path && Z_TYPE_P(cert_path) != IS_STRING) ||
        (key_path && Z_TYPE_P(key_path) != IS_STRING) ||
        (interval_zv && Z_TYPE_P(interval_zv) != IS_LONG)) {
        const char* type_error =
            "mTLS credential fields (client_cert, client_key, client_cert_path, client_key_path) "
            "must be strings and cert_reload_interval_seconds must be an integer.";
        VALKEY_LOG_ERROR("tls_config_mtls", type_error);
        zend_throw_exception(get_valkey_glide_exception_ce(), type_error, 0);
        return false;
    }

    bool has_cert_pem  = cert_pem && Z_TYPE_P(cert_pem) == IS_STRING;
    bool has_key_pem   = key_pem && Z_TYPE_P(key_pem) == IS_STRING;
    bool has_cert_path = cert_path && Z_TYPE_P(cert_path) == IS_STRING;
    bool has_key_path  = key_path && Z_TYPE_P(key_path) == IS_STRING;
    bool has_interval  = interval_zv != NULL;

    const char* error_message = NULL;

    /* Both-or-neither pairing within each mode. */
    if (has_cert_path != has_key_path) {
        error_message =
            "client_cert_path and client_key_path must be provided together; provide both to "
            "enable path-based mTLS or neither.";
    } else if (has_cert_pem != has_key_pem) {
        error_message =
            "client_cert and client_key must be provided together; provide both to enable "
            "byte-based mTLS or neither.";
    }
    /* Path-based and byte-based modes are mutually exclusive. */
    else if (has_cert_path && has_cert_pem) {
        error_message = "path-based and byte-based mTLS are mutually exclusive; choose one.";
    }

    if (error_message) {
        VALKEY_LOG_ERROR("tls_config_mtls", error_message);
        zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
        return false;
    }

    /* Byte-based mTLS: copy inline PEM bytes, rejecting empty/oversized values. */
    if (has_cert_pem) {
        size_t cert_len = Z_STRLEN_P(cert_pem);
        size_t key_len  = Z_STRLEN_P(key_pem);
        if (cert_len == 0 || key_len == 0) {
            error_message = "client_cert and client_key must not be empty strings.";
        } else if (cert_len > VALKEY_GLIDE_CERTIFICATE_MAX_SIZE ||
                   key_len > VALKEY_GLIDE_CERTIFICATE_MAX_SIZE) {
            error_message = "client_cert/client_key exceeds the maximum allowed size.";
        }
        if (error_message) {
            VALKEY_LOG_ERROR("tls_config_mtls", error_message);
            zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
            return false;
        }
        tls_config->client_cert_len = cert_len;
        tls_config->client_cert     = emalloc(cert_len);
        memcpy(tls_config->client_cert, Z_STRVAL_P(cert_pem), cert_len);
        tls_config->client_key_len = key_len;
        tls_config->client_key     = emalloc(key_len);
        memcpy(tls_config->client_key, Z_STRVAL_P(key_pem), key_len);
    }

    /* Path-based mTLS: store the path strings unread (the core reads and reloads them). */
    if (has_cert_path) {
        if (Z_STRLEN_P(cert_path) == 0 || Z_STRLEN_P(key_path) == 0) {
            error_message = "client_cert_path and client_key_path must not be empty strings.";
            VALKEY_LOG_ERROR("tls_config_mtls", error_message);
            zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
            return false;
        }
        tls_config->client_cert_path = estrdup(Z_STRVAL_P(cert_path));
        tls_config->client_key_path  = estrdup(Z_STRVAL_P(key_path));
    }

    /* Reload interval: only valid with path-based mTLS; positive and within uint32. */
    if (has_interval) {
        if (!has_cert_path) {
            error_message =
                "cert_reload_interval_seconds may only be set when path-based mTLS is configured "
                "(both client_cert_path and client_key_path).";
        } else {
            zend_long interval = zval_get_long(interval_zv);
            if (interval <= 0) {
                error_message =
                    "cert_reload_interval_seconds must be positive; omit it to use the default "
                    "reload cadence.";
            } else if ((uint64_t) interval > UINT32_MAX) {
                error_message =
                    "cert_reload_interval_seconds must be a positive integer no greater than "
                    "4294967295.";
            } else {
                tls_config->cert_reload_interval = (int64_t) interval;
            }
        }
        if (error_message) {
            VALKEY_LOG_ERROR("tls_config_mtls", error_message);
            zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
            return false;
        }
    }

    return true;
}

static valkey_glide_tls_advanced_configuration_t* _build_advanced_tls_config(
    valkey_glide_php_common_constructor_params_t* params, bool is_cluster) {
    // Allocate zero-initialized memory (ecalloc), so all fields default to
    // 0/NULL/false without explicit assignment.
    valkey_glide_tls_advanced_configuration_t* tls_advanced_config =
        ecalloc(1, sizeof(valkey_glide_tls_advanced_configuration_t));
    // cert_reload_interval defaults to -1 (unset -> core default).
    tls_advanced_config->cert_reload_interval = -1;

    // TLS configuration can be specified either from
    // the stream context or from the advanced TLS config.
    HashTable* stream_context_ht = _get_stream_context_ssl_options_ht(params);
    HashTable* advanced_tls_ht   = _get_advanced_tls_config_ht(params);

    // Raise an exception if both are provided.
    if (stream_context_ht && advanced_tls_ht) {
        const char* error_msg =
            "At most one of stream context or advanced TLS config can be specified.";
        VALKEY_LOG_ERROR("tls_config_conflict", error_msg);
        _free_advanced_tls_config(tls_advanced_config);
        zend_throw_exception(get_valkey_glide_exception_ce(), error_msg, 0);
        return NULL;
    }

    // Set TLS configuration from stream context.
    // Reference: https://www.php.net/manual/en/context.ssl.php
    else if (stream_context_ht) {
        // Insecure TLS
        zval* verify_peer_val = zend_hash_str_find(
            stream_context_ht, VALKEY_GLIDE_VERIFY_PEER, sizeof(VALKEY_GLIDE_VERIFY_PEER) - 1);
        if (verify_peer_val && Z_TYPE_P(verify_peer_val) == IS_FALSE) {
            tls_advanced_config->use_insecure_tls = true;
        }

        // Root certificate
        zval* cafile_val = zend_hash_str_find(
            stream_context_ht, VALKEY_GLIDE_CAFILE, sizeof(VALKEY_GLIDE_CAFILE) - 1);
        if (cafile_val && Z_TYPE_P(cafile_val) == IS_STRING) {
            const char* cafile_path = Z_STRVAL_P(cafile_val);
            uint8_t*    cert_data;
            size_t      cert_len;

            if (_load_data_from_file(cafile_path, &cert_data, &cert_len)) {
                tls_advanced_config->root_certs     = cert_data;
                tls_advanced_config->root_certs_len = cert_len;
            } else {
                const char* error_message = "Failed to load root certificate from file";
                VALKEY_LOG_ERROR("tls_config_cafile", error_message);
                _free_advanced_tls_config(tls_advanced_config);
                zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
                return NULL;
            }
        }
    }

    // Set TLS configuration from advanced TLS config.
    else if (advanced_tls_ht) {
        // Insecure TLS
        zval* use_insecure_tls_val = zend_hash_str_find(advanced_tls_ht,
                                                        VALKEY_GLIDE_USE_INSECURE_TLS,
                                                        sizeof(VALKEY_GLIDE_USE_INSECURE_TLS) - 1);
        if (use_insecure_tls_val && Z_TYPE_P(use_insecure_tls_val) == IS_TRUE) {
            tls_advanced_config->use_insecure_tls = true;
        }

        // Root certificate
        zval* root_certs = zend_hash_str_find(
            advanced_tls_ht, VALKEY_GLIDE_ROOT_CERTS, sizeof(VALKEY_GLIDE_ROOT_CERTS) - 1);
        if (root_certs && Z_TYPE_P(root_certs) == IS_STRING) {
            uint8_t* cert_data = (uint8_t*) Z_STRVAL_P(root_certs);
            size_t   cert_len  = Z_STRLEN_P(root_certs);

            tls_advanced_config->root_certs_len = cert_len;
            tls_advanced_config->root_certs     = emalloc(cert_len);
            memcpy(tls_advanced_config->root_certs, Z_STRVAL_P(root_certs), cert_len);
        }

        // Mutual TLS (mTLS): byte-based (client_cert/client_key) or path-based
        // (client_cert_path/client_key_path + optional cert_reload_interval_seconds).
        if (!_parse_mtls_config(advanced_tls_ht, tls_advanced_config)) {
            _free_advanced_tls_config(tls_advanced_config);
            return NULL;
        }
    }

    return tls_advanced_config;
}

/**
 * Builds the advanced configuration from the given constructor parameters.
 * Returns NULL if no advanced configuration is specified.
 *
 * @param params     Pointer to the common constructor parameters structure.
 * @param is_cluster Whether this is a cluster client
 * @return           Pointer to the constructed advanced configuration structure.
 */
static valkey_glide_advanced_base_client_configuration_t* _build_advanced_config(
    valkey_glide_php_common_constructor_params_t* params, bool is_cluster) {
    valkey_glide_advanced_base_client_configuration_t* advanced_config =
        ecalloc(1, sizeof(valkey_glide_advanced_base_client_configuration_t));

    advanced_config->connection_timeout = _determine_connection_timeout(params);
    advanced_config->tls_config         = _build_advanced_tls_config(params, is_cluster);

    /* If TLS config build failed (exception thrown), clean up and return NULL */
    if (EG(exception)) {
        efree(advanced_config);
        return NULL;
    }

    return advanced_config;
}

/**
 * Initializes OpenTelemetry from the given constructor parameters, if configured.
 * Throws an exception if initialization fails.
 *
 * @param params     Pointer to the common constructor parameters structure.
 * @param is_cluster Whether this is a cluster client
 */
static void _initialize_open_telemetry(valkey_glide_php_common_constructor_params_t* params,
                                       bool                                          is_cluster) {
    if (!params->advanced_config || Z_TYPE_P(params->advanced_config) != IS_ARRAY)
        return;

    HashTable* advanced_config_ht = Z_ARRVAL_P(params->advanced_config);

    zval* otel_config_val = zend_hash_str_find(advanced_config_ht, "otel", sizeof("otel") - 1);
    if (!otel_config_val)
        return;

    /* Validate that OTEL config is an object, not an array or other type */
    if (Z_TYPE_P(otel_config_val) != IS_NULL && Z_TYPE_P(otel_config_val) != IS_OBJECT) {
        VALKEY_LOG_ERROR("otel_config",
                         "OpenTelemetry configuration must be an OpenTelemetryConfig object");
        zend_throw_exception(get_valkey_glide_exception_ce(),
                             "OpenTelemetry configuration must be an OpenTelemetryConfig object",
                             0);
        return;
    }

    VALKEY_LOG_DEBUG("otel_config", "Processing OTEL configuration from advanced_config");

    if (!valkey_glide_otel_init(otel_config_val)) {
        VALKEY_LOG_ERROR("otel_config", "Failed to initialize OTEL");
        /* Exception already thrown by valkey_glide_otel_init if validation failed */
        zend_throw_exception(
            get_valkey_glide_exception_ce(), "Failed to initialize OpenTelemetry", 0);
    }

    return;
}

/**
 * Loads data from the file at the specified path.
 * Returns true if successful, false otherwise.
 *
 * @param path   Path to the file
 * @param data   Pointer to store the data (caller must free)
 * @param length Pointer to store the data length
 * @return       true if successful, false otherwise
 */
static bool _load_data_from_file(const char* path, uint8_t** data, size_t* length) {
    /* Open the file */
    FILE* f = fopen(path, "rb");
    if (!f)
        return false;

    /* Get file size using fstat */
    struct stat st;
    if (fstat(fileno(f), &st) != 0 || st.st_size <= 0) {
        fclose(f);
        return false;
    }

    /* Reject files larger than the maximum certificate size before allocating,
     * so an oversized/incorrect file is not read entirely into memory. */
    if ((size_t) st.st_size > VALKEY_GLIDE_CERTIFICATE_MAX_SIZE) {
        fclose(f);
        return false;
    }

    /* Allocate data */
    *length = (size_t) st.st_size;
    *data   = emalloc(*length);

    /* Read file contents */
    size_t bytes_read = fread(*data, 1, *length, f);
    fclose(f);

    /* Verify the read succeeded */
    if (bytes_read != *length) {
        efree(*data);
        *data   = NULL;
        *length = 0;
        return false;
    }

    return true;
}
