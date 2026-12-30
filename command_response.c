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

#include "command_response.h"

#include "ext/standard/php_var.h"
#include "include/glide/command_request.pb-c.h"
#include "include/glide/response.pb-c.h"
#include "include/glide_bindings.h"
#include "logger.h"
#include "valkey_glide_commands_common.h"
#include "valkey_glide_otel.h"
#include "valkey_glide_prefix.h"
#include "zend_strtod.h"

#define DEBUG_COMMAND_RESPONSE_TO_ZVAL 0

/* Parse a cluster route from a zval parameter */
typedef struct {
    enum {
        ROUTE_TYPE_KEY,       /* Route by key */
        ROUTE_TYPE_HOST_PORT, /* Route by host:port */
        ROUTE_TYPE_SIMPLE     /* Simple route: "randomNode", "allPrimaries", "allNodes" */
    } type;

    union {
        struct {
            char*  key;
            size_t key_len;
            int    key_allocated; /* Flag to indicate if key was dynamically allocated */
        } key_route;

        struct {
            char* host;
            int   port;
        } host_port_route;

        int simple_route_type; /* Using SimpleRoutes_C enum values */
    } data;
} cluster_route_t;

#define ROUTE_PORT_ERROR "Invalid route: port must be an integer between 1 and 65535"

/* Read a node route's port: an integer, a finite float, or a numeric string, in 1..65535.
 * Anything else is refused without a conversion that could warn: an error handler run by a
 * warning could close the client while the command is being prepared. */
static bool route_port_to_int(zval* port_zv, int* port) {
    zend_long  lval = 0;
    double     dval = 0;
    zend_uchar type = Z_TYPE_P(port_zv);

    if (type == IS_LONG) {
        lval = Z_LVAL_P(port_zv);
    } else if (type == IS_DOUBLE) {
        dval = Z_DVAL_P(port_zv);
    } else if (type == IS_STRING) {
        type = is_numeric_string(Z_STRVAL_P(port_zv), Z_STRLEN_P(port_zv), &lval, &dval, 0);
    }
    if (type == IS_DOUBLE && zend_finite(dval) && ZEND_DOUBLE_FITS_LONG(dval)) {
        lval = (zend_long) dval;
    } else if (type != IS_LONG) {
        return false;
    }
    if (lval < 1 || lval > 65535) {
        return false;
    }
    *port = (int) lval;
    return true;
}

/* Fill a node route from a string host and a port. Returns 0 and sets *error if either is
 * invalid. */
static int set_address_route(cluster_route_t* route,
                             zval*            host_zv,
                             zval*            port_zv,
                             const char**     error) {
    int port;

    /* The host reaches the core as a C string, which would end at the NUL */
    if (memchr(Z_STRVAL_P(host_zv), '\0', Z_STRLEN_P(host_zv))) {
        *error = "Invalid route: host must not contain a NUL byte";
        return 0;
    }
    if (!route_port_to_int(port_zv, &port)) {
        *error = ROUTE_PORT_ERROR;
        return 0;
    }
    route->type                      = ROUTE_TYPE_HOST_PORT;
    route->data.host_port_route.host = Z_STRVAL_P(host_zv);
    route->data.host_port_route.port = port;
    return 1;
}

/* Parse a cluster route parameter from a zval. On failure returns 0 and sets *error to a
 * static message. */
