#include "baander/client/app/notification_names.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <memory>
#include <optional>
#include <stdexcept>
#include <string>
#include <utility>
#include <vector>

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        addNotificationNames(names, clock.loop, api, live);
        goLive();
        clock.settle();
        listed = watch("notifications.list", list);
        counted = watch("notifications.unreadCount", count);
        open("GET", "/api/notifications/unread-count").answer(200, json(R"({"data": {"count": 2}})"));
        open("GET", "/api/notifications/?limit=50").answer(200, json(R"({"data": [{"publicId": "a"}, {"publicId": "b"}], "nextCursor": "older"})"));
    }

    Connection watch(const char *name, Json &into)
    {
        return names.watch(name, {.parameters = Json::object(), .commands = commands}, [&into](NamedOutcome outcome) { into = outcome->value; });
    }
    void call(const char *name, const char *parameters)
    {
        outcome.reset();
        calling = names.call(name, {.parameters = json(parameters)}, [this](NamedOutcome told) { outcome = std::move(told); });
    }
    test::FakeHttp::Exchange &open(std::string_view method, std::string_view path)
    {
        for (std::size_t index = http.count(); index-- > 0;) {
            auto &exchange = http.at(index);
            if (exchange.isOpen() && exchange.request.method == method && exchange.target().ends_with(path)) return exchange;
        }
        throw std::runtime_error("nothing asks for " + std::string(path));
    }
    /** Begins the watch of what comes, with an answer to its first read. */
    void awaitArrivals(const char *rows, bool whole = true)
    {
        // Only one watch asks for the list.
        listed.disconnect();
        arrivals = names.watch("notifications.arrived", {.commands = commands}, [this](NamedOutcome outcome) { messages.push_back(outcome->value); });
        answerList(rows, whole);
    }
    void answerList(const std::string &rows, bool whole = true)
    {
        const std::string next = whole ? "null" : R"("older")";
        open("GET", "/api/notifications/?limit=50").answer(200, json((R"({"nextCursor": )" + next + R"(, "data": )" + rows + "}").c_str()));
    }
    /** The server tells of a change, and the list is read again. */
    void changeList(const std::string &rows)
    {
        change("notifications");
        pass(std::chrono::seconds(1));
        answerList(rows);
    }
    std::string shown() const
    {
        std::string text;
        for (const Json &row : list["rows"].items()) text += row["publicId"].string() + (row["isRead"].boolean() ? "+" : "-");
        return text;
    }

    Registry names;
    std::shared_ptr<Signal<WatchCommand>> commands = std::make_shared<Signal<WatchCommand>>();
    Json list;
    Json count;
    std::vector<Json> messages;
    std::optional<NamedOutcome> outcome;
    Connection listed;
    Connection counted;
    Connection arrivals;
    Connection calling;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "older notifications follow, each once")
{
    CHECK(shown() == "a-b-");
    CHECK(count["value"]["count"] == Json(2));
    CHECK(list["complete"] == Json(false));
    (*commands)(WatchCommand::More);
    open("GET", "/api/notifications/?cursor=older&limit=50").answer(200, json(R"({"data": [{"publicId": "b"}, {"publicId": "c"}], "nextCursor": null})"));
    CHECK(shown() == "a-b-c-");
    CHECK(list["complete"] == Json(true));
}

TEST_CASE_FIXTURE(Fixture, "a notification says what it leads to")
{
    change("notifications");
    pass(std::chrono::seconds(1));
    answerList(R"([{"publicId": "a", "party": null, "podcast": {"show": "talk", "episode": "pier"}},
                   {"publicId": "b", "party": null, "podcast": {"show": "talk", "episode": null}},
                   {"publicId": "c", "party": "evening", "podcast": null},
                   {"publicId": "d", "party": null, "podcast": null}])");
    const auto leadsTo = [this](std::size_t index) { return list["rows"].at(index)["openKind"].string() + ' ' + list["rows"].at(index)["openId"].string(); };
    CHECK(leadsTo(0) == "podcastEpisode pier");
    CHECK(leadsTo(1) == "podcastShow talk");
    CHECK(leadsTo(2) == "party evening");
    CHECK(leadsTo(3) == " ");
}

