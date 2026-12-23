/** Copyright Valkey GLIDE Project Contributors - SPDX-Identifier: Apache-2.0 */
#ifndef VALKEY_GLIDE_CREDENTIAL_PROVIDER_H
#define VALKEY_GLIDE_CREDENTIAL_PROVIDER_H

#include <stdbool.h>
#include <stdint.h>

#include "include/glide_bindings.h"
#include "php.h"

/* Key of the PHP callable inside the iamConfig array */
#define VALKEY_GLIDE_IAM_CONFIG_CREDENTIAL_PROVIDER "credentialProvider"

/* Largest accepted size of one credential field, and of all three together (the core's limit) */
#define VALKEY_GLIDE_CREDENTIAL_MAX_BYTES (1024 * 1024)
/* Largest accepted size of accessKeyId and sessionToken together once URL-encoded. The core signs
 * them into a URL, which the http crate limits to 65,534 bytes (the signer panics above it); the
 * rest is left for the host, user name and the other query parameters */
#define VALKEY_GLIDE_CREDENTIAL_MAX_SIGNED_BYTES (60 * 1024)

/*
 * A custom IAM credential provider: a PHP callable returning
 * ['accessKeyId' => string, 'secretAccessKey' => string,
 *  'sessionToken' => ?string, 'expiresAt' => ?int (Unix epoch milliseconds)].
 *
 * The core asks for credentials on its own threads, where PHP code must not
 * run. So the callable only runs on the PHP thread that created the client, and
 * its last result is kept as a snapshot in a process-global registry that
 * valkey_glide_credential_callback() serves without touching Zend. The PHP
 * thread renews the snapshot before core calls once it is due, and in
 * refreshIamToken().
 */
typedef struct valkey_glide_credential_provider valkey_glide_credential_provider_t;

/*
 * Call the callable, validate its result and register the snapshot.
 * Returns NULL with a ValkeyGlideException pending on failure.
 * refresh_interval_seconds is the iamConfig value; 0 means the core's default.
 */
valkey_glide_credential_provider_t* valkey_glide_credential_provider_create(
    zval* callable, int refresh_interval_seconds);

/* The client_id to pass to create_client_with_credential_provider() */
uintptr_t valkey_glide_credential_provider_id(const valkey_glide_credential_provider_t* provider);

/* Add the callable the provider holds, and the object it was resolved to, to the client's
 * get_gc buffer, so PHP can collect a client that its own callable references. NULL adds nothing */
void valkey_glide_credential_provider_gc(valkey_glide_credential_provider_t* provider,
                                         zend_get_gc_buffer*                 buffer);

/*
 * Call the callable now and replace the snapshot. The callable runs as resolved when the provider
 * was created, so it keeps the scope of the code that connected. A provider whose callable is
 * still running, for example suspended in another Fiber, is not called again. With throw_on_error
 * a failure throws ValkeyGlideException; otherwise the failure is logged, the exception is cleared
 * (unless the callable called exit()) and the previous snapshot stays. Returns whether a new
 * snapshot was installed. The provider may have been freed on return when the callable closed its
 * client.
 */
bool valkey_glide_credential_provider_fetch(valkey_glide_credential_provider_t* provider,
                                            bool                                throw_on_error);

/*
 * Before a core call: renew the snapshot of the provider of the client that
 * owns glide_client if it is due. Never throws. Costs one compare when this
 * thread has no provider. Returns false when the callable called exit(): the
 * caller then skips the core call and returns.
 */
bool valkey_glide_credential_refresh_if_due(const void* glide_client);

/* Whether the client that owns glide_client has a provider whose callable can still run, so a
 * long wait must wake up to renew its snapshot. */
bool valkey_glide_credential_client_has_provider(const void* glide_client);

/* The provider now belongs to a client, which frees it with valkey_glide_credential_provider_free()
 */
void valkey_glide_credential_provider_set_owned(valkey_glide_credential_provider_t* provider);

/*
 * Remove the snapshot from the registry (a later core call gets no credentials)
 * and free the provider. PHP thread only. Safe to call with NULL.
 */
void valkey_glide_credential_provider_free(valkey_glide_credential_provider_t* provider);

/*
 * Whether a provider callable is running in the current Fiber. A client closed
 * from inside one is closed after the core call that was about to run, like one
 * closed inside an address resolver callable. A callable suspended in another
 * Fiber does not count.
 */
bool valkey_glide_credential_in_callable(void);

/* RSHUTDOWN: release this thread's callables and close their snapshots. A
 * provider is freed when its client is, or here if no client owns it. */
void valkey_glide_credential_request_shutdown(void);

/*
 * The CredentialProviderCallback the core calls on its own threads. Serves the
 * snapshot registered under client_id and never touches Zend.
 * Returns 1 on success, 2 when a buffer is too small (all three lengths set,
 * nothing written), 0 when there is no usable snapshot.
 */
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
                                         int64_t*   expires_at_epoch_millis);

#endif /* VALKEY_GLIDE_CREDENTIAL_PROVIDER_H */
