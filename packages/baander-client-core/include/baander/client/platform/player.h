#pragma once

#include "baander/client/media/sound_stage.h"
#include "baander/client/platform/http.h"

#include <cstdint>
#include <expected>
#include <functional>
#include <memory>
#include <string>
#include <vector>

namespace baander::client {

/** Numbers what a player plays. The core counts up and uses no number twice; 0 is no item. */
using ItemId = std::uint64_t;
/** Numbers media that the core requests for the player. 0 is no buffer. */
using BufferId = std::uint64_t;

struct PlayerItem
{
    ItemId id = 0;
    /** The address of the media, empty for an item with a buffer. It may be signed, so it goes into no log. */
    std::string url;
    BufferId buffer = 0;
    /** Where it begins, in seconds. A buffer has no position before the whole of it has arrived. */
    double start = 0;
    /** Its loudness from 0 to 1 below the player's volume. */
    double level = 1;
    /** The processing of its sound, in order. Empty for none, also in a player that can do none. */
    std::vector<SoundStage> sound;
};

enum class PlayerEnd {
    /** The media ended, wherever its duration says that it does. */
    Finished,
    Failed,
    /** No sound output could be opened, so another version of the media would not sound either. */
    NoOutput,
};

struct AudioOutput
{
    /** The player's name for it, which is the `outputKey` of an assignment; empty for the system default. */
    std::string name;
    std::string label;

    friend bool operator==(const AudioOutput &, const AudioOutput &) = default;
};

/** What a player does beyond the commands that every player has. */
struct PlayerAbilities
{
    /** append() and dropFollowing(). Without them the next item is opened after the end of the one before it. */
    bool followingItems = false;
    /** The first sample of a following item comes right after the last one before it. */
    bool gapless = false;
    /** openBeside(). */
    bool secondItem = false;
    /** `PlayerItem::sound` and setSound(). */
    bool processing = false;
    /** setExclusive(). */
    bool exclusiveOutput = false;
    /** setAudioDelay(). */
    bool audioDelay = false;
    /** followOutputs() and setOutput(). */
    bool outputs = false;
    /** The app can measure the sound while the player processes it, for a screen that draws it. */
    bool analysis = false;
};

/** What a player reports. An event names its item, because it can arrive when another one plays. */
struct PlayerHandlers
{
    /** The item is open and plays, or stands at its start when paused. A following item has become the current one. */
    std::function<void(ItemId)> started;
    /** The item goes on, or stands at its new position when paused, after it was opened or moved. */
    std::function<void(ItemId)> settled;
    /** Nothing more comes of the item. Neither close() nor an item in its place makes this event. */
    std::function<void(ItemId, PlayerEnd)> ended;
    /** Some times a second while it plays; seconds. */
    std::function<void(ItemId, double)> position;
    /** The media's own duration in seconds. It can change while the media arrives. */
    std::function<void(ItemId, double)> duration;
    std::function<void(ItemId, int)> sampleRate;
    /** The system or a key of the device paused the item or let it go on. The core's own command makes no event. */
    std::function<void(ItemId, bool paused)> pauseChanged;
    /** The item waits for data, or no longer does. */
    std::function<void(ItemId, bool waiting)> waitingChanged;
    /** isExact() may have another answer. */
    std::function<void()> exactnessChanged;
    /** All outputs there are now, after followOutputs(). */
    std::function<void(std::vector<AudioOutput>)> outputsChanged;
    /** An item needs the bytes of this buffer, once for each buffer. */
    std::function<void(BufferId)> bufferWanted;
    std::function<void(BufferId)> bufferGrew;
    /** The buffer cannot keep its bytes, for example on a full disk. */
    std::function<void(BufferId)> bufferFailed;
};

/**
 * The app's player. It plays the items the core names; which item, when and how loud is the core's
 * decision. One item is the current one, the others follow it or play beside it.
 *
 * Handlers run on the loop's thread and never inside a command. A command for an item that is neither
 * open nor waiting does nothing. The core calls what belongs to an ability only where the player has it.
 */
class Player
{
public:
    virtual ~Player() = default;

    virtual void setHandlers(PlayerHandlers handlers) = 0;
    /** They stay the same for the life of the player. */
    virtual PlayerAbilities abilities() const = 0;

    /**
     * Makes this the current item, in place of every other one. The failure is why this player cannot
     * play at all, for a person to read; empty when it has no words for it.
     */
    virtual std::expected<void, std::string> open(const PlayerItem &item, bool paused) = 0;
    /**
     * Puts the item behind all others. Until setSound() the player may give it the processing of the
     * item before it.
     */
    virtual bool append(const PlayerItem &item) = 0;
    /** Removes the items that have not become the current one. An event of one that just did is on its way. */
    virtual void dropFollowing() = 0;
    /** Plays the item at once while the current one goes on. It becomes the current one when that is closed. */
    virtual bool openBeside(const PlayerItem &item) = 0;
    /** Ends the current item with those that follow it, or the one beside it. */
    virtual void close(ItemId id) = 0;

    virtual void setPaused(ItemId id, bool paused) = 0;
    virtual void seek(ItemId id, double seconds) = 0;
    /** The position now, more recent than the last event; seconds. */
    virtual double position(ItemId id) const = 0;
    virtual void setLevel(ItemId id, double level) = 0;
    virtual void setSound(ItemId id, const std::vector<SoundStage> &sound) = 0;
    /** Plays the sound this much later than the picture; negative for earlier. */
    virtual void setAudioDelay(ItemId id, double seconds) = 0;
    /** The samples of the item reach the output as they were decoded. False while that is unknown. */
    virtual bool isExact(ItemId id) const = 0;

    /** These hold for every item, also for later ones. They start at 1, false and 1. */
    virtual void setVolume(double volume) = 0;
    virtual void setMuted(bool muted) = 0;
    /** The pitch stays. */
    virtual void setSpeed(double speed) = 0;
    /** Takes the output for this app alone, so that the system changes no sample. It is shared at first. */
    virtual void setExclusive(bool exclusive) = 0;
    /** An empty name is the system's own choice, as at first. */
    virtual void setOutput(const std::string &name) = 0;
    /** Reports the outputs soon, and again whenever they change. */
    virtual void followOutputs() = 0;

    /** Takes the bytes of a buffer from now on, in place of what it has. */
    virtual std::shared_ptr<HttpSink> fillBuffer(BufferId id) = 0;
    /** No more bytes come: the buffer is whole, or its items fail where it ends. */
    virtual void endBuffer(BufferId id, bool whole) = 0;
    /** Frees the buffer. An item that still reads it fails. */
    virtual void dropBuffer(BufferId id) = 0;
};

} // namespace baander::client
