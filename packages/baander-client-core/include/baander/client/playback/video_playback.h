#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/media/delivery.h"
#include "baander/client/media/stream_recovery.h"
#include "baander/client/media/subtitle_assets.h"
#include "baander/client/media/viewing_progress.h"
#include "baander/client/platform/player.h"
#include "baander/client/playback/encoded_session.h"
#include "baander/client/playback/playback_authority.h"

#include <expected>
#include <functional>
#include <optional>
#include <set>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** The subtitle to show with a video. */
struct VideoSubtitle
{
    /** The server's name for it, empty for none. */
    std::string key;
    /** Refuses any other revision of a subtitle file. Empty takes the present one. */
    std::string revision;
    /** The FFmpeg stream index in the video's file; negative for none, nothing to leave it to the file. */
    std::optional<int> stream;
    std::string title;
    std::string language;
    std::vector<std::string> fontKeys;
    /** In FFmpeg's names. */
    std::string codec{};
    /** False for one that consists of pictures, which no file beside the stream can hold. */
    bool isText = true;

    friend bool operator==(const VideoSubtitle &, const VideoSubtitle &) = default;
};

/**
 * The audio and the subtitle a disc's menu chose for the title it started. The numbers are the disc's
 * logical streams and no FFmpeg stream indexes. Without a subtitle stream the disc shows none.
 */
struct DiscTracks
{
    std::optional<int> audioStream;
    std::string audioLanguage;
    std::optional<int> subtitleStream;
    std::string subtitleLanguage;

    friend bool operator==(const DiscTracks &, const DiscTracks &) = default;
};

struct VideoRequest
{
    std::string videoId;
    std::string title;
    /** `movie`, `episode` or `extra` */
    std::string titleKind;
    std::string titleId;
    std::string sourceGeneration;
    /** The same one for each try to play this. An empty one is made. */
    std::string requestId;
    /** A title of a disc that its menu started, which plays in source quality. */
    bool discTitle = false;
    std::optional<DiscTracks> discTracks;
    double startPosition = 0;
    bool startPaused = false;
    /** 0 when unknown. */
    double frameRate = 0;
    /** Nothing for the quality that the server chooses. */
    std::optional<std::string> qualityTier;
    std::optional<int> audioStreamIndex;
    VideoSubtitle subtitle;
    /** Positive is later. */
    int audioOffsetMs = 0;
    int subtitleOffsetMs = 0;
    /** False for a subtitle in the picture, also where this player could show it itself. */
    bool subtitleRendererSupported = true;
    /** The party that watches it, empty for playback of one's own. */
    std::string party;
    /** A downloaded file, which plays without the server; `downloadId` names it in the reports. */
    std::string localFile;
    std::string downloadId;

    friend bool operator==(const VideoRequest &, const VideoRequest &) = default;
};

/** The video of a title. Without a kind the title is a movie, without an id it is the video, and without a name its id. */
VideoRequest videoOf(std::string videoId, std::string titleKind, std::string titleId, std::string title, double start = 0);

enum class VideoState { Idle, Negotiating, Loading, Playing, Paused, Ended, Error };

/** `idle`, `negotiating`, `loading`, `playing`, `paused`, `ended` or `error`. */
std::string_view videoStateName(VideoState state);

/** What holds the picture. */
struct VideoWait
{
    enum class Cause { Start, Skip, Change, Stall };
    /** What the viewer changed that needs another stream. */
    enum class Changed { Nothing, Quality, Audio, Subtitles };

    Cause cause = Cause::Start;
    Changed changed = Changed::Nothing;
    /** What the server still does, in its words. */
    std::string stage;
    /** Where a start or a skip goes. */
    std::optional<double> target;
    WallTime since{};

    friend bool operator==(const VideoWait &, const VideoWait &) = default;
};

/** `start`, `skip`, `change` or `stall`. */
std::string_view waitCauseName(VideoWait::Cause cause);
/** `quality`, `audio` or `subtitles`, empty for nothing. */
std::string_view waitChangeName(VideoWait::Changed changed);

