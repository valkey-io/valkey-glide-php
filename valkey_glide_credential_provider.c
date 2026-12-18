/** Copyright Valkey GLIDE Project Contributors - SPDX-Identifier: Apache-2.0 */

#include "valkey_glide_credential_provider.h"

#include <pthread.h>
#include <stdatomic.h>
#include <stdlib.h>
#include <string.h>
#include <sys/time.h>
#include <time.h>
#include <unistd.h>

#include "common.h"
#include "logger.h"
#include "valkey_glide_prefix.h"
#include "zend_exceptions.h"

zend_class_entry* get_valkey_glide_exception_ce(void);

/* The core's default IAM token refresh interval */
#define DEFAULT_REFRESH_INTERVAL_MS (300 * 1000)
/* Shortest time between two calls of a callable from refresh_if_due(). It doubles with each
 * failed call in a row, up to MAX_REFRESH_GAP_MS, so a provider that is down and slow does not
 * delay every command */
#define MIN_REFRESH_GAP_MS 1000
#define MAX_REFRESH_GAP_MS (30 * 1000)

#define EXPIRED_ERROR                                                                       \
    "credentialProvider result: the credentials have already expired (expiresAt is a Unix " \
    "time in milliseconds)"

/* ====================================================================
 * SNAPSHOT REGISTRY (process-global, read by core threads)
 * ==================================================================== */

/* The credentials the core gets for one provider. Plain malloc memory, so a
 * core thread can read it after the request that made it has ended. */
typedef struct credential_entry {
    uintptr_t                id;
    char*                    access_key_id;
    size_t                   access_key_id_len;
    char*                    secret_access_key;
    size_t                   secret_access_key_len;
    char*                    session_token; /* NULL if none */
    size_t                   session_token_len;
    int64_t                  expires_at_ms; /* Unix epoch ms, 0 if none */
    struct credential_entry* next;
} credential_entry_t;

static pthread_mutex_t     registry_mutex     = PTHREAD_MUTEX_INITIALIZER;
static credential_entry_t* registry           = NULL;
static atomic_uintptr_t    next_provider_id   = 1;
static pthread_once_t      fork_handlers_once = PTHREAD_ONCE_INIT;

/* Clear a credential buffer so the secret does not stay in memory */
static void secret_clear(char* secret, size_t len) {
    if (secret) {
        ZEND_SECURE_ZERO(secret, len);
    }
}

/* Free a credential buffer, clearing it first */
static void secret_free(char* secret, size_t len) {
    secret_clear(secret, len);
    free(secret);
}

static void entry_free(credential_entry_t* entry) {
    if (!entry) {
        return;
    }
    secret_free(entry->access_key_id, entry->access_key_id_len);
    secret_free(entry->secret_access_key, entry->secret_access_key_len);
    secret_free(entry->session_token, entry->session_token_len);
    free(entry);
}

/* fork() holds the registry lock, so the child never inherits it held by a core thread that
 * does not exist in the child */
static void registry_fork_prepare(void) {
    pthread_mutex_lock(&registry_mutex);
}

static void registry_fork_parent(void) {
    pthread_mutex_unlock(&registry_mutex);
}

/* The child gets the registry as it was in the parent. Its entries belong to clients the child
 * never uses, so they are not freed, but their secrets are cleared. */
static void registry_fork_child(void) {
    for (credential_entry_t* entry = registry; entry; entry = entry->next) {
        secret_clear(entry->access_key_id, entry->access_key_id_len);
        secret_clear(entry->secret_access_key, entry->secret_access_key_len);
        secret_clear(entry->session_token, entry->session_token_len);
    }
    registry = NULL;
    pthread_mutex_unlock(&registry_mutex);
}

static void registry_install_fork_handlers(void) {
    pthread_atfork(registry_fork_prepare, registry_fork_parent, registry_fork_child);
}

/* PHP thread only, before using the registry */
static void registry_prepare(void) {
    pthread_once(&fork_handlers_once, registry_install_fork_handlers);
}

/* Must hold registry_mutex */
static credential_entry_t** registry_find(uintptr_t id) {
    credential_entry_t** link = &registry;
    while (*link && (*link)->id != id) {
        link = &(*link)->next;
    }
    return link;
}

static int64_t wall_clock_ms(void) {
    struct timeval now;
    gettimeofday(&now, NULL);
    return (int64_t) now.tv_sec * 1000 + now.tv_usec / 1000;
}

