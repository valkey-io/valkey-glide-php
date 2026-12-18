/*
  +----------------------------------------------------------------------+
  | Valkey Glide Hash Commands Common Utilities                          |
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
#include "valkey_glide_hash_common.h"

#include "common.h"
#include "ext/standard/php_var.h"
#include "valkey_glide_core_common.h"
#include "valkey_glide_z_common.h"

extern zend_class_entry* ce;
extern zend_class_entry* get_valkey_glide_exception_ce();
/* ====================================================================
 * CORE FRAMEWORK FUNCTIONS
 * ==================================================================== */

/**
 * Generic hash command execution framework with batch support
 */
int execute_h_generic_command(valkey_glide_object* valkey_glide,
                              enum RequestType     cmd_type,
                              h_command_args_t*    args,
                              void*                result_ptr,
                              z_result_processor_t process_result,
                              zval*                return_value) {
    uintptr_t*     cmd_args          = NULL;
    unsigned long* args_len          = NULL;
    char**         allocated_strings = NULL;
    int            allocated_count   = 0;
    int            arg_count         = 0;
    int            status            = 0;

    /* Validate basic arguments */
    VALIDATE_HASH_ARGS(valkey_glide->glide_client, args->key);

    /* Prepare arguments based on command type */
    switch (cmd_type) {
        case HLen:
            arg_count = prepare_h_key_only_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HGet:
        case HExists:
        case HStrlen:
            arg_count = prepare_h_single_field_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HSetNX:
            arg_count = prepare_h_field_value_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HDel:
        case HMGet:
            arg_count = prepare_h_multi_field_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HSet:
            arg_count = prepare_h_set_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HMSet:
            arg_count = prepare_h_mset_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HIncrBy:
        case HIncrByFloat:
            arg_count = prepare_h_incr_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count, cmd_type);
            break;
        case HRandField:
            arg_count = prepare_h_randfield_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HKeys:
        case HVals:
        case HGetAll:
            arg_count = prepare_h_key_only_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HSetEx:
            arg_count = prepare_h_hfe_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HExpire:
        case HPExpire:
        case HExpireAt:
        case HPExpireAt:
            arg_count = prepare_h_expire_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HTtl:
        case HPTtl:
        case HExpireTime:
        case HPExpireTime:
        case HPersist:
            arg_count = prepare_h_field_only_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HGetEx:
            arg_count = prepare_h_getex_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HGetDel:
            arg_count = prepare_h_getdel_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        default:

            if (result_ptr) {
                efree(args->fields);
                efree(result_ptr);
            }

            return 0;
    }

    if (arg_count <= 0) {
        if (result_ptr) {
            if (process_result) {
                /* Delegate cleanup to the shape-aware processor so copied field
                 * zvals are released (not just the backing array). */
                process_result(NULL, result_ptr, return_value);
            } else {
                efree(args->fields);
                efree(result_ptr);
            }
        }
        goto cleanup;
    }

    /* Check for batch mode */

    if (valkey_glide->is_in_batch_mode) {
        status = buffer_command_for_batch(
            valkey_glide, cmd_type, cmd_args, args_len, arg_count, result_ptr, process_result);
        goto cleanup;
    }

    /* Execute the command */
    CommandResult* result =
        execute_command(valkey_glide->glide_client, cmd_type, arg_count, cmd_args, args_len);

    /* Process result */
    if (result && Z_TYPE_P(return_value) != IS_FALSE) {
        if (!result->command_error && result->response && process_result) {
            status = process_result(result->response, result_ptr, return_value);
        } else {
            valkey_glide_record_command_error(valkey_glide, result);
            if (result_ptr) {
                if (process_result) {
                    process_result(NULL, result_ptr, return_value);
                } else {
                    efree(args->fields);
                    efree(result_ptr);
                }
            }
        }
        free_command_result(result);
    } else {
        if (result_ptr) {
            if (process_result) {
                process_result(NULL, result_ptr, return_value);
            } else {
                efree(args->fields);
                efree(result_ptr);
            }
        }
    }

cleanup:
    /* Clean up allocated resources */
    cleanup_h_command_args(allocated_strings, allocated_count, cmd_args, args_len);

    return status;
}


z_result_processor_t get_processor_for_response_type(int response_type);

/**
 * Batch-aware version for unified command executors
 */
int execute_h_simple_command(valkey_glide_object* valkey_glide,
                             enum RequestType     cmd_type,
                             h_command_args_t*    args,
                             void*                result_ptr,
                             int                  response_type,
                             zval*                return_value) {
    uintptr_t*     cmd_args          = NULL;
    unsigned long* args_len          = NULL;
    char**         allocated_strings = NULL;
    int            allocated_count   = 0;
    int            arg_count         = 0;
    int            status            = 0;

    /* Validate basic arguments */
    VALIDATE_HASH_ARGS(valkey_glide->glide_client, args->key);

    /* Prepare arguments based on command type */
    switch (cmd_type) {
        case HLen:
        case HKeys:
        case HVals:
        case HGetAll:
            arg_count = prepare_h_key_only_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HGet:
        case HExists:
        case HStrlen:
            arg_count = prepare_h_single_field_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HSetNX:
            arg_count = prepare_h_field_value_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HDel:
            arg_count = prepare_h_multi_field_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HSet:
            arg_count = prepare_h_set_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HMSet:
            arg_count = prepare_h_mset_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HIncrBy:
            arg_count = prepare_h_incr_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count, HIncrBy);
            break;
        case HSetEx:
            arg_count = prepare_h_hfe_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HExpire:
        case HPExpire:
        case HExpireAt:
        case HPExpireAt:
            arg_count = prepare_h_expire_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HTtl:
        case HPTtl:
        case HExpireTime:
        case HPExpireTime:
        case HPersist:
            arg_count = prepare_h_field_only_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        case HGetDel:
            arg_count = prepare_h_getdel_args(
                args, &cmd_args, &args_len, &allocated_strings, &allocated_count);
            break;
        default:
            goto cleanup;
    }

    if (arg_count <= 0) {
        goto cleanup;
    }

    /* Check for batch mode */
    z_result_processor_t processor = get_processor_for_response_type(response_type);
    if (!processor) {
        status = 0;
        goto cleanup;
    }
    if (valkey_glide->is_in_batch_mode) {
        status = buffer_command_for_batch(
            valkey_glide, cmd_type, cmd_args, args_len, arg_count, result_ptr, processor);
        goto cleanup;
    }

    /* Execute the command */
    CommandResult* result =
        execute_command(valkey_glide->glide_client, cmd_type, arg_count, cmd_args, args_len);


    /* Process result using standard handlers */
    if (result && Z_TYPE_P(return_value) != IS_FALSE) {
        if (!result->command_error && result->response && processor) {
            status = processor(result->response, result_ptr, return_value);
        } else {
            valkey_glide_record_command_error(valkey_glide, result);
        }
        free_command_result(result);
    } else {
        status = 0;
    }

cleanup:
    /* Clean up allocated resources */
    cleanup_h_command_args(allocated_strings, allocated_count, cmd_args, args_len);
    return status;
}

/* ====================================================================
 * ARGUMENT PREPARATION FUNCTIONS
 * ==================================================================== */

// Unified parameter preparation with configurable components
typedef struct {
    bool needs_expiry;
    bool needs_fields_keyword;
} h_arg_config_t;

static int prepare_h_args_unified(h_command_args_t*     args,
                                  uintptr_t**           args_out,
                                  unsigned long**       args_len_out,
                                  char***               allocated_strings,
                                  int*                  allocated_count,
                                  const h_arg_config_t* config) {
    if (!args->key)
        return 0;

    int field_count = args->fv_count;

    // Calculate argument count
    int arg_count = 1;  // key
    if (config->needs_expiry && args->expiry > 0)
        arg_count += 2;  // unit + value
    if (config->needs_fields_keyword)
        arg_count += 2;           // "FIELDS" + count
    arg_count += args->fv_count;  // fields or field-value pairs

    // Allocate arrays
    *args_out          = (uintptr_t*) emalloc(arg_count * sizeof(uintptr_t));
    *args_len_out      = (unsigned long*) emalloc(arg_count * sizeof(unsigned long));
    *allocated_strings = (char**) emalloc((2 + args->fv_count) * sizeof(char*));
    *allocated_count   = 0;

    int arg_idx = 0;

    // Add key
    (*args_out)[arg_idx]     = (uintptr_t) args->key;
    (*args_len_out)[arg_idx] = args->key_len;
    arg_idx++;


    // Add expiry
    if (config->needs_expiry && args->expiry > 0) {
        const char* expiry_unit  = args->expiry_type ? args->expiry_type : "EX";
        (*args_out)[arg_idx]     = (uintptr_t) expiry_unit;
        (*args_len_out)[arg_idx] = strlen(expiry_unit);
        arg_idx++;

        size_t expiry_len;
        char*  expiry_str = safe_format_long_long(args->expiry, &expiry_len);
        add_string_arg(expiry_str,
                       expiry_len,
                       args_out,
                       args_len_out,
                       &arg_idx,
                       allocated_strings,
                       allocated_count);
    }

    // Add FIELDS keyword and count
    if (config->needs_fields_keyword) {
        (*args_out)[arg_idx]     = (uintptr_t) "FIELDS";
        (*args_len_out)[arg_idx] = 6;
        arg_idx++;

        size_t field_count_len;
        char*  field_count_str = safe_format_int(field_count, &field_count_len);
        add_string_arg(field_count_str,
                       field_count_len,
                       args_out,
                       args_len_out,
                       &arg_idx,
                       allocated_strings,
                       allocated_count);
    }

    // Add fields/field-value pairs
    populate_field_args(args->field_values,
                        args->fv_count,
                        arg_idx,
                        *args_out,
                        *args_len_out,
                        *allocated_strings,
                        allocated_count);

    return arg_count;
}

// Simplified preparation functions using unified approach
int prepare_h_key_only_args(h_command_args_t* args,
                            uintptr_t**       args_out,
                            unsigned long**   args_len_out,
                            char***           allocated_strings,
                            int*              allocated_count) {
    *args_out          = (uintptr_t*) emalloc(sizeof(uintptr_t));
    *args_len_out      = (unsigned long*) emalloc(sizeof(unsigned long));
    *allocated_strings = NULL;
    *allocated_count   = 0;
    (*args_out)[0]     = (uintptr_t) args->key;
    (*args_len_out)[0] = args->key_len;
    return 1;
}

int prepare_h_hfe_args(h_command_args_t* args,
                       uintptr_t**       args_out,
                       unsigned long**   args_len_out,
                       char***           allocated_strings,
                       int*              allocated_count) {
    if (!args->key || !args->field_values || Z_TYPE_P(args->field_values) != IS_ARRAY)
        return 0;

    int field_count = zend_hash_num_elements(Z_ARRVAL_P(args->field_values));
    if (field_count == 0)
        return 0;

    bool keepttl    = args->expiry_type && strcmp(args->expiry_type, "KEEPTTL") == 0;
    bool has_expiry = args->expiry_type && !keepttl;

    // key [NX|XX] [FNX|FXX] [EX n|PX n|EXAT n|PXAT n|KEEPTTL] FIELDS count field value ...
    int arg_count = 1;
    if (args->hsetex_key_condition)
        arg_count++;
    if (args->hsetex_field_condition)
        arg_count++;
    if (keepttl)
        arg_count++;
    if (has_expiry)
        arg_count += 2;
    arg_count += 2 + field_count * 2;

    *args_out     = (uintptr_t*) emalloc(arg_count * sizeof(uintptr_t));
    *args_len_out = (unsigned long*) emalloc(arg_count * sizeof(unsigned long));
    // expiry value + field count + up to one string per field name and value
    *allocated_strings = (char**) emalloc((2 + field_count * 2) * sizeof(char*));
    *allocated_count   = 0;

    int arg_idx = 0;

    (*args_out)[arg_idx]     = (uintptr_t) args->key;
    (*args_len_out)[arg_idx] = args->key_len;
    arg_idx++;

    // The key condition precedes the field condition
    if (args->hsetex_key_condition) {
        (*args_out)[arg_idx]     = (uintptr_t) args->hsetex_key_condition;
        (*args_len_out)[arg_idx] = strlen(args->hsetex_key_condition);
        arg_idx++;
    }
    if (args->hsetex_field_condition) {
        (*args_out)[arg_idx]     = (uintptr_t) args->hsetex_field_condition;
        (*args_len_out)[arg_idx] = strlen(args->hsetex_field_condition);
        arg_idx++;
    }

    if (args->expiry_type) {
        (*args_out)[arg_idx]     = (uintptr_t) args->expiry_type;
        (*args_len_out)[arg_idx] = strlen(args->expiry_type);
        arg_idx++;

        if (has_expiry) {
            size_t expiry_len;
            char*  expiry_str = safe_format_long_long(args->expiry, &expiry_len);
            add_string_arg(expiry_str,
                           expiry_len,
                           args_out,
                           args_len_out,
                           &arg_idx,
                           allocated_strings,
                           allocated_count);
        }
    }

    (*args_out)[arg_idx]     = (uintptr_t) "FIELDS";
    (*args_len_out)[arg_idx] = 6;
    arg_idx++;

    size_t field_count_len;
    char*  field_count_str = safe_format_int(field_count, &field_count_len);
    add_string_arg(field_count_str,
                   field_count_len,
                   args_out,
                   args_len_out,
                   &arg_idx,
                   allocated_strings,
                   allocated_count);

    // field => value pairs; numeric keys are sent as their string form
    int end_idx = process_field_value_pairs(
        args->field_values, *args_out, *args_len_out, arg_idx, *allocated_strings, allocated_count);
    if (end_idx != arg_count) {
        // Caller frees the arrays and tracked strings on failure
        return 0;
    }

    return arg_count;
}