static int parse_cluster_route(zval* route_zval, cluster_route_t* route, const char** error) {
    *error = "Invalid route";

    /* Default to route by key */
    route->type                         = ROUTE_TYPE_KEY;
    route->data.key_route.key_allocated = 0;

    if (Z_TYPE_P(route_zval) == IS_STRING) {
        char*  route_str = Z_STRVAL_P(route_zval);
        size_t route_len = Z_STRLEN_P(route_zval);

        /* Check for special routing keywords */
        if (route_len == 10 && strncasecmp(route_str, "randomNode", 10) == 0) {
            route->type = ROUTE_TYPE_SIMPLE;
            route->data.simple_route_type =
                COMMAND_REQUEST__SIMPLE_ROUTES__Random; /* SimpleRoutes_Random */
            return 1;
        } else if (route_len == 12 && strncasecmp(route_str, "allPrimaries", 12) == 0) {
            route->type                   = ROUTE_TYPE_SIMPLE;
            route->data.simple_route_type = COMMAND_REQUEST__SIMPLE_ROUTES__AllPrimaries;
            return 1;
        } else if (route_len == 8 && strncasecmp(route_str, "allNodes", 8) == 0) {
            route->type                   = ROUTE_TYPE_SIMPLE;
            route->data.simple_route_type = COMMAND_REQUEST__SIMPLE_ROUTES__AllNodes;
            return 1;
        }

        /* String parameter - use as key */
        route->type                   = ROUTE_TYPE_KEY;
        route->data.key_route.key     = route_str;
        route->data.key_route.key_len = route_len;
        return 1;
    } else if (Z_TYPE_P(route_zval) == IS_ARRAY) {
        HashTable* route_ht = Z_ARRVAL_P(route_zval);
        zval *     type_zv = NULL, *key_zv = NULL, *host_zv = NULL, *port_zv = NULL;

        /* Check if we have a type-based routing config */
        type_zv = zend_hash_str_find(route_ht, "type", sizeof("type") - 1);
        if (type_zv && Z_TYPE_P(type_zv) == IS_STRING) {
            /* Type-based routing */
            char* type_str = Z_STRVAL_P(type_zv);

            if (strcasecmp(type_str, "primarySlotKey") == 0 ||
                strcasecmp(type_str, "slotKey") == 0) {
                /* Slot key routing */
                key_zv = zend_hash_str_find(route_ht, "key", sizeof("key") - 1);
                if (key_zv && (Z_TYPE_P(key_zv) == IS_STRING || Z_TYPE_P(key_zv) == IS_LONG)) {
                    route->type                         = ROUTE_TYPE_KEY;
                    route->data.key_route.key_allocated = 0; /* Initialize flag */

                    if (Z_TYPE_P(key_zv) == IS_STRING) {
                        /* String key - use directly */
                        route->data.key_route.key     = Z_STRVAL_P(key_zv);
                        route->data.key_route.key_len = Z_STRLEN_P(key_zv);
                    } else if (Z_TYPE_P(key_zv) == IS_LONG) {
                        /* Integer key - convert to string */
                        route->data.key_route.key =
                            long_to_string(Z_LVAL_P(key_zv), &route->data.key_route.key_len);
                        if (!route->data.key_route.key) {
                            return 0; /* Memory allocation failed */
                        }
                        route->data.key_route.key_allocated = 1; /* Mark as allocated */
                    }
                    return 1;
                }
            } else if (strcasecmp(type_str, "routeByAddress") == 0) {
                /* Route by address */
                host_zv = zend_hash_str_find_deref(route_ht, "host", sizeof("host") - 1);
                port_zv = zend_hash_str_find_deref(route_ht, "port", sizeof("port") - 1);

                if (host_zv && port_zv && Z_TYPE_P(host_zv) == IS_STRING) {
                    return set_address_route(route, host_zv, port_zv, error);
                }
            }
        } else if (!type_zv) {
            /* PHPRedis node route: a [host, port] pair, as RedisCluster::_masters() returns */
            host_zv = zend_hash_index_find_deref(route_ht, 0);
            port_zv = zend_hash_index_find_deref(route_ht, 1);
            if (host_zv && port_zv && Z_TYPE_P(host_zv) == IS_STRING) {
                /* The port must be an int here, as in PHPRedis */
                if (Z_TYPE_P(port_zv) != IS_LONG) {
                    *error = ROUTE_PORT_ERROR;
                    return 0;
                }
                return set_address_route(route, host_zv, port_zv, error);
            }
        }
    }

    /* Could not parse route properly */
    return 0;
}

/* The hash slot of a key, as CLUSTER KEYSLOT returns it: CRC16 (XMODEM) of the key, or of its
 * hash tag if it has one, modulo 16384 */
static int32_t key_hash_slot(const char* key, size_t key_len) {
    const char* brace = memchr(key, '{', key_len);
    if (brace) {
        const char* tag   = brace + 1;
        const char* close = memchr(tag, '}', key_len - (tag - key));
        if (close && close > tag) {
            key     = tag;
            key_len = close - tag;
        }
    }

    uint16_t crc = 0;
    for (size_t i = 0; i < key_len; i++) {
        crc ^= (uint16_t) ((unsigned char) key[i] << 8);
        for (int bit = 0; bit < 8; bit++) {
            crc = (uint16_t) (crc & 0x8000 ? (crc << 1) ^ 0x1021 : crc << 1);
        }
    }
    return crc % 16384;
}

