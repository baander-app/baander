#include "baander/client/library/page_pictures.h"

#include "support/live_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

struct Fixture : test::LiveFixture
{
    void show(const std::vector<int> &shown, bool forward = true, bool large = false, int pageCount = 64)
    {
        pictures.show({.pages = shown, .pageCount = pageCount, .forward = forward, .large = large ? shown : std::vector<int>()});
        clock.settle();
    }
    /** The pages whose requests are on their way, in the order they were asked for, with their width when it is not the usual one. */
    std::vector<std::string> asking()
    {
        clock.settle();
        std::vector<std::string> open;
        const std::string prefix = "https://music.baander.app/api/reading/issues/spring/pages/";
        for (std::size_t i = 0; i < http.count(); ++i) {
            if (!http.at(i).isOpen()) continue;
            std::string target = http.at(i).target();
            REQUIRE(target.starts_with(prefix));
            target = target.substr(prefix.size());
            if (target.ends_with("?width=1600")) target.resize(target.size() - 11);
            open.push_back(target);
        }
        return open;
    }
    test::FakeHttp::Exchange &request(const std::string &asked)
    {
        const std::vector<std::string> open = asking();
        std::size_t seen = 0;
        for (std::size_t i = 0; i < http.count(); ++i) {
            if (http.at(i).isOpen() && open[seen++] == asked) return http.at(i);
        }
        FAIL("The page " << asked << " is not asked for.");
        return http.last();
    }
    void give(const std::string &asked)
    {
        auto &exchange = request(asked);
        exchange.head(200, {{"Content-Type", "image/jpeg"}});
        exchange.done({.error = HttpError::None, .detail = {}, .body = "picture of " + asked});
        clock.settle();
    }
    void giveAll()
    {
        while (!asking().empty()) give(asking().front());
    }
    /** The pages from 1 to 20 whose usual picture is held. */
    std::vector<int> held() const
    {
        std::vector<int> pages;
        for (int page = 1; page <= 20; ++page) {
            if (pictures.picture(page, kUsualPageWidth) != nullptr) pages.push_back(page);
        }
        return pages;
    }

    /** Requests for the small pictures of these pages. */
    static std::vector<std::string> small(const std::vector<int> &pages)
    {
        std::vector<std::string> requests;
        for (const int page : pages) requests.push_back(std::to_string(page) + "?width=240");
        return requests;
    }

    PagePictures pictures{clock.loop, api, "spring"};
};

using Pages = std::vector<std::string>;

} // namespace

TEST_CASE_FIXTURE(Fixture, "the pages around the shown ones are asked for once those are there, two at a time, the next ones in the direction of reading first")
{
    show({6, 7});
    CHECK(asking() == Pages{"6", "7", "6?width=240", "7?width=240"});
    give("7");
    CHECK(asking() == Pages{"6", "6?width=240"});
    give("6");
    CHECK(asking() == Pages{"8", "9"});
    give("8");
    CHECK(asking() == Pages{"9", "10"});
    show({6, 7}, false);
    giveAll();
    CHECK(held() == std::vector{4, 5, 6, 7, 8, 9, 10, 11});
}

TEST_CASE_FIXTURE(Fixture, "a turn back asks for the pages before first")
{
    show({6}, false);
    give("6");
    CHECK(asking() == Pages{"5", "4"});
}

TEST_CASE_FIXTURE(Fixture, "a shown page that failed holds back the others no more")
{
    show({6});
    request("6").answer(502, Json::object());
    CHECK(asking() == Pages{"7", "8"});
}

TEST_CASE_FIXTURE(Fixture, "a page ahead gives way to the one that is turned to, and keeps the picture that it has")
{
    show({6});
    give("6");
    give("8");
    CHECK(asking() == Pages{"7", "9"});
    auto &ninth = request("9");

    SUBCASE("which goes on with its request")
    {
        show({7});
        CHECK(ninth.cancelled);
        CHECK(asking() == Pages{"7", "7?width=240"});
        CHECK(held() == std::vector{6, 8});
        give("7");
        CHECK(asking() == Pages{"9", "10"});
    }
    SUBCASE("while the server has not drawn that yet")
    {
        show({10});
        request("10?width=240").answer(502, Json::object());
        request("10").answer(503, Json::object(), {{"Retry-After", "2"}});
        CHECK(ninth.cancelled);
        CHECK(asking().empty());
        clock.advance(2s);
        CHECK(asking() == Pages{"10"});
    }
    SUBCASE("or that is asked for again")
    {
        show({9});
        request("9").answer(502, Json::object());
        CHECK(asking() == Pages{"10", "11"});
        pictures.retry({9});
        CHECK(asking() == Pages{"9", "9?width=240"});
    }
}

