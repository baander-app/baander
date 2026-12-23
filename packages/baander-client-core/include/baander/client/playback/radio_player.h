#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/playback/music_playback.h"

#include <cstddef>
#include <expected>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/**
 * Plays radio stations. It goes on to the station's next stream when one fails that has not played, and tells
 * the server which station the member listens to. The playback connects one that has played again.
 */
class RadioPlayer
{
public:
    enum class State { None, Connecting, Playing, Paused, Failed };

    /** Both have to outlive it. */
    RadioPlayer(Loop &loop, MusicPlayback &playback);

    /** Another member's client, which stays alive until it is replaced, or none. */
    void setApiClient(ApiClient *api);

    /** Plays the station, its most reliable stream first. The failure says why it cannot be played at all. */
    std::expected<void, std::string> play(Json station);
    void stop();
    /** Stops the station when it is the present one and still works, and plays it otherwise. */
    std::expected<void, std::string> toggle(Json station);

    /**
     * The station with what describeStation() adds, also after its last stream has failed; null when there is
     * none, and while its start waits for an answer, as in a party.
     */
    const Json &station() const { return playing_.station; }
    State state() const;
    /** `LIVE` for example; empty without a station. */
    std::string statusText() const;

    Signal<> changed;

private:
    struct Choice
    {
        Json station{};
        std::vector<std::string> streams{};
        std::size_t stream = 0;
    };

    void start(Choice choice);
    void playbackChanged(const MusicChange &change);
    void streamFailed();
    void report();
    void leave();

    Loop &loop_;
    MusicPlayback &playback_;
    ApiClient *api_ = nullptr;
    /** What was last asked of the playback, which may hold it. */
    Choice chosen_;
    Choice playing_;
    bool failed_ = false;
    /** The stream that the server was last told about; empty while it knows of none. */
    std::string reported_;
    Scope scope_;
};

/** `connecting`, `playing`, `paused` or `failed`, and nothing without a station. */
std::string_view nameOf(RadioPlayer::State state);

} // namespace baander::client