int prepare_h_expire_args(h_command_args_t* args,
                          uintptr_t**       args_out,
                          unsigned long**   args_len_out,
                          char***           allocated_strings,
                          int*              allocated_count) {
    if (!args->key)
        return 0;

    // Calculate field count
    int field_count = args->fv_count;

    // Calculate argument count: key + expiry + condition + "FIELDS" + count + fields
    int arg_count = 1;  // key
    if (args->expiry > 0)
        arg_count++;  // expiry value (no EX keyword for HEXPIRE)
    if (args->hexpire_condition)
        arg_count++;              // condition
    arg_count += 2;               // "FIELDS" + count
    arg_count += args->fv_count;  // fields

    // Allocate arrays
    *args_out          = (uintptr_t*) emalloc(arg_count * sizeof(uintptr_t));
    *args_len_out      = (unsigned long*) emalloc(arg_count * sizeof(unsigned long));
    *allocated_strings = (char**) emalloc((2 + args->fv_count) * sizeof(char*));
    *allocated_count   = 0;

    int arg_idx = 0;

    // Add key
    (*args_out)[arg_idx]     = (uintptr_t) args->key;
    (*args_len_out)[arg_idx] = args->key_len;
    arg_idx++;

    // Add expiry value directly (no EX keyword for HEXPIRE)
    if (args->expiry > 0) {
        size_t expiry_len;
        char*  expiry_str = safe_format_long_long(args->expiry, &expiry_len);
        add_string_arg(expiry_str,
                       expiry_len,
                       args_out,
                       args_len_out,
                       &arg_idx,
                       allocated_strings,
                       allocated_count);
    }

    // Add condition (NX/XX directly, no prefix for HEXPIRE)
    if (args->hexpire_condition) {
        (*args_out)[arg_idx]     = (uintptr_t) args->hexpire_condition;
        (*args_len_out)[arg_idx] = strlen(args->hexpire_condition);
        arg_idx++;
    }

    // Add FIELDS keyword and count
    (*args_out)[arg_idx]     = (uintptr_t) "FIELDS";
    (*args_len_out)[arg_idx] = 6;
    arg_idx++;

    size_t field_count_len;
    char*  field_count_str = safe_format_int(field_count, &field_count_len);
    add_string_arg(field_count_str,
                   field_count_len,
                   args_out,
                   args_len_out,
                   &arg_idx,
                   allocated_strings,
                   allocated_count);

    // Add fields (no values for HEXPIRE)
    populate_field_args(args->field_values,
                        args->fv_count,
                        arg_idx,
                        *args_out,
                        *args_len_out,
                        *allocated_strings,
                        allocated_count);

    return arg_count;
}

int prepare_h_field_only_args(h_command_args_t* args,
                              uintptr_t**       args_out,
                              unsigned long**   args_len_out,
                              char***           allocated_strings,
                              int*              allocated_count) {
    h_arg_config_t config = {.needs_expiry = false, .needs_fields_keyword = true};
    return prepare_h_args_unified(
        args, args_out, args_len_out, allocated_strings, allocated_count, &config);
}

/**
 * Prepare arguments for single-field commands (HGET, HEXISTS, HSTRLEN)
 */
int prepare_h_single_field_args(h_command_args_t* args,
                                uintptr_t**       args_out,
                                unsigned long**   args_len_out,
                                char***           allocated_strings,
                                int*              allocated_count) {
    if (!args->field) {
        return 0;
    }

    /* Allocate argument arrays */
    *args_out          = (uintptr_t*) emalloc(2 * sizeof(uintptr_t));
    *args_len_out      = (unsigned long*) emalloc(2 * sizeof(unsigned long));
    *allocated_strings = NULL;
    *allocated_count   = 0;

    /* Set key and field arguments */
    (*args_out)[0]     = (uintptr_t) args->key;
    (*args_len_out)[0] = args->key_len;
    (*args_out)[1]     = (uintptr_t) args->field;
    (*args_len_out)[1] = args->field_len;

    return 2;
}

/**
 * Prepare arguments for field-value commands (HSETNX)
 */
int prepare_h_field_value_args(h_command_args_t* args,
                               uintptr_t**       args_out,
                               unsigned long**   args_len_out,
                               char***           allocated_strings,
                               int*              allocated_count) {
    if (!args->field || !args->value) {
        return 0;
    }

    /* Allocate argument arrays */
    *args_out          = (uintptr_t*) emalloc(3 * sizeof(uintptr_t));
    *args_len_out      = (unsigned long*) emalloc(3 * sizeof(unsigned long));
    *allocated_strings = NULL;
    *allocated_count   = 0;


    /* Set key, field, and value arguments */
    (*args_out)[0]     = (uintptr_t) args->key;
    (*args_len_out)[0] = args->key_len;
    (*args_out)[1]     = (uintptr_t) args->field;
    (*args_len_out)[1] = args->field_len;
    (*args_out)[2]     = (uintptr_t) args->value;
    (*args_len_out)[2] = args->value_len;

    return 3;
}

/**
 * Prepare arguments for multi-field commands (HDEL, HMGET)
 */
int prepare_h_multi_field_args(h_command_args_t* args,
                               uintptr_t**       args_out,
                               unsigned long**   args_len_out,
                               char***           allocated_strings,
                               int*              allocated_count) {
    if (!args->fields || args->field_count <= 0) {
        return 0;
    }

    /* Calculate total argument count: key + fields */
    unsigned long arg_count = 1 + args->field_count;

    /* Allocate argument arrays */
    *args_out          = (uintptr_t*) emalloc(arg_count * sizeof(uintptr_t));
    *args_len_out      = (unsigned long*) emalloc(arg_count * sizeof(unsigned long));
    *allocated_strings = (char**) emalloc(args->field_count * sizeof(char*));
    *allocated_count   = 0;

    /* Set key as first argument */
    (*args_out)[0]     = (uintptr_t) args->key;
    (*args_len_out)[0] = args->key_len;

    /* Convert and add fields */
    return convert_zval_array_to_args(args->fields,
                                      1,
                                      *args_out,
                                      *args_len_out,
                                      *allocated_strings,
                                      allocated_count,
                                      args->field_count);
}

/**
 * Prepare arguments for HSET command (handles both formats)
 */
int prepare_h_set_args(h_command_args_t* args,
                       uintptr_t**       args_out,
                       unsigned long**   args_len_out,
                       char***           allocated_strings,
                       int*              allocated_count) {
    if (!args->field_values) {
        return 0;
    }

    /* Handle associative array format */
    if (args->is_array_arg) {
        if (args->fv_count != 1 || Z_TYPE(args->field_values[0]) != IS_ARRAY) {
            return 0;
        }

        zval*      z_array     = &args->field_values[0];
        HashTable* ht          = Z_ARRVAL_P(z_array);
        int        pairs_count = zend_hash_num_elements(ht);

        if (pairs_count == 0) {
            return 0;
        }

        /* Prepare command arguments: key + field-value pairs */
        unsigned long arg_count = 1 + (pairs_count * 2);
        *args_out               = (uintptr_t*) emalloc(arg_count * sizeof(uintptr_t));
        *args_len_out           = (unsigned long*) emalloc(arg_count * sizeof(unsigned long));
        *allocated_strings      = (char**) emalloc((pairs_count * 2) * sizeof(char*));
        *allocated_count        = 0;

        /* First argument: key */
        (*args_out)[0]     = (uintptr_t) args->key;
        (*args_len_out)[0] = args->key_len;

        /* Process field-value pairs */
        return process_field_value_pairs(
            z_array, *args_out, *args_len_out, 1, *allocated_strings, allocated_count);
    } else {
        /* Original variadic usage */
        if (args->fv_count < 2 || args->fv_count % 2 != 0) {
            return 0;
        }

        /* Prepare command arguments: key + field/value pairs */
        unsigned long arg_count = 1 + args->fv_count;
        *args_out               = (uintptr_t*) emalloc(arg_count * sizeof(uintptr_t));
        *args_len_out           = (unsigned long*) emalloc(arg_count * sizeof(unsigned long));
        *allocated_strings      = (char**) emalloc(args->fv_count * sizeof(char*));
        *allocated_count        = 0;

        /* First argument: key */
        (*args_out)[0]     = (uintptr_t) args->key;
        (*args_len_out)[0] = args->key_len;

        /* Convert field/value pairs */
        return convert_zval_array_to_args(args->field_values,
                                          1,
                                          *args_out,
                                          *args_len_out,
                                          *allocated_strings,
                                          allocated_count,
                                          args->fv_count);
    }
}

/**
 * Prepare arguments for HMSET command
 */
int prepare_h_mset_args(h_command_args_t* args,
                        uintptr_t**       args_out,
                        unsigned long**   args_len_out,
                        char***           allocated_strings,
                        int*              allocated_count) {
    if (!args->field_values || args->fv_count <= 0) {
        return 0;
    }

    /* HMSET expects an associative array */
    HashTable*    ht          = Z_ARRVAL_P(args->field_values);
    int           pairs_count = zend_hash_num_elements(ht);
    unsigned long arg_count   = 1 + (pairs_count * 2);

    *args_out          = (uintptr_t*) emalloc(arg_count * sizeof(uintptr_t));
    *args_len_out      = (unsigned long*) emalloc(arg_count * sizeof(unsigned long));
    *allocated_strings = (char**) emalloc((pairs_count * 2) * sizeof(char*));
    *allocated_count   = 0;

    /* First argument: key */
    (*args_out)[0]     = (uintptr_t) args->key;
    (*args_len_out)[0] = args->key_len;

    /* Process field-value pairs */
    return process_field_value_pairs(
        args->field_values, *args_out, *args_len_out, 1, *allocated_strings, allocated_count);
}

/**
 * Prepare arguments for increment commands (HINCRBY, HINCRBYFLOAT)
 */
int prepare_h_incr_args(h_command_args_t* args,
                        uintptr_t**       args_out,
                        unsigned long**   args_len_out,
                        char***           allocated_strings,
                        int*              allocated_count,
                        enum RequestType  cmd_type) {
    if (!args->field) {
        return 0;
    }

    /* Allocate argument arrays */
    *args_out          = (uintptr_t*) emalloc(3 * sizeof(uintptr_t));
    *args_len_out      = (unsigned long*) emalloc(3 * sizeof(unsigned long));
    *allocated_strings = (char**) emalloc(sizeof(char*));
    *allocated_count   = 0;

    /* Set key and field arguments */
    (*args_out)[0]     = (uintptr_t) args->key;
    (*args_len_out)[0] = args->key_len;
    (*args_out)[1]     = (uintptr_t) args->field;
    (*args_len_out)[1] = args->field_len;

    /* Convert increment value to string */
    char*  incr_str;
    size_t incr_len;

    if (args->float_incr != 0.0) {
        /* HINCRBYFLOAT */
        incr_str = double_to_string(args->float_incr, &incr_len);
    } else {
        /* HINCRBY */
        incr_str = long_to_string(args->increment, &incr_len);
    }

    (*allocated_strings)[0] = incr_str;
    *allocated_count        = 1;

    (*args_out)[2]     = (uintptr_t) incr_str;
    (*args_len_out)[2] = incr_len;

    return 3;
}

/**
 * Prepare arguments for HRANDFIELD command
 */
int prepare_h_randfield_args(h_command_args_t* args,
                             uintptr_t**       args_out,
                             unsigned long**   args_len_out,
                             char***           allocated_strings,
                             int*              allocated_count) {
    /* Calculate argument count */
    unsigned long arg_count      = 1; /* key */
    int           need_count_str = 0;

    /* A count of 0 means none was given, as in PHPRedis: any other count is sent, so the
     * reply is an array even for a count of 1. WITHVALUES needs a count; like PHPRedis, use 1
     * when none was given */
    long count = args->count;
    if (args->withvalues && count == 0) {
        count = 1;
    }
    if (count != 0) {
        arg_count++; /* count */
        need_count_str = 1;
    }
    if (args->withvalues) {
        arg_count++; /* WITHVALUES */
    }

    *args_out          = (uintptr_t*) emalloc(arg_count * sizeof(uintptr_t));
    *args_len_out      = (unsigned long*) emalloc(arg_count * sizeof(unsigned long));
    *allocated_strings = need_count_str ? (char**) emalloc(sizeof(char*)) : NULL;
    *allocated_count   = 0;

    /* First argument: key */
    int arg_idx              = 0;
    (*args_out)[arg_idx]     = (uintptr_t) args->key;
    (*args_len_out)[arg_idx] = args->key_len;
    arg_idx++;

    /* Add count if needed */
    if (need_count_str) {
        char* count_str = long_to_string(count, &(*args_len_out)[arg_idx]);

        (*allocated_strings)[0] = count_str;
        *allocated_count        = 1;

        (*args_out)[arg_idx] = (uintptr_t) count_str;
        arg_idx++;
    }

    /* Add WITHVALUES if specified */
    if (args->withvalues) {
        const char* withvalues_str = "WITHVALUES";
        (*args_out)[arg_idx]       = (uintptr_t) withvalues_str;
        (*args_len_out)[arg_idx]   = strlen(withvalues_str);
        arg_idx++;
    }

    return arg_count;
}

