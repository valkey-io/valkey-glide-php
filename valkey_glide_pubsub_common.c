/** Copyright Valkey GLIDE Project Contributors - SPDX Identifier: Apache-2.0 */

#include "valkey_glide_pubsub_common.h"

#include <time.h>
#include <unistd.h>
#include <zend_exceptions.h>

#include "logger.h"
#include "valkey_glide_persistent.h"
#include "valkey_glide_prefix.h"

// PubSub message type constants (from PushKind enum)
#define PUBSUB_KIND_MESSAGE 3
#define PUBSUB_KIND_PMESSAGE 4
#define PUBSUB_KIND_SMESSAGE 5

// Mutex wrapper functions
void mutex_init(mutex_t* m) {
#ifdef _WIN32
    InitializeCriticalSection(m);
#else
    pthread_mutex_init(m, NULL);
#endif
}

void mutex_lock(mutex_t* m) {
#ifdef _WIN32
    EnterCriticalSection(m);
#else
    pthread_mutex_lock(m);
#endif
}

void mutex_unlock(mutex_t* m) {
#ifdef _WIN32
    LeaveCriticalSection(m);
#else
    pthread_mutex_unlock(m);
#endif
}

void mutex_destroy(mutex_t* m) {
#ifdef _WIN32
    DeleteCriticalSection(m);
#else
    pthread_mutex_destroy(m);
#endif
}

// Condition variable wrapper functions
void cond_init(cond_t* c) {
#ifdef _WIN32
    InitializeConditionVariable(c);
#else
    pthread_cond_init(c, NULL);
#endif
}

void cond_wait(cond_t* c, mutex_t* m) {
#ifdef _WIN32
    SleepConditionVariableCS(c, m, INFINITE);
#else
    pthread_cond_wait(c, m);
#endif
}

/* M-6: project-owned names. Previously these were NSEC_PER_SEC / NSEC_PER_MSEC
 * behind #ifndef guards, which collided with macOS's mach/clock_types.h. The
 * guards resolved the -Werror build failure but let the platform's definition win
 * silently -- and the platform spells them `ull` where we mean `LL`, so the
 * timeout arithmetic below would quietly convert to unsigned. Owning the names
 * removes both the collision and the signedness ambiguity. */
#define VALKEY_GLIDE_NSEC_PER_SEC 1000000000LL
#define VALKEY_GLIDE_NSEC_PER_MSEC 1000000LL

int cond_timedwait(cond_t* c, mutex_t* m, unsigned int timeout_ms) {
#ifdef _WIN32
    BOOL ok = SleepConditionVariableCS(c, m, timeout_ms);
    return ok ? 0 : 1;
#else
    struct timespec ts;
    if (clock_gettime(CLOCK_REALTIME, &ts) != 0) {
        // Clock read failed (effectively never on supported platforms). Report
        // a timeout rather than silently converting a bounded wait into an
        // unbounded one; the caller re-checks its own predicate/deadline.
        return 1;
    }
    // Work in nanoseconds so the second/nanosecond split is a single
    // divide/modulo (pthread_cond_timedwait requires tv_nsec in [0, 1e9)).
    // e.g. a current tv_nsec of 800,000,000 plus a 300 ms timeout
    // (300,000,000 ns) totals 1,100,000,000 ns -> +1 s and 100,000,000 ns.
    long long total_ns =
        (long long) ts.tv_nsec + (long long) timeout_ms * VALKEY_GLIDE_NSEC_PER_MSEC;
    ts.tv_sec += total_ns / VALKEY_GLIDE_NSEC_PER_SEC;
    ts.tv_nsec = total_ns % VALKEY_GLIDE_NSEC_PER_SEC;
    return pthread_cond_timedwait(c, m, &ts);
#endif
}

void cond_signal(cond_t* c) {
#ifdef _WIN32
    WakeConditionVariable(c);
#else
    pthread_cond_signal(c);
#endif
}

void cond_destroy(cond_t* c) {
#ifdef _WIN32
    // No cleanup needed for Windows condition variables
#else
    pthread_cond_destroy(c);
#endif
}

// Global pubsub callback storage. The table is persistent and shared by all
// PHP threads (the push callback looks entries up from a GLIDE thread); each
// entry is request memory of the thread that registered it.
static HashTable pubsub_callbacks;
static bool      pubsub_callbacks_initialized = false;
// Guards pubsub_callbacks. The push callback holds it while it uses an entry,
// so an entry is only freed (by its own PHP thread) after removal under it.
static mutex_t pubsub_callbacks_mutex;
// Process that owns the registry. After fork() the child must not take the
// inherited mutex: a GLIDE thread may have held it, and that thread is not in
// the child. The child starts an empty registry of its own instead.
static pid_t pubsub_callbacks_pid;
// Entries of clients closed from their own subscribe callback, linked via
// next_removed. They are out of the table, so neither the push callback nor a
// new client at the same address finds them; the subscribe loop frees its
// entry when the callback returns, and request shutdown frees any left by a
// bailout. Only the PHP thread that owns them touches this list.
ZEND_TLS pubsub_callback_info* pubsub_detached = NULL;

// Call before any use of the registry from a PHP thread
static void pubsub_callbacks_after_fork(void) {
    if (pubsub_callbacks_pid != getpid()) {
        mutex_init(&pubsub_callbacks_mutex);
        /* The table has no destructor: the parent's entries are only dropped */
        zend_hash_clean(&pubsub_callbacks);
        pubsub_callbacks_pid = getpid();
    }
}

static uintptr_t current_thread_id(void) {
#ifdef _WIN32
    return (uintptr_t) GetCurrentThreadId();
#else
    return (uintptr_t) pthread_self();
#endif
}

