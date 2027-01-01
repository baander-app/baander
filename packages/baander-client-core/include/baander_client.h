/*
 * The client core of Bånder for apps in other languages.
 *
 * An app fills a baander_platform with its own networking, storage, keys, clocks and player and creates
 * a client with it. It then starts operations and watches states by name, and gets their values as JSON
 * through one stream of events.
 *
 * The core works inside baander_client_run() only, which the app calls when wake_at() asked for it.
 * Every other function takes a note and returns, so an app may call it from inside a callback.
 *
 * All functions of a client are called on one thread, and the core calls the app back on it. Only
 * baander_measure_loudness(), which belongs to no client, may be called on any thread.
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
#define BAANDER_CLIENT_INTERFACE 2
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
    /**
     * The buffer of the player that this request can fill, or the id of a baander_client_call_for_file() whose file it
     * can have, or 0. The body waits for `http_receive` then.
     */
    int64_t buffer;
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

/** What a player does beyond the functions that every player has. */
enum
{
    /** `append` and `drop_following`. Without them the next item is opened after the end of the one before it. */
    BAANDER_PLAYER_FOLLOWING_ITEMS = 1,
    /** The first sample of a following item comes right after the last one before it. */
    BAANDER_PLAYER_GAPLESS = 2,
    /** `open_beside` */
    BAANDER_PLAYER_SECOND_ITEM = 4,
    /** The `sound` of an item and `set_sound` */
    BAANDER_PLAYER_PROCESSING = 8,
    /** `set_exclusive` and `is_exact` */
    BAANDER_PLAYER_EXCLUSIVE_OUTPUT = 16,
    /** `set_audio_delay` */
    BAANDER_PLAYER_AUDIO_DELAY = 32,
    /** `follow_outputs` and `set_output` */
    BAANDER_PLAYER_OUTPUTS = 64,
    /** The app can measure the sound while the player processes it, for a screen that draws it. */
    BAANDER_PLAYER_ANALYSIS = 128,
    /** `select_track` for picture and sound. Without it the server makes a stream with the chosen ones. */
    BAANDER_PLAYER_TRACK_SELECTION = 256,
    /**
     * `select_track` for subtitles, `show_subtitle_file`, `hide_subtitle_file` and `set_subtitle_delay`.
     * Without them the server draws the subtitle into the picture.
     */
    BAANDER_PLAYER_SUBTITLES = 512,
    /**
     * With BAANDER_PLAYER_SUBTITLES: the player draws `ass` files with their styles and fonts, and it reads the
     * texts inside the file of a video. Without it `show_subtitle_file` gets every text as `vtt`, also one from
     * inside the file, and the server draws those in ASS and SSA into the picture. Subtitles that are pictures
     * come from the file through `select_track` in both cases.
     */
    BAANDER_PLAYER_STYLED_SUBTITLES = 1024
};

/** One step of the processing between a decoder and the output, and what its `values` are in order. */
enum
{
    /** The factor of every sample. */
    BAANDER_SOUND_GAIN = 1,
    /** b0, b1, b2, a1 and a2 of a second-order filter with a0 = 1, in the formulas of the Audio EQ Cookbook. */
    BAANDER_SOUND_BIQUAD = 2,
    /**
     * Threshold, ratio, knee, attack and release for the RMS level of the average of the channels; decibels and
     * milliseconds. The knee begins at the threshold.
     */
    BAANDER_SOUND_COMPRESSOR = 3,
    /** Each stereo channel is made of the first value times itself and the second one times the other channel. */
    BAANDER_SOUND_CHANNEL_MATRIX = 4,
    /** The limit that no sample passes, full scale being 1. */
    BAANDER_SOUND_LIMITER = 5
};

typedef struct baander_sound_stage
{
    int32_t kind;
    double values[5];
} baander_sound_stage;

