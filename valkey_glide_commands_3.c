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

#include "command_response.h"
#include "ext/standard/php_var.h"
#include "include/glide_bindings.h"
#include "valkey_glide_commands_common.h"
#include "valkey_glide_core_common.h"
#include "valkey_glide_hash_common.h"
#include "valkey_glide_persistent.h"
#include "valkey_glide_prefix.h"
#include "valkey_glide_z_common.h"

/* Helper functions for batch state management */
static void expand_command_buffer(valkey_glide_object* valkey_glide);

/* Helper function to process array arguments for FCALL commands */
static void process_array_to_args(zval*          array,
                                  uintptr_t*     cmd_args,
                                  unsigned long* args_len,
                                  unsigned long* arg_index,
                                  zend_string**  converted,
                                  unsigned long* converted_count);

/* Helper function for function LIST command with pre-parsed arguments */
static int execute_function_list_command_with_args(zval*             object,
                                                   char*             library_name,
                                                   size_t            library_name_len,
                                                   zval*             return_value,
                                                   zend_class_entry* ce) {
    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide->glide_client) {
        ZVAL_FALSE(return_value);
        return 0;
    }

    CommandResult* result;
    if (library_name && library_name_len > 0) {
        uintptr_t     cmd_args[1] = {(uintptr_t) library_name};
        unsigned long args_len[1] = {library_name_len};
        result = execute_command(valkey_glide->glide_client, FunctionList, 1, cmd_args, args_len);
    } else {
        result = execute_command(valkey_glide->glide_client, FunctionList, 0, NULL, NULL);
    }

    return handle_function_command_result_or_return_false(valkey_glide, result, return_value);
}

/* Helper functions to reduce code duplication */
static int convert_zval_args_to_strings(zval*           args,
                                        int             args_count,
                                        uintptr_t**     cmd_args,
                                        unsigned long** args_len,
                                        char***         allocated_strings,
                                        int*            allocated_count);

static enum RequestType determine_client_command_type(zval* args, int args_count);

static void cleanup_allocated_strings(char** allocated_strings, int allocated_count);

static int buffer_rawcommand_for_batch(valkey_glide_object* valkey_glide,
                                       zval*                z_args,
                                       int                  arg_count);

static int command_response_to_zval_wrapper(CommandResponse* response,
                                            void*            output,
                                            zval*            return_value);

/* Execute a WAIT command using the Valkey Glide client - MIGRATED TO CORE FRAMEWORK */
int execute_wait_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    long                 numreplicas, timeout;

    /* Parse parameters */
    if (zend_parse_method_parameters(argc, object, "Oll", &object, ce, &numreplicas, &timeout) ==
        FAILURE) {
        return 0;
    }
    if (numreplicas < 0) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);

    /* If we have a Glide client, use it */
    if (valkey_glide->glide_client) {
        core_command_args_t args = {0};
        args.glide_client        = valkey_glide->glide_client;
        args.cmd_type            = Wait;

        /* WAIT is a server-level command (not key-based) with 2 arguments: numreplicas, timeout */
        args.args[0].type                = CORE_ARG_TYPE_LONG;
        args.args[0].data.long_arg.value = numreplicas;

        args.args[1].type                = CORE_ARG_TYPE_LONG;
        args.args[1].data.long_arg.value = timeout;
        args.arg_count                   = 2;


        if (execute_core_command(
                valkey_glide, &args, NULL, process_core_int_result, return_value)) {
            if (valkey_glide->is_in_batch_mode) {
                /* In batch mode, return $this for method chaining */
                ZVAL_COPY(return_value, object);
                return 1;
            }

            return 1;
        }
    }

    return 0;
}

/* Helper function implementations */

/* Free an array of buffered commands that is no longer attached to a client */
static void free_batch_commands(struct batch_command* cmds, size_t count) {
    if (!cmds) {
        return;
    }

    size_t i, j;
    for (i = 0; i < count; i++) {
        struct batch_command* cmd = &cmds[i];

        /* Free argument arrays */
        if (cmd->args) {
            for (j = 0; j < cmd->arg_count; j++) {
                if (cmd->args[j]) {
                    efree(cmd->args[j]);
                }
            }
            efree(cmd->args);
        }

        if (cmd->arg_lengths) {
            efree(cmd->arg_lengths);
        }

        /* Free result state that exec() did not hand to the processor */
        if (cmd->result_ptr && cmd->free_result) {
            cmd->free_result(cmd->result_ptr);
        }
    }
    efree(cmds);
}

/* Leave batch mode and take the buffered commands away from the client. Freeing them, or running
 * their result processors, can release the last reference to a PHP object whose destructor
 * calls this client again (discard(), close(), multi()): it must find no batch, not the one
 * being freed */
static struct batch_command* detach_batch(valkey_glide_object* valkey_glide, size_t* count) {
    struct batch_command* cmds = valkey_glide->buffered_commands;
    *count                     = valkey_glide->command_count;

    valkey_glide->buffered_commands = NULL;
    valkey_glide->command_capacity  = 0;
    valkey_glide->command_count     = 0;
    valkey_glide->is_in_batch_mode  = false;
    valkey_glide->batch_type        = MULTI;
    return cmds;
}

/* Clear batch state and free buffered commands */
void valkey_glide_clear_batch_state(valkey_glide_object* valkey_glide) {
    if (!valkey_glide) {
        return;
    }

    size_t                count;
    struct batch_command* cmds = detach_batch(valkey_glide, &count);
    free_batch_commands(cmds, count);
}

/* Let the command just buffered with result_ptr free it if exec() never processes it. Call this
 * right after buffering a command whose result_ptr the caller allocated and its processor frees */
void valkey_glide_batch_own_result(valkey_glide_object* valkey_glide,
                                   void*                result_ptr,
                                   void (*free_result)(void* result_ptr)) {
    if (!valkey_glide || !result_ptr || valkey_glide->command_count == 0) {
        return;
    }

    struct batch_command* cmd = &valkey_glide->buffered_commands[valkey_glide->command_count - 1];
    if (cmd->result_ptr == result_ptr) {
        cmd->free_result = free_result;
    }
}

/* free_result for a result_ptr that is a single emalloc'd block */
void valkey_glide_batch_efree_result(void* result_ptr) {
    efree(result_ptr);
}

/* Expand command buffer capacity */
static void expand_command_buffer(valkey_glide_object* valkey_glide) {
    if (!valkey_glide) {
        return;
    }

    size_t new_capacity = valkey_glide->command_capacity * 2;
    if (new_capacity == 0) {
        new_capacity = 16;
    }

    struct batch_command* new_buffer = (struct batch_command*) erealloc(
        valkey_glide->buffered_commands, new_capacity * sizeof(struct batch_command));

    if (new_buffer) {
        valkey_glide->buffered_commands = new_buffer;
        valkey_glide->command_capacity  = new_capacity;

        /* Initialize new slots */
        size_t i;
        for (i = valkey_glide->command_count; i < new_capacity; i++) {
            memset(&valkey_glide->buffered_commands[i], 0, sizeof(struct batch_command));
        }
    }
}

/* Buffer a command for batch execution */
int buffer_command_for_batch(valkey_glide_object* valkey_glide,
                             enum RequestType     cmd_type,
                             const uintptr_t*     args,
                             const unsigned long* arg_lengths,
                             uintptr_t            arg_count,
                             void*                result_ptr,
                             z_result_processor_t process_result) {
    if (!valkey_glide || !valkey_glide->is_in_batch_mode ||
        valkey_glide_client_blocked(valkey_glide->glide_client)) {
        return 0;
    }

    /* Expand buffer if needed */
    if (valkey_glide->command_count >= valkey_glide->command_capacity) {
        expand_command_buffer(valkey_glide);
        if (valkey_glide->command_count >= valkey_glide->command_capacity) {
            return 0; /* Failed to expand */
        }
    }

    /* Apply OPT_PREFIX now; the prefixed arguments are copied below */
    valkey_glide_prefixed_args_t prefixed;
    if (valkey_glide_prefix_command_args(
            valkey_glide, cmd_type, arg_count, args, arg_lengths, &prefixed)) {
        args        = prefixed.args;
        arg_lengths = prefixed.args_len;
    }

    struct batch_command* cmd = &valkey_glide->buffered_commands[valkey_glide->command_count];

    /* Store command details */
    cmd->request_type   = cmd_type;
    cmd->arg_count      = arg_count;
    cmd->result_ptr     = result_ptr;
    cmd->process_result = process_result;
    cmd->free_result    = NULL;


    /* Copy arguments */
    if (arg_count > 0 && args && arg_lengths) {
        cmd->args        = (uint8_t**) emalloc(arg_count * sizeof(uint8_t*));
        cmd->arg_lengths = (uintptr_t*) emalloc(arg_count * sizeof(uintptr_t));

        uintptr_t i;
        for (i = 0; i < arg_count; i++) {
            /* Allocate even for empty arguments: the FFI builds a slice from each
             * pointer, and Rust requires a non-null pointer even for length 0 */
            uintptr_t len       = args[i] ? arg_lengths[i] : 0;
            cmd->args[i]        = (uint8_t*) emalloc(len + 1);
            cmd->arg_lengths[i] = len;
            if (len > 0) {
                memcpy(cmd->args[i], ((uint8_t**) args)[i], len);
            }
            cmd->args[i][len] = '\0';
        }
    } else {
        cmd->args        = NULL;
        cmd->arg_lengths = NULL;
    }

    valkey_glide_prefixed_args_free(&prefixed);

    valkey_glide->command_count++;
    return 1;
}


/* Helper function to process array arguments for FCALL commands. Non-string
 * values are converted to strings that are stored in `converted`; the caller
 * must release them with zend_string_release() after the command is sent,
 * because cmd_args points into them. */
static void process_array_to_args(zval*          array,
                                  uintptr_t*     cmd_args,
                                  unsigned long* args_len,
                                  unsigned long* arg_index,
                                  zend_string**  converted,
                                  unsigned long* converted_count) {
    if (array && Z_TYPE_P(array) == IS_ARRAY) {
        zval* val;
        ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(array), val) {
            if (Z_TYPE_P(val) != IS_STRING) {
                zend_string* str                = zval_get_string(val);
                converted[(*converted_count)++] = str;
                cmd_args[*arg_index]            = (uintptr_t) ZSTR_VAL(str);
                args_len[*arg_index]            = ZSTR_LEN(str);
            } else {
                cmd_args[*arg_index] = (uintptr_t) Z_STRVAL_P(val);
                args_len[*arg_index] = Z_STRLEN_P(val);
            }
            (*arg_index)++;
        }
        ZEND_HASH_FOREACH_END();
    }
}

