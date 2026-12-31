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

#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <zend.h>
#include <zend_API.h>
#include <zend_exceptions.h>

#include <ext/hash/php_hash.h>
#include <ext/spl/spl_exceptions.h>
#include <ext/standard/info.h>

#include "command_response.h"
#include "common.h"
#include "include/glide_bindings.h"
#include "logger.h"
#include "valkey_glide_address_resolver.h"
#include "valkey_glide_commands_common.h"
#include "valkey_glide_core_common.h"
#include "valkey_glide_list_common.h"
#include "valkey_glide_persistent.h"
#include "valkey_glide_z_common.h"

extern zend_class_entry* ce;
extern zend_class_entry* get_valkey_glide_exception_ce();

#include "valkey_glide_prefix.h"
#include "valkey_glide_pubsub_common.h"

/* Import the string conversion functions from command_response.c */
extern char* long_to_string(long value, size_t* len);
extern char* double_to_string(double value, size_t* len);

/*
 * Pure resolver for the library name reported to the server, given the
 * (already validated) lib_name override and client_info_tag. Behaviour matrix:
 *
 *   lib_name   client_info_tag   result
 *   --------   ---------------   ---------------------------
 *   unset      unset             "GlidePHP"
 *   set        unset             "<lib_name>"
 *   unset      set               "GlidePHP(<tag>)"
 *   set        set               "<lib_name>(<tag>)"
 *
 * The default identity comes solely from VALKEY_GLIDE_LIB_NAME (common.h) so
 * there is a single source of truth and no value is hardcoded at the call site.
 * The binding always sends its own default rather than relying on the Rust-core
 * fallback, so the reported identity does not depend on core build configuration.
 * The returned string is always heap-owned (emalloc) and must be freed by the
 * caller with efree once the ConnectionRequest has been serialized.
 */
static char* valkey_glide_resolve_lib_name(const char* lib_name, const char* client_info_tag) {
    bool        have_lib = (lib_name != NULL && lib_name[0] != '\0');
    bool        have_tag = (client_info_tag != NULL && client_info_tag[0] != '\0');
    const char* base     = have_lib ? lib_name : VALKEY_GLIDE_LIB_NAME;

    if (have_tag) {
        size_t composed_len = strlen(base) + strlen(client_info_tag) + 3; /* '(' ')' '\0' */
        char*  composed     = emalloc(composed_len);
        snprintf(composed, composed_len, "%s(%s)", base, client_info_tag);
        return composed;
    }
    return estrdup(base);
}

/* Create a connection request in protobuf format. Made visible for testing. */
uint8_t* create_connection_request(
    size_t*                                               len,
    valkey_glide_base_client_configuration_t*             config,
    valkey_glide_periodic_checks_status_t                 periodic_checks,
    const valkey_glide_periodic_checks_manual_interval_t* periodic_checks_manual,
    bool                                                  is_cluster,
    bool                                                  refresh_topology_from_initial_nodes) {
    /* Create a connection request */
    ConnectionRequest__ConnectionRequest conn_req = CONNECTION_REQUEST__CONNECTION_REQUEST__INIT;

    /* Addresses array is non-empty - see ValkeyGlide::__construct */
    size_t                       address_count = config->addresses_count;
    valkey_glide_node_address_t* addresses     = config->addresses;

    // Using variable-length arrays to avoid memory management.
    ConnectionRequest__NodeAddress  request_addresses[address_count];
    ConnectionRequest__NodeAddress* request_addresses_list[address_count];

    for (size_t i = 0; i < address_count; ++i) {
        request_addresses[i] =
            (ConnectionRequest__NodeAddress) CONNECTION_REQUEST__NODE_ADDRESS__INIT;
        request_addresses[i].host = (char*) addresses[i].host;
        request_addresses[i].port = addresses[i].port;
        request_addresses_list[i] = &request_addresses[i];
    }

    /* Add the node address to the connection request. */
    conn_req.n_addresses = config->addresses_count;
    conn_req.addresses   = request_addresses_list;

    /* Set up authentication if provided */
    ConnectionRequest__AuthenticationInfo auth_info = CONNECTION_REQUEST__AUTHENTICATION_INFO__INIT;
    ConnectionRequest__IamCredentials     iam_creds = CONNECTION_REQUEST__IAM_CREDENTIALS__INIT;

    if (config->credentials) {
        auth_info.username = (char*) config->credentials->username;
        auth_info.password = (char*) config->credentials->password;

        /* Set up IAM credentials if provided */
        if (config->credentials->iam_config) {
            iam_creds.cluster_name = (char*) config->credentials->iam_config->cluster_name;
            iam_creds.region       = (char*) config->credentials->iam_config->region;
            iam_creds.service_type = (config->credentials->iam_config->service_type ==
                                      VALKEY_GLIDE_SERVICE_TYPE_MEMORYDB)
                                         ? CONNECTION_REQUEST__SERVICE_TYPE__MEMORYDB
                                         : CONNECTION_REQUEST__SERVICE_TYPE__ELASTICACHE;
            iam_creds.refresh_interval_seconds =
                config->credentials->iam_config->refresh_interval_seconds;

            auth_info.iam_credentials = &iam_creds;
            /* Clear password when using IAM */
            auth_info.password = (char*) protobuf_c_empty_string;
        }

        conn_req.authentication_info = &auth_info;
    }

    /* Set TLS mode */
    if (!config->use_tls) {
        conn_req.tls_mode = CONNECTION_REQUEST__TLS_MODE__NoTls;
    } else if (config->advanced_config && config->advanced_config->tls_config &&
               config->advanced_config->tls_config->use_insecure_tls) {
        conn_req.tls_mode = CONNECTION_REQUEST__TLS_MODE__InsecureTls;
    } else {
        conn_req.tls_mode = CONNECTION_REQUEST__TLS_MODE__SecureTls;
    }

    /* Set root certificates */
    ProtobufCBinaryData                       root_cert_data;
    ConnectionRequest__ClientCertReloadConfig cert_reload_msg =
        CONNECTION_REQUEST__CLIENT_CERT_RELOAD_CONFIG__INIT;
    if (config->advanced_config && config->advanced_config->tls_config) {
        valkey_glide_tls_advanced_configuration_t* tls_config = config->advanced_config->tls_config;

        if (tls_config->root_certs && tls_config->root_certs_len > 0) {
            root_cert_data =
                (ProtobufCBinaryData){tls_config->root_certs_len, tls_config->root_certs};
            conn_req.n_root_certs = 1;
            conn_req.root_certs   = &root_cert_data;
        }

        /* Byte-based mTLS: inline PEM bytes. */
        if (tls_config->client_cert && tls_config->client_cert_len > 0) {
            conn_req.client_cert =
                (ProtobufCBinaryData){tls_config->client_cert_len, tls_config->client_cert};
        }
        if (tls_config->client_key && tls_config->client_key_len > 0) {
            conn_req.client_key =
                (ProtobufCBinaryData){tls_config->client_key_len, tls_config->client_key};
        }

        /* Path-based mTLS: file paths, with core-side reload. */
        if (tls_config->client_cert_path && tls_config->client_key_path) {
            conn_req.client_cert_path = tls_config->client_cert_path;
            conn_req.client_key_path  = tls_config->client_key_path;

            cert_reload_msg.enabled = true;
            if (tls_config->cert_reload_interval >= 0) {
                cert_reload_msg.interval_seconds = (uint32_t) tls_config->cert_reload_interval;
            }
            conn_req.cert_reload = &cert_reload_msg;
        }
    }

    conn_req.cluster_mode_enabled = is_cluster;
    conn_req.request_timeout =
        config->request_timeout > 0 ? config->request_timeout : 5000; /* Default 5 seconds */

    if (config->advanced_config) {
        conn_req.connection_timeout = config->advanced_config->connection_timeout;
    }

    /* Set refresh topology from initial nodes for cluster mode */
    if (is_cluster) {
        conn_req.refresh_topology_from_initial_nodes = refresh_topology_from_initial_nodes;
    } else {
        conn_req.refresh_topology_from_initial_nodes = false;
    }

    conn_req.lazy_connect       = config->lazy_connect;
    conn_req.search_coordinator = config->search_coordinator;
    /* TODO(#587): Support background connect. */
    conn_req.connect_in_background = false;

    /* The build turns the optional recovery_requests_queue_size field into a plain uint32
     * (utils/patch_proto_and_rust.py), where 0 reads as unset. Send the size plus 1 so that an
     * explicit 0 (queue disabled) can be sent; the patched core conversion subtracts 1. */
    if (is_cluster && config->recovery_requests_queue_size >= 0) {
        conn_req.recovery_requests_queue_size = (uint32_t) config->recovery_requests_queue_size + 1;
    }

    /* The core defaults TCP_NODELAY to on, but the build turns its optional field into a plain
     * bool (utils/patch_proto_and_rust.py), where unset reads as false. Set it explicitly. */
    conn_req.tcp_nodelay = true;

    /* Map read_from configuration */
    if (config->read_from == VALKEY_GLIDE_READ_FROM_PRIMARY) {
        conn_req.read_from = CONNECTION_REQUEST__READ_FROM__Primary;
    } else if (config->read_from == VALKEY_GLIDE_READ_FROM_PREFER_REPLICA) {
        conn_req.read_from = CONNECTION_REQUEST__READ_FROM__PreferReplica;
    } else if (config->read_from == VALKEY_GLIDE_READ_FROM_AZ_AFFINITY) {
        conn_req.read_from = CONNECTION_REQUEST__READ_FROM__AZAffinity;
    } else if (config->read_from == VALKEY_GLIDE_READ_FROM_AZ_AFFINITY_REPLICAS_AND_PRIMARY) {
        conn_req.read_from = CONNECTION_REQUEST__READ_FROM__AZAffinityReplicasAndPrimary;
    } else if (config->read_from == VALKEY_GLIDE_READ_FROM_AZ_AFFINITY_ALL_NODES) {
        conn_req.read_from = CONNECTION_REQUEST__READ_FROM__AZAffinityAllNodes;
    } else {
        const char* error_message = "Invalid read_from value.";
        VALKEY_LOG_ERROR("create_connection_request", error_message);
        zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
        *len = 0;
        return NULL;
    }

    /* Map node_discovery_mode configuration (standalone only). */
    if (!is_cluster) {
        if (config->node_discovery_mode == VALKEY_GLIDE_NODE_DISCOVERY_MODE_STANDARD) {
            conn_req.node_discovery_mode = CONNECTION_REQUEST__NODE_DISCOVERY_MODE__Standard;
        } else if (config->node_discovery_mode == VALKEY_GLIDE_NODE_DISCOVERY_MODE_STATIC) {
            conn_req.node_discovery_mode = CONNECTION_REQUEST__NODE_DISCOVERY_MODE__Static;
        } else if (config->node_discovery_mode == VALKEY_GLIDE_NODE_DISCOVERY_MODE_DISCOVER_ALL) {
            conn_req.node_discovery_mode = CONNECTION_REQUEST__NODE_DISCOVERY_MODE__DiscoverAll;
        } else {
            const char* error_message = "Invalid node_discovery_mode value.";
            VALKEY_LOG_ERROR("create_connection_request", error_message);
            zend_throw_exception(get_valkey_glide_exception_ce(), error_message, 0);
            *len = 0;
            return NULL;
        }
    }

    /* Set database ID for standalone clients if it is valid. */
    if (config->database_id >= 0) {
        conn_req.database_id = config->database_id;
    } else {
        conn_req.database_id = 0;
    }

    /* Set the periodic checks for cluster clients. Only an explicit disable or a
     * user-set interval is sent. Otherwise the periodic_checks oneof is left unset
     * (NOT_SET) so the core applies its default topology check interval. Sending
     * PeriodicChecksManualInterval with duration_in_sec = 0 made the core run topology
     * checks back-to-back, burning CPU and flooding the cluster with CLUSTER SLOTS
     * queries (issue #344), so a manual interval is only sent when it is positive. */
    ConnectionRequest__PeriodicChecksDisabled periodic_check_disabled_info =
        CONNECTION_REQUEST__PERIODIC_CHECKS_DISABLED__INIT;
    ConnectionRequest__PeriodicChecksManualInterval periodic_check_interval_info =
        CONNECTION_REQUEST__PERIODIC_CHECKS_MANUAL_INTERVAL__INIT;
    if (is_cluster && periodic_checks_manual && periodic_checks_manual->duration_in_sec > 0) {
        periodic_check_interval_info.duration_in_sec = periodic_checks_manual->duration_in_sec;
        conn_req.periodic_checks_manual_interval     = &periodic_check_interval_info;
        conn_req.periodic_checks_case =
            CONNECTION_REQUEST__CONNECTION_REQUEST__PERIODIC_CHECKS_PERIODIC_CHECKS_MANUAL_INTERVAL;
    } else if (is_cluster && periodic_checks == VALKEY_GLIDE_PERIODIC_CHECKS_DISABLED) {
        conn_req.periodic_checks_disabled = &periodic_check_disabled_info;
        conn_req.periodic_checks_case =
            CONNECTION_REQUEST__CONNECTION_REQUEST__PERIODIC_CHECKS_PERIODIC_CHECKS_DISABLED;
    }

    conn_req.protocol = CONNECTION_REQUEST__PROTOCOL_VERSION__RESP3;

    /* Set the reconnect strategy */
    ConnectionRequest__ConnectionRetryStrategy retry_strategy =
        CONNECTION_REQUEST__CONNECTION_RETRY_STRATEGY__INIT;
    if (config->reconnect_strategy) {
        conn_req.connection_retry_strategy = &retry_strategy;
        retry_strategy.number_of_retries   = config->reconnect_strategy->num_of_retries;
        retry_strategy.factor              = config->reconnect_strategy->factor;
        retry_strategy.exponent_base       = config->reconnect_strategy->exponent_base;
        retry_strategy.jitter_percent      = config->reconnect_strategy->jitter_percent;
    }

    /* Set client name */
    conn_req.client_name = config->client_name ? config->client_name : NULL;

    /* Resolve lib_name via the pure resolver. Always returns a heap-owned,
     * non-NULL string (defaults to VALKEY_GLIDE_LIB_NAME), so the binding
     * always reports its own identity rather than relying on the core default.
     * Freed after packing below. */
    char* composed_lib_name =
        valkey_glide_resolve_lib_name(config->lib_name, config->client_info_tag);
    conn_req.lib_name = composed_lib_name;

    /* Set client AZ */
    if (config->client_az) {
        conn_req.client_az = config->client_az;
    }

    /* Set compression configuration */
    ConnectionRequest__CompressionConfig compression_cfg =
        CONNECTION_REQUEST__COMPRESSION_CONFIG__INIT;

    if (config->compression_config) {
        compression_cfg.enabled = config->compression_config->enabled;

        compression_cfg.backend =
            (config->compression_config->backend == VALKEY_GLIDE_COMPRESSION_BACKEND_LZ4)
                ? CONNECTION_REQUEST__COMPRESSION_BACKEND__LZ4
                : CONNECTION_REQUEST__COMPRESSION_BACKEND__ZSTD;

        compression_cfg.min_compression_size = config->compression_config->min_compression_size;

        if (config->compression_config->has_compression_level) {
            compression_cfg.compression_level = config->compression_config->compression_level;
        }

        if (config->compression_config->has_max_decompressed_size) {
            compression_cfg.max_decompressed_size =
                config->compression_config->max_decompressed_size;
        }

        conn_req.compression_config = &compression_cfg;
    }

    /* Enable pubsub infrastructure for dynamic subscriptions */
    ConnectionRequest__PubSubSubscriptions pubsub_subs =
        CONNECTION_REQUEST__PUB_SUB_SUBSCRIPTIONS__INIT;
    pubsub_subs.n_channels_or_patterns_by_type = 0;
    pubsub_subs.channels_or_patterns_by_type   = NULL;
    conn_req.pubsub_subscriptions              = &pubsub_subs;

    /* Set client-side cache configuration */
    ConnectionRequest__ClientSideCache client_side_cache_msg =
        CONNECTION_REQUEST__CLIENT_SIDE_CACHE__INIT;
    if (config->client_side_cache) {
        client_side_cache_msg.cache_id        = config->client_side_cache->cache_id;
        client_side_cache_msg.max_cache_kb    = config->client_side_cache->max_cache_kb;
        client_side_cache_msg.enable_metrics  = config->client_side_cache->enable_metrics;
        client_side_cache_msg.server_assisted = config->client_side_cache->server_assisted;

        client_side_cache_msg.entry_ttl_ms = config->client_side_cache->entry_ttl_ms;

        if (config->client_side_cache->has_eviction_policy) {
            client_side_cache_msg.eviction_policy = config->client_side_cache->eviction_policy;
        }

        conn_req.client_side_cache = &client_side_cache_msg;
    }

    /* Set circuit breaker configuration */
    ConnectionRequest__ClientCircuitBreakerConfig circuit_breaker_msg =
        CONNECTION_REQUEST__CLIENT_CIRCUIT_BREAKER_CONFIG__INIT;
    if (config->circuit_breaker) {
        circuit_breaker_msg.window_size_ms = config->circuit_breaker->window_size_ms;
        circuit_breaker_msg.failure_rate_threshold =
            config->circuit_breaker->failure_rate_threshold;
        circuit_breaker_msg.min_errors            = config->circuit_breaker->min_errors;
        circuit_breaker_msg.open_timeout_ms       = config->circuit_breaker->open_timeout_ms;
        circuit_breaker_msg.count_timeouts        = config->circuit_breaker->count_timeouts;
        circuit_breaker_msg.consecutive_successes = config->circuit_breaker->consecutive_successes;
        conn_req.client_circuit_breaker           = &circuit_breaker_msg;
    }

    /* Calculate the size of the serialized message */
    *len = connection_request__connection_request__get_packed_size(&conn_req);

    /* Allocate memory for the serialized message */
    uint8_t* buffer = (uint8_t*) emalloc(*len);
    if (!buffer) {
        efree(composed_lib_name);
        *len = 0;
        return NULL;
    }

    /* Serialize the message */
    connection_request__connection_request__pack(&conn_req, buffer);

    /* Free the temporary composed lib_name. T-3: valkey_glide_resolve_lib_name
     * cannot return NULL (emalloc/estrdup bail out on OOM and `base` is non-NULL
     * by construction), so guarding here would advertise a nullable contract that
     * does not exist -- and protobuf-c omits a NULL string field from the wire,
     * which would be a silent identity regression. */
    efree(composed_lib_name);

    return buffer;
}