/* Install entry as the snapshot of entry->id and free the one it replaces. Returns false and
 * keeps the current snapshot if entry has expired by now: checked under the lock, as the core
 * reads it, so an expired snapshot never replaces a valid one */
static bool registry_store(credential_entry_t* entry) {
    registry_prepare();
    pthread_mutex_lock(&registry_mutex);
    if (entry->expires_at_ms > 0 && entry->expires_at_ms <= wall_clock_ms()) {
        pthread_mutex_unlock(&registry_mutex);
        return false;
    }
    credential_entry_t** link = registry_find(entry->id);
    credential_entry_t*  old  = *link;
    entry->next               = old ? old->next : NULL;
    *link                     = entry;
    pthread_mutex_unlock(&registry_mutex);
    entry_free(old);
    return true;
}

static void registry_remove(uintptr_t id) {
    registry_prepare();
    pthread_mutex_lock(&registry_mutex);
    credential_entry_t** link = registry_find(id);
    credential_entry_t*  old  = *link;
    if (old) {
        *link = old->next;
    }
    pthread_mutex_unlock(&registry_mutex);
    entry_free(old);
}

static int64_t monotonic_ms(void) {
    struct timespec now;
    clock_gettime(CLOCK_MONOTONIC, &now);
    return (int64_t) now.tv_sec * 1000 + now.tv_nsec / 1000000;
}

uint8_t valkey_glide_credential_callback(uintptr_t  client_id,
                                         uint8_t*   access_key_id_buf,
                                         uintptr_t  access_key_id_buf_len,
                                         uintptr_t* access_key_id_len,
                                         uint8_t*   secret_access_key_buf,
                                         uintptr_t  secret_access_key_buf_len,
                                         uintptr_t* secret_access_key_len,
                                         uint8_t*   session_token_buf,
                                         uintptr_t  session_token_buf_len,
                                         uintptr_t* session_token_len,
                                         int64_t*   expires_at_epoch_millis) {
    /* Runs on a core thread: no Zend calls here */
    uint8_t status = 0;
    pthread_mutex_lock(&registry_mutex);
    credential_entry_t* entry = *registry_find(client_id);
    if (entry && (entry->expires_at_ms <= 0 || wall_clock_ms() < entry->expires_at_ms)) {
        *access_key_id_len     = entry->access_key_id_len;
        *secret_access_key_len = entry->secret_access_key_len;
        *session_token_len     = entry->session_token_len;
        if (entry->access_key_id_len <= access_key_id_buf_len &&
            entry->secret_access_key_len <= secret_access_key_buf_len &&
            entry->session_token_len <= session_token_buf_len) {
            memcpy(access_key_id_buf, entry->access_key_id, entry->access_key_id_len);
            memcpy(secret_access_key_buf, entry->secret_access_key, entry->secret_access_key_len);
            if (entry->session_token_len > 0) {
                memcpy(session_token_buf, entry->session_token, entry->session_token_len);
            }
            *expires_at_epoch_millis = entry->expires_at_ms;
            status                   = 1;
        } else {
            /* The core retries once with buffers of the full size limit */
            status = 2;
        }
    }
    pthread_mutex_unlock(&registry_mutex);
    return status;
}

/* ====================================================================
 * PROVIDERS (PHP thread)
 * ==================================================================== */

struct valkey_glide_credential_provider {
    uintptr_t id;
    zval      callable;
    bool      has_callable; /* false after request shutdown released it */
    bool      in_call;      /* the callable is running */
    bool      free_pending; /* freed while the callable ran: free when it returns */
    bool      listed;       /* in this thread's provider list */
    bool      owned;        /* held by a client, which frees it; else request shutdown does */
    int64_t   interval_ms;
    int64_t   last_attempt_ms; /* monotonic */
    int64_t   last_success_ms; /* monotonic */
    int64_t   last_warning_ms; /* monotonic, of the last renewal failure logged; 0 if none */
    int       failures;        /* renewals before a command that failed in a row */
    int64_t   expires_at_ms;   /* of the current snapshot, Unix epoch ms, 0 if none */
    /* A parsed result not yet installed, freed at request shutdown after a bailout */
    struct credential_entry*                 candidate;
    pid_t                                    pid;
    struct valkey_glide_credential_provider* next;
};

/* Providers created by this thread whose callable is still held */
ZEND_TLS valkey_glide_credential_provider_t* thread_providers = NULL;
/* Provider callables running on this thread */
ZEND_TLS int callable_depth = 0;

