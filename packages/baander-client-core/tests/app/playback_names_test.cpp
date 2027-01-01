#include "baander/client/app/personal_client.h"

#include "support/fake_keys.h"
#include "support/fake_media.h"
#include "support/fake_party_server.h"
#include "support/fake_playback_server.h"
#include "support/fake_player.h"
#include "support/fake_storage.h"
#include "support/manual_host.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <chrono>
#include <deque>
#include <functional>
#include <memory>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

using namespace std::chrono_literals;
using namespace baander::client;
using namespace baander::client::test;

namespace {

/** An app in another language, which knows names and JSON only, beside a server. */
struct App : FakeMedia
{
    /** What one watch reported last. */
    struct Watched
    {
        Json value;
        int reports = 0;
        Connection connection;
    };

    explicit App(bool withPlayer = true, std::string partyKind = "jam", const std::string &kind = "tv")
        : party(clock.loop, server, std::move(partyKind))
    {
        party.takesPart = false;
        server.other = [this](const FakePlaybackServer::Request &request) -> std::optional<FakePlaybackServer::Reply> {
            if (request.path == "/api/auth/login") return FakePlaybackServer::Reply{.status = 200, .body = signedIn()};
            return answer(clock.loop.wallNow(), request);
        };
        REQUIRE(StoredServerAddress(storage).save("https://music.baander.app"));
        client = std::make_unique<PersonalClient>(
            ClientServices{.loop = clock.loop, .http = server, .webSocket = server, .storage = storage, .keyStores = {&keys},
                           .log = log, .player = withPlayer ? &player : nullptr,
                           .device = appDeviceOf(*Json::parse(R"({"name":"Living room","kind":")" + kind + R"(","music":{"audioCodecs":["flac"]}})"))},
            names);
        call("session.login", Json::object({{"email", "bo@baander.app"}, {"password", "secret123"}}));
        REQUIRE(clock.advanceUntil([this] { return get("playback.devices")["connected"].boolean(); }));
    }
    ~App() { names = {}; }

    static Json signedIn()
    {
        return Json::object({{"data", Json::object({
            {"user", Json::object({{"publicId", FakePartyServer::kUser}, {"name", "Bo"}, {"email", "bo@baander.app"}, {"emailVerifiedAt", "2026-01-02T03:04:05Z"}})},
            {"accessToken", "access"}, {"refreshToken", "refresh"}, {"expiresIn", 86400},
        })}});
    }

    /** The failure of a call, empty for one that was done or goes on. */
    std::string call(std::string_view name, Json parameters = Json::object())
    {
        std::string failure;
        calls.push_back(names.call(name, {.parameters = std::move(parameters)}, [&failure, during = std::weak_ptr(alive = std::make_shared<bool>())](const NamedOutcome &outcome) {
            if (!during.expired() && !outcome) failure = outcome.error().code;
        }));
        alive.reset();
        clock.settle();
        return failure;
    }
    Json get(std::string_view name)
    {
        Json value;
        const Connection asked = names.call(name, {}, [&value](const NamedOutcome &outcome) {
            if (outcome) value = outcome->value;
        });
        return value;
    }
    std::shared_ptr<Watched> watch(std::string_view name)
    {
        auto watched = std::make_shared<Watched>();
        watched->connection = names.watch(name, {}, [to = watched.get()](const NamedOutcome &outcome) {
            REQUIRE(outcome);
            to->value = outcome->value;
            ++to->reports;
        });
        return watched;
    }

    /** Waits until the state has this member. */
    bool reaches(std::string_view name, std::string_view member, const Json &wanted)
    {
        return clock.advanceUntil([&] { return get(name)[member] == wanted; });
    }
    bool plays(std::string_view title)
    {
        return clock.advanceUntil([&] {
            const Json item = get("playback");
            return item["title"].string() == title && item["playing"].boolean();
        });
    }

    static Json album(std::initializer_list<const char *> ids)
    {
        Json tracks = Json::array();
        for (const char *id : ids) tracks.append(Json::object({{"publicId", id}, {"title", std::string("The ") + id}, {"artistName", "ABBA"}, {"length", 200}}));
        return Json::object({{"sourceId", "album-1"}, {"name", "Arrival"}, {"tracks", std::move(tracks)}});
    }
    static Json film()
    {
        return Json::object({{"videoId", "video-1"}, {"titleKind", "movie"}, {"titleId", "movie-1"}, {"title", "Heat"}});
    }
    /** What `playback.startOn` is given for a title on the device of this name. */
    Json on(std::string_view device, Json title)
    {
        const Json devices = get("playback.devices")["devices"];
        const auto &all = devices.items();
        const auto found = std::ranges::find_if(all, [&](const Json &one) { return one["name"].string() == device; });
        REQUIRE(found != all.end());
        return title.set("device", (*found)["id"]);
    }

    ManualLoop clock;
    FakePlaybackServer server{clock.loop};
    FakePartyServer party;
    FakeStorage storage;
    FakeKeyStore keys{"file"};
    FakeLog log;
    FakePlayer player{clock.loop};
    std::unique_ptr<PersonalClient> client;
    Registry names;
    std::vector<Connection> calls;
    std::shared_ptr<bool> alive;
};

Json at(int index)
{
    return Json::object({{"index", index}});
}

} // namespace

TEST_CASE("an app starts a queue, skips in it and hears of each step")
{
    App app;
    const auto playing = app.watch("playback");
    const auto queue = app.watch("queue");
    CHECK(playing->value["kind"] == Json(""));
    CHECK(app.call("queue.start") == "not_possible");
    CHECK(app.call("queue.start", app.album({"song-1", "song-2", "song-3"})).empty());
    REQUIRE(app.plays("The song-1"));
    CHECK(playing->value["kind"] == Json("song"));
    CHECK(playing->value["subtitle"] == Json("ABBA"));
    CHECK(app.deliveries.front()["audioCodecs"] == Json::array({"flac"}));
    CHECK(queue->value["name"] == Json("Arrival"));
    CHECK(queue->value["index"] == Json(0));

    app.call("playback.next");
    REQUIRE(app.plays("The song-2"));
    CHECK(queue->value["index"] == Json(1));
    app.call("playback.pause");
    REQUIRE(app.reaches("playback", "playing", false));
    app.call("playback.seek", Json::object({{"position", 12}}));
    CHECK(app.reaches("playback.position", "position", 12.0));
    app.call("playback.toggle");
    REQUIRE(app.plays("The song-2"));

    CHECK(app.call("queue.remove", at(2)).empty());
    CHECK(app.call("queue.remove", at(7)) == "not_possible");
    CHECK(app.call("queue.add", app.album({"song-4"})).empty());
    CHECK(app.get("queue")["tracks"].items().size() == 3);
    app.call("queue.playAt", at(2));
    REQUIRE(app.plays("The song-4"));
    CHECK(app.call("playback.setVolume", Json::object({{"volume", 4}})) == "not_possible");
    CHECK(app.call("playback.setVolume", Json::object({{"volume", 0.4}})).empty());
    CHECK(app.player.volume == doctest::Approx(0.4));
    CHECK(app.clock.advanceUntil([&] { return app.server.clientIsActive() && app.server.client()->name == "Living room"; }));
}