/* Helper function to convert zval arguments to strings - reduces duplication */
static int convert_zval_args_to_strings(zval*           args,
                                        int             args_count,
                                        uintptr_t**     cmd_args,
                                        unsigned long** args_len,
                                        char***         allocated_strings,
                                        int*            allocated_count) {
    if (!args || args_count <= 0) {
        return 0;
    }
    *cmd_args          = (uintptr_t*) emalloc(args_count * sizeof(uintptr_t));
    *args_len          = (unsigned long*) emalloc(args_count * sizeof(unsigned long));
    *allocated_strings = (char**) emalloc(args_count * sizeof(char*));
    *allocated_count   = 0;

    for (int i = 0; i < args_count; i++) {
        zval* arg = &args[i];

        if (Z_TYPE_P(arg) == IS_STRING) {
            /* Already a string, use directly */
            (*cmd_args)[i] = (uintptr_t) Z_STRVAL_P(arg);
            (*args_len)[i] = Z_STRLEN_P(arg);
        } else {
            /* Convert non-string types to string */
            zval   copy;
            size_t str_len;
            char*  str;

            ZVAL_DUP(&copy, arg);
            convert_to_string(&copy);

            str_len = Z_STRLEN(copy);
            str     = emalloc(str_len + 1);
            memcpy(str, Z_STRVAL(copy), str_len);
            str[str_len] = '\0';

            (*cmd_args)[i] = (uintptr_t) str;
            (*args_len)[i] = str_len;

            /* Track allocated string for cleanup */
            (*allocated_strings)[(*allocated_count)++] = str;

            zval_ptr_dtor_nogc(&copy);
        }
    }

    return 1;
}

/* Helper function to determine CLIENT command type - reduces duplication */
static enum RequestType determine_client_command_type(zval* args, int args_count) {
    if (args_count > 0 && Z_TYPE(args[0]) == IS_STRING) {
        const char* subcmd = Z_STRVAL(args[0]);
        if (strcasecmp(subcmd, "KILL") == 0) {
            return args_count > 1 ? ClientKill : ClientKillSimple;
        } else if (strcasecmp(subcmd, "LIST") == 0) {
            return ClientList;
        } else if (strcasecmp(subcmd, "GETNAME") == 0) {
            return ClientGetName;
        } else if (strcasecmp(subcmd, "ID") == 0) {
            return ClientId;
            //  } else if (strcasecmp(subcmd, "SETNAME") == 0) {
            //    return ClientSetName;
        } else if (strcasecmp(subcmd, "PAUSE") == 0) {
            return ClientPause;
        } else if (strcasecmp(subcmd, "UNPAUSE") == 0) {
            return ClientUnpause;
        } else if (strcasecmp(subcmd, "REPLY") == 0) {
            return ClientReply;
        } else if (strcasecmp(subcmd, "INFO") == 0) {
            return ClientInfo;
        } else if (strcasecmp(subcmd, "NO-EVICT") == 0) {
            return ClientNoEvict;
        } else if (strcasecmp(subcmd, "TRACKINGINFO") == 0) {
            return ClientTrackingInfo;
        }
    }
    return InvalidRequest; /* Default */
}

/* Helper function to determine FUNCTION command type - reduces duplication */
static enum RequestType determine_function_command_type(zval* args, int args_count) {
    if (args_count > 0 && Z_TYPE(args[0]) == IS_STRING) {
        const char* subcmd = Z_STRVAL(args[0]);
        if (strcasecmp(subcmd, "DELETE") == 0) {
            return FunctionDelete;
        } else if (strcasecmp(subcmd, "DUMP") == 0) {
            return FunctionDump;
        } else if (strcasecmp(subcmd, "FLUSH") == 0) {
            return FunctionFlush;
        } else if (strcasecmp(subcmd, "KILL") == 0) {
            return FunctionKill;
        } else if (strcasecmp(subcmd, "LIST") == 0) {
            return FunctionList;
        } else if (strcasecmp(subcmd, "LOAD") == 0) {
            return FunctionLoad;
        } else if (strcasecmp(subcmd, "RESTORE") == 0) {
            return FunctionRestore;
        } else if (strcasecmp(subcmd, "STATS") == 0) {
            return FunctionStats;
        }
    }
    return InvalidRequest; /* Invalid function subcommand */
}

/* Helper function to cleanup allocated strings - reduces duplication */
static void cleanup_allocated_strings(char** allocated_strings, int allocated_count) {
    if (allocated_strings) {
        for (int i = 0; i < allocated_count; i++) {
            if (allocated_strings[i]) {
                efree(allocated_strings[i]);
            }
        }
        efree(allocated_strings);
    }
}


/* Helper function to parse CLIENT LIST response into array of associative arrays */
static int parse_client_list_response(const char* response_str,
                                      size_t      response_len,
                                      zval*       return_value) {
    if (!response_str || response_len == 0) {
        array_init(return_value);
        return 1;
    }

    array_init(return_value);

    /* Split response by newlines to get individual client entries */
    const char* line_start   = response_str;
    const char* line_end     = response_str;
    const char* response_end = response_str + response_len;

    while (line_start < response_end) {
        /* Find end of current line */
        while (line_end < response_end && *line_end != '\n' && *line_end != '\r') {
            line_end++;
        }

        /* Skip empty lines */
        if (line_end > line_start) {
            size_t line_length = line_end - line_start;

            /* Create associative array for this client */
            zval client_array;
            array_init(&client_array);

            /* Parse key=value pairs in this line */
            const char* token_start = line_start;
            const char* token_end   = line_start;

            while (token_start < line_start + line_length) {
                /* Find end of current token (space-separated) */
                while (token_end < line_start + line_length && *token_end != ' ') {
                    token_end++;
                }

                if (token_end > token_start) {
                    /* Look for '=' in token to split key and value */
                    const char* equals_pos = token_start;
                    while (equals_pos < token_end && *equals_pos != '=') {
                        equals_pos++;
                    }

                    if (equals_pos < token_end && *equals_pos == '=') {
                        /* Extract key and value */
                        size_t key_len   = equals_pos - token_start;
                        size_t value_len = token_end - equals_pos - 1;

                        if (key_len > 0) {
                            /* Create null-terminated key string */
                            char* key = emalloc(key_len + 1);
                            memcpy(key, token_start, key_len);
                            key[key_len] = '\0';

                            /* Create null-terminated value string */
                            char* value = emalloc(value_len + 1);
                            if (value_len > 0) {
                                memcpy(value, equals_pos + 1, value_len);
                            }
                            value[value_len] = '\0';

                            /* Add to client array */
                            add_assoc_string(&client_array, key, value);

                            /* Free temporary strings */
                            efree(key);
                            efree(value);
                        }
                    }
                }

                /* Move to next token */
                token_start = token_end;
                /* Skip spaces */
                while (token_start < line_start + line_length && *token_start == ' ') {
                    token_start++;
                }
                token_end = token_start;
            }

            /* Add client array to main result array */
            add_next_index_zval(return_value, &client_array);
        }

        /* Move to next line */
        while (line_end < response_end && (*line_end == '\n' || *line_end == '\r')) {
            line_end++;
        }
        line_start = line_end;
    }

    return 1;
}

/* Wrapper function to match z_result_processor_t signature */
static int command_response_to_zval_wrapper(CommandResponse* response,
                                            void*            output,
                                            zval*            return_value) {
    enum RequestType command_type = *((enum RequestType*) output);
    efree(output);
    if (command_type == ClientList && response->response_type == String) {
        return parse_client_list_response(
            response->string_value, response->string_value_len, return_value);
    } else if (command_type == ClientTrackingInfo) {
        return command_response_to_zval(
            response, return_value, COMMAND_RESPONSE_ASSOSIATIVE_ARRAY_MAP, true);
    } else {
        return command_response_to_zval(
            response, return_value, COMMAND_RESPONSE_NOT_ASSOSIATIVE, false);
    }
}

static int process_function_command_reposonse(CommandResponse* response,
                                              void*            output,
                                              zval*            return_value) {
    return command_response_to_zval(
        response, return_value, COMMAND_RESPONSE_ASSOSIATIVE_ARRAY_MAP_FUNCTION, true);
}

/* FCALL: a nil inside a returned table stays null (ValkeyGlideCluster, as its eval() returns it,
 * since PHPRedis RedisCluster has no fcall(); ValkeyGlide without OPT_SCRIPT_NIL_AS_FALSE) */
static int process_fcall_command_reposonse(CommandResponse* response,
                                           void*            output,
                                           zval*            return_value) {
    return command_response_to_zval(
        response, return_value, COMMAND_RESPONSE_ASSOSIATIVE_ARRAY_MAP, false);
}

/* FCALL on ValkeyGlide: a Lua nil (or false) inside a returned table is false, as in PHPRedis */
static int process_standalone_fcall_command_response(CommandResponse* response,
                                                     void*            output,
                                                     zval*            return_value) {
    return command_response_to_zval(
        response, return_value, COMMAND_RESPONSE_ASSOSIATIVE_ARRAY_MAP, true);
}

/* FCALL on ValkeyGlide without OPT_SCRIPT_NIL_AS_FALSE in a batch: a nil inside a returned table is
 * null, and output (the object's script_nil_notices) counts it, so exec() raises the deprecation
 * notice after it frees the reply. A top-level nil is already false. TODO(#576): remove in 2.0 */
static int process_standalone_fcall_command_response_deprecated(CommandResponse* response,
                                                                void*            output,
                                                                zval*            return_value) {
    int status = process_fcall_command_reposonse(response, NULL, return_value);
    if (output && response && response->response_type != Null &&
        command_response_contains_null(response)) {
        (*(uint32_t*) output)++;
    }
    return status;
}

/* Execute a FUNCTION command using the Valkey Glide client. function() returns whatever is in
 * return_value, so every failure path sets false, as PHPRedis returns */