/**
 * Safely populate field arguments from zval array
 * Handles string conversion and memory management correctly
 * NOTE: Always creates copies because cleanup code expects to efree() all allocated_strings
 */
int populate_field_args(zval*          field_values,
                        int            fv_count,
                        int            start_idx,
                        uintptr_t*     args_out,
                        unsigned long* args_len_out,
                        char**         allocated_strings,
                        int*           allocated_count) {
    int arg_idx = start_idx;

    for (int i = 0; i < fv_count; i++) {
        zval*  field = &field_values[i];
        char*  field_str;
        size_t field_len;

        if (Z_TYPE_P(field) == IS_STRING) {
            /* Create copy of original string - required for cleanup compatibility.
             * Use the zval length (not strlen) so embedded NUL bytes are preserved. */
            field_len = Z_STRLEN_P(field);
            field_str = estrndup(Z_STRVAL_P(field), field_len);
        } else {
            /* Convert to string and create a length-preserving copy */
            zval temp;
            ZVAL_COPY(&temp, field);
            convert_to_string(&temp);
            field_len = Z_STRLEN(temp);
            field_str = estrndup(Z_STRVAL(temp), field_len);
            zval_ptr_dtor_nogc(&temp);
        }

        /* Store copy in allocated_strings for cleanup */
        allocated_strings[(*allocated_count)++] = field_str;
        args_out[arg_idx]                       = (uintptr_t) field_str;
        args_len_out[arg_idx]                   = field_len;
        arg_idx++;
    }

    return arg_idx;
}

/**
 * Prepare arguments for HGETEX command
 * Redis format: HGETEX key [EX seconds|PX milliseconds|EXAT unix-time-seconds|PXAT
 * unix-time-milliseconds|PERSIST] FIELDS numfields field [field ...]
 */
int prepare_h_getex_args(h_command_args_t* args,
                         uintptr_t**       args_out,
                         unsigned long**   args_len_out,
                         char***           allocated_strings,
                         int*              allocated_count) {
    if (!args->key || !args->fields || args->field_count == 0) {
        return 0;
    }

    int field_count = args->field_count;     // just fields, no values
    int arg_count   = 3 + args->field_count; /* key + "FIELDS" + field_count + fields */

    if (args->expiry > 0 || (args->expiry_type && strcmp(args->expiry_type, "PERSIST") == 0)) {
        if (args->expiry_type && strcmp(args->expiry_type, "PERSIST") == 0) {
            arg_count += 1; /* PERSIST only */
        } else {
            arg_count += 2; /* expiry unit + expiry value */
        }
    }

    *args_out          = (uintptr_t*) emalloc(arg_count * sizeof(uintptr_t));
    *args_len_out      = (unsigned long*) emalloc(arg_count * sizeof(unsigned long));
    *allocated_strings = (char**) emalloc(
        (2 + args->field_count) * sizeof(char*));  // expiry + field_count + field conversions
    *allocated_count = 0;

    int arg_idx = 0;

    /* Add key */
    (*args_out)[arg_idx]     = (uintptr_t) args->key;
    (*args_len_out)[arg_idx] = args->key_len;
    arg_idx++;

    /* Add expiry unit and time if specified */
    if (args->expiry > 0 || (args->expiry_type && strcmp(args->expiry_type, "PERSIST") == 0)) {
        const char* expiry_unit  = args->expiry_type ? args->expiry_type : "EX";
        (*args_out)[arg_idx]     = (uintptr_t) expiry_unit;
        (*args_len_out)[arg_idx] = strlen(expiry_unit);
        arg_idx++;

        if (strcmp(expiry_unit, "PERSIST") != 0) {
            size_t expiry_len;
            char*  expiry_str = safe_format_long_long(args->expiry, &expiry_len);
            add_string_arg(expiry_str,
                           expiry_len,
                           args_out,
                           args_len_out,
                           &arg_idx,
                           allocated_strings,
                           allocated_count);
        }
    }

    /* Add "FIELDS" keyword */
    (*args_out)[arg_idx]     = (uintptr_t) "FIELDS";
    (*args_len_out)[arg_idx] = 6;
    arg_idx++;

    /* Add field count */
    size_t field_count_len;
    char*  field_count_str = safe_format_int(field_count, &field_count_len);
    add_string_arg(field_count_str,
                   field_count_len,
                   args_out,
                   args_len_out,
                   &arg_idx,
                   allocated_strings,
                   allocated_count);

    /* Add fields only */
    populate_field_args(args->fields,
                        args->field_count,
                        arg_idx,
                        *args_out,
                        *args_len_out,
                        *allocated_strings,
                        allocated_count);

    return arg_count;
}

/**
 * Prepare arguments for HGETDEL command
 * Redis format: HGETDEL key FIELDS numfields field [field ...]
 */
int prepare_h_getdel_args(h_command_args_t* args,
                          uintptr_t**       args_out,
                          unsigned long**   args_len_out,
                          char***           allocated_strings,
                          int*              allocated_count) {
    if (!args->key || !args->fields || args->field_count == 0) {
        return 0;
    }

    int field_count = args->field_count;
    int arg_count   = 3 + args->field_count; /* key + "FIELDS" + field_count + fields */

    *args_out          = (uintptr_t*) emalloc(arg_count * sizeof(uintptr_t));
    *args_len_out      = (unsigned long*) emalloc(arg_count * sizeof(unsigned long));
    *allocated_strings = (char**) emalloc((1 + args->field_count) *
                                          sizeof(char*)); /* field_count + field conversions */
    *allocated_count   = 0;

    int arg_idx = 0;

    /* Add key */
    (*args_out)[arg_idx]     = (uintptr_t) args->key;
    (*args_len_out)[arg_idx] = args->key_len;
    arg_idx++;

    /* Add "FIELDS" keyword */
    (*args_out)[arg_idx]     = (uintptr_t) "FIELDS";
    (*args_len_out)[arg_idx] = 6;
    arg_idx++;

    /* Add field count */
    size_t field_count_len;
    char*  field_count_str = safe_format_int(field_count, &field_count_len);
    add_string_arg(field_count_str,
                   field_count_len,
                   args_out,
                   args_len_out,
                   &arg_idx,
                   allocated_strings,
                   allocated_count);

    /* Add fields only */
    populate_field_args(args->fields,
                        args->field_count,
                        arg_idx,
                        *args_out,
                        *args_len_out,
                        *allocated_strings,
                        allocated_count);

    return arg_count;
}

/* ====================================================================
 * BATCH-COMPATIBLE RESULT PROCESSORS
 * ==================================================================== */
int process_h_int_result_async(CommandResponse* response, void* output, zval* return_value) {
    if (!response) {
        ZVAL_LONG(return_value, 0);
        return 0;
    }

    if (response->response_type == Int) {
        ZVAL_LONG(return_value, response->int_value);
        return 1;
    }
    return 0;
}

/**
 * Batch-compatible wrapper for boolean responses
 */
int process_h_bool_result_async(CommandResponse* response, void* output, zval* return_value) {
    if (!response)
        return 0;

    if (response->response_type == Bool) {
        ZVAL_BOOL(return_value, response->bool_value);
        return 1;
    }

    /* An error reply (e.g. WRONGTYPE inside a batch) */
    ZVAL_FALSE(return_value);
    return 0;
}

/**
 * Batch-compatible wrapper for string responses
 */
int process_h_string_result_async(CommandResponse* response, void* output, zval* return_value) {
    if (!response)
        return 0;

    return command_response_to_zval(
        response, return_value, COMMAND_RESPONSE_NOT_ASSOSIATIVE, false);
}

/**
 * Batch-compatible wrapper for array responses
 */
int process_h_array_result_async(CommandResponse* response, void* output, zval* return_value) {
    /* Initialize return array */
    return command_response_to_zval(
        response, (zval*) return_value, COMMAND_RESPONSE_NOT_ASSOSIATIVE, false);
}
/**
 * Batch-compatible wrapper for map responses
 */
int process_h_map_result_async(CommandResponse* response, void* output, zval* return_value) {
    return command_response_to_zval(
        response, (zval*) return_value, COMMAND_RESPONSE_ASSOSIATIVE_ARRAY_MAP, false);
}

/**
 * Custom processor for HGETEX that maps field names to values. It owns its heap-allocated
 * args: after mapping the reply it frees the copied fields and the args. A NULL response only
 * frees them.
 */
static int process_h_getex_result(CommandResponse* response, void* output, zval* return_value) {
    h_command_args_t* args = (h_command_args_t*) output;
    int               ret  = 0;

    if (response) {
        // First get the array of values; a missing field is false, as in hMget() and hGetDel()
        zval temp_array;
        if (!command_response_to_zval(
                response, &temp_array, COMMAND_RESPONSE_NOT_ASSOSIATIVE, true)) {
            ZVAL_FALSE(return_value);
        } else {
            // Create associative array mapping fields to values
            array_init(return_value);

            if (Z_TYPE(temp_array) == IS_ARRAY) {
                HashTable* values_ht = Z_ARRVAL(temp_array);
                int        value_idx = 0;

                for (int i = 0;
                     i < args->field_count && value_idx < zend_hash_num_elements(values_ht);
                     i++) {
                    zval* value = zend_hash_index_find(values_ht, value_idx);
                    if (value) {
                        // Convert field zval to string key
                        zval*        field_zval = &args->fields[i];
                        zend_string* field_str  = zval_get_string(field_zval);

                        // Add to associative array
                        zval value_copy;
                        ZVAL_COPY(&value_copy, value);
                        add_assoc_zval_ex(
                            return_value, ZSTR_VAL(field_str), ZSTR_LEN(field_str), &value_copy);

                        zend_string_release(field_str);
                        value_idx++;
                    }
                }
            }

            zval_ptr_dtor_nogc(&temp_array);
            ret = 1;
        }
    }

    for (int j = 0; j < args->field_count; j++) {
        zval_ptr_dtor(&args->fields[j]);
    }
    efree(args->fields);
    efree(args);
    return ret;
}

/**
 * Batch-compatible wrapper for OK responses
 */
int process_h_ok_result_async(CommandResponse* response, void* output, zval* return_value) {
    if (!response)
        return 0;

    if (response->response_type == Ok) {
        ZVAL_TRUE(return_value);
        return 1;
    }
    ZVAL_FALSE(return_value);
    return 0;
}

/**
 * Get batch-compatible processor for response type
 */
z_result_processor_t get_processor_for_response_type(int response_type) {
    switch (response_type) {
        case H_RESPONSE_INT:
            return process_h_int_result_async;
        case H_RESPONSE_BOOL:
            return process_h_bool_result_async;
        case H_RESPONSE_STRING:
            return process_h_string_result_async;
        case H_RESPONSE_ARRAY:
            return process_h_array_result_async;
        case H_RESPONSE_MAP:
            return process_h_map_result_async;
        case H_RESPONSE_OK:
            return process_h_ok_result_async;
        default:
            return NULL;
    }
}

/* ====================================================================
 * RESULT PROCESSING FUNCTIONS
 * ==================================================================== */

/**
 * Free a heap h_command_args_t that owns its copied field zvals (HMGET, HGETDEL)
 */
static void free_h_fields_args(void* output) {
    h_command_args_t* args = (h_command_args_t*) output;
    for (int j = 0; j < args->field_count; j++) {
        zval_ptr_dtor(&args->fields[j]);
    }
    efree(args->fields);
    efree(args);
}

/**
 * Process results for HMGET (associative field mapping) - legacy version
 */
int process_h_mget_result(CommandResponse* response, void* output, zval* return_value) {
    h_command_args_t* args = (h_command_args_t*) output;

    /* Check if the command was successful */
    if (!response) {
        /* Release each copied field value, then the backing array and args. */
        for (int j = 0; j < args->field_count; j++) {
            zval_ptr_dtor(&args->fields[j]);
        }
        efree(args->fields);
        efree(args);
        return 0;
    }


    /* Process the result - map back to original field names */
    int ret_val = 0;
    if (response && response->response_type == Array) {
        /* Initialize return array */
        array_init(return_value);
        for (int i = 0; i < args->field_count && i < response->array_value_len; i++) {
            zval*  field = &args->fields[i];
            zval   field_value;
            char*  field_str    = NULL;
            size_t field_len    = 0;
            int    need_to_free = 0;

            /* Convert field to string for associative array key */
            field_str = zval_to_string_safe(field, &field_len, &need_to_free);

            if (!field_str) {
                continue;
            }

            /* Set value in result array */
            struct CommandResponse* element = &response->array_value[i];

            if (element->response_type == String) {
                ZVAL_STRINGL(&field_value, element->string_value, element->string_value_len);
            } else if (element->response_type == Null) {
                ZVAL_FALSE(&field_value);
            } else {
                ZVAL_NULL(&field_value);
            }

            add_assoc_zval_ex(return_value, field_str, field_len, &field_value);

            /* Free the field string if we allocated it */
            if (need_to_free) {
                efree(field_str);
            }
        }
        ret_val = 1;
    } else {
        ZVAL_NULL(return_value);
    }

    /* Free field array */
    for (int j = 0; j < args->field_count; j++) {
        zval_ptr_dtor(&args->fields[j]);
    }
    efree(args->fields);
    efree(args);

    return ret_val;
}

