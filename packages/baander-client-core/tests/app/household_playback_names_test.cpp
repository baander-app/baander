#include "baander/client/app/household_client.h"

#include "support/fake_media.h"
#include "support/fake_pin_hasher.h"
#include "support/fake_player.h"
#include "support/household.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <functional>
#include <map>
#include <memory>
#include <optional>
#include <set>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

using namespace baander::client;
using namespace baander::client::test;
using namespace std::chrono_literals;

namespace {

using Names = std::vector<std::string>;
using Reply = FakePlaybackServer::Reply;

const Json kSong = FakePlaybackServer::song("song-9");
const Json kBook = Json::object({{"kind", "spoken"}, {"publicId", "book-1"}});
const Json kMovie = Json::object({{"kind", "video"}, {"publicId", "video-1"}, {"viewing", Json::object({{"titleKind", "movie"}, {"titleId", "movie-1"}})}});

/** The app of a television in another language, whose members a, b and c have signed in before. */
struct App : test::Household
{
    struct Watched
    {
        std::vector<NamedOutcome> outcomes;
        Connection connection;

        const Json &value() const
        {
            REQUIRE_FALSE(outcomes.empty());
            REQUIRE(outcomes.back());
            return outcomes.back()->value;
        }
    };

    explicit App(bool withPlayer = true) : hasPlayer(withPlayer)
    {
        REQUIRE(StoredServerAddress(storage).save(address.origin()));
        for (const char *id : {"a", "b", "c"}) {
            add(id);
            servers.of(id).other = [this, id = std::string(id)](const FakePlaybackServer::Request &request) -> std::optional<Reply> {
                if (request.path.ends_with("/progress")) return Reply{.status = 200, .body = Json::object({{"data", Json::object()}})};
                if (request.path.starts_with("/api/movies/movie-")) {
                    if (unseen.contains(id + ' ' + request.path.substr(12))) return FakePlaybackServer::refusal(404, "Not found.");
                    if (request.path.ends_with("2")) return Reply{.status = 200, .body = Json::object({{"data", Json::object({{"title", "Ronin"}})}})};
                }
                return media[id].answer(clock.loop.wallNow(), request);
            };
        }
        open();
    }
    ~App() { names = {}; }

    void open()
    {
        client = std::make_unique<HouseholdClient>(
            ClientServices{.loop = clock.loop, .http = servers, .webSocket = servers, .storage = storage, .keyStores = {&files}, .log = log,
                           .player = hasPlayer ? &player : nullptr, .device = {.name = "Living room"}},
            &hasher, names);
        clock.settle();
    }
    /** The device loses its power. */
    void close()
    {
        names = {};
        client.reset();
        player.items.clear();
        for (const char *id : {"a", "b", "c"}) {
            servers.of(id).dropSockets();
            servers.of(id).lapseClients();
        }
    }

    /** The failure of a call as its code and its reason, `done`, or nothing while it goes on. */
    std::string call(std::string_view name, Json parameters = Json::object())
    {
        const auto answer = std::make_shared<std::string>();
        calls.push_back(names.call(name, {.parameters = std::move(parameters)}, [answer](const NamedOutcome &outcome) {
            *answer = outcome ? "done" : outcome.error().code + (outcome.error().reason.empty() ? "" : " " + outcome.error().reason);
        }));
        clock.settle();
        return *answer;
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
        watched->connection = names.watch(name, {.commands = std::make_shared<Signal<WatchCommand>>()}, [to = watched.get()](NamedOutcome outcome) {
            to->outcomes.push_back(std::move(outcome));
        });
        return watched;
    }

    static Json member(const std::string &id) { return Json::object({{"member", id}}); }
    static Json entered(const std::string &id, const std::string &pin) { return Json::object({{"member", id}, {"pin", pin}}); }
    static Json group(std::vector<Json> members, const std::string &starter = {})
    {
        Json list = Json::array();
        for (Json &one : members) list.append(std::move(one));
        return Json::object({{"members", std::move(list)}, {"starter", starter}});
    }
    static Json film()
    {
        return Json::object({{"videoId", "video-1"}, {"titleKind", "movie"}, {"titleId", "movie-1"}, {"title", "Heat"}});
    }
    static Json album()
    {
        Json tracks = Json::array();
        for (const char *id : {"song-1", "song-2"}) tracks.append(Json::object({{"publicId", id}, {"title", std::string("The ") + id}, {"length", 200}}));
        return Json::object({{"sourceId", "album-1"}, {"name", "Arrival"}, {"tracks", std::move(tracks)}});
    }

    void setPin(const std::string &id, const std::string &pin)
    {
        REQUIRE(call("members.choose", member(id)) == "done");
        REQUIRE(call("members.setPin", Json::object({{"current", ""}, {"pin", pin}})) == "done");
        REQUIRE(call("members.leave") == "done");
    }

    std::string activeMember()
    {
        const Json all = get("members")["members"];
        for (const Json &one : all.items()) {
            if (one["active"].boolean()) return one["id"].string();
        }
        return {};
    }

    bool plays(std::string_view title)
    {
        return clock.advanceUntil([&] {
            const Json item = get("playback");
            return item["title"].string() == title && item["playing"].boolean();
        });
    }

    /** Another device of this member sends this to the television. */
    void send(const std::string &id, const Json &what = kMovie)
    {
        auto &server = servers.of(id);
        server.media = what;
        server.desired = "playing";
        server.position = 0;
        server.beginTransfer(server.client()->incarnationId);
        clock.settle();
    }
    /** The member's session plays on the television. */
    bool playsFor(const std::string &id)
    {
        auto &server = servers.of(id);
        return server.client() != nullptr && server.active == server.client()->incarnationId && server.observed == "playing";
    }

