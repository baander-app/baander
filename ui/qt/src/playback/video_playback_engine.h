#pragma once

#include "core/box_config.h"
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
    void setAutoRenegotiateOnEncodedEnd(bool enabled) { renegotiateOnEncodedEnd_ = enabled; }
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
    QVariantList tracks() const { return tracks_; }
    QString qualityTier() const { return request_.qualityTier.value_or(QString()); }
    bool sourceQualityAvailable() const { return delivery_.sourceQualityAvailable.value_or(false); }
    QString deliveryKind() const;
    double refreshRateHz() const { return refreshRateHz_; }
    int droppedFrames() const { return droppedFrames_; }
    QString decoderName() const { return decoder_; }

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
    int presentationSequence() const { return presentationSequence_; }
    bool presentationLoop() const { return presentationLoop_; }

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
    void presentationEnded(int sequence);
    void presentationFailed(int sequence);

private:
    enum class DeliveryPurpose {
        Initial,
        Expiry,
        EncodedEnd,
        Quality,
    };

    void resetForPlayback();
    void connectBackend();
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
    void onBackendTracks(const QVariantList &tracks);
    void onBackendEndFile(const QString &reason);
    void onBackendProperty(const QString &name, const QVariant &value);
    void fail(const QString &message);
    void clearExpiryTimer();

    core::ApiClient *api_ = nullptr;
    std::optional<OutputCapabilities> injectedCapabilities_;
    OutputCapabilities outputCaps_;
    MpvOutputPlan outputPlan_;
    QString inputConfPath_;
    QMap<QString, QString> mpvOverrides_;
    bool hardwareDecoding_ = true;
    std::function<std::unique_ptr<MediaBackend>()> backendFactory_;
    std::unique_ptr<MediaBackend> backend_;
    bool backendConnected_ = false;

    VideoPlaybackRequest request_;
    QString requestId_;
    QString state_ = QStringLiteral("idle");
    QString errorMessage_;
    double position_ = 0;
    double duration_ = 0;
    double mediaStart_ = 0;
    bool durationFromSource_ = false;
    bool paused_ = false;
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

    int generation_ = 0;
    int negotiationSerial_ = 0;
    bool negotiationInFlight_ = false;
    bool renegotiating_ = false;
    DeliveryPurpose pendingPurpose_ = DeliveryPurpose::Initial;
    double pendingResumePosition_ = 0;
    bool pendingResumePaused_ = false;
    bool renegotiateOnEncodedEnd_ = true;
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