/**
 * Process results for HRANDFIELD
 */
int process_h_randfield_result(CommandResponse* response, void* output, zval* return_value) {
    /* Check if the command was successful */
    if (!response) {
        efree(output);
        return 0;
    }
    bool* withvalues_ptr = output;

    /* A missing key gives a nil without a count (false) and an empty array with one ([]), as in
     * PHPRedis */
    int ret_val = command_response_to_zval(
        response,
        return_value,
        *withvalues_ptr ? COMMAND_RESPONSE_ARRAY_ASSOCIATIVE : COMMAND_RESPONSE_NOT_ASSOSIATIVE,
        true);
    efree(output);
    return ret_val;
}

/**
 * Process results for HINCRBYFLOAT
 */
int process_h_incrbyfloat_result(CommandResponse* response, void* output, zval* return_value) {
    /* Use command_response_to_zval to get the string result */
    zval   temp_result;
    double output_value;
    int    ret_val =
        command_response_to_zval(response, &temp_result, COMMAND_RESPONSE_NOT_ASSOSIATIVE, false);
    // php_var_dump(&temp_result, 2);
    if (ret_val) {
        if (Z_TYPE(temp_result) == IS_STRING) {
            /* Convert string to double */
            output_value = strtod(Z_STRVAL(temp_result), NULL);
        } else if (Z_TYPE(temp_result) == IS_DOUBLE) {
            output_value = Z_DVAL(temp_result);
        } else if (Z_TYPE(temp_result) == IS_LONG) {
            /* Convert long to double */
            output_value = (double) Z_LVAL(temp_result);
        } else {
            zval_ptr_dtor_nogc(&temp_result);
            return 0;
        }
        ZVAL_DOUBLE(return_value, output_value);
        zval_ptr_dtor_nogc(&temp_result);
        return 1;
    }

    zval_ptr_dtor_nogc(&temp_result);
    return 0;
}

/* ====================================================================
 * UTILITY FUNCTIONS
 * ==================================================================== */

/**
 * Convert zval array to command arguments with proper string conversion
 */
int convert_zval_array_to_args(zval*          z_array,
                               int            start_index,
                               uintptr_t*     args,
                               unsigned long* args_len,
                               char**         allocated_strings,
                               int*           allocated_count,
                               int            max_allocations) {
    int current_arg = start_index;

    for (int i = 0; i < max_allocations; i++) {
        zval*  value = &z_array[i];
        size_t str_len;
        int    need_free;

        char* str_val = zval_to_string_safe(value, &str_len, &need_free);

        args[current_arg]     = (uintptr_t) str_val;
        args_len[current_arg] = str_len;

        if (need_free) {
            allocated_strings[*allocated_count] = str_val;
            (*allocated_count)++;
        }

        current_arg++;
    }

    return current_arg;
}

/**
 * Process field-value pairs from associative array
 */
int process_field_value_pairs(zval*          field_values,
                              uintptr_t*     args,
                              unsigned long* args_len,
                              int            start_index,
                              char**         allocated_strings,
                              int*           allocated_count) {
    HashTable*   ht = Z_ARRVAL_P(field_values);
    zval*        data;
    zend_string* hash_key;
    zend_ulong   num_idx;
    int          arg_idx = start_index;

    ZEND_HASH_FOREACH_KEY_VAL(ht, num_idx, hash_key, data) {
        /* Add field */
        if (hash_key) {
            /* Associative array: key is the field */
            args[arg_idx]     = (uintptr_t) ZSTR_VAL(hash_key);
            args_len[arg_idx] = ZSTR_LEN(hash_key);
        } else {
            /* Numeric index - convert to string */
            char* field_str = long_to_string(num_idx, &args_len[arg_idx]);
            if (!field_str) {
                return 0;
            }
            args[arg_idx]                       = (uintptr_t) field_str;
            allocated_strings[*allocated_count] = field_str;
            (*allocated_count)++;
        }
        arg_idx++;

        /* Add value with enhanced type handling */
        size_t str_len;
        int    need_free;
        char*  str_val = NULL;

        /* Handle different zval types appropriately */
        switch (Z_TYPE_P(data)) {
            case IS_NULL:
                /* Convert NULL to empty string */
                str_val   = estrdup("");
                str_len   = 0;
                need_free = 1;
                break;

            case IS_FALSE:
                /* Convert false to "0" */
                str_val   = estrdup("0");
                str_len   = 1;
                need_free = 1;
                break;

            case IS_TRUE:
                /* Convert true to "1" */
                str_val   = estrdup("1");
                str_len   = 1;
                need_free = 1;
                break;

            case IS_ARRAY:
                /* Convert array to JSON representation */
                {
                    smart_str json_str = {0};

                    {
                        /* Fallback to "Array" if JSON encoding fails */
                        str_val   = estrdup("Array");
                        str_len   = 5;
                        need_free = 1;
                        if (json_str.s)
                            smart_str_free(&json_str);
                    }
                }
                break;

            case IS_OBJECT:
                /* Try to convert object to string */
                if (Z_OBJ_HT_P(data)->cast_object) {
                    zval tmp;
                    if (Z_OBJ_HT_P(data)->cast_object(Z_OBJ_P(data), &tmp, IS_STRING) == SUCCESS) {
                        str_val   = estrndup(Z_STRVAL(tmp), Z_STRLEN(tmp));
                        str_len   = Z_STRLEN(tmp);
                        need_free = 1;
                        zval_ptr_dtor(&tmp);
                    } else {
                        /* Fallback to object class name */
                        zend_string* class_name = Z_OBJCE_P(data)->name;
                        str_val   = estrndup(ZSTR_VAL(class_name), ZSTR_LEN(class_name));
                        str_len   = ZSTR_LEN(class_name);
                        need_free = 1;
                    }
                } else {
                    /* No cast_object handler, use class name */
                    zend_string* class_name = Z_OBJCE_P(data)->name;
                    str_val                 = estrndup(ZSTR_VAL(class_name), ZSTR_LEN(class_name));
                    str_len                 = ZSTR_LEN(class_name);
                    need_free               = 1;
                }
                break;

            case IS_RESOURCE:
                /* Convert resource to string representation */
                str_val   = estrdup("Resource");
                str_len   = 8;
                need_free = 1;
                break;

            default:
                /* Use standard conversion for strings, numbers, etc. */
                str_val = zval_to_string_safe(data, &str_len, &need_free);
                break;
        }

        if (!str_val) {
            /* Final fallback - should not happen with above handling */
            str_val   = estrdup("unknown");
            str_len   = 7;
            need_free = 1;
        }

        args[arg_idx]     = (uintptr_t) str_val;
        args_len[arg_idx] = str_len;

        if (need_free) {
            allocated_strings[*allocated_count] = str_val;
            (*allocated_count)++;
        }

        arg_idx++;
    }
    ZEND_HASH_FOREACH_END();

    return arg_idx;
}

/**
 * Safe cleanup for allocated argument strings
 */
void cleanup_h_command_args(char**         allocated_strings,
                            int            allocated_count,
                            uintptr_t*     args,
                            unsigned long* args_len) {
    /* Free allocated strings */
    if (allocated_strings) {
        for (int i = 0; i < allocated_count; i++) {
            if (allocated_strings[i]) {
                efree(allocated_strings[i]);
            }
        }
        efree(allocated_strings);
    }

    /* Free argument arrays */
    if (args) {
        efree(args);
    }
    if (args_len) {
        efree(args_len);
    }
}

/* ====================================================================
 * HASH COMMAND EXECUTION FUNCTIONS
 * ==================================================================== */


/**
 * Execute HMSET command using the framework
 */
int execute_h_mset_command(valkey_glide_object* valkey_glide,
                           const char*          key,
                           size_t               key_len,
                           zval*                keyvals,
                           int                  keyvals_count,
                           zval*                return_value) {
    h_command_args_t args = {0};
    args.glide_client     = valkey_glide->glide_client;
    args.key              = key;
    args.key_len          = key_len;
    args.field_values     = keyvals;
    args.fv_count         = keyvals_count;

    return execute_h_simple_command(valkey_glide, HMSet, &args, NULL, H_RESPONSE_OK, return_value);
}


/**
 * Execute HINCRBYFLOAT command using the framework
 */
int execute_h_incrbyfloat_command(valkey_glide_object* valkey_glide,
                                  const char*          key,
                                  size_t               key_len,
                                  char*                field,
                                  size_t               field_len,
                                  double               increment,
                                  zval*                return_value) {
    h_command_args_t args = {0};
    args.glide_client     = valkey_glide->glide_client;
    args.key              = key;
    args.key_len          = key_len;
    args.field            = field;
    args.field_len        = field_len;
    args.float_incr       = increment;

    return execute_h_generic_command(
        valkey_glide, HIncrByFloat, &args, NULL, process_h_incrbyfloat_result, return_value);
}

/**
 * Execute HMGET command using the framework
 */
int execute_h_mget_command(valkey_glide_object* valkey_glide,
                           const char*          key,
                           size_t               key_len,
                           zval*                fields,
                           int                  fields_count,
                           zval*                return_value) {
    h_command_args_t* args = ecalloc(1, sizeof(h_command_args_t));
    args->glide_client     = valkey_glide->glide_client;
    args->key              = key;
    args->key_len          = key_len;
    args->fields           = fields;
    args->field_count      = fields_count;

    int status = execute_h_generic_command(
        valkey_glide, HMGet, args, args, process_h_mget_result, return_value);
    if (status && valkey_glide->is_in_batch_mode) {
        valkey_glide_batch_own_result(valkey_glide, args, free_h_fields_args);
    }
    return status;
}


/**
 * Execute HRANDFIELD command using the framework
 */
int execute_h_randfield_command(valkey_glide_object* valkey_glide,
                                const char*          key,
                                size_t               key_len,
                                long                 count,
                                int                  withvalues,
                                zval*                return_value) {
    h_command_args_t args = {0};
    args.glide_client     = valkey_glide->glide_client;
    args.key              = key;
    args.key_len          = key_len;
    args.count            = count;
    args.withvalues       = withvalues;

    bool* withvalues_ptr = emalloc(sizeof(bool));
    *withvalues_ptr      = withvalues ? true : false;

    int status = execute_h_generic_command(
        valkey_glide, HRandField, &args, withvalues_ptr, process_h_randfield_result, return_value);
    if (status && valkey_glide->is_in_batch_mode) {
        valkey_glide_batch_own_result(
            valkey_glide, withvalues_ptr, valkey_glide_batch_efree_result);
    }
    return status;
}

/* ====================================================================
 * UNIFIED HASH COMMAND EXECUTORS FOR MACROS
 * ==================================================================== */

/**
 * Execute HGET command with unified signature
 */
int execute_hget_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char *               key = NULL, *field = NULL;
    size_t               key_len, field_len;
    char*                response     = NULL;
    size_t               response_len = 0;

    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Oss", &object, ce, &key, &key_len, &field, &field_len) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Set up command args */
    h_command_args_t args = {0};
    args.key              = key;
    args.key_len          = key_len;
    args.field            = field;
    args.field_len        = field_len;


    /* Execute with batch support */
    if (execute_h_simple_command(
            valkey_glide, HGet, &args, NULL, H_RESPONSE_STRING, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }

        /* Process the result */
        return 1;
    }

    return 0;
}

/**
 * Execute HLEN command with unified signature
 */
int execute_hlen_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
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

    /* Set up command args */
    h_command_args_t args = {0};
    args.key              = key;
    args.key_len          = key_len;

    /* Execute with batch support */
    if (execute_h_simple_command(valkey_glide, HLen, &args, NULL, H_RESPONSE_INT, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }

        /* In non-batch mode, result is already set by process_h_int_result_async */
        return 1;
    }

    return 0;
}

/**
 * Execute HEXISTS command with unified signature
 */
int execute_hexists_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char *               key = NULL, *field = NULL;
    size_t               key_len, field_len;

    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Oss", &object, ce, &key, &key_len, &field, &field_len) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Set up command args */
    h_command_args_t args = {0};
    args.key              = key;
    args.key_len          = key_len;
    args.field            = field;
    args.field_len        = field_len;

    /* Execute with batch support */
    if (execute_h_simple_command(
            valkey_glide, HExists, &args, NULL, H_RESPONSE_BOOL, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }

        /* In non-batch mode, result is already set by process_h_bool_result_async */
        return 1;
    }

    return 0;
}

/**
 * Execute HDEL command with unified signature
 */
int execute_hdel_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    zval*                fields       = NULL;
    int                  fields_count = 0;

    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Os*", &object, ce, &key, &key_len, &fields, &fields_count) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Set up command args */
    h_command_args_t args = {0};
    args.key              = key;
    args.key_len          = key_len;
    args.fields           = fields;
    args.field_count      = fields_count;

    /* Execute with batch support */
    if (execute_h_simple_command(valkey_glide, HDel, &args, NULL, H_RESPONSE_INT, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }

        /* In non-batch mode, result is already set by process_h_int_result_async */
        return 1;
    }

    return 0;
}