TEST_CASE_FIXTURE(Fixture, "the shown page, two before it and four after it are held, and nothing else")
{
    show({8});
    giveAll();
    CHECK(held() == std::vector{6, 7, 8, 9, 10, 11, 12});
    show({9});
    CHECK(held() == std::vector{7, 8, 9, 10, 11, 12});
    CHECK(asking() == Pages{"13"});
    show({1}, false, false, 3);
    CHECK(held().empty());
    giveAll();
    CHECK(held() == std::vector{1, 2, 3});
}

TEST_CASE_FIXTURE(Fixture, "a request for a page that is left behind is cancelled")
{
    show({6});
    auto &sixth = request("6");
    show({20});
    CHECK(sixth.cancelled);
    CHECK(asking() == Pages{"20", "20?width=240"});
}

TEST_CASE_FIXTURE(Fixture, "a page that is shown larger gets a sharper picture beside the usual one, until it is left")
{
    show({6}, true, true, 6);
    CHECK(asking() == Pages{"6", "6?width=2400", "6?width=240"});
    give("6");
    CHECK(asking() == Pages{"6?width=2400"});
    give("6?width=2400");
    CHECK(asking() == Pages{"5", "4"});
    giveAll();
    CHECK(pictures.state(6) == PagePicture{.usual = true, .large = true, .failure = {}});
    CHECK(pictures.picture(6, kLargePageWidth)->bytes == "picture of 6?width=2400");
    CHECK(pictures.picture(6, kLargePageWidth)->type == "image/jpeg");
    // Smaller again, the page keeps it.
    show({6}, true, false, 6);
    CHECK(pictures.state(6).large);
    show({5}, false, false, 6);
    CHECK_FALSE(pictures.state(6).large);
    CHECK(pictures.state(6).usual);
}

TEST_CASE_FIXTURE(Fixture, "of two pages only the one that has more to show gets a sharper picture")
{
    pictures.show({.pages = {4, 5}, .pageCount = 5, .large = {5}});
    CHECK(asking() == Pages{"4", "5", "4?width=240", "5?width=240"});
    give("4");
    CHECK(asking() == Pages{"5", "5?width=240", "5?width=2400"});
}

TEST_CASE_FIXTURE(Fixture, "a page that the server refuses has the state of the issue as its reason, and asks again when it is told to")
{
    int changes = 0;
    const Connection connection = pictures.changed.connect([&changes] { ++changes; });
    show({1}, true, false, 1);
    SUBCASE("beside the error") { request("1").answer(409, *Json::parse(R"({"error": {"message": "No."}, "reason": "encrypted"})")); }
    SUBCASE("in the error's details") { request("1").answer(409, *Json::parse(R"({"error": {"message": "No.", "details": {"reason": "encrypted"}}})")); }
    CHECK(pictures.state(1).failure == "encrypted");
    CHECK(changes == 1);
    pictures.retry({1});
    CHECK(pictures.state(1).failure.empty());
    request("1").fail(HttpError::Unreachable);
    CHECK(pictures.state(1).failure == "failed");
}

TEST_CASE_FIXTURE(Fixture, "a page that failed before it was shown is asked for again when the reader comes to it")
{
    show({1}, true, false, 2);
    give("1");
    request("2").fail(HttpError::Unreachable);
    CHECK(asking().empty());
    show({2}, true, false, 2);
    CHECK(asking() == Pages{"2", "2?width=240"});
}

TEST_CASE_FIXTURE(Fixture, "a page that is not drawn yet is asked for again after the time the server names, for up to a minute")
{
    show({1}, true, false, 1);
    give("1?width=240");
    const auto refuse = [this] { request("1").answer(503, *Json::parse(R"({"error": {"message": "Not yet."}})"), {{"Retry-After", "2"}}); };
    refuse();
    CHECK(asking().empty());
    CHECK(pictures.state(1).failure.empty());
    clock.advance(1900ms);
    CHECK(asking().empty());
    clock.advance(100ms);
    CHECK(asking() == Pages{"1"});

    SUBCASE("and shown once it is drawn")
    {
        give("1");
        CHECK(pictures.state(1).usual);
    }
    SUBCASE("and then counts as failed")
    {
        for (int asked = 1; asked < 30; ++asked) {
            CHECK(pictures.state(1).failure.empty());
            refuse();
            clock.advance(2s);
        }
        refuse();
        CHECK(pictures.state(1).failure == "failed");
        pictures.retry({1});
        refuse();
        CHECK(pictures.state(1).failure.empty());
    }
    SUBCASE("and no more when the reader left it")
    {
        refuse();
        show({30});
        giveAll();
        clock.advance(10s);
        CHECK(asking().empty());
    }
}