    /** The positions that the server knows of this member, each with why it was reported. */
    Names progress(const std::string &id)
    {
        Names result;
        for (const Json &body : servers.of(id).bodies("/api/activity/videos/video-1/progress")) {
            result.push_back(body["action"].string() + ' ' + std::to_string(static_cast<int>(body["positionSeconds"].number())));
        }
        return result;
    }

    /** The member's connection breaks and stays away until this is called with true. Only signing out still gets through. */
    void setOnline(const std::string &id, bool online)
    {
        auto &server = servers.of(id);
        if (online) {
            server.intercept = nullptr;
            clock.advance(1min);
            return;
        }
        server.intercept = [](const FakePlaybackServer::Request &request) -> std::optional<Reply> {
            if (request.path == "/api/oauth/revoke") return Reply{.status = 200, .body = Json::object()};
            return Reply{.status = 0, .error = HttpError::Unreachable};
        };
        server.dropSockets();
        clock.settle();
    }

    const bool hasPlayer;
    FakeHouseholdServer servers{clock.loop};
    std::map<std::string, FakeMedia> media;
    /** Members and films that their libraries do not have, each as `a movie-1`. */
    std::set<std::string, std::less<>> unseen;
    FakePinHasher hasher;
    FakePlayer player{clock.loop};
    std::unique_ptr<HouseholdClient> client;
    Registry names;
    std::vector<Connection> calls;
};

} // namespace

TEST_CASE("what a member starts plays for their account, and ends with their turn")
{
    App app;
    CHECK(app.call("video.open", App::film()) == "no_active_member");
    CHECK(app.call("playback.play") == "no_active_member");
    REQUIRE(app.call("members.choose", App::member("a")) == "done");
    const auto playing = app.watch("playback");
    const auto queue = app.watch("queue");
    const auto video = app.watch("video");
    const auto live = app.watch("live");
    CHECK(app.call("video.open") == "not_possible");
    REQUIRE(app.call("video.open", App::film()) == "done");
    REQUIRE(app.plays("Heat"));
    CHECK(video->value()["open"] == Json(true));
    CHECK(app.media["a"].deliveries.size() == 1);
    app.player.playTo(100);

    SUBCASE("which reports where they were")
    {
        REQUIRE(app.call("members.choose", App::member("b")) == "done");
        CHECK(app.progress("a") == Names{"pause 100"});
        CHECK(app.progress("b").empty());
    }
    SUBCASE("also when nobody uses the device then")
    {
        REQUIRE(app.call("members.leave") == "done");
        CHECK(app.progress("a") == Names{"pause 100"});
        CHECK(app.call("playback.play") == "no_active_member");
        REQUIRE(app.call("members.choose", App::member("b")) == "done");
    }
    CHECK(app.player.items.empty());
    // The states are those of the device, and what they had was the member's.
    CHECK(playing->value()["title"] == Json(""));
    CHECK(video->value()["open"] == Json(false));
    CHECK_FALSE(live->outcomes.back());

    REQUIRE(app.call("queue.start", App::album()) == "done");
    REQUIRE(app.plays("The song-1"));
    CHECK(app.media["b"].deliveries.front()["id"] == Json("song-1"));
    CHECK(app.media["a"].deliveries.size() == 1);
    CHECK(playing->value()["title"] == Json("The song-1"));
    CHECK(queue->value()["tracks"].size() == 2);

    REQUIRE(app.call("members.choose", App::member("a")) == "done");
    CHECK(app.player.items.empty());
    CHECK(playing->value()["title"] == Json(""));
    CHECK(queue->value()["tracks"].size() == 0);
    REQUIRE(app.call("playback.play") == "done");
    CHECK(app.player.items.empty());
}

TEST_CASE("what a member plays ends with their sign-in")
{
    App app;
    REQUIRE(app.call("members.choose", App::member("a")) == "done");
    SUBCASE("a film")
    {
        REQUIRE(app.call("video.open", App::film()) == "done");
        REQUIRE(app.plays("Heat"));
    }
    SUBCASE("music")
    {
        REQUIRE(app.call("queue.start", App::album()) == "done");
        REQUIRE(app.plays("The song-1"));
    }
    app.servers.of("a").intercept = [](const FakePlaybackServer::Request &request) -> std::optional<Reply> {
        if (request.path != "/api/oauth/token") return Reply{.status = 401, .body = Json::object()};
        return Reply{.status = 400, .body = Json::object({{"error", "invalid_grant"}})};
    };
    CHECK(app.clock.advanceUntil([&] { return app.activeMember().empty(); }, 2min));
    CHECK(app.player.items.empty());
    CHECK(app.get("playback")["title"] == Json(""));
    CHECK(app.get("video")["open"] == Json(false));
    CHECK(app.get("queue")["tracks"].size() == 0);
}

TEST_CASE("every member sees the television as a device that plays, on one connection")
{
    App app;
    REQUIRE(app.call("members.choose", App::member("a")) == "done");
    for (const char *id : {"a", "b"}) {
        const auto *here = app.servers.of(id).client();
        REQUIRE(here != nullptr);
        CHECK(here->name == "Living room");
        CHECK(here->kind == "tv");
        CHECK(here->capabilities == Json::array({"song", "video", "volume", "subtitle-rendering"}));
        CHECK(here->pageId == app.servers.of("c").client()->pageId);
        CHECK(app.servers.of(id).bodies("/api/ws/tickets").size() == 1);
    }
    CHECK(app.servers.of("a").said("live.subscribe").size() == 1);
    CHECK(app.servers.of("b").said("live.subscribe").empty());
    REQUIRE(app.call("members.choose", App::member("b")) == "done");
    CHECK(app.servers.of("b").said("live.subscribe").size() == 1);
    CHECK(app.servers.of("b").bodies("/api/ws/tickets").size() == 1);
}