// Initialize pubsub callbacks (module startup)
void init_pubsub_callbacks(void) {
    if (!pubsub_callbacks_initialized) {
        // No destructor: entries are freed outside the mutex, by their owner
        zend_hash_init(&pubsub_callbacks, 16, NULL, NULL, 1);
        mutex_init(&pubsub_callbacks_mutex);
        pubsub_callbacks_pid         = getpid();
        pubsub_callbacks_initialized = true;
    }
}

// Find pubsub callback by client key. For PHP threads: an entry is only
// removed by the thread that registered it.
pubsub_callback_info* find_pubsub_callback(const char* client_key) {
    if (!pubsub_callbacks_initialized) {
        return NULL;
    }
    pubsub_callbacks_after_fork();
    mutex_lock(&pubsub_callbacks_mutex);
    pubsub_callback_info* info =
        zend_hash_str_find_ptr(&pubsub_callbacks, client_key, strlen(client_key));
    mutex_unlock(&pubsub_callbacks_mutex);
    return info;
}

// Remove pubsub callback by client key and return it (to be freed by the caller)
static pubsub_callback_info* take_pubsub_callback(const char* client_key, size_t key_len) {
    pubsub_callbacks_after_fork();
    mutex_lock(&pubsub_callbacks_mutex);
    pubsub_callback_info* info = zend_hash_str_find_ptr(&pubsub_callbacks, client_key, key_len);
    if (info) {
        zend_hash_str_del(&pubsub_callbacks, client_key, key_len);
    }
    mutex_unlock(&pubsub_callbacks_mutex);
    return info;
}

// Free a queued message (allocated by the push callback with malloc)
static void free_pubsub_message(pubsub_message* msg) {
    free(msg->channel);
    free(msg->message);
    free(msg->pattern);
    free(msg);
}

// Cleanup callback info
void cleanup_callback_info(pubsub_callback_info* info) {
    if (info) {
        // Free all messages in queue
        pubsub_message* msg = info->queue_head;
        while (msg) {
            pubsub_message* next = msg->next;
            free_pubsub_message(msg);
            msg = next;
        }
        // A bailout (e.g. memory_limit) in the callback skipped freeing it
        if (info->in_flight) {
            free_pubsub_message(info->in_flight);
        }

        mutex_destroy(&info->queue_mutex);
        cond_destroy(&info->queue_cond);
        zval_ptr_dtor(&info->callback);
        Z_DELREF(info->client_obj);

        if (info->subscribed_channels) {
            zend_hash_destroy(info->subscribed_channels);
            efree(info->subscribed_channels);
        }

        efree(info);
    }
}

// Count a dropped message (queue_mutex held). Only the first drop the subscribe
// loop has not reported yet wakes it, so a flood of drops does not keep waking it
static void pubsub_count_drop(pubsub_callback_info* info) {
    info->dropped_count++;
    if (info->dropped_count == info->reported_drops + 1) {
        cond_signal(&info->queue_cond);
    }
}

// Whether the subscribe loop should log dropped messages now (queue_mutex held):
// at most once per second, so sustained overload does not flood the log
static bool pubsub_drop_report_due(pubsub_callback_info* info, time_t now) {
    return info->dropped_count != info->reported_drops && now != info->last_drop_report;
}

// C callback handler for FFI
void pubsub_callback_handler(uintptr_t      client_ptr,
                             int            kind,
                             const uint8_t* message,
                             int64_t        message_len,
                             const uint8_t* channel,
                             int64_t        channel_len,
                             const uint8_t* pattern,
                             int64_t        pattern_len) {
    if (!pubsub_callbacks_initialized) {
        return;
    }

    // Only handle message types
    if (kind != PUBSUB_KIND_MESSAGE && kind != PUBSUB_KIND_PMESSAGE &&
        kind != PUBSUB_KIND_SMESSAGE) {
        return;
    }

    // Runs on a GLIDE thread: no PHP allocator or zvals here, and the entry is
    // used only while pubsub_callbacks_mutex keeps its owner from freeing it
    char client_key[32];
    int  key_len = snprintf(client_key, sizeof(client_key), "%lu", (unsigned long) client_ptr);

    mutex_lock(&pubsub_callbacks_mutex);
    pubsub_callback_info* info = zend_hash_str_find_ptr(&pubsub_callbacks, client_key, key_len);
    if (!info) {
        mutex_unlock(&pubsub_callbacks_mutex);
        return;
    }

    // Reserve room in the queue before copying anything, or drop the message.
    // An empty queue always admits one message, so one larger than the byte
    // cap is still delivered and memory stays bounded by that one message.
    // While such a message is queued, queue_bytes is over the cap, so check
    // that before subtracting to keep the unsigned difference from wrapping
    bool   has_pattern = pattern && pattern_len > 0;
    size_t size =
        (size_t) channel_len + (size_t) message_len + (has_pattern ? (size_t) pattern_len : 0);
    mutex_lock(&info->queue_mutex);
    // is_active is written by the PHP thread under queue_mutex
    if (!info->is_active) {
        mutex_unlock(&info->queue_mutex);
        mutex_unlock(&pubsub_callbacks_mutex);
        return;
    }
    bool room = info->queue_depth == 0 || (info->queue_depth < PUBSUB_QUEUE_MAX_DEPTH &&
                                           info->queue_bytes <= PUBSUB_QUEUE_MAX_BYTES &&
                                           size <= PUBSUB_QUEUE_MAX_BYTES - info->queue_bytes);
    if (room) {
        info->queue_depth++;
        info->queue_bytes += size;
    } else {
        pubsub_count_drop(info);
    }
    mutex_unlock(&info->queue_mutex);
    if (!room) {
        mutex_unlock(&pubsub_callbacks_mutex);
        return;
    }

    // Allocate and populate message node (malloc of at least 1 byte, so an
    // empty payload is not mistaken for a failed allocation)
    pubsub_message* msg = (pubsub_message*) calloc(1, sizeof(pubsub_message));
    if (msg) {
        msg->channel = (uint8_t*) malloc(channel_len > 0 ? (size_t) channel_len : 1);
        msg->message = (uint8_t*) malloc(message_len > 0 ? (size_t) message_len : 1);
        if (has_pattern) {
            msg->pattern = (uint8_t*) malloc((size_t) pattern_len);
        }
    }
    if (!msg || !msg->channel || !msg->message || (has_pattern && !msg->pattern)) {
        if (msg) {
            free_pubsub_message(msg);
        }
        mutex_lock(&info->queue_mutex);
        info->queue_depth--;
        info->queue_bytes -= size;
        pubsub_count_drop(info);
        mutex_unlock(&info->queue_mutex);
        mutex_unlock(&pubsub_callbacks_mutex);
        return;
    }

    msg->kind = kind;
    msg->next = NULL;
    memcpy(msg->channel, channel, channel_len);
    msg->channel_len = channel_len;
    memcpy(msg->message, message, message_len);
    msg->message_len = message_len;
    if (has_pattern) {
        memcpy(msg->pattern, pattern, pattern_len);
        msg->pattern_len = pattern_len;
    }

    // Add to queue (thread-safe); its room is already reserved
    mutex_lock(&info->queue_mutex);
    if (info->queue_tail) {
        info->queue_tail->next = msg;
    } else {
        info->queue_head = msg;
    }
    info->queue_tail = msg;
    cond_signal(&info->queue_cond);
    mutex_unlock(&info->queue_mutex);
    mutex_unlock(&pubsub_callbacks_mutex);
}