int execute_function_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                operation     = NULL;
    size_t               operation_len = 0;
    zval*                z_args        = NULL;
    int                  args_count    = 0;

    /* Parse parameters: operation string + variadic args */
    if (zend_parse_method_parameters(
            argc, object, "Os*", &object, ce, &operation, &operation_len, &z_args, &args_count) ==
        FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);

    /* If we have a Glide client, use it */
    if (valkey_glide->glide_client) {
        /* Check if operation is valid */
        if (!operation || operation_len == 0) {
            ZVAL_FALSE(return_value);
            return 0;
        }

        /* For operations that take no arguments, call directly */
        if (strcasecmp(operation, "FLUSH") == 0) {
            return execute_function_flush_command(object, 1, return_value, ce);
        } else if (strcasecmp(operation, "STATS") == 0) {
            return execute_function_stats_command(object, 1, return_value, ce);
        } else if (strcasecmp(operation, "DUMP") == 0) {
            return execute_function_dump_command(object, 1, return_value, ce);
        } else if (strcasecmp(operation, "KILL") == 0) {
            return execute_function_kill_command(object, 1, return_value, ce);
        } else if (strcasecmp(operation, "LIST") == 0) {
            /* Handle LIST operation - call functionList directly with parsed args */
            if (args_count > 0) {
                /* Library name provided */
                if (Z_TYPE(z_args[0]) != IS_STRING) {
                    ZVAL_FALSE(return_value);
                    return 0;
                }
                return execute_function_list_command_with_args(
                    object, Z_STRVAL(z_args[0]), Z_STRLEN(z_args[0]), return_value, ce);
            } else {
                /* No library name provided */
                return execute_function_list_command_with_args(object, NULL, 0, return_value, ce);
            }
        } else if (strcasecmp(operation, "LOAD") == 0) {
            if (args_count < 1) {
                ZVAL_FALSE(return_value);
                return 0;
            }

            /* PHPRedis form: function('load', 'REPLACE', $code), REPLACE in any case. Library
             * code starts with a #! line, so it is never the bare word REPLACE */
            zend_bool replace  = 0;
            int       code_idx = 0;
            if (Z_TYPE(z_args[0]) == IS_STRING &&
                zend_string_equals_literal_ci(Z_STR(z_args[0]), "REPLACE")) {
                if (args_count < 2) {
                    php_error_docref(NULL, E_WARNING, "argument required");
                    ZVAL_FALSE(return_value);
                    return 0;
                }
                replace  = 1;
                code_idx = 1;
            }

            /* Extract library code - must be string */
            if (Z_TYPE(z_args[code_idx]) != IS_STRING) {
                ZVAL_FALSE(return_value);
                return 0;
            }
            char*  library_code     = Z_STRVAL(z_args[code_idx]);
            size_t library_code_len = Z_STRLEN(z_args[code_idx]);

            /* Extract optional replace flag: function('load', $code, true) */
            if (code_idx == 0 && args_count > 1) {
                /* Simple boolean conversion */
                if (Z_TYPE(z_args[1]) == IS_TRUE) {
                    replace = 1;
                } else if (Z_TYPE(z_args[1]) == IS_FALSE) {
                    replace = 0;
                } else if (Z_TYPE(z_args[1]) == IS_LONG) {
                    replace = Z_LVAL(z_args[1]) ? 1 : 0;
                }
                /* For other types, default to false */
            }

            /* Use shared internal helper */
            return execute_function_load_internal(
                object, valkey_glide, library_code, library_code_len, replace, return_value);
        } else if (strcasecmp(operation, "DELETE") == 0) {
            /* DELETE expects: library_name */
            if (args_count < 1) {
                ZVAL_FALSE(return_value);
                return 0;
            }

            /* Extract library name - must be string */
            if (Z_TYPE(z_args[0]) != IS_STRING) {
                ZVAL_FALSE(return_value);
                return 0;
            }
            char*  lib_name     = Z_STRVAL(z_args[0]);
            size_t lib_name_len = Z_STRLEN(z_args[0]);

            /* Build command arguments like the original function */
            uintptr_t     cmd_args[1] = {(uintptr_t) lib_name};
            unsigned long args_len[1] = {lib_name_len};

            CommandResult* result =
                execute_command(valkey_glide->glide_client, FunctionDelete, 1, cmd_args, args_len);

            if (!result || result->command_error || !result->response) {
                valkey_glide_record_command_error(valkey_glide, result);
                if (result) {
                    free_command_result(result);
                }
                ZVAL_FALSE(return_value);
                return 0;
            }

            int status = process_core_bool_result(result->response, NULL, return_value);
            free_command_result(result);
            return status;
        } else if (strcasecmp(operation, "RESTORE") == 0) {
            /* RESTORE expects: payload */
            if (args_count < 1) {
                ZVAL_FALSE(return_value);
                return 0;
            }

            /* Extract payload - must be string */
            if (Z_TYPE(z_args[0]) != IS_STRING) {
                ZVAL_FALSE(return_value);
                return 0;
            }
            char*  payload     = Z_STRVAL(z_args[0]);
            size_t payload_len = Z_STRLEN(z_args[0]);

            /* Build command arguments like the original function */
            uintptr_t     cmd_args[1] = {(uintptr_t) payload};
            unsigned long args_len[1] = {payload_len};

            CommandResult* result =
                execute_command(valkey_glide->glide_client, FunctionRestore, 1, cmd_args, args_len);

            if (!result || result->command_error || !result->response) {
                valkey_glide_record_command_error(valkey_glide, result);
                if (result) {
                    free_command_result(result);
                }
                ZVAL_FALSE(return_value);
                return 0;
            }

            int status = process_core_bool_result(result->response, NULL, return_value);
            free_command_result(result);
            return status;
        }
    }

    ZVAL_FALSE(return_value);
    return 0;
}

static int process_script_operation(valkey_glide_object* valkey_glide,
                                    char*                operation,
                                    size_t               operation_len,
                                    zval*                z_args,
                                    int                  args_count,
                                    zval*                return_value);

/* Execute a SCRIPT command using the Valkey Glide client */
void execute_script_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                operation = NULL;
    size_t               operation_len;
    zval*                z_args       = NULL;
    int                  args_count   = 0;
    int                  param_offset = 0;

    /* Check if this is a cluster call (has route parameter first) */
    bool is_cluster = (strcmp(ZSTR_VAL(ce->name), "ValkeyGlideCluster") == 0);
    if (is_cluster) {
        param_offset = 1; /* Skip route parameter */
    }

    /* Parse parameters: operation string + variadic args */
    if (zend_parse_method_parameters(
            argc, object, "Os*", &object, ce, &operation, &operation_len, &z_args, &args_count) ==
        FAILURE) {
        return;
    }

    /* For cluster, we need to manually extract parameters starting from offset */
    if (is_cluster) {
        zval* all_params = (zval*) safe_emalloc(argc, sizeof(zval), 0);
        if (zend_get_parameters_array_ex(argc, all_params) == FAILURE) {
            efree(all_params);
            return;
        }

        if (argc < 2 || Z_TYPE(all_params[1]) != IS_STRING) {
            efree(all_params);
            return;
        }

        operation     = Z_STRVAL(all_params[1]);
        operation_len = Z_STRLEN(all_params[1]);
        z_args        = (argc > 2) ? &all_params[2] : NULL;
        args_count    = argc - 2;

        /* Route to helper functions where possible */
        if (strcasecmp(operation, "EXISTS") == 0 && args_count > 0 &&
            Z_TYPE(z_args[0]) == IS_ARRAY) {
            execute_script_exists_command(object, &z_args[0], return_value, is_cluster);
        } else if (strcasecmp(operation, "SHOW") == 0 && args_count > 0 &&
                   Z_TYPE(z_args[0]) == IS_STRING) {
            execute_script_show_command(
                object, Z_STRVAL(z_args[0]), Z_STRLEN(z_args[0]), return_value, is_cluster);
        } else if (strcasecmp(operation, "KILL") == 0) {
            execute_script_kill_command(object, return_value, is_cluster);
        } else {
            valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
            process_script_operation(
                valkey_glide, operation, operation_len, z_args, args_count, return_value);
        }

        efree(all_params);
        return;
    }

    /* Route to helper functions where possible */
    if (strcasecmp(operation, "EXISTS") == 0 && args_count > 0 && Z_TYPE(z_args[0]) == IS_ARRAY) {
        execute_script_exists_command(object, &z_args[0], return_value, is_cluster);
        return;
    } else if (strcasecmp(operation, "SHOW") == 0 && args_count > 0 &&
               Z_TYPE(z_args[0]) == IS_STRING) {
        execute_script_show_command(
            object, Z_STRVAL(z_args[0]), Z_STRLEN(z_args[0]), return_value, is_cluster);
        return;
    } else if (strcasecmp(operation, "KILL") == 0) {
        execute_script_kill_command(object, return_value, is_cluster);
        return;
    }

    /* Get ValkeyGlide object and process remaining operations */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);

    process_script_operation(
        valkey_glide, operation, operation_len, z_args, args_count, return_value);
}

/* Helper function to process script operations */
static int process_script_operation(valkey_glide_object* valkey_glide,
                                    char*                operation,
                                    size_t               operation_len,
                                    zval*                z_args,
                                    int                  args_count,
                                    zval*                return_value) {
    if (valkey_glide->glide_client) {
        /* Check if operation is valid */
        if (!operation || operation_len == 0) {
            return 0;
        }

        if (strcasecmp(operation, "FLUSH") == 0) {
            /* Optional mode argument */
            if (args_count > 0 && Z_TYPE(z_args[0]) == IS_STRING) {
                char*          mode        = Z_STRVAL(z_args[0]);
                size_t         mode_len    = Z_STRLEN(z_args[0]);
                uintptr_t      cmd_args[1] = {(uintptr_t) mode};
                unsigned long  args_len[1] = {mode_len};
                CommandResult* result =
                    execute_command(valkey_glide->glide_client, ScriptFlush, 1, cmd_args, args_len);
                return handle_function_command_result_or_return_false(
                    valkey_glide, result, return_value);
            } else {
                CommandResult* result =
                    execute_command(valkey_glide->glide_client, ScriptFlush, 0, NULL, NULL);
                return handle_function_command_result_or_return_false(
                    valkey_glide, result, return_value);
            }
        } else if (strcasecmp(operation, "LOAD") == 0) {
            if (args_count < 1 || Z_TYPE(z_args[0]) != IS_STRING) {
                return 0;
            }

            char* script_code = Z_STRVAL(z_args[0]);

            // Store in client cache and get hash
            char* hash = store_script_and_get_hash(script_code);
            if (!hash) {
                return 0;
            }

            // Send SCRIPT LOAD to server using custom command
            uintptr_t cmd_args[3] = {
                (uintptr_t) "SCRIPT", (uintptr_t) "LOAD", (uintptr_t) script_code};
            unsigned long cmd_args_len[3] = {6,  // strlen("SCRIPT")
                                             4,  // strlen("LOAD")
                                             strlen(script_code)};

            CommandResult* result = execute_command(
                valkey_glide->glide_client, CustomCommand, 3, cmd_args, cmd_args_len);

            // Check if command succeeded
            if (!result || result->command_error) {
                valkey_glide_record_command_error(valkey_glide, result);
                if (result) {
                    free_command_result(result);
                }
                efree(hash);
                return 0;
            }

            free_command_result(result);
            ZVAL_STRING(return_value, hash);
            efree(hash);
            return 1;
        }
    }

    return 0;
}

/* Common function to initialize batch mode */
static int initialize_batch_mode(valkey_glide_object* valkey_glide,
                                 int                  batch_type,
                                 zval*                object,
                                 zval*                return_value) {
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    if (valkey_glide->is_in_batch_mode) {
        return 1;
    }

    /* A command waiting on the callable has already chosen to run rather than be queued, and
     * would then read its result as queued */
    if (valkey_glide_credential_in_callable()) {
        valkey_glide_set_last_error(
            valkey_glide,
            "multi() and pipeline() cannot be called inside a credentialProvider call");
        return 0;
    }

    /* Initialize batch mode */
    valkey_glide->is_in_batch_mode = true;
    valkey_glide->batch_type       = batch_type;
    valkey_glide->command_count    = 0;

    /* Initialize buffer if needed */
    if (!valkey_glide->buffered_commands) {
        valkey_glide->command_capacity  = 16; /* Initial capacity */
        valkey_glide->buffered_commands = (struct batch_command*) ecalloc(
            valkey_glide->command_capacity, sizeof(struct batch_command));
    }

    /* Return $this for method chaining */
    ZVAL_COPY(return_value, object);
    return 1;
}

/* Execute a MULTI command using the Valkey Glide client - UPDATED FOR BUFFERING */
int execute_multi_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    long                 batch_type = MULTI; /* Default to MULTI */

    /* Parse optional batch type parameter */
    if (zend_parse_method_parameters(argc, object, "O|l", &object, ce, &batch_type) == FAILURE) {
        return 0;
    }

    /* Validate batch type using existing constants */
    if (batch_type != MULTI && batch_type != PIPELINE) {
        php_error_docref(NULL, E_WARNING, "Invalid batch type. Use MULTI or PIPELINE");
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);

    return initialize_batch_mode(valkey_glide, (int) batch_type, object, return_value);
}

/* Execute a PIPELINE command using the Valkey Glide client - wrapper using common function */
int execute_pipeline_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    /* Parse parameters - pipeline takes no additional parameters */
    if (zend_parse_method_parameters(argc, object, "O", &object, ce) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);

    return initialize_batch_mode(valkey_glide, PIPELINE, object, return_value);
}

/* Whether a raw command is a (P|S)SUBSCRIBE with a channel, which can subscribe on the server
 * even when it reports failure. Without a channel the server rejects it */