/* Create the core client, with the credential provider callback when there is a provider */
static const ConnectionResponse* create_core_client(const uint8_t*                      request,
                                                    size_t                              request_len,
                                                    const ClientType*                   client_type,
                                                    AddressResolverCallback             resolver_cb,
                                                    valkey_glide_credential_provider_t* provider) {
    if (!provider) {
        return create_client(
            request, request_len, client_type, valkey_glide_pubsub_callback, resolver_cb, 0);
    }
    return create_client_with_credential_provider(request,
                                                  request_len,
                                                  client_type,
                                                  valkey_glide_pubsub_callback,
                                                  resolver_cb,
                                                  valkey_glide_credential_provider_id(provider),
                                                  valkey_glide_credential_callback);
}

/* Create a Valkey Glide client or Cluster client using shared properties. */
static const ConnectionResponse* create_base_glide_client(
    valkey_glide_base_client_configuration_t*             config,
    valkey_glide_periodic_checks_status_t                 periodic_checks,
    const valkey_glide_periodic_checks_manual_interval_t* periodic_checks_manual,
    bool                                                  is_cluster,
    bool                                                  refresh_topology_from_initial_nodes,
    AddressResolverCallback*                              out_resolver_cb,
    valkey_glide_credential_provider_t**                  out_provider,
    uint8_t**                                             out_request,
    size_t*                                               out_request_len) {
    *out_provider = NULL;

    /* A custom credential provider is called once now, on the PHP thread: the core
     * signs the first IAM token with that snapshot while it creates the client */
    valkey_glide_credential_provider_t* provider = NULL;
    if (config->credentials && config->credentials->iam_config &&
        config->credentials->iam_config->credential_provider) {
        provider = valkey_glide_credential_provider_create(
            config->credentials->iam_config->credential_provider,
            config->credentials->iam_config->refresh_interval_seconds);
        if (!provider) {
            /* The callable may have closed clients before it failed */
            valkey_glide_run_deferred_closes();
            return NULL; /* exception pending */
        }
    }
    size_t   len;
    uint8_t* request_bytes = create_connection_request(&len,
                                                       config,
                                                       periodic_checks,
                                                       periodic_checks_manual,
                                                       is_cluster,
                                                       refresh_topology_from_initial_nodes);

    if (!request_bytes) {
        valkey_glide_credential_provider_free(provider);
        valkey_glide_run_deferred_closes();
        return NULL;
    }

    /* Set up client type for synchronous operation */
    ClientType client_type = {.tag = SyncClient};

    /* Acquire a per-client resolver slot if configured */
    AddressResolverCallback address_resolver_cb = NULL;
    if (config->address_resolver && !Z_ISNULL_P(config->address_resolver)) {
        address_resolver_cb = valkey_glide_resolver_acquire(config->address_resolver);
        if (!address_resolver_cb) {
            php_error_docref(NULL,
                             E_WARNING,
                             "address_resolver: all resolver slots occupied (max 16 concurrent "
                             "clients with resolvers)");
        }
    }
    if (out_resolver_cb)
        *out_resolver_cb = address_resolver_cb;

    /* Create the client with pubsub callback registered at creation time.
     * client_id is passed to the address resolver callback - we use 0 since PHP's
     * resolver slot mechanism handles routing callbacks to the correct client.
     * With a credential provider it is the provider's id, which the credential
     * callback uses to find the snapshot (no resolver is allowed with one). */
    const ConnectionResponse* conn_resp =
        create_core_client(request_bytes, len, &client_type, address_resolver_cb, provider);
    /* The resolver may have closed clients while it ran. Releasing their
     * callables can run destructors; an exception one throws stays pending */
    valkey_glide_run_deferred_closes();

    /* The provider lives as long as the client; without one it is not needed */
    if (conn_resp && !conn_resp->connection_error_message) {
        if (provider) {
            valkey_glide_credential_provider_set_owned(provider);
        }
        *out_provider = provider;
    } else {
        valkey_glide_credential_provider_free(provider);
    }

    /* Hand the request bytes to the caller if asked, otherwise free them */
    if (out_request && conn_resp && !conn_resp->connection_error_message) {
        *out_request     = request_bytes;
        *out_request_len = len;
    } else {
        efree(request_bytes);
    }

    /* No response at all: report it and give the resolver slot back */
    if (!conn_resp) {
        if (address_resolver_cb) {
            valkey_glide_resolver_release(address_resolver_cb);
        }
        if (out_resolver_cb) {
            *out_resolver_cb = NULL;
        }
        zend_throw_exception(
            get_valkey_glide_exception_ce(), "Failed to create client: no connection response", 0);
        return NULL;
    }

    /* Check if there was an error */
    if (conn_resp->connection_error_message) {
        VALKEY_LOG_ERROR("client_creation", conn_resp->connection_error_message);
    }

    return conn_resp;
}

/* Create a Valkey Glide client */
const ConnectionResponse* create_glide_client(valkey_glide_base_client_configuration_t* config,
                                              AddressResolverCallback*             out_resolver_cb,
                                              valkey_glide_credential_provider_t** out_provider) {
    return create_base_glide_client(config,
                                    VALKEY_GLIDE_PERIODIC_CHECKS_DISABLED,
                                    NULL,
                                    false,
                                    false,
                                    out_resolver_cb,
                                    out_provider,
                                    NULL,
                                    NULL);
}

const ConnectionResponse* create_glide_cluster_client(
    valkey_glide_cluster_client_configuration_t* config,
    AddressResolverCallback*                     out_resolver_cb,
    valkey_glide_credential_provider_t**         out_provider,
    uint8_t**                                    out_request,
    size_t*                                      out_request_len) {
    return create_base_glide_client(&config->base,
                                    config->periodic_checks_status,
                                    config->periodic_checks_manual,
                                    true,
                                    config->refresh_topology_from_initial_nodes,
                                    out_resolver_cb,
                                    out_provider,
                                    out_request,
                                    out_request_len);
}

/* Map an OPT_SLAVE_FAILOVER mode to the protobuf read_from. Returns false for an unknown mode. */
static bool failover_to_read_from(zend_long failover, ConnectionRequest__ReadFrom* read_from) {
    switch (failover) {
        case VALKEY_GLIDE_FAILOVER_NONE:
        case VALKEY_GLIDE_FAILOVER_ERROR:
            /* The core already retries on a promoted replica, so ERROR needs no routing change */
            *read_from = CONNECTION_REQUEST__READ_FROM__Primary;
            return true;
        case VALKEY_GLIDE_FAILOVER_DISTRIBUTE:
            *read_from = CONNECTION_REQUEST__READ_FROM__AllNodes;
            return true;
        case VALKEY_GLIDE_FAILOVER_DISTRIBUTE_SLAVES:
            *read_from = CONNECTION_REQUEST__READ_FROM__PreferReplica;
            return true;
        default:
            return false;
    }
}

zend_long valkey_glide_read_from_to_failover(valkey_glide_read_from_t read_from) {
    switch (read_from) {
        case VALKEY_GLIDE_READ_FROM_PRIMARY:
            return VALKEY_GLIDE_FAILOVER_NONE;
        case VALKEY_GLIDE_READ_FROM_PREFER_REPLICA:
        case VALKEY_GLIDE_READ_FROM_AZ_AFFINITY:
            return VALKEY_GLIDE_FAILOVER_DISTRIBUTE_SLAVES;
        default:
            /* AZ strategies that also read from the primary */
            return VALKEY_GLIDE_FAILOVER_DISTRIBUTE;
    }
}

/* Changes to the saved connection request. A NULL string leaves that field unchanged */
typedef struct {
    const char*                        username;
    const char*                        password;
    const char*                        client_name; /* "" clears it */
    bool                               set_database;
    uint32_t                           database_id;
    bool                               set_protocol;
    ConnectionRequest__ProtocolVersion protocol;
} saved_request_update_t;

/* Apply connection state the core keeps for its own reconnects to the saved connection request,
 * so a client recreated by OPT_SLAVE_FAILOVER starts in the same state */
static void update_saved_request(valkey_glide_object*          valkey_glide,
                                 const saved_request_update_t* update) {
    if (!valkey_glide->connection_request) {
        return;
    }
    ConnectionRequest__ConnectionRequest* conn_req = connection_request__connection_request__unpack(
        NULL, valkey_glide->connection_request_len, valkey_glide->connection_request);
    if (!conn_req) {
        return;
    }

    /* Point the message at our own strings for packing, then restore its pointers so
     * free_unpacked() only frees what unpack() allocated */
    ConnectionRequest__AuthenticationInfo  new_info = CONNECTION_REQUEST__AUTHENTICATION_INFO__INIT;
    ConnectionRequest__AuthenticationInfo* saved_info        = conn_req->authentication_info;
    ConnectionRequest__AuthenticationInfo* info              = saved_info ? saved_info : &new_info;
    char*                                  saved_username    = info->username;
    char*                                  saved_password    = info->password;
    char*                                  saved_client_name = conn_req->client_name;

    if (update->username || update->password) {
        conn_req->authentication_info = info;
    }
    if (update->username) {
        info->username = (char*) update->username;
    }
    if (update->password) {
        info->password = (char*) update->password;
    }
    if (update->client_name) {
        conn_req->client_name = (char*) update->client_name;
    }
    if (update->set_database) {
        conn_req->database_id = update->database_id;
    }
    if (update->set_protocol) {
        conn_req->protocol = update->protocol;
    }

    size_t   request_len   = connection_request__connection_request__get_packed_size(conn_req);
    uint8_t* request_bytes = emalloc(request_len);
    connection_request__connection_request__pack(conn_req, request_bytes);

    info->username                = saved_username;
    info->password                = saved_password;
    conn_req->authentication_info = saved_info;
    conn_req->client_name         = saved_client_name;
    connection_request__connection_request__free_unpacked(conn_req, NULL);

    efree(valkey_glide->connection_request);
    valkey_glide->connection_request     = request_bytes;
    valkey_glide->connection_request_len = request_len;
}

