#pragma once

#include "core/active_member.h"
#include "core/api_client.h"
#include "core/catalog_detail_model.h"
#include "core/catalog_grid_model.h"
#include "core/catalog_home_model.h"
#include "core/catalog_search_model.h"
#include "core/box_config.h"
#include "core/device_flow.h"
#include "core/file_key_store.h"
#include "core/key_storage.h"
#include "core/lyrics_model.h"
#include "core/member_live_sessions.h"
#include "core/member_manager.h"
#include "core/member_picker_model.h"
#include "core/member_settings_model.h"
#include "core/member_store.h"
#include "core/party_client.h"
#include "core/pin_service.h"
#include "core/pin_store.h"
#include "core/playback_authority.h"
#include "core/playback_queue.h"
#include "core/playback_session_client.h"
#include "core/send_arbitrator.h"
#include "core/song_lookup.h"
#include "core/tpm_key_store.h"
#include "core/viewing_client.h"
#include "core/viewing_model.h"
#include "core/watch_together.h"
#include "core/watch_together_access.h"
#include "core/watch_together_reporter.h"
#include "input/input_manager.h"
#include "playback/disc_menu_client.h"
#include "playback/media_backend.h"
#include "playback/music_engine.h"
#include "playback/party_sync.h"
#include "playback/video_playback_engine.h"
#include "playback/video_player_session.h"

#include <QHash>
#include <QObject>
#include <QPointer>
#include <QString>
#include <QStringList>
#include <QUrl>
#include <QVariantList>
#include <QVariantMap>

#include <functional>
#include <memory>
#include <optional>

namespace baander::core {
class MemberLiveSession;
}

namespace baander::playback {
struct VideoPlaybackRequest;
}

namespace baander::app {

class EnginePartyPlayer;
class EnginePlaybackAdapter;

/** Construction options for the client shell; production uses the box configuration and defaults. */
struct AppOptions
{
    QString dataDirectory;
    /** Where the desktop account keeps its device ID; `desktop` below `dataDirectory` by default. */
    QString desktopDataDirectory;
    QUrl serverBaseUrl;
    QString deviceName;
    QString boxConfigPath;
    QString deviceId;
    QUrl webSocketUrl;
    bool refreshRateMatching = true;
    double deviceFlowTimeScale = 1.0;
    std::function<core::TpmProbeResult()> tpmProbe;
    std::function<std::unique_ptr<playback::MediaBackend>()> musicBackendFactory;
    std::function<std::unique_ptr<playback::MediaBackend>()> videoBackendFactory;
    QString loudnessCachePath;
    /** The mpv audio driver for music, whose devices are the outputs to choose from; the system's by default. */
    QString audioDriver = defaultAudioDriver();
    QString cecDevicePath;
    QString cecPhysicalAddress;
    std::function<std::unique_ptr<input::CecDevice>()> cecDeviceFactory;
    std::function<std::unique_ptr<input::GamepadSource>()> gamepadSourceFactory;

    static QString defaultAudioDriver();
    static AppOptions fromBoxConfig(const core::BoxConfig &config, const QString &dataDirectory = {});
};

/**
 * The application controller: owns the member lifecycle, live sockets and endpoints, send
 * arbitration and watching-together group, the active member's catalog and viewing clients,
 * and the music and video engines driven by both the screens and remote sends.
 */
class AppController : public QObject
{
    Q_OBJECT

    Q_PROPERTY(QString route READ route NOTIFY routeChanged)
    Q_PROPERTY(QString serverBaseUrl READ serverBaseUrl NOTIFY routeChanged)
    Q_PROPERTY(QString serverSetupErrorMessage READ serverSetupErrorMessage NOTIFY serverSetupChanged)
    Q_PROPERTY(QString signInState READ signInState NOTIFY signInChanged)
    Q_PROPERTY(QString userCode READ userCode NOTIFY signInChanged)
    Q_PROPERTY(QString verificationUri READ verificationUri NOTIFY signInChanged)
    Q_PROPERTY(QString verificationUriComplete READ verificationUriComplete NOTIFY signInChanged)
    Q_PROPERTY(QVariantList qrMatrix READ qrMatrix NOTIFY signInChanged)
    Q_PROPERTY(QString signInErrorMessage READ signInErrorMessage NOTIFY signInChanged)
    Q_PROPERTY(QString noticeMessage READ noticeMessage NOTIFY signInChanged)
    Q_PROPERTY(QString mismatchDisplayName READ mismatchDisplayName NOTIFY signInChanged)

