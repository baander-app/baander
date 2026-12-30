#pragma once

#include "baander/client/media/playback_information.h"
#include "baander/client/media/sound_stage.h"
#include "baander/client/media/subtitle_file.h"
#include "baander/client/platform/http.h"

#include <cstdint>
#include <expected>
#include <functional>
#include <memory>
#include <optional>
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
    std::vector<SoundStage> sound{};
    /** The pictures of a video in a second, for a screen that can show each one equally long; 0 when unknown. */
    double frameRate = 0;
    /** It starts again at its end, and only a failure ends it. */
    bool loops = false;
    /** It shows its last picture after its end, and seek() and setPaused() go on with it. */
    bool staysAtEnd = false;
    /** It is a video, and neither music nor radio. */
    bool isVideo = false;
};

enum class TrackKind { Video, Audio, Subtitle };

/** A stream to play, with what tells it from the others of its kind in the file. */
struct TrackChoice
{
    TrackKind kind = TrackKind::Video;
    /** The FFmpeg stream index in the file; nothing for no subtitles. */
    std::optional<int> stream{};
    /**
     * How many streams of its kind come before it in the file, and how many there are. The count is 0 when
     * nothing but the index is known, as of a stream of pictures.
     */
    int place = 0;
    int count = 0;
    /** In FFmpeg's names. */
    std::string codec{};
    /** `eng`, `en` or `und`, as the server lists it. */
    std::string language{};
    /** Of a sound; 0 when unknown. */
    int channels = 0;

    friend bool operator==(const TrackChoice &, const TrackChoice &) = default;
};

/** What a player found in the file of an item. */
struct ItemContents
{
    /** Their keys are their stream indexes, since no server has named them. */
    std::vector<AudioTrack> audioTracks;
    std::vector<SubtitleTrack> subtitleTracks;
    std::vector<Chapter> chapters;
    /** The stream index of the audio track that plays. */
    std::optional<int> playingAudio;

    friend bool operator==(const ItemContents &, const ItemContents &) = default;
};

enum class PlayerEnd {
    /** The media ended, wherever its duration says that it does. */
    Finished,
    Failed,
    /** No sound output could be opened, so another version of the media would not sound either. */
    NoOutput,
    /** The file names no places, so the player cannot begin or go on in the middle of it. From its beginning it plays. */
    NoPlaces,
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
    /** selectTrack() for picture and sound. Without it the server makes a stream with the chosen ones. */
    bool trackSelection = false;
    /**
     * selectTrack() for subtitles, showSubtitleFile(), hideSubtitleFile() and setSubtitleDelay(). Without
     * them the server draws the subtitle into the picture.
     */
    bool subtitles = false;
    /**
     * With `subtitles`: it also draws `ass` with its styles and fonts, and reads the texts in a video's file.
     * Without it a text of the server's video comes as a `vtt` file, and the server draws a styled one.
     */
    bool styledSubtitles = false;
};

/** What a player reports. An event names its item, because it can arrive when another one plays. */
struct PlayerHandlers
{
    /** The item is open and plays, or stands at its start when paused. A following item has become the current one. */
    std::function<void(ItemId)> started;
    /** The item goes on, or stands at its new position when paused, after it was opened or moved. */
    std::function<void(ItemId)> settled;
    /**
     * Nothing more comes of the item, unless it stays at its end and is moved. Neither close() nor an
     * item in its place makes this event.
     */
    std::function<void(ItemId, PlayerEnd)> ended;
    /** Some times a second while it plays; seconds. */
    std::function<void(ItemId, double)> position;
    /** The media's own duration in seconds. It can change while the media arrives. */
    std::function<void(ItemId, double)> duration;
    std::function<void(ItemId, int)> sampleRate;
    /** The item is in memory up to here; seconds, 0 when that is unknown. */
    std::function<void(ItemId, double)> buffered{};
    /** The tracks and chapters of the file, again whenever they change. */
    std::function<void(ItemId, const ItemContents &)> contentsChanged{};
    /** The pictures in a second, as they were found in the file. */
    std::function<void(ItemId, double)> frameRate{};
    /** Whether the screen shows the picture in high dynamic range. */
    std::function<void(ItemId, bool)> hdrChanged{};
    /** Whether the sound output decodes the sound itself. */
    std::function<void(ItemId, bool)> passthroughChanged{};
    /** Whether a video plays without its sound, because no sound output could be opened. */
    std::function<void(ItemId, bool)> silentChanged{};
    /** The system or a key of the device paused the item or let it go on. The core's own command makes no event. */
    std::function<void(ItemId, bool paused)> pauseChanged;
    /** The item waits for data, or no longer does. */
    std::function<void(ItemId, bool waiting)> waitingChanged;
    /**
     * Bytes of the item arrive. A player that can tell says so, at most once a second, while the item opens or waits.
     * Without it an item that brings no sound for ten seconds counts as interrupted, and is opened again.
     */
    std::function<void(ItemId)> loading{};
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
 * open nor waiting does nothing. The core calls what belongs to an ability only where the player has it,
 * so a player leaves out the functions of the others.
 *
 * The core knows nothing of where a picture is shown.
 */
class Player
{
public:
    virtual ~Player() = default;