bool valkey_glide_credential_in_callable(void) {
    return callable_depth > 0;
}

uintptr_t valkey_glide_credential_provider_id(const valkey_glide_credential_provider_t* provider) {
    return provider->id;
}

zval* valkey_glide_credential_provider_callable(valkey_glide_credential_provider_t* provider) {
    return provider && provider->has_callable ? &provider->callable : NULL;
}

static void provider_unlist(valkey_glide_credential_provider_t* provider) {
    if (!provider->listed) {
        return;
    }
    valkey_glide_credential_provider_t** link = &thread_providers;
    while (*link && *link != provider) {
        link = &(*link)->next;
    }
    if (*link) {
        *link = provider->next;
    }
    provider->next   = NULL;
    provider->listed = false;
}

static char* copy_field(zval* value) {
    char* copy = malloc(Z_STRLEN_P(value) + 1);
    if (copy) {
        memcpy(copy, Z_STRVAL_P(value), Z_STRLEN_P(value));
        copy[Z_STRLEN_P(value)] = '\0';
    }
    return copy;
}

/* Decode the UTF-8 sequence at the start of s. Returns its length, or 0 if it is not valid
 * UTF-8 (truncated, overlong, a surrogate or above U+10FFFF), as Rust's str::from_utf8 */
static size_t utf8_decode(const unsigned char* s, size_t len, uint32_t* code_point) {
    if (s[0] < 0x80) {
        *code_point = s[0];
        return 1;
    }
    size_t   size;
    uint32_t min;
    if ((s[0] & 0xE0) == 0xC0) {
        size        = 2;
        min         = 0x80;
        *code_point = s[0] & 0x1F;
    } else if ((s[0] & 0xF0) == 0xE0) {
        size        = 3;
        min         = 0x800;
        *code_point = s[0] & 0x0F;
    } else if ((s[0] & 0xF8) == 0xF0) {
        size        = 4;
        min         = 0x10000;
        *code_point = s[0] & 0x07;
    } else {
        return 0;
    }
    if (len < size) {
        return 0;
    }
    for (size_t index = 1; index < size; index++) {
        if ((s[index] & 0xC0) != 0x80) {
            return 0;
        }
        *code_point = (*code_point << 6) | (s[index] & 0x3F);
    }
    if (*code_point < min || *code_point > 0x10FFFF ||
        (*code_point >= 0xD800 && *code_point <= 0xDFFF)) {
        return 0;
    }
    return size;
}

/* Unicode White_Space, which the core's str::trim() removes */
static bool is_unicode_space(uint32_t code_point) {
    return (code_point >= 0x09 && code_point <= 0x0D) || code_point == 0x20 || code_point == 0x85 ||
           code_point == 0xA0 || code_point == 0x1680 ||
           (code_point >= 0x2000 && code_point <= 0x200A) || code_point == 0x2028 ||
           code_point == 0x2029 || code_point == 0x202F || code_point == 0x205F ||
           code_point == 0x3000;
}

typedef enum { FIELD_OK, FIELD_NOT_UTF8, FIELD_BLANK } field_check_t;

/* Check a string field the way the core does: valid UTF-8, and blank if it trims to nothing */
static field_check_t check_field(zval* value) {
    const unsigned char* bytes = (const unsigned char*) Z_STRVAL_P(value);
    size_t               len   = Z_STRLEN_P(value);
    bool                 blank = true;
    for (size_t index = 0; index < len;) {
        uint32_t code_point;
        size_t   size = utf8_decode(bytes + index, len - index, &code_point);
        if (!size) {
            return FIELD_NOT_UTF8;
        }
        blank = blank && is_unicode_space(code_point);
        index += size;
    }
    return blank ? FIELD_BLANK : FIELD_OK;
}

/* Validate the callable's return value and copy it into a new entry. Returns an
 * error message, or NULL with *out set. Messages never contain credential values. */