TEST_CASE("what is added to the queue says how much of it was there already")
{
    App app;
    const auto added = [&app](std::initializer_list<const char *> ids, bool next = false) {
        Json parameters = app.album(ids);
        parameters.set("next", next);
        std::string message;
        const Connection asked = app.names.call("queue.add", {.parameters = std::move(parameters)}, [&message](const NamedOutcome &outcome) {
            message = outcome ? outcome->value["message"].string() : outcome.error().code;
        });
        return message;
    };
    CHECK(added({}, true) == "not_possible");
    CHECK(added({"song-1", "song-2"}) == "2 songs added to the queue.");
    CHECK(added({"song-2", "song-2"}) == "The song is already in the queue.");
    CHECK(added({"song-2", "song-3"}) == "1 song added to the queue. 1 was already in it.");
    CHECK(added({"song-1"}, true) == "Added to the queue.");
}

TEST_CASE("a song that the server does not convert is skipped, and the app reads which and why")
{
    App app;
    app.incompatibility = "audio_transcoding_disabled";
    app.incompatibleIds = {"wma"};
    CHECK(app.call("queue.start", app.album({"wma", "flac"})).empty());
    CHECK(app.reaches("playback", "message", "“The wma” cannot be played. This audio needs re-encoding, which is disabled in the server's settings."));
    CHECK(app.plays("The flac"));
    CHECK(app.get("queue")["index"] == Json(1));

    app.incompatibleIds.clear();
    CHECK(app.call("queue.start", app.album({"wma", "alac"})).empty());
    REQUIRE(app.reaches("playback", "playing", false));
    const Json stopped = app.get("playback");
    CHECK(stopped["waiting"] == Json(false));
    CHECK(stopped["reconnecting"] == Json(false));
    CHECK(stopped["message"] == Json("“The alac” and 1 more song cannot be played. This audio needs re-encoding, which is disabled in the server's settings."));
}

TEST_CASE("a telephone plays at its own volume and changes that of another device")
{
    App app(true, "jam", "mobile");
    app.data["/api/user/player-preferences/"] = {.status = 200, .body = Json::object({{"data", Json::object({
        {"payload", Json::object({{"volume", 0.2}, {"muted", true}, {"repeat", "all"}})}, {"version", 1}})}})};
    app.server.addDevice("Kitchen");
    app.call("session.logout");
    REQUIRE(app.reaches("session", "signedIn", false));
    app.call("session.login", Json::object({{"email", "bo@baander.app"}, {"password", "secret123"}}));
    REQUIRE(app.reaches("queue", "repeat", "all"));
    app.call("queue.start", app.album({"song-1"}));
    REQUIRE(app.plays("The song-1"));
    app.call("playback.setVolume", Json::object({{"volume", 0.4}}));
    app.clock.advance(std::chrono::seconds(2));
    CHECK(app.player.volume == 1);
    CHECK_FALSE(app.player.muted);
    CHECK(app.get("playback")["volume"] == Json(1.0));
    // This app measures no loudness.
    CHECK(app.get("playback.unavailableSettings") == Json::object({{"settings", Json::array({"loudness", "normalization"})}}));
    CHECK(std::ranges::none_of(app.server.requests, [](const FakePlaybackServer::Request &request) {
        return request.path == "/api/user/player-preferences/" && request.method == "PUT";
    }));
    REQUIRE(app.clock.advanceUntil([&] { return app.server.clientIsActive(); }));
    CHECK(app.server.client()->capabilities == Json::array({"song", "video", "spoken", "subtitle-rendering"}));
    CHECK(std::ranges::none_of(app.server.messages, [](const Json &message) { return message.contains("volume"); }));

    app.call("playback.pause");
    app.server.playOn("Kitchen", {"song-2"}, 0, 10);
    REQUIRE(app.reaches("playback", "remote", true));
    app.call("playback.setVolume", Json::object({{"volume", 0.4}}));
    CHECK(app.clock.advanceUntil([&] { return app.server.device("Kitchen").volume == 0.4; }));
    CHECK(app.player.volume == 1);
}

TEST_CASE("a book is started and steered by its names")
{
    App app(true, "jam", "mobile");
    app.data["/api/audiobooks/book-1"] = {.status = 200, .body = *Json::parse(R"({"data": {"title": "The Lighthouse Keeper",
        "listening": {"position": {"file": "part-2", "offsetMs": 100000, "timeMs": 3700000}, "finishedAt": null, "speed": null, "updatedAt": null}}})")};
    app.data["/api/user/settings"] = {.status = 200, .body = Json::object({{"data", Json::array()}})};
    CHECK(app.get("spoken")["open"] == Json(false));
    CHECK(app.call("spoken.start") == "not_possible");
    app.call("queue.start", app.album({"song-1"}));
    REQUIRE(app.plays("The song-1"));
    CHECK(app.call("spoken.start", Json::object({{"item", "book-1"}})).empty());
    REQUIRE(app.plays("The Lighthouse Keeper"));
    CHECK(app.get("playback")["kind"] == Json("spoken"));
    CHECK(app.get("playback.position")["position"] == Json(3700));
    CHECK(app.get("playback.controls")["position"] == Json(3700));
    CHECK(app.get("spoken") == Json::object({
        {"open", true}, {"chapters", Json::array()}, {"rate", 1}, {"slowest", 0.5}, {"fastest", 3}, {"skipBack", 15}, {"skipForward", 30},
        {"sleep", nullptr}, {"sleepMinutes", Json::array({15, 30, 45, 60})}, {"canReturnToMusic", true}, {"getting", nullptr}}));

    app.call("spoken.skipForward");
    CHECK(app.get("playback.position")["position"] == Json(3730));
    app.call("spoken.skipBack");
    app.call("playback.seekBy", Json::object({{"seconds", -115}}));
    CHECK(app.get("playback.position")["position"] == Json(3600));
    CHECK(app.call("spoken.setRate", Json::object({{"rate", 4}})) == "not_possible");
    CHECK(app.call("spoken.setRate", Json::object({{"rate", 1.25}})).empty());
    CHECK(app.player.speed == 1.25);
    CHECK(app.get("playback")["rate"] == Json(1.25));
    CHECK(app.call("spoken.sleepAfter", Json::object({{"minutes", 10}})) == "not_possible");
    app.call("spoken.sleepAfter", Json::object({{"minutes", 15}}));
    CHECK(app.get("spoken")["sleep"] == Json::object({{"minutes", 15}, {"minutesLeft", 15}}));
    app.call("spoken.sleepAtChapterEnd");
    CHECK(app.get("spoken")["sleep"] == Json::object({{"minutes", nullptr}, {"minutesLeft", nullptr}}));
    app.call("spoken.stayAwake");
    CHECK(app.get("spoken")["sleep"].isNull());
    app.call("playback.pause");
    REQUIRE(app.reaches("playback", "playing", false));

    app.call("spoken.returnToMusic");
    CHECK(app.reaches("playback", "title", "The song-1"));
    CHECK(app.get("spoken")["open"] == Json(false));

    app.data["/api/audiobooks/book-1"].status = 404;
    CHECK(app.call("spoken.start", Json::object({{"item", "book-1"}})).empty());
}

