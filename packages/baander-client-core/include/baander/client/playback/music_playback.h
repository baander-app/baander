#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/media/audio_outputs.h"
#include "baander/client/media/audio_settings.h"
#include "baander/client/media/delivery.h"
#include "baander/client/media/loudness.h"
#include "baander/client/media/music_preferences.h"
#include "baander/client/media/player_preferences_sync.h"
#include "baander/client/media/queue_navigation.h"
#include "baander/client/media/sound_stage.h"
#include "baander/client/media/stream_recovery.h"
#include "baander/client/members/offline_report_queue.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/loudness_meter.h"
#include "baander/client/platform/player.h"
#include "baander/client/platform/storage.h"
#include "baander/client/playback/music_queue_store.h"
#include "baander/client/playback/playback_authority.h"
#include "baander/client/playback/playback_queue.h"
#include "baander/client/playback/track_sources.h"

#include <map>
#include <optional>
#include <set>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

enum class MusicState { Idle, Loading, Playing, Paused, Error };

/** `idle`, `loading`, `playing`, `paused` or `error`. */
std::string_view musicStateName(MusicState state);

/** What one action or event changed about the music. */
struct MusicChange
{
    /** The state and its error. */
    bool state = false;
    /** The current track, or its place in the queue. */
    bool track = false;
    bool position = false;
    bool duration = false;
    bool paused = false;
    bool volume = false;
    /** Muted, shuffle or repeat. */
    bool modes = false;
    /** The audio or player preferences. */
    bool preferences = false;
    /** The server answered for both kinds of preferences. */
    bool preferencesLoaded = false;
    /** The processing of the sound, its normalisation or the measured loudness. */
    bool sound = false;
    /** Whether the output is exact. */
    bool exactness = false;
    bool crossfade = false;
    bool recovering = false;
    /** The player waits for data, or no longer does. */
    bool waiting = false;
    /** An open or a seek has reached its position. */
    bool settled = false;
    /** The queue, the party's track or the last of the spoken files has come to its end. */
    bool finished = false;
    bool failed = false;
    /** The track that the server has said how to play, or that has been measured. */
    std::string resolvedTrack;
    std::string measuredTrack;

    friend bool operator==(const MusicChange &, const MusicChange &) = default;
};

/** An internet radio station, which plays beside the queue. */
struct RadioStream
{
    std::string url;
    std::string title;
    std::string stationId;
    /** The station's logo. */
    std::string artworkUrl;
    /** The station's other streams, for when this one has played and drops, in the order to try them. */
    std::vector<std::string> others{};
};

/** A music queue and how far its current track had come. */
struct QueueSnapshot
{
    QueueState queue;
    /** The current track was loaded, and not only the next one to play. */
    bool loaded = false;
    bool paused = false;
    double position = 0;
    /** The play history does not have this play yet. */
    bool unrecorded = false;
};

/**
 * Plays the music queue on this device's player. It decides which track plays and which one follows,
 * how loud each is, when one fades into the next, what happens after an interruption, and what is
 * stored and reported. Every track that starts is recorded once in the member's play history.
 *
 * With local playback, as on a computer or a telephone, it also owns volume, mute, shuffle and repeat
 * as saved preferences, keeps the queue on the device, connects an interrupted track again, which some apps
 * do for everybody, and plays on the output that was chosen. A television's client leaves these to its device, and that of a telephone
 * or a tablet leaves it the volume and mute: its player stays at full level.
 *
 * The files of a book or an episode play in the place of the queue: one after the other without a gap, at the
 * speed that is asked for. Nothing fades into them, repeats, is measured or goes into the play history.
 *
 * It asks a PlaybackAuthority before it carries out what the listener wants. A radio stream asks only
 * before it starts, because no other device can play it. A stream that has played and drops is connected
 * again as a track is, in turn with the station's others; one that never played is the caller's to replace.
 */
