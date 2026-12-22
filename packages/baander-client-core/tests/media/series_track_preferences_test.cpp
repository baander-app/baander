#include "baander/client/media/series_track_preferences.h"

#include "media/api_fixture.h"

#include <doctest/doctest.h>

#include <memory>

using namespace baander::client;

namespace {

Json selection(int version, const char *key)
{
    return Json::object({{"data", Json::object({{"version", version}, {"effectiveTrackKey", key == nullptr ? Json() : Json(key)}, {"source", "series"}})}});
}

struct Fixture : test::ApiFixture
{
    Fixture() { preferences.watch("video-1", "episode-1"); }

    SeriesTrackPreferences::Done collect()
    {
        return [this](const std::expected<void, Failure> &result) { results.push_back(result); };
    }

    /** Loads both choices at these versions. */
    void load(int audio, int subtitle)
    {
        preferences.load([](const auto &) {});
        http.at(http.count() - 2).answer(200, selection(audio, "a-eng"));
        http.last().answer(200, selection(subtitle, "s-eng"));
    }

    SeriesTrackPreferences preferences{clock.loop, api};
    std::vector<std::expected<void, Failure>> results;
};

} // namespace

TEST_CASE("both choices are read for the episode")
{
    Fixture f;
    f.preferences.load(f.collect());
    REQUIRE(f.http.count() == 2);
    CHECK(f.target(0) == "/api/user/audio-track-preferences?videoId=video-1&episodeId=episode-1");
    CHECK(f.target(1) == "/api/user/subtitle-preferences?videoId=video-1&episodeId=episode-1");
    f.http.at(1).answer(200, selection(4, "s-sub"));
    CHECK(f.results.empty());
    f.http.at(0).answer(200, selection(3, "a-eng"));
    REQUIRE(f.results.size() == 1);
    CHECK(f.results[0].has_value());
    CHECK(f.preferences.audio().version == 3);
    CHECK(f.preferences.audio().effectiveTrackKey == "a-eng");
    CHECK(f.preferences.subtitle().version == 4);
    CHECK(f.preferences.subtitle().effectiveTrackKey == "s-sub");

    f.preferences.watch("video-2", "");
    CHECK(f.preferences.audio() == AudioSelection{});
    f.preferences.load(f.collect());
    CHECK(f.target(2) == "/api/user/audio-track-preferences?videoId=video-2");
}

TEST_CASE("a load fails when one choice cannot be read")
{
    Fixture f;
    f.preferences.load(f.collect());
    f.http.at(0).answer(500, test::refusal("Not now."));
    CHECK(f.results.empty());
    f.http.at(1).answer(200, Json::object());
    REQUIRE(f.results.size() == 1);
    CHECK(f.results[0].error().message == "Not now.");
}

TEST_CASE("a save names the version it replaces")
{
    Fixture f;
    f.load(3, 7);
    f.preferences.saveAudio("a-dan", f.collect());
    CHECK(f.target(2) == "/api/user/audio-track-preferences/series?videoId=video-1&episodeId=episode-1");
    CHECK(f.http.at(2).request.method == "PUT");
    CHECK(f.http.at(2).json() == Json::object({{"trackKey", "a-dan"}, {"expectedVersion", 3}}));
    f.http.at(2).answer(200, selection(4, "a-dan"));
    REQUIRE(f.results.size() == 1);
    CHECK(f.results[0].has_value());
    CHECK(f.preferences.audio().version == 4);

    f.preferences.saveSubtitle("", f.collect());
    CHECK(f.target(3) == "/api/user/subtitle-preferences/series?videoId=video-1&episodeId=episode-1");
    CHECK(f.http.at(3).json() == Json::object({{"trackKey", nullptr}, {"expectedVersion", 7}}));
}

TEST_CASE("a conflict is read again and saved over once")
{
    Fixture f;
    f.load(3, 1);
    f.preferences.saveAudio("a-dan", f.collect());
    f.http.last().answer(409, test::refusal("Preference version conflict."));
    REQUIRE(f.http.count() == 4);
    CHECK(f.http.at(3).request.method == "GET");
    f.http.last().answer(200, selection(4, "a-eng"));
    REQUIRE(f.http.count() == 5);
    CHECK(f.http.last().json() == Json::object({{"trackKey", "a-dan"}, {"expectedVersion", 4}}));
    CHECK(f.results.empty());

    SUBCASE("the second save is taken")
    {
        f.http.last().answer(200, selection(5, "a-dan"));
        REQUIRE(f.results.size() == 1);
        CHECK(f.results[0].has_value());
        CHECK(f.preferences.audio().version == 5);
    }
    SUBCASE("the second save conflicts too")
    {
        f.http.last().answer(409, test::refusal("Conflict again."));
        REQUIRE(f.results.size() == 1);
        CHECK(f.results[0].error().message == "Conflict again.");
        CHECK(f.http.count() == 5);
    }
    CHECK_FALSE(f.preferences.hasPendingSaves());
}

TEST_CASE("a conflict that cannot be read again fails the save")
{
    Fixture f;
    f.preferences.saveAudio("a-dan", f.collect());
    f.http.last().answer(409, test::refusal("Preference version conflict."));
    f.http.last().answer(500, test::refusal("Not now."));
    REQUIRE(f.results.size() == 1);
    CHECK(f.results[0].error().message == "Not now.");
    CHECK_FALSE(f.preferences.hasPendingSaves());
}

TEST_CASE("a late answer does not change the choice of the next episode")
{
    Fixture f;
    f.preferences.load(f.collect());
    f.preferences.saveAudio("a-dan", f.collect());
    f.preferences.watch("video-2", "episode-2");
    f.http.at(0).answer(200, selection(3, "a-eng"));
    f.http.at(1).answer(200, selection(3, "s-eng"));
    f.http.at(2).answer(409, test::refusal("Preference version conflict."));
    f.http.at(3).answer(200, selection(8, "a-eng"));
    CHECK(f.target(4) == "/api/user/audio-track-preferences/series?videoId=video-1&episodeId=episode-1");
    CHECK(f.http.at(4).json()["expectedVersion"].integer() == 8);
    f.http.at(4).answer(200, selection(9, "a-dan"));
    CHECK(f.results.size() == 2);
    CHECK(f.preferences.audio() == AudioSelection{});
    CHECK(f.preferences.subtitle() == SubtitleSelection{});
}

TEST_CASE("a waiter is called when no save is left")
{
    Fixture f;
    int idle = 0;
    f.preferences.whenIdle([&] { ++idle; });
    CHECK(idle == 1);
    f.preferences.saveAudio("a-dan", f.collect());
    f.preferences.saveSubtitle("s-dan", f.collect());
    f.preferences.whenIdle([&] {
        CHECK(f.results.size() == 2);
        ++idle;
    });
    f.http.at(0).answer(200, selection(1, "a-dan"));
    CHECK(idle == 1);
    f.http.at(1).answer(500, test::refusal("Not now."));
    CHECK(idle == 2);
}

TEST_CASE("the end of a save may be the end of the preferences")
{
    test::ApiFixture f;
    auto preferences = std::make_unique<SeriesTrackPreferences>(f.clock.loop, f.api);
    preferences->watch("video-1", "episode-1");
    bool waiterCalled = false;
    preferences->saveAudio("a-eng", [&preferences](const auto &) { preferences.reset(); });
    preferences->whenIdle([&waiterCalled] { waiterCalled = true; });
    f.http.last().answer(200, selection(1, "a-eng"));
    CHECK(preferences == nullptr);
    CHECK_FALSE(waiterCalled);
}