// Register callback
void php_register_pubsub_callback(uintptr_t client_ptr,
                                  zval*     callback,
                                  zval*     client_obj,
                                  bool      phpredis_order) {
    init_pubsub_callbacks();

    char client_key[32];
    int  key_len = snprintf(client_key, sizeof(client_key), "%lu", (unsigned long) client_ptr);

    pubsub_callback_info* info = emalloc(sizeof(pubsub_callback_info));

    // Copy the callback and reference the client object
    ZVAL_COPY(&info->callback, callback);
    info->client_obj = *client_obj;
    Z_ADDREF(info->client_obj);
    info->is_active = true;

    // Initialize message queue
    info->queue_head       = NULL;
    info->queue_tail       = NULL;
    info->queue_depth      = 0;
    info->queue_bytes      = 0;
    info->dropped_count    = 0;
    info->reported_drops   = 0;
    info->last_drop_report = 0;
    info->in_flight        = NULL;
    mutex_init(&info->queue_mutex);
    cond_init(&info->queue_cond);

    // Initialize subscribed channels HashTable
    info->subscribed_channels = emalloc(sizeof(HashTable));
    zend_hash_init(info->subscribed_channels, 8, NULL, ZVAL_PTR_DTOR, 0);

    info->in_subscribe_mode = false;
    info->unsub_type        = REQUEST_TYPE_UNSUBSCRIBE;
    info->client_closed     = false;
    info->owner_thread      = current_thread_id();
    info->phpredis_order    = phpredis_order;

    // Store the pointer, replacing any earlier entry in the same critical
    // section (so the push callback never finds the key missing in between),
    // then free the old entry outside the mutex
    pubsub_callbacks_after_fork();
    mutex_lock(&pubsub_callbacks_mutex);
    pubsub_callback_info* previous = zend_hash_str_find_ptr(&pubsub_callbacks, client_key, key_len);
    zend_hash_str_update_ptr(&pubsub_callbacks, client_key, key_len, info);
    mutex_unlock(&pubsub_callbacks_mutex);
    cleanup_callback_info(previous);
}

// Unregister callback
void php_unregister_pubsub_callback(uintptr_t client_ptr) {
    if (!pubsub_callbacks_initialized)
        return;

    char client_key[32];
    int  key_len = snprintf(client_key, sizeof(client_key), "%lu", (unsigned long) client_ptr);

    // Remove from the table first, so the push callback no longer sees it
    pubsub_callback_info* info = take_pubsub_callback(client_key, key_len);
    if (info) {
        info->is_active = false;
        cond_signal(&info->queue_cond);
        cleanup_callback_info(info);
    }
}

// Drop a closed client's entry now instead of at request end, so a message
// still in flight is not queued for nobody. A close() from inside the
// subscribe callback cannot free the entry, because the subscribe loop still
// uses it: it is detached instead, and the loop ends when the callback returns
// and frees it
void php_release_pubsub_callback(uintptr_t client_ptr) {
    if (!is_client_in_subscribe_mode(client_ptr)) {
        php_unregister_pubsub_callback(client_ptr);
        return;
    }

    char client_key[32];
    int  key_len = snprintf(client_key, sizeof(client_key), "%lu", (unsigned long) client_ptr);

    // Out of the table, the push callback can no longer reach it, and a client
    // that connect() gives the same address starts without it
    pubsub_callback_info* info = take_pubsub_callback(client_key, key_len);
    if (info) {
        info->client_closed = true;
        info->is_active     = false;
        info->next_removed  = pubsub_detached;
        pubsub_detached     = info;
    }
}

// Unlink an entry that php_release_pubsub_callback() detached
static void forget_detached_callback(pubsub_callback_info* info) {
    pubsub_callback_info** link = &pubsub_detached;
    while (*link && *link != info) {
        link = &(*link)->next_removed;
    }
    if (*link) {
        *link = info->next_removed;
    }
}

// Check if client is in subscribe mode
bool is_client_in_subscribe_mode(uintptr_t client_ptr) {
    if (!pubsub_callbacks_initialized)
        return false;

    char client_key[32];
    snprintf(client_key, sizeof(client_key), "%lu", (unsigned long) client_ptr);

    pubsub_callback_info* info = find_pubsub_callback(client_key);
    return info ? info->in_subscribe_mode : false;
}

