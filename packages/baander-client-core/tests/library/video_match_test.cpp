#include "baander/client/library/video_match.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

} // namespace

TEST_CASE("a review reads as what waits, where and why")
{
    Json series = json(R"({"kind": "series", "publicId": "s1", "ownerKind": "series", "ownerPublicId": "s1", "reason": "login_failed"})");
    describeVideoReview(series);
    CHECK(series["key"] == Json("series:s1"));
    CHECK(series["kindLabel"] == Json("Series"));
    CHECK(series["reasonLabel"] == Json("Provider login failed"));

    Json file = json(R"({"kind": "file", "publicId": "f1", "ownerKind": null, "ownerPublicId": null, "reason": "sunspots"})");
    describeVideoReview(file);
    CHECK(file["reasonLabel"] == Json("sunspots"));
    CHECK(file["ownerKind"] == Json("movie"));
    CHECK(file["ownerPublicId"] == Json("f1"));

    CHECK(videoMatchWords()["reasons"].size() == 13);
    CHECK(videoMatchWords()["extraKinds"].at(0) == json(R"({"value": "behind_the_scenes", "label": "behind the scenes"})"));
}

TEST_CASE("each provider has candidates or a problem")
{
    const auto found = videoCandidates(json(R"({"providers": [
        {"provider": "tvdb", "problem": null, "candidates": [{"id": "7", "title": "Dark", "year": 2017}, {"id": "8", "title": "Dark Matter", "year": null}]},
        {"provider": "tmdb", "problem": "not_configured", "candidates": [{"id": "9", "title": "Dark"}]},
        {"provider": "mine", "problem": "sunspots", "candidates": []}
    ]})"));
    REQUIRE(found);
    CHECK((*found)["providers"] == json(R"~([
        {"provider": "tvdb", "label": "TheTVDB", "problem": null, "candidates": [{"id": "7", "text": "Dark (2017)"}, {"id": "8", "text": "Dark Matter"}]},
        {"provider": "tmdb", "label": "TMDB", "problem": "This provider has no configured key.", "candidates": []},
        {"provider": "mine", "label": "mine", "problem": "The provider could not complete the request (sunspots).", "candidates": []}
    ])~"));
    CHECK(videoCandidates(Json()).error().message == "The video candidate response has no candidates.");
}

TEST_CASE("the orderings of a series")
{
    CHECK(*videoOrderings(json(R"({"view": "choices", "currentOrdering": null, "orderingProblem": "unmatched",
                                   "orderings": [{"id": "dvd", "label": "DVD"}, {"id": "aired", "label": ""}]})"))
          == json(R"({"orderings": [{"id": "dvd", "label": "DVD"}, {"id": "aired", "label": "aired"}], "current": "",
                      "problem": "Match this series before choosing an ordering."})"));
    CHECK(videoOrderings(json(R"({"view": "search"})")).error().message == "The video edit response has no orderings.");
}

TEST_CASE("an episode is told by its season and number where it has both")
{
    Json data = json(R"({"episodes": {"items": [{"title": "Pilot", "seasonNumber": 0, "episodeNumber": 2}, {"title": "Extra", "seasonNumber": 1}]}})");
    describeEpisodeChoices(data);
    CHECK(data["episodes"]["items"].at(0)["label"] == Json("S0 E2 · Pilot"));
    CHECK(data["episodes"]["items"].at(1)["label"] == Json("Extra"));
    Json files = json(R"({"episodes": null})");
    describeEpisodeChoices(files);
    CHECK(files == json(R"({"episodes": null})"));
}

TEST_CASE("a file is assigned to episodes or to a kind of extra")
{
    const auto assigned = [](const char *chosen) {
        const auto body = fileAssignment(json(chosen));
        return body ? body->dump() : body.error().message;
    };
    CHECK(assigned(R"({"ownerKind": "movie", "assignment": "trailer", "episodePublicIds": ["e1"]})") == R"({"extraKind":"trailer"})");
    CHECK(assigned(R"({"ownerKind": "series", "assignment": "episodes", "episodePublicIds": ["e1", "e2"], "episodesShown": true})")
          == R"({"episodePublicIds":["e1","e2"]})");
    CHECK(assigned(R"({"ownerKind": "series", "assignment": ""})") == "Choose an assignment.");
    CHECK(assigned(R"({"ownerKind": "movie", "assignment": "episodes", "episodePublicIds": ["e1"], "episodesShown": true})")
          == "Only series files can be assigned to episodes.");
    CHECK(assigned(R"({"ownerKind": "series", "assignment": "episodes", "episodePublicIds": [], "episodesShown": true})") == "Select at least one episode.");
    CHECK(assigned(R"({"ownerKind": "series", "assignment": "episodes", "episodePublicIds": ["e1"]})")
          == "Episodes must load before saving the assignment.");
}
