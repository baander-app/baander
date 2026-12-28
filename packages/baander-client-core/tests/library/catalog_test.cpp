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

TEST_CASE_FIXTURE(Fixture, "the start page has the rows with something in them")
{
    catalog.home(done);
    CHECK(target(0) == "/api/user/recent?mediaType=music&limit=20");
    CHECK(target(1) == "/api/albums/?sort=added&order=desc&limit=20");
    CHECK(target(2) == "/api/user/albums/not-played");
    CHECK(target(3) == "/api/user/albums/loved?page=1&limit=20");
    answer(3, R"([{"publicId": "arrival", "title": "Arrival", "year": 1976, "type": "album"}])");
    answer(1, "[]");
    answer(0, R"([
        {"publicId": "row-1", "albumPublicId": "arrival", "albumTitle": "Arrival", "songPublicId": "queen", "songTitle": "Dancing Queen", "artistName": "ABBA",
         "coverImage": {"url": "/api/images/cover"}},
        {"publicId": "row-2", "songPublicId": "loose", "songTitle": "Loose"}
    ])");
    CHECK(pages.empty());
    answer(2, "[]");
    REQUIRE(pages.size() == 1);
    CHECK_FALSE(pages[0].failure);
    REQUIRE(value().size() == 2);
    CHECK(value().at(0)["id"] == Json("recentlyPlayed"));
    CHECK(value().at(0)["title"] == Json("Recently played"));
    CHECK(value().at(0)["items"].at(0)
          == tile("album", "arrival", "Dancing Queen", "ABBA", "/api/images/cover").set("albumId", "arrival").set("songId", "queen"));
    CHECK(value().at(0)["shape"] == Json("square"));
    CHECK(value().at(0)["items"].at(1)["kind"] == Json("song"));
    CHECK(value().at(0)["items"].at(1)["publicId"] == Json("loose"));
    CHECK(value().at(1)["items"] == Json::array({tile("album", "arrival", "Arrival", "1976")}));
}

TEST_CASE_FIXTURE(Fixture, "a row that fails leaves the others, and an unreachable server is the reason that counts")
{
    catalog.home(done);
    http.at(0).answer(500, *Json::parse(R"({"error": "internal_error", "error_description": "Boom"})"));
    answer(1, R"([{"publicId": "arrival", "title": "Arrival"}])");
    answer(2, "[]");
    SUBCASE("a refusal")
    {
        answer(3, "[]");
        CHECK(pages.back().failure->message == "Boom");
        CHECK_FALSE(isUnreachable(*pages.back().failure));
    }
    SUBCASE("no answer")
    {
        http.at(3).fail(HttpError::Unreachable, "Connection refused");
        CHECK(pages.back().failure->message == "The server cannot be reached: Connection refused");
        CHECK(isUnreachable(*pages.back().failure));
    }
    SUBCASE("a server that starts")
    {
        http.at(3).answer(503, Json::object());
        CHECK(isUnreachable(*pages.back().failure));
    }
    CHECK(value().size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "a grid says under a name what tells it from another")
{
    catalog.grid("albums", done);
    CHECK(target(0) == "/api/albums/?sort=title&order=asc&limit=100");
    answer(0, R"([{"publicId": "a", "title": "Arrival", "artists": [{"name": "ABBA"}, {"name": "Benny"}], "year": 1976, "coverImage": {"url": "/api/images/a/file"}},
                  {"publicId": "b", "title": "Best", "type": "compilation", "coverImage": null}])");
    CHECK(value() == Json::array({tile("album", "a", "Arrival", "ABBA, Benny", "/api/images/a/file"), tile("album", "b", "Best", "compilation")}));

    catalog.grid("artists", done);
    CHECK(target(1) == "/api/artists/?sort=name&order=asc&limit=100");
    answer(1, R"([{"publicId": "abba", "name": "ABBA", "disambiguation": "Swedish pop group", "type": "Group"}, {"publicId": "x", "name": "X", "type": "person"}])");
    CHECK(value() == Json::array({tile("artist", "abba", "ABBA", "Swedish pop group"), tile("artist", "x", "X", "")}));

    catalog.grid("playlists", done);
    CHECK(target(2) == "/api/playlists/?limit=100&offset=0");
    answer(2, R"([{"publicId": "road", "name": "Road Trip", "description": "Drive music", "coverImages": [{"url": "/1"}, {"url": "/2"}, {"url": "/3"}, {"url": "/4"}]},
                  {"publicId": "one", "name": "One", "songCount": 1, "coverImages": [{"url": "/1"}, {"url": "/2"}]}, {"publicId": "none", "name": "None"}])");
    CHECK(value() == Json::array({
        tile("playlist", "road", "Road Trip", "Drive music", "/1").set("artworkUrls", Json::array({"/1", "/2", "/3", "/4"})),
        tile("playlist", "one", "One", "1 song", "/1").set("artworkUrls", Json::array({"/1"})),
        tile("playlist", "none", "None", "0 songs").set("artworkUrls", Json::array()),
    }));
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