// Send a pub/sub command with the client's OPT_PREFIX applied to its channels,
// as PHPRedis does; these commands call the FFI directly, not execute_command()
struct CommandResult* pubsub_command(const void*          connection,
                                     enum RequestType     command_type,
                                     unsigned long        arg_count,
                                     const uintptr_t*     args,
                                     const unsigned long* args_len) {
    valkey_glide_prefixed_args_t prefixed;
    struct CommandResult*        result;
    if (valkey_glide_client_blocked(connection)) {
        return NULL;
    }
    /* Renew the custom IAM credentials the core will sign with, if due */
    if (!valkey_glide_credential_refresh_if_due(connection)) {
        valkey_glide_run_deferred_closes();
        return NULL;
    }
    if (valkey_glide_prefix_client_args(
            connection, command_type, arg_count, args, args_len, &prefixed)) {
        result = command(
            connection, 0, command_type, arg_count, prefixed.args, prefixed.args_len, NULL, 0, 0);
        valkey_glide_prefixed_args_free(&prefixed);
    } else {
        result = command(connection, 0, command_type, arg_count, args, args_len, NULL, 0, 0);
    }
    valkey_glide_note_io_error(connection, result);
    /* A lazy client's resolver may have closed clients while it ran; drain before a
     * subscribe() blocks */
    valkey_glide_run_deferred_closes();
    return result;
}

// Common subscribe blocking loop
static void subscribe_blocking_loop(uintptr_t connection, enum RequestType unsub_type) {
    char client_key[32];
    snprintf(client_key, sizeof(client_key), "%lu", (unsigned long) connection);
    pubsub_callback_info* info = find_pubsub_callback(client_key);
    if (!info)
        return;

    info->unsub_type        = unsub_type;
    info->in_subscribe_mode = true;
    /* A client the callbacks close is closed at once, unless an outer call holds it */
    valkey_glide_call_suspend((const void*) connection, true);

    while (info->is_active && zend_hash_num_elements(info->subscribed_channels) > 0) {
        pubsub_message* msg = NULL;

        /* Renew the custom IAM credentials the core signs reconnects with, if due. Without the
         * queue mutex: the provider callable can take any time */
        bool proceed = valkey_glide_credential_refresh_if_due((const void*) connection);
        /* The provider callable may have closed clients: release them now, not at shutdown */
        valkey_glide_run_deferred_closes();
        if (!proceed || !info->is_active ||
            zend_hash_num_elements(info->subscribed_channels) == 0) {
            break;
        }

        mutex_lock(&info->queue_mutex);
        while (!info->queue_head && info->is_active &&
               zend_hash_num_elements(info->subscribed_channels) > 0 &&
               !pubsub_drop_report_due(info, time(NULL))) {
            if (valkey_glide_credential_client_has_provider((const void*) connection)) {
                /* Wake up in time for the next renewal */
                if (cond_timedwait(&info->queue_cond, &info->queue_mutex, 1000) != 0) {
                    break;
                }
            } else if (info->dropped_count != info->reported_drops) {
                /* Drops are pending but the once-per-second limit is not up yet;
                 * no later drop signals again, so wake up in time to report them */
                cond_timedwait(&info->queue_cond, &info->queue_mutex, 1000);
            } else {
                cond_wait(&info->queue_cond, &info->queue_mutex);
            }
        }
        if (info->queue_head) {
            msg              = info->queue_head;
            info->queue_head = msg->next;
            if (!info->queue_head) {
                info->queue_tail = NULL;
            }
            info->queue_depth--;
            info->queue_bytes -= (size_t) msg->channel_len + (size_t) msg->message_len +
                                 (msg->pattern ? (size_t) msg->pattern_len : 0);
        }
        time_t now     = time(NULL);
        bool   report  = pubsub_drop_report_due(info, now);
        size_t dropped = info->dropped_count;
        if (report) {
            info->reported_drops   = dropped;
            info->last_drop_report = now;
        }
        mutex_unlock(&info->queue_mutex);

        // Native memory: keep it reachable from the entry until it is freed, so
        // request shutdown frees it if PHP bails out of the warning below (it
        // allocates) or of the callback
        if (msg) {
            info->in_flight = msg;
        }

        if (report) {
            VALKEY_LOG_WARN_FMT(
                "pubsub", "Subscriber queue full: %zu message(s) dropped so far", dropped);
        }

        if (msg) {
            /* A pattern message calls ($client, $channel, $message, $pattern), or with
             * OPT_PSUBSCRIBE_PHPREDIS_ORDER ($client, $pattern, $channel, $message) as PHPRedis
             * does; any other message calls ($client, $channel, $message). Decide by the
             * message kind: msg->pattern is NULL for the empty pattern, which gets "" */
            bool is_pmessage   = msg->kind == PUBSUB_KIND_PMESSAGE;
            bool pattern_first = is_pmessage && info->phpredis_order;
            int  arg_count     = is_pmessage ? 4 : 3;
            int  channel_arg   = pattern_first ? 2 : 1;
            int  pattern_arg   = pattern_first ? 1 : 3;
            zval args[4];

            args[0] = info->client_obj;
            if (is_pmessage) {
                if (msg->pattern) {
                    ZVAL_STRINGL(&args[pattern_arg], (char*) msg->pattern, msg->pattern_len);
                } else {
                    ZVAL_EMPTY_STRING(&args[pattern_arg]);
                }
            }
            ZVAL_STRINGL(&args[channel_arg], (char*) msg->channel, msg->channel_len);
            ZVAL_STRINGL(&args[channel_arg + 1], (char*) msg->message, msg->message_len);

            zval retval;
            ZVAL_UNDEF(&retval);

            if (call_user_function(NULL, NULL, &info->callback, &retval, arg_count, args) ==
                SUCCESS) {
                zval_ptr_dtor(&retval);
            }

            /* args[0] is the client object, which this call does not own */
            for (int i = 1; i < arg_count; i++) {
                zval_ptr_dtor(&args[i]);
            }

            info->in_flight = NULL;
            free_pubsub_message(msg);
        }

        // A callback that threw ends the loop, so the exception reaches the subscribe() caller
        // instead of the loop waiting for a message that may never come. The cleanup below
        // still unsubscribes.
        if (EG(exception)) {
            mutex_lock(&info->queue_mutex);
            info->is_active = false;
            mutex_unlock(&info->queue_mutex);
            break;
        }
    }

    valkey_glide_call_suspend((const void*) connection, false);
    // Drops not reported yet because of the once-per-second limit
    mutex_lock(&info->queue_mutex);
    size_t dropped       = info->dropped_count;
    bool   unreported    = dropped != info->reported_drops;
    info->reported_drops = dropped;
    mutex_unlock(&info->queue_mutex);
    if (unreported) {
        VALKEY_LOG_WARN_FMT(
            "pubsub", "Subscriber queue full: %zu message(s) dropped in total", dropped);
    }

    // A client closed from the callback has no connection to unsubscribe on. A failure is
    // logged, as unsubscribe() does: the local state is cleared either way
    if (!info->client_closed) {
        struct CommandResult* unsub_result =
            command((const void*) connection, 0, unsub_type, 0, NULL, NULL, NULL, 0, 0);
        if (!unsub_result) {
            VALKEY_LOG_ERROR("pubsub", "Unsubscribe at the end of subscribe() got no response");
        } else {
            if (unsub_result->command_error && unsub_result->command_error->command_error_message) {
                VALKEY_LOG_ERROR("pubsub", unsub_result->command_error->command_error_message);
            }
            free_command_result(unsub_result);
        }
    }

    info->in_subscribe_mode = false;
    if (info->client_closed) {
        // Detached by close(): no longer in the table under this key
        forget_detached_callback(info);
        cleanup_callback_info(info);
    } else {
        php_unregister_pubsub_callback(connection);
    }
}