/**
 * Execute HSET command with unified signature
 */
int execute_hset_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    zval*                z_args    = NULL;
    int                  arg_count = 0;

    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Os*", &object, ce, &key, &key_len, &z_args, &arg_count) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Check if we have a single array argument */
    int is_array_arg = 0;
    if (arg_count == 1 && Z_TYPE(z_args[0]) == IS_ARRAY) {
        is_array_arg = 1;
    }

    /* Set up command args */
    h_command_args_t args = {0};
    args.key              = key;
    args.key_len          = key_len;
    args.field_values     = z_args;
    args.fv_count         = arg_count;
    args.is_array_arg     = is_array_arg;

    /* Execute with batch support */
    if (execute_h_simple_command(valkey_glide, HSet, &args, NULL, H_RESPONSE_INT, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }

        return 1;
    }

    return 0;
}

/**
 * Execute HSETNX command with unified signature
 */
int execute_hsetnx_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char *               key = NULL, *field = NULL, *val = NULL;
    size_t               key_len, field_len, val_len;
    int                  result;

    /* Parse parameters */
    if (zend_parse_method_parameters(argc,
                                     object,
                                     "Osss",
                                     &object,
                                     ce,
                                     &key,
                                     &key_len,
                                     &field,
                                     &field_len,
                                     &val,
                                     &val_len) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }
    h_command_args_t args = {0};
    args.glide_client     = valkey_glide->glide_client;
    args.key              = key;
    args.key_len          = key_len;
    args.field            = field;
    args.field_len        = field_len;
    args.value            = val;
    args.value_len        = val_len;


    /* Execute the HSETNX command */
    if (execute_h_simple_command(
            valkey_glide, HSetNX, &args, NULL, H_RESPONSE_BOOL, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 1;
    }

    return 0;
}

/**
 * Execute HMSET command with unified signature
 */
int execute_hmset_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    zval*                arr_keyvals;
    HashTable*           keyvals_hash;

    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Osa", &object, ce, &key, &key_len, &arr_keyvals) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Execute the HMSET command */
    keyvals_hash      = Z_ARRVAL_P(arr_keyvals);
    int keyvals_count = zend_hash_num_elements(keyvals_hash) * 2;

    if (keyvals_count > 0) {
        if (execute_h_mset_command(
                valkey_glide, key, key_len, arr_keyvals, keyvals_count, return_value)) {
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

/**
 * Execute HINCRBY command with unified signature
 */
int execute_hincrby_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char *               key = NULL, *field = NULL;
    size_t               key_len, field_len;
    zend_long            increment;

    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Ossl", &object, ce, &key, &key_len, &field, &field_len, &increment) ==
        FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    h_command_args_t args = {0};
    args.glide_client     = valkey_glide->glide_client;
    args.key              = key;
    args.key_len          = key_len;
    args.field            = field;
    args.field_len        = field_len;
    args.increment        = increment;


    /* Execute the HINCRBY command */
    if (execute_h_simple_command(
            valkey_glide, HIncrBy, &args, NULL, H_RESPONSE_INT, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 1;
    }

    return 0;
}

/**
 * Execute HINCRBYFLOAT command with unified signature
 */
int execute_hincrbyfloat_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char *               key = NULL, *field = NULL;
    size_t               key_len, field_len;
    double               increment;

    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Ossd", &object, ce, &key, &key_len, &field, &field_len, &increment) ==
        FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Execute the HINCRBYFLOAT command */
    if (execute_h_incrbyfloat_command(
            valkey_glide, key, key_len, field, field_len, increment, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 1;
    }

    return 0;
}

/**
 * Execute HMGET command with unified signature
 */
int execute_hmget_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    zval*                fields = NULL;
    HashTable*           fields_hash;

    /* Parse parameters */
    if (zend_parse_method_parameters(argc, object, "Osa", &object, ce, &key, &key_len, &fields) ==
        FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Process fields array similar to original implementation */
    fields_hash      = Z_ARRVAL_P(fields);
    int fields_count = zend_hash_num_elements(fields_hash);
    if (fields_count == 0) {
        return 0;
    }

    /* Count valid fields and create field array */
    int          valid_fields_count = 0;
    zval *       data, *real_data;
    zend_string* hash_key;
    zend_ulong   num_idx;

    ZEND_HASH_FOREACH_KEY_VAL(fields_hash, num_idx, hash_key, data) {
        real_data = Z_ISREF_P(data) ? Z_REFVAL_P(data) : data;
        if (hash_key || (Z_TYPE_P(real_data) == IS_STRING && Z_STRLEN_P(real_data) > 0) ||
            Z_TYPE_P(real_data) == IS_LONG || Z_TYPE_P(real_data) == IS_DOUBLE ||
            Z_TYPE_P(real_data) == IS_TRUE) {
            valid_fields_count++;
        }
    }
    ZEND_HASH_FOREACH_END();

    if (valid_fields_count == 0) {
        return 0;
    }

    /* Create field array */
    zval* field_array = ecalloc(fields_count, sizeof(zval));
    if (!field_array) {
        return 0;
    }

    /* Fill field array */
    int i = 0;
    ZEND_HASH_FOREACH_KEY_VAL(fields_hash, num_idx, hash_key, data) {
        zval* real_data = Z_ISREF_P(data) ? Z_REFVAL_P(data) : data;
        if (hash_key) {
            ZVAL_STR_COPY(&field_array[i], hash_key);
            i++;
        } else if (Z_TYPE_P(real_data) == IS_STRING && Z_STRLEN_P(real_data) > 0) {
            ZVAL_COPY(&field_array[i], real_data);
            i++;
        } else if (Z_TYPE_P(real_data) == IS_LONG || Z_TYPE_P(real_data) == IS_DOUBLE ||
                   Z_TYPE_P(real_data) == IS_TRUE) {
            ZVAL_COPY(&field_array[i], real_data);
            i++;
        }
    }
    ZEND_HASH_FOREACH_END();


    /* Execute the HMGET command */
    int result = execute_h_mget_command(valkey_glide, key, key_len, field_array, i, return_value);

    /* Handle batch mode */
    if (result && valkey_glide->is_in_batch_mode) {
        /* In batch mode, return $this for method chaining */
        ZVAL_COPY(return_value, object);
    }

    return result;
}

/**
 * Execute HKEYS command with unified signature
 */
int execute_hkeys_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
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

    /* Set up command args */
    h_command_args_t args = {0};
    args.key              = key;
    args.key_len          = key_len;


    /* Execute with batch support */
    if (execute_h_simple_command(
            valkey_glide, HKeys, &args, NULL, H_RESPONSE_ARRAY, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }

        /* In non-batch mode, result is already set by process_h_array_result_async */
        return 1;
    }

    return 0;
}

/**
 * Execute HVALS command with unified signature
 */
int execute_hvals_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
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

    /* Set up command args */
    h_command_args_t args = {0};
    args.key              = key;
    args.key_len          = key_len;

    /* Execute with batch support */
    if (execute_h_simple_command(
            valkey_glide, HVals, &args, NULL, H_RESPONSE_ARRAY, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }

        /* In non-batch mode, result is already set by process_h_array_result_async */
        return 1;
    }

    return 0;
}

/**
 * Execute HGETALL command with unified signature
 */
int execute_hgetall_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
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

    /* Set up command args */
    h_command_args_t args = {0};
    args.key              = key;
    args.key_len          = key_len;


    /* Execute with batch support */
    if (execute_h_simple_command(
            valkey_glide, HGetAll, &args, NULL, H_RESPONSE_MAP, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }

        /* In non-batch mode, result is already set by process_h_map_result_async */
        return 1;
    }

    return 0;
}

/**
 * Execute HSTRLEN command with unified signature
 */
int execute_hstrlen_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char *               key = NULL, *field = NULL;
    size_t               key_len, field_len;
    long                 result_value;

    /* Parse parameters */
    if (zend_parse_method_parameters(
            argc, object, "Oss", &object, ce, &key, &key_len, &field, &field_len) == FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Execute the HSTRLEN command */

    h_command_args_t args = {0};
    args.glide_client     = valkey_glide->glide_client;
    args.key              = key;
    args.key_len          = key_len;
    args.field            = field;
    args.field_len        = field_len;


    if (execute_h_simple_command(
            valkey_glide, HStrlen, &args, NULL, H_RESPONSE_INT, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 1;
    }

    return 0;
}

/**
 * Execute HRANDFIELD command with unified signature
 */
int execute_hrandfield_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    zval*                z_opts     = NULL;
    zend_long            count      = 0; /* none given */
    zend_bool            withvalues = 0;

    /* Parse parameters */
    if (zend_parse_method_parameters(argc, object, "Os|a", &object, ce, &key, &key_len, &z_opts) ==
        FAILURE) {
        return 0;
    }

    /* Get ValkeyGlide object */
    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Process options as PHPRedis does: the keys are case-insensitive, and WITHVALUES can also
     * be given as a plain value (['WITHVALUES']) */
    if (z_opts) {
        zend_string* zkey;
        zval*        z_ele;
        ZEND_HASH_FOREACH_STR_KEY_VAL(Z_ARRVAL_P(z_opts), zkey, z_ele) {
            ZVAL_DEREF(z_ele);
            if (zkey) {
                if (zend_string_equals_literal_ci(zkey, "count")) {
                    count = zval_get_long(z_ele);
                } else if (zend_string_equals_literal_ci(zkey, "withvalues")) {
                    withvalues = zend_is_true(z_ele);
                }
            } else if (Z_TYPE_P(z_ele) == IS_STRING &&
                       zend_string_equals_literal_ci(Z_STR_P(z_ele), "withvalues")) {
                withvalues = 1;
            }
        }
        ZEND_HASH_FOREACH_END();
    }


    /* Execute the HRANDFIELD command */
    if (execute_h_randfield_command(valkey_glide, key, key_len, count, withvalues, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            /* In batch mode, return $this for method chaining */
            ZVAL_COPY(return_value, object);
            return 1;
        }

        return 1;
    }

    return 0;
}

// Shared helper for the hExpire-family variants
static int execute_hash_expiry_command(zval*             object,
                                       int               argc,
                                       zval*             return_value,
                                       zend_class_entry* ce,
                                       enum RequestType  cmd_type,
                                       const char*       expiry_type,
                                       const char*       condition,
                                       int               response_type,
                                       int               min_field_count) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    zval*                args     = NULL;
    int                  num_args = 0;
    zend_long            expiry;
    char*                condition_str = NULL;
    size_t               condition_len = 0;

    // Parse: object, key, expiry, condition (nullable), field1, field2, ... (variadic parameters)
    if (zend_parse_method_parameters(argc,
                                     object,
                                     "Osls!+",
                                     &object,
                                     ce,
                                     &key,
                                     &key_len,
                                     &expiry,
                                     &condition_str,
                                     &condition_len,
                                     &args,
                                     &num_args) == FAILURE) {
        return 0;
    }

    // Use provided condition or fall back to default
    const char* final_condition = condition_str ? condition_str : condition;

    // Validate field count based on command type
    if ((cmd_type == HExpire || cmd_type == HPExpire || cmd_type == HExpireAt ||
         cmd_type == HPExpireAt) &&
        num_args < 1) {
        return 0;  // The HEXPIRE family needs at least one field
    }

    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    h_command_args_t hargs  = {0};
    hargs.key               = key;
    hargs.key_len           = key_len;
    hargs.field_values      = args;
    hargs.fv_count          = num_args;
    hargs.is_array_arg      = 0;
    hargs.expiry            = (long long) expiry;
    hargs.expiry_type       = (char*) expiry_type;
    hargs.hexpire_condition = final_condition;

    if (execute_h_simple_command(
            valkey_glide, cmd_type, &hargs, NULL, response_type, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 1;
    }
    return 0;
}

// Helper function for hExpire variants with conditions
static int execute_hexpire_with_condition(zval*             object,
                                          int               argc,
                                          zval*             return_value,
                                          zend_class_entry* ce,
                                          const char*       expiry_type,
                                          const char*       condition) {
    /* expiry_type selects the command: NULL = HEXPIRE (relative seconds), "PX" = HPEXPIRE
     * (relative ms), "EXAT" = HEXPIREAT (unix seconds), "PXAT" = HPEXPIREAT (unix ms) */
    enum RequestType cmd_type = HExpire;
    if (expiry_type) {
        if (strcmp(expiry_type, "PX") == 0) {
            cmd_type = HPExpire;
        } else if (strcmp(expiry_type, "EXAT") == 0) {
            cmd_type = HExpireAt;
        } else if (strcmp(expiry_type, "PXAT") == 0) {
            cmd_type = HPExpireAt;
        }
    }

    return execute_hash_expiry_command(
        object, argc, return_value, ce, cmd_type, expiry_type, condition, H_RESPONSE_ARRAY, 1);
}

/*
 * Parse the hSetEx $expiry array into hargs. Entry names are case-insensitive:
 *   'EX' | 'PX' | 'EXAT' | 'PXAT' => int   expiry (non-negative)
 *   'KEEPTTL'                             keep the existing TTL
 *   'FNX' | 'FXX'                         field condition
 *   'NX'  | 'XX'                          key condition (Valkey 9.1+)
 * Unknown, malformed or conflicting entries are rejected so a typo can't turn a
 * conditional write into an unconditional one. Returns 1 on success, 0 otherwise.
 */
