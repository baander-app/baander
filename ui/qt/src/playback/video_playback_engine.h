#pragma once

#include "core/bridge/convert.h"
#include "core/playback_authority.h"
#include "playback/display_mode_controller.h"
#include "playback/media_backend.h"
#include "playback/media_delivery.h"
#include "playback/mpv_video_player.h"
#include "playback/output_capabilities.h"
#include "playback/viewing_progress.h"

#include "baander/client/base/scope.h"
#include "baander/client/playback/video_playback.h"

#include <QMap>
#include <QObject>
#include <QString>
#include <QStringList>
#include <QUrl>
#include <QVariantList>
#include <QVariantMap>

#include <functional>
#include <memory>
#include <optional>

namespace baander::playback {

/**
 * The audio and subtitle a disc menu chose for the title it started. The stream numbers are the
 * disc's logical ones, not FFmpeg stream indexes; no subtitle stream means the disc shows none.
 */
struct DiscTrackSelection
{
    std::optional<int> audioStream;
    QString audioLanguage;
    std::optional<int> subtitleStream;
    QString subtitleLanguage;
};

struct VideoPlaybackRequest
{
    QString videoId;
    QString title;
    QString titleKind;
    QString titleId;
    QString requestId;
    bool discTitle = false;
    std::optional<DiscTrackSelection> discTracks;
    double startPosition = 0;
    bool startPaused = false;
    double frameRate = 0;
    std::optional<int> audioStreamIndex;
    std::optional<int> subtitleStreamIndex;
    std::optional<QString> qualityTier;
    QString selectedSubtitleKey;
    QString selectedSubtitleRevision;
    QString subtitleTitle;
    QString subtitleLanguage;
    QStringList subtitleFontKeys;
    int subtitleOffsetMs = 0;
    bool subtitleRendererSupported = true;
    int audioOffsetMs = 0;
    QString sourceGeneration;
    QString party;
    /** Path of a downloaded file that plays without the server; `downloadId` names it in fileProgressed(). */
    QString localFile;
    QString downloadId;

    static VideoPlaybackRequest fromVariantMap(const QVariantMap &map);
    client::VideoRequest toCore() const;
};

/**
 * The client core's VideoPlayback on mpv, for QML and the app. It chooses mpv's options and the display,
 * whose refresh rate it matches to the video.
 */
class VideoPlaybackEngine : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QString state READ state NOTIFY stateChanged)
    Q_PROPERTY(QString videoId READ videoId NOTIFY stateChanged)
    Q_PROPERTY(QString title READ title NOTIFY stateChanged)
    Q_PROPERTY(double position READ position NOTIFY positionChanged)
    Q_PROPERTY(double duration READ duration NOTIFY durationChanged)
    Q_PROPERTY(bool paused READ paused NOTIFY pausedChanged)
    Q_PROPERTY(double volume READ volume WRITE setVolume NOTIFY volumeChanged)
    Q_PROPERTY(QString informationLine READ informationLine NOTIFY informationLineChanged)
    /** What `informationLine` said last while a film played, empty before the first one. */
    Q_PROPERTY(QString lastInformationLine READ lastInformationLine NOTIFY informationLineChanged)
    Q_PROPERTY(QString outputRange READ outputRange NOTIFY informationLineChanged)
    Q_PROPERTY(QString errorMessage READ errorMessage NOTIFY stateChanged)
    Q_PROPERTY(QVariantList tracks READ tracks NOTIFY tracksChanged)
    Q_PROPERTY(QString qualityTier READ qualityTier NOTIFY qualityTierChanged)
    Q_PROPERTY(QString deliveryKind READ deliveryKind NOTIFY deliveryChanged)
    Q_PROPERTY(double refreshRateHz READ refreshRateHz NOTIFY informationLineChanged)
    Q_PROPERTY(int droppedFrames READ droppedFrames NOTIFY informationLineChanged)
    Q_PROPERTY(VideoRenderMode renderMode READ renderMode WRITE setRenderMode NOTIFY renderModeChanged)
    Q_PROPERTY(bool fillsScreen READ fillsScreen WRITE setFillsScreen NOTIFY fillsScreenChanged)
    Q_PROPERTY(bool usesRenderContext READ usesRenderContext WRITE setUsesRenderContext NOTIFY renderModeChanged)
    /** mpv can show the picture in a window of its own, with the client's controls above it. */
    Q_PROPERTY(bool nativeWindowPossible READ isNativeWindowPossible NOTIFY renderModeChanged)
    /** Title time up to which the media is in memory; 0 when unknown. */
    Q_PROPERTY(double bufferedUntil READ bufferedUntil NOTIFY bufferedUntilChanged)
    /** Moves subtitles or sound against the picture; positive is later, within ten seconds. */
    Q_PROPERTY(int subtitleOffsetMs READ subtitleOffsetMs WRITE setSubtitleOffsetMs NOTIFY trackTimingChanged)
    Q_PROPERTY(int audioOffsetMs READ audioOffsetMs WRITE setAudioOffsetMs NOTIFY trackTimingChanged)
    /**
     * What holds the picture, or an empty map: `cause` (start, skip, change or stall), `target`
     * (the title time a start or skip goes to), `change` (quality, audio or subtitles), `stage` (the
     * server's preparation stage) and `startedAt` in milliseconds since the epoch.
     */
    Q_PROPERTY(QVariantMap waiting READ waiting NOTIFY waitingChanged)
    /** The stream was interrupted and is on its way again. */
    Q_PROPERTY(bool reconnecting READ isReconnecting NOTIFY waitingChanged)
    /** The server has yet to hear that a stream it encoded has ended; released() says when it has. */
    Q_PROPERTY(bool releasing READ isReleasing NOTIFY released)