    Q_PROPERTY(QVariantList pickerEntries READ pickerEntries NOTIFY pickerEntriesChanged)
    Q_PROPERTY(QString activeMemberId READ activeMemberId NOTIFY activeMemberIdChanged)
    Q_PROPERTY(QString keyStorageSummary READ keyStorageSummary NOTIFY membersChanged)
    Q_PROPERTY(QVariantList shellMembers READ shellMembers NOTIFY membersChanged)
    Q_PROPERTY(QObject *sendArbitrator READ sendArbitratorObject CONSTANT)

    Q_PROPERTY(QVariantMap settingsMember READ settingsMember NOTIFY memberSettingsChanged)
    Q_PROPERTY(bool settingsHasPin READ settingsHasPin NOTIFY memberSettingsChanged)
    Q_PROPERTY(QString settingsKeyStorageSummary READ settingsKeyStorageSummary NOTIFY memberSettingsChanged)
    Q_PROPERTY(QString settingsKeyStorageBackend READ settingsKeyStorageBackend NOTIFY memberSettingsChanged)
    Q_PROPERTY(QString settingsErrorMessage READ settingsErrorMessage NOTIFY memberSettingsChanged)
    Q_PROPERTY(QString settingsStatusMessage READ settingsStatusMessage NOTIFY memberSettingsChanged)
    Q_PROPERTY(bool settingsClearingPin READ settingsClearingPin NOTIFY memberSettingsChanged)
    Q_PROPERTY(bool pinApprovalActive READ pinApprovalActive NOTIFY pinApprovalChanged)
    Q_PROPERTY(bool boxRefreshRateMatching READ boxRefreshRateMatching NOTIFY boxSettingsChanged)
    Q_PROPERTY(QString boxKeyStorageSummary READ boxKeyStorageSummary NOTIFY boxSettingsChanged)
    Q_PROPERTY(QString boxKeyStorageBackend READ boxKeyStorageBackend NOTIFY boxSettingsChanged)
    Q_PROPERTY(QString boxServerUrl READ boxServerUrl NOTIFY boxSettingsChanged)
    Q_PROPERTY(QString boxConfigPath READ boxConfigPath NOTIFY boxSettingsChanged)
    Q_PROPERTY(QString boxSettingsStatusMessage READ boxSettingsStatusMessage NOTIFY boxSettingsChanged)

    Q_PROPERTY(QObject *homeModel READ homeModelObject CONSTANT)
    Q_PROPERTY(QObject *gridModel READ gridModelObject CONSTANT)
    Q_PROPERTY(QObject *detailModel READ detailModelObject CONSTANT)
    Q_PROPERTY(QObject *searchModel READ searchModelObject CONSTANT)
    Q_PROPERTY(QObject *playbackQueue READ playbackQueueObject CONSTANT)
    Q_PROPERTY(QObject *musicEngine READ musicEngineObject CONSTANT)
    Q_PROPERTY(QObject *lyricsModel READ lyricsModelObject CONSTANT)
    Q_PROPERTY(QObject *videoEngine READ videoEngineObject CONSTANT)
    Q_PROPERTY(QObject *videoSession READ videoSessionObject CONSTANT)
    Q_PROPERTY(QObject *discMenu READ discMenuObject CONSTANT)
    /** The desktop account's playback destinations and what another device plays. */
    Q_PROPERTY(QObject *playbackSession READ playbackSessionObject CONSTANT)
    /** The desktop account's party and what this device plays of it, a baander::playback::PartyPlayback. */
    Q_PROPERTY(QObject *party READ partyObject CONSTANT)
    Q_PROPERTY(bool musicPlaying READ musicPlaying NOTIFY musicPlayingChanged)

