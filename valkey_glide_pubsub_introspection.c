/** Copyright Valkey GLIDE Project Contributors - SPDX Identifier: Apache-2.0 */

#include "valkey_glide_pubsub_introspection.h"

#include "command_response.h"
#include "include/glide/command_request.pb-c.h"
#include "include/glide_bindings.h"
#include "logger.h"
#include "php.h"
#include "valkey_glide_commands_common.h"
#include "valkey_glide_pubsub_common.h"
#include "zend_exceptions.h"

// Helper: Execute PUBSUB NUMSUB or PUBSUB SHARDNUMSUB with an array of channels
static void execute_numsub_command(const void*      connection,
                                   zval*            client_obj,
                                   zval*            arg,
                                   enum RequestType request_type,
                                   const char*      log_name,
                                   const char*      invalid_arg_msg,
                                   const char*      failure_msg,
                                   zval*            return_value) {
    if (!arg || Z_TYPE_P(arg) != IS_ARRAY) {
        zend_throw_exception(get_valkey_glide_exception_ce(), invalid_arg_msg, 0);
        RETURN_FALSE;
    }

    uint32_t      argc     = 0;
    zend_string** channels = pubsub_strings_from_array(Z_ARRVAL_P(arg), &argc);
    if (!channels) {
        RETURN_FALSE;
    }
    connection = pubsub_current_client(client_obj);
    if (!connection) {
        pubsub_strings_free(channels, argc);
        RETURN_FALSE;
    }

    uintptr_t*     args     = argc ? emalloc(argc * sizeof(uintptr_t)) : NULL;
    unsigned long* args_len = argc ? emalloc(argc * sizeof(unsigned long)) : NULL;

    for (uint32_t i = 0; i < argc; i++) {
        args[i]     = (uintptr_t) ZSTR_VAL(channels[i]);
        args_len[i] = ZSTR_LEN(channels[i]);
    }

    struct CommandResult* result = pubsub_command(connection, request_type, argc, args, args_len);
    if (args)
        efree(args);
    if (args_len)
        efree(args_len);
    pubsub_strings_free(channels, argc);

    if (result && result->response && !result->command_error) {
        command_response_to_zval(result->response, return_value, 0, false);
        free_command_result(result);
    } else {
        const char* error_msg =
            result && result->command_error && result->command_error->command_error_message
                ? result->command_error->command_error_message
                : failure_msg;
        VALKEY_LOG_ERROR(log_name, error_msg);
        zend_throw_exception(get_valkey_glide_exception_ce(), error_msg, 0);
        if (result)
            free_command_result(result);
        RETURN_FALSE;
    }
}

// Convert a CHANNELS or SHARDCHANNELS pattern without changing the caller's
// value, then read the client again: the conversion may run user code that
// closes it. NULL with an exception thrown on failure
static zend_string* pubsub_pattern_arg(zval* arg, const void** connection, zval* client_obj) {
    zend_string* pattern = zval_try_get_string(arg);
    if (!pattern) {
        return NULL;
    }
    *connection = pubsub_current_client(client_obj);
    if (!*connection) {
        zend_string_release(pattern);
        return NULL;
    }
    return pattern;
}