static bool raw_command_is_subscribe(const char* name, size_t len, size_t arg_count) {
    return arg_count > 1 && ((len == 9 && strncasecmp(name, "SUBSCRIBE", 9) == 0) ||
                             (len == 10 && (strncasecmp(name, "PSUBSCRIBE", 10) == 0 ||
                                            strncasecmp(name, "SSUBSCRIBE", 10) == 0)));
}

/* Whether a buffered command is the raw command (rawcommand()) with this name */
static bool batch_command_is_raw(const struct batch_command* cmd, const char* name, size_t len) {
    return cmd->request_type == CustomCommand && cmd->arg_count > 0 && cmd->args &&
           cmd->arg_lengths[0] == len && strncasecmp((const char*) cmd->args[0], name, len) == 0;
}

/* Track whether the server may still hold a WATCH, or a raw subscription, after a batch
 * executes. The watch flag is
 * only cleared once the server has ended the watch, since OPT_SLAVE_FAILOVER relies on it
 * to avoid dropping the watched connection. */
static void update_batch_connection_state(valkey_glide_object*  valkey_glide,
                                          bool                  is_atomic,
                                          bool                  is_cluster,
                                          struct CommandResult* result) {
    bool executed = result && !result->command_error;

    /* A queued raw (P|S)SUBSCRIBE can subscribe on the server once the batch is sent, even if
     * it reports failure, as the immediate rawcommand() path assumes. Without a channel the
     * server rejects it. A result does not tell a batch the core rejected before sending, or an
     * aborted EXEC, from one that ran, so those are counted too: refusing OPT_SLAVE_FAILOVER
     * needlessly is safe, dropping a subscription is not */
    if (result) {
        for (size_t i = 0; i < valkey_glide->command_count; i++) {
            const struct batch_command* cmd = &valkey_glide->buffered_commands[i];
            if (cmd->request_type == CustomCommand && cmd->arg_count > 0 && cmd->args &&
                raw_command_is_subscribe(
                    (const char*) cmd->args[0], cmd->arg_lengths[0], cmd->arg_count))
                valkey_glide->raw_subscribed = true;
        }
    }

    if (is_atomic) {
        /* The server ends every WATCH when it runs EXEC, including EXEC aborted by a watched
         * key. A batch rejected before EXEC (a cross-slot transaction, a connection error)
         * leaves the watch in place. In a cluster EXEC runs on one node, while WATCH went to
         * the primary of each watched key's slot: the others keep theirs until unwatch(). */
        if (executed && !is_cluster)
            valkey_glide->is_watching = false;
        return;
    }

    /* Pipeline commands run in order: the last WATCH or UNWATCH to execute decides */
    bool have_responses = executed && result->response &&
                          result->response->response_type == Array &&
                          result->response->array_value_len == valkey_glide->command_count;
    for (size_t i = 0; i < valkey_glide->command_count; i++) {
        const struct batch_command* cmd  = &valkey_glide->buffered_commands[i];
        enum RequestType            type = cmd->request_type;
        if (type == Watch || batch_command_is_raw(cmd, "WATCH", 5)) {
            valkey_glide->is_watching = true;
        } else if ((type == UnWatch || batch_command_is_raw(cmd, "UNWATCH", 7)) && have_responses &&
                   result->response->array_value[i].response_type != Error) {
            valkey_glide->is_watching = false;
        }
    }
}

/* Execute a DISCARD command using the Valkey Glide client - UPDATED FOR BUFFERING */
/* MULTI is buffered client-side, so a transaction that never reaches the server
 * (empty, or discarded) must clear WATCH itself, as the server's EXEC/DISCARD would.
 * UNWATCH is routed to all primaries in cluster mode. Returns false if it failed;
 * the error is available from getLastError(). */
static bool unwatch_for_client_side_transaction(valkey_glide_object* valkey_glide) {
    CommandResult* result = execute_command(valkey_glide->glide_client, UnWatch, 0, NULL, NULL);
    bool           ok     = result && !result->command_error;
    if (ok) {
        /* No primary holds a watch any more, so OPT_SLAVE_FAILOVER may recreate the client */
        valkey_glide->persistent_watching = false;
        valkey_glide->is_watching         = false;
    } else {
        if (result) {
            valkey_glide_record_command_error(valkey_glide, result);
        } else {
            valkey_glide_set_last_error(valkey_glide, "UNWATCH failed");
        }
    }
    if (result) {
        free_command_result(result);
    }
    return ok;
}

int execute_discard_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;

    /* Parse parameters */
    if (zend_parse_method_parameters(argc, object, "O", &object, ce) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);

    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Clear batch state if we're in batch mode */
    if (valkey_glide->is_in_batch_mode) {
        bool is_multi = valkey_glide->batch_type == MULTI;
        valkey_glide_clear_batch_state(valkey_glide);
        if (is_multi && !unwatch_for_client_side_transaction(valkey_glide)) {
            ZVAL_FALSE(return_value);
            return 0;
        }
        ZVAL_TRUE(return_value);
        return 1;
    } else {
        ZVAL_FALSE(return_value);
        return 0;
    }
}

/* Raise the deprecation notices that the script processors of this exec() counted, then restore
 * the count of an outer exec() on the same object. TODO(#576): remove in 2.0 */
static void valkey_glide_raise_script_nil_notices(valkey_glide_object* valkey_glide,
                                                  uint32_t             outer_nil_notices) {
    uint32_t notices                 = valkey_glide->script_nil_notices;
    valkey_glide->script_nil_notices = outer_nil_notices;
    while (notices-- > 0) {
        valkey_glide_deprecate_script_nil();
    }
}

/* Execute an EXEC command using the Valkey Glide client - UPDATED FOR BUFFERING */
int execute_exec_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;

    /* Parse parameters */
    if (zend_parse_method_parameters(argc, object, "O", &object, ce) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);

    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Renew the custom IAM credentials the core will sign with, if due. The provider callable
     * can run PHP code that re-enters this client and consumes or discards the batch, so this
     * comes before any batch state is read */
    bool proceed = valkey_glide_credential_refresh_if_due(valkey_glide->glide_client);
    /* The provider callable may have closed clients: release them before any return */
    valkey_glide_run_deferred_closes();
    if (!proceed || !valkey_glide->glide_client) {
        return 0;
    }

    /* Check if we're in batch mode and have buffered commands */
    if (!valkey_glide->is_in_batch_mode) {
        ZVAL_FALSE(return_value);
        return 0;
    }

    /* An empty multi()/pipeline() returns an empty array and leaves batch mode, as in PHPRedis */
    if (valkey_glide->command_count == 0) {
        bool is_multi = valkey_glide->batch_type == MULTI;
        valkey_glide_clear_batch_state(valkey_glide);
        if (is_multi && !unwatch_for_client_side_transaction(valkey_glide)) {
            ZVAL_FALSE(return_value);
            return 0;
        }
        array_init(return_value);
        return 1;
    }

    /* Convert buffered commands to FFI BatchInfo structure */
    struct CmdInfo** cmd_infos =
        (struct CmdInfo**) emalloc(valkey_glide->command_count * sizeof(struct CmdInfo*));
    if (!cmd_infos) {
        valkey_glide_clear_batch_state(valkey_glide);
        ZVAL_FALSE(return_value);
        return 0;
    }

    /* Create CmdInfo structures for each buffered command */
    size_t i;
    for (i = 0; i < valkey_glide->command_count; i++) {
        struct batch_command* buffered = &valkey_glide->buffered_commands[i];
        /* Zeroed so a field the core adds later reads as zero. */
        struct CmdInfo* cmd_info = (struct CmdInfo*) ecalloc(1, sizeof(struct CmdInfo));

        if (!cmd_info) {
            /* Cleanup on error */
            for (size_t j = 0; j < i; j++) {
                efree(cmd_infos[j]);
            }
            efree(cmd_infos);
            valkey_glide_clear_batch_state(valkey_glide);
            ZVAL_FALSE(return_value);
            return 0;
        }

        cmd_info->request_type = buffered->request_type;
        cmd_info->args         = (const uint8_t* const*) buffered->args;
        cmd_info->arg_count    = buffered->arg_count;
        cmd_info->args_len     = (const uintptr_t*) buffered->arg_lengths;

        cmd_infos[i] = cmd_info;
    }

    /* Create BatchInfo structure */
    struct BatchInfo batch_info = {.cmd_count = valkey_glide->command_count,
                                   .cmds      = (const struct CmdInfo* const*) cmd_infos,
                                   .is_atomic = (valkey_glide->batch_type == MULTI)};

    /* Execute via FFI batch() function */
    struct CommandResult* result = NULL;
    if (!valkey_glide_client_blocked(valkey_glide->glide_client)) {
        result = batch(valkey_glide->glide_client,
                       0, /* callback_index (not used for sync) */
                       &batch_info,
                       false, /* raise_on_error */
                       NULL,  /* options */
                       0      /* span_ptr */
        );
    }
    valkey_glide_note_io_error(valkey_glide->glide_client, result);
    /* A lazy client's resolver may have closed clients while it ran */
    valkey_glide_run_deferred_closes();

    update_batch_connection_state(
        valkey_glide, batch_info.is_atomic, ce == get_valkey_glide_cluster_ce(), result);

    /* Free CmdInfo structures */
    for (i = 0; i < valkey_glide->command_count; i++) {
        efree(cmd_infos[i]);
    }
    efree(cmd_infos);

    /* Result processors can run PHP destructors that call this client again; they must not see
     * the batch being processed */
    bool                  is_multi = valkey_glide->batch_type == MULTI;
    size_t                cmd_count;
    struct batch_command* cmds = detach_batch(valkey_glide, &cmd_count);

    /* The script processors count results that hold a deprecated nil; the notices are raised
     * once the reply is freed, so an error handler that bails out cannot leak it. A nested exec()
     * from a destructor keeps its own count. TODO(#576): remove in 2.0 */
    uint32_t outer_nil_notices       = valkey_glide->script_nil_notices;
    valkey_glide->script_nil_notices = 0;

    /* Process results and free the commands */
    int status = 0;
    if (result) {
        if (result->command_error) {
            /* Command failed */
            valkey_glide_record_command_error(valkey_glide, result);
            free_command_result(result);
            free_batch_commands(cmds, cmd_count);
            valkey_glide->script_nil_notices = outer_nil_notices;
            ZVAL_FALSE(return_value);
            return 0;
        }
        status = 1; /* Assume success unless we find issues */
        /* EXEC ran on the server, which clears WATCH. In a cluster it ran on
         * one node only, while WATCH may cover others: keep the flag so the
         * release-time UNWATCH (sent to all primaries) clears them */
        if (is_multi && ce != get_valkey_glide_cluster_ce()) {
            valkey_glide->persistent_watching = false;
        }
        if (result->response) {
            if (result->response->response_type != Array ||
                result->response->array_value_len != (long) cmd_count) {
                ZVAL_FALSE(return_value);
                status = 0;
                free_command_result(result);
                free_batch_commands(cmds, cmd_count);
                valkey_glide->script_nil_notices = outer_nil_notices;
                return status;
            }
            array_init(return_value);
            for (int64_t idx = 0; idx < result->response->array_value_len; idx++) {
                zval value;
                ZVAL_UNDEF(&value);
                int process_status = cmds[idx].process_result(
                    &result->response->array_value[idx], cmds[idx].result_ptr, &value);
                /* The processor consumed result_ptr; freeing the commands must not free it */
                cmds[idx].result_ptr = NULL;

                if (process_status && Z_TYPE(value) != IS_UNDEF) {
                    /* Add the processed result to return array */
                    add_next_index_zval(return_value, &value);

                } else {
                    /* Process_result failed, use raw response */

                    ZVAL_FALSE(&value);
                    add_next_index_zval(return_value, &value);
                }
            }
        } else {
            /* Failed to get responses array, return false */
            ZVAL_FALSE(return_value);
            status = 0;
        }
    }

    free_command_result(result);
    free_batch_commands(cmds, cmd_count);
    valkey_glide_raise_script_nil_notices(valkey_glide, outer_nil_notices);
    return status;
}

