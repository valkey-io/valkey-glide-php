/*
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

#include "valkey_glide_persistent.h"

#include <strings.h>
#include <unistd.h>

#include "ext/hash/php_hash.h"
#include "ext/hash/php_hash_sha.h"
#include "ext/standard/md5.h"
#include "logger.h"
#include "valkey_glide_commands_common.h"
#include "valkey_glide_prefix.h"
#include "zend_smart_str.h"

#define VALKEY_GLIDE_PERSISTENT_RESOURCE_NAME "Valkey GLIDE persistent client"

struct valkey_glide_persistent_client {
    const void*   client;      /* GLIDE client handle */
    pid_t         pid;         /* process that created the client */
    zend_long     database_id; /* configured database, restored after select() */
    zend_ulong    last_used;   /* persistent_client_clock when last attached or released */
    bool          in_use;      /* attached to an object */
    bool          listed;      /* still in EG(persistent_list) */
    char*         cache_id;    /* client-side cache ID (persistent memory), NULL without a cache */
    size_t        cache_id_len;
    unsigned char identity[32]; /* hash of the connection request without the cache ID */
    bool          cache_shared; /* its cache was used with another configuration: not kept */
};

static int le_valkey_glide_persistent;

/* Kept clients in this process (EG(persistent_list) is per thread under ZTS).
 * A forked child inherits it along with the entries it counts, which stay in
 * the list until they are replaced or evicted (first), so it stays accurate. */
ZEND_TLS zend_long persistent_client_count = 0;
/* Orders entries by last use, to find the least recently used one. Only
 * compared between entries of this process: inherited ones count as oldest. */
ZEND_TLS zend_ulong persistent_client_clock = 0;

/* Monotonic counters reported by getStatistics(), per process like
 * persistent_client_count (a forked child starts from its parent's values). */
typedef struct {
    zend_long created;           /* new client kept */
    zend_long reused;            /* kept client attached to a new object */
    zend_long busy;              /* kept client busy: an unkept client was used instead */
    zend_long not_kept;          /* limit reached and every kept client in use */
    zend_long evicted;           /* least recently used idle client closed at the limit */
    zend_long closed;            /* kept client closed by close() */
    zend_long discarded_state;   /* closed: the request changed connection state */
    zend_long discarded_restore; /* closed: UNWATCH or restoring the database failed */
    zend_long discarded_fork;    /* dropped: inherited through fork() (replaced or evicted) */
} valkey_glide_persistent_stats_t;

ZEND_TLS valkey_glide_persistent_stats_t persistent_stats = {0};

/* Client-side cache IDs used by clients created or reused in this request, persistent or not.
 * glide-core keeps one cache per ID per process (redis-rs/redis/src/cache/mod.rs) while any
 * client holds it, keyed by key name only, whatever the client's database, user or server. So
 * when one ID is used with two configurations (one ClientSideCache instance, or a fixed
 * cache_id, passed to clients with different credentials or databases), every kept client with
 * that ID is closed instead of kept: a later request with the same configuration would reuse it
 * and read the other configuration's values from its cache. The same applies when a client
 * with the ID changes its database or user (select(), AUTH, ...). An entry is removed when the
 * last object using its ID releases its client. IDs are compared up to the first NUL, as the
 * core receives them. Persistent memory, so a client created after RSHUTDOWN (from a destructor)
 * cannot leave a dangling table. Like EG(persistent_list), per thread under ZTS: clients of
 * different threads are not compared. */
typedef struct {
    unsigned char identity[32]; /* configuration of the first client with this ID */
    bool          shared;       /* also used by a client with another configuration */
    zend_long     users;        /* objects using this ID now */
} cache_use_t;

ZEND_TLS HashTable* request_cache_uses = NULL;

/* Free an entry, closing its client only in the process that created it: a
 * forked child does not have the Rust runtime threads behind the handle. */
static void persistent_client_free(valkey_glide_persistent_client_t* entry) {
    if (entry->pid == getpid()) {
        close_glide_client(entry->client);
    }
    if (entry->cache_id) {
        pefree(entry->cache_id, 1);
    }
    pefree(entry, 1);
}

/* Called when the entry leaves EG(persistent_list): on discard, or at module
 * shutdown. A client still attached to an object is freed when released: by
 * persistent_release(), which every attached object reaches (free_obj or
 * close()), including one inherited by a forked child. Freeing it here too
 * would leave that object with a dangling entry. */
