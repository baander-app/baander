#include "baander/client/app/admin_library_names.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

/** What the schedule waits for, so that it reads once for several changes. */
constexpr milliseconds kCollect{100};

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        families = {"admin-metadata", "catalog", "libraries"};
        addAdminLibraryNames(names, clock.loop, api, live);
        goLive();
        clock.settle();
    }

    void call(std::string_view name, const char *parameters = "{}")
    {
        outcome.reset();
        connection = names.call(name, {.parameters = json(parameters)}, [this](NamedOutcome answer) { outcome = std::move(answer); });
    }
    /** Watches the state, whose last value is `seen`. */
    void watch(std::string_view name, const char *parameters = "{}")
    {
        watched = names.watch(name, {.parameters = json(parameters), .commands = commands}, [this](NamedOutcome state) { seen = state->value; });
    }
    /** The time from one look at a scan to the next. */
    void passLook()
    {
        pass(3s + kCollect);
        tell("live.health", {});
    }
    std::string asked() { return http.last().request.method + ' ' + http.last().request.url.path(); }
    void answer(const char *data) { http.last().answer(200, Json::object({{"data", json(data)}})); }
    void refuse(int status, const char *message)
    {
        http.last().answer(status, Json::object({{"error", Json::object({{"message", message}})}}));
    }
    const Json &value() { return (*outcome)->value; }
    const std::string &refusal() { return outcome->error().message; }

    static Json json(const char *text) { return *Json::parse(text); }

    Registry names;
    std::optional<NamedOutcome> outcome;
    Connection connection;
    std::shared_ptr<Signal<WatchCommand>> commands = std::make_shared<Signal<WatchCommand>>();
    Json seen;
    Connection watched;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "a folder that cannot hold a library is refused")
{
    SUBCASE("without asking the server")
    {
        const auto count = http.count();
        call("libraries.checkPath", R"({"path": "music"})");
        CHECK(refusal() == "Library path must be absolute.");
        call("libraries.create", R"({"name": "Music", "path": "/srv/../etc", "type": "music"})");
        CHECK(refusal() == "Library path cannot contain directory traversal sequences.");
        CHECK(http.count() == count);
    }
    SUBCASE("by the server's check")
    {
        call("libraries.checkPath", R"({"path": " /etc "})");
        CHECK(asked() == "POST /api/libraries/validate-path");
        CHECK(http.last().json() == json(R"({"path": "/etc"})"));
        answer(R"({"valid": false, "error": "Path is not readable", "resolvedPath": null, "exists": true, "readable": false})");
        CHECK(refusal() == "Path is not readable");
        CHECK(outcome->error().code == "path_invalid");
    }
    SUBCASE("when it is created")
    {
        call("libraries.create", R"({"name": "Music", "path": "/srv/music/live", "type": "music"})");
        CHECK(asked() == "POST /api/libraries");
        refuse(409, "The path is inside another library.");
        CHECK(refusal() == "The path is inside another library.");
    }
    SUBCASE("unlike one that the server can read")
    {
        call("libraries.checkPath", R"({"path": "/srv/link"})");
        answer(R"({"valid": true, "error": null, "resolvedPath": "/srv/music", "exists": true, "readable": true})");
        CHECK(value()["resolvedPath"] == Json("/srv/music"));
    }
}

TEST_CASE_FIXTURE(Fixture, "a library is changed, scanned and deleted")
{
    call("libraries.update", R"({"id": "l1", "name": " Films ", "sortOrder": "7"})");
    CHECK(asked() == "PATCH /api/libraries/l1");
    CHECK(http.last().json() == json(R"({"name": "Films", "sortOrder": 7})"));
    call("libraries.scan", R"({"id": "l1", "rescan": true})");
    CHECK(asked() == "POST /api/libraries/l1/scan");
    CHECK(http.last().json() == json(R"({"rescan": true})"));
    call("libraries.scanAll");
    CHECK(asked() == "POST /api/libraries/scan-all");
    answer(R"({"dispatched": 2, "skipped": 1})");
    CHECK(value()["message"] == Json("Scan dispatched for 2 libraries, 1 skipped (already scanning)"));
    call("libraries.delete", R"({"id": "l1"})");
    CHECK(asked() == "DELETE /api/libraries/l1");
}

