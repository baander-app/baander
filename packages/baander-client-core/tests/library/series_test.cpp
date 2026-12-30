#include "baander/client/library/series.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

constexpr const char *kSeverance = R"({
    "publicId": "severance", "name": "Severance", "unseasonedCount": 2,
    "seasons": [
        {"publicId": "season-0", "number": 0, "name": "Extras", "ownedCount": 1, "totalCount": 4},
        {"publicId": "season-3", "number": 3, "name": "Season 3", "ownedCount": 10, "totalCount": 10},
        {"publicId": "season-1", "number": 1, "name": "The first", "ownedCount": 0, "totalCount": 9},
        {"publicId": "season-2", "number": 2, "name": null, "ownedCount": 10, "totalCount": 10}
    ]
})";

Series severance() { return *readSeries(*Json::parse(kSeverance)); }

ViewingItem nextIn(int season)
{
    return {.titleKind = "episode", .titleId = "ep-next", .seriesTitle = "Severance", .seasonNumber = season};
}

std::vector<std::string> keysOf(const Series &series)
{
    std::vector<std::string> keys;
    for (const SeasonTab &tab : seasonTabs(series)) keys.push_back(tab.key);
    return keys;
}

Json described(const char *json)
{
    Json row = *Json::parse(json);
    describeEpisode(row);
    return row;
}

} // namespace

TEST_CASE("season 0 is Specials whatever its name")
{
    CHECK(seasonName(0) == "Specials");
    CHECK(seasonName(0, "Season 0") == "Specials");
    CHECK(seasonName(0, "Unseasoned") == "Specials");
    CHECK(seasonName(2) == "Season 2");
    CHECK(seasonName(2, "The second") == "The second");
}

TEST_CASE("the numbered seasons stand beside each other in their order")
{
    const Series series = severance();
    CHECK(seasonsBeside(series, "season-1") == SeasonsBeside{.before = "", .after = "season-2"});
    CHECK(seasonsBeside(series, "season-2") == SeasonsBeside{.before = "season-1", .after = "season-3"});
    CHECK(seasonsBeside(series, "season-3") == SeasonsBeside{.before = "season-2", .after = ""});
    for (const char *other : {"season-0", "unseasoned", "season-9"}) CHECK(seasonsBeside(series, other) == SeasonsBeside());
}

TEST_CASE("the tabs have the numbered seasons first and the specials last")
{
    Series series = severance();
    CHECK(keysOf(series) == std::vector<std::string>{"season-1", "season-2", "season-3", "unseasoned", "season-0"});
    series.unseasonedCount = 0;
    CHECK(keysOf(series) == std::vector<std::string>{"season-1", "season-2", "season-3", "season-0"});
    series.seasons.erase(series.seasons.begin());
    series.unseasonedCount = 1;
    CHECK(keysOf(series) == std::vector<std::string>{"season-1", "season-2", "season-3", "unseasoned"});
    CHECK(seasonTabs(series).back() == SeasonTab{.key = "unseasoned", .label = "Unseasoned", .ownedCount = 1, .totalCount = 1});
}

TEST_CASE("a series opens at the season of the next episode, else at the first numbered one")
{
    const Series series = severance();
    CHECK(openingSeason(series, nextIn(2)) == "season-2");
    CHECK(openingSeason(series, nextIn(0)) == "season-0");
    CHECK(openingSeason(series, std::nullopt) == "season-1");
    CHECK(openingSeason(series, nextIn(7)) == "season-1");
    CHECK(openingSeason(series, ViewingItem{.titleKind = "episode"}) == kUnseasoned);

    Series specials;
    specials.seasons = {{.publicId = "season-0", .number = 0, .name = "Specials"}};
    CHECK(openingSeason(specials, std::nullopt) == "season-0");
    specials.unseasonedCount = 3;
    CHECK(openingSeason(specials, std::nullopt) == kUnseasoned);
    CHECK(openingSeason({}, std::nullopt).empty());
}

TEST_CASE("a tab plays the next episode, else its first unwatched one, else its first")
{
    std::vector<Episode> episodes{
        {.publicId = "ep-1", .seasonPublicId = "season-1", .watched = true},
        {.publicId = "ep-2", .seasonPublicId = "season-1"},
        {.publicId = "ep-next", .seasonPublicId = "season-1"},
        {.publicId = "ep-loose"},
    };
    CHECK(episodeToPlay(episodes, "season-1", nextIn(1))->publicId == "ep-next");
    CHECK(episodeToPlay(episodes, "season-1", std::nullopt)->publicId == "ep-2");
    CHECK(episodeToPlay(episodes, kUnseasoned, nextIn(1))->publicId == "ep-loose");
    CHECK(episodeToPlay(episodes, "season-2", nextIn(1)) == nullptr);
    for (Episode &episode : episodes) episode.watched = true;
    CHECK(episodeToPlay(episodes, "season-1", std::nullopt)->publicId == "ep-1");
}