TEST_CASE_FIXTURE(Fixture, "the overview asks for the small pictures in sight first, four at a time, and for twelve more on each side")
{
    pictures.overlook(30, 33, 64);
    CHECK(asking() == small({30, 31, 32, 33}));
    give("31?width=240");
    CHECK(asking() == small({30, 32, 33, 34}));
    giveAll();
    std::vector<int> pages;
    for (int page = 1; page <= 64; ++page) {
        if (pictures.picture(page, kSmallPageWidth) != nullptr) pages.push_back(page);
    }
    CHECK(pages.front() == 18);
    CHECK(pages.back() == 45);
    CHECK(pages.size() == 28);
}

TEST_CASE_FIXTURE(Fixture, "a small picture of the overview waits while a page of the reader does")
{
    show({6}, true, false, 8);
    pictures.overlook(1, 8, 8);
    CHECK(asking() == Pages{"6", "6?width=240"});
    give("6");
    // The overview goes on with its own.
    CHECK(asking() == Pages{"6?width=240", "7", "8"});
    give("6?width=240");
    give("7");
    CHECK(asking() == Pages{"8", "5"});
    give("8");
    // The last page is on its way, so there is room for small ones.
    CHECK(asking() == Pages{"5", "4", "1?width=240", "2?width=240", "3?width=240", "4?width=240"});

    // Nothing of them is in the way of a page that is jumped to.
    show({1}, true, false, 8);
    CHECK(asking() == Pages{"1?width=240", "1"});
    give("1");
    CHECK(asking() == Pages{"1?width=240", "2", "3"});
}

TEST_CASE_FIXTURE(Fixture, "the small picture of a shown page stands in for the usual one until that is there")
{
    int changes = 0;
    const Connection connection = pictures.changed.connect([&changes] { ++changes; });
    show({6});
    CHECK(pictures.state(6) == PagePicture());

    SUBCASE("and is seen as soon as it is there")
    {
        give("6?width=240");
        CHECK(changes == 1);
        CHECK(pictures.state(6) == PagePicture{.small = true});
        give("6");
        CHECK(pictures.state(6) == PagePicture{.usual = true});
        // It stays for a reader who comes back.
        show({40});
        show({6});
        CHECK(pictures.state(6) == PagePicture{.small = true});
        CHECK(asking() == Pages{"6"});
    }
    SUBCASE("which gives up the request for it")
    {
        auto &small = request("6?width=240");
        give("6");
        CHECK(small.cancelled);
    }
    SUBCASE("and nobody is told when it fails")
    {
        request("6?width=240").answer(502, Json::object());
        CHECK(changes == 0);
        CHECK(pictures.state(6) == PagePicture());
        // The overview asks for it itself.
        pictures.overlook(6, 6, 64);
        CHECK_FALSE(pictures.hasFailedSmall(6));
        CHECK(asking() == Pages{"6", "6?width=240"});
    }
    SUBCASE("or has failed")
    {
        give("6?width=240");
        request("6").answer(502, Json::object());
        CHECK(pictures.state(6) == PagePicture{.failure = "failed"});
    }
}

TEST_CASE_FIXTURE(Fixture, "a small picture that the overview has stands in for a shown page and its neighbours without a request")
{
    pictures.overlook(30, 33, 64);
    giveAll();
    show({31});
    CHECK(asking() == Pages{"31"});
    CHECK(pictures.state(31).small);
    CHECK(pictures.state(32).small);
}

TEST_CASE_FIXTURE(Fixture, "a small picture that failed in the overview is asked for again when its page is shown")
{
    pictures.overlook(6, 6, 6);
    request("6?width=240").answer(502, Json::object());
    giveAll();
    CHECK(pictures.hasFailedSmall(6));
    int told = 0;
    const Connection connection = pictures.smallChanged.connect([&told] { ++told; });
    show({6}, true, false, 6);
    CHECK(asking() == Pages{"6", "6?width=240"});
    CHECK_FALSE(pictures.hasFailedSmall(6));
    CHECK(told == 1);
}

