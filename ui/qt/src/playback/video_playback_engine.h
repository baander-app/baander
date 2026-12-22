#pragma once

#include "core/box_config.h"
#include "core/playback_authority.h"
#include "playback/media_backend.h"
#include "playback/media_delivery.h"
#include "playback/display_mode_controller.h"
#include "playback/output_capabilities.h"
#include "playback/stream_signer.h"
#include "playback/subtitle_assets.h"
#include "playback/viewing_progress.h"

#include <QDateTime>
#include <QMap>
#include <QObject>
#include <QPointer>
#include <QString>
#include <QStringList>
#include <QTimer>
#include <QUrl>
#include <QVariantList>
#include <QVariantMap>

#include <functional>
#include <memory>
#include <optional>

class QTemporaryDir;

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
};

/**
 * Negotiates delivery for a video, loads the signed URL in libmpv with its resume start,
 * selects the delivered stream tracks, reports viewing progress, matches the output refresh
 * rate, and renews delivery when a signature expires or an encoded stream ends.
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
    Q_PROPERTY(QString outputRange READ outputRange NOTIFY informationLineChanged)
    Q_PROPERTY(QString errorMessage READ errorMessage NOTIFY stateChanged)
    Q_PROPERTY(QVariantList tracks READ tracks NOTIFY tracksChanged)
    Q_PROPERTY(QString qualityTier READ qualityTier NOTIFY qualityTierChanged)
    Q_PROPERTY(bool sourceQualityAvailable READ sourceQualityAvailable NOTIFY deliveryChanged)
    Q_PROPERTY(QString deliveryKind READ deliveryKind NOTIFY deliveryChanged)
    Q_PROPERTY(double refreshRateHz READ refreshRateHz NOTIFY informationLineChanged)
    Q_PROPERTY(int droppedFrames READ droppedFrames NOTIFY informationLineChanged)
    Q_PROPERTY(VideoRenderMode renderMode READ renderMode WRITE setRenderMode NOTIFY renderModeChanged)
    Q_PROPERTY(bool usesRenderContext READ usesRenderContext NOTIFY renderModeChanged)
    /** Title time up to which the media is in memory; 0 when unknown. */
    Q_PROPERTY(double bufferedUntil READ bufferedUntil NOTIFY bufferedUntilChanged)
    /** Moves subtitles or sound against the picture; positive is later, within ten seconds. */
    Q_PROPERTY(int subtitleOffsetMs READ subtitleOffsetMs WRITE setSubtitleOffsetMs NOTIFY trackTimingChanged)
    Q_PROPERTY(int audioOffsetMs READ audioOffsetMs WRITE setAudioOffsetMs NOTIFY trackTimingChanged)
    /**
     * What holds the picture, or an empty map: `cause` (start, skip, change or stall), `target`
     * (the title time a start or skip goes to), `change` (quality or subtitles), `stage` (the
     * server's preparation stage) and `startedAt` in milliseconds since the epoch.
     */
    Q_PROPERTY(QVariantMap waiting READ waiting NOTIFY waitingChanged)

