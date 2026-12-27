#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/media/episode_flow.h"
#include "baander/client/media/playback_information.h"
#include "baander/client/media/series_track_preferences.h"
#include "baander/client/media/viewing_progress.h"
#include "baander/client/members/watch_together_reporter.h"
#include "baander/client/playback/video_playback.h"

#include <expected>
#include <functional>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** The episode that follows by itself. */
struct NextEpisode
{
    std::string episodeId;
    std::string videoId;
    std::string title;
    double start = 0;

    friend bool operator==(const NextEpisode &, const NextEpisode &) = default;
};

/** What one action or event changed about the session. */
struct VideoSessionChange
{
    /** The state, its error and the title. */
    bool state = false;
    /** The audio and subtitle tracks, or which of them play. */
    bool tracks = false;
    /** The qualities, the chosen one and its message, or the question about the limit. */
    bool quality = false;
    bool information = false;
    /** Whether there is an intro to skip. */
    bool intro = false;
    bool countdown = false;
    bool settings = false;
    bool notice = false;
    bool resumed = false;
    /** The episode that begins by itself now. */
    std::optional<NextEpisode> nextEpisode;

    friend bool operator==(const VideoSessionChange &, const VideoSessionChange &) = default;
};

/**
 * Watches one title after another on a VideoPlayback. It learns the title's tracks, qualities, chapters
 * and intro, starts it with the tracks that the member chose for the series, and goes on with the next
 * episode after a countdown that begins with the credits.
 */
class VideoSession
{
public:
    /** `Loading` until the server has told what is needed to start, `Failed` when it cannot be asked. */
    enum class State { Idle, Loading, Ready, Failed };
    /** What is known of the title's tracks, chapters and preview. */
    enum class Information { None, Loading, Ready, Failed };

    static constexpr const char *kAutomaticQuality = "auto";
    static constexpr const char *kSourceQuality = "source";

    /** `progress` is the one that the playback reports to. */
    VideoSession(Loop &loop, VideoPlayback &video, ViewingProgress &progress);

    /** Another member's client, which stays alive until it is replaced, or none. */
    void setApiClient(ApiClient *api);
    /** Reports what is watched for the members who watch with this one; it stays alive until it is replaced. */
    void setWatchTogether(WatchTogetherReporter *reporter) { together_ = reporter; }
    void setCountdownDuration(milliseconds duration) { countdownDuration_ = duration; }
    /**
     * The most lines that a picture may have from now on; nothing for no limit. A title with more takes its best
     * quality within the limit, also one that plays, which goes on at its position. A title without such a quality
     * waits for playAnyway(). A quality that the viewer picks holds for its title, whatever the limit is.
     */
    void setQualityLimit(std::optional<int> lines);

    void open(VideoRequest request);
    /**
     * Opens the title on the screen again, where it was and with the tracks and the quality chosen since.
     * False when nothing was opened.
     */
    bool retry();
    /**
     * Follows a disc that jumped within the title it plays, such as from its pop-up menu: seeks and takes
     * the disc's track choice over without a new delivery. False when that title is not playing.
     */
    bool jumpWithinDiscTitle(const VideoRequest &request);
    void startOver();
    /** Stops the video, also one that only waits for the server's answers. */
    void close();

    /** False when there is no such track. */
    bool selectAudio(const std::string &key);
    /** An empty key turns subtitles off. `remember` keeps the choice for the episodes that follow. */
    bool selectSubtitle(const std::string &key, bool remember = true);
    /** kAutomaticQuality leaves it to the server. */
    bool selectQuality(const std::string &quality);
    /** Answers question() with a yes, for this title. False when nothing waits for one. */
    bool playAnyway();
    /** Moves the subtitles or the sound for this title, also when it is opened again; positive is later. */
    void setSubtitleOffset(int milliseconds);
    void setAudioOffset(int milliseconds);
    void skipIntro();
    /** Stays with this title when it ends. */
    void cancelCountdown();
    /** Asks for the information again after it could not be read. */
    void reloadInformation();
    void dismissNotice();
    void dismissResume();
    /** The two take the place of the member's settings. */
    void setSkipsIntros(bool skips);
    void setPlaysNextEpisode(bool plays);

    State state() const { return state_; }
    const std::string &errorMessage() const { return errorMessage_; }
    /** The title, with the tracks and the offsets chosen for it since. */
    const VideoRequest &request() const { return request_; }
    /** The public id of the episode, empty for any other title and for a downloaded file. */
    std::string episodeId() const;
    const PlaybackInformation &information() const { return information_; }
    Information informationState() const { return informationState_; }
    /** The path of the timeline's sheet of frames; empty when the server has none. */
    std::string previewPath() const;
    const std::string &audioKey() const { return audioKey_; }
    /** Empty for no subtitles. */
    const std::string &subtitleKey() const { return subtitleKey_; }
    /** The one that plays, whether the viewer or the limit chose it. */
    const std::string &quality() const { return quality_; }
    /** What can be chosen now, automatic first and then from the best to the least. */
    std::vector<QualityChoice> qualityOptions() const;
    /** How the server sends the video; empty before it answered. */
    std::string deliveryLabel() const;
    /** Why another quality plays than the chosen one. */
    const std::string &qualityMessage() const { return qualityMessage_; }
    /** What the viewer is asked before the title plays above the limit, empty while it does not wait for that. */
    std::string question() const;
    bool asksFirst() const { return asksFirst_; }
    bool canSkipIntro() const { return episode_.intro && !episode_.introSkipped; }
    /** The episode that follows when the countdown is over. */
    const std::optional<NextEpisode> &nextEpisode() const { return next_; }
    /** Counted while the video plays. */
    milliseconds countdown() const { return countdownLeft_ + countdownStep_.remaining(); }
    bool skipsIntros() const { return skipsIntros_; }
    bool playsNextEpisode() const { return playsNextEpisode_; }
    /** What the viewer should know while the video plays on, such as a subtitle that cannot be shown or takes long. */
    std::string notice() const;
    /** Where the title was picked up, until the viewer dismisses it or starts over; 0 for the beginning. */
    double resumedAt() const { return resumedAt_; }