class MusicPlayback
{
public:
    /** What the server learns about this app, and how the app wants its queue. */
    struct Client
    {
        /** `player` in the play history. */
        std::string player;
        DestinationCapabilities capabilities;
        /**
         * The queue goes on after a song that the server refuses for itself, and errorMessage() names it as soon as
         * another one plays. After fifty of them in a row playback stops, and play() goes on from there. Without this
         * it stops at the first.
         */
        bool skipsRefused = false;
        /** How long an interrupted song or station waits for the server before playback stops. */
        milliseconds patience = StreamRecovery::kPatience;
        /** It waits like that for whoever listens, and not only with local playback. */
        bool alwaysReconnects = false;
    };

    /** The player keeps what it plays when this goes; its owner ends it. */
    MusicPlayback(Loop &loop, Player &player, Storage &storage, Log &log, AudioSettings &settings, AudioOutputs &outputs,
                  Client client);
    ~MusicPlayback();

    /** Another member's client, which stays alive until it is replaced, or none. */
    void setApiClient(ApiClient *api);
    /** The queue to play. It has to outlive its time here; without one there is an empty queue. */
    void setQueue(PlaybackQueue *queue);
    /** Whom playback answers to; without one, to its listener. */
    void setAuthority(PlaybackAuthority *authority);
    /** Without a meter no track is measured. */
    void setLoudnessMeter(LoudnessMeter *meter);
    /** `platform` is the kind of the device, also for the play history. A `mobile` one has a volume of its own. */
    void setLocalPlayback(bool local, std::string platform);
    /** The same device plays for another account. */
    void setLocalPlayback(bool local) { setLocalPlayback(local, platform_); }
    /**
     * The most kilobits in a second that a song may have from now on; nothing for no limit. The song that has begun
     * goes on, and those behind it are asked for again.
     */
    void setQualityLimit(std::optional<int> kilobits);
    /** The device has another connection, so that music which waits for data or for the server asks again at once. */
    void networkChanged();
    /** Takes the plays of this account's client from now on and sends them; without one the client sends them itself. */
    void setReports(OfflineReportQueue *reports) { reports_ = reports; }
    /** The account whose queue and preferences this device keeps; an empty one keeps nothing. */
    void setAccount(const std::string &account);
    /** Keeps the outputs up to date from now on, also before anything has played. */
    void followOutputs();
    void refreshPreferences();

    /** Plays a queue that another device played, from where it was there. */
    bool startQueue(Json::Array tracks, int index, double position, bool paused);
    /** Shows the queue another device plays. The one kept on this device stays what it was until endMirror(). */
    void mirrorQueue(Json::Array tracks, int index, bool playing);
    /** Makes the shown queue this device's own, or puts back the one it had. */
    void endMirror(bool keepShown);
    /** Puts back the queue that a start is replacing, for a start that does not go through. */
    void dropStart();

    /**
     * Plays a party's track beside the queue, which stays as it is and can be edited meanwhile. The
     * track opens paused at `position`; no play is recorded for it, and nothing follows it.
     */
    void loadPartyTrack(const std::string &party, Json track, double position);
    /** Ends that. `restore` puts back the own track, paused where it was, unless it has left the queue. */
    void endParty(bool restore);
    bool playsForParty() const { return party_.has_value(); }
    /** The end of a party or of the spoken files sets it back to 1. */
    void setSpeed(double speed);
    double speed() const { return speed_; }

    /**
     * Plays the files of a book or an episode from `offset` in the one at `index`. They have the form of tracks, with
     * `spoken` as their `kind`. The queue stays as it is and can be edited meanwhile.
     */
    void playFiles(Json::Array files, int index, double offset, bool paused);
    bool playsFiles() const { return !files_.empty(); }
    /** Which of the files is the present one. */
    int fileIndex() const { return playsFiles() ? index_ : -1; }
    /** The server still copies or converts the file that is to play. */
    bool isPreparing() const { return preparing_; }
    /** Puts back the track of the queue, paused where the files took its place. */
    void returnToQueue();

