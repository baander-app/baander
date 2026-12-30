#include "baander/client/library/resource.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

#include <algorithm>
#include <limits>
#include <memory>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

/** Rows whose ids are these letters. */
Json rows(std::string_view ids)
{
    Json list = Json::array();
    for (const char id : ids) list.append(Json::object({{"publicId", std::string(1, id)}}));
    return list;
}

Json page(std::string_view ids, int lastPage, int total)
{
    return Json::object({{"data", rows(ids)}, {"meta", Json::object({{"last_page", lastPage}, {"total", total}})}});
}

Json part(std::string_view ids, Json next)
{
    const bool follows = !next.isNull();
    return Json::object({{"data", Json::object({{"items", rows(ids)}, {"nextCursor", std::move(next)}, {"hasNextPage", follows}, {"newest", "a"}})}});
}

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        goLive();
        resource->setShown(true);
        listener.connect(resource->changed, [this] { ++changes; });
        first = http.count();
    }

    /** The path and the query of the last request, and how many there were. */
    std::string asked()
    {
        clock.settle();
        const std::string text = http.last().target();
        return std::to_string(http.count() - first) + ' ' + text.substr(std::string_view("https://music.baander.app").size());
    }
    void answer(const Json &body, int status = 200) { http.last().answer(status, body); }
    void refuse(int status, const char *message = "")
    {
        answer(Json::object({{"error", Json::object({{"message", message}})}}), status);
    }

    std::string shown() const
    {
        std::string ids;
        for (const Json &row : resource->state().rows) ids += row["publicId"].string();
        return ids;
    }
    const ResourceState &state() const { return resource->state(); }

    std::unique_ptr<Resource> resource = std::make_unique<Resource>(clock.loop, api, live);
    std::size_t first = 0;
    int changes = 0;
    Scope listener;
};

const ResourceRequest kSong{.path = "/api/songs/s", .families = {"playlists"}, .failure = "Could not load this song. Try again."};
const ResourceRequest kPages{.path = "/api/albums/", .parameters = Json::object({{"sort", "title"}, {"genre", nullptr}}), .parts = Parts::Page,
                             .size = 2, .families = {"playlists"}};
const ResourceRequest kParts{.path = "/api/monitor/jobs", .parts = Parts::Cursor, .size = 2, .rowsIn = "items", .families = {"playlists"}};

} // namespace

TEST_CASE_FIXTURE(Fixture, "one answer is shown and read again after a change")
{
    resource->open(kSong);
    CHECK(state().loading);
    CHECK(asked() == "1 /api/songs/s");
    answer(Json::object({{"data", Json::object({{"title", "One"}})}}));
    CHECK_FALSE(state().loading);
    CHECK(state().value == Json::object({{"title", "One"}}));
    CHECK(changes == 2);

    change("playlists");
    pass(500ms);
    CHECK(asked() == "2 /api/songs/s");
    CHECK_FALSE(state().loading);
    answer(Json::object({{"data", Json::object({{"title", "One"}})}}));
    // The same answer changes nothing on the screen.
    CHECK(changes == 2);
}

TEST_CASE_FIXTURE(Fixture, "a person who asks again sees that it is read and why it failed")
{
    resource->open(kSong);
    answer(Json::object({{"title", "One"}}));

    resource->refresh();
    CHECK(state().refreshing);
    CHECK_FALSE(state().loading);
    refuse(422, "Not now.");
    CHECK_FALSE(state().refreshing);
    CHECK(state().outdated);
    CHECK(state().refreshFailure->message == "Not now.");
    CHECK(state().value["title"] == Json("One"));

    // A read after a change of the server is not the person's.
    change("playlists");
    pass(500ms);
    CHECK_FALSE(state().refreshing);
    CHECK(asked() == "3 /api/songs/s");
    answer(Json::object({{"title", "Two"}}));
    CHECK(state().value["title"] == Json("Two"));
    CHECK_FALSE(state().outdated);
    CHECK_FALSE(state().refreshFailure);
}