static const char* parse_result(zval* result, uintptr_t id, credential_entry_t** out) {
    /* The callable may return by reference */
    ZVAL_DEREF(result);
    if (Z_TYPE_P(result) != IS_ARRAY) {
        return "credentialProvider must return an array";
    }
    HashTable* result_ht = Z_ARRVAL_P(result);

    zval* access_key_id = zend_hash_str_find_deref(result_ht, "accessKeyId", strlen("accessKeyId"));
    if (!access_key_id || Z_TYPE_P(access_key_id) != IS_STRING) {
        return "credentialProvider result: accessKeyId must be a non-blank string";
    }
    zval* secret_access_key =
        zend_hash_str_find_deref(result_ht, "secretAccessKey", strlen("secretAccessKey"));
    if (!secret_access_key || Z_TYPE_P(secret_access_key) != IS_STRING) {
        return "credentialProvider result: secretAccessKey must be a non-blank string";
    }
    zval* session_token =
        zend_hash_str_find_deref(result_ht, "sessionToken", strlen("sessionToken"));
    if (session_token && Z_TYPE_P(session_token) == IS_NULL) {
        session_token = NULL;
    }
    if (session_token && Z_TYPE_P(session_token) != IS_STRING) {
        return "credentialProvider result: sessionToken must be a string or null";
    }
    zval* expires_at = zend_hash_str_find_deref(result_ht, "expiresAt", strlen("expiresAt"));
    if (expires_at && Z_TYPE_P(expires_at) != IS_NULL && Z_TYPE_P(expires_at) != IS_LONG) {
        return "credentialProvider result: expiresAt must be an integer or null";
    }

    /* Before the content checks, which read every byte */
    size_t session_token_len = session_token ? Z_STRLEN_P(session_token) : 0;
    if (Z_STRLEN_P(access_key_id) > VALKEY_GLIDE_CREDENTIAL_MAX_BYTES ||
        Z_STRLEN_P(secret_access_key) > VALKEY_GLIDE_CREDENTIAL_MAX_BYTES ||
        session_token_len > VALKEY_GLIDE_CREDENTIAL_MAX_BYTES ||
        Z_STRLEN_P(access_key_id) + Z_STRLEN_P(secret_access_key) + session_token_len >
            VALKEY_GLIDE_CREDENTIAL_MAX_BYTES) {
        return "credentialProvider result: the credentials exceed 1 MiB";
    }

    switch (check_field(access_key_id)) {
        case FIELD_BLANK:
            return "credentialProvider result: accessKeyId must be a non-blank string";
        case FIELD_NOT_UTF8:
            return "credentialProvider result: accessKeyId must be valid UTF-8";
        case FIELD_OK:
            break;
    }
    switch (check_field(secret_access_key)) {
        case FIELD_BLANK:
            return "credentialProvider result: secretAccessKey must be a non-blank string";
        case FIELD_NOT_UTF8:
            return "credentialProvider result: secretAccessKey must be valid UTF-8";
        case FIELD_OK:
            break;
    }
    if (session_token && check_field(session_token) == FIELD_NOT_UTF8) {
        return "credentialProvider result: sessionToken must be valid UTF-8";
    }

    int64_t expires_at_ms = 0; /* none */
    if (expires_at && Z_TYPE_P(expires_at) == IS_LONG) {
        if (Z_LVAL_P(expires_at) <= 0) {
            return "credentialProvider result: expiresAt must be a Unix time in milliseconds, or "
                   "null for no expiry";
        }
        if ((int64_t) Z_LVAL_P(expires_at) <= wall_clock_ms()) {
            return EXPIRED_ERROR;
        }
        expires_at_ms = (int64_t) Z_LVAL_P(expires_at);
    }

    credential_entry_t* entry = calloc(1, sizeof(*entry));
    if (!entry) {
        return "credentialProvider: out of memory";
    }
    entry->id                    = id;
    entry->access_key_id         = copy_field(access_key_id);
    entry->access_key_id_len     = Z_STRLEN_P(access_key_id);
    entry->secret_access_key     = copy_field(secret_access_key);
    entry->secret_access_key_len = Z_STRLEN_P(secret_access_key);
    if (session_token_len > 0) {
        entry->session_token     = copy_field(session_token);
        entry->session_token_len = session_token_len;
    }
    entry->expires_at_ms = expires_at_ms;
    if (!entry->access_key_id || !entry->secret_access_key ||
        (session_token_len > 0 && !entry->session_token)) {
        entry_free(entry);
        return "credentialProvider: out of memory";
    }
    *out = entry;
    return NULL;
}

static void provider_free_now(valkey_glide_credential_provider_t* provider) {
    provider_unlist(provider);
    registry_remove(provider->id);
    entry_free(provider->candidate);
    zval callable;
    ZVAL_UNDEF(&callable);
    if (provider->has_callable) {
        ZVAL_COPY_VALUE(&callable, &provider->callable);
        provider->has_callable = false;
    }
    pefree(provider, 1);
    /* Last: releasing the callable can run PHP code */
    zval_ptr_dtor(&callable);
}

