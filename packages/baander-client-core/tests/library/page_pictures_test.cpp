#include "baander/client/library/page_pictures.h"

#include "support/live_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

struct Fixture : test::LiveFixture
{
    void show(std::vector<int> shown, bool forward = true, bool large = false, int pageCount = 64)
    {
        pictures.show({.pages = std::move(shown), .pageCount = pageCount, .forward = forward, .large = large});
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

    PagePictures pictures{clock.loop, api, "spring"};
};

using Pages = std::vector<std::string>;

} // namespace

TEST_CASE_FIXTURE(Fixture, "three requests run at once, the shown pages first and then the next ones in the direction of reading")
{
    show({6, 7});
    CHECK(asking() == Pages{"6", "7", "8"});
    give("7");
    CHECK(asking() == Pages{"6", "8", "9"});
    show({6, 7}, false);
    giveAll();
    CHECK(held() == std::vector{4, 5, 6, 7, 8, 9, 10, 11});
}

TEST_CASE_FIXTURE(Fixture, "a turn back asks for the pages before first")
{
    show({6}, false);
    CHECK(asking() == Pages{"6", "5", "4"});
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
    CHECK(asking() == Pages{"1", "2", "3"});
    CHECK(held().empty());
}

TEST_CASE_FIXTURE(Fixture, "a request for a page that is left behind is cancelled")
{
    show({6});
    auto &sixth = request("6");
    show({20});
    CHECK(sixth.cancelled);
    CHECK(asking() == Pages{"20", "21", "22"});
}

TEST_CASE_FIXTURE(Fixture, "a page that is shown larger gets a sharper picture beside the usual one, until it is left")
{
    show({6}, true, true, 6);
    CHECK(asking() == Pages{"6", "6?width=2400", "5"});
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

TEST_CASE_FIXTURE(Fixture, "a page that the server refuses has the state of the issue as its reason, and asks again when it is told to")
{
    int changes = 0;
    const Connection connection = pictures.changed.connect([&changes] { ++changes; });
    show({1}, true, false, 1);
    SUBCASE("beside the error") { request("1").answer(409, *Json::parse(R"({"error": {"message": "No."}, "reason": "encrypted"})")); }
    SUBCASE("in the error's details") { request("1").answer(409, *Json::parse(R"({"error": {"message": "No.", "details": {"reason": "encrypted"}}})")); }
    CHECK(pictures.state(1).failure == "encrypted");
    CHECK(changes == 1);
    pictures.retry(1);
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
    CHECK(asking() == Pages{"2"});
}

TEST_CASE_FIXTURE(Fixture, "a page that is not drawn yet is asked for again after the time the server names, for up to a minute")
{
    show({1}, true, false, 1);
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
        pictures.retry(1);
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
