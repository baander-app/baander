#pragma once

#include "baander_client.h"

#include "baander/client/base/json.h"

#include <algorithm>
#include <cstdint>
#include <functional>
#include <map>
#include <optional>
#include <set>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace baander::client::test {

inline baander_bytes bytes(std::string_view text)
{
    return {text.data(), text.size()};
}

inline std::string text(baander_bytes given)
{
    return given.size == 0 ? std::string() : std::string(static_cast<const char *>(given.data), given.size);
}

/** An app of the C interface in memory. It counts what is open, so that a test sees what is left. */
struct FakeApp
{
    struct Event
    {
        std::int64_t id = 0;
        bool failed = false;
        Json value;
        std::string body;
        std::string bodyType;
    };
    struct Request
    {
        std::string method;
        std::string url;
        std::map<std::string, std::string> headers;
        std::string body;
        bool followRedirects = false;
        std::int64_t timeout = 0;
        std::int64_t buffer = 0;
        /** Whether the body goes into the buffer, once the core has said so. */
        std::optional<bool> intoBuffer;
    };

    /** An item the player was given, and what the commands made of it. */
    struct Item
    {
        std::string url;
        std::int64_t buffer = 0;
        double start = 0;
        double level = 1;
        std::vector<baander_sound_stage> sound;
        bool paused = false;
        double frameRate = 0;
        bool loops = false;
        bool staysAtEnd = false;
        bool video = false;
        /** The last subtitle file: its name, its bytes and those of its fonts. */
        std::vector<std::string> subtitle{};
    };

