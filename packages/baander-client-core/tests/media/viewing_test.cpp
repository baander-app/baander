#include "baander/client/media/viewing.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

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
    CHECK(item->seasonNumber == 2);
    CHECK(item->episodeNumber == 3);

    CHECK_FALSE(readViewingItem(Json(row).set("titleKind", "unknown")));
    CHECK_FALSE(readViewingItem(Json(row).set("titleId", "")));
    CHECK_FALSE(readViewingItem(Json(row).set("videoId", nullptr)));
    CHECK_FALSE(readViewingItem({}));
}

TEST_CASE("a movie has its versions")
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

TEST_CASE("a series and its episodes need an id")
{
    const auto series = readSeries(*Json::parse(R"({"publicId": "severance", "name": "Severance", "unseasonedCount": 2, "seasons": [
        {"publicId": "season-1", "number": 1, "name": "Season 1", "ownedCount": 9, "totalCount": 10, "watchedCount": 8}, {"number": 4}]})"));
    REQUIRE(series);
    CHECK(series->unseasonedCount == 2);
    CHECK(series->seasons == std::vector<Season>{{.publicId = "season-1", .number = 1, .name = "Season 1", .ownedCount = 9, .totalCount = 10, .watchedCount = 8}});
    CHECK_FALSE(readSeries(Json::object({{"name", "Without an id"}})));

    const auto episode = readEpisode(*Json::parse(R"({"publicId": "ep-5", "seasonNumber": 2, "episodeNumber": 5, "seasonPublicId": "season-2",
        "videos": [{"publicId": "video-ep-5", "duration": 2800, "positionSeconds": 1200}]})"));
    REQUIRE(episode);
    CHECK(episode->seasonPublicId == "season-2");
    CHECK(episode->videos.at(0).positionSeconds == 1200);
    CHECK_FALSE(readEpisode(Json::object({{"name", "Without an id"}})));
}

TEST_CASE("what was read is written with the server's members")
{
    const ViewingItem item{.titleKind = "episode", .titleId = "e", .videoId = "v", .title = "Pilot", .seasonNumber = 2, .positionSeconds = 42.4,
                           .lastPlayedAt = parseIsoTime("2026-12-18T20:00:00Z")};
    CHECK(readViewingItem(toJson(item)) == item);
    CHECK(toJson(item)["lastPlayedAt"].string() == "2026-12-18T20:00:00.000Z");
    CHECK(toJson(item)["seriesTitle"].isNull());

    const VideoFile disc{.publicId = "v", .duration = 6900, .sourceKind = "disc", .discFormat = "bluray", .hasDiscMenu = true, .playable = false, .unavailableReason = "encrypted"};
    const Movie movie{.publicId = "arrival", .title = "Arrival", .year = 2016, .rating = 7.6, .watched = true, .genres = {{.slug = "sci-fi", .name = "Science Fiction"}}, .videos = {disc}};
    CHECK(readMovie(toJson(movie)) == movie);
    const Series series{.publicId = "severance", .name = "Severance", .unseasonedCount = 2, .seasons = {{.publicId = "one", .number = 1, .ownedCount = 9}}};
    CHECK(readSeries(toJson(series)) == series);
    const Episode episode{.publicId = "e", .name = "Pilot", .absoluteNumber = 14, .seasonPublicId = "one", .progress = 0.5, .videos = {disc}};
    CHECK(readEpisode(toJson(episode)) == episode);
    const Credit credit{.publicId = "c", .name = "Amy Adams", .role = "Actor", .characterName = "Louise Banks"};
    CHECK(readCredit(toJson(credit)) == credit);
}