/* Create serialized route bytes from a cluster_route_t structure */
uint8_t* create_route_bytes_from_route(cluster_route_t* route, size_t* route_bytes_len) {
    /* Initialize route structure */
    CommandRequest__Routes routes      = COMMAND_REQUEST__ROUTES__INIT;
    uint8_t*               route_bytes = NULL;

    /* Validate input parameters */
    if (!route || !route_bytes_len) {
        if (route_bytes_len)
            *route_bytes_len = 0;
        return NULL;
    }

    /* Declare protobuf structures outside switch to keep them in scope */
    CommandRequest__SlotIdRoute    slot_id_route    = COMMAND_REQUEST__SLOT_ID_ROUTE__INIT;
    CommandRequest__ByAddressRoute by_address_route = COMMAND_REQUEST__BY_ADDRESS_ROUTE__INIT;
    CommandRequest__SimpleRoutes   simple_route;

    switch (route->type) {
        case ROUTE_TYPE_KEY:
            /* Validate key data */
            if (!route->data.key_route.key) {
                VALKEY_LOG_ERROR("route_processing", "Invalid key data for route");
                *route_bytes_len = 0;
                return NULL;
            }

            /* Send the key's slot, not the key: SlotKeyRoute carries the key as a UTF-8 C string,
             * which would end at a NUL byte and refuse other binary keys */
            slot_id_route.slot_type = COMMAND_REQUEST__SLOT_TYPES__Primary;
            slot_id_route.slot_id =
                key_hash_slot(route->data.key_route.key, route->data.key_route.key_len);

            routes.value_case    = COMMAND_REQUEST__ROUTES__VALUE_SLOT_ID_ROUTE;
            routes.slot_id_route = &slot_id_route;
            break;

        case ROUTE_TYPE_HOST_PORT:
            // printf("Creating route by address: %s:%d\n",
            //       route->data.host_port_route.host, route->data.host_port_route.port);
            /* Configure by address route */
            by_address_route.host = route->data.host_port_route.host;
            by_address_route.port = route->data.host_port_route.port;

            routes.value_case       = COMMAND_REQUEST__ROUTES__VALUE_BY_ADDRESS_ROUTE;
            routes.by_address_route = &by_address_route;
            break;

        case ROUTE_TYPE_SIMPLE:
            // printf("Creating simple route type: %d\n", route->data.simple_route_type);
            /* Configure simple route */
            simple_route = route->data.simple_route_type;

            routes.value_case    = COMMAND_REQUEST__ROUTES__VALUE_SIMPLE_ROUTES;
            routes.simple_routes = simple_route;
            break;

        default: {
            /* Unknown route type */
            VALKEY_LOG_ERROR_FMT("route_processing", "Unknown route type: %d", route->type);
            *route_bytes_len = 0;
            return NULL;
        }
    }

    /* Get serialized size and allocate buffer */
    *route_bytes_len = command_request__routes__get_packed_size(&routes);
    if (*route_bytes_len == 0) {
        VALKEY_LOG_ERROR("route_processing", "Failed to get packed size for route");
        return NULL;
    }

    route_bytes = (uint8_t*) emalloc(*route_bytes_len);

    if (!route_bytes) {
        VALKEY_LOG_ERROR("memory_allocation", "Failed to allocate memory for route bytes");
        *route_bytes_len = 0;
        return NULL;
    }

    /* Serialize the routes */
    size_t packed_size = command_request__routes__pack(&routes, route_bytes);
    if (packed_size != *route_bytes_len) {
        VALKEY_LOG_ERROR_FMT("route_processing",
                             "Packed size mismatch: expected %zu, got %zu",
                             *route_bytes_len,
                             packed_size);
        efree(route_bytes);
        *route_bytes_len = 0;
        return NULL;
    }

    // printf("Successfully created route bytes: %zu bytes\n", *route_bytes_len);
    return route_bytes;
}

/* Execute a command and handle common error checking */
/* Helper to free route-related allocations */
static void cleanup_route(uint8_t* route_bytes, cluster_route_t* route) {
    if (route_bytes) {
        efree(route_bytes);
    }
    if (route->type == ROUTE_TYPE_KEY && route->data.key_route.key_allocated) {
        efree(route->data.key_route.key);
    }
}

/* Validate parameters before FFI call, returns 1 if valid, 0 otherwise */
static int validate_command_params(const void*          glide_client,
                                   unsigned long        arg_count,
                                   const uintptr_t*     args,
                                   const unsigned long* args_len) {
    if (!glide_client) {
        VALKEY_LOG_ERROR("parameter_validation", "glide_client is NULL");
        return 0;
    }

    if (arg_count > 0) {
        if (!args) {
            VALKEY_LOG_ERROR_FMT(
                "parameter_validation", "args is NULL but arg_count is %lu", arg_count);
            return 0;
        }
        if (!args_len) {
            VALKEY_LOG_ERROR_FMT(
                "parameter_validation", "args_len is NULL but arg_count is %lu", arg_count);
            return 0;
        }
    }

    return 1;
}