typedef struct baander_player_item
{
    size_t size;
    /** The core counts up and uses no number twice. */
    int64_t id;
    /** The address of the media, empty for an item with a buffer. It may be signed, so it goes into no log. */
    baander_bytes url;
    /** Media that the core requests for the player, or 0. It is a buffer of the app's that has nothing yet. */
    int64_t buffer;
    /** Where the item begins, in seconds. A buffer has no position before the whole of it has arrived. */
    double start;
    /** Its loudness from 0 to 1 below the player's volume. */
    double level;
    /** The processing of its sound, in order. A player that can do none ignores it. */
    const baander_sound_stage *sound;
    size_t sound_count;
    /** The pictures of a video in a second, for a screen that can show each one equally long; 0 when unknown. */
    double frame_rate;
    /** 1 for an item that starts again at its end, so that only a failure ends it. */
    int32_t loops;
    /** 1 for an item that shows its last picture after its end, where `seek` and `set_paused` go on with it. */
    int32_t stays_at_end;
    /** 1 for a video, 0 for music and radio. */
    int32_t video;
} baander_player_item;

/** A stream in the file of an item. */
enum
{
    BAANDER_TRACK_VIDEO = 0,
    BAANDER_TRACK_AUDIO = 1,
    BAANDER_TRACK_SUBTITLE = 2
};

/** The stream that an item is to play, with what tells it from the others of its kind in the file. */
typedef struct baander_track_choice
{
    size_t size;
    /** BAANDER_TRACK_VIDEO, BAANDER_TRACK_AUDIO or BAANDER_TRACK_SUBTITLE */
    int32_t kind;
    /** Its FFmpeg index in the file, or a negative number for no subtitles. */
    int32_t stream;
    /**
     * How many streams of its kind come before it in the file, and how many there are. Tracks that the player
     * cannot read count too. With a count of 0 nothing but the index is known, as of a stream of pictures.
     */
    int32_t place;
    int32_t count;
    /** In FFmpeg's names. */
    baander_bytes codec;
    /** As the server lists it: `eng` or `en`, and `und` or nothing when the file does not say. */
    baander_bytes language;
    /** The channels of a sound, 0 when unknown. */
    int32_t channels;
} baander_track_choice;

typedef struct baander_subtitle_font
{
    /** The server's name for it, which may be used as a file name. */
    baander_bytes key;
    baander_bytes bytes;
    baander_bytes mime_type;
} baander_subtitle_font;

/** A subtitle that is no part of the video's file, with the name and the fonts to show it with. */
typedef struct baander_subtitle_file
{
    size_t size;
    baander_bytes bytes;
    /** `vtt` or `ass` */
    baander_bytes format;
    baander_bytes title;
    baander_bytes language;
    const baander_subtitle_font *fonts;
    size_t font_count;
} baander_subtitle_file;

/**
 * The app's player. It plays the items the core names; which item, when and how loud is the core's
 * decision. One item is the current one, the others follow it or play beside it.
 *
 * It reports with baander_client_player_event(). A command for an item that is neither open nor waiting
 * does nothing. Functions of an ability that the player lacks may be null.
 */
