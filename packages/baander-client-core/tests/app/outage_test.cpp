#include "baander/client/app/personal_client.h"

#include "support/fake_keys.h"
#include "support/fake_media.h"
#include "support/fake_playback_server.h"
#include "support/fake_player.h"
#include "support/fake_storage.h"
#include "support/manual_host.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

using namespace baander::client;
using namespace baander::client::test;
using namespace std::chrono_literals;

namespace {

using Reply = FakePlaybackServer::Reply;

constexpr const char *kPlays = "/api/activity/play";
constexpr const char *kProgress = "/api/activity/videos/video-1/progress";
constexpr const char *kStored = "reports.json";

/** The app of a telephone, which ends and starts again with what it stored, beside a server that can go away. */
struct Phone : FakeMedia
{
    Phone()
    {
        server.other = [this](const FakePlaybackServer::Request &request) -> std::optional<Reply> {
            if (request.path == "/api/auth/login") return Reply{.status = 200, .body = signedIn(request.body["email"].string())};
            if (request.path == "/live") return Reply{.status = 200, .body = Json::object()};
            if (request.path == kProgress) return Reply{.status = 200, .body = Json::object({{"data", Json::object()}})};
            return answer(clock.loop.wallNow(), request);
        };
        REQUIRE(StoredServerAddress(storage).save("https://music.baander.app"));
        open();
    }
    ~Phone() { close(); }

    void open()
    {
        names.emplace();
        client = std::make_unique<PersonalClient>(
            ClientServices{.loop = clock.loop, .http = server, .webSocket = server, .storage = storage, .keyStores = {&keys}, .log = log,
                           .player = &player, .device = {.name = "Pixel", .kind = "mobile"}},
            *names);
        clock.settle();
    }
    /** Android ends the app without a word. */
    void close()
    {
        names.reset();
        client.reset();
        player.items.clear();
        server.dropSockets();
        server.lapseClients();
    }

    static Json signedIn(const std::string &email)
    {
        return Json::object({{"data", Json::object({
            {"user", Json::object({{"publicId", "user-" + email}, {"name", "Bo"}, {"email", email}, {"emailVerifiedAt", "2026-01-02T03:04:05Z"}})},
            {"accessToken", "access"}, {"refreshToken", "refresh"}, {"expiresIn", 86400},
        })}});
    }
    void signIn(const std::string &email = "bo@baander.app")
    {
        call("session.login", Json::object({{"email", email}, {"password", "secret123"}}));
        REQUIRE(clock.advanceUntil([this] { return get("playback.devices")["connected"].boolean(); }));
    }

    void call(std::string_view name, Json parameters = Json::object())
    {
        const Connection asked = names->call(name, {.parameters = std::move(parameters)}, [](const NamedOutcome &) {});
        clock.settle();
    }
    Json get(std::string_view name)
    {
        Json value;
        const Connection asked = names->call(name, {}, [&value](const NamedOutcome &outcome) {
            if (outcome) value = outcome->value;
        });
        return value;
    }
    bool reaches(std::string_view name, std::string_view member, const Json &wanted)
    {
        return clock.advanceUntil([&] { return get(name)[member] == wanted; });
    }

    /** Nothing reaches the server any more, something else answers at its address, or the server refuses everybody's sign-in. */
    void lose() { replaceServer({.status = 0, .error = HttpError::Unreachable}); }
    void replaceServer(const Reply &reply)
    {
        server.intercept = [reply](const auto &) { return reply; };
        server.dropSockets();
        clock.settle();
    }
    void refuseSignIn()
    {
        server.intercept = [](const auto &request) -> std::optional<Reply> {
            if (request.path == "/api/auth/login") return std::nullopt;
            return FakePlaybackServer::refusal(401, "Invalid token.");
        };
    }
    void findAgain() { server.intercept = nullptr; }

