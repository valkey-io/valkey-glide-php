/*
  +----------------------------------------------------------------------+
  +----------------------------------------------------------------------+
  | Copyright (c) 2023-2025 The PHP Group                                |
  +----------------------------------------------------------------------+
  | This source file is subject to version 3.01 of the PHP license,      |
  | that is bundled with this package in the file LICENSE, and is        |
  | available through the world-wide-web at the following url:           |
  | http://www.php.net/license/3_01.txt                                  |
  | If you did not receive a copy of the PHP license and are unable to   |
  | obtain it through the world-wide-web, please send a note to          |
  | license@php.net so we can mail you a copy immediately.               |
  +----------------------------------------------------------------------+
*/

#include "common.h"
#include "ext/standard/info.h"
#include "logger.h"
#include "php.h"
#include "zend_exceptions.h"

#if PHP_VERSION_ID < 80000
#include "src/client_constructor_mock_legacy_arginfo.h"
#else
#include "src/client_constructor_mock_arginfo.h"
#include "zend_attributes.h"
#endif

#include "valkey_glide_commands_common.h"
#include "zend_API.h"
#include "zend_interfaces.h"

/* Constants */
#define HOST_KEY "host"
#define PORT_KEY "port"
#define DEFAULT_HOST "localhost"
#define DEFAULT_PORT 6379

/* Global variables */
zend_class_entry* mock_constructor_ce;

/* Forward declarations */
static bool _populate_addresses(zval** addresses);

void register_mock_constructor_class(void) {
    /* Use the generated registration function */
    mock_constructor_ce = register_class_ClientConstructorMock();
}

static zval* build_php_connection_request(uint8_t*                                  request_bytes,
                                          size_t                                    request_len,
                                          valkey_glide_base_client_configuration_t* base_config) {
    if (!request_bytes) {
        const char* error_message = "Protobuf memory allocation error.";
        VALKEY_LOG_ERROR("mock_construct", error_message);
        zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
        valkey_glide_cleanup_client_config(base_config);
        return NULL;
    }

    zval buffer_param, callable, retval;
    ZVAL_UNDEF(&retval);
    ZVAL_STRINGL(&buffer_param, (char*) request_bytes, request_len);

    zval params[1];
    params[0] = buffer_param;
    array_init(&callable);
    add_next_index_string(&callable, "ConnectionRequestTest");
    add_next_index_string(&callable, "deserialize");

    zval* result = NULL;
    /* R2-M-1: require BOTH success and a defined retval. When the userland
     * callable is missing, zend_call_function throws but still returns SUCCESS,
     * leaving retval IS_UNDEF -- copying that handed back an IS_UNDEF zval with an
     * exception pending. Guard on the exception too, so a thrown-but-SUCCESS call
     * is treated as failure rather than producing a bogus value. */
    if (call_user_function(NULL, NULL, &callable, &retval, 1, params) == SUCCESS &&
        Z_TYPE(retval) != IS_UNDEF && !EG(exception)) {
        // Allocate return value
        result = emalloc(sizeof(zval));
        ZVAL_COPY(result, &retval);
    } else if (!EG(exception)) {
        /* Nothing was thrown (e.g. call_user_function itself failed), so the
         * callers cannot rely on a pending exception. Throw here so the NULL
         * return always carries a diagnosable error. */
        const char* error_message = "Failed to invoke ConnectionRequestTest::deserialize.";
        zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
    }

    zval_ptr_dtor(&callable);
    zval_ptr_dtor(&retval);
    zval_ptr_dtor(&buffer_param);

    efree(request_bytes);
    valkey_glide_cleanup_client_config(base_config);
    return result;
}

/*
 * PHP Methods
 */