    FakeApp()
    {
        platform.size = sizeof(platform);
        platform.context = this;
        platform.release = [](void *context) { self(context).releases++; };
        platform.event = [](void *context, const baander_event *event) {
            FakeApp &app = self(context);
            app.calls++;
            app.events.push_back({event->id, event->failed != 0, Json::parse(text(event->json)).value_or(Json()), text(event->body), text(event->body_type)});
            if (app.onEvent) app.onEvent(app.events.back());
        };
        platform.log = [](void *context, baander_bytes line) { self(context).lines.push_back(text(line)); };
        platform.monotonic_ms = [](void *context) { return self(context).calls++, self(context).now; };
        platform.wall_ms = [](void *context) { return self(context).calls++, 1782165600000 + self(context).now; };
        platform.random_bytes = [](void *context, void *to, std::size_t count) {
            self(context).calls++;
            std::generate_n(static_cast<unsigned char *>(to), count, [&] { return self(context).random++; });
        };
        platform.wake_at = [](void *context, std::int64_t time) { self(context).calls++, self(context).wake = time; };
        platform.http_start = [](void *context, std::int64_t id, const baander_http_request *details) {
            FakeApp &app = self(context);
            app.calls++;
            Request request{.method = text(details->method), .url = text(details->url), .headers = {}, .body = text(details->body),
                            .followRedirects = details->follow_redirects != 0, .timeout = details->inactivity_timeout_ms,
                            .buffer = details->buffer};
            for (std::size_t i = 0; i < details->header_count; ++i) {
                request.headers[text(details->headers[i].name)] = text(details->headers[i].value);
            }
            app.requests[id] = request;
            app.openRequests.insert(id);
            app.lastRequest = id;
            if (app.onRequest) app.onRequest(id, request);
        };
        platform.http_cancel = [](void *context, std::int64_t id) {
            self(context).calls++;
            self(context).cancelled.push_back(id);
            self(context).openRequests.erase(id);
            if (self(context).onCancel) self(context).onCancel(id);
        };
        platform.http_receive = [](void *context, std::int64_t id, std::int32_t intoBuffer) {
            self(context).calls++;
            self(context).requests.at(id).intoBuffer = intoBuffer != 0;
        };
        platform.socket_open = [](void *context, std::int64_t id, const baander_socket_request *details) {
            FakeApp &app = self(context);
            app.calls++;
            app.openSockets.insert(id);
            app.lastSocket = id;
            app.socketUrl = text(details->url);
            app.socketOrigin = text(details->origin);
        };
        platform.socket_send = [](void *context, std::int64_t, baander_bytes message) {
            self(context).calls++;
            self(context).sent.push_back(text(message));
            return self(context).takesMessages ? 1 : 0;
        };
        platform.socket_close = [](void *context, std::int64_t id) { self(context).calls++, self(context).openSockets.erase(id); };
        platform.storage_read = [](void *context, baander_bytes name, baander_output *output) {
            FakeApp &app = self(context);
            app.calls++;
            if (!app.storageFailure.empty()) return app.failed(output);
            const auto entry = app.entries.find(text(name));
            if (entry == app.entries.end()) return std::int32_t(BAANDER_MISSING);
            baander_output_write(output, bytes(entry->second));
            return std::int32_t(BAANDER_DONE);
        };
        platform.storage_write = [](void *context, baander_bytes name, baander_bytes data, baander_output *output) {
            FakeApp &app = self(context);
            app.calls++;
            if (!app.storageFailure.empty()) return app.failed(output);
            app.entries[text(name)] = text(data);
            return std::int32_t(BAANDER_DONE);
        };
        platform.storage_remove = [](void *context, baander_bytes name, baander_output *output) {
            FakeApp &app = self(context);
            app.calls++;
            if (!app.storageFailure.empty()) return app.failed(output);
            return std::int32_t(app.entries.erase(text(name)) != 0 ? BAANDER_DONE : BAANDER_MISSING);
        };
        platform.storage_list = [](void *context, baander_bytes prefix, baander_output *output) {
            self(context).calls++;
            for (const auto &[name, data] : self(context).entries) {
                if (name.starts_with(text(prefix))) baander_output_write(output, bytes(name + "\n"));
            }
        };
        platform.key_store_count = 1;
        platform.key_store_state = [](void *context, std::int32_t, baander_output *output) {
            self(context).calls++;
            baander_output_write(output, bytes(self(context).keyStore.dump()));
        };
        platform.key_create = [](void *context, std::int32_t, baander_bytes name, std::int64_t key, baander_output *output) {
            self(context).calls++;
            self(context).keys.insert(text(name));
            return self(context).opened(key, output);
        };
        platform.key_load = [](void *context, std::int32_t, baander_bytes name, std::int64_t key, baander_output *output) {
            self(context).calls++;
            if (!self(context).keys.contains(text(name))) return std::int32_t(BAANDER_MISSING);
            return self(context).opened(key, output);
        };
        platform.key_sign = [](void *context, std::int64_t key, baander_bytes, baander_output *output) {
            self(context).calls++;
            if (!self(context).openKeys.contains(key)) {
                baander_output_write(output, bytes("The key is not open."));
                return std::int32_t(BAANDER_FAILED);
            }
            baander_output_write(output, bytes("signature"));
            return std::int32_t(BAANDER_DONE);
        };
        platform.key_close = [](void *context, std::int64_t key) { self(context).calls++, self(context).openKeys.erase(key); };
        platform.key_remove = [](void *context, std::int32_t, baander_bytes name, baander_output *) {
            self(context).calls++;
            return std::int32_t(self(context).keys.erase(text(name)) != 0 ? BAANDER_DONE : BAANDER_MISSING);
        };

        player.size = sizeof(player);
        player.abilities = BAANDER_PLAYER_FOLLOWING_ITEMS | BAANDER_PLAYER_GAPLESS | BAANDER_PLAYER_SECOND_ITEM | BAANDER_PLAYER_PROCESSING
            | BAANDER_PLAYER_EXCLUSIVE_OUTPUT | BAANDER_PLAYER_AUDIO_DELAY | BAANDER_PLAYER_OUTPUTS | BAANDER_PLAYER_ANALYSIS
            | BAANDER_PLAYER_TRACK_SELECTION | BAANDER_PLAYER_SUBTITLES | BAANDER_PLAYER_STYLED_SUBTITLES;
        player.prepare = [](void *context, baander_output *output) {
            FakeApp &app = self(context);
            app.did("prepare");
            baander_output_write(output, bytes(app.playerFailure));
            return std::int32_t(app.playerFailure.empty() ? BAANDER_DONE : BAANDER_FAILED);
        };
        player.open = [](void *context, const baander_player_item *item, std::int32_t paused, baander_output *output) {
            FakeApp &app = self(context);
            app.did("open", item->id);
            if (!app.playerFailure.empty()) {
                baander_output_write(output, bytes(app.playerFailure));
                return std::int32_t(BAANDER_FAILED);
            }
            app.take(item).paused = paused != 0;
            return std::int32_t(BAANDER_DONE);
        };
        player.append = [](void *context, const baander_player_item *item) {
            self(context).did("append", item->id), self(context).take(item);
            return std::int32_t(1);
        };
        player.drop_following = [](void *context) { self(context).did("drop_following"); };
        player.open_beside = [](void *context, const baander_player_item *item) {
            self(context).did("open_beside", item->id), self(context).take(item);
            return std::int32_t(0);
        };
        player.close = [](void *context, std::int64_t item) { self(context).did("close", item), self(context).items.erase(item); };
        player.set_paused = [](void *context, std::int64_t item, std::int32_t paused) {
            self(context).did("set_paused", item, paused);
            self(context).items[item].paused = paused != 0;
        };
        player.seek = [](void *context, std::int64_t item, double seconds) { self(context).did("seek", item, seconds); };
        player.position = [](void *context, std::int64_t item) { return self(context).did("position", item), 12.5; };
        player.set_level = [](void *context, std::int64_t item, double level) { self(context).did("set_level", item, level); };
        player.set_sound = [](void *context, std::int64_t item, const baander_sound_stage *sound, std::size_t count) {
            self(context).did("set_sound", item, static_cast<double>(count));
            self(context).items[item].sound.assign(sound, sound + count);
        };
        player.set_audio_delay = [](void *context, std::int64_t item, double seconds) { self(context).did("set_audio_delay", item, seconds); };
        player.select_track = [](void *context, std::int64_t item, const baander_track_choice *track) {
            FakeApp &app = self(context);
            app.did("select_track " + std::to_string(track->kind), item, track->stream);
            app.choice = std::to_string(track->place) + " of " + std::to_string(track->count) + ' ' + text(track->codec) + ' '
                + text(track->language) + ' ' + std::to_string(track->channels);
            return std::int32_t(track->size == sizeof(baander_track_choice) && track->stream < 9);
        };
        player.show_subtitle_file = [](void *context, std::int64_t item, const baander_subtitle_file *file) {
            self(context).did("show_subtitle_file", item, static_cast<double>(file->font_count));
            std::vector<std::string> &subtitle = self(context).items[item].subtitle;
            subtitle = {text(file->title), text(file->language), text(file->format), text(file->bytes)};
            for (std::size_t i = 0; i < file->font_count; ++i) {
                subtitle.push_back(text(file->fonts[i].key) + ' ' + text(file->fonts[i].mime_type) + ' ' + text(file->fonts[i].bytes));
            }
            return std::int32_t(1);
        };
        player.hide_subtitle_file = [](void *context, std::int64_t item) { self(context).did("hide_subtitle_file", item); };
        player.set_subtitle_delay = [](void *context, std::int64_t item, double seconds) { self(context).did("set_subtitle_delay", item, seconds); };
        player.is_exact = [](void *context, std::int64_t item) { return self(context).did("is_exact", item), std::int32_t(1); };
        player.set_volume = [](void *context, double volume) { self(context).did("set_volume", 0, volume); };
        player.set_muted = [](void *context, std::int32_t muted) { self(context).did("set_muted", 0, muted); };
        player.set_speed = [](void *context, double speed) { self(context).did("set_speed", 0, speed); };
        player.set_exclusive = [](void *context, std::int32_t exclusive) { self(context).did("set_exclusive", 0, exclusive); };
        player.set_output = [](void *context, baander_bytes name) { self(context).did("set_output " + text(name)); };
        player.follow_outputs = [](void *context) { self(context).did("follow_outputs"); };
        player.end_buffer = [](void *context, std::int64_t buffer, std::int32_t whole) { self(context).did("end_buffer", buffer, whole); };
        player.drop_buffer = [](void *context, std::int64_t buffer) { self(context).did("drop_buffer", buffer); };
        platform.player = &player;
        platform.measure_loudness = [](void *context, std::int64_t id, baander_bytes url) {
            self(context).calls++;
            self(context).measuring.emplace_back(id, text(url));
        };
    }
    FakeApp(const FakeApp &) = delete;
    FakeApp &operator=(const FakeApp &) = delete;

