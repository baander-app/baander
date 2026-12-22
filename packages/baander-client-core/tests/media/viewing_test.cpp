#include "baander/client/media/viewing.h"

#include "support/print.h"

#include <doctest/doctest.h>

#include <cmath>

using namespace baander::client;

namespace {

const Series kSeverance = *readSeries(*Json::parse(R"({
    "publicId": "series-severance", "name": "Severance", "overview": "Work-life balance, severed.",
    "posterUrl": "/api/tv/series/severance/poster", "libraryPublicId": "library-tv", "metadataSource": "tvdb", "unseasonedCount": 2,
    "seasons": [
        {"publicId": "season-3", "number": 3, "name": "Season 3", "ownedCount": 10, "totalCount": 10, "watchedCount": 0},
        {"publicId": "season-1", "number": 1, "name": "Season 1", "ownedCount": 9, "totalCount": 9, "watchedCount": 9},
        {"publicId": "season-2", "number": 2, "name": null, "ownedCount": 10, "totalCount": 10, "watchedCount": 4},
        {"number": 4}
    ]
})"));

} // namespace

TEST_CASE("a viewing row needs a known kind, a title and a video")
{
    const Json row = *Json::parse(R"({
        "titleKind": "episode", "titleId": "episode-pilot", "videoId": "video-pilot", "title": "Pilot", "posterUrl": null,
        "seriesTitle": "Severance", "seasonNumber": 2, "episodeNumber": 3, "positionSeconds": 42.4,
        "lastPlayedAt": null, "expiresAt": "2026-12-18T20:00:00Z"
    })");
    const auto item = readViewingItem(row);
    REQUIRE(item);
    CHECK(item->seriesTitle == "Severance");
    CHECK(item->positionSeconds == 42.4);
    CHECK_FALSE(item->lastPlayedAt);
    CHECK(item->expiresAt == parseIsoTime("2026-12-18T20:00:00Z"));
    CHECK(episodeLabel(item->seasonNumber, item->episodeNumber) == "S02 E03");

    CHECK_FALSE(readViewingItem(Json(row).set("titleKind", "unknown")));
    CHECK_FALSE(readViewingItem(Json(row).set("titleId", "")));
    CHECK_FALSE(readViewingItem(Json(row).set("videoId", nullptr)));
    CHECK_FALSE(readViewingItem({}));
}

TEST_CASE("a movie continues where its default version stopped")
{
    auto movie = readMovie(*Json::parse(R"({
        "publicId": "movie-arrival", "title": "Arrival", "year": 2016, "summary": "Short summary", "runtime": 116, "rating": 7.6,
        "genres": [{"slug": "sci-fi", "name": "Science Fiction"}, {"slug": "nameless"}],
        "videos": [
            {"publicId": "video-other", "duration": 6900, "positionSeconds": null},
            {"publicId": "video-main", "duration": 6960, "positionSeconds": 4321,
             "source": {"kind": "disc", "format": "bluray", "menu": true, "playable": false, "unavailableReason": "encrypted"}}
        ],
        "defaultVideoPublicId": "video-main", "watched": false, "progress": 0.62
    })"));
    REQUIRE(movie);
    CHECK(movie->year == 2016);
    CHECK(movie->runtime == 116);
    CHECK(movie->genres == std::vector<Genre>{{.slug = "sci-fi", .name = "Science Fiction"}});
    REQUIRE(movie->videos.size() == 2);
    CHECK(movie->videos[0].playable);
    CHECK(movie->videos[1].sourceKind == "disc");
    CHECK(movie->videos[1].discFormat == "bluray");
    CHECK(movie->videos[1].hasDiscMenu);
    CHECK_FALSE(movie->videos[1].playable);
    CHECK(movie->videos[1].unavailableReason == "encrypted");

    CHECK(defaultVideo(movie->defaultVideoPublicId, movie->videos)->publicId == "video-main");
    CHECK(resumePosition(movie->defaultVideoPublicId, movie->videos) == 4321);
    CHECK(defaultVideo("video-gone", movie->videos)->publicId == "video-other");
    CHECK(resumePosition("video-gone", movie->videos) == 0);
    CHECK(defaultVideo("video-main", {}) == nullptr);
    CHECK(resumePosition("video-main", {}) == 0);

    CHECK_FALSE(readMovie(Json::object({{"title", "Without an id"}})));
}