    void playSongs(std::initializer_list<const char *> ids)
    {
        Json tracks = Json::array();
        for (const char *id : ids) tracks.append(Json::object({{"publicId", id}, {"title", std::string("The ") + id}, {"length", 200}}));
        call("queue.start", Json::object({{"sourceId", "album-1"}, {"name", "Arrival"}, {"tracks", std::move(tracks)}}));
        REQUIRE(reaches("playback", "playing", true));
        clock.settle();
    }
    void playFilm()
    {
        call("video.open", Json::object({{"videoId", "video-1"}, {"titleKind", "movie"}, {"titleId", "movie-1"}, {"title", "Heat"}}));
        REQUIRE(reaches("video", "state", "playing"));
    }
    /** The second song begins without a connection, and the server hears nothing of it. */
    void playUnheard()
    {
        playSongs({"song-1", "song-2"});
        lose();
        player.playTo(199);
        player.end();
        clock.settle();
        REQUIRE(get("playback")["title"] == Json("The song-2"));
    }

    std::vector<std::string> heardPlays() const
    {
        std::vector<std::string> ids;
        for (const Json &play : server.bodies(kPlays)) ids.push_back(play["songId"].string());
        return ids;
    }
    bool stores() const { return storage.entries.contains(kStored); }

    ManualLoop clock;
    FakePlaybackServer server{clock.loop};
    FakeStorage storage;
    FakeKeyStore keys{"file"};
    FakeLog log;
    FakePlayer player{clock.loop};
    std::unique_ptr<PersonalClient> client;
    std::optional<Registry> names;
};

} // namespace

TEST_CASE("what was played and watched without a connection is reported by the next start of the app")
{
    Phone phone;
    phone.signIn();
    phone.playUnheard();
    const WallTime played = phone.clock.loop.wallNow();
    CHECK(phone.stores());
    const auto tried = phone.server.bodies(kPlays);
    REQUIRE(tried.back()["songId"] == Json("song-2"));
    phone.clock.advance(3h);
    phone.close();

    phone.findAgain();
    phone.open();
    REQUIRE(phone.clock.advanceUntil([&] { return !phone.stores(); }));
    const Json sent = phone.server.bodies(kPlays).back();
    CHECK(sent["songId"] == Json("song-2"));
    CHECK(sent["playedAt"] == Json(isoTime(played)));
    // The server counts it once, though it may have had it before.
    CHECK(sent["playId"] == tried.back()["playId"]);
    CHECK(sent["playId"] != tried.front()["playId"]);

    phone.playFilm();
    phone.player.playTo(100);
    phone.lose();
    phone.call("playback.pause");
    phone.close();
    phone.findAgain();
    phone.open();
    REQUIRE(phone.clock.advanceUntil([&] { return !phone.stores(); }));
    const Json watched = phone.server.bodies(kProgress).back();
    CHECK(watched["action"] == Json("pause"));
    CHECK(watched["positionSeconds"] == Json(100));
}

TEST_CASE("a report is stored before it is sent, and gone once the server has it")
{
    Phone phone;
    phone.signIn();
    bool stored = false;
    phone.server.intercept = [&](const FakePlaybackServer::Request &request) -> std::optional<Reply> {
        if (request.path == kPlays) stored = phone.stores();
        return std::nullopt;
    };
    phone.playSongs({"song-1"});
    CHECK(phone.heardPlays() == std::vector<std::string>{"song-1"});
    CHECK(stored);
    CHECK_FALSE(phone.stores());
}

TEST_CASE("reports go out as soon as the device has another connection")
{
    Phone phone;
    phone.signIn();
    phone.playUnheard();
    phone.clock.advance(1min);
    phone.findAgain();
    const auto before = phone.heardPlays().size();
    phone.call("network.changed", Json::object({{"metered", false}}));
    CHECK(phone.heardPlays().size() == before + 1);
    CHECK_FALSE(phone.stores());
    CHECK(phone.get("live")["connected"] == Json(true));
}

TEST_CASE("a phone keeps its sign-in and its reports in a network where something else has the server's address")
{
    Phone phone;
    phone.signIn();
    phone.playUnheard();
    SUBCASE("which knows none of its requests") { phone.replaceServer({.status = 404}); }
    SUBCASE("which asks for a password") { phone.replaceServer({.status = 401}); }
    SUBCASE("which has a page for everything") { phone.replaceServer({.status = 200, .body = Json("Welcome")}); }
    phone.call("network.changed", Json::object({{"metered", false}}));
    phone.clock.advance(1min);
    CHECK(phone.get("session")["signedIn"] == Json(true));
    CHECK(phone.stores());

    phone.findAgain();
    phone.call("network.changed", Json::object({{"metered", false}}));
    CHECK(phone.clock.advanceUntil([&] { return !phone.stores() && phone.get("live")["connected"].boolean(); }));
    CHECK(phone.heardPlays().back() == "song-2");
}

