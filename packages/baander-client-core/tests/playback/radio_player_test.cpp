#include "baander/client/playback/radio_player.h"

#include "playback/music_fixture.h"

#include <doctest/doctest.h>

#include <string>
#include <utility>
#include <vector>

using namespace baander::client;
using namespace baander::client::test;
using namespace std::chrono_literals;
using State = RadioPlayer::State;

namespace {

Json stationWith(const char *id, std::initializer_list<std::pair<const char *, double>> streams)
{
    Json list = Json::array();
    for (const auto &[url, reliability] : streams) list.append(Json::object({{"url", url}, {"reliability", reliability}}));
    return Json::object({{"publicId", id}, {"name", "Radio One"}, {"country", "DK"}, {"logo", "logo"}, {"streams", std::move(list)}});
}

constexpr const char *kFirst = "https://radio.baander.app/first";
constexpr const char *kSecond = "https://radio.baander.app/second";

struct Fixture : MusicFixture
{
    Fixture()
    {
        radio.setApiClient(&api);
        listening = radio.changed.connect([this] {
            if (states.empty() || states.back() != radio.statusText()) states.push_back(radio.statusText());
        });
    }

    /** What the server was told of the station, each as its stream or as a stop. */
    std::vector<std::string> told()
    {
        std::vector<std::string> sessions;
        for (std::size_t index = 0; index < http.count(); ++index) {
            if (target(index) == "/api/radio/session/start") sessions.push_back(http.at(index).json()["streamUrl"].string());
            if (target(index) == "/api/radio/session/stop") sessions.push_back("stop");
        }
        return sessions;
    }

    /** The address of every stream the player was given. */
    std::vector<std::string> opened() const
    {
        std::vector<std::string> streams;
        for (const PlayerItem &item : player.opens) streams.push_back(item.url);
        return streams;
    }

    const Json one = stationWith("one", {{kSecond, 0.4}, {"", 1}, {kFirst, 0.9}});
    RadioPlayer radio{clock.loop, *playback};
    std::vector<std::string> states;
    Connection listening;
};

using Texts = std::vector<std::string>;

} // namespace

TEST_CASE_FIXTURE(Fixture, "the most reliable stream plays, and the server learns of one start and one stop")
{
    CHECK(radio.play(one));
    CHECK(player.current().url == kFirst);
    CHECK(radio.state() == State::Connecting);
    run();
    CHECK(radio.state() == State::Playing);
    CHECK(playback->radio()->stationId == "one");
    CHECK(radio.station()["placeText"] == Json("DK"));
    playback->pause();
    CHECK(radio.state() == State::Paused);
    playback->resume();
    run();
    CHECK(states == Texts{"Connecting…", "LIVE", "Paused", "LIVE"});
    radio.stop();
    run();
    CHECK(radio.state() == State::None);
    CHECK(radio.station().isNull());
    CHECK(told() == Texts{kFirst, "stop"});
    radio.stop();
    CHECK(told().size() == 2);
}

TEST_CASE_FIXTURE(Fixture, "a station whose first stream fails plays its second")
{
    player.opening = FakePlayer::Opening::Fails;
    CHECK(radio.play(one));
    clock.loop.post([this] { player.opening = FakePlayer::Opening::Works; });
    run();
    CHECK(player.current().url == kSecond);
    CHECK(radio.state() == State::Playing);
    CHECK(states == Texts{"Connecting…", "Trying stream 2…", "LIVE"});
    radio.stop();
    run();
    CHECK(told() == Texts{kSecond, "stop"});
}

TEST_CASE_FIXTURE(Fixture, "a stream that never starts is given up for the next one")
{
    player.opening = FakePlayer::Opening::NeverAnswers;
    CHECK(radio.play(one));
    advance(29s);
    CHECK(player.current().url == kFirst);
    advance(2s);
    CHECK(player.current().url == kSecond);
    CHECK(radio.statusText() == "Trying stream 2…");
    advance(31s);
    CHECK(radio.state() == State::Failed);
    CHECK(radio.statusText() == "Unavailable");
    CHECK(playback->errorMessage() == "The radio stream could not be played.");
    CHECK(told().empty());
    CHECK(radio.station()["publicId"] == Json("one"));

    player.opening = FakePlayer::Opening::Works;
    CHECK(radio.play(one));
    run();
    CHECK(radio.state() == State::Playing);
    CHECK(told() == Texts{kFirst});
}