TEST_CASE("a send of the member who uses the device plays at once")
{
    App app;
    REQUIRE(app.call("members.choose", App::member("a")) == "done");
    app.send("a");
    CHECK(app.clock.advanceUntil([&] { return app.playsFor("a"); }));
    CHECK(app.get("video")["open"] == Json(true));
    CHECK(app.get("members.send") == Json::object({{"question", Json()}, {"failure", Json()}, {"playerOnly", false}, {"pin", Json()}}));
    CHECK(app.call("members.acceptSend") == "not_possible");
    CHECK(app.call("video.close") == "done");
    CHECK(app.get("video")["open"] == Json(false));
    CHECK(app.player.items.empty());
}

TEST_CASE("a send of another member asks, and a no leaves everything as it was")
{
    App app;
    REQUIRE(app.call("members.choose", App::member("a")) == "done");
    REQUIRE(app.call("video.open", App::film()) == "done");
    REQUIRE(app.plays("Heat"));
    const auto asked = app.watch("members.send");
    app.send("b");
    CHECK(asked->value()["question"] == Json::object({
        {"member", "b"}, {"name", "b"}, {"title", "Switch to b?"}, {"message", "b sent a movie to this TV."}, {"secondsLeft", 30}}));
    app.clock.advance(5s);
    CHECK(asked->value()["question"]["secondsLeft"] == Json(25));

    SUBCASE("which somebody says") { CHECK(app.call("members.declineSend") == "done"); }
    SUBCASE("which nobody has to say") { app.clock.advance(25s); }
    CHECK(asked->value()["question"].isNull());
    CHECK(app.activeMember() == "a");
    CHECK(app.plays("Heat"));
    CHECK_FALSE(app.playsFor("b"));
    CHECK(app.servers.of("b").transfer.empty());
    CHECK(app.call("members.declineSend") == "not_possible");
}

namespace {

/** Member a has sent this to the television, and nobody lets the song of b in. */
void declineBeside(const Json &sent)
{
    App app;
    REQUIRE(app.call("members.choose", App::member("a")) == "done");
    app.send("a", sent);
    REQUIRE(app.clock.advanceUntil([&] { return app.playsFor("a"); }));
    const auto isPlaying = [&app] { return app.get("playback")["playing"] == Json(true); };
    app.send("b", kSong);
    REQUIRE(app.get("members.send")["question"]["member"] == Json("b"));
    SUBCASE("because somebody says no") { REQUIRE(app.call("members.declineSend") == "done"); }
    SUBCASE("because nobody answers") { app.clock.advance(30s); }
    CHECK(app.get("members.send")["question"].isNull());
    CHECK(app.servers.of("b").transfer.empty());
    app.clock.advance(15s);
    CHECK(isPlaying());
    CHECK(app.playsFor("a"));

    // Another device of the member has the playback now, and nobody told the television to stop.
    app.servers.of("a").addDevice("Kitchen");
    app.servers.of("a").playOn("Kitchen", {"song-1"}, 0, 0);
    app.clock.settle();
    CHECK_FALSE(isPlaying());
}

} // namespace

TEST_CASE("a declined send stops nothing that another member has sent here")
{
    SUBCASE("a song") { declineBeside(FakePlaybackServer::song("song-1")); }
    SUBCASE("a film") { declineBeside(kMovie); }
    SUBCASE("a book") { declineBeside(kBook); }
}

TEST_CASE("what a member does after their turn stops nothing that the next one has sent here")
{
    App app;
    // The news of the end of the turn overlaps with the new registration.
    app.servers.of("b").relayDelay = 1s;
    app.send("b", kSong);
    REQUIRE(app.clock.advanceUntil([&] { return app.playsFor("b"); }));
    app.call("members.choose", App::member("a"));
    REQUIRE(app.clock.advanceUntil([&] { return app.activeMember() == "a"; }));
    app.send("a", kMovie);
    REQUIRE(app.clock.advanceUntil([&] { return app.playsFor("a"); }));
    app.servers.of("b").addDevice("Phone");
    app.servers.of("b").playOn("Phone", {"song-1"}, 0, 0);
    app.clock.advance(5s);
    CHECK(app.get("playback")["playing"] == Json(true));
    CHECK(app.playsFor("a"));
}

TEST_CASE("what a member sends after their turn stops nothing of the next one when it is declined")
{
    App app;
    app.send("b", kSong);
    REQUIRE(app.clock.advanceUntil([&] { return app.playsFor("b"); }));
    auto &server = app.servers.of("b");
    SUBCASE("while the news of the end of the turn is on its way") { server.relayDelay = 1s; }
    SUBCASE("while the news comes just before the new registration") { server.relayDelay = 1ms; }
    SUBCASE("when the server never heard of the end of the turn")
    {
        server.intercept = [](const FakePlaybackServer::Request &request) -> std::optional<Reply> {
            return request.path == "/api/session/close" ? std::optional(Reply{.status = 0, .error = HttpError::Unreachable}) : std::nullopt;
        };
    }
    app.call("members.choose", App::member("a"));
    REQUIRE(app.clock.advanceUntil([&] { return app.activeMember() == "a"; }));
    app.send("a", kBook);
    REQUIRE(app.clock.advanceUntil([&] { return app.playsFor("a"); }));
    app.send("b", kSong);
    REQUIRE(app.clock.advanceUntil([&] { return app.get("members.send")["question"]["member"] == Json("b"); }));
    REQUIRE(app.call("members.declineSend") == "done");
    app.clock.advance(5s);
    CHECK(app.get("playback")["playing"] == Json(true));
    CHECK(app.playsFor("a"));
}