/* Whether the pending exception ends the script (exit(), die() or another engine exit), so it
 * must not be cleared */
static bool script_is_exiting(void) {
    return EG(exception) &&
           (zend_is_unwind_exit(EG(exception)) || zend_is_graceful_exit(EG(exception)));
}

/* A renewal before a command failed: log it at most once per refresh interval. error never
 * contains credential values */
static void log_renewal_failure(valkey_glide_credential_provider_t* provider,
                                const char*                         error,
                                const char*                         exception_class) {
    int64_t now = monotonic_ms();
    if (provider->last_warning_ms && now - provider->last_warning_ms < provider->interval_ms) {
        return;
    }
    provider->last_warning_ms = now;
    VALKEY_LOG_WARN_FMT("credential_provider",
                        "Renewal failed, keeping the previous credentials: %s%s%s%s",
                        error,
                        exception_class ? " (" : "",
                        exception_class ? exception_class : "",
                        exception_class ? ")" : "");
}

bool valkey_glide_credential_provider_fetch(valkey_glide_credential_provider_t* provider,
                                            bool                                throw_on_error) {
    if (!provider->has_callable || provider->in_call) {
        if (throw_on_error) {
            zend_throw_exception(
                get_valkey_glide_exception_ce(), "credentialProvider cannot be called now", 0);
        }
        return false;
    }

    provider->last_attempt_ms = monotonic_ms();
    /* Both stay set until the last step that can run PHP code (destroying the result, the
     * exception or the callable), so a close there is deferred and the provider and the handle
     * of a pending command stay valid */
    provider->in_call = true;
    callable_depth++;
    zval retval;
    ZVAL_UNDEF(&retval);
    int call_result = call_user_function(NULL, NULL, &provider->callable, &retval, 0, NULL);

    const char*         error = NULL;
    credential_entry_t* entry = NULL;
    if (EG(exception)) {
        error = "credentialProvider threw an exception";
    } else if (call_result != SUCCESS || Z_ISUNDEF(retval)) {
        error = "credentialProvider could not be called";
    } else {
        error = parse_result(&retval, provider->id, &entry);
    }
    provider->candidate = entry;
    zval_ptr_dtor(&retval);
    provider->candidate = NULL;
    /* A destructor of the result (e.g. an extra object in it) can throw */
    if (!error && EG(exception)) {
        error = "credentialProvider threw an exception";
    }

    bool installed = false;
    if (!error && !provider->free_pending) {
        /* A destructor can also take long enough for the credentials to expire */
        int64_t expires_at_ms = entry->expires_at_ms;
        if (registry_store(entry)) {
            provider->expires_at_ms = expires_at_ms;
            /* From now, not from the start of the call: a slow provider would otherwise be
             * due again as soon as it returns */
            provider->last_success_ms = monotonic_ms();
            provider->failures        = 0;
            installed                 = true;
        } else {
            entry_free(entry);
            error = EXPIRED_ERROR;
        }
    } else {
        entry_free(entry);
    }

    /* exit() inside the callable stays pending, so the script stops */
    if (error && !script_is_exiting()) {
        if (throw_on_error) {
            /* Chains the callable's exception, if any, as the previous one */
            zend_throw_exception(get_valkey_glide_exception_ce(), error, 0);
        } else {
            /* The class name only: a message could hold anything the provider read */
            log_renewal_failure(
                provider, error, EG(exception) ? ZSTR_VAL(EG(exception)->ce->name) : NULL);
            if (provider->failures < 16) {
                provider->failures++;
            }
            /* The wait before the next call counts from the end of this one */
            provider->last_attempt_ms = monotonic_ms();
            /* Releasing an exception can run a destructor that throws another one. A renewal
             * failure never reaches the command, so drop them all */
            while (EG(exception) && !script_is_exiting()) {
                zend_clear_exception();
            }
        }
    }
    if (provider->free_pending) {
        provider_free_now(provider);
    } else {
        provider->in_call = false;
        /* The minimum wait before the next call counts from the end of this one */
        provider->last_attempt_ms = monotonic_ms();
    }
    /* Releasing the callable can run its destructor, which can throw. The provider is gone
     * here, and callable_depth still defers closes */
    while (!throw_on_error && EG(exception) && !script_is_exiting()) {
        zend_clear_exception();
    }
    callable_depth--;
    return installed;
}