TEST_CASE("the wait for the file of an episode is a state")
{
    App app(true, "jam", "mobile");
    const std::string episode = "/api/podcasts/episodes/pier";
    const auto file = [&](const char *state, Json percent, Json failure) {
        app.data[episode + "/file"] = {.status = 200, .body = Json::object({{"data", Json::object({
            {"state", state}, {"percent", std::move(percent)}, {"failure", std::move(failure)}})}})};
    };
    app.data["/api/spoken-items/pier"] = {.status = 409, .body = *Json::parse(R"({"error": {"message": "First", "code": 409, "details": {"reason": "file_awaited"}}})")};
    app.data[episode] = {.status = 200, .body = *Json::parse(R"({"data": {"title": "The Old Pier", "coverUrl": null, "show": {"publicId": "talk", "title": "Harbour Talk"},
        "listening": {"position": null, "finishedAt": null, "speed": null, "updatedAt": null}}})")};
    file("fetching", 7, {});
    CHECK(app.call("podcasts.tryAgain") == "not_possible");
    CHECK(app.call("spoken.start", Json::object({{"item", "pier"}})).empty());
    REQUIRE(app.plays("The Old Pier"));
    CHECK(app.get("spoken")["open"] == Json(false));
    CHECK(app.get("spoken")["getting"] == Json::object({{"item", "pier"}, {"title", "The Old Pier"}, {"show", "Harbour Talk"}, {"coverUrl", ""},
        {"percent", 7}, {"failed", false}, {"message", "Getting the episode…"}, {"text", "Getting the episode… 7\u00a0%"}}));
    file("failed", {}, "not_found");
    REQUIRE(app.clock.advanceUntil([&] { return app.get("spoken")["getting"]["failed"].boolean(); }));
    CHECK(app.get("spoken")["getting"]["text"] == Json("The publisher no longer has this episode."));
    file("asked", {}, {});
    CHECK(app.call("podcasts.tryAgain").empty());
    CHECK(app.get("spoken")["getting"]["failed"] == Json(false));
    app.call("spoken.stopGetting");
    CHECK(app.get("spoken")["getting"].isNull());
    CHECK(app.reaches("playback", "kind", ""));
}