static void persistent_client_dtor(zend_resource* res) {
    valkey_glide_persistent_client_t* entry = (valkey_glide_persistent_client_t*) res->ptr;
    if (!entry) {
        return;
    }
    res->ptr      = NULL;
    entry->listed = false;
    persistent_client_count--;
    if (!entry->in_use) {
        persistent_client_free(entry);
    }
}

void valkey_glide_persistent_minit(int module_number) {
    le_valkey_glide_persistent = zend_register_list_destructors_ex(
        NULL, persistent_client_dtor, VALKEY_GLIDE_PERSISTENT_RESOURCE_NAME, module_number);
}

/* Hash the connection request, which holds no persistent_id, with the client-side cache ID left
 * out: ClientSideCache::builder() gives every build a new random ID, so a cache built per request
 * would never match a kept client. The address, database, credentials and cache settings stay in.
 * Returns false if the request cannot be built (the caller checks EG(exception)). */
static bool connection_identity(
    valkey_glide_base_client_configuration_t*             config,
    valkey_glide_periodic_checks_status_t                 periodic_checks,
    const valkey_glide_periodic_checks_manual_interval_t* periodic_checks_manual,
    bool                                                  is_cluster,
    bool                                                  refresh_topology_from_initial_nodes,
    unsigned char                                         identity[32]) {
    char* cache_id = NULL;
    if (config->client_side_cache) {
        cache_id                            = config->client_side_cache->cache_id;
        config->client_side_cache->cache_id = (char*) "";
    }
    size_t   len           = 0;
    uint8_t* request_bytes = create_connection_request(&len,
                                                       config,
                                                       periodic_checks,
                                                       periodic_checks_manual,
                                                       is_cluster,
                                                       refresh_topology_from_initial_nodes);
    if (config->client_side_cache) {
        config->client_side_cache->cache_id = cache_id;
    }
    if (!request_bytes) {
        return false;
    }

    PHP_SHA256_CTX ctx;
    PHP_SHA256Init(&ctx);
    PHP_SHA256Update(&ctx, (const unsigned char*) request_bytes, len);
    PHP_SHA256Final(identity, &ctx);
    efree(request_bytes);
    return true;
}

/* The key holds the hash of the request, not a copy of the credentials */
static zend_string* persistent_key(bool                is_cluster,
                                   const char*         persistent_id,
                                   size_t              persistent_id_len,
                                   const unsigned char identity[32]) {
    smart_str key = {0};
    smart_str_appends(&key, is_cluster ? "valkey_glide:cluster:" : "valkey_glide:standalone:");
    smart_str_append_long(&key, (zend_long) persistent_id_len);
    smart_str_appendc(&key, ':');
    smart_str_appendl(&key, persistent_id, persistent_id_len);
    smart_str_appendc(&key, ':');

    char hex[32 * 2 + 1];
    make_digest_ex(hex, identity, 32);
    smart_str_appendl(&key, hex, 32 * 2);
    smart_str_0(&key);
    return key.s;
}

static void cache_use_dtor(zval* zv) {
    pefree(Z_PTR_P(zv), 1);
}

/* zend_hash_apply_with_arguments() callback: close the idle kept clients using the cache ID
 * passed, and mark those attached to an object in this request so they are closed when released.
 */
static int cache_discard_kept(zval* zv, int num_args, va_list args, zend_hash_key* hash_key) {
    const char* cache_id     = va_arg(args, const char*);
    size_t      cache_id_len = va_arg(args, size_t);
    (void) num_args;
    (void) hash_key;

    zend_resource* res = Z_RES_P(zv);
    if (res->type != le_valkey_glide_persistent || !res->ptr) {
        return ZEND_HASH_APPLY_KEEP;
    }
    valkey_glide_persistent_client_t* entry = (valkey_glide_persistent_client_t*) res->ptr;
    if (!entry->cache_id || entry->cache_id_len != cache_id_len ||
        memcmp(entry->cache_id, cache_id, cache_id_len) != 0) {
        return ZEND_HASH_APPLY_KEEP;
    }
    if (entry->pid == getpid()) {
        if (entry->in_use) {
            entry->cache_shared = true;
            return ZEND_HASH_APPLY_KEEP;
        }
        persistent_stats.discarded_state++;
    } else {
        persistent_stats.discarded_fork++;
    }
    /* Runs persistent_client_dtor, which closes and frees an idle entry */
    return ZEND_HASH_APPLY_REMOVE;
}

