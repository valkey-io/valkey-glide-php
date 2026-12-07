/*
  +----------------------------------------------------------------------+
  | ValkeyGlide ClusterScanCursor Implementation                         |
  +----------------------------------------------------------------------+
  | Copyright (c) 2023-2025 The PHP Group                                |
  +----------------------------------------------------------------------+
  | This source file is subject to version 3.01 of the PHP license,      |
  | that is bundled with this package in the file LICENSE, and is        |
  | available through the world-wide-web at the following url:           |
  | http://www.php.net/license/3_01.txt                                  |
  +----------------------------------------------------------------------+
*/

#include "cluster_scan_cursor.h"

#include <zend_exceptions.h>

#include <ext/standard/info.h>

#include "cluster_scan_cursor_arginfo.h"

/* Global variables */
zend_class_entry*    cluster_scan_cursor_ce;
zend_object_handlers cluster_scan_cursor_object_handlers;

/* Constants */
static const char* FINISHED_SCAN_CURSOR = "finished";

/* Number of cursor fields (cursor_id or next_cursor_id of any ClusterScanCursor) holding each
 * scan state id. The core keeps scan state in a process-wide table, so it is removed once no
 * field holds its id. This keeps the state of a failed page for a retry cursor built from
 * getNextCursor(), and removes it when the scan is abandoned. Persistent memory, as objects can
 * be freed after the extension's request shutdown. */
ZEND_TLS HashTable* scan_state_refs = NULL;

/* The core stores no state for the start ("0" or "") or the end of a scan */
static bool is_scan_state_id(const char* id) {
    return id && *id && strcmp(id, "0") != 0 && strcmp(id, FINISHED_SCAN_CURSOR) != 0;
}

void cluster_scan_cursor_set_id(char** field, const char* id) {
    char* new_id = id ? estrdup(id) : NULL;

    if (is_scan_state_id(new_id)) {
        if (!scan_state_refs) {
            scan_state_refs = pemalloc(sizeof(HashTable), 1);
            zend_hash_init(scan_state_refs, 8, NULL, NULL, 1);
        }
        zval* refs = zend_hash_str_find(scan_state_refs, new_id, strlen(new_id));
        if (refs) {
            Z_LVAL_P(refs)++;
        } else {
            zval one;
            ZVAL_LONG(&one, 1);
            zend_hash_str_add_new(scan_state_refs, new_id, strlen(new_id), &one);
        }
    }
    /* Every state id in a field was counted when it was set, so its entry exists */
    if (is_scan_state_id(*field)) {
        zval* refs = zend_hash_str_find(scan_state_refs, *field, strlen(*field));
        if (--Z_LVAL_P(refs) == 0) {
            zend_hash_str_del(scan_state_refs, *field, strlen(*field));
            remove_cluster_scan_cursor(*field);
            if (zend_hash_num_elements(scan_state_refs) == 0) {
                zend_hash_destroy(scan_state_refs);
                pefree(scan_state_refs, 1);
                scan_state_refs = NULL;
            }
        }
    }
    if (*field) {
        efree(*field);
    }
    *field = new_id;
}

/* Object creation and destruction */
zend_object* create_cluster_scan_cursor_object(zend_class_entry* ce) {
    cluster_scan_cursor_object* cursor_obj =
        ecalloc(1, sizeof(cluster_scan_cursor_object) + zend_object_properties_size(ce));

    zend_object_std_init(&cursor_obj->std, ce);
    object_properties_init(&cursor_obj->std, ce);

    cursor_obj->cursor_id = NULL;

    memcpy(&cluster_scan_cursor_object_handlers,
           zend_get_std_object_handlers(),
           sizeof(cluster_scan_cursor_object_handlers));
    cluster_scan_cursor_object_handlers.offset   = offsetof(cluster_scan_cursor_object, std);
    cluster_scan_cursor_object_handlers.free_obj = free_cluster_scan_cursor_object;
    cursor_obj->std.handlers                     = &cluster_scan_cursor_object_handlers;

    return &cursor_obj->std;
}