/* Keep the saved connection request in step with updateConnectionPassword(), so a client recreated
 * by OPT_SLAVE_FAILOVER authenticates with the current password. NULL or "" clears it. Skipped when
 * the object holds another client than sent_to: the saved request is that client's. */
static void update_saved_request_password(valkey_glide_object* valkey_glide,
                                          const void*          sent_to,
                                          const char*          password) {
    if (valkey_glide->glide_client != sent_to) {
        return;
    }
    saved_request_update_t update = {.password = password ? password : ""};
    update_saved_request(valkey_glide, &update);
}

/* Keep the saved connection request in step with select(), so a client recreated by
 * OPT_SLAVE_FAILOVER stays on the selected database instead of the constructor's */
void valkey_glide_update_saved_request_database(valkey_glide_object* valkey_glide,
                                                zend_long            dbindex) {
    if (dbindex < 0 || dbindex > UINT32_MAX) {
        return;
    }
    saved_request_update_t update = {.set_database = true, .database_id = (uint32_t) dbindex};
    update_saved_request(valkey_glide, &update);
}

/* Refuse a command that would end server-assisted cache invalidation: RESET and HELLO 2 turn
 * CLIENT TRACKING off or switch the connection to RESP2, which carries no invalidation pushes,
 * and CLIENT TRACKING changes it directly. The cache would then serve stale entries, and the
 * core would reconnect with RESP2, which server_assisted rejects. Sets the last error and
 * returns true when the command is refused. sub is the command's second word, or NULL */
bool valkey_glide_refuse_tracking_change(valkey_glide_object* valkey_glide,
                                         zend_string*         name,
                                         zend_string*         sub) {
    if (!valkey_glide->server_assisted_cache) {
        return false;
    }
    if (zend_string_equals_literal_ci(name, "RESET") ||
        (zend_string_equals_literal_ci(name, "HELLO") && sub &&
         zend_string_equals_literal(sub, "2")) ||
        (zend_string_equals_literal_ci(name, "CLIENT") && sub &&
         zend_string_equals_literal_ci(sub, "TRACKING"))) {
        valkey_glide_refuse_tracking_command(valkey_glide);
        return true;
    }
    return false;
}

void valkey_glide_refuse_tracking_command(valkey_glide_object* valkey_glide) {
    valkey_glide_set_last_error(valkey_glide,
                                "RESET, HELLO 2 and CLIENT TRACKING would stop server-assisted "
                                "cache invalidation and are refused on this client");
}

#define ARG_IS(i, literal) zend_string_equals_literal_ci(args[i], literal)

/* Whether valkey_glide_track_connection_command() mirrors this command: AUTH, HELLO,
 * CLIENT SETNAME, SELECT or RESET. sub is the command's second word, or NULL */
bool valkey_glide_is_tracked_connection_command(zend_string* name, zend_string* sub) {
    return zend_string_equals_literal_ci(name, "SELECT") ||
           zend_string_equals_literal_ci(name, "AUTH") ||
           zend_string_equals_literal_ci(name, "HELLO") ||
           zend_string_equals_literal_ci(name, "RESET") ||
           (zend_string_equals_literal_ci(name, "CLIENT") && sub &&
            zend_string_equals_literal_ci(sub, "SETNAME"));
}

/* Mirror a successful AUTH, HELLO, CLIENT SETNAME, SELECT or RESET into the saved connection
 * request, parsing it the way glide-core does when it keeps the change for its reconnects. Unlike
 * the core, AUTH with only a password clears the saved username, to match the live connection.
 * args are the command's words, starting with its name. */
void valkey_glide_track_connection_command(valkey_glide_object* valkey_glide,
                                           zend_string**        args,
                                           int                  argc) {
    saved_request_update_t update = {0};

    if (!valkey_glide->connection_request || argc < 1 ||
        !valkey_glide_is_tracked_connection_command(args[0], argc > 1 ? args[1] : NULL)) {
        return;
    }
    if (ARG_IS(0, "SELECT")) {
        zend_long dbindex;
        if (argc > 1 &&
            is_numeric_string(ZSTR_VAL(args[1]), ZSTR_LEN(args[1]), &dbindex, NULL, 0) == IS_LONG) {
            valkey_glide_update_saved_request_database(valkey_glide, dbindex);
        }
        return;
    }
    if (ARG_IS(0, "AUTH")) {
        /* AUTH password, or AUTH username password. AUTH password authenticates as the
         * default user, so clear a saved username */
        if (argc == 2) {
            update.username = "";
            update.password = ZSTR_VAL(args[1]);
        } else if (argc > 2) {
            update.username = ZSTR_VAL(args[1]);
            update.password = ZSTR_VAL(args[2]);
        }
    } else if (ARG_IS(0, "CLIENT")) {
        if (argc > 2 && ARG_IS(1, "SETNAME")) {
            update.client_name = ZSTR_VAL(args[2]);
        }
    } else if (ARG_IS(0, "HELLO")) {
        /* HELLO protover [AUTH username password] [SETNAME clientname] */
        if (argc > 1 && zend_string_equals_literal(args[1], "2")) {
            update.set_protocol = true;
            update.protocol     = CONNECTION_REQUEST__PROTOCOL_VERSION__RESP2;
        } else if (argc > 1 && zend_string_equals_literal(args[1], "3")) {
            update.set_protocol = true;
            update.protocol     = CONNECTION_REQUEST__PROTOCOL_VERSION__RESP3;
        }
        for (int i = 2; i < argc;) {
            if (ARG_IS(i, "AUTH")) {
                if (i + 1 < argc) {
                    update.username = ZSTR_VAL(args[i + 1]);
                }
                if (i + 2 < argc) {
                    update.password = ZSTR_VAL(args[i + 2]);
                }
                i += 3;
            } else if (ARG_IS(i, "SETNAME")) {
                if (i + 1 < argc) {
                    update.client_name = ZSTR_VAL(args[i + 1]);
                }
                i += 2;
            } else {
                i++;
            }
        }
    } else if (ARG_IS(0, "RESET")) {
        /* RESET returns to database 0, drops the client name and switches to RESP2; the core
         * keeps the credentials for reconnects */
        update.client_name  = "";
        update.set_database = true;
        update.database_id  = 0;
        update.set_protocol = true;
        update.protocol     = CONNECTION_REQUEST__PROTOCOL_VERSION__RESP2;
    }
    update_saved_request(valkey_glide, &update);
}

#undef ARG_IS

/* Set OPT_SLAVE_FAILOVER on a cluster client. read_from is fixed when the core client is created,
 * so a new mode recreates the client from the saved connection request with only read_from
 * changed. The new client is created before the old one is closed, so a failed reconnect leaves
 * the client as it was. State the core keeps for its reconnects (database, credentials, client
 * name, protocol) is mirrored into the saved request as it changes; other connection state is
 * not carried over, so the change is refused while a WATCH, MULTI, pipeline or subscription is
 * open. */
bool valkey_glide_set_failover(valkey_glide_object* valkey_glide, zval* value) {
    zend_long                   failover = zval_get_long(value);
    ConnectionRequest__ReadFrom read_from;

    /* close() also releases the saved request, so check for a closed client first */
    if (!valkey_glide->glide_client) {
        valkey_glide_set_last_error(valkey_glide, "OPT_SLAVE_FAILOVER: client is closed");
        return false;
    }
    /* A pending command may hold this handle while a credential provider callable runs */
    if (valkey_glide_credential_in_callable()) {
        valkey_glide_set_last_error(
            valkey_glide, "OPT_SLAVE_FAILOVER cannot be changed inside a credentialProvider call");
        return false;
    }
    /* Standalone clients have no read routing to change; PHPRedis Redis also rejects this option */
    if (!instanceof_function(valkey_glide->std.ce, get_valkey_glide_cluster_ce())) {
        return false;
    }
    if (!failover_to_read_from(failover, &read_from)) {
        valkey_glide_set_last_error(valkey_glide, "OPT_SLAVE_FAILOVER: unknown FAILOVER_* mode");
        return false;
    }

    /* A persistent client is shared with later requests that expect the routing in its key,
     * and one reused from an earlier request has no saved request to recreate it from. An AZ
     * strategy only reports the nearest mode, so even that mode would change its routing. */
    if (valkey_glide->persistent) {
        ConnectionRequest__ReadFrom current;
        if (!valkey_glide->read_from_az &&
            failover_to_read_from(valkey_glide->opt_slave_failover, &current) &&
            current == read_from) {
            valkey_glide->opt_slave_failover = failover;
            return true;
        }
        valkey_glide_set_last_error(valkey_glide,
                                    "OPT_SLAVE_FAILOVER cannot be changed on a persistent client");
        return false;
    }
    if (!valkey_glide->connection_request) {
        valkey_glide_set_last_error(valkey_glide,
                                    "OPT_SLAVE_FAILOVER: no saved connection request");
        return false;
    }

    ConnectionRequest__ConnectionRequest* conn_req = connection_request__connection_request__unpack(
        NULL, valkey_glide->connection_request_len, valkey_glide->connection_request);
    if (!conn_req) {
        valkey_glide_set_last_error(valkey_glide, "OPT_SLAVE_FAILOVER: invalid connection request");
        return false;
    }

    /* Compare against the routing actually in use: an AZ strategy reports the nearest mode, but
     * setting that mode still has to replace it */
    if (conn_req->read_from == read_from) {
        connection_request__connection_request__free_unpacked(conn_req, NULL);
        valkey_glide->opt_slave_failover = failover;
        return true;
    }

    /* setOption() is exempt from the fork guard, but a new mode uses the handle (pub/sub
     * registry, close_glide_client()), which a child must not touch for an inherited client */
    if (valkey_glide->client_pid != getpid()) {
        connection_request__connection_request__free_unpacked(conn_req, NULL);
        zend_throw_exception(get_valkey_glide_exception_ce(), VALKEY_GLIDE_FORK_ERROR, 0);
        return false;
    }

    /* The new core client signs an IAM token at once: renew custom IAM credentials that are due.
     * The provider callable can close or reconnect this object, update its saved request (CLIENT
     * SETNAME) or change the state checked below */
    const void* handle  = valkey_glide->glide_client;
    bool        proceed = valkey_glide_credential_refresh_if_due(handle);
    valkey_glide_run_deferred_closes();
    connection_request__connection_request__free_unpacked(conn_req, NULL);
    if (!proceed) {
        return false;
    }
    if (valkey_glide->glide_client != handle) {
        valkey_glide_set_last_error(valkey_glide,
                                    valkey_glide->glide_client
                                        ? "OPT_SLAVE_FAILOVER: client was reconnected"
                                        : "OPT_SLAVE_FAILOVER: client is closed");
        return false;
    }
    conn_req = connection_request__connection_request__unpack(
        NULL, valkey_glide->connection_request_len, valkey_glide->connection_request);
    if (!conn_req) {
        valkey_glide_set_last_error(valkey_glide, "OPT_SLAVE_FAILOVER: invalid connection request");
        return false;
    }

    const char* refusal = NULL;
    if (valkey_glide->is_in_batch_mode) {
        refusal = "OPT_SLAVE_FAILOVER cannot be changed inside MULTI or pipeline";
    } else if (valkey_glide->is_watching) {
        refusal =
            "OPT_SLAVE_FAILOVER cannot be changed while keys are watched; call unwatch() first";
    } else if (valkey_glide_client_pinned(valkey_glide->glide_client)) {
        refusal = "OPT_SLAVE_FAILOVER cannot be changed while a command runs on the client";
    } else {
        char client_key[32];
        snprintf(client_key,
                 sizeof(client_key),
                 "%lu",
                 (unsigned long) (uintptr_t) valkey_glide->glide_client);
        if (valkey_glide->raw_subscribed || find_pubsub_callback(client_key)) {
            refusal = "OPT_SLAVE_FAILOVER cannot be changed while subscribed";
        }
    }
    if (refusal) {
        connection_request__connection_request__free_unpacked(conn_req, NULL);
        valkey_glide_set_last_error(valkey_glide, refusal);
        return false;
    }

    conn_req->read_from    = read_from;
    size_t   request_len   = connection_request__connection_request__get_packed_size(conn_req);
    uint8_t* request_bytes = emalloc(request_len);
    connection_request__connection_request__pack(conn_req, request_bytes);
    connection_request__connection_request__free_unpacked(conn_req, NULL);

    ClientType client_type = {.tag = SyncClient};

    /* Reuse the object's resolver slot; it is tied to the PHP callable, not to the core client */
    /* And its credential provider: the request has the IAM config but not the callable */
    const ConnectionResponse* conn_resp = create_core_client(request_bytes,
                                                             request_len,
                                                             &client_type,
                                                             valkey_glide->resolver_cb,
                                                             valkey_glide->credential_provider);

    /* The resolver may have closed this client while it ran, queueing the resolver the new
     * client uses: close the new client before the queue frees it */
    if (!valkey_glide->glide_client) {
        if (conn_resp && !conn_resp->connection_error_message) {
            close_glide_client(conn_resp->conn_ptr);
        }
        if (conn_resp) {
            free_connection_response((ConnectionResponse*) conn_resp);
        }
        efree(request_bytes);
        valkey_glide_run_deferred_closes();
        valkey_glide_set_last_error(valkey_glide, "OPT_SLAVE_FAILOVER: client is closed");
        return false;
    }

    /* The resolver may have closed other clients while it ran. Closing them releases their
     * callables, whose destructors can close this client, so only close them once the new
     * client is installed or gone: that close then also closes it before freeing the resolver */
    if (!conn_resp) {
        valkey_glide_set_last_error(valkey_glide,
                                    "OPT_SLAVE_FAILOVER: failed to create client: no connection "
                                    "response");
        efree(request_bytes);
        valkey_glide_run_deferred_closes();
        return false;
    }
    if (conn_resp->connection_error_message) {
        VALKEY_LOG_ERROR("set_slave_failover", conn_resp->connection_error_message);
        valkey_glide_set_last_error(valkey_glide, conn_resp->connection_error_message);
        free_connection_response((ConnectionResponse*) conn_resp);
        efree(request_bytes);
        valkey_glide_run_deferred_closes();
        return false;
    }

    close_glide_client(valkey_glide->glide_client);
    valkey_glide->glide_client = conn_resp->conn_ptr;
    free_connection_response((ConnectionResponse*) conn_resp);
    /* close_glide_client() untracked the old handle; OPT_PREFIX looks the object up by handle */
    valkey_glide_prefix_track_client(valkey_glide->glide_client, valkey_glide);

    efree(valkey_glide->connection_request);
    valkey_glide->connection_request     = request_bytes;
    valkey_glide->connection_request_len = request_len;
    valkey_glide->opt_slave_failover     = failover;
    valkey_glide->read_from_az           = false;
    valkey_glide_run_deferred_closes();
    return true;
}