void valkey_glide_pubsub_impl(INTERNAL_FUNCTION_PARAMETERS, const void* connection) {
    zend_string* subcommand;
    zval*        arg = NULL;

    ZEND_PARSE_PARAMETERS_START(1, 2)
    Z_PARAM_STR(subcommand)
    Z_PARAM_OPTIONAL
    Z_PARAM_ZVAL(arg)
    ZEND_PARSE_PARAMETERS_END();

    // Z_PARAM_STR() calls __toString() on objects, which may have closed the client
    connection = pubsub_current_client(ZEND_THIS);
    if (!connection) {
        RETURN_FALSE;
    }

    const char* cmd     = ZSTR_VAL(subcommand);
    size_t      cmd_len = ZSTR_LEN(subcommand);

    if (strcasecmp(cmd, "channels") == 0) {
        // PUBSUB CHANNELS [pattern]
        uint32_t       argc     = arg ? 1 : 0;
        uintptr_t*     args     = argc ? emalloc(argc * sizeof(uintptr_t)) : NULL;
        unsigned long* args_len = argc ? emalloc(argc * sizeof(unsigned long)) : NULL;

        zend_string* pattern = NULL;
        if (arg) {
            pattern = pubsub_pattern_arg(arg, &connection, ZEND_THIS);
            if (!pattern) {
                efree(args);
                efree(args_len);
                RETURN_FALSE;
            }
            args[0]     = (uintptr_t) ZSTR_VAL(pattern);
            args_len[0] = ZSTR_LEN(pattern);
        }

        struct CommandResult* result =
            command(connection,
                    0,
                    (enum RequestType) COMMAND_REQUEST__REQUEST_TYPE__PubSubChannels,
                    argc,
                    args,
                    args_len,
                    NULL,
                    0,
                    0);
        valkey_glide_note_io_error(connection, result);
        /* A lazy client's resolver may have closed clients while it ran */
        valkey_glide_run_deferred_closes();
        if (args)
            efree(args);
        if (args_len)
            efree(args_len);
        if (pattern)
            zend_string_release(pattern);

        if (result && result->response && !result->command_error) {
            command_response_to_zval(result->response, return_value, 0, false);
            free_command_result(result);
        } else {
            const char* error_msg =
                result && result->command_error && result->command_error->command_error_message
                    ? result->command_error->command_error_message
                    : "PUBSUB CHANNELS command failed";
            VALKEY_LOG_ERROR("pubsub_channels", error_msg);
            zend_throw_exception(get_valkey_glide_exception_ce(), error_msg, 0);
            if (result)
                free_command_result(result);
            RETURN_FALSE;
        }
    } else if (strcasecmp(cmd, "numsub") == 0) {
        // PUBSUB NUMSUB [channel ...]
        execute_numsub_command(connection,
                               ZEND_THIS,
                               arg,
                               (enum RequestType) COMMAND_REQUEST__REQUEST_TYPE__PubSubNumSub,
                               "pubsub_numsub",
                               "NUMSUB requires array of channels",
                               "PUBSUB NUMSUB command failed",
                               return_value);
    } else if (strcasecmp(cmd, "shardchannels") == 0) {
        // PUBSUB SHARDCHANNELS [pattern]
        // Treat an explicit PHP null the same as an omitted argument so that
        // pubsub('shardchannels', null) matches pubsub('shardchannels').
        bool           has_pattern = arg && Z_TYPE_P(arg) != IS_NULL;
        uint32_t       argc        = has_pattern ? 1 : 0;
        uintptr_t*     args        = argc ? emalloc(argc * sizeof(uintptr_t)) : NULL;
        unsigned long* args_len    = argc ? emalloc(argc * sizeof(unsigned long)) : NULL;

        zend_string* pattern = NULL;
        if (has_pattern) {
            pattern = pubsub_pattern_arg(arg, &connection, ZEND_THIS);
            if (!pattern) {
                efree(args);
                efree(args_len);
                RETURN_FALSE;
            }
            args[0]     = (uintptr_t) ZSTR_VAL(pattern);
            args_len[0] = ZSTR_LEN(pattern);
        }

        struct CommandResult* result =
            command(connection,
                    0,
                    (enum RequestType) COMMAND_REQUEST__REQUEST_TYPE__PubSubShardChannels,
                    argc,
                    args,
                    args_len,
                    NULL,
                    0,
                    0);
        valkey_glide_note_io_error(connection, result);
        /* A lazy client's resolver may have closed clients while it ran */
        valkey_glide_run_deferred_closes();
        if (args)
            efree(args);
        if (args_len)
            efree(args_len);
        if (pattern)
            zend_string_release(pattern);

        if (result && result->response && !result->command_error) {
            command_response_to_zval(result->response, return_value, 0, false);
            free_command_result(result);
        } else {
            const char* error_msg =
                result && result->command_error && result->command_error->command_error_message
                    ? result->command_error->command_error_message
                    : "PUBSUB SHARDCHANNELS command failed";
            VALKEY_LOG_ERROR("pubsub_shardchannels", error_msg);
            zend_throw_exception(get_valkey_glide_exception_ce(), error_msg, 0);
            if (result)
                free_command_result(result);
            RETURN_FALSE;
        }
    } else if (strcasecmp(cmd, "shardnumsub") == 0) {
        // PUBSUB SHARDNUMSUB [shardchannel ...]
        execute_numsub_command(connection,
                               ZEND_THIS,
                               arg,
                               (enum RequestType) COMMAND_REQUEST__REQUEST_TYPE__PubSubShardNumSub,
                               "pubsub_shardnumsub",
                               "SHARDNUMSUB requires array of channels",
                               "PUBSUB SHARDNUMSUB command failed",
                               return_value);
    } else if (strcasecmp(cmd, "numpat") == 0) {
        // PUBSUB NUMPAT
        struct CommandResult* result =
            command(connection,
                    0,
                    (enum RequestType) COMMAND_REQUEST__REQUEST_TYPE__PubSubNumPat,
                    0,
                    NULL,
                    NULL,
                    NULL,
                    0,
                    0);
        valkey_glide_note_io_error(connection, result);
        /* A lazy client's resolver may have closed clients while it ran */
        valkey_glide_run_deferred_closes();

        if (result && result->response && !result->command_error) {
            command_response_to_zval(result->response, return_value, 0, false);
            free_command_result(result);
        } else {
            const char* error_msg =
                result && result->command_error && result->command_error->command_error_message
                    ? result->command_error->command_error_message
                    : "PUBSUB NUMPAT command failed";
            VALKEY_LOG_ERROR("pubsub_numpat", error_msg);
            zend_throw_exception(get_valkey_glide_exception_ce(), error_msg, 0);
            if (result)
                free_command_result(result);
            RETURN_FALSE;
        }
    } else {
        zend_throw_exception(get_valkey_glide_exception_ce(), "Invalid PUBSUB subcommand", 0);
        RETURN_FALSE;
    }
}