    Signal<const VideoSessionChange &> changed;

private:
    /** Tells the listeners once what a whole action or event changed, when it is over. */
    class Update
    {
    public:
        explicit Update(VideoSession &session) : session_(session) { ++session_.updates_; }
        ~Update() { session_.endUpdate(); }
        Update(const Update &) = delete;
        Update &operator=(const Update &) = delete;

    private:
        VideoSession &session_;
    };

    /** The keys of the tracks the viewer picked in the player, which outlive a retry; an empty subtitle for none. */
    struct Chosen
    {
        std::optional<std::string> audio;
        std::optional<std::string> subtitle;
        /** The viewer picked a quality too, or let the title play above the limit. */
        bool quality = false;
    };

    /** What the server knows of the episode, and where the video is in it. */
    struct Episode
    {
        std::vector<IntroSegment> intros;
        /** The one the video is in. */
        std::optional<IntroSegment> intro;
        bool introSkipped = false;
        std::optional<EpisodeSuccessor> successor;
        /** The countdown is over, or the viewer cancelled it. */
        bool isDecided = false;
    };

    void endUpdate();
    void begin(VideoRequest request, Chosen chosen);
    void askServer();
    void ask(std::string path, std::function<void(const Json &)> take);
    void askInformation(std::function<void()> done);
    /** Counts the answers, and goes on when all are there. */
    void answered();
    /** Starts the video, of which everything is known now, or asks about the limit first. */
    void start();
    /** Moves the title that plays below a limit that it exceeds. */
    void followLimit();
    /** Lets the title wait for a yes where it is, as it waited for its start. */
    void askFirst();
    bool isAboveLimit(const std::string &quality) const;
    /** Null when the server makes none. */
    const QualityChoice *bestWithinLimit() const;
    void startFile();
    void fail(const char *message);
    void setInformation(PlaybackInformation information, Information state);
    const AudioTrack *openingAudio() const;
    const SubtitleTrack *openingSubtitle() const;
    /** Plays the tracks the title would open with. */
    void applyOpeningTracks();
    bool applyAudio(const std::string &key);
    bool applySubtitle(const std::string &key);
    void videoChanged(const VideoChange &change);
    void readFile();
    /** Follows the video into and out of its intro and its credits. */
    void follow();
    void followIntro();
    void followCredits();
    std::optional<NextEpisode> upcoming() const;
    /** Begins the countdown to this episode, or ends it. */
    void setNext(std::optional<NextEpisode> next);
    void runCountdown();
    void countDown();
    void playNext();
    bool isPlaying() const { return video_.state() == VideoState::Playing && !video_.isPaused(); }
    /** The video has something open that can be played on. */
    bool isOpen() const;
    std::string videoPath(std::string_view route) const;
    void setNotice(const std::string &notice);
    void setResumedAt(double position);
    SeriesTrackPreferences::Done saved();

    Loop &loop_;
    VideoPlayback &video_;
    ApiClient *api_ = nullptr;
    WatchTogetherReporter *together_ = nullptr;
    std::optional<SeriesTrackPreferences> preferences_;

    VideoRequest request_;
    Chosen chosen_;
    State state_ = State::Idle;
    std::string errorMessage_;
    std::string notice_;
    /** The notice says so for as long as it lasts, since others can stay for the whole title. */
    bool silent_ = false;
    /** Where the title last played, which its end does not change. */
    double played_ = 0;
    double resumedAt_ = 0;

    int unanswered_ = 0;
    /** The server had gone when it was asked about the title. */
    bool outage_ = false;
    PlaybackInformation information_;
    Information informationState_ = Information::None;
    std::string audioKey_;
    std::string subtitleKey_;
    std::string quality_ = kAutomaticQuality;
    std::string qualityMessage_;
    std::optional<int> limit_;
    /** The limit chose `quality_`. */
    bool limited_ = false;
    /** The title exceeds the limit, and its stream could not be changed yet. */
    bool limitWaits_ = false;
    bool asksFirst_ = false;

    Episode episode_;
    std::optional<NextEpisode> next_;
    bool skipsIntros_ = false;
    bool playsNextEpisode_ = true;
    /** The viewer set these here, so the member's settings no longer do. */
    bool ownSkipsIntros_ = false;
    bool ownPlaysNextEpisode_ = false;
    milliseconds countdownDuration_{10'000};
    /** What is left after the step that runs. */
    milliseconds countdownLeft_{0};

    int updates_ = 0;
    VideoSessionChange change_;

    Timer countdownStep_;
    /** What was asked for the present title. */
    Scope title_;
    Scope scope_;
};

} // namespace baander::client