CommandResult* execute_command_with_route(const void*          glide_client,
                                          enum RequestType     command_type,
                                          unsigned long        arg_count,
                                          const uintptr_t*     args,
                                          const unsigned long* args_len,
                                          zval*                arg_route) {
    /* Validate route parameter */
    if (!arg_route) {
        VALKEY_LOG_ERROR("route_processing", "arg_route is NULL");
        return NULL;
    }

    /* Parse the route from the first parameter */
    cluster_route_t route;
    memset(&route, 0, sizeof(cluster_route_t));
    const char* route_error;
    if (!parse_cluster_route(arg_route, &route, &route_error)) {
        /* Failed to parse the route */
        VALKEY_LOG_ERROR("route_processing", "Failed to parse cluster route");
        valkey_glide_set_last_error(valkey_glide_prefix_find_object(glide_client), route_error);
        return NULL;
    }

    /* A key route names the key whose slot picks the node, so it gets the
     * client's OPT_PREFIX like the command's own keys, as in PHPRedis */
    valkey_glide_object* prefix_owner = valkey_glide_prefix_find_object(glide_client);
    if (route.type == ROUTE_TYPE_KEY && prefix_owner && prefix_owner->prefix) {
        zend_string* prefixed_key = valkey_glide_prefix_key(
            prefix_owner, route.data.key_route.key, route.data.key_route.key_len);
        if (route.data.key_route.key_allocated) {
            efree(route.data.key_route.key);
        }
        route.data.key_route.key     = estrndup(ZSTR_VAL(prefixed_key), ZSTR_LEN(prefixed_key));
        route.data.key_route.key_len = ZSTR_LEN(prefixed_key);
        route.data.key_route.key_allocated = 1;
        zend_string_release(prefixed_key);
    }

    /* Create serialized route bytes */
    size_t   route_bytes_len = 0;
    uint8_t* route_bytes     = create_route_bytes_from_route(&route, &route_bytes_len);
    if (!route_bytes) {
        VALKEY_LOG_ERROR("route_processing", "Failed to create route bytes");
        cleanup_route(NULL, &route);
        return NULL;
    }

    /* User code run while the caller converted its arguments may have closed the client */
    if (valkey_glide_client_blocked(glide_client)) {
        cleanup_route(route_bytes, &route);
        return NULL;
    }
    /* Validate all parameters before FFI call */
    if (!validate_command_params(glide_client, arg_count, args, args_len)) {
        cleanup_route(route_bytes, &route);
        return NULL;
    }

    /* Apply the client's OPT_PREFIX to key arguments */
    valkey_glide_prefixed_args_t prefixed;
    if (valkey_glide_prefix_client_args(
            glide_client, command_type, arg_count, args, args_len, &prefixed)) {
        args     = prefixed.args;
        args_len = prefixed.args_len;
    }

    /* Create OTEL span for tracing */
    uint64_t span_ptr = valkey_glide_create_span(command_type);

    /* Execute the command */
    CommandResult* result = command(glide_client,
                                    0,               /* channel */
                                    command_type,    /* command type */
                                    arg_count,       /* number of arguments */
                                    args,            /* arguments */
                                    args_len,        /* argument lengths */
                                    route_bytes,     /* route bytes */
                                    route_bytes_len, /* route bytes length */
                                    span_ptr         /* span pointer */
    );
    valkey_glide_note_io_error(glide_client, result);
    /* A lazy client's resolver may have closed clients while it ran */
    valkey_glide_run_deferred_closes();

    /* Cleanup span */
    valkey_glide_drop_span(span_ptr);
    valkey_glide_prefixed_args_free(&prefixed);

    /* Free route allocations */
    cleanup_route(route_bytes, &route);

    /* Validate result before returning */
    if (!result) {
        VALKEY_LOG_ERROR("command_response", "Command execution returned NULL result");
    } else if (result->command_error) {
        VALKEY_LOG_ERROR_FMT("command_response",
                             "Command execution failed: %s",
                             result->command_error->command_error_message
                                 ? result->command_error->command_error_message
                                 : "Unknown command error");
    }

    return result;
}

/* Execute a command and handle common error checking */
CommandResult* execute_command(const void*          glide_client,
                               enum RequestType     command_type,
                               unsigned long        arg_count,
                               const uintptr_t*     args,
                               const unsigned long* args_len) {
    /* Check if client is valid */
    if (!glide_client) {
        return NULL;
    }

    if (valkey_glide_client_blocked(glide_client)) {
        return NULL;
    }

    /* Apply the client's OPT_PREFIX to key arguments */
    valkey_glide_prefixed_args_t prefixed;
    if (valkey_glide_prefix_client_args(
            glide_client, command_type, arg_count, args, args_len, &prefixed)) {
        args     = prefixed.args;
        args_len = prefixed.args_len;
    }

    /* Create OTEL span for tracing */
    uint64_t span_ptr = valkey_glide_create_span(command_type);

    /* Execute the command with span support */
    CommandResult* result = command(glide_client,
                                    0,            /* channel */
                                    command_type, /* command type */
                                    arg_count,    /* number of arguments */
                                    args,         /* arguments */
                                    args_len,     /* argument lengths */
                                    NULL,         /* route bytes */
                                    0,            /* route bytes length */
                                    span_ptr      /* span pointer */
    );
    valkey_glide_note_io_error(glide_client, result);
    /* A lazy client's resolver may have closed clients while it ran */
    valkey_glide_run_deferred_closes();

    /* Cleanup span */
    valkey_glide_drop_span(span_ptr);
    valkey_glide_prefixed_args_free(&prefixed);

    return result;
}