TEST_CASE_FIXTURE(Fixture, "libraries are read every few seconds while one is scanned")
{
    const char *idle = R"([{"publicId": "l1", "scanStatus": "completed"}])";
    const char *scanning = R"([{"publicId": "l1", "scanStatus": "scanning"}])";
    watch("admin.libraries");
    answer(idle);
    auto count = http.count();
    pass(10s);
    CHECK(http.count() == count);

    change("libraries");
    pass(1s);
    REQUIRE(http.count() == ++count);
    answer(scanning);
    CHECK(seen["rows"].at(0)["scanLabel"] == Json("Scanning"));

    SUBCASE("until it is done")
    {
        for (int i = 0; i < 2; ++i) {
            passLook();
            REQUIRE(http.count() == ++count);
            answer(scanning);
        }
        passLook();
        ++count;
        answer(idle);
        REQUIRE(http.count() == ++count);
        answer(idle);
        CHECK(seen["rows"].at(0)["scanLabel"] == Json("Completed"));
        pass(10s);
        CHECK(http.count() == count);
    }
    SUBCASE("but not while an answer is on its way")
    {
        passLook();
        REQUIRE(http.count() == ++count);
        pass(10s);
        CHECK(http.count() == count);
        CHECK_FALSE(http.last().cancelled);
    }
    SUBCASE("and less often when the server fails")
    {
        passLook();
        ++count;
        refuse(500, "Down");
        CHECK(seen["rows"].size() == 1);
        pass(1200ms);
        CHECK(http.count() == ++count);
        refuse(500, "Down");
        pass(1500ms);
        CHECK(http.count() == count);
    }
    SUBCASE("and only on a screen that shows them")
    {
        (*commands)(WatchCommand::Hide);
        pass(10s);
        CHECK(http.count() == count);
        (*commands)(WatchCommand::Show);
        pass(1s);
        CHECK(http.count() == ++count);
    }
    SUBCASE("and not under a change of the screen's own")
    {
        (*commands)(WatchCommand::Hold);
        pass(10s);
        CHECK(http.count() == count);
        (*commands)(WatchCommand::Release);
        passLook();
        CHECK(http.count() == ++count);
    }
    SUBCASE("and not once nobody watches them")
    {
        passLook();
        REQUIRE(http.count() == ++count);
        watched.disconnect();
        CHECK(http.last().cancelled);
        pass(10s);
        CHECK(http.count() == count);
    }
}

TEST_CASE_FIXTURE(Fixture, "a refresh does not overwrite an open draft")
{
    SUBCASE("of a library")
    {
        call("admin.library", R"({"id": "l1"})");
        CHECK(asked() == "GET /api/libraries/l1");
        answer(R"({"publicId": "l1", "name": "Movies", "sortOrder": 4})");
        const Json fresh = value()["value"];
        Json form = json(R"({"library": {"name": "Films", "sortOrder": 1}, "name": "Our films", "sortOrder": "1"})");
        form.set("fresh", fresh);
        connection = names.call("libraries.draft", {.parameters = form}, [this](NamedOutcome answer) { outcome = std::move(answer); });
        CHECK(value() == json(R"({"name": "Our films", "sortOrder": "4"})"));
    }
    SUBCASE("of the order of the providers")
    {
        watch("videoMatches.providerOrder", R"({"library": "l1"})");
        answer(R"({"providers": ["tmdb", "tvdb", "local"]})");
        const auto count = http.count();
        (*commands)(WatchCommand::Hold);
        change("admin-metadata");
        pass(3s);
        CHECK(http.count() == count);
        CHECK(seen["value"]["providers"] == json(R"(["tmdb", "tvdb", "local"])"));
        CHECK(seen["newerHeld"] == Json(true));
        (*commands)(WatchCommand::Release);
        pass(1s);
        CHECK(http.count() == count + 1);
    }
}

