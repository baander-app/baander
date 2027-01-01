#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/playback/device_players.h"
#include "baander/client/playback/episode_file.h"
#include "baander/client/playback/playback_coordinator.h"
#include "baander/client/playback/spoken_item.h"

#include <array>
#include <expected>
#include <functional>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** When play stops by itself. */
struct SleepTimer
{
    /** What was chosen, one of kSleepMinutes; nothing for the end of the chapter. */
    std::optional<int> minutes;
    /** Begun minutes until then. */
    int minutesLeft = 0;

    friend bool operator==(const SleepTimer &, const SleepTimer &) = default;
};

/** An episode that plays as soon as the server has its file. */
struct AwaitedEpisode
{
    std::string publicId;
    std::string title;
    std::string show;
    std::string coverUrl;
    /** How much of the file the server has; nothing while its size is not known. */
    std::optional<int> percent;
    /** Why the file did not come, as a sentence. Empty while the server is at it. */
    std::string failure;

    bool hasFailed() const { return !failure.empty(); }
    /** `Getting the episode…`, or why it did not come. */
    std::string message() const;
    /** The same with the percentage where that is known. */
    std::string text() const;
};

/**
 * What a listener does with a book or an episode, on this device or on the one that has the account's playback.
 *
 * Play goes on where the member heard last, in this app or another one, and a little before that after a pause. A
 * speed belongs to the book or to the show of the episode, and one without a speed of its own has the member's default.
 *
 * An episode whose file the server has yet to get takes the place of what plays at once, and this waits for the file.
 * The wait is part of the start: whatever ends a start ends it too, and so does something that begins to play on another
 * device. One that has failed stays until then, for another try.
 */
class SpokenControls
{
public:
    static constexpr std::array kSleepMinutes{15, 30, 45, 60};

    using Done = SpokenPlayer::Done;

    /** All of them outlive it. */
    SpokenControls(Loop &loop, const DevicePlayers &players, const PlaybackCoordinator::Parts &parts, const PlaybackCoordinator &coordinator);

    /** The one that is open on the device that plays; null without one, until it is known, and behind an awaited episode. */
    const SpokenItem *item() const;
    double position() const;
    /** The one that was asked for last, until the other device reports it. */
    double rate() const;
    /** Also while it loads and while isResuming(). */
    bool isPlaying() const;
    /** Play was asked for, and begins once the server has said where the member was. */
    bool isResuming() const { return resumes_; }
    const std::optional<SleepTimer> &sleepTimer() const { return sleep_; }
    /** There is a queue to come back to. */
    bool canReturnToMusic() const { return !players_.queue.state().tracks.empty(); }

    /**
     * Plays an item from this time, or from where the member stopped. One that is open goes on, on the device where it
     * is, unless this is a phone or tablet and that device is only paused: then it plays here. When the listener does
     * something else before it has opened, this fails as `overtaken`. `done` also hears of a start that waits for the file
     * of an episode. The same start once more goes on with the one that waits.
     */
    void start(const std::string &publicId, std::optional<double> seconds, Done done);
    /** Plays it on this device of the account, whichever one plays now. */
    void startOn(const std::string &incarnationId, const std::string &publicId, std::optional<double> seconds, Done done);
    /** A start waits for the server. Play and a pause are about its item then, and end no start. */
    bool isStarting() const { return waiting_.has_value(); }
    /** It opens paused. */
    bool isStartPaused() const { return waiting_ && waiting_->paused; }
    void playStart();
    /** The present playback is silent at once. */
    void pauseStart();
    /** Pauses what plays now, whether it is spoken, music or a video. */
    void pausePresent();

    /** The episode whose file the server gets, or could not get. */
    const std::optional<AwaitedEpisode> &getting() const { return getting_; }
    /** Asks for the file again. False unless the episode is there and has failed. */
    bool tryAgain();
    void stopGetting();

    void play();
    void pause();
    void togglePause();
    /**
     * Goes there at once, also while isResuming(). skip() counts from where play begins then, and the chapters beside the
     * present one from where the listener stopped.
     */
    void seek(double seconds);
    /** By so many seconds, negative for back. */
    void skip(double seconds);
    void skipBack() { skip(-kSkipBackSeconds); }
    void skipForward() { skip(kSkipForwardSeconds); }
    void previousChapter();
    void nextChapter();
    /** Plays a chapter, also when the item stands paused. */
    void playChapter(int index);
    /** Also remembers the speed for this book, or for the show of this episode. */
    void setRate(double rate);
    /** An episode of this show that is open plays at the speed that the member has just chosen for the show. */
    void followShow(const std::string &showId);
    void sleepAfter(int minutes);
    void sleepAtChapterEnd();
    void stayAwake();
    /** Closes the item for the music queue, which stands paused where the item took its place. Nothing without an item. */
    void returnToMusic();