/* Before a client with the configuration `identity` is created with, or reattached to, the cache
 * `cache_id`: if the ID was used with another configuration, in this request or by a kept client,
 * kept clients with it are not kept. */
static void cache_track(const char* cache_id, const unsigned char identity[32]) {
    size_t cache_id_len = strlen(cache_id);
    if (!request_cache_uses) {
        request_cache_uses = pemalloc(sizeof(HashTable), 1);
        zend_hash_init(request_cache_uses, 8, NULL, cache_use_dtor, 1);
    }

    cache_use_t* use = zend_hash_str_find_ptr(request_cache_uses, cache_id, cache_id_len);
    if (!use) {
        use = pemalloc(sizeof(*use), 1);
        memcpy(use->identity, identity, sizeof(use->identity));
        use->shared = false;
        use->users  = 0;
        zend_hash_str_add_ptr(request_cache_uses, cache_id, cache_id_len, use);
    } else if (memcmp(use->identity, identity, sizeof(use->identity)) != 0) {
        use->shared = true;
    }

    /* A kept client from an earlier request holds its cache too */
    if (!use->shared) {
        zend_resource* res;
        ZEND_HASH_FOREACH_PTR(&EG(persistent_list), res) {
            if (res->type != le_valkey_glide_persistent || !res->ptr) {
                continue;
            }
            valkey_glide_persistent_client_t* entry = (valkey_glide_persistent_client_t*) res->ptr;
            if (entry->cache_id && entry->cache_id_len == cache_id_len &&
                memcmp(entry->cache_id, cache_id, cache_id_len) == 0 &&
                memcmp(entry->identity, identity, sizeof(entry->identity)) != 0) {
                use->shared = true;
                break;
            }
        }
        ZEND_HASH_FOREACH_END();
    }

    if (use->shared) {
        zend_hash_apply_with_arguments(
            &EG(persistent_list), cache_discard_kept, 2, cache_id, cache_id_len);
    }
}

static void cache_track_config(const valkey_glide_base_client_configuration_t* config,
                               const unsigned char                             identity[32]) {
    if (config->client_side_cache) {
        cache_track(config->client_side_cache->cache_id, identity);
    }
}

static void cache_release(valkey_glide_object* valkey_glide);

/* The object's client now uses the cache `cache_id` */
static void cache_attach(valkey_glide_object* valkey_glide, const char* cache_id) {
    cache_release(valkey_glide);
    size_t       cache_id_len = strlen(cache_id);
    cache_use_t* use          = request_cache_uses
                                    ? zend_hash_str_find_ptr(request_cache_uses, cache_id, cache_id_len)
                                    : NULL;
    if (!use) {
        /* Forgotten since it was checked (a client created and closed by an address resolver
         * callable in between): its configurations are unknown, so assume it is shared */
        if (!request_cache_uses) {
            request_cache_uses = pemalloc(sizeof(HashTable), 1);
            zend_hash_init(request_cache_uses, 8, NULL, cache_use_dtor, 1);
        }
        use         = pecalloc(1, sizeof(*use), 1);
        use->shared = true;
        zend_hash_str_add_ptr(request_cache_uses, cache_id, cache_id_len, use);
    }
    use->users++;
    valkey_glide->cache_id = estrndup(cache_id, cache_id_len);
}

void valkey_glide_client_cache_forget_unused(const valkey_glide_client_side_cache_config_t* cache) {
    if (!request_cache_uses || !cache->cache_id) {
        return;
    }
    size_t       cache_id_len = strlen(cache->cache_id);
    cache_use_t* use = zend_hash_str_find_ptr(request_cache_uses, cache->cache_id, cache_id_len);
    if (use && use->users <= 0) {
        zend_hash_str_del(request_cache_uses, cache->cache_id, cache_id_len);
    }
}

void valkey_glide_client_cache_attach(valkey_glide_object*                           valkey_glide,
                                      const valkey_glide_client_side_cache_config_t* cache) {
    if (cache) {
        cache_attach(valkey_glide, cache->cache_id);
    }
}