/* Custom result processor for SET commands with GET option support */
struct set_result_data {
    int has_get;
};

static int process_set_result(CommandResponse* response, void* output, zval* return_value) {
    struct set_result_data* data = (struct set_result_data*) output;

    if (!response) {
        efree(output);
        return 0;
    }

    switch (response->response_type) {
        case Ok:
            efree(output);
            ZVAL_TRUE(return_value);
            return 1; /* Success */
        case Null:
            efree(output);
            ZVAL_FALSE(return_value);
            return 0; /* Not set (NX/XX condition not met) */
        case String:
            /* GET option returned a value */
            if (data->has_get && response->string_value) {
                char*  old_val     = emalloc(response->string_value_len + 1);
                size_t old_val_len = response->string_value_len;
                if (old_val) {
                    memcpy(old_val, response->string_value, response->string_value_len);
                    (old_val)[response->string_value_len] = '\0';
                }

                ZVAL_STRINGL(return_value, old_val, old_val_len);
                efree(old_val);
            }
            efree(output);
            return 2; /* GET option returned a value */
        default:
            efree(output);
            ZVAL_FALSE(return_value);
            return 0; /* Error */
    }
}

/* Custom result processor for PING command */
int process_ping_result(CommandResponse* response, void* output, zval* return_value) {
    struct {
        char*  msg;
        size_t msg_len;
    }* string_output = output;

    char*  result;
    size_t result_len;

    if (!response || !string_output) {
        efree(output);
        return 0;
    }
    int status = 0; /* 1 = success, 0 = failure */
    if (response->response_type == Ok) {
        /* PONG response with no message */
        result     = estrdup("PONG");
        result_len = 4;
        status     = 1;
    } else if (response->response_type == String) {
        /* PING with message - echo the message back */
        if (response->string_value_len == 0) {
            result = emalloc(1);
            if (result) {
                (result)[0] = '\0';
            }
            result_len = 0;
        } else {
            result = emalloc(response->string_value_len + 1);
            if (result) {
                memcpy(result, response->string_value, response->string_value_len);
                (result)[response->string_value_len] = '\0';
            }
            result_len = response->string_value_len;
        }
        status = result ? 1 : 0;
    } else if (response->response_type == Null) {
        result     = NULL;
        result_len = 0;
        status     = 0;
    }
    if (status == 1) {
        if (response != NULL) {
            /* Check if message was provided */
            int has_message = (string_output->msg != NULL && string_output->msg_len > 0);

            /* If no message was provided and response is "PONG", return true */
            if (!has_message && result_len == 4 && strncmp(result, "PONG", 4) == 0) {
                efree(result);
                ZVAL_TRUE(return_value);
                status = 1;
            } else {
                /* Otherwise, return the actual response string */
                ZVAL_STRINGL(return_value, result, result_len);
                efree(result);
                status = 1;
            }
        } else {
            /* Success but no response (should return TRUE for PONG) */
            ZVAL_TRUE(return_value);
            status = 1;
        }
    }
    efree(output);
    return status;
}

/* These functions are now defined in command_response.c */

/* Execute a BITCOUNT command using the Valkey Glide client */
int execute_bitcount_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    zend_long            start = 0, end = -1;
    zend_bool            bybit = 0;

    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Os|llb", &object, ce, &key, &key_len, &start, &end, &bybit) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Execute using core framework */
    core_command_args_t args = {0};
    args.glide_client        = valkey_glide->glide_client;
    args.cmd_type            = BitCount;
    args.key                 = key;
    args.key_len             = key_len;

    /* Set range options */
    args.options.start     = start;
    args.options.end       = end;
    args.options.has_range = 1;
    args.options.bybit     = bybit;

    if (execute_core_command(valkey_glide, &args, NULL, process_core_int_result, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }


        return 1;
    }

    return 0;
}

/* Execute a BITOP command using the Valkey Glide client */
int execute_bitop_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char *               op = NULL, *key = NULL;
    size_t               op_len, key_len;
    zval*                keys       = NULL;
    int                  keys_count = 0;

    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Oss*", &object, ce, &op, &op_len, &key, &key_len, &keys, &keys_count) ==
        FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    zval keys_array;
    array_init_size(&keys_array, keys_count);

    for (int i = 0; i < keys_count; i++) {
        zval copy;
        ZVAL_COPY(&copy, &keys[i]);
        add_next_index_zval(&keys_array, &copy);
    }


    /* Execute using core framework */
    core_command_args_t args = {0};
    args.glide_client        = valkey_glide->glide_client;
    args.cmd_type            = BitOp;
    args.key                 = key; /* destination key */
    args.key_len             = key_len;

    /* Add operation as first argument */
    args.args[0].type                  = CORE_ARG_TYPE_STRING;
    args.args[0].data.string_arg.value = op;
    args.args[0].data.string_arg.len   = op_len;

    /* Add source keys as array argument (no limit on number of keys) */
    args.args[1].type                 = CORE_ARG_TYPE_ARRAY;
    args.args[1].data.array_arg.array = &keys_array;
    args.args[1].data.array_arg.count = keys_count;
    args.arg_count                    = 2; /* operation + source keys array */

    int result =
        execute_core_command(valkey_glide, &args, NULL, process_core_int_result, return_value);
    zval_ptr_dtor(&keys_array);

    if (result) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 1;
    }

    return 0;
}

/* Execute a BITPOS command using the Valkey Glide client */
int execute_bitpos_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    zend_long            bit, start = 0, end = -1;
    zend_bool            bybit = 0;


    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Osl|llb", &object, ce, &key, &key_len, &bit, &start, &end, &bybit) ==
        FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Execute using core framework */
    core_command_args_t args = {0};
    args.glide_client        = valkey_glide->glide_client;
    args.cmd_type            = BitPos;
    args.key                 = key;
    args.key_len             = key_len;

    /* Add bit value argument */
    args.args[0].type                = CORE_ARG_TYPE_LONG;
    args.args[0].data.long_arg.value = bit;
    args.arg_count                   = 1;

    /* Set range options */
    args.options.start     = start;
    args.options.end       = end;
    args.options.has_range = 1;
    args.options.bybit     = bybit;

    if (execute_core_command(valkey_glide, &args, NULL, process_core_int_result, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }


        return 1;
    }

    return 0;
}

/* Execute a SET command using the Valkey Glide client */
int execute_set_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    zval *               z_value, *z_expire = NULL, *z_opts = NULL;
    char *               key = NULL, *val = NULL;
    size_t               key_len, val_len;
    double               expire     = 0;
    zend_long            expire_int = 0;
    zval*  z_set_opts  = NULL; /* Will hold our options either from z_expire or z_opts */
    int    free_val    = 0;    /* Flag to track if we need to free val */
    char*  old_val     = NULL; /* For storing GET response */
    size_t old_val_len = 0;

    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Osz|za", &object, ce, &key, &key_len, &z_value, &z_expire, &z_opts) ==
        FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Check if expire parameter was provided */
    if (z_expire != NULL) {
        switch (Z_TYPE_P(z_expire)) {
            case IS_DOUBLE:
                /* Double - use as timeout */
                expire     = Z_DVAL_P(z_expire);
                expire_int = (zend_long) expire;
                break;
            case IS_LONG:
                /* Long - use as timeout */
                expire     = (double) Z_LVAL_P(z_expire);
                expire_int = Z_LVAL_P(z_expire);
                break;
            case IS_ARRAY:
                /* Array - use as options */
                z_set_opts = z_expire;
                break;
            case IS_NULL:
                /* NULL - ignore */
                break;
            default:
                /* Not a supported type - return false */
                return 0;
        }
    }

    /* If options were passed in z_opts, use those instead */
    if (z_opts != NULL && Z_TYPE_P(z_opts) == IS_ARRAY) {
        z_set_opts = z_opts;
    }

    /* Convert value based on its type */
    switch (Z_TYPE_P(z_value)) {
        case IS_STRING:
            /* It's already a string, use directly */
            val     = Z_STRVAL_P(z_value);
            val_len = Z_STRLEN_P(z_value);
            break;
        case IS_LONG:
            /* Convert integer to string */
            val      = long_to_string(Z_LVAL_P(z_value), &val_len);
            free_val = 1;  // We'll need to free this
            break;
        case IS_DOUBLE:
            /* Convert float to string as PHP does */
            val      = double_to_php_string(Z_DVAL_P(z_value), &val_len);
            free_val = 1;  // We'll need to free this
            break;
        case IS_TRUE:
            /* Convert boolean TRUE to "1" */
            val      = estrdup("1");
            val_len  = 1;
            free_val = 1;
            break;
        case IS_FALSE:
            /* Convert boolean FALSE to "0" */
            val      = estrdup("0");
            val_len  = 1;
            free_val = 1;
            break;
        case IS_NULL:
            /* Convert NULL to empty string */
            val      = estrdup("");
            val_len  = 0;
            free_val = 1;
            break;
        default:
            /* Unsupported type */
            return 0;
    }

    /* Check if conversion succeeded */
    if (!val) {
        return 0;
    }

    /* Execute the SET command using the internal helper function */
    int result = execute_set_command_internal(valkey_glide,
                                              key,
                                              key_len,
                                              val,
                                              val_len,
                                              expire_int,
                                              z_set_opts,
                                              &old_val,
                                              &old_val_len,
                                              return_value);

    /* Free the allocated string if needed */
    if (free_val) {
        efree(val);
    }

    /* Check for batch mode after successful execution */
    if (result) {
        if (valkey_glide->is_in_batch_mode) {
            /* Clean up old_val if it was allocated */
            if (old_val) {
                efree(old_val);
            }
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
        }
        return 1;
    }


    return 0; /* Should not reach here, but just in case */
}

/* Execute a SET command using the Valkey Glide client - INTERNAL HELPER FUNCTION */
int execute_set_command_internal(valkey_glide_object* valkey_glide,
                                 const char*          key,
                                 size_t               key_len,
                                 const char*          val,
                                 size_t               val_len,
                                 long                 expire,
                                 zval*                opts,
                                 char**               old_val,
                                 size_t*              old_val_len,
                                 zval*                return_value) {
    core_command_args_t args = {0};
    args.cmd_type            = Set;
    args.key                 = key;
    args.key_len             = key_len;
    args.raw_options         = opts;

    /* Add value argument */
    args.args[0].type                  = CORE_ARG_TYPE_STRING;
    args.args[0].data.string_arg.value = val;
    args.args[0].data.string_arg.len   = val_len;
    args.arg_count                     = 1;

    /* Parse options */
    if (opts) {
        if (parse_set_options(opts, &args.options) == 0) {
            /* If parsing failed, return error */
            return 0;
        }
    }

    /* Read the handle after parsing: an error handler run by it may have closed the client */
    args.glide_client = valkey_glide->glide_client;
    if (!args.glide_client) {
        return 0;
    }

    /* Set expire if provided */
    if (expire > 0) {
        args.options.expire_seconds = expire;
        args.options.has_expire     = 1;
    }

    /* Prepare result data for GET option */
    struct set_result_data* result_data = emalloc(sizeof(struct set_result_data));
    result_data->has_get                = args.options.get_old_value;

    int status =
        execute_core_command(valkey_glide, &args, result_data, process_set_result, return_value);
    if (status && valkey_glide->is_in_batch_mode) {
        valkey_glide_batch_own_result(valkey_glide, result_data, valkey_glide_batch_efree_result);
    }
    return status;
}

/* Execute a SETEX command using the Valkey Glide client */
int execute_setex_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char *               key = NULL, *val = NULL;
    size_t               key_len, val_len;
    zend_long            expire;

    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Osls", &object, ce, &key, &key_len, &expire, &val, &val_len) ==
        FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Call execute_set_command_internal with expire in seconds (EX) and no special options */
    int result = execute_set_command_internal(
        valkey_glide, key, key_len, val, val_len, expire, NULL, NULL, NULL, return_value);

    if (result == 1) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
        }

        return 1;
    } else {
        return 0;
    }
}