static int parse_hsetex_expiry_options(HashTable* opts, h_command_args_t* hargs) {
    zend_string* name;
    zval*        zv;

    ZEND_HASH_FOREACH_STR_KEY_VAL(opts, name, zv) {
        ZVAL_DEREF(zv);

        if (name) {
            // Keyed entry: an expiry type with a numeric value
            const char* type;
            if (zend_string_equals_literal_ci(name, "EX")) {
                type = "EX";
            } else if (zend_string_equals_literal_ci(name, "PX")) {
                type = "PX";
            } else if (zend_string_equals_literal_ci(name, "EXAT")) {
                type = "EXAT";
            } else if (zend_string_equals_literal_ci(name, "PXAT")) {
                type = "PXAT";
            } else {
                return 0;
            }

            zend_long value;
            double    dval;
            if (Z_TYPE_P(zv) == IS_LONG) {
                value = Z_LVAL_P(zv);
            } else if (Z_TYPE_P(zv) == IS_DOUBLE) {
                // Whole numbers only, e.g. ['PX' => round($ms)]
                dval = Z_DVAL_P(zv);
                if (!zend_finite(dval) || dval != floor(dval) || !ZEND_DOUBLE_FITS_LONG(dval)) {
                    return 0;
                }
                value = (zend_long) dval;
            } else if (Z_TYPE_P(zv) != IS_STRING ||
                       is_numeric_string(Z_STRVAL_P(zv), Z_STRLEN_P(zv), &value, NULL, 0) !=
                           IS_LONG) {
                return 0;
            }

            if (value < 0 || hargs->expiry_type) {
                return 0;  // negative timeout, or a second expiry option
            }
            hargs->expiry_type = type;
            hargs->expiry      = (long long) value;
            continue;
        }

        // List entry: a flag
        if (Z_TYPE_P(zv) != IS_STRING) {
            return 0;
        }
        zend_string* flag = Z_STR_P(zv);

        if (zend_string_equals_literal_ci(flag, "KEEPTTL")) {
            if (hargs->expiry_type) {
                return 0;
            }
            hargs->expiry_type = "KEEPTTL";
        } else if (zend_string_equals_literal_ci(flag, "FNX") ||
                   zend_string_equals_literal_ci(flag, "FXX")) {
            if (hargs->hsetex_field_condition) {
                return 0;
            }
            hargs->hsetex_field_condition =
                zend_string_equals_literal_ci(flag, "FNX") ? "FNX" : "FXX";
        } else if (zend_string_equals_literal_ci(flag, "NX") ||
                   zend_string_equals_literal_ci(flag, "XX")) {
            if (hargs->hsetex_key_condition) {
                return 0;
            }
            hargs->hsetex_key_condition = zend_string_equals_literal_ci(flag, "NX") ? "NX" : "XX";
        } else {
            return 0;
        }
    }
    ZEND_HASH_FOREACH_END();

    return 1;
}

/*
 * hSetEx() has two calling forms:
 *
 *   PHPRedis form:  hSetEx($key, [$field => $value, ...], ['EX' => 60, 'FNX'])
 *   Legacy form:    hSetEx($key, $seconds, $mode, $field, $value, ...)
 *                   hPSetEx($key, $milliseconds, $mode, $field, $value, ...)
 *
 * The legacy form is deprecated: it emits E_DEPRECATED and gets no new options.
 * Argument 2 selects the form (an array means the PHPRedis form).
 *
 * TODO(#491): remove the legacy form. Delete the code marked TODO(#491) below
 * and narrow the stubs to hSetEx(string $key, array $fields, ?array $expiry = null).
 */

/* Send the HSETEX described by hargs. Shared by both calling forms. */
static int run_hsetex(valkey_glide_object* valkey_glide,
                      zval*                object,
                      h_command_args_t*    hargs,
                      zval*                return_value) {
    if (execute_h_simple_command(valkey_glide, HSetEx, hargs, NULL, H_RESPONSE_INT, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            ZVAL_COPY(return_value, object);
        }
        return 1;
    }
    return 0;
}

/* Copy src into dst with string values. Returns 0 if a conversion throws; dst
 * must be destroyed either way. */
static int hsetex_string_values(HashTable* src, zval* dst) {
    zend_string* name;
    zend_ulong   idx;
    zval*        value;

    array_init_size(dst, zend_hash_num_elements(src));
    ZEND_HASH_FOREACH_KEY_VAL(src, idx, name, value) {
        zval zv;
        ZVAL_STR(&zv, zval_get_string(value));
        if (EG(exception)) {
            zval_ptr_dtor(&zv);
            return 0;
        }
        if (name) {
            zend_hash_update(Z_ARRVAL_P(dst), name, &zv);
        } else {
            zend_hash_index_update(Z_ARRVAL_P(dst), idx, &zv);
        }
    }
    ZEND_HASH_FOREACH_END();
    return 1;
}

/* PHPRedis form: hSetEx(string $key, array $fields, ?array $expiry = null) */
static int execute_hsetex_phpredis(zval*             object,
                                   int               argc,
                                   zval*             return_value,
                                   zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key     = NULL;
    size_t               key_len = 0;
    zval*                z_fields;
    zval*                z_expiry = NULL;

    if (zend_parse_method_parameters(
            argc, object, "Osa|a!", &object, ce, &key, &key_len, &z_fields, &z_expiry) == FAILURE) {
        return 0;
    }

    if (zend_hash_num_elements(Z_ARRVAL_P(z_fields)) == 0) {
        php_error_docref(NULL, E_WARNING, "Must pass at least one field");
        return 0;
    }

    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    h_command_args_t hargs = {0};
    hargs.key              = key;
    hargs.key_len          = key_len;

    if (z_expiry && !parse_hsetex_expiry_options(Z_ARRVAL_P(z_expiry), &hargs)) {
        return 0;
    }

    // Convert before anything is sent or queued
    zval fields;
    if (!hsetex_string_values(Z_ARRVAL_P(z_fields), &fields)) {
        zval_ptr_dtor(&fields);
        return 0;
    }
    hargs.field_values = &fields;

    int ret = run_hsetex(valkey_glide, object, &hargs, return_value);
    zval_ptr_dtor(&fields);
    return ret;
}

// TODO(#491): remove with the legacy form
#define HSETEX_REPLACEMENT "hSetEx($key, [$field => $value, ...], ['EX' => $seconds])"

/*
 * Deprecated legacy form (hSetEx and hPSetEx), after argument parsing. $mode is
 * 'NX' or 'XX', sent as FNX/FXX. args holds num_args field/value zvals.
 * TODO(#491): remove with the legacy form.
 */
static int hsetex_legacy_send(zval*       object,
                              const char* key,
                              size_t      key_len,
                              zend_long   expiry,
                              const char* mode,
                              zval*       args,
                              int         num_args,
                              const char* expiry_type,
                              const char* replacement,
                              zval*       return_value) {
    php_error_docref(NULL,
                     E_DEPRECATED,
                     "The (key, %s, mode, field, value, ...) signature is deprecated. Use %s",
                     expiry_type ? "milliseconds" : "seconds",
                     replacement);
    if (EG(exception)) {
        return 0;  // the error handler threw
    }

    if (num_args < 2 || num_args % 2 != 0) {
        return 0;
    }

    const char* condition = NULL;
    if (mode) {
        if (strcasecmp(mode, "NX") == 0) {
            condition = "FNX";
        } else if (strcasecmp(mode, "XX") == 0) {
            condition = "FXX";
        } else {
            return 0;
        }
    }

    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    // Convert everything before sending; stop at the first failure
    zval fields;
    array_init_size(&fields, num_args / 2);
    for (int i = 0; i < num_args && !EG(exception); i += 2) {
        zend_string* name  = zval_get_string(&args[i]);
        zend_string* value = zval_get_string(&args[i + 1]);
        zval         zv;
        ZVAL_STR(&zv, value);
        zend_symtable_update(Z_ARRVAL(fields), name, &zv);
        zend_string_release(name);
    }
    if (EG(exception)) {
        zval_ptr_dtor(&fields);
        return 0;
    }

    h_command_args_t hargs       = {0};
    hargs.key                    = key;
    hargs.key_len                = key_len;
    hargs.field_values           = &fields;
    hargs.hsetex_field_condition = condition;
    if (expiry > 0) {  // a non-positive timeout sends no expiry
        hargs.expiry_type = expiry_type ? expiry_type : "EX";
        hargs.expiry      = (long long) expiry;
    }

    int ret = run_hsetex(valkey_glide, object, &hargs, return_value);
    zval_ptr_dtor(&fields);
    return ret;
}

/* Legacy form, positional arguments. TODO(#491): remove with the legacy form. */
static int execute_hsetex_legacy(zval*             object,
                                 int               argc,
                                 zval*             return_value,
                                 zend_class_entry* ce,
                                 const char*       expiry_type,
                                 const char*       replacement) {
    char*     key = NULL;
    size_t    key_len;
    zval*     args     = NULL;
    int       num_args = 0;
    zend_long expiry;
    char*     mode     = NULL;
    size_t    mode_len = 0;

    if (zend_parse_method_parameters(argc,
                                     object,
                                     "Osls!+",
                                     &object,
                                     ce,
                                     &key,
                                     &key_len,
                                     &expiry,
                                     &mode,
                                     &mode_len,
                                     &args,
                                     &num_args) == FAILURE) {
        return 0;
    }
    return hsetex_legacy_send(
        object, key, key_len, expiry, mode, args, num_args, expiry_type, replacement, return_value);
}

/*
 * Legacy form with the legacy names (seconds, mode, field, value) as named
 * arguments. Checks types in this frame so the caller's strict_types applies.
 * TODO(#491): remove with the legacy form.
 */
static int hsetex_named_legacy_call(zend_execute_data* call, zval* object, zval* return_value) {
    static const char* names[] = {"key", "seconds", "mode", "field", "value"};
    const char*        cls     = ZSTR_VAL(call->func->common.scope->name);
    uint32_t           argc    = ZEND_CALL_NUM_ARGS(call);
    zval               params[5];

    for (uint32_t i = 0; i < 5; i++) {
        ZVAL_UNDEF(&params[i]);
        if (i < argc) {
            ZVAL_COPY_VALUE(&params[i], ZEND_CALL_ARG(call, i + 1));
        }
    }

    zend_string* name;
    zval*        value;
    ZEND_HASH_FOREACH_STR_KEY_VAL(call->extra_named_params, name, value) {
        int slot = -1;
        for (int i = 1; i < 5; i++) {
            if (zend_string_equals_cstr(name, names[i], strlen(names[i]))) {
                slot = i;
                break;
            }
        }
        if (slot < 0) {
            zend_argument_count_error(
                "Internal function %s::hSetEx() does not accept named variadic arguments", cls);
            return 0;
        }
        if (Z_TYPE(params[slot]) != IS_UNDEF) {
            zend_throw_error(NULL, "Named parameter $%s overwrites previous argument", names[slot]);
            return 0;
        }
        ZVAL_COPY_VALUE(&params[slot], value);
    }
    ZEND_HASH_FOREACH_END();

    for (int i = 0; i < 5; i++) {
        if (Z_TYPE(params[i]) == IS_UNDEF) {
            zend_argument_count_error(
                "%s::hSetEx(): Argument #%d ($%s) not passed", cls, i + 1, names[i]);
            return 0;
        }
    }

    // Same checks as the positional "sls!", on copies (conversion is in place)
    zval         key_zv, seconds_zv, mode_zv;
    zend_string* key_str;
    zend_string* mode_str;
    zend_long    seconds;
    bool         is_null;
    int          ret = 0;

    ZVAL_COPY(&key_zv, &params[0]);
    ZVAL_COPY(&seconds_zv, &params[1]);
    ZVAL_COPY(&mode_zv, &params[2]);

    if (!zend_parse_arg_str(&key_zv, &key_str, false, 1)) {
        if (!EG(exception)) {
            zend_wrong_parameter_type_error(1, Z_EXPECTED_STRING, &key_zv);
        }
    } else if (!zend_parse_arg_long(&seconds_zv, &seconds, &is_null, false, 2)) {
        if (!EG(exception)) {
            zend_wrong_parameter_type_error(2, Z_EXPECTED_LONG, &seconds_zv);
        }
    } else if (!zend_parse_arg_str(&mode_zv, &mode_str, true, 3)) {
        if (!EG(exception)) {
            zend_wrong_parameter_type_error(3, Z_EXPECTED_STRING_OR_NULL, &mode_zv);
        }
    } else if (!EG(exception)) {
        ret = hsetex_legacy_send(object,
                                 ZSTR_VAL(key_str),
                                 ZSTR_LEN(key_str),
                                 seconds,
                                 mode_str ? ZSTR_VAL(mode_str) : NULL,
                                 &params[3],
                                 2,
                                 NULL,
                                 HSETEX_REPLACEMENT,
                                 return_value);
    }

    zval_ptr_dtor(&key_zv);
    zval_ptr_dtor(&seconds_zv);
    zval_ptr_dtor(&mode_zv);
    return ret;
}