PHP_METHOD(ClientConstructorMock, simulate_standalone_constructor) {
    valkey_glide_php_common_constructor_params_t common_params;
    valkey_glide_init_common_constructor_params(&common_params);

    ZEND_PARSE_PARAMETERS_START(0, 21)
    Z_PARAM_OPTIONAL
    Z_PARAM_ARRAY_OR_NULL(common_params.addresses)
    Z_PARAM_BOOL(common_params.use_tls)
    Z_PARAM_ARRAY_OR_NULL(common_params.credentials)
    Z_PARAM_LONG(common_params.read_from)
    Z_PARAM_LONG_OR_NULL(common_params.request_timeout, common_params.request_timeout_is_null)
    Z_PARAM_ARRAY_OR_NULL(common_params.reconnect_strategy)
    Z_PARAM_LONG_OR_NULL(common_params.database_id, common_params.database_id_is_null)
    Z_PARAM_STRING_OR_NULL(common_params.client_name, common_params.client_name_len)
    Z_PARAM_STRING_OR_NULL(common_params.client_az, common_params.client_az_len)
    Z_PARAM_ARRAY_OR_NULL(common_params.advanced_config)
    Z_PARAM_BOOL_OR_NULL(common_params.lazy_connect, common_params.lazy_connect_is_null)
    Z_PARAM_RESOURCE_EX(
        common_params.context, 1, 0) /* Use Z_PARAM_RESOURCE_OR_NULL with PHP 8.5+ */
    Z_PARAM_ARRAY_OR_NULL(common_params.compression)
    Z_PARAM_ARRAY_OR_NULL(common_params.client_side_cache)
    Z_PARAM_ZVAL_OR_NULL(common_params.address_resolver)
    Z_PARAM_ARRAY_OR_NULL(common_params.circuit_breaker)
    Z_PARAM_LONG(common_params.node_discovery_mode)
    Z_PARAM_STRING_OR_NULL(common_params.lib_name, common_params.lib_name_len)
    Z_PARAM_STRING_OR_NULL(common_params.client_info_tag, common_params.client_info_tag_len)
    Z_PARAM_BOOL_OR_NULL(common_params.search_coordinator, common_params.search_coordinator_is_null)
    Z_PARAM_LONG_OR_NULL(common_params.inflight_requests_limit,
                         common_params.inflight_requests_limit_is_null)
    ZEND_PARSE_PARAMETERS_END_EX(RETURN_THROWS());

    /* Validate database_id range before setting */
    if (!common_params.database_id_is_null && common_params.database_id < 0) {
        const char* error_message = "Database ID must be non-negative.";
        VALKEY_LOG_ERROR("mock_construct", error_message);
        zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
        return;
    }

    {
        const char* metadata_error =
            client_metadata_validation_error(common_params.lib_name,
                                             common_params.lib_name_len,
                                             common_params.client_info_tag,
                                             common_params.client_info_tag_len);
        if (metadata_error != NULL) {
            /* L-3: no VALKEY_LOG_ERROR here. The real constructors
             * (valkey_glide.c, valkey_glide_cluster.c) throw without logging, and
             * the exception reaches the caller either way. Logging here made a
             * green run emit ~40 spurious ERROR lines from the 4x10 invalid-value
             * loops, so all four sites converge on the quieter behaviour. */
            zend_throw_exception(get_valkey_glide_exception_ce(), metadata_error, 0);
            return;
        }
    }
    bool addresses_allocated = _populate_addresses(&common_params.addresses);

    /* Build client configuration from individual parameters */
    valkey_glide_base_client_configuration_t client_config;
    memset(&client_config, 0, sizeof(client_config));

    /* Populate configuration parameters shared between client and cluster connections. */
    if (valkey_glide_build_client_config_base(&common_params, &client_config, false) == FAILURE) {
        if (addresses_allocated) {
            zval_ptr_dtor(common_params.addresses);
            efree(common_params.addresses);
        }
        return;
    }

    /* Build the connection request. */
    size_t   protobuf_message_len;
    uint8_t* request_bytes = create_connection_request(&protobuf_message_len,
                                                       &client_config,
                                                       VALKEY_GLIDE_PERIODIC_CHECKS_DISABLED,
                                                       NULL,
                                                       false,
                                                       false);

    zval* php_request =
        build_php_connection_request(request_bytes, protobuf_message_len, &client_config);

    /* Clean up allocated addresses */
    if (addresses_allocated) {
        zval_ptr_dtor(common_params.addresses);
        efree(common_params.addresses);
    }

    /* M-4(b) / R2-M-1: build_php_connection_request returns NULL on its allocation
     * guard, on a failed call, and when the callable threw. It guarantees an
     * exception is pending on every NULL return, so surfacing it here is safe and
     * never dereferences NULL. */
    if (!php_request) {
        RETURN_THROWS();
    }

    RETURN_ZVAL(php_request, 1, 1);
}