TEST_CASE_FIXTURE(Fixture, "another station takes over without a stop")
{
    CHECK(radio.play(one));
    run();
    CHECK(radio.play(stationWith("two", {{"https://radio.baander.app/two", 1}})));
    run();
    CHECK(radio.station()["publicId"] == Json("two"));
    CHECK(told() == Texts{kFirst, "https://radio.baander.app/two"});
}

TEST_CASE_FIXTURE(Fixture, "music ends the radio")
{
    CHECK(radio.play(one));
    run();
    start(songs({"a"}));
    CHECK(radio.state() == State::None);
    CHECK(told() == Texts{kFirst, "stop"});
}

TEST_CASE_FIXTURE(Fixture, "a station that is held is not there before it starts")
{
    std::vector<PlaybackIntent> held;
    authority.watch([&held](const PlaybackIntent &intent) {
        held.push_back(intent);
        return true;
    });
    CHECK(radio.play(one));
    run();
    CHECK(radio.station().isNull());
    REQUIRE(held.size() == 1);
    authority.watch({});
    held[0].start();
    run();
    CHECK(radio.state() == State::Playing);
}

TEST_CASE_FIXTURE(Fixture, "a stream that is not the chosen station's is not shown as that station")
{
    CHECK(radio.play(one));
    run();
    CHECK(playback->playRadio({.url = "https://radio.baander.app/other", .title = "Other", .stationId = "other", .artworkUrl = {}}));
    run();
    CHECK(radio.state() == State::None);
    CHECK(told() == Texts{kFirst, "stop"});
}

TEST_CASE_FIXTURE(Fixture, "one press plays a station and the next one stops it")
{
    CHECK(radio.toggle(one));
    run();
    CHECK(radio.state() == State::Playing);
    CHECK(radio.toggle(stationWith("two", {{"https://radio.baander.app/two", 1}})));
    CHECK(radio.station()["publicId"] == Json("two"));
    CHECK(radio.toggle(radio.station()));
    CHECK(radio.state() == State::None);

    player.opening = FakePlayer::Opening::Fails;
    CHECK(radio.toggle(one));
    run();
    CHECK(radio.state() == State::Failed);
    player.opening = FakePlayer::Opening::Works;
    CHECK(radio.toggle(one));
    run();
    CHECK(radio.state() == State::Playing);
}

TEST_CASE_FIXTURE(Fixture, "a station without a stream says so and leaves what plays")
{
    CHECK(radio.play(one));
    run();
    const auto refused = radio.play(stationWith("two", {{"", 1}, {"file:///etc/hostname", 1}}));
    REQUIRE(!refused);
    CHECK(refused.error() == "Radio One has no streams.");
    CHECK(radio.station()["publicId"] == Json("one"));
    CHECK(radio.state() == State::Playing);
}

TEST_CASE_FIXTURE(Fixture, "another member's server is not told that the station ends")
{
    CHECK(radio.play(one));
    run();
    radio.setApiClient(nullptr);
    radio.stop();
    run();
    CHECK(told() == Texts{kFirst});
}

TEST_CASE_FIXTURE(Fixture, "a station that is paused while it connects stays silent when its stream fails")
{
    player.opening = FakePlayer::Opening::NeverAnswers;
    CHECK(radio.play(one));
    playback->pause();
    player.end(PlayerEnd::Failed);
    advance(1min);
    CHECK(radio.state() == State::Paused);
    CHECK(player.opens.size() == 1);

    player.opening = FakePlayer::Opening::Fails;
    playback->togglePause();
    CHECK(radio.state() == State::Connecting);
    run();
    CHECK(opened() == Texts{kFirst, kFirst, kSecond});
    CHECK(radio.state() == State::Failed);
}

TEST_CASE_FIXTURE(Fixture, "a station that drops is connected again")
{
    CHECK(radio.play(one));
    run();
    player.playTo(60);
    player.end();
    CHECK(radio.state() == State::Connecting);
    CHECK(playback->isRecovering());
    run();
    CHECK(radio.state() == State::Playing);
    CHECK(opened() == Texts{kFirst, kFirst});
    player.playTo(1);
    CHECK_FALSE(playback->isRecovering());
    CHECK(states == Texts{"Connecting…", "LIVE", "Connecting…", "LIVE"});
    // The station needs no answer of the server.
    down = true;
    player.end();
    run();
    CHECK(opened() == Texts{kFirst, kFirst, kFirst});
    CHECK(told() == Texts{kFirst});
}