public:
    enum class VideoRenderMode {
        NativeWindow,
        RenderContext,
    };
    Q_ENUM(VideoRenderMode)

    explicit VideoPlaybackEngine(QObject *parent = nullptr);
    ~VideoPlaybackEngine() override;

    void setApiClient(core::ApiClient *api);
    core::ApiClient *apiClient() const { return api_; }
    /**
     * Asks this authority before the engine plays, pauses or seeks for the viewer. Disc menus and the
     * titles they start play only on this device and ask nobody.
     */
    void setAuthority(core::PlaybackAuthority *authority) { authority_ = authority; }

    void setOutputCapabilities(const OutputCapabilities &capabilities);
    OutputCapabilities outputCapabilities() const { return outputCaps_; }
    void setRefreshRateMatchingEnabled(bool enabled);
    void applyBoxConfig(const core::BoxConfig &config) { setRefreshRateMatchingEnabled(config.refreshRateMatching()); }
    bool refreshRateMatchingEnabled() const { return refreshRateMatchingEnabled_; }
    void setRefreshRateRunner(CommandRunner runner);
    void setDisplayModeController(std::unique_ptr<DisplayModeController> controller);
    DisplayModeController *displayModeController() const { return displayModeController_.get(); }
    void setDisplayId(const QString &displayId);
    QString displayId() const { return displayId_; }
    void setRenderMode(VideoRenderMode mode);
    VideoRenderMode renderMode() const { return renderMode_; }
    bool usesRenderContext() const { return renderMode_ == VideoRenderMode::RenderContext; }
    void setBackendFactory(std::function<std::unique_ptr<MediaBackend>()> factory);
    void setBackend(std::unique_ptr<MediaBackend> backend);
    void setMpvOptionOverrides(const QMap<QString, QString> &overrides);
    /** Takes effect from the next start of playback. */
    void setHardwareDecodingEnabled(bool enabled) { hardwareDecoding_ = enabled; }
    void setInputConfPath(const QString &path) { inputConfPath_ = path; }
    void setClock(std::function<QDateTime()> clock);
    void setProgressSender(ViewingProgressReporter::Sender sender);
    /** Sets how often an active encoded stream renews its session sign of life; tests shorten it. */
    void setEncodedHeartbeatIntervalMs(int milliseconds);

    ViewingProgressReporter *progressReporter() { return &reporter_; }
    const MediaDelivery &delivery() const { return delivery_; }
    QString currentUrl() const { return currentUrl_; }
    QString lastRefreshCommand() const { return lastRefreshCommand_; }
    bool refreshRateSwitched() const { return refreshRateSwitched_; }

    QString state() const { return state_; }
    QString videoId() const { return request_.videoId; }
    QString title() const { return request_.title; }
    double position() const { return position_; }
    double duration() const { return duration_; }
    bool paused() const { return paused_; }
    /** The box's playback volume, 0..1, mapped to mpv's 0..100 volume scale. */
    double volume() const { return volume_; }
    Q_INVOKABLE void setVolume(double volume);
    QString informationLine() const;
    QString outputRange() const;
    QString errorMessage() const { return errorMessage_; }
    /** The server's code for a refusal that ended playback, such as `party_no_stream_free`. */
    QString errorReason() const { return errorReason_; }
    QVariantList tracks() const { return tracks_; }
    QString qualityTier() const { return request_.qualityTier.value_or(QString()); }
    bool sourceQualityAvailable() const { return delivery_.sourceQualityAvailable.value_or(false); }
    QString deliveryKind() const;
    double refreshRateHz() const { return refreshRateHz_; }
    int droppedFrames() const { return droppedFrames_; }
    QString decoderName() const { return decoder_; }

    double bufferedUntil() const { return bufferedUntil_; }
    int subtitleOffsetMs() const { return request_.subtitleOffsetMs; }
    void setSubtitleOffsetMs(int milliseconds);
    int audioOffsetMs() const { return request_.audioOffsetMs; }
    void setAudioOffsetMs(int milliseconds);
    /** Styles text subtitles: `size` is small, normal or large, `background` a black box behind them. */
    Q_INVOKABLE void setSubtitleAppearance(const QString &size, bool background);
    /** Gives subtitles back the look the player had before setSubtitleAppearance(). */
    Q_INVOKABLE void resetSubtitleAppearance();
    QVariantMap waiting() const;
    /** The position being shown, read from mpv, or the one that a load or seek under way will reach. */
    double playhead() const;
    /** A load, seek or change of stream has not reached its picture yet. */
    bool isSettling() const { return wait_ && wait_->cause != QStringLiteral("stall"); }
    /** The video should play but waits for data. */
    bool isBuffering() const { return wait_ && wait_->cause == QStringLiteral("stall"); }
    /** Playback speed with the pitch kept; the next video starts at 1 again. */
    void setSpeed(double speed);

    bool createRenderContext(mpv_render_param *params);
    bool renderFrame(mpv_render_param *params);
    void reportFlip();
    void destroyRenderContext();

    void play(const VideoPlaybackRequest &request);
    /** Begins the wait of a title the caller still looks up; play() continues it. */
    void awaitStart(double position);
    Q_INVOKABLE void playVideo(const QVariantMap &request);
    /** Plays a disc-menu presentation file directly in mpv, without delivery negotiation. */
    void playPresentation(const QUrl &source, bool loop, int sequence);
    Q_INVOKABLE void pause();
    Q_INVOKABLE void resume();
    Q_INVOKABLE void togglePause();
    Q_INVOKABLE void seek(double positionSeconds);
    Q_INVOKABLE void seekRelative(double deltaSeconds);
    Q_INVOKABLE void stop();
    Q_INVOKABLE void checkDeliveryExpiry();
    Q_INVOKABLE void retry();
    /** Switches the manual quality tier at the current position, preserving pause; empty or auto clears it. */
    Q_INVOKABLE bool selectQualityTier(const QString &qualityTier);
    /** Selects an audio stream in the loaded file by FFmpeg stream index and remembers it for renegotiation. */
    Q_INVOKABLE bool selectAudioTrack(int streamIndex);
    /** Selects a subtitle stream in the loaded file; a negative index turns subtitles off. */
    Q_INVOKABLE bool selectSubtitleTrack(int streamIndex, const QString &key = QString(),
                                         const QStringList &fontKeys = {}, const QString &title = {},
                                         const QString &language = {});
    void setSubtitleRetryPolicy(int maxAttempts, int delayMs);
    bool presentationActive() const { return presentationActive_; }
    /** A title of a disc that its menu chose, which plays with the menu's own track choice. */
    bool isDiscTitle() const { return request_.discTitle; }
    int presentationSequence() const { return presentationSequence_; }
    bool presentationLoop() const { return presentationLoop_; }
    /** Whether the title is a file on this device, for which the engine asks and tells the server nothing. */
    bool playsLocalFile() const { return !presentationActive_ && !request_.localFile.isEmpty(); }
    /** The loaded file's chapters as mpv lists them, maps of `time` and `title`. */
    QVariantList chapters() const;