TEST_CASE("a credit has the person's part")
{
    const auto credit = readCredit(*Json::parse(R"({"publicId": "credit-1", "personPublicId": "person-1", "name": "Amy Adams",
        "profileUrl": "/api/people/1/profile", "role": {"role": "cast", "job": "Actor", "characterName": "Louise Banks", "department": "Acting"}})"));
    CHECK(credit == Credit{.publicId = "credit-1", .personPublicId = "person-1", .name = "Amy Adams", .profileUrl = "/api/people/1/profile",
                           .role = "cast", .job = "Actor", .characterName = "Louise Banks", .department = "Acting"});
    CHECK_FALSE(readCredit(Json::object({{"publicId", "credit-2"}})));
}

TEST_CASE("a series opens on the season of the episode to watch next")
{
    REQUIRE(kSeverance.seasons.size() == 3);
    ViewingItem next;
    next.titleKind = "episode";
    next.seasonNumber = 2;
    CHECK(openingSeason(kSeverance, next) == "season-2");
    CHECK(openingSeason(kSeverance, std::nullopt) == "season-1");
    next.seasonNumber = 7;
    CHECK(openingSeason(kSeverance, next) == "season-1");

    Series specials;
    specials.seasons = {{.publicId = "season-0", .number = 0, .name = "Specials"}};
    CHECK(openingSeason(specials, std::nullopt) == "season-0");
    specials.unseasonedCount = 3;
    CHECK(openingSeason(specials, std::nullopt) == kUnseasoned);
    CHECK(openingSeason({}, std::nullopt).empty());
}

TEST_CASE("a season's tab shows its episodes")
{
    const std::vector<Episode> episodes{
        *readEpisode(*Json::parse(R"({"publicId": "ep-1", "seasonNumber": 1, "episodeNumber": 1, "seasonPublicId": "season-1", "watched": true})")),
        *readEpisode(*Json::parse(R"({"publicId": "ep-5", "seasonNumber": 2, "episodeNumber": 5, "seasonPublicId": "season-2",
            "defaultVideoPublicId": "video-ep-5", "videos": [{"publicId": "video-ep-5", "duration": 2800, "positionSeconds": 1200}]})")),
        *readEpisode(*Json::parse(R"({"publicId": "ep-special", "seasonNumber": null, "seasonPublicId": null, "absoluteNumber": 14, "videos": []})")),
    };
    const auto second = episodesOfSeason(episodes, "season-2");
    REQUIRE(second.size() == 1);
    CHECK(second[0].publicId == "ep-5");
    CHECK(resumePosition(second[0].defaultVideoPublicId, second[0].videos) == 1200);
    const auto unseasoned = episodesOfSeason(episodes, kUnseasoned);
    REQUIRE(unseasoned.size() == 1);
    CHECK(unseasoned[0].publicId == "ep-special");
    CHECK(episodesOfSeason(episodes, "") == episodes);
    CHECK_FALSE(readEpisode(Json::object({{"name", "Without an id"}})));
}

TEST_CASE("an episode's label has the numbers it has")
{
    CHECK(episodeLabel(2, 5) == "S02 E05");
    CHECK(episodeLabel(12, 105, 200) == "S12 E105");
    CHECK(episodeLabel(2, {}) == "S02");
    CHECK(episodeLabel({}, 5) == "E05");
    CHECK(episodeLabel({}, {}, 14) == "Episode 14");
    CHECK(episodeLabel({}, {}).empty());
}

TEST_CASE("a duration has hours from one hour on")
{
    CHECK(mediaDuration(0) == "00:00");
    CHECK(mediaDuration(89.6) == "01:30");
    CHECK(mediaDuration(2525) == "42:05");
    CHECK(mediaDuration(3599.7) == "01:00:00");
    CHECK(mediaDuration(3661) == "01:01:01");
    CHECK(mediaDuration(-1) == "—");
    CHECK(mediaDuration(std::nan("")) == "—");
}
