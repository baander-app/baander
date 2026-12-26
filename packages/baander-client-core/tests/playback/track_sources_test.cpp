#include "baander/client/playback/track_sources.h"

#include "media/api_fixture.h"
#include "support/fake_player.h"

#include <doctest/doctest.h>

#include <string>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

struct Fixture : test::ApiFixture
{
    Fixture()
    {
        sources.setApiClient(&api);
        scope.connect(sources.resolved, [this](const std::string &track) { resolved.push_back(track); });
        scope.connect(sources.progressed, [this](const std::string &) { ++progress; });
    }

    void resolve(const std::string &track)
    {
        sources.resolve(track, [this](const TrackSources::Address &address) { addresses.push_back(address); });
        clock.settle();
    }

    void answer(const Json &body, int status = 200)
    {
        http.last().answer(status, body);
        clock.settle();
    }

    void answerUrl(seconds lifetime)
    {
        const auto expires = std::chrono::duration_cast<seconds>((clock.loop.wallNow() + lifetime).time_since_epoch()).count();
        answer(Json::object({{"kind", "original"}, {"url", "https://media.baander.app/a?exp=" + std::to_string(expires)}}));
    }

    /** Makes the encode's buffer and lets the player want it. */
    BufferId want(const std::string &track, const std::set<BufferId> &read = {})
    {
        const BufferId id = sources.buffer(track);
        sources.fill(id, read);
        clock.settle();
        return id;
    }

    test::FakePlayer player{clock.loop};
    TrackSources sources{clock.loop, player, {}};
    std::vector<TrackSources::Address> addresses;
    std::vector<std::string> resolved;
    int progress = 0;
    Scope scope;
};

} // namespace

TEST_CASE("one request answers everyone who waits, and its address is good until a minute before it expires")
{
    Fixture f;
    f.resolve("a");
    f.resolve("a");
    CHECK(f.http.count() == 1);
    CHECK(f.target(0) == "/api/stream/delivery");
    CHECK(f.http.last().json()["id"].string() == "a");
    CHECK_FALSE(f.sources.isKnown("a"));
    f.answerUrl(300s);
    REQUIRE(f.addresses.size() == 2);
    CHECK(f.addresses[1]->starts_with("https://media.baander.app/a?exp="));
    CHECK(f.resolved == std::vector<std::string>{"a"});

    f.clock.advance(239s);
    f.resolve("a");
    CHECK(f.addresses.size() == 3);
    CHECK(f.http.count() == 1);
    f.clock.advance(3s);
    CHECK_FALSE(f.sources.isKnown("a"));
    f.resolve("a");
    CHECK(f.http.count() == 2);
}

TEST_CASE("a refusal says whether asking again helps")
{
    Fixture f;
    for (const auto &[status, temporary] : std::vector<std::pair<int, bool>>{{409, false}, {404, false}, {408, true}, {429, true}, {503, true}}) {
        f.resolve("a");
        f.answer(test::refusal("Refused.", Json::object({{"reason", "why"}})), status);
        REQUIRE_FALSE(f.addresses.back());
        CHECK(f.addresses.back().error().message == "Refused.");
        CHECK(f.addresses.back().error().reason == "why");
        CHECK(f.addresses.back().error().temporary == temporary);
    }
    f.resolve("a");
    f.http.last().fail(HttpError::Unreachable);
    f.clock.settle();
    CHECK(f.addresses.back().error().temporary);
    CHECK(f.resolved.empty());
}

TEST_CASE("a refusal says whether its reason lies in the track")
{
    Fixture f;
    f.resolve("a");
    f.answer(Json::object({{"kind", "incompatible"}, {"reason", "audio_transcoding_disabled"}}));
    CHECK(f.addresses.back().error().ofTrack);
    // A 403 or 404 here is about the member or the server, which answers for every track in this way.
    for (const auto &[status, ofTrack] : std::vector<std::pair<int, bool>>{{409, true}, {400, false}, {403, false}, {404, false}, {429, false}, {503, false}}) {
        CAPTURE(status);
        f.resolve("a");
        f.answer(test::refusal("Refused."), status);
        CHECK(f.addresses.back().error().ofTrack == ofTrack);
    }
    f.sources.setApiClient(nullptr);
    f.resolve("a");
    CHECK_FALSE(f.addresses.back().error().ofTrack);

    for (const auto &[status, refused] : std::vector<std::pair<int, bool>>{{403, true}, {404, true}, {409, true}, {429, false}, {500, false}}) {
        CAPTURE(status);
        Fixture encoded;
        encoded.want("a");
        CHECK_FALSE(encoded.sources.isRefused("a"));
        encoded.answer(test::refusal("Refused."), status);
        CHECK(encoded.sources.isRefused("a") == refused);
    }
}

TEST_CASE("without an id, a member or an address a track has no source")
{
    Fixture f;
    f.resolve("");
    CHECK(f.addresses.back().error().message == "The track has no public id.");
    f.resolve("a");
    f.answer(Json::object({{"kind", "original"}, {"url", ""}}));
    CHECK_FALSE(f.addresses.back());
    f.sources.setApiClient(nullptr);
    f.resolve("a");
    CHECK(f.addresses.back().error().message == "No authenticated API client is available.");
}