    Q_PROPERTY(QVariantList movieContinueWatching READ movieContinueWatching NOTIFY viewingChanged)
    Q_PROPERTY(QVariantList tvContinueWatching READ tvContinueWatching NOTIFY viewingChanged)
    Q_PROPERTY(QVariantList upNext READ upNext NOTIFY viewingChanged)
    Q_PROPERTY(bool moviesLoading READ moviesLoading NOTIFY viewingChanged)
    Q_PROPERTY(bool moviesUnreachable READ moviesUnreachable NOTIFY viewingChanged)
    Q_PROPERTY(QString moviesError READ moviesError NOTIFY viewingChanged)
    Q_PROPERTY(bool tvLoading READ tvLoading NOTIFY viewingChanged)
    Q_PROPERTY(bool tvUnreachable READ tvUnreachable NOTIFY viewingChanged)
    Q_PROPERTY(QString tvError READ tvError NOTIFY viewingChanged)
    Q_PROPERTY(QVariantList movies READ movies NOTIFY viewingChanged)
    Q_PROPERTY(bool moviesGridLoading READ moviesGridLoading NOTIFY viewingChanged)
    Q_PROPERTY(bool moviesGridUnreachable READ moviesGridUnreachable NOTIFY viewingChanged)
    Q_PROPERTY(QString moviesGridError READ moviesGridError NOTIFY viewingChanged)
    Q_PROPERTY(QVariantList series READ series NOTIFY viewingChanged)
    Q_PROPERTY(bool seriesGridLoading READ seriesGridLoading NOTIFY viewingChanged)
    Q_PROPERTY(bool seriesGridUnreachable READ seriesGridUnreachable NOTIFY viewingChanged)
    Q_PROPERTY(QString seriesGridError READ seriesGridError NOTIFY viewingChanged)
    Q_PROPERTY(QVariantMap movieDetail READ movieDetail NOTIFY viewingChanged)
    Q_PROPERTY(QVariantList movieCredits READ movieCredits NOTIFY viewingChanged)
    Q_PROPERTY(QVariantMap movieViewing READ movieViewing NOTIFY viewingChanged)
    Q_PROPERTY(bool movieDetailLoading READ movieDetailLoading NOTIFY viewingChanged)
    Q_PROPERTY(bool movieDetailUnreachable READ movieDetailUnreachable NOTIFY viewingChanged)
    Q_PROPERTY(QString movieDetailError READ movieDetailError NOTIFY viewingChanged)
    Q_PROPERTY(QVariantMap seriesDetail READ seriesDetail NOTIFY viewingChanged)
    Q_PROPERTY(QVariantList seriesEpisodes READ seriesEpisodes NOTIFY viewingChanged)
    Q_PROPERTY(QVariantList seriesCredits READ seriesCredits NOTIFY viewingChanged)
    Q_PROPERTY(QVariantMap seriesNextEpisode READ seriesNextEpisode NOTIFY viewingChanged)
    Q_PROPERTY(QString seriesNextEpisodeId READ seriesNextEpisodeId NOTIFY viewingChanged)
    Q_PROPERTY(bool seriesDetailLoading READ seriesDetailLoading NOTIFY viewingChanged)
    Q_PROPERTY(bool seriesDetailUnreachable READ seriesDetailUnreachable NOTIFY viewingChanged)
    Q_PROPERTY(QString seriesDetailError READ seriesDetailError NOTIFY viewingChanged)
    Q_PROPERTY(QVariantList creditExcludedMembers READ creditExcludedMembers NOTIFY creditWarningChanged)
    Q_PROPERTY(QString creditWarning READ creditWarning NOTIFY creditWarningChanged)