typedef struct baander_player
{
    /** sizeof(baander_player) */
    size_t size;
    /** The sum of its BAANDER_PLAYER_*, which stay the same for the life of the client. */
    int32_t abilities;

    /**
     * Gets ready for a video whose media is not known yet. BAANDER_FAILED when this player cannot play at
     * all, so that the server is not asked for anything. Null when there is nothing to do.
     */
    int32_t (*prepare)(void *context, baander_output *output);
    /**
     * Makes this the current item, in place of every other one. BAANDER_FAILED when this player cannot
     * play at all.
     */
    int32_t (*open)(void *context, const baander_player_item *item, int32_t paused, baander_output *output);
    /**
     * Puts the item behind all others; 0 when that failed. Until `set_sound` the player may give it the
     * processing of the item before it.
     */
    int32_t (*append)(void *context, const baander_player_item *item);
    /** Removes the items that have not become the current one. */
    void (*drop_following)(void *context);
    /**
     * Plays the item at once while the current one goes on; 0 when that failed. It becomes the current
     * one when that is closed.
     */
    int32_t (*open_beside)(void *context, const baander_player_item *item);
    /** Ends the current item with those that follow it, or the one beside it. */
    void (*close)(void *context, int64_t item);

    void (*set_paused)(void *context, int64_t item, int32_t paused);
    void (*seek)(void *context, int64_t item, double seconds);
    /** The position now, more recent than the last event; seconds. */
    double (*position)(void *context, int64_t item);
    void (*set_level)(void *context, int64_t item, double level);
    void (*set_sound)(void *context, int64_t item, const baander_sound_stage *sound, size_t count);
    /** Plays the sound this much later than the picture; negative for earlier. */
    void (*set_audio_delay)(void *context, int64_t item, double seconds);
    /**
     * Plays this stream of the file, or shows no subtitles. A player that does not know FFmpeg's indexes finds
     * it by the rest of the choice. 0 when the file has no such stream, when more than one could be meant, or
     * when the player has not read the streams yet. Once baander_client_player_contents() has named tracks of
     * the item, a sound or a subtitle of pictures that gets 0 comes from the server, in a stream that the core
     * opens in place of the file.
     */
    int32_t (*select_track)(void *context, int64_t item, const baander_track_choice *track);
    /** Shows this subtitle in place of any other; 0 when that failed. */
    int32_t (*show_subtitle_file)(void *context, int64_t item, const baander_subtitle_file *file);
    /** Takes the file of `show_subtitle_file` away, if there is one. */
    void (*hide_subtitle_file)(void *context, int64_t item);
    /**
     * Shows every subtitle of the item this much later; negative for earlier. For a stream that begins inside the
     * video this is that far negative, because a subtitle file counts from the beginning of the video.
     */
    void (*set_subtitle_delay)(void *context, int64_t item, double seconds);
    /** 1 when the samples of the item reach the output as they were decoded, 0 while that is unknown. */
    int32_t (*is_exact)(void *context, int64_t item);

    /** These hold for every item, also for later ones. They start at 1, 0 and 1. */
    void (*set_volume)(void *context, double volume);
    void (*set_muted)(void *context, int32_t muted);
    /** The pitch stays. */
    void (*set_speed)(void *context, double speed);
    /** Takes the output for this app alone, so that the system changes no sample. It is shared at first. */
    void (*set_exclusive)(void *context, int32_t exclusive);
    /** An empty name is the system's own choice, as at first. */
    void (*set_output)(void *context, baander_bytes name);
    /** Asks for baander_client_player_outputs() soon, and again whenever the outputs change. */
    void (*follow_outputs)(void *context);

    /** No more bytes come: the buffer is whole, or its items fail where it ends. */
    void (*end_buffer)(void *context, int64_t buffer, int32_t whole);
    /** Frees the buffer. An item that still reads it fails. */
    void (*drop_buffer)(void *context, int64_t buffer);
} baander_player;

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
 * What the app does for the core. Only `log`, `release`, `player` and `measure_loudness` may be null, and
 * `http_receive` without a player.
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

    /**
     * Followed by baander_client_http_head(), _body() and _done(), which it may already call itself. The app lets 20
     * requests to one server be on their way at once: the core counts on it for the pictures of a list.
     */
    void (*http_start)(void *context, int64_t request, const baander_http_request *details);
    void (*http_cancel)(void *context, int64_t request);
    /**
     * Follows the head of a request with a buffer. 1: the body goes into the buffer, in place of what that
     * has, and not to baander_client_http_body(). Null for an app without a player that takes no file as it arrives.
     */
    void (*http_receive)(void *context, int64_t request, int32_t into_buffer);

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

    /** Null for an app that plays nothing. Its functions get the same context. */
    const baander_player *player;
    /**
     * A JSON object about the device, each member of which may be missing: the `name` that the account's
     * other devices and its list of sign-ins show, its `kind`, `tv`, `mobile` or `browser`, and what the player plays of `music` and of `video`.
     * Those two are objects with the lists `containers`, `videoCodecs`, `audioCodecs`, `passthroughAudioCodecs`,
     * `transports` and `pixelFormats`, in FFmpeg's names, and with `maxWidth`, `maxHeight`, `maxAudioChannels`,
     * `maxBitDepth`, `supportsHdr`, `selectsTracksInFile` and, for music, `findsPlacesInMp3`: whether the player plays from
     * any place of an MP3 file of variable bit rate. The server picks a version of the media by them,
     * so a player without them plays nothing. `device.changed` replaces `video` when the device gets another screen or sound output.
     */
    baander_bytes device;
    /**
     * Has the media at this address decoded away from the client's thread and measured with
     * baander_measure_loudness(), one after the other. The address may be signed, so it goes into no log.
     * Followed by baander_client_loudness_measured(), which it may already call itself. Null for an app that
     * cannot measure: loudness normalization is then among the settings without effect.
     */
    void (*measure_loudness)(void *context, int64_t measurement, baander_bytes url);
} baander_platform;

