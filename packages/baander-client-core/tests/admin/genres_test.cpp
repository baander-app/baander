#include "baander/client/admin/genres.h"

#include "support/print.h"

#include <algorithm>
#include <string>
#include <vector>

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

/** Each genre as its ID and depth, from the top of the tree on. */
std::string tree(const char *genres)
{
    Json::Array described = describeGenres(json(genres).items());
    std::ranges::sort(described, {}, [](const Json &genre) { return genre["treePlace"].integer(); });
    std::string text;
    for (const Json &genre : described) text += genre["publicId"].string() + genre["depth"].dump() + ' ';
    return text;
}

} // namespace

TEST_CASE("a genre without a parent or a MusicBrainz ID says so")
{
    CHECK(genreEntry(json(R"({"name": " Pop ", "slug": " pop ", "parentId": "", "mbid": " "})"))
          == json(R"({"name": "Pop", "slug": "pop", "parentId": null, "mbid": null})"));
    CHECK(genreEntry(json(R"({"name": "Pop", "slug": "pop", "parentId": "g", "mbid": " m "})"))
          == json(R"({"name": "Pop", "slug": "pop", "parentId": "g", "mbid": "m"})"));
    CHECK(genreEntry(json(R"({"name": " ", "slug": "pop"})")).error().message == "Name and slug are required.");
    CHECK(genreEntry(json(R"({"name": "Pop", "slug": ""})")).error().message == "Name and slug are required.");
}

TEST_CASE("a tree has every genre directly before its children")
{
    CHECK(tree(R"([{"publicId": "punk", "parentId": "rock"}, {"publicId": "jazz", "parentId": null}, {"publicId": "oi", "parentId": "punk"},
        {"publicId": "rock"}, {"publicId": "metal", "parentId": "rock"}, {"publicId": "lost", "parentId": "gone"}])")
          == "jazz0 rock0 punk1 oi2 metal1 lost0 ");
}

TEST_CASE("genres that name only each other as parents come last")
{
    CHECK(tree(R"([{"publicId": "x", "parentId": "y"}, {"publicId": "y", "parentId": "x"}, {"publicId": "self", "parentId": "self"},
        {"publicId": "jazz"}])") == "jazz0 x0 y1 self0 ");
}

TEST_CASE("the list keeps the order of the server and names the parents")
{
    const Json::Array genres = describeGenres(json(R"([{"publicId": "punk", "name": "Punk", "slug": "punk", "parentId": "rock", "mbid": "1234567890"},
        {"publicId": "rock", "name": "Rock", "slug": "rock", "mbid": null}])").items());
    CHECK(genres[0]["detailText"] == Json("punk · 12345678... · Rock"));
    CHECK(genres[1]["detailText"] == Json("rock · - · -"));
}