void free_cluster_scan_cursor_object(zend_object* object) {
    cluster_scan_cursor_object* cursor_obj = CLUSTER_SCAN_CURSOR_GET_OBJECT(object);


    cluster_scan_cursor_set_id(&cursor_obj->cursor_id, NULL);
    cluster_scan_cursor_set_id(&cursor_obj->next_cursor_id, NULL);

    /* Clean up the standard object */
    zend_object_std_dtor(&cursor_obj->std);
}

/* Class methods implementation */

/**
 * Constructor: new ClusterScanCursor($cursorId = "0")
 */
PHP_METHOD(ClusterScanCursor, __construct) {
    char*                       cursor_id     = NULL;
    size_t                      cursor_id_len = 0;
    cluster_scan_cursor_object* cursor_obj;

    /* Parse optional cursor ID parameter - allow NULL */
    ZEND_PARSE_PARAMETERS_START(0, 1)
    Z_PARAM_OPTIONAL
    Z_PARAM_STRING_OR_NULL(cursor_id, cursor_id_len)
    ZEND_PARSE_PARAMETERS_END();

    cursor_obj = CLUSTER_SCAN_CURSOR_ZVAL_GET_OBJECT(getThis());

    /* Default to "0", a new scan. "" (a failed first page's next cursor) also starts a new scan,
     * but does not count as finished. */
    cluster_scan_cursor_set_id(&cursor_obj->cursor_id, cursor_id ? cursor_id : "0");
    cluster_scan_cursor_set_id(&cursor_obj->next_cursor_id, NULL);
}

/**
 * Destructor
 */
PHP_METHOD(ClusterScanCursor, __destruct) {
    /* Cleanup is handled in free_cluster_scan_cursor_object */
}

/**
 * getCursor(): Returns the cursor ID string
 */
PHP_METHOD(ClusterScanCursor, getCursor) {
    cluster_scan_cursor_object* cursor_obj;

    if (zend_parse_parameters_none() == FAILURE) {
        RETURN_FALSE;
    }

    cursor_obj = CLUSTER_SCAN_CURSOR_ZVAL_GET_OBJECT(getThis());

    if (cursor_obj->cursor_id) {
        RETURN_STRING(cursor_obj->cursor_id);
    }

    RETURN_STRING("0");
}

PHP_METHOD(ClusterScanCursor, getNextCursor) {
    cluster_scan_cursor_object* cursor_obj;

    if (zend_parse_parameters_none() == FAILURE) {
        RETURN_FALSE;
    }

    cursor_obj = CLUSTER_SCAN_CURSOR_ZVAL_GET_OBJECT(getThis());

    if (cursor_obj->next_cursor_id) {
        RETURN_STRING(cursor_obj->next_cursor_id);
    }

    RETURN_STRING("0");
}
/**
 * isFinished(): Checks if cursor equals "finished" or "0"
 */
PHP_METHOD(ClusterScanCursor, isFinished) {
    cluster_scan_cursor_object* cursor_obj;

    if (zend_parse_parameters_none() == FAILURE) {
        RETURN_FALSE;
    }

    cursor_obj = CLUSTER_SCAN_CURSOR_ZVAL_GET_OBJECT(getThis());

    if (cursor_obj->cursor_id && (strcmp(cursor_obj->cursor_id, FINISHED_SCAN_CURSOR) == 0 ||
                                  strcmp(cursor_obj->cursor_id, "0") == 0)) {
        RETURN_TRUE;
    }

    RETURN_FALSE;
}

/* Class registration function using generated arginfo */
void register_cluster_scan_cursor_class(void) {
    /* Use the generated registration function */
    cluster_scan_cursor_ce                = register_class_ClusterScanCursor();
    cluster_scan_cursor_ce->create_object = create_cluster_scan_cursor_object;
}

/* Getter function for the class entry */
zend_class_entry* get_cluster_scan_cursor_ce(void) {
    return cluster_scan_cursor_ce;
}
