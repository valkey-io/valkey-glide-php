/** Copyright Valkey GLIDE Project Contributors - SPDX Identifier: Apache-2.0 */

#ifdef HAVE_CONFIG_H
#include "config.h"
#endif
#if 1
#include <SAPI.h>
#include <php_variables.h>
#include <zend_exceptions.h>

#include <ext/spl/spl_exceptions.h>

#include "common.h"
#include "ext/standard/info.h"
#include "logger.h"
#include "valkey_glide_commands_common.h"
#include "valkey_glide_core_common.h"
#include "valkey_glide_ft_common.h"
#include "valkey_glide_geo_common.h"
#include "valkey_glide_hash_common.h" /* Include hash command framework */
#include "valkey_glide_json_common.h"
#include "valkey_glide_list_common.h"
#include "valkey_glide_pubsub_common.h"
#include "valkey_glide_pubsub_introspection.h"
#include "valkey_glide_s_common.h"
#include "valkey_glide_x_common.h"
#include "valkey_glide_z_common.h"

#if PHP_VERSION_ID < 80000
#include "valkey_glide_cluster_legacy_arginfo.h"
#else
#include "valkey_glide_cluster_arginfo.h"
#include "zend_attributes.h"
#endif
#include "valkey_glide_persistent.h"
#include "valkey_glide_prefix.h"

/*
 * PHP Methods
 */

/* Create a ValkeyGlideCluster Object */
static int valkey_glide_cluster_create_connection(
    valkey_glide_object*                         valkey_glide,
    valkey_glide_php_common_constructor_params_t common_params,
    HashTable*                                   periodic_checks_ht,
    zend_long                                    periodic_checks,
    zend_bool                                    periodic_checks_is_null,
    zend_bool                                    persistent) {
    /* Constructing again would drop the current client without releasing it */
    if (valkey_glide->glide_client != NULL) {
        const char* error_message = "ValkeyGlideCluster is already connected";
        VALKEY_LOG_ERROR("cluster_construct", error_message);
        zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
        return FAILURE;
    }

    /* Validate addresses - cluster mode requires at least one address */
    if (common_params.addresses == NULL || Z_TYPE_P(common_params.addresses) != IS_ARRAY ||
        zend_hash_num_elements(Z_ARRVAL_P(common_params.addresses)) == 0) {
        const char* error_message =
            "Cluster mode requires at least one address. Use constructor parameters or connect() "
            "with addresses.";
        VALKEY_LOG_ERROR("cluster_construct", error_message);
        zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
        return FAILURE;
    }

    /* Validate database_id range early */
    if (!common_params.database_id_is_null && common_params.database_id < 0) {
        const char* error_message = "Database ID must be non-negative.";
        VALKEY_LOG_ERROR("cluster_construct", error_message);
        zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
        return FAILURE;
    }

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
        return FAILURE;
    }

    /* Populate configuration parameters shared between client and cluster connections. */
    if (valkey_glide_build_client_config_base(&common_params, &client_config.base, true) ==
        FAILURE) {
        return FAILURE;
    }
    valkey_glide->server_assisted_cache = client_config.base.client_side_cache &&
                                          client_config.base.client_side_cache->server_assisted;

    /* Parse cluster-specific advanced config options */
    client_config.refresh_topology_from_initial_nodes = false; /* Default value */
    if (common_params.advanced_config && Z_TYPE_P(common_params.advanced_config) == IS_ARRAY) {
        HashTable* advanced_ht = Z_ARRVAL_P(common_params.advanced_config);
        const char key_name[]  = "refresh_topology_from_initial_nodes";
        zval*      refresh_topology_val =
            zend_hash_str_find(advanced_ht, key_name, sizeof(key_name) - 1);
        if (refresh_topology_val && Z_TYPE_P(refresh_topology_val) == IS_TRUE) {
            client_config.refresh_topology_from_initial_nodes = true;
        }
    }

    /* With $persistent, reuse a client this worker kept from an earlier request */
    zend_string* persistent_key = NULL;
    if (persistent) {
        bool attached =
            valkey_glide_persistent_begin(valkey_glide,
                                          &client_config.base,
                                          client_config.periodic_checks_status,
                                          client_config.periodic_checks_manual,
                                          true,
                                          client_config.refresh_topology_from_initial_nodes,
                                          "",
                                          0,
                                          &persistent_key);
        if (attached || EG(exception)) {
            if (attached) {
                valkey_glide->opt_slave_failover =
                    valkey_glide_read_from_to_failover(client_config.base.read_from);
                valkey_glide->read_from_az =
                    client_config.base.read_from >= VALKEY_GLIDE_READ_FROM_AZ_AFFINITY;
            }
            valkey_glide_cleanup_client_config(&client_config.base);
            return attached ? SUCCESS : FAILURE;
        }
    } else if (!valkey_glide_client_cache_begin(
                   &client_config.base,
                   client_config.periodic_checks_status,
                   client_config.periodic_checks_manual,
                   true,
                   client_config.refresh_topology_from_initial_nodes)) {
        valkey_glide_cleanup_client_config(&client_config.base);
        return FAILURE;
    }

    /* Issue the connection request. */
    AddressResolverCallback             resolver_cb   = NULL;
    valkey_glide_credential_provider_t* provider      = NULL;
    uint8_t*                            request_bytes = NULL;
    size_t                              request_len   = 0;
    const ConnectionResponse*           conn_resp     = create_glide_cluster_client(
        &client_config, &resolver_cb, &provider, &request_bytes, &request_len);

    /* No response: building the request failed (an exception is pending) */
    if (!conn_resp) {
        if (!EG(exception)) {
            zend_throw_exception(
                get_valkey_glide_exception_ce(), "Failed to build the connection request", 0);
        }
        valkey_glide_cleanup_client_config(&client_config.base);
        if (persistent_key) {
            zend_string_release(persistent_key);
        }
        return FAILURE;
    }

    if (conn_resp->connection_error_message) {
        VALKEY_LOG_ERROR("cluster_construct", conn_resp->connection_error_message);
        /* A close() during connect (by the credential provider) decides the outcome */
        zend_throw_exception(get_valkey_glide_exception_ce(),
                             valkey_glide->closed_while_connecting
                                 ? VALKEY_GLIDE_CLOSED_WHILE_CONNECTING
                                 : conn_resp->connection_error_message,
                             0);
        valkey_glide_resolver_release(resolver_cb);
        free_connection_response((ConnectionResponse*) conn_resp);
        valkey_glide_cleanup_client_config(&client_config.base);
        if (persistent_key) {
            zend_string_release(persistent_key);
        }
        return FAILURE;
    } else if (valkey_glide_connect_cancelled(valkey_glide, conn_resp, resolver_cb, provider)) {
        efree(request_bytes);
        valkey_glide_cleanup_client_config(&client_config.base);
        if (persistent_key) {
            zend_string_release(persistent_key);
        }
        return FAILURE;
    } else {
        VALKEY_LOG_INFO("cluster_construct", "ValkeyGlide cluster client created successfully");
        valkey_glide->glide_client        = conn_resp->conn_ptr;
        valkey_glide->client_pid          = getpid();
        valkey_glide->resolver_cb         = resolver_cb;
        valkey_glide->credential_provider = provider;
        valkey_glide_client_cache_attach(valkey_glide, client_config.base.client_side_cache);
        if (persistent_key) {
            valkey_glide_persistent_store(valkey_glide,
                                          persistent_key,
                                          client_config.base.database_id,
                                          client_config.base.client_side_cache);
        }
        valkey_glide_prefix_track_client(valkey_glide->glide_client, valkey_glide);
        /* Kept so OPT_SLAVE_FAILOVER can recreate the client with a different read_from */
        if (valkey_glide->connection_request) {
            efree(valkey_glide->connection_request);
        }
        valkey_glide->connection_request     = request_bytes;
        valkey_glide->connection_request_len = request_len;
        valkey_glide->opt_slave_failover =
            valkey_glide_read_from_to_failover(client_config.base.read_from);
        valkey_glide->read_from_az =
            client_config.base.read_from >= VALKEY_GLIDE_READ_FROM_AZ_AFFINITY;
    }

    free_connection_response((ConnectionResponse*) conn_resp);

    /* Clean up temporary configuration structures */
    valkey_glide_cleanup_client_config(&client_config.base);
    return SUCCESS;
}

