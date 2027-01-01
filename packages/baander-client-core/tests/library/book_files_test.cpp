#include "baander/client/library/book_files.h"

#include "support/live_fixture.h"

#include <doctest/doctest.h>

#include <string>
#include <string_view>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

struct Fixture : test::LiveFixture
{
    /** What the server is asked for now, by its names. */
    std::vector<std::string> asking()
    {
        clock.settle();
        const std::string_view folder = "https://music.baander.app/api/books/files/fyr/first/";
        std::vector<std::string> open;
        for (std::size_t i = 0; i < http.count(); ++i) {
            if (http.at(i).isOpen()) open.push_back(http.at(i).target().substr(folder.size()));
        }
        return open;
    }

    /** The server's answer to the last request for the address. */
    void open(const char *folder = "first", const char *revision = "5f0c", int hours = 12)
    {
        clock.settle();
        REQUIRE(http.last().target() == "https://music.baander.app/api/books/fyr/files");
        http.last().answer(200, Json::object({{"data", Json::object({
            {"url", std::string("/api/books/files/fyr/") + folder + '/'}, {"expiresAt", isoTime(clock.loop.wallNow() + std::chrono::hours(hours))}, {"revision", revision}})}}));
        clock.settle();
    }
    Connection fetch(const char *name)
    {
        Connection fetch = files.fetch(name, nullptr, [this](const ApiAnswer &answer) { answers.push_back(answer.status); });
        clock.settle();
        return fetch;
    }

    BookFiles files{clock.loop, api, "fyr"};
    std::vector<int> answers;
};

} // namespace

TEST_CASE("only names that a prepared book can have get a type")
{
    CHECK(bookFileType("3.xhtml") == "application/xhtml+xml");
    CHECK(bookFileType("s/12.css") == "text/css");
    CHECK(bookFileType("r/7.svg") == "image/svg+xml");
    CHECK(bookFileType("r/7.woff2") == "font/woff2");
    for (const char *name : {"", "0.xhtml", "03.xhtml", "../3.xhtml", "s/3.xhtml", "3.css", "s/../1.css", "r/1.js", "r/1.html", "r/x.png", "r/1.png/", "3.xhtml?a=1"}) {
        CAPTURE(name);
        CHECK_FALSE(bookFileType(name));
    }
}

TEST_CASE_FIXTURE(Fixture, "the server is asked again until it has prepared the book")
{
    files.open();
    clock.settle();
    http.last().answer(503, *Json::parse(R"({"error": {"message": "Not yet", "code": "x", "details": {"reason": "book_not_ready"}}})"), {{"Retry-After", "3"}});
    clock.advance(2900ms);
    CHECK(http.count() == 1);
    CHECK(files.state() == BookFiles::State::Opening);
    clock.advance(200ms);
    CHECK(http.count() == 2);
    open();
    CHECK(files.state() == BookFiles::State::Open);
    CHECK(files.revision() == "5f0c");
}

TEST_CASE_FIXTURE(Fixture, "a book that cannot be prepared says so, and is tried again when somebody asks")
{
    files.open();
    clock.settle();
    http.last().answer(502, *Json::parse(R"({"error": {"message": "The book could not be prepared.", "code": "x", "details": {"reason": "book_not_prepared"}}})"));
    CHECK(files.state() == BookFiles::State::Failed);
    CHECK(files.failure()->message == "The book could not be prepared.");
    files.open();
    open();
    CHECK(files.state() == BookFiles::State::Open);
    CHECK_FALSE(files.failure());
}

TEST_CASE_FIXTURE(Fixture, "a file comes from the address of the book, with the member's token")
{
    files.open();
    const Connection early = fetch("2.xhtml");
    CHECK(http.count() == 1);
    open();
    CHECK(http.last().target() == "https://music.baander.app/api/books/files/fyr/first/2.xhtml");
    CHECK(http.last().header("Authorization") == "DPoP access");
    http.last().answer(200);
    CHECK(answers == std::vector{200});
}