TEST_CASE_FIXTURE(Fixture, "only the newest read is answered")
{
    resource->open(kSong);
    auto &old = http.last();
    ResourceRequest other = kSong;
    other.path = "/api/songs/t";
    resource->open(other);
    CHECK(old.cancelled);
    CHECK(asked() == "2 /api/songs/t");
    answer(Json::object({{"data", Json::object({{"title", "T"}})}}));

    // What is shown stays until there is an answer about the next one.
    resource->open(kSong);
    CHECK(state().loading);
    CHECK(state().value["title"] == Json("T"));
    other.path = {};
    auto &last = http.last();
    resource->open(other);
    CHECK(last.cancelled);
    CHECK(state().value.isNull());
    CHECK_FALSE(state().loading);
    pass(1min);
    CHECK(asked() == "3 /api/songs/s");
}

TEST_CASE_FIXTURE(Fixture, "a list grows by parts and stays in one step when it is read again")
{
    resource->open(kParts);
    CHECK(asked() == "1 /api/monitor/jobs?limit=2");
    answer(part("ab", "2"));
    CHECK_FALSE(state().complete);
    CHECK(state().value["newest"] == Json("a"));
    CHECK_FALSE(state().value.contains("items"));
    resource->more();
    resource->more();
    CHECK(state().loadingMore);
    CHECK(asked() == "2 /api/monitor/jobs?cursor=2&limit=2");
    answer(part("cd", "3"));
    resource->more();
    CHECK(asked() == "3 /api/monitor/jobs?cursor=3&limit=2");
    answer(part("e", nullptr));
    CHECK(shown() == "abcde");
    CHECK(state().complete);
    resource->more();
    CHECK_FALSE(state().loadingMore);

    changes = 0;
    change("playlists");
    pass(500ms);
    CHECK(asked() == "4 /api/monitor/jobs?limit=2");
    answer(part("xa", "2"));
    answer(part("bc", "3"));
    CHECK(shown() == "abcde");
    CHECK(changes == 0);
    CHECK(asked() == "6 /api/monitor/jobs?cursor=3&limit=2");
    answer(part("de", "4"));
    CHECK(shown() == "xabcde");
    CHECK_FALSE(state().complete);
    CHECK(changes == 1);
}

TEST_CASE_FIXTURE(Fixture, "the next part joins a read that is under way")
{
    resource->open(kParts);
    answer(part("ab", "2"));
    resource->refresh();
    resource->more();
    CHECK(asked() == "2 /api/monitor/jobs?limit=2");
    answer(part("ab", "2"));
    CHECK(asked() == "3 /api/monitor/jobs?cursor=2&limit=2");
    answer(part("cd", nullptr));
    CHECK(shown() == "abcd");

    // Rows that are out of date are read again with the next part.
    resource->open(kParts);
    answer(part("ab", "2"));
    resource->setShown(false);
    change("playlists");
    resource->more();
    CHECK(asked() == "5 /api/monitor/jobs?limit=2");
}

TEST_CASE_FIXTURE(Fixture, "a list can be shown page by page and moves to its last page")
{
    resource->open(kPages, 3);
    CHECK(asked() == "1 /api/albums/?limit=2&page=3&sort=title");
    answer(page("e", 3, 5));
    CHECK(shown() == "e");
    CHECK(state().page == 3);
    CHECK(state().pages == 3);
    CHECK(state().total == 5);
    CHECK(state().complete);

    resource->refresh();
    answer(page("", 2, 4));
    CHECK(shown() == "e");
    CHECK(asked() == "3 /api/albums/?limit=2&page=2&sort=title");
    answer(page("cd", 2, 4));
    CHECK(shown() == "cd");
    CHECK(state().page == 2);

    ResourceRequest offsets = kPages;
    offsets.parts = Parts::Offset;
    offsets.parameters = {};
    resource->open(offsets, 2);
    CHECK(asked() == "4 /api/albums/?limit=2&offset=2");
    answer(page("cd", 0, 5));
    CHECK(state().pages == 3);
    resource->more();
    CHECK(asked() == "5 /api/albums/?limit=2&offset=4");
    answer(page("e", 0, 5));
    CHECK(shown() == "cde");
    CHECK(state().complete);

    resource->open(offsets, 2);
    answer(page("", 0, 0));
    CHECK(asked() == "7 /api/albums/?limit=2&offset=0");
    answer(page("", 0, 0));
    CHECK_FALSE(state().loading);
    CHECK(state().rows.empty());
}