/* Execute a PSETEX command using the Valkey Glide client */
int execute_psetex_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char *               key = NULL, *val = NULL;
    size_t               key_len, val_len;
    zend_long            expire;

    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Osls", &object, ce, &key, &key_len, &expire, &val, &val_len) ==
        FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Create options array for PX option */
    zval options;
    array_init(&options);

    /* Add PX option with expire value */
    add_assoc_long_ex(&options, "PX", sizeof("PX") - 1, expire);

    /* Call execute_set_command_internal with the PX option */
    int result = execute_set_command_internal(
        valkey_glide, key, key_len, val, val_len, 0, &options, NULL, NULL, return_value);

    /* Clean up options array */
    zval_ptr_dtor_nogc(&options);

    if (result == 1) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
        }

        return 1;
    } else {
        return 0;
    }
}

/* Execute a SETNX command using the Valkey Glide client */
int execute_setnx_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char *               key = NULL, *val = NULL;
    size_t               key_len, val_len;

    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Oss", &object, ce, &key, &key_len, &val, &val_len) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Create options array for NX option */
    zval options;
    array_init(&options);

    /* Add NX option as a numeric index */
    zval nx_option;
    ZVAL_STRING(&nx_option, "NX");
    add_next_index_zval(&options, &nx_option);

    /* Call execute_set_command_internal with the NX option and no expiration */
    int result = execute_set_command_internal(
        valkey_glide, key, key_len, val, val_len, 0, &options, NULL, NULL, return_value);

    /* Clean up options array */
    zval_ptr_dtor_nogc(&options);

    if (result == 1) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
        }
        return 1;
    } else {
        return 0;
    }
}

/* A running method call, with the client it started with (NULL for the methods that create one)
 * and the Fiber it runs in. That client is held: closing it waits for the call, unless suspended.
 * Calls in different Fibers can return in any order, so each is unlinked on its own. */
struct valkey_glide_call {
    valkey_glide_object*      object;
    const void*               handle;
    void*                     fiber;
    bool                      suspended;
    bool                      sent;           /* a command was sent or allowed */
    bool                      blocked;        /* a command was refused */
    zend_object*              user_exception; /* pending when a command was refused */
    struct valkey_glide_call* prev;
    struct valkey_glide_call* next;
};

ZEND_TLS valkey_glide_call_t* g_calls      = NULL; /* newest first */
ZEND_TLS valkey_glide_call_t* g_calls_free = NULL; /* popped records, reused */

/* A postponed close of a core client (with its resolver), or release of a cache ID. Closes from a
 * resolver callable run after the core call that ran it (create_client(), or a lazy client's first
 * command or batch), those of a held client after its call, else at request shutdown.
 * A bailout out of a callable leaves the core's runtime context entered, so a
 * close after it still does not wait; that path is undefined anyway, since
 * the longjmp crosses Rust frames */
typedef struct deferred_close {
    const void*             glide_client; /* NULL for none */
    bool                    close;
    AddressResolverCallback resolver_cb;
    char*                   cache_id;
    pid_t                   pid;
    struct deferred_close*  next;
} deferred_close_t;

ZEND_TLS deferred_close_t* g_deferred_closes = NULL;

bool valkey_glide_client_pinned(const void* glide_client) {
    for (valkey_glide_call_t* call = g_calls; glide_client && call; call = call->next) {
        if (call->handle == glide_client && !call->suspended) {
            return true;
        }
    }
    return false;
}

/* The object's innermost call in the running Fiber */
static valkey_glide_call_t* innermost_call(const valkey_glide_object* valkey_glide) {
    for (valkey_glide_call_t* call = g_calls; call; call = call->next) {
        if (call->object == valkey_glide && call->fiber == EG(current_fiber_context)) {
            return call;
        }
    }
    return NULL;
}

valkey_glide_call_t* valkey_glide_call_push(valkey_glide_object* valkey_glide,
                                            const void*          glide_client) {
    valkey_glide_call_t* call = g_calls_free;
    if (call) {
        g_calls_free = call->next;
    } else {
        call = emalloc(sizeof(*call));
    }
    call->object         = valkey_glide;
    call->handle         = glide_client;
    call->fiber          = EG(current_fiber_context);
    call->suspended      = false;
    call->sent           = false;
    call->blocked        = false;
    call->user_exception = NULL;
    call->prev           = NULL;
    call->next           = g_calls;
    if (g_calls) {
        g_calls->prev = call;
    }
    g_calls = call;
    return call;
}

bool valkey_glide_call_pop(valkey_glide_call_t* call) {
    if (call->prev) {
        call->prev->next = call->next;
    } else {
        g_calls = call->next;
    }
    if (call->next) {
        call->next->prev = call->prev;
    }
    /* Closed or replaced before the call sent anything, as when a handler returns early */
    bool lost    = call->handle && call->object->glide_client != call->handle;
    bool blocked = call->blocked || (lost && !call->sent);
    /* A refused command makes its handler fail with its own exception, which the closed client
     * replaces. An exception pending before the refusal is the user's and stays the outcome */
    if (call->user_exception) {
        if (EG(exception) && EG(exception) != call->user_exception) {
            zend_clear_exception();
            zend_throw_exception_internal(call->user_exception);
        } else {
            OBJ_RELEASE(call->user_exception);
        }
    } else if (call->blocked && EG(exception)) {
        zend_clear_exception();
    }
    /* A kept persistent client the object let go of stayed tracked while held */
    if (lost && !valkey_glide_client_pinned(call->handle) &&
        valkey_glide_prefix_find_object(call->handle) == call->object) {
        valkey_glide_prefix_untrack_client(call->handle);
    }
    call->next   = g_calls_free;
    g_calls_free = call;
    if (g_deferred_closes) {
        valkey_glide_run_deferred_closes();
    }
    return blocked;
}

void valkey_glide_call_adopt(valkey_glide_object* valkey_glide) {
    valkey_glide_call_t* call = innermost_call(valkey_glide);
    if (call) {
        call->handle = valkey_glide->glide_client;
    }
}

void valkey_glide_call_suspend(const void* glide_client, bool suspended) {
    for (valkey_glide_call_t* call = g_calls; call; call = call->next) {
        if (call->handle == glide_client && call->suspended != suspended &&
            call->fiber == EG(current_fiber_context)) {
            call->suspended = suspended;
            break;
        }
    }
    if (suspended && g_deferred_closes) {
        valkey_glide_run_deferred_closes();
    }
}

bool valkey_glide_client_blocked(const void* glide_client) {
    if (!g_calls) {
        return false;
    }
    valkey_glide_object* valkey_glide = valkey_glide_prefix_find_object(glide_client);
    valkey_glide_call_t* call         = valkey_glide ? innermost_call(valkey_glide) : NULL;
    if (!call || !call->handle) {
        return false;
    }
    if (valkey_glide->glide_client != glide_client || call->handle != glide_client) {
        if (!EG(exception)) {
            call->blocked = true;
        } else if (!call->user_exception) {
            call->user_exception = EG(exception);
            GC_ADDREF(call->user_exception);
        }
        return true;
    }
    call->sent = true;
    return false;
}

static void free_calls(valkey_glide_call_t** list) {
    while (*list) {
        valkey_glide_call_t* next = (*list)->next;
        efree(*list);
        *list = next;
    }
}

/* Drops the calls a bailout left, and the reused records */
void valkey_glide_calls_reset(void) {
    free_calls(&g_calls);
    free_calls(&g_calls_free);
}

static void defer_close(const void* glide_client, AddressResolverCallback resolver_cb) {
    deferred_close_t* deferred = emalloc(sizeof(*deferred));
    deferred->glide_client     = glide_client;
    deferred->close            = true;
    deferred->resolver_cb      = resolver_cb;
    deferred->cache_id         = NULL;
    deferred->pid              = getpid();
    deferred->next             = g_deferred_closes;
    g_deferred_closes          = deferred;
}

void valkey_glide_defer_cache_release(const void* glide_client, char* cache_id) {
    defer_close(glide_client, NULL);
    g_deferred_closes->close    = false;
    g_deferred_closes->cache_id = cache_id;
}

static void close_glide_client_now(const void* glide_client) {
    valkey_glide_prefix_untrack_client(glide_client);
    /* Close the client using the close_client function from glide_bindings.h */
    close_client(glide_client);
}

/* Function to close a Valkey Glide client */
void close_glide_client(const void* glide_client) {
    /* Check if client is valid */
    if (!glide_client) {
        return;
    }
    if (valkey_glide_client_pinned(glide_client)) {
        defer_close(glide_client, NULL);
        return;
    }
    close_glide_client_now(glide_client);
}

void valkey_glide_run_deferred_closes(void) {
    if (valkey_glide_resolver_in_callable() || valkey_glide_credential_in_callable()) {
        return;
    }
    /* Closing can run PHP code that changes the list: rescan after each */
    deferred_close_t** link = &g_deferred_closes;
    while (*link) {
        deferred_close_t* cur = *link;
        if (valkey_glide_client_pinned(cur->glide_client)) {
            link = &cur->next;
            continue;
        }
        *link = cur->next;
        /* A forked child does not own the parent's clients */
        if (cur->close && cur->glide_client && cur->pid == getpid()) {
            valkey_glide_resolver_close(cur->resolver_cb);
            close_glide_client_now(cur->glide_client);
        }
        valkey_glide_resolver_release(cur->resolver_cb);
        if (cur->cache_id) {
            valkey_glide_cache_release_id(cur->cache_id);
            efree(cur->cache_id);
        }
        efree(cur);
        link = &g_deferred_closes;
    }
}

bool valkey_glide_connect_cancelled(valkey_glide_object*                valkey_glide,
                                    const ConnectionResponse*           conn_resp,
                                    AddressResolverCallback             resolver_cb,
                                    valkey_glide_credential_provider_t* provider) {
    if (!valkey_glide->closed_while_connecting) {
        return false;
    }
    close_glide_client(conn_resp->conn_ptr);
    valkey_glide_resolver_release(resolver_cb);
    valkey_glide_credential_provider_free(provider);
    free_connection_response((ConnectionResponse*) conn_resp);
    zend_throw_exception(get_valkey_glide_exception_ce(), VALKEY_GLIDE_CLOSED_WHILE_CONNECTING, 0);
    return true;
}

void valkey_glide_close_client(valkey_glide_object* valkey_glide) {
    const void* glide_client = NULL;
    /* Freeing the provider below can run its callable's destructor */
    bool closing          = valkey_glide->closing;
    valkey_glide->closing = true;
    if (valkey_glide->glide_client && valkey_glide->client_pid == getpid()) {
        glide_client = valkey_glide->glide_client;
    }
    /* A held client keeps its resolver until it is closed */
    bool pinned = glide_client && valkey_glide_client_pinned(glide_client);
    if (!pinned) {
        /* A resolver call racing with the close falls back to the original address */
        valkey_glide_resolver_close(valkey_glide->resolver_cb);
    }
    valkey_glide->glide_client = NULL;
    /* The snapshot goes now: a core call after this gets no credentials. Freed
     * when the callable returns if this runs inside it */
    valkey_glide_credential_provider_t* provider = valkey_glide->credential_provider;
    valkey_glide->credential_provider            = NULL;
    valkey_glide_credential_provider_free(provider);
    /* Inside a resolver callable the core would drop the client without
     * waiting for its threads, which may still call its resolver: close both
     * once no callable runs. The same while a call holds the client, and inside a
     * credential provider callable, which can run before a core call with this client */
    if (valkey_glide_resolver_in_callable() || valkey_glide_credential_in_callable() || pinned) {
        if (glide_client || valkey_glide->resolver_cb) {
            defer_close(glide_client, valkey_glide->resolver_cb);
        }
        valkey_glide->resolver_cb = NULL;
        valkey_glide->closing     = closing;
        return;
    }
    if (glide_client) {
        close_glide_client(glide_client);
    }
    /* close_glide_client() releases our reference to the core client. When it is
     * the last one, the client and its Tokio runtimes are dropped there, which
     * waits for their threads (a forked child never had them), so nothing can
     * call the resolver any more. The core holds no other reference by now; see
     * resolver_cache_free() for that and the other conditions this relies on */
    valkey_glide_resolver_release(valkey_glide->resolver_cb);
    valkey_glide->resolver_cb = NULL;
    valkey_glide->closing     = closing;
}

/* Execute an ECHO command using the Valkey Glide client */
int execute_echo_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    zval*                args       = NULL;
    int                  args_count = 0;
    char*                msg        = NULL;
    size_t               msg_len    = 0;
    zend_bool            is_cluster = (ce == get_valkey_glide_cluster_ce());

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    if (is_cluster && valkey_glide->is_in_batch_mode) {
        /* ECHO cannot be used in batch mode */
        return 0;
    }

    /* Setup core command arguments */
    core_command_args_t core_args = {0};
    core_args.glide_client        = valkey_glide->glide_client;
    core_args.cmd_type            = Echo;
    core_args.is_cluster          = is_cluster;

    if (is_cluster) {
        /* Parse parameters for cluster - first parameter is route, second is message */
        if (zend_parse_method_parameters(argc, object, "O*", &object, ce, &args, &args_count) ==
            FAILURE) {
            return 0;
        }

        if (args_count < 2) {
            /* Need both route and message parameters */
            return 0;
        }

        /* Set up routing */
        core_args.has_route   = 1;
        core_args.route_param = &args[0];

        /* Get message parameter */
        zval* message = &args[1];
        if (Z_TYPE_P(message) == IS_STRING) {
            msg     = Z_STRVAL_P(message);
            msg_len = Z_STRLEN_P(message);
        } else {
            /* Convert to string if needed */
            convert_to_string(message);
            msg     = Z_STRVAL_P(message);
            msg_len = Z_STRLEN_P(message);
        }
    } else {
        /* Non-cluster case - parse message parameter only */
        if (zend_parse_method_parameters(argc, object, "Os", &object, ce, &msg, &msg_len) ==
            FAILURE) {
            return 0;
        }
    }

    /* Add message argument to core framework */
    core_args.args[0].type                  = CORE_ARG_TYPE_STRING;
    core_args.args[0].data.string_arg.value = msg;
    core_args.args[0].data.string_arg.len   = msg_len;
    core_args.arg_count                     = 1;


    /* Execute using unified core framework */
    if (execute_core_command(
            valkey_glide, &core_args, NULL, process_core_string_result, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            /* Note: output will be freed later in process_core_string_result */
            ZVAL_COPY(return_value, object);
            return 1;
        }

        return 1;
    }
    return 0;
}