TEST_CASE("signing out tells the server first what was heard of a book")
{
    App app(true, "jam", "mobile");
    app.data["/api/audiobooks/book-1"] = {.status = 200, .body = *Json::parse(R"({"data": {"title": "The Lighthouse Keeper",
        "listening": {"position": null, "finishedAt": null, "speed": null, "updatedAt": null}}})")};
    app.data["/api/user/settings"] = {.status = 200, .body = Json::object({{"data", Json::array()}})};
    CHECK(app.call("spoken.start", Json::object({{"item", "book-1"}})).empty());
    REQUIRE(app.plays("The Lighthouse Keeper"));
    app.player.playTo(1);
    app.player.playTo(12);
    const std::string path = "/api/audiobooks/book-1/position";
    const auto asked = [&app](const std::string &of) { return std::ranges::count(app.server.requests, of, &FakePlaybackServer::Request::path); };
    REQUIRE(asked(path) == 0);
    app.call("session.logout");
    CHECK(app.clock.advanceUntil([&] { return asked(path) == 1; }));
    const auto told = std::ranges::find(app.server.requests, path, &FakePlaybackServer::Request::path);
    REQUIRE(told != app.server.requests.end());
    CHECK(told->body["offsetMs"] == Json(12'000));
    CHECK(asked("/api/auth/logout") == 1);
}

TEST_CASE("signing out tells the server first how far a film was watched, and nobody else afterwards")
{
    App app(true, "jam", "mobile");
    const auto watched = [&app] {
        std::vector<std::string> told;
        for (const Json &body : app.server.bodies("/api/activity/videos/video-1/progress")) {
            told.push_back(body["action"].string() + " " + body["positionSeconds"].dump());
        }
        return told;
    };
    using Told = std::vector<std::string>;
    app.data["/api/activity/videos/video-1/progress"] = {.status = 200, .body = Json::object({{"data", Json::object()}})};
    app.call("video.open", app.film());
    REQUIRE(app.reaches("video", "state", "playing"));
    app.player.reportDuration(6960);
    app.player.playTo(100);
    app.player.playTo(112);
    Told before;
    Told after{"pause 112"};
    SUBCASE("while it plays") {}
    SUBCASE("while it stands paused")
    {
        app.call("playback.pause");
        before = {"pause 112"};
    }
    SUBCASE("while it stands paused at another place")
    {
        app.call("playback.pause");
        app.call("playback.seek", Json::object({{"position", 300}}));
        before = after = {"pause 112", "seek 300"};
    }
    REQUIRE(watched() == before);
    app.call("session.logout");
    REQUIRE(app.reaches("session", "signedIn", false));
    app.clock.advance(1s);
    CHECK(watched() == after);
    CHECK(app.player.items.empty());

    app.call("session.login", Json::object({{"email", "eve@baander.app"}, {"password", "secret123"}}));
    REQUIRE(app.reaches("session", "signedIn", true));
    app.clock.advance(1min);
    app.call("session.logout");
    app.clock.advance(1min);
    CHECK(watched() == after);
}

TEST_CASE("a telephone keeps music on a metered connection within the limit that its person sets")
{
    App app(true, "jam", "mobile");
    app.data["/api/stream/track"] = {.status = 403, .body = Json::object({{"error", Json::object({{"message", "Off."}})}})};
    const auto limit = app.watch("playback.qualityLimit");
    CHECK(limit->value["on"] == Json(true));
    CHECK(limit->value["music"] == Json(160));
    CHECK(app.call("playback.setQualityLimit", Json::object({{"music", 96}})).empty());
    CHECK(limit->value["music"] == Json(96));
    CHECK(app.call("playback.setQualityLimit", Json::object({{"music", 100}})) == "not_possible");
    CHECK(app.storage.entries.contains("quality-limit.json"));

    app.call("queue.start", app.album({"song-1", "song-2"}));
    REQUIRE(app.plays("The song-1"));
    CHECK(app.player.current().buffer == 0);
    CHECK(app.call("network.changed", Json::object({{"metered", true}})).empty());
    app.call("playback.next");
    REQUIRE(app.clock.advanceUntil([&] { return app.player.current().buffer != 0; }));
    app.player.handlers().bufferWanted(app.player.current().buffer);
    app.clock.settle();
    app.player.end(PlayerEnd::Failed);
    REQUIRE(app.plays("The song-2"));
    CHECK(app.player.current().buffer == 0);
    CHECK(app.reaches("playback", "message", "The server cannot send this song within your quality limit, so its original plays."));

    CHECK(app.call("playback.setQualityLimit", Json::object({{"on", false}})).empty());
    app.call("queue.start", app.album({"song-3"}));
    REQUIRE(app.plays("The song-3"));
    CHECK(app.player.current().buffer == 0);
    CHECK(app.get("playback")["message"] == Json(""));
}

TEST_CASE("a telephone asks before a film exceeds the limit")
{
    App app(true, "jam", "mobile");
    app.information["video-1"] = Json::object({{"qualityChoices", Json::array({
        Json::object({{"id", "source"}, {"label", "Source (1080p)"}, {"width", 1920}, {"height", 1080}})})}});
    const auto video = app.watch("video");
    app.call("network.changed", Json::object({{"metered", true}}));
    CHECK(app.call("video.playAnyway") == "not_possible");
    CHECK(app.call("video.open", app.film()).empty());
    REQUIRE(app.reaches("video", "question", "The server cannot send this video within your quality limit for metered connections. Play it anyway?"));
    CHECK(video->value["open"] == Json(true));
    CHECK(app.player.items.empty());
    CHECK(app.call("video.playAnyway").empty());
    REQUIRE(app.plays("Heat"));
    CHECK(video->value["question"] == Json(""));

    // While it waits it is paused to the other devices, which does not pause it for good.
    app.call("network.changed", Json::object({{"metered", false}}));
    app.call("video.open", app.film());
    REQUIRE(app.plays("Heat"));
    REQUIRE(app.clock.advanceUntil([&] { return app.server.clientIsActive() && app.server.desired == "playing"; }));
    app.call("network.changed", Json::object({{"metered", true}}));
    REQUIRE(app.clock.advanceUntil([&] { return app.server.desired == "paused"; }));
    app.clock.advance(std::chrono::seconds(5));
    CHECK(app.call("video.playAnyway").empty());
    REQUIRE(app.plays("Heat"));
    CHECK(app.reaches("video", "state", "playing"));

    app.call("network.changed", Json::object({{"metered", false}}));
    app.call("video.close");
    app.information["video-1"] = Json::object({{"qualityChoices", Json::array({
        Json::object({{"id", "source"}, {"label", "Source (1080p)"}, {"width", 1920}, {"height", 1080}}),
        Json::object({{"id", "720p"}, {"label", "720p"}, {"width", 1280}, {"height", 720}})})}});
    app.call("video.open", app.film());
    REQUIRE(app.plays("Heat"));
    CHECK(video->value["quality"] == Json("auto"));
    app.call("network.changed", Json::object({{"metered", true}}));
    REQUIRE(app.reaches("video", "quality", "720p"));
    CHECK(app.plays("Heat"));
    CHECK(app.deliveries.back()["qualityTier"] == Json("720p"));
}

TEST_CASE("only the player of a telephone or a tablet has a limit")
{
    for (const auto &[withPlayer, kind] : std::vector<std::pair<bool, std::string>>{{true, "tv"}, {true, "browser"}, {false, "mobile"}}) {
        CAPTURE(kind);
        App app(withPlayer, "jam", kind);
        CHECK(app.call("playback.qualityLimit") == "unknown_name");
        CHECK(app.call("playback.setQualityLimit", Json::object({{"on", true}})) == "unknown_name");
        CHECK(app.call("network.changed", Json::object({{"metered", true}})).empty());
        if (!withPlayer) continue;
        app.call("queue.start", app.album({"song-1"}));
        REQUIRE(app.plays("The song-1"));
        CHECK(app.player.current().buffer == 0);
    }
}

TEST_CASE("an app clears the queue and takes that back")
{
    App app;
    const auto queue = app.watch("queue");
    CHECK(app.call("queue.undoClear") == "not_possible");
    CHECK(app.call("queue.start", app.album({"song-1", "song-2"})).empty());
    REQUIRE(app.plays("The song-1"));
    CHECK(queue->value["canUndoClear"] == Json(false));
    CHECK(app.call("queue.clear").empty());
    REQUIRE(app.reaches("queue", "canUndoClear", true));
    CHECK(app.get("queue")["tracks"].items().empty());
    CHECK(app.call("queue.undoClear").empty());
    REQUIRE(app.plays("The song-1"));
    CHECK(queue->value["tracks"].items().size() == 2);
    CHECK(queue->value["name"] == Json("Arrival"));
    CHECK(queue->value["canUndoClear"] == Json(false));
}

TEST_CASE("the play history names the app's device")
{
    App app;
    CHECK(app.call("queue.start", app.album({"song-1"})).empty());
    REQUIRE(app.plays("The song-1"));
    app.clock.settle();
    const auto play = std::ranges::find(app.server.requests, std::string("/api/activity/play"), &FakePlaybackServer::Request::path);
    REQUIRE(play != app.server.requests.end());
    CHECK(play->body["platform"].string() == "tv");
}

TEST_CASE("a film ends the music and keeps its queue")
{
    App app;
    const auto video = app.watch("video");
    app.information["video-1"] = Json::object({{"audioTracks", Json::array({
        Json::object({{"key", "audio-1"}, {"index", 1}, {"language", "eng"}, {"codec", "aac"}, {"channels", 2}}),
    })}, {"qualityChoices", Json::array({
        Json::object({{"id", "source"}, {"label", "Source (720p)"}, {"width", 1280}, {"height", 720}}),
        Json::object({{"id", "720p"}, {"label", "720p"}, {"width", 1280}, {"height", 720}}),
    })}});
    app.call("queue.start", app.album({"song-1", "song-2"}));
    REQUIRE(app.plays("The song-1"));
    CHECK(app.call("video.open") == "not_possible");
    CHECK(app.call("video.open", app.film()).empty());
    REQUIRE(app.plays("Heat"));
    CHECK(app.player.items.size() == 1);
    CHECK(video->value["open"] == Json(true));
    CHECK(video->value["state"] == Json("playing"));
    CHECK(video->value["videoId"] == Json("video-1"));
    CHECK(video->value["titleKind"] == Json("movie"));
    CHECK(video->value["titleId"] == Json("movie-1"));
    CHECK(video->value["audioTracks"].items().size() == 1);
    CHECK(app.call("video.selectAudio", Json::object({{"key", "audio-9"}})) == "not_possible");
    CHECK(video->value["qualities"] == Json::array({
        Json::object({{"key", "auto"}, {"label", "Auto"}}),
        Json::object({{"key", "720p"}, {"label", "720p"}}),
    }));
    CHECK(video->value["delivery"] == Json("Direct play"));
    CHECK(app.call("video.selectQuality", Json::object({{"quality", "source"}})) == "not_possible");
    CHECK(app.get("queue")["tracks"].items().size() == 2);

    // What is buffered grows with every packet, and each report carries all tracks and qualities.
    app.player.handlers().buffered(app.player.current().id, 42.7);
    app.clock.settle();
    CHECK(video->value["bufferedUntil"] == Json(42));
    const int reports = video->reports;
    app.player.handlers().buffered(app.player.current().id, 42.9);
    app.clock.settle();
    CHECK(video->reports == reports);

    app.call("video.close");
    CHECK(video->value["open"] == Json(false));
    CHECK(video->value["titleId"] == Json(""));
    app.call("playback.play");
    CHECK(app.plays("The song-1"));
}

TEST_CASE("an app without a player has the names of a remote control")
{
    App app(false);
    CHECK(app.server.client()->capabilities == Json::array());
    for (const char *name : {"queue.start", "queue.add", "radio.play", "video.open", "playback.playHere", "party.playHere"}) {
        CHECK_MESSAGE(app.call(name, app.film()) == "unknown_name", name);
    }
    app.server.addDevice("Kitchen");
    app.server.playOn("Kitchen", {"song-1", "song-2"}, 0, 30);
    REQUIRE(app.reaches("playback", "remote", true));
    CHECK(app.get("playback")["playing"] == Json(true));
    CHECK(app.get("playback.devices")["activeName"] == Json("Kitchen"));
    app.call("playback.pause");
    REQUIRE(app.reaches("playback", "playing", false));
    CHECK(app.server.actions() == std::vector<std::string>{"pause"});
    app.call("playback.next");
    REQUIRE(app.clock.advanceUntil([&] { return app.server.index == 1; }));
    CHECK(app.reaches("queue", "index", 1));
}

TEST_CASE("playback moves to another device and back")
{
    App app;
    app.server.addDevice("Kitchen");
    app.call("queue.start", app.album({"song-1", "song-2"}));
    REQUIRE(app.plays("The song-1"));
    std::string kitchen;
    REQUIRE(app.clock.advanceUntil([&] {
        const Json devices = app.get("playback.devices")["devices"];
        for (const Json &device : devices.items()) {
            if (device["name"].string() == "Kitchen" && device["compatible"].boolean()) kitchen = device["id"].string();
        }
        return !kitchen.empty() && app.server.clientIsActive();
    }));
    app.call("playback.moveTo", Json::object({{"device", kitchen}}));
    REQUIRE(app.reaches("playback", "remote", true));
    CHECK(app.server.active == app.server.device("Kitchen").incarnationId);
    app.call("playback.playHere");
    REQUIRE(app.reaches("playback", "remote", false));
    CHECK(app.plays("The song-1"));
}

TEST_CASE("a title is started on another device from its page")
{
    App app(true, "jam", "mobile");
    app.server.addDevice("Bedroom", "tv");
    REQUIRE(app.clock.advanceUntil([&] { return app.get("playback.devices")["devices"].size() == 2; }));
    CHECK(app.call("playback.startOn", app.on("Bedroom", Json::object())) == "not_possible");
    CHECK(app.call("playback.startOn", app.on("Bedroom", app.film().set("position", 600))).empty());
    REQUIRE(app.reaches("playback", "remote", true));
    REQUIRE(app.reaches("playback", "title", "Arrival"));
    CHECK(app.get("playback")["kind"] == Json("video"));
    CHECK(app.get("playback")["canSkip"] == Json(false));
    CHECK(app.get("playback.devices")["activeName"] == Json("Bedroom"));
    CHECK(app.server.media == Json::object({{"kind", "video"}, {"publicId", "video-1"},
                                            {"viewing", Json::object({{"titleKind", "movie"}, {"titleId", "movie-1"}})}}));
    CHECK(app.server.position == 600);
    CHECK(app.get("video")["open"] == Json(false));

    CHECK(app.call("playback.startOn", app.on("Bedroom", app.album({"song-1", "song-2"}).set("index", 1))).empty());
    REQUIRE(app.clock.advanceUntil([&] { return app.server.media == FakePlaybackServer::song("song-2"); }));
    CHECK(app.server.queue == Json::array({"song-1", "song-2"}));
    CHECK(app.server.index == 1);
    REQUIRE(app.reaches("playback", "title", "The song-2"));
    CHECK(app.player.opens.empty());
}

TEST_CASE("an album chosen on a phone plays there beside a paused device and keeps its name")
{
    App app(true, "jam", "mobile");
    app.server.addDevice("Desktop");
    app.server.playOn("Desktop", {"song-9"}, 0, 30, "paused");
    REQUIRE(app.reaches("playback", "remote", true));
    app.call("queue.toggleShuffle");
    CHECK(app.call("queue.start", app.album({"song-1", "song-2", "song-3"})).empty());
    REQUIRE(app.plays("The song-1"));
    CHECK(app.get("playback")["remote"] == Json(false));
    CHECK(app.get("queue")["name"] == Json("Arrival"));
    REQUIRE(app.clock.advanceUntil([&] { return app.server.clientIsActive(); }));
    CHECK(app.server.media == FakePlaybackServer::song("song-1"));
    CHECK(app.player.opens.size() == 1);
    CHECK(app.get("queue")["shuffled"] == Json(true));

    app.call("playback.moveTo", app.on("Desktop", Json::object()));
    REQUIRE(app.reaches("playback.devices", "activeName", "Desktop"));
    app.call("playback.pause");
    REQUIRE(app.reaches("playback", "playing", false));
    CHECK(app.call("video.open", app.film()).empty());
    REQUIRE(app.clock.advanceUntil([&] { return app.get("video")["state"] == Json("playing"); }));
    REQUIRE(app.clock.advanceUntil([&] { return app.server.clientIsActive() && app.server.media["publicId"].string() == "video-1"; }));
    CHECK(app.get("queue")["name"] == Json("Arrival"));
}

TEST_CASE("a phone that comes back goes on with its music unless a device that took over is playing")
{
    App app(true, "jam", "mobile");
    app.server.addDevice("Desktop");
    app.call("queue.start", app.album({"song-1", "song-2"}));
    REQUIRE(app.plays("The song-1"));
    REQUIRE(app.clock.advanceUntil([&] { return app.server.clientIsActive() && app.server.commands.empty(); }));
    app.call("playback.pause");
    REQUIRE(app.clock.advanceUntil([&] { return app.server.observed == "paused"; }));
    app.call("live.pause");
    app.clock.advance(1min);
    std::string other = "paused";
    SUBCASE("which is paused") {}
    SUBCASE("which plays") { other = "playing"; }
    app.server.playOn("Desktop", {"song-9"}, 0, 30, other);

    // A play button on the lock screen opens the connection and does not wait for it.
    for (const char *name : {"live.resume", "playback.play"}) app.calls.push_back(app.names.call(name, {}, [](const NamedOutcome &) {}));
    REQUIRE(app.reaches("playback.devices", "connected", true));
    app.clock.advance(10s);
    CHECK(app.get("playback")["playing"] == Json(true));
    CHECK(app.server.clientIsActive() == (other == "paused"));
    CHECK(app.get("playback")["remote"] == Json(other == "playing"));
    if (other == "paused") CHECK(app.get("playback")["title"] == Json("The song-1"));
    CHECK(app.player.opens.size() == 1);
}

TEST_CASE("a phone that comes back goes on with its book unless a device that took over is playing")
{
    App app(true, "jam", "mobile");
    app.server.addDevice("Desktop").capabilities = Json::array({"song", "video", "spoken", "volume"});
    app.data["/api/audiobooks/book-1"] = {.status = 200, .body = *Json::parse(R"({"data": {"title": "The Lighthouse Keeper",
        "listening": {"position": {"file": "part-1", "offsetMs": 500000, "timeMs": 500000}, "finishedAt": null, "speed": null, "updatedAt": null}}})")};
    app.data["/api/user/settings"] = {.status = 200, .body = Json::object({{"data", Json::array()}})};
    app.call("spoken.start", Json::object({{"item", "book-1"}}));
    REQUIRE(app.plays("The Lighthouse Keeper"));
    REQUIRE(app.clock.advanceUntil([&] { return app.server.clientIsActive() && app.server.commands.empty(); }));
    app.call("playback.pause");
    REQUIRE(app.clock.advanceUntil([&] { return app.server.observed == "paused"; }));
    app.call("live.pause");
    app.clock.advance(10min);
    std::string other = "paused";
    std::string holds = "song";
    bool pausedAgain = false;
    SUBCASE("which is paused") {}
    SUBCASE("which is paused in the same book") { holds = "spoken"; }
    SUBCASE("which is paused, and stays paused itself after a second press") { pausedAgain = true; }
    SUBCASE("which plays") { other = "playing"; }
    app.server.playOn("Desktop", {"song-9"}, 0, 540, other);
    if (holds == "spoken") app.server.media = Json::object({{"kind", "spoken"}, {"publicId", "book-1"}});
    // The session's snapshot is there first.
    app.data["/api/audiobooks/book-1"].delay = 1500ms;

    for (const char *name : {"live.resume", "playback.play"}) app.calls.push_back(app.names.call(name, {}, [](const NamedOutcome &) {}));
    REQUIRE(app.reaches("playback.devices", "connected", true));
    app.clock.advance(1s);
    const bool here = other == "paused";
    CHECK(app.get("playback")["remote"] == Json(!here));
    if (pausedAgain) app.call("playback.toggle");
    app.clock.advance(10s);
    CHECK(app.get("playback")["playing"] == Json(!pausedAgain));
    CHECK(app.get("playback")["remote"] == Json(!here));
    CHECK(app.server.clientIsActive() == (here && !pausedAgain));
    if (here) CHECK(app.get("playback")["title"] == Json("The Lighthouse Keeper"));
}