TEST_CASE_FIXTURE(Fixture, "a whole list is shown once all of it is there")
{
    ResourceRequest whole = kPages;
    whole.whole = true;
    resource->open(whole);
    answer(page("ab", 3, 5));
    CHECK(asked() == "3 /api/albums/?limit=2&page=3&sort=title");
    // The pages come in any order.
    answer(page("e", 3, 5));
    CHECK(state().loading);
    CHECK(shown().empty());
    http.at(first + 1).answer(200, page("cd", 3, 5));
    CHECK(shown() == "abcde");
    CHECK(state().complete);

    // A server that names the same place again is not asked for ever.
    ResourceRequest cursor = kParts;
    cursor.whole = true;
    resource->open(cursor);
    answer(part("ab", "2"));
    answer(part("cd", "2"));
    CHECK(shown() == "abcd");
    CHECK(state().complete);
}

TEST_CASE_FIXTURE(Fixture, "the pages of a whole list are read four at a time")
{
    ResourceRequest whole = kPages;
    whole.whole = true;
    const auto open = [&] {
        const std::size_t before = http.count();
        resource->open(whole);
        clock.settle();
        http.last().answer(200, page("ab", 7, 14));
        clock.settle();
        CHECK(http.count() == before + 5);
        return before;
    };
    const auto give = [&](std::size_t request, std::string_view ids, int pages = 7) {
        http.at(request).answer(200, page(ids, pages, pages * 2));
        clock.settle();
    };

    SUBCASE("and stand in their order")
    {
        const std::size_t before = open();
        give(before + 3, "gh");
        CHECK(http.count() == before + 6);
        CHECK(http.last().target().ends_with("page=6&sort=title"));
        give(before + 1, "cd");
        give(before + 5, "kl");
        give(before + 2, "ef");
        give(before + 6, "mn");
        CHECK(state().loading);
        CHECK(http.count() == before + 7);
        give(before + 4, "ij");
        CHECK(shown() == "abcdefghijklmn");
        CHECK(state().complete);
        CHECK(state().total == 14);
    }
    SUBCASE("with one more page than at the start")
    {
        const std::size_t before = open();
        for (const std::size_t i : {1, 2, 3}) give(before + i, "xy");
        CHECK(http.count() == before + 7);
        // An older answer comes last and does not know of it.
        give(before + 6, "xy", 8);
        give(before + 5, "xy");
        CHECK(http.last().target().ends_with("page=8&sort=title"));
        give(before + 7, "z", 8);
        CHECK(state().loading);
        give(before + 4, "xy");
        CHECK(shown() == "abxyxyxyxyxyxyz");
        CHECK(state().total == 16);
    }
    SUBCASE("which can become fewer")
    {
        const std::size_t before = open();
        give(before + 4, "ij", 5);
        give(before + 1, "cd");
        give(before + 2, "ef");
        give(before + 3, "gh");
        CHECK(http.count() == before + 5);
        CHECK(shown() == "abcdefghij");
        CHECK(state().total == 10);
    }
    SUBCASE("also when the server names an absurd number of them")
    {
        resource->open(whole);
        clock.settle();
        const std::size_t before = http.count();
        http.last().answer(200, page("ab", std::numeric_limits<int>::max(), 14));
        clock.settle();
        CHECK(http.count() == before + 4);
        for (std::size_t i = 0; i < 4; ++i) give(before + i, "cd", 2);
        CHECK(http.count() == before + 4);
        CHECK_FALSE(state().loading);
    }
    SUBCASE("until one of them fails")
    {
        const std::size_t before = open();
        http.at(before + 2).answer(422, Json::object({{"error", Json::object({{"message", "No."}})}}));
        clock.settle();
        REQUIRE(state().failure);
        CHECK(state().failure->message == "No.");
        for (const std::size_t other : {1, 3, 4}) CHECK_FALSE(http.at(before + other).isOpen());
        CHECK(http.count() == before + 5);
    }
    SUBCASE("and not when something else is opened")
    {
        const std::size_t before = open();
        resource->open(kSong);
        clock.settle();
        for (std::size_t i = 1; i <= 4; ++i) CHECK_FALSE(http.at(before + i).isOpen());
    }
}