/*
 * hSetEx entry point: picks the calling form from argument 2.
 * TODO(#491): when the legacy form is removed, this becomes
 * execute_hsetex_phpredis(); PHP itself then rejects unknown named arguments.
 */
int execute_hsetex_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    zval*              second = NULL;
    zend_execute_data* call   = EG(current_execute_data);

    if (ZEND_CALL_INFO(call) & ZEND_CALL_HAS_EXTRA_NAMED_PARAMS) {
        // PHPRedis form: no extra named arguments are allowed
        if (argc >= 2) {
            second = ZEND_CALL_ARG(call, 2);
            ZVAL_DEREF(second);
            if (Z_TYPE_P(second) == IS_ARRAY) {
                zend_string* name;
                ZEND_HASH_FOREACH_STR_KEY(call->extra_named_params, name) {
                    zend_throw_error(NULL, "Unknown named parameter $%s", ZSTR_VAL(name));
                    return 0;
                }
                ZEND_HASH_FOREACH_END();
            }
        }
        return hsetex_named_legacy_call(call, object, return_value);
    }

    if (argc >= 2) {
        second = ZEND_CALL_ARG(call, 2);
        ZVAL_DEREF(second);
        if (Z_TYPE_P(second) == IS_ARRAY) {
            return execute_hsetex_phpredis(object, argc, return_value, ce);
        }
    }
    return execute_hsetex_legacy(object, argc, return_value, ce, NULL, HSETEX_REPLACEMENT);
}

/* hPSetEx: deprecated legacy form only. TODO(#491): remove hPSetEx. */
int execute_hpsetex_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    return execute_hsetex_legacy(object,
                                 argc,
                                 return_value,
                                 ce,
                                 "PX",
                                 "hSetEx($key, [$field => $value, ...], ['PX' => $milliseconds])");
}

// hExpire NX/XX variants - reuse existing hExpire infrastructure with conditions
int execute_hexpirenx_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    return execute_hexpire_with_condition(object, argc, return_value, ce, NULL, "NX");
}

int execute_hexpirexx_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    return execute_hexpire_with_condition(object, argc, return_value, ce, NULL, "XX");
}

int execute_hpexpirenx_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    return execute_hexpire_with_condition(object, argc, return_value, ce, "PX", "NX");
}

int execute_hpexpirexx_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    return execute_hexpire_with_condition(object, argc, return_value, ce, "PX", "XX");
}

int execute_hexpireatnx_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    return execute_hexpire_with_condition(object, argc, return_value, ce, "EXAT", "NX");
}

int execute_hexpireatxx_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    return execute_hexpire_with_condition(object, argc, return_value, ce, "EXAT", "XX");
}

int execute_hpexpireatnx_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    return execute_hexpire_with_condition(object, argc, return_value, ce, "PXAT", "NX");
}

int execute_hpexpireatxx_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    return execute_hexpire_with_condition(object, argc, return_value, ce, "PXAT", "XX");
}

int execute_hexpire_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    zend_long            seconds;
    char*                mode = NULL;
    size_t               mode_len;
    char*                field = NULL;
    size_t               field_len;
    zval*                other_fields       = NULL;
    int                  other_fields_count = 0;

    /* Parse parameters: key, seconds, mode, field, other_fields... */
    if (zend_parse_method_parameters(argc,
                                     object,
                                     "Osls!s*",
                                     &object,
                                     ce,
                                     &key,
                                     &key_len,
                                     &seconds,
                                     &mode,
                                     &mode_len,
                                     &field,
                                     &field_len,
                                     &other_fields,
                                     &other_fields_count) == FAILURE) {
        return 0;
    }

    /* If mode is provided, use the condition-based execution */
    if (mode) {
        return execute_hexpire_with_condition(object, argc, return_value, ce, NULL, mode);
    }

    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    h_command_args_t args = {0};
    args.key              = key;
    args.key_len          = key_len;
    args.expiry           = (long long) seconds;

    /* Build field array: first field + other fields */
    int   total_fields = 1 + other_fields_count;
    zval* all_fields   = emalloc(total_fields * sizeof(zval));

    /* Add first field */
    ZVAL_STRINGL(&all_fields[0], field, field_len);

    /* Add other fields */
    for (int i = 0; i < other_fields_count; i++) {
        ZVAL_COPY(&all_fields[i + 1], &other_fields[i]);
    }

    args.field_values = all_fields;
    args.fv_count     = total_fields;

    if (execute_h_simple_command(
            valkey_glide, HExpire, &args, NULL, H_RESPONSE_ARRAY, return_value)) {
        /* Cleanup allocated field array */
        for (int i = 0; i < total_fields; i++) {
            zval_ptr_dtor_nogc(&all_fields[i]);
        }
        efree(all_fields);

        if (valkey_glide->is_in_batch_mode) {
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 1;
    }

    /* Cleanup on failure */
    for (int i = 0; i < total_fields; i++) {
        zval_ptr_dtor_nogc(&all_fields[i]);
    }
    efree(all_fields);
    return 0;
}

int execute_hpexpire_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    zend_long            milliseconds;
    char*                mode = NULL;
    size_t               mode_len;
    char*                field = NULL;
    size_t               field_len;
    zval*                other_fields       = NULL;
    int                  other_fields_count = 0;

    /* Parse parameters: key, milliseconds, mode, field, other_fields... */
    if (zend_parse_method_parameters(argc,
                                     object,
                                     "Osls!s*",
                                     &object,
                                     ce,
                                     &key,
                                     &key_len,
                                     &milliseconds,
                                     &mode,
                                     &mode_len,
                                     &field,
                                     &field_len,
                                     &other_fields,
                                     &other_fields_count) == FAILURE) {
        return 0;
    }

    /* If mode is provided, use the condition-based execution */
    if (mode) {
        return execute_hexpire_with_condition(object, argc, return_value, ce, "PX", mode);
    }

    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    h_command_args_t args = {0};
    args.key              = key;
    args.key_len          = key_len;
    args.expiry           = (long long) milliseconds;

    /* Build field array: first field + other fields */
    int   total_fields = 1 + other_fields_count;
    zval* all_fields   = emalloc(total_fields * sizeof(zval));

    /* Add first field */
    ZVAL_STRINGL(&all_fields[0], field, field_len);

    /* Add other fields */
    for (int i = 0; i < other_fields_count; i++) {
        ZVAL_COPY(&all_fields[i + 1], &other_fields[i]);
    }

    args.field_values = all_fields;
    args.fv_count     = total_fields;

    if (execute_h_simple_command(
            valkey_glide, HPExpire, &args, NULL, H_RESPONSE_ARRAY, return_value)) {
        /* Cleanup allocated field array */
        for (int i = 0; i < total_fields; i++) {
            zval_ptr_dtor_nogc(&all_fields[i]);
        }
        efree(all_fields);

        if (valkey_glide->is_in_batch_mode) {
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 1;
    }

    /* Cleanup on failure */
    for (int i = 0; i < total_fields; i++) {
        zval_ptr_dtor_nogc(&all_fields[i]);
    }
    efree(all_fields);
    return 0;
}

int execute_hexpireat_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    zend_long            timestamp;
    char*                mode = NULL;
    size_t               mode_len;
    char*                field = NULL;
    size_t               field_len;
    zval*                other_fields       = NULL;
    int                  other_fields_count = 0;

    if (zend_parse_method_parameters(argc,
                                     object,
                                     "Osls!s*",
                                     &object,
                                     ce,
                                     &key,
                                     &key_len,
                                     &timestamp,
                                     &mode,
                                     &mode_len,
                                     &field,
                                     &field_len,
                                     &other_fields,
                                     &other_fields_count) == FAILURE) {
        return 0;
    }

    /* If mode is provided, use the condition-based execution */
    if (mode) {
        return execute_hexpire_with_condition(object, argc, return_value, ce, "EXAT", mode);
    }

    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    h_command_args_t args = {0};
    args.key              = key;
    args.key_len          = key_len;
    args.expiry           = (long long) timestamp;

    /* Build field array: first field + other fields */
    int   total_fields = 1 + other_fields_count;
    zval* all_fields   = emalloc(total_fields * sizeof(zval));

    /* Add first field */
    ZVAL_STRINGL(&all_fields[0], field, field_len);

    /* Add other fields */
    for (int i = 0; i < other_fields_count; i++) {
        ZVAL_COPY(&all_fields[i + 1], &other_fields[i]);
    }

    args.field_values = all_fields;
    args.fv_count     = total_fields;

    if (execute_h_simple_command(
            valkey_glide, HExpireAt, &args, NULL, H_RESPONSE_ARRAY, return_value)) {
        /* Cleanup allocated field array */
        for (int i = 0; i < total_fields; i++) {
            zval_ptr_dtor_nogc(&all_fields[i]);
        }
        efree(all_fields);

        if (valkey_glide->is_in_batch_mode) {
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 1;
    }

    /* Cleanup on failure */
    for (int i = 0; i < total_fields; i++) {
        zval_ptr_dtor_nogc(&all_fields[i]);
    }
    efree(all_fields);
    return 0;
}

int execute_hpexpireat_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    zend_long            timestamp;
    char*                mode = NULL;
    size_t               mode_len;
    char*                field = NULL;
    size_t               field_len;
    zval*                other_fields       = NULL;
    int                  other_fields_count = 0;

    if (zend_parse_method_parameters(argc,
                                     object,
                                     "Osls!s*",
                                     &object,
                                     ce,
                                     &key,
                                     &key_len,
                                     &timestamp,
                                     &mode,
                                     &mode_len,
                                     &field,
                                     &field_len,
                                     &other_fields,
                                     &other_fields_count) == FAILURE) {
        return 0;
    }

    /* If mode is provided, use the condition-based execution */
    if (mode) {
        return execute_hexpire_with_condition(object, argc, return_value, ce, "PXAT", mode);
    }

    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    h_command_args_t args = {0};
    args.key              = key;
    args.key_len          = key_len;
    args.expiry           = (long long) timestamp;

    /* Build field array: first field + other fields */
    int   total_fields = 1 + other_fields_count;
    zval* all_fields   = emalloc(total_fields * sizeof(zval));

    /* Add first field */
    ZVAL_STRINGL(&all_fields[0], field, field_len);

    /* Add other fields */
    for (int i = 0; i < other_fields_count; i++) {
        ZVAL_COPY(&all_fields[i + 1], &other_fields[i]);
    }

    args.field_values = all_fields;
    args.fv_count     = total_fields;

    if (execute_h_simple_command(
            valkey_glide, HPExpireAt, &args, NULL, H_RESPONSE_ARRAY, return_value)) {
        /* Cleanup allocated field array */
        for (int i = 0; i < total_fields; i++) {
            zval_ptr_dtor_nogc(&all_fields[i]);
        }
        efree(all_fields);

        if (valkey_glide->is_in_batch_mode) {
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 1;
    }

    /* Cleanup on failure */
    for (int i = 0; i < total_fields; i++) {
        zval_ptr_dtor_nogc(&all_fields[i]);
    }
    efree(all_fields);
    return 0;
}

int execute_httl_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    char*                field = NULL;
    size_t               field_len;
    zval*                other_fields       = NULL;
    int                  other_fields_count = 0;

    if (zend_parse_method_parameters(argc,
                                     object,
                                     "Oss*",
                                     &object,
                                     ce,
                                     &key,
                                     &key_len,
                                     &field,
                                     &field_len,
                                     &other_fields,
                                     &other_fields_count) == FAILURE) {
        return 0;
    }

    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    h_command_args_t args = {0};
    args.key              = key;
    args.key_len          = key_len;

    /* Build field array: first field + other fields */
    int   total_fields = 1 + other_fields_count;
    zval* all_fields   = emalloc(total_fields * sizeof(zval));

    /* Add first field */
    ZVAL_STRINGL(&all_fields[0], field, field_len);

    /* Add other fields */
    for (int i = 0; i < other_fields_count; i++) {
        ZVAL_COPY(&all_fields[i + 1], &other_fields[i]);
    }

    args.field_values = all_fields;
    args.fv_count     = total_fields;

    if (execute_h_simple_command(valkey_glide, HTtl, &args, NULL, H_RESPONSE_ARRAY, return_value)) {
        /* Cleanup allocated field array */
        for (int i = 0; i < total_fields; i++) {
            zval_ptr_dtor_nogc(&all_fields[i]);
        }
        efree(all_fields);

        if (valkey_glide->is_in_batch_mode) {
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 1;
    }

    /* Cleanup on failure */
    for (int i = 0; i < total_fields; i++) {
        zval_ptr_dtor_nogc(&all_fields[i]);
    }
    efree(all_fields);
    return 0;
}