// Convert channel or pattern arguments to strings the caller owns, without
// changing the caller's array. The conversion can run user code (__toString(),
// an error handler) that throws: NULL then, with nothing left to free
zend_string** pubsub_strings_from_array(HashTable* items_ht, uint32_t* count) {
    uint32_t      n       = zend_hash_num_elements(items_ht);
    zend_string** strings = safe_emalloc(n, sizeof(zend_string*), 0);
    uint32_t      i       = 0;
    zval*         item_zv;
    ZEND_HASH_FOREACH_VAL(items_ht, item_zv) {
        zend_string* str = zval_try_get_string(item_zv);
        if (!str) {
            while (i > 0) {
                zend_string_release(strings[--i]);
            }
            efree(strings);
            return NULL;
        }
        strings[i++] = str;
    }
    ZEND_HASH_FOREACH_END();
    *count = i;
    return strings;
}

void pubsub_strings_free(zend_string** strings, uint32_t count) {
    for (uint32_t i = 0; i < count; i++) {
        zend_string_release(strings[i]);
    }
    efree(strings);
}

// Helper: Execute subscribe command
static int execute_subscribe_command(const void*      connection,
                                     zval*            items_array,
                                     zend_long        timeout_ms,
                                     enum RequestType subscribe_type,
                                     enum RequestType unsubscribe_type,
                                     const char*      command_name,
                                     const char*      error_prefix,
                                     zval*            return_value,
                                     zval*            client_obj,
                                     zval*            callback,
                                     bool             phpredis_order) {
    uint32_t      item_count = 0;
    zend_string** items      = pubsub_strings_from_array(Z_ARRVAL_P(items_array), &item_count);
    if (!items) {
        ZVAL_FALSE(return_value);
        return 0;
    }
    // Registered only after the conversion: its user code may itself subscribe on
    // this client, which replaces and then drops the client's callback
    if (is_client_in_subscribe_mode((uintptr_t) connection)) {
        pubsub_strings_free(items, item_count);
        zend_throw_exception(get_valkey_glide_exception_ce(),
                             "Client is in subscribe mode. Only unsubscribe commands are allowed.",
                             0);
        ZVAL_FALSE(return_value);
        return 0;
    }
    php_register_pubsub_callback((uintptr_t) connection, callback, client_obj, phpredis_order);

    uint32_t       total_args = item_count + 1;
    uintptr_t*     args       = emalloc(total_args * sizeof(uintptr_t));
    unsigned long* args_len   = emalloc(total_args * sizeof(unsigned long));

    for (uint32_t i = 0; i < item_count; i++) {
        args[i]     = (uintptr_t) ZSTR_VAL(items[i]);
        args_len[i] = ZSTR_LEN(items[i]);
    }

    char timeout_str[32];
    int  timeout_len = snprintf(timeout_str, sizeof(timeout_str), "%lld", (long long) timeout_ms);
    args[item_count] = (uintptr_t) timeout_str;
    args_len[item_count] = timeout_len;

    struct CommandResult* result =
        pubsub_command(connection, subscribe_type, total_args, args, args_len);

    efree(args);
    efree(args_len);

    if (!result || result->command_error) {
        const char* error_msg =
            result && result->command_error && result->command_error->command_error_message
                ? result->command_error->command_error_message
                : error_prefix;
        VALKEY_LOG_ERROR(command_name, error_msg);
        php_unregister_pubsub_callback((uintptr_t) connection);
        zend_throw_exception(get_valkey_glide_exception_ce(), error_msg, 0);
        if (result)
            free_command_result(result);
        pubsub_strings_free(items, item_count);
        ZVAL_FALSE(return_value);
        return 0;
    }
    free_command_result(result);

    char client_key[32];
    snprintf(client_key, sizeof(client_key), "%lu", (unsigned long) connection);
    pubsub_callback_info* info = find_pubsub_callback(client_key);
    if (!info) {
        VALKEY_LOG_ERROR(command_name, "Failed to find pubsub callback after command execution");
        pubsub_strings_free(items, item_count);
        ZVAL_FALSE(return_value);
        return 0;
    }

    // Add channels to subscribed set
    for (uint32_t i = 0; i < item_count; i++) {
        zval dummy;
        ZVAL_TRUE(&dummy);
        zend_hash_add(info->subscribed_channels, items[i], &dummy);
    }
    pubsub_strings_free(items, item_count);

    subscribe_blocking_loop((uintptr_t) connection, unsubscribe_type);
    if (EG(exception)) {
        return 0;
    }

    ZVAL_TRUE(return_value);
    return 1;
}