/* Execute a PING command using the Valkey Glide client */
int execute_ping_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    zval*                args         = NULL;
    int                  args_count   = 0;
    char*                msg          = NULL;
    size_t               msg_len      = 0;
    char*                response     = NULL;
    size_t               response_len = 0;
    zend_bool            is_cluster   = (ce == get_valkey_glide_cluster_ce());

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    if (is_cluster && valkey_glide->is_in_batch_mode) {
        /* Ping cannot be used in batch mode */
        return 0;
    }


    /* Setup core command arguments */
    core_command_args_t core_args = {0};
    core_args.glide_client        = valkey_glide->glide_client;
    core_args.cmd_type            = Ping;
    core_args.is_cluster          = is_cluster;

    if (is_cluster) {
        /* Parse parameters for cluster - first parameter is route, optional second is message */
        if (zend_parse_method_parameters(argc, object, "O*", &object, ce, &args, &args_count) ==
            FAILURE) {
            return 0;
        }

        if (args_count == 0) {
            /* Need at least the route parameter */
            return 0;
        }

        /* Set up routing */
        core_args.has_route   = 1;
        core_args.route_param = &args[0];

        /* Get optional message parameter */
        if (args_count > 1) {
            zval* message = &args[1];
            if (Z_TYPE_P(message) == IS_STRING) {
                msg     = Z_STRVAL_P(message);
                msg_len = Z_STRLEN_P(message);
            } else {
                /* Convert to string if needed */
                convert_to_string(message);
                msg     = Z_STRVAL_P(message);
                msg_len = Z_STRLEN_P(message);
            }
        }
    } else {
        /* Non-cluster case - parse optional message parameter */
        if (zend_parse_method_parameters(argc, object, "O|s", &object, ce, &msg, &msg_len) ==
            FAILURE) {
            return 0;
        }
    }

    /* Add optional message argument to core framework */
    if (msg && msg_len > 0) {
        core_args.args[0].type                  = CORE_ARG_TYPE_STRING;
        core_args.args[0].data.string_arg.value = msg;
        core_args.args[0].data.string_arg.len   = msg_len;
        core_args.arg_count                     = 1;
    }

    /* Use ping result processor */

    struct {
        char*  msg;
        size_t msg_len;
    }* output       = emalloc(sizeof(*output));
    output->msg     = msg;
    output->msg_len = msg_len;

    /* Execute using unified core framework */
    if (execute_core_command(valkey_glide, &core_args, output, process_ping_result, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            valkey_glide_batch_own_result(valkey_glide, output, valkey_glide_batch_efree_result);
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }

        return 1;
    }

    /* Error or empty response */
    return 0;
}

#define _NL "\r\n"


static void valkey_glide_parse_info_response(char* response, size_t response_len, zval* z_ret) {
    ZVAL_FALSE(z_ret);

    if (!response || response_len == 0) {
        return;
    }

    /* Create a null-terminated copy of the response to ensure safe string operations */
    char* safe_response = emalloc(response_len + 1);
    if (!safe_response) {
        return;
    }

    memcpy(safe_response, response, response_len);
    safe_response[response_len] = '\0';

    char* p1;
    char* s1 = NULL;

    if ((p1 = php_strtok_r(safe_response, _NL, &s1)) != NULL) {
        array_init(z_ret);
        do {
            /* Skip comment lines */
            if (*p1 == '#') {
                continue;
            }

            /* Find the colon separator */
            char* p = strchr(p1, ':');
            if (p != NULL) {
                char* value_start = p + 1;

                /* Calculate the key length */
                size_t key_len = p - p1;

                /* Skip if key is empty */
                if (key_len == 0) {
                    continue;
                }

                /* Calculate value length safely */
                size_t value_len = strlen(value_start);

                /* Process the value */
                if (value_len > 0) {
                    zend_uchar type;
                    zend_long  lval;
                    double     dval;

                    type = is_numeric_string(value_start, value_len, &lval, &dval, 0);
                    switch (type) {
                        case IS_LONG:
                            add_assoc_long_ex(z_ret, p1, key_len, lval);
                            break;
                        case IS_DOUBLE:
                            add_assoc_double_ex(z_ret, p1, key_len, dval);
                            break;
                        default:
                            add_assoc_stringl_ex(z_ret, p1, key_len, value_start, value_len);
                            break;
                    }
                } else {
                    /* Empty value - add as empty string */
                    add_assoc_stringl_ex(z_ret, p1, key_len, "", 0);
                }
            }
        } while ((p1 = php_strtok_r(NULL, _NL, &s1)) != NULL);
    }

    /* Free the safe copy */
    efree(safe_response);
}


/* Helper function to process INFO command sections into argument arrays */
static int process_info_sections(
    zval* args, int start_idx, int count, uintptr_t** cmd_args, unsigned long** cmd_args_len) {
    if (count == 0) {
        *cmd_args     = NULL;
        *cmd_args_len = NULL;
        return 0;
    }

    /* Allocate argument arrays */
    *cmd_args     = (uintptr_t*) emalloc(count * sizeof(uintptr_t));
    *cmd_args_len = (unsigned long*) emalloc(count * sizeof(unsigned long));

    /* Process each section argument */
    for (int i = 0; i < count; i++) {
        zval* section = &args[start_idx + i];

        zend_string* sec   = zval_get_string((zval*) section);
        char*        str   = estrndup(ZSTR_VAL(sec), ZSTR_LEN(sec));
        size_t       len   = ZSTR_LEN(sec);
        (*cmd_args)[i]     = (uintptr_t) str;
        (*cmd_args_len)[i] = len;
        zend_string_release(sec);
    }

    return count;
}

/* Custom result processor for INFO command - handles both single and multi-node responses */
int process_info_result(CommandResponse* response, void* output, zval* return_value) {
    if (!response) {
        return 0;
    }

    if (response->response_type == String) {
        /* Single node response - parse INFO string into associative array */
        valkey_glide_parse_info_response(
            response->string_value, response->string_value_len, return_value);
        return 1;
    } else {
        /* Multi-node response (cluster with AllNodes routing) */
        zval temp_result;
        command_response_to_zval(response, &temp_result, COMMAND_RESPONSE_NOT_ASSOSIATIVE, false);
        /* AllNodes routing - array of responses */
        array_init(return_value);
        HashTable* ht = Z_ARRVAL(temp_result);
        zval*      entry;
        int        index        = 0;
        char*      current_node = NULL;
        int        current_port = 0;

        ZEND_HASH_FOREACH_VAL(ht, entry) {
            if (Z_TYPE_P(entry) == IS_STRING) {
                zval parsed_info;
                valkey_glide_parse_info_response(
                    Z_STRVAL_P(entry), Z_STRLEN_P(entry), &parsed_info);
                add_next_index_zval(return_value, &parsed_info);
            }
        }
        ZEND_HASH_FOREACH_END();
        zval_ptr_dtor(&temp_result);
        return 1;
    }
    return 0;
}

/* Execute an INFO command using the Valkey Glide client - WITH BATCH SUPPORT */
int execute_info_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    zval*                args         = NULL;
    int                  args_count   = 0;
    CommandResult*       cmd_result   = NULL;
    uintptr_t*           cmd_args     = NULL;
    unsigned long*       cmd_args_len = NULL;

    zend_bool is_cluster = (ce == get_valkey_glide_cluster_ce());

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }
    if (is_cluster && valkey_glide->is_in_batch_mode) {
        /* INFO cannot be used in batch mode with cluster */
        return 0;
    }

    /* Parse parameters */
    if (zend_parse_method_parameters(argc, object, "O*", &object, ce, &args, &args_count) ==
        FAILURE) {
        return 0;
    }

    /* Check if we're in batch mode */
    if (valkey_glide->is_in_batch_mode) {
        /* In batch mode, buffer the command instead of executing it */
        int section_count = is_cluster ? (args_count - 1) : args_count;
        int start_idx     = is_cluster ? 1 : 0;

        /* Process sections using helper function */
        int processed_args =
            process_info_sections(args, start_idx, section_count, &cmd_args, &cmd_args_len);

        if (processed_args < 0) {
            /* Error in processing */
            return 0;
        }


        /* Buffer the command for batch execution */
        int buffer_result = buffer_command_for_batch(valkey_glide,
                                                     Info,
                                                     cmd_args,
                                                     cmd_args_len,
                                                     processed_args,
                                                     NULL, /* result_ptr */
                                                     process_info_result);

        /* Free the argument arrays */
        for (int i = 0; i < section_count; i++) {
            efree((char*) (cmd_args[i]));
        }

        if (cmd_args)
            efree(cmd_args);
        if (cmd_args_len)
            efree(cmd_args_len);

        if (buffer_result) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 0;
    }

    /* Non-batch mode execution */
    if (is_cluster) {
        if (args_count == 0) {
            /* Need at least the route parameter */
            return 0;
        }

        /* Process sections (if any) using helper function */
        int section_count = args_count - 1; /* Subtract 1 for route parameter */
        int processed_args =
            process_info_sections(args, 1, section_count, &cmd_args, &cmd_args_len);

        if (processed_args < 0) {
            /* Error in processing */
            return 0;
        }

        /* Execute the command with routing */
        cmd_result = execute_command_with_route(valkey_glide->glide_client,
                                                Info,
                                                processed_args,
                                                cmd_args,
                                                cmd_args_len,
                                                &args[0]); /* Route parameter */

        for (int i = 0; i < section_count; i++) {
            efree((char*) (cmd_args[i]));
        }

        /* Free the argument arrays */
        if (cmd_args)
            efree(cmd_args);
        if (cmd_args_len)
            efree(cmd_args_len);

    } else {
        /* Process sections using helper function */
        int processed_args = process_info_sections(args, 0, args_count, &cmd_args, &cmd_args_len);

        if (processed_args < 0) {
            /* Error in processing */
            return 0;
        }

        /* Execute the command */
        cmd_result = execute_command(
            valkey_glide->glide_client, Info, processed_args, cmd_args, cmd_args_len);

        for (int i = 0; i < args_count; i++) {
            efree((char*) (cmd_args[i]));
        }
        /* Free the argument arrays */
        if (cmd_args)
            efree(cmd_args);
        if (cmd_args_len)
            efree(cmd_args_len);
    }

    /* Process the result */
    if (cmd_result && cmd_result->response != NULL) {
        process_info_result(cmd_result->response, NULL, return_value);
        free_command_result(cmd_result);
        return 1;
    }

    if (cmd_result) {
        valkey_glide_record_command_error(valkey_glide, cmd_result);
        free_command_result(cmd_result);
    }
    return 0;
}

/* Execute a GET command using the Valkey Glide client */
int execute_get_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;

    /* Parse parameters */
    if (zend_parse_method_parameters(argc, object, "Os", &object, ce, &key, &key_len) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Execute using core framework */
    core_command_args_t args = {0};
    args.glide_client        = valkey_glide->glide_client;
    args.cmd_type            = Get;
    args.key                 = key;
    args.key_len             = key_len;

    /* Allocate string result processor on heap for batch support */


    if (execute_core_command(valkey_glide, &args, NULL, process_core_string_result, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            /* Note: output will be freed later in process_core_string_result */
            ZVAL_COPY(return_value, object);
            return 1;
        }

        return 1;
    }

    return 0;
}

/* Execute a RANDOMKEY command using the Valkey Glide client */
int execute_randomkey_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    zval*                args       = NULL;
    int                  args_count = 0;
    int                  result     = 0;
    zend_bool            is_cluster = (ce == get_valkey_glide_cluster_ce());

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }
    if (is_cluster && valkey_glide->is_in_batch_mode) {
        /* RANDOMKEY cannot be used in batch mode */
        return 0;
    }

    if (is_cluster) {
        /* Parse parameters for cluster - route parameter required */
        if (zend_parse_method_parameters(argc, object, "O*", &object, ce, &args, &args_count) ==
            FAILURE) {
            return 0;
        }

        if (args_count == 0) {
            /* Need the route parameter */
            return 0;
        }

        /* Execute the command with the route bytes */
        CommandResult* cmd_result = execute_command_with_route(
            valkey_glide->glide_client, RandomKey, 0, NULL, NULL, &args[0]);
        valkey_glide_record_command_error(valkey_glide, cmd_result);

        /* Use the generic handler to process the result */
        char*  response     = NULL;
        size_t response_len = 0;
        result              = handle_string_response(cmd_result, &response, &response_len);
        if (result == 1) {
            if (response != NULL) {
                ZVAL_STRINGL(return_value, response, response_len);
                efree(response);
                return 1;
            } else {
                ZVAL_NULL(return_value);
                return 1;
            }
            return 1;
        }
    } else {
        /* Non-cluster case - parse parameters as before */
        if (zend_parse_method_parameters(argc, object, "O", &object, ce) == FAILURE) {
            return 0;
        }

        /* Execute using core framework */
        core_command_args_t core_args = {0};
        core_args.glide_client        = valkey_glide->glide_client;
        core_args.cmd_type            = RandomKey;


        if (execute_core_command(
                valkey_glide, &core_args, NULL, process_core_string_result, return_value)) {
            if (valkey_glide->is_in_batch_mode) {
                /* In batch mode, return $this for method chaining */
                /* Note: output will be freed later in process_core_string_result */
                ZVAL_COPY(return_value, object);
                return 1;
            }

            return 1;
        }
    }

    /* Process the result */
    if (result == 1) {
        return 1;
    }

    /* Error */
    return 0;
}