TEST_CASE_FIXTURE(Fixture, "a notification is read at once, and the number follows")
{
    call("notifications.markRead", R"({"publicId": "a"})");
    CHECK(shown() == "a-b-");
    open("PATCH", "/api/notifications/a/read").answer(200, json(R"({"data": {}})"));
    CHECK(outcome->has_value());
    CHECK(shown() == "a+b-");
    open("GET", "/api/notifications/unread-count").answer(200, json(R"({"data": {"count": 1}})"));
    CHECK(count["value"]["count"] == Json(1));
    open("GET", "/api/notifications/?limit=50").answer(200, json(R"({"data": [{"publicId": "a", "isRead": true}, {"publicId": "b"}]})"));
    CHECK(shown() == "a+b-");

    call("notifications.markAllRead", "{}");
    open("PATCH", "/api/notifications/read-all").answer(200, json(R"({"marked": true})"));
    CHECK(shown() == "a+b+");
}

TEST_CASE_FIXTURE(Fixture, "a deleted notification leaves the list")
{
    call("notifications.delete", R"({"publicId": "a"})");
    open("DELETE", "/api/notifications/a").answer(204);
    open("GET", "/api/notifications/?limit=50").answer(200, json(R"({"data": [{"publicId": "b"}]})"));
    CHECK(shown() == "b-");
}

TEST_CASE_FIXTURE(Fixture, "why a notification stays as it is")
{
    const auto refused = [this](const char *name, const char *method, const char *path) {
        call(name, R"({"publicId": "a"})");
        open(method, path).answer(500);
        CHECK(shown() == "a-b-");
        return outcome->error().message;
    };
    CHECK(refused("notifications.markRead", "PATCH", "/api/notifications/a/read") == "Could not mark notification as read. Try again.");
    CHECK(refused("notifications.markAllRead", "PATCH", "/api/notifications/read-all") == "Could not mark notifications as read. Try again.");
    CHECK(refused("notifications.delete", "DELETE", "/api/notifications/a") == "Could not delete the notification.");
}

TEST_CASE_FIXTURE(Fixture, "what comes is told of, and not what was there")
{
    const std::string old = R"({"publicId": "a", "title": "Old", "createdAt": "2026-12-26T10:00:00+00:00"})";
    awaitArrivals(("[" + old + "]").c_str());
    CHECK(messages.empty());

    const std::string invited = R"({"publicId": "b", "title": "Party", "body": "Ann invites you.", "createdAt": "2026-12-26T11:00:00+00:00"})";
    changeList("[" + invited + ", " + old + "]");
    REQUIRE(messages.size() == 1);
    CHECK(messages.back() == json(R"({"count": 1, "title": "Party", "text": "Ann invites you."})"));

    changeList("[" + invited + ", " + old + "]");
    CHECK(messages.size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "what comes together is one message")
{
    awaitArrivals("[]");
    changeList(R"([{"publicId": "b", "title": "Scan finished", "createdAt": "2026-12-26T11:00:00+00:00"},
                   {"publicId": "a", "title": "New sign-in", "createdAt": "2026-12-26T11:00:00+00:00"}])");
    REQUIRE(messages.size() == 1);
    CHECK(messages.back() == json(R"({"count": 2, "title": "2 new notifications", "text": "Scan finished\nNew sign-in"})"));
}

TEST_CASE_FIXTURE(Fixture, "one that another device has read, or that a deletion brings into the list, has not come")
{
    awaitArrivals(R"([{"publicId": "b", "createdAt": "2026-12-26T10:00:00+00:00"}])", false);
    changeList(R"([{"publicId": "c", "isRead": true, "createdAt": "2026-12-26T11:00:00+00:00"}, {"publicId": "a", "createdAt": "2026-12-26T09:00:00+00:00"}])");
    CHECK(messages.empty());
}

TEST_CASE_FIXTURE(Fixture, "one that comes late is told of although a newer one is there")
{
    awaitArrivals(R"([{"publicId": "c", "createdAt": "2026-12-26T11:00:00+00:00"}])");
    changeList(R"([{"publicId": "c", "createdAt": "2026-12-26T11:00:00+00:00"}, {"publicId": "b", "title": "Party", "createdAt": "2026-12-26T10:59:58+00:00"}])");
    REQUIRE(messages.size() == 1);
    CHECK(messages[0]["title"] == Json("Party"));
}