public:
    enum class VideoRenderMode {
        NativeWindow,
        RenderContext,
    };
    Q_ENUM(VideoRenderMode)

    explicit VideoPlaybackEngine(QObject *parent = nullptr);
    ~VideoPlaybackEngine() override;

    void setApiClient(core::ApiClient *api);
    void setAuthority(core::PlaybackAuthority *authority);

    void setOutputCapabilities(const OutputCapabilities &capabilities);
    /** Whether the picture fills a screen, which alone lets it change the screen's refresh rate. */
    bool fillsScreen() const { return fillsScreen_; }
    void setFillsScreen(bool fills);
    void setRefreshRateMatchingEnabled(bool enabled);
    bool refreshRateMatchingEnabled() const { return refreshRateMatchingEnabled_; }
    void setRefreshRateRunner(CommandRunner runner);
    void setDisplayId(const QString &displayId);
    QString displayId() const { return displayId_; }
    /** A video that plays goes on in the other output. Without a possible native window it stays in the render context. */
    void setRenderMode(VideoRenderMode mode);
    VideoRenderMode renderMode() const { return renderMode_; }
    void setUsesRenderContext(bool uses) { setRenderMode(uses ? VideoRenderMode::RenderContext : VideoRenderMode::NativeWindow); }
    bool usesRenderContext() const { return renderMode_ == VideoRenderMode::RenderContext; }
    void setNativeWindowPossible(bool possible);
    bool isNativeWindowPossible() const { return nativeWindowPossible_; }
    void setBackendFactory(MpvVideoPlayer::BackendFactory factory) { player_.setBackendFactory(std::move(factory)); }
    void setBackend(std::unique_ptr<MediaBackend> backend) { player_.setBackend(std::move(backend)); }
    void setMpvOptionOverrides(const QMap<QString, QString> &overrides) { mpvOverrides_ = overrides; }
    /** Takes effect from the next start of playback. */
    void setHardwareDecodingEnabled(bool enabled) { hardwareDecoding_ = enabled; }
    void setInputConfPath(const QString &path) { inputConfPath_ = path; }
    void setProgressSender(ViewingProgressReporter::Sender sender) { reporter_.setSender(std::move(sender)); }

    client::VideoPlayback &coreVideo() { return video_; }
    ViewingProgressReporter *progressReporter() { return &reporter_; }
    bool refreshRateSwitched() const { return !activeModeId_.isEmpty(); }

    QString state() const { return core::toQt(client::videoStateName(video_.state())); }
    QString videoId() const { return core::toQt(video_.request().videoId); }
    QString title() const { return core::toQt(video_.request().title); }
    double position() const { return video_.position(); }
    double duration() const { return video_.duration(); }
    bool paused() const { return video_.isPaused(); }
    /** From 0 to 1. */
    double volume() const { return video_.volume(); }
    Q_INVOKABLE void setVolume(double volume);
    QString informationLine() const;
    QString lastInformationLine() const { return lastInformationLine_; }
    QString outputRange() const;
    QString errorMessage() const { return core::toQt(video_.errorMessage()); }
    /** The server's code for a refusal that ended playback, such as `party_no_stream_free`. */
    QString errorReason() const { return core::toQt(video_.errorReason()); }
    QVariantList tracks() const { return player_.tracks(); }
    QString qualityTier() const { return core::toQt(video_.request().qualityTier.value_or(std::string())); }
    QString deliveryKind() const;
    double refreshRateHz() const { return refreshRateHz_; }
    int droppedFrames() const { return player_.droppedFrames(); }

    double bufferedUntil() const { return video_.bufferedUntil(); }
    int subtitleOffsetMs() const { return video_.request().subtitleOffsetMs; }
    void setSubtitleOffsetMs(int milliseconds);
    int audioOffsetMs() const { return video_.request().audioOffsetMs; }
    void setAudioOffsetMs(int milliseconds);
    /** Styles text subtitles: `size` is small, normal or large, `background` a black box behind them. */
    Q_INVOKABLE void setSubtitleAppearance(const QString &size, bool background) { player_.setSubtitleAppearance(size, background); }
    /** Gives subtitles back the look the player had before setSubtitleAppearance(). */
    Q_INVOKABLE void resetSubtitleAppearance() { player_.resetSubtitleAppearance(); }
    /** Lifts subtitles by a share of the picture's height, above what covers its lower edge. */
    Q_INVOKABLE void raiseSubtitles(double share) { player_.raiseSubtitles(share); }
    QVariantMap waiting() const;
    bool isReconnecting() const { return video_.isReconnecting(); }
    /** The position being shown, read from mpv, or the one that a load or seek under way will reach. */
    double playhead() const { return video_.playhead(); }
    /** A load, seek or change of stream has not reached its picture yet. */
    bool isSettling() const { return video_.isSettling(); }
    /** The video should play but waits for data. */
    bool isBuffering() const { return video_.isBuffering(); }
    bool isReleasing() const { return video_.isReleasing(); }
    /** Playback speed with the pitch kept; the next video starts at 1 again. */
    void setSpeed(double speed);

    /** The picture belongs into a render context, and mpv runs, so that one can be made. */
    bool wantsRenderContext() const { return usesRenderContext() && player_.isPrepared(); }
    /**
     * mpv draws into the render context while one is ready, and nowhere before and after. When this returns
     * from false, mpv has left the context, and the owner has freed it if its window draws.
     */
    void setRenderContextReady(bool ready);
    /** These four belong to the thread of the graphics context; it makes and frees one while the main thread waits. */
    bool createRenderContext(mpv_render_param *params);
    bool renderFrame(mpv_render_param *params);
    void reportFlip();
    void destroyRenderContext();

    void play(const VideoPlaybackRequest &request);
    Q_INVOKABLE void playVideo(const QVariantMap &request);
    /** Plays a disc-menu presentation file directly in mpv, without delivery negotiation. */
    void playPresentation(const QUrl &source, bool loop, int sequence);
    Q_INVOKABLE void pause();
    Q_INVOKABLE void resume();
    Q_INVOKABLE void togglePause();
    Q_INVOKABLE void seek(double positionSeconds);
    Q_INVOKABLE void seekRelative(double deltaSeconds);
    Q_INVOKABLE void stop();
    /** For the moment after a sleep, in which no timer ran. */
    void checkDeliveryExpiry();
    Q_INVOKABLE void retry();
    /** Switches the manual quality tier at the current position, preserving pause; empty or auto clears it. */
    Q_INVOKABLE bool selectQualityTier(const QString &qualityTier);
    /** Selects an audio stream in the loaded file by FFmpeg stream index and remembers it for renegotiation. */
    Q_INVOKABLE bool selectAudioTrack(int streamIndex);
    /** Selects a subtitle stream in the loaded file; a negative index turns subtitles off. */
    Q_INVOKABLE bool selectSubtitleTrack(int streamIndex, const QString &key = QString(),
                                         const QStringList &fontKeys = {}, const QString &title = {},
                                         const QString &language = {});
    bool presentationActive() const { return video_.isPresentation(); }
    int presentationSequence() const { return video_.presentationNumber(); }
    bool presentationLoop() const { return video_.presentationLoops(); }
    /** Whether the title is a file on this device, for which the engine asks and tells the server nothing. */
    bool playsLocalFile() const { return video_.playsLocalFile(); }
    /** The loaded file's chapters as mpv lists them, maps of `time` and `title`. */
    QVariantList chapters() const { return player_.chapters(); }