/* An element of a PHPRedis $auth as a string, as PHPRedis converts it: NULL for null or false
 * (no value), and an exception for an array or an object without __toString() */
static zend_string* phpredis_auth_value(zval* zv, bool* invalid) {
    ZVAL_DEREF(zv);
    if (Z_TYPE_P(zv) == IS_NULL || Z_TYPE_P(zv) == IS_FALSE) {
        return NULL;
    }
    if (Z_TYPE_P(zv) == IS_ARRAY) {
        *invalid = true;
        return NULL;
    }
    zend_string* str = zval_try_get_string(zv);
    if (!str) {
        *invalid = true;
    }
    return str;
}

/* Converts a PHPRedis $auth to a GLIDE credentials array in *out, as PHPRedis RedisCluster reads
 * it: a scalar is the password, and an array is [pass], [user, pass] or
 * ['user' => ..., 'pass' => ...], where a null or false user means none. As in PHPRedis, a false
 * $auth, or a null or false password with no user, means no credentials: *out is left undefined.
 * An array with GLIDE's own keys ('username', 'password', 'iamConfig') is copied unchanged.
 * Returns FAILURE, with an exception thrown, if $auth is none of these. */
static int phpredis_auth_to_credentials(zval* auth, zval* out) {
    zend_string* user    = NULL;
    zend_string* pass    = NULL;
    bool         invalid = false;

    if (Z_TYPE_P(auth) == IS_ARRAY) {
        HashTable* ht = Z_ARRVAL_P(auth);
        bool       glide_keys =
            zend_hash_str_exists(
                ht, VALKEY_GLIDE_AUTH_USERNAME, sizeof(VALKEY_GLIDE_AUTH_USERNAME) - 1) ||
            zend_hash_str_exists(
                ht, VALKEY_GLIDE_AUTH_PASSWORD, sizeof(VALKEY_GLIDE_AUTH_PASSWORD) - 1) ||
            zend_hash_str_exists(
                ht, VALKEY_GLIDE_AUTH_IAM_CONFIG, sizeof(VALKEY_GLIDE_AUTH_IAM_CONFIG) - 1);
        bool phpredis_keys = zend_hash_str_exists(ht, "user", sizeof("user") - 1) ||
                             zend_hash_str_exists(ht, "pass", sizeof("pass") - 1);
        if (glide_keys && !phpredis_keys) {
            ZVAL_COPY(out, auth);
            return SUCCESS;
        }

        uint32_t count = zend_hash_num_elements(ht);
        zval*    zuser = NULL;
        zval*    zpass = NULL;
        if (!glide_keys && count == 2) {
            zuser = zend_hash_index_find(ht, 0);
            if (!zuser) {
                zuser = zend_hash_str_find(ht, "user", sizeof("user") - 1);
            }
        }
        if (!glide_keys && (count == 1 || count == 2)) {
            zpass = zend_hash_index_find(ht, count - 1);
            if (!zpass) {
                zpass = zend_hash_str_find(ht, "pass", sizeof("pass") - 1);
            }
        }
        if (zpass && (count == 1 || zuser)) {
            pass = phpredis_auth_value(zpass, &invalid);
            if (zuser && !invalid) {
                user = phpredis_auth_value(zuser, &invalid);
            }
            if (!pass && !user && !invalid) {
                return SUCCESS;
            }
        }
        if (!pass || invalid) {
            if (pass) {
                zend_string_release(pass);
            }
            if (user) {
                zend_string_release(user);
            }
            if (!EG(exception)) {
                zend_throw_exception(get_valkey_glide_exception_ce(),
                                     "$auth must be a password, [password], [user, password] or "
                                     "['user' => ..., 'pass' => ...]",
                                     0);
            }
            return FAILURE;
        }
    } else {
        pass = phpredis_auth_value(auth, &invalid);
        if (!pass && !invalid) {
            return SUCCESS;
        }
        if (!pass) {
            if (!EG(exception)) {
                zend_throw_exception(
                    get_valkey_glide_exception_ce(), "$auth must be a string or an array", 0);
            }
            return FAILURE;
        }
    }

    array_init(out);
    if (user) {
        add_assoc_str(out, VALKEY_GLIDE_AUTH_USERNAME, user);
    }
    add_assoc_str(out, VALKEY_GLIDE_AUTH_PASSWORD, pass);
    return SUCCESS;
}

/* Parses the $periodic_checks constructor parameter into config. null or
 * PERIODIC_CHECK_ENABLED_DEFAULT_CONFIGS leaves the interval to the core (60 seconds),
 * PERIODIC_CHECK_DISABLED turns the checks off, and ['duration_in_sec' => int] sets the interval:
 * config->periodic_checks_manual then points to manual_storage, which must outlive config.
 * Returns FAILURE, with an exception thrown, on any other value. The interval must be positive
 * (0 made the core run topology checks back-to-back, see issue #344) and fit the uint32 the core
 * takes. */
int valkey_glide_cluster_parse_periodic_checks(
    HashTable*                                      interval_ht,
    zend_long                                       periodic_checks,
    zend_bool                                       periodic_checks_is_null,
    valkey_glide_cluster_client_configuration_t*    config,
    valkey_glide_periodic_checks_manual_interval_t* manual_storage) {
    const char* error_message = NULL;

    config->periodic_checks_status = VALKEY_GLIDE_PERIODIC_CHECKS_ENABLED_DEFAULT;
    config->periodic_checks_manual = NULL;

    if (interval_ht) {
        zval* duration =
            zend_hash_str_find(interval_ht, "duration_in_sec", strlen("duration_in_sec"));
        if (duration) {
            ZVAL_DEREF(duration);
        }
        if (!duration || zend_hash_num_elements(interval_ht) != 1 ||
            Z_TYPE_P(duration) != IS_LONG) {
            error_message =
                "periodic_checks interval must be ['duration_in_sec' => int], with no other keys.";
        } else if (Z_LVAL_P(duration) <= 0 || (uint64_t) Z_LVAL_P(duration) > UINT32_MAX) {
            error_message =
                "periodic_checks 'duration_in_sec' must be a positive integer no greater than "
                "4294967295; use ValkeyGlideCluster::PERIODIC_CHECK_DISABLED to turn periodic "
                "checks off.";
        } else {
            manual_storage->duration_in_sec = (uint32_t) Z_LVAL_P(duration);
            config->periodic_checks_manual  = manual_storage;
        }
    } else if (!periodic_checks_is_null) {
        if (periodic_checks == VALKEY_GLIDE_PERIODIC_CHECKS_ENABLED_DEFAULT ||
            periodic_checks == VALKEY_GLIDE_PERIODIC_CHECKS_DISABLED) {
            config->periodic_checks_status =
                (valkey_glide_periodic_checks_status_t) periodic_checks;
        } else {
            error_message =
                "periodic_checks must be "
                "ValkeyGlideCluster::PERIODIC_CHECK_ENABLED_DEFAULT_CONFIGS, "
                "ValkeyGlideCluster::PERIODIC_CHECK_DISABLED or ['duration_in_sec' => int].";
        }
    }

    if (error_message) {
        VALKEY_LOG_ERROR("cluster_construct", error_message);
        zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
        return FAILURE;
    }
    return SUCCESS;
}

/* Maps the PHPRedis RedisCluster-style constructor parameters onto params: $seeds are the
 * addresses, $timeout the connection timeout, $read_timeout the request timeout (both in seconds)
 * and $auth the credentials. A PHPRedis-style parameter conflicts with the GLIDE-style parameter
 * it maps to. *auth_storage receives a converted $auth, which params->credentials then points
 * to; the caller destroys it with zval_ptr_dtor() once the client is created. Returns FAILURE,
 * with an exception thrown, on a conflict or an invalid $timeout, $read_timeout or $auth. */
