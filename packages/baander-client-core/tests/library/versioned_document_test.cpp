#include "baander/client/library/versioned_document.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

Json entry(const Json &payload, int version)
{
    return Json::object({{"data", Json::object({{"payload", payload}, {"version", version}})}});
}

Json tab(const char *name) { return Json::object({{"activeTab", name}}); }

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        goLive();
        clock.settle();
        document.setShown(true);
        first = http.count();
    }

    void loaded(const Json &payload, int version)
    {
        document.load();
        clock.settle();
        http.last().answer(200, entry(payload, version));
    }
    void conflict(int version)
    {
        http.last().answer(409, Json::object({{"error", Json::object({
            {"message", "The preferences changed."}, {"details", Json::object({{"currentVersion", version}})},
        })}}));
    }
    /** How many requests there were, and the last one's method, payload and version. */
    std::string asked()
    {
        clock.settle();
        const Json body = http.last().json();
        const std::string sent = body.isObject() && !body.empty() ? ' ' + body["payload"]["activeTab"].string() + ' ' + body["version"].dump() : "";
        return std::to_string(http.count() - first) + ' ' + http.last().request.method + sent;
    }
    std::string shown() const { return document.state().payload["activeTab"].string(); }

    VersionedDocument document{clock.loop, api, live, "/api/user/layout-preferences/", {"notifications"}};
    std::size_t first = 0;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "quick changes are saved one after the other, and the last one wins")
{
    loaded(tab("queue"), 3);
    CHECK(shown() == "queue");
    document.save(tab("lyrics"));
    CHECK(asked() == "2 PUT lyrics 3");
    document.save(tab("details"));
    document.save(tab("info"));
    CHECK(asked() == "2 PUT lyrics 3");
    CHECK(shown() == "info");
    http.last().answer(200, entry(tab("lyrics"), 4));
    CHECK(asked() == "3 PUT info 4");
    CHECK(shown() == "info");
    http.last().answer(200, entry(tab("info"), 5));
    CHECK(asked() == "3 PUT info 4");
    CHECK_FALSE(document.state().saving);
    CHECK(document.state().version == 5);
}

TEST_CASE_FIXTURE(Fixture, "a save over a version that another client replaced asks for a side")
{
    loaded(tab("queue"), 3);
    document.save(tab("lyrics"));
    clock.settle();
    conflict(8);
    CHECK(document.state().conflict == 8);
    CHECK(shown() == "lyrics");
    document.save(tab("info"));
    CHECK(asked() == "2 PUT lyrics 3");

    SUBCASE("which may be the person's")
    {
        document.keep();
        CHECK_FALSE(document.state().conflict);
        CHECK(asked() == "3 PUT info 8");
        http.last().answer(200, entry(tab("info"), 9));
        CHECK(document.state().version == 9);
    }
    SUBCASE("or the server's")
    {
        document.adopt();
        CHECK(shown() == "queue");
        CHECK(asked() == "3 GET");
        http.last().answer(200, entry(tab("details"), 8));
        CHECK(shown() == "details");
        document.keep();
        CHECK(asked() == "3 GET");
    }
}

TEST_CASE_FIXTURE(Fixture, "a change before the first answer waits for the version")
{
    document.save(tab("lyrics"));
    CHECK(asked() == "1 GET");
    CHECK(shown() == "lyrics");
    SUBCASE("and is saved over it")
    {
        http.last().answer(200, entry(tab("queue"), 6));
        CHECK(asked() == "2 PUT lyrics 6");
        CHECK(shown() == "lyrics");
    }
    SUBCASE("also when nothing was saved before")
    {
        http.last().answer(200, Json::object({{"data", Json()}}));
        CHECK(asked() == "2 PUT lyrics 0");
    }
    SUBCASE("and is lost without one")
    {
        http.last().answer(422, Json::object({{"error", Json::object({{"message", "No."}})}}));
        CHECK(asked() == "1 GET");
        CHECK(document.state().payload.isNull());
        REQUIRE(document.state().failure);
        CHECK(document.state().failure->message == "No.");
    }
}

TEST_CASE_FIXTURE(Fixture, "a refused save shows the server's payload again")
{
    loaded(tab("queue"), 3);
    document.save(tab("unknown"));
    clock.settle();
    http.last().answer(422, Json::object({{"error", Json::object({{"message", "This tab does not exist."}})}}));
    CHECK(shown() == "queue");
    REQUIRE(document.state().failure);
    CHECK(document.state().failure->message == "This tab does not exist.");
    document.save(tab("info"));
    CHECK_FALSE(document.state().failure);
    CHECK(asked() == "3 PUT info 3");
}

TEST_CASE_FIXTURE(Fixture, "another client's change is read, but not over a change of this one")
{
    loaded(tab("queue"), 3);
    change("notifications");
    pass(1s);
    CHECK(asked() == "2 GET");
    SUBCASE("which cancels a read on its way")
    {
        document.save(tab("lyrics"));
        CHECK(http.at(http.count() - 2).cancelled);
        CHECK(asked() == "3 PUT lyrics 3");
        http.last().answer(200, entry(tab("lyrics"), 4));
        pass(1s);
        CHECK(asked() == "4 GET");
    }
    SUBCASE("and a failed one leaves everything as it is")
    {
        http.last().fail(HttpError::Unreachable);
        CHECK(shown() == "queue");
        CHECK_FALSE(document.state().failure);
        pass(2s);
        CHECK(asked() == "3 GET");
    }
}

TEST_CASE_FIXTURE(Fixture, "another account begins with nothing")
{
    loaded(tab("queue"), 3);
    document.save(tab("lyrics"));
    clock.settle();
    live.stop();
    document.reset();
    CHECK(http.last().cancelled);
    CHECK_FALSE(document.state().loaded);
    CHECK(document.state().payload.isNull());
    clock.advance(1min);
    CHECK(asked().starts_with("2 "));
    goLive();
    clock.advance(1s);
    CHECK(http.last().target().ends_with("/api/user/layout-preferences/"));
}

TEST_CASE_FIXTURE(Fixture, "a read that a person asked for says that it failed, and one after a change does not")
{
    loaded(tab("queue"), 3);
    document.load();
    clock.settle();
    http.last().answer(500);
    REQUIRE(document.state().failure);
    CHECK(document.state().failure->message == "Could not load these settings. Try again.");
    CHECK(shown() == "queue");

    document.load();
    clock.settle();
    http.last().answer(200, entry(tab("queue"), 3));
    CHECK_FALSE(document.state().failure);
    change("notifications");
    pass(1s);
    CHECK(http.last().isOpen());
    http.last().answer(500);
    CHECK_FALSE(document.state().failure);

    document.save(tab("lyrics"));
    clock.settle();
    http.last().answer(500);
    CHECK(document.state().failure->message == "Could not save these settings. Try again.");
}