/** Where a downloaded file was observed. */
struct FileProgress
{
    std::string downloadId;
    double position = 0;
    /** It has played to its end. */
    bool ended = false;

    friend bool operator==(const FileProgress &, const FileProgress &) = default;
};

/** What one action or event changed about the video. */
struct VideoChange
{
    /** The state, its error and what plays. */
    bool state = false;
    bool position = false;
    bool duration = false;
    bool paused = false;
    bool buffered = false;
    bool waiting = false;
    bool volume = false;
    /** The offset of the sound or of the subtitles. */
    bool timing = false;
    bool quality = false;
    /** How the server delivers it, or its subtitle. */
    bool delivery = false;
    /** The tracks and the chapters of the file. */
    bool contents = false;
    /** The frame rate, high dynamic range, passthrough or whether there is a sound output. */
    bool output = false;
    bool finished = false;
    bool failed = false;
    /** The quality that the server does not have for this video, so that it chooses one itself. */
    std::string refusedQuality;
    /** isPreparingSubtitle(). */
    bool subtitlePreparation = false;
    /** Why the chosen subtitle is not shown. The video plays on. */
    std::string subtitleFailure;
    std::optional<FileProgress> fileProgress;
    /** The number of a presentation that has ended or failed. */
    std::optional<int> endedPresentation;
    std::optional<int> failedPresentation;
    /** isReleasing() has become false. */
    bool released = false;

    friend bool operator==(const VideoChange &, const VideoChange &) = default;
};

/**
 * Plays one video on this device's player: a member's, a party's, a downloaded file or a disc menu's
 * own. It asks the server how the video is delivered, opens it where the viewer left it, chooses the
 * streams, gets a new address before the old one has expired, a new encoded session after one has
 * ended, and reports how far the member watched.
 *
 * In an app that wants it, a video waits while the server has gone and goes on by itself where it was. A pause
 * ends that wait until resume(). A party's video fails instead, because the party opens it again.
 *
 * It asks a PlaybackAuthority before it plays, pauses or seeks for the viewer. Disc menus, the titles
 * they start and downloaded files play only on this device and ask nobody.
 */
class VideoPlayback
{
public:
    /**
     * The player keeps what it plays when this goes; its owner ends it. `patience` is how long a video waits for
     * a server that has gone; without it playback fails at once.
     */
    VideoPlayback(Loop &loop, Player &player, ViewingProgress &progress, DestinationCapabilities capabilities,
                  std::optional<milliseconds> patience = {});
    ~VideoPlayback();

    /**
     * The member's client, which stays alive until it is replaced, or none. What plays goes on through the
     * next one, so stop() comes before the client of another member.
     */
    void setApiClient(ApiClient *api);
    /** Whom playback answers to; without one, to its viewer. */
    void setAuthority(PlaybackAuthority *authority);
    /** What the player plays with another screen or sound output. The next request for a delivery names them. */
    void setCapabilities(DestinationCapabilities capabilities) { capabilities_ = std::move(capabilities); }
    /** What the server knows of the tracks in the file, for a player that finds a chosen one by it. It holds until the next call. */
    void setFileTracks(std::vector<AudioTrack> audio, std::vector<SubtitleTrack> subtitles);

    void play(VideoRequest request);
    /**
     * Ends what plays and begins the wait of a title that the caller still looks up. Until play()
     * continues it, a seek and a pause change position() and isPaused(), which play() is to start with.
     */
    void awaitStart(VideoRequest title);
    /**
     * Has the title that awaitStart() began wait until the server is back, and calls `ask` whenever it can be asked
     * again. False when the title does not wait for a server.
     */
    bool awaitServer(std::function<void()> ask);
    /**
     * Plays a disc menu's own film, without delivery and reports. The number names it when it ends. A
     * loop ends only with stop().
     */
    void playPresentation(const std::string &source, bool loops, int number);
    void pause();
    /** Goes on, or starts again after the end. */
    void resume();
    void togglePause();
    void seek(double seconds);
    void seekRelative(double seconds);
    void stop();
    /** The server has yet to hear that a stream it encoded has ended. A program that quits waits a moment for it. */
    bool isReleasing() const { return encoded_.isReleasing(); }
    /** Reports how far the title was watched since the last report, while it plays on, because the account is about to leave. */
    void reportPlace();
    /** Asks for the same video again after a failure. */
    void retry();
    /** Gets a new address when the present one has expired. For the moment after a sleep, in which no timer ran. */
    void checkExpiry();
    /** The device has another connection, so that a video that waits for data or for the server asks again at once. */
    void networkChanged();