    /** Resumes a paused track, or starts the current one when nothing plays. */
    void play();
    void playAt(int index);
    void pause();
    void resume();
    void togglePause();
    void next();
    /** Goes back one track; local playback first restarts one that has played for over three seconds, unless it failed. */
    void previous();
    void stop();
    void seek(double seconds);
    /** Plays a radio stream, and leaves the queue where it is. */
    bool playRadio(const RadioStream &stream);

    /** Inserts tracks behind the current one. */
    bool insertAfterCurrent(const Json::Array &tracks);
    /** Inserts tracks in front of the one at `index`; the number of tracks stands for the end. */
    bool insertIntoQueue(const Json::Array &tracks, int index);
    /** Appends the tracks that are not in the queue yet. How many those were, or nothing when the queue cannot be changed. */
    std::optional<int> addToQueue(const Json::Array &tracks);
    /** Removes a track; without the current one, playback goes on with the track that follows it. */
    bool removeFromQueue(int index);
    bool moveInQueue(int from, int to);
    void clearQueue();
    QueueSnapshot snapshotQueue() const;
    /** Replaces the queue with an earlier one, which goes on where its track was. Without `resume` nothing starts. */
    void restoreQueue(const QueueSnapshot &snapshot, bool resume);
    /** Replaces the queue and keeps the track that plays. */
    bool editQueue(Json::Array tracks, int currentIndex);

    void setVolume(double volume);
    void setMuted(bool muted);
    /** Turning shuffle on turns repeat off. */
    void toggleShuffle();
    /** Off, all, one; a repeat turns shuffle off. */
    void toggleRepeat();
    /** For playback only; AudioSettings holds what the listener hears. */
    void setAudioPreferences(const AudioPreferences &preferences);
    /** For this device only; the listener's own changes are saved at the server. */
    void setPlayerPreferences(const PlayerPreferences &preferences);

    MusicState state() const { return state_; }
    /**
     * Why playback stopped. While a song plays, which ones before it were skipped, and why, or that it plays above
     * the limit, which only the first such song says.
     */
    const std::string &errorMessage() const { return errorMessage_; }
    /** The server's code for a refusal that ended playback, such as `party_no_stream_free`. */
    const std::string &errorReason() const { return errorReason_; }
    double position() const { return position_; }
    double duration() const { return duration_; }
    bool isPaused() const { return paused_; }
    /** The position being heard, read from the player, or the one that an open or a seek under way will reach. */
    double playhead() const;
    /** An open or a seek has not reached its position yet. */
    bool isSettling() const;
    /** The track should play but waits for data. */
    bool isBuffering() const;
    /** The current track was interrupted and is being connected again. */
    bool isRecovering() const { return recovery_.isWorking(); }

    /** The attempts to connect again have all failed. */
    bool hasGivenUp() const { return state_ == MusicState::Error && recovery_.isActive(); }

    /**
     * The place of the current track in the queue; -1 when nothing or something else plays. In the queue of
     * another device it is that one's track.
     */
    int currentIndex() const { return isBesideQueue() ? -1 : showsOtherDevice() ? queue_->state().currentIndex : index_; }
    /** The track, the party's track, or the radio station in the form of a track. Null for spoken files and when nothing plays. */
    Json currentTrack() const;
    const std::optional<RadioStream> &radio() const { return radio_; }

    /**
     * The device's own volume is the only one, as on a telephone or a tablet: its player stays at full level, and
     * the volume and mute of the account are neither applied nor written.
     */
    bool deviceSetsVolume() const { return platform_ == "mobile"; }
    /** From 0 to 1. */
    double volume() const { return volume_; }
    /** On a television the mute belongs to the device, and to nobody's preferences. */
    bool isMuted() const { return !deviceSetsVolume() && (local_ ? playerPreferences_.muted : sharedMuted_); }
    bool isShuffled() const { return local_ && playerPreferences_.shuffle; }
    RepeatMode repeat() const { return local_ ? playerPreferences_.repeat : RepeatMode::Off; }
    const AudioPreferences &audioPreferences() const { return audioPreferences_; }
    const PlayerPreferences &playerPreferences() const { return playerPreferences_; }
    /**
     * The settings this player cannot carry out, under the names of the processing order, and
     * `crossfade`. Loudness normalisation and master gain are left to a player without processing as
     * one gain that never goes above the original. `normalization` is among them without a meter.
     */
    std::vector<std::string> unavailableSettings() const;

