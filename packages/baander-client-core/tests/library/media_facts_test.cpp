#include "baander/client/library/media_facts.h"
#include "baander/client/library/movies.h"
#include "baander/client/library/viewing.h"

#include "support/print.h"

#include <doctest/doctest.h>

#include <cmath>

using namespace baander::client;

namespace {

Json described(const char *json, void (*describe)(Json &))
{
    Json row = *Json::parse(json);
    describe(row);
    return row;
}

} // namespace

TEST_CASE("a length has hours from one hour on and no zero in front")
{
    CHECK(lengthText(0) == "0:00");
    CHECK(lengthText(65) == "1:05");
    CHECK(lengthText(89.6) == "1:30");
    CHECK(lengthText(2525) == "42:05");
    CHECK(lengthText(3599.7) == "1:00:00");
    CHECK(lengthText(3725) == "1:02:05");
    CHECK(lengthText(36000) == "10:00:00");
    CHECK(lengthText(-1).empty());
    CHECK(lengthText(std::nan("")).empty());
    CHECK(lengthText({}).empty());
    CHECK(runtimeText(110) == "1h 50m");
    CHECK(runtimeText(0).empty());
}

TEST_CASE("an episode's label has the numbers it has")
{
    CHECK(episodeLabel(1, 2) == "S01 E02");
    CHECK(episodeLabel(12, 105, 200) == "S12 E105");
    CHECK(episodeLabel(2, {}) == "S02");
    CHECK(episodeLabel({}, 5) == "E05");
    CHECK(episodeLabel({}, {}, 14) == "Episode 14");
    CHECK(episodeLabel({}, {}).empty());
}

TEST_CASE("a title plays its default version, else its first")
{
    const std::vector<VideoFile> videos{{.publicId = "other"}, {.publicId = "main", .positionSeconds = 4321}};
    CHECK(defaultVideo("main", videos)->publicId == "main");
    CHECK(resumePosition("main", videos) == 4321);
    CHECK(defaultVideo("gone", videos)->publicId == "other");
    CHECK(resumePosition("gone", videos) == 0);
    CHECK(defaultVideo("main", {}) == nullptr);
    CHECK(resumePosition("main", {}) == 0);
}

TEST_CASE("a part names the job, the character and the name in the credits")
{
    CHECK(roleText(*Json::parse(R"({"role": "cast", "job": "Actor", "characterName": "Louise Banks", "creditedName": "Amy Lou Adams"})"))
          == "Actor as Louise Banks (credited as Amy Lou Adams)");
    CHECK(roleText(*Json::parse(R"({"role": "crew", "job": null})")) == "crew");
    CHECK(roleText(*Json::parse(R"({"characterName": "Louise Banks"})")) == "Louise Banks");
    const Json credit = described(R"({"name": "Amy Adams", "role": {"role": "cast", "job": "Actor", "characterName": "Louise Banks"}})", describeCredit);
    CHECK(credit["roleLine"] == Json("Actor as Louise Banks"));
    CHECK(credit["castLine"] == Json("Louise Banks · Actor"));
    CHECK(described(R"({"role": {"role": "cast"}})", describeCredit)["castLine"] == Json("cast"));
}