TEST_CASE("a phone that is left right after a pause goes once its account knows of the pause")
{
    App app(true, "jam", "mobile");
    app.call("queue.start", app.album({"song-1", "song-2"}));
    REQUIRE(app.plays("The song-1"));
    REQUIRE(app.clock.advanceUntil([&] { return app.server.clientIsActive() && app.server.commands.empty(); }));
    app.server.relayDelay = 1s;
    int answers = 0;
    const auto leave = [&] {
        app.calls.push_back(app.names.call("live.pause", {}, [&answers](const NamedOutcome &) { ++answers; }));
        app.clock.settle();
    };
    const auto isConnected = [&app] { return app.get("live")["connected"].boolean(); };

    SUBCASE("which the server acknowledges with its next tick")
    {
        app.call("playback.pause");
        app.clock.advance(1s);
        leave();
        CHECK(app.clock.advanceUntil([&] { return answers == 1; }));
        CHECK(app.server.log.back() == "paused:Living room");
        CHECK(app.server.observed == "paused");
        CHECK(app.server.commands.empty());
        CHECK_FALSE(isConnected());
    }
    SUBCASE("while its connection is renewed")
    {
        app.server.dropSockets();
        app.clock.settle();
        app.call("playback.pause");
        leave();
        CHECK(app.clock.advanceUntil([&] { return answers == 1; }));
        CHECK(app.server.observed == "paused");
        CHECK_FALSE(isConnected());
    }
    SUBCASE("which nobody waits for long when the server does not answer")
    {
        app.server.intercept = [](const auto &) { return FakePlaybackServer::Reply{.status = 200, .body = {}, .delay = 1h}; };
        app.call("playback.pause");
        app.clock.advance(1s);
        leave();
        app.clock.advance(5s);
        CHECK(answers == 1);
        CHECK_FALSE(isConnected());
        // It is told all the same that the phone goes, for when it hears again.
        CHECK(app.server.bodies("/api/session/close").size() == 1);
    }
    SUBCASE("or stays when its person comes back before that")
    {
        app.call("playback.pause");
        leave();
        app.call("live.resume");
        app.clock.advance(10s);
        CHECK(answers == 1);
        CHECK(isConnected());
        CHECK(app.server.observed == "paused");
    }
    SUBCASE("which goes at once when there is nothing to tell")
    {
        app.server.relayDelay = 0s;
        app.call("playback.pause");
        REQUIRE(app.clock.advanceUntil([&] { return app.server.observed == "paused" && app.server.commands.empty(); }));
        app.clock.advance(1s);
        leave();
        CHECK(answers == 1);
        CHECK_FALSE(isConnected());
    }
}