void valkey_glide_cache_release_id(const char* cache_id) {
    if (!request_cache_uses) {
        return;
    }
    size_t       cache_id_len = strlen(cache_id);
    cache_use_t* use          = zend_hash_str_find_ptr(request_cache_uses, cache_id, cache_id_len);
    if (use && --use->users <= 0) {
        zend_hash_str_del(request_cache_uses, cache_id, cache_id_len);
    }
}

static void cache_release(valkey_glide_object* valkey_glide) {
    if (!valkey_glide->cache_id) {
        return;
    }
    valkey_glide_cache_release_id(valkey_glide->cache_id);
    efree(valkey_glide->cache_id);
    valkey_glide->cache_id = NULL;
}

void valkey_glide_client_cache_view_changed(valkey_glide_object* valkey_glide) {
    if (!valkey_glide || !valkey_glide->cache_id) {
        return;
    }
    size_t       cache_id_len = strlen(valkey_glide->cache_id);
    cache_use_t* use =
        request_cache_uses
            ? zend_hash_str_find_ptr(request_cache_uses, valkey_glide->cache_id, cache_id_len)
            : NULL;
    if (use) {
        use->shared = true;
    }
    zend_hash_apply_with_arguments(
        &EG(persistent_list), cache_discard_kept, 2, valkey_glide->cache_id, cache_id_len);
}

bool valkey_glide_client_cache_begin(
    valkey_glide_base_client_configuration_t*             config,
    valkey_glide_periodic_checks_status_t                 periodic_checks,
    const valkey_glide_periodic_checks_manual_interval_t* periodic_checks_manual,
    bool                                                  is_cluster,
    bool                                                  refresh_topology_from_initial_nodes) {
    if (!config->client_side_cache) {
        return true;
    }
    unsigned char identity[32];
    if (!connection_identity(config,
                             periodic_checks,
                             periodic_checks_manual,
                             is_cluster,
                             refresh_topology_from_initial_nodes,
                             identity)) {
        if (!EG(exception)) {
            zend_throw_exception(
                get_valkey_glide_exception_ce(), "Failed to build the connection request", 0);
        }
        return false;
    }
    cache_track_config(config, identity);
    return true;
}

void valkey_glide_persistent_request_shutdown(void) {
    if (request_cache_uses) {
        zend_hash_destroy(request_cache_uses);
        pefree(request_cache_uses, 1);
        request_cache_uses = NULL;
    }
}

bool valkey_glide_persistent_begin(
    valkey_glide_object*                                  valkey_glide,
    valkey_glide_base_client_configuration_t*             config,
    valkey_glide_periodic_checks_status_t                 periodic_checks,
    const valkey_glide_periodic_checks_manual_interval_t* periodic_checks_manual,
    bool                                                  is_cluster,
    bool                                                  refresh_topology_from_initial_nodes,
    const char*                                           persistent_id,
    size_t                                                persistent_id_len,
    zend_string**                                         out_key) {
    *out_key = NULL;

    unsigned char identity[32];
    if (!connection_identity(config,
                             periodic_checks,
                             periodic_checks_manual,
                             is_cluster,
                             refresh_topology_from_initial_nodes,
                             identity)) {
        return false; /* the caller checks EG(exception) */
    }

    /* An address resolver is a request-scoped PHP callable */
    if (config->address_resolver && !Z_ISNULL_P(config->address_resolver)) {
        VALKEY_LOG_DEBUG("persistent_client",
                         "Address resolver configured; client will not be persistent");
        cache_track_config(config, identity);
        return false;
    }
    /* So is a custom IAM credential provider, and the request does not identify it */
    if (config->credentials && config->credentials->iam_config &&
        config->credentials->iam_config->credential_provider) {
        VALKEY_LOG_WARN("persistent_client",
                        "Credential provider configured; client will not be persistent");
        cache_track_config(config, identity);
        return false;
    }

    zend_string*   key = persistent_key(is_cluster, persistent_id, persistent_id_len, identity);
    zend_resource* res = zend_hash_find_ptr(&EG(persistent_list), key);
    if (res && res->type == le_valkey_glide_persistent && res->ptr) {
        valkey_glide_persistent_client_t* entry = (valkey_glide_persistent_client_t*) res->ptr;

        if (entry->pid != getpid()) {
            /* Inherited through fork: unusable here; replace it */
            zend_hash_del(&EG(persistent_list), key);
            persistent_stats.discarded_fork++;
        } else if (entry->in_use) {
            /* Used by another object in this request: give this one its own client */
            VALKEY_LOG_DEBUG("persistent_client", "Persistent client in use; using a new client");
            persistent_stats.busy++;
            zend_string_release(key);
            cache_track_config(config, identity);
            return false;
        } else {
            entry->in_use                     = true;
            entry->last_used                  = ++persistent_client_clock;
            valkey_glide->glide_client        = entry->client;
            valkey_glide->client_pid          = entry->pid;
            valkey_glide->persistent          = entry;
            valkey_glide->persistent_key      = key;
            valkey_glide->persistent_dirty    = false;
            valkey_glide->persistent_watching = false;
            valkey_glide->persistent_selected = false;
            /* Commands look the object (and its OPT_PREFIX) up from the handle */
            valkey_glide_prefix_track_client(entry->client, valkey_glide);
            VALKEY_LOG_DEBUG("persistent_client", "Reusing persistent client");
            persistent_stats.reused++;
            /* The client keeps the cache it was created with, not this request's */
            if (entry->cache_id) {
                cache_track(entry->cache_id, entry->identity);
                cache_attach(valkey_glide, entry->cache_id);
            }
            return true;
        }
    }

    /* Before the client is created: an idle kept client whose cache it would share with
     * another configuration is closed first */
    cache_track_config(config, identity);
    memcpy(valkey_glide->persistent_identity, identity, sizeof(valkey_glide->persistent_identity));
    *out_key = key;
    return false;
}