    /** The processing that the current track asks for; empty when no setting changes the sound. */
    const std::vector<SoundStage> &sound() const { return sound_; }
    double normalizationGainDb() const { return normalizationGainDb_; }
    /** Nothing before the track has been measured. */
    std::optional<Loudness> loudness(std::string_view track) const { return measurements().find(track); }
    /** The samples reach the output as the server sent them. */
    bool isExact() const;
    /** A screen can draw the sound; never on the exact path, where nothing touches the samples. */
    bool canAnalyse() const { return abilities_.analysis && isProcessed(); }
    bool isCrossfading() const { return fade_.has_value(); }
    double crossfadeProgress() const { return fade_ ? fade_->progress : 0; }

    Signal<const MusicChange &> changed;

private:
    /** Tells the listeners once what a whole action or event changed, when it is over. */
    class Update
    {
    public:
        explicit Update(MusicPlayback &playback) : playback_(playback) { ++playback_.updates_; }
        ~Update() { playback_.endUpdate(); }
        Update(const Update &) = delete;
        Update &operator=(const Update &) = delete;

    private:
        MusicPlayback &playback_;
    };

    /** An item of the player: the current one, or one that will become it. */
    struct Item
    {
        /** Its place in the queue or among the spoken files; -1 once the track has left it, and for what plays beside the queue. */
        int index = -1;
        BufferId buffer = 0;
    };

    struct Fade
    {
        ItemId item = 0;
        milliseconds length{0};
        /** What had passed of it when `since` began. */
        milliseconds passed{0};
        MonotonicTime since{};
        double progress = 0;
        bool started = false;
        bool waiting = false;
        /** The item is shorter than the fade. */
        bool ended = false;
        /** How the current track ended meanwhile. It counts only if the fade is given up. */
        std::optional<PlayerEnd> currentEnd{};
        double duration = 0;
        /** 0 while the player has not found it. */
        int sampleRate = 0;
    };

    struct Party
    {
        std::string id;
        Json track;
    };

    /** The track of the queue that the party's first track or a spoken file took the place of. */
    struct OwnTrack
    {
        std::string id;
        double position = 0;
        bool unrecorded = false;
    };

    /** The refused songs since the listener started one or one has played. */
    struct Skipped
    {
        std::set<std::string> songs;
        /** Names the last of them and says why. */
        std::string message;
        /** The listener went back to the first of them, so what comes before it is wanted next. */
        bool backwards = false;
    };

    using Action = PlaybackIntent::Action;

    void endUpdate();
    PlayerHandlers handlers();
    void started(ItemId id);
    void settled(ItemId id);
    void ended(ItemId id, PlayerEnd end);
    void moved(ItemId id, double position);
    void durationFound(ItemId id, double duration);
    void sampleRateFound(ItemId id, int rate);
    void pausedByPlayer(ItemId id, bool paused);
    void waitingChanged(ItemId id, bool waiting);
    void loading(ItemId id);
    void bufferWanted(BufferId id);

    void queueChanged(const QueueChange &change);
    void queueStarted();
    void showQueue(Json::Array tracks, int index);
    void showIndex(int index);
    void showPlaying(bool playing);
    void reshuffle();

    /** Whether somebody else has playback and took the intent. */
    bool offered(Action action, double value = 0, std::optional<int> index = {}) const;
    bool offeredQueue(Action action, const Json::Array &tracks, int index, bool keepState = false, std::optional<double> comesBackAt = {},
                      bool paused = false) const;