TEST_CASE_FIXTURE(Fixture, "a station that drops is tried on each of its streams for two minutes")
{
    constexpr const char *kThird = "https://radio.baander.app/third";
    CHECK(radio.play(stationWith("one", {{kFirst, 0.9}, {kSecond, 0.4}, {kThird, 0.1}})));
    run();
    player.playTo(60);
    SUBCASE("which fail") { player.opening = FakePlayer::Opening::Fails; }
    SUBCASE("which stay silent") { player.opening = FakePlayer::Opening::NeverAnswers; }
    player.end();
    advance(115s);
    CHECK(radio.state() == State::Connecting);
    REQUIRE(player.opens.size() > 6);
    const Texts streams = opened();
    CHECK(Texts(streams.begin(), streams.begin() + 6) == Texts{kFirst, kFirst, kSecond, kThird, kFirst, kSecond});

    advance(10s);
    CHECK(radio.state() == State::Failed);
    CHECK(playback->errorMessage() == "Playback was interrupted and could not reconnect. Press play to try again.");
    CHECK(player.items.empty());
    const std::size_t tried = player.opens.size();
    advance(3min);
    CHECK(player.opens.size() == tried);
    CHECK(told() == Texts{kFirst});
}

TEST_CASE_FIXTURE(Fixture, "a station that comes back on its other stream says so")
{
    CHECK(radio.play(one));
    run();
    player.playTo(60);
    player.opening = FakePlayer::Opening::Fails;
    player.end();
    run();
    REQUIRE(opened() == Texts{kFirst, kFirst});
    player.opening = FakePlayer::Opening::Works;
    advance(2s);
    CHECK(radio.state() == State::Playing);
    CHECK(player.current().url == kSecond);
    CHECK(states == Texts{"Connecting…", "LIVE", "Connecting…", "Trying stream 2…", "LIVE"});
    CHECK(told() == Texts{kFirst, kSecond});
}

TEST_CASE_FIXTURE(Fixture, "a pause, a stop and another station end the attempts")
{
    CHECK(radio.play(one));
    run();
    player.playTo(60);
    player.opening = FakePlayer::Opening::Fails;
    player.end();
    advance(3s);
    SUBCASE("a pause")
    {
        playback->togglePause();
        const std::size_t tried = player.opens.size();
        advance(3min);
        CHECK(radio.state() == State::Paused);
        CHECK(player.opens.size() == tried);
        player.opening = FakePlayer::Opening::Works;
        playback->togglePause();
        run();
        CHECK(radio.state() == State::Playing);
    }
    SUBCASE("a stop")
    {
        radio.stop();
        const std::size_t tried = player.opens.size();
        advance(3min);
        CHECK(radio.state() == State::None);
        CHECK(player.opens.size() == tried);
    }
    SUBCASE("another station")
    {
        CHECK(radio.play(stationWith("two", {{"https://radio.baander.app/two", 1}})));
        run();
        // It has not played.
        CHECK(radio.state() == State::Failed);
        const std::size_t tried = player.opens.size();
        advance(3min);
        CHECK(player.opens.size() == tried);
        CHECK(opened().back() == "https://radio.baander.app/two");
    }
}

TEST_CASE_FIXTURE(Fixture, "a station that drops during a pause waits for the listener")
{
    CHECK(radio.play(one));
    run();
    player.playTo(60);
    playback->pause();
    player.end();
    advance(3min);
    CHECK(radio.state() == State::Paused);
    CHECK(player.opens.size() == 1);
    player.opening = FakePlayer::Opening::Fails;
    playback->togglePause();
    advance(1min);
    // It has played, so the first failure is not the end.
    CHECK(radio.state() == State::Connecting);
    CHECK(player.opens.size() > 3);
}

TEST_CASE_FIXTURE(Fixture, "a stream that says only that it cannot be heard here is given up for the next one")
{
    CHECK(radio.play(one));
    run();
    player.playTo(12);
    player.end();
    run();
    CHECK(opened() == Texts{kFirst, kSecond});
}

TEST_CASE_FIXTURE(Fixture, "a client of a television leaves the second try to its device")
{
    playback->setLocalPlayback(false, "tv");
    CHECK(radio.play(stationWith("two", {{"https://radio.baander.app/two", 1}})));
    run();
    player.playTo(60);
    player.end();
    run();
    CHECK(radio.state() == State::Failed);
    CHECK(player.opens.size() == 1);
}