/* Internal function to execute FCALL/FCALL_RO commands using the Valkey Glide client */
static int execute_fcall_command_internal(zval*                object,
                                          valkey_glide_object* valkey_glide,
                                          char*                name,
                                          size_t               name_len,
                                          zval*                keys_array,
                                          zval*                args_array,
                                          enum RequestType     command_type,
                                          zval*                return_value) {
    /* Check if name is valid */
    if (!name || name_len <= 0) {
        return 0;
    }

    /* Calculate numkeys from keys array */
    long numkeys = 0;
    if (keys_array && Z_TYPE_P(keys_array) == IS_ARRAY) {
        numkeys = zend_hash_num_elements(Z_ARRVAL_P(keys_array));
    }

    /* Calculate args count from args array */
    long args_count = 0;
    if (args_array && Z_TYPE_P(args_array) == IS_ARRAY) {
        args_count = zend_hash_num_elements(Z_ARRVAL_P(args_array));
    }

    /* Prepare numkeys as string */
    char numkeys_str[32];
    snprintf(numkeys_str, sizeof(numkeys_str), "%ld", numkeys);

    /* Calculate total arguments: function_name + numkeys + keys + args */
    unsigned long  arg_count = 2 + numkeys + args_count;
    uintptr_t*     cmd_args  = (uintptr_t*) emalloc(arg_count * sizeof(uintptr_t));
    unsigned long* args_len  = (unsigned long*) emalloc(arg_count * sizeof(unsigned long));

    /* Set function name and numkeys */
    cmd_args[0] = (uintptr_t) name;
    args_len[0] = name_len;
    cmd_args[1] = (uintptr_t) numkeys_str;
    args_len[1] = strlen(numkeys_str);

    unsigned long arg_index = 2;

    /* Strings converted from non-string keys/args; they back cmd_args entries
     * and must outlive the execute/buffer call below */
    zend_string** converted       = NULL;
    unsigned long converted_count = 0;
    if (numkeys + args_count > 0) {
        converted = (zend_string**) emalloc((numkeys + args_count) * sizeof(zend_string*));
    }

    /* Process keys array */
    process_array_to_args(keys_array, cmd_args, args_len, &arg_index, converted, &converted_count);

    /* Process args array */
    process_array_to_args(args_array, cmd_args, args_len, &arg_index, converted, &converted_count);

    /* A value that cannot be converted to a string (e.g. an object without
     * __toString) throws; do not send or queue the command in that case */
    bool conversion_failed = EG(exception) != NULL;

    /* TODO(#576): in 2.0, process_standalone_fcall_command_response without the option */
    z_result_processor_t processor =
        instanceof_function(Z_OBJCE_P(object), get_valkey_glide_cluster_ce())
            ? process_fcall_command_reposonse
        : valkey_glide->script_nil_as_false ? process_standalone_fcall_command_response
                                            : process_standalone_fcall_command_response_deprecated;

    CommandResult* result = NULL;
    if (conversion_failed) {
        /* Nothing to send; fall through to the cleanup below */
    } else if (valkey_glide->is_in_batch_mode) {
        /* Create batch-compatible processor wrapper */
        void* nil_notices = processor == process_standalone_fcall_command_response_deprecated
                                ? &valkey_glide->script_nil_notices
                                : NULL;
        int   res         = buffer_command_for_batch(
            valkey_glide, command_type, cmd_args, args_len, arg_count, nil_notices, processor);
    } else {
        result = execute_command(valkey_glide->glide_client,
                                 command_type, /* command type */
                                 arg_count,    /* number of arguments */
                                 cmd_args,     /* arguments */
                                 args_len      /* argument lengths */
        );
    }


    /* Free the argument arrays and the converted strings they pointed into */
    efree(cmd_args);
    efree(args_len);
    for (unsigned long converted_index = 0; converted_index < converted_count; converted_index++) {
        zend_string_release(converted[converted_index]);
    }
    if (converted) {
        efree(converted);
    }

    if (conversion_failed) {
        return 0;
    }

    /* Handle the result directly */
    int status = 0;
    if (valkey_glide->is_in_batch_mode) {
        /* In batch mode, return $this for method chaining */
        ZVAL_COPY(return_value, object);
        return 1;
    }

    if (!result) {
        zend_throw_exception(
            get_valkey_glide_exception_ce(), "FCall: Failed to execute command", 0);
        return 0;
    }

    if (result->command_error) {
        throw_command_error(result->command_error);
        free_command_result(result);
        return 0;
    }

    if (!result->response) {
        zend_throw_exception(get_valkey_glide_exception_ce(), "FCall: No response received", 0);
        free_command_result(result);
        return 0;
    }

    /* FCALL can return various types. Without OPT_SCRIPT_NIL_AS_FALSE, raise the notice after
     * the result is freed, so an error handler that bails out cannot leak it */
    z_result_processor_t direct  = processor;
    bool                 has_nil = false;
    if (processor == process_standalone_fcall_command_response_deprecated) {
        direct  = process_fcall_command_reposonse;
        has_nil = result->response->response_type != Null &&
                  command_response_contains_null(result->response);
    }
    status = direct(result->response, NULL, return_value);
    free_command_result(result);
    if (has_nil) {
        valkey_glide_deprecate_script_nil();
    }
    return status;
}

/* Execute an FCALL command using the Valkey Glide client */
int execute_fcall_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                name = NULL;
    size_t               name_len;
    zval*                keys_array = NULL;
    zval*                args_array = NULL;

    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Os|aa", &object, ce, &name, &name_len, &keys_array, &args_array) ==
        FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);

    /* If we have a Glide client, use it */
    if (valkey_glide->glide_client) {
        return execute_fcall_command_internal(
            object, valkey_glide, name, name_len, keys_array, args_array, FCall, return_value);
    }

    return 0;
}

/* Execute an FCALL_RO command using the Valkey Glide client */
int execute_fcall_ro_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                name = NULL;
    size_t               name_len;
    zval*                keys_array = NULL;
    zval*                args_array = NULL;

    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Os|aa", &object, ce, &name, &name_len, &keys_array, &args_array) ==
        FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);

    /* If we have a Glide client, use it */
    if (valkey_glide->glide_client) {
        return execute_fcall_command_internal(object,
                                              valkey_glide,
                                              name,
                                              name_len,
                                              keys_array,
                                              args_array,
                                              FCallReadOnly,
                                              return_value);
    }

    return 0;
}

/* Execute a DUMP command using the Valkey Glide client */
int execute_dump_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;

    /* Parse parameters */
    if (zend_parse_method_parameters(argc, object, "Os", &object, ce, &key, &key_len) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);

    /* If we have a Glide client, use it */
    if (valkey_glide->glide_client) {
        core_command_args_t args = {0};
        args.glide_client        = valkey_glide->glide_client;
        args.cmd_type            = Dump;
        args.key                 = key;
        args.key_len             = key_len;


        if (execute_core_command(
                valkey_glide, &args, NULL, process_core_string_result, return_value)) {
            if (valkey_glide->is_in_batch_mode) {
                /* In batch mode, return $this for method chaining */
                /* Note: out will be freed later in process_core_string_result */
                ZVAL_COPY(return_value, object);
                return 1;
            }


            return 1; /* Success */
        } else {
            /* Key doesn't exist */
            return 1;
        }
    }

    return 0;
}

/* Execute a RESTORE command using the Valkey Glide client */
int execute_restore_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char *               key = NULL, *serialized = NULL;
    size_t               key_len, serialized_len;
    long                 ttl;
    zval*                options = NULL;

    /* Parse parameters */
    if (zend_parse_method_parameters(argc,
                                     object,
                                     "Osls|a",
                                     &object,
                                     ce,
                                     &key,
                                     &key_len,
                                     &ttl,
                                     &serialized,
                                     &serialized_len,
                                     &options) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);

    /* If we have a Glide client, use it */
    if (valkey_glide->glide_client) {
        /* Check if key and serialized value are valid */
        if (!key || !serialized || serialized_len <= 0) {
            return 0;
        }

        /* Convert TTL to string */
        char ttl_str[32];
        snprintf(ttl_str, sizeof(ttl_str), "%ld", ttl);

        /* Start with basic arguments: key + ttl + serialized */
        unsigned long  base_arg_count = 3;
        unsigned long  max_args       = 10; /* Maximum possible arguments */
        uintptr_t*     args           = (uintptr_t*) emalloc(max_args * sizeof(uintptr_t));
        unsigned long* args_len       = (unsigned long*) emalloc(max_args * sizeof(unsigned long));

        /* Set up base arguments */
        args[0]     = (uintptr_t) key;
        args_len[0] = key_len;
        args[1]     = (uintptr_t) ttl_str;
        args_len[1] = strlen(ttl_str);
        args[2]     = (uintptr_t) serialized;
        args_len[2] = serialized_len;

        unsigned long arg_count = base_arg_count;

        /* Process options if provided */
        if (options && Z_TYPE_P(options) == IS_ARRAY) {
            HashTable*   ht = Z_ARRVAL_P(options);
            zval*        val;
            zend_string* key_str;
            zend_ulong   num_key;

            /* Variables for option values */
            zend_bool has_replace = 0;
            zend_bool has_absttl  = 0;
            long      idletime    = -1;
            long      freq        = -1;

            /* Parse the array */
            ZEND_HASH_FOREACH_KEY_VAL(ht, num_key, key_str, val) {
                /* Handle indexed array elements (like ['REPLACE', 'ABSTTL']) */
                if (!key_str && Z_TYPE_P(val) == IS_STRING) {
                    const char* flag = Z_STRVAL_P(val);
                    if (strcmp(flag, "REPLACE") == 0) {
                        has_replace = 1;
                    } else if (strcmp(flag, "ABSTTL") == 0) {
                        has_absttl = 1;
                    }
                }
                /* Handle associative array elements (like ['IDLETIME' => 200]) */
                else if (key_str) {
                    const char* opt_name = ZSTR_VAL(key_str);
                    if (strcmp(opt_name, "REPLACE") == 0) {
                        has_replace = 1;
                    } else if (strcmp(opt_name, "ABSTTL") == 0) {
                        has_absttl = 1;
                    } else if (strcmp(opt_name, "IDLETIME") == 0 && Z_TYPE_P(val) == IS_LONG) {
                        idletime = Z_LVAL_P(val);
                    } else if (strcmp(opt_name, "FREQ") == 0 && Z_TYPE_P(val) == IS_LONG) {
                        freq = Z_LVAL_P(val);
                    }
                }
            }
            ZEND_HASH_FOREACH_END();

            /* Add REPLACE if needed */
            if (has_replace && arg_count < max_args) {
                const char* replace_str = "REPLACE";
                args[arg_count]         = (uintptr_t) replace_str;
                args_len[arg_count]     = strlen(replace_str);
                arg_count++;
            }

            /* Add ABSTTL if needed */
            if (has_absttl && arg_count < max_args) {
                const char* absttl_str = "ABSTTL";
                args[arg_count]        = (uintptr_t) absttl_str;
                args_len[arg_count]    = strlen(absttl_str);
                arg_count++;
            }

            /* Add IDLETIME if provided */
            if (idletime >= 0 && arg_count + 1 < max_args) {
                const char* idletime_str = "IDLETIME";
                args[arg_count]          = (uintptr_t) idletime_str;
                args_len[arg_count]      = strlen(idletime_str);
                arg_count++;

                /* Convert idletime to string */
                char* idletime_val = (char*) emalloc(32);
                snprintf(idletime_val, 32, "%ld", idletime);
                args[arg_count]     = (uintptr_t) idletime_val;
                args_len[arg_count] = strlen(idletime_val);
                arg_count++;
            }

            /* Add FREQ if provided */
            if (freq >= 0 && arg_count + 1 < max_args) {
                const char* freq_str = "FREQ";
                args[arg_count]      = (uintptr_t) freq_str;
                args_len[arg_count]  = strlen(freq_str);
                arg_count++;

                /* Convert freq to string */
                char* freq_val = (char*) emalloc(32);
                snprintf(freq_val, 32, "%ld", freq);
                args[arg_count]     = (uintptr_t) freq_val;
                args_len[arg_count] = strlen(freq_val);
                arg_count++;
            }
        }
        CommandResult* result = NULL;
        if (valkey_glide->is_in_batch_mode) {
            /* Create batch-compatible processor wrapper */
            int res = buffer_command_for_batch(
                valkey_glide, Restore, args, args_len, arg_count, NULL, process_h_ok_result_async);
        } else {
            /* Execute the command */
            result = execute_command(valkey_glide->glide_client,
                                     Restore,   /* command type */
                                     arg_count, /* number of arguments */
                                     args,      /* arguments */
                                     args_len   /* argument lengths */
            );
        }
        /* Free any dynamically allocated option values */
        int i;
        for (i = base_arg_count; i < arg_count; i++) {
            /* Check if this is a dynamically allocated string (IDLETIME/FREQ values) */
            char* str = (char*) args[i];
            if (str && str[0] >= '0' && str[0] <= '9') {
                efree(str);
            }
        }

        /* Free the argument arrays */
        efree(args);
        efree(args_len);

        /* Process the result */
        int status = 0;
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            status = 1;
        } else {
            if (result) {
                if (result->command_error) {
                    /* Command failed */
                    valkey_glide_record_command_error(valkey_glide, result);
                    free_command_result(result);
                    return 0;
                }
                status = process_h_ok_result_async(result->response, NULL, return_value);
                free_command_result(result);
            }
        }

        return status;
    }

    return 0;
}

