#include "baander/client/live/live_updates.h"

#include "support/live_fixture.h"
#include "support/print.h"
#include "support/repository.h"

#include <doctest/doctest.h>

#include <memory>
#include <optional>
#include <string>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

using Names = std::vector<std::string>;

struct Fixture : test::LiveFixture
{
    Fixture()
    {
        listener.connect(live->changed, [this](const Names &families) { changes.push_back(families); });
        listener.connect(live->stateChanged, [this] { statuses.emplace_back(nameOf(live->state().status)); });
        listener.connect(live->stopped, [this] { ++stops; });
    }

    Json authority() const
    {
        Json names = Json::array();
        for (const std::string &family : families) names.append(family);
        return Json::object({
            {"version", 1},
            {"families", std::move(names)},
            {"authorizationFingerprint", fingerprint},
            {"health", Json::object({{"state", healthy ? "current" : "degraded"}, {"oldestPendingAgeMs", 0}})},
        });
    }

    /** Sends a live message of the present subscription. */
    void tell(const std::string &type, Names named = {}, int generation = 1)
    {
        const Names all = std::exchange(families, std::move(named));
        Json message = authority();
        families = all;
        message.set("type", type);
        message.set("subscriptionId", subscription);
        message.set("authorizationGeneration", std::to_string(generation));
        webSocket.last().receive(message);
    }

    void answerRecovery() { http.last().answer(200, authority()); }
    int recoveries() { return asked("/api/live/recovery"); }

    /** Starts, subscribes and forgets the announcement that a new subscription makes. */
    void becomeCurrent()
    {
        live->start();
        giveTicket().open();
        tell("live.ready", families);
        REQUIRE(status() == "current");
        changes.clear();
        statuses.clear();
    }

    std::string status() const { return std::string(nameOf(live->state().status)); }

    LiveSocket socket{clock.loop, api, webSocket};
    std::unique_ptr<LiveUpdates> live = std::make_unique<LiveUpdates>(clock.loop, api, socket);
    Names families{"playlists", "notifications"};
    std::string fingerprint = "bbbbbbbbbbbbbbbb";
    std::string subscription = std::string(32, 'a');
    bool healthy = true;
    std::vector<Names> changes;
    Names statuses;
    int stops = 0;
    Scope listener;
};

const Json kSubscribe = Json::object({{"type", "live.subscribe"}, {"version", 1}});

} // namespace

TEST_CASE_FIXTURE(Fixture, "Starting subscribes and stopping closes the connection")
{
    CHECK(live->state() == LiveState{});
    live->start();
    live->start();
    CHECK(status() == "connecting");
    auto &connection = giveTicket();
    connection.open();
    CHECK(connection.sent == std::vector{kSubscribe});
    CHECK(live->state().connected);
    CHECK_FALSE(live->state().ready);
    CHECK(changes.empty());

    tell("live.ready", families);
    CHECK(live->state() == LiveState{.status = LiveStatus::Current, .connected = true, .ready = true, .families = families});
    // A screen that read before the subscription existed may have missed a change.
    CHECK(changes == std::vector<Names>{{"playlists", "notifications", "admin-alerts"}});
    CHECK(statuses == Names{"connecting", "connecting", "current"});

    live->stop();
    live->stop();
    CHECK(connection.gone);
    CHECK(live->state() == LiveState{});
    CHECK(stops == 1);
    tell("live.changed", {"playlists"});
    clock.advance(120s);
    CHECK(changes.size() == 1);
    CHECK(http.count() == 1);
}

TEST_CASE_FIXTURE(Fixture, "A connection that is open already is subscribed to at once")
{
    socket.start();
    giveTicket().open();
    CHECK(webSocket.last().sent.empty());
    live->start();
    REQUIRE(webSocket.last().sent.size() == 1);
    CHECK(webSocket.last().sent.front() == Json::object({{"type", "live.subscribe"}, {"version", 1}}));
    tell("live.ready", families);
    CHECK(status() == "current");
}