TEST_CASE("a yes hands the television to the sender, and their pages wait for their PIN")
{
    App app;
    app.setPin("b", "2468");
    REQUIRE(app.call("members.choose", App::member("a")) == "done");
    REQUIRE(app.call("video.open", App::film()) == "done");
    REQUIRE(app.plays("Heat"));
    app.player.playTo(100);
    app.send("b");
    REQUIRE(app.call("members.acceptSend") == "done");
    REQUIRE(app.clock.advanceUntil([&] { return app.playsFor("b"); }));
    CHECK(app.activeMember() == "b");
    CHECK(app.progress("a") == Names{"pause 100"});
    CHECK(app.media["b"].deliveries.size() == 1);
    CHECK(app.get("members.send") == Json::object({{"question", Json()}, {"failure", Json()}, {"playerOnly", true}, {"pin", Json()}}));

    CHECK(app.call("video.close") == "pin_needed");
    CHECK(app.get("video")["open"] == Json(true));
    CHECK(app.get("members.send")["pin"] == Json::object({{"member", "b"}, {"name", "b"}}));

    SUBCASE("the right one closes the player")
    {
        CHECK(app.call("members.choose", App::member("b")) == "pin_needed");
        CHECK(app.call("members.unlock", App::entered("b", "1111")) == "pin_wrong");
        CHECK(app.get("video")["open"] == Json(true));
        CHECK(app.call("members.unlock", App::entered("b", "2468")) == "done");
        CHECK(app.get("video")["open"] == Json(false));
        CHECK(app.get("members.send") == Json::object({{"question", Json()}, {"failure", Json()}, {"playerOnly", false}, {"pin", Json()}}));
        CHECK(app.activeMember() == "b");
        CHECK(app.call("members.choose", App::member("b")) == "done");
    }
    SUBCASE("without it the player goes on")
    {
        CHECK(app.call("members.cancelPin") == "done");
        CHECK(app.get("members.send")["pin"].isNull());
        CHECK(app.get("members.send")["playerOnly"] == Json(true));
        CHECK(app.playsFor("b"));
    }
    SUBCASE("somebody else can take over")
    {
        CHECK(app.call("members.choose", App::member("a")) == "done");
        CHECK(app.get("members.send") == Json::object({{"question", Json()}, {"failure", Json()}, {"playerOnly", false}, {"pin", Json()}}));
    }
}

TEST_CASE("the pages of a member who sent music wait for their PIN too")
{
    App app;
    app.setPin("b", "2468");
    app.send("b", kSong);
    REQUIRE(app.clock.advanceUntil([&] { return app.playsFor("b"); }));
    CHECK(app.get("members.send")["playerOnly"] == Json(true));
    CHECK(app.get("members.send")["pin"].isNull());

    SUBCASE("when somebody leaves the player, which does not stop the music")
    {
        CHECK(app.call("members.leavePlayer") == "pin_needed");
        CHECK(app.call("members.unlock", App::entered("b", "2468")) == "done");
        CHECK(app.playsFor("b"));
        CHECK(app.call("members.leavePlayer") == "done");
        CHECK(app.playsFor("b"));
        return;
    }
    SUBCASE("when the music has ended")
    {
        app.player.end();
        app.clock.settle();
    }
    SUBCASE("when the member stops it from their phone")
    {
        app.servers.of("b").orderStop();
        app.clock.settle();
    }
    CHECK(app.get("members.send")["pin"]["member"] == Json("b"));
    CHECK(app.activeMember() == "b");
    CHECK(app.call("members.cancelPin") == "done");
    CHECK(app.activeMember().empty());
    CHECK(app.get("members.send")["pin"].isNull());
}

TEST_CASE("an accepted send that does not play offers what it interrupted")
{
    App app;
    app.setPin("b", "2468");
    REQUIRE(app.call("members.choose", App::member("a")) == "done");
    Json interrupted;
    std::string next;
    SUBCASE("a film that the member started here")
    {
        REQUIRE(app.call("video.open", App::film()) == "done");
        REQUIRE(app.plays("Heat"));
        app.player.playTo(100);
        interrupted = Json::object({{"member", "a"}, {"name", "a"}, {"position", 100.0}, {"resumeText", "Resume a's movie"}});
        next = "Heat";
    }
    SUBCASE("music")
    {
        REQUIRE(app.call("queue.start", App::album()) == "done");
        REQUIRE(app.plays("The song-1"));
        REQUIRE(app.call("playback.next") == "done");
        REQUIRE(app.plays("The song-2"));
        app.player.playTo(12);
        interrupted = Json::object({{"member", "a"}, {"name", "a"}, {"position", 12.0}, {"resumeText", "Resume a's music"}});
        next = "The song-2";
    }
    SUBCASE("an audiobook")
    {
        app.send("a", kBook);
        REQUIRE(app.plays("The Lighthouse Keeper"));
        app.player.playTo(100);
        interrupted = Json::object({{"member", "a"}, {"name", "a"}, {"position", 100.0}, {"resumeText", "Resume a's audiobook or podcast"}});
        next = "The Lighthouse Keeper";
    }
    SUBCASE("nothing") {}
    app.send("b", Json::object({{"kind", "podcast"}, {"publicId", "podcast-1"}}));
    REQUIRE(app.call("members.acceptSend") == "done");
    CHECK(app.activeMember() == "b");
    CHECK(app.get("members.send")["failure"] == Json::object({
        {"name", "b"}, {"message", "b's send could not be played (media_unavailable)."}, {"interrupted", interrupted}}));
    CHECK(app.get("members.send")["pin"].isNull());
    CHECK(app.player.items.empty());

    if (interrupted.isNull()) {
        CHECK(app.call("members.resumeInterrupted") == "not_possible");
    } else {
        SUBCASE("which goes on for its member where it was")
        {
            CHECK(app.call("members.resumeInterrupted") == "done");
            CHECK(app.activeMember() == "a");
            CHECK(app.get("members.send")["failure"].isNull());
            REQUIRE(app.plays(next));
            CHECK(app.player.current().start == doctest::Approx(interrupted["position"].number()));
            if (next == "Heat") {
                CHECK(app.progress("b").empty());
                app.player.playTo(130);
                REQUIRE(app.call("playback.pause") == "done");
                CHECK(app.progress("a").back() == "pause 130");
                return;
            }
            if (next == "The Lighthouse Keeper") {
                CHECK(app.get("playback")["id"] == Json("book-1"));
                CHECK(app.get("queue")["tracks"] == Json::array());
                return;
            }
            const Json queue = app.get("queue");
            CHECK(queue["tracks"] == App::album()["tracks"]);
            CHECK(queue["index"] == Json(1));
            CHECK(queue["name"] == Json("Arrival"));
            return;
        }
        SUBCASE("which somebody dismisses") { CHECK(app.call("members.dismissSendFailure") == "done"); }
    }
    if (!app.get("members.send")["failure"].isNull()) return;
    CHECK(app.get("members.send")["pin"]["member"] == Json("b"));
}