int valkey_glide_cluster_map_phpredis_params(valkey_glide_php_common_constructor_params_t* params,
                                             zval*                                         seeds,
                                             double                                        timeout,
                                             zend_bool timeout_is_null,
                                             double    read_timeout,
                                             zend_bool read_timeout_is_null,
                                             zval*     auth,
                                             zval*     auth_storage) {
    ZVAL_UNDEF(auth_storage);

    if (params->addresses != NULL) {
        zend_throw_exception(get_valkey_glide_exception_ce(),
                             "Cannot specify both PHPRedis-style and ValkeyGlide-style parameters",
                             0);
        return FAILURE;
    }
    /* A $read_timeout of 0 has no effect, so it doesn't conflict, as with $timeout below */
    if (!read_timeout_is_null && read_timeout > 0.0 && !params->request_timeout_is_null) {
        zend_throw_exception(get_valkey_glide_exception_ce(),
                             "Cannot specify both 'read_timeout' and 'request_timeout'",
                             0);
        return FAILURE;
    }
    if (!timeout_is_null && (timeout < 0.0 || !zend_finite(timeout) || timeout * 1000 > INT_MAX)) {
        zend_throw_exception(get_valkey_glide_exception_ce(),
                             "$timeout must be a number of seconds from 0 to 2147483",
                             0);
        return FAILURE;
    }
    if (!read_timeout_is_null &&
        (read_timeout < 0.0 || !zend_finite(read_timeout) || read_timeout * 1000 > INT_MAX)) {
        zend_throw_exception(get_valkey_glide_exception_ce(),
                             "$read_timeout must be a number of seconds from 0 to 2147483",
                             0);
        return FAILURE;
    }
    if (!timeout_is_null && timeout > 0.0 && params->advanced_config &&
        Z_TYPE_P(params->advanced_config) == IS_ARRAY &&
        zend_hash_str_exists(Z_ARRVAL_P(params->advanced_config),
                             VALKEY_GLIDE_CONNECTION_TIMEOUT,
                             sizeof(VALKEY_GLIDE_CONNECTION_TIMEOUT) - 1)) {
        zend_throw_exception(
            get_valkey_glide_exception_ce(),
            "Cannot specify both 'timeout' and advanced_config['connection_timeout']",
            0);
        return FAILURE;
    }
    if (auth != NULL && params->credentials != NULL) {
        zend_throw_exception(
            get_valkey_glide_exception_ce(), "Cannot specify both 'auth' and 'credentials'", 0);
        return FAILURE;
    }

    if (seeds != NULL) {
        params->addresses = seeds;
    }

    /* As in PHPRedis, a $timeout of 0 uses the default, though the defaults differ: 60 s in
     * PHPRedis, advanced_config['connection_timeout'] or 2 s here */
    if (!timeout_is_null && timeout > 0.0) {
        /* A timeout under 1 ms still sets one, rather than 0 */
        zend_long ms                       = (zend_long) (timeout * 1000);
        params->connection_timeout         = ms > 0 ? ms : 1;
        params->connection_timeout_is_null = 0;
    }

    /* A $read_timeout of 0 keeps the default request timeout, as a $request_timeout of 0 does */
    if (!read_timeout_is_null && read_timeout > 0.0) {
        /* A timeout under 1 ms still sets one, rather than 0 */
        zend_long ms                    = (zend_long) (read_timeout * 1000);
        params->request_timeout         = ms > 0 ? ms : 1;
        params->request_timeout_is_null = 0;
    }

    if (auth != NULL) {
        if (phpredis_auth_to_credentials(auth, auth_storage) == FAILURE) {
            return FAILURE;
        }
        if (!Z_ISUNDEF_P(auth_storage)) {
            params->credentials = auth_storage;
        }
    }

    /* read_from is left at PRIMARY, matching the PHPRedis FAILOVER_NONE default */
    return SUCCESS;
}

PHP_METHOD(ValkeyGlideCluster, __construct) {
    char*     name                       = NULL;
    size_t    name_len                   = 0;
    zval*     seeds                      = NULL;
    double    timeout                    = 0.0;
    zend_bool timeout_is_null            = 1;
    double    read_timeout               = 0.0;
    zend_bool read_timeout_is_null       = 1;
    zend_bool persistent                 = 0;
    zend_bool persistent_is_null         = 1;
    zval*     auth                       = NULL;
    zval*     phpredis_context           = NULL;
    zval*     addresses                  = NULL;
    zend_bool use_tls                    = 0;
    zend_bool use_tls_is_null            = 1;
    zval*     credentials                = NULL;
    zend_long read_from                  = 0;
    zend_bool read_from_is_null          = 1;
    zend_long request_timeout            = 0;
    zend_bool request_timeout_is_null    = 1;
    zval*     reconnect_strategy         = NULL;
    char*     client_name                = NULL;
    size_t    client_name_len            = 0;
    zend_long periodic_checks            = 0;
    zend_bool periodic_checks_is_null    = 1;
    char*     client_az                  = NULL;
    size_t    client_az_len              = 0;
    char*     lib_name                   = NULL;
    size_t    lib_name_len               = 0;
    char*     client_info_tag            = NULL;
    size_t    client_info_tag_len        = 0;
    zval*     advanced_config            = NULL;
    zend_bool lazy_connect               = 0;
    zend_bool lazy_connect_is_null       = 1;
    zend_bool search_coordinator         = 0;
    zend_bool search_coordinator_is_null = 1;
    zend_long database_id                = 0;
    zend_bool database_id_is_null        = 1;
    zval*     compression                = NULL;
    zval*     client_side_cache          = NULL;
    zval*     address_resolver           = NULL;
    zval*     circuit_breaker            = NULL;
    /* An array sets the interval, an int is a PERIODIC_CHECK_* constant */
    HashTable* periodic_checks_ht = NULL;

    zend_long recovery_requests_queue_size         = 0;
    zend_bool recovery_requests_queue_size_is_null = 1;

    valkey_glide_php_common_constructor_params_t common_params;
    valkey_glide_init_common_constructor_params(&common_params);
    valkey_glide_object* valkey_glide;

    ZEND_PARSE_PARAMETERS_START(0, 27)
    Z_PARAM_OPTIONAL
    Z_PARAM_STRING_OR_NULL(name, name_len)
    Z_PARAM_ARRAY_OR_NULL(seeds)
    Z_PARAM_DOUBLE_OR_NULL(timeout, timeout_is_null)
    Z_PARAM_DOUBLE_OR_NULL(read_timeout, read_timeout_is_null)
    Z_PARAM_BOOL_OR_NULL(persistent, persistent_is_null)
    Z_PARAM_ZVAL_OR_NULL(auth)
    Z_PARAM_ZVAL_OR_NULL(phpredis_context)
    Z_PARAM_ARRAY_OR_NULL(addresses)
    Z_PARAM_BOOL_OR_NULL(use_tls, use_tls_is_null)
    Z_PARAM_ARRAY_OR_NULL(credentials)
    Z_PARAM_LONG_OR_NULL(read_from, read_from_is_null)
    Z_PARAM_LONG_OR_NULL(request_timeout, request_timeout_is_null)
    Z_PARAM_ARRAY_OR_NULL(reconnect_strategy)
    Z_PARAM_STRING_OR_NULL(client_name, client_name_len)
    Z_PARAM_ARRAY_HT_OR_LONG_OR_NULL(periodic_checks_ht, periodic_checks, periodic_checks_is_null)
    Z_PARAM_STRING_OR_NULL(client_az, client_az_len)
    Z_PARAM_ARRAY_OR_NULL(advanced_config)
    Z_PARAM_BOOL_OR_NULL(lazy_connect, lazy_connect_is_null)
    Z_PARAM_LONG_OR_NULL(database_id, database_id_is_null)
    Z_PARAM_ARRAY_OR_NULL(compression)
    Z_PARAM_ARRAY_OR_NULL(client_side_cache)
    Z_PARAM_ZVAL_OR_NULL(address_resolver)
    Z_PARAM_ARRAY_OR_NULL(circuit_breaker)
    Z_PARAM_STRING_OR_NULL(lib_name, lib_name_len)
    Z_PARAM_STRING_OR_NULL(client_info_tag, client_info_tag_len)
    Z_PARAM_BOOL_OR_NULL(search_coordinator, search_coordinator_is_null)
    Z_PARAM_LONG_OR_NULL(recovery_requests_queue_size, recovery_requests_queue_size_is_null)
    ZEND_PARSE_PARAMETERS_END_EX(RETURN_THROWS());

    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis());

    /* Check if PHPRedis-style parameters are used */
    /* $persistent is not PHPRedis-specific: it also applies to GLIDE-style addresses */
    zend_bool using_phpredis_style = (name != NULL || seeds != NULL || !timeout_is_null ||
                                      !read_timeout_is_null || auth != NULL);

    /* Handle context (shared between PHPRedis and ValkeyGlide) */
    if (phpredis_context != NULL) {
        common_params.context = phpredis_context;
    }

    {
        const char* metadata_error = client_metadata_validation_error(
            lib_name, lib_name_len, client_info_tag, client_info_tag_len);
        if (metadata_error != NULL) {
            zend_throw_exception(get_valkey_glide_exception_ce(), metadata_error, 0);
            return;
        }
    }

    /* Populate common_params */
    common_params.addresses                  = addresses;
    common_params.use_tls                    = use_tls;
    common_params.credentials                = credentials;
    common_params.read_from                  = read_from;
    common_params.request_timeout            = request_timeout;
    common_params.request_timeout_is_null    = request_timeout_is_null;
    common_params.reconnect_strategy         = reconnect_strategy;
    common_params.client_name                = client_name;
    common_params.client_name_len            = client_name_len;
    common_params.client_az                  = client_az;
    common_params.client_az_len              = client_az_len;
    common_params.lib_name                   = lib_name;
    common_params.lib_name_len               = lib_name_len;
    common_params.client_info_tag            = client_info_tag;
    common_params.client_info_tag_len        = client_info_tag_len;
    common_params.advanced_config            = advanced_config;
    common_params.lazy_connect               = lazy_connect;
    common_params.lazy_connect_is_null       = lazy_connect_is_null;
    common_params.search_coordinator         = search_coordinator;
    common_params.search_coordinator_is_null = search_coordinator_is_null;
    common_params.database_id                = database_id;
    common_params.database_id_is_null        = database_id_is_null;
    common_params.compression                = compression;
    common_params.client_side_cache          = client_side_cache;
    common_params.address_resolver           = address_resolver;
    common_params.circuit_breaker            = circuit_breaker;

    common_params.recovery_requests_queue_size         = recovery_requests_queue_size;
    common_params.recovery_requests_queue_size_is_null = recovery_requests_queue_size_is_null;

    /* Map PHPRedis parameters to ValkeyGlide parameters */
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

    if (valkey_glide_connect_busy(valkey_glide, "ValkeyGlideCluster")) {
        zval_ptr_dtor(&auth_storage);
        return;
    }
    /* Call helper function to create cluster connection */
    valkey_glide->connecting              = true;
    valkey_glide->closed_while_connecting = false;
    valkey_glide_cluster_create_connection(valkey_glide,
                                           common_params,
                                           periodic_checks_ht,
                                           periodic_checks,
                                           periodic_checks_is_null,
                                           !persistent_is_null && persistent);
    valkey_glide->connecting = false;
    zval_ptr_dtor(&auth_storage);
}