TEST_CASE_FIXTURE(Fixture, "a view that cannot be loaded says why and tries again")
{
    resource->open(kSong);
    refuse(500);
    REQUIRE(state().failure);
    CHECK(state().failure->message == "Could not load this song. Try again.");
    CHECK_FALSE(state().loading);
    pass(1s);
    CHECK(asked() == "2 /api/songs/s");
    CHECK(state().failure);
    answer(Json::object({{"data", Json::object({{"title", "One"}})}}));
    CHECK_FALSE(state().failure);

    resource->open(kSong);
    refuse(422, "This id is not valid.");
    CHECK(state().failure->message == "This id is not valid.");
    pass(1min);
    CHECK(asked() == "3 /api/songs/s");
    resource->retry();
    CHECK(state().loading);
    CHECK_FALSE(state().failure);
}

TEST_CASE_FIXTURE(Fixture, "a read that ran into the database's time limit is not repeated by itself")
{
    resource->open(kSong);
    http.last().answer(503, Json::object({{"error", Json::object({{"message", "The database took too long to answer."}, {"code", 503},
                                                                 {"details", Json::object({{"reason", "query_time_limit"}})}})}}));
    REQUIRE(state().failure);
    CHECK(state().failure->message == "The database took too long to answer.");
    pass(1min);
    CHECK(asked() == "1 /api/songs/s");
    resource->retry();
    CHECK(asked() == "2 /api/songs/s");
}

TEST_CASE_FIXTURE(Fixture, "a failed read again keeps what is shown and a refusal removes it")
{
    resource->open(kParts);
    answer(part("ab", "2"));
    resource->refresh();
    http.last().fail(HttpError::Unreachable);
    CHECK(shown() == "ab");
    CHECK(state().outdated);
    CHECK_FALSE(state().failure);

    resource->more();
    answer(part("ab", "2"));
    http.last().fail(HttpError::Interrupted);
    CHECK(shown() == "ab");
    CHECK_FALSE(state().loadingMore);
    REQUIRE(state().moreFailure);
    CHECK(state().moreFailure->code == "connection_lost");
    resource->more();
    CHECK_FALSE(state().moreFailure);
    answer(part("ab", "2"));
    answer(part("cd", nullptr));
    CHECK(shown() == "abcd");
    CHECK_FALSE(state().outdated);

    change("playlists");
    pass(500ms);
    refuse(403, "Access denied.");
    CHECK(shown().empty());
    CHECK(state().failure->status == 403);
    const auto count = http.count();
    pass(1min);
    CHECK(http.count() == count);
}

TEST_CASE_FIXTURE(Fixture, "a part that keeps failing is asked for less and less often")
{
    bool fails = true;
    const auto serveFor = [&](milliseconds duration) {
        for (; duration > 0ms; duration -= 100ms) {
            auto &open = http.last();
            const bool isRest = open.target().contains("cursor=");
            if (open.isOpen() && isRest && fails) open.answer(500);
            else if (open.isOpen()) answer(isRest ? part("cd", nullptr) : part("ab", "2"));
            // A screen whose end is near asks again as soon as it may.
            if (!state().moreFailure) resource->more();
            tell("live.health", {});
            pass(100ms);
        }
    };
    resource->open(kParts);
    serveFor(2min);
    CHECK(shown() == "ab");
    CHECK(http.count() - first < 30);
    fails = false;
    serveFor(35s);
    CHECK(shown() == "abcd");
    CHECK(state().complete);
}