    static FakeApp &self(void *context) { return *static_cast<FakeApp *>(context); }

    baander_client *create() { return client = baander_client_create(&platform); }

    /** Runs the client while something is due. */
    void run()
    {
        while (releases == 0 && wake <= now) baander_client_run(client);
    }
    void advance(std::int64_t milliseconds)
    {
        now += milliseconds;
        run();
    }

    std::int64_t call(std::string_view name, const Json &parameters = Json::object())
    {
        return baander_client_call(client, bytes(name), bytes(parameters.dump()));
    }
    std::int64_t watch(std::string_view name) { return baander_client_watch(client, bytes(name), {}); }

    void answer(std::int64_t request, int status, std::string_view body, std::string_view type = "application/json")
    {
        openRequests.erase(request);
        const baander_header header{bytes("Content-Type"), bytes(type)};
        baander_client_http_head(client, request, status, &header, 1);
        baander_client_http_body(client, request, bytes(body));
        baander_client_http_done(client, request, BAANDER_HTTP_COMPLETE, {});
    }

    /** The events of one call or watch. */
    std::vector<Event> eventsOf(std::int64_t id) const
    {
        std::vector<Event> found;
        std::ranges::copy_if(events, std::back_inserter(found), [id](const Event &event) { return event.id == id; });
        return found;
    }

