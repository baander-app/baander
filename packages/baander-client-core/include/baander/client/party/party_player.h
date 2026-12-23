#pragma once

#include "baander/client/base/signal.h"

#include <string>

namespace baander::client {

enum class PartyMediaKind { Song, Video };

/** A party's item as the player needs it. */
struct PartyMedia
{
    std::string party;
    PartyMediaKind kind = PartyMediaKind::Song;
    std::string mediaId;
    std::string title;
    std::string subtitle;
    double duration = 0;
};

struct PartyPlayerState
{
    enum class Load { None, Loading, Loaded, Failed };

    Load load = Load::None;
    /** The server's code when it refused to let the media play, such as `party_no_stream_free`. */
    std::string refusal;
    /** Why the media could not be loaded, as a sentence for the listener; may be empty. */
    std::string error;
    bool paused = true;
    /** The media has played to its end, which is where `position` stands. */
    bool ended = false;
    /** A seek has not reached its position yet. */
    bool settling = false;
    /** The media should play but waits for data. */
    bool buffering = false;
    /** The position being heard, in seconds. */
    double position = 0;
};

/** The players of this device while they play for a party. */
class PartyPlayer
{
public:
    virtual ~PartyPlayer() = default;

    /** Pauses what the listener plays, on whichever device. Runs before the party takes playback. */
    virtual void silence() = 0;
    /** Loads the item paused at `position`; state() leaves `Loading` when it is ready or has failed. */
    virtual void load(const PartyMedia &media, double position) = 0;
    virtual void play() = 0;
    virtual void pause() = 0;
    /** Keeps playing or paused. Media that has ended is loaded again. */
    virtual void seek(double position) = 0;
    virtual void setSpeed(double speed) = 0;
    virtual void setVolume(double volume) = 0;
    /** Ends the party's playback and puts the listener's own back as silence() found it, paused. */
    virtual void release() = 0;
    virtual PartyPlayerState state() const = 0;

    /** Something in state() other than the running position changed. A command may cause it before it returns. */
    Signal<> changed;
};

} // namespace baander::client