TEST_CASE("a group watches together, and each member gets the reports")
{
    App app;
    app.setPin("b", "2468");
    REQUIRE(app.call("members.choose", App::member("a")) == "done");
    const auto together = app.watch("together");
    CHECK(together->value() == Json::object({{"members", Json::array()}, {"starter", ""}, {"playing", false}, {"denied", Json::array()}, {"warning", ""}}));

    CHECK(app.call("together.start", App::group({App::member("a"), App::member("b")})) == "pin_needed b");
    CHECK(app.call("together.start", App::group({App::member("a"), App::entered("b", "1111")})) == "pin_wrong b");
    CHECK(app.call("together.start", App::group({App::member("a"), App::member("nobody")})) == "member_not_found nobody");
    CHECK(app.call("together.start", App::group({App::member("a")})) == "not_possible");
    CHECK(together->value()["members"].size() == 0);
    REQUIRE(app.call("together.start", App::group({App::member("a"), App::entered("b", "2468"), App::member("c")})) == "done");
    CHECK(together->value()["members"] == Json::array({"a", "b", "c"}));
    CHECK(together->value()["starter"] == Json("a"));

    app.unseen = {"c movie-1"};
    REQUIRE(app.call("together.look", Json::object({{"titleKind", "movie"}, {"titleId", "movie-1"}})) == "done");
    CHECK(together->value()["denied"] == Json::array({Json::object({{"id", "c"}, {"name", "c"}})}));
    CHECK(together->value()["warning"] == Json("c cannot see this title in their library and will get no credit."));

    REQUIRE(app.call("video.open", App::film()) == "done");
    REQUIRE(app.plays("Heat"));
    CHECK(together->value()["playing"] == Json(true));
    app.player.playTo(100);
    REQUIRE(app.call("playback.pause") == "done");
    CHECK(app.progress("a") == Names{"pause 100"});
    CHECK(app.progress("b") == Names{"pause 100"});
    CHECK(app.progress("c").empty());

    SUBCASE("a send of one of them plays at once, and their account goes on for all")
    {
        app.unseen = {};
        app.send("b");
        REQUIRE(app.clock.advanceUntil([&] { return app.playsFor("b"); }));
        CHECK(app.activeMember() == "b");
        CHECK(together->value()["starter"] == Json("b"));
        CHECK(together->value()["denied"].size() == 0);
        CHECK(app.get("members.send")["playerOnly"] == Json(false));
        app.player.playTo(200);
        REQUIRE(app.call("playback.pause") == "done");
        for (const char *id : {"a", "b", "c"}) CHECK(app.progress(id).back() == "pause 200");
    }
    SUBCASE("while the warning is about the title that plays and then about the page")
    {
        const auto denied = [&] {
            Names ids;
            const Json state = together->value();
            for (const Json &member : state["denied"].items()) ids.push_back(member["id"].string());
            return ids;
        };
        const Json ronin = Json::object({{"titleKind", "movie"}, {"titleId", "movie-2"}});
        app.unseen = {"c movie-1", "b movie-2"};
        REQUIRE(app.call("together.look", ronin) == "done");
        CHECK(denied() == Names{"c"});
        REQUIRE(app.call("video.close") == "done");
        app.clock.settle();
        CHECK(denied() == Names{"b"});

        // Nobody opened a page for what a phone sends.
        app.send("a", Json::object({{"kind", "video"}, {"publicId", "video-1"}, {"viewing", Json::object({{"titleKind", "movie"}, {"titleId", "movie-1"}})}}));
        REQUIRE(app.clock.advanceUntil([&] { return app.playsFor("a"); }));
        CHECK(denied() == Names{"c"});
    }
    SUBCASE("until somebody else uses the television")
    {
        REQUIRE(app.call("members.choose", App::member("c")) == "done");
        CHECK(together->value()["members"].size() == 0);
        CHECK(together->value()["warning"] == Json(""));
    }
    SUBCASE("until they leave")
    {
        CHECK(app.call("together.leave", App::member("a")) == "not_possible");
        CHECK(app.call("together.leave", App::member("c")) == "done");
        CHECK(together->value()["members"] == Json::array({"a", "b"}));
        CHECK(app.call("together.leave", App::member("b")) == "done");
        CHECK(together->value()["members"].size() == 0);
        CHECK(app.call("together.end") == "done");
    }
    SUBCASE("and another starter takes over the television")
    {
        REQUIRE(app.call("together.start", App::group({App::member("a"), App::entered("b", "2468")}, "b")) == "done");
        CHECK(app.activeMember() == "b");
        CHECK(together->value()["starter"] == Json("b"));
        CHECK(app.player.items.empty());
    }
}