// Find the entry whose local subscription state an unsubscribe of this type
// may update. A running subscribe loop of another type (e.g. sunsubscribe()
// from a subscribe() callback) keeps its channels: the client is subscribed
// to only one kind at a time, so this unsubscribe has nothing to end locally
static pubsub_callback_info* find_unsubscribe_target(const void*      connection,
                                                     enum RequestType unsubscribe_type) {
    char client_key[32];
    snprintf(client_key, sizeof(client_key), "%lu", (unsigned long) connection);
    pubsub_callback_info* info = find_pubsub_callback(client_key);
    if (info && info->in_subscribe_mode && info->unsub_type != unsubscribe_type) {
        return NULL;
    }
    return info;
}

// Helper: Execute unsubscribe command. False, with nothing sent, if a channel
// or pattern cannot be converted to a string
static bool execute_unsubscribe_command(const void*      connection,
                                        zval*            items_array,
                                        enum RequestType unsubscribe_type,
                                        const char*      command_name) {
    if (items_array) {
        uint32_t      item_count = 0;
        zend_string** items      = pubsub_strings_from_array(Z_ARRVAL_P(items_array), &item_count);
        if (!items) {
            return false;
        }

        uint32_t       total_args = item_count + 1;
        uintptr_t*     args       = emalloc(total_args * sizeof(uintptr_t));
        unsigned long* args_len   = emalloc(total_args * sizeof(unsigned long));

        for (uint32_t i = 0; i < item_count; i++) {
            args[i]     = (uintptr_t) ZSTR_VAL(items[i]);
            args_len[i] = ZSTR_LEN(items[i]);
        }

        args[item_count]     = (uintptr_t) "0";
        args_len[item_count] = 1;

        struct CommandResult* result =
            pubsub_command(connection, unsubscribe_type, total_args, args, args_len);

        efree(args);
        efree(args_len);

        if (result) {
            if (result->command_error && result->command_error->command_error_message) {
                VALKEY_LOG_ERROR(command_name, result->command_error->command_error_message);
            }
            free_command_result(result);
        }

        // Update subscription set
        pubsub_callback_info* info = find_unsubscribe_target(connection, unsubscribe_type);
        if (info) {
            // Remove channels from subscribed set
            for (uint32_t i = 0; i < item_count; i++) {
                zend_hash_del(info->subscribed_channels, items[i]);
            }

            if (zend_hash_num_elements(info->subscribed_channels) == 0) {
                mutex_lock(&info->queue_mutex);
                info->is_active = false;
                cond_signal(&info->queue_cond);
                mutex_unlock(&info->queue_mutex);
            }
        }
        pubsub_strings_free(items, item_count);
    } else {
        uintptr_t     args[1]     = {(uintptr_t) "0"};
        unsigned long args_len[1] = {1};

        struct CommandResult* result =
            pubsub_command(connection, unsubscribe_type, 1, args, args_len);
        if (result) {
            if (result->command_error && result->command_error->command_error_message) {
                VALKEY_LOG_ERROR(command_name, result->command_error->command_error_message);
            }
            free_command_result(result);
        }

        // Update subscription set
        pubsub_callback_info* info = find_unsubscribe_target(connection, unsubscribe_type);
        if (info) {
            zend_hash_clean(info->subscribed_channels);
            mutex_lock(&info->queue_mutex);
            info->is_active = false;
            cond_signal(&info->queue_cond);
            mutex_unlock(&info->queue_mutex);
        }
    }
    return true;
}

// Subscribe implementation
void valkey_glide_subscribe_impl(INTERNAL_FUNCTION_PARAMETERS, const void* connection) {
    zval *    channels, *callback;
    zend_long timeout_ms = 0;

    ZEND_PARSE_PARAMETERS_START(2, 3)
    Z_PARAM_ARRAY(channels)
    Z_PARAM_ZVAL(callback)
    Z_PARAM_OPTIONAL
    Z_PARAM_LONG(timeout_ms)
    ZEND_PARSE_PARAMETERS_END();

    if (is_client_in_subscribe_mode((uintptr_t) connection)) {
        zend_throw_exception(get_valkey_glide_exception_ce(),
                             "Client is in subscribe mode. Only unsubscribe commands are allowed.",
                             0);
        RETURN_FALSE;
    }

    if (!zend_is_callable(callback, 0, NULL)) {
        zend_throw_exception(get_valkey_glide_exception_ce(), "Callback must be callable", 0);
        RETURN_FALSE;
    }

    execute_subscribe_command(connection,
                              channels,
                              timeout_ms,
                              REQUEST_TYPE_SUBSCRIBE,
                              REQUEST_TYPE_UNSUBSCRIBE,
                              "subscribe",
                              "Subscribe command failed",
                              return_value,
                              ZEND_THIS,
                              callback,
                              false);
}