/* Make room for a new client: close the least recently used client that no
 * object is using (one inherited through fork() first). An old configuration
 * (rotated password, moved host, ...) is never reused, so without this its
 * client would stay open until the process exits. Returns false if every kept
 * client is in use. */
static bool persistent_evict_idle_client(void) {
    zend_string*   oldest_key  = NULL;
    zend_ulong     oldest_used = 0;
    bool           oldest_fork = false;
    pid_t          pid         = getpid();
    zend_string*   key;
    zend_resource* res;

    ZEND_HASH_FOREACH_STR_KEY_PTR(&EG(persistent_list), key, res) {
        if (!key || res->type != le_valkey_glide_persistent || !res->ptr) {
            continue;
        }
        valkey_glide_persistent_client_t* entry = (valkey_glide_persistent_client_t*) res->ptr;
        if (entry->in_use && entry->pid == pid) {
            continue;
        }
        zend_ulong used = entry->pid == pid ? entry->last_used : 0;
        if (!oldest_key || used < oldest_used) {
            oldest_key  = key;
            oldest_used = used;
            oldest_fork = entry->pid != pid;
        }
    }
    ZEND_HASH_FOREACH_END();

    /* oldest_key points into the table: nothing may change the table between
     * the loop and the zend_hash_del() below */
    if (!oldest_key) {
        return false;
    }
    VALKEY_LOG_DEBUG("persistent_client", "Closing the least recently used persistent client");
    /* Runs persistent_client_dtor, which closes and frees the entry */
    zend_hash_del(&EG(persistent_list), oldest_key);
    if (oldest_fork) {
        persistent_stats.discarded_fork++;
    } else {
        persistent_stats.evicted++;
    }
    return true;
}

void valkey_glide_persistent_store(valkey_glide_object*                           valkey_glide,
                                   zend_string*                                   key,
                                   int                                            database_id,
                                   const valkey_glide_client_side_cache_config_t* cache) {
    zend_long max_clients = zend_ini_long("valkey_glide.max_persistent_clients",
                                          sizeof("valkey_glide.max_persistent_clients") - 1,
                                          0);
    if (max_clients <= 0) {
        /* Persistence disabled */
        zend_string_release(key);
        return;
    }
    if (persistent_client_count >= max_clients && !persistent_evict_idle_client()) {
        VALKEY_LOG_WARN("persistent_client",
                        "valkey_glide.max_persistent_clients reached; client will not be kept");
        persistent_stats.not_kept++;
        zend_string_release(key);
        return;
    }

    valkey_glide_persistent_client_t* entry = pemalloc(sizeof(*entry), 1);
    entry->client                           = valkey_glide->glide_client;
    entry->pid                              = getpid();
    entry->database_id                      = database_id < 0 ? 0 : database_id;
    entry->last_used                        = ++persistent_client_clock;
    entry->in_use                           = true;
    entry->listed                           = true;
    entry->cache_id                         = NULL;
    entry->cache_id_len                     = 0;
    entry->cache_shared                     = false;
    memcpy(entry->identity, valkey_glide->persistent_identity, sizeof(entry->identity));
    if (cache) {
        entry->cache_id_len = strlen(cache->cache_id);
        entry->cache_id     = pestrndup(cache->cache_id, entry->cache_id_len, 1);
        /* Its ID was already used with another configuration in this request */
        cache_use_t* use =
            request_cache_uses
                ? zend_hash_str_find_ptr(request_cache_uses, entry->cache_id, entry->cache_id_len)
                : NULL;
        entry->cache_shared = use && use->shared;
    }

    /* The list owns a persistent copy of the key; the object keeps its own. */
    zend_register_persistent_resource(
        ZSTR_VAL(key), ZSTR_LEN(key), entry, le_valkey_glide_persistent);
    persistent_client_count++;
    persistent_stats.created++;

    valkey_glide->persistent          = entry;
    valkey_glide->persistent_key      = key;
    valkey_glide->persistent_dirty    = false;
    valkey_glide->persistent_watching = false;
    valkey_glide->persistent_selected = false;
}