    Q_PROPERTY(bool playerOpen READ playerOpen NOTIFY playerOpenChanged)
    Q_PROPERTY(QString playerTitle READ playerTitle NOTIFY playerOpenChanged)
    Q_PROPERTY(QString videoError READ videoError NOTIFY videoErrorChanged)
    Q_PROPERTY(QString playbackCreditWarning READ playbackCreditWarning NOTIFY creditWarningChanged)
    Q_PROPERTY(bool railPinPromptOpen READ railPinPromptOpen NOTIFY railPinChanged)
    Q_PROPERTY(QString railPinMemberName READ railPinMemberName NOTIFY railPinChanged)
    Q_PROPERTY(QString railPinErrorMessage READ railPinErrorMessage NOTIFY railPinChanged)
    Q_PROPERTY(int railPinLockedForSeconds READ railPinLockedForSeconds NOTIFY railPinChanged)
    Q_PROPERTY(bool shuttingDown READ shuttingDown NOTIFY shutdownChanged)
    Q_PROPERTY(bool shutdownComplete READ shutdownComplete NOTIFY shutdownChanged)

public:
    explicit AppController(const AppOptions &options, QObject *parent = nullptr);
    ~AppController() override;

    QString route() const { return route_; }
    QString serverBaseUrl() const;
    QString serverSetupErrorMessage() const { return serverSetupErrorMessage_; }
    QString signInState() const;
    QString userCode() const;
    QString verificationUri() const;
    QString verificationUriComplete() const;
    QVariantList qrMatrix() const;
    QString signInErrorMessage() const;
    QString noticeMessage() const;
    QString mismatchDisplayName() const;

    QVariantList pickerEntries() const;
    QString activeMemberId() const;
    QString keyStorageSummary() const;
    QVariantList shellMembers() const;
    QObject *sendArbitratorObject() { return &sendArbitrator_; }

    QVariantMap settingsMember() const;
    bool settingsHasPin() const;
    QString settingsKeyStorageSummary() const;
    QString settingsKeyStorageBackend() const;
    QString settingsErrorMessage() const;
    QString settingsStatusMessage() const { return settingsStatusMessage_; }
    bool settingsClearingPin() const;
    bool pinApprovalActive() const { return pinApprovalActive_; }

    bool boxRefreshRateMatching() const { return boxRefreshRateMatching_; }
    QString boxKeyStorageSummary() const;
    QString boxKeyStorageBackend() const;
    QString boxServerUrl() const { return boxServerUrl_; }
    QString boxConfigPath() const;
    QString boxSettingsStatusMessage() const { return boxSettingsStatusMessage_; }

    QObject *homeModelObject() { return &homeModel_; }
    QObject *gridModelObject() { return &gridModel_; }
    QObject *detailModelObject() { return &detailModel_; }
    QObject *searchModelObject() { return &searchModel_; }
    QObject *playbackQueueObject() { return &playbackQueue_; }
    QObject *musicEngineObject() { return &musicEngine_; }
    QObject *lyricsModelObject() { return &lyricsModel_; }
    QObject *videoEngineObject() { return &videoEngine_; }
    QObject *videoSessionObject() { return &playerSession_; }
    QObject *playbackSessionObject() { return playbackSession_.get(); }
    QObject *partyObject() { return party_.get(); }
    QObject *discMenuObject() { return &discMenu_; }
    bool musicPlaying() const;