/**
 * Creates the client of one person on their own device. Copies the tables and the description of the device.
 * Null when a table is incomplete or the description is no JSON object.
 */
baander_client *baander_client_create(const baander_platform *platform);

/** A PIN to hash with Argon2id, version 1.3 of RFC 9106. */
typedef struct baander_pin
{
    size_t size;
    baander_bytes digits;
    baander_bytes salt;
    int32_t memory_kib;
    int32_t iterations;
    int32_t lanes;
    /** The bytes of the hash. */
    size_t hash_size;
} baander_pin;

typedef struct baander_pin_hasher
{
    /** sizeof(baander_pin_hasher) */
    size_t size;
    /** Gets the context of the platform and writes the hash, which the core waits for. */
    int32_t (*argon2id)(void *context, const baander_pin *pin, baander_output *output);
} baander_pin_hasher;

/**
 * Creates the client of a device that several people share, such as a television. All other functions of
 * this header are the same for it. It has names that begin with `members` for who shares the device and
 * who uses it, and none of the names for signing one person in.
 *
 * The names of the server's data belong to the member who uses the device. While nobody does, each of them
 * fails with the code `no_active_member`. Their turn ends when somebody else takes over, when they leave and
 * when they are signed out. All their calls and watches fail with `member_changed` then, and no event of
 * theirs follows. A watch does not start over for the next member, because its parameters name what the
 * earlier one had.
 *
 * Nobody can have a PIN without a `pin_hasher`, and `pins` in the state `members` is false then.
 *
 * With a player the device plays for the member who uses it, and the account's other devices can send to
 * every member here. An app that ends or that the system puts to sleep calls `live.pause` first and waits
 * for its event: until then the server hears that playback has ended. Without a player there are no names
 * for playback, and nothing can be sent.
 */
baander_client *baander_client_create_for_household(const baander_platform *platform, const baander_pin_hasher *pin_hasher);

/**
 * Ends the client: cancels its requests, closes its connections and keys, and releases the context. What
 * the player plays, its buffers and the measurements are the app's to end then.
 * The client must not be used after that. Inside a callback, the release follows when the outermost
 * function of the client that is running returns.
 */
void baander_client_destroy(baander_client *client);

/**
 * Does what is due for some milliseconds, and asks `wake_at` at once for the rest. A callback other than `wake_at`
 * may call it too, as a dialog does that runs its own event loop.
 */
void baander_client_run(baander_client *client);

/**
 * Starts the operation with this name, `library.albums` for example. The parameters are a JSON object,
 * or empty for none. One event with the returned id follows. The name of a state gives its present value.
 */
int64_t baander_client_call(baander_client *client, baander_bytes name, baander_bytes parameters);
/** The same with bytes that belong to the operation, such as a picture to upload. */
int64_t baander_client_call_with_body(baander_client *client, baander_bytes name, baander_bytes parameters,
                                      baander_bytes body, baander_bytes body_type);
/**
 * The same for an operation that gets a file, `books.file` for example. The app has the bytes from its own request, which
 * names the returned id as its `buffer`, and may let a slow reader hold the server back. They do not come with the event,
 * which follows when the file is whole or has failed. An app without `http_receive` gets them with the event.
 */
int64_t baander_client_call_for_file(baander_client *client, baander_bytes name, baander_bytes parameters);
/** Follows the state with this name. An event follows with its value and one with every change of it. */
int64_t baander_client_watch(baander_client *client, baander_bytes name, baander_bytes parameters);
/** What a screen tells a state that it watches. A state ignores a command that does not apply to it. */
enum
{
    /** The screen is shown, as at the beginning. */
    BAANDER_SHOW = 0,
    /** It is hidden, and what it watches is not read again before it is shown. */
    BAANDER_HIDE = 1,
    /** The person edits or the screen writes, so nothing may change under it. */
    BAANDER_HOLD = 2,
    BAANDER_RELEASE = 3,
    BAANDER_REFRESH = 4,
    /** Reads the next part of a list too. */
    BAANDER_MORE = 5,
    /** Reads again after a failure and says so. */
    BAANDER_RETRY = 6
};
void baander_client_watch_tell(baander_client *client, int64_t id, int32_t command);
/**
 * Ends a call or a watch: no event with this id follows. What an operation has already asked of the
 * server may still happen.
 */
void baander_client_cancel(baander_client *client, int64_t id);