/* Clear WATCH before the next request inherits the client. Uses the FFI
 * directly: this may run after RSHUTDOWN, from object destruction. */
static bool persistent_client_unwatch(const void* client) {
    CommandResult* result = command(client, 0, UnWatch, 0, NULL, NULL, NULL, 0, 0);
    bool           ok     = result && !result->command_error;
    if (result) {
        free_command_result(result);
    }
    return ok;
}

/* Return the client to its configured database after select(). */
static bool persistent_client_select(const void* client, zend_long database_id) {
    char           db[MAX_LENGTH_OF_LONG];
    int            db_len     = snprintf(db, sizeof(db), ZEND_LONG_FMT, database_id);
    uintptr_t      args[1]    = {(uintptr_t) db};
    unsigned long  arg_len[1] = {(unsigned long) db_len};
    CommandResult* result     = command(client, 0, Select, 1, args, arg_len, NULL, 0, 0);
    bool           ok         = result && !result->command_error;
    if (result) {
        free_command_result(result);
    }
    return ok;
}

static void persistent_release(valkey_glide_object* valkey_glide, bool closing) {
    valkey_glide_persistent_client_t* entry = valkey_glide->persistent;
    /* Counter of the reason the client is not kept, if it is not */
    zend_long* discard = NULL;

    entry->in_use = false;
    if (entry->pid != getpid()) {
        /* Object inherited through fork: never touch the client from here */
        discard = &persistent_stats.discarded_fork;
    } else if (closing) {
        discard = &persistent_stats.closed;
    } else if (valkey_glide->persistent_dirty || entry->cache_shared ||
               (valkey_glide->persistent_selected && entry->cache_id)) {
        /* The client-side cache is keyed by key name only: after select() it holds entries read
         * from another database, and a cache shared with another configuration (see
         * request_cache_uses) holds that configuration's entries, which the next request would
         * read */
        discard = &persistent_stats.discarded_state;
    } else {
        if (valkey_glide->persistent_watching && !persistent_client_unwatch(entry->client)) {
            discard = &persistent_stats.discarded_restore;
        }
        if (!discard && valkey_glide->persistent_selected &&
            !persistent_client_select(entry->client, entry->database_id)) {
            discard = &persistent_stats.discarded_restore;
        }
    }

    if (entry->listed) {
        entry->last_used = ++persistent_client_clock;
        if (discard) {
            (*discard)++;
            /* Runs persistent_client_dtor, which frees the entry */
            zend_hash_del(&EG(persistent_list), valkey_glide->persistent_key);
        }
    } else {
        /* Removed from the list while attached (fork replacement, shutdown) */
        persistent_client_free(entry);
    }

    zend_string_release(valkey_glide->persistent_key);
    valkey_glide->persistent          = NULL;
    valkey_glide->persistent_key      = NULL;
    valkey_glide->persistent_dirty    = false;
    valkey_glide->persistent_watching = false;
    valkey_glide->persistent_selected = false;
    valkey_glide->glide_client        = NULL;
}