static zend_function_entry valkey_glide_cluster_methods[] = {
    PHP_ME(ValkeyGlideCluster, __construct, NULL, ZEND_ACC_PUBLIC | ZEND_ACC_CTOR) PHP_FE_END};
/*
 * ValkeyGlideCluster method implementation
 */

/* {{{ proto bool ValkeyGlideCluster::close() */
PHP_METHOD(ValkeyGlideCluster, close) {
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

    /* Only OPT_SLAVE_FAILOVER reads the saved request, and not once closed; it may hold a
     * password, so do not keep it until the object is destroyed */
    if (valkey_glide->connection_request) {
        efree(valkey_glide->connection_request);
        valkey_glide->connection_request = NULL;
    }
    valkey_glide->connection_request_len = 0;

    /* The watch and raw subscription ended with the connection; a client constructed again on
     * this object must not inherit their OPT_SLAVE_FAILOVER refusal */
    valkey_glide->is_watching    = false;
    valkey_glide->raw_subscribed = false;

    valkey_glide->closing = closing;
    RETURN_TRUE;
}

/* {{{ proto array ValkeyGlideCluster::getStatistics() */
GET_STATISTICS_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::get(string key) */
GET_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::getdel(string key) */
GETDEL_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::set(string key, string value) */
SET_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* Generic handler for MGET/MSET/MSETNX */

/* {{{ proto array ValkeyGlideCluster::del(string key1, string key2, ... keyN) */
DEL_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto array ValkeyGlideCluster::unlink(string key1, string key2, ... keyN) */
UNLINK_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto array ValkeyGlideCluster::mget(array keys) */
MGET_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto bool ValkeyGlideCluster::mset(array keyvalues) */
MSET_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto array ValkeyGlideCluster::msetnx(array keyvalues) */
MSETNX_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

GETEX_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto bool ValkeyGlideCluster::setex(string key, string value, int expiry) */
SETEX_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::psetex(string key, string value, int expiry) */
PSETEX_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::setnx(string key, string value) */
SETNX_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::getSet(string key, string value) */
GETSET_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto int ValkeyGlideCluster::exists(string $key, string ...$more_keys) */
EXISTS_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto int ValkeyGlideCluster::touch(string $key, string ...$more_keys) */
TOUCH_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto int ValkeyGlideCluster::type(string key) */
TYPE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::pop(string key, [int count = 0]) */
LPOP_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

LPOS_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto string ValkeyGlideCluster::rpop(string key, [int count = 0]) */
RPOP_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::lset(string key, long index, string val) */
LSET_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::spop(string key) */
SPOP_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string|array ValkeyGlideCluster::srandmember(string key, [long count]) */
SRANDMEMBER_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto string ValkeyGlideCluster::strlen(string key) */
STRLEN_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto long ValkeyGlideCluster::lpush(string key, string val1, ... valN) */
LPUSH_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::rpush(string key, string val1, ... valN) */
RPUSH_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::blpop(string key1, ... keyN, long timeout) */
BLPOP_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto array ValkeyGlideCluster::brpop(string key1, ... keyN, long timeout */
BRPOP_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::rpushx(string key, mixed value) */
RPUSHX_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::lpushx(string key, mixed value) */
LPUSHX_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::linsert(string k,string pos,mix pvt,mix val) */
LINSERT_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::lindex(string key, long index) */
LINDEX_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::lrem(string key, long count, string val) */
LREM_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */


LMOVE_METHOD_IMPL(ValkeyGlideCluster)

BLMOVE_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto long ValkeyGlideCluster::llen(string key)  */
LLEN_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::scard(string key) */
SCARD_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::smembers(string key) */
SMEMBERS_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::sismember(string key) */
SISMEMBER_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool|null ValkeyGlideCluster::sIsMemberIfExists(string key, string member) */
SISMEMBER_IF_EXISTS_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::smismember(string key, string member0, ...memberN) */
SMISMEMBER_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::sadd(string key, string val1, ...) */
SADD_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */


/* {{{ proto long ValkeyGlideCluster::srem(string key, string val1 [, ...]) */
SREM_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::sunion(string key1, ... keyN) */
SUNION_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::sunionstore(string dst, string k1, ... kN) */
SUNIONSTORE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ ptoto array ValkeyGlideCluster::sinter(string k1, ... kN) */
SINTER_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto ValkeyGlideCluster::sintercard(array $keys, int $count = -1) */
SINTERCARD_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* }}} */

