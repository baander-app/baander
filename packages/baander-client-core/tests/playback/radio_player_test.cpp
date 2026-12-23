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
    const auto refused = radio.play(stationWith("two", {{"", 1}}));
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