TEST_CASE_FIXTURE(Fixture, "each state is read again when its data changes, or as often as the server is silent about it")
{
    struct Row
    {
        const char *name;
        const char *parameters;
        const char *address;
        const char *family;
        seconds every;
    };
    for (const auto &[name, parameters, address, family, every] : {
             Row{"admin.libraries", "{}", "/api/libraries", "libraries", 0s},
             Row{"admin.library", R"({"id": "l1"})", "/api/libraries/l1", "libraries", 0s},
             Row{"admin.libraryStats", R"({"id": "l1"})", "/api/libraries/l1/stats", "libraries", 0s},
             Row{"admin.genres", "{}", "/api/genres/?flat=true", "admin-metadata", 0s},
             Row{"admin.lyricsCoverage", "{}", "/api/admin/lyrics/coverage", "admin-metadata", 30s},
             Row{"admin.lyricsSync", "{}", "/api/admin/lyrics/sync-status", "admin-metadata", 30s},
             Row{"admin.metadataSync", "{}", "/api/admin/metadata/sync-status", "admin-metadata", 30s},
             Row{"admin.metadataProviders", "{}", "/api/admin/metadata/providers", "admin-metadata", 0s},
             Row{"admin.albumReviews", "{}", "/api/admin/metadata/match/reviews?limit=50", "admin-metadata", 0s},
             Row{"videoMatches.providerOrder", R"({"library": "l1"})", "/api/admin/video-matches/libraries/l1/provider-order", "admin-metadata", 0s},
             Row{"videoMatches.rematchPreview", R"({"library": "l1"})", "/api/admin/video-matches/libraries/l1/rematch-preview", "admin-metadata", 0s},
             Row{"intros.settings", R"({"libraryId": "l1"})", "/api/admin/library/l1/intro-analysis", "catalog", 5s},
             Row{"intros.season", R"({"libraryId": "l1", "seasonId": "s1"})", "/api/admin/library/l1/season/s1/intro", "catalog", 5s},
         }) {
        CAPTURE(name);
        watch(name, parameters);
        const Url &url = http.last().request.url;
        CHECK(url.path() + url.query().transform([](const std::string &query) { return '?' + query; }).value_or("") == address);
        answer("{}");
        const auto count = http.count();
        pass(1s);
        CHECK(http.count() == count);
        change(family);
        pass(1s);
        CHECK(http.count() == count + 1);
        answer("{}");
        pass(every > 0s ? every - 1s : 60s);
        CHECK(http.count() == count + 1);
        pass(1s + kCollect);
        CHECK(http.count() == count + (every > 0s ? 2 : 1));
        watched.disconnect();
    }
}

TEST_CASE_FIXTURE(Fixture, "a genre is entered and changed")
{
    const auto count = http.count();
    call("genres.create", R"({"name": " ", "slug": "pop"})");
    CHECK(refusal() == "Name and slug are required.");
    CHECK(http.count() == count);

    call("genres.create", R"({"name": " Pop ", "slug": "pop", "mbid": ""})");
    CHECK(asked() == "POST /api/genres/");
    CHECK(http.last().json() == json(R"({"name": "Pop", "slug": "pop", "parentId": null, "mbid": null})"));
    answer(R"({"publicId": "g"})");
    CHECK(value()["publicId"] == Json("g"));
    call("genres.update", R"({"genre": "pop", "name": "Pop", "slug": "pop-music", "parentId": "p", "mbid": "m"})");
    CHECK(asked() == "PATCH /api/genres/pop");
    CHECK(http.last().json() == json(R"({"name": "Pop", "slug": "pop-music", "parentId": "p", "mbid": "m"})"));
    call("genres.delete", R"({"slug": "pop"})");
    CHECK(asked() == "DELETE /api/genres/pop");
}