TEST_CASE_FIXTURE(Fixture, "Another account gets a session of its own")
{
    becomeCurrent();
    live->stop();
    live->start();
    CHECK(status() == "connecting");
    CHECK(live->state().families.empty());
    subscription = std::string(32, 'c');
    families = {"radio"};
    fingerprint = "cccccccccccccccc";
    giveTicket().open();
    tell("live.ready", families);
    CHECK(status() == "current");
    // Nothing of the account before it is named.
    CHECK(changes == std::vector<Names>{{"radio"}});
}

TEST_CASE_FIXTURE(Fixture, "A change names its families and their dependents")
{
    becomeCurrent();
    tell("live.changed", {"playlists"});
    tell("live.changed", {"notifications"});
    tell("live.changed", {"catalog"});
    CHECK(changes == std::vector<Names>{
        {"playlists"},
        {"notifications", "admin-alerts"},
        {"catalog", "activity", "marks", "playlists", "libraries", "lyrics", "recommendations"},
    });

    changes.clear();
    tell("live.health");
    tell("live.changed", {"playlists"}, 7);
    tell("live.ready", families);
    subscription = std::string(32, 'f');
    tell("live.changed", {"playlists"});
    webSocket.last().receive(Json::object({{"type", "disc_menu.session"}}));
    CHECK(changes.empty());
    CHECK(statuses.empty());
}