TEST_CASE_FIXTURE(Fixture, "what comes is told of while its screen is hidden, and after a failed read")
{
    awaitArrivals("[]");
    (*commands)(WatchCommand::Hide);
    change("notifications");
    pass(std::chrono::seconds(1));
    open("GET", "/api/notifications/?limit=50").answer(500);
    CHECK(messages.empty());
    pass(std::chrono::seconds(2));
    answerList(R"([{"publicId": "a", "title": "New sign-in", "body": "", "createdAt": "2026-12-26T11:00:00+00:00"}])");
    REQUIRE(messages.size() == 1);
    CHECK(messages.back()["title"] == Json("New sign-in"));
}

namespace {

struct KindsFixture : Fixture
{
    KindsFixture()
    {
        watching = watch("notifications.kinds", kinds);
        answerKinds();
    }

    /** What the server answers, from the latest stored choices. */
    void answerKinds() { open("GET", kPath).answer(200, Json::object({{"data", choices}})); }
    static Json choice(const char *kind, const char *channel, bool isOn, bool isOffered = true)
    {
        return Json::object({{"category", kind}, {"channel", channel}, {"enabled", isOn}, {"updatedAt", nullptr}, {"isOffered", isOffered}});
    }
    void set(const char *kind, const char *channel, bool isOn)
    {
        const Json given = Json::object({{"kind", kind}, {"channel", channel}, {"isOn", isOn}});
        settings.push_back(names.call("notifications.setKind", {.parameters = given}, [this](NamedOutcome told) { outcomes.push_back(std::move(told)); }));
    }
    test::FakeHttp::Exchange &sent() { return open("PUT", kPath); }
    /** "podcasts: in_app+ push-" and so on. */
    std::string shownKinds() const
    {
        std::string text;
        for (const Json &row : kinds["rows"].items()) {
            text += (text.empty() ? "" : ", ") + row["kind"].string() + ":";
            for (const Json &channel : row["channels"].items()) text += " " + channel["channel"].string() + (channel["isOn"].boolean() ? "+" : "-");
        }
        return text;
    }

    static constexpr const char *kPath = "/api/notifications/preferences/";
    /** In the order of the server, which is another one than that of the page. */
    Json choices = Json::array({
        choice("security", "in_app", true, false), choice("security", "email", true), choice("security", "push", false),
        choice("background_jobs", "in_app", true), choice("background_jobs", "webhook", false, false),
        choice("media_changes", "in_app", true, false), choice("admin_operations", "email", false),
        choice("podcasts", "in_app", true), choice("podcasts", "email", false), choice("podcasts", "push", true), choice("podcasts", "webhook", false, false),
        choice("party", "push", false, false),
    });
    Json kinds;
    std::vector<NamedOutcome> outcomes;
    std::vector<Connection> settings;
    Connection watching;
};

constexpr const char *kAsStored = "podcasts: in_app+ push+ email-, background_jobs: in_app+, security: push- email+";

} // namespace

TEST_CASE_FIXTURE(KindsFixture, "each kind of notification has the channels that do something")
{
    CHECK(shownKinds() == kAsStored);
    CHECK(kinds["rows"].at(0) == json(R"({"kind": "podcasts", "title": "New episodes",
        "about": "Of the podcasts where you turned on “Tell me about new episodes”.", "channels": [
            {"channel": "in_app", "label": "In the app", "isOn": true},
            {"channel": "push", "label": "Push", "isOn": true},
            {"channel": "email", "label": "Email", "isOn": false}]})"));
    CHECK(kinds["rows"].at(1)["title"] == Json("Library scans"));
    CHECK(kinds["rows"].at(2)["title"] == Json("Security"));
    CHECK(kinds["value"]["pushNote"] == Json("Push notifications come to the browsers in which you turned them on."));
}

TEST_CASE_FIXTURE(KindsFixture, "where push is not offered nothing is said of it, and a change on another device shows")
{
    choices = Json::array({choice("podcasts", "in_app", false), choice("podcasts", "push", true, false), choice("party", "in_app", true)});
    change("notifications");
    pass(std::chrono::seconds(1));
    answerKinds();
    CHECK(shownKinds() == "podcasts: in_app-, party: in_app+");
    CHECK(kinds["rows"].at(1)["title"] == Json("Invitations"));
    CHECK(kinds["value"]["pushNote"] == Json(""));
}

