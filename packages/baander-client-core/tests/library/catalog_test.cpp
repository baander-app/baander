#include "baander/client/library/catalog.h"

#include "media/api_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

struct Fixture : test::ApiFixture
{
    Catalog catalog{clock.loop, api};
    std::vector<CatalogPage> pages;
    Catalog::Done done = [this](CatalogPage page) { pages.push_back(std::move(page)); };

    void answer(std::size_t index, const char *json) { http.at(index).answer(200, Json::object({{"data", *Json::parse(json)}})); }
    const Json &value() const { return pages.back().value; }
};

Json tile(const char *kind, const char *id, const char *title, const char *subtitle, const char *artworkUrl = "")
{
    return Json::object({{"kind", kind}, {"publicId", id}, {"title", title}, {"subtitle", subtitle}, {"artworkUrl", artworkUrl}});
}

} // namespace

TEST_CASE_FIXTURE(Fixture, "a row that fails leaves the others, and an unreachable server is the reason that counts")
{
    catalog.search("tide", done);
    http.at(0).answer(500, *Json::parse(R"({"error": "internal_error", "error_description": "Boom"})"));
    answer(1, R"([{"publicId": "mira", "name": "Mira Solberg"}])");
    answer(2, "[]");
    answer(3, "[]");
    SUBCASE("a refusal")
    {
        answer(4, "[]");
        CHECK(pages.back().failure->message == "Boom");
        CHECK_FALSE(isUnreachable(*pages.back().failure));
    }
    SUBCASE("no answer")
    {
        http.at(4).fail(HttpError::Unreachable, "Connection refused");
        CHECK(pages.back().failure->message == "The server cannot be reached: Connection refused");
        CHECK(isUnreachable(*pages.back().failure));
    }
    SUBCASE("a server that starts")
    {
        http.at(4).answer(503, Json::object());
        CHECK(isUnreachable(*pages.back().failure));
    }
    CHECK(value().size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "a search has a row for each kind it finds, in the shape of its pictures")
{
    catalog.search("a&b", done);
    CHECK(target(0) == "/api/albums/?q=a%26b&limit=20&sort=title&order=asc");
    CHECK(target(1) == "/api/artists/?q=a%26b&limit=20&sort=name&order=asc");
    CHECK(target(2) == "/api/songs/?q=a%26b&limit=20&sort=title&order=asc");
    CHECK(target(3) == "/api/movies/?q=a%26b&limit=20");
    CHECK(target(4) == "/api/tv/series?q=a%26b&limit=20");
    answer(0, "[]");
    answer(1, R"([{"publicId": "abba", "name": "ABBA", "coverImage": {"url": "/api/images/abba/file"}}])");
    answer(2, R"([{"publicId": "queen", "title": "Dancing Queen", "albumId": "a"}])");
    answer(3, R"([{"publicId": "arrival", "title": "Arrival", "year": 2016, "posterUrl": "/api/images/poster/file"}])");
    answer(4, R"([{"publicId": "severance", "name": "Severance", "overview": "Work-life balance, severed.", "posterUrl": null}])");
    REQUIRE(value().size() == 4);
    CHECK(value().at(0)["items"].at(0)["artworkUrl"] == Json("/api/images/abba/file"));
    CHECK(value().at(1)["shape"] == Json("square"));
    CHECK(value().at(1)["items"].at(0)["artworkUrl"] == Json("/api/albums/a/cover?preset=small"));
    CHECK(value().at(2) == Json::object({{"id", "movies"}, {"title", "Movies"}, {"shape", "poster"},
                                         {"items", Json::array({tile("movie", "arrival", "Arrival", "2016", "/api/images/poster/file")})}}));
    CHECK(value().at(3)["shape"] == Json("poster"));
    CHECK(value().at(3)["items"] == Json::array({tile("series", "severance", "Severance", "Work-life balance, severed.")}));
}

TEST_CASE_FIXTURE(Fixture, "a result says under its name what tells it from another")
{
    catalog.search("a", done);
    answer(0, R"([{"publicId": "a", "title": "Arrival", "artists": [{"name": "ABBA"}, {"name": "Benny"}], "year": 1976, "coverImage": {"url": "/api/images/a/file"}},
                  {"publicId": "b", "title": "Best", "year": 1980}, {"publicId": "c", "title": "Collected", "type": "compilation", "coverImage": null}])");
    answer(1, R"([{"publicId": "abba", "name": "ABBA", "disambiguation": "Swedish pop group"}])");
    answer(2, R"([{"publicId": "queen", "title": "Dancing Queen", "artistName": "ABBA", "albumName": "Arrival", "albumId": "a", "length": 230.5, "available": false}])");
    answer(3, "[]");
    answer(4, "[]");
    CHECK(value().at(0)["items"] == Json::array({tile("album", "a", "Arrival", "ABBA, Benny", "/api/images/a/file"), tile("album", "b", "Best", "1980"),
                                                 tile("album", "c", "Collected", "compilation")}));
    CHECK(value().at(1)["items"].at(0) == tile("artist", "abba", "ABBA", "Swedish pop group"));
    CHECK(value().at(2)["items"].at(0) == *Json::parse(R"({"kind": "song", "publicId": "queen", "title": "Dancing Queen", "subtitle": "ABBA", "artistName": "ABBA",
        "albumName": "Arrival", "albumId": "a", "length": 230.5, "available": false, "artworkUrl": "/api/albums/a/cover?preset=small"})"));
}