    /** The track at this place of the queue, or the spoken file at this place; null without one. */
    const Json &songAt(int index) const;
    std::string trackAt(int index) const;
    /** What plays, unless it is a radio stream. */
    const Json &song() const { return party_ ? party_->track : songAt(index_); }
    std::string track() const;
    /** The current item reads a buffer. */
    bool playsEncode() const;
    /** What plays is a radio stream, a party's track or a spoken file, not one of the queue. */
    bool isBesideQueue() const { return radio_ || party_ || playsFiles(); }
    /** The queue is another device's and nothing plays here, so `index_` belongs to the queue that is held back. */
    bool showsOtherDevice() const
    {
        return mirroring_ && !isBesideQueue() && (state_ == MusicState::Idle || state_ == MusicState::Error);
    }
    /** The place of the track that plays after this one; -1 where the queue or the last file ends. */
    int following(int index) const;
    RepeatMode repeats() const { return playsFiles() ? RepeatMode::Off : repeat(); }
    /** The track of the queue that is loaded now, to come back to. */
    std::optional<OwnTrack> ownTrack() const;

    void startTrack(int index, double start = 0, bool paused = false);
    void begin(double start, bool paused);
    void load(double start);
    void openTrack(const std::string &track, const std::string &address, double start);
    PlayerItem newItem(const std::string &track, const std::string &address, double start, int index);
    void setState(MusicState state);
    /** Takes over the item that the player has moved on to. */
    void adopt(ItemId id);
    void goOn();
    void release();
    void leaveRadio();
    void leaveParty();
    void leaveFiles();
    /** The server has to copy or convert this file before it can play. */
    void awaitPreparation(const std::string &file);
    void setPreparing(bool preparing);
    void fail(std::string message, std::string reason = {});
    /** The current track is refused for itself. The queue goes on behind it in an app that wants that. */
    void refuse(std::string message, std::string reason);
    void finish();
    void applyVolume(double volume);
    void applyMute();
    void recordPlay();

    /** Resolves and measures the next tracks, so that they can start without a wait. */
    void prepareNext();
    void measure(int index);
    void measure(const std::string &track, const std::string &address);
    void measured(const std::string &track, const std::optional<Loudness> &loudness);
    /** What this device has measured, read from the storage on first use. */
    LoudnessCache &measurements() const;
    void extendFollowing();
    void dropFollowing();
    void replanFollowing();
    /** Says, once for each member's client, that a song plays above the limit. */
    void tellAboveLimit();

    bool openRadio();
    /** Opens the stream that dropped once more, and after that the station's others in turn. */
    void reopenRadio();
    void radioDropped(const char *message);

    /** An interrupted track is connected again. Otherwise it gets another source or fails. */
    bool reconnects() const { return local_ || client_.alwaysReconnects; }
    bool endedEarly();
    void interrupted(StreamRecovery::Cause cause, double position);
    /** Asks for the source again: an encode, unless only the address had expired. */
    void retrySource(double position);
    void updateStall();
    void stalled();
    void progressed();
    /** How long the present silence has lasted; 0 while it sounds, is paused or waits for the server's conversion. */
    milliseconds silence() const { return silentSince_ ? loop_.now() - *silentSince_ : milliseconds(0); }

    bool fades() const { return playerPreferences_.crossfadeEnabled && abilities_.secondItem && !playsFiles(); }
    void maybeFade();
    void startFade(int next, const std::string &address);
    void tickFade();
    void setFadeLevels();
    void finishFade();
    void cancelFade();
    /** Cancels the fade while the current track stays, which ends now if it did so during the fade. */
    void giveUpFade();
    void pauseFade(bool paused);

    bool isProcessed() const;
    /** The rate is that of a track without a measurement. */
    std::vector<SoundStage> soundOf(const std::string &track, int sampleRate) const;
    /** The gain that a player without processing gets. */
    double levelOf(const std::string &track) const;
    void updateSound();
    /** The player has the songs that follow or fade in already, with the sound of that time. */
    void updateFollowingSound();

    void changePlayerPreferences(const PlayerPreferences &preferences);
    void preferencesArrived();