TEST_CASE_FIXTURE(Fixture, "songs and albums are put into a genre and taken out")
{
    call("genres.addSong", R"({"slug": "pop", "songId": " s1 "})");
    CHECK(asked() == "POST /api/genres/pop/songs");
    CHECK(http.last().json() == json(R"({"songId": "s1"})"));
    call("genres.removeSong", R"({"slug": "pop", "songId": "s1"})");
    CHECK(asked() == "DELETE /api/genres/pop/songs/s1");
    call("genres.addAlbum", R"({"slug": "pop", "albumId": "a1"})");
    CHECK(asked() == "POST /api/genres/pop/albums");
    CHECK(http.last().json() == json(R"({"albumId": "a1"})"));
    call("genres.removeAlbum", R"({"slug": "pop", "albumId": "a1"})");
    CHECK(asked() == "DELETE /api/genres/pop/albums/a1");

    const auto count = http.count();
    call("genres.addSong", R"({"slug": "pop", "songId": " "})");
    CHECK(refusal() == "Enter a song public ID.");
    call("genres.removeAlbum", R"({"slug": "pop", "albumId": ""})");
    CHECK(refusal() == "Enter an album public ID.");
    CHECK(http.count() == count);
}

TEST_CASE_FIXTURE(Fixture, "metadata and lyrics are asked for")
{
    call("metadata.sync");
    CHECK(asked() == "POST /api/admin/metadata/trigger-sync");
    CHECK(http.last().json() == json("{}"));
    answer(R"({"jobsDispatched": 2})");
    CHECK(value()["message"] == Json("Dispatched 2 metadata sync jobs."));
    call("metadata.sync", R"({"source": "genres"})");
    CHECK(http.last().json() == json(R"({"source": "genres"})"));
    answer(R"({"jobsDispatched": 5})");
    CHECK(value()["message"] == Json("Dispatched 5 genre sync jobs."));
    call("lyrics.fetchMissing");
    CHECK(asked() == "POST /api/admin/lyrics/bulk-fetch");
    answer(R"({"jobsEnqueued": 3, "skippedNoArtist": 1, "skippedNoLength": 2})");
    CHECK(value()["message"] == Json("Enqueued 3 fetch jobs. Skipped 1 without an artist and 2 without a length."));

    call("metadata.setProvider", R"({"provider": "tmdb", "name": "TMDB", "enabled": false})");
    CHECK(asked() == "PATCH /api/admin/metadata/providers/tmdb");
    CHECK(http.last().json() == json(R"({"enabled": false})"));
    answer(R"({"id": "tmdb", "name": "TMDB", "enabled": false, "configured": true})");
    CHECK(value()["statusText"] == Json("Disabled on this server"));
    call("metadata.setProvider", R"({"provider": "tmdb", "name": "TMDB", "enabled": true})");
    refuse(409, "Busy");
    CHECK(refusal() == "Could not change TMDB. Busy");

    call("videoMatches.setProviderOrder", R"({"library": "l1", "providers": ["tvdb", "tmdb"]})");
    CHECK(asked() == "PUT /api/admin/video-matches/libraries/l1/provider-order");
    CHECK(http.last().json() == json(R"({"providers": ["tvdb", "tmdb"]})"));
    answer(R"({"providers": ["tvdb", "tmdb"]})");
    CHECK(value()["details"]["tvdb"]["label"] == Json("TheTVDB"));
    call("videoMatches.rematch", R"({"library": "l1", "force": true})");
    CHECK(asked() == "POST /api/admin/video-matches/libraries/l1/rematch");
    CHECK(http.last().json() == json(R"({"confirmed": true, "force": true})"));
    answer(R"({"queued": 9, "skipped": 3})");
    CHECK(value()["message"] == Json("Re-match queued for 9 titles; 3 titles kept."));
}