TEST_CASE("the reports of an account that signed out are dropped")
{
    Phone phone;
    phone.signIn();
    phone.playUnheard();
    phone.call("session.logout");
    CHECK_FALSE(phone.stores());
    phone.findAgain();
    const auto before = phone.heardPlays();
    phone.signIn();
    phone.clock.advance(1min);
    CHECK(phone.heardPlays() == before);
}

TEST_CASE("the reports of a sign-in that has expired wait for that account, and go when another one signs in")
{
    Phone phone;
    phone.signIn();
    phone.playUnheard();
    phone.close();
    phone.refuseSignIn();
    phone.open();
    REQUIRE(phone.reaches("session", "signedIn", false));
    CHECK(phone.stores());
    phone.close();
    phone.open();
    phone.findAgain();
    const auto before = phone.heardPlays();

    SUBCASE("the same account")
    {
        phone.signIn();
        REQUIRE(phone.clock.advanceUntil([&] { return !phone.stores(); }));
        CHECK(phone.heardPlays().size() == before.size() + 1);
        CHECK(phone.heardPlays().back() == "song-2");
    }
    SUBCASE("another account")
    {
        phone.signIn("eve@baander.app");
        CHECK_FALSE(phone.stores());
        phone.clock.advance(1min);
        CHECK(phone.heardPlays() == before);
    }
}

TEST_CASE("an account that takes the place of another one sends none of its reports")
{
    Phone phone;
    phone.signIn();
    phone.playFilm();
    phone.lose();
    phone.player.playTo(100);
    phone.call("playback.pause");
    REQUIRE(phone.stores());
    phone.server.intercept = [](const FakePlaybackServer::Request &request) -> std::optional<Reply> {
        if (request.path != kPlays && request.path != kProgress) return std::nullopt;
        return Reply{.status = 503, .body = Json::object()};
    };
    phone.signIn("eve@baander.app");
    phone.findAgain();
    phone.server.requests.clear();
    phone.clock.advance(1min);
    CHECK(phone.heardPlays().empty());
    CHECK(phone.server.bodies(kProgress).empty());
    CHECK_FALSE(phone.stores());
}

TEST_CASE("reports that cannot be read are left as they are")
{
    Phone phone;
    phone.signIn();
    phone.playUnheard();
    phone.close();
    phone.refuseSignIn();
    phone.open();
    REQUIRE(phone.reaches("session", "signedIn", false));
    const std::string before = phone.storage.entries.at(kStored);
    phone.findAgain();
    phone.storage.readFailure = "The disk is gone.";
    phone.signIn();
    phone.storage.readFailure.clear();
    CHECK(phone.storage.entries.at(kStored) == before);
    CHECK(std::ranges::contains(phone.log.lines, std::string("The waiting reports could not be read: The disk is gone.")));
}

TEST_CASE("a telephone shows that music and films wait for the network, and goes on with the next connection")
{
    Phone phone;
    phone.signIn();
    const auto goOn = [&phone](const char *title) {
        phone.lose();
        phone.player.end(PlayerEnd::Failed);
        REQUIRE(phone.reaches("playback", "reconnecting", true));
        phone.clock.advance(9min);
        CHECK(phone.get("playback")["waiting"] == Json(true));
        CHECK(phone.get("playback")["playing"] == Json(true));
        CHECK(phone.get("playback")["title"] == Json(title));
        phone.findAgain();
        phone.call("network.changed", Json::object({{"metered", true}}));
        REQUIRE(phone.reaches("playback", "waiting", false));
        CHECK(phone.player.current().start == 60);
    };
    SUBCASE("a song")
    {
        phone.playSongs({"song-1"});
        phone.player.playTo(60);
        goOn("The song-1");
        phone.player.playTo(61);
    }
    SUBCASE("a film")
    {
        phone.information["video-1"] = Json::object({{"qualityChoices", Json::array({
            Json::object({{"id", "source"}, {"label", "Source"}, {"width", 1280}, {"height", 720}})})}});
        phone.playFilm();
        phone.player.playTo(60);
        CHECK(phone.get("video")["reconnecting"] == Json(false));
        goOn("Heat");
        CHECK(phone.get("video")["reconnecting"] == Json(false));
        CHECK(phone.get("video")["state"] == Json("playing"));
    }
    CHECK(phone.reaches("playback", "reconnecting", false));
}

