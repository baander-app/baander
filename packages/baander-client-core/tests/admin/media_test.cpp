#include "baander/client/admin/media.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

TEST_CASE("storage and missing images are counted")
{
    Json storage = Json::object({{"totalImages", 3}, {"totalSize", 1536}, {"byType", Json::array({Json::object({{"type", "cover"}, {"count", 3}, {"size", 1536}})})}});
    describeStorage(storage);
    CHECK(storage["sizeText"] == Json("1.5 KB"));
    CHECK(storage["typesText"] == Json("cover: 3"));
    CHECK(storage["byType"].at(0)["countText"] == Json("3 images"));

    Json check = Json::object({{"missingCount", 2}, {"totalImages", 9}});
    describeMissingImages(check);
    CHECK(check["anyMissing"].boolean());
    CHECK(check["text"] == Json("2 of 9 images have missing files"));
    check = Json::object({{"missingCount", 0}, {"totalImages", 9}});
    describeMissingImages(check);
    CHECK(check["text"] == Json("All image files are present (9 images)"));
}

TEST_CASE("a download says whose it is, how far it is and whether it can be discarded")
{
    const auto download = [](const char *state, Json reason) {
        Json one = Json::object({{"id", "d"}, {"userName", "Ada"}, {"userId", "u1"}, {"device", "phone"}, {"state", state}, {"reason", std::move(reason)},
                                 {"sizeBytes", 2048}, {"ageSeconds", 185}});
        describeDownload(one);
        return one;
    };
    CHECK(download("paused", "live_playback")["ownerText"] == Json("Ada · u1 · device phone"));
    CHECK(download("paused", "live_playback")["stateText"] == Json("Paused · Paused for live playback · 2.0 KB · 3m 5s old"));
    CHECK(download("ready", nullptr)["stateText"] == Json("Ready · 2.0 KB · 3m 5s old"));
    CHECK(download("ready", nullptr)["canDiscard"].boolean());
    Json ended = Json::object({{"state", "expired"}, {"sizeBytes", 0}, {"ageSeconds", 185}});
    describeDownload(ended);
    CHECK(ended["stateText"] == Json("Expired · 3m 5s old"));
    CHECK_FALSE(download("released", nullptr)["canDiscard"].boolean());
}

TEST_CASE("a transcode session is active or part of the history")
{
    const WallTime now = *parseIsoTime("2026-12-22T12:00:00Z");
    const auto session = [now](const char *state) {
        Json one = Json::object({{"publicId", "session0123456789"}, {"videoId", "video0123456789"}, {"state", state}, {"currentSegmentIndex", 4}, {"createdAt", "2026-12-22T11:58:00Z"}});
        describeTranscode(one, now);
        return one;
    };
    CHECK(session("preparing")["group"] == Json("active"));
    CHECK(session("preparing")["stateText"] == Json("Preparing"));
    CHECK(session("preparing")["title"] == Json("normal · video video012"));
    CHECK(session("preparing")["subtitle"] == Json("Session session01234 · seg 4"));
    CHECK(session("preparing")["elapsedText"] == Json("2m 0s"));
    CHECK(session("failed")["group"] == Json("history"));
    CHECK(session("failed")["subtitle"] == Json("Session session01234"));
    CHECK(session("paused")["group"] == Json(""));
    CHECK(session("")["stateText"] == Json("Unknown"));
}

TEST_CASE("a party, a station and a country are described")
{
    Json party = Json::object({{"kind", "watch_party"}, {"playbackState", "paused"}, {"runningSeconds", 60}, {"maxMembers", 8},
                               {"members", Json::array({Json::object({{"role", "host"}, {"state", "stepped_out"}})})}});
    describeParty(party);
    CHECK(party["kindText"] == Json("Watch party"));
    CHECK(party["playbackText"] == Json("Paused"));
    CHECK(party["membersText"] == Json("1 / 8"));
    CHECK(party["members"].at(0)["text"] == Json("Host · Stepped out"));

    Json station = Json::object({{"country", "DK"}, {"genres", Json::array({"pop", "rock", "jazz"})}, {"streams", Json::array({Json::object({{"bitrate", 128}})})}});
    describeStationReport(station);
    CHECK(station["genreText"] == Json("pop, rock"));
    CHECK(station["bitrateText"] == Json("128k"));
    CHECK(station["streamCount"] == Json(1));
    station = Json::object();
    describeStationReport(station);
    CHECK(station["countryText"] == Json("—"));
    CHECK(station["genreText"] == Json("—"));
    CHECK(station["bitrateText"] == Json("—"));

    Json country = Json::object({{"code", "DK"}, {"name", "Denmark"}});
    describeCountry(country);
    CHECK(country["label"] == Json("Denmark (DK)"));
}