TEST_CASE_FIXTURE(Fixture, "intros are looked for in a library and in a season")
{
    call("intros.setEnabled", R"({"libraryId": "l1", "enabled": true})");
    CHECK(asked() == "PUT /api/admin/library/l1/intro-analysis");
    CHECK(http.last().json() == json(R"({"enabled": true})"));
    answer(R"({"enabled": true, "seasons": [{"seasonId": "s1", "seriesTitle": "The Show", "seasonNumber": 2}]})");
    CHECK(value()["seasons"].at(0)["label"] == Json("The Show · Season 2"));
    call("intros.analyze", R"({"libraryId": "l1", "seasonId": "s1"})");
    CHECK(asked() == "POST /api/admin/library/l1/season/s1/intro/analyze");
}

TEST_CASE_FIXTURE(Fixture, "a corrected intro is saved")
{
    call("intros.correct", R"({"libraryId": "l1", "seasonId": "s1", "episodeId": "e1", "placementId": "p1", "startSeconds": "15", "endSeconds": ""})");
    CHECK(refusal() == "Enter an end after the start, or mark this edition as having no intro.");
    call("intros.checkCorrection", R"({"startSeconds": "15", "endSeconds": "50"})");
    CHECK(outcome->has_value());

    call("intros.correct", R"({"libraryId": "l1", "seasonId": "s1", "episodeId": "e1", "placementId": "p1", "startSeconds": "15", "endSeconds": "50"})");
    CHECK(asked() == "PUT /api/admin/library/l1/season/s1/intro/e1/placements/p1");
    CHECK(http.last().json() == json(R"({"noIntro": false, "startSeconds": 15, "endSeconds": 50})"));
    SUBCASE("")
    {
        answer(R"({"episodeId": "e1", "placementId": "p1", "startSeconds": 15, "endSeconds": 50, "source": "manual"})");
        CHECK(value()["saved"] == Json(true));
        CHECK(value()["message"] == Json("Intro updated."));
        CHECK(value()["intro"]["statusText"] == Json("15–50 seconds · Manual correction"));
    }
    SUBCASE("or the values of the server take its place")
    {
        refuse(409, "Changed by another administrator");
        CHECK_FALSE(outcome);
        CHECK(asked() == "GET /api/admin/library/l1/season/s1/intro");
        SUBCASE("")
        {
            answer(R"({"episodes": [{"episodeId": "e2", "placementId": "p1"}, {"episodeId": "e1", "placementId": "p1", "startSeconds": 12, "endSeconds": 44}]})");
            CHECK(value()["saved"] == Json(false));
            CHECK(value()["message"] == Json("Changed by another administrator"));
            CHECK(value()["intro"]["startSeconds"] == Json(12));
            CHECK(value()["gone"] == Json(false));
        }
        SUBCASE("unless the episode has left the file")
        {
            answer(R"({"episodes": [{"episodeId": "e2", "placementId": "p1"}]})");
            CHECK(value()["message"] == Json("This episode is no longer linked to that file edition. Close the editor and refresh the season."));
            CHECK(value()["intro"].isNull());
            CHECK(value()["gone"] == Json(true));
        }
        SUBCASE("unless they cannot be read")
        {
            refuse(500, "Down");
            CHECK(value()["message"] == Json("Changed by another administrator The saved values could not be loaded."));
            CHECK(value()["gone"] == Json(false));
        }
    }
    SUBCASE("which says so when the server gives no reason")
    {
        http.last().answer(500, Json::object());
        answer(R"({"episodes": [{"episodeId": "e1", "placementId": "p1"}]})");
        CHECK(value()["message"] == Json("Could not save the intro. The saved values were reloaded; try again."));
    }
}