/* {{{ ptoto long ValkeyGlideCluster::sinterstore(string dst, string k1, ... kN) */
SINTERSTORE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::sdiff(string k1, ... kN) */
SDIFF_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::sdiffstore(string dst, string k1, ... kN) */
SDIFFSTORE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::smove(string src, string dst, string mem) */
SMOVE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::persist(string key) */
PERSIST_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::ttl(string key) */
TTL_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::pttl(string key) */
PTTL_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::zcard(string key) */
ZCARD_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto double ValkeyGlideCluster::zscore(string key) */
ZSCORE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

ZMSCORE_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto long ValkeyGlideCluster::zadd(string key,double score,string mem, ...) */
ZADD_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto double ValkeyGlideCluster::zincrby(string key, double by, string mem) */
ZINCRBY_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlideCluster::zremrangebyscore(string k, string s, string e) */
ZREMRANGEBYSCORE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlideCluster::zcount(string key, string s, string e) */
ZCOUNT_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::zrank(string key, mixed member) */
ZRANK_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::zrevrank(string key, mixed member) */
ZREVRANK_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::hlen(string key) */
HLEN_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::hkeys(string key) */
HKEYS_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::hvals(string key) */
HVALS_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto int ValkeyGlideCluster::hSetEx(string key, array fields, ?array expiry = null) */
HSETEX_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto int ValkeyGlideCluster::hPSetEx(string key, int milliseconds, ...) (deprecated)
 * TODO(#491): remove hPSetEx */
HPSETEX_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::hExpire(string key, long time_value, string time_unit, string
 * field, ...) */
HEXPIRE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::hExpireAt(string key, long timestamp, string field, ...) */
HEXPIREAT_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::hPExpire(string key, long milliseconds, string field, ...) */
HPEXPIRE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::hPExpireAt(string key, long timestamp_ms, string field, ...)
 */
HPEXPIREAT_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::hTtl(string key, string field, ...) */
HTTL_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::hPTtl(string key, string field, ...) */
HPTTL_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::hExpireTime(string key, string field, ...) */
HEXPIRETIME_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::hPExpireTime(string key, string field, ...) */
HPEXPIRETIME_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::hPersist(string key, string field, ...) */
HPERSIST_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::hGetEx(string key, string field, long seconds, ...) */
HGETEX_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::hGetDel(string key, array fields) */
HGETDEL_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::hget(string key, string mem) */
HGET_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::hset(string key, string mem, string val) */
HSET_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::hsetnx(string key, string mem, string val) */
HSETNX_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::hgetall(string key) */
HGETALL_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::hexists(string key, string member) */
HEXISTS_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::hincr(string key, string mem, long val) */
HINCRBY_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto double ValkeyGlideCluster::hincrbyfloat(string k, string m, double v) */
HINCRBYFLOAT_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::hmset(string key, array key_vals) */
HMSET_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::hrandfield(string key, [array $options]) */
HRANDFIELD_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::hdel(string key, string mem1, ... memN) */
HDEL_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::hmget(string key, array members) */
HMGET_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::hstrlen(string key, string field) */
HSTRLEN_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::dump(string key) */
DUMP_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto long ValkeyGlideCluster::incr(string key) */
INCR_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::incrby(string key, long byval) */
INCRBY_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::decr(string key) */
DECR_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::decrby(string key, long byval) */
DECRBY_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto double ValkeyGlideCluster::incrbyfloat(string key, double val) */
INCRBYFLOAT_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::expire(string key, long sec) */
EXPIRE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::expireat(string key, long ts) */
EXPIREAT_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto bool ValkeyGlideCluster::pexpire(string key, long ms) */
PEXPIRE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::pexpireAt(string key, long milliseconds_timestamp [, string
 * mode]) */
PEXPIREAT_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ ValkeyGlide::expiretime(string $key): int */
EXPIRETIME_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ ValkeyGlide::pexpiretime(string $key): int */
PEXPIRETIME_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto long ValkeyGlideCluster::append(string key, string val) */
APPEND_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::delIfEq(string key, string value) */
DELIFEQ_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto int ValkeyGlideCluster::delex(string key, ?array options = null) */
DELEX_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::getbit(string key, long val) */
GETBIT_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::setbit(string key, long offset, bool onoff) */
SETBIT_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto long ValkeyGlideCluster::bitop(string op,string key,[string key2,...]) */
BITOP_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::bitcount(string key, [int start, int end]) */
BITCOUNT_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::bitpos(string key, int bit, [int s, int end]) */
BITPOS_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::getrange(string key, long start, long end) */
GETRANGE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ prot ValkeyGlideCluster::lcs(string $key1, string $key2, ?array $options = NULL): mixed; */
LCS_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto ValkeyGlide|array|false ValkeyGlide::lmpop(array $keys, string $from, int $count = 1)
 */
LMPOP_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlide|array|false ValkeyGlide::blmpop(double $timeout, array $keys, string $from,
 * int $count = 1) */
BLMPOP_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlide|array|false ValkeyGlide::zmpop(array $keys, string $from, int $count = 1)
 */
ZMPOP_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlide|array|false ValkeyGlide::bzmpop(double $timeout, array $keys, string $from,
 * int $count = 1) */
BZMPOP_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::ltrim(string key, long start, long end) */
LTRIM_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::lrange(string key, long start, long end) */
LRANGE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::zremrangebyrank(string k, long s, long e) */
ZREMRANGEBYRANK_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::rename(string key1, string key2) */
RENAME_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::renamenx(string key1, string key2) */
RENAMENX_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::pfcount(string key) */
PFCOUNT_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::pfadd(string key, array vals) */
PFADD_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::pfmerge(string key, array keys) */
PFMERGE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto boolean ValkeyGlideCluster::restore(string key, long ttl, string val) */
RESTORE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::setrange(string key, long offset, string val) */
SETRANGE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto
 *     array ValkeyGlideCluster::zrange(string k, long s, long e, bool score = 0) */
ZRANGE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto
 *     array ValkeyGlideCluster::zrange(string $dstkey, string $srckey, long s, long e, array|bool
 * $options = false) */
ZRANGESTORE_METHOD_IMPL(ValkeyGlideCluster)


/* {{{ proto array
 *     ValkeyGlideCluster::zrangebyscore(string k, long s, long e, array opts) */
ZRANGEBYSCORE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlideCluster::zunionstore(string dst, array keys, [array weights,
 *                                     string agg]) */
ZUNIONSTORE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

ZDIFF_METHOD_IMPL(ValkeyGlideCluster)

ZDIFFSTORE_METHOD_IMPL(ValkeyGlideCluster)

ZINTER_METHOD_IMPL(ValkeyGlideCluster)

ZUNION_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto array ValkeyGlideCluster::zrandmember(string key, array options) */
ZRANDMEMBER_METHOD_IMPL(ValkeyGlideCluster)

/* }}} */
/* {{{ proto ValkeyGlideCluster::zinterstore(string dst, array keys, [array weights,
 *                                     string agg]) */
ZINTERSTORE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlideCluster::zintercard(array $keys, int $count = -1) */
ZINTERCARD_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlideCluster::zrem(string key, string val1, ... valN) */
ZREM_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array
 *     ValkeyGlideCluster::zrevrangebyscore(string k, long s, long e, array opts) */
ZREVRANGEBYSCORE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::zrangebylex(string key, string min, string max,
 *                                           [offset, count]) */
ZRANGEBYLEX_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */


/* {{{ proto long ValkeyGlideCluster::zlexcount(string key, string min, string max) */
ZLEXCOUNT_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::zremrangebylex(string key, string min, string max) */
ZREMRANGEBYLEX_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::zpopmax(string key) */
ZPOPMAX_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::zpopmin(string key) */
ZPOPMIN_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::bzPopMin(Array keys [, timeout]) }}} */
BZPOPMAX_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto array ValkeyGlideCluster::bzPopMax(Array keys [, timeout]) }}} */
BZPOPMIN_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto ValkeyGlideCluster::sort(string key, array options) */
SORT_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto ValkeyGlideCluster::sort_ro(string key, array options) */
SORT_RO_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto ValkeyGlideCluster::object(string subcmd, string key) */
OBJECT_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto null ValkeyGlideCluster::subscribe(array chans, callable cb) */
PHP_METHOD(ValkeyGlideCluster, subscribe) {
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
/* }}} */

/* {{{ proto null ValkeyGlideCluster::psubscribe(array pats, callable cb) */
PHP_METHOD(ValkeyGlideCluster, psubscribe) {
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
/* }}} */

/* {{{ proto array ValkeyGlideCluster::unsubscribe(array chans) */
PHP_METHOD(ValkeyGlideCluster, unsubscribe) {
    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis());
    if (!valkey_glide->glide_client) {
        zend_throw_exception(get_valkey_glide_exception_ce(), "Client not connected", 0);
        RETURN_FALSE;
    }
    valkey_glide_unsubscribe_impl(INTERNAL_FUNCTION_PARAM_PASSTHRU, valkey_glide->glide_client);
}
/* }}} */

/* {{{ proto array ValkeyGlideCluster::punsubscribe(array pats) */
PHP_METHOD(ValkeyGlideCluster, punsubscribe) {
    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis());
    if (!valkey_glide->glide_client) {
        zend_throw_exception(get_valkey_glide_exception_ce(), "Client not connected", 0);
        RETURN_FALSE;
    }
    valkey_glide_punsubscribe_impl(INTERNAL_FUNCTION_PARAM_PASSTHRU, valkey_glide->glide_client);
}
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::ssubscribe(array chans, callable cb) */
PHP_METHOD(ValkeyGlideCluster, ssubscribe) {
    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis());
    if (!valkey_glide->glide_client) {
        zend_throw_exception(get_valkey_glide_exception_ce(), "Client not connected", 0);
        RETURN_FALSE;
    }
    /* Subscriptions are connection state: do not hand the client to a later request */
    valkey_glide_mark_connection_state_changed(valkey_glide);
    valkey_glide_ssubscribe_impl(INTERNAL_FUNCTION_PARAM_PASSTHRU, valkey_glide->glide_client);
}
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::sunsubscribe([array chans]) */
PHP_METHOD(ValkeyGlideCluster, sunsubscribe) {
    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis());
    if (!valkey_glide->glide_client) {
        zend_throw_exception(get_valkey_glide_exception_ce(), "Client not connected", 0);
        RETURN_FALSE;
    }
    valkey_glide_sunsubscribe_impl(INTERNAL_FUNCTION_PARAM_PASSTHRU, valkey_glide->glide_client);
}
/* }}} */