TEST_CASE_FIXTURE(Fixture, "an album, a playlist and a song open with their tracks")
{
    catalog.item("album", "a/b", done);
    CHECK(target(0) == "/api/albums/a%2Fb");
    answer(0, R"({"title": "Arrival", "year": 1976, "label": "Polar", "coverImage": {"url": "/api/images/cover"},
                  "songs": [{"publicId": "queen", "title": "Dancing Queen", "albumName": "Arrival", "albumId": "a", "length": 230.5, "available": false}]})");
    CHECK(value()["subtitle"] == Json("1976"));
    CHECK(value()["description"] == Json("Polar"));
    CHECK(value()["artworkUrls"] == Json::array({"/api/images/cover"}));
    CHECK(value()["tracks"].at(0) == *Json::parse(R"({"kind": "song", "publicId": "queen", "title": "Dancing Queen", "subtitle": "Arrival", "artistName": "",
        "albumName": "Arrival", "albumId": "a", "length": 230.5, "available": false, "artworkUrl": "/api/images/cover"})"));

    catalog.item("playlist", "road", done);
    CHECK(target(1) == "/api/playlists/road");
    answer(1, R"({"name": "Road Trip", "description": "Drive music", "songs": [{"publicId": "one", "albumId": "a"}, {"publicId": "two"}],
                  "coverImages": [{"url": "/1"}, {"url": "/2"}, {"url": "/3"}, {"url": "/4"}]})");
    CHECK(value()["artworkUrls"] == Json::array({"/1", "/2", "/3", "/4"}));
    CHECK(value()["tracks"].at(0)["artworkUrl"] == Json("/api/albums/a/cover?preset=small"));
    CHECK(value()["tracks"].at(1)["artworkUrl"] == Json(""));
    CHECK(value()["title"] == Json("Road Trip"));
    CHECK(value()["subtitle"] == Json("2 songs"));

    catalog.item("song", "queen", done);
    CHECK(target(2) == "/api/songs/queen");
    answer(2, R"({"publicId": "queen", "title": "Dancing Queen", "artistName": "ABBA", "albumName": "Arrival", "albumId": "a"})");
    CHECK(value()["artworkUrls"] == Json::array({"/api/albums/a/cover?preset=small"}));
    CHECK(value()["subtitle"] == Json("ABBA"));
    CHECK(value()["description"] == Json("Arrival"));
    CHECK(value()["tracks"].size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "no song asks for the cover of an album that has none")
{
    catalog.item("album", "a", done);
    answer(0, R"({"title": "Arrival", "coverImage": null, "songs": [{"publicId": "queen", "title": "Dancing Queen", "albumId": "a"}]})");
    CHECK(value()["artworkUrls"] == Json::array());
    CHECK(value()["tracks"].at(0)["artworkUrl"] == Json(""));
}

TEST_CASE_FIXTURE(Fixture, "an artist opens with the albums and songs, or not at all")
{
    catalog.item("artist", "abba", done);
    CHECK(target(0) == "/api/artists/abba");
    CHECK(target(1) == "/api/albums/?artistId=abba&limit=100&sort=title&order=asc");
    CHECK(target(2) == "/api/songs/?artistId=abba&limit=100&sort=title&order=asc");
    answer(0, R"({"publicId": "abba", "name": "ABBA", "type": "group", "coverImage": {"url": "/api/images/abba/file"}})");
    answer(1, R"([{"publicId": "arrival", "title": "Arrival"}])");
    SUBCASE("all three")
    {
        answer(2, R"([{"publicId": "queen", "title": "Dancing Queen"}])");
        CHECK(value()["title"] == Json("ABBA"));
        CHECK(value()["subtitle"] == Json("Artist"));
        CHECK(value()["artworkUrls"] == Json::array({"/api/images/abba/file"}));
        CHECK(value()["albums"].at(0)["title"] == Json("Arrival"));
        CHECK(value()["tracks"].at(0)["title"] == Json("Dancing Queen"));
    }
    SUBCASE("without the songs")
    {
        http.at(2).answer(404, Json::object());
        CHECK(value().isNull());
        CHECK(pages.back().failure->status == 404);
    }
}