static int process_config_command_respose(CommandResponse* response,
                                          void*            output,
                                          zval*            return_value) {
    int              status       = 0;
    enum RequestType command_type = *(enum RequestType*) output;
    if (command_type == ConfigGet) {
        /* CONFIG GET returns a Map - convert to associative array */
        status = command_response_to_zval(
            response, return_value, COMMAND_RESPONSE_ASSOSIATIVE_ARRAY_MAP, false);
    } else {
        /* CONFIG SET/RESETSTAT/REWRITE return OK */
        if (response->response_type == Ok) {
            ZVAL_TRUE(return_value);
            status = 1;
        } else {
            ZVAL_FALSE(return_value);
            status = 0;
        }
    }
    efree(output);
    return status;
}


/* Execute a CONFIG command using the Valkey Glide client */
int execute_config_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                operation = NULL;
    size_t               operation_len;
    zval *               key = NULL, *value = NULL;
    zend_bool            is_cluster = (ce == get_valkey_glide_cluster_ce());
    zval*                route      = NULL;
    /* Handle the result */
    int status = 0;

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);

    if (is_cluster) {
        /* Cluster mode: the first parameter is the routing configuration, followed by the
         * operation and optional key/value arguments. The route is always consumed (even in
         * batch mode, so the operation isn't mis-parsed). Outside batch mode the route is applied
         * to the command; in batch mode the route argument is ignored, because the batch has no
         * per-command routing path and executes against glide-core's default routing. */
        zval* z_args = NULL;
        int   z_argc = 0;
        if (zend_parse_method_parameters(argc, object, "O*", &object, ce, &z_args, &z_argc) ==
            FAILURE) {
            return 0;
        }

        /* Need at least the route and the operation, and at most route + operation + key + value */
        if (z_argc < 2 || z_argc > 4) {
            return 0;
        }

        /* Only route when not batching; in batch mode the route argument is ignored */
        if (!valkey_glide->is_in_batch_mode) {
            route = &z_args[0];
        }

        if (Z_TYPE(z_args[1]) != IS_STRING) {
            php_error_docref(NULL, E_WARNING, "CONFIG operation must be a string");
            return 0;
        }
        operation     = Z_STRVAL(z_args[1]);
        operation_len = Z_STRLEN(z_args[1]);

        if (z_argc >= 3 && Z_TYPE(z_args[2]) != IS_NULL) {
            key = &z_args[2];
        }
        if (z_argc >= 4 && Z_TYPE(z_args[3]) != IS_NULL) {
            value = &z_args[3];
        }
    } else {
        /* Standalone mode: parse operation and optional key/value */
        if (zend_parse_method_parameters(
                argc, object, "Os|z!z!", &object, ce, &operation, &operation_len, &key, &value) ==
            FAILURE) {
            return 0;
        }
        /* Re-fetch the object in case parsing updated it */
        valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    }

    /* If we have a Glide client, use it */
    if (valkey_glide->glide_client) {
        /* Check if operation is valid */
        if (!operation) {
            return 0;
        }

        /* Determine the CONFIG operation type */
        enum RequestType command_type;

        if (strncasecmp(operation, "GET", operation_len) == 0) {
            command_type = ConfigGet;
        } else if (strncasecmp(operation, "SET", operation_len) == 0) {
            command_type = ConfigSet;
        } else if (strncasecmp(operation, "RESETSTAT", operation_len) == 0) {
            command_type = ConfigResetStat;
        } else if (strncasecmp(operation, "REWRITE", operation_len) == 0) {
            command_type = ConfigRewrite;
        } else {
            php_error_docref(NULL, E_WARNING, "Unknown CONFIG operation '%s'", operation);
            return 0;
        }

        /* Prepare command arguments */
        unsigned long  arg_count         = 0;
        uintptr_t*     args              = NULL;
        unsigned long* args_len          = NULL;
        char**         temp_strings      = NULL;
        int            temp_string_count = 0;

        /* For CONFIG GET */
        if (command_type == ConfigGet) {
            if (!key) {
                php_error_docref(NULL, E_WARNING, "CONFIG GET requires a parameter");
                return 0;
            }

            /* Handle string or array parameter */
            if (Z_TYPE_P(key) == IS_STRING) {
                arg_count = 1;
                args      = (uintptr_t*) emalloc(arg_count * sizeof(uintptr_t));
                args_len  = (unsigned long*) emalloc(arg_count * sizeof(unsigned long));

                args[0]     = (uintptr_t) Z_STRVAL_P(key);
                args_len[0] = Z_STRLEN_P(key);
            } else if (Z_TYPE_P(key) == IS_ARRAY) {
                HashTable* ht = Z_ARRVAL_P(key);
                arg_count     = zend_hash_num_elements(ht);

                if (arg_count == 0) {
                    php_error_docref(NULL, E_WARNING, "CONFIG GET array cannot be empty");
                    return 0;
                }

                args         = (uintptr_t*) emalloc(arg_count * sizeof(uintptr_t));
                args_len     = (unsigned long*) emalloc(arg_count * sizeof(unsigned long));
                temp_strings = (char**) ecalloc(arg_count, sizeof(char*));

                zval* z_param;
                int   i = 0;
                ZEND_HASH_FOREACH_VAL(ht, z_param) {
                    zval temp;
                    ZVAL_COPY(&temp, z_param);
                    convert_to_string(&temp);

                    temp_strings[temp_string_count] = estrdup(Z_STRVAL(temp));
                    args[i]                         = (uintptr_t) temp_strings[temp_string_count];
                    args_len[i]                     = Z_STRLEN(temp);
                    temp_string_count++;
                    i++;

                    zval_ptr_dtor_nogc(&temp);
                }
                ZEND_HASH_FOREACH_END();
            } else {
                php_error_docref(NULL, E_WARNING, "CONFIG GET parameter must be a string or array");
                return 0;
            }
        }
        /* For CONFIG SET */
        else if (command_type == ConfigSet) {
            if (!key || (Z_TYPE_P(key) != IS_ARRAY && !value)) {
                php_error_docref(NULL, E_WARNING, "CONFIG SET requires key and value parameters");
                return 0;
            }

            /* Handle two strings or an array */
            if (Z_TYPE_P(key) == IS_STRING && Z_TYPE_P(value) != IS_NULL) {
                /* CONFIG SET key value */
                arg_count    = 2;
                args         = (uintptr_t*) emalloc(arg_count * sizeof(uintptr_t));
                args_len     = (unsigned long*) emalloc(arg_count * sizeof(unsigned long));
                temp_strings = (char**) ecalloc(2, sizeof(char*));

                /* Key */
                args[0]     = (uintptr_t) Z_STRVAL_P(key);
                args_len[0] = Z_STRLEN_P(key);

                /* Value */
                zval temp;
                ZVAL_COPY(&temp, value);
                convert_to_string(&temp);

                temp_strings[0]   = estrdup(Z_STRVAL(temp));
                args[1]           = (uintptr_t) temp_strings[0];
                args_len[1]       = Z_STRLEN(temp);
                temp_string_count = 1;

                zval_ptr_dtor_nogc(&temp);
            } else if (Z_TYPE_P(key) == IS_ARRAY && value == NULL) {
                /* CONFIG SET from array */
                HashTable* ht = Z_ARRVAL_P(key);
                arg_count     = zend_hash_num_elements(ht) * 2;

                if (arg_count == 0) {
                    php_error_docref(NULL, E_WARNING, "CONFIG SET array cannot be empty");
                    return 0;
                }

                args         = (uintptr_t*) emalloc(arg_count * sizeof(uintptr_t));
                args_len     = (unsigned long*) emalloc(arg_count * sizeof(unsigned long));
                temp_strings = (char**) ecalloc(zend_hash_num_elements(ht), sizeof(char*));

                zend_string* zkey;
                zval*        zvalue;
                int          i = 0;
                ZEND_HASH_FOREACH_STR_KEY_VAL(ht, zkey, zvalue) {
                    if (!zkey) {
                        php_error_docref(NULL, E_WARNING, "CONFIG SET array must be associative");
                        goto cleanup;
                    }

                    /* Add key */
                    args[i]     = (uintptr_t) ZSTR_VAL(zkey);
                    args_len[i] = ZSTR_LEN(zkey);
                    i++;

                    /* Add value */
                    zval temp;
                    ZVAL_COPY(&temp, zvalue);
                    convert_to_string(&temp);

                    temp_strings[temp_string_count] = estrdup(Z_STRVAL(temp));
                    args[i]                         = (uintptr_t) temp_strings[temp_string_count];
                    args_len[i]                     = Z_STRLEN(temp);
                    temp_string_count++;
                    i++;

                    zval_ptr_dtor_nogc(&temp);
                }
                ZEND_HASH_FOREACH_END();
            } else {
                php_error_docref(NULL, E_WARNING, "CONFIG SET requires two strings or an array");
                return 0;
            }
        }
        /* CONFIG RESETSTAT and CONFIG REWRITE have no additional arguments */
        else if (command_type == ConfigResetStat || command_type == ConfigRewrite) {
            arg_count = 0; /* No arguments needed */
            args      = NULL;
            args_len  = NULL;
        } else {
            php_error_docref(NULL, E_WARNING, "Unknown CONFIG operation '%s'", operation);
            return 0;
        }

        if (valkey_glide->is_in_batch_mode) {
            enum RequestType* command_type_ptr = emalloc(sizeof(enum RequestType));
            *command_type_ptr                  = command_type;
            /* In batch mode, buffer the command and return $this for method chaining */
            if (buffer_command_for_batch(valkey_glide,
                                         command_type,
                                         args,
                                         args_len,
                                         arg_count,

                                         command_type_ptr,
                                         process_config_command_respose)) {
                valkey_glide_batch_own_result(
                    valkey_glide, command_type_ptr, valkey_glide_batch_efree_result);
                /* Return $this */
                ZVAL_COPY(return_value, object);
                status = 1;
                goto cleanup;
            } else {
                php_error_docref(
                    NULL, E_WARNING, "Command buffer full, cannot buffer more commands");
                status = 0;
                goto cleanup;
            }
        } else {
            /* Execute the command, routing it for cluster clients when a route is provided */
            CommandResult* result;
            if (route) {
                result = execute_command_with_route(
                    valkey_glide->glide_client, command_type, arg_count, args, args_len, route);
            } else {
                result = execute_command(
                    valkey_glide->glide_client, command_type, arg_count, args, args_len);
            }

            if (result) {
                if (result->command_error) {
                    /* Command failed */
                    valkey_glide_record_command_error(valkey_glide, result);
                } else if (result->response) {
                    enum RequestType* command_type_ptr = emalloc(sizeof(enum RequestType));
                    *command_type_ptr                  = command_type;
                    status                             = process_config_command_respose(
                        result->response, command_type_ptr, return_value);
                }
                free_command_result(result);
            }
        }


    cleanup:
        /* Cleanup on error */
        if (temp_strings) {
            for (int i = 0; i < temp_string_count; i++) {
                if (temp_strings[i])
                    efree(temp_strings[i]);
            }
            efree(temp_strings);
        }
        if (args)
            efree(args);
        if (args_len)
            efree(args_len);
    }

    return status;
}