TEST_CASE("a series counts what the library has of it")
{
    Json series = *Json::parse(kSeverance);
    describeSeries(series);
    CHECK(series["episodeCountText"] == Json("23 episodes"));
    CHECK(series["seasonCountText"] == Json("3 seasons"));
    CHECK(series["tabs"].at(1) == *Json::parse(R"({"key": "season-2", "label": "Season 2", "number": 2, "ownedCount": 10, "countText": "10 of 10 episodes"})"));

    Json loose = *Json::parse(R"({"publicId": "s", "unseasonedCount": 1})");
    describeSeries(loose);
    CHECK(loose["episodeCountText"] == Json("1 episode"));
    CHECK(loose["seasonCountText"] == Json("Specials"));
    Json empty = *Json::parse(R"({"publicId": "s"})");
    describeSeries(empty);
    CHECK(empty["episodeCountText"] == Json(""));
    CHECK(empty["seasonCountText"] == Json(""));
}

TEST_CASE("the episodes of a series say where it opens and what each tab plays")
{
    Json series = *Json::parse(kSeverance);
    describeSeries(series);
    const Json episodes = *Json::parse(R"([
        {"publicId": "one", "seasonPublicId": "season-2", "watched": true},
        {"publicId": "two", "seasonPublicId": "season-2"},
        {"publicId": "three", "seasonPublicId": "season-3"},
        {"publicId": "loose"}
    ])");
    const Json upNext = *Json::parse(R"([
        {"titleKind": "episode", "titleId": "of-another", "videoId": "v", "seasonNumber": 1},
        {"titleKind": "episode", "titleId": "three", "videoId": "v", "seasonNumber": 3}
    ])");
    const auto playsIn = [&](std::size_t tab) { return series["tabs"].at(tab)["playsEpisodeId"].string(); };
    describeEpisodesOf(series, episodes.items(), upNext.items());
    CHECK(series["nextEpisode"]["titleId"] == Json("three"));
    CHECK(series["opensAt"] == Json("season-3"));
    CHECK(series["playsEpisodeId"] == Json("three"));
    CHECK(playsIn(0).empty());
    CHECK(playsIn(1) == "two");
    CHECK(playsIn(2) == "three");
    CHECK(playsIn(3) == "loose");

    describeEpisodesOf(series, episodes.items(), {});
    CHECK(series["nextEpisode"].isNull());
    CHECK(series["opensAt"] == Json("season-1"));
    CHECK(series["playsEpisodeId"] == Json(""));
}

TEST_CASE("an episode says its number, or its day without one")
{
    const Json troy = described(R"({"publicId": "ep-5", "name": "Troy", "seriesName": "Severance", "seasonNumber": 2, "episodeNumber": 5, "seasonPublicId": "season-2",
        "airDate": "2025-03-07", "defaultVideoPublicId": "video", "videos": [{"publicId": "video", "positionSeconds": 1200}]})");
    CHECK(troy["displayName"] == Json("Troy"));
    CHECK(troy["label"] == Json("S02 E05"));
    CHECK(troy["numberText"] == Json("Episode 5"));
    CHECK(troy["placeLine"] == Json("Season 2 · Episode 5"));
    CHECK(troy["stateText"] == Json("Resume at 20:00"));
    CHECK(troy["seasonKey"] == Json("season-2"));
    CHECK(troy["playsVideoId"] == Json("video"));
    CHECK(troy["fileName"] == Json("Severance · S02 E05 · Troy"));

    const Json special = described(R"({"publicId": "ep", "seriesName": "Severance", "seasonNumber": 0, "airDate": "2025-03-07"})");
    CHECK(special["displayName"] == Json("2025-03-07"));
    CHECK(special["placeLine"] == Json("Specials · 2025-03-07"));
    CHECK(special["stateText"] == Json("2025-03-07"));
    CHECK(special["seasonKey"] == Json(kUnseasoned));
    CHECK(special["fileName"] == Json("Severance · 2025-03-07"));

    CHECK(described(R"({"publicId": "ep", "absoluteNumber": 14, "progress": 0.5})")["displayName"] == Json("Episode 14"));
    CHECK(described(R"({"publicId": "ep", "progress": 0.5})")["stateText"] == Json("In progress"));
    CHECK(described(R"({"publicId": "ep", "progress": 1, "watched": true})")["stateText"] == Json("Watched"));
    CHECK(described(R"({"publicId": "ep"})")["displayName"] == Json("Episode"));
}
