/* Whole clients as an app in C has them: one person signs in, reads albums and a cover, hears of a change and plays, and a household takes turns and plays. */

#include "baander_client.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#define CHECK(condition) \
    do { \
        if (!(condition)) { \
            printf("%s:%d: %s\n", __FILE__, __LINE__, #condition); \
            failures++; \
        } \
    } while (0)

#define LIVE(type, families) \
    "{\"version\":1,\"type\":\"live." type "\",\"subscriptionId\":\"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\"," \
    "\"authorizationGeneration\":\"1\",\"authorizationFingerprint\":\"bbbbbbbbbbbbbbbb\",\"families\":" families "," \
    "\"health\":{\"state\":\"current\",\"oldestPendingAgeMs\":0}}"

/* The rows of a QR code are the longest text. */
enum { MAXIMUM = 64, LENGTH = 16384 };

struct entry
{
    char name[128];
    char data[LENGTH];
};

struct request
{
    int64_t id;
    char method[8];
    char url[512];
    char authorization[64];
    int open;
};

struct event
{
    int64_t id;
    int failed;
    char json[LENGTH];
    char body[64];
    char body_type[64];
};

struct app
{
    baander_client *client;
    int64_t now;
    int64_t wake;
    unsigned char random;
    int released;
    struct entry entries[MAXIMUM];
    struct request requests[MAXIMUM];
    int request_count;
    struct event events[MAXIMUM];
    int event_count;
    /* The connection that was opened last, how many are open, and what was sent last on any of them. */
    int64_t socket;
    int sockets_open;
    char sent[LENGTH];
    int open_keys;
    /* The next request is answered while it is started. */
    int answers_at_once;
    /* The call to make when an event comes, and the id it got. */
    const char *call_in_event;
    int64_t called_in_event;
    int destroy_in_event;
    int hashes;
    /* The item that the player was given last, and whether it is paused. */
    int64_t item;
    char item_url[512];
    int item_paused;
    int item_video;
    double item_level;
    /* The measurement that the app was asked for last. */
    int64_t measurement;
    char measured_url[512];
};

static int failures = 0;

static baander_bytes bytes(const char *text)
{
    baander_bytes given;
    given.data = text;
    given.size = strlen(text);
    return given;
}

static void copy(char *to, size_t size, baander_bytes from)
{
    const size_t count = from.size < size - 1 ? from.size : size - 1;
    if (count > 0) memcpy(to, from.data, count);
    to[count] = '\0';
}

static int text_is(baander_bytes text, const char *expected)
{
    return text.size == strlen(expected) && memcmp(text.data, expected, text.size) == 0;
}

static int contains(const char *text, const char *part)
{
    return strstr(text, part) != NULL;
}

/* What the core asks of the app. */

static void on_release(void *context)
{
    ((struct app *)context)->released++;
}

static void on_event(void *context, const baander_event *event)
{
    struct app *app = context;
    struct event *kept = &app->events[app->event_count++ % MAXIMUM];
    kept->id = event->id;
    kept->failed = event->failed;
    copy(kept->json, sizeof(kept->json), event->json);
    copy(kept->body, sizeof(kept->body), event->body);
    copy(kept->body_type, sizeof(kept->body_type), event->body_type);
    if (app->call_in_event != NULL) {
        app->called_in_event = baander_client_call(app->client, bytes(app->call_in_event), bytes(""));
        app->call_in_event = NULL;
    }
    if (app->destroy_in_event) baander_client_destroy(app->client);
}

static int64_t monotonic_ms(void *context)
{
    return ((struct app *)context)->now;
}

static int64_t wall_ms(void *context)
{
    return 1782165600000 + ((struct app *)context)->now;
}

static void random_bytes(void *context, void *to, size_t count)
{
    size_t i;
    for (i = 0; i < count; ++i) ((unsigned char *)to)[i] = ((struct app *)context)->random++;
}

static void wake_at(void *context, int64_t time)
{
    ((struct app *)context)->wake = time;
}

static void answer(struct app *app, int64_t id, int status, const char *type, const char *body);

static void http_start(void *context, int64_t id, const baander_http_request *details)
{
    struct app *app = context;
    struct request *request = &app->requests[app->request_count++ % MAXIMUM];
    size_t i;
    request->id = id;
    request->authorization[0] = '\0';
    for (i = 0; i < details->header_count; ++i) {
        if (text_is(details->headers[i].name, "Authorization")) copy(request->authorization, sizeof(request->authorization), details->headers[i].value);
    }
    copy(request->method, sizeof(request->method), details->method);
    copy(request->url, sizeof(request->url), details->url);
    request->open = 1;
    if (app->answers_at_once) answer(app, id, 200, "application/json", "{\"data\":[]}");
}

static void http_cancel(void *context, int64_t id)
{
    struct app *app = context;
    int i;
    for (i = 0; i < MAXIMUM; ++i) {
        if (app->requests[i].id == id) app->requests[i].open = 0;
    }
}

static void socket_open(void *context, int64_t id, const baander_socket_request *details)
{
    struct app *app = context;
    app->socket = id;
    app->sockets_open++;
    CHECK(details->url.size > 0);
}

static int32_t socket_send(void *context, int64_t id, baander_bytes text)
{
    struct app *app = context;
    copy(app->sent, sizeof(app->sent), text);
    return id > 0;
}

static void socket_close(void *context, int64_t id)
{
    (void)id;
    ((struct app *)context)->sockets_open--;
}

static struct entry *entry_named(struct app *app, baander_bytes name, int add)
{
    char text[128];
    int i;
    copy(text, sizeof(text), name);
    for (i = 0; i < MAXIMUM; ++i) {
        if (strcmp(app->entries[i].name, text) == 0) return &app->entries[i];
    }
    for (i = 0; add && i < MAXIMUM; ++i) {
        if (app->entries[i].name[0] == '\0') return strcpy(app->entries[i].name, text), &app->entries[i];
    }
    return NULL;
}

static int32_t storage_read(void *context, baander_bytes name, baander_output *output)
{
    const struct entry *entry = entry_named(context, name, 0);
    if (entry == NULL) return BAANDER_MISSING;
    baander_output_write(output, bytes(entry->data));
    return BAANDER_DONE;
}

static int32_t storage_write(void *context, baander_bytes name, baander_bytes data, baander_output *output)
{
    struct entry *entry = entry_named(context, name, 1);
    if (entry == NULL || data.size >= sizeof(entry->data)) {
        baander_output_write(output, bytes("There is no room."));
        return BAANDER_FAILED;
    }
    copy(entry->data, sizeof(entry->data), data);
    return BAANDER_DONE;
}

static int32_t storage_remove(void *context, baander_bytes name, baander_output *output)
{
    struct entry *entry = entry_named(context, name, 0);
    (void)output;
    if (entry == NULL) return BAANDER_MISSING;
    entry->name[0] = '\0';
    return BAANDER_DONE;
}

static void storage_list(void *context, baander_bytes prefix, baander_output *output)
{
    const struct app *app = context;
    int i;
    for (i = 0; i < MAXIMUM; ++i) {
        if (app->entries[i].name[0] == '\0' || strncmp(app->entries[i].name, prefix.data, prefix.size) != 0) continue;
        baander_output_write(output, bytes(app->entries[i].name));
        baander_output_write(output, bytes("\n"));
    }
}

static void key_store_state(void *context, int32_t store, baander_output *output)
{
    (void)context;
    CHECK(store == 0);
    baander_output_write(output, bytes("{\"name\":\"memory\",\"usable\":true,\"summary\":\"Memory\"}"));
}

static int32_t key_open(void *context, int32_t store, baander_bytes name, int64_t key, baander_output *output)
{
    (void)store;
    (void)name;
    (void)key;
    ((struct app *)context)->open_keys++;
    baander_output_write(output, bytes("{\"algorithm\":\"ES256\",\"jwk\":{\"kty\":\"EC\",\"crv\":\"P-256\",\"x\":\"eA\",\"y\":\"eQ\"}}"));
    return BAANDER_DONE;
}

static int32_t key_sign(void *context, int64_t key, baander_bytes input, baander_output *output)
{
    (void)context;
    (void)key;
    (void)input;
    baander_output_write(output, bytes("0123456789012345678901234567890101234567890123456789012345678901"));
    return BAANDER_DONE;
}

static void key_close(void *context, int64_t key)
{
    (void)key;
    ((struct app *)context)->open_keys--;
}

static int32_t key_remove(void *context, int32_t store, baander_bytes name, baander_output *output)
{
    (void)context;
    (void)store;
    (void)name;
    (void)output;
    return BAANDER_DONE;
}

/* What the test does with the app. */

static void http_receive(void *context, int64_t id, int32_t into_buffer)
{
    (void)context;
    (void)id;
    (void)into_buffer;
}

static int32_t player_open(void *context, const baander_player_item *item, int32_t paused, baander_output *output)
{
    (void)context;
    (void)item;
    (void)paused;
    baander_output_write(output, bytes("There is no sound card."));
    return BAANDER_FAILED;
}

static void player_item(void *context, int64_t id)
{
    (void)context;
    (void)id;
}

static void player_item_switch(void *context, int64_t id, int32_t on)
{
    (void)context;
    (void)id;
    (void)on;
}

static void player_item_value(void *context, int64_t id, double value)
{
    (void)context;
    (void)id;
    (void)value;
}

static double player_position(void *context, int64_t id)
{
    (void)context;
    (void)id;
    return 0;
}

static void player_value(void *context, double value)
{
    (void)context;
    (void)value;
}

static void player_switch(void *context, int32_t on)
{
    (void)context;
    (void)on;
}

static int32_t player_plays(void *context, const baander_player_item *item, int32_t paused, baander_output *output)
{
    struct app *app = context;
    (void)output;
    app->item = item->id;
    app->item_paused = paused;
    app->item_video = item->video;
    app->item_level = item->level;
    copy(app->item_url, sizeof(app->item_url), item->url);
    return BAANDER_DONE;
}

static void player_set_paused(void *context, int64_t id, int32_t paused)
{
    struct app *app = context;
    if (app->item == id) app->item_paused = paused;
}

static void player_set_level(void *context, int64_t id, double level)
{
    struct app *app = context;
    if (app->item == id) app->item_level = level;
}

static void measure_loudness(void *context, int64_t measurement, baander_bytes url)
{
    struct app *app = context;
    app->measurement = measurement;
    copy(app->measured_url, sizeof(app->measured_url), url);
}

/* Half a second of a square wave at half of full scale. */
static int32_t square_wave(void *context, baander_sample_sink *sink)
{
    int frame;
    for (frame = 0; frame < 24000; ++frame) {
        const float value = frame / 24 % 2 == 0 ? 0.5f : -0.5f;
        const float both[2] = {value, value};
        baander_sample_sink_write(sink, both, 2);
    }
    ++*(int *)context;
    return 1;
}

/* What a player with no abilities needs. */
static baander_player smallest_player(void)
{
    baander_player player;
    memset(&player, 0, sizeof(player));
    player.size = sizeof(player);
    player.open = player_open;
    player.close = player_item;
    player.set_paused = player_item_switch;
    player.seek = player_item_value;
    player.position = player_position;
    player.set_level = player_item_value;
    player.set_volume = player_value;
    player.set_muted = player_switch;
    player.set_speed = player_value;
    player.end_buffer = player_item_switch;
    player.drop_buffer = player_item;
    return player;
}

/* Stands in for Argon2id: the digits and the salt again and again. */
static int32_t argon2id(void *context, const baander_pin *pin, baander_output *output)
{
    size_t i;
    CHECK(pin->size == sizeof(baander_pin));
    CHECK(pin->memory_kib == 19456 && pin->iterations == 2 && pin->lanes == 1);
    CHECK(pin->salt.size == 16 && pin->digits.size > 0);
    for (i = 0; i < pin->hash_size; ++i) {
        const char *digits = pin->digits.data;
        const char *salt = pin->salt.data;
        const char byte = (char)(digits[i % pin->digits.size] ^ salt[i % pin->salt.size]);
        baander_bytes one;
        one.data = &byte;
        one.size = 1;
        baander_output_write(output, one);
    }
    ((struct app *)context)->hashes++;
    return BAANDER_DONE;
}

/* The app of one person or of a household. */
static struct app *started_with(const baander_player *player, int shared, const struct app *before)
{
    baander_platform platform;
    struct app *app = calloc(1, sizeof(struct app));
    if (app == NULL) abort();
    memset(&platform, 0, sizeof(platform));
    platform.size = sizeof(platform);
    platform.context = app;
    platform.release = on_release;
    platform.event = on_event;
    platform.monotonic_ms = monotonic_ms;
    platform.wall_ms = wall_ms;
    platform.random_bytes = random_bytes;
    platform.wake_at = wake_at;
    platform.http_start = http_start;
    platform.http_cancel = http_cancel;
    platform.socket_open = socket_open;
    platform.socket_send = socket_send;
    platform.socket_close = socket_close;
    platform.storage_read = storage_read;
    platform.storage_write = storage_write;
    platform.storage_remove = storage_remove;
    platform.storage_list = storage_list;
    platform.key_store_count = 1;
    platform.key_store_state = key_store_state;
    platform.key_create = key_open;
    platform.key_load = key_open;
    platform.key_sign = key_sign;
    platform.key_close = key_close;
    platform.key_remove = key_remove;
    platform.http_receive = http_receive;
    platform.player = player;
    platform.measure_loudness = measure_loudness;
    platform.device = bytes("{\"name\":\"Kitchen\",\"music\":{\"audioCodecs\":[\"flac\"],\"transports\":[\"file\"]}}");
    app->now = 1000;
    if (before != NULL) {
        app->now = before->now;
        app->random = before->random;
        memcpy(app->entries, before->entries, sizeof(app->entries));
    }
    app->wake = BAANDER_NEVER;
    if (shared) {
        baander_pin_hasher hasher;
        memset(&hasher, 0, sizeof(hasher));
        hasher.size = sizeof(hasher);
        hasher.argon2id = argon2id;
        app->client = baander_client_create_for_household(&platform, &hasher);
    } else {
        app->client = baander_client_create(&platform);
    }
    if (app->client == NULL) abort();
    return app;
}

static struct app *started(void)
{
    return started_with(NULL, 0, NULL);
}

static void run(struct app *app)
{
    while (app->released == 0 && app->wake <= app->now) baander_client_run(app->client);
}

static int64_t call(struct app *app, const char *name, const char *parameters)
{
    const int64_t id = baander_client_call(app->client, bytes(name), bytes(parameters));
    run(app);
    return id;
}

/* The last event with this id, or one without content. */
static const struct event *event_of(const struct app *app, int64_t id)
{
    static const struct event none;
    int i;
    for (i = app->event_count - 1; i >= 0; --i) {
        if (app->events[i].id == id) return &app->events[i];
    }
    return &none;
}

static int events_of(const struct app *app, int64_t id)
{
    int count = 0;
    int i;
    for (i = 0; i < app->event_count; ++i) count += app->events[i].id == id;
    return count;
}

/* The open request to this path, or -1. */
static int64_t asked(const struct app *app, const char *path)
{
    int i;
    for (i = app->request_count - 1; i >= 0; --i) {
        if (app->requests[i].open && contains(app->requests[i].url, path)) return app->requests[i].id;
    }
    printf("No open request to %s\n", path);
    failures++;
    return -1;
}

static void answer(struct app *app, int64_t id, int status, const char *type, const char *body)
{
    baander_header header;
    const size_t half = strlen(body) / 2;
    baander_bytes part;
    header.name = bytes("Content-Type");
    header.value = bytes(type);
    http_cancel(app, id);
    CHECK(baander_client_http_head(app->client, id, status, &header, 1) == BAANDER_DONE);
    part.data = body;
    part.size = half;
    CHECK(baander_client_http_body(app->client, id, part) == BAANDER_DONE);
    CHECK(baander_client_http_body(app->client, id, bytes(body + half)) == BAANDER_DONE);
    CHECK(baander_client_http_done(app->client, id, BAANDER_HTTP_COMPLETE, bytes("")) == BAANDER_DONE);
}

static void reply(struct app *app, const char *path, int status, const char *body)
{
    answer(app, asked(app, path), status, "application/json", body);
    run(app);
}

static void sign_in(struct app *app)
{
    int64_t login;
    call(app, "server.set", "{\"address\":\"https://music.baander.app\"}");
    login = call(app, "session.login", "{\"email\":\"anna@baander.app\",\"password\":\"secret123\"}");
    CHECK(events_of(app, login) == 0);
    reply(app, "/api/auth/login", 200,
          "{\"data\":{\"user\":{\"publicId\":\"user_anna\",\"name\":\"Anna\",\"email\":\"anna@baander.app\",\"roles\":[\"ROLE_USER\"],"
          "\"emailVerifiedAt\":\"2026-01-02T03:04:05Z\"},\"accessToken\":\"access\",\"refreshToken\":\"refresh\",\"expiresIn\":900}}");
    CHECK(events_of(app, login) == 1);
    CHECK(!event_of(app, login)->failed);
}

static void finish(struct app *app)
{
    if (!app->released) baander_client_destroy(app->client);
    CHECK(app->released == 1);
    CHECK(app->open_keys == 0);
    CHECK(app->sockets_open == 0);
    free(app);
}

static void a_person_uses_the_client(void)
{
    struct app *app = started();
    const int64_t session = baander_client_watch(app->client, bytes("session"), bytes(""));
    const int64_t changes = baander_client_watch(app->client, bytes("live.changes"), bytes(""));
    int64_t albums;
    int64_t id;

    run(app);
    CHECK(contains(event_of(app, session)->json, "\"signedIn\":false"));
    sign_in(app);
    CHECK(contains(event_of(app, session)->json, "\"signedIn\":true"));
    CHECK(contains(event_of(app, session)->json, "\"name\":\"Anna\""));

    id = call(app, "library.albums", "{\"limit\":2}");
    reply(app, "/api/albums/?limit=2&page=1", 200, "{\"data\":[{\"title\":\"Gold\",\"coverUrl\":\"/api/images/gold\"}]}");
    CHECK(contains(event_of(app, id)->json, "\"title\":\"Gold\""));

    id = call(app, "library.image", "{\"address\":\"/api/images/gold\"}");
    answer(app, asked(app, "/api/images/gold"), 200, "image/webp", "picture");
    run(app);
    CHECK(strcmp(event_of(app, id)->body, "picture") == 0);
    CHECK(strcmp(event_of(app, id)->body_type, "image/webp") == 0);

    reply(app, "/api/ws/tickets", 201, "{\"data\":{\"ticket\":\"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\",\"expiresAt\":\"2026-12-22T21:45:00+00:00\"}}");
    CHECK(app->sockets_open == 1);
    CHECK(baander_client_socket_opened(app->client, app->socket) == BAANDER_DONE);
    run(app);
    CHECK(contains(app->sent, "live.subscribe"));
    CHECK(baander_client_socket_received(app->client, app->socket, bytes(LIVE("ready", "[\"catalog\",\"playlists\"]"))) == BAANDER_DONE);
    run(app);
    CHECK(events_of(app, changes) == 1);
    CHECK(baander_client_socket_received(app->client, app->socket, bytes(LIVE("changed", "[\"playlists\"]"))) == BAANDER_DONE);
    run(app);
    CHECK(events_of(app, changes) == 2);
    CHECK(contains(event_of(app, changes)->json, "\"playlists\""));

    albums = baander_client_watch(app->client, bytes("library.albums"), bytes("{\"limit\":1}"));
    run(app);
    CHECK(contains(event_of(app, albums)->json, "\"loading\":true"));
    reply(app, "/api/albums/?limit=1&page=1", 200, "{\"data\":[{\"title\":\"Gold\"}],\"meta\":{\"last_page\":2,\"total\":2}}");
    CHECK(contains(event_of(app, albums)->json, "\"complete\":false"));
    baander_client_watch_tell(app->client, albums, BAANDER_MORE);
    baander_client_watch_tell(app->client, albums, 99);
    baander_client_watch_tell(app->client, 12345, BAANDER_MORE);
    run(app);
    reply(app, "/api/albums/?limit=1&page=2", 200, "{\"data\":[{\"title\":\"Silver\"}],\"meta\":{\"last_page\":2,\"total\":2}}");
    CHECK(contains(event_of(app, albums)->json, "Gold"));
    CHECK(contains(event_of(app, albums)->json, "Silver"));
    baander_client_cancel(app->client, albums);

    baander_client_cancel(app->client, changes);
    baander_client_socket_received(app->client, app->socket, bytes(LIVE("changed", "[\"playlists\"]")));
    run(app);
    CHECK(events_of(app, changes) == 2);

    call(app, "session.logout", "");
    CHECK(contains(event_of(app, session)->json, "\"signedIn\":false"));
    CHECK(app->sockets_open == 0);
    finish(app);
}

static void a_malformed_message_fails_with_its_id(void)
{
    struct app *app = started();
    const int64_t list = call(app, "library.albums", "[1]");
    const int64_t text = call(app, "library.albums", "{\"page\":");
    const int64_t unknown = call(app, "library.nothing", "");
    CHECK(event_of(app, list)->failed && contains(event_of(app, list)->json, "\"invalid_parameters\""));
    CHECK(event_of(app, text)->failed && contains(event_of(app, text)->json, "\"invalid_parameters\""));
    CHECK(event_of(app, unknown)->failed && contains(event_of(app, unknown)->json, "\"unknown_name\""));
    finish(app);
}

static void the_app_answers_when_it_likes(void)
{
    struct app *app = started();
    int64_t id;
    int64_t request;
    sign_in(app);

    app->answers_at_once = 1;
    app->call_in_event = "library.albums";
    id = call(app, "library.albums", "");
    app->answers_at_once = 0;
    CHECK(events_of(app, id) == 1 && !event_of(app, id)->failed);
    /* The call that was made inside the event ran afterwards. */
    CHECK(app->called_in_event > id);
    CHECK(events_of(app, app->called_in_event) == 1);

    id = call(app, "library.albums", "");
    request = asked(app, "/api/albums/");
    baander_client_cancel(app->client, id);
    run(app);
    CHECK(baander_client_http_done(app->client, request, BAANDER_HTTP_COMPLETE, bytes("")) == BAANDER_MISSING);
    CHECK(baander_client_http_body(app->client, 12345, bytes("late")) == BAANDER_MISSING);
    CHECK(baander_client_socket_opened(app->client, 12345) == BAANDER_MISSING);
    run(app);
    CHECK(events_of(app, id) == 0);
    finish(app);
}

static void an_event_ends_the_client(void)
{
    struct app *app = started();
    int count;
    sign_in(app);
    call(app, "library.albums", "");
    app->destroy_in_event = 1;
    count = app->event_count;
    call(app, "library.nothing", "");
    CHECK(app->released == 1);
    CHECK(app->event_count == count + 1);
    CHECK(app->wake == BAANDER_NEVER);
    for (count = 0; count < MAXIMUM; ++count) CHECK(!app->requests[count].open);
    finish(app);
}

static void an_app_has_a_player(void)
{
    const baander_player player = smallest_player();
    struct app *app = started_with(&player, 0, NULL);
    baander_audio_output output;
    output.name = bytes("hdmi");
    output.label = bytes("Television");
    CHECK(baander_client_player_event(app->client, BAANDER_ITEM_STARTED, 1, 0) == BAANDER_DONE);
    CHECK(baander_client_player_event(app->client, BAANDER_ITEM_ENDED, 1, BAANDER_END_FAILED) == BAANDER_DONE);
    CHECK(baander_client_player_event(app->client, 0, 1, 0) == BAANDER_MISSING);
    CHECK(baander_client_player_outputs(app->client, &output, 1) == BAANDER_DONE);
    run(app);
    finish(app);

    app = started();
    CHECK(baander_client_player_event(app->client, BAANDER_ITEM_STARTED, 1, 0) == BAANDER_MISSING);
    CHECK(baander_client_player_outputs(app->client, &output, 1) == BAANDER_MISSING);
    finish(app);
}

/* The value of a text in the JSON, which has no escapes. */
static void text_of(char *to, size_t size, const char *json, const char *key)
{
    const char *at = strstr(json, key);
    size_t length = 0;
    to[0] = '\0';
    CHECK(at != NULL);
    if (at == NULL) return;
    at += strlen(key);
    while (at[length] != '"' && at[length] != '\0' && length < size - 1) ++length;
    memcpy(to, at, length);
    to[length] = '\0';
}

static void pass(struct app *app, int64_t time)
{
    app->now += time;
    run(app);
}

/* Somebody approves the code of the device on their phone. */
static void pair(struct app *app, const char *name, char *member, size_t size)
{
    const int64_t pairing = baander_client_watch(app->client, bytes("members.pair"), bytes(""));
    char json[1024];
    run(app);
    reply(app, "/api/oauth/device/authorize", 200,
          "{\"device_code\":\"device\",\"user_code\":\"BCDF-GHJK\",\"verification_uri\":\"https://music.baander.app/device\","
          "\"verification_uri_complete\":\"https://music.baander.app/device?user_code=BCDF-GHJK\",\"expires_in\":900,\"interval\":5}");
    CHECK(contains(event_of(app, pairing)->json, "\"userCode\":\"BCDF-GHJK\""));
    CHECK(contains(event_of(app, pairing)->json, "\"qr\":[[false,false"));
    pass(app, 5000);
    snprintf(json, sizeof(json),
             "{\"access_token\":\"access-%s\",\"refresh_token\":\"refresh-%s\",\"expires_in\":2592000,\"token_type\":\"DPoP\"}", name, name);
    reply(app, "/api/oauth/token", 200, json);
    snprintf(json, sizeof(json), "{\"data\":{\"publicId\":\"user_%s\",\"name\":\"%s\"}}", name, name);
    reply(app, "/api/auth/me", 200, json);
    CHECK(contains(event_of(app, pairing)->json, "\"state\":\"completed\""));
    text_of(member, size, event_of(app, pairing)->json, "\"member\":\"");
    baander_client_cancel(app->client, pairing);
    run(app);
}

static int64_t for_member(struct app *app, const char *name, const char *member, const char *pin)
{
    char json[256];
    snprintf(json, sizeof(json), "{\"member\":\"%s\",\"pin\":\"%s\"}", member, pin);
    return call(app, name, json);
}

static int failed_with(const struct app *app, int64_t id, const char *code)
{
    return events_of(app, id) == 1 && event_of(app, id)->failed && contains(event_of(app, id)->json, code);
}

static const char *authorization(const struct app *app, const char *path)
{
    const int64_t id = asked(app, path);
    int i;
    for (i = 0; i < MAXIMUM; ++i) {
        if (app->requests[i].id == id) return app->requests[i].authorization;
    }
    return "";
}

static void a_household_takes_turns(void)
{
    struct app *app = started_with(NULL, 1, NULL);
    struct app *next;
    char anna[64];
    char ben[64];
    int64_t albums;
    int64_t late;
    int64_t id;
    int i;

    call(app, "server.set", "{\"address\":\"https://music.baander.app\"}");
    CHECK(failed_with(app, call(app, "session.login", ""), "\"unknown_name\""));
    CHECK(failed_with(app, call(app, "library.albums", ""), "\"no_active_member\""));
    pair(app, "anna", anna, sizeof(anna));
    pair(app, "ben", ben, sizeof(ben));

    for_member(app, "members.choose", anna, "");
    call(app, "members.setPin", "{\"pin\":\"2468\"}");
    CHECK(app->hashes == 1);
    albums = baander_client_watch(app->client, bytes("library.albums"), bytes(""));
    run(app);
    CHECK(strcmp(authorization(app, "/api/albums/"), "DPoP access-anna") == 0);
    late = asked(app, "/api/albums/");
    for_member(app, "members.choose", ben, "");
    CHECK(event_of(app, albums)->failed && contains(event_of(app, albums)->json, "\"member_changed\""));
    i = events_of(app, albums);
    CHECK(baander_client_http_done(app->client, late, BAANDER_HTTP_COMPLETE, bytes("")) == BAANDER_MISSING);
    run(app);
    CHECK(events_of(app, albums) == i);

    id = call(app, "library.albums", "");
    CHECK(strcmp(authorization(app, "/api/albums/"), "DPoP access-ben") == 0);
    reply(app, "/api/albums/", 200, "{\"data\":[{\"title\":\"Gold\"}]}");
    CHECK(contains(event_of(app, id)->json, "\"title\":\"Gold\""));

    CHECK(failed_with(app, for_member(app, "members.choose", anna, ""), "\"pin_needed\""));
    for (i = 0; i < 4; ++i) CHECK(failed_with(app, for_member(app, "members.unlock", anna, "1111"), "\"pin_wrong\""));
    id = for_member(app, "members.unlock", anna, "1111");
    CHECK(failed_with(app, id, "\"pin_locked\"") && contains(event_of(app, id)->json, "\"retryAfterSeconds\":60"));

    /* The next start knows the members, the lock and the PIN. */
    next = started_with(NULL, 1, app);
    finish(app);
    pass(next, 30000);
    id = for_member(next, "members.unlock", anna, "2468");
    CHECK(failed_with(next, id, "\"pin_locked\"") && contains(event_of(next, id)->json, "\"retryAfterSeconds\":30"));
    pass(next, 30000);
    CHECK(!event_of(next, for_member(next, "members.unlock", anna, "2468"))->failed);

    id = for_member(next, "members.signOut", anna, "");
    reply(next, "/api/oauth/revoke", 200, "{}");
    CHECK(events_of(next, id) == 1 && !event_of(next, id)->failed);
    id = call(next, "members", "");
    CHECK(!contains(event_of(next, id)->json, anna));
    CHECK(contains(event_of(next, id)->json, ben) && contains(event_of(next, id)->json, "\"active\":false"));
    finish(next);
}

/* The server lets the original of the song play, and the player begins with it. */
static void song_starts(struct app *app, const char *address)
{
    char body[256];
    snprintf(body, sizeof(body), "{\"kind\":\"original\",\"url\":\"%s\"}", address);
    reply(app, "/api/stream/delivery", 200, body);
    CHECK(strcmp(app->item_url, address) == 0);
    CHECK(!app->item_paused);
    CHECK(baander_client_player_event(app->client, BAANDER_ITEM_STARTED, app->item, 0) == BAANDER_DONE);
    run(app);
}

static void a_person_plays_a_queue(void)
{
    baander_player player = smallest_player();
    struct app *app;
    int64_t playing;
    int64_t queue;
    int64_t position;
    int64_t id;
    int64_t measurement;
    int sources = 0;
    baander_loudness loudness;
    player.open = player_plays;
    player.set_paused = player_set_paused;
    player.set_level = player_set_level;
    app = started_with(&player, 0, NULL);
    sign_in(app);
    reply(app, "/api/user/audio-preferences/", 200, "{\"data\":{\"payload\":{\"enabled\":false,\"normalizationEnabled\":true},\"version\":1}}");
    playing = baander_client_watch(app->client, bytes("playback"), bytes(""));
    queue = baander_client_watch(app->client, bytes("queue"), bytes(""));
    position = baander_client_watch(app->client, bytes("playback.position"), bytes(""));
    run(app);
    CHECK(contains(event_of(app, playing)->json, "\"kind\":\"\""));

    id = call(app, "queue.start",
              "{\"sourceId\":\"album-1\",\"name\":\"Arrival\",\"tracks\":["
              "{\"publicId\":\"song-1\",\"title\":\"Tiger\",\"artistName\":\"ABBA\",\"length\":200},"
              "{\"publicId\":\"song-2\",\"title\":\"Fernando\",\"artistName\":\"ABBA\",\"length\":250}]}");
    CHECK(events_of(app, id) == 1 && !event_of(app, id)->failed);
    CHECK(contains(event_of(app, queue)->json, "\"index\":0"));
    song_starts(app, "https://media.baander.app/song-1");
    CHECK(!app->item_video);
    CHECK(contains(event_of(app, playing)->json, "\"title\":\"Tiger\""));

    /* The song is louder than the target of the normalization. */
    CHECK(app->item_level == 1);
    CHECK(strcmp(app->measured_url, "https://media.baander.app/song-1") == 0);
    memset(&loudness, 0, sizeof(loudness));
    loudness.size = sizeof(loudness);
    CHECK(baander_measure_loudness(48000, 2, square_wave, &sources, &loudness) == BAANDER_DONE);
    CHECK(sources == 1 && loudness.integrated_lufs > -10 && loudness.sample_rate == 48000);
    measurement = app->measurement;
    CHECK(baander_client_loudness_measured(app->client, measurement, &loudness) == BAANDER_DONE);
    CHECK(baander_client_loudness_measured(app->client, measurement, &loudness) == BAANDER_MISSING);
    run(app);
    CHECK(app->item_level > 0 && app->item_level < 0.7);
    CHECK(contains(event_of(app, playing)->json, "\"playing\":true"));
    CHECK(baander_client_player_event(app->client, BAANDER_ITEM_POSITION, app->item, 12) == BAANDER_DONE);
    run(app);
    CHECK(contains(event_of(app, position)->json, "12"));

    call(app, "playback.next", "");
    CHECK(contains(event_of(app, queue)->json, "\"index\":1"));
    song_starts(app, "https://media.baander.app/song-2");
    CHECK(contains(event_of(app, playing)->json, "\"title\":\"Fernando\""));
    call(app, "playback.pause", "");
    CHECK(app->item_paused);
    CHECK(contains(event_of(app, playing)->json, "\"playing\":false"));

    id = call(app, "queue.remove", "{\"index\":7}");
    CHECK(event_of(app, id)->failed && contains(event_of(app, id)->json, "\"not_possible\""));
    finish(app);

    app = started();
    id = call(app, "queue.start", "");
    CHECK(event_of(app, id)->failed && contains(event_of(app, id)->json, "\"unknown_name\""));
    finish(app);
}

/* The server tells this member's connection what their playback session is now. */
static void session_is(struct app *app, int64_t socket, int revision, const char *more)
{
    char json[2048];
    snprintf(json, sizeof(json),
             "{\"type\":\"session.snapshot\",\"data\":{\"schemaVersion\":1,\"publicId\":\"session\",\"revision\":%d,\"media\":null,\"queue\":[],"
             "\"currentTrackIndex\":0,\"position\":0,\"desiredState\":\"stopped\",\"observedState\":\"stopped\",\"activeIncarnationId\":null,"
             "\"transfer\":null,\"destinations\":[]%s}}", revision, more);
    CHECK(baander_client_socket_received(app->client, socket, bytes(json)) == BAANDER_DONE);
    run(app);
}

/* The device asks to be registered for this member, and the server does it. */
static void registers(struct app *app, int64_t socket, int revision, const char *incarnation)
{
    char more[512];
    CHECK(contains(app->sent, "\"session.endpoint\""));
    CHECK(contains(app->sent, "\"kind\":\"tv\"") && contains(app->sent, "\"video\""));
    snprintf(more, sizeof(more),
             ",\"commands\":[],\"endpoint\":{\"destinationId\":\"device\",\"incarnationId\":\"%s\",\"epoch\":1,\"capability\":\"capability\"}", incarnation);
    session_is(app, socket, revision, more);
}

static int64_t connects(struct app *app, const char *incarnation)
{
    reply(app, "/api/ws/tickets", 201, "{\"data\":{\"ticket\":\"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\",\"expiresAt\":\"2026-12-22T21:45:00+00:00\"}}");
    CHECK(baander_client_socket_opened(app->client, app->socket) == BAANDER_DONE);
    run(app);
    reply(app, "/api/devices", 200, "{\"data\":{}}");
    registers(app, app->socket, 1, incarnation);
    return app->socket;
}

/* One command of the session for the device. */
static void commands(struct app *app, int64_t socket, int revision, const char *incarnation, const char *type)
{
    char more[1024];
    snprintf(more, sizeof(more),
             ",\"transfer\":{\"attemptId\":\"attempt\",\"targetIncarnationId\":\"%s\"},\"commands\":[{\"id\":\"%s\",\"attemptId\":\"attempt\",\"requestId\":\"send\","
             "\"revision\":%d,\"incarnationId\":\"%s\",\"epoch\":1,\"type\":\"%s\",\"expiresAt\":\"2027-01-01T00:00:00+00:00\",\"payload\":{"
             "\"media\":{\"kind\":\"song\",\"publicId\":\"song-9\"},\"queue\":[\"song-9\"],\"currentTrackIndex\":0,\"position\":0,\"desiredState\":\"playing\"}}]",
             incarnation, type, revision, incarnation, type);
    session_is(app, socket, revision, more);
}

static void a_household_plays_what_is_sent_to_it(void)
{
    baander_player player = smallest_player();
    struct app *app;
    char anna[64];
    char ben[64];
    char request[128];
    char more[256];
    int64_t annas;
    int64_t bens;
    int64_t send;
    int64_t playing;
    int64_t id;
    player.open = player_plays;
    player.set_paused = player_set_paused;
    app = started_with(&player, 1, NULL);
    call(app, "server.set", "{\"address\":\"https://music.baander.app\"}");
    pair(app, "anna", anna, sizeof(anna));
    annas = connects(app, "annas");
    pair(app, "ben", ben, sizeof(ben));
    bens = connects(app, "bens");
    CHECK(app->sockets_open == 2);
    CHECK(failed_with(app, call(app, "playback.play", ""), "\"no_active_member\""));
    CHECK(failed_with(app, call(app, "playback.devices", ""), "\"unknown_name\""));
    for_member(app, "members.choose", anna, "");
    send = baander_client_watch(app->client, bytes("members.send"), bytes(""));
    playing = baander_client_watch(app->client, bytes("playback"), bytes(""));
    run(app);
    CHECK(contains(event_of(app, send)->json, "\"question\":null"));

    commands(app, bens, 2, "bens", "prepare");
    CHECK(contains(event_of(app, send)->json, "\"title\":\"Switch to ben?\""));
    CHECK(contains(event_of(app, send)->json, "\"secondsLeft\":30"));
    id = call(app, "members.acceptSend", "");
    CHECK(events_of(app, id) == 1 && !event_of(app, id)->failed);
    CHECK(contains(event_of(app, send)->json, "\"question\":null"));

    /* Anna's session ends on the device before Ben's begins, and she can send something to it again. */
    CHECK(contains(app->sent, "\"action\":\"stop\""));
    text_of(request, sizeof(request), app->sent, "\"requestId\":\"");
    snprintf(more, sizeof(more), ",\"commands\":[],\"requestResult\":{\"requestId\":\"%s\",\"outcome\":\"retained\"}", request);
    session_is(app, annas, 2, more);
    CHECK(strcmp(authorization(app, "/api/session/close"), "DPoP access-anna") == 0);
    reply(app, "/api/session/close", 200, "{\"data\":{}}");
    registers(app, annas, 3, "annas-next");

    CHECK(contains(app->sent, "\"outcome\":\"prepared\""));
    commands(app, bens, 3, "bens", "start");
    reply(app, "/api/songs", 200, "{\"data\":[{\"publicId\":\"song-9\",\"title\":\"Tiger\",\"length\":200,\"available\":true}]}");
    CHECK(strcmp(authorization(app, "/api/stream/delivery"), "DPoP access-ben") == 0);
    song_starts(app, "https://media.baander.app/song-9");
    CHECK(strcmp(app->measured_url, "https://media.baander.app/song-9") == 0);
    CHECK(contains(app->sent, "\"outcome\":\"started\""));
    CHECK(contains(event_of(app, playing)->json, "\"playing\":true") && contains(event_of(app, playing)->json, "\"title\":\"Tiger\""));
    /* It is Ben's turn. */
    call(app, "library.albums", "");
    CHECK(strcmp(authorization(app, "/api/albums/"), "DPoP access-ben") == 0);

    /* The app waits for this answer before it ends. */
    id = call(app, "live.pause", "");
    CHECK(events_of(app, id) == 0);
    reply(app, "/api/session/close", 200, "{\"data\":{}}");
    CHECK(events_of(app, id) == 0);
    reply(app, "/api/session/close", 200, "{\"data\":{}}");
    CHECK(events_of(app, id) == 1 && !event_of(app, id)->failed);
    CHECK(app->sockets_open == 0);
    CHECK(contains(event_of(app, playing)->json, "\"playing\":false"));
    finish(app);
}

static void a_sound_chain_needs_no_client(void)
{
    enum { FRAMES = 1000 };
    static const uint8_t opposite[2] = {1, 0};
    static const uint8_t beyond[2] = {1, 2};
    const baander_sound_stage sound[] = {
        {BAANDER_SOUND_GAIN, {0.5}},
        {BAANDER_SOUND_CHANNEL_MATRIX, {0, 1}},
        {BAANDER_SOUND_LIMITER, {0.9}},
    };
    const baander_sound_stage unknown = {9, {0}};
    const baander_sound_stage swapped[] = {sound[2], sound[0]};
    float samples[2 * FRAMES];
    int16_t integers[2 * FRAMES];
    baander_sound_chain *chain = baander_sound_chain_create(sound, 3, 48000, 2, opposite);
    size_t written;
    int i;
    int right = 1;

    CHECK(chain != NULL);
    CHECK(baander_sound_chain_delay(chain) == 240);
    for (i = 0; i < FRAMES; i++) {
        samples[2 * i] = (float)i / FRAMES;
        samples[2 * i + 1] = 0;
        integers[2 * i] = (int16_t)(4 * i);
        integers[2 * i + 1] = 0;
    }
    written = baander_sound_chain_process(chain, samples, FRAMES, samples);
    CHECK(written == FRAMES - 240);
    written += baander_sound_chain_end(chain, samples + 2 * written);
    CHECK(written == FRAMES);
    for (i = 0; i < FRAMES; i++) right = right && samples[2 * i] == 0 && samples[2 * i + 1] == 0.5f * ((float)i / FRAMES);
    CHECK(right);

    /* The song that follows. */
    written = baander_sound_chain_process_int16(chain, integers, FRAMES, integers);
    written += baander_sound_chain_end_int16(chain, integers + 2 * written);
    CHECK(written == FRAMES);
    for (i = 0; i < FRAMES; i++) right = right && integers[2 * i] == 0 && integers[2 * i + 1] == 2 * i;
    CHECK(right);

    CHECK(baander_sound_chain_set(chain, &unknown, 1) == BAANDER_FAILED);
    CHECK(baander_sound_chain_set(chain, swapped, 2) == BAANDER_FAILED);
    CHECK(baander_sound_chain_set(chain, NULL, 0) == BAANDER_DONE);
    baander_sound_chain_destroy(chain);
    baander_sound_chain_destroy(NULL);

    CHECK(baander_sound_chain_create(&unknown, 1, 48000, 2, opposite) == NULL);
    CHECK(baander_sound_chain_create(sound, 3, 0, 2, opposite) == NULL);
    CHECK(baander_sound_chain_create(sound, 3, 48000, 0, opposite) == NULL);
    CHECK(baander_sound_chain_create(sound, 3, 48000, 2, NULL) == NULL);
    CHECK(baander_sound_chain_create(sound, 3, 48000, 2, beyond) == NULL);
}

int main(void)
{
    CHECK(baander_client_interface() == BAANDER_CLIENT_INTERFACE);
    a_sound_chain_needs_no_client();
    a_person_uses_the_client();
    a_malformed_message_fails_with_its_id();
    the_app_answers_when_it_likes();
    an_event_ends_the_client();
    an_app_has_a_player();
    a_household_takes_turns();
    a_person_plays_a_queue();
    a_household_plays_what_is_sent_to_it();
    if (failures > 0) printf("%d checks failed\n", failures);
    return failures == 0 ? EXIT_SUCCESS : EXIT_FAILURE;
}