/* Commands that do not interact with ValkeyGlide, but just report stuff about
 * various options, etc */

/*
 * Transaction handling
 */

/* {{{ proto bool ValkeyGlideCluster::multi() */
MULTI_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto bool ValkeyGlideCluster::pipeline() */
PIPELINE_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto bool ValkeyGlideCluster::watch() */
WATCH_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto bool ValkeyGlideCluster::unwatch() */
UNWATCH_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto array ValkeyGlideCluster::exec() */
EXEC_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto bool ValkeyGlideCluster::discard() */
DISCARD_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto ValkeyGlideCluster::scan(string master, long it [, string pat, long cnt]) */
SCAN_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlideCluster::sscan(string key, long it [string pat, long cnt]) */
SSCAN_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlideCluster::zscan(string key, long it [string pat, long cnt]) */
ZSCAN_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlideCluster::hscan(string key, long it [string pat, long cnt]) */
HSCAN_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlideCluster::flushdb(string key, [bool async])
 *     proto ValkeyGlideCluster::flushdb(array host_port, [bool async]) */
FLUSHDB_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlideCluster::flushall(string key, [bool async])
 *     proto ValkeyGlideCluster::flushall(array host_port, [bool async]) */
FLUSHALL_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlideCluster::bgSave(mixed route, [string mode]) */
BGSAVE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlideCluster::bgRewriteAof(mixed route) */
BGREWRITEAOF_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlideCluster::migrate(string host, int port, string key, int dstdb, int
 * timeout
 * [, bool copy, bool replace, mixed credentials]) */
MIGRATE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlideCluster::clientPause(int timeout [, string mode]) */
CLIENT_PAUSE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlideCluster::clientUnpause() */
CLIENT_UNPAUSE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::clientTrackingInfo([mixed route]) */
CLIENT_TRACKING_INFO_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::memoryDoctor() */
MEMORY_DOCTOR_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::memoryMallocStats() */
MEMORY_MALLOC_STATS_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::memoryPurge() */
MEMORY_PURGE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::memoryStats() */
MEMORY_STATS_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::latencyHistory(string event) */
LATENCY_HISTORY_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::latencyLatest() */
LATENCY_LATEST_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto int ValkeyGlideCluster::latencyReset(string ...events) */
LATENCY_RESET_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto int ValkeyGlideCluster::latencyResetWithRoute(mixed route, string ...events) */
LATENCY_RESET_WITH_ROUTE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlideCluster::reset() */
RESET_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlideCluster::save(mixed route) */
SAVE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto ValkeyGlideCluster::dbsize(string key)
 *     proto ValkeyGlideCluster::dbsize(array host_port) */
DBSIZE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::info(string key, [string $arg])
 *     proto array ValkeyGlideCluster::info(array host_port, [string $arg]) */
INFO_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::client('list')
 *     proto bool ValkeyGlideCluster::client('kill', $ipport)
 *     proto bool ValkeyGlideCluster::client('setname', $name)
 *     proto string ValkeyGlideCluster::client('getname')
 */
CLIENT_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::config(string key, ...)
 *     proto mixed ValkeyGlideCluster::config(array host_port, ...) */
CONFIG_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

PHP_METHOD(ValkeyGlideCluster, publish) {
    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis());
    if (!valkey_glide->glide_client) {
        zend_throw_exception(get_valkey_glide_exception_ce(), "Client not connected", 0);
        RETURN_FALSE;
    }
    valkey_glide_publish_impl(INTERNAL_FUNCTION_PARAM_PASSTHRU, valkey_glide->glide_client);
}

/* {{{ proto int ValkeyGlideCluster::spublish(string channel, string message) */
PHP_METHOD(ValkeyGlideCluster, spublish) {
    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis());
    if (!valkey_glide->glide_client) {
        zend_throw_exception(get_valkey_glide_exception_ce(), "Client not connected", 0);
        RETURN_FALSE;
    }
    valkey_glide_spublish_impl(INTERNAL_FUNCTION_PARAM_PASSTHRU, valkey_glide->glide_client);
}
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::pubsub(string key, ...)
 *     proto mixed ValkeyGlideCluster::pubsub(array host_port, ...) */
PHP_METHOD(ValkeyGlideCluster, pubsub) {
    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis());
    if (!valkey_glide->glide_client) {
        zend_throw_exception(get_valkey_glide_exception_ce(), "Client not connected", 0);
        RETURN_FALSE;
    }
    valkey_glide_pubsub_impl(INTERNAL_FUNCTION_PARAM_PASSTHRU, valkey_glide->glide_client);
}
/* }}} */

/* {{{ proto array ValkeyGlideCluster::geohash(string key, string mem1, [string mem2...]) */
GEOHASH_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto int ValkeyGlideCluster::geoadd(string key, float long float lat string mem, ...) */
GEOADD_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto array ValkeyGlideCluster::geopos(string key, string mem1, [string mem2...]) */
GEOPOS_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto array ValkeyGlideCluster::geodist(string key, string mem1, string mem2 [string unit])
 */
GEODIST_METHOD_IMPL(ValkeyGlideCluster)


