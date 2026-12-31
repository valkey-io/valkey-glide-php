/*
  +----------------------------------------------------------------------+
  | Valkey Glide Commands Common Framework                               |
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

#ifndef VALKEY_GLIDE_COMMANDS_COMMON_H
#define VALKEY_GLIDE_COMMANDS_COMMON_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>
#include <zend.h>
#include <zend_exceptions.h>

#include "command_response.h"
#include "common.h"
#include "include/glide/connection_request.pb-c.h"
#include "include/glide_bindings.h"
#include "valkey_glide_prefix.h"

// Function declarations
char* store_script_and_get_hash(const char* script);

/* Forward declarations for types defined in glide_bindings.h */
typedef struct CommandResponse    CommandResponse;
typedef struct CommandResult      CommandResult;
typedef struct CommandError       CommandError;
typedef struct ConnectionResponse ConnectionResponse;

enum TLSMode {
    /**
     * No TLS encryption is used for the connection.
     */
    NoTLS = 0,

    /**
     * TLS encryption is used for the connection with certificate verification.
     */
    SecureTLS = 1,

    /**
     * TLS encryption is used for the connection without certificate verification.
     */
    InsecureTLS = 2,
};

/* Constants */
#define SHA1_HASH_LENGTH 40

/* Helper function to check if a string is a valid SHA1 hash */
static inline bool is_sha1_hash(const char* str, size_t len) {
    return len == SHA1_HASH_LENGTH && strspn(str, "0123456789abcdefABCDEF") == SHA1_HASH_LENGTH;
}

/* Helper to throw the correct exception for a command error */
static inline void throw_command_error(CommandError* error) {
    zend_class_entry* exception_ce = get_valkey_glide_exception_ce();
    if (error->command_error_type == VALKEY_GLIDE_ERROR_TYPE_CIRCUIT_BREAKER_OPEN) {
        exception_ce = get_valkey_glide_circuit_breaker_exception_ce();
    }
    zend_throw_exception(exception_ce, error->command_error_message, 0);
}

/* Helper function to handle command result with consistent error handling */
static inline void handle_command_result_or_throw(CommandResult* result,
                                                  const char*    command_name,
                                                  zval*          return_value) {
    if (!result) {
        char* error_msg;
        spprintf(&error_msg, 0, "%s: Failed to execute command", command_name);
        zend_throw_exception(get_valkey_glide_exception_ce(), error_msg, 0);
        efree(error_msg);
        return;
    }
    if (result->command_error) {
        throw_command_error(result->command_error);
        free_command_result(result);
        return;
    }
    if (!result->response) {
        char* error_msg = emalloc(strlen(command_name) + 25);
        sprintf(error_msg, "%s: No response received", command_name);
        zend_throw_exception(get_valkey_glide_exception_ce(), error_msg, 0);
        efree(error_msg);
        free_command_result(result);
        return;
    }
    command_response_to_zval(result->response, return_value, 0, false);
    free_command_result(result);
}

// Helper that returns false on errors instead of throwing exceptions
static inline int handle_function_command_result_or_return_false(valkey_glide_object* valkey_glide,
                                                                 CommandResult*       result,
                                                                 zval* return_value) {
    if (!result || result->command_error || !result->response) {
        valkey_glide_record_command_error(valkey_glide, result);
        ZVAL_FALSE(return_value);
        if (result) {
            free_command_result(result);
        }
        return 0;
    }
    int status = command_response_to_zval(result->response, return_value, 0, false);
    free_command_result(result);
    return status;
}

/* ClientConfig removed - using valkey_glide_client_configuration_t instead */
/* Forward declaration for ClientAdapter */
typedef struct ClientAdapter ClientAdapter;

/* Function to close a Valkey Glide client */
void close_glide_client(const void* glide_client);

/* Close the object's client and clear the handle, then free its address
 * resolver. A client inherited through fork() is only forgotten: closing it
 * from the child crashes or hangs, and the parent still owns it. */
void valkey_glide_close_client(valkey_glide_object* valkey_glide);

/* Close the core clients that valkey_glide_close_client() deferred because a
 * resolver callable was running or a call holds them. Does nothing while a callable runs; skips
 * clients that are still held. */
void valkey_glide_run_deferred_closes(void);

/* Running method calls, tracked by the method wrapper. A call's client stays open until the call
 * returns, and its commands are refused once its object no longer holds that client. pop() returns
 * whether one was, or the client went before the call sent anything. adopt() moves an object's
 * innermost call to its current client; suspend() lets a subscribe() callback loop release its
 * call's hold. */
typedef struct valkey_glide_call valkey_glide_call_t;

valkey_glide_call_t* valkey_glide_call_push(valkey_glide_object* valkey_glide,
                                            const void*          glide_client);
bool                 valkey_glide_call_pop(valkey_glide_call_t* call);
void                 valkey_glide_call_adopt(valkey_glide_object* valkey_glide);
void                 valkey_glide_call_suspend(const void* glide_client, bool suspended);

bool valkey_glide_client_pinned(const void* glide_client);
bool valkey_glide_client_blocked(const void* glide_client);
void valkey_glide_calls_reset(void);
/* Release cache_id (emalloc'd, taken over) once glide_client is no longer held */
void valkey_glide_defer_cache_release(const void* glide_client, char* cache_id);

/* Exception message for a client used after fork() */
#define VALKEY_GLIDE_FORK_ERROR "Cannot use a client created before fork() in the child process"
#define VALKEY_GLIDE_CLOSED_ERROR "Client is closed"
#define VALKEY_GLIDE_NOT_CONNECTED_ERROR "Client is not connected"

void free_command_response(CommandResponse* command_response_ptr);
void free_command_result(CommandResult* command_result_ptr);

/* Helper functions for Valkey Glide integration */
/* out_provider receives the client's custom IAM credential provider, NULL if none; the caller
 * stores it in valkey_glide_object.credential_provider. */
const ConnectionResponse* create_glide_client(valkey_glide_base_client_configuration_t* config,
                                              AddressResolverCallback*             out_resolver_cb,
                                              valkey_glide_credential_provider_t** out_provider);