    QVariantList movieContinueWatching() const { return movieContinueWatching_; }
    QVariantList tvContinueWatching() const { return tvContinueWatching_; }
    QVariantList upNext() const { return upNext_; }
    bool moviesLoading() const { return moviesLoading_; }
    bool moviesUnreachable() const { return moviesUnreachable_; }
    QString moviesError() const { return moviesError_; }
    bool tvLoading() const { return tvLoading_; }
    bool tvUnreachable() const { return tvUnreachable_; }
    QString tvError() const { return tvError_; }
    QVariantList movies() const { return movies_; }
    bool moviesGridLoading() const { return moviesGridLoading_; }
    bool moviesGridUnreachable() const { return moviesGridUnreachable_; }
    QString moviesGridError() const { return moviesGridError_; }
    QVariantList series() const { return series_; }
    bool seriesGridLoading() const { return seriesGridLoading_; }
    bool seriesGridUnreachable() const { return seriesGridUnreachable_; }
    QString seriesGridError() const { return seriesGridError_; }
    QVariantMap movieDetail() const { return movieDetail_; }
    QVariantList movieCredits() const { return movieCredits_; }
    QVariantMap movieViewing() const { return movieViewing_; }
    bool movieDetailLoading() const { return movieDetailLoading_; }
    bool movieDetailUnreachable() const { return movieDetailUnreachable_; }
    QString movieDetailError() const { return movieDetailError_; }
    QVariantMap seriesDetail() const { return seriesDetail_; }
    QVariantList seriesEpisodes() const { return seriesEpisodes_; }
    QVariantList seriesCredits() const { return seriesCredits_; }
    QVariantMap seriesNextEpisode() const { return seriesNextEpisode_; }
    QString seriesNextEpisodeId() const { return seriesNextEpisodeId_; }
    bool seriesDetailLoading() const { return seriesDetailLoading_; }
    bool seriesDetailUnreachable() const { return seriesDetailUnreachable_; }
    QString seriesDetailError() const { return seriesDetailError_; }
    QVariantList creditExcludedMembers() const { return creditExcludedMembers_; }
    QString creditWarning() const { return creditWarning_; }

    bool playerOpen() const { return playerOpen_; }
    QString playerTitle() const { return playerTitle_; }
    QString videoError() const { return videoError_; }
    QString playbackCreditWarning() const { return playbackCreditWarning_; }
    bool railPinPromptOpen() const { return railPinPromptOpen_; }
    QString railPinMemberName() const { return railPinMemberName_; }
    QString railPinErrorMessage() const { return railPinErrorMessage_; }
    int railPinLockedForSeconds() const { return railPinLockedForSeconds_; }
    bool shuttingDown() const { return shuttingDown_; }
    bool shutdownComplete() const { return shutdownComplete_; }

    // QML entry points.
    Q_INVOKABLE bool saveServerUrl(const QString &text);
    Q_INVOKABLE void retrySignIn();
    Q_INVOKABLE void addMemberRequested();
    Q_INVOKABLE void startReapproval(const QString &memberId);
    Q_INVOKABLE void submitPickerPin(const QString &memberId, const QString &pin);
    Q_INVOKABLE void activateMember(const QString &memberId);
    Q_INVOKABLE void chooseShellMember(const QString &memberId);
    Q_INVOKABLE void startWatchTogether(const QVariantList &memberIds, const QString &starterId);
    Q_INVOKABLE void openMemberSettings(const QString &memberId);
    Q_INVOKABLE void closeMemberSettings();
    Q_INVOKABLE void setMemberPin(const QString &pin);
    Q_INVOKABLE void changeMemberPin(const QString &currentPin, const QString &newPin);
    Q_INVOKABLE void clearMemberPin();
    Q_INVOKABLE void cancelPinApproval();
    Q_INVOKABLE void openBoxSettings();
    Q_INVOKABLE void closeBoxSettings();
    Q_INVOKABLE void setBoxRefreshRateMatching(bool enabled);
    Q_INVOKABLE void toggleBoxRefreshRateMatching();