TEST_CASE("a phone that is put away leaves its playback to another device")
{
    App app(true, "jam", "mobile");
    app.server.addDevice("Desktop");
    REQUIRE(app.reaches("playback.devices", "connected", true));
    const std::string phone = app.server.client()->incarnationId;
    const auto reports = [&app] { return app.server.bodies("/api/session/close"); };
    const auto isPresent = [&app] { return app.server.client() != nullptr; };
    const auto leave = [&app] {
        app.call("live.pause");
        app.clock.advance(5s);
        CHECK_FALSE(app.get("live")["connected"].boolean());
    };
    const auto play = [&app] {
        app.call("queue.start", app.album({"song-1", "song-2"}));
        REQUIRE(app.plays("The song-1"));
        app.player.playTo(42);
        REQUIRE(app.clock.advanceUntil([&] { return app.server.clientIsActive() && app.server.commands.empty(); }));
    };

    SUBCASE("which starts at once where it was")
    {
        play();
        app.call("playback.pause");
        REQUIRE(app.clock.advanceUntil([&] { return app.server.observed == "paused" && app.server.commands.empty(); }));
        leave();
        CHECK(app.server.active.empty());
        CHECK_FALSE(isPresent());
        const std::size_t before = app.server.log.size();
        app.server.beginTransfer(app.server.device("Desktop").incarnationId);
        app.clock.settle();
        CHECK(app.server.active == app.server.device("Desktop").incarnationId);
        CHECK(app.server.position == 42);
        // Nobody asks the phone to stop.
        CHECK(std::vector(app.server.log.begin() + static_cast<std::ptrdiff_t>(before), app.server.log.end())
              == std::vector<std::string>{"prepare:Desktop", "prepared:Desktop", "start:Desktop", "started:Desktop"});
    }
    SUBCASE("without having played")
    {
        leave();
        REQUIRE(reports().size() == 1);
        CHECK(reports().front()["incarnationId"] == Json(phone));
        CHECK_FALSE(isPresent());
    }
    SUBCASE("and what another one plays goes on")
    {
        app.server.playOn("Desktop", {"song-9"}, 0, 30);
        REQUIRE(app.reaches("playback", "remote", true));
        leave();
        CHECK(reports().size() == 1);
        CHECK_FALSE(isPresent());
        CHECK(app.server.active == app.server.device("Desktop").incarnationId);
        CHECK(app.server.observed == "playing");
    }
    SUBCASE("but not while it plays")
    {
        play();
        leave();
        CHECK(reports().empty());
        CHECK(app.server.observed == "playing");
    }
    SUBCASE("but not while a radio plays")
    {
        REQUIRE(app.call("radio.play", Json::object({{"station", Json::object({{"publicId", "station-1"}, {"name", "Radio Kysten"},
            {"streams", Json::array({Json::object({{"url", "https://radio.baander.app/kysten"}})})}})}})).empty());
        REQUIRE(app.reaches("playback", "kind", "station"));
        leave();
        CHECK(reports().empty());
    }
    SUBCASE("but not while playback moves to it")
    {
        app.server.playOn("Desktop", {"song-9"}, 0, 30);
        app.server.holdsStart = true;
        app.server.beginTransfer(phone);
        app.clock.settle();
        REQUIRE_FALSE(app.server.transfer.empty());
        leave();
        CHECK(reports().empty());
    }
}