/* out_request and out_request_len receive the serialized connection request on success (caller
 * frees with efree()); pass NULL for both to discard it. */
const ConnectionResponse* create_glide_cluster_client(
    valkey_glide_cluster_client_configuration_t* config,
    AddressResolverCallback*                     out_resolver_cb,
    valkey_glide_credential_provider_t**         out_provider,
    uint8_t**                                    out_request,
    size_t*                                      out_request_len);

/* OPT_SLAVE_FAILOVER support (cluster only) */
zend_long valkey_glide_read_from_to_failover(valkey_glide_read_from_t read_from);
bool      valkey_glide_set_failover(valkey_glide_object* valkey_glide, zval* value);
void      valkey_glide_update_saved_request_database(valkey_glide_object* valkey_glide,
                                                     zend_long            dbindex);
bool      valkey_glide_is_tracked_connection_command(zend_string* name, zend_string* sub);
bool      valkey_glide_refuse_tracking_change(valkey_glide_object* valkey_glide,
                                              zend_string*         name,
                                              zend_string*         sub);
/* Set the last error for a command refused on a server-assisted cache client */
void valkey_glide_refuse_tracking_command(valkey_glide_object* valkey_glide);
void valkey_glide_track_connection_command(valkey_glide_object* valkey_glide,
                                           zend_string**        args,
                                           int                  argc);

/* Return the protobuf message representing the connection request. periodic_checks_manual is NULL
 * unless a cluster client sets a periodic checks interval, which then takes the place of
 * periodic_checks. Caller must free the result with efree() */
uint8_t* create_connection_request(
    size_t*                                               len,
    valkey_glide_base_client_configuration_t*             config,
    valkey_glide_periodic_checks_status_t                 periodic_checks,
    const valkey_glide_periodic_checks_manual_interval_t* periodic_checks_manual,
    bool                                                  is_cluster,
    bool                                                  refresh_topology_from_initial_nodes);

/* Bit operations - UNIFIED SIGNATURES */
int execute_bitcount_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_bitop_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_bitpos_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);

/* String operations */
int execute_set_command_internal(valkey_glide_object* valkey_glide,
                                 const char*          key,
                                 size_t               key_len,
                                 const char*          val,
                                 size_t               val_len,
                                 long                 expire,
                                 zval*                opts,
                                 char**               old_val,
                                 size_t*              old_val_len,
                                 zval*                return_value);
int execute_set_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_setex_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_psetex_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_setnx_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_get_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);

/* Key operations */
int execute_randomkey_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);

/* Server operations */
int execute_echo_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_ping_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_info_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);

/* Additional operations */
int execute_getbit_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_setbit_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_del_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_keys_array_command(valkey_glide_object* valkey_glide,
                               enum RequestType     cmd_type,
                               HashTable*           keys_hash,
                               zval*                object,
                               zval*                return_value);
int execute_strlen_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_setrange_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_getset_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_lcs_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);

/* Time to live operations */
int execute_ttl_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_pttl_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);

/* Sorted set operations */

/* Hash operations */

int execute_brpoplpush_command(const void* glide_client,
                               const char* src,
                               size_t      src_len,
                               const char* dst,
                               size_t      dst_len,
                               zend_long   timeout,
                               char**      result,
                               size_t*     result_len);

/* Object operations */
int execute_object_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);

/* Unified command functions */
int execute_watch_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_unwatch_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_flushdb_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_flushall_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_bgsave_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_bgrewriteaof_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_failover_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_replicaof_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_migrate_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_client_pause_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_client_unpause_command(zval*             object,
                                   int               argc,
                                   zval*             return_value,
                                   zend_class_entry* ce);
int execute_client_tracking_info_command(zval*             object,
                                         int               argc,
                                         zval*             return_value,
                                         zend_class_entry* ce);
int execute_latency_history_command(zval*             object,
                                    int               argc,
                                    zval*             return_value,
                                    zend_class_entry* ce);
int execute_latency_latest_command(zval*             object,
                                   int               argc,
                                   zval*             return_value,
                                   zend_class_entry* ce);
int execute_latency_reset_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_latency_reset_with_route_command(zval*             object,
                                             int               argc,
                                             zval*             return_value,
                                             zend_class_entry* ce);
int execute_memory_doctor_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_memory_malloc_stats_command(zval*             object,
                                        int               argc,
                                        zval*             return_value,
                                        zend_class_entry* ce);
int execute_memory_purge_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_memory_stats_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_reset_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_save_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_time_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_lolwut_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_lastsave_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_scan_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_cluster_scan_command(const void* glide_client,
                                 char**      cursor,
                                 const char* pattern,
                                 size_t      pattern_len,
                                 long        count,
                                 bool        has_count,
                                 const char* type,
                                 size_t      type_len,
                                 bool        has_type,
                                 zval*       return_value);
int execute_sscan_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_copy_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_hscan_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_pfadd_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_pfcount_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_pfmerge_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_client_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_rawcommand_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_dbsize_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_select_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_move_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_echo_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_bitop_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_getbit_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_setbit_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_bitcount_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_bitpos_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_touch_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_wait_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_config_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_multi_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_pipeline_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_discard_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_exec_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_fcall_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_fcall_ro_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);

/* Forward declarations for script command functions */
void execute_script_flush_command(zval* object, zval* return_value, bool is_cluster);
void execute_script_exists_command(zval* object, zval* sha1s, zval* return_value, bool is_cluster);
void execute_script_show_command(
    zval* object, char* sha1, size_t sha1_len, zval* return_value, bool is_cluster);
void  execute_script_kill_command(zval* object, zval* return_value, bool is_cluster);
char* store_script_and_get_hash(const char* script);
void  execute_eval_command(zval* object, int argc, zval* return_value, bool is_cluster);
void  execute_evalsha_command(zval* object, int argc, zval* return_value, bool is_cluster);
void  execute_eval_ro_command(zval* object, int argc, zval* return_value, bool is_cluster);
void  execute_evalsha_ro_command(zval* object, int argc, zval* return_value, bool is_cluster);
int   execute_function_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_function_load_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_function_load_internal(zval*                object,
                                   valkey_glide_object* valkey_glide,
                                   char*                library_code,
                                   size_t               library_code_len,
                                   zend_bool            replace,
                                   zval*                return_value);
