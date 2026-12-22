/*
 * The client core of Bånder for apps in other languages.
 *
 * An app fills a baander_platform with its own networking, storage, keys and clocks and creates a
 * client with it. It then starts operations and watches states by name, and gets their values as JSON
 * through one stream of events.
 *
 * The core works inside baander_client_run() only, which the app calls when wake_at() asked for it.
 * Every other function takes a note and returns, so an app may call it from inside a callback.
 *
 * All functions of a client are called on one thread, and the core calls the app back on it.
 *
 * Text is UTF-8. Text and bytes come with their size and without a zero at the end. What the core
 * passes to a callback is valid until the callback returns, and the core copies what it is given.
 */
#ifndef BAANDER_CLIENT_H
#define BAANDER_CLIENT_H

#include <stddef.h>
#include <stdint.h>

#ifdef __cplusplus
extern "C" {
#endif

/** Grows when an app has to change with this header. */
#define BAANDER_CLIENT_INTERFACE 1
int32_t baander_client_interface(void);

typedef struct baander_client baander_client;

typedef struct baander_bytes
{
    const void *data;
    size_t size;
} baander_bytes;

/** Takes the answer of a callback that returns text or bytes. */
typedef struct baander_output baander_output;
/** Adds to the answer. Allowed only inside the callback that got the output. */
void baander_output_write(baander_output *output, baander_bytes bytes);

/** How something ended. */
enum
{
    BAANDER_DONE = 0,
    /** There is no such entry, key, request or connection, or not any more. */
    BAANDER_MISSING = 1,
    /** A callback writes the reason to its output, in words for a person. */
    BAANDER_FAILED = 2
};

/** Why a request got no whole answer. */
enum
{
    BAANDER_HTTP_COMPLETE = 0,
    /** No network, no such host, nobody listening, or a certificate that is not trusted. */
    BAANDER_HTTP_UNREACHABLE = 1,
    BAANDER_HTTP_TIMED_OUT = 2,
    /** The connection ended inside the answer. */
    BAANDER_HTTP_INTERRUPTED = 3,
    /** The answer breaks its protocol. */
    BAANDER_HTTP_INVALID = 4
};

typedef struct baander_header
{
    baander_bytes name;
    baander_bytes value;
} baander_header;

typedef struct baander_http_request
{
    size_t size;
    baander_bytes method;
    baander_bytes url;
    const baander_header *headers;
    size_t header_count;
    baander_bytes body;
    /** 0: a 3xx answer is delivered like any other. */
    int32_t follow_redirects;
    /** Ends the request as timed out when nothing is transferred for this long; 0 for the system's time. */
    int64_t inactivity_timeout_ms;
} baander_http_request;

typedef struct baander_socket_request
{
    size_t size;
    baander_bytes url;
    /** The `Origin` header of the handshake. */
    baander_bytes origin;
    /** The app may end a connection whose message has more bytes; 0 for no limit. */
    size_t maximum_message;
} baander_socket_request;

/** A value or a failure of an operation or a watched state. */
typedef struct baander_event
{
    size_t size;
    /** What baander_client_call() or baander_client_watch() returned, or 0 for a fault of the core. */
    int64_t id;
    /**
     * 1: `json` is an object with `message`, a sentence to show, and `code`, and it can have `status`,
     * `reason` and `retryAfterSeconds`. No event with this id follows.
     */
    int32_t failed;
    baander_bytes json;
    /** The bytes of an image for example. */
    baander_bytes body;
    baander_bytes body_type;
} baander_event;

/** Never, as an answer to when the core has something to do. */
#define BAANDER_NEVER INT64_MAX

/**
 * What the app does for the core. Only `log` and `release` may be null.
 *
 * Requests, connections and open keys have ids that the core chooses and uses once.
 */
typedef struct baander_platform
{
    /** sizeof(baander_platform) */
    size_t size;
    /** Passed to every callback. */
    void *context;
    /** The last callback of a client. */
    void (*release)(void *context);

    void (*event)(void *context, const baander_event *event);
    /** One line, which never holds a token or a key. */
    void (*log)(void *context, baander_bytes line);

    /** A clock that never goes back and counts the time the device sleeps. */
    int64_t (*monotonic_ms)(void *context);
    /** Milliseconds since 1970 in UTC. */
    int64_t (*wall_ms)(void *context);
    /** Bytes fit for keys. */
    void (*random_bytes)(void *context, void *bytes, size_t count);
    /**
     * Asks for one call of baander_client_run() at this time of the monotonic clock or soon after it.
     * It replaces the request before. The callback itself must not call baander_client_run().
     */
    void (*wake_at)(void *context, int64_t monotonic_ms);

    /** Followed by baander_client_http_head(), _body() and _done(), which it may already call itself. */
    void (*http_start)(void *context, int64_t request, const baander_http_request *details);
    void (*http_cancel)(void *context, int64_t request);

    /** Followed by baander_client_socket_opened(), _received() and _ended(). */
    void (*socket_open)(void *context, int64_t socket, const baander_socket_request *details);
    /** Sends one text message. 0 when the connection did not take it. */
    int32_t (*socket_send)(void *context, int64_t socket, baander_bytes text);
    void (*socket_close)(void *context, int64_t socket);

    /**
     * Small named entries that outlive the app and that only this user can read, `logouts/a.json` for
     * example. BAANDER_MISSING when there is none.
     */
    int32_t (*storage_read)(void *context, baander_bytes name, baander_output *output);
    /** Replaces the whole entry. When it fails or is cut off, the earlier one stays. */
    int32_t (*storage_write)(void *context, baander_bytes name, baander_bytes bytes, baander_output *output);
    int32_t (*storage_remove)(void *context, baander_bytes name, baander_output *output);
    /** Writes the full names of the entries whose name begins with this, each followed by a line feed. */
    void (*storage_list)(void *context, baander_bytes prefix, baander_output *output);

    /** The places where the app can keep private keys, the preferred one first. At least one. */
    int32_t key_store_count;
    /**
     * Writes an object with `name`, which stays the same for good, `usable`, `faulty` when something is
     * wrong that a person can mend, and `summary`, what a settings page calls the store or why it is not usable.
     */
    void (*key_store_state)(void *context, int32_t store, baander_output *output);
    /** Creates or loads a key, keeps it ready as `key`, and writes an object with `algorithm`, `EdDSA` or `ES256`, and the public `jwk`. */
    int32_t (*key_create)(void *context, int32_t store, baander_bytes name, int64_t key, baander_output *output);
    int32_t (*key_load)(void *context, int32_t store, baander_bytes name, int64_t key, baander_output *output);
    /** Writes the raw JWS signature, for ES256 the 64 bytes of r and s. */
    int32_t (*key_sign)(void *context, int64_t key, baander_bytes input, baander_output *output);
    /** The core has no more use for the open key. The stored one stays. */
    void (*key_close)(void *context, int64_t key);
    int32_t (*key_remove)(void *context, int32_t store, baander_bytes name, baander_output *output);
} baander_platform;

/** Copies the table. Null when it is incomplete. */
baander_client *baander_client_create(const baander_platform *platform);

/**
 * Ends the client: cancels its requests, closes its connections and keys, and releases the context.
 * The client must not be used after that. Inside a callback, the release follows when the function of
 * the client that made the callback returns.
 */
void baander_client_destroy(baander_client *client);

/** Does what is due. A callback may call it too, as a dialog does that runs its own event loop. */
void baander_client_run(baander_client *client);

/**
 * Starts the operation with this name, `library.albums` for example. The parameters are a JSON object,
 * or empty for none. One event with the returned id follows. The name of a state gives its present value.
 */
int64_t baander_client_call(baander_client *client, baander_bytes name, baander_bytes parameters);
/** The same with bytes that belong to the operation, such as a picture to upload. */
int64_t baander_client_call_with_body(baander_client *client, baander_bytes name, baander_bytes parameters,
                                      baander_bytes body, baander_bytes body_type);
/** Follows the state with this name. An event follows with its value and one with every change of it. */
int64_t baander_client_watch(baander_client *client, baander_bytes name, baander_bytes parameters);
/**
 * Ends a call or a watch: no event with this id follows. What an operation has already asked of the
 * server may still happen.
 */
void baander_client_cancel(baander_client *client, int64_t id);

/*
 * What became of a request or a connection. BAANDER_MISSING when the core has cancelled it or it has
 * already ended; then the call did nothing.
 */

int32_t baander_client_http_head(baander_client *client, int64_t request, int32_t status,
                                 const baander_header *headers, size_t header_count);
/** The next part of the body. */
int32_t baander_client_http_body(baander_client *client, int64_t request, baander_bytes bytes);
/** The error is one of BAANDER_HTTP_*, and the detail the system's words for it. */
int32_t baander_client_http_done(baander_client *client, int64_t request, int32_t error, baander_bytes detail);

int32_t baander_client_socket_opened(baander_client *client, int64_t socket);
/** One whole text message. */
int32_t baander_client_socket_received(baander_client *client, int64_t socket, baander_bytes text);
/** `failed` is 0 when the server closed the connection. */
int32_t baander_client_socket_ended(baander_client *client, int64_t socket, int32_t failed, baander_bytes reason);

#ifdef __cplusplus
}
#endif

#endif