/* Builds the connection request a ValkeyGlideCluster constructor would send for params and
 * returns it as a ConnectionRequest */
static void simulate_cluster_request(valkey_glide_php_common_constructor_params_t* params,
                                     HashTable* periodic_checks_ht,
                                     zend_long  periodic_checks,
                                     zend_bool  periodic_checks_is_null,
                                     zval*      return_value) {
    /* Build cluster client configuration from individual parameters */
    valkey_glide_cluster_client_configuration_t client_config;
    memset(&client_config, 0, sizeof(client_config));

    /* Set periodic checks */
    valkey_glide_periodic_checks_manual_interval_t periodic_checks_manual;
    if (valkey_glide_cluster_parse_periodic_checks(periodic_checks_ht,
                                                   periodic_checks,
                                                   periodic_checks_is_null,
                                                   &client_config,
                                                   &periodic_checks_manual) == FAILURE) {
        return;
    }

    bool addresses_allocated = _populate_addresses(&params->addresses);

    /* Populate configuration parameters shared between client and cluster connections. */
    if (valkey_glide_build_client_config_base(params, &client_config.base, true) == FAILURE) {
        if (addresses_allocated) {
            zval_ptr_dtor(params->addresses);
            efree(params->addresses);
        }
        return;
    }

    /* Parse cluster-specific advanced config options */
    client_config.refresh_topology_from_initial_nodes = false; /* Default value */
    if (params->advanced_config && Z_TYPE_P(params->advanced_config) == IS_ARRAY) {
        HashTable* advanced_ht = Z_ARRVAL_P(params->advanced_config);
        const char key_name[]  = "refresh_topology_from_initial_nodes";
        zval*      refresh_topology_val =
            zend_hash_str_find(advanced_ht, key_name, sizeof(key_name) - 1);
        if (refresh_topology_val && Z_TYPE_P(refresh_topology_val) == IS_TRUE) {
            client_config.refresh_topology_from_initial_nodes = true;
        }
    }

    /* Build the connection request. */
    size_t   protobuf_message_len;
    uint8_t* request_bytes =
        create_connection_request(&protobuf_message_len,
                                  &client_config.base,
                                  client_config.periodic_checks_status,
                                  client_config.periodic_checks_manual,
                                  true,
                                  client_config.refresh_topology_from_initial_nodes);

    zval* php_request =
        build_php_connection_request(request_bytes, protobuf_message_len, &client_config.base);

    /* Clean up allocated addresses */
    if (addresses_allocated) {
        zval_ptr_dtor(params->addresses);
        efree(params->addresses);
    }

    /* M-4(b) / R2-M-1: build_php_connection_request returns NULL on its allocation
     * guard, on a failed call, and when the callable threw. It guarantees an
     * exception is pending on every NULL return, so surfacing it here is safe and
     * never dereferences NULL. */
    if (!php_request) {
        RETURN_THROWS();
    }

    RETURN_ZVAL(php_request, 1, 1);
}