GEOSEARCH_METHOD_IMPL(ValkeyGlideCluster)

GEOSEARCHSTORE_METHOD_IMPL(ValkeyGlideCluster)


/* {{{ proto array ValkeyGlideCluster::time(string key)
 *     proto array ValkeyGlideCluster::time(array host_port) */
TIME_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string|array ValkeyGlideCluster::lolwut([int $version, array $parameters, mixed
 * $route]) */
LOLWUT_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto int|array ValkeyGlideCluster::lastSave([mixed $route]) */
LASTSAVE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::randomkey(string key)
 *     proto string ValkeyGlideCluster::randomkey(array host_port) */
RANDOMKEY_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::ping(string key| string msg)
 *     proto bool ValkeyGlideCluster::ping(array host_port| string msg) */
PING_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto long ValkeyGlideCluster::xack(string key, string group, array ids) }}} */
XACK_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto string ValkeyGlideCluster::xadd(string key, string id, array field_values) }}} */
XADD_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto array ValkeyGlideCluster::xclaim(string key, string group, string consumer,
 *                                      long min_idle_time, array ids, array options) */
XCLAIM_METHOD_IMPL(ValkeyGlideCluster)

XAUTOCLAIM_METHOD_IMPL(ValkeyGlideCluster)

XDEL_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto variant ValkeyGlideCluster::xgroup(string op, [string key, string arg1, string arg2])
 * }}} */
XGROUP_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto variant ValkeyGlideCluster::xinfo(string op, [string arg1, string arg2]); */
XINFO_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto string ValkeyGlideCluster::xlen(string key) }}} */
XLEN_METHOD_IMPL(ValkeyGlideCluster)

XPENDING_METHOD_IMPL(ValkeyGlideCluster)

XRANGE_METHOD_IMPL(ValkeyGlideCluster)

XREVRANGE_METHOD_IMPL(ValkeyGlideCluster)

XREAD_METHOD_IMPL(ValkeyGlideCluster)

XREADGROUP_METHOD_IMPL(ValkeyGlideCluster)

XTRIM_METHOD_IMPL(ValkeyGlideCluster)

/* {{{ proto string ValkeyGlideCluster::echo(string key, string msg)
 *     proto string ValkeyGlideCluster::echo(array host_port, string msg) */
ECHO_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster:: command(string $key, string $cmd, [ $argv1 .. $argvN])
 *     proto mixed ValkeyGlideCluster::rawcommand(array $host_port, string $cmd, [ $argv1 ..
 * $argvN]) */
RAWCOMMAND_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto boolean ValkeyGlideCluster::select(int dbindex) */
SELECT_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto boolean ValkeyGlideCluster::move(string key, int dbindex) */
MOVE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */


/* {{{ proto string ValkeyGlideCluster::updateConnectionPassword(string $password, bool
 * $immediateAuth = false)
 */
UPDATE_CONNECTION_PASSWORD_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::clearConnectionPassword(bool $immediateAuth = false)
 */
CLEAR_CONNECTION_PASSWORD_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::refreshIamToken()
 */
REFRESH_IAM_TOKEN_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto float ValkeyGlideCluster::getCacheHitRate() */
GET_CACHE_HIT_RATE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto float ValkeyGlideCluster::getCacheMissRate() */
GET_CACHE_MISS_RATE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto int ValkeyGlideCluster::getCacheEntryCount() */
GET_CACHE_ENTRY_COUNT_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto int ValkeyGlideCluster::getCacheEvictions() */
GET_CACHE_EVICTIONS_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto int ValkeyGlideCluster::getCacheExpirations() */
GET_CACHE_EXPIRATIONS_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto int ValkeyGlideCluster::getCacheTotalLookups() */
GET_CACHE_TOTAL_LOOKUPS_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

COPY_METHOD_IMPL(ValkeyGlideCluster)

/* Script commands */

/* {{{ proto array ValkeyGlideCluster::scriptExists(array sha1s) */
SCRIPT_EXISTS_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::scriptKill() */
SCRIPT_KILL_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::scriptShow(string sha1) */
SCRIPT_SHOW_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::scriptFlush([string mode]) */
SCRIPT_FLUSH_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::script(mixed route, mixed ...$args) */
SCRIPT_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::fcall(string fn, [array keys], [array args]) */
FCALL_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::fcall_ro(string fn, [array keys], [array args]) */
FCALL_RO_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::eval(string script, [array args], [int num_keys]) */
EVAL_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::evalsha(string sha1, [array args], [int num_keys]) */
EVALSHA_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::eval_ro(string script, [array args], [int num_keys]) */
EVAL_RO_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::evalsha_ro(string sha1, [array args], [int num_keys]) */
EVALSHA_RO_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */
/* }}} */

/* Function Commands */
/* {{{ proto string ValkeyGlideCluster::functionLoad(string code, [bool replace]) */
PHP_METHOD(ValkeyGlideCluster, functionLoad) {
    execute_function_load_command(
        getThis(), ZEND_NUM_ARGS(), return_value, get_valkey_glide_cluster_ce());
}
/* }}} */

/* {{{ proto array ValkeyGlideCluster::functionList([string library_name]) */
PHP_METHOD(ValkeyGlideCluster, functionList) {
    execute_function_list_command(
        getThis(), ZEND_NUM_ARGS(), return_value, get_valkey_glide_cluster_ce());
}
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::functionFlush() */
PHP_METHOD(ValkeyGlideCluster, functionFlush) {
    execute_function_flush_command(
        getThis(), ZEND_NUM_ARGS(), return_value, get_valkey_glide_cluster_ce());
}
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::functionDelete(string library_name) */
PHP_METHOD(ValkeyGlideCluster, functionDelete) {
    execute_function_delete_command(
        getThis(), ZEND_NUM_ARGS(), return_value, get_valkey_glide_cluster_ce());
}
/* }}} */

/* {{{ proto string ValkeyGlideCluster::functionDump() */
PHP_METHOD(ValkeyGlideCluster, functionDump) {
    execute_function_dump_command(
        getThis(), ZEND_NUM_ARGS(), return_value, get_valkey_glide_cluster_ce());
}
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::functionRestore(string payload) */
PHP_METHOD(ValkeyGlideCluster, functionRestore) {
    execute_function_restore_command(
        getThis(), ZEND_NUM_ARGS(), return_value, get_valkey_glide_cluster_ce());
}
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::functionKill() */
PHP_METHOD(ValkeyGlideCluster, functionKill) {
    execute_function_kill_command(
        getThis(), ZEND_NUM_ARGS(), return_value, get_valkey_glide_cluster_ce());
}
/* }}} */

/* {{{ proto array ValkeyGlideCluster::functionStats() */
PHP_METHOD(ValkeyGlideCluster, functionStats) {
    execute_function_stats_command(
        getThis(), ZEND_NUM_ARGS(), return_value, get_valkey_glide_cluster_ce());
}
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::function(string operation, ...$args) */
PHP_METHOD(ValkeyGlideCluster, function) {
    execute_function_command(
        getThis(), ZEND_NUM_ARGS(), return_value, get_valkey_glide_cluster_ce());
}
/* {{{ proto bool ValkeyGlideCluster::setOption(int option, mixed value) */
SETOPTION_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::getOption(int option) */
GETOPTION_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::_prefix(string key) */
PREFIX_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::_serialize(mixed value), mixed
 * ValkeyGlideCluster::_unserialize(string value), string ValkeyGlideCluster::_pack(mixed value),
 * mixed ValkeyGlideCluster::_unpack(string value) */
SERIALIZATION_METHODS_IMPL(ValkeyGlideCluster)
/* }}} */

/* A primary's address, split from the core's "host:port" */
typedef struct {
    const char* host;
    size_t      host_len;
    zend_long   port;
} node_address_t;