TEST_CASE_FIXTURE(Fixture, "a screen's own write drops the read before it and shows what it saved")
{
    resource->open(kPages);
    answer(page("ab", 1, 2));
    resource->refresh();
    auto &before = http.last();
    resource->setHeld(true);
    CHECK(before.cancelled);
    resource->merge(Json::object({{"publicId", "b"}, {"title", "B"}}));
    CHECK(state().rows.at(1) == Json::object({{"publicId", "b"}, {"title", "B"}}));
    CHECK(state().rows.at(0) == Json::object({{"publicId", "a"}}));
    pass(1min);
    CHECK(asked() == "2 /api/albums/?limit=2&page=1&sort=title");
    CHECK(state().newerHeld);
    resource->setHeld(false);
    pass(500ms);
    CHECK_FALSE(state().newerHeld);
    CHECK(asked() == "3 /api/albums/?limit=2&page=1&sort=title");
}

TEST_CASE_FIXTURE(Fixture, "a listener may end the read")
{
    for (int turn = 0; turn < 3; ++turn) {
        resource = std::make_unique<Resource>(clock.loop, api, live);
        int left = turn;
        Scope ending;
        ending.connect(resource->changed, [&] { if (left-- == 0) resource.reset(); });
        resource->open(kParts);
        if (turn > 0) answer(part("ab", "2"));
        if (turn > 1) resource->more();
        CHECK(resource == nullptr);
        CHECK_FALSE(http.last().isOpen());
        pass(1min);
    }
}

TEST_CASE_FIXTURE(Fixture, "the core describes rows and values, also a saved one")
{
    const auto describe = [](Json &row) { row.set("label", "Song " + row["publicId"].string()); };
    resource->open({.path = "/api/songs/", .parts = Parts::Page, .size = 2, .describeRow = describe,
                    .describeValue = [](Json &value) { value.set("many", value["total"].integer() > 2); }});
    clock.settle();
    answer(page("ab", 2, 3));
    CHECK(resource->state().rows[1]["label"] == Json("Song b"));
    CHECK(resource->state().value["many"] == Json(true));
    resource->merge(Json::object({{"publicId", "a"}, {"label", "old"}}));
    CHECK(resource->state().rows[0]["label"] == Json("Song a"));
}

TEST_CASE_FIXTURE(Fixture, "a saved item is found inside a value too")
{
    resource->open({.path = "/api/home", .describeValue = [](Json &value) { value.set("loved", value["featured"]["loved"]); }});
    clock.settle();
    answer(*Json::parse(R"({"data": {"featured": {"publicId": "a", "loved": false}, "recent": [{"publicId": "b"}, {"publicId": "a"}]}})"));
    resource->merge(Json::object({{"publicId", "a"}, {"loved", true}}));
    CHECK(resource->state().value == *Json::parse(
        R"({"featured": {"publicId": "a", "loved": true}, "loved": true, "recent": [{"publicId": "b"}, {"loved": true, "publicId": "a"}]})"));
}

