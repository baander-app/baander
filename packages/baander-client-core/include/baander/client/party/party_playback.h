#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/party/party_client.h"
#include "baander/client/party/party_player.h"
#include "baander/client/playback/playback_authority.h"

#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/**
 * The speed that brings a player back to the party's position, 1 when it is close enough. Nothing when
 * it is too far away for that and has to seek. `drift` is the player's position minus the party's.
 */
std::optional<double> partySpeed(PartyMediaKind kind, double drift);

enum class PartyMode {
    /** The account is in no party. */
    Idle,
    /** No device plays the party for the member. */
    Standby,
    /** Another device does. */
    Elsewhere,
    /** This device does. */
    Following,
    /** The member went on alone on this device. */
    SteppedOut,
};

/** `idle`, `standby`, `elsewhere`, `following` or `stepped-out`. */
std::string_view partyModeName(PartyMode mode);

/** What the listener wanted to start while in a party. */
struct PartyPendingStart
{
    std::string title;
    /** `song`, `video` or empty. */
    std::string kind;
    /** The party could play it. */
    bool addable = false;

    friend bool operator==(const PartyPendingStart &, const PartyPendingStart &) = default;
};

enum class PartyStartChoice {
    /** Leaves the party and starts it. */
    Leave,
    /** Gives it to the party. */
    Add,
    /** Drops it. */
    Cancel,
};

enum class PartyMessageKind { Info, Error };

/**
 * Plays the followed party on this device while it is the one that plays for the member. It keeps the
 * media at the party's position, reports this device to the party, and takes PlaybackAuthority as
 * `Party`: the listener's play, pause, seek and skip become commands to the party, or a step out for a
 * member without control. While the party plays on another device, or on none, only the start of
 * something else is held here, until the listener says whether it may end their part in the party.
 *
 * A listener may call this object or destroy it.
 */
class PartyPlayback
{
public:
    /**
     * `device` names this device to the party, as it does to the playback session. The others have to
     * outlive this object.
     */
    PartyPlayback(Loop &loop, PartyClient &client, PartyPlayer &player, PlaybackAuthority &authority, std::string device);
    ~PartyPlayback();

    PartyMode mode() const { return mode_; }
    /** The party has this device's players. */
    bool playsHere() const { return mode_ == PartyMode::Following || mode_ == PartyMode::SteppedOut; }
    /** The picture of what the party plays here, which its members may read without access to the title itself. */
    std::string artworkPath() const;
    /** What is held until resolvePendingStart(). */
    std::optional<PartyPendingStart> pendingStart() const;

    /** Follows a party the account has just joined or started, and plays it on this device. */
    void enter(const std::string &session);
    /** Makes this device the one that plays for the member. False without a connection. */
    bool playHere();
    /** Steps out of the party on this device, which pauses here and lets the party go on. */
    void stepOut();
    /** Goes to the party's position and follows it again. */
    void backToParty();
    void leave();
    void resolvePendingStart(PartyStartChoice choice);
    /** Loads an item that failed again now. */
    void retry();

    /** The party, the connection to it, or what this device plays of it changed. */
    Signal<> changed;
    Signal<> pendingStartChanged;
    /** Something to tell the listener. */
    Signal<const std::string &, PartyMessageKind> message;
    /** The party was left for this, so it can start now. */
    Signal<const PlaybackIntent &> playRequested;

private:
    /** This device's playback of one party. */
    struct Taken
    {
        std::string party;
        PartyMediaKind kind = PartyMediaKind::Song;
        std::string requestedItem;
        std::string loadedItem;
        /** The item whose failure the listener was told about. */
        std::string failedItem;
        /** When the failed item may be loaded again. */
        std::optional<MonotonicTime> retryAt;
        /** Other members hold all of the party's streams. */
        bool noStream = false;
        std::optional<MonotonicTime> seekStartedAt;
        /** The position that the paused media was last sent to. */
        std::optional<double> restsAt;
        std::optional<MonotonicTime> reportedAt;
        std::string reportedItem;
    };

    void evaluate();
    void setMode(PartyMode mode);
    PlaybackAuthority::Handler router();
    void take(const Json &party);
    void release();

    void tick();
    void step();
    void load(const Json &item, double position);
    void loadFailed(const std::string &item, const PartyPlayerState &player);
    /** Moves media that goes on playing to the party's position. */
    void catchUp(double target, std::optional<double> duration);
    void reportDue();
    std::optional<double> targetPosition() const;

    /** Whether the party dealt with what the listener asked of playback. */
    bool route(const PlaybackIntent &intent);
    bool steers() const { return mode_ == PartyMode::Following && client_.hasControl(); }
    /** Pauses here and goes on alone. True when the member followed until now, so that `changed` is due. */
    bool goAlone();
    void play();
    void pause();
    void seekFor(double position);
    void skip();
    void holdStart(const PlaybackIntent &intent);
    void addToParty(const PlaybackIntent &intent);

    Loop &loop_;
    PartyClient &client_;
    PartyPlayer &player_;
    PlaybackAuthority &authority_;
    const std::string device_;
    Timer syncTimer_;
    /** The player reports in the middle of what it does, and a step may command it again. */
    Timer playerChanged_;
    PartyMode mode_ = PartyMode::Idle;
    std::optional<Taken> taken_;
    /** A step out or back asked for here, which the party's state does not show yet. */
    std::optional<PartyMode> localStep_;
    /** The next step seeks, whatever the drift. */
    bool seekNow_ = true;
    /** How far ahead a seek of playing media aims, in seconds: the time the last one took. */
    double seekLead_;
    std::optional<PlaybackIntent> pendingStart_;
    Scope scope_;
};

} // namespace baander::client