/* Split the core's "host:port" (string_value is not NUL-terminated, so stay within len). The port
 * follows the last ':', so an IPv6 host keeps its colons, and a bracketed IPv6 host loses its
 * brackets, as PHPRedis lists it. Returns 0 for an address without a host or a port in 1..65535 */
static int parse_node_address(const char* address, size_t len, node_address_t* node) {
    const char* colon = address ? zend_memrchr(address, ':', len) : NULL;
    if (!colon || colon == address) {
        return 0;
    }
    const char* digits  = colon + 1;
    size_t      ndigits = len - (size_t) (digits - address);
    if (ndigits == 0 || ndigits > 5) {
        return 0;
    }
    zend_long port = 0;
    for (size_t i = 0; i < ndigits; i++) {
        if (digits[i] < '0' || digits[i] > '9') {
            return 0;
        }
        port = port * 10 + (digits[i] - '0');
    }
    if (port < 1 || port > 65535) {
        return 0;
    }

    size_t host_len = (size_t) (colon - address);
    if (host_len > 2 && address[0] == '[' && address[host_len - 1] == ']') {
        address++;
        host_len -= 2;
    }
    node->host     = address;
    node->host_len = host_len;
    node->port     = port;
    return 1;
}

/* Order node addresses by host, then by port */
static int compare_node_addresses(const void* a, const void* b) {
    const node_address_t* left  = a;
    const node_address_t* right = b;
    int cmp = memcmp(left->host, right->host, MIN(left->host_len, right->host_len));
    if (cmp == 0) {
        cmp = (left->host_len > right->host_len) - (left->host_len < right->host_len);
    }
    return cmp != 0 ? cmp : (left->port > right->port) - (left->port < right->port);
}

/* {{{ proto array|false ValkeyGlideCluster::_masters()
 * The primaries as [host, port] pairs, as in PHPRedis. The core keys a reply from all primaries by
 * the address it routes to, so the pairs work as [host, port] routes. */
PHP_METHOD(ValkeyGlideCluster, _masters) {
    ZEND_PARSE_PARAMETERS_NONE();

    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis());
    if (!valkey_glide || !valkey_glide->glide_client) {
        RETURN_FALSE;
    }

    /* As execute_core_command() does for other commands */
    if (is_client_in_subscribe_mode((uintptr_t) valkey_glide->glide_client)) {
        zend_throw_exception(get_valkey_glide_exception_ce(),
                             "Client is in subscribe mode. Only unsubscribe commands are allowed.",
                             0);
        RETURN_THROWS();
    }

    /* TIME has no response policy, so the core returns one reply per primary keyed by address */
    zval route;
    ZVAL_STRINGL(&route, "allPrimaries", sizeof("allPrimaries") - 1);
    CommandResult* result =
        execute_command_with_route(valkey_glide->glide_client, Time, 0, NULL, NULL, &route);
    zval_ptr_dtor_str(&route);

    if (!result || result->command_error || !result->response ||
        result->response->response_type != Map) {
        valkey_glide_record_command_error(valkey_glide, result);
        if (result) {
            free_command_result(result);
        }
        RETURN_FALSE;
    }

    CommandResponse* map   = result->response;
    node_address_t*  nodes = safe_emalloc(map->array_value_len + 1, sizeof(node_address_t), 0);
    size_t           count = 0;
    for (int64_t i = 0; i < map->array_value_len; i++) {
        CommandResponse* key = map->array_value[i].map_key;
        if (!key || key->response_type != String || !key->string_value) {
            continue;
        }
        if (parse_node_address(key->string_value, (size_t) key->string_value_len, &nodes[count])) {
            count++;
        }
    }
    qsort(nodes, count, sizeof(node_address_t), compare_node_addresses);

    array_init_size(return_value, count);
    for (size_t i = 0; i < count; i++) {
        zval pair;
        array_init_size(&pair, 2);
        add_next_index_stringl(&pair, nodes[i].host, nodes[i].host_len);
        add_next_index_long(&pair, nodes[i].port);
        add_next_index_zval(return_value, &pair);
    }

    efree(nodes);
    free_command_result(result);
}
/* }}} */

/* {{{ proto string|null ValkeyGlideCluster::getLastError() */
GETLASTERROR_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::clearLastError() */
CLEARLASTERROR_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::jsonSet(string key, string path, string value [, string
 * condition]) */
JSON_SET_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::jsonGet(string key [, string|array paths]) */
JSON_GET_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto int ValkeyGlideCluster::jsonDel(string key [, string path]) */
JSON_DEL_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto int ValkeyGlideCluster::jsonForget(string key [, string path]) */
JSON_FORGET_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto int ValkeyGlideCluster::jsonClear(string key [, string path]) */
JSON_CLEAR_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array ValkeyGlideCluster::jsonMGet(array keys, string path) */
JSON_MGET_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::jsonType(string key [, string path]) */
JSON_TYPE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::jsonNumIncrBy(string key, string path, float number) */
JSON_NUMINCRBY_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string ValkeyGlideCluster::jsonNumMultBy(string key, string path, float number) */
JSON_NUMMULTBY_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::jsonToggle(string key [, string path]) */
JSON_TOGGLE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::jsonStrAppend(string key, string pathOrValue [, string
 * value])
 */
JSON_STRAPPEND_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::jsonStrLen(string key [, string path]) */
JSON_STRLEN_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::jsonObjLen(string key [, string path]) */
JSON_OBJLEN_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::jsonObjKeys(string key [, string path]) */
JSON_OBJKEYS_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::jsonResp(string key [, string path]) */
JSON_RESP_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::jsonDebugMemory(string key [, string path]) */
JSON_DEBUG_MEMORY_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::jsonDebugFields(string key [, string path]) */
JSON_DEBUG_FIELDS_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::jsonArrAppend(string key, string path, string ...values) */
JSON_ARRAPPEND_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::jsonArrInsert(string key, string path, int index, string
 * ...values) */
JSON_ARRINSERT_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::jsonArrIndex(string key, string path, string scalar [, int
 * start [, int end]]) */
JSON_ARRINDEX_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::jsonArrPop(string key [, string path [, int index]]) */
JSON_ARRPOP_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::jsonArrTrim(string key, string path, int start, int end) */
JSON_ARRTRIM_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto mixed ValkeyGlideCluster::jsonArrLen(string key [, string path]) */
JSON_ARRLEN_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string|false ValkeyGlideCluster::ftCreate(string index, array schema, ?array options =
 * null)
 */
FT_CREATE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string|false ValkeyGlideCluster::ftDropIndex(string index) */
FT_DROPINDEX_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array|false ValkeyGlideCluster::ftList() */
FT_LIST_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array|false ValkeyGlideCluster::ftSearch(string index, string query, ?array options =
 * null) */
FT_SEARCH_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array|false ValkeyGlideCluster::ftAggregate(string index, string query, ?array options
 * = null)
 */
FT_AGGREGATE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array|false ValkeyGlideCluster::ftInfo(string index, ?array options = null) */
FT_INFO_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string|false ValkeyGlideCluster::ftAliasAdd(string alias, string index) */
FT_ALIASADD_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string|false ValkeyGlideCluster::ftAliasDel(string alias) */
FT_ALIASDEL_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto string|false ValkeyGlideCluster::ftAliasUpdate(string alias, string index) */
FT_ALIASUPDATE_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array|false ValkeyGlideCluster::ftAliasList() */
FT_ALIASLIST_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array|false ValkeyGlideCluster::ftHybrid(\ValkeyGlide\Search\FtHybridBuilder $builder)
 */
FT_HYBRID_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto array|false ValkeyGlideCluster::ftCursorRead(string index, int cursorId, ?int count =
 * null) */
FT_CURSOR_READ_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

/* {{{ proto bool ValkeyGlideCluster::ftCursorDel(string index, int cursorId) */
FT_CURSOR_DEL_METHOD_IMPL(ValkeyGlideCluster)
/* }}} */

#endif /* PHP_REDIS_CLUSTER_C */
/* vim: set tabstop=4 softtabstop=4 expandtab shiftwidth=4: */