TEST_CASE("what is watched while the server is away is reported later, for the right member")
{
    App app;
    REQUIRE(app.call("together.start", App::group({App::member("a"), App::member("b")})) == "done");
    REQUIRE(app.call("video.open", App::film()) == "done");
    REQUIRE(app.plays("Heat"));
    app.setOnline("a", false);
    app.setOnline("b", false);
    app.player.playTo(100);
    const WallTime watched = app.clock.loop.wallNow();
    REQUIRE(app.call("playback.pause") == "done");
    app.clock.advance(10min);
    CHECK(app.progress("a").empty());

    SUBCASE("while the title is still open") {}
    SUBCASE("also after a switch, which waits for the server")
    {
        CHECK(app.call("members.choose", App::member("c")).empty());
        CHECK(app.player.items.empty());
        CHECK(app.activeMember() == "a");
    }
    SUBCASE("but not for one who has signed out meanwhile")
    {
        REQUIRE(app.call("members.signOut", App::member("b")) == "done");
        app.setOnline("a", true);
        app.setOnline("b", true);
        CHECK(app.progress("a").front() == "pause 100");
        CHECK(app.progress("b").empty());
        CHECK(app.get("members")["members"].size() == 2);
        return;
    }
    app.setOnline("a", true);
    app.setOnline("b", true);
    for (const char *id : {"a", "b"}) {
        CAPTURE(id);
        CHECK(app.progress(id) == Names{"pause 100"});
        CHECK(app.servers.of(id).bodies("/api/activity/videos/video-1/progress").front()["reportedAt"] == Json(isoTime(watched)));
    }
}

TEST_CASE("what was watched before the power went is reported after the next start, for the right member")
{
    App app;
    REQUIRE(app.call("members.choose", App::member("a")) == "done");
    REQUIRE(app.call("video.open", App::film()) == "done");
    REQUIRE(app.plays("Heat"));
    app.setOnline("a", false);
    app.player.playTo(100);
    REQUIRE(app.call("playback.pause") == "done");
    REQUIRE(app.storage.entries.contains(MemberStore::reportEntry("a")));
    app.close();
    app.servers.of("a").intercept = nullptr;

    SUBCASE("whoever uses the device then")
    {
        app.open();
        REQUIRE(app.call("members.choose", App::member("b")) == "done");
        REQUIRE(app.clock.advanceUntil([&] { return !app.progress("a").empty(); }));
        CHECK(app.progress("a") == Names{"pause 100"});
        CHECK(app.progress("b").empty());
        CHECK(app.clock.advanceUntil([&] { return !app.storage.entries.contains(MemberStore::reportEntry("a")); }));
    }
    SUBCASE("unless they have signed out")
    {
        app.setOnline("a", false);
        app.open();
        REQUIRE(app.call("members.signOut", App::member("a")) == "done");
        CHECK_FALSE(app.storage.entries.contains(MemberStore::reportEntry("a")));
    }
}

TEST_CASE("music on a television waits for the network, and another connection brings it back at once")
{
    App app;
    REQUIRE(app.call("members.choose", App::member("a")) == "done");
    Json song = App::album();
    song.set("tracks", Json::array({song["tracks"].items().front()}));
    REQUIRE(app.call("queue.start", song) == "done");
    REQUIRE(app.plays("The song-1"));
    app.player.playTo(60);
    app.servers.of("").other = [](const auto &) { return Reply{.status = 200, .body = Json::object()}; };
    app.servers.of("").intercept = [](const auto &) { return Reply{.status = 0, .error = HttpError::Unreachable}; };
    app.setOnline("a", false);
    app.player.end(PlayerEnd::Failed);
    app.clock.advance(5min);
    CHECK(app.get("playback")["reconnecting"] == Json(true));
    CHECK(app.get("playback")["playing"] == Json(true));

    app.servers.of("").intercept = nullptr;
    app.servers.of("a").intercept = nullptr;
    REQUIRE(app.call("network.changed", Json::object({{"metered", false}})) == "done");
    REQUIRE_FALSE(app.player.items.empty());
    CHECK(app.player.current().start == 60);
    app.player.playTo(61);
    app.clock.settle();
    CHECK(app.get("playback")["reconnecting"] == Json(false));
    CHECK(app.get("live")["connected"] == Json(true));
}

TEST_CASE("an app that sleeps or ends tells the server of every member first")
{
    App app;
    REQUIRE(app.call("members.choose", App::member("a")) == "done");
    app.send("a");
    REQUIRE(app.clock.advanceUntil([&] { return app.playsFor("a"); }));
    app.player.playTo(100);
    app.send("b");
    REQUIRE_FALSE(app.get("members.send")["question"].isNull());

    std::string order;
    app.calls.push_back(app.names.call("live.pause", {}, [&](const NamedOutcome &) {
        order = app.servers.of("a").bodies("/api/session/close").empty() ? "too early" : "after the reports";
    }));
    CHECK(order.empty());
    app.clock.settle();
    CHECK(order == "after the reports");
    CHECK(app.player.items.empty());
    CHECK(app.get("playback")["title"] == Json(""));
    CHECK(app.progress("a") == Names{"pause 100"});
    REQUIRE(app.servers.of("a").bodies("/api/session/close").size() == 1);
    CHECK(app.servers.of("a").bodies("/api/session/close").front()["checkpoint"]["position"] == Json(100.0));
    // Whoever has sent something gets an answer.
    CHECK(app.get("members.send")["question"].isNull());
    CHECK(app.servers.of("b").transfer.empty());
    CHECK(app.servers.of("b").said("session.ack").back()["rejectionReason"] == Json("destination_busy"));
    for (const char *id : {"a", "b", "c"}) CHECK(app.servers.of(id).client() == nullptr);

    app.clock.jump(8h);
    CHECK(app.servers.of("a").client() == nullptr);
    REQUIRE(app.call("live.resume") == "done");
    app.clock.settle();
    for (const char *id : {"a", "b", "c"}) CHECK(app.servers.of(id).client() != nullptr);
    CHECK(app.activeMember() == "a");
    CHECK(app.player.items.empty());
    CHECK(app.get("live")["status"].string() != "off");
    app.send("a");
    CHECK(app.clock.advanceUntil([&] { return app.playsFor("a"); }));
}