TEST_CASE_FIXTURE(KindsFixture, "a choice shows at once and stays when the server has it")
{
    set("podcasts", "push", false);
    const std::string chosen = "podcasts: in_app+ push- email-, background_jobs: in_app+, security: push- email+";
    CHECK(shownKinds() == chosen);
    clock.settle();
    CHECK(sent().json() == json(R"({"preferences": [{"category": "podcasts", "channel": "push", "enabled": false}]})"));
    CHECK(outcomes.empty());
    sent().answer(200, json(R"({"data": {"updated": true}})"));
    REQUIRE(outcomes.size() == 1);
    CHECK(outcomes[0].has_value());
    CHECK(shownKinds() == chosen);
}

TEST_CASE_FIXTURE(KindsFixture, "a refused choice goes back, also without a connection")
{
    set("podcasts", "push", false);
    clock.settle();
    sent().answer(500);
    CHECK(outcomes.at(0).error().message == "Could not change this choice. Try again.");
    CHECK(shownKinds() == kAsStored);

    set("security", "push", true);
    clock.settle();
    CHECK(shownKinds().ends_with("security: push+ email+"));
    sent().fail(HttpError::Unreachable);
    REQUIRE(outcomes.size() == 2);
    CHECK_FALSE(outcomes[1].has_value());
    CHECK(shownKinds() == kAsStored);
}

TEST_CASE_FIXTURE(KindsFixture, "two quick changes of a switch end in the last one")
{
    set("podcasts", "push", false);
    set("podcasts", "push", true);
    clock.settle();
    CHECK(shownKinds() == kAsStored);
    CHECK(sent().json()["preferences"].at(0)["enabled"] == Json(false));
    const std::size_t asked = http.count();
    sent().answer(200);
    clock.settle();
    // The second waits for the first, so the server cannot take them in another order.
    REQUIRE(http.count() == asked + 1);
    CHECK(shownKinds() == kAsStored);
    CHECK(sent().json()["preferences"].at(0)["enabled"] == Json(true));
    sent().answer(200);
    CHECK(outcomes.size() == 2);
    CHECK(shownKinds() == kAsStored);
}

TEST_CASE_FIXTURE(KindsFixture, "of two quick changes the one that the server took stays")
{
    const std::string off = "podcasts: in_app+ push- email-, background_jobs: in_app+, security: push- email+";
    SUBCASE("the first")
    {
        set("podcasts", "push", false);
        set("podcasts", "push", true);
        clock.settle();
        sent().answer(200);
        clock.settle();
        sent().answer(500);
        CHECK(shownKinds() == off);
    }
    SUBCASE("the second")
    {
        set("podcasts", "push", true);
        set("podcasts", "push", false);
        clock.settle();
        sent().answer(500);
        CHECK(shownKinds() == off);
        clock.settle();
        sent().answer(200);
        CHECK(shownKinds() == off);
    }
}

TEST_CASE_FIXTURE(KindsFixture, "a saved choice stays while another one is on its way, and a page that opens then has both")
{
    set("podcasts", "email", true);
    set("background_jobs", "in_app", false);
    const std::string both = "podcasts: in_app+ push+ email+, background_jobs: in_app-, security: push- email+";
    clock.settle();
    sent().answer(200);
    CHECK(shownKinds() == both);

    watching.disconnect();
    watching = watch("notifications.kinds", kinds);
    answerKinds();
    CHECK(shownKinds() == both);
    clock.settle();
    sent().answer(200);
    CHECK(shownKinds() == both);
}

TEST_CASE_FIXTURE(KindsFixture, "a refused choice goes back while another one is on its way")
{
    set("podcasts", "push", false);
    set("podcasts", "email", true);
    clock.settle();
    sent().answer(500);
    CHECK(shownKinds() == "podcasts: in_app+ push+ email+, background_jobs: in_app+, security: push- email+");
    clock.settle();
    sent().answer(200);
    CHECK(shownKinds() == "podcasts: in_app+ push+ email+, background_jobs: in_app+, security: push- email+");
}

TEST_CASE_FIXTURE(KindsFixture, "a choice without its kind is not sent, and kinds that cannot be read say so")
{
    const std::size_t asked = http.count();
    set("", "push", true);
    clock.settle();
    CHECK(outcomes.at(0).error().code == "missing_parameter");
    CHECK(http.count() == asked);

    watching.disconnect();
    watching = watch("notifications.kinds", kinds);
    open("GET", kPath).answer(500);
    CHECK(kinds["failure"]["message"] == Json("Could not load the kinds of notifications."));
    (*commands)(WatchCommand::Retry);
    answerKinds();
    CHECK(shownKinds() == kAsStored);
}