TEST_CASE_FIXTURE(Fixture, "a shown page without any picture has waited long after one second")
{
    int changes = 0;
    const Connection connection = pictures.changed.connect([&changes] { ++changes; });
    show({6, 7});
    clock.advance(999ms);
    CHECK_FALSE(pictures.state(6).waitsLong);
    CHECK(changes == 0);

    SUBCASE("until a picture of it or a failure is there")
    {
        clock.advance(1ms);
        CHECK(changes == 1);
        CHECK(pictures.state(6) == PagePicture{.waitsLong = true});
        CHECK(pictures.state(7).waitsLong);
        // The pages around are not in sight.
        CHECK_FALSE(pictures.state(8).waitsLong);
        give("6?width=240");
        CHECK(pictures.state(6) == PagePicture{.small = true});
        request("7").answer(502, Json::object());
        CHECK(pictures.state(7) == PagePicture{.failure = "failed"});

        pictures.retry({7});
        CHECK_FALSE(pictures.state(7).waitsLong);
        clock.advance(1s);
        CHECK(pictures.state(7).waitsLong);
    }
    SUBCASE("and not where something of it came in time")
    {
        give("6?width=240");
        give("7");
        clock.advance(1ms);
        CHECK_FALSE(pictures.state(6).waitsLong);
        CHECK_FALSE(pictures.state(7).waitsLong);
    }
    SUBCASE("counted from when it came into sight")
    {
        show({7, 8});
        clock.advance(1ms);
        CHECK(pictures.state(7).waitsLong);
        CHECK_FALSE(pictures.state(8).waitsLong);
        clock.advance(999ms);
        CHECK(pictures.state(8).waitsLong);
        CHECK(changes == 2);
    }
}

TEST_CASE_FIXTURE(Fixture, "the list of the marks has small pictures of its own pages, behind those of the overview")
{
    pictures.overlook(1, 1, 5);
    // Two bookmarks past the end of the issue open the same last page.
    pictures.showMarked({40, 9, 40});
    CHECK(asking() == small({1, 2, 3, 4}));
    give("1?width=240");
    CHECK(asking() == small({2, 3, 4, 5}));
    give("2?width=240");
    CHECK(asking() == small({3, 4, 5, 40}));
    request("40?width=240").answer(502, Json::object());
    CHECK(pictures.hasFailedSmall(40));
    // Another row in sight changes nothing for one that stays.
    pictures.showMarked({40, 9, 12});
    CHECK(pictures.hasFailedSmall(40));
    pictures.showMarked({9});
    pictures.showMarked({9, 40});
    CHECK_FALSE(pictures.hasFailedSmall(40));
    pictures.overlook(0, 0, 5);
    CHECK(asking() == small({9, 40}));
    pictures.showMarked({});
    CHECK(asking().empty());
}

TEST_CASE_FIXTURE(Fixture, "a small picture that leaves the sight on its way is given up, and one that is there stays")
{
    pictures.overlook(1, 2, 64);
    give("1?width=240");
    auto &second = request("2?width=240");
    pictures.overlook(40, 41, 64);
    CHECK(second.cancelled);
    CHECK(asking() == small({40, 41, 42, 43}));
    CHECK(pictures.picture(1, kSmallPageWidth)->bytes == "picture of 1?width=240");
    pictures.overlook(0, 0, 64);
    CHECK(asking().empty());
    pictures.overlook(1, 2, 64);
    CHECK(asking() == small({2, 3, 4, 5}));
}

TEST_CASE_FIXTURE(Fixture, "a small picture that failed says so, and is asked for again when its page comes into sight again")
{
    int told = 0;
    const Connection connection = pictures.smallChanged.connect([&told] { ++told; });
    pictures.overlook(1, 1, 1);
    CHECK_FALSE(pictures.hasFailedSmall(1));
    told = 0;
    request("1?width=240").answer(502, Json::object());
    CHECK(told == 1);
    CHECK(pictures.hasFailedSmall(1));
    pictures.overlook(1, 1, 1);
    CHECK(asking().empty());
    pictures.overlook(0, 0, 1);
    pictures.overlook(1, 1, 1);
    CHECK_FALSE(pictures.hasFailedSmall(1));
    CHECK(asking() == small({1}));
}