/* Execute a CLIENT command using the Valkey Glide client */
int execute_client_command_internal(valkey_glide_object* valkey_glide,
                                    zval*                args,
                                    int                  args_count,
                                    zval*                return_value,
                                    zval*                route) {
    /* Check if client and args are valid */
    if (!valkey_glide || !valkey_glide->glide_client || !args || args_count <= 0 || !return_value) {
        return 0;
    }
    const void* glide_client = valkey_glide->glide_client;

    /* Use helper function to convert arguments (skip first argument which is the command) */
    uintptr_t*     cmd_args          = NULL;
    unsigned long* args_len          = NULL;
    char**         allocated_strings = NULL;
    int            allocated_count   = 0;

    if (args_count > 1) {
        if (!convert_zval_args_to_strings(&args[1],
                                          args_count - 1,
                                          &cmd_args,
                                          &args_len,
                                          &allocated_strings,
                                          &allocated_count)) {
            return 0;
        }
    }


    /* Use helper function to determine command type */
    enum RequestType command_type = determine_client_command_type(args, args_count);
    if (command_type == InvalidRequest) {
        cleanup_allocated_strings(allocated_strings, allocated_count);
        efree(cmd_args);
        efree(args_len);
        return 0; /* Unknown command */
    }

    /* Execute the command with or without routing */
    CommandResult* result;
    unsigned long  final_arg_count = args_count - 1;

    if (route) {
        /* Use cluster routing */
        result = execute_command_with_route(glide_client,
                                            command_type,    /* command type */
                                            final_arg_count, /* number of arguments */
                                            cmd_args,        /* arguments */
                                            args_len,        /* argument lengths */
                                            route            /* route parameter */
        );
    } else {
        /* No routing (standalone mode) */
        result = execute_command(glide_client,
                                 command_type,    /* command type */
                                 final_arg_count, /* number of arguments */
                                 cmd_args,        /* arguments */
                                 args_len         /* argument lengths */
        );
    }
    /* Free allocated memory using helper function */
    cleanup_allocated_strings(allocated_strings, allocated_count);
    efree(cmd_args);
    efree(args_len);

    /* Process the result */
    int status = 0;
    if (result) {
        if (result->command_error) {
            /* Command failed */
            valkey_glide_record_command_error(valkey_glide, result);
            free_command_result(result);
            return 0;
        }
        if (result->response) {
            /* Special handling for CLIENT LIST - convert string to array of associative arrays
             */
            enum RequestType* ctx = emalloc(sizeof(enum RequestType));
            *ctx                  = command_type;
            status = command_response_to_zval_wrapper(result->response, ctx, return_value);
        }
        free_command_result(result);
    }
    return status;
}

/* Execute a RAWCOMMAND command using the Valkey Glide client */
static int execute_rawcommand_command_internal(valkey_glide_object* valkey_glide,
                                               zval*                args,
                                               int                  args_count,
                                               zval*                return_value,
                                               zval*                route) {
    /* Check if client and args are valid */
    if (!valkey_glide || !valkey_glide->glide_client || !args || args_count <= 0 || !return_value) {
        return 0;
    }
    const void* glide_client = valkey_glide->glide_client;

    /* Create argument arrays */
    unsigned long  arg_count = args_count;
    uintptr_t*     cmd_args  = (uintptr_t*) emalloc(arg_count * sizeof(uintptr_t));
    unsigned long* args_len  = (unsigned long*) emalloc(arg_count * sizeof(unsigned long));

    /* Keep track of allocated strings for cleanup */
    char** allocated     = (char**) emalloc(args_count * sizeof(char*));
    int    allocated_idx = 0;

    /* Convert arguments to strings if needed */
    int i;
    for (i = 0; i < args_count; i++) {
        zval* arg = &args[i];

        /* If string, use directly */
        if (Z_TYPE_P(arg) == IS_STRING) {
            cmd_args[i] = (uintptr_t) Z_STRVAL_P(arg);
            args_len[i] = Z_STRLEN_P(arg);
        } else {
            /* Convert non-string types to string */
            zval   copy;
            size_t str_len;
            char*  str;

            ZVAL_DUP(&copy, arg);
            convert_to_string(&copy);

            str_len = Z_STRLEN(copy);
            str     = emalloc(str_len + 1);
            memcpy(str, Z_STRVAL(copy), str_len);
            str[str_len] = '\0';

            cmd_args[i] = (uintptr_t) str;
            args_len[i] = str_len;

            /* Track allocated string for cleanup */
            allocated[allocated_idx++] = str;

            zval_ptr_dtor_nogc(&copy);
        }
    }

    /* Execute the command with or without routing */
    CommandResult* result;
    if (route) {
        /* Use cluster routing */
        result = execute_command_with_route(glide_client,
                                            CustomCommand, /* command type for raw commands */
                                            arg_count,     /* number of arguments */
                                            cmd_args,      /* arguments */
                                            args_len,      /* argument lengths */
                                            route          /* route parameter */
        );
    } else {
        /* No routing (standalone mode) */
        result = execute_command(glide_client,
                                 CustomCommand, /* command type for raw commands */
                                 arg_count,     /* number of arguments */
                                 cmd_args,      /* arguments */
                                 args_len       /* argument lengths */
        );
    }

    /* Free allocated memory */
    for (i = 0; i < allocated_idx; i++)
        efree(allocated[i]);
    efree(allocated);
    efree(cmd_args);
    efree(args_len);

    /* Process the result */
    int status = 0;

    if (result) {
        if (result->command_error) {
            /* Command failed - return false to maintain PHPRedis compatibility */
            valkey_glide_record_command_error(valkey_glide, result);
            free_command_result(result);
            ZVAL_FALSE(return_value);
            return 0;
        }

        if (result->response) {
            /* Convert the response to PHP value */
            status = command_response_to_zval(
                result->response, return_value, COMMAND_RESPONSE_NOT_ASSOSIATIVE, false);
        }
        free_command_result(result);
    }

    return status;
}

int execute_client_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    zval*                z_args     = NULL;
    int                  arg_count  = 0;
    zend_bool            is_cluster = (ce == get_valkey_glide_cluster_ce());
    zval*                route      = NULL;

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Parse parameters first to get all arguments */
    if (zend_parse_method_parameters(argc, object, "O*", &object, ce, &z_args, &arg_count) ==
        FAILURE) {
        return 0;
    }

    /* CLIENT SETNAME, TRACKING, REPLY, ... change the connection's state */
    int sub_idx = (is_cluster && !valkey_glide->is_in_batch_mode && arg_count >= 2) ? 1 : 0;
    if (arg_count > sub_idx) {
        /* Convert in place, so the check sees the subcommand that is sent */
        if (Z_TYPE(z_args[sub_idx]) != IS_STRING) {
            convert_to_string(&z_args[sub_idx]);
            if (EG(exception)) {
                return 0;
            }
        }
        if (valkey_glide_command_changes_connection_state(
                "CLIENT", 6, Z_STRVAL(z_args[sub_idx]), Z_STRLEN(z_args[sub_idx]))) {
            valkey_glide_mark_connection_state_changed(valkey_glide);
        }
    }

    /* Check if we're in batch mode */
    if (valkey_glide->is_in_batch_mode) {
        /* In batch mode, ignore routing and treat all arguments as command arguments */
        if (arg_count == 0) {
            /* Need at least one command argument */
            return 0;
        }

        /* Use helper function to determine command type */
        enum RequestType command_type = determine_client_command_type(z_args, arg_count);
        if (command_type == InvalidRequest) {
            return 0; /* Unknown command */
        }
        uintptr_t*     cmd_args          = NULL;
        unsigned long* args_len          = NULL;
        char**         allocated_strings = NULL;
        int            allocated_count   = 0;
        if (arg_count > 1) {
            if (!convert_zval_args_to_strings(&z_args[1],
                                              arg_count - 1,
                                              &cmd_args,
                                              &args_len,
                                              &allocated_strings,
                                              &allocated_count)) {
                return 0;
            }
        }


        enum RequestType* output = emalloc(sizeof(enum RequestType));
        *output                  = command_type;
        /* Buffer the command for batch execution */
        int buffer_result = buffer_command_for_batch(valkey_glide,
                                                     command_type,
                                                     cmd_args,
                                                     args_len,
                                                     arg_count - 1, /* number of args */
                                                     output,        /* result_ptr */
                                                     command_response_to_zval_wrapper);

        /* Free the argument arrays */
        if (cmd_args)
            efree(cmd_args);
        if (args_len)
            efree(args_len);
        cleanup_allocated_strings(allocated_strings, allocated_count);
        if (buffer_result) {
            valkey_glide_batch_own_result(valkey_glide, output, valkey_glide_batch_efree_result);
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 0;
    }

    /* Non-batch mode execution - preserve existing logic */
    if (is_cluster) {
        if (arg_count == 0) {
            /* Need at least the route parameter */
            return 0;
        }

        /* First argument is route, rest are command arguments */
        route     = &z_args[0];
        z_args    = &z_args[1];    /* Skip route parameter */
        arg_count = arg_count - 1; /* Reduce count by 1 */

        if (arg_count == 0) {
            /* Need at least one command argument after route */
            return 0;
        }
    } else {
        /* For non-cluster, we already have all arguments parsed */
        if (arg_count == 0) {
            return 0;
        }
    }

    /* Execute the client command using the Glide client */
    if (execute_client_command_internal(valkey_glide, z_args, arg_count, return_value, route)) {
        /* Return value already set in execute_client_command */
        return 1;
    }

    return 0;
}