TEST_CASE("a movie says what it plays, how long it is and where it continues")
{
    const Json movie = described(R"({
        "publicId": "arrival", "title": "Arrival", "year": 2016, "runtime": 116, "rating": 7.55, "progress": 0.4,
        "genres": [{"slug": "sci-fi", "name": "Science Fiction"}, {"slug": "drama", "name": "Drama"}], "defaultVideoPublicId": "main",
        "videos": [
            {"publicId": "other", "width": 1920, "height": 1080, "duration": 6960, "source": {"kind": "file"}},
            {"publicId": "main", "duration": 65, "positionSeconds": 3725, "source": {"kind": "disc", "format": "bluray"}},
            {"publicId": "dvd", "source": {"kind": "disc", "format": "dvd", "playable": false, "unavailableReason": "disc_title_requires_encoding"}},
            {"publicId": "lost", "source": {"kind": "file", "playable": false}}
        ]
    })", describeMovie);
    CHECK(movie["cardLine"] == Json("2016 · 7.6"));
    CHECK(movie["listLine"] == Json("2016 · 7.6 · In progress"));
    CHECK(movie["detailLine"] == Json("2016 · 1h 56m · 7.6 rating"));
    CHECK(movie["minutesLine"] == Json("2016 · 116 min · 7.6 rating"));
    CHECK(movie["genreLine"] == Json("Science Fiction · Drama"));
    CHECK(movie["gridLine"] == Json("2016 · Science Fiction, Drama"));
    CHECK(movie["playsVideoId"] == Json("main"));
    CHECK(movie["resumes"] == Json(true));
    CHECK(movie["positionSeconds"] == Json(3725));
    CHECK(movie["positionText"] == Json("1:02:05"));
    const auto &videos = movie["videos"];
    CHECK(videos.at(0)["label"] == Json("Version 1 · 1920 × 1080"));
    CHECK(videos.at(0)["lengthText"] == Json("1:56:00"));
    CHECK(videos.at(0)["positionText"] == Json(""));
    CHECK(videos.at(0)["resumes"] == Json(false));
    CHECK(videos.at(0)["unavailableText"] == Json(""));
    CHECK(videos.at(1)["label"] == Json("Version 2 · Blu-ray"));
    CHECK(videos.at(1)["positionText"] == Json("1:02:05"));
    CHECK(videos.at(2)["label"] == Json("Version 3 · DVD"));
    CHECK(videos.at(2)["unavailableText"] == Json("This disc needs a server that encodes video."));
    CHECK(videos.at(3)["label"] == Json("Version 4"));
    CHECK(videos.at(3)["unavailableText"] == Json("This version cannot play on this server."));

    const Json bare = described(R"({"publicId": "arrival", "videos": []})", describeMovie);
    CHECK(bare["detailLine"] == Json(""));
    CHECK(bare["playsVideoId"] == Json(""));
    CHECK(bare["resumes"] == Json(false));
    CHECK(bare["positionText"] == Json(""));
}

TEST_CASE("an extra has its kind for a name, or its disc's title")
{
    const Json movie = described(R"({"publicId": "arrival", "extras": [
        {"kind": "deleted_scene", "positionSeconds": 30, "duration": 60},
        {"kind": "other", "duration": 60, "disc": {"title": 3, "name": "Disc 1"}},
        {"kind": "other", "disc": {"title": 3, "name": "Disc 2"}},
        {"kind": ""}
    ]})", describeMovie);
    const auto &extras = movie["extras"];
    CHECK(extras.at(0)["fullName"] == Json("Deleted scene"));
    CHECK(extras.at(0)["progress"] == Json(0.5));
    CHECK(extras.at(0)["resumes"] == Json(true));
    CHECK(extras.at(1)["label"] == Json("Title 3 (1:00)"));
    CHECK(extras.at(1)["discName"] == Json("Disc 1"));
    CHECK(extras.at(2)["fullName"] == Json("Title 3 · Disc 2"));
    CHECK(extras.at(3)["label"] == Json("Extra"));

    const Json single = described(R"({"publicId": "arrival", "extras": [{"disc": {"title": 2, "name": "Disc 1"}}]})", describeMovie);
    CHECK(single["extras"].at(0)["discName"] == Json(""));
}