TEST_CASE("a phone that has gone asks for nothing more")
{
    App app(true, "jam", "mobile");
    app.server.addDevice("Desktop");
    app.call("queue.start", app.album({"song-1", "song-2"}));
    REQUIRE(app.plays("The song-1"));
    REQUIRE(app.clock.advanceUntil([&] { return app.server.clientIsActive() && app.server.commands.empty(); }));
    // Its pause does not reach the server before it goes.
    app.server.intercept = [](const FakePlaybackServer::Request &request) -> std::optional<FakePlaybackServer::Reply> {
        if (request.path != "/api/session/control") return std::nullopt;
        return FakePlaybackServer::Reply{.status = 0, .error = HttpError::Unreachable};
    };
    app.call("playback.pause");
    app.clock.advance(1s);
    app.call("live.pause");
    app.clock.advance(6s);
    REQUIRE(app.server.active.empty());
    REQUIRE_FALSE(app.server.actions().empty());
    const std::size_t asked = app.server.bodies("/api/session/control").size();
    app.server.intercept = nullptr;
    app.server.playOn("Desktop", {"song-9"}, 0, 30);
    app.clock.advance(1min);
    CHECK(app.server.device("Desktop").observed == "playing");
    CHECK(app.server.bodies("/api/session/control").size() == asked);
}

TEST_CASE("a phone that comes back while it says that it goes registers as another page")
{
    App app(true, "jam", "mobile");
    app.call("queue.start", app.album({"song-1", "song-2"}));
    REQUIRE(app.plays("The song-1"));
    app.player.playTo(42);
    REQUIRE(app.clock.advanceUntil([&] { return app.server.clientIsActive() && app.server.commands.empty(); }));
    app.call("playback.pause");
    REQUIRE(app.clock.advanceUntil([&] { return app.server.observed == "paused" && app.server.commands.empty(); }));
    app.clock.advance(1s);
    app.server.reportDelay = 7s;
    app.call("live.pause");
    REQUIRE(app.server.client() != nullptr);
    // The phone is back before the report arrives, on its open connection or on another one.
    SUBCASE("at once") { app.clock.advance(1s); }
    SUBCASE("after its connection was closed")
    {
        app.clock.advance(5s);
        CHECK_FALSE(app.get("live")["connected"].boolean());
    }
    app.call("live.resume");
    app.clock.advance(1s);
    REQUIRE(app.get("playback.devices")["connected"].boolean());
    const auto registrations = app.server.said("session.endpoint");
    REQUIRE(registrations.size() == 2);
    CHECK(registrations[0]["endpointId"] == registrations[1]["endpointId"]);
    CHECK(registrations[0]["pageId"] != registrations[1]["pageId"]);
    app.clock.advance(10s);
    REQUIRE(app.server.bodies("/api/session/close").size() == 1);
    // The late report ends the earlier registration only.
    REQUIRE(app.server.client() != nullptr);
    CHECK(app.get("playback")["title"] == Json("The song-1"));
    app.call("playback.play");
    CHECK(app.clock.advanceUntil([&] { return app.server.clientIsActive() && app.server.observed == "playing"; }));
    CHECK(app.server.position == 42);
    CHECK(app.player.opens.size() == 1);
}

TEST_CASE("a phone goes on with its music after the server has let go of it")
{
    App app(true, "jam", "mobile");
    app.server.addDevice("Desktop");
    app.call("queue.start", app.album({"song-1", "song-2"}));
    REQUIRE(app.plays("The song-1"));
    app.player.playTo(42);
    REQUIRE(app.clock.advanceUntil([&] { return app.server.clientIsActive() && app.server.commands.empty(); }));
    app.call("playback.pause");
    REQUIRE(app.clock.advanceUntil([&] { return app.server.observed == "paused" && app.server.commands.empty(); }));
    SUBCASE("because it said that it goes")
    {
        app.call("live.pause");
        app.clock.advance(1min);
        REQUIRE(app.server.active.empty());
    }
    SUBCASE("because nobody heard of it for a while")
    {
        app.server.intercept = [](const FakePlaybackServer::Request &request) -> std::optional<FakePlaybackServer::Reply> {
            if (request.path != "/api/session/close") return std::nullopt;
            return FakePlaybackServer::Reply{.status = 0, .error = HttpError::Unreachable};
        };
        app.call("live.pause");
        app.clock.advance(1min);
        app.server.lapseClients();
        app.server.releaseGoneRunner();
    }

    // A play button on the lock screen opens the connection and does not wait for it.
    for (const char *name : {"live.resume", "playback.play"}) app.calls.push_back(app.names.call(name, {}, [](const NamedOutcome &) {}));
    REQUIRE(app.reaches("playback.devices", "connected", true));
    app.clock.advance(10s);
    CHECK(app.get("playback")["playing"] == Json(true));
    CHECK(app.get("playback")["title"] == Json("The song-1"));
    CHECK(app.server.clientIsActive());
    CHECK(app.server.observed == "playing");
    CHECK(app.server.position == 42);
    CHECK(app.player.opens.size() == 1);
}

TEST_CASE("a film that was put away with its phone goes on where it stood")
{
    App app(true, "jam", "mobile");
    CHECK(app.call("video.open", app.film()).empty());
    REQUIRE(app.plays("Heat"));
    app.player.playTo(600);
    REQUIRE(app.clock.advanceUntil([&] { return app.server.clientIsActive() && app.server.commands.empty(); }));
    app.call("playback.pause");
    app.clock.advance(1s);
    app.call("live.pause");
    app.clock.advance(1min);
    CHECK(app.server.active.empty());
    CHECK(app.server.position == 600);

    app.call("live.resume");
    REQUIRE(app.reaches("playback.devices", "connected", true));
    app.clock.advance(5s);
    CHECK(app.get("playback")["title"] == Json("Heat"));
    CHECK(app.get("video")["state"] == Json("paused"));
    app.call("playback.play");
    CHECK(app.clock.advanceUntil([&] { return app.server.clientIsActive() && app.server.observed == "playing"; }));
    CHECK(app.server.media["publicId"] == Json("video-1"));
    CHECK(app.server.position == 600);
    CHECK(app.get("video")["state"] == Json("playing"));
    CHECK(app.player.opens.size() == 1);
}