    Q_INVOKABLE void openMovieDetail(const QString &publicId);
    Q_INVOKABLE void reloadMovieDetail();
    Q_INVOKABLE void openSeriesDetail(const QString &publicId);
    Q_INVOKABLE void reloadSeriesDetail();
    Q_INVOKABLE void refreshMoviesHome();
    Q_INVOKABLE void refreshTvHome();
    Q_INVOKABLE void refreshMovies();
    Q_INVOKABLE void refreshSeries();
    Q_INVOKABLE void refreshViewing();
    Q_INVOKABLE void playMovieVideo(const QString &videoId, double startSeconds);
    Q_INVOKABLE void playEpisodeVideo(const QString &videoId, double startSeconds);
    Q_INVOKABLE void playViewingItem(const QVariantMap &item);
    /** Plays the file of a finished entry of DesktopDownloads, which needs neither a server nor an account. */
    Q_INVOKABLE void playDownload(const QVariantMap &download);
    /**
     * Opens the menu of a disc version. The request names the film as playViewingItem does, with
     * positionSeconds as the place its own playback resumes at. Its extras list pairs a videoId
     * with the titleId an extra records progress under, for titles the menu starts that are not
     * the film, and its format is the disc's, dvd or bluray.
     */
    Q_INVOKABLE void openDiscMenu(const QVariantMap &request);
    /** Leaves a disc menu that failed and plays the film it was opened for. */
    Q_INVOKABLE void playDiscFeature();
    Q_INVOKABLE void requestLeavePlayer();
    Q_INVOKABLE void retryVideoPlayback();
    Q_INVOKABLE void submitRailPin(const QString &pin);
    Q_INVOKABLE void cancelRailPin();

    /**
     * Supplies the signed-in desktop session's API client, which the engines use in desktop mode, the
     * account this device keeps the music queue for, the account's live socket, and its user ID, which
     * names the account among a party's members.
     */
    void setDesktopSession(core::ApiClient *api, const QString &account = {}, core::LiveSocket *socket = nullptr,
                           const QString &userId = {});
    /** The desktop account's live session ended without its socket reporting it. */
    void handleDesktopSessionEnded();

    /**
     * Chooses whose account the shared engines use: the signed-in desktop session, or the active
     * TV member. A change stops playback, because media and progress belong to one account.
     */
    void setDesktopMode(bool desktop);
    bool desktopMode() const { return desktopMode_; }

    void shutdown();