    /**
     * Continues in this quality from here; empty or `auto` leaves it to the server. False when the
     * quality cannot be changed now.
     */
    bool selectQuality(const std::string &tier);
    /**
     * Plays the stream with this FFmpeg index. False when what is open has no such stream and the server
     * makes none with it either.
     */
    bool selectAudio(int stream);
    bool selectSubtitle(VideoSubtitle subtitle);
    /** Moves the subtitles against the picture, within ten seconds; positive is later. */
    void setSubtitleOffset(int milliseconds);
    void setAudioOffset(int milliseconds);
    /** From 0 to 1. */
    void setVolume(double volume);
    /** The pitch stays. The next video starts at 1 again. */
    void setSpeed(double speed);

    VideoState state() const { return state_; }
    const std::string &errorMessage() const { return errorMessage_; }
    /** The server's code for a refusal that ended playback, such as `party_no_stream_free`. */
    const std::string &errorReason() const { return errorReason_; }
    const VideoRequest &request() const { return request_; }
    /** Nothing before the server has answered, and for a file. */
    const std::optional<Delivery> &delivery() const { return delivery_; }
    double position() const { return position_; }
    double duration() const { return duration_; }
    bool isPaused() const { return paused_; }
    double volume() const { return volume_; }
    /** The time in the video up to which it is in memory; 0 when unknown. */
    double bufferedUntil() const { return bufferedUntil_; }
    const std::optional<VideoWait> &waiting() const { return wait_; }
    /** The position being shown, read from the player, or the one that a start or a skip under way will reach. */
    double playhead() const;
    /** A start, a skip or a change of the stream has not reached its picture yet. */
    bool isSettling() const { return wait_ && wait_->cause != VideoWait::Cause::Stall; }
    /** The video should play but waits for data. */
    bool isBuffering() const { return wait_ && wait_->cause == VideoWait::Cause::Stall; }
    /** The server has gone, and is asked until it is back. */
    bool isReconnecting() const { return recovery_.isWorking(); }
    /** Nothing before the player has read the file. */
    const std::optional<ItemContents> &contents() const { return contents_; }
    /** As the player found it in the file; 0 before that. */
    double frameRate() const { return frameRate_; }
    bool isHdr() const { return hdr_; }
    bool isPassthrough() const { return passthrough_; }
    /** No sound output could be opened, and the picture goes on without one. */
    bool isSilent() const { return silent_; }

    /** The server has worked on the chosen subtitle for a few seconds and is not done. The video plays on. */
    bool isPreparingSubtitle() const { return preparingSubtitle_; }

    bool isPresentation() const { return presentation_.has_value(); }
    /** 0 without a presentation. */
    int presentationNumber() const { return presentation_ ? presentation_->number : 0; }
    bool presentationLoops() const { return presentation_ && presentation_->loops; }
    /** Whether this is a downloaded file, of which the server hears nothing. */
    bool playsLocalFile() const { return !presentation_ && !request_.localFile.empty(); }

    Signal<const VideoChange &> changed;

private:
    /** Tells the listeners once what a whole action or event changed, when it is over. */
    class Update
    {
    public:
        explicit Update(VideoPlayback &playback) : playback_(playback) { ++playback_.updates_; }
        ~Update() { playback_.endUpdate(); }
        Update(const Update &) = delete;
        Update &operator=(const Update &) = delete;

    private:
        VideoPlayback &playback_;
    };

    struct Presentation
    {
        int number = 0;
        bool loops = false;
    };