    baander_platform platform{};
    baander_player player{};
    baander_client *client = nullptr;
    std::int64_t now = 1000;
    std::int64_t wake = BAANDER_NEVER;
    unsigned char random = 0;
    /** Every callback but the log and the release. */
    int calls = 0;
    int releases = 0;

    std::vector<Event> events;
    std::vector<std::string> lines;
    std::function<void(const Event &)> onEvent;

    std::map<std::int64_t, Request> requests;
    std::set<std::int64_t> openRequests;
    std::vector<std::int64_t> cancelled;
    std::int64_t lastRequest = 0;
    std::function<void(std::int64_t, const Request &)> onRequest;
    std::function<void(std::int64_t)> onCancel;

    std::set<std::int64_t> openSockets;
    std::int64_t lastSocket = 0;
    std::string socketUrl;
    std::string socketOrigin;
    std::vector<std::string> sent;
    bool takesMessages = true;

    std::map<std::string, std::string> entries;
    std::string storageFailure;

    Json keyStore = Json::object({{"name", "keychain"}, {"usable", true}, {"faulty", false}, {"summary", "Keychain"}});
    std::set<std::string> keys;
    std::set<std::int64_t> openKeys;

    struct Command
    {
        std::string name;
        std::int64_t id = 0;
        double value = 0;

        friend bool operator==(const Command &, const Command &) = default;
    };
    /** What the player was told, in order. */
    std::vector<Command> commands;
    std::map<std::int64_t, Item> items;
    std::string playerFailure;
    /** What the last choice of a stream said besides its index. */
    std::string choice;
    /** The media to measure, by the number of the measurement. */
    std::vector<std::pair<std::int64_t, std::string>> measuring;

private:
    void did(std::string name, std::int64_t id = 0, double value = 0)
    {
        calls++;
        commands.push_back({std::move(name), id, value});
    }
    Item &take(const baander_player_item *item)
    {
        return items[item->id] = {.url = text(item->url), .buffer = item->buffer, .start = item->start, .level = item->level,
                                  .sound = {item->sound, item->sound + item->sound_count}, .paused = false,
                                  .frameRate = item->frame_rate, .loops = item->loops != 0, .staysAtEnd = item->stays_at_end != 0,
                                  .video = item->video != 0};
    }
    std::int32_t failed(baander_output *output)
    {
        baander_output_write(output, bytes(storageFailure));
        return BAANDER_FAILED;
    }
    std::int32_t opened(std::int64_t key, baander_output *output)
    {
        openKeys.insert(key);
        baander_output_write(output, bytes(R"({"algorithm":"ES256","jwk":{"kty":"EC","crv":"P-256","x":"eA","y":"eQ"}})"));
        return BAANDER_DONE;
    }
};

} // namespace baander::client::test
