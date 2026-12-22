#include "baander/client/media/player_preferences_sync.h"

#include "support/fake_http.h"
#include "support/fake_keys.h"
#include "support/manual_host.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <memory>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

Json completed(const Json &values)
{
    Json payload = Json::parse(R"({"shuffle":false,"repeat":"off","volume":1,"muted":false,"crossfadeEnabled":false,"crossfadeDuration":5,
        "replayGainEnabled":false,"replayGainMode":"track","replayGainPreAmp":0})").value();
    for (const auto &[name, value] : values.members()) payload.set(name, value);
    return payload;
}

struct Fixture
{
    Fixture()
    {
        api.setServer(*Url::parse("https://music.baander.app"));
        api.setKey(std::make_shared<test::FakeKey>());
        api.setTokens({.accessToken = "access", .refreshToken = "refresh", .expiresAt = clock.loop.wallNow() + 24h, .scope = {}});
        scope.connect(sync->loaded, [this](const Json &payload) { loaded.push_back(payload); });
    }

    /** Reads the saved preferences as another client left them. */
    void load(const Json &payload, int version)
    {
        sync->load();
        answerLoad(payload, version);
    }

    void answerLoad(const Json &payload, int version)
    {
        clock.settle();
        REQUIRE(http.last().request.method == "GET");
        CHECK(http.last().target() == "https://music.baander.app/api/user/player-preferences/");
        http.last().answer(200, Json::object({{"data", Json::object({{"payload", payload}, {"version", version}})}}));
        clock.settle();
    }

    Json volume(double value) const { return Json::object({{"volume", value}}); }

    test::ManualLoop clock;
    test::FakeHttp http;
    ApiClient api{clock.loop, http};
    std::unique_ptr<PlayerPreferencesSync> sync = std::make_unique<PlayerPreferencesSync>(clock.loop, api);
    std::vector<Json> loaded;
    Scope scope;
};

} // namespace

TEST_CASE("changes are sent together after a short pause, with every field")
{
    Fixture f;
    f.load(Json::object({{"repeat", "all"}}), 3);
    CHECK(f.loaded == std::vector{Json::object({{"repeat", "all"}})});
    f.sync->change(f.volume(0.5));
    f.clock.advance(499ms);
    f.sync->change(Json::object({{"volume", 0.25}, {"muted", true}, {"repeat", "all"}}));
    f.clock.advance(499ms);
    CHECK(f.http.count() == 1);
    f.clock.advance(1ms);
    REQUIRE(f.http.count() == 2);
    CHECK(f.http.last().request.method == "PUT");
    const Json sent = completed(Json::object({{"volume", 0.25}, {"muted", true}, {"repeat", "all"}}));
    CHECK(f.http.last().json() == Json::object({{"payload", sent}, {"version", 3}}));
    f.http.last().answer(200, Json::object({{"data", Json::object({{"version", 7}})}}));
    f.clock.settle();
    CHECK(f.sync->payload() == sent);

    f.sync->change(f.volume(0.25));
    f.clock.advance(1min);
    CHECK(f.http.count() == 2);
    f.sync->change(f.volume(1));
    f.clock.advance(1s);
    CHECK(f.http.last().json()["version"] == 7);
}

TEST_CASE("another client's version wins except for the fields changed here")
{
    Fixture f;
    f.load(Json::object({{"volume", 0.8}}), 3);
    f.sync->change(f.volume(0.3));
    f.clock.advance(500ms);
    f.http.last().answer(409);
    f.answerLoad(Json::object({{"volume", 0.6}, {"crossfadeEnabled", true}}), 9);
    CHECK(f.loaded.back() == Json::object({{"volume", 0.3}, {"crossfadeEnabled", true}}));
    // It is sent again at once.
    REQUIRE(f.http.last().request.method == "PUT");
    CHECK(f.http.last().json()["version"] == 9);
    CHECK(f.http.last().json()["payload"] == completed(Json::object({{"volume", 0.3}, {"crossfadeEnabled", true}})));
}

TEST_CASE("a change waits for the server with growing pauses")
{
    Fixture f;
    f.load(Json::object(), 1);
    f.sync->change(f.volume(0.3));
    f.clock.advance(500ms);
    for (const milliseconds pause : {1s, 2s, 4s, 8s, 16s, 30s, 30s}) {
        const std::size_t before = f.http.count();
        CAPTURE(before);
        if (before % 2 == 0) f.http.last().fail(HttpError::Unreachable);
        else f.http.last().answer(503);
        f.clock.settle();
        f.clock.advance(pause - 1ms);
        CHECK(f.http.count() == before);
        f.clock.advance(1ms);
        CHECK(f.http.count() == before + 1);
    }
    f.http.last().answer(200);
    f.clock.settle();
    CHECK(f.sync->payload() == completed(f.volume(0.3)));
    // The next version follows from the one before when the answer does not say it.
    f.sync->change(f.volume(0.4));
    f.clock.advance(500ms);
    CHECK(f.http.last().json()["version"] == 2);
    f.http.last().answer(503);
    f.clock.settle();
    f.clock.advance(1s);
    CHECK(f.http.last().isOpen());
}

TEST_CASE("a refused change is dropped")
{
    Fixture f;
    f.load(f.volume(0.8), 1);
    f.sync->change(f.volume(0.3));
    f.clock.advance(500ms);
    f.http.last().answer(422);
    f.clock.advance(1min);
    CHECK(f.http.count() == 2);
    CHECK(f.sync->payload() == f.volume(0.8));
}

TEST_CASE("a field that changes while it is saved is sent again")
{
    Fixture f;
    f.load(Json::object(), 1);
    f.sync->change(Json::object({{"volume", 0.3}, {"muted", true}}));
    f.clock.advance(500ms);
    f.sync->change(f.volume(0.4));
    f.clock.advance(1min);
    CHECK(f.http.count() == 2);
    f.http.last().answer(200, Json::object({{"data", Json::object({{"version", 2}})}}));
    f.clock.settle();
    f.clock.advance(500ms);
    CHECK(f.http.count() == 3);
    CHECK(f.http.last().json()["payload"] == completed(Json::object({{"volume", 0.4}, {"muted", true}})));
}

TEST_CASE("a change made before the first answer is sent on top of it")
{
    Fixture f;
    f.sync->change(f.volume(0.3));
    f.clock.advance(500ms);
    REQUIRE(f.http.count() == 1);
    f.http.last().fail(HttpError::Unreachable);
    f.clock.settle();
    CHECK(f.loaded == std::vector{f.volume(0.3)});
    f.clock.advance(1s);
    f.answerLoad(f.volume(0.8), 5);
    CHECK(f.http.last().json()["version"] == 5);
    CHECK(f.http.last().json()["payload"]["volume"] == 0.3);
}

TEST_CASE("a listener may delete the sync, and an answer after its end is ignored")
{
    Fixture f;
    f.sync->change(f.volume(0.3));
    f.scope.connect(f.sync->loaded, [&f](const Json &) { f.sync.reset(); });
    f.sync->load();
    f.clock.settle();
    f.http.last().answer(200);
    f.clock.advance(1min);
    CHECK(f.sync == nullptr);
    CHECK(f.http.count() == 1);
}