    // Test and composition accessors.
    core::DeviceFlow &deviceFlow() { return deviceFlow_; }
    core::MemberStore &memberStore() { return memberStore_; }
    core::PinStore &pinStore() { return pinStore_; }
    core::KeyStorage &keyStorage() { return keyStorage_; }
    core::MemberLiveSessions &liveSessions() { return liveSessions_; }
    core::ActiveMember &activeMember() { return activeMember_; }
    core::MemberPickerModel &pickerModel() { return pickerModel_; }
    core::MemberSettingsModel &settingsModel() { return settingsModel_; }
    core::SendArbitrator &sendArbitrator() { return sendArbitrator_; }
    core::WatchTogether &watchTogether() { return watchTogether_; }
    core::WatchTogetherAccess &watchTogetherAccess() { return accessChecks_; }
    core::WatchTogetherReporter &watchTogetherReporter() { return togetherReporter_; }
    core::PlaybackQueue &playbackQueue() { return playbackQueue_; }
    core::CatalogHomeModel &homeModel() { return homeModel_; }
    core::CatalogGridModel &gridModel() { return gridModel_; }
    core::CatalogDetailModel &detailModel() { return detailModel_; }
    core::CatalogSearchModel &searchModel() { return searchModel_; }
    core::LyricsModel &lyricsModel() { return lyricsModel_; }
    playback::MusicEngine &musicEngine() { return musicEngine_; }
    playback::VideoPlaybackEngine &videoEngine() { return videoEngine_; }
    playback::VideoPlayerSession &videoSession() { return playerSession_; }
    playback::DiscMenuClient &discMenu() { return discMenu_; }
    EnginePlaybackAdapter &playbackAdapter() { return *adapter_; }
    core::PlaybackAuthority &playbackAuthority() { return authority_; }
    core::PlaybackSessionClient &playbackSession() { return *playbackSession_; }
    playback::PartyPlayback &party() { return *party_; }
    input::InputManager &inputManager() { return *input_; }
    const AppOptions &options() const { return options_; }

signals:
    void routeChanged();
    void serverSetupChanged();
    void signInChanged();
    void pickerEntriesChanged();
    void membersChanged();
    void activeMemberIdChanged();
    void pickerPinResult(bool ok, const QString &message, int attemptsRemaining, int lockedForSeconds);
    void memberSettingsChanged();
    void memberSettingsPinResult(bool ok, const QString &message, int attemptsRemaining, int lockedForSeconds);
    void pinApprovalChanged();
    void boxSettingsChanged();
    void memberSignedIn(const QString &memberId);
    void memberSwitchFinished(bool ok, const QString &error);
    void musicPlayingChanged();
    void viewingChanged();
    void creditWarningChanged();
    void playerOpenChanged();
    void videoErrorChanged();
    void railPinChanged();
    void nowPlayingRequested();
    void wakeRequested();
    void shutdownChanged();
    void shutdownFinished();

private:
    bool serverConfigured() const;
    void startInitialRoute();
    void computeRoute();
    void setRoute(const QString &route);
    void handleDeviceFlowChanged();
    void beginNewMemberSignIn();
    void onActiveMemberChanged();
    void attachLiveSession(const QString &memberId);
    void bindActiveMemberClient(const QString &memberId);
    void sendViewingProgress(const QString &videoId, const QJsonObject &body,
                             std::function<void(bool ok, const QString &error)> done);
    void resetPlaybackForMemberSwitch();
    void refreshViewingAll();
    void clearViewingData();
    void clearViewingDetail();
    void updateMusicPlaying();
    void updateWatchTogetherPlaybackActive();
    void ensureAccess(const QString &titleKind, const QString &titleId,
                      std::function<void(const QVariantList &excludedMembers, const QStringList &excludedIds,
                                         const QString &warning)> callback);
    void clearCreditWarning();
    void applyAccessResult(const core::WatchTogetherAccess::Result &result, const QString &key,
                           const QStringList &memberIds);
    void startVideoPlayback(playback::VideoPlaybackRequest request, bool discMenu = false);
    void startAfterAccessCheck(const playback::VideoPlaybackRequest &request, bool discMenu = false);
    void finishLeavePlayer();
    playback::VideoPlaybackRequest buildVideoRequest(const QString &videoId, const QString &titleKind,
                                                     const QString &titleId, const QString &title,
                                                     double startSeconds) const;
    std::optional<playback::VideoPlaybackRequest> viewingItemRequest(const QVariantMap &item) const;
    bool videoHasDiscMenu(const QString &videoId) const;
    void setPlayerOpen(bool open);
    void setVideoError(const QString &message);
    void setCreditWarning(const QVariantList &excluded, const QString &warning);
    void connectPlaybackSession();
    void connectParty();
    /** Starts what the listener asked for before another device let playback go. */
    void playIntent(const core::PlaybackIntent &intent);
    void onDiscMenuTitle(const playback::VideoPlaybackRequest &request);
    core::ApiClient *apiForMember(const QString &memberId) const;

    AppOptions options_;

    core::FileKeyStore fileKeys_;
    core::TpmKeyStore tpmKeys_;
    std::unique_ptr<core::KeyStore> platformKeys_;
    core::KeyStorage keyStorage_;
    core::MemberStore memberStore_;
    core::PinStore pinStore_;
    core::MemberManager memberManager_;
    core::ApiClient flowApi_;
    core::DeviceFlow deviceFlow_;
    core::PinService pinService_;
    core::MemberLiveSessions liveSessions_;
    core::ActiveMember activeMember_;
    core::MemberPickerModel pickerModel_;
    core::MemberSettingsModel settingsModel_;
    core::SendArbitrator sendArbitrator_;
    core::WatchTogether watchTogether_;
    core::WatchTogetherAccess accessChecks_;
    core::WatchTogetherReporter togetherReporter_;
    core::PlaybackQueue playbackQueue_;
    core::CatalogHomeModel homeModel_;
    core::CatalogGridModel gridModel_;
    core::CatalogDetailModel detailModel_;
    core::CatalogSearchModel searchModel_;
    core::LyricsModel lyricsModel_;
    playback::MusicEngine musicEngine_;
    playback::VideoPlaybackEngine videoEngine_;
    playback::VideoPlayerSession playerSession_;
    playback::DiscMenuClient discMenu_;
    core::PlaybackAuthority authority_;
    core::SongLookup songLookup_;
    std::unique_ptr<EnginePlaybackAdapter> adapter_;
    std::unique_ptr<core::GatedPlaybackAdapter> tvAdapter_;
    std::unique_ptr<core::PlaybackSessionClient> playbackSession_;
    core::PartyClient partyClient_;
    std::unique_ptr<EnginePartyPlayer> partyPlayer_;
    std::unique_ptr<playback::PartyPlayback> party_;
    std::unique_ptr<core::ViewingClient> viewingClient_;
    std::unique_ptr<input::InputManager> input_;

