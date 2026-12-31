#include "baander/client/library/page_words.h"

#include "support/live_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

struct Fixture : test::LiveFixture
{
    void show(const std::vector<int> &pages, const std::string &searched = {})
    {
        words.show(pages, searched);
        clock.settle();
    }
    /** What is asked for of the pages, such as `4?q=harbour`. */
    std::vector<std::string> asking()
    {
        clock.settle();
        std::vector<std::string> open;
        const std::string prefix = "https://music.baander.app/api/reading/issues/winter/pages/";
        for (std::size_t i = 0; i < http.count(); ++i) {
            if (!http.at(i).isOpen()) continue;
            std::string target = http.at(i).target();
            REQUIRE(target.starts_with(prefix));
            target.erase(0, prefix.size());
            target.erase(target.find("/words"), 6);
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
        FAIL("The words of " << asked << " are not asked for.");
        return http.last();
    }
    void giveNothing(const std::string &asked)
    {
        request(asked).answer(200, *Json::parse(R"({"data": {"matches": 0, "words": []}})"));
        clock.settle();
    }
    /** A page of the word "harbour", which a search finds. */
    void give(const std::string &asked)
    {
        const bool isFound = asked.contains("?q=");
        request(asked).answer(200, Json::object({{"data", Json::object({
            {"matches", isFound ? 1 : 0},
            {"words", Json::array({Json::object({{"text", "harbour"}, {"box", Json::array({1000, 1000, 2000, 1200})}, {"line", 0}, {"block", 0},
                                                 {"continues", false}, {"match", isFound ? Json(1) : Json()}})})},
        })}}));
        clock.settle();
    }

    PageWords words{clock.loop, api, "winter"};
};

using Asked = std::vector<std::string>;

} // namespace

TEST_CASE_FIXTURE(Fixture, "the words of the shown pages are read, and a page that leaves the sight is given up")
{
    int changes = 0;
    const Connection connection = words.changed.connect([&changes] { ++changes; });
    show({4, 5});
    CHECK(asking() == Asked{"4", "5"});
    CHECK(words.state(4) == PageWords::State::Loading);
    give("4");
    CHECK(changes == 1);
    CHECK(words.state(4) == PageWords::State::Ready);
    CHECK(words.text(4).words.front().text == "harbour");
    CHECK(words.text(4).words.front().box == PageBox{.left = 1000, .top = 1000, .right = 2000, .bottom = 1200});
    CHECK(words.text(4).lines.size() == 1);
    auto &fifth = request("5");
    show({6});
    CHECK(fifth.cancelled);
    CHECK(asking() == Asked{"6"});
    CHECK(words.state(4) == PageWords::State::None);
    CHECK(words.text(4).words.empty());
}

TEST_CASE_FIXTURE(Fixture, "a search asks for the finds alone, and the words stay meanwhile")
{
    show({4});
    give("4");
    CHECK(words.finds(4) == 0);
    show({4}, "harbour");
    CHECK(asking() == Asked{"4?q=harbour"});
    CHECK(words.state(4) == PageWords::State::Ready);
    CHECK_FALSE(words.finds(4));
    show({4}, "quay");
    CHECK(asking() == Asked{"4?q=quay"});
    give("4?q=quay");
    CHECK(words.finds(4) == 1);
    CHECK(words.text(4).words.front().match == 1);
    show({4}, "quay");
    CHECK(asking().empty());

    show({4}, "");
    CHECK(asking().empty());
    CHECK(words.finds(4) == 0);
    CHECK(words.text(4).words.front().match == 0);
}

TEST_CASE_FIXTURE(Fixture, "a search that is there at first asks once for the words and the finds")
{
    show({4}, "harbour");
    CHECK(asking() == Asked{"4?q=harbour"});
    give("4?q=harbour");
    CHECK(words.finds(4) == 1);
}

TEST_CASE_FIXTURE(Fixture, "finds that could not be read leave the words, and are not asked for over and over")
{
    show({4});
    give("4");
    show({4}, "harbour");
    request("4?q=harbour").answer(500, Json::object());
    clock.settle();
    CHECK(words.state(4) == PageWords::State::Ready);
    CHECK(words.finds(4) == 0);
    CHECK(asking().empty());
}

TEST_CASE_FIXTURE(Fixture, "a page that is not read yet is asked for again after the time the server names, for up to a minute")
{
    show({4});
    const auto refuse = [this] { request("4").answer(503, *Json::parse(R"({"error": {"message": "Not yet."}})"), {{"Retry-After", "2"}}); };
    refuse();
    CHECK(asking().empty());
    CHECK(words.state(4) == PageWords::State::Loading);
    clock.advance(1900ms);
    CHECK(asking().empty());
    clock.advance(100ms);
    CHECK(asking() == Asked{"4"});
    for (int asked = 1; asked < 30; ++asked) {
        refuse();
        clock.advance(2s);
    }
    refuse();
    clock.settle();
    CHECK(words.state(4) == PageWords::State::Failed);
    clock.advance(10s);
    CHECK(asking().empty());
}

TEST_CASE_FIXTURE(Fixture, "a page whose words could not be read is asked for again when it is told to")
{
    show({4});
    request("4").answer(502, Json::object());
    clock.settle();
    CHECK(words.state(4) == PageWords::State::Failed);
    show({4});
    CHECK(asking().empty());
    words.retry(4);
    CHECK(asking() == Asked{"4"});
    CHECK(words.state(4) == PageWords::State::Loading);
}

TEST_CASE_FIXTURE(Fixture, "a page without words is asked for again when it is told to, until it has some")
{
    show({4}, "harbour");
    giveNothing("4?q=harbour");
    CHECK(words.state(4) == PageWords::State::Ready);
    CHECK(words.finds(4) == 0);
    show({4}, "harbour");
    clock.advance(10min);
    CHECK(asking().empty());

    words.retry(4);
    words.retry(4);
    CHECK(asking() == Asked{"4?q=harbour"});
    giveNothing("4?q=harbour");
    CHECK(asking().empty());
    words.retry(4);
    give("4?q=harbour");
    CHECK(words.finds(4) == 1);
    words.retry(4);
    CHECK(asking().empty());
}

TEST_CASE_FIXTURE(Fixture, "a page without words that is on its way for another search is not asked for twice")
{
    show({4});
    giveNothing("4");
    show({4}, "harbour");
    words.retry(4);
    CHECK(asking() == Asked{"4?q=harbour"});
}

TEST_CASE_FIXTURE(Fixture, "a page without words is asked for again when it comes back into sight")
{
    show({4});
    giveNothing("4");
    show({5});
    show({4});
    CHECK(asking() == Asked{"4"});
}