signals:
    void stateChanged();
    void positionChanged();
    void durationChanged();
    void pausedChanged();
    void volumeChanged();
    void informationLineChanged();
    void tracksChanged();
    void qualityTierChanged();
    void qualityTierFallback(const QString &requestedTier);
    void deliveryChanged();
    void errorOccurred(const QString &message);
    /** The selected sidecar subtitle could not be shown; playback continues without it. */
    void subtitleFailed(const QString &message);
    void finished();
    void clientMessage(const QString &name, const QStringList &args);
    void refreshRateChanged();
    void renderModeChanged();
    void renderUpdateRequested();
    void bufferedUntilChanged();
    void trackTimingChanged();
    void waitingChanged();
    void presentationEnded(int sequence);
    void presentationFailed(int sequence);
    /** Where a local file was observed to be: `action` is `pause`, also while it plays on, or `end`. */
    void fileProgressed(const QString &downloadId, double positionSeconds, const QString &action);

private:
    enum class DeliveryPurpose {
        Initial,
        Expiry,
        EncodedEnd,
        /** The viewer changed the quality or the timing of a burned-in subtitle. */
        Change,
    };

    struct Wait
    {
        QString cause;
        QString change;
        QString stage;
        std::optional<double> target;
        qint64 startedAtMs = 0;
    };

    void resetForPlayback();
    void connectBackend();
    /** Observes and configures an initialized backend for the next load. */
    void prepareBackend();
    void negotiateDelivery(DeliveryPurpose purpose);
    void handleDeliveryOutcome(DeliveryPurpose purpose, const MediaDeliveryOutcome &outcome);
    void signAndLoad(const MediaDelivery &delivery, DeliveryPurpose purpose,
                     double position, bool paused);
    void handleEncodedSignResult(const EncodedSignResult &result, int generation, int serial,
                                 int operation, double position, bool paused);
    void pollEncodedSign();
    void scheduleEncodedSignPoll();
    void beginEncodedSeek();
    void startEncodedHeartbeat();
    void sendEncodedHeartbeat();
    void sendEncodedControl(const QString &action, double position);
    void releaseEncodedSession();
    void clearEncodedSignWait();
    void loadUrl(const QString &url, qint64 expiresAtMs, double sourcePosition, double mediaStart,
                 bool paused);
    void applyDisplayScreen();
    void beginRenegotiation(DeliveryPurpose purpose, double position, bool paused);
    void renegotiateAtCursor(DeliveryPurpose purpose);
    void applyTrackTiming();
    void renewBurnedInSubtitle();
    void applySubtitleAppearance();
    void beginWait(const QString &cause, std::optional<double> target = std::nullopt, const QString &change = {});
    void setWaitStage(const QString &stage);
    void endWait();
    void setBufferedUntil(double position);
    void scheduleExpiryCheck();
    void restoreRefreshRate();
    void beginRefreshRateSwitch(double videoFrameRate);
    void applyVolumeToBackend();
    void applyHardwareDecoding(const QMap<QString, QString> &options);
    void applyTrackSelection();
    void startSubtitleForDelivery();
    void startSidecarLoad(const QString &key, const QStringList &fontKeys, const QString &title,
                          const QString &language, const QString &expectedRevision,
                          bool allowRevisionFallback = true);
    void clearSidecarSubtitle(bool removeTracks = true);
    void failSubtitle(const QString &message);
    void applyReadySidecar();
    void refreshBackendDetails();
    void onBackendPosition(double position);
    void onBackendDuration(double duration);
    void onBackendPause(bool paused);
    void onBackendFileLoaded();
    void onBackendPlaybackRestarted();
    void onBackendTracks(const QVariantList &tracks);
    void onBackendEndFile(const QString &reason);
    void onBackendProperty(const QString &name, const QVariant &value);
    void finish(double position);
    /** seek() for a position that is not offered to anybody else. */
    void moveTo(double positionSeconds);
    /** Reports to the server, or with fileProgressed() while a local file plays. */
    ViewingProgressReporter &activeReporter() { return playsLocalFile() ? fileReporter_ : reporter_; }
    void fail(const QString &message, const QString &reason = {});
    /** Whether somebody else has playback and took the intent. */
    bool offered(core::PlaybackIntent::Action action, double value = 0) const;
    void clearExpiryTimer();

    core::ApiClient *api_ = nullptr;
    QPointer<core::PlaybackAuthority> authority_;
    std::optional<OutputCapabilities> injectedCapabilities_;
    OutputCapabilities outputCaps_;
    MpvOutputPlan outputPlan_;
    QString inputConfPath_;
    QMap<QString, QString> mpvOverrides_;
    bool hardwareDecoding_ = true;
    std::function<std::unique_ptr<MediaBackend>()> backendFactory_;
    std::unique_ptr<MediaBackend> backend_;
    bool backendConnected_ = false;
    bool backendPrepared_ = false;

    VideoPlaybackRequest request_;
    QString requestId_;
    QString state_ = QStringLiteral("idle");
    QString errorMessage_;
    QString errorReason_;
    double position_ = 0;
    double duration_ = 0;
    double mediaStart_ = 0;
    bool durationFromSource_ = false;
    bool paused_ = false;
    double speed_ = 1.0;
    double volume_ = 1.0;
    QVariantList tracks_;
    QString decoder_;
    int droppedFrames_ = 0;
    double refreshRateHz_ = 0;
    QString lastRefreshCommand_;

    MediaDelivery delivery_;
    QString currentUrl_;
    qint64 urlExpiresAtMs_ = 0;
    QTimer expiryTimer_;
    QTimer encodedSignTimer_;
    QTimer encodedHeartbeatTimer_;
    int encodedHeartbeatIntervalMs_ = 30000;
    std::function<QDateTime()> clock_;
    ViewingProgressReporter reporter_;
    ViewingProgressReporter fileReporter_;
    std::unique_ptr<DisplayModeController> displayModeController_;
    QString displayId_;
    bool refreshRateMatchingEnabled_ = true;
    bool refreshRateSwitched_ = false;
    QString activeDisplayId_;
    QString activeModeId_;
    double activeTargetFps_ = 0;
    VideoRenderMode renderMode_ = VideoRenderMode::NativeWindow;
    bool refreshObservedFromMpv_ = false;
    double lastFrameRate_ = 0;
    double bufferedUntil_ = 0;
    // The offset the current stream was asked for, which a burned-in subtitle is stuck with.
    int negotiatedSubtitleOffsetMs_ = 0;
    // mpv properties of the chosen appearance, and the values they replaced.
    QMap<QString, QString> subtitleStyle_;
    QMap<QString, QString> ownSubtitleStyle_;
    std::optional<Wait> wait_;

    int generation_ = 0;
    int negotiationSerial_ = 0;
    bool negotiationInFlight_ = false;
    bool renegotiating_ = false;
    DeliveryPurpose pendingPurpose_ = DeliveryPurpose::Initial;
    double pendingResumePosition_ = 0;
    bool pendingResumePaused_ = false;
    /** Where the current file was loaded, and how many files in a row ended there without playing on. */
    double loadedAt_ = 0;
    int barrenLoads_ = 0;
    bool trackSelectionPending_ = false;
    bool stopping_ = false;
    QStringList encodedJobIds_;
    QString encodedSessionId_;
    QString encodedRenditionSet_;
    std::optional<EncodedSignRequest> encodedSignRequest_;
    qint64 encodedReadyDeadlineMs_ = 0;
    double encodedWaitPosition_ = 0;
    bool encodedWaitPaused_ = false;
    bool encodedSignInFlight_ = false;
    int encodedOperationSerial_ = 0;
    bool encodedSeekPending_ = false;
    bool encodedSeekControlInFlight_ = false;
    double encodedSeekSentPosition_ = 0;
    bool holdBackendPaused_ = false;

    bool presentationActive_ = false;
    int presentationSequence_ = 0;
    bool presentationLoop_ = false;
    bool mediaFileLoaded_ = false;
    std::unique_ptr<SubtitleAssetLoader> subtitleLoader_;
    std::unique_ptr<QTemporaryDir> sidecarDir_;
    int sidecarSerial_ = 0;
    bool sidecarLoaded_ = false;
    bool sidecarReadyToApply_ = false;
    QString sidecarKey_;
    QString sidecarTitle_;
    QString sidecarLanguage_;
    QString sidecarPath_;
    QString readySidecarPath_;
    QString readySidecarFontsDir_;
};

} // namespace baander::playback