TEST_CASE("a television that is switched off starts with the choice of a member, unless its only one has no PIN")
{
    App app;
    const Json standby = Json::object({{"standby", true}});
    const auto leaves = [&app](const std::string &id) {
        for (const char *other : {"a", "b", "c"}) {
            if (other == id) continue;
            app.servers.of(other).intercept = [](const FakePlaybackServer::Request &request) -> std::optional<Reply> {
                if (request.path == "/api/oauth/revoke") return Reply{.status = 200, .body = Json::object()};
                return std::nullopt;
            };
            REQUIRE(app.call("members.signOut", App::member(other)) == "done");
        }
    };
    SUBCASE("several members")
    {
        REQUIRE(app.call("members.choose", App::member("a")) == "done");
        REQUIRE(app.call("video.open", App::film()) == "done");
        REQUIRE(app.plays("Heat"));
        app.player.playTo(100);
        const auto live = app.watch("live");
        SUBCASE("while the film plays") { REQUIRE(app.call("live.pause", standby) == "done"); }
        SUBCASE("after the app was hidden")
        {
            REQUIRE(app.call("live.pause") == "done");
            CHECK(app.activeMember() == "a");
            REQUIRE(app.call("live.pause", standby) == "done");
        }
        SUBCASE("and on again at once")
        {
            app.calls.push_back(app.names.call("live.pause", {.parameters = standby}, [](const NamedOutcome &) {}));
            app.calls.push_back(app.names.call("live.resume", {}, [](const NamedOutcome &) {}));
            app.clock.settle();
        }
        CHECK(app.activeMember().empty());
        CHECK_FALSE(live->outcomes.back());
        CHECK(app.player.items.empty());
        CHECK(app.progress("a") == Names{"pause 100"});
        CHECK(app.servers.of("a").bodies("/api/session/close").size() == 1);
    }
    SUBCASE("one who has a PIN")
    {
        app.setPin("a", "1234");
        REQUIRE(app.call("members.unlock", App::entered("a", "1234")) == "done");
        leaves("a");
        REQUIRE(app.call("live.pause", standby) == "done");
        CHECK(app.activeMember().empty());
    }
    SUBCASE("one without a PIN")
    {
        REQUIRE(app.call("members.choose", App::member("a")) == "done");
        leaves("a");
        REQUIRE(app.call("live.pause", standby) == "done");
        CHECK(app.activeMember() == "a");
    }
    REQUIRE(app.call("live.resume") == "done");
    app.clock.settle();
    CHECK(app.servers.of("a").client() != nullptr);
    CHECK(app.call("members.choose", App::member("a")) == (app.get("members")["members"].items().front()["hasPin"].boolean() ? "pin_needed" : "done"));
}

TEST_CASE("a send leads nobody round the choice of a member once nobody uses the television")
{
    App app;
    app.setPin("a", "1234");
    REQUIRE(app.call("members.unlock", App::entered("a", "1234")) == "done");
    REQUIRE(app.call("video.open", App::film()) == "done");
    REQUIRE(app.plays("Heat"));
    const Json nothing = Json::object({{"question", Json()}, {"failure", Json()}, {"playerOnly", false}, {"pin", Json()}});
    const auto fails = [&app] {
        app.send("b", Json::object({{"kind", "podcast"}, {"publicId", "podcast-1"}}));
        REQUIRE(app.call("members.acceptSend") == "done");
        REQUIRE(app.get("members.send")["failure"]["interrupted"]["member"] == Json("a"));
    };
    const auto standBy = [&app] {
        REQUIRE(app.call("live.pause", Json::object({{"standby", true}})) == "done");
        REQUIRE(app.call("live.resume") == "done");
    };
    SUBCASE("because it is switched off while the send offers what it interrupted")
    {
        fails();
        standBy();
    }
    SUBCASE("because it is switched off while the accepted send hands it over")
    {
        app.send("b");
        // The member before is released with an answer of the server, which does not come any more.
        app.servers.of("a").reportDelay = 1h;
        REQUIRE(app.call("members.acceptSend") == "done");
        REQUIRE(app.activeMember() == "a");
        app.servers.of("a").reportDelay = 0s;
        standBy();
    }
    SUBCASE("because the member who sent leaves")
    {
        fails();
        REQUIRE(app.call("members.leave") == "done");
    }
    app.clock.advance(1min);
    CHECK(app.activeMember().empty());
    CHECK(app.get("members.send") == nothing);
    CHECK(app.call("members.resumeInterrupted") == "not_possible");
    CHECK(app.activeMember().empty());
    CHECK(app.player.items.empty());
    CHECK(app.call("members.choose", App::member("a")) == "pin_needed");
}

