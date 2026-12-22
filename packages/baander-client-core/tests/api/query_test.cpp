#include "baander/client/api/query.h"

#include <doctest/doctest.h>

using namespace baander::client;

TEST_CASE("members become parameters")
{
    CHECK(withQuery("/api/albums", Json::object()) == "/api/albums");
    CHECK(withQuery("/api/albums", Json::object({{"page", 2}, {"search", "Bånd & co"}, {"own", true}, {"score", 0.5}}))
          == "/api/albums?own=true&page=2&score=0.5&search=B%C3%A5nd%20%26%20co");
    CHECK(withQuery("/api/albums?sort=name", Json::object({{"page", 1}})) == "/api/albums?sort=name&page=1");
}

TEST_CASE("a list repeats its name, null is left out and an empty text stays")
{
    CHECK(withQuery("/p", Json::object({{"ids", Json::array({1, nullptr, 2})}, {"none", nullptr}, {"text", ""}}))
          == "/p?ids=1&ids=2&text=");
    CHECK(withQuery("/p", Json::object({{"ids", Json::array()}})) == "/p");
}