TEST_CASE("a version offers the menu of its own disc and of the discs that only add extras")
{
    const Json movie = described(R"({"publicId": "arrival", "videos": [
        {"publicId": "film", "source": {"kind": "disc", "format": "bluray", "name": "Arrival", "menu": true, "playable": true}},
        {"publicId": "file", "source": {"kind": "file", "format": null, "name": null, "menu": false, "playable": true}}
    ], "extras": [
        {"videoPublicId": "trailer", "disc": null},
        {"videoPublicId": "short", "disc": {"name": "Arrival", "format": "bluray", "title": 2}},
        {"videoPublicId": "first", "disc": {"name": "Bonus", "format": "dvd", "title": 1}},
        {"videoPublicId": "second", "disc": {"name": "Bonus", "format": "dvd", "title": 2}}
    ]})", describeMovie);
    const auto &videos = movie["videos"];
    const Json bonus = Json::object({{"name", "Bonus"}, {"format", "dvd"}, {"videoId", "first"}});
    CHECK(videos.at(0)["discMenus"] == Json(Json::Array{Json::object({{"name", "Arrival"}, {"format", "bluray"}, {"videoId", "film"}}), bonus}));
    CHECK(videos.at(1)["discMenus"] == Json(Json::Array{bonus}));
}

TEST_CASE("a server that encodes no video offers no disc menu")
{
    const Json movie = described(R"({"publicId": "arrival", "videos": [
        {"publicId": "film", "source": {"kind": "disc", "format": "dvd", "name": "Arrival", "menu": false, "playable": false}}
    ]})", describeMovie);
    CHECK(movie["videos"].at(0)["discMenus"] == Json(Json::Array{}));
}

TEST_CASE("the start page is described whole")
{
    const Json discovery = described(R"({"featured": {"publicId": "arrival", "year": 2016}, "recentlyAdded": [{"publicId": "dune", "year": 2021}],
        "genres": [{"slug": "drama", "count": 1}], "franchises": [{"collectionId": 1, "count": 2}]})", describeDiscovery);
    CHECK(discovery["featured"]["detailLine"] == Json("2016"));
    CHECK(discovery["recentlyAdded"].at(0)["cardLine"] == Json("2021"));
    CHECK(discovery["genres"].at(0)["countText"] == Json("1 movie"));
    CHECK(discovery["franchises"].at(0)["countText"] == Json("2 movies"));
    CHECK(described(R"({"featured": null})", describeDiscovery)["featured"].isNull());
}

TEST_CASE("a row to resume says where, and one to watch next which")
{
    const char *json = R"({"titleKind": "episode", "titleId": "ep-5", "videoId": "video", "title": "Troy", "seriesTitle": "Severance",
                           "seasonNumber": 2, "episodeNumber": 5, "positionSeconds": 3725})";
    const Json episode = described(json, describeViewingItem);
    CHECK(episode["label"] == Json("S02 E05"));
    CHECK(episode["positionText"] == Json("1:02:05"));
    CHECK(episode["resumes"] == Json(true));
    CHECK(episode["resumeLine"] == Json("S02 E05 · Severance · Resume at 1:02:05"));
    CHECK(episode["fileName"] == Json("Severance · S02 E05 · Troy"));
    CHECK(episode["cardTitle"] == Json("Severance"));
    CHECK(episode["cardLine"] == Json("S02 E05 · Troy"));
    CHECK(episode["resumeText"] == Json("Resume at 1:02:05"));

    const Json movie = described(R"({"titleKind": "movie", "titleId": "arrival", "videoId": "video", "title": "Arrival"})", describeViewingItem);
    CHECK(movie["label"] == Json(""));
    CHECK(movie["positionText"] == Json(""));
    CHECK(movie["resumeLine"] == Json(""));
    CHECK(movie["fileName"] == Json("Arrival"));
    CHECK(movie["cardTitle"] == Json("Arrival"));
    CHECK(movie["cardLine"] == Json(""));
    CHECK(movie["resumeText"] == Json(""));

    const Json unnamed = described(R"({"titleKind": "episode", "titleId": "ep-5", "videoId": "video", "title": "Severance", "seriesTitle": "Severance",
                                       "seasonNumber": 2, "episodeNumber": 5})", describeViewingItem);
    CHECK(unnamed["cardLine"] == Json("S02 E05"));
}