/*
 * What became of a request or a connection. BAANDER_MISSING when it has ended, was cancelled or is not at
 * that step; then the call did nothing. A body or a message over the core's limit gets it too, and the
 * core ends that request or connection.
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

/** What a player reports about an item, or in the last three about a buffer, and what `value` is. */
enum
{
    /** The item is open and plays, or stands at its start when paused. A following item has become the current one. */
    BAANDER_ITEM_STARTED = 1,
    /** The item goes on, or stands at its new position when paused, after it was opened or moved. */
    BAANDER_ITEM_SETTLED = 2,
    /**
     * Nothing more comes of the item, unless it stays at its end and is moved. The reason in `value` is one
     * of BAANDER_END_*. Neither `close` nor an item in its place makes this event.
     */
    BAANDER_ITEM_ENDED = 3,
    /** Seconds, some times a second while the item plays. */
    BAANDER_ITEM_POSITION = 4,
    /** The media's own duration in seconds. It can change while the media arrives. */
    BAANDER_ITEM_DURATION = 5,
    /** Samples per second. */
    BAANDER_ITEM_SAMPLE_RATE = 6,
    /** 1 when the system or a key of the device paused the item, 0 when it let it go on. The core's command makes no event. */
    BAANDER_ITEM_PAUSED = 7,
    /** 1 when the item waits for data, 0 when it no longer does. */
    BAANDER_ITEM_WAITING = 8,
    /** `is_exact` may have another answer. */
    BAANDER_ITEM_EXACTNESS = 9,
    /** An item needs the bytes of this buffer, once for each buffer. */
    BAANDER_BUFFER_WANTED = 10,
    BAANDER_BUFFER_GREW = 11,
    /** The buffer cannot keep its bytes, for example on a full disk. */
    BAANDER_BUFFER_FAILED = 12,
    /** The item is in memory up to here; seconds, 0 when that is unknown. */
    BAANDER_ITEM_BUFFERED = 13,
    /** The pictures in a second, as they were found in the file. */
    BAANDER_ITEM_FRAME_RATE = 14,
    /** 1 when the screen shows the picture in high dynamic range, 0 when it does not. */
    BAANDER_ITEM_HDR = 15,
    /** 1 when the sound output decodes the sound itself, 0 when the player does. */
    BAANDER_ITEM_PASSTHROUGH = 16,
    /**
     * Bytes of the item arrive. A player that can tell says so, at most once a second, while the item opens or waits.
     * Without it an item that brings no sound for ten seconds counts as interrupted, and is opened again.
     */
    BAANDER_ITEM_LOADING = 17
};

/** Why an item ended. */
enum
{
    /** The media ended, wherever its duration says that it does. */
    BAANDER_END_FINISHED = 0,
    BAANDER_END_FAILED = 1,
    /** No sound output could be opened, so another version of the media would not sound either. */
    BAANDER_END_NO_OUTPUT = 2,
    /** The file names no places, so the player cannot begin or go on in the middle of it. From its beginning it plays. */
    BAANDER_END_NO_PLACES = 3
};

/** The event is one of BAANDER_ITEM_* and BAANDER_BUFFER_*. BAANDER_MISSING for a client without a player. */
int32_t baander_client_player_event(baander_client *client, int32_t event, int64_t id, double value);

typedef struct baander_audio_output
{
    /** The player's name for it, which stays the same; empty for the system's own choice. */
    baander_bytes name;
    /** What a person reads. */
    baander_bytes label;
} baander_audio_output;

/** All outputs there are now, after `follow_outputs`. */
int32_t baander_client_player_outputs(baander_client *client, const baander_audio_output *outputs, size_t count);

/** What a track is besides its kind. */
enum
{
    BAANDER_TRACK_DEFAULT = 1,
    BAANDER_TRACK_COMMENTARY = 2,
    BAANDER_TRACK_FORCED = 4,
    /** For people who do not hear the sound. */
    BAANDER_TRACK_SDH = 8,
    /** A subtitle that is a series of pictures. */
    BAANDER_TRACK_PICTURES = 16,
    /** The audio track that plays. */
    BAANDER_TRACK_PLAYING = 32
};