TEST_CASE("an app that Android ended after it was put away has its song back, paused where it was")
{
    Phone phone;
    phone.signIn();
    phone.playSongs({"song-1", "song-2"});
    phone.player.playTo(42);
    REQUIRE(phone.clock.advanceUntil([&] { return phone.server.clientIsActive() && phone.server.commands.empty(); }));
    phone.call("playback.pause");
    REQUIRE(phone.clock.advanceUntil([&] { return phone.server.observed == "paused" && phone.server.commands.empty(); }));
    phone.call("live.pause");
    phone.clock.advance(5s);
    REQUIRE(phone.server.active.empty());
    SUBCASE("at once") {}
    SUBCASE("and looked at once more")
    {
        phone.call("live.resume");
        REQUIRE(phone.reaches("playback.devices", "connected", true));
        phone.clock.advance(10s);
        phone.call("live.pause");
        phone.clock.advance(5s);
    }
    phone.close();

    phone.open();
    CHECK(phone.clock.advanceUntil([&] { return phone.server.clientIsActive() && phone.server.commands.empty(); }));
    CHECK(phone.get("playback")["title"] == Json("The song-1"));
    CHECK(phone.get("playback")["playing"] == Json(false));
    CHECK(phone.get("playback.position")["position"] == Json(42.0));
    CHECK(phone.server.observed == "paused");
}

TEST_CASE("an app that starts without a connection says that a book played last, beside the queue that it has at once")
{
    Phone phone;
    phone.data["/api/audiobooks/book-1"] = {.status = 200, .body = *Json::parse(R"({"data": {"title": "The Lighthouse Keeper",
        "listening": {"position": null, "finishedAt": null, "speed": null, "updatedAt": null}}})")};
    phone.data["/api/user/settings"] = {.status = 200, .body = Json::object({{"data", Json::array()}})};
    phone.signIn();
    phone.playSongs({"song-1", "song-2"});
    phone.call("spoken.start", Json::object({{"item", "book-1"}}));
    REQUIRE(phone.reaches("playback", "kind", "spoken"));
    REQUIRE(phone.reaches("playback", "playing", true));
    phone.player.playTo(510);
    REQUIRE(phone.clock.advanceUntil([&] { return phone.server.media["kind"] == Json("spoken") && phone.server.clientIsActive(); }));
    phone.call("playback.pause");
    REQUIRE(phone.clock.advanceUntil([&] { return phone.server.observed == "paused" && phone.server.commands.empty(); }));
    phone.call("live.pause");
    phone.clock.advance(5s);
    phone.close();

    phone.lose();
    phone.open();
    phone.clock.advance(1min);
    CHECK(phone.get("playback")["title"] == Json("The song-1"));
    CHECK(phone.get("playback.devices")["awaitsSpoken"] == Json(true));
    phone.findAgain();
    phone.call("network.changed", Json::object({{"metered", false}}));
    REQUIRE(phone.reaches("playback", "title", "The Lighthouse Keeper"));
    CHECK(phone.get("playback.devices")["awaitsSpoken"] == Json(false));
    CHECK(phone.get("playback")["playing"] == Json(false));
    CHECK(phone.get("playback.position")["position"] == Json(510));
}

TEST_CASE("headphones that are unplugged while music waits for the network leave the loudspeaker silent")
{
    Phone phone;
    phone.signIn();
    phone.playSongs({"song-1"});
    phone.player.playTo(60);
    phone.lose();
    phone.player.end(PlayerEnd::Failed);
    phone.clock.advance(1min);
    phone.call("playback.pause");
    const auto opened = phone.player.opens.size();
    phone.findAgain();
    phone.call("network.changed", Json::object({{"metered", false}}));
    phone.clock.advance(5min);
    CHECK(phone.player.opens.size() == opened);
    CHECK(phone.get("playback")["playing"] == Json(false));
}
