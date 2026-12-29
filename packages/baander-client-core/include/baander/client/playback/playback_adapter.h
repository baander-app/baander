#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/time.h"

#include <cstdint>
#include <expected>
#include <functional>
#include <optional>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace baander::client {

/** A command of the playback session for one registration of this device. */
struct PlaybackCommand
{
    std::string id;
    /** The request or the transfer that it is a step of. */
    std::string attemptId;
    std::int64_t revision = 0;
    std::string incarnationId;
    std::int64_t epoch = 0;
    /** `prepare`, `quiesce`, `start`, `load`, `play`, `pause`, `stop`, `seek`, `volume`, `queue`, `rate` and others. */
    std::string type;
    /** `media`, `queue`, `currentTrackIndex`, `position`, `rate`, `desiredState` and what the type needs besides. */
    Json payload;
    WallTime expiresAt{};

    friend bool operator==(const PlaybackCommand &, const PlaybackCommand &) = default;
};

/** A command as a snapshot holds it; nothing for one that nobody could carry out. */
std::optional<PlaybackCommand> playbackCommandFrom(const Json &json);

struct PlaybackObservation
{
    /** `playing`, `paused` or `stopped`; `unknown` while the player is on its way to one of them. */
    std::string state = "stopped";
    /** Seconds. */
    double position = 0;
    /** 0 to 1. */
    std::optional<double> volume;
    /** How fast a book or an episode plays, 0.5 to 3; nothing for anything else. */
    std::optional<double> rate = {};

    friend bool operator==(const PlaybackObservation &, const PlaybackObservation &) = default;
};

/** What a player holds, in the playback protocol's terms. */
/** Songs by their public ids, and the one the queue stands on. */
struct QueuedSongs
{
    std::vector<std::string> ids;
    int index = 0;
};

struct PlaybackContent
{
    /** Null when nothing here could play on another device, as with a radio stream or a disc menu. */
    Json media;
    /** The queued songs behind a song; empty for a video. */
    std::vector<std::string> queue;
    int index = 0;
    /** `media` is loaded; otherwise it is the queued track that would play next. */
    bool loaded = false;
    /** The player is in use, by `media` or by something only this device can play. */
    bool busy = false;
    /** The queue as it is shown here, whatever plays. Unset on a device that only plays what it is sent. */
    std::optional<QueuedSongs> songs = {};
};

/** What the player observed after a step, or the server's rejection reason why there was none. */
using PlaybackOutcome = std::expected<PlaybackObservation, std::string>;

/** The reason itself when the server knows it, else `unknown`: a rejection always names a reason. */
std::string normalizedRejectionReason(std::string_view reason);

/**
 * The app's player as the playback session uses it. `done` is called once, during the call or later. A
 * player that cannot answer yet may keep it as long as it likes.
 */
class PlaybackAdapter
{
public:
    using Done = std::function<void(const PlaybackOutcome &)>;

    virtual ~PlaybackAdapter() = default;

    /** Makes the media of a transfer ready while what plays here goes on. */
    virtual void prepare(const PlaybackCommand &command, Done done) = 0;
    /** Pauses or stops, because playback moves to another device. */
    virtual void quiesce(Done done) = 0;
    /** Every other command. The observation has to show that it was carried out. */
    virtual void execute(const PlaybackCommand &command, Done done) = 0;
    virtual void stop(Done done) = 0;
    virtual PlaybackObservation observe() = 0;
    virtual PlaybackContent content() = 0;
    /** Drops media only prepared for a transfer the session no longer names. */
    virtual void dropPreparation() = 0;
    /** Silences media that still plays after the session stopped naming this device. */
    virtual void silenceLostPlayback() = 0;
};

/**
 * Lets an endpoint reach a player only while `isOpen` holds. A closed gate refuses media as busy and
 * answers what silences or observes as already stopped, so an endpoint that no longer owns the player
 * cannot stop what it plays for somebody else.
 */
class GatedPlaybackAdapter final : public PlaybackAdapter
{
public:
    GatedPlaybackAdapter(PlaybackAdapter &player, std::function<bool()> isOpen) : player_(player), isOpen_(std::move(isOpen)) {}

    void prepare(const PlaybackCommand &command, Done done) override;
    void quiesce(Done done) override;
    void execute(const PlaybackCommand &command, Done done) override;
    void stop(Done done) override;
    PlaybackObservation observe() override;
    PlaybackContent content() override;
    void dropPreparation() override;
    void silenceLostPlayback() override;

private:
    PlaybackAdapter &player_;
    const std::function<bool()> isOpen_;
};

} // namespace baander::client
