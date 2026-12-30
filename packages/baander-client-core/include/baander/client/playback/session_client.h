#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/live/live_socket.h"
#include "baander/client/platform/log.h"
#include "baander/client/playback/endpoint_client.h"
#include "baander/client/playback/playback_adapter.h"
#include "baander/client/playback/playback_authority.h"
#include "baander/client/playback/recovery_store.h"
#include "baander/client/playback/song_lookup.h"
#include "baander/client/playback/spoken_item.h"
#include "baander/client/playback/video_title.h"

#include <cstdint>
#include <deque>
#include <functional>
#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

struct PlaybackSessionTimings
{
    /** How soon an unanswered request is repeated. */
    milliseconds retry{1'000};
    /** How often the outcome of an accepted request is asked for while no snapshot brings it. */
    milliseconds poll{5'000};
    /** How long a control may stay without an outcome; the server gives a step twenty seconds. */
    milliseconds control{30'000};
    /** The same for a transfer, which may wait two minutes for somebody at the destination. */
    milliseconds transfer{180'000};
    /** Collects the changes of one action on the player into one publication. */
    milliseconds publish{50};
    /** How often the position is stored for the recovery after a crash. */
    milliseconds checkpoint{10'000};
    /** How long stepAside() takes at most: the second of the server's relay, and a few round trips of a slow connection. */
    milliseconds leaving{5'000};
};

/** A device the account can play on. */
struct PlaybackDestination
{
    std::string incarnationId;
    std::string name;
    std::string kind;
    /** This device. */
    bool local = false;
    /** The session's playback is there. */
    bool active = false;
    /** It can play the kind of media that the session holds. */
    bool compatible = false;
    /** The kinds of media that it can play: `song`, `video` and `spoken`. */
    std::vector<std::string> plays = {};

    friend bool operator==(const PlaybackDestination &, const PlaybackDestination &) = default;
};

/**
 * One account's part in its server-held playback session. It makes this installation a destination of
 * the account, tells the session what plays here, sends playback to another destination and takes it
 * back, and releases playback that a crash left behind.
 *
 * The server's clock is what a destination last reported; position() runs on from there between two
 * reports. An acknowledgement proves one step of one command by one registration. A transfer is
 * `uncertain` when the destination was told to start and never answered: it may be playing, so
 * nothing here plays until it has confirmed silence or the listener overrides its hold.
 *
 * While another device holds the session this client takes PlaybackAuthority as `Remote`: the
 * listener's intents become control requests, and the queue of the session is announced through
 * mirrorRequested so that the player shows it.
 *
 * Signals come after the step that caused them is complete, in the order of their causes and before
 * the outermost call here returns. A listener may call this client or destroy it.
 */
class PlaybackSessionClient
{
public:
    /** Everything given by reference has to outlive the client. */
    PlaybackSessionClient(Loop &loop, Log &log, PlaybackAuthority &authority, PlaybackAdapter &player, SongLookup &songs,
                          RecoveryStore &store, PlaybackDevice device, PlaybackSessionTimings timings = {});
    ~PlaybackSessionClient();

    /**
     * Joins the account's session on its API client and live socket; the same ones again change
     * nothing. Both have to outlive their time here, which leave() and detach() end.
     */
    void attach(ApiClient &api, const std::string &account, LiveSocket &socket);
    /** Reports that playback here has ended and leaves the session. `done` follows the report's answer. */
    void leave(std::function<void()> done = {});
    /** Leaves without a report. It uses neither the API client nor the socket, which may be gone. */
    void detach();
    /** The account's live session ended without the socket reporting it. */
    void handleSessionEnded();

    /** The player changed what it plays, or whether it does. */
    void localPlaybackChanged();
    /** Songs came to or left this device's queue, which need not be what plays. */
    void localQueueChanged();
    void localPositionChanged();
    /**
     * The listener has pressed play on a book or an episode, and it plays as soon as the server has said where they were.
     * Until this is taken back, what stands here counts as started again. A move to another device or a start there ends
     * it: the move takes the play along, from the place that is shown.
     */
    void setPlaybackAwaited(bool awaited) { awaitsPlayback_ = awaited; }
    bool awaitsPlayback() const { return awaitsPlayback_; }
    /**
     * For an app that nobody uses now and that closes its connection next. The session hears what stands here, and then
     * that this device goes, so that another one can start at once. The player keeps what it has, and the entry for the
     * recovery stays. Nothing says that the device goes while something plays here or a transfer is open. `done` follows
     * after a few seconds in any case.
     */
    void stepAside(std::function<void()> done);
    /** The app is used again. The device registers anew if it had gone. */
    void comeBack();

    /** Moves playback to a destination. What is loaded here goes on until that one is ready. */
    void transferTo(const std::string &incarnationId);
    /**
     * Starts a title, a Load, on a destination. What plays elsewhere stops once that one is ready, and nothing
     * but the destination ever loads the title. A refusal leaves everything as it is.
     */
    void startOn(const std::string &incarnationId, const PlaybackIntent &title);
    /** Whatever the listener starts within `start` plays on this device, also while another one is playing. */
    void startHere(const std::function<void()> &start);
    /** Moves playback here, from another device or from a session that no device runs. */
    void playHere();
    /** Asks an uncertain destination to stop. */
    void checkDestination();
    /** Ends the hold of a device that is gone, and starts what was just refused because of it. */
    void playHereAnyway();
    void retryRecovery();

    /** This installation's endpoint, the same in every run unless another process has it. */
    const std::string &endpointId() const { return endpoint_.endpointId(); }
    bool isThisDevice(std::string_view incarnationId) const { return !incarnationId.empty() && incarnationId == ownIncarnation(); }
    /** This is a phone or tablet and another device has the session, but is not playing: what the listener chooses plays here. */
    bool playsChoicesHere() const { return transfer().empty() && mayTakeOver(); }
    /** The session knows this device, so it can play elsewhere and be played on. */
    bool isConnected() const { return endpoint_.isRegistered(); }
    /** The devices that are there now, this one first. */
    std::vector<PlaybackDestination> destinations() const;
    /** Another device holds the session's playback, so the player shows and controls that one. */
    bool isRemote() const { return remote_; }
    std::string activeName() const;
    /** `song`, `video`, `spoken` or empty: what the other device plays. */
    std::string remoteKind() const;
    /** What the other device played has ended, though the session still names it. */
    bool isStopped() const { return session()["desiredState"].string() == "stopped"; }
    /** The title of a video on the other device; a song is the current track of the queue. */
    const std::string &videoTitle() const { return video_.name; }
    /** The picture of that video; empty until it is known and without one. */
    const std::string &videoArtworkUrl() const { return video_.artworkUrl; }
    /** The book or the episode on the other device; nothing until it is known. */
    const std::optional<SpokenItem> &spokenItem() const { return spoken_; }
    /** How fast the other device plays it; 1 for anything else. */
    double rate() const;
    bool isPlaying() const;
    double position() const;
    double duration() const;
    /** The other device's volume; nothing while it reports none. */
    std::optional<double> volume() const;
    /** `preparing`, `quiescing`, `starting`, `uncertain`, or empty without an open transfer. */
    std::string transferState() const;
    /** The destination of an uncertain transfer has gone. */
    bool transferTargetGone() const;
    /** The device that held playback is gone and has not confirmed that it stopped. */
    bool isUnconfirmed() const;
    /** The listener may end the hold of a device that is gone. */
    bool isOverridable() const;
    /** The session holds paused playback that no device runs and this one could take. */
    bool isResumable() const;
    /** A request of the listener is on its way, or a transfer is open. */
    bool isBusy() const;
    /** Why the server refuses this kind of device, or why the last request failed, which the next one clears. */
    const std::string &message() const { return endpoint_.kindRefusal().empty() ? message_ : endpoint_.kindRefusal(); }
    /** How many requests have failed so far. The next one can fail for the same reason, and so leave message() as it is. */
    int failures() const { return failures_; }
    std::string recoveryMessage() const;
    /** The recovery of earlier local playback got no answer and can be tried again. */
    bool isRecoveryRetryable() const { return recovery_ == Recovery::Retryable; }
    /** A book or an episode was here before the app ended and has yet to come back, so the queue is not what played last. */
    bool awaitsSpoken() const { return awaitsSpoken_; }

    /** Any of the state above except the position. */
    Signal<> changed;
    Signal<> positionChanged;
    /** A request of the listener failed. */
    Signal<const std::string &> failed;
    /** Show this queue (tracks, index, playing): it is the one another device plays. */
    Signal<const Json::Array &, int, bool> mirrorRequested;
    /** The shown queue is this device's own again: the shown one when true, else the one it had before. */
    Signal<bool> mirrorEnded;
    /** Another device plays now, so what is loaded here has to go. */
    Signal<> releaseRequested;
    /** Play this here; it was refused while another device held playback. */
    Signal<const PlaybackIntent &> playRequested;

private:
    class SessionPlayer;
    using Action = PlaybackIntent::Action;

    enum class Recovery { None, Waiting, Running, Recovered, Refused, Expired, Retryable };
    /** Between stepAside() and comeBack(): the session has yet to hear what stands here, or the report is on its way, or answered. */
    enum class Leaving { No, Telling, Reporting, Gone };

    struct Operation
    {
        enum class Kind { Control, Transfer, Reconcile, Override };

        Kind kind = Kind::Control;
        /** The request states what already happens here, so its commands ask nothing of the player. */
        bool publication = false;
        /** Nobody waits for it: a failure is only logged. */
        bool silent = false;
        /** Builds the request from the current session; an empty one means there is nothing to ask. */
        std::function<Json()> body = {};
        std::function<void(bool ok)> done = {};
        /** Of a control the listener asked for. */
        std::string action = {};
        /** What the listener would have play here, if the device that was asked turns out to be lost. */
        std::optional<PlaybackIntent> wish = {};
    };

    struct Running
    {
        Operation operation;
        Json body;
        MonotonicTime since{};
        int rebuilds = 0;
        bool requesting = false;
    };

    /**
     * Runs a step and then tells the listeners about it. Within the step, and within a listener's own
     * calls, notices only queue up, so no step is interrupted by a listener.
     */
    void act(const std::function<void()> &step);
    void notify(std::function<void()> notice) { notices_.push_back(std::move(notice)); }

    // Session state, read from the last snapshot.
    const Json &session() const { return endpoint_.snapshot(); }
    const Json &transfer() const { return session()["transfer"]; }
    std::string activeIncarnation() const;
    const std::string &ownIncarnation() const { return endpoint_.endpoint().incarnationId; }
    const Json &destination(std::string_view incarnationId) const;
    bool activeIsOurs() const;
    bool activeIsOther() const;
    /** Another device has the session and plays, whatever this one does. */
    bool otherPlays() const;
    /** This is a phone or tablet, and the device that has the session is there and is not playing. */
    bool mayTakeOver() const;
    /**
     * What sounds here goes on from the time when the session named this device, without anybody having started it again.
     * When the session names it no longer, somebody has ended its hold elsewhere.
     */
    bool playsOnBySession() const;
    /** The device that has the session has declared that it can play such media. */
    bool activePlays(const Json &media) const;
    /** Whether the session names the same media, queue and queue position. */
    bool sessionHolds(const PlaybackContent &content) const;

    /** What this device plays of the account's own; the media of a party that leads here is not. */
    PlaybackContent content() const;

    void handleSnapshot();
    void handleRegistered();
    void handleSocketClosed();
    void update();
    void updateSharedQueue();
    void updateOwner();
    void holdAuthority(bool holds);
    void updateClock();
    /** Reads what a video, a book or an episode on the other device is called. */
    void updateTitle();
    /** `force` shows it again although nothing about it changed. */
    void showMirror(bool force);

    // The listener's intents while another device has playback.
    bool take(const PlaybackIntent &intent);
    void control(const PlaybackIntent &intent);
    Json controlBody(const PlaybackIntent &intent) const;
    void sendControl(const Json &body, std::optional<PlaybackIntent> wish = {});
    /** What the intent would have play, which can start here once a lost device is let go. */
    std::optional<PlaybackIntent> wishOf(const PlaybackIntent &intent) const;
    void remember(const PlaybackIntent &wish);
    /** Whether the intent ends what plays, and with it any wish of before. */
    bool isSilencing(const PlaybackIntent &intent) const;
    /** Says which device does not answer, and what the listener can do. */
    std::string unansweredMessage() const;
    /** Ends the request that waits for a device which gives no sign of life, and those behind it. */
    void giveUpUnanswered();
    /** Keeps what a request that a lost device did not answer would have play, until a later one says something else. */
    void settleWish(const Operation &operation, bool isLost);
    /** Drops the message and the wish once no lost device has playback any more. */
    void forgetAnswered();
    void refuse(const PlaybackIntent &intent, const std::string &message);
    void fail(const std::string &message);
    /** Fails unless a request about the destinations can be made now. */
    bool mayMove();

    // What plays here, told to the session.
    void publish();
    /** Tells the next thing that the session has yet to hear. False when nothing is left or on its way. */
    bool publishNext();
    /** Nothing sounds here, and no transfer needs this device. */
    bool mayLeave() const;
    /** Reports that this device goes, unless it must not. */
    void reportLeaving();
    void endLeaving();
    /** Where the session's playback stands here, if this device has it. */
    std::optional<double> positionHere() const;
    /** Makes this device the session's runner for what is loaded here. */
    void publishStart(bool silent, std::function<void()> then = {});
    /** The same beside a device that has the session and is not playing, which lets go of what it holds. */
    void publishTakeover(bool silent, std::function<void()> then = {});
    /** False when the server has just refused it. */
    bool enqueuePublication(const Json &body);
    /** Tells the session that the queue here was cleared, or came back. False when neither happened. */
    bool publishQueue();
    Json queueBody() const;
    /** The same publication waits before it is tried again. */
    void rememberRefusal(Json body);
    bool wasJustRefused(Json body) const;
    Json loadBody(const PlaybackContent &content) const;
    bool isPublication(const PlaybackCommand &command) const;

    void enqueue(Operation operation);
    /** An empty target is this device. */
    void enqueueTransfer(const std::string &incarnationId, bool silent, std::function<void(bool ok)> done = {});
    /** The same for a title that the session does not hold yet. */
    void enqueueStart(const std::string &incarnationId, const PlaybackIntent &title);
    /** What is to begin as soon as the server has said where; nothing while no play waits for that. */
    std::optional<PlaybackIntent> awaitedTitle() const;
    /** The title that the running transfer brings; null without one. */
    const Json &requestedTitle() const;
    void startNext();
    /** Builds the running request from the session as it is now. False when there is nothing to ask. */
    bool build();
    void post();
    void pollRunning();
    void handleAnswer(const ApiAnswer &answer);
    void conclude(const Json &answer);
    /** Builds the request again when the session has moved on, which is what most conflicts mean. */
    void rebuildAfterConflict(const std::string &message);
    void finish(bool ok, const std::string &message = {});
    /** Asks no more for what only tells the session of playback here. */
    void dropPublication();

    /** The live connection stands. A book or an episode that is awaited gets all its attempts again. */
    void recoverOverNewConnection();
    void startRecovery();
    void finishRecovery(Recovery outcome);
    void saveRecord();
    void reset();

    Loop &loop_;
    Log &log_;
    PlaybackAuthority &authority_;
    PlaybackAdapter &player_;
    SongLookup &songs_;
    RecoveryStore &store_;
    PlaybackSessionTimings timings_;
    /** A phone or tablet, which plays what its person chooses unless another device is playing. */
    const bool isCarried_;
    std::unique_ptr<SessionPlayer> sessionPlayer_;
    PlaybackEndpointClient endpoint_;

    ApiClient *api_ = nullptr;
    LiveSocket *socket_ = nullptr;
    std::string account_;

    bool acting_ = false;
    std::deque<std::function<void()>> notices_;
    /** A notice of `changed` is due, after all others. */
    bool changed_ = false;

    std::deque<Operation> operations_;
    std::optional<Running> running_;
    /** The life of the running operation's requests. */
    Scope requests_;
    Timer retryTimer_;
    Timer publishTimer_;
    Leaving leaving_ = Leaving::No;
    std::vector<std::function<void()>> waitForLeaving_;
    Timer leavingTimer_;
    /** Ends with comeBack(). */
    Scope leavingReport_;
    /** The last publication the server refused, without its position. */
    Json refusedPublication_;
    MonotonicTime refusedAt_{};

    bool remote_ = false;
    /** The authority is this client's: another device plays, or a transfer away from here is open. */
    bool holding_ = false;
    /** The listener named this device for what they are starting. */
    bool choosesHere_ = false;
    /** What the player plays is, or was, the session's own playback. */
    bool sessionPlaysHere_ = false;
    /** The player was silent at its last change. */
    bool wasSilent_ = true;
    /** Somebody has started it here again since the session last named this device. */
    bool startedAgain_ = false;
    /** See setPlaybackAwaited(). */
    bool awaitsPlayback_ = false;
    /** The session's queue while it is the one of this device, so that a change here is one of the session's; null otherwise. */
    Json sharedQueue_;
    /** The listeners have been asked to let go of what plays here. */
    bool releasing_ = false;
    bool mirroring_ = false;
    std::vector<std::string> mirroredQueue_;
    int mirroredIndex_ = -1;
    bool mirroredPlaying_ = false;
    std::string message_;
    int failures_ = 0;
    std::optional<PlaybackIntent> remembered_;
    WallTime rememberedAt_{};

    /** The report that the clock runs from. */
    Json clockSource_;
    double clockPosition_ = 0;
    MonotonicTime clockStart_{};
    /** When the other device last reported another place. */
    MonotonicTime clockNewsAt_{};
    /** It says that it plays and stays where it is, as while the server prepares its file. */
    bool clockStands_ = false;
    double clockRate_ = 1;
    Timer clockTimer_;
    std::optional<double> pendingVolume_;

    /** The media whose title was read last; null for a song, whose title comes with the queue. */
    Json titledMedia_;
    VideoTitle video_;
    std::optional<SpokenItem> spoken_;

    double reportedPosition_ = 0;
    double reportedRate_ = 1;
    std::optional<MonotonicTime> reportedAt_;
    double lastPosition_ = 0;

    Recovery recovery_ = Recovery::None;
    Json recoveryRecord_;
    int recoveryAttempts_ = 0;
    bool awaitsSpoken_ = false;
    /** The endpoint may register: no earlier playback waits for its recovery. */
    bool endpointAttached_ = false;
    Timer recoveryTimer_;
    /** Ends with each connection that begins the recovery again. */
    Scope recovering_;
    MonotonicTime savedAt_{};
    std::int64_t savedRevision_ = -1;

    /** The time in one account's session. */
    Scope attachment_;
    Scope scope_;
};

} // namespace baander::client