    /** Where and how the stream that is being prepared begins. */
    struct Cursor
    {
        double position = 0;
        bool paused = false;
    };

    /** The viewer's choices that the last delivery was asked for with. */
    struct Asked
    {
        std::optional<int> audio;
        int audioOffsetMs = 0;
        std::string subtitleKey;
        int subtitleOffsetMs = 0;
        std::optional<std::string> qualityTier;
        /** The player was to find both in the video's file. */
        bool inFile = false;
        bool fileRefused = false;

        friend bool operator==(const Asked &, const Asked &) = default;
    };

    void endUpdate();
    PlayerHandlers handlers();
    void started(ItemId id);
    void settled(ItemId id);
    void ended(ItemId id, PlayerEnd end);
    void moved(ItemId id, double position);
    void durationFound(ItemId id, double duration);
    void pausedByPlayer(ItemId id, bool paused);
    void waitingChanged(ItemId id, bool waiting);
    void bufferedTo(ItemId id, double position);
    void contentsFound(ItemId id, const ItemContents &contents);

    EncodedSession::Events sessionEvents();
    void streamReady(const SignedStream &stream);
    void sessionExpired(const Failure &failure, bool proven);

    /** Whether somebody else has playback and took the intent. */
    bool offered(PlaybackIntent::Action action, double value = 0) const;
    void pauseHere();
    void goOn();
    void moveTo(double seconds);

    /** Starts anew, with nothing known of what played before. */
    void begin();
    /** Closes what plays and what is under way for it. */
    void close();
    void askDelivery();
    void negotiate();
    Asked choices() const;
    void requestFailed(const Failure &failure, bool outage);
    /** The video goes on after an outage. A party opens its video again itself. */
    bool waits() const { return isPatient_ && request_.party.empty(); }
    /** Waits with the present stream or the title that is awaited, in place of the request that failed. */
    void waitForServer();
    void deliver(const Delivery &delivery);
    void openSession();
    void load(const std::string &url, std::optional<WallTime> expires, double mediaStart);
    /** Asks for another stream, which goes on where this one is by then. */
    void renew();
    bool isRenewing() const { return renewing_ || asking_; }
    /** The subtitle is part of the picture. */
    bool drawsSubtitle() const;
    /** The player chooses tracks in a file, and did not fail to find the chosen ones in this video's. */
    bool findsTracks() const;
    /**
     * The player can choose among the tracks of the video's file. A stream that the server made of it, also
     * one that it kept, has one picture and one sound, and numbers them its own way.
     */
    bool playsFileTracks() const { return findsTracks() && (!delivery_ || delivery_->kind == DeliveryKind::Original); }
    /** The subtitle is read beside the stream: a file of its own, or a text that the stream lacks or the player does not read there. */
    bool comesAsFile() const;
    /** The subtitle can only be shown in the picture. */
    bool needsDrawing() const;
    /** The player can draw the subtitle as it is meant, if it is a text. */
    bool rendersSubtitle() const;
    /** What the stream has in it that is no longer the viewer's choice, and that this player cannot change. */
    VideoWait::Changed outdated() const;
    void renewOutdated();
    /** Whether streams broke off at this position twice in a row, so that another one brings the video no further. */
    bool gainedNothing(double position);
    /** Lets the picture stand until the next stream is open. What the player says of the item is of the past. */
    void hold();
    void finish(double position);
    void fail(const std::string &message, const std::string &reason = {});
    void presentationOver(bool failed);
    void scheduleExpiryCheck();
    bool hasExpired() const { return expires_ && now() >= *expires_; }

    void selectTracks();
    /** Has the player play a stream of the file, and notes one that it does not find there. */
    bool selectTrack(TrackKind kind, int stream);
    void hideFileSubtitles() { player_.selectTrack(item_, {.kind = TrackKind::Subtitle}); }
    /** `bound` refuses another revision than the one that was listed. */
    void loadSubtitle(const std::string &key, bool bound);
    void showSubtitle();
    void clearSubtitle();
    void failSubtitle(const std::string &message);
    void setPreparingSubtitle(bool preparing);
    void applyTiming();

