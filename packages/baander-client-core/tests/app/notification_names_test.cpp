#include "baander/client/app/notification_names.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <memory>
#include <optional>
#include <stdexcept>
#include <string>
#include <utility>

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
    std::optional<NamedOutcome> outcome;
    Connection listed;
    Connection counted;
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