/* Execute a GETBIT command using the Valkey Glide client */
int execute_getbit_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    zend_long            offset;


    /* Parse parameters */
    if (zend_parse_method_parameters(argc, object, "Osl", &object, ce, &key, &key_len, &offset) ==
        FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Execute using core framework */
    core_command_args_t args = {0};
    args.glide_client        = valkey_glide->glide_client;
    args.cmd_type            = GetBit;
    args.key                 = key;
    args.key_len             = key_len;

    /* Add offset argument */
    args.args[0].type                = CORE_ARG_TYPE_LONG;
    args.args[0].data.long_arg.value = offset;
    args.arg_count                   = 1;

    if (execute_core_command(valkey_glide, &args, NULL, process_core_int_result, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }

        return 1;
    }

    return 0;
}

/* Execute a SETBIT command using the Valkey Glide client */
int execute_setbit_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    zend_long            offset;
    zend_bool            value;


    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Oslb", &object, ce, &key, &key_len, &offset, &value) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Execute using core framework */
    core_command_args_t args = {0};
    args.glide_client        = valkey_glide->glide_client;
    args.cmd_type            = SetBit;
    args.key                 = key;
    args.key_len             = key_len;

    /* Add offset argument */
    args.args[0].type                = CORE_ARG_TYPE_LONG;
    args.args[0].data.long_arg.value = offset;

    /* Add value argument (0 or 1) */
    args.args[1].type                = CORE_ARG_TYPE_LONG;
    args.args[1].data.long_arg.value = value ? 1 : 0;
    args.arg_count                   = 2;

    if (execute_core_command(valkey_glide, &args, NULL, process_core_int_result, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }


        return 1;
    }

    return 0;
}

/* Point keys_array at the keys for DEL/UNLINK without writing to the caller's array, which may be
 * immutable (an opcache literal). An all-string array is borrowed as is. Otherwise the keys are
 * copied into a new array of strings, because argument preparation converts non-string keys in
 * place. Returns true when keys_array owns that copy and must be destroyed. A key that cannot be
 * converted (an object without __toString()) leaves an exception pending; the caller then sends
 * nothing */
static bool borrow_keys_as_strings(HashTable* keys_hash, zval* keys_array) {
    zval* key;
    bool  all_strings = true;

    ZEND_HASH_FOREACH_VAL(keys_hash, key) {
        if (Z_TYPE_P(key) != IS_STRING) {
            all_strings = false;
            break;
        }
    }
    ZEND_HASH_FOREACH_END();

    if (all_strings) {
        ZVAL_ARR(keys_array, keys_hash);
        return false;
    }

    array_init_size(keys_array, zend_hash_num_elements(keys_hash));
    ZEND_HASH_FOREACH_VAL(keys_hash, key) {
        add_next_index_str(keys_array, zval_get_string(key));
        if (EG(exception)) {
            break;
        }
    }
    ZEND_HASH_FOREACH_END();
    return true;
}

/* Run DEL or UNLINK with the keys of one PHP array, through the core framework so the command is
 * queued in multi()/pipeline() and a failure is recorded for getLastError() */
int execute_keys_array_command(valkey_glide_object* valkey_glide,
                               enum RequestType     cmd_type,
                               HashTable*           keys_hash,
                               zval*                object,
                               zval*                return_value) {
    if (!valkey_glide || !valkey_glide->glide_client || !keys_hash ||
        zend_hash_num_elements(keys_hash) <= 0) {
        return 0;
    }

    /* The caller's array may be immutable (an opcache literal) and must not be written to,
     * refcounted or destroyed */
    zval keys_array;
    bool owns_keys = borrow_keys_as_strings(keys_hash, &keys_array);
    if (EG(exception)) {
        zval_ptr_dtor(&keys_array);
        return 0;
    }

    core_command_args_t args = {0};
    args.glide_client        = valkey_glide->glide_client;
    args.cmd_type            = cmd_type;

    args.args[0].type                 = CORE_ARG_TYPE_ARRAY;
    args.args[0].data.array_arg.array = &keys_array;
    args.args[0].data.array_arg.count = zend_hash_num_elements(keys_hash);
    args.arg_count                    = 1;

    int result =
        execute_core_command(valkey_glide, &args, NULL, process_core_int_result, return_value);

    if (owns_keys) {
        zval_ptr_dtor(&keys_array);
    }

    if (result && valkey_glide->is_in_batch_mode) {
        /* In batch mode, return $this for method chaining */
        ZVAL_COPY(return_value, object);
    }
    return result;
}

/* Execute a DEL command using the Valkey Glide client */
int execute_del_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    zval*                keys       = NULL;
    int                  keys_count = 0;
    int                  result     = 0;

    if (zend_parse_method_parameters(argc, object, "O*", &object, ce, &keys, &keys_count) ==
        FAILURE) {
        return 0;
    }

    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    if (keys_count == 1 && Z_TYPE(keys[0]) == IS_ARRAY) {
        result =
            execute_keys_array_command(valkey_glide, Del, Z_ARRVAL(keys[0]), object, return_value);
    } else {
        result =
            execute_multi_key_command(valkey_glide, Del, keys, keys_count, object, return_value);
    }

    /* Both paths already return $this in batch mode */
    return result ? 1 : 0;
}

/* Execute a STRLEN command using the Valkey Glide client */
int execute_strlen_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;


    /* Parse parameters */
    if (zend_parse_method_parameters(argc, object, "Os", &object, ce, &key, &key_len) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Execute using core framework */
    core_command_args_t args = {0};
    args.glide_client        = valkey_glide->glide_client;
    args.cmd_type            = Strlen;
    args.key                 = key;
    args.key_len             = key_len;

    if (execute_core_command(valkey_glide, &args, NULL, process_core_int_result, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }


        return 1;
    }

    return 0;
}

/* Execute a SETRANGE command using the Valkey Glide client */
int execute_setrange_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char *               key = NULL, *val = NULL;
    size_t               key_len, val_len;
    zend_long            offset;


    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Osls", &object, ce, &key, &key_len, &offset, &val, &val_len) ==
        FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Execute using core framework */
    core_command_args_t args = {0};
    args.glide_client        = valkey_glide->glide_client;
    args.cmd_type            = SetRange;
    args.key                 = key;
    args.key_len             = key_len;

    /* Add offset argument */
    args.args[0].type                = CORE_ARG_TYPE_LONG;
    args.args[0].data.long_arg.value = offset;

    /* Add value argument */
    args.args[1].type                  = CORE_ARG_TYPE_STRING;
    args.args[1].data.string_arg.value = val;
    args.args[1].data.string_arg.len   = val_len;
    args.arg_count                     = 2;

    if (execute_core_command(valkey_glide, &args, NULL, process_core_int_result, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }


        return 1;
    }

    return 0;
}

/* Process list elements from LMPOP/BLMPOP response */
static void process_list_elements(struct CommandResponse* elements_resp, zval* elements_array) {
    /* For lists, elements are just values */
    for (int i = 0; i < elements_resp->array_value_len; i++) {
        struct CommandResponse* element = &elements_resp->array_value[i];
        if (element->response_type == String) {
            add_next_index_stringl(
                elements_array, element->string_value, element->string_value_len);
        }
    }
}

/* Process sorted set elements from ZMPOP/BZMPOP response */
static void process_sorted_set_elements(struct CommandResponse* elements_resp,
                                        zval*                   elements_array) {
    /* For sorted sets, elements are pairs of member and score */
    for (int i = 0; i < elements_resp->array_value_len; i += 2) {
        if (i + 1 < elements_resp->array_value_len) {
            struct CommandResponse* member = &elements_resp->array_value[i];
            struct CommandResponse* score  = &elements_resp->array_value[i + 1];

            if (member->response_type == String && score->response_type == String) {
                /* Convert score string to double */
                double score_val = atof(score->string_value);

                /* Add member => score pair to elements array */
                add_assoc_double_ex(
                    elements_array, member->string_value, member->string_value_len, score_val);
            }
        }
    }
}

/* Execute a TTL command using the Valkey Glide client */
int execute_ttl_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;


    /* Parse parameters */
    if (zend_parse_method_parameters(argc, object, "Os", &object, ce, &key, &key_len) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Execute using core framework */
    core_command_args_t args = {0};
    args.glide_client        = valkey_glide->glide_client;
    args.cmd_type            = TTL;
    args.key                 = key;
    args.key_len             = key_len;

    if (execute_core_command(valkey_glide, &args, NULL, process_core_int_result, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }

        return 1;
    }

    return 0;
}

/* Execute a PTTL command using the Valkey Glide client */
int execute_pttl_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;


    /* Parse parameters */
    if (zend_parse_method_parameters(argc, object, "Os", &object, ce, &key, &key_len) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Execute using core framework */
    core_command_args_t args = {0};
    args.glide_client        = valkey_glide->glide_client;
    args.cmd_type            = PTTL;
    args.key                 = key;
    args.key_len             = key_len;

    if (execute_core_command(valkey_glide, &args, NULL, process_core_int_result, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }

        return 1;
    }

    return 0;
}

/* Execute a GETSET command using the Valkey Glide client */
int execute_getset_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char *               key = NULL, *val = NULL;
    size_t               key_len, val_len;
    char*                response     = NULL;
    size_t               response_len = 0;

    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Oss", &object, ce, &key, &key_len, &val, &val_len) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Create a zval array for the GET option */
    zval z_opts;
    array_init(&z_opts);
    add_next_index_string(&z_opts, "GET");

    /* Execute the SET command with GET option using the Glide client */
    int result = execute_set_command_internal(valkey_glide,
                                              key,
                                              key_len,
                                              val,
                                              val_len,
                                              0,       /* No expiry */
                                              &z_opts, /* Use GET option */
                                              &response,
                                              &response_len,
                                              return_value);

    /* Free the zval array */
    zval_ptr_dtor_nogc(&z_opts);

    /* Check for batch mode after successful execution */
    if (result && valkey_glide->is_in_batch_mode) {
        /* Clean up response if it was allocated */
        if (response) {
            efree(response);
        }
        /* In batch mode, return $this for method chaining */
        ZVAL_COPY(return_value, object);
        return 1;
    }

    /* Process the result */
    if ((result == 1 || result == 2) && response != NULL) {
        /* Return the old value */
        //  ZVAL_STRINGL(return_value, response, response_len);
        efree(response);
        return 1;
    } else if (result == 0 || (result == 2 && response == NULL)) {
        /* Key didn't exist */
        //      ZVAL_FALSE(return_value);
        return 1;
    } else {
        /* Error */
        return 0;
    }
}

/* Check if a string value exists in an array */
static int array_has_string_value(HashTable* ht, const char* value, size_t value_len) {
    zval* entry;
    ZEND_HASH_FOREACH_VAL(ht, entry) {
        if (Z_TYPE_P(entry) == IS_STRING && Z_STRLEN_P(entry) == value_len &&
            memcmp(Z_STRVAL_P(entry), value, value_len) == 0) {
            return 1;
        }
    }
    ZEND_HASH_FOREACH_END();
    return 0;
}

static int process_lcs_result(CommandResponse* response, void* output, zval* return_value) {
    int ret_val = 0;
    /* Force Map handling if IDX option was requested, regardless of the response type */
    switch (response->response_type) {
        case String:
            /* If no options were specified, LCS returns the longest common substring as
             * a string */
            command_response_to_zval(
                response, return_value, COMMAND_RESPONSE_NOT_ASSOSIATIVE, false);
            ret_val = 1;
            break;

        case Int:
            /* If LEN option was specified, LCS returns the length as an integer */
            ZVAL_LONG(return_value, response->int_value);
            ret_val = 1;
            break;

        case Map:
            ret_val = command_response_to_zval(
                response, return_value, COMMAND_RESPONSE_NOT_ASSOSIATIVE, false);
            break;


        default:
            VALKEY_LOG_WARN("command_response", "Unexpected default response type");
            /* Unsupported response type */
            ZVAL_FALSE(return_value);
            ret_val = 0;
            break;
    }
    return ret_val;
}

