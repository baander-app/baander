#include "baander/client/admin/lyrics_jobs.h"
#include "baander/client/admin/metadata_sync.h"

#include "support/print.h"

using namespace baander::client;

namespace {

Json described(const char *text, void (*describe)(Json &))
{
    Json value = *Json::parse(text);
    describe(value);
    return value;
}

} // namespace

TEST_CASE("the share of tracks with metadata")
{
    CHECK(described(R"({"totalTracks": 100, "syncedTracks": 80})", describeMetadataSync)["coverageText"] == Json("80.0% coverage"));
    CHECK(described(R"({"totalTracks": 0, "syncedTracks": 0})", describeMetadataSync)["coverageText"] == Json("0.0% coverage"));
    CHECK(described("null", describeMetadataSync).isNull());
}

TEST_CASE("a provider says whether it can be asked, and what waits while it is off")
{
    const auto status = [](const char *provider) { return described(provider, describeProvider)["statusText"].string(); };
    CHECK(status(R"({"id": "tvdb", "enabled": true, "configured": true})") == "Available");
    CHECK(status(R"({"id": "tmdb", "enabled": true, "configured": false})") == "Key not configured");
    CHECK(status(R"({"id": "tmdb", "enabled": false, "configured": false})") == "Disabled on this server");
    const auto wait = [](const char *provider) { return described(provider, describeProvider)["waitText"].string(); };
    CHECK(wait(R"({"id": "musicbrainz"})") == "Automatic album matching waits while MusicBrainz is off.");
    CHECK(wait(R"({"id": "tmdb"})") == "Refreshes for titles matched with this provider wait while it is off.");
    CHECK(wait(R"({"id": "discogs"})") == "Metadata updates from this provider wait while it is off.");

    const Json order = described(R"({"providers": ["tvdb", "local", "omdb"]})", describeProviderOrder);
    CHECK(order["details"] == *Json::parse(R"({"tvdb": {"label": "TheTVDB", "statusText": ""},
        "local": {"label": "Local files", "statusText": "Available"}, "omdb": {"label": "omdb", "statusText": ""}})"));
}

TEST_CASE("an album review says why nothing was chosen")
{
    const auto detail = [](const char *review) { return described(review, describeAlbumReview)["detailText"].string(); };
    CHECK(detail(R"({"reason": "low_score", "bestScore": 72})") == "Best score too low · Score 72");
    CHECK(detail(R"({"reason": "no_candidates", "bestScore": null})") == "No candidates found · Score —");
    CHECK(detail(R"({"reason": "newer_reason", "bestScore": 1})") == "newer_reason · Score 1");
}

TEST_CASE("matching a library again says what it changes")
{
    const Json preview = described(R"({"totalTitles": 12, "handMatchedTitles": 2, "handAssignedFiles": 3})", describeRematchPreview);
    CHECK(preview["titlesText"] == Json("12 titles, including 2 manually matched titles."));
    CHECK(preview["filesText"] == Json("3 files have manual assignments. Re-matched titles return their file assignments to review."));
    CHECK(described(R"({"queued": 9, "skipped": 3})", describeRematch)["message"] == Json("Re-match queued for 9 titles; 3 titles kept."));
}

TEST_CASE("the lyrics of a server are counted by source")
{
    const Json coverage = described(R"({"totalTracks": 12000, "tracksWithLyrics": 9600, "tracksWithoutLyrics": 2400, "coveragePercentage": 80,
        "bySource": {"lrclib": 9000, "embedded": 600}})", describeLyricsCoverage);
    CHECK(coverage["percentageText"] == Json("80.0%"));
    CHECK(coverage["level"] == Json("good"));
    CHECK(coverage["facts"].at(0) == *Json::parse(R"({"code": "totalTracks", "label": "Total tracks", "value": "12,000"})"));
    CHECK(coverage["sources"].at(1) == *Json::parse(R"({"source": "lrclib", "countText": "9,000"})"));
    CHECK(described(R"({"coveragePercentage": 79.9})", describeLyricsCoverage)["level"] == Json("fair"));
    CHECK(described(R"({"coveragePercentage": 49.9})", describeLyricsCoverage)["level"] == Json("poor"));
    CHECK(described("null", describeLyricsCoverage).isNull());

    const Json status = described(R"({"recentJobs": 4, "completedJobs": 3, "failedJobs": 1, "latestRun": {"queued": 5, "found": 3}})", describeLyricsSync);
    CHECK(status["facts"].at(2) == *Json::parse(R"({"code": "failedJobs", "label": "Failed jobs", "value": "1"})"));
    CHECK(status["latestRun"]["facts"].size() == 7);
    CHECK(status["latestRun"]["facts"].at(1)["value"] == Json("3"));
    CHECK(described(R"({"latestRun": null})", describeLyricsSync)["latestRun"].isNull());

    CHECK(described(R"({"jobsEnqueued": 3, "skippedNoArtist": 1, "skippedNoLength": 2})", describeLyricsFetch)["message"]
          == Json("Enqueued 3 fetch jobs. Skipped 1 without an artist and 2 without a length."));
}