/* Handle a string response */
int handle_string_response(CommandResult* result, char** output, size_t* output_len) {
    /* Check if the command was successful */
    if (!result) {
        return -1;
    }

    /* Check if there was an error */
    if (result->command_error) {
        VALKEY_LOG_ERROR_FMT("command_response",
                             "Command execution failed with error: %s",
                             result->command_error->command_error_message
                                 ? result->command_error->command_error_message
                                 : "Unknown error");
        free_command_result(result);
        return -1;
    }

    /* Process the result */
    int ret_val = -1;
    if (result->response) {
        switch (result->response->response_type) {
            case String:

                /* Command returns a string/binary data */
                if (result->response->string_value_len == 0) {
                    *output = emalloc(1);  // Allocate at least one byte using PHP's memory manager
                    if (*output) {
                        (*output)[0] = '\0';  // Empty string is still null-terminated
                    }
                    *output_len = 0;
                } else {
                    // Allocate exact size needed for binary data using PHP's memory manager
                    *output = emalloc(result->response->string_value_len + 1);
                    (*output)[result->response->string_value_len] = '\0';
                    if (*output) {
                        // Copy binary data without assuming null-termination
                        memcpy(*output,
                               result->response->string_value,
                               result->response->string_value_len);
                    }
                    *output_len = result->response->string_value_len;
                }
                // Check if allocation failed
                if (!*output) {
                    ret_val = -1;  // Memory allocation failed
                } else {
                    ret_val = 1;  // Success
                }
                break;
            case Null:

                /* Key didn't exist, return NULL */
                *output     = NULL;
                *output_len = 0;
                ret_val     = 0;
                break;
            default:

                ret_val = -1;
                break;
        }
    }

    /* Free the result */
    free_command_result(result);

    return ret_val;
}


bool command_response_contains_null(const CommandResponse* response) {
    if (!response) {
        return false;
    }
    switch (response->response_type) {
        case Null:
            return true;
        case Array:
            for (int64_t i = 0; i < response->array_value_len; i++) {
                if (command_response_contains_null(&response->array_value[i])) {
                    return true;
                }
            }
            return false;
        case Map:
            for (int64_t i = 0; i < response->array_value_len; i++) {
                if (command_response_contains_null(response->array_value[i].map_key) ||
                    command_response_contains_null(response->array_value[i].map_value)) {
                    return true;
                }
            }
            return false;
        default:
            /* Sets too: command_response_to_zval() keeps only their string members */
            return false;
    }
}

/* Helper function to convert a CommandResponse to a PHP value
 * use_associative_array:
 * - 0: regular array processing
 * - 1: convert Map elements to associative array format (for ZMPOP/sorted sets)
 */