// PSubscribe implementation
void valkey_glide_psubscribe_impl(INTERNAL_FUNCTION_PARAMETERS, const void* connection) {
    zval *    patterns, *callback;
    zend_long timeout_ms = 0;

    ZEND_PARSE_PARAMETERS_START(2, 3)
    Z_PARAM_ARRAY(patterns)
    Z_PARAM_ZVAL(callback)
    Z_PARAM_OPTIONAL
    Z_PARAM_LONG(timeout_ms)
    ZEND_PARSE_PARAMETERS_END();

    if (is_client_in_subscribe_mode((uintptr_t) connection)) {
        zend_throw_exception(get_valkey_glide_exception_ce(),
                             "Client is in subscribe mode. Only unsubscribe commands are allowed.",
                             0);
        RETURN_FALSE;
    }

    if (!zend_is_callable(callback, 0, NULL)) {
        VALKEY_LOG_ERROR("psubscribe", "Callback is not callable");
        zend_throw_exception(get_valkey_glide_exception_ce(), "Callback must be callable", 0);
        RETURN_FALSE;
    }

    /* TODO(#573): in 2.0 the PHPRedis order is the only one; drop the option and this notice */
    valkey_glide_object* valkey_glide =
        VALKEY_GLIDE_PHP_ZVAL_GET_OBJECT(valkey_glide_object, ZEND_THIS);
    bool phpredis_order = valkey_glide->psubscribe_phpredis;
    /* psubscribe([]) fails without subscribing, so it gets no notice */
    if (!phpredis_order && zend_hash_num_elements(Z_ARRVAL_P(patterns)) > 0) {
        php_error_docref(NULL,
                         E_DEPRECATED,
                         "The callback is called as ($client, $channel, $message, $pattern); set "
                         "OPT_PSUBSCRIBE_PHPREDIS_ORDER to get ($client, $pattern, $channel, "
                         "$message), the PHPRedis order and the default in 2.0");
        /* An error handler that throws on the notice stops the call before it subscribes */
        if (EG(exception)) {
            RETURN_FALSE;
        }
        /* The error handler may have closed the client, or closed it and connected again:
         * take the client the object has now, and check it again as the method did */
        connection = valkey_glide->glide_client;
        valkey_glide_call_adopt(valkey_glide);
        if (!connection) {
            zend_throw_exception(get_valkey_glide_exception_ce(), "Client not connected", 0);
            RETURN_FALSE;
        }
        valkey_glide_mark_connection_state_changed(valkey_glide);
        if (is_client_in_subscribe_mode((uintptr_t) connection)) {
            zend_throw_exception(
                get_valkey_glide_exception_ce(),
                "Client is in subscribe mode. Only unsubscribe commands are allowed.",
                0);
            RETURN_FALSE;
        }
        /* The handler may also have set the option the notice names */
        phpredis_order = valkey_glide->psubscribe_phpredis;
    }

    execute_subscribe_command(connection,
                              patterns,
                              timeout_ms,
                              REQUEST_TYPE_PSUBSCRIBE,
                              REQUEST_TYPE_PUNSUBSCRIBE,
                              "psubscribe",
                              "PSubscribe command failed",
                              return_value,
                              ZEND_THIS,
                              callback,
                              phpredis_order);
}

// SSubscribe implementation (sharded channels, cluster mode only)
void valkey_glide_ssubscribe_impl(INTERNAL_FUNCTION_PARAMETERS, const void* connection) {
    zval *    channels, *callback;
    zend_long timeout_ms = 0;

    ZEND_PARSE_PARAMETERS_START(2, 3)
    Z_PARAM_ARRAY(channels)
    Z_PARAM_ZVAL(callback)
    Z_PARAM_OPTIONAL
    Z_PARAM_LONG(timeout_ms)
    ZEND_PARSE_PARAMETERS_END();

    if (is_client_in_subscribe_mode((uintptr_t) connection)) {
        zend_throw_exception(get_valkey_glide_exception_ce(),
                             "Client is in subscribe mode. Only unsubscribe commands are allowed.",
                             0);
        RETURN_FALSE;
    }

    if (!zend_is_callable(callback, 0, NULL)) {
        VALKEY_LOG_ERROR("ssubscribe", "Callback is not callable");
        zend_throw_exception(get_valkey_glide_exception_ce(), "Callback must be callable", 0);
        RETURN_FALSE;
    }

    execute_subscribe_command(connection,
                              channels,
                              timeout_ms,
                              REQUEST_TYPE_SSUBSCRIBE,
                              REQUEST_TYPE_SUNSUBSCRIBE,
                              "ssubscribe",
                              "SSubscribe command failed",
                              return_value,
                              ZEND_THIS,
                              callback,
                              false);
}

// Unsubscribe implementation
void valkey_glide_unsubscribe_impl(INTERNAL_FUNCTION_PARAMETERS, const void* connection) {
    zval* channels = NULL;

    ZEND_PARSE_PARAMETERS_START(0, 1)
    Z_PARAM_OPTIONAL
    Z_PARAM_ARRAY_OR_NULL(channels)
    ZEND_PARSE_PARAMETERS_END();

    if (!execute_unsubscribe_command(
            connection, channels, REQUEST_TYPE_UNSUBSCRIBE, "unsubscribe")) {
        RETURN_FALSE;
    }

    RETVAL_TRUE;
}

// PUnsubscribe implementation
void valkey_glide_punsubscribe_impl(INTERNAL_FUNCTION_PARAMETERS, const void* connection) {
    zval* patterns = NULL;

    ZEND_PARSE_PARAMETERS_START(0, 1)
    Z_PARAM_OPTIONAL
    Z_PARAM_ARRAY_OR_NULL(patterns)
    ZEND_PARSE_PARAMETERS_END();

    if (!execute_unsubscribe_command(
            connection, patterns, REQUEST_TYPE_PUNSUBSCRIBE, "punsubscribe")) {
        RETURN_FALSE;
    }

    RETVAL_TRUE;
}