TEST_CASE_FIXTURE(Fixture, "a row leaves the list when its time runs out, also without a live session")
{
    const auto lasting = [&](std::string_view ids, milliseconds time) {
        Json::Array items;
        for (const char id : ids) {
            items.push_back(Json::object({{"publicId", std::string(1, id)}, {"expiresAt", isoTime(clock.loop.wallNow() + time)}}));
            time += 1h;
        }
        return Json::object({{"data", Json::object({{"items", std::move(items)}, {"nextOffset", nullptr}})}});
    };
    bool isLive = true;
    SUBCASE("with a live session") {}
    SUBCASE("without one")
    {
        live.stop();
        isLive = false;
    }
    const auto wait = [&](milliseconds time) {
        if (isLive) pass(time);
        else clock.advance(time);
    };
    resource->open({.path = "/api/user/up-next", .parts = Parts::Offset, .rowsIn = "items", .rowsExpire = true, .families = {"playlists"}});
    answer(lasting("ab", 1min));
    CHECK(state().complete);
    wait(59s);
    CHECK(asked() == "1 /api/user/up-next?limit=100&offset=0");
    wait(2s);
    CHECK(asked() == "2 /api/user/up-next?limit=100&offset=0");

    // The server's clock is behind: the same row comes again, but it is not asked for in a loop.
    answer(lasting("b", -10s));
    wait(1s);
    CHECK(asked() == "3 /api/user/up-next?limit=100&offset=0");
    http.last().answer(200, Json::object({{"data", Json::object({{"items", state().rows}, {"nextOffset", nullptr}})}}));
    wait(1min);
    CHECK(asked() == "3 /api/user/up-next?limit=100&offset=0");

    // A list that nobody sees waits until it is shown again.
    resource->refresh();
    answer(lasting("a", 1min));
    resource->setShown(false);
    wait(2min);
    CHECK(asked() == "4 /api/user/up-next?limit=100&offset=0");
    resource->setShown(true);
    wait(1s);
    CHECK(asked() == "5 /api/user/up-next?limit=100&offset=0");
}

TEST_CASE_FIXTURE(Fixture, "a closed player's position is read unless a live session tells of it")
{
    resource->open(kSong);
    answer(Json::object({{"data", Json::object({{"publicId", "s"}})}}));
    resource->playerClosed();
    CHECK(asked() == "1 /api/songs/s");
    live.stop();
    resource->playerClosed();
    CHECK(asked() == "2 /api/songs/s");
}

TEST_CASE_FIXTURE(Fixture, "a list shows its rows in an order of its own")
{
    ResourceRequest request = kPages;
    // All but "x", each once, the last first.
    request.arrange = [](const Json::Array &rows) {
        Json::Array arranged;
        for (const Json &row : rows) {
            if (row["publicId"] != Json("x") && !std::ranges::contains(arranged, row["publicId"], [](const Json &other) { return other["publicId"]; })) {
                arranged.insert(arranged.begin(), row);
            }
        }
        return arranged;
    };
    resource->open(request);
    answer(page("xx", 4, 8));
    // Of the first part there is nothing to show, so the second one is read as well.
    CHECK(state().loading);
    CHECK(asked() == "2 /api/albums/?limit=2&page=2&sort=title");
    answer(page("ab", 4, 8));
    CHECK(shown() == "ba");
    CHECK_FALSE(state().complete);
    resource->more();
    CHECK(asked() == "3 /api/albums/?limit=2&page=3&sort=title");
    answer(page("bc", 4, 8));
    CHECK(shown() == "cba");
    CHECK(state().total == 8);

    resource->merge(Json::object({{"publicId", "a"}, {"title", "A"}}));
    CHECK(state().rows[2]["title"] == Json("A"));
    resource->more();
    answer(page("xx", 4, 8));
    CHECK(shown() == "cba");
    CHECK(state().complete);
}

TEST_CASE_FIXTURE(Fixture, "a saved item shows its new values on its own page")
{
    resource->open(kSong);
    answer(Json::object({{"data", Json::object({{"publicId", "s"}, {"title", "Old"}, {"year", 1976}})}}));
    resource->merge(Json::object({{"publicId", "t"}, {"title", "Other"}}));
    CHECK(state().value["title"] == Json("Old"));
    resource->merge(Json::object({{"publicId", "s"}, {"title", "New"}}));
    CHECK(state().value == Json::object({{"publicId", "s"}, {"title", "New"}, {"year", 1976}}));
    resource->merge(Json::object({{"title", "Nothing"}}));
    CHECK(state().value["title"] == Json("New"));
}