int command_response_to_zval(CommandResponse* response,
                             zval*            output,
                             int              use_associative_array,
                             bool             use_false_if_null) {
    if (!response) {
        ZVAL_NULL(output);
        return 0;
    }

    switch (response->response_type) {
        case Null:
#if DEBUG_COMMAND_RESPONSE_TO_ZVAL
            VALKEY_LOG_DEBUG("response_processing", "CommandResponse is NULL");
#endif
            if (use_false_if_null) {
                // printf("%s:%d - CommandResponse is converted to false\n", __FILE__, __LINE__);
                ZVAL_FALSE(output);
            } else {
                ZVAL_NULL(output);
            }

            return 0;
        case Int:
#if DEBUG_COMMAND_RESPONSE_TO_ZVAL
            VALKEY_LOG_DEBUG_FMT("response_processing",
                                 "CommandResponse is Int: %lld",
                                 (long long) response->int_value);
#endif
            ZVAL_LONG(output, response->int_value);
            return 1;
        case Float:
#if DEBUG_COMMAND_RESPONSE_TO_ZVAL
            VALKEY_LOG_DEBUG_FMT(
                "response_processing", "CommandResponse is Float: %f", response->float_value);
#endif
            ZVAL_DOUBLE(output, response->float_value);
#if DEBUG_COMMAND_RESPONSE_TO_ZVAL
            VALKEY_LOG_DEBUG_FMT(
                "response_processing", "Converted CommandResponse to double: %f", Z_DVAL_P(output));
#endif
            return 1;
        case Bool:
#if DEBUG_COMMAND_RESPONSE_TO_ZVAL
            VALKEY_LOG_DEBUG_FMT(
                "response_processing", "CommandResponse is Bool: %d", response->bool_value);
#endif
            ZVAL_BOOL(output, response->bool_value);
            return 1;
        case String:
#if DEBUG_COMMAND_RESPONSE_TO_ZVAL
            VALKEY_LOG_DEBUG_FMT("response_processing",
                                 "CommandResponse is String with length: %ld",
                                 response->string_value_len);
#endif
            ZVAL_STRINGL(output, response->string_value, response->string_value_len);
            return 1;
        case Array:
#if DEBUG_COMMAND_RESPONSE_TO_ZVAL
            VALKEY_LOG_DEBUG_FMT(
                "response_processing",
                "CommandResponse is Array with length: %ld, use_associative_array = %d",
                response->array_value_len,
                use_associative_array);
#endif

            if (use_associative_array == COMMAND_RESPONSE_SCAN_ASSOSIATIVE_ARRAY) {
                array_init(output);
                for (int64_t i = 0; i + 1 < response->array_value_len; i += 2) {
                    zval field, value;

                    command_response_to_zval(&response->array_value[i],
                                             &field,
                                             COMMAND_RESPONSE_NOT_ASSOSIATIVE,
                                             use_false_if_null);
                    command_response_to_zval(&response->array_value[i + 1],
                                             &value,
                                             COMMAND_RESPONSE_NOT_ASSOSIATIVE,
                                             use_false_if_null);

                    if (Z_TYPE(field) == IS_STRING) {
                        /* Binary-safe, and numeric strings become integer keys as in PHP */
                        zend_symtable_update(Z_ARRVAL_P(output), Z_STR(field), &value);
                        zval_ptr_dtor(&field);
                    } else {
                        zval_ptr_dtor(&field);
                        zval_ptr_dtor(&value);
                    }
                }
            } else if (use_associative_array == COMMAND_RESPONSE_ARRAY_ASSOCIATIVE) {
#if DEBUG_COMMAND_RESPONSE_TO_ZVAL
                if (response->array_value_len > 0) {
                    VALKEY_LOG_DEBUG_FMT("response_processing",
                                         "response->array_value[0]->command_response_type = %d",
                                         response->array_value[0].response_type);
                }
#endif
                array_init(output);
                for (int64_t i = 0; i < response->array_value_len; ++i) {
                    zval field, value;
                    command_response_to_zval(&response->array_value[i],
                                             &field,
                                             COMMAND_RESPONSE_NOT_ASSOSIATIVE,
                                             use_false_if_null);


                    // Iterate through the field array and add each key-value pair to output
                    if (Z_TYPE(field) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL(field)) == 2) {
                        // Extract key and value from the field array
                        zval *key_zval, *val_zval;
                        key_zval = zend_hash_index_find(Z_ARRVAL(field), 0);  // field[0]
                        val_zval = zend_hash_index_find(Z_ARRVAL(field), 1);  // field[1]

                        if (key_zval && val_zval && Z_TYPE_P(key_zval) == IS_STRING) {
                            zend_string* key = Z_STR_P(key_zval);
                            /* The value may be any type (a server can send a non-string),
                             * so use the type-checked addref */
                            Z_TRY_ADDREF_P(val_zval);
                            zend_symtable_update(Z_ARRVAL_P(output), key, val_zval);
                        }
                        zval_ptr_dtor(&field);
                    }
                }
            } else {
                array_init(output);
                for (int64_t i = 0; i < response->array_value_len; i++) {
                    zval value;

                    command_response_to_zval(&response->array_value[i],
                                             &value,
                                             use_associative_array,
                                             use_false_if_null);
                    // printf("%s:%d - DEBUG: Adding array value %d\n", __FILE__, __LINE__, i);
                    //   php_var_dump(&value, 2); // No need to modify this as it's not printf

                    add_next_index_zval(output, &value);
                    // printf("%s:%d - DEBUG: Added array value %d\n", __FILE__, __LINE__, i);
                    // php_var_dump(output, 2); // No need to modify this as it's not printf
                }
            }
            // printf("%s:%d - DEBUG: Finished processing array response\n", __FILE__,
            // __LINE__);
            return 1;

        case Map:
            // printf("%s:%d - CommandResponse is Map with length: %ld\n", __FILE__,
            // __LINE__, response->array_value_len);


            // Special handling for FUNCTION command - skip server address wrapper
            if (use_associative_array == COMMAND_RESPONSE_ASSOSIATIVE_ARRAY_MAP_FUNCTION &&
                response->array_value_len == 1) {
                CommandResponse* element = &response->array_value[0];
                // Remove the first field of server address (contains ":")
                if (element->map_key != NULL && element->map_key->response_type == String) {
                    char*  key_str = element->map_key->string_value;
                    size_t key_len = element->map_key->string_value_len;

                    // Safe check for ':' character using memchr instead of strchr
                    // to avoid reading beyond the allocated buffer
                    if (key_len > 0 && memchr(key_str, ':', key_len) != NULL) {
                        // Skip the server key and process only the value
                        if (element->map_value != NULL) {
                            return command_response_to_zval(element->map_value,
                                                            output,
                                                            use_associative_array,
                                                            use_false_if_null);
                        }
                    }
                }
            }

            // Normal Map processing
            array_init(output);
            for (int i = 0; i < response->array_value_len; i++) {
                zval             key, value;
                CommandResponse* element = &response->array_value[i];

                // Process the key
                if (element->map_key != NULL) {
                    command_response_to_zval(
                        element->map_key, &key, use_associative_array, use_false_if_null);
                } else {
                    ZVAL_NULL(&key);
                }

                // Process the value
                if (element->map_value != NULL) {
                    // printf("%s:%d - DEBUG: Processing map value %d\n", __FILE__,
                    // __LINE__, i);
                    command_response_to_zval(
                        element->map_value, &value, use_associative_array, use_false_if_null);
                    // printf("%s:%d - DEBUG: Map value %d processed\n", __FILE__, __LINE__,
                    // i);
                } else {
                    ZVAL_NULL(&value);
                }

                if (use_associative_array != COMMAND_RESPONSE_NOT_ASSOSIATIVE &&
                    Z_TYPE(key) == IS_STRING) {
                    // printf("%s:%d - DEBUG: Adding key %s \n", __FILE__, __LINE__,
                    // Z_STRVAL(key)); php_var_dump(&value, 2); // No need to modify this as
                    // it's not printf
                    /* Binary-safe: use the zend_string, not the NUL-terminated C string */
                    zend_symtable_update(Z_ARRVAL_P(output), Z_STR(key), &value);
                    zval_ptr_dtor(&key);  // Clean up the key since we're using it as an index
                } else {
                    // Add the key as a separate array element (original behavior)
                    add_next_index_zval(output, &key);
                    // Add the value as the next array element
                    add_next_index_zval(output, &value);
                }
            }
            // php_var_dump(output, 2); // No need to modify this as it's not printf
            return 1;

        case Sets:
            array_init(output);
            for (int i = 0; i < response->sets_value_len; i++) {
                zval             value;
                CommandResponse* set_item = &response->sets_value[i];

                if (set_item->response_type == String) {
                    ZVAL_STRINGL(&value, set_item->string_value, set_item->string_value_len);
                    add_next_index_zval(output, &value);
                }
            }
            return 1;
        case Ok:
            // ZVAL_STRING(output, "OK");
            ZVAL_BOOL(output, true);
            return 1;
        case Error:
            ZVAL_BOOL(output, false);
            return 1;
        default:
            ZVAL_NULL(output);
            return -1;
    }
}

