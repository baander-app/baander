#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/playback/device_players.h"
#include "baander/client/playback/playback_adapter.h"

#include <expected>
#include <functional>
#include <optional>
#include <string>
#include <vector>

namespace baander::client {

/** The media of a video in the playback protocol's form. It names the title only when the protocol knows its kind. */
Json videoMedia(const std::string &videoId, const std::string &titleKind, const std::string &titleId);

/**
 * Carries out the commands of a playback session on the music, the books and the videos of this device.
 *
 * On a device of its own the listener starts most of what plays, so with local playback this reports what
 * the players have loaded and not what it started. It then goes on with a song where the other device left
 * it, pauses what moves away, so that a transfer that fails loses nothing, and leaves the queue in place
 * when playback stops. A box that only plays what it is sent stops and forgets instead.
 */
class PlaybackCommands final : public PlaybackAdapter
{
public:
    PlaybackCommands(Loop &loop, const DevicePlayers &players);

    void setLocalPlayback(bool local) { local_ = local; }
    /** For the titles of videos. The client stays alive until it is replaced. */
    void setApiClient(ApiClient *api) { api_ = api; }
    /** Without a picture, as on a phone in a pocket, no video starts. Music does. */
    void setShowsPicture(bool shows) { showsPicture_ = shows; }

    void prepare(const PlaybackCommand &command, Done done) override;
    void quiesce(Done done) override;
    void execute(const PlaybackCommand &command, Done done) override;
    void stop(Done done) override;
    PlaybackObservation observe() override;
    PlaybackContent content() override;
    /** Nothing is kept for a transfer, so there is nothing to drop. */
    void dropPreparation() override {}
    void silenceLostPlayback() override;

    /** A command starts a song, a book or an episode. */
    Signal<> musicStarted;
    /** A command opens a video of this title. */
    Signal<const std::string &> videoStarted;
    /** What played was stopped. */
    Signal<> stopped;

private:
    enum class Kind { Nothing, Song, Spoken, Video };

    /** The start under way. The next one, a stop or a pause for a transfer ends it. */
    struct Start
    {
        Kind kind = Kind::Nothing;
        /** The state to reach. */
        std::string wanted;
        Done done;
    };

    /** What the players hold, nothing while they are idle or play what no other device could. */
    Kind loadedKind() const;
    /** Nothing where the device has a volume of its own. */
    std::optional<double> volume() const;
    Json heldVideo() const;

    /** Why this device cannot start the media now. */
    std::optional<std::string> refusalOf(const Json &media) const;
    void begin(Kind kind, bool paused, Done done);
    /** Ends the start under way as superseded. */
    void supersede();
    void finish(const PlaybackOutcome &outcome);
    /** Waits until the players have reached the wanted state. */
    void await(milliseconds longest);
    void check();

    void play(const Json &payload, Done done);
    void start(const Json &payload, Done done);
    void startMedia(const Json &payload, bool paused, Done done);
    void startSong(const Json &payload);
    void playSong(const Json &payload, Json::Array tracks, int index);
    void startSpoken(const Json &payload);
    /** Leaves the video for what the music playback is about to play. */
    void takeMusic(Kind kind);
    void startVideo(const Json &payload);
    void openVideo(const Json &payload, const std::string &title);
    void selectSubtitle(const Json &payload, const Done &done);
    void setVolume(const Json &volume, const Done &done);
    void applyQueue(const Json &payload, Done done);
    /** Reads the songs of the queue that are not known yet. The reason is why the current one cannot play. */
    void resolveQueue(const Json &payload, std::function<void(const std::expected<void, std::string> &)> done);
    void whenKnown(const std::vector<std::string> &ids, std::function<void(bool)> then);
    /** Stops both players and leaves the position they were at. */
    PlaybackObservation halt();

    Loop &loop_;
    const DevicePlayers players_;
    ApiClient *api_ = nullptr;
    bool local_ = false;
    bool showsPicture_ = true;
    /** What a command started last, on a device that plays only what it is sent. */
    Kind started_ = Kind::Nothing;
    std::optional<Start> start_;
    Timer longest_;
    Scope starting_;
    Scope scope_;
};

} // namespace baander::client