TEST_CASE("a television that is switched on again waits for no answer before it asks who uses it")
{
    App app;
    REQUIRE(app.call("members.choose", App::member("a")) == "done");
    // The end of this member's registration is answered late.
    app.servers.of("c").reportDelay = 10s;
    int answers = 0;
    app.calls.push_back(app.names.call("live.pause", {.parameters = Json::object({{"standby", true}})}, [&answers](const NamedOutcome &) { ++answers; }));
    REQUIRE(app.call("live.resume") == "done");
    CHECK(app.activeMember().empty());
    CHECK(app.call("library.albums") == "no_active_member");
    CHECK(answers == 0);

    REQUIRE(app.call("members.choose", App::member("b")) == "done");
    app.clock.advance(1min);
    CHECK(answers == 1);
    CHECK(app.activeMember() == "b");
}

TEST_CASE("the next film is asked for with what another screen or receiver takes")
{
    App app;
    REQUIRE(app.call("members.choose", App::member("a")) == "done");
    REQUIRE(app.call("video.open", App::film()) == "done");
    REQUIRE(app.plays("Heat"));
    CHECK(app.media["a"].deliveries.back()["supportsHdr"] == Json(false));
    const Json video = Json::object({{"videoCodecs", Json::array({"hevc"})}, {"passthroughAudioCodecs", Json::array({"truehd"})}, {"supportsHdr", true}});
    REQUIRE(app.call("device.changed", Json::object({{"video", video}})) == "done");
    CHECK(app.media["a"].deliveries.size() == 1);

    REQUIRE(app.call("video.open", App::film()) == "done");
    REQUIRE(app.media["a"].deliveries.size() == 2);
    const Json &asked = app.media["a"].deliveries.back();
    CHECK(asked["supportsHdr"] == Json(true));
    CHECK(asked["videoCodecs"] == video["videoCodecs"]);
    CHECK(asked["passthroughAudioCodecs"] == video["passthroughAudioCodecs"]);
}

TEST_CASE("a member who came by a send keeps their pages when they choose a PIN")
{
    App app;
    app.send("a", kSong);
    REQUIRE(app.clock.advanceUntil([&] { return app.playsFor("a"); }));
    REQUIRE(app.activeMember() == "a");
    REQUIRE(app.call("members.setPin", Json::object({{"current", ""}, {"pin", "1234"}})) == "done");
    CHECK(app.get("members.send")["playerOnly"] == Json(false));
    CHECK(app.call("members.leavePlayer") == "done");
    CHECK(app.get("members.send")["pin"].isNull());

    // The next send is let in without it.
    REQUIRE(app.call("members.leave") == "done");
    app.send("a", kSong);
    REQUIRE(app.clock.advanceUntil([&] { return app.playsFor("a"); }));
    CHECK(app.get("members.send")["playerOnly"] == Json(true));
}

TEST_CASE("a television that nobody sees refuses every send as busy")
{
    App app;
    REQUIRE(app.call("members.choose", App::member("a")) == "done");
    REQUIRE(app.call("queue.start", App::album()) == "done");
    REQUIRE(app.plays("The song-1"));
    const auto refused = [&app](const std::string &id) {
        const auto answers = app.servers.of(id).said("session.ack");
        return answers.empty() ? std::string() : answers.back()["rejectionReason"].string();
    };
    SUBCASE("before one comes") { REQUIRE(app.call("live.picture", Json::object({{"shown", false}})) == "done"); }
    SUBCASE("also one that waits for an answer")
    {
        app.send("c");
        REQUIRE_FALSE(app.get("members.send")["question"].isNull());
        REQUIRE(app.call("live.picture", Json::object({{"shown", false}})) == "done");
        CHECK(refused("c") == "destination_busy");
        CHECK(app.get("members.send")["question"].isNull());
    }
    for (const char *id : {"a", "b"}) {
        CAPTURE(id);
        for (const Json &what : {kSong, kMovie}) {
            app.send(id, what);
            CHECK(refused(id) == "destination_busy");
            CHECK(app.servers.of(id).transfer.empty());
        }
    }
    CHECK(app.get("members.send")["question"].isNull());
    CHECK(app.activeMember() == "a");
    CHECK(app.plays("The song-1"));

    // Waking does not bring the picture back by itself.
    REQUIRE(app.call("live.pause") == "done");
    REQUIRE(app.call("live.resume") == "done");
    app.clock.settle();
    app.send("a");
    CHECK(refused("a") == "destination_busy");
    CHECK_FALSE(app.playsFor("a"));
    REQUIRE(app.call("live.picture", Json::object({{"shown", true}})) == "done");
    app.send("a");
    CHECK(app.clock.advanceUntil([&] { return app.playsFor("a"); }));
}

TEST_CASE("an app without a player is no destination and has no names for one")
{
    App app(false);
    REQUIRE(app.call("members.choose", App::member("a")) == "done");
    for (const char *name : {"playback", "playback.position", "queue", "video", "members.send", "together", "playback.play", "queue.start",
                             "video.open", "video.close", "live.picture", "device.changed", "members.acceptSend", "members.leavePlayer", "together.start"}) {
        CHECK_MESSAGE(app.call(name, App::film()) == "unknown_name", name);
    }
    CHECK(app.servers.of("a").client() == nullptr);
    CHECK(app.servers.of("b").bodies("/api/ws/tickets").empty());
    CHECK(app.call("live.pause") == "done");
    CHECK(app.call("live.resume") == "done");
}

TEST_CASE("a television has no names for the playback and the parties of one person")
{
    App app;
    REQUIRE(app.call("members.choose", App::member("a")) == "done");
    for (const char *name : {"playback.devices", "playback.moveTo", "playback.startOn", "playback.checkDevice", "playback.playHere", "playback.playHereAnyway",
                             "playback.retryRecovery", "party.playback", "party.messages", "party.playHere", "party.resolveStart"}) {
        CHECK_MESSAGE(app.call(name) == "unknown_name", name);
    }
}