/* Convert a long value to a string */
char* long_to_string(long value, size_t* len) {
    char buffer[32];
    *len      = snprintf(buffer, sizeof(buffer), "%ld", value);
    char* str = (char*) emalloc(*len + 1);
    if (str) {
        memcpy(str, buffer, *len);
        str[*len] = '\0';
    }
    return str;
}

/* Convert a double that a command takes as a number (an increment, a score, a coordinate) to the
 * shortest string that reads back as the same double, with the digits var_export() prints,
 * independent of the locale: 0.1 -> "0.1", 0.1 + 0.2 -> "0.30000000000000004", 1e20 ->
 * "1.0e+20", INF -> "INF".
 *
 * Difference from PHPRedis: PHPRedis sends these with 17 significant digits ("2.8599999999999999"
 * for 2.86). Both read back as the same double, but the server adds INCRBYFLOAT and HINCRBYFLOAT
 * in long double, where 17 digits show: '3.14' + 2.86 stores "5.9999999999999999" with PHPRedis
 * and "6" here */
char* double_to_string(double value, size_t* len) {
    char buffer[64];
    zend_gcvt(value, -1, '.', 'e', buffer);
    *len = strlen(buffer);
    return estrndup(buffer, *len);
}

/* Convert a double that a command takes as a value, member or field to a string as PHP does
 * ((string) $float, which follows the precision INI setting): 1.23456789 -> "1.23456789" */
char* double_to_php_string(double value, size_t* len) {
    zend_string* zstr = zend_double_to_str(value);
    char*        str  = estrndup(ZSTR_VAL(zstr), ZSTR_LEN(zstr));
    *len              = ZSTR_LEN(zstr);
    zend_string_release(zstr);
    return str;
}
/* Helper function to convert a CommandResponse to a PHP stream format
 * This is specifically for XRANGE/XREVRANGE commands that return stream entries
 * We need to handle both Array and Map response types
 * The output should be: ["stream_id" => ["field1" => "value1", "field2" => "value2", ...]]
 */