/* Simulates a ValkeyGlideCluster constructor */
PHP_METHOD(ClientConstructorMock, simulate_cluster_constructor) {
    HashTable*                                   periodic_checks_ht      = NULL;
    zend_long                                    periodic_checks         = 0;
    zend_bool                                    periodic_checks_is_null = 1;
    valkey_glide_php_common_constructor_params_t common_params;
    valkey_glide_init_common_constructor_params(&common_params);

    ZEND_PARSE_PARAMETERS_START(0, 22)
    Z_PARAM_OPTIONAL
    Z_PARAM_ARRAY_OR_NULL(common_params.addresses)
    Z_PARAM_BOOL(common_params.use_tls)
    Z_PARAM_ARRAY_OR_NULL(common_params.credentials)
    Z_PARAM_LONG(common_params.read_from)
    Z_PARAM_LONG_OR_NULL(common_params.request_timeout, common_params.request_timeout_is_null)
    Z_PARAM_ARRAY_OR_NULL(common_params.reconnect_strategy)
    Z_PARAM_STRING_OR_NULL(common_params.client_name, common_params.client_name_len)
    Z_PARAM_ARRAY_HT_OR_LONG_OR_NULL(periodic_checks_ht, periodic_checks, periodic_checks_is_null)
    Z_PARAM_STRING_OR_NULL(common_params.client_az, common_params.client_az_len)
    Z_PARAM_ARRAY_OR_NULL(common_params.advanced_config)
    Z_PARAM_BOOL_OR_NULL(common_params.lazy_connect, common_params.lazy_connect_is_null)
    Z_PARAM_LONG_OR_NULL(common_params.database_id, common_params.database_id_is_null)
    Z_PARAM_RESOURCE_EX(
        common_params.context, 1, 0) /* Use Z_PARAM_RESOURCE_OR_NULL with PHP 8.5+ */
    Z_PARAM_ARRAY_OR_NULL(common_params.compression)
    Z_PARAM_ARRAY_OR_NULL(common_params.client_side_cache)
    Z_PARAM_ZVAL_OR_NULL(common_params.address_resolver)
    Z_PARAM_ARRAY_OR_NULL(common_params.circuit_breaker)
    Z_PARAM_STRING_OR_NULL(common_params.lib_name, common_params.lib_name_len)
    Z_PARAM_STRING_OR_NULL(common_params.client_info_tag, common_params.client_info_tag_len)
    Z_PARAM_BOOL_OR_NULL(common_params.search_coordinator, common_params.search_coordinator_is_null)
    Z_PARAM_LONG_OR_NULL(common_params.recovery_requests_queue_size,
                         common_params.recovery_requests_queue_size_is_null)
    Z_PARAM_LONG_OR_NULL(common_params.inflight_requests_limit,
                         common_params.inflight_requests_limit_is_null)
    ZEND_PARSE_PARAMETERS_END_EX(RETURN_THROWS());

    /* Validate database_id range before setting */
    if (!common_params.database_id_is_null && common_params.database_id < 0) {
        const char* error_message = "Database ID must be non-negative.";
        VALKEY_LOG_ERROR("mock_construct", error_message);
        zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
        return;
    }

    {
        const char* metadata_error =
            client_metadata_validation_error(common_params.lib_name,
                                             common_params.lib_name_len,
                                             common_params.client_info_tag,
                                             common_params.client_info_tag_len);
        if (metadata_error != NULL) {
            /* L-3: no VALKEY_LOG_ERROR here. The real constructors
             * (valkey_glide.c, valkey_glide_cluster.c) throw without logging, and
             * the exception reaches the caller either way. Logging here made a
             * green run emit ~40 spurious ERROR lines from the 4x10 invalid-value
             * loops, so all four sites converge on the quieter behaviour. */
            zend_throw_exception(get_valkey_glide_exception_ce(), metadata_error, 0);
            return;
        }
    }
    simulate_cluster_request(
        &common_params, periodic_checks_ht, periodic_checks, periodic_checks_is_null, return_value);
}

/* Simulates a ValkeyGlideCluster constructor called with PHPRedis RedisCluster-style
 * parameters, mapped as the real constructor maps them */