    void setState(VideoState state);
    void setPosition(double position);
    void setPaused(bool paused);
    void setBuffered(double position);
    void waitFor(VideoWait::Cause cause, std::optional<double> target = {}, VideoWait::Changed what = {});
    void setStage(const std::string &stage);
    void endWait();
    void report(std::string_view action, double position);

    bool isCurrent(ItemId id) const { return id == item_ && id != 0 && !held_; }
    /** The picture on the screen is that of the present item. */
    bool isShown() const { return loaded_ && !held_; }
    /** The stream that is to play has no item yet. */
    bool isPreparing() const { return held_ || item_ == 0; }
    double shownPosition() const { return mediaStart_ + player_.position(item_); }
    /** Between awaitStart() and play(). */
    bool isAwaited() const { return state_ == VideoState::Idle && wait_; }
    bool isActive() const { return state_ != VideoState::Idle && state_ != VideoState::Error && state_ != VideoState::Ended; }
    bool isEncoded() const { return delivery_ && needsSigning(delivery_->kind); }
    /** The server has ended the encoded stream, or the client that kept it alive is gone. */
    bool hasLostSession() const { return isEncoded() && !encoded_.isOpen(); }
    WallTime now() const { return loop_.wallNow(); }

    Loop &loop_;
    Player &player_;
    const PlayerAbilities abilities_;
    ViewingProgress &progress_;
    DestinationCapabilities capabilities_;
    ApiClient *api_ = nullptr;
    PlaybackAuthority nobody_;
    PlaybackAuthority *authority_ = &nobody_;

    VideoRequest request_;
    std::optional<Presentation> presentation_;
    std::optional<Delivery> delivery_;
    Asked asked_;
    VideoState state_ = VideoState::Idle;
    std::string errorMessage_;
    std::string errorReason_;
    double position_ = 0;
    double duration_ = 0;
    /** The server named the duration, which a stream that is still being made cannot. */
    bool durationKnown_ = false;
    bool paused_ = false;
    double speed_ = 1;
    double volume_ = 1;
    double bufferedUntil_ = 0;
    std::optional<VideoWait> wait_;
    std::optional<ItemContents> contents_;
    std::vector<AudioTrack> fileAudio_;
    std::vector<SubtitleTrack> fileSubtitles_;
    /** The streams of the video's file that the player did not find there. The server makes a stream with them. */
    std::set<int> notFound_;
    double frameRate_ = 0;
    bool hdr_ = false;
    bool passthrough_ = false;
    bool silent_ = false;

    ItemId lastItem_ = 0;
    ItemId item_ = 0;
    /** Where the item's own time begins in the video. */
    double mediaStart_ = 0;
    /** The player has opened the item. */
    bool loaded_ = false;
    bool held_ = false;
    /** The viewer has seen something of this video. */
    bool seen_ = false;
    bool tracksPending_ = false;
    bool tracksRead_ = false;
    /** The player could not open the video as the server delivers it unchanged. */
    bool fileRefused_ = false;
    std::optional<WallTime> expires_;

    Cursor next_;
    /** Asks about the title that awaitServer() holds. */
    std::function<void()> ask_;
    const bool isPatient_;
    StreamRecovery recovery_;
    bool asking_ = false;
    bool renewing_ = false;
    /** Where the last stream began, and how many in a row broke off there. */
    double streamStart_ = 0;
    int barrenStreams_ = 0;

    std::optional<SubtitleAssetLoader> subtitles_;
    /** The chosen file, until the item it belongs to is open. */
    std::optional<SubtitleFile> subtitleFile_;
    /** The player shows the chosen file, and choosing a track would take it off. */
    bool subtitleFileShown_ = false;
    bool preparingSubtitle_ = false;

    int updates_ = 0;
    VideoChange change_;

    Timer expiry_;
    /** Reports of a downloaded file go to its keeper and not to the server. */
    ViewingProgress fileProgress_;
    EncodedSession encoded_;
    Scope delivering_;
    Scope scope_;
};

} // namespace baander::client
