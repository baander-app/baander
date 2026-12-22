#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/signal.h"
#include "baander/client/media/queue_navigation.h"

#include <memory>
#include <string>
#include <vector>

namespace baander::client {

/** A queue of music tracks, the place in it and the order it plays in. */
struct QueueState
{
    /** Objects with a `publicId`. Whatever else one holds stays as it came. */
    Json::Array tracks;
    int currentIndex = 0;
    bool playing = false;
    /** The playlist, album or other place the tracks are from. */
    std::string sourceId;
    std::string sourceTitle;
    /** Indices of `tracks` in the order they play; empty for the order they stand in. */
    std::vector<int> shuffleOrder;
    RepeatMode repeat = RepeatMode::Off;

    friend bool operator==(const QueueState &, const QueueState &) = default;
};

/** The parts of a queue that a change touched. */
struct QueueChange
{
    /** The tracks and their source. */
    bool tracks = false;
    /** Which track is the current one. */
    bool current = false;
    bool playing = false;
    /** The shuffle order or the repeat mode. New tracks end a shuffle order without this. */
    bool order = false;

    friend bool operator==(const QueueChange &, const QueueChange &) = default;
};

/**
 * The queue of music tracks that this device plays or is about to play. The music player takes the
 * queue from here and reports the current track and whether it plays back.
 */
class PlaybackQueue
{
public:
    const QueueState &state() const { return state_; }
    /** Null when the queue is empty. */
    const Json &currentTrack() const;

    /** Plays these tracks instead, from the one at `index`. False without tracks. */
    bool start(std::string sourceId, std::string sourceTitle, Json::Array tracks, int index = 0);
    /** Puts back what start() replaced. Only a listener that start() calls can still do that. */
    void undoStart();
    /** Puts a stored queue back without playing it. */
    void restore(std::string sourceId, std::string sourceTitle, Json::Array tracks, int index);
    /**
     * Replaces the tracks and the current one, and leaves the source and whether they play. False when
     * `index` is none of the tracks; an empty queue has the index 0.
     */
    bool replace(Json::Array tracks, int index);
    void setOrder(std::vector<int> shuffleOrder, RepeatMode repeat);
    void playAt(int index);
    void next();
    void previous();
    void togglePlaying();
    void clear();

    Signal<const QueueChange &> changed;
    /** start() was called and the queue holds its tracks. */
    Signal<> started;
    /** Nobody undid the start, so the app can show what plays. */
    Signal<> startKept;

private:
    QueueChange put(std::string sourceId, std::string sourceTitle, Json::Array tracks, int index, bool playing);
    void moveTo(int index);

    QueueState state_;
    /** The queue before the start that is being announced. */
    std::shared_ptr<QueueState> replaced_;
};

} // namespace baander::client