    Loop &loop_;
    Player &player_;
    const PlayerAbilities abilities_;
    Storage &storage_;
    Log &log_;
    AudioSettings &settings_;
    AudioOutputs &outputs_;
    const Client client_;
    ApiClient *api_ = nullptr;
    OfflineReportQueue *reports_ = nullptr;
    LoudnessMeter *meter_ = nullptr;
    PlaybackQueue noQueue_;
    PlaybackQueue *queue_ = &noQueue_;
    PlaybackAuthority nobody_;
    PlaybackAuthority *authority_ = &nobody_;

    int updates_ = 0;
    MusicChange change_;

    bool local_ = false;
    std::string platform_;
    AudioPreferences audioPreferences_;
    PlayerPreferences playerPreferences_;
    bool audioPreferencesLoaded_ = false;
    bool playerPreferencesLoaded_ = false;
    double volume_ = 1;
    bool sharedMuted_ = false;
    double speed_ = 1;

    MusicState state_ = MusicState::Idle;
    std::string errorMessage_;
    std::string errorReason_;
    int index_ = -1;
    std::optional<RadioStream> radio_;
    /** The station has played, so a drop is worth more attempts. */
    bool radioPlayed_ = false;
    /** The stream that dropped has had its second try. */
    bool radioRetried_ = false;
    std::optional<Party> party_;
    Json::Array files_;
    bool preparing_ = false;
    std::optional<OwnTrack> own_;
    Skipped skipped_;
    bool toldAboveLimit_ = false;
    double position_ = 0;
    double duration_ = 0;
    bool paused_ = false;
    /** The current track has started and is not in the play history. */
    bool unrecorded_ = false;

    ItemId lastItem_ = 0;
    /** The item of the current track; 0 until the player has been told to open it. */
    ItemId current_ = 0;
    /** The item the player has as its current one, which is the previous track's until the next one opens. */
    ItemId open_ = 0;
    /** The player has started the current item, so that its positions and durations count. */
    bool started_ = false;
    bool settling_ = false;
    bool waiting_ = false;
    std::map<ItemId, Item> items_;
    /** The items behind the current one, in order. */
    std::vector<ItemId> following_;
    /** Counts the loads, so that an answer for an earlier one is dropped. */
    std::uint64_t load_ = 0;
    /** The same for the plans of what follows. */
    std::uint64_t plan_ = 0;
    /** The queue changes because of this object. */
    bool changingQueue_ = false;
    /** The queue is the one another device plays. */
    bool mirroring_ = false;

    std::vector<SoundStage> sound_;
    double normalizationGainDb_ = 0;
    int sampleRate_ = 48000;
    bool exclusive_ = false;
    mutable std::optional<LoudnessCache> measurements_;
    std::set<std::string> measuring_;

    std::optional<Fade> fade_;
    /** The current track has had its fade, or a source for it is being asked for. */
    bool fadeAsked_ = false;
    Timer fadeTimer_;

    StreamRecovery recovery_;
    /** Runs while the track should play, gives no sound, and no recovery is at work, and until a radio stream starts. */
    Timer stall_;
    /** Since when the track should sound and does not, through every attempt to open it. */
    std::optional<MonotonicTime> silentSince_;
    /** The player has found no places in the file of the current track, which it can still play from the beginning. */
    bool isPlaceless_ = false;
    /** Where a new source was last asked for, so that the same failure does not ask for ever. */
    std::optional<double> retriedAt_;
    /** How often in a row that has been there. */
    int retries_ = 0;
    /** The address of the interrupted track had expired, which says nothing about its file. */
    bool addressExpired_ = false;
    /** Where the current track last ended before its duration. */
    std::optional<double> earlyEnd_;

    TrackSources sources_;
    std::optional<PlayerPreferencesSync> preferencesSync_;
    MusicQueueStore queueStore_;
    Connection queueChanges_;
    Connection queueStarts_;
    /** Ends with each client. */
    Scope asking_;
    /** Ends with each meter. */
    Scope metering_;
    Scope scope_;
};

} // namespace baander::client