typedef struct baander_track
{
    /** BAANDER_TRACK_AUDIO or BAANDER_TRACK_SUBTITLE */
    int32_t kind;
    /** Its FFmpeg index in the file, negative when the player does not know it. */
    int32_t stream;
    baander_bytes language;
    baander_bytes title;
    baander_bytes codec;
    /** 0 when unknown. */
    int32_t channels;
    /** The sum of its BAANDER_TRACK_DEFAULT to BAANDER_TRACK_PLAYING. */
    int32_t flags;
} baander_track;

typedef struct baander_chapter
{
    /** Seconds */
    double start;
    double end;
    baander_bytes title;
} baander_chapter;

/** All tracks and chapters of the item's file, again whenever they change. */
int32_t baander_client_player_contents(baander_client *client, int64_t item, const baander_track *tracks, size_t track_count,
                                       const baander_chapter *chapters, size_t chapter_count);

/** How loud a whole track is, by ITU-R BS.1770-4. */
typedef struct baander_loudness
{
    /** sizeof(baander_loudness), which the app also sets before it asks for a measurement. */
    size_t size;
    double integrated_lufs;
    double sample_peak_dbfs;
    double true_peak_dbtp;
    int32_t sample_rate;
    int32_t channels;
} baander_loudness;

/** Takes decoded samples. */
typedef struct baander_sample_sink baander_sample_sink;
/**
 * Adds samples at full scale 1.0, interleaved in the order L, R, C, LFE, Ls, Rs. The count is of single
 * values and makes whole frames. Allowed only inside the source that got the sink.
 */
void baander_sample_sink_write(baander_sample_sink *sink, const float *samples, size_t count);

/**
 * Measures the samples that the source writes to its sink in parts of any length. The source answers 1 at the
 * end of the media and 0 when it could not read all of it. BAANDER_FAILED for such a source, for less than
 * 400 ms, and for a sample rate or a number of channels that the meter does not take. It takes six channels at
 * most, and the app mixes wider sound down to stereo.
 *
 * This needs no client. It keeps nothing, so any thread may call it, several at once too, and the source runs on
 * the same one.
 */
int32_t baander_measure_loudness(int32_t sample_rate, int32_t channels, int32_t (*source)(void *context, baander_sample_sink *sink),
                                 void *context, baander_loudness *loudness);

/** Processes the samples of songs with the stages of a player's item. */
typedef struct baander_sound_chain baander_sound_chain;

/**
 * `opposite` has one number for each channel: that of the channel on the other side, or its own for one in the
 * middle. Of the stages only the last may be a limiter. NULL for a sound, a sample rate or channels that do not
 * make sense.
 *
 * A chain belongs to no client. One thread at a time uses it, and each may be another one.
 */
baander_sound_chain *baander_sound_chain_create(const baander_sound_stage *sound, size_t count, int32_t sample_rate, int32_t channels,
                                                const uint8_t *opposite);
void baander_sound_chain_destroy(baander_sound_chain *chain);

/** Fades to this sound within a tenth of a second. BAANDER_FAILED for a sound that no chain has, which changes nothing. */
int32_t baander_sound_chain_set(baander_sound_chain *chain, const baander_sound_stage *sound, size_t count);

/** The frames that the chain holds back at most, because a limiter looks ahead. */
size_t baander_sound_chain_delay(const baander_sound_chain *chain);

/**
 * Reads interleaved samples at full scale 1.0 and answers how many frames it wrote, which are no more. The chain
 * holds the others back until the end of the song. The output may be where the input is.
 */
size_t baander_sound_chain_process(baander_sound_chain *chain, const float *samples, size_t frames, float *output);
size_t baander_sound_chain_process_int16(baander_sound_chain *chain, const int16_t *samples, size_t frames, int16_t *output);

/**
 * Writes the frames that the song still lacks, at most those of the delay, and answers how many. The next samples are
 * those of a song that follows without a gap. A jump needs a new chain.
 */
size_t baander_sound_chain_end(baander_sound_chain *chain, float *output);
size_t baander_sound_chain_end_int16(baander_sound_chain *chain, int16_t *output);

/**
 * The answer to `measure_loudness`, on the client's thread like every function of a client. Null for media that
 * could not be measured, or not now: the core asks again when the track starts the next time. BAANDER_MISSING for
 * a measurement that has its answer already.
 */
int32_t baander_client_loudness_measured(baander_client *client, int64_t measurement, const baander_loudness *loudness);

#ifdef __cplusplus
}
#endif

#endif
