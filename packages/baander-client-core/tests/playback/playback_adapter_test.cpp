#include "baander/client/playback/playback_adapter.h"
#include "support/fake_playback_adapter.h"

#include <doctest/doctest.h>

#include <optional>
#include <string>
#include <vector>

using namespace baander::client;

namespace {

PlaybackCommand named(const char *type)
{
    PlaybackCommand command;
    command.type = type;
    return command;
}

} // namespace

TEST_CASE("a closed gate keeps an endpoint from a player that somebody else uses")
{
    test::FakePlaybackAdapter player;
    player.listenerPlays({"s1"}, 0, 40);
    bool open = false;
    GatedPlaybackAdapter gate(player, [&] { return open; });
    PlaybackOutcome outcome;
    const auto keep = [&](const PlaybackOutcome &reached) { outcome = reached; };
    const PlaybackObservation silent{.state = "stopped", .position = 0, .volume = {}};

    gate.prepare(named("prepare"), keep);
    CHECK(outcome.error() == "destination_busy");
    gate.execute(named("start"), keep);
    CHECK(outcome.error() == "destination_busy");
    gate.execute(named("stop"), keep);
    CHECK(outcome.value() == silent);
    gate.quiesce(keep);
    gate.stop(keep);
    CHECK(outcome.value() == silent);
    gate.dropPreparation();
    gate.silenceLostPlayback();
    CHECK(gate.observe() == silent);
    CHECK_FALSE(gate.content().busy);
    CHECK(player.calls.empty());
    CHECK(player.state.state == "playing");

    open = true;
    CHECK(gate.observe().position == 40);
    CHECK(gate.content().busy);
    gate.prepare(named("prepare"), keep);
    CHECK(outcome.has_value());
    gate.execute(named("pause"), keep);
    CHECK(outcome.value().state == "paused");
    gate.dropPreparation();
    gate.stop(keep);
    CHECK(player.calls == std::vector<std::string>{"prepare", "pause", "drop", "stop"});
}