    virtual void setHandlers(PlayerHandlers handlers) = 0;
    /** They stay the same for the life of the player. */
    virtual PlayerAbilities abilities() const = 0;

    /**
     * Gets ready for a video whose media is not known yet. The failure is why this player cannot play
     * at all, so that the server is not asked for anything.
     */
    virtual std::expected<void, std::string> prepare() { return {}; }
    /**
     * Makes this the current item, in place of every other one. The failure is why this player cannot
     * play at all, for a person to read; empty when it has no words for it.
     */
    virtual std::expected<void, std::string> open(const PlayerItem &item, bool paused) = 0;
    /**
     * Puts the item behind all others. Until setSound() the player may give it the processing of the
     * item before it.
     */
    virtual bool append(const PlayerItem &) { return false; }
    /** Removes the items that have not become the current one. An event of one that just did is on its way. */
    virtual void dropFollowing() {}
    /** Plays the item at once while the current one goes on. It becomes the current one when that is closed. */
    virtual bool openBeside(const PlayerItem &) { return false; }
    /** Ends the current item with those that follow it, or the one beside it. */
    virtual void close(ItemId id) = 0;

    virtual void setPaused(ItemId id, bool paused) = 0;
    /** Comes only after `started` of the item. */
    virtual void seek(ItemId id, double seconds) = 0;
    /** The position now, more recent than the last event; seconds. */
    virtual double position(ItemId id) const = 0;
    virtual void setLevel(ItemId id, double level) = 0;
    virtual void setSound(ItemId, const std::vector<SoundStage> &) {}
    /** Plays the sound this much later than the picture; negative for earlier. */
    virtual void setAudioDelay(ItemId, double /*seconds*/) {}
    /** The samples of the item reach the output as they were decoded. False while that is unknown. */
    virtual bool isExact(ItemId) const { return false; }

    /**
     * Plays this stream of the file. A player that does not know FFmpeg's indexes goes by the rest of the
     * choice. False when the file has no such stream, when more than one could be meant, or when the player
     * has not read its streams yet. Once `contentsChanged` has named tracks, a sound or a subtitle of pictures
     * that gets false comes from the server instead, in a stream that it makes.
     */
    virtual bool selectTrack(ItemId, const TrackChoice &) { return false; }
    /** Shows this subtitle in place of any other. */
    virtual bool showSubtitleFile(ItemId, const SubtitleFile &) { return false; }
    /** Takes the file of showSubtitleFile() away, if there is one. */
    virtual void hideSubtitleFile(ItemId) {}
    /**
     * Shows every subtitle of the item this much later; negative for earlier. For a stream that begins inside the
     * video this is that far negative, because a subtitle file counts from the beginning of the video.
     */
    virtual void setSubtitleDelay(ItemId, double /*seconds*/) {}

    /** These hold for every item, also for later ones. They start at 1, false and 1. */
    virtual void setVolume(double volume) = 0;
    virtual void setMuted(bool muted) = 0;
    /** The pitch stays. */
    virtual void setSpeed(double speed) = 0;
    /** Takes the output for this app alone, so that the system changes no sample. It is shared at first. */
    virtual void setExclusive(bool) {}
    /** An empty name is the system's own choice, as at first. */
    virtual void setOutput(const std::string &) {}
    /** Reports the outputs soon, and again whenever they change. */
    virtual void followOutputs() {}

    /** Takes the bytes of a buffer from now on, in place of what it has. */
    virtual std::shared_ptr<HttpSink> fillBuffer(BufferId id) = 0;
    /** No more bytes come: the buffer is whole, or its items fail where it ends. */
    virtual void endBuffer(BufferId id, bool whole) = 0;
    /** Frees the buffer. An item that still reads it fails. */
    virtual void dropBuffer(BufferId id) = 0;
};

} // namespace baander::client