signals:
    void stateChanged();
    void positionChanged();
    void durationChanged();
    void pausedChanged();
    void volumeChanged();
    void informationLineChanged();
    void tracksChanged();
    void qualityTierChanged();
    void deliveryChanged();
    void errorOccurred(const QString &message);
    /** The selected sidecar subtitle could not be shown; playback continues without it. */
    void subtitleFailed(const QString &message);
    void finished();
    void clientMessage(const QString &name, const QStringList &args);
    void refreshRateChanged();
    void fillsScreenChanged();
    void renderModeChanged();
    void renderUpdateRequested();
    /** mpv no longer draws into the render context. Its owner frees it before the picture goes elsewhere. */
    void renderContextLeft();
    void bufferedUntilChanged();
    void trackTimingChanged();
    void waitingChanged();
    void released();
    void presentationEnded(int sequence);
    void presentationFailed(int sequence);
    /** Where a local file was observed to be: `action` is `pause`, also while it plays on, or `end`. */
    void fileProgressed(const QString &downloadId, double positionSeconds, const QString &action);

private:
    enum class Output {
        None,
        NativeWindow,
        RenderContext,
    };

    /** What mpv starts with for the next video, and takes for a change of output. */
    QMap<QString, QString> mpvOptions();
    void updateOutput();
    void setOutput(Output output);
    /** The film is in HDR, and mpv's own window shows it so. */
    bool showsHdr() const;
    void videoChanged(const client::VideoChange &change);
    /** A display is set, and the owner's own options name none. */
    bool choosesScreen() const;
    void restoreRefreshRate();
    void beginRefreshRateSwitch(double videoFrameRate);

    QMetaObject::Connection apiDestroyed_;
    QMetaObject::Connection authorityDestroyed_;
    std::optional<OutputCapabilities> injectedCapabilities_;
    /** Unknown before the first video. */
    std::optional<OutputCapabilities> outputCaps_;
    QString inputConfPath_;
    QMap<QString, QString> mpvOverrides_;
    bool hardwareDecoding_ = true;
    VideoRenderMode renderMode_ = VideoRenderMode::NativeWindow;
    bool nativeWindowPossible_ = true;
    bool renderContextReady_ = false;
    Output output_ = Output::NativeWindow;

    std::unique_ptr<DisplayModeController> displayModeController_;
    QString displayId_;
    bool refreshRateMatchingEnabled_ = true;
    bool fillsScreen_ = false;
    QString activeDisplayId_;
    QString activeModeId_;
    double activeTargetFps_ = 0;
    double refreshRateHz_ = 0;
    /** The frame rate of the open video, 0 when it is unknown. */
    double frameRate_ = 0;
    QString lastInformationLine_;

    ViewingProgressReporter reporter_;
    MpvVideoPlayer player_;
    client::VideoPlayback video_;
    client::Scope scope_;
};

} // namespace baander::playback