    /** The item, the rate, the sleep timer or the awaited episode. */
    Signal<> changed;

private:
    /** What the server keeps of a member's listening to an item. */
    struct Heard
    {
        std::string title;
        std::string coverUrl;
        /** Of an episode; empty for a book. */
        std::string showId;
        std::string showTitle;
        /** Nothing for the beginning. */
        std::optional<double> seconds;
        std::optional<WallTime> at;
        std::optional<double> speed;
    };

    struct WaitingStart
    {
        std::string publicId;
        /** Nothing for where the member stopped. */
        std::optional<double> seconds;
        /** The device of the account that is to play it; empty for the one that plays. */
        std::string device;
        Done done;
        bool paused = false;
        /** The server has said that the file is here, so a refusal for its sake is a failure. */
        bool hasFile = false;
    };

    /**
     * Where a listener goes from this place in the item; nothing when there is no such place. `wayBack` is how far play has
     * gone back from where they stopped, which can lead out of the chapter that they know themselves in.
     */
    using Move = std::function<std::optional<double>(const SpokenItem &item, double seconds, double wayBack)>;

    bool isRemote() const;
    /** It plays or loads, and play does not only wait. */
    bool isUnderWay() const;
    bool isHeard() const;
    /** Play waits no longer. False when it did not. */
    bool endResuming();
    /** Lets go of a start that waits for its answers, because the listener has done something else. */
    void dropStart();
    void endStart(const std::expected<void, Failure> &outcome);
    /** Ends the start, or the awaited episode shows why it did not come. */
    void failStart(const Failure &failure);
    void prepareStart(WaitingStart start);
    // The steps of a start: the item, where the member is in it, and at which speed it plays.
    void readStart();
    void placeStart(const Heard &heard);
    void openStart(PlaybackIntent intent);
    /** Reads what the player shows of the episode, and has the server get its file. */
    void awaitFile();
    void getFile(AwaitedEpisode episode);
    void showGetting(AwaitedEpisode episode);
    /** What plays, and is in the way of the awaited episode. That of a party goes on. */
    void silencePresent();
    /** The server has let go of the file of the open episode, so that only another start can play it. */
    bool hasLostFile() const;
    /** Fails after `patience` without an answer; 0 for that of every request. */
    void readHeard(const SpokenItem &item, milliseconds patience, std::function<void(const std::expected<Heard, Failure> &)> done);
    void readHeard(const std::string &publicId, std::string path, milliseconds patience, std::function<void(const std::expected<Heard, Failure> &)> done);
    void readDefaultSpeed(std::function<void(double)> done);
    /** Where play goes on after what the server knows. */
    double resumeTime(const Heard &heard) const;
    void changeRate(double rate);
    /** Sends it also later, when there is no connection. */
    void saveSpeed(std::string path, double speed);
    /** Whether somebody else has playback and took the intent. */
    bool offered(PlaybackIntent::Action action, double value = 0) const;
    void load(const PlaybackIntent &start, const Done &done);
    void loadOn(const std::string &device, const PlaybackIntent &start, const Done &done);
    void go(Move move);
    /** Goes on playing at this time, which is where it stands or another one. */
    void playFrom(double seconds);
    /** Plays at a place that the listener has chosen in the open item. */
    void playAt(double seconds);
    void follow();
    void followPosition();
    void awaitChapterEnd(double before);
    void tickSleep();
    void fallAsleep();

    Loop &loop_;
    const DevicePlayers players_;
    const PlaybackCoordinator::Parts parts_;
    const PlaybackCoordinator &coordinator_;

    /** The item that all below is about. */
    std::string shown_;
    /** When and where it was last heard, moved or sent to a place, by this device's clock; no time while nobody here knows. */
    std::optional<WallTime> heardAt_;
    /** The item that was started at a chosen time and has yet to open. */
    std::string placed_;
    double heardTo_ = 0;
    std::optional<double> requestedRate_;
    std::optional<SleepTimer> sleep_;
    MonotonicTime sleepsAt_{};
    /** Runs until another number of minutes is left. */
    Timer sleepTimer_;
    Timer chapterEnd_;
    /** The show of the episode that the server was last asked about. */
    struct
    {
        std::string episodeId;
        std::string showId;
    } show_;
    /** The start that waits for its answers. */
    std::optional<WaitingStart> waiting_;
    /** The present playback is paused for the start, which is no other wish of the listener. */
    bool keepsStart_ = false;
    EpisodeFile file_;
    std::optional<AwaitedEpisode> getting_;
    /** No other device has played since the episode is awaited, or the one that did is silent. */
    bool isQuietElsewhere_ = false;
    /** Ends with each start. */
    Scope starting_;
    bool resumes_ = false;
    /** What was pressed since then, in order. */
    std::vector<Move> moves_;
    /** Ends with endResuming(). */
    Scope resuming_;
    /** Ends with each other speed. */
    Scope rating_;
    Scope scope_;
};

} // namespace baander::client