PHP_METHOD(ClientConstructorMock, simulate_cluster_phpredis_constructor) {
    char*                                        name                 = NULL;
    size_t                                       name_len             = 0;
    zval*                                        seeds                = NULL;
    double                                       timeout              = 0.0;
    zend_bool                                    timeout_is_null      = 1;
    double                                       read_timeout         = 0.0;
    zend_bool                                    read_timeout_is_null = 1;
    zval*                                        auth                 = NULL;
    valkey_glide_php_common_constructor_params_t common_params;
    valkey_glide_init_common_constructor_params(&common_params);

    ZEND_PARSE_PARAMETERS_START(0, 9)
    Z_PARAM_OPTIONAL
    Z_PARAM_STRING_OR_NULL(name, name_len)
    Z_PARAM_ARRAY_OR_NULL(seeds)
    Z_PARAM_DOUBLE_OR_NULL(timeout, timeout_is_null)
    Z_PARAM_DOUBLE_OR_NULL(read_timeout, read_timeout_is_null)
    Z_PARAM_ZVAL_OR_NULL(auth)
    Z_PARAM_ARRAY_OR_NULL(common_params.addresses)
    Z_PARAM_ARRAY_OR_NULL(common_params.credentials)
    Z_PARAM_LONG_OR_NULL(common_params.request_timeout, common_params.request_timeout_is_null)
    Z_PARAM_ARRAY_OR_NULL(common_params.advanced_config)
    ZEND_PARSE_PARAMETERS_END_EX(RETURN_THROWS());

    zend_bool using_phpredis_style = (name != NULL || seeds != NULL || !timeout_is_null ||
                                      !read_timeout_is_null || auth != NULL);

    zval auth_storage;
    ZVAL_UNDEF(&auth_storage);
    if (using_phpredis_style &&
        valkey_glide_cluster_map_phpredis_params(&common_params,
                                                 seeds,
                                                 timeout,
                                                 timeout_is_null,
                                                 read_timeout,
                                                 read_timeout_is_null,
                                                 auth,
                                                 &auth_storage) == FAILURE) {
        zval_ptr_dtor(&auth_storage);
        return;
    }

    simulate_cluster_request(&common_params, NULL, 0, 1, return_value);
    zval_ptr_dtor(&auth_storage);
}

/**
 * Populates address with default values if not specified or incomplete.
 * @param addresses Pointer to the zval containing the addresses array.
 * @return true if memory was allocated, false otherwise
 */
static bool _populate_addresses(zval** addresses) {
    bool allocated = false;

    // If addresses was not provided, create an empty array
    if (*addresses == NULL) {
        *addresses = emalloc(sizeof(zval));
        array_init(*addresses);
        allocated = true;
    }

    // If addresses array is empty, add a default entry.
    if (zend_hash_num_elements(Z_ARRVAL_P(*addresses)) == 0) {
        zval address_entry;
        array_init(&address_entry);
        zend_hash_next_index_insert(Z_ARRVAL_P(*addresses), &address_entry);
    }

    // Iterate through addresses and set default host and port if missing.
    HashTable* addresses_ht = Z_ARRVAL_P(*addresses);
    zval*      addr_val;

    ZEND_HASH_FOREACH_VAL(addresses_ht, addr_val) {
        HashTable* addr_ht = Z_ARRVAL_P(addr_val);

        if (!zend_hash_str_exists(addr_ht, HOST_KEY, sizeof(HOST_KEY) - 1)) {
            zval host_val;
            ZVAL_STRING(&host_val, DEFAULT_HOST);
            zend_hash_str_add(addr_ht, HOST_KEY, sizeof(HOST_KEY) - 1, &host_val);
        }

        if (!zend_hash_str_exists(addr_ht, PORT_KEY, sizeof(PORT_KEY) - 1)) {
            zval port_val;
            ZVAL_LONG(&port_val, DEFAULT_PORT);
            zend_hash_str_add(addr_ht, PORT_KEY, sizeof(PORT_KEY) - 1, &port_val);
        }
    }
    ZEND_HASH_FOREACH_END();

    return allocated;
}