/* Execute an LCS command using the Valkey Glide client */
int execute_lcs_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char *               key1 = NULL, *key2 = NULL;
    size_t               key1_len, key2_len;
    zval*                options = NULL;

    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Oss|a", &object, ce, &key1, &key1_len, &key2, &key2_len, &options) ==
        FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Prepare command arguments */
    unsigned long arg_count = 2; /* key1 + key2 */
    uintptr_t     args[7];       /* Maximum 7 arguments: key1, key2, LEN, IDX, MINMATCHLEN, value,
                                    WITHMATCHLEN */
    unsigned long args_len[7];

    /* First argument: key1 */
    args[0]     = (uintptr_t) key1;
    args_len[0] = key1_len;

    /* Second argument: key2 */
    args[1]     = (uintptr_t) key2;
    args_len[1] = key2_len;

    /* Parse options and flags */
    int  has_len           = 0;
    int  has_idx           = 0;
    int  has_minmatchlen   = 0;
    long minmatchlen_value = 0;
    int  has_withmatchlen  = 0;

    /* Add options if provided */
    if (options && Z_TYPE_P(options) == IS_ARRAY) {
        /* Get option values from associative array */
        zval* z_len = zend_hash_str_find(Z_ARRVAL_P(options), "len", sizeof("len") - 1);
        zval* z_idx = zend_hash_str_find(Z_ARRVAL_P(options), "idx", sizeof("idx") - 1);
        zval* z_minmatchlen =
            zend_hash_str_find(Z_ARRVAL_P(options), "minmatchlen", sizeof("minmatchlen") - 1);
        zval* z_withmatchlen =
            zend_hash_str_find(Z_ARRVAL_P(options), "withmatchlen", sizeof("withmatchlen") - 1);
        /* Check associative array values */
        if (z_len && Z_TYPE_P(z_len) == IS_TRUE) {
            has_len = 1;
        }

        if (z_idx && Z_TYPE_P(z_idx) == IS_TRUE) {
            has_idx = 1;
        }

        if (z_minmatchlen && Z_TYPE_P(z_minmatchlen) == IS_LONG) {
            has_minmatchlen   = 1;
            minmatchlen_value = Z_LVAL_P(z_minmatchlen);
        }

        if (z_withmatchlen && Z_TYPE_P(z_withmatchlen) == IS_TRUE) {
            has_withmatchlen = 1;
        }

        /* ALSO check for string values in indexed array */
        if (!has_len && array_has_string_value(Z_ARRVAL_P(options), "len", 3)) {
            has_len = 1;
        }

        if (!has_idx && array_has_string_value(Z_ARRVAL_P(options), "idx", 3)) {
            has_idx = 1;
        }

        if (!has_withmatchlen && array_has_string_value(Z_ARRVAL_P(options), "withmatchlen", 12)) {
            has_withmatchlen = 1;
        }
    }

    /* Add LEN option if specified */
    if (has_len) {
        args[arg_count]     = (uintptr_t) "LEN";
        args_len[arg_count] = 3;
        arg_count++;
    }

    /* Add IDX option if specified */
    if (has_idx) {
        args[arg_count]     = (uintptr_t) "IDX";
        args_len[arg_count] = 3;
        arg_count++;
    }

    char minmatchlen_str[32];

    /* Add MINMATCHLEN option if specified */
    if (has_minmatchlen) {
        args[arg_count]     = (uintptr_t) "MINMATCHLEN";
        args_len[arg_count] = 11;
        arg_count++;

        /* Add the minmatchlen value */
        size_t minmatchlen_len;
        minmatchlen_len =
            snprintf(minmatchlen_str, sizeof(minmatchlen_str), "%ld", minmatchlen_value);
        minmatchlen_str[minmatchlen_len] = '\0';
        args[arg_count]                  = (uintptr_t) minmatchlen_str;
        args_len[arg_count]              = minmatchlen_len;
        arg_count++;
    }

    /* Add WITHMATCHLEN option if specified */
    if (has_withmatchlen) {
        args[arg_count]     = (uintptr_t) "WITHMATCHLEN";
        args_len[arg_count] = 12;
        arg_count++;
    }

    /* Execute the command */
    CommandResult* cmd_result = NULL;
    /* Check for batch mode */
    if (valkey_glide->is_in_batch_mode) {
        /* Create batch-compatible processor wrapper */
        int res = buffer_command_for_batch(
            valkey_glide, LCS, args, args_len, arg_count, NULL, process_lcs_result);
    } else {
        cmd_result = execute_command(valkey_glide->glide_client,
                                     LCS,       /* command type */
                                     arg_count, /* number of arguments */
                                     args,      /* arguments */
                                     args_len   /* argument lengths */
        );
    }


    /* Process the result based on the response type */
    int ret_val = 0;
    if (valkey_glide->is_in_batch_mode) {
        /* In batch mode, return $this for method chaining */
        ZVAL_COPY(return_value, object);
        ret_val = 1;
    } else {
        /* Check if the command was successful */
        if (!cmd_result) {
            return 0;
        }
        if (cmd_result->response) {
            ret_val = process_lcs_result(cmd_result->response, NULL, return_value);
        } else {
            valkey_glide_record_command_error(valkey_glide, cmd_result);
        }
    }

    /* Free the result */
    free_command_result(cmd_result);

    return ret_val;
}


/* ============================================================================
 * Password Update Functions
 * ========================================================================= */

/**
 * Execute update_connection_password command
 *
 * @param object The ValkeyGlide or ValkeyGlideCluster object
 * @param password The new password (NULL to clear)
 * @param password_len Length of password
 * @param immediate_auth Whether to re-authenticate immediately
 * @param return_value The return value zval
 * @param ce The class entry
 */
void execute_update_connection_password(zval*             object,
                                        const char*       password,
                                        size_t            password_len,
                                        bool              immediate_auth,
                                        zval*             return_value,
                                        zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    zend_bool            is_cluster = (ce != NULL && ce == get_valkey_glide_cluster_ce());

    /* The core takes the password as a NUL-terminated C string, so an embedded NUL would cut it
     * short ("abc\0def" would become "abc") */
    if (memchr(password, '\0', password_len)) {
        const char* message = "Password must not contain NUL bytes.";
        VALKEY_LOG_ERROR("update_connection_password", message);
        zend_throw_exception(get_valkey_glide_exception_ce(), message, 0);
        return;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        VALKEY_LOG_ERROR("update_connection_password",
                         "Invalid client object or client connection handle is NULL");
        zend_throw_exception(get_valkey_glide_exception_ce(),
                             "Invalid client object or client connection handle is NULL",
                             0);
        return;
    }

    /* The password conversion may have replaced the client; these calls use the current one */
    valkey_glide_call_adopt(valkey_glide);
    /* The client's credentials no longer match its persistent key */
    valkey_glide_mark_connection_state_changed(valkey_glide);

    /* With immediate_auth the core stores the password before sending AUTH, so a failed AUTH
     * still leaves the core on the new password. Store it first, so the saved request used to
     * recreate the client follows the core even when AUTH then fails. */
    if (immediate_auth) {
        const void*    sent_to = valkey_glide->glide_client;
        CommandResult* stored  = update_connection_password(sent_to, 0, password, false);
        /* A lazy client's resolver may have closed clients while it ran */
        valkey_glide_run_deferred_closes();
        if (stored && !stored->command_error && stored->response &&
            stored->response->response_type == Ok) {
            update_saved_request_password(valkey_glide, sent_to, password);
        }
        if (stored)
            free_command_result(stored);
        /* The resolver may also have closed this client */
        if (!valkey_glide->glide_client) {
            if (!EG(exception)) {
                zend_throw_exception(get_valkey_glide_exception_ce(),
                                     "Invalid client object or client connection handle is NULL",
                                     0);
            }
            return;
        }
    }

    /* Call FFI function */
    const void*    sent_to = valkey_glide->glide_client;
    CommandResult* result =
        update_connection_password(sent_to,
                                   0, /* request_id - using 0 for synchronous call */
                                   password,
                                   immediate_auth);
    /* A lazy client's resolver may have closed clients while it ran */
    valkey_glide_run_deferred_closes();
    /* An exception a resolver callable's destructor raised is the outcome; the core has the
     * password all the same */
    if (EG(exception)) {
        if (result && !result->command_error && result->response &&
            result->response->response_type == Ok) {
            update_saved_request_password(valkey_glide, sent_to, password);
        }
        if (result) {
            free_command_result(result);
        }
        return;
    }
    /* Check result */
    if (!result) {
        VALKEY_LOG_ERROR("update_connection_password", "FFI call returned NULL result");
        zend_throw_exception(
            get_valkey_glide_exception_ce(), "Failed to update connection password", 0);
        return;
    }

    /* Check for command error */
    if (result->command_error) {
        VALKEY_LOG_ERROR_FMT("update_connection_password",
                             "Command execution failed with error: %s",
                             result->command_error->command_error_message
                                 ? result->command_error->command_error_message
                                 : "Unknown error");
        throw_command_error(result->command_error);
        free_command_result(result);
        return;
    }

    if (!result->response) {
        VALKEY_LOG_ERROR("update_connection_password", "No response received from server");
        free_command_result(result);
        zend_throw_exception(
            get_valkey_glide_exception_ce(), "No response received from server", 0);
        return;
    }

    /* Process response */
    if (result->response->response_type == Ok) {
        update_saved_request_password(valkey_glide, sent_to, password);
        ZVAL_STRING(return_value, "OK");
    } else if (result->response->response_type == Error) {
        VALKEY_LOG_ERROR_FMT(
            "update_connection_password",
            "Server returned error: %s",
            result->response->string_value ? result->response->string_value : "Unknown error");
        zend_throw_exception(
            get_valkey_glide_exception_ce(),
            result->response->string_value ? result->response->string_value : "Unknown error",
            0);
    } else {
        VALKEY_LOG_ERROR_FMT("update_connection_password",
                             "Unexpected response type: %d",
                             result->response->response_type);
        zend_throw_exception(get_valkey_glide_exception_ce(), "Unexpected response from server", 0);
    }

    free_command_result(result);
}

/**
 * Execute refresh_iam_token command
 *
 * @param object The ValkeyGlide or ValkeyGlideCluster object
 * @param return_value The return value zval
 * @param ce The class entry
 */
void execute_refresh_iam_token(zval* object, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        VALKEY_LOG_ERROR("refresh_iam_token",
                         "Invalid client object or client connection handle is NULL");
        zend_throw_exception(get_valkey_glide_exception_ce(),
                             "Invalid client object or client connection handle is NULL",
                             0);
        return;
    }

    /* A custom credential provider is called first, so the new token is signed
     * with the credentials it returns now */
    if (valkey_glide->credential_provider) {
        bool fetched =
            valkey_glide_credential_provider_fetch(valkey_glide->credential_provider, true);
        if (!fetched || !valkey_glide->glide_client) {
            /* The callable failed, or closed the client */
            valkey_glide_run_deferred_closes();
            if (!EG(exception)) {
                zend_throw_exception(get_valkey_glide_exception_ce(), "Client is closed", 0);
            }
            return;
        }
    }

    /* Call FFI function */
    CommandResult* result = refresh_iam_token(valkey_glide->glide_client,
                                              0); /* request_id - using 0 for synchronous call */
    /* A lazy client's resolver may have closed clients while it ran */
    valkey_glide_run_deferred_closes();

    /* Check result */
    if (!result) {
        VALKEY_LOG_ERROR("refresh_iam_token", "FFI call returned NULL result");
        zend_throw_exception(get_valkey_glide_exception_ce(), "Failed to refresh IAM token", 0);
        return;
    }

    /* Check for command error */
    if (result->command_error) {
        VALKEY_LOG_ERROR_FMT("refresh_iam_token",
                             "Command execution failed with error: %s",
                             result->command_error->command_error_message
                                 ? result->command_error->command_error_message
                                 : "Unknown error");
        throw_command_error(result->command_error);
        free_command_result(result);
        return;
    }

    if (!result->response) {
        VALKEY_LOG_ERROR("refresh_iam_token", "No response received from server");
        free_command_result(result);
        zend_throw_exception(
            get_valkey_glide_exception_ce(), "No response received from server", 0);
        return;
    }

    /* Process response */
    if (result->response->response_type == Ok) {
        ZVAL_STRING(return_value, "OK");
    } else if (result->response->response_type == Error) {
        VALKEY_LOG_ERROR_FMT(
            "refresh_iam_token",
            "Server returned error: %s",
            result->response->string_value ? result->response->string_value : "Unknown error");
        zend_throw_exception(
            get_valkey_glide_exception_ce(),
            result->response->string_value ? result->response->string_value : "Unknown error",
            0);
    } else {
        VALKEY_LOG_ERROR_FMT(
            "refresh_iam_token", "Unexpected response type: %d", result->response->response_type);
        zend_throw_exception(get_valkey_glide_exception_ce(), "Unexpected response from server", 0);
    }

    free_command_result(result);
}

/**
 * Execute get_cache_metrics command
 *
 * @param object The ValkeyGlide or ValkeyGlideCluster object
 * @param metrics_type The type of cache metric to retrieve (see CACHE_METRICS_* constants)
 * @param return_value The return value zval
 * @param ce The class entry
 */
void execute_get_cache_metrics(zval*             object,
                               int               metrics_type,
                               zval*             return_value,
                               zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        VALKEY_LOG_ERROR("get_cache_metrics",
                         "Invalid client object or client connection handle is NULL");
        zend_throw_exception(get_valkey_glide_exception_ce(),
                             "Invalid client object or client connection handle is NULL",
                             0);
        return;
    }

    /* Call FFI function */
    CommandResult* result = get_cache_metrics(valkey_glide->glide_client,
                                              0, /* request_id - using 0 for synchronous call */
                                              metrics_type);

    /* Check result */
    if (!result) {
        VALKEY_LOG_ERROR("get_cache_metrics", "FFI call returned NULL result");
        zend_throw_exception(get_valkey_glide_exception_ce(), "Failed to get cache metrics", 0);
        return;
    }

    /* Check for command error */
    if (result->command_error) {
        VALKEY_LOG_ERROR_FMT("get_cache_metrics",
                             "Command execution failed with error: %s",
                             result->command_error->command_error_message
                                 ? result->command_error->command_error_message
                                 : "Unknown error");
        throw_command_error(result->command_error);
        free_command_result(result);
        return;
    }

    if (!result->response) {
        VALKEY_LOG_ERROR("get_cache_metrics", "No response received");
        free_command_result(result);
        zend_throw_exception(
            get_valkey_glide_exception_ce(), "No response received for cache metrics", 0);
        return;
    }

    /* Process response based on type */
    if (result->response->response_type == Float) {
        ZVAL_DOUBLE(return_value, result->response->float_value);
    } else if (result->response->response_type == Int) {
        ZVAL_LONG(return_value, result->response->int_value);
    } else if (result->response->response_type == Error) {
        zend_throw_exception(
            get_valkey_glide_exception_ce(),
            result->response->string_value ? result->response->string_value : "Unknown error",
            0);
    } else {
        zend_throw_exception(
            get_valkey_glide_exception_ce(), "Unexpected response type for cache metrics", 0);
    }

    free_command_result(result);
}