TEST_CASE("an answer for another member, another party or a forgotten track is not used")
{
    Fixture f;
    f.resolve("a");
    CHECK_FALSE(f.sources.forget("a"));
    f.answerUrl(1h);
    CHECK(f.addresses.empty());

    f.resolve("a");
    f.sources.setParty("friday");
    f.answerUrl(1h);
    CHECK(f.addresses.empty());
    f.resolve("a");
    CHECK(f.http.last().json()["party"].string() == "friday");
    f.sources.setApiClient(nullptr);
    f.sources.setApiClient(&f.api);
    f.answerUrl(1h);
    CHECK(f.addresses.empty());
}

TEST_CASE("forgetting tells whether the address had expired, and a refused file is asked for as an encode")
{
    Fixture f;
    f.resolve("a");
    f.answerUrl(100s);
    CHECK_FALSE(f.sources.forget("a"));
    f.resolve("a");
    f.answerUrl(100s);
    f.clock.advance(102s);
    CHECK(f.sources.forget("a"));
    CHECK_FALSE(f.sources.forget("a"));
    f.sources.refuseFile("a");
    f.resolve("a");
    CHECK(f.http.last().json()["sourcePlaybackFailed"].boolean());
    f.answer(Json::object({{"kind", "encoded"}}));
    CHECK(f.addresses.back().value() == "");
    CHECK(f.sources.isEncoded("a"));
}

TEST_CASE("the bytes of an encode go to the player's buffer, once it wants them")
{
    Fixture f;
    const BufferId id = f.sources.buffer("a");
    CHECK(f.sources.buffer("a") == id);
    f.clock.settle();
    CHECK(f.http.count() == 0);
    f.want("a");
    f.want("a");
    REQUIRE(f.http.count() == 1);
    CHECK(f.target(0) == "/api/stream/track?format=opus&id=a");
    CHECK(f.http.last().header("Accept") == "*/*");
    CHECK_FALSE(f.http.last().header("DPoP").empty());
    CHECK(f.http.last().request.sink == f.player.buffers[id].sink);
    f.http.last().head(200);
    CHECK(f.http.last().place == HttpBody::Sink);
    CHECK_FALSE(f.sources.isWhole("a"));
    f.http.last().done({});
    f.clock.settle();
    CHECK(f.sources.isWhole("a"));
    CHECK(f.player.buffers[id].whole == true);
}

TEST_CASE("an encode waits for a free slot for two minutes")
{
    Fixture f;
    const BufferId id = f.want("a");
    f.http.last().answer(503, {}, {{"Retry-After", "20"}});
    f.clock.settle();
    CHECK(f.progress == 1);
    f.clock.advance(19s);
    CHECK(f.http.count() == 1);
    f.clock.advance(1s);
    CHECK(f.http.count() == 2);
    // Without a time to wait it is five seconds.
    f.http.last().answer(503);
    f.clock.settle();
    f.clock.advance(5s);
    CHECK(f.http.count() == 3);
    f.http.last().answer(503, {}, {{"Retry-After", "100"}});
    f.clock.settle();
    REQUIRE(f.sources.failure("a") != nullptr);
    CHECK(f.sources.failure("a")->status == 503);
    CHECK(f.player.buffers[id].whole == false);
    // The next one begins again.
    CHECK(f.sources.buffer("a") != id);
    CHECK(f.sources.failure("a") == nullptr);
    CHECK(f.player.buffers[id].dropped);
}

TEST_CASE("the latest four encodes stay, and those that an item reads")
{
    Fixture f;
    const BufferId first = f.want("a");
    const BufferId second = f.want("b");
    f.want("c");
    f.want("d");
    CHECK_FALSE(f.player.buffers[first].dropped);
    f.want("e", {first});
    CHECK_FALSE(f.player.buffers[first].dropped);
    CHECK(f.player.buffers[second].dropped);
    CHECK_FALSE(f.http.at(1).isOpen());
    CHECK(f.http.at(0).isOpen());
}

TEST_CASE("a buffer that cannot keep its bytes fails and stops the request")
{
    Fixture f;
    const BufferId id = f.want("a");
    f.sources.lose(id);
    REQUIRE(f.sources.failure("a") != nullptr);
    CHECK_FALSE(f.http.last().isOpen());
    CHECK(f.player.buffers[id].whole == false);
}

TEST_CASE("dropped encodes are not requested any more")
{
    Fixture f;
    const BufferId id = f.want("a");
    f.sources.setParty("friday");
    CHECK(f.player.buffers[id].dropped);
    CHECK_FALSE(f.http.last().isOpen());
    f.want("a");
    CHECK(f.target(1) == "/api/stream/track?format=opus&id=a&party=friday");
    f.http.last().answer(503);
    f.clock.settle();
    f.sources.dropEncode("a");
    f.clock.advance(1min);
    CHECK(f.http.count() == 2);
}