int execute_hpttl_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    char*                field = NULL;
    size_t               field_len;
    zval*                other_fields       = NULL;
    int                  other_fields_count = 0;

    if (zend_parse_method_parameters(argc,
                                     object,
                                     "Oss*",
                                     &object,
                                     ce,
                                     &key,
                                     &key_len,
                                     &field,
                                     &field_len,
                                     &other_fields,
                                     &other_fields_count) == FAILURE) {
        return 0;
    }

    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    h_command_args_t args = {0};
    args.key              = key;
    args.key_len          = key_len;

    /* Build field array: first field + other fields */
    int   total_fields = 1 + other_fields_count;
    zval* all_fields   = emalloc(total_fields * sizeof(zval));

    /* Add first field */
    ZVAL_STRINGL(&all_fields[0], field, field_len);

    /* Add other fields */
    for (int i = 0; i < other_fields_count; i++) {
        ZVAL_COPY(&all_fields[i + 1], &other_fields[i]);
    }

    args.field_values = all_fields;
    args.fv_count     = total_fields;

    if (execute_h_simple_command(
            valkey_glide, HPTtl, &args, NULL, H_RESPONSE_ARRAY, return_value)) {
        /* Cleanup allocated field array */
        for (int i = 0; i < total_fields; i++) {
            zval_ptr_dtor_nogc(&all_fields[i]);
        }
        efree(all_fields);

        if (valkey_glide->is_in_batch_mode) {
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 1;
    }

    /* Cleanup on failure */
    for (int i = 0; i < total_fields; i++) {
        zval_ptr_dtor_nogc(&all_fields[i]);
    }
    efree(all_fields);
    return 0;
}

int execute_hexpiretime_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    char*                field = NULL;
    size_t               field_len;
    zval*                other_fields       = NULL;
    int                  other_fields_count = 0;

    if (zend_parse_method_parameters(argc,
                                     object,
                                     "Oss*",
                                     &object,
                                     ce,
                                     &key,
                                     &key_len,
                                     &field,
                                     &field_len,
                                     &other_fields,
                                     &other_fields_count) == FAILURE) {
        return 0;
    }

    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    h_command_args_t args = {0};
    args.key              = key;
    args.key_len          = key_len;

    /* Build field array: first field + other fields */
    int   total_fields = 1 + other_fields_count;
    zval* all_fields   = emalloc(total_fields * sizeof(zval));

    /* Add first field */
    ZVAL_STRINGL(&all_fields[0], field, field_len);

    /* Add other fields */
    for (int i = 0; i < other_fields_count; i++) {
        ZVAL_COPY(&all_fields[i + 1], &other_fields[i]);
    }

    args.field_values = all_fields;
    args.fv_count     = total_fields;

    if (execute_h_simple_command(
            valkey_glide, HExpireTime, &args, NULL, H_RESPONSE_ARRAY, return_value)) {
        /* Cleanup allocated field array */
        for (int i = 0; i < total_fields; i++) {
            zval_ptr_dtor_nogc(&all_fields[i]);
        }
        efree(all_fields);

        if (valkey_glide->is_in_batch_mode) {
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 1;
    }

    /* Cleanup on failure */
    for (int i = 0; i < total_fields; i++) {
        zval_ptr_dtor_nogc(&all_fields[i]);
    }
    efree(all_fields);
    return 0;
}

int execute_hpexpiretime_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    char*                field = NULL;
    size_t               field_len;
    zval*                other_fields       = NULL;
    int                  other_fields_count = 0;

    if (zend_parse_method_parameters(argc,
                                     object,
                                     "Oss*",
                                     &object,
                                     ce,
                                     &key,
                                     &key_len,
                                     &field,
                                     &field_len,
                                     &other_fields,
                                     &other_fields_count) == FAILURE) {
        return 0;
    }

    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    h_command_args_t args = {0};
    args.key              = key;
    args.key_len          = key_len;

    /* Build field array: first field + other fields */
    int   total_fields = 1 + other_fields_count;
    zval* all_fields   = emalloc(total_fields * sizeof(zval));

    /* Add first field */
    ZVAL_STRINGL(&all_fields[0], field, field_len);

    /* Add other fields */
    for (int i = 0; i < other_fields_count; i++) {
        ZVAL_COPY(&all_fields[i + 1], &other_fields[i]);
    }

    args.field_values = all_fields;
    args.fv_count     = total_fields;

    if (execute_h_simple_command(
            valkey_glide, HPExpireTime, &args, NULL, H_RESPONSE_ARRAY, return_value)) {
        if (valkey_glide->is_in_batch_mode) {
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 1;
    }
    return 0;
}

int execute_hpersist_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    char*                field = NULL;
    size_t               field_len;
    zval*                other_fields       = NULL;
    int                  other_fields_count = 0;

    if (zend_parse_method_parameters(argc,
                                     object,
                                     "Oss*",
                                     &object,
                                     ce,
                                     &key,
                                     &key_len,
                                     &field,
                                     &field_len,
                                     &other_fields,
                                     &other_fields_count) == FAILURE) {
        return 0;
    }

    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    h_command_args_t args = {0};
    args.glide_client     = valkey_glide->glide_client;
    args.key              = key;
    args.key_len          = key_len;

    /* Build field array: first field + other fields */
    int   total_fields = 1 + other_fields_count;
    zval* all_fields   = emalloc(total_fields * sizeof(zval));

    /* Add first field */
    ZVAL_STRINGL(&all_fields[0], field, field_len);

    /* Add other fields */
    for (int i = 0; i < other_fields_count; i++) {
        ZVAL_COPY(&all_fields[i + 1], &other_fields[i]);
    }

    args.field_values = all_fields;
    args.fv_count     = total_fields;

    if (execute_h_simple_command(
            valkey_glide, HPersist, &args, NULL, H_RESPONSE_ARRAY, return_value)) {
        /* Cleanup allocated field array */
        for (int i = 0; i < total_fields; i++) {
            zval_ptr_dtor_nogc(&all_fields[i]);
        }
        efree(all_fields);

        if (valkey_glide->is_in_batch_mode) {
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 1;
    }

    /* Cleanup on failure */
    for (int i = 0; i < total_fields; i++) {
        zval_ptr_dtor_nogc(&all_fields[i]);
    }
    efree(all_fields);
    return 0;
}

int execute_hgetex_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    zval*                fields;
    zval*                options = NULL;

    if (zend_parse_method_parameters(
            argc, object, "Osa|a", &object, ce, &key, &key_len, &fields, &options) == FAILURE) {
        return 0;
    }

    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Heap-allocate the args and fields: in a batch they are read at exec(), after this
     * function returns. Ownership passes to process_h_getex_result, which frees them. */
    h_command_args_t* args = ecalloc(1, sizeof(h_command_args_t));
    args->glide_client     = valkey_glide->glide_client;
    args->key              = key;
    args->key_len          = key_len;

    // Extract fields from the array parameter
    int   field_count = zend_array_count(Z_ARRVAL_P(fields));
    zval* field_array = safe_emalloc(field_count, sizeof(zval), 0);

    // Copy fields from the PHP array to our zval array
    HashTable* fields_ht = Z_ARRVAL_P(fields);
    zval*      field_val;
    int        i = 0;
    ZEND_HASH_FOREACH_VAL(fields_ht, field_val) {
        ZVAL_COPY(&field_array[i], field_val);
        i++;
    }
    ZEND_HASH_FOREACH_END();

    args->fields      = field_array;
    args->field_count = field_count;

    // Parse options array if provided. Option names are matched case-insensitively;
    // expiry values stay 64-bit (PXAT is in milliseconds). A PERSIST key enables PERSIST
    // whatever its value, as before (getEx() reads its value).
    if (options && Z_TYPE_P(options) == IS_ARRAY) {
        HashTable*   opts_ht = Z_ARRVAL_P(options);
        zend_string* opt_key;
        zval*        opt_val;
        zval*        z_ex      = NULL;
        zval*        z_px      = NULL;
        zval*        z_exat    = NULL;
        zval*        z_pxat    = NULL;
        bool         z_persist = false;

        ZEND_HASH_FOREACH_STR_KEY_VAL(opts_ht, opt_key, opt_val) {
            if (opt_key == NULL) {
                continue;
            }
            if (zend_string_equals_literal_ci(opt_key, "EX")) {
                z_ex = opt_val;
            } else if (zend_string_equals_literal_ci(opt_key, "PX")) {
                z_px = opt_val;
            } else if (zend_string_equals_literal_ci(opt_key, "EXAT")) {
                z_exat = opt_val;
            } else if (zend_string_equals_literal_ci(opt_key, "PXAT")) {
                z_pxat = opt_val;
            } else if (zend_string_equals_literal_ci(opt_key, "PERSIST")) {
                z_persist = true;
            }
        }
        ZEND_HASH_FOREACH_END();

        // Check for EX (seconds)
        if (z_ex != NULL) {
            args->expiry      = (long long) zval_get_long(z_ex);
            args->expiry_type = "EX";
        }
        // Check for PX (milliseconds)
        else if (z_px != NULL) {
            args->expiry      = (long long) zval_get_long(z_px);
            args->expiry_type = "PX";
        }
        // Check for EXAT (unix timestamp)
        else if (z_exat != NULL) {
            args->expiry      = (long long) zval_get_long(z_exat);
            args->expiry_type = "EXAT";
        }
        // Check for PXAT (unix timestamp in milliseconds)
        else if (z_pxat != NULL) {
            args->expiry      = (long long) zval_get_long(z_pxat);
            args->expiry_type = "PXAT";
        }
        // Check for PERSIST
        else if (z_persist) {
            args->expiry_type = "PERSIST";
        }
    }

    int result = execute_h_generic_command(
        valkey_glide, HGetEx, args, args, process_h_getex_result, return_value);

    if (result) {
        if (valkey_glide->is_in_batch_mode) {
            valkey_glide_batch_own_result(valkey_glide, args, free_h_fields_args);
            ZVAL_COPY(return_value, object);
            return 1;
        }
        return 1;
    }
    return 0;
}

/**
 * Execute HGETDEL command with unified signature
 * HGETDEL key FIELDS numfields field [field ...]
 * Returns an associative array mapping each requested field to its value, with
 * false for fields that did not exist (matching hMget/hGetEx and phpredis).
 */
int execute_hgetdel_command(zval* object, int argc, zval* return_value, zend_class_entry* ce) {
    valkey_glide_object* valkey_glide;
    char*                key = NULL;
    size_t               key_len;
    zval*                fields = NULL;

    if (zend_parse_method_parameters(argc, object, "Osa", &object, ce, &key, &key_len, &fields) ==
        FAILURE) {
        return 0;
    }

    valkey_glide = VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, object);
    if (!valkey_glide || !valkey_glide->glide_client) {
        return 0;
    }

    /* Extract fields from the array parameter */
    int field_count = zend_array_count(Z_ARRVAL_P(fields));
    if (field_count == 0) {
        return 0;
    }

    /* Heap-allocate the field array; ownership passes to process_h_mget_result,
     * which frees each field zval and the array itself. */
    zval* field_array = ecalloc(field_count, sizeof(zval));

    /* Normalize every field to its string form once, up front, and store the
     * normalized string back into field_array. This guarantees the request
     * builder (populate_field_args) and the returned field => value map use the
     * exact same bytes. Without this, a non-string field such as false would be
     * sent as "" by the request builder but mapped under key "0" by the result
     * processor.
     *
     * The result is an associative field => value map, so a repeated field name
     * would collapse to a single key. Rather than reject duplicates, deduplicate
     * the normalized field list and send only the unique names (matching PHPRedis,
     * which dedups its field list and still executes). The command still runs and
     * the field is returned/deleted once. */
    HashTable seen;
    zend_hash_init(&seen, field_count, NULL, NULL, 0);

    HashTable* fields_ht = Z_ARRVAL_P(fields);
    zval*      field_val;
    int        i              = 0;
    int        convert_failed = 0;
    ZEND_HASH_FOREACH_VAL(fields_ht, field_val) {
        /* Canonicalize to a string zval so all consumers agree on the name.
         * Use the try-variant so a throwing object __toString() is detected
         * instead of silently yielding "" and dispatching against the wrong
         * (empty-named) field while the caller receives an exception. */
        zend_string* fkey = zval_try_get_string(field_val);
        if (!fkey) {
            convert_failed = 1;
            break;
        }

        /* Skip fields already seen (dedup) so each unique field is sent once. */
        if (zend_hash_exists(&seen, fkey)) {
            zend_string_release(fkey);
            continue;
        }
        zend_hash_add_empty_element(&seen, fkey);
        ZVAL_STR(&field_array[i], fkey);
        i++;
    }
    ZEND_HASH_FOREACH_END();

    zend_hash_destroy(&seen);

    if (convert_failed) {
        /* Release the fields copied so far and abort before sending. On
         * conversion failure a PHP exception is already pending for the caller. */
        for (int j = 0; j < i; j++) {
            zval_ptr_dtor(&field_array[j]);
        }
        efree(field_array);
        return 0;
    }

    /* Execute HGETDEL through the generic framework, reusing the HMGET result
     * processor so the return shape is an associative field => value map (false
     * for missing fields), consistent with hMget/hGetEx and phpredis. The
     * HGetDel case in execute_h_generic_command builds the correct
     * "key FIELDS numfields field..." wire form via prepare_h_getdel_args. */
    h_command_args_t* args = ecalloc(1, sizeof(h_command_args_t));
    args->glide_client     = valkey_glide->glide_client;
    args->key              = key;
    args->key_len          = key_len;
    args->fields           = field_array;
    args->field_count      = i;

    int result = execute_h_generic_command(
        valkey_glide, HGetDel, args, args, process_h_mget_result, return_value);

    /* Handle batch mode */
    if (result && valkey_glide->is_in_batch_mode) {
        valkey_glide_batch_own_result(valkey_glide, args, free_h_fields_args);
        /* In batch mode, return $this for method chaining */
        ZVAL_COPY(return_value, object);
    }

    return result;
}
