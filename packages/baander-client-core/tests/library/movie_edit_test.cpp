#include "baander/client/library/movie_edit.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

const Json kMovie = json(R"({"publicId": "m1", "title": "Dune", "year": 1984, "rating": 6.5, "runtime": 137, "originalLanguage": "en",
                            "releaseDate": "1984-12-14", "summary": "Sand.", "tagline": null, "lockedFields": ["title"]})");

/** What the form asks for, or why it does not. */
std::string changes(const char *edited)
{
    const auto changes = movieChanges(kMovie, json(edited));
    return changes ? changes->dump() : changes.error().message;
}

} // namespace

TEST_CASE("a movie's request has the changed fields, and the emptied ones by name")
{
    CHECK(changes(R"({"title": " Dune ", "year": "1984", "rating": "6.5", "tagline": "", "overview": " "})") == "{}");
    CHECK(changes(R"({"title": "Dune: Part One", "year": " 2021 ", "runtime": "137", "rating": "8"})")
          == R"~({"rating":8,"title":"Dune: Part One","year":2021})~");
    CHECK(changes(R"({"title": "Dune", "year": "", "summary": " ", "tagline": "Fear is the mind-killer."})")
          == R"({"clearFields":["year","summary"],"tagline":"Fear is the mind-killer."})");
}

TEST_CASE("a text that is no value of its field is refused in words")
{
    CHECK(changes(R"({"title": " "})") == "Title cannot be empty.");
    CHECK(changes(R"({"year": "19x4"})") == "Year must be a whole number.");
    CHECK(changes(R"({"year": "-5"})") == "Year must be a whole number.");
    CHECK(changes(R"({"runtime": "1.5"})") == "Runtime must be a whole number of minutes.");
    for (const char *rating : {"11", "10.01", "-1", ".", "7,5", "1.2.3", "seven"}) {
        CAPTURE(rating);
        const auto refused = movieChanges(kMovie, Json::object({{"rating", rating}}));
        CHECK((refused ? "" : refused.error().message) == "Rating must be a number from 0 to 10.");
    }
    for (const char *date : {"2021-02-29", "2021-13-01", "2021-1-01", "21-01-01", "2021/01/01", "2021-01-001", "2021-+1-01"}) {
        CAPTURE(date);
        const auto refused = movieChanges(kMovie, Json::object({{"releaseDate", date}}));
        CHECK((refused ? "" : refused.error().message) == "Release date must be a valid YYYY-MM-DD date.");
    }
}

TEST_CASE("a rating and a date are read as a person writes them")
{
    CHECK(changes(R"({"rating": ".5"})") == R"({"rating":0.5})");
    CHECK(changes(R"({"rating": "07."})") == R"({"rating":7})");
    CHECK(changes(R"({"rating": "10.0"})") == R"({"rating":10})");
    CHECK(changes(R"({"rating": "0"})") == R"({"rating":0})");
    CHECK(changes(R"({"releaseDate": "2024-02-29"})") == R"({"releaseDate":"2024-02-29"})");
}

TEST_CASE("a picture that a person chose or removed is protected")
{
    const Json chosen = withArtwork(kMovie, "poster", "/api/images/movie/m1");
    CHECK(chosen["posterUrl"] == Json("/api/images/movie/m1"));
    CHECK(chosen["lockedFields"] == json(R"(["title", "posterUrl"])"));
    const Json removed = withArtwork(chosen, "poster", {});
    CHECK(removed["posterUrl"].isNull());
    CHECK(removed["lockedFields"].size() == 2);
    CHECK(withArtwork(Json::object(), "backdrop", {})["lockedFields"] == json(R"(["backdropUrl"])"));
}
