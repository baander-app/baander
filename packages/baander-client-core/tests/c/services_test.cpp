#include "c/client.h"

#include "c/fake_app.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <array>
#include <cmath>
#include <limits>
#include <numbers>
#include <stdexcept>
#include <thread>

using namespace baander::client;
using baander::client::test::bytes;
using baander::client::test::FakeApp;

namespace {

/** The last client is ended with its app, so that the sanitizer sees what a test leaves. */
struct Fixture
{
    Fixture() { app.create(); }
    ~Fixture()
    {
        if (app.releases == 0) baander_client_destroy(app.client);
        CHECK(app.releases == 1);
        CHECK(app.openRequests.empty());
        CHECK(app.openSockets.empty());
        CHECK(app.openKeys.empty());
    }

    /** An operation that sends one request and reports what came of it. */
    void addFetch(HttpRequest request = {})
    {
        request.url = *Url::parse("https://baander.app/a");
        app.client->registry().addOperation("fetch", [this, request](const NamedCall &, Registry::Report report) {
            auto call = std::make_shared<std::unique_ptr<HttpCall>>();
            auto status = std::make_shared<int>(0);
            *call = app.client->http().start(request, {
                .head = [status](const HttpHead &head) { *status = head.status; },
                .done = [status, report](HttpResult result) {
                    report(NamedReply{
                        .value = Json::object({{"status", *status}, {"error", static_cast<int>(result.error)}, {"detail", result.detail}}),
                        .body = result.body,
                        .bodyType = {},
                    });
                },
            });
            return Connection([call] { call->reset(); });
        });
    }

    /** A state that is a connection, and reports what it hears. */
    void addTalk(std::size_t maximum = 0)
    {
        app.client->registry().addState("talk", [this, maximum](const NamedCall &, Registry::Report report) {
            const auto say = [report](std::string word) { report(NamedReply{.value = std::move(word)}); };
            talk = app.client->webSocket().open(
                {.url = *Url::parse("wss://baander.app/api/ws"), .origin = "https://baander.app", .maximumMessage = maximum},
                {
                    .opened = [say] { say("opened"); },
                    .received = [say](std::string_view text) { say("received " + std::string(text)); },
                    .ended = [say](const WebSocketEnd &end) { say((end.failed ? "failed " : "closed ") + end.reason); },
                });
            return Connection([this] { talk.reset(); });
        });
    }

    std::vector<std::string> words(std::int64_t id) const
    {
        std::vector<std::string> said;
        for (const auto &event : app.eventsOf(id)) said.push_back(event.value.string());
        return said;
    }

    FakeApp app;
    std::unique_ptr<WebSocketConnection> talk;
};

} // namespace

TEST_CASE("a client needs the whole table")
{
    FakeApp app;
    CHECK(baander_client_create(nullptr) == nullptr);
    SUBCASE("of this size") { app.platform.size -= sizeof(void *); }
    SUBCASE("with its events") { app.platform.event = nullptr; }
    SUBCASE("with a way to sign") { app.platform.key_sign = nullptr; }
    SUBCASE("with a key store") { app.platform.key_store_count = 0; }
    SUBCASE("with a player of this size") { app.player.size -= sizeof(void *); }
    SUBCASE("with a player that can open") { app.player.open = nullptr; }
    SUBCASE("with a player that has the functions of its abilities") { app.player.open_beside = nullptr; }
    SUBCASE("with a player that can select what it says it can") { app.player.select_track = nullptr; }
    SUBCASE("with a player that can show the subtitles it says it can") { app.player.show_subtitle_file = nullptr; }
    SUBCASE("with a place for the bytes of a player's buffer") { app.platform.http_receive = nullptr; }
    SUBCASE("with a device in JSON") { app.platform.device = bytes("tv"); }
    CHECK(app.create() == nullptr);
    CHECK(app.releases == 0);
    CHECK(baander_client_interface() == BAANDER_CLIENT_INTERFACE);
}

TEST_CASE_FIXTURE(Fixture, "the functions of a client only take a note")
{
    app.client->registry().addAction("add", [](const NamedCall &call) -> NamedOutcome {
        return NamedReply{.value = call.parameters["a"].integer() + call.parameters["b"].integer(), .body = call.body, .bodyType = call.bodyType};
    });
    const auto id = app.call("add", Json::object({{"a", 1}, {"b", 2}}));
    const auto with = baander_client_call_with_body(app.client, bytes("add"), {}, bytes("PNG"), bytes("image/png"));
    CHECK(app.events.empty());
    CHECK(app.wake <= app.now);
    app.run();
    REQUIRE(app.events.size() == 2);
    CHECK(app.events[0].id == id);
    CHECK_FALSE(app.events[0].failed);
    CHECK(app.events[0].value == Json(3));
    CHECK(app.events[1].id == with);
    CHECK(app.events[1].body == "PNG");
    CHECK(app.events[1].bodyType == "image/png");
}

TEST_CASE_FIXTURE(Fixture, "a call that makes no sense fails with its id")
{
    app.client->registry().addAction("add", [](const NamedCall &) -> NamedOutcome { return NamedReply{}; });
    const auto malformed = baander_client_call(app.client, bytes("add"), bytes("{\"a\":"));
    const auto list = baander_client_call(app.client, bytes("add"), bytes("[1]"));
    const auto unknown = app.watch("nothing");
    app.run();
    REQUIRE(app.events.size() == 3);
    CHECK(app.events[0].id == malformed);
    CHECK(app.events[0].failed);
    CHECK(app.events[0].value == Json::object({{"code", "invalid_parameters"}, {"message", "The parameters of add are not a JSON object."}}));
    CHECK(app.events[1].id == list);
    CHECK(app.events[2].id == unknown);
    CHECK(app.events[2].value["code"].string() == "unknown_name");
}