TEST_CASE("this device named for a title takes over from another one and keeps the name of the queue")
{
    App app;
    app.server.addDevice("Kitchen");
    SUBCASE("while the other one plays")
    {
        app.server.playOn("Kitchen", {"song-9"}, 0, 30);
        REQUIRE(app.reaches("playback", "remote", true));
    }
    SUBCASE("while nothing plays") {}
    CHECK(app.call("playback.startOn", app.on("Living room", app.album({"song-1", "song-2"}))).empty());
    REQUIRE(app.reaches("playback", "remote", false));
    REQUIRE(app.plays("The song-1"));
    CHECK(app.get("queue")["name"] == Json("Arrival"));
    REQUIRE(app.clock.advanceUntil([&] { return app.server.clientIsActive(); }));
    CHECK(app.server.device("Kitchen").observed != "playing");
    app.server.playOn("Kitchen", {"song-9"}, 0, 30);
    REQUIRE(app.reaches("playback", "remote", true));
    CHECK(app.call("playback.startOn", app.on("Living room", app.film())).empty());
    REQUIRE(app.reaches("playback", "remote", false));
    REQUIRE(app.clock.advanceUntil([&] { return app.get("video")["state"] == Json("playing"); }));
}

TEST_CASE("a phone that shows no picture takes music and refuses films")
{
    App app(true, "jam", "mobile");
    const Json film = Json::object({{"media", Json::object({{"kind", "video"}, {"publicId", "video-1"}})}});
    const Json song = Json::object({{"media", FakePlaybackServer::song("song-7")}, {"queue", Json::array({"song-7"})}, {"currentTrackIndex", 0}});
    CHECK(app.call("live.picture", Json::object({{"shown", false}})).empty());
    app.call("queue.start", app.album({"song-1", "song-2"}));
    REQUIRE(app.plays("The song-1"));
    REQUIRE(app.clock.advanceUntil([&] { return app.server.clientIsActive() && app.server.commands.empty(); }));
    const auto refused = [&] {
        const Json last = app.server.said("session.ack").back();
        return last["outcome"].string() == "rejected" ? last["rejectionReason"].string() : std::string();
    };

    SUBCASE("which another device moves to it")
    {
        app.server.beginTransfer(app.server.client()->incarnationId, {}, film);
        REQUIRE(app.clock.advanceUntil([&] { return app.server.transfer.empty(); }));
        CHECK(refused() == "destination_busy");
    }
    SUBCASE("which another device starts in place of the music")
    {
        app.server.load(film);
        app.clock.settle();
        CHECK(refused() == "destination_busy");
        // The session is told again what plays.
        CHECK(app.clock.advanceUntil([&] { return app.server.media == FakePlaybackServer::song("song-1") && app.server.observed == "playing"; }));
    }
    CHECK(app.get("playback")["title"] == Json("The song-1"));
    CHECK(app.get("playback")["playing"] == Json(true));
    CHECK(app.get("video")["open"] == Json(false));

    app.server.beginTransfer(app.server.client()->incarnationId, {}, song);
    REQUIRE(app.clock.advanceUntil([&] { return app.server.media == FakePlaybackServer::song("song-7") && app.server.clientIsActive(); }));
    CHECK(app.call("live.picture", Json::object({{"shown", true}})).empty());
    app.server.beginTransfer(app.server.client()->incarnationId, {}, film);
    CHECK(app.clock.advanceUntil([&] { return app.get("video")["state"] == Json("playing"); }));
}

TEST_CASE("the devices say when the server is too old for this one")
{
    App app;
    const auto devices = app.watch("playback.devices");
    const Json older = "This server is older than this app, so playback cannot move between this device and your other ones. Ask the server's administrator to update it.";
    const auto reconnect = [&app](std::deque<std::string> refusals) {
        app.server.refusals = std::move(refusals);
        app.server.dropSockets();
    };
    reconnect({"Unsupported playback destination kind."});
    REQUIRE(app.clock.advanceUntil([&] { return devices->value["message"] == older; }));
    CHECK(devices->value["connected"] == Json(false));
    reconnect({});
    REQUIRE(app.clock.advanceUntil([&] { return devices->value["connected"].boolean(); }));
    CHECK(devices->value["message"] == Json(""));

    // The reason why a move failed does not take the place of it.
    reconnect({"Unsupported playback destination kind."});
    REQUIRE(app.clock.advanceUntil([&] { return devices->value["message"] == older; }));
    app.call("playback.moveTo", Json::object({{"device", "kitchen"}}));
    CHECK(app.get("playback.devices")["message"] == older);
}

TEST_CASE("an app hears of each title that a lost device keeps from playing, also for the same reason")
{
    App app(true, "jam", "mobile");
    app.server.addDevice("Kitchen");
    app.server.playOn("Kitchen", {"song-9"}, 0, 30);
    REQUIRE(app.reaches("playback", "remote", true));
    app.server.setAvailable("Kitchen", false);
    REQUIRE(app.reaches("playback.devices", "overridable", true));
    const auto devices = app.watch("playback.devices");
    CHECK(devices->value["failures"] == Json(0));

    app.call("queue.start", app.album({"song-1"}));
    const Json reason = devices->value["message"];
    CHECK(reason.string().contains(" does not answer, and it may still be playing. "));
    CHECK(devices->value["failures"] == Json(1));
    app.call("queue.start", app.album({"song-2"}));
    CHECK(devices->value["message"] == reason);
    CHECK(devices->value["failures"] == Json(2));

    CHECK(app.call("playback.playHereAnyway").empty());
    CHECK(app.plays("The song-2"));
    CHECK(devices->value["message"] == Json(""));
    CHECK(devices->value["failures"] == Json(2));
}

TEST_CASE("a radio station asks first while a party plays here")
{
    App app;
    app.party.setItem({.id = "item-1", .mediaId = "song-9", .title = "Waterloo", .duration = 180});
    app.party.takesPart = true;
    const auto messages = app.watch("party.messages");
    app.server.dropSockets();
    REQUIRE(app.clock.advanceUntil([&] { return app.call("party.playHere").empty(); }));
    REQUIRE(app.reaches("party.playback", "mode", "following"));
    REQUIRE(app.clock.advanceUntil([&] { return !app.player.items.empty(); }));

    const Json station = Json::object({{"station", Json::object({
        {"publicId", "station-1"}, {"name", "Radio Eins"}, {"streams", Json::array({Json::object({{"url", "https://radio.baander.app/1"}})})}})}});
    CHECK(app.call("radio.play", station).empty());
    CHECK(app.get("party.playback")["heldStart"]["title"] == Json("Radio Eins"));
    CHECK(app.get("playback")["kind"] != Json("station"));
    CHECK(app.call("party.resolveStart", Json::object({{"choice", "maybe"}})) == "not_possible");
    CHECK(app.call("party.resolveStart", Json::object({{"choice", "leave"}})).empty());
    CHECK(app.plays("Radio Eins"));
    CHECK(app.get("party.playback")["heldStart"].isNull());
}

TEST_CASE("signing out ends what plays before the session goes")
{
    App app;
    app.call("queue.start", app.album({"song-1"}));
    REQUIRE(app.plays("The song-1"));
    REQUIRE(app.clock.advanceUntil([&] { return app.server.clientIsActive(); }));
    app.call("session.logout");
    REQUIRE(app.reaches("session", "signedIn", false));
    // The request still goes out under the session, whose tokens are revoked next.
    CHECK(app.server.bodies("/api/session/close").size() == 1);
    CHECK(app.player.items.empty());
    CHECK(app.get("playback")["kind"] == Json(""));
    CHECK(app.get("queue")["tracks"].items().empty());
}