    QPointer<core::ApiClient> activeApi_;
    QPointer<core::ApiClient> desktopApi_;
    QString desktopAccount_;
    QString desktopUserId_;
    QPointer<core::LiveSocket> desktopSocket_;
    bool desktopMode_ = false;
    QString route_ = QStringLiteral("signIn");
    QString returnRoute_;
    QString settingsMemberId_;
    QString settingsStatusMessage_;
    bool boxRefreshRateMatching_ = true;
    QString boxServerUrl_;
    QString boxSettingsStatusMessage_;
    QString serverSetupErrorMessage_;
    bool liveSessionsStarted_ = false;
    bool explicitSignIn_ = false;
    bool pinApprovalActive_ = false;
    bool shuttingDown_ = false;
    bool shutdownComplete_ = false;
    QString lastDeviceFlowState_;

    QVariantList movieContinueWatching_;
    QVariantList tvContinueWatching_;
    QVariantList upNext_;
    QList<core::ViewingItem> upNextItems_;
    bool moviesLoading_ = false;
    bool moviesUnreachable_ = false;
    QString moviesError_;
    bool tvLoading_ = false;
    bool tvUnreachable_ = false;
    QString tvError_;
    QVariantList movies_;
    QList<core::Movie> movieItems_;
    bool moviesGridLoading_ = false;
    bool moviesGridUnreachable_ = false;
    QString moviesGridError_;
    QVariantList series_;
    QList<core::Series> seriesItems_;
    bool seriesGridLoading_ = false;
    bool seriesGridUnreachable_ = false;
    QString seriesGridError_;
    QVariantMap movieDetail_;
    QVariantList movieCredits_;
    QVariantMap movieViewing_;
    bool movieDetailLoading_ = false;
    bool movieDetailUnreachable_ = false;
    QString movieDetailError_;
    QString currentMovieId_;
    QString currentMovieTitle_;
    QVariantMap seriesDetail_;
    QVariantList seriesEpisodes_;
    QVariantList seriesCredits_;
    QVariantMap seriesNextEpisode_;
    QString seriesNextEpisodeId_;
    bool seriesDetailLoading_ = false;
    bool seriesDetailUnreachable_ = false;
    QString seriesDetailError_;
    QString currentSeriesId_;
    QString currentSeriesName_;
    QList<core::Episode> currentEpisodes_;
    QVariantList creditExcludedMembers_;
    QString creditWarning_;
    QString playbackCreditWarning_;
    QStringList excludedMemberIds_;
    QString accessTitleKey_;
    QStringList accessMemberIds_;
    QVariantList accessExcludedMembers_;
    QString accessWarning_;
    QStringList accessExcludedIds_;
    quint64 movieDetailGeneration_ = 0;
    quint64 seriesDetailGeneration_ = 0;
    quint64 moviesHomeGeneration_ = 0;
    quint64 tvHomeGeneration_ = 0;
    quint64 moviesGridGeneration_ = 0;
    quint64 seriesGridGeneration_ = 0;
    quint64 accessGeneration_ = 0;

    bool playerOpen_ = false;
    QString playerTitle_;
    QString videoError_;
    // The film a disc menu was opened for, and the titles of its disc that are extras.
    std::optional<playback::VideoPlaybackRequest> discFeature_;
    QHash<QString, QString> discExtras_;
    bool railPinPromptOpen_ = false;
    QString railPinMemberName_;
    QString railPinErrorMessage_;
    int railPinLockedForSeconds_ = 0;
};

} // namespace baander::app