void valkey_glide_release_client(valkey_glide_object* valkey_glide, bool closing) {
    bool pinned = valkey_glide_client_pinned(valkey_glide->glide_client);
    if (pinned && valkey_glide->cache_id) {
        /* The core keeps the cache while the held client lives */
        valkey_glide_defer_cache_release(valkey_glide->glide_client, valkey_glide->cache_id);
        valkey_glide->cache_id = NULL;
    }
    cache_release(valkey_glide);
    if (!valkey_glide->glide_client) {
        return;
    }

    /* The object no longer answers for the handle; a kept client is tracked
     * again by the object that reuses it. A held client stays tracked until its call returns */
    if (!pinned) {
        valkey_glide_prefix_untrack_client(valkey_glide->glide_client);
    }

    if (valkey_glide->persistent) {
        persistent_release(valkey_glide, closing);
        return;
    }

    valkey_glide_close_client(valkey_glide);
}

void valkey_glide_persistent_add_statistics(zval* stats) {
    add_assoc_long(stats, "persistent_clients_kept", persistent_client_count);
    add_assoc_long(stats, "persistent_clients_created", persistent_stats.created);
    add_assoc_long(stats, "persistent_clients_reused", persistent_stats.reused);
    add_assoc_long(stats, "persistent_clients_busy", persistent_stats.busy);
    add_assoc_long(stats, "persistent_clients_not_kept", persistent_stats.not_kept);
    add_assoc_long(stats, "persistent_clients_evicted", persistent_stats.evicted);
    add_assoc_long(stats, "persistent_clients_closed", persistent_stats.closed);
    add_assoc_long(stats, "persistent_clients_discarded_state", persistent_stats.discarded_state);
    add_assoc_long(
        stats, "persistent_clients_discarded_restore", persistent_stats.discarded_restore);
    add_assoc_long(stats, "persistent_clients_discarded_fork", persistent_stats.discarded_fork);
}

void valkey_glide_mark_connection_state_changed(valkey_glide_object* valkey_glide) {
    if (valkey_glide) {
        valkey_glide->persistent_dirty = true;
    }
}

#define NAME_IS(str, len, literal) \
    ((len) == sizeof(literal) - 1 && strncasecmp((str), (literal), sizeof(literal) - 1) == 0)

bool valkey_glide_command_changes_cache_view(const char* cmd, size_t cmd_len) {
    return cmd && (NAME_IS(cmd, cmd_len, "SELECT") || NAME_IS(cmd, cmd_len, "AUTH") ||
                   NAME_IS(cmd, cmd_len, "HELLO") || NAME_IS(cmd, cmd_len, "RESET"));
}

bool valkey_glide_command_changes_connection_state(const char* cmd,
                                                   size_t      cmd_len,
                                                   const char* sub,
                                                   size_t      sub_len) {
    if (!cmd) {
        return false;
    }

    if (NAME_IS(cmd, cmd_len, "CLIENT")) {
        /* Subcommands that only read, or act on other connections or the server */
        if (sub && (NAME_IS(sub, sub_len, "LIST") || NAME_IS(sub, sub_len, "INFO") ||
                    NAME_IS(sub, sub_len, "ID") || NAME_IS(sub, sub_len, "GETNAME") ||
                    NAME_IS(sub, sub_len, "TRACKINGINFO") || NAME_IS(sub, sub_len, "GETREDIR") ||
                    NAME_IS(sub, sub_len, "HELP") || NAME_IS(sub, sub_len, "KILL") ||
                    NAME_IS(sub, sub_len, "PAUSE") || NAME_IS(sub, sub_len, "UNPAUSE") ||
                    NAME_IS(sub, sub_len, "UNBLOCK"))) {
            return false;
        }
        return true;
    }

    return NAME_IS(cmd, cmd_len, "SELECT") || NAME_IS(cmd, cmd_len, "AUTH") ||
           NAME_IS(cmd, cmd_len, "HELLO") || NAME_IS(cmd, cmd_len, "RESET") ||
           NAME_IS(cmd, cmd_len, "READONLY") || NAME_IS(cmd, cmd_len, "READWRITE") ||
           NAME_IS(cmd, cmd_len, "MULTI") || NAME_IS(cmd, cmd_len, "WATCH") ||
           NAME_IS(cmd, cmd_len, "SUBSCRIBE") || NAME_IS(cmd, cmd_len, "PSUBSCRIBE") ||
           NAME_IS(cmd, cmd_len, "SSUBSCRIBE") || NAME_IS(cmd, cmd_len, "MONITOR") ||
           NAME_IS(cmd, cmd_len, "QUIT");
}