int execute_function_list_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_function_flush_command(zval*             object,
                                   int               argc,
                                   zval*             return_value,
                                   zend_class_entry* ce);
int execute_function_delete_command(zval*             object,
                                    int               argc,
                                    zval*             return_value,
                                    zend_class_entry* ce);
int execute_function_dump_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_function_restore_command(zval*             object,
                                     int               argc,
                                     zval*             return_value,
                                     zend_class_entry* ce);
int execute_function_kill_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_function_stats_command(zval*             object,
                                   int               argc,
                                   zval*             return_value,
                                   zend_class_entry* ce);
int execute_dump_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_restore_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_expire_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_expireat_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_pexpire_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_pexpireat_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_persist_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_expiretime_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_pexpiretime_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_mset_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_msetnx_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_type_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_append_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_delifeq_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_delex_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_getrange_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_sort_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_sort_ro_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);

int execute_mget_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_rename_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_renamenx_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_getdel_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_getex_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_incr_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_incrby_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_incrbyfloat_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_decr_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_decrby_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_mget_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_exists_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_touch_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
int execute_unlink_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);


/* ====================================================================
 * METHOD IMPLEMENTATION MACROS
 * ==================================================================== */

/* Generic helper for commands that follow the standard pattern:
 * call execute function, return on success, RETURN_FALSE on failure. */