TEST_CASE_FIXTURE(Fixture, "an address that has run out is replaced once")
{
    files.open();
    open();
    const Connection first = fetch("2.xhtml");
    http.last().answer(404);
    CHECK(answers.empty());
    open("second");
    CHECK(http.last().target() == "https://music.baander.app/api/books/files/fyr/second/2.xhtml");
    SUBCASE("and then has the file")
    {
        http.last().answer(200);
        CHECK(answers == std::vector{200});
    }
    SUBCASE("and a file that is not there either is missing")
    {
        http.last().answer(404);
        CHECK(answers == std::vector{404});
        CHECK(http.count() == 4);
    }
}

TEST_CASE_FIXTURE(Fixture, "an address is replaced before it runs out")
{
    files.open();
    open("first", "5f0c", 1);
    clock.advance(51min);
    const Connection late = fetch("2.xhtml");
    open("second");
    CHECK(http.last().target() == "https://music.baander.app/api/books/files/fyr/second/2.xhtml");

    SUBCASE("an open book stays open when that fails")
    {
        http.last().answer(200);
        clock.advance(12h);
        const Connection offline = fetch("3.xhtml");
        http.last().fail(HttpError::Unreachable);
        CHECK(files.state() == BookFiles::State::Open);
        CHECK(answers == std::vector{200, 0});
    }
}

TEST_CASE_FIXTURE(Fixture, "nobody hears of a file that was given up")
{
    files.open();
    open();
    {
        const Connection fetching = fetch("2.xhtml");
        CHECK(http.last().isOpen());
    }
    CHECK(http.last().cancelled);
    CHECK(answers.empty());
}

TEST_CASE_FIXTURE(Fixture, "a section with many pictures leaves room for whatever else is asked for")
{
    http.room = 20;
    files.open();
    open();
    std::vector<Connection> pictures;
    for (int number = 1; number <= 9; ++number) pictures.push_back(fetch(("r/" + std::to_string(number) + ".jpg").c_str()));
    CHECK(asking() == std::vector<std::string>{"r/1.jpg", "r/2.jpg", "r/3.jpg", "r/4.jpg", "r/5.jpg", "r/6.jpg"});

    std::vector<Connection> others;
    for (const char *name : {"3.xhtml", "s/1.css", "r/12.woff2"}) others.push_back(fetch(name));
    CHECK(asking().size() == 9);
    others.clear();

    // Each one that ends makes room for the next, whatever its end.
    http.at(1).answer(200);
    CHECK(asking().back() == "r/7.jpg");
    pictures[1].disconnect();
    CHECK(asking().back() == "r/8.jpg");
    CHECK(answers == std::vector{200});

    // One that nobody wants any more is never asked for.
    pictures[8].disconnect();
    pictures[2].disconnect();
    CHECK(asking() == std::vector<std::string>{"r/4.jpg", "r/5.jpg", "r/6.jpg", "r/7.jpg", "r/8.jpg"});
    pictures.clear();
    CHECK(asking().empty());
}

TEST_CASE_FIXTURE(Fixture, "pictures leave an app with few connections some of them")
{
    http.room = 6;
    files.open();
    open();
    std::vector<Connection> pictures;
    for (int number = 1; number <= 9; ++number) pictures.push_back(fetch(("r/" + std::to_string(number) + ".jpg").c_str()));
    CHECK(asking().size() == 4);
}

TEST_CASE_FIXTURE(Fixture, "pictures whose address cannot be replaced make room for the others")
{
    files.open();
    open();
    std::vector<Connection> pictures;
    for (int number = 1; number <= 5; ++number) pictures.push_back(fetch(("r/" + std::to_string(number) + ".jpg").c_str()));
    http.at(1).answer(404);
    clock.settle();
    http.last().fail(HttpError::Unreachable);
    CHECK(answers == std::vector{0});
    CHECK(asking().back() == "r/5.jpg");
}