TEST_CASE_FIXTURE(Fixture, "a call from inside a callback is carried out in the next run")
{
    int calls = 0;
    app.client->registry().addAction("add", [&calls](const NamedCall &) -> NamedOutcome { return ++calls, NamedReply{}; });
    int duringEvent = 0;
    app.onEvent = [&](const FakeApp::Event &) {
        if (app.events.size() == 1) app.call("add"), duringEvent = calls;
    };
    app.call("add");
    app.run();
    CHECK(duringEvent == 1);
    CHECK(calls == 2);
    CHECK(app.events.size() == 2);
}

TEST_CASE_FIXTURE(Fixture, "no event follows the end of a call or a watch")
{
    Signal<> changed;
    app.client->registry().addState("volume", app.client->loop(), [] { return Json(1); }, changed);
    addFetch();
    const auto volume = app.watch("volume");
    const auto fetch = app.call("fetch");
    const auto unstarted = app.call("volume");
    baander_client_cancel(app.client, unstarted);
    app.run();
    CHECK(app.eventsOf(unstarted).empty());

    const auto request = app.lastRequest;
    baander_client_cancel(app.client, volume);
    baander_client_cancel(app.client, fetch);
    baander_client_cancel(app.client, 12345);
    app.run();
    CHECK(app.cancelled == std::vector{request});
    changed();
    app.run();
    CHECK(app.events.size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "a fault of the core is an event")
{
    app.client->registry().addAction("break", [](const NamedCall &) -> NamedOutcome { throw std::runtime_error("no luck"); });
    app.client->registry().addAction("add", [](const NamedCall &) -> NamedOutcome { return NamedReply{}; });
    addFetch();
    const auto id = app.call("break");
    app.call("add");
    app.run();
    REQUIRE(app.events.size() == 2);
    CHECK(app.events[0].id == id);
    CHECK(app.events[0].value["code"].string() == "internal_error");
    CHECK(app.events[0].value["message"].string() == "The client core failed: no luck");

    app.onEvent = [](const FakeApp::Event &event) {
        if (event.id != 0) throw std::runtime_error("later");
    };
    app.call("fetch");
    app.run();
    app.answer(app.lastRequest, 200, "");
    app.run();
    CHECK(app.events.back().id == 0);
    CHECK(app.events.back().failed);
}

TEST_CASE_FIXTURE(Fixture, "a request passes through the app")
{
    addFetch({.method = "POST", .url = {}, .headers = {{"Accept", "text/plain"}}, .body = "hello",
              .followRedirects = true, .inactivityTimeout = seconds(5), .maximumBody = 6});
    const auto id = app.call("fetch");
    app.run();
    const auto request = app.lastRequest;
    CHECK(app.requests[request].method == "POST");
    CHECK(app.requests[request].url == "https://baander.app/a");
    CHECK(app.requests[request].headers["Accept"] == "text/plain");
    CHECK(app.requests[request].body == "hello");
    CHECK(app.requests[request].followRedirects);
    CHECK(app.requests[request].timeout == 5000);

    SUBCASE("and its answer comes in parts")
    {
        CHECK(baander_client_http_head(app.client, request, 201, nullptr, 0) == BAANDER_DONE);
        CHECK(baander_client_http_body(app.client, request, bytes("abc")) == BAANDER_DONE);
        app.run();
        CHECK(baander_client_http_body(app.client, request, bytes("def")) == BAANDER_DONE);
        app.openRequests.erase(request);
        CHECK(baander_client_http_done(app.client, request, BAANDER_HTTP_COMPLETE, {}) == BAANDER_DONE);
        CHECK(app.eventsOf(id).empty());
        app.run();
        REQUIRE(app.eventsOf(id).size() == 1);
        CHECK(app.eventsOf(id)[0].value["status"].integer() == 201);
        CHECK(app.eventsOf(id)[0].body == "abcdef");
        CHECK(baander_client_http_done(app.client, request, BAANDER_HTTP_COMPLETE, {}) == BAANDER_MISSING);
    }
    SUBCASE("and its failure")
    {
        app.openRequests.erase(request);
        baander_client_http_done(app.client, request, BAANDER_HTTP_TIMED_OUT, bytes("slow"));
        app.run();
        CHECK(app.eventsOf(id)[0].value["error"].integer() == static_cast<int>(HttpError::TimedOut));
        CHECK(app.eventsOf(id)[0].value["detail"].string() == "slow");
    }
    SUBCASE("which is cancelled when the answer is too large")
    {
        CHECK(baander_client_http_body(app.client, request, bytes("abcdef")) == BAANDER_DONE);
        CHECK(baander_client_http_body(app.client, request, bytes("g")) == BAANDER_MISSING);
        CHECK(baander_client_http_done(app.client, request, BAANDER_HTTP_COMPLETE, {}) == BAANDER_MISSING);
        CHECK(app.cancelled.empty());
        app.run();
        CHECK(app.cancelled == std::vector{request});
        REQUIRE(app.eventsOf(id).size() == 1);
        CHECK(app.eventsOf(id)[0].value["error"].integer() == static_cast<int>(HttpError::TooLarge));
    }
    SUBCASE("which is cancelled although its end is on the way")
    {
        app.answer(request, 200, "");
        baander_client_cancel(app.client, id);
        app.run();
        CHECK(app.eventsOf(id).empty());
        CHECK(app.cancelled.empty());
    }
    CHECK(baander_client_http_head(app.client, 777, 200, nullptr, 0) == BAANDER_MISSING);
}

TEST_CASE_FIXTURE(Fixture, "the app may answer inside the start of a request")
{
    addFetch();
    app.onRequest = [this](std::int64_t id, const FakeApp::Request &) { app.answer(id, 200, "now"); };
    const auto id = app.call("fetch");
    app.run();
    REQUIRE(app.eventsOf(id).size() == 1);
    CHECK(app.eventsOf(id)[0].body == "now");
}

TEST_CASE_FIXTURE(Fixture, "a connection passes through the app")
{
    addTalk(8);
    const auto id = app.watch("talk");
    app.run();
    const auto socket = app.lastSocket;
    CHECK(app.socketUrl == "wss://baander.app/api/ws");
    CHECK(app.socketOrigin == "https://baander.app");
    CHECK_FALSE(talk->send("early"));
    CHECK(baander_client_socket_received(app.client, socket, bytes("early")) == BAANDER_MISSING);

    CHECK(baander_client_socket_opened(app.client, socket) == BAANDER_DONE);
    CHECK(baander_client_socket_received(app.client, socket, bytes("hello")) == BAANDER_DONE);
    app.run();
    CHECK(talk->send("hi"));
    app.takesMessages = false;
    CHECK_FALSE(talk->send("full"));
    CHECK(app.sent == std::vector<std::string>{"hi", "full"});

    SUBCASE("until the server closes it")
    {
        app.openSockets.erase(socket);
        CHECK(baander_client_socket_ended(app.client, socket, 0, bytes("bye")) == BAANDER_DONE);
        CHECK(baander_client_socket_ended(app.client, socket, 1, {}) == BAANDER_MISSING);
        CHECK_FALSE(talk->send("late"));
        app.run();
        CHECK(words(id) == std::vector<std::string>{"opened", "received hello", "closed bye"});
    }
    SUBCASE("until a message is too large")
    {
        CHECK(baander_client_socket_received(app.client, socket, bytes("123456789")) == BAANDER_MISSING);
        CHECK(app.openSockets.empty());
        app.run();
        CHECK(words(id).back() == "failed A message is larger than expected.");
    }
    SUBCASE("until nobody listens")
    {
        baander_client_socket_received(app.client, socket, bytes("late"));
        baander_client_cancel(app.client, id);
        app.run();
        CHECK(app.openSockets.empty());
        CHECK(words(id).size() == 2);
    }
}

TEST_CASE_FIXTURE(Fixture, "entries are the app's")
{
    app.run();
    Storage &storage = app.client->storage();
    CHECK(storage.read("a").value() == std::nullopt);
    CHECK(storage.write("logouts/a", std::string_view("x\0y", 3)).has_value());
    CHECK(storage.write("logouts/b", "z").has_value());
    CHECK(storage.write("session", "s").has_value());
    CHECK(storage.read("logouts/a").value() == std::string("x\0y", 3));
    CHECK(storage.list("logouts/") == std::vector<std::string>{"logouts/a", "logouts/b"});
    CHECK(storage.remove("logouts/a").has_value());
    CHECK(storage.remove("logouts/a").has_value());
    app.storageFailure = "The disk is full.";
    CHECK(storage.read("session").error() == "The disk is full.");
    CHECK(storage.write("session", "s").error() == "The disk is full.");
    CHECK(storage.remove("session").error() == "The disk is full.");
}

TEST_CASE_FIXTURE(Fixture, "keys are the app's")
{
    app.run();
    KeyStore &store = *app.client->keyStores().at(0);
    CHECK(store.name() == "keychain");
    CHECK(store.probe().usable);
    CHECK(store.probe().summary == "Keychain");
    CHECK(store.load("a").error() == "There is no key a.");
    {
        const auto key = store.create("a").value();
        CHECK(key->algorithm() == "ES256");
        CHECK(key->publicJwk()["crv"].string() == "P-256");
        CHECK(key->sign("input").value() == "signature");
        CHECK(app.openKeys.size() == 1);
        app.openKeys.clear();
        CHECK(key->sign("input").error() == "The key is not open.");
    }
    REQUIRE(store.load("a").has_value());
    CHECK(app.openKeys.empty());
    CHECK(store.remove("a").has_value());
    CHECK(store.remove("a").has_value());
    CHECK_FALSE(store.load("a").has_value());
}

TEST_CASE("an app may play nothing")
{
    FakeApp app;
    app.platform.player = nullptr;
    app.platform.http_receive = nullptr;
    REQUIRE(app.create() != nullptr);
    CHECK(app.client->player() == nullptr);
    CHECK(baander_client_player_event(app.client, BAANDER_ITEM_STARTED, 1, 0) == BAANDER_MISSING);
    CHECK(baander_client_player_outputs(app.client, nullptr, 0) == BAANDER_MISSING);
    CHECK(baander_client_player_contents(app.client, 1, nullptr, 0, nullptr, 0) == BAANDER_MISSING);
    baander_client_destroy(app.client);
}

TEST_CASE("a player leaves out the functions of abilities it lacks")
{
    FakeApp app;
    app.player.abilities = BAANDER_PLAYER_GAPLESS;
    app.player.append = nullptr;
    app.player.drop_following = nullptr;
    app.player.open_beside = nullptr;
    app.player.set_sound = nullptr;
    app.player.set_audio_delay = nullptr;
    app.player.is_exact = nullptr;
    app.player.set_exclusive = nullptr;
    app.player.set_output = nullptr;
    app.player.follow_outputs = nullptr;
    app.player.prepare = nullptr;
    app.player.select_track = nullptr;
    app.player.show_subtitle_file = nullptr;
    app.player.hide_subtitle_file = nullptr;
    app.player.set_subtitle_delay = nullptr;
    REQUIRE(app.create() != nullptr);
    CHECK_FALSE(app.client->player()->isExact(1));
    CHECK(app.client->player()->prepare().has_value());
    const PlayerAbilities abilities = app.client->player()->abilities();
    CHECK(abilities.gapless);
    CHECK_FALSE(abilities.followingItems);
    CHECK_FALSE(abilities.secondItem);
    CHECK_FALSE(abilities.processing);
    CHECK_FALSE(abilities.exclusiveOutput);
    CHECK_FALSE(abilities.audioDelay);
    CHECK_FALSE(abilities.outputs);
    CHECK_FALSE(abilities.analysis);
    CHECK_FALSE(abilities.trackSelection);
    CHECK_FALSE(abilities.subtitles);
    CHECK_FALSE(abilities.styledSubtitles);
    baander_client_destroy(app.client);
}

TEST_CASE_FIXTURE(Fixture, "the player is the app's")
{
    using Command = FakeApp::Command;
    Player &player = *app.client->player();
    const PlayerAbilities abilities = player.abilities();
    CHECK(abilities.followingItems);
    CHECK(abilities.secondItem);
    CHECK(abilities.processing);
    CHECK(abilities.exclusiveOutput);
    CHECK(abilities.audioDelay);
    CHECK(abilities.outputs);
    CHECK(abilities.analysis);
    CHECK(abilities.trackSelection);
    CHECK(abilities.subtitles);
    CHECK(abilities.styledSubtitles);

    SUBCASE("and gets whole items")
    {
        const std::vector<SoundStage> sound{
            Gain{.factor = 0.5}, Biquad{.b0 = 1, .b1 = 2, .b2 = 3, .a1 = 4, .a2 = 5},
            Compressor{.threshold = -20, .ratio = 3, .knee = 6, .attack = 10, .release = 200},
            ChannelMatrix{.direct = 0.8, .cross = 0.2}, Limiter{.limit = 0.9}};
        CHECK(player.open({.id = 7, .url = "https://baander.app/a", .start = 30, .level = 0.25, .sound = sound}, true).has_value());
        const FakeApp::Item &item = app.items.at(7);
        CHECK(item.url == "https://baander.app/a");
        CHECK(item.buffer == 0);
        CHECK(item.start == 30);
        CHECK(item.level == 0.25);
        CHECK(item.paused);
        REQUIRE(item.sound.size() == 5);
        const auto check = [&item](std::size_t at, std::int32_t kind, std::array<double, 5> values) {
            CHECK(item.sound[at].kind == kind);
            CHECK(std::ranges::equal(item.sound[at].values, values));
        };
        check(0, BAANDER_SOUND_GAIN, {0.5});
        check(1, BAANDER_SOUND_BIQUAD, {1, 2, 3, 4, 5});
        check(2, BAANDER_SOUND_COMPRESSOR, {-20, 3, 6, 10, 200});
        check(3, BAANDER_SOUND_CHANNEL_MATRIX, {0.8, 0.2});
        check(4, BAANDER_SOUND_LIMITER, {0.9});

        CHECK(player.append({.id = 8, .url = {}, .buffer = 3, .sound = {}}));
        CHECK(app.items.at(8).buffer == 3);
        CHECK(app.items.at(8).sound.empty());
        CHECK_FALSE(player.openBeside({.id = 9, .url = {}, .sound = {}}));
        CHECK(player.open({.id = 11, .url = {}, .frameRate = 24, .staysAtEnd = true}, false).has_value());
        CHECK(app.items.at(11).frameRate == 24);
        CHECK(app.items.at(11).staysAtEnd);
        CHECK_FALSE(app.items.at(11).loops);
        CHECK(player.open({.id = 12, .url = {}, .loops = true}, false).has_value());
        CHECK(app.items.at(12).loops);
        CHECK_FALSE(app.items.at(12).staysAtEnd);
        CHECK_FALSE(app.items.at(12).video);
        CHECK(player.open({.id = 13, .url = {}, .isVideo = true}, false).has_value());
        CHECK(app.items.at(13).video);
        CHECK(player.prepare().has_value());
        app.playerFailure = "There is no sound card.";
        CHECK(player.prepare().error() == "There is no sound card.");
        CHECK(player.open({.id = 10, .url = {}, .sound = {}}, false).error() == "There is no sound card.");
    }
    SUBCASE("and is told each command")
    {
        player.setPaused(7, true);
        player.setPaused(7, false);
        player.seek(7, 61.5);
        CHECK(player.position(7) == 12.5);
        player.setLevel(7, 0.5);
        player.setSound(7, {Gain{.factor = 2}});
        player.setAudioDelay(7, -0.1);
        CHECK(player.isExact(7));
        player.dropFollowing();
        player.close(7);
        player.setVolume(0.3);
        player.setMuted(true);
        player.setSpeed(1.02);
        player.setExclusive(true);
        player.setOutput("hdmi");
        player.followOutputs();
        player.endBuffer(4, true);
        player.endBuffer(5, false);
        player.dropBuffer(5);
        CHECK(app.commands == std::vector<Command>{
            {"set_paused", 7, 1}, {"set_paused", 7, 0}, {"seek", 7, 61.5}, {"position", 7}, {"set_level", 7, 0.5}, {"set_sound", 7, 1},
            {"set_audio_delay", 7, -0.1}, {"is_exact", 7}, {"drop_following"}, {"close", 7}, {"set_volume", 0, 0.3}, {"set_muted", 0, 1},
            {"set_speed", 0, 1.02}, {"set_exclusive", 0, 1}, {"set_output hdmi"}, {"follow_outputs"}, {"end_buffer", 4, 1},
            {"end_buffer", 5, 0}, {"drop_buffer", 5}});
    }
    SUBCASE("and chooses streams and subtitles")
    {
        CHECK(player.selectTrack(7, {.kind = TrackKind::Video, .stream = 0}));
        CHECK(app.choice == "0 of 0   0");
        CHECK(player.selectTrack(7, {.kind = TrackKind::Audio, .stream = 2, .place = 1, .count = 3, .codec = "eac3", .language = "dan", .channels = 6}));
        CHECK(app.choice == "1 of 3 eac3 dan 6");
        CHECK_FALSE(player.selectTrack(7, {.kind = TrackKind::Subtitle, .stream = 9}));
        CHECK(player.selectTrack(7, {.kind = TrackKind::Subtitle}));
        CHECK(player.showSubtitleFile(7, {.bytes = "WEBVTT", .format = "vtt", .title = "Dansk", .language = "da",
                                          .fonts = {{.key = "f5", .bytes = "FONT", .mimeType = "font/ttf"}}}));
        player.setSubtitleDelay(7, 0.5);
        player.hideSubtitleFile(7);
        CHECK(app.items.at(7).subtitle == std::vector<std::string>{"Dansk", "da", "vtt", "WEBVTT", "f5 font/ttf FONT"});
        CHECK(app.commands == std::vector<Command>{
            {"select_track 0", 7, 0}, {"select_track 1", 7, 2}, {"select_track 2", 7, 9}, {"select_track 2", 7, -1},
            {"show_subtitle_file", 7, 1}, {"set_subtitle_delay", 7, 0.5}, {"hide_subtitle_file", 7}});
    }
    SUBCASE("and is not called after the end")
    {
        baander_client::Use use(*app.client);
        baander_client_destroy(app.client);
        const int calls = app.calls;
        CHECK_FALSE(player.prepare().has_value());
        CHECK_FALSE(player.open({.id = 7, .url = {}, .sound = {}}, false).has_value());
        CHECK_FALSE(player.append({.id = 8, .url = {}, .sound = {}}));
        CHECK(player.position(7) == 0);
        player.close(7);
        CHECK(app.calls == calls);
    }
}

TEST_CASE_FIXTURE(Fixture, "what the player reports arrives in the next run")
{
    std::vector<std::string> said;
    ItemContents contents;
    const auto word = [&said](std::string name) {
        return [&said, name](auto... values) { said.push_back(name + (std::string() + ... + (' ' + std::to_string(static_cast<int>(values))))); };
    };
    PlayerHandlers handlers{
        .started = word("started"),
        .settled = word("settled"),
        .ended = word("ended"),
        .position = word("position"),
        .duration = word("duration"),
        .sampleRate = word("sampleRate"),
        .buffered = word("buffered"),
        .contentsChanged = [&](ItemId id, const ItemContents &found) {
            said.push_back("contents " + std::to_string(id));
            contents = found;
        },
        .frameRate = word("frameRate"),
        .hdrChanged = word("hdrChanged"),
        .passthroughChanged = word("passthroughChanged"),
        .pauseChanged = word("pauseChanged"),
        .waitingChanged = word("waitingChanged"),
        .loading = word("loading"),
        .exactnessChanged = word("exactnessChanged"),
        .outputsChanged = [&said](const std::vector<AudioOutput> &outputs) {
            for (const AudioOutput &output : outputs) said.push_back(output.name + '=' + output.label);
        },
        .bufferWanted = word("bufferWanted"),
        .bufferGrew = word("bufferGrew"),
        .bufferFailed = word("bufferFailed"),
    };
    app.run();
    app.client->player()->setHandlers(std::move(handlers));
    const auto report = [this](std::int32_t event, double value = 0) { return baander_client_player_event(app.client, event, 7, value); };
    CHECK(report(BAANDER_ITEM_STARTED) == BAANDER_DONE);
    CHECK(said.empty());
    report(BAANDER_ITEM_SETTLED);
    report(BAANDER_ITEM_POSITION, 61);
    report(BAANDER_ITEM_DURATION, 200);
    report(BAANDER_ITEM_SAMPLE_RATE, 44100);
    report(BAANDER_ITEM_PAUSED, 1);
    report(BAANDER_ITEM_WAITING, 1);
    report(BAANDER_ITEM_EXACTNESS);
    report(BAANDER_BUFFER_WANTED);
    report(BAANDER_BUFFER_GREW);
    report(BAANDER_BUFFER_FAILED);
    report(BAANDER_ITEM_ENDED, BAANDER_END_FINISHED);
    report(BAANDER_ITEM_ENDED, BAANDER_END_FAILED);
    report(BAANDER_ITEM_ENDED, BAANDER_END_NO_OUTPUT);
    report(BAANDER_ITEM_ENDED, BAANDER_END_NO_PLACES);
    report(BAANDER_ITEM_BUFFERED, 90);
    report(BAANDER_ITEM_FRAME_RATE, 24);
    report(BAANDER_ITEM_HDR, 1);
    report(BAANDER_ITEM_PASSTHROUGH, 1);
    report(BAANDER_ITEM_LOADING);
    report(BAANDER_ITEM_SAMPLE_RATE, std::numeric_limits<double>::quiet_NaN());
    report(BAANDER_ITEM_ENDED, std::numeric_limits<double>::infinity());
    CHECK(report(0) == BAANDER_MISSING);
    CHECK(report(99) == BAANDER_MISSING);
    const std::array outputs{baander_audio_output{bytes("hdmi"), bytes("Television")}, baander_audio_output{bytes("usb"), bytes("Headphones")}};
    CHECK(baander_client_player_outputs(app.client, outputs.data(), outputs.size()) == BAANDER_DONE);
    const std::array tracks{
        baander_track{.kind = BAANDER_TRACK_VIDEO, .stream = 0, .language = {}, .title = {}, .codec = bytes("hevc"), .channels = 0, .flags = 0},
        baander_track{.kind = BAANDER_TRACK_AUDIO, .stream = 1, .language = bytes("en"), .title = bytes("Director"), .codec = bytes("aac"),
                      .channels = 6, .flags = BAANDER_TRACK_DEFAULT | BAANDER_TRACK_COMMENTARY | BAANDER_TRACK_PLAYING},
        baander_track{.kind = BAANDER_TRACK_SUBTITLE, .stream = 3, .language = bytes("da"), .title = {}, .codec = bytes("dvd_subtitle"),
                      .channels = 0, .flags = BAANDER_TRACK_FORCED | BAANDER_TRACK_SDH | BAANDER_TRACK_PICTURES}};
    const baander_chapter chapter{.start = 0, .end = 90, .title = bytes("Opening")};
    CHECK(baander_client_player_contents(app.client, 7, tracks.data(), tracks.size(), &chapter, 1) == BAANDER_DONE);
    app.run();
    CHECK(said == std::vector<std::string>{
        "started 7", "settled 7", "position 7 61", "duration 7 200", "sampleRate 7 44100", "pauseChanged 7 1", "waitingChanged 7 1",
        "exactnessChanged", "bufferWanted 7", "bufferGrew 7", "bufferFailed 7", "ended 7 0", "ended 7 1", "ended 7 2", "ended 7 3",
        "buffered 7 90", "frameRate 7 24", "hdrChanged 7 1", "passthroughChanged 7 1", "loading 7", "sampleRate 7 0", "ended 7 1", "hdmi=Television", "usb=Headphones", "contents 7"});
    CHECK(contents == ItemContents{
        .audioTracks = {{.key = "1", .index = 1, .language = "en", .title = "Director", .codec = "aac", .channels = 6,
                         .isDefault = true, .isCommentary = true}},
        .subtitleTracks = {{.key = "3", .sourceKind = "embedded", .listingRevision = {}, .fontKeys = {}, .index = 3, .language = "da",
                            .title = {}, .codec = "dvd_subtitle", .isDefault = false, .isForced = true, .isSdh = true, .isText = false}},
        .chapters = {{.start = 0, .end = 90, .title = "Opening"}},
        .playingAudio = 1});

    app.client->player()->setHandlers({});
    report(BAANDER_ITEM_STARTED);
    app.run();
    CHECK(said.size() == 25);
}

TEST_CASE_FIXTURE(Fixture, "a request fills a buffer of the player")
{
    app.run();
    std::unique_ptr<HttpCall> call;
    std::vector<std::string> heard;
    HttpBody place = HttpBody::Sink;
    call = app.client->http().start(
        {.url = *Url::parse("https://baander.app/a"), .headers = {}, .body = {}, .sink = app.client->player()->fillBuffer(3)},
        {
            .head = [&](const HttpHead &head) {
                heard.push_back(std::to_string(head.status));
                call->receive(place);
            },
            .done = [&](const HttpResult &result) { heard.push_back("done " + result.body); },
        });
    const auto request = app.lastRequest;
    CHECK(app.requests[request].buffer == 3);

    SUBCASE("when the answer is good")
    {
        baander_client_http_head(app.client, request, 200, nullptr, 0);
        CHECK(app.requests[request].intoBuffer == std::nullopt);
        app.run();
        CHECK(app.requests[request].intoBuffer == true);
        baander_client_http_done(app.client, request, BAANDER_HTTP_COMPLETE, {});
        app.run();
        CHECK(heard == std::vector<std::string>{"200", "done "});
    }
    SUBCASE("and not when it is a refusal")
    {
        place = HttpBody::Memory;
        baander_client_http_head(app.client, request, 503, nullptr, 0);
        app.run();
        CHECK(app.requests[request].intoBuffer == false);
        baander_client_http_body(app.client, request, bytes("busy"));
        baander_client_http_done(app.client, request, BAANDER_HTTP_COMPLETE, {});
        app.run();
        CHECK(heard == std::vector<std::string>{"503", "done busy"});
    }
    SUBCASE("unless it broke off with its head")
    {
        baander_client_http_head(app.client, request, 200, nullptr, 0);
        baander_client_http_done(app.client, request, BAANDER_HTTP_INTERRUPTED, {});
        app.run();
        CHECK(app.requests[request].intoBuffer == std::nullopt);
        CHECK(heard == std::vector<std::string>{"200", "done "});
    }
    app.openRequests.erase(request);
    call.reset();
    CHECK(app.cancelled.empty());
}

TEST_CASE("a call for a file has its bytes go to the app")
{
    Fixture fixture;
    FakeApp &app = fixture.app;
    app.run();
    app.client->registry().addOperation("file", [&app](const NamedCall &given, Registry::Report report) {
        HttpRequest request{.url = *Url::parse("https://baander.app/a"), .headers = {}, .body = {}, .sink = given.sink};
        auto call = std::make_shared<std::unique_ptr<HttpCall>>();
        *call = app.client->http().start(request, {
            .head = [call, isFile = given.sink != nullptr](const HttpHead &) { if (isFile) (*call)->receive(HttpBody::Sink); },
            .done = [report](HttpResult result) { report(NamedReply{.value = {}, .body = std::move(result.body), .bodyType = "image/png"}); },
        });
        return Connection([call] { call->reset(); });
    });
    const std::int64_t id = baander_client_call_for_file(app.client, bytes("file"), {});
    const std::int64_t other = baander_client_call(app.client, bytes("file"), {});
    app.run();
    REQUIRE(app.openRequests.size() == 2);
    const std::int64_t request = *app.openRequests.begin();
    CHECK(app.requests[request].buffer == id);
    CHECK(app.requests[*app.openRequests.rbegin()].buffer == 0);

    baander_client_http_head(app.client, request, 200, nullptr, 0);
    app.run();
    CHECK(app.requests[request].intoBuffer == true);
    CHECK(app.eventsOf(id).empty());
    baander_client_http_done(app.client, request, BAANDER_HTTP_COMPLETE, {});
    app.openRequests.erase(request);
    app.run();
    REQUIRE(app.eventsOf(id).size() == 1);
    CHECK(app.eventsOf(id)[0].body.empty());
    CHECK(app.eventsOf(id)[0].bodyType == "image/png");
    baander_client_cancel(app.client, other);
    app.run();
}

TEST_CASE("an app without a place for files gets them with the event")
{
    FakeApp app;
    app.platform.player = nullptr;
    app.platform.http_receive = nullptr;
    app.create();
    app.run();
    bool hasPlace = true;
    app.client->registry().addAction("file", [&hasPlace](const NamedCall &given) {
        hasPlace = given.sink != nullptr;
        return NamedReply{.value = {}, .body = "PNG", .bodyType = {}};
    });
    const std::int64_t id = baander_client_call_for_file(app.client, bytes("file"), {});
    app.run();
    CHECK_FALSE(hasPlace);
    CHECK(app.eventsOf(id)[0].body == "PNG");
    baander_client_destroy(app.client);
}

namespace {

/** Half a second of a tone, which the source hands over in parts. */
struct Tone
{
    explicit Tone(int channels_) : channels(channels_)
    {
        for (int frame = 0; frame < 24000; ++frame) {
            const float value = static_cast<float>(0.4 * std::sin(2 * std::numbers::pi * 997 * frame / 48000));
            samples.insert(samples.end(), static_cast<std::size_t>(channels), value);
        }
    }

    static std::int32_t write(void *context, baander_sample_sink *sink)
    {
        const Tone &tone = *static_cast<Tone *>(context);
        const std::size_t part = 577 * static_cast<std::size_t>(tone.channels);
        for (std::size_t at = 0; at < tone.samples.size(); at += part) {
            baander_sample_sink_write(sink, tone.samples.data() + at, std::min(part, tone.samples.size() - at));
        }
        return tone.isWhole ? 1 : 0;
    }

    int channels;
    std::vector<float> samples{};
    bool isWhole = true;
};

} // namespace

TEST_CASE("an app measures decoded samples as the core does, on any thread")
{
    Tone tone(2);
    baander_loudness loudness{};
    loudness.size = sizeof(loudness);
    std::int32_t status = BAANDER_FAILED;
    std::thread([&] { status = baander_measure_loudness(48000, 2, &Tone::write, &tone, &loudness); }).join();
    REQUIRE(status == BAANDER_DONE);
    const auto expected = measureLoudness(48000, 2, [&tone](const SampleSink &sink) {
        sink(tone.samples);
        return true;
    });
    REQUIRE(expected);
    CHECK(loudness.integrated_lufs == expected->integratedLufs);
    CHECK(loudness.sample_peak_dbfs == expected->samplePeakDbfs);
    CHECK(loudness.true_peak_dbtp == expected->truePeakDbtp);
    CHECK(loudness.sample_rate == 48000);
    CHECK(loudness.channels == 2);

    CHECK(baander_measure_loudness(0, 2, &Tone::write, &tone, &loudness) == BAANDER_FAILED);
    CHECK(baander_measure_loudness(48000, 2, nullptr, &tone, &loudness) == BAANDER_FAILED);
    CHECK(baander_measure_loudness(48000, 2, &Tone::write, &tone, nullptr) == BAANDER_FAILED);
    tone.isWhole = false;
    CHECK(baander_measure_loudness(48000, 2, &Tone::write, &tone, &loudness) == BAANDER_FAILED);
    tone.isWhole = true;
    loudness.size -= 1;
    CHECK(baander_measure_loudness(48000, 2, &Tone::write, &tone, &loudness) == BAANDER_FAILED);
}

TEST_CASE_FIXTURE(Fixture, "the app measures media for the core")
{
    LoudnessMeter *meter = app.client->loudnessMeter();
    REQUIRE(meter != nullptr);
    std::vector<std::optional<Loudness>> heard;
    const auto hear = [&heard](const std::optional<Loudness> &loudness) { heard.push_back(loudness); };
    meter->measure("https://media.baander.app/a", hear);
    meter->measure("https://media.baander.app/b", hear);
    REQUIRE(app.measuring.size() == 2);
    CHECK(app.measuring[0].second == "https://media.baander.app/a");
    CHECK(app.measuring[0].first != app.measuring[1].first);

    const baander_loudness loudness{.size = sizeof(loudness), .integrated_lufs = -9, .sample_peak_dbfs = -1, .true_peak_dbtp = -0.5,
                                    .sample_rate = 44100, .channels = 2};
    CHECK(baander_client_loudness_measured(app.client, app.measuring[1].first, nullptr) == BAANDER_DONE);
    CHECK(baander_client_loudness_measured(app.client, app.measuring[0].first, &loudness) == BAANDER_DONE);
    CHECK(baander_client_loudness_measured(app.client, app.measuring[0].first, &loudness) == BAANDER_MISSING);
    CHECK(heard.empty());
    app.run();
    REQUIRE(heard.size() == 2);
    CHECK_FALSE(heard[0]);
    CHECK(heard[1] == Loudness{.integratedLufs = -9, .samplePeakDbfs = -1, .truePeakDbtp = -0.5, .sampleRate = 44100, .channels = 2, .sampleFormat = {}});
}

TEST_CASE("an app may measure nothing")
{
    FakeApp app;
    app.platform.measure_loudness = nullptr;
    REQUIRE(app.create() != nullptr);
    CHECK(app.client->loudnessMeter() == nullptr);
    CHECK(baander_client_loudness_measured(app.client, 1, nullptr) == BAANDER_MISSING);
    baander_client_destroy(app.client);
}

TEST_CASE("the client of a household needs a hasher that is whole, or none")
{
    FakeApp app;
    baander_pin_hasher hasher{.size = sizeof(hasher), .argon2id = [](void *, const baander_pin *, baander_output *) { return std::int32_t(BAANDER_DONE); }};
    CHECK(baander_client_create_for_household(nullptr, &hasher) == nullptr);
    SUBCASE("a smaller table")
    {
        hasher.size -= 1;
        CHECK(baander_client_create_for_household(&app.platform, &hasher) == nullptr);
    }
    SUBCASE("a hasher that cannot hash")
    {
        hasher.argon2id = nullptr;
        CHECK(baander_client_create_for_household(&app.platform, &hasher) == nullptr);
    }
    SUBCASE("a hasher is not needed")
    {
        app.client = baander_client_create_for_household(&app.platform, nullptr);
        REQUIRE(app.client != nullptr);
        const std::int64_t members = app.call("members");
        app.run();
        CHECK(app.eventsOf(members).at(0).value["pins"] == Json(false));
        baander_client_destroy(app.client);
        CHECK(app.releases == 1);
    }
}

TEST_CASE("the app hashes a PIN with the parameters it is given")
{
    struct Hashing
    {
        std::string asked;
        std::string answer;
        std::int32_t status = BAANDER_DONE;
    } hashing{.asked = {}, .answer = "12345678"};
    c::Platform platform;
    platform.table.context = &hashing;
    c::PlatformPinHasher hasher(platform, {.size = sizeof(baander_pin_hasher), .argon2id = [](void *context, const baander_pin *pin, baander_output *output) {
        Hashing &app = *static_cast<Hashing *>(context);
        app.asked = test::text(pin->digits) + " " + test::text(pin->salt) + " " + std::to_string(pin->memory_kib) + " " + std::to_string(pin->iterations)
            + " " + std::to_string(pin->lanes) + " " + std::to_string(pin->hash_size);
        baander_output_write(output, bytes(app.answer));
        return app.status;
    }});
    CHECK(hasher.argon2id("2468", "salt", {.memoryKiB = 64, .iterations = 3, .lanes = 2}, 8) == "12345678");
    CHECK(hashing.asked == "2468 salt 64 3 2 8");
    CHECK(hasher.argon2id("2468", "salt", {}, 32).error() == "The hash of the PIN has the wrong size.");
    hashing.status = BAANDER_FAILED;
    hashing.answer = "There is no memory.";
    CHECK(hasher.argon2id("2468", "salt", {}, 32).error() == "There is no memory.");
    hashing.asked.clear();
    platform.ended = true;
    CHECK_FALSE(hasher.argon2id("2468", "salt", {}, 32));
    CHECK(hashing.asked.empty());
}

TEST_CASE("the end of a client")
{
    Fixture fixture;
    FakeApp &app = fixture.app;
    fixture.addFetch();
    fixture.addTalk();
    const auto fetch = app.call("fetch");
    app.watch("talk");
    app.run();
    std::shared_ptr<DpopKey> key = app.client->keyStores().at(0)->create("a").value();
    app.client->registry().addAction("hold", [key](const NamedCall &) -> NamedOutcome { return NamedReply{}; });
    key.reset();
    REQUIRE(app.openRequests.size() == 1);
    REQUIRE(app.openSockets.size() == 1);
    REQUIRE(app.openKeys.size() == 1);

    SUBCASE("closes what is open and releases the app")
    {
        app.call("hold");
        const auto events = app.events.size();
        baander_client_destroy(app.client);
        CHECK(app.events.size() == events);
        CHECK(app.wake == BAANDER_NEVER);
    }
    SUBCASE("inside a callback releases the app when the run is over")
    {
        int callsAtEnd = 0;
        app.onEvent = [&](const FakeApp::Event &event) {
            if (event.id != fetch) return;
            baander_client_destroy(app.client);
            CHECK(app.openSockets.empty());
            CHECK(app.openKeys.empty());
            CHECK(app.releases == 0);
            callsAtEnd = app.calls;
        };
        app.answer(app.lastRequest, 200, "");
        app.call("hold");
        baander_client_run(app.client);
        CHECK(app.calls == callsAtEnd);
    }
    SUBCASE("inside a callback of a run that a callback has started")
    {
        app.onEvent = [&](const FakeApp::Event &event) {
            if (event.id == fetch) {
                app.call("hold");
                baander_client_run(app.client);
                CHECK(app.releases == 0);
            } else {
                baander_client_destroy(app.client);
            }
        };
        app.answer(app.lastRequest, 200, "");
        baander_client_run(app.client);
    }
    SUBCASE("lets the app talk to it while it cancels")
    {
        app.onCancel = [&](std::int64_t request) {
            CHECK(baander_client_http_done(app.client, request, BAANDER_HTTP_INTERRUPTED, {}) == BAANDER_MISSING);
            CHECK(app.call("hold") == 0);
        };
        baander_client_destroy(app.client);
    }
    CHECK(app.releases == 1);
    CHECK(app.openRequests.empty());
    CHECK(app.openSockets.empty());
    CHECK(app.openKeys.empty());
}