/* Whether a rawcommand() route sends the command to every primary. A cluster UNWATCH routed
 * to one node leaves the watches held on the other primaries in place. */
static bool rawcommand_route_reaches_all_primaries(zval* route) {
    if (!route)
        return true; /* Standalone: the single connection holds every watch */

    return Z_TYPE_P(route) == IS_STRING &&
           (zend_string_equals_literal_ci(Z_STR_P(route), "allPrimaries") ||
            zend_string_equals_literal_ci(Z_STR_P(route), "allNodes"));
}

/* A cluster route that names a key: a key string, or ['type' => 'primarySlotKey' or 'slotKey',
 * 'key' => ...]. Not a node route ("randomNode", "allPrimaries", "allNodes", [host, port] or
 * ['type' => 'routeByAddress', ...]) */
static bool rawcommand_route_is_key(zval* route) {
    if (Z_TYPE_P(route) == IS_STRING) {
        return !zend_string_equals_literal_ci(Z_STR_P(route), "randomNode") &&
               !zend_string_equals_literal_ci(Z_STR_P(route), "allPrimaries") &&
               !zend_string_equals_literal_ci(Z_STR_P(route), "allNodes");
    }
    if (Z_TYPE_P(route) != IS_ARRAY) {
        return false;
    }

    zval* type = zend_hash_str_find(Z_ARRVAL_P(route), "type", sizeof("type") - 1);
    zval* key  = zend_hash_str_find(Z_ARRVAL_P(route), "key", sizeof("key") - 1);
    return type && Z_TYPE_P(type) == IS_STRING &&
           (zend_string_equals_literal_ci(Z_STR_P(type), "primarySlotKey") ||
            zend_string_equals_literal_ci(Z_STR_P(type), "slotKey")) &&
           key && (Z_TYPE_P(key) == IS_STRING || Z_TYPE_P(key) == IS_LONG);
}

/* Execute rawcommand command */
int execute_rawcommand_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    zval*                z_args     = NULL;
    int                  arg_count  = 0;
    zend_bool            is_cluster = (ce == get_valkey_glide_cluster_ce());
    zval*                route      = NULL;

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    if (is_cluster) {
        /* Parse parameters for cluster - route + command arguments */
        if (zend_parse_method_parameters(argc, object, "O*", &object, ce, &z_args, &arg_count) ==
            FAILURE) {
            return 0;
        }

        if (arg_count == 0) {
            /* Need at least the route parameter */
            return 0;
        }

        /* First argument is route, rest are command arguments */
        route     = &z_args[0];
        z_args    = &z_args[1];    /* Skip route parameter */
        arg_count = arg_count - 1; /* Reduce count by 1 */

        if (arg_count == 0) {
            /* Need at least one command argument after route */
            return 0;
        }
    } else {
        /* Parse parameters for non-cluster - just command arguments */
        if (zend_parse_method_parameters(argc, object, "O+", &object, ce, &z_args, &arg_count) ==
            FAILURE) {
            return 0;
        }
    }

    /* SELECT, AUTH, CLIENT SETNAME, SUBSCRIBE, ... change the connection's state.
     * Convert the name and subcommand in place first, so the check sees the
     * bytes that are sent (a Stringable converts once). The client is marked before the
     * batch branch below on purpose: a command refused there, or queued and then discarded,
     * still stops a persistent client from being reused, which is the safe direction. */
    for (int i = 0; i < arg_count && i < 2; i++) {
        if (Z_TYPE(z_args[i]) != IS_STRING) {
            convert_to_string(&z_args[i]);
            if (EG(exception)) {
                return 0;
            }
        }
    }
    if (valkey_glide_refuse_tracking_change(
            valkey_glide, Z_STR(z_args[0]), arg_count > 1 ? Z_STR(z_args[1]) : NULL)) {
        return 0;
    }
    {
        const char* sub     = arg_count > 1 ? Z_STRVAL(z_args[1]) : NULL;
        size_t      sub_len = arg_count > 1 ? Z_STRLEN(z_args[1]) : 0;
        if (valkey_glide_command_changes_connection_state(
                Z_STRVAL(z_args[0]), Z_STRLEN(z_args[0]), sub, sub_len)) {
            valkey_glide_mark_connection_state_changed(valkey_glide);
        }
        if (valkey_glide_command_changes_cache_view(Z_STRVAL(z_args[0]), Z_STRLEN(z_args[0]))) {
            valkey_glide_client_cache_view_changed(valkey_glide);
        }
    }

    /* In multi()/pipeline() the command is queued like any other and its reply is part of
     * exec()'s result. A queued raw (P|S)SUBSCRIBE is recorded when the batch is sent
     * (update_batch_connection_state()), so a discarded one is not.
     *
     * Differences from PHPRedis: a batch routes each command by its own keys (the core's batch
     * API has no per-command route), so a cluster route must be a key, and even that is not
     * used, where PHPRedis sends the command to the route's node. A keyless command takes the
     * core's default routing for it: all primaries or all nodes for some (INFO, UNWATCH,
     * CONFIG SET, ...), a random node for others (CLUSTER ..., CONFIG GET, ...). In multi() the
     * whole transaction goes to one node. A [host, port] route, which PHPRedis queues, is
     * refused here, as are the named routes randomNode, allPrimaries and allNodes (which
     * PHPRedis does not have), rather than sending the command somewhere other than asked. SELECT,
     * AUTH, HELLO, CLIENT SETNAME and RESET, which PHPRedis queues, are refused, as select() is,
     * because the client mirrors their state for OPT_SLAVE_FAILOVER and cannot mirror a queued
     * command */
    if (valkey_glide->is_in_batch_mode) {
        if (route && !rawcommand_route_is_key(route)) {
            valkey_glide_set_last_error(
                valkey_glide, "rawcommand() can only be queued in a batch with a key route");
            return 0;
        }
        if (valkey_glide_is_tracked_connection_command(Z_STR(z_args[0]),
                                                       arg_count > 1 ? Z_STR(z_args[1]) : NULL)) {
            valkey_glide_set_last_error(
                valkey_glide,
                "rawcommand() can't queue SELECT, AUTH, HELLO, CLIENT SETNAME or RESET in a batch");
            return 0;
        }
        if (buffer_rawcommand_for_batch(valkey_glide, z_args, arg_count)) {
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 0;
    }

    /* A raw (P|S)SUBSCRIBE can subscribe on the server even when the call reports failure, and
     * nothing records it for OPT_SLAVE_FAILOVER to refuse recreating the client */
    if (raw_command_is_subscribe(Z_STRVAL(z_args[0]), Z_STRLEN(z_args[0]), arg_count))
        valkey_glide->raw_subscribed = true;

    /* Execute the raw command using the Glide client */
    if (execute_rawcommand_command_internal(valkey_glide, z_args, arg_count, return_value, route)) {
        /* Return value already set in execute_rawcommand_command. A raw WATCH or UNWATCH
         * changes the watch state just like watch() and unwatch() */
        if (Z_TYPE(z_args[0]) == IS_STRING) {
            if (zend_string_equals_literal_ci(Z_STR(z_args[0]), "WATCH"))
                valkey_glide->is_watching = true;
            else if (zend_string_equals_literal_ci(Z_STR(z_args[0]), "UNWATCH") &&
                     rawcommand_route_reaches_all_primaries(route))
                valkey_glide->is_watching = false;
            /* The core keeps the state these set, on any route, for its reconnects, so a
             * client recreated by OPT_SLAVE_FAILOVER must keep it too */
            else if (valkey_glide_is_tracked_connection_command(
                         Z_STR(z_args[0]), arg_count > 1 ? Z_STR(z_args[1]) : NULL)) {
                zend_string** words = safe_emalloc(arg_count, sizeof(zend_string*), 0);
                for (int i = 0; i < arg_count; i++)
                    words[i] = zval_get_string(&z_args[i]);
                valkey_glide_track_connection_command(valkey_glide, words, arg_count);
                for (int i = 0; i < arg_count; i++)
                    zend_string_release(words[i]);
                efree(words);
            }
        }
        return 1;
    }

    return 0;
}

/* Convert a queued raw command's reply as rawcommand() does outside a batch */
static int process_rawcommand_batch_result(CommandResponse* response,
                                           void*            output,
                                           zval*            return_value) {
    if (!response) {
        return 0;
    }
    return command_response_to_zval(
        response, return_value, COMMAND_RESPONSE_NOT_ASSOSIATIVE, false);
}

/* Queue a raw command in the current multi()/pipeline() */
static int buffer_rawcommand_for_batch(valkey_glide_object* valkey_glide,
                                       zval*                z_args,
                                       int                  arg_count) {
    uintptr_t*     cmd_args          = NULL;
    unsigned long* args_len          = NULL;
    char**         allocated_strings = NULL;
    int            allocated_count   = 0;
    int            status            = 0;

    if (convert_zval_args_to_strings(
            z_args, arg_count, &cmd_args, &args_len, &allocated_strings, &allocated_count) &&
        !EG(exception)) {
        status = buffer_command_for_batch(valkey_glide,
                                          CustomCommand,
                                          cmd_args,
                                          args_len,
                                          arg_count,
                                          NULL,
                                          process_rawcommand_batch_result);
    }

    if (cmd_args)
        efree(cmd_args);
    if (args_len)
        efree(args_len);
    cleanup_allocated_strings(allocated_strings, allocated_count);
    return status;
}

/* Execute dbSize command */
int execute_dbsize_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    zval*                args       = NULL;
    int                  args_count = 0;
    zend_bool            is_cluster = (ce == get_valkey_glide_cluster_ce());

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }
    if (is_cluster && valkey_glide->is_in_batch_mode) {
        /* DBSIZE cannot be used in batch mode */
        return 0;
    }

    /* Setup core command arguments */
    core_command_args_t core_args = {0};
    core_args.glide_client        = valkey_glide->glide_client;
    core_args.cmd_type            = DBSize;
    core_args.is_cluster          = is_cluster;

    if (is_cluster) {
        /* Parse parameters for cluster - route parameter is required */
        if (zend_parse_method_parameters(argc, object, "O*", &object, ce, &args, &args_count) ==
            FAILURE) {
            return 0;
        }

        if (args_count == 0) {
            /* Need the route parameter */
            return 0;
        }

        /* Set up routing */
        core_args.has_route   = 1;
        core_args.route_param = &args[0];
    } else {
        /* Non-cluster case - parse no parameters */
        if (zend_parse_method_parameters(argc, object, "O", &object, ce) == FAILURE) {
            return 0;
        }
    }
    /* Execute using unified core framework */
    if (execute_core_command(
            valkey_glide, &core_args, NULL, process_core_int_result, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 1;
    }

    return 0;
}