int command_response_to_stream_zval(CommandResponse* response, zval* output) {
    // printf("%s:%d - ------------------------------------------------\n", __FILE__, __LINE__);
    if (!response) {
        // printf("%s:%d - DEBUG: Response is NULL\n", __FILE__, __LINE__);
        ZVAL_NULL(output);
        return 0;
    }
    array_init(output);

    /* Handle different response types */
    // printf("%s:%d - DEBUG: Processing command response of type %d\n", __FILE__, __LINE__,
    // response->response_type);
    switch (response->response_type) {
        case Map:
            /* Process map response where keys are stream IDs and values are field-value pairs
             */
            for (int i = 0; i < response->array_value_len; i++) {
                CommandResponse* element = &response->array_value[i];

                /* Skip if we don't have both key and value */
                if (!element->map_key || !element->map_value) {
                    continue;
                }

                /* Extract stream ID from key */
                if (element->map_key->response_type != String) {
                    continue;
                }

                char*  stream_id     = element->map_key->string_value;
                size_t stream_id_len = element->map_key->string_value_len;
                // printf("%s:%d - NEW STREAM ID: %.*s\n", __FILE__, __LINE__,
                // (int)stream_id_len, stream_id);

                /* Create associative array for field-value pairs */

                // printf("%s:%d - DEBUG: Processing stream ID: %.*s,
                // element->map_value->response_type = %d\n", __FILE__, __LINE__,
                // (int)stream_id_len, stream_id, element->map_value->response_type);
                /* Process nested field-value pairs - add safety check */
                if (element->map_value->response_type == Array) {
                    zval field_array;
                    array_init(&field_array);
                    /* Each element is a [field, value] pair; add every one */
                    for (int64_t field_idx = 0; field_idx < element->map_value->array_value_len;
                         field_idx++) {
                        CommandResponse* field_resp = &element->map_value->array_value[field_idx];

                        if (field_resp->response_type != Array ||
                            field_resp->array_value_len != 2) {
                            continue;
                        }

                        zval field, value;
                        command_response_to_zval(&field_resp->array_value[0],
                                                 &field,
                                                 COMMAND_RESPONSE_NOT_ASSOSIATIVE,
                                                 false);
                        command_response_to_zval(&field_resp->array_value[1],
                                                 &value,
                                                 COMMAND_RESPONSE_NOT_ASSOSIATIVE,
                                                 false);

                        if (Z_TYPE(field) == IS_STRING) {
                            /* Binary-safe key; numeric field names become integer keys */
                            zend_symtable_update(Z_ARRVAL(field_array), Z_STR(field), &value);
                            zval_ptr_dtor(&field);
                        } else {
                            zval_ptr_dtor(&field);
                            zval_ptr_dtor(&value);
                        }
                    }
                    /* Add the stream entry to the output array */
                    add_assoc_zval_ex(output, stream_id, stream_id_len, &field_array);
                } else if (element->map_value->response_type == Map) {
                    CommandResponse* map = element->map_value;
                    // printf("%s:%d - DEBUG: Processing Map response for stream ID: %.*s,
                    // map->array_value_len = %ld\n", __FILE__, __LINE__, (int)stream_id_len,
                    // stream_id, map->array_value_len); printf("%s:%d - DEBUG: Map response
                    // type = %d\n", __FILE__, __LINE__, map->response_type);
                    zval output1;
                    command_response_to_zval(
                        map, &output1, COMMAND_RESPONSE_ARRAY_ASSOCIATIVE, false);
                    add_assoc_zval_ex(output, stream_id, stream_id_len, &output1);
                } else {
                    // printf("%s:%d - DEBUG: Unexpected response type for stream fields: %d\n",
                    // __FILE__, __LINE__, element->map_value->response_type);
                }
            }
            break;
        case Null:
            /* If the response is Null, set output to NULL */
            // printf("%s:%d - DEBUG: Response is Null\n", __FILE__, __LINE__);
            break;

        default:
            zval_ptr_dtor_nogc(output); /* Clean up the initialized array */
            ZVAL_NULL(output);
            return 0;
    }

    return 1;
}

/**
 * Safe zval to string conversion with memory management
 * Returns allocated string that must be freed, or NULL on error
 * Sets need_free to 1 if returned string must be freed
 */
char* zval_to_string_safe(zval* z, size_t* len, int* need_free) {
    char* str  = NULL;
    *need_free = 0;

    if (!z || !len) {
        return NULL;
    }

    switch (Z_TYPE_P(z)) {
        case IS_STRING:
            str  = Z_STRVAL_P(z);
            *len = Z_STRLEN_P(z);
            break;

        case IS_LONG:
            str        = long_to_string(Z_LVAL_P(z), len);
            *need_free = 1;
            break;

        case IS_DOUBLE:
            str        = double_to_php_string(Z_DVAL_P(z), len);
            *need_free = 1;
            break;

        case IS_TRUE:
            str        = estrdup("1");
            *len       = 1;
            *need_free = 1;
            break;

        case IS_FALSE:
            str        = estrdup("0");
            *len       = 1;
            *need_free = 1;
            break;

        default: {
            /* Convert other types to string */
            zval copy;
            ZVAL_COPY(&copy, z);
            convert_to_string(&copy);
            str  = estrndup(Z_STRVAL(copy), Z_STRLEN(copy));
            *len = Z_STRLEN(copy);
            zval_ptr_dtor_nogc(&copy);
            *need_free = 1;
        } break;
    }

    return str;
}

/**
 * Free array of allocated strings
 */
void free_allocated_strings(char** strings, int count) {
    if (!strings)
        return;

    for (int i = 0; i < count; i++) {
        if (strings[i]) {
            efree(strings[i]);
        }
    }
}