// SUnsubscribe implementation (sharded channels, cluster mode only)
void valkey_glide_sunsubscribe_impl(INTERNAL_FUNCTION_PARAMETERS, const void* connection) {
    zval* channels = NULL;

    ZEND_PARSE_PARAMETERS_START(0, 1)
    Z_PARAM_OPTIONAL
    Z_PARAM_ARRAY_OR_NULL(channels)
    ZEND_PARSE_PARAMETERS_END();

    if (!execute_unsubscribe_command(
            connection, channels, REQUEST_TYPE_SUNSUBSCRIBE, "sunsubscribe")) {
        RETURN_FALSE;
    }

    RETVAL_TRUE;
}

// Helper: Execute publish command (PUBLISH or SPUBLISH)
static void execute_publish_command(INTERNAL_FUNCTION_PARAMETERS,
                                    const void*      connection,
                                    enum RequestType publish_type,
                                    const char*      command_name,
                                    const char*      error_fallback,
                                    const char*      failure_msg) {
    zend_string *channel, *message;

    ZEND_PARSE_PARAMETERS_START(2, 2)
    Z_PARAM_STR(channel)
    Z_PARAM_STR(message)
    ZEND_PARSE_PARAMETERS_END();

    uintptr_t     args[2];
    unsigned long args_len[2];

    args[0]     = (uintptr_t) ZSTR_VAL(channel);
    args_len[0] = ZSTR_LEN(channel);
    args[1]     = (uintptr_t) ZSTR_VAL(message);
    args_len[1] = ZSTR_LEN(message);

    // Call FFI command
    struct CommandResult* result = pubsub_command(connection, publish_type, 2, args, args_len);

    if (result) {
        if (result->response && !result->command_error) {
            if (result->response->response_type == Int) {
                RETVAL_LONG(result->response->int_value);
            } else {
                VALKEY_LOG_ERROR(command_name, "Unexpected response type from publish command");
                RETVAL_LONG(0);
            }
        } else {
            const char* error_msg =
                result->command_error && result->command_error->command_error_message
                    ? result->command_error->command_error_message
                    : error_fallback;
            VALKEY_LOG_ERROR(command_name, error_msg);
            zend_throw_exception(get_valkey_glide_exception_ce(), error_msg, 0);
            RETVAL_FALSE;
        }
        free_command_result(result);
    } else {
        VALKEY_LOG_ERROR(command_name, failure_msg);
        zend_throw_exception(get_valkey_glide_exception_ce(), failure_msg, 0);
        RETVAL_FALSE;
    }
}

// Publish implementation
void valkey_glide_publish_impl(INTERNAL_FUNCTION_PARAMETERS, const void* connection) {
    execute_publish_command(INTERNAL_FUNCTION_PARAM_PASSTHRU,
                            connection,
                            REQUEST_TYPE_PUBLISH,
                            "publish",
                            "Publish failed",
                            "Publish command failed");
}

// SPublish implementation (sharded channels, cluster mode only)
void valkey_glide_spublish_impl(INTERNAL_FUNCTION_PARAMETERS, const void* connection) {
    execute_publish_command(INTERNAL_FUNCTION_PARAM_PASSTHRU,
                            connection,
                            REQUEST_TYPE_SPUBLISH,
                            "spublish",
                            "SPublish failed",
                            "SPublish command failed");
}

// C callback handler for FFI - called from Rust
void valkey_glide_pubsub_callback(uintptr_t      client_adapter_ptr,
                                  enum PushKind  kind,
                                  const uint8_t* message,
                                  int64_t        message_len,
                                  const uint8_t* channel,
                                  int64_t        channel_len,
                                  const uint8_t* pattern,
                                  int64_t        pattern_len) {
    /* Runs on a GLIDE thread. Inactive entries are removed by their PHP thread */
    pubsub_callback_handler(client_adapter_ptr,
                            (int) kind,
                            message,
                            message_len,
                            channel,
                            channel_len,
                            pattern,
                            pattern_len);
}


// Request shutdown: drop the callbacks this request registered (their memory
// is released with the request). Other threads' entries stay (ZTS).
void valkey_glide_pubsub_request_shutdown(void) {
    if (!pubsub_callbacks_initialized) {
        return;
    }
    pubsub_callbacks_after_fork();
    uintptr_t             self  = current_thread_id();
    pubsub_callback_info* owned = NULL; /* removed entries, linked via next_removed */

    mutex_lock(&pubsub_callbacks_mutex);
    zend_string* key;
    void*        ptr;
    ZEND_HASH_FOREACH_STR_KEY_PTR(&pubsub_callbacks, key, ptr) {
        pubsub_callback_info* info = (pubsub_callback_info*) ptr;
        if (info && info->owner_thread == self) {
            info->next_removed = owned;
            owned              = info;
            zend_hash_del(&pubsub_callbacks, key);
        }
    }
    ZEND_HASH_FOREACH_END();
    mutex_unlock(&pubsub_callbacks_mutex);

    /* Entries of clients closed in a callback that a bailout abandoned */
    while (pubsub_detached) {
        pubsub_callback_info* next    = pubsub_detached->next_removed;
        pubsub_detached->next_removed = owned;
        owned                         = pubsub_detached;
        pubsub_detached               = next;
    }

    /* Free outside the mutex: releasing the callback can run PHP code */
    while (owned) {
        pubsub_callback_info* next = owned->next_removed;
        cleanup_callback_info(owned);
        owned = next;
    }
}

// Module shutdown: every request has ended, so the table is empty
void valkey_glide_pubsub_shutdown(void) {
    if (pubsub_callbacks_initialized) {
        /* In a forked child, drop the parent's entries and lock state first */
        pubsub_callbacks_after_fork();
        /* Clear the flag first so nothing looks entries up while the table
         * is being destroyed */
        pubsub_callbacks_initialized = false;
        zend_hash_destroy(&pubsub_callbacks);
        mutex_destroy(&pubsub_callbacks_mutex);
    }
}
