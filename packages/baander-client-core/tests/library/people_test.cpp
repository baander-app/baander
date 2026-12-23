#include "baander/client/library/people.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

Json profile(const char *json)
{
    Json person = *Json::parse(json);
    describeProfile(person);
    return person;
}

} // namespace

TEST_CASE("a profile lists what is known of a person's life")
{
    const Json alive = profile(R"({"birthDate": "1974-08-20", "age": 52, "birthplace": "Vicenza", "sex": "female", "gender": "woman", "aliases": ["Amy", "A. Adams"]})");
    CHECK(alive["facts"] == *Json::parse(R"([{"label": "Born", "value": "1974-08-20"}, {"label": "Age", "value": "52"}, {"label": "Birthplace", "value": "Vicenza"},
        {"label": "Sex", "value": "female"}, {"label": "Gender", "value": "woman"}, {"label": "Also known as", "value": "Amy, A. Adams"}])"));
    CHECK(profile(R"({"isDeceased": true, "age": 80})")["facts"]
          == *Json::parse(R"([{"label": "Died", "value": "Date unknown"}, {"label": "Age at death", "value": "80"}])"));
    CHECK(profile(R"({"deathDate": "2020-01-02", "isDeceased": true})")["facts"] == *Json::parse(R"([{"label": "Died", "value": "2020-01-02"}])"));
}

TEST_CASE("a profile opens at the first kind of work the person has")
{
    const Json person = profile(R"({"movieCount": 0, "seriesCount": 0, "episodeCount": 2, "songCount": 1})");
    CHECK(person["creditKind"] == Json("episode"));
    CHECK(person["creditKinds"] == *Json::parse(R"json([{"key": "movie", "label": "Movies (0)"}, {"key": "series", "label": "TV series (0)"},
        {"key": "episode", "label": "Episodes (2)"}, {"key": "song", "label": "Songs (1)"}, {"key": "album", "label": "Albums (0)"}])json"));
    CHECK(person["countText"] == Json("0 movies"));
    CHECK(profile("{}")["creditKind"] == Json("movie"));
}

TEST_CASE("a work names every part of the person")
{
    Json work = *Json::parse(R"({"title": "Arrival", "roles": [{"job": "Actor", "characterName": "Louise"}, {"job": "Producer"}]})");
    describeWork(work);
    CHECK(work["roleLine"] == Json("Actor as Louise · Producer"));
}