valkey_glide_credential_provider_t* valkey_glide_credential_provider_create(
    zval* callable, int refresh_interval_seconds) {
    if (!zend_is_callable(callable, 0, NULL)) {
        zend_throw_exception(
            get_valkey_glide_exception_ce(), "iamConfig credentialProvider must be callable", 0);
        return NULL;
    }

    valkey_glide_credential_provider_t* provider = pecalloc(1, sizeof(*provider), 1);
    provider->id                                 = atomic_fetch_add(&next_provider_id, 1);
    provider->interval_ms = refresh_interval_seconds > 0 ? (int64_t) refresh_interval_seconds * 1000
                                                         : DEFAULT_REFRESH_INTERVAL_MS;
    provider->pid         = getpid();
    ZVAL_COPY(&provider->callable, callable);
    provider->has_callable = true;
    provider->next         = thread_providers;
    provider->listed       = true;
    thread_providers       = provider;

    if (!valkey_glide_credential_provider_fetch(provider, true)) {
        valkey_glide_credential_provider_free(provider);
        return NULL;
    }
    return provider;
}

static bool provider_is_due(const valkey_glide_credential_provider_t* provider) {
    int64_t now = monotonic_ms();
    int64_t gap = MIN_REFRESH_GAP_MS;
    for (int failure = 0; failure < provider->failures && gap < MAX_REFRESH_GAP_MS; failure++) {
        gap *= 2;
    }
    if (now - provider->last_attempt_ms < (gap < MAX_REFRESH_GAP_MS ? gap : MAX_REFRESH_GAP_MS)) {
        return false;
    }
    /* Half the interval, so the core's refresh tick signs with recent credentials */
    if (now - provider->last_success_ms >= provider->interval_ms / 2) {
        return true;
    }
    return provider->expires_at_ms > 0 &&
           provider->expires_at_ms - wall_clock_ms() <= provider->interval_ms;
}

bool valkey_glide_credential_refresh_if_due(const void* glide_client) {
    if (!thread_providers) {
        return true;
    }
    valkey_glide_object* valkey_glide = valkey_glide_prefix_find_object(glide_client);
    if (!valkey_glide || !valkey_glide->credential_provider) {
        return true;
    }
    valkey_glide_credential_provider_t* provider = valkey_glide->credential_provider;
    /* With an exception pending, the callable would not run and the failure path would clear
     * that exception */
    if (!provider->has_callable || provider->in_call || provider->pid != getpid() ||
        EG(exception) || !provider_is_due(provider)) {
        return true;
    }
    /* A failure keeps the previous snapshot */
    valkey_glide_credential_provider_fetch(provider, false);
    return !script_is_exiting();
}

bool valkey_glide_credential_client_has_provider(const void* glide_client) {
    if (!thread_providers) {
        return false;
    }
    valkey_glide_object* valkey_glide = valkey_glide_prefix_find_object(glide_client);
    return valkey_glide && valkey_glide->credential_provider &&
           valkey_glide->credential_provider->has_callable &&
           valkey_glide->credential_provider->pid == getpid();
}

void valkey_glide_credential_provider_set_owned(valkey_glide_credential_provider_t* provider) {
    provider->owned = true;
}

void valkey_glide_credential_provider_free(valkey_glide_credential_provider_t* provider) {
    if (!provider) {
        return;
    }
    if (provider->in_call) {
        provider->free_pending = true;
        return;
    }
    provider_free_now(provider);
}

void valkey_glide_credential_request_shutdown(void) {
    /* Releasing a callable can run PHP code that frees another provider */
    while (thread_providers) {
        valkey_glide_credential_provider_t* provider = thread_providers;
        provider_unlist(provider);
        registry_remove(provider->id);
        /* A bailout (fatal error, timeout) inside the callable skipped the end of fetch(), and
         * one during connect() can leave a provider no client owns */
        provider->in_call = false;
        entry_free(provider->candidate);
        provider->candidate = NULL;
        if (provider->free_pending || !provider->owned) {
            provider_free_now(provider);
            continue;
        }
        if (provider->has_callable) {
            zval callable;
            ZVAL_COPY_VALUE(&callable, &provider->callable);
            provider->has_callable = false;
            /* Can free this provider (its client is freed) or others */
            zval_ptr_dtor(&callable);
        }
    }
    callable_depth = 0;
}