TEST_CASE_FIXTURE(Fixture, "A malformed message is ignored and the connection stays")
{
    const auto fixture = test::repositoryFixture("LiveUpdates/protocol.json");
    if (!fixture) return;
    becomeCurrent();
    for (const Json &message : (*fixture)["invalid"].items()) webSocket.last().receive(message);
    CHECK(changes.empty());
    CHECK(statuses.empty());
    CHECK_FALSE(webSocket.last().gone);
    tell("live.changed", {"playlists"});
    CHECK(changes.size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "A change of rights is read before anything is announced")
{
    families = {"playlists", "admin-jobs"};
    becomeCurrent();
    families = {"playlists"};
    fingerprint = "cccccccccccccccc";
    tell("live.reset", {"playlists", "admin-jobs"}, 1);
    CHECK(recoveries() == 0);
    tell("live.reset", {"playlists", "admin-jobs"}, 2);
    CHECK(recoveries() == 1);
    CHECK(http.last().header("Authorization") == "DPoP access");
    CHECK_FALSE(live->state().ready);
    CHECK(status() == "connecting");
    http.last().answer(503);
    CHECK(status() == "degraded");
    // A change that arrives meanwhile waits for the recovery as well.
    tell("live.changed", {"notifications"}, 2);
    clock.advance(2s);
    CHECK(recoveries() == 2);
    CHECK(changes.empty());

    answerRecovery();
    CHECK(status() == "current");
    CHECK(live->state().families == Names{"playlists"});
    // A screen of a family the account has lost reads again too, and the server refuses it.
    CHECK(changes == std::vector<Names>{{"playlists", "notifications", "admin-jobs", "admin-alerts"}});
    CHECK(webSocket.count() == 1);
}

TEST_CASE_FIXTURE(Fixture, "A device that may not read its rights gets them with a new subscription")
{
    families = {"playlists", "catalog"};
    becomeCurrent();
    families = {"playlists"};
    fingerprint = "cccccccccccccccc";
    tell("live.reset", {"playlists", "catalog"}, 2);
    http.last().answer(403);
    CHECK(webSocket.last().gone);
    CHECK(status() == "degraded");
    CHECK(changes.empty());
    // One refusal tells it for good.
    CHECK(recoveries() == 1);
    CHECK(ticketsAsked() == 2);
    giveTicket().open();
    subscription = std::string(32, 'c');
    tell("live.ready", families);
    CHECK(status() == "current");
    CHECK(changes == std::vector<Names>{{"catalog", "activity", "marks", "playlists", "libraries", "lyrics", "recommendations"}});
    clock.advance(14s);
    CHECK(webSocket.count() == 2);

    tell("live.reset", {"catalog"}, 2);
    CHECK(webSocket.last().gone);
    clock.advance(5min);
    CHECK(recoveries() == 1);
    CHECK(status() == "degraded");
    giveTicket().open();
    tell("live.ready", families);
    CHECK(status() == "current");
}

TEST_CASE_FIXTURE(Fixture, "Other rights after a loss also name the families they took away")
{
    families = {"playlists", "admin-jobs"};
    becomeCurrent();
    webSocket.last().close();
    families = {"playlists"};
    fingerprint = "cccccccccccccccc";
    answerRecovery();
    CHECK(changes == std::vector<Names>{{"playlists", "admin-jobs"}});
}

TEST_CASE_FIXTURE(Fixture, "A lost connection recovers over HTTP and subscribes again")
{
    becomeCurrent();
    webSocket.last().close();
    CHECK(recoveries() == 1);
    answerRecovery();
    CHECK(live->state() == LiveState{.status = LiveStatus::Degraded, .connected = false, .ready = true, .families = families});
    CHECK(changes.size() == 1);

    // Refused tickets do not make screens read again.
    for (const seconds delay : {1s, 2s, 4s, 8s}) {
        clock.advance(delay);
        http.last().answer(503);
    }
    CHECK(ticketsAsked() == 5);
    CHECK(recoveries() == 1);
    CHECK(changes.size() == 1);

    socket.reconnectNow();
    subscription = std::string(32, 'c');
    giveTicket().open();
    CHECK_FALSE(live->state().ready);
    CHECK(webSocket.last().sent == std::vector{kSubscribe});
    tell("live.ready", families);
    CHECK(status() == "current");
    CHECK(changes.size() == 2);
}

TEST_CASE_FIXTURE(Fixture, "A subscription that answers first makes the recovery read needless")
{
    becomeCurrent();
    webSocket.last().close();
    auto &recovery = http.last();
    clock.advance(1s);
    giveTicket().open();
    tell("live.ready", families);
    CHECK(changes.size() == 1);
    CHECK(recovery.cancelled);
    clock.advance(4s);
    tell("live.health");
    CHECK(recoveries() == 1);
    CHECK(status() == "current");
}

TEST_CASE_FIXTURE(Fixture, "Without a first connection the authority is read over HTTP")
{
    live->start();
    http.last().answer(503);
    CHECK(status() == "degraded");
    CHECK(recoveries() == 1);
    // The next refused ticket finds that read still on its way.
    clock.advance(1s);
    http.last().answer(503);
    CHECK(recoveries() == 1);
    http.at(1).answer(200, authority());
    CHECK(live->state().ready);
    CHECK(changes.size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "A failed recovery read is repeated after a growing delay with a random part")
{
    // The ticket never comes, so only the regular read asks at first.
    live->start();
    clock.advance(30s);
    int read = 1;
    CHECK(recoveries() == read);
    CHECK(status() == "degraded");
    for (const seconds delay : {1s, 2s, 4s}) {
        http.last().answer(503);
        clock.advance(delay - 1ms);
        CHECK(recoveries() == read);
        clock.advance(delay);
        CHECK(recoveries() == ++read);
    }
    http.last().answer(200, Json::object({{"version", 1}}));
    CHECK_FALSE(live->state().ready);
    clock.advance(20s);
    answerRecovery();
    CHECK(live->state().ready);
    CHECK(changes.size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "A subscription without an answer gets a new connection after 10 seconds")
{
    live->start();
    giveTicket().open();
    clock.advance(10s - 1ms);
    CHECK_FALSE(webSocket.last().gone);
    clock.advance(1ms);
    CHECK(webSocket.last().gone);
    CHECK(status() == "degraded");
    CHECK(ticketsAsked() == 2);
    CHECK(recoveries() == 1);
}

TEST_CASE_FIXTURE(Fixture, "A silent subscription gets a new connection after 15 seconds")
{
    becomeCurrent();
    int losses = 0;
    listener.connect(socket.disconnected, [&losses] { ++losses; });
    for (int i = 0; i < 6; ++i) {
        clock.advance(14s);
        tell("live.health");
    }
    CHECK(ticketsAsked() == 1);
    clock.advance(15s);
    CHECK(losses == 1);
    CHECK(ticketsAsked() == 2);
    // What changed in the silence is asked for.
    CHECK(recoveries() == 1);
    CHECK(status() == "degraded");
}

TEST_CASE_FIXTURE(Fixture, "A publication that is behind keeps the connection and is read every 30 seconds")
{
    becomeCurrent();
    const auto speakFor = [this](int fives) {
        for (int i = 0; i < fives; ++i) {
            clock.advance(5s);
            tell("live.health");
        }
    };
    speakFor(12);
    CHECK(recoveries() == 0);

    healthy = false;
    tell("live.health");
    CHECK(status() == "degraded");
    CHECK(live->state().ready);
    CHECK(changes.empty());
    speakFor(6);
    CHECK(recoveries() == 1);
    answerRecovery();
    CHECK(status() == "degraded");
    CHECK(changes.size() == 1);
    speakFor(6);
    CHECK(recoveries() == 2);

    healthy = true;
    answerRecovery();
    CHECK(status() == "current");
    CHECK(changes.size() == 2);
    CHECK(webSocket.count() == 1);
}

TEST_CASE_FIXTURE(Fixture, "A device that may not read its rights keeps its connection while the publication is behind")
{
    becomeCurrent();
    healthy = false;
    tell("live.health");
    for (int minute = 0; minute < 3; ++minute) {
        for (int i = 0; i < 12; ++i) {
            clock.advance(5s);
            if (asked("/api/live/recovery") > 0 && http.last().target().ends_with("/recovery")) {
                http.last().answer(403);
                giveTicket().open();
                tell("live.ready", families);
            }
            tell("live.health");
        }
    }
    CHECK(status() == "degraded");
    // The first refusal tells that only a subscription has them.
    CHECK(recoveries() == 1);
    CHECK(webSocket.count() == 2);
    // Every 30 seconds the screens read what may have changed.
    CHECK(changes.size() == 6);
}

TEST_CASE_FIXTURE(Fixture, "A listener may stop or destroy the session")
{
    becomeCurrent();
    SUBCASE("stop when the state changes")
    {
        Scope other;
        webSocket.last().close();
        other.connect(live->stateChanged, [this] { live->stop(); });
        answerRecovery();
        CHECK(status() == "off");
        CHECK(changes.empty());
        CHECK(stops == 1);
    }
    SUBCASE("destroy when the state changes")
    {
        Scope other;
        webSocket.last().close();
        other.connect(live->stateChanged, [this] { live.reset(); });
        answerRecovery();
        CHECK(changes.empty());
        CHECK(stops == 0);
    }
    SUBCASE("destroy at a change")
    {
        Scope other;
        other.connect(live->changed, [this](const Names &) { live.reset(); });
        tell("live.changed", {"playlists"});
        CHECK(changes.size() == 1);
        tell("live.changed", {"playlists"});
        CHECK(changes.size() == 1);
    }
    SUBCASE("destroy when it stops")
    {
        Scope other;
        other.connect(live->stateChanged, [this] { live.reset(); });
        live->stop();
        CHECK(stops == 0);
        CHECK(webSocket.last().gone);
    }
}

TEST_CASE_FIXTURE(Fixture, "An answer to an ended session changes nothing")
{
    becomeCurrent();
    webSocket.last().close();
    auto &recovery = http.last();
    live->stop();
    live->start();
    recovery.answer(200, authority());
    CHECK_FALSE(live->state().ready);
    CHECK(changes.empty());
}
