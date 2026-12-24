#pragma once

#include "baander/client/playback/playback_adapter.h"

#include "support/fake_playback_server.h"

#include <functional>
#include <string>
#include <utility>
#include <vector>

namespace baander::client::test {

/** A player that obeys at once. `listener*` is what somebody at this device does with it. */
class FakePlaybackAdapter final : public PlaybackAdapter
{
public:
    PlaybackContent held;
    PlaybackObservation state{.state = "stopped", .position = 0, .volume = 1.0};
    std::vector<std::string> calls;
    /** The reason why it refuses every step, when it does. */
    std::string refusal;
    /** Keeps the answers for the test to give. */
    bool silent = false;
    std::vector<Done> waiting;
    std::function<void()> changed = [] {};

    void listenerPlays(const std::vector<std::string> &songs, int index, double position = 0)
    {
        held = {FakePlaybackServer::song(songs.at(static_cast<std::size_t>(index))), songs, index, true, true, QueuedSongs{songs, index}};
        state = {.state = "playing", .position = position, .volume = 1.0};
        changed();
    }

    void listenerSets(std::string observed)
    {
        state.state = std::move(observed);
        if (state.state == "stopped") held.loaded = held.busy = false;
        changed();
    }

    void prepare(const PlaybackCommand &command, Done done) override
    {
        calls.emplace_back("prepare");
        PlaybackObservation prepared = state;
        prepared.position = command.payload["position"].number();
        answer(done, prepared);
    }

    void quiesce(Done done) override
    {
        calls.emplace_back("quiesce");
        if (refusal.empty()) state.state = "paused";
        report(done);
    }

    void execute(const PlaybackCommand &command, Done done) override
    {
        const Json &payload = command.payload;
        if (command.type == "stop") return stop(std::move(done));
        calls.push_back(command.type);
        if (command.type == "start" || command.type == "load") {
            std::vector<std::string> queue;
            for (const Json &id : payload["queue"].items()) queue.push_back(id.string());
            const int index = static_cast<int>(payload["currentTrackIndex"].integer());
            held = {payload["media"], queue, index, true, true, QueuedSongs{queue, index}};
            state = {.state = payload["desiredState"].string(), .position = payload["position"].number(), .volume = 1.0};
        } else if (command.type == "play") {
            state.state = "playing";
        } else if (command.type == "pause") {
            state.state = "paused";
        } else if (command.type == "seek") {
            state.position = payload["position"].number();
        }
        report(done);
    }

    void stop(Done done) override
    {
        calls.emplace_back("stop");
        // The app's players tell of their stop before it is complete.
        changed();
        held.loaded = held.busy = false;
        state.state = "stopped";
        report(done);
    }

    PlaybackObservation observe() override { return state; }
    PlaybackContent content() override { return held; }
    void dropPreparation() override { calls.emplace_back("drop"); }
    void silenceLostPlayback() override { stop([](const PlaybackOutcome &) {}); }

private:
    void answer(const Done &done, const PlaybackObservation &observation)
    {
        if (silent) waiting.push_back(done);
        else done(refusal.empty() ? PlaybackOutcome(observation) : std::unexpected(refusal));
    }

    void report(const Done &done)
    {
        answer(done, state);
        changed();
    }
};

} // namespace baander::client::test