#define STANDARD_METHOD_IMPL(class_name, method_name, execute_fn)     \
    PHP_METHOD(class_name, method_name) {                             \
        if (execute_fn(getThis(),                                     \
                       ZEND_NUM_ARGS(),                               \
                       return_value,                                  \
                       strcmp(#class_name, "ValkeyGlideCluster") == 0 \
                           ? get_valkey_glide_cluster_ce()            \
                           : get_valkey_glide_ce())) {                \
            return;                                                   \
        }                                                             \
        zval_ptr_dtor_nogc(return_value);                             \
        RETURN_FALSE;                                                 \
    }

#define ECHO_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, echo, execute_echo_command)

#define BITOP_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, bitop, execute_bitop_command)

#define GETBIT_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, getBit, execute_getbit_command)

#define SETBIT_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, setBit, execute_setbit_command)

#define BITCOUNT_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, bitcount, execute_bitcount_command)

#define BITPOS_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, bitpos, execute_bitpos_command)

/* DEL command needs special handling since it has different signature */
#define DEL_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, del, execute_del_command)

/* Additional unified macros for new converted commands */
#define SELECT_METHOD_IMPL(class_name)                                            \
    PHP_METHOD(class_name, select) {                                              \
        if (execute_select_command(getThis(),                                     \
                                   ZEND_NUM_ARGS(),                               \
                                   return_value,                                  \
                                   strcmp(#class_name, "ValkeyGlideCluster") == 0 \
                                       ? get_valkey_glide_cluster_ce()            \
                                       : get_valkey_glide_ce())) {                \
            APPLY_REPLY_LITERAL(return_value);                                    \
            return;                                                               \
        }                                                                         \
        zval_ptr_dtor_nogc(return_value);                                         \
        RETURN_FALSE;                                                             \
    }

#define GET_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, get, execute_get_command)

#define RANDOMKEY_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, randomKey, execute_randomkey_command)

#define STRLEN_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, strlen, execute_strlen_command)

#define TTL_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, ttl, execute_ttl_command)

#define PTTL_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, pttl, execute_pttl_command)

#define PING_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, ping, execute_ping_command)

#define INFO_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, info, execute_info_command)

/* Additional SET family macros */
#define SETEX_METHOD_IMPL(class_name)                                            \
    PHP_METHOD(class_name, setex) {                                              \
        if (execute_setex_command(getThis(),                                     \
                                  ZEND_NUM_ARGS(),                               \
                                  return_value,                                  \
                                  strcmp(#class_name, "ValkeyGlideCluster") == 0 \
                                      ? get_valkey_glide_cluster_ce()            \
                                      : get_valkey_glide_ce())) {                \
            APPLY_REPLY_LITERAL(return_value);                                   \
            return;                                                              \
        }                                                                        \
        zval_ptr_dtor_nogc(return_value);                                        \
        RETURN_FALSE;                                                            \
    }

#define PSETEX_METHOD_IMPL(class_name)                                            \
    PHP_METHOD(class_name, psetex) {                                              \
        if (execute_psetex_command(getThis(),                                     \
                                   ZEND_NUM_ARGS(),                               \
                                   return_value,                                  \
                                   strcmp(#class_name, "ValkeyGlideCluster") == 0 \
                                       ? get_valkey_glide_cluster_ce()            \
                                       : get_valkey_glide_ce())) {                \
            APPLY_REPLY_LITERAL(return_value);                                    \
            return;                                                               \
        }                                                                         \
        zval_ptr_dtor_nogc(return_value);                                         \
        RETURN_FALSE;                                                             \
    }

#define SETNX_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, setnx, execute_setnx_command)

#define SETRANGE_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, setRange, execute_setrange_command)

#define GETSET_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, getset, execute_getset_command)

#define SET_METHOD_IMPL(class_name)                                            \
    PHP_METHOD(class_name, set) {                                              \
        if (execute_set_command(getThis(),                                     \
                                ZEND_NUM_ARGS(),                               \
                                return_value,                                  \
                                strcmp(#class_name, "ValkeyGlideCluster") == 0 \
                                    ? get_valkey_glide_cluster_ce()            \
                                    : get_valkey_glide_ce())) {                \
            APPLY_REPLY_LITERAL(return_value);                                 \
            return;                                                            \
        }                                                                      \
        zval_ptr_dtor_nogc(return_value);                                      \
        RETURN_FALSE;                                                          \
    }

#define LCS_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, lcs, execute_lcs_command)

#define WATCH_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, watch, execute_watch_command)

#define UNWATCH_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, unwatch, execute_unwatch_command)

#define FLUSHDB_METHOD_IMPL(class_name)                                            \
    PHP_METHOD(class_name, flushDB) {                                              \
        if (execute_flushdb_command(getThis(),                                     \
                                    ZEND_NUM_ARGS(),                               \
                                    return_value,                                  \
                                    strcmp(#class_name, "ValkeyGlideCluster") == 0 \
                                        ? get_valkey_glide_cluster_ce()            \
                                        : get_valkey_glide_ce())) {                \
            APPLY_REPLY_LITERAL(return_value);                                     \
            return;                                                                \
        }                                                                          \
        zval_ptr_dtor_nogc(return_value);                                          \
        RETURN_FALSE;                                                              \
    }

#define FLUSHALL_METHOD_IMPL(class_name)                                            \
    PHP_METHOD(class_name, flushAll) {                                              \
        if (execute_flushall_command(getThis(),                                     \
                                     ZEND_NUM_ARGS(),                               \
                                     return_value,                                  \
                                     strcmp(#class_name, "ValkeyGlideCluster") == 0 \
                                         ? get_valkey_glide_cluster_ce()            \
                                         : get_valkey_glide_ce())) {                \
            APPLY_REPLY_LITERAL(return_value);                                      \
            return;                                                                 \
        }                                                                           \
        zval_ptr_dtor_nogc(return_value);                                           \
        RETURN_FALSE;                                                               \
    }

#define MIGRATE_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, migrate, execute_migrate_command)

#define BGSAVE_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, bgSave, execute_bgsave_command)

#define BGREWRITEAOF_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, bgRewriteAof, execute_bgrewriteaof_command)

#define FAILOVER_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, failover, execute_failover_command)

#define REPLICAOF_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, replicaof, execute_replicaof_command)

#define LATENCY_HISTORY_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, latencyHistory, execute_latency_history_command)

#define LATENCY_LATEST_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, latencyLatest, execute_latency_latest_command)

#define LATENCY_RESET_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, latencyReset, execute_latency_reset_command)

#define LATENCY_RESET_WITH_ROUTE_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(                                \
        class_name, latencyResetWithRoute, execute_latency_reset_with_route_command)

#define MEMORY_DOCTOR_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, memoryDoctor, execute_memory_doctor_command)

#define MEMORY_MALLOC_STATS_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, memoryMallocStats, execute_memory_malloc_stats_command)

#define MEMORY_PURGE_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, memoryPurge, execute_memory_purge_command)

#define MEMORY_STATS_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, memoryStats, execute_memory_stats_command)

#define RESET_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, reset, execute_reset_command)

#define SAVE_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, save, execute_save_command)

#define CLIENT_PAUSE_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, clientPause, execute_client_pause_command)

#define CLIENT_UNPAUSE_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, clientUnpause, execute_client_unpause_command)

#define CLIENT_TRACKING_INFO_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, clientTrackingInfo, execute_client_tracking_info_command)

#define SCAN_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, scan, execute_scan_command)

#define TIME_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, time, execute_time_command)

#define LOLWUT_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, lolwut, execute_lolwut_command)

#define LASTSAVE_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, lastSave, execute_lastsave_command)

#define SSCAN_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, sscan, execute_sscan_command)

#define COPY_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, copy, execute_copy_command)

#define HSCAN_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, hscan, execute_hscan_command)

#define PFADD_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, pfadd, execute_pfadd_command)

#define PFCOUNT_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, pfcount, execute_pfcount_command)

#define PFMERGE_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, pfmerge, execute_pfmerge_command)

#define CLIENT_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, client, execute_client_command)

#define RAWCOMMAND_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, rawcommand, execute_rawcommand_command)

#define DBSIZE_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, dbSize, execute_dbsize_command)

#define MOVE_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, move, execute_move_command)

#define DECRBY_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, decrBy, execute_decrby_command)

#define RENAME_METHOD_IMPL(class_name)                                            \
    PHP_METHOD(class_name, rename) {                                              \
        if (execute_rename_command(getThis(),                                     \
                                   ZEND_NUM_ARGS(),                               \
                                   return_value,                                  \
                                   strcmp(#class_name, "ValkeyGlideCluster") == 0 \
                                       ? get_valkey_glide_cluster_ce()            \
                                       : get_valkey_glide_ce())) {                \
            APPLY_REPLY_LITERAL(return_value);                                    \
            return;                                                               \
        }                                                                         \
        zval_ptr_dtor_nogc(return_value);                                         \
        RETURN_FALSE;                                                             \
    }

#define RENAMENX_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, renameNx, execute_renamenx_command)

#define GETDEL_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, getDel, execute_getdel_command)

#define GETEX_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, getEx, execute_getex_command)

#define INCR_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, incr, execute_incr_command)

#define INCRBY_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, incrBy, execute_incrby_command)

#define INCRBYFLOAT_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, incrByFloat, execute_incrbyfloat_command)

#define DECR_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, decr, execute_decr_command)

#define MGET_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, mget, execute_mget_command)

#define EXISTS_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, exists, execute_exists_command)

#define TOUCH_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, touch, execute_touch_command)

#define UNLINK_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, unlink, execute_unlink_command)

#define WAIT_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, wait, execute_wait_command)

#define CONFIG_METHOD_IMPL(class_name)                                            \
    PHP_METHOD(class_name, config) {                                              \
        if (execute_config_command(getThis(),                                     \
                                   ZEND_NUM_ARGS(),                               \
                                   return_value,                                  \
                                   strcmp(#class_name, "ValkeyGlideCluster") == 0 \
                                       ? get_valkey_glide_cluster_ce()            \
                                       : get_valkey_glide_ce())) {                \
            APPLY_REPLY_LITERAL(return_value);                                    \
            return;                                                               \
        }                                                                         \
        zval_ptr_dtor_nogc(return_value);                                         \
        RETURN_FALSE;                                                             \
    }

#define FUNCTION_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, function, execute_function_command)

#define SCRIPT_METHOD_IMPL(class_name)                                        \
    PHP_METHOD(class_name, script) {                                          \
        execute_script_command(getThis(),                                     \
                               ZEND_NUM_ARGS(),                               \
                               return_value,                                  \
                               strcmp(#class_name, "ValkeyGlideCluster") == 0 \
                                   ? get_valkey_glide_cluster_ce()            \
                                   : get_valkey_glide_ce());                  \
        /* No operation returns null on success: null means it failed */      \
        if (Z_TYPE_P(return_value) == IS_NULL) {                              \
            RETURN_FALSE;                                                     \
        }                                                                     \
    }

#define EVAL_METHOD_IMPL(class_name)                                          \
    PHP_METHOD(class_name, eval) {                                            \
        execute_eval_command(getThis(),                                       \
                             ZEND_NUM_ARGS(),                                 \
                             return_value,                                    \
                             strcmp(#class_name, "ValkeyGlideCluster") == 0); \
    }

#define EVALSHA_METHOD_IMPL(class_name)                                          \
    PHP_METHOD(class_name, evalsha) {                                            \
        execute_evalsha_command(getThis(),                                       \
                                ZEND_NUM_ARGS(),                                 \
                                return_value,                                    \
                                strcmp(#class_name, "ValkeyGlideCluster") == 0); \
    }

#define EVAL_RO_METHOD_IMPL(class_name)                                          \
    PHP_METHOD(class_name, eval_ro) {                                            \
        execute_eval_ro_command(getThis(),                                       \
                                ZEND_NUM_ARGS(),                                 \
                                return_value,                                    \
                                strcmp(#class_name, "ValkeyGlideCluster") == 0); \
    }

#define EVALSHA_RO_METHOD_IMPL(class_name)                                          \
    PHP_METHOD(class_name, evalsha_ro) {                                            \
        execute_evalsha_ro_command(getThis(),                                       \
                                   ZEND_NUM_ARGS(),                                 \
                                   return_value,                                    \
                                   strcmp(#class_name, "ValkeyGlideCluster") == 0); \
    }

#define MULTI_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, multi, execute_multi_command)

#define PIPELINE_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, pipeline, execute_pipeline_command)

#define DISCARD_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, discard, execute_discard_command)

#define EXEC_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, exec, execute_exec_command)

#define FCALL_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, fcall, execute_fcall_command)

#define FCALL_RO_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, fcall_ro, execute_fcall_ro_command)

#define SCRIPT_EXISTS_METHOD_IMPL(class_name)                                 \
    PHP_METHOD(class_name, scriptExists) {                                    \
        zval* sha1s;                                                          \
        ZEND_PARSE_PARAMETERS_START(1, 1)                                     \
        Z_PARAM_ARRAY(sha1s)                                                  \
        ZEND_PARSE_PARAMETERS_END();                                          \
        execute_script_exists_command(getThis(), sha1s, return_value, false); \
    }

#define SCRIPT_SHOW_METHOD_IMPL(class_name)                                          \
    PHP_METHOD(class_name, scriptShow) {                                             \
        char*  sha1;                                                                 \
        size_t sha1_len;                                                             \
        ZEND_PARSE_PARAMETERS_START(1, 1)                                            \
        Z_PARAM_STRING(sha1, sha1_len)                                               \
        ZEND_PARSE_PARAMETERS_END();                                                 \
        execute_script_show_command(getThis(), sha1, sha1_len, return_value, false); \
    }

#define SCRIPT_KILL_METHOD_IMPL(class_name)                          \
    PHP_METHOD(class_name, scriptKill) {                             \
        execute_script_kill_command(getThis(), return_value, false); \
    }

#define SCRIPT_FLUSH_METHOD_IMPL(class_name)                          \
    PHP_METHOD(class_name, scriptFlush) {                             \
        execute_script_flush_command(getThis(), return_value, false); \
    }

#define DUMP_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, dump, execute_dump_command)

#define RESTORE_METHOD_IMPL(class_name)                                            \
    PHP_METHOD(class_name, restore) {                                              \
        if (execute_restore_command(getThis(),                                     \
                                    ZEND_NUM_ARGS(),                               \
                                    return_value,                                  \
                                    strcmp(#class_name, "ValkeyGlideCluster") == 0 \
                                        ? get_valkey_glide_cluster_ce()            \
                                        : get_valkey_glide_ce())) {                \
            APPLY_REPLY_LITERAL(return_value);                                     \
            return;                                                                \
        }                                                                          \
        zval_ptr_dtor_nogc(return_value);                                          \
        RETURN_FALSE;                                                              \
    }

#define EXPIRE_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, expire, execute_expire_command)

#define EXPIREAT_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, expireAt, execute_expireat_command)

#define PEXPIRE_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, pexpire, execute_pexpire_command)

#define PEXPIREAT_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, pexpireAt, execute_pexpireat_command)

#define PERSIST_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, persist, execute_persist_command)

#define EXPIRETIME_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, expiretime, execute_expiretime_command)

#define PEXPIRETIME_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, pexpiretime, execute_pexpiretime_command)

#define MSET_METHOD_IMPL(class_name)                                            \
    PHP_METHOD(class_name, mset) {                                              \
        if (execute_mset_command(getThis(),                                     \
                                 ZEND_NUM_ARGS(),                               \
                                 return_value,                                  \
                                 strcmp(#class_name, "ValkeyGlideCluster") == 0 \
                                     ? get_valkey_glide_cluster_ce()            \
                                     : get_valkey_glide_ce())) {                \
            APPLY_REPLY_LITERAL(return_value);                                  \
            return;                                                             \
        }                                                                       \
        zval_ptr_dtor_nogc(return_value);                                       \
        RETURN_FALSE;                                                           \
    }

#define MSETNX_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, msetnx, execute_msetnx_command)

#define TYPE_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, type, execute_type_command)

#define APPEND_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, append, execute_append_command)

#define DELIFEQ_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, delIfEq, execute_delifeq_command)
#define DELEX_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, delex, execute_delex_command)

#define GETRANGE_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, getRange, execute_getrange_command)

#define SORT_METHOD_IMPL(class_name) STANDARD_METHOD_IMPL(class_name, sort, execute_sort_command)

#define SORT_RO_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, sort_ro, execute_sort_ro_command)


#define OBJECT_METHOD_IMPL(class_name) \
    STANDARD_METHOD_IMPL(class_name, object, execute_object_command)

/* Function command declarations */
int  execute_function_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
void execute_script_command(zval* object, int argc, zval* return_value, zend_class_entry* ce);
/* E_DEPRECATED for a Lua nil returned as null (no OPT_SCRIPT_NIL_AS_FALSE). TODO(#576): remove */
void valkey_glide_deprecate_script_nil(void);
/* Helper macro to convert true to "OK" string if OPT_REPLY_LITERAL is enabled
 * This macro fetches the valkey_glide object internally and applies the transformation.
 * Usage: APPLY_REPLY_LITERAL(return_value);
 */
#define APPLY_REPLY_LITERAL(rv)                                                             \
    do {                                                                                    \
        valkey_glide_object* _valkey_glide =                                                \
            VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis());               \
        if (_valkey_glide && _valkey_glide->opt_reply_literal && Z_TYPE_P(rv) == IS_TRUE) { \
            zval_ptr_dtor_nogc(rv);                                                         \
            ZVAL_STRING(rv, "OK");                                                          \
        }                                                                                   \
    } while (0)

static inline void valkey_glide_legacy_reply_literal_deprecated(void) {
    php_error_docref(NULL,
                     E_DEPRECATED,
                     "Option 1 is deprecated, use OPT_REPLY_LITERAL (8), the PHPRedis value");
}

/* OPT_SCRIPT_NIL_AS_FALSE is ValkeyGlide only: ValkeyGlideCluster rejects it and keeps returning a
 * Lua nil as null, as PHPRedis RedisCluster does. TODO(#576): remove in 2.0 */
static inline bool valkey_glide_set_nil_false(valkey_glide_object* valkey_glide, zval* value) {
    if (instanceof_function(valkey_glide->std.ce, get_valkey_glide_cluster_ce())) {
        return false;
    }
    valkey_glide->script_nil_as_false = zend_is_true(value);
    return true;
}

/* The deprecated OPT_REPLY_LITERAL value 1 is PHPRedis's OPT_SERIALIZER, whose values are ints, so
 * setOption treats it as OPT_REPLY_LITERAL only when the value is a bool. Any other value sets
 * OPT_SERIALIZER, converted to an int as PHPRedis does: SERIALIZER_NONE succeeds and any other
 * serializer fails. Returns false when the option should be rejected, including when an error
 * handler throws on the deprecation notice. */
static inline bool valkey_glide_set_option_1(valkey_glide_object* valkey_glide, zval* value) {
    if (Z_TYPE_P(value) != IS_TRUE && Z_TYPE_P(value) != IS_FALSE) {
        if (zval_get_long(value) != VALKEY_GLIDE_SERIALIZER_NONE) {
            return false;
        }
        valkey_glide->legacy_reply_literal = false;
        return true;
    }
    valkey_glide_legacy_reply_literal_deprecated();
    if (EG(exception)) {
        return false;
    }
    valkey_glide->opt_reply_literal    = Z_TYPE_P(value) == IS_TRUE;
    valkey_glide->legacy_reply_literal = true;
    return true;
}

/* OPT_COMPRESSION, converted to an int as PHPRedis does: COMPRESSION_NONE succeeds and any other
 * compression fails. It neither reflects nor changes the compression connection option. */
static inline bool valkey_glide_set_compression(zval* value) {
    return zval_get_long(value) == VALKEY_GLIDE_COMPRESSION_NONE;
}

/* Option methods - matching PHPRedis setOption/getOption API. See valkey_glide_get_option_1() for
 * what getOption(1) answers. */
#define SETOPTION_METHOD_IMPL(class_name)                                     \
    PHP_METHOD(class_name, setOption) {                                       \
        zend_long option;                                                     \
        zval*     value;                                                      \
                                                                              \
        ZEND_PARSE_PARAMETERS_START(2, 2)                                     \
        Z_PARAM_LONG(option)                                                  \
        Z_PARAM_ZVAL(value)                                                   \
        ZEND_PARSE_PARAMETERS_END();                                          \
                                                                              \
        valkey_glide_object* valkey_glide =                                   \
            VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis()); \
        if (!valkey_glide) {                                                  \
            RETURN_FALSE;                                                     \
        }                                                                     \
                                                                              \
        switch (option) {                                                     \
            case VALKEY_GLIDE_OPT_REPLY_LITERAL:                              \
                valkey_glide->opt_reply_literal    = zend_is_true(value);     \
                valkey_glide->legacy_reply_literal = false;                   \
                RETURN_TRUE;                                                  \
            case VALKEY_GLIDE_OPT_PREFIX:                                     \
                RETURN_BOOL(valkey_glide_set_prefix(valkey_glide, value));    \
            case VALKEY_GLIDE_OPT_SCAN:                                       \
                switch (zval_get_long(value)) {                               \
                    case VALKEY_GLIDE_SCAN_NORETRY:                           \
                        valkey_glide->scan_retry = false;                     \
                        RETURN_TRUE;                                          \
                    case VALKEY_GLIDE_SCAN_RETRY:                             \
                        valkey_glide->scan_retry = true;                      \
                        RETURN_TRUE;                                          \
                    case VALKEY_GLIDE_SCAN_PREFIX:                            \
                        valkey_glide->scan_prefix = true;                     \
                        RETURN_TRUE;                                          \
                    case VALKEY_GLIDE_SCAN_NOPREFIX:                          \
                        valkey_glide->scan_prefix = false;                    \
                        RETURN_TRUE;                                          \
                    case VALKEY_GLIDE_SCAN_FINISHED_FALSE:                    \
                        valkey_glide->scan_false_at_end = true;               \
                        RETURN_TRUE;                                          \
                    case VALKEY_GLIDE_SCAN_FINISHED_RESTART:                  \
                        valkey_glide->scan_false_at_end = false;              \
                        RETURN_TRUE;                                          \
                    default:                                                  \
                        RETURN_FALSE;                                         \
                }                                                             \
            case VALKEY_GLIDE_OPT_SERIALIZER:                                 \
                RETURN_BOOL(valkey_glide_set_option_1(valkey_glide, value));  \
            case VALKEY_GLIDE_OPT_SLAVE_FAILOVER:                             \
                RETURN_BOOL(valkey_glide_set_failover(valkey_glide, value));  \
            case VALKEY_GLIDE_OPT_COMPRESSION:                                \
                RETURN_BOOL(valkey_glide_set_compression(value));             \
            case VALKEY_GLIDE_OPT_THROW_ON_IO_ERROR:                          \
                valkey_glide->throw_on_io_error = zend_is_true(value);        \
                RETURN_TRUE;                                                  \
            case VALKEY_GLIDE_OPT_PSUBSCRIBE_PHPREDIS_ORDER:                  \
                valkey_glide->psubscribe_phpredis = zend_is_true(value);      \
                RETURN_TRUE;                                                  \
            case VALKEY_GLIDE_OPT_REPORT_SERIALIZER:                          \
                valkey_glide->report_serializer = zend_is_true(value);        \
                RETURN_TRUE;                                                  \
            case VALKEY_GLIDE_OPT_SCRIPT_NIL_AS_FALSE:                        \
                RETURN_BOOL(valkey_glide_set_nil_false(valkey_glide, value)); \
            default:                                                          \
                RETURN_FALSE;                                                 \
        }                                                                     \
    }

/* OPT_SCAN as getOption() reports it: a bitmask of SCAN_RETRY and SCAN_PREFIX,
 * as in PHPRedis, and the GLIDE-only SCAN_FINISHED_FALSE */
static inline zend_long valkey_glide_scan_option(const valkey_glide_object* valkey_glide) {
    return (valkey_glide->scan_retry ? VALKEY_GLIDE_SCAN_RETRY : 0) |
           (valkey_glide->scan_prefix ? VALKEY_GLIDE_SCAN_PREFIX : 0) |
           (valkey_glide->scan_false_at_end ? VALKEY_GLIDE_SCAN_FINISHED_FALSE : 0);
}

/* OPT_REPLY_LITERAL is on and was last set through the deprecated option 1 */
static inline bool valkey_glide_legacy_reply_literal_on(const valkey_glide_object* valkey_glide) {
    return valkey_glide->legacy_reply_literal && valkey_glide->opt_reply_literal;
}

/* getOption(1). While OPT_REPLY_LITERAL is on through the deprecated option 1, it answers true with
 * that option's deprecation notice. Otherwise, with OPT_REPORT_SERIALIZER on, it answers
 * SERIALIZER_NONE, as PHPRedis code reading OPT_SERIALIZER expects (Laravel's check is strict, so
 * it needs the int). With OPT_REPORT_SERIALIZER off it keeps answering the OPT_REPLY_LITERAL bool,
 * and emits E_DEPRECATED since that answer becomes SERIALIZER_NONE in the next major release. The
 * notice fires on the read, the only place the old answer is used: setOption(1, int) and
 * OPT_REPLY_LITERAL (8) don't depend on it. The OPT_SERIALIZER and SERIALIZER_NONE class constants
 * are not defined until then: Laravel reads getOption(Redis::OPT_SERIALIZER) once
 * Redis::OPT_SERIALIZER is defined, which registerPHPRedisAliases() would otherwise make it. */
static inline void valkey_glide_get_option_1(const valkey_glide_object* valkey_glide,
                                             zval*                      return_value) {
    if (valkey_glide_legacy_reply_literal_on(valkey_glide)) {
        valkey_glide_legacy_reply_literal_deprecated();
        RETURN_TRUE;
    }
    /* TODO(#575): answer SERIALIZER_NONE by default and drop OPT_REPORT_SERIALIZER */
    if (valkey_glide->report_serializer) {
        RETURN_LONG(VALKEY_GLIDE_SERIALIZER_NONE);
    }
    /* Read before the notice: an error handler may change OPT_REPLY_LITERAL */
    bool reply_literal = valkey_glide->opt_reply_literal;
    php_error_docref(NULL,
                     E_DEPRECATED,
                     "getOption(1) returns the OPT_REPLY_LITERAL setting, and will return 0 "
                     "(PHPRedis SERIALIZER_NONE) in the next major release. Read "
                     "OPT_REPLY_LITERAL (8), or set OPT_REPORT_SERIALIZER to get 0 now");
    if (EG(exception)) {
        return;
    }
    RETURN_BOOL(reply_literal);
}

#define GETOPTION_METHOD_IMPL(class_name)                                     \
    PHP_METHOD(class_name, getOption) {                                       \
        zend_long option;                                                     \
                                                                              \
        ZEND_PARSE_PARAMETERS_START(1, 1)                                     \
        Z_PARAM_LONG(option)                                                  \
        ZEND_PARSE_PARAMETERS_END();                                          \
                                                                              \
        valkey_glide_object* valkey_glide =                                   \
            VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis()); \
        if (!valkey_glide) {                                                  \
            RETURN_FALSE;                                                     \
        }                                                                     \
                                                                              \
        switch (option) {                                                     \
            case VALKEY_GLIDE_OPT_SERIALIZER:                                 \
                valkey_glide_get_option_1(valkey_glide, return_value);        \
                return;                                                       \
            case VALKEY_GLIDE_OPT_REPLY_LITERAL:                              \
                RETURN_BOOL(valkey_glide->opt_reply_literal);                 \
            case VALKEY_GLIDE_OPT_PREFIX:                                     \
                if (valkey_glide->prefix) {                                   \
                    RETURN_STR_COPY(valkey_glide->prefix);                    \
                }                                                             \
                RETURN_NULL();                                                \
            case VALKEY_GLIDE_OPT_SCAN:                                       \
                RETURN_LONG(valkey_glide_scan_option(valkey_glide));          \
            case VALKEY_GLIDE_OPT_COMPRESSION:                                \
                RETURN_LONG(VALKEY_GLIDE_COMPRESSION_NONE);                   \
            case VALKEY_GLIDE_OPT_THROW_ON_IO_ERROR:                          \
                RETURN_BOOL(valkey_glide->throw_on_io_error);                 \
            case VALKEY_GLIDE_OPT_PSUBSCRIBE_PHPREDIS_ORDER:                  \
                RETURN_BOOL(valkey_glide->psubscribe_phpredis);               \
            case VALKEY_GLIDE_OPT_REPORT_SERIALIZER:                          \
                RETURN_BOOL(valkey_glide->report_serializer);                 \
            case VALKEY_GLIDE_OPT_SCRIPT_NIL_AS_FALSE:                        \
                RETURN_BOOL(valkey_glide->script_nil_as_false);               \
            case VALKEY_GLIDE_OPT_SLAVE_FAILOVER: {                           \
                /* A reused persistent client has no connection_request */    \
                zend_class_entry* cluster_ce = get_valkey_glide_cluster_ce(); \
                if (!valkey_glide->glide_client ||                            \
                    !instanceof_function(valkey_glide->std.ce, cluster_ce)) { \
                    RETURN_FALSE;                                             \
                }                                                             \
                RETURN_LONG(valkey_glide->opt_slave_failover);                \
            }                                                                 \
            default:                                                          \
                RETURN_FALSE;                                                 \
        }                                                                     \
    }

/* Key prefix helper - matching PHPRedis _prefix() */
#define PREFIX_METHOD_IMPL(class_name)                                                   \
    PHP_METHOD(class_name, _prefix) {                                                    \
        zend_string* key;                                                                \
                                                                                         \
        ZEND_PARSE_PARAMETERS_START(1, 1)                                                \
        Z_PARAM_STR(key)                                                                 \
        ZEND_PARSE_PARAMETERS_END();                                                     \
                                                                                         \
        valkey_glide_object* valkey_glide =                                              \
            VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis());            \
                                                                                         \
        RETURN_STR(valkey_glide_prefix_key(valkey_glide, ZSTR_VAL(key), ZSTR_LEN(key))); \
    }

/* A value as PHPRedis serializes it with SERIALIZER_NONE: a string unchanged, "Array" for an
 * array, "Object" for an object, and PHP's string conversion of anything else */
static inline zend_string* valkey_glide_serialize_none(zval* value) {
    switch (Z_TYPE_P(value)) {
        case IS_STRING:
            return zend_string_copy(Z_STR_P(value));
        case IS_ARRAY:
            return zend_string_init("Array", sizeof("Array") - 1, 0);
        case IS_OBJECT:
            return zend_string_init("Object", sizeof("Object") - 1, 0);
        default:
            return zval_get_string_func(value);
    }
}

/* Serialization helpers - matching PHPRedis _serialize/_unserialize/_pack/_unpack with
 * SERIALIZER_NONE and COMPRESSION_NONE, the only serializer and compression GLIDE has. They don't
 * use the connection. */
#define SERIALIZE_METHOD_IMPL(class_name, method)       \
    PHP_METHOD(class_name, method) {                    \
        zval* value;                                    \
                                                        \
        ZEND_PARSE_PARAMETERS_START(1, 1)               \
        Z_PARAM_ZVAL(value)                             \
        ZEND_PARSE_PARAMETERS_END();                    \
                                                        \
        RETURN_STR(valkey_glide_serialize_none(value)); \
    }

#define UNSERIALIZE_METHOD_IMPL(class_name, method) \
    PHP_METHOD(class_name, method) {                \
        zend_string* value;                         \
                                                    \
        ZEND_PARSE_PARAMETERS_START(1, 1)           \
        Z_PARAM_STR(value)                          \
        ZEND_PARSE_PARAMETERS_END();                \
                                                    \
        RETURN_STR_COPY(value);                     \
    }

#define SERIALIZATION_METHODS_IMPL(class_name)        \
    SERIALIZE_METHOD_IMPL(class_name, _serialize)     \
    UNSERIALIZE_METHOD_IMPL(class_name, _unserialize) \
    SERIALIZE_METHOD_IMPL(class_name, _pack)          \
    UNSERIALIZE_METHOD_IMPL(class_name, _unpack)

/* Error introspection methods - matching PHPRedis getLastError/clearLastError API */
#define GETLASTERROR_METHOD_IMPL(class_name)                                  \
    PHP_METHOD(class_name, getLastError) {                                    \
        ZEND_PARSE_PARAMETERS_NONE();                                         \
                                                                              \
        valkey_glide_object* valkey_glide =                                   \
            VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis()); \
        if (!valkey_glide || !valkey_glide->last_error) {                     \
            RETURN_NULL();                                                    \
        }                                                                     \
                                                                              \
        RETURN_STR_COPY(valkey_glide->last_error);                            \
    }

#define CLEARLASTERROR_METHOD_IMPL(class_name)                                \
    PHP_METHOD(class_name, clearLastError) {                                  \
        ZEND_PARSE_PARAMETERS_NONE();                                         \
                                                                              \
        valkey_glide_object* valkey_glide =                                   \
            VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, getThis()); \
        valkey_glide_clear_last_error(valkey_glide);                          \
                                                                              \
        RETURN_TRUE;                                                          \
    }

/* FFI Compression functions - Statistics struct already defined in glide_bindings.h */
unsigned long get_min_compressed_size(void);

/* ====================================================================
 * STATISTICS METHOD IMPLEMENTATION MACRO
 * ==================================================================== */

#define GET_STATISTICS_METHOD_IMPL(class_name)                                                    \
    PHP_METHOD(class_name, getStatistics) {                                                       \
        ZEND_PARSE_PARAMETERS_NONE();                                                             \
                                                                                                  \
        Statistics stats = get_statistics();                                                      \
                                                                                                  \
        array_init(return_value);                                                                 \
        add_assoc_long(return_value, "total_connections", stats.total_connections);               \
        add_assoc_long(return_value, "total_clients", stats.total_clients);                       \
        add_assoc_long(return_value, "total_values_compressed", stats.total_values_compressed);   \
        add_assoc_long(                                                                           \
            return_value, "total_values_decompressed", stats.total_values_decompressed);          \
        add_assoc_long(return_value, "total_original_bytes", stats.total_original_bytes);         \
        add_assoc_long(return_value, "total_bytes_compressed", stats.total_bytes_compressed);     \
        add_assoc_long(return_value, "total_bytes_decompressed", stats.total_bytes_decompressed); \
        add_assoc_long(                                                                           \
            return_value, "compression_skipped_count", stats.compression_skipped_count);          \
        valkey_glide_persistent_add_statistics(return_value);                                     \
    }

#endif /* VALKEY_GLIDE_COMMANDS_COMMON_H */
