#pragma once

#include "app/member_client.h"
#include "core/active_member.h"
#include "core/api_client.h"
#include "core/catalog_detail_model.h"
#include "core/catalog_grid_model.h"
#include "core/catalog_home_model.h"
#include "core/catalog_search_model.h"
#include "core/box_config.h"
#include "core/bridge/qt_loop_host.h"
#include "core/bridge/qt_storage.h"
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
#include "core/watch_together.h"
#include "core/watch_together_reporter.h"
#include "input/input_manager.h"
#include "playback/disc_menu_client.h"
#include "playback/media_backend.h"
#include "playback/music_engine.h"
#include "playback/party_sync.h"
#include "playback/video_playback_engine.h"
#include "playback/video_player_session.h"

#include "baander/client/app/registry.h"
#include "baander/client/app/shown_title.h"
#include "baander/client/library/title_pages.h"
#include "baander/client/members/account_reports.h"
#include "baander/client/members/household_playback.h"
#include "baander/client/members/watch_together_access.h"
#include "baander/client/playback/device_party_player.h"
#include "baander/client/playback/now_playing.h"
#include "baander/client/playback/playback_commands.h"
#include "baander/client/playback/playback_coordinator.h"
#include "baander/client/playback/spoken_player.h"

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

namespace baander::app {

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
    Q_PROPERTY(QString serverBaseUrl READ serverBaseUrl NOTIFY serverSetupChanged)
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
    Q_PROPERTY(QObject *sendArbitrator READ sendArbitratorObject CONSTANT)
    Q_PROPERTY(bool watchingTogether READ watchingTogether NOTIFY watchingTogetherChanged)

    /** The member who listens, whose settings these are. */
    Q_PROPERTY(QVariantMap settingsMember READ settingsMember NOTIFY memberSettingsChanged)
    Q_PROPERTY(bool settingsHasPin READ settingsHasPin NOTIFY memberSettingsChanged)
    /** A member signs in again on a phone, which takes their PIN away. */
    Q_PROPERTY(bool pinApprovalActive READ pinApprovalActive NOTIFY pinApprovalChanged)
    Q_PROPERTY(QString pinApprovalName READ pinApprovalName NOTIFY pinApprovalChanged)
    Q_PROPERTY(bool boxRefreshRateMatching READ boxRefreshRateMatching NOTIFY boxSettingsChanged)
    Q_PROPERTY(QString boxKeyStorageSummary READ boxKeyStorageSummary NOTIFY boxSettingsChanged)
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
    /**
     * What the member who uses the TV can read and do, by the names of the client core: another one for each member, and
     * null in desktop mode and while nobody uses it.
     */
    Q_PROPERTY(QObject *memberClient READ memberClientObject NOTIFY memberClientChanged)
    /** The media this member has something of, by the names of the rail's entries; null until it is known. */
    Q_PROPERTY(QVariant mediaKinds READ mediaKinds NOTIFY mediaKindsChanged)

    /** The rows of the two start pages, a client::TitlePages::Home each, and the genres that have movies. */
    Q_PROPERTY(QVariantList movieRows READ movieRows NOTIFY movieRowsChanged)
    Q_PROPERTY(QVariantList movieGenres READ movieGenres NOTIFY viewingChanged)
    Q_PROPERTY(QVariantList tvRows READ tvRows NOTIFY tvRowsChanged)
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
    /** The movies of the genre that is open, or the favorite ones. */
    Q_PROPERTY(QVariantList someMovies READ someMovies NOTIFY viewingChanged)
    Q_PROPERTY(bool someMoviesLoading READ someMoviesLoading NOTIFY viewingChanged)
    Q_PROPERTY(bool someMoviesUnreachable READ someMoviesUnreachable NOTIFY viewingChanged)
    Q_PROPERTY(QString someMoviesError READ someMoviesError NOTIFY viewingChanged)
    Q_PROPERTY(QVariantList series READ series NOTIFY viewingChanged)
    Q_PROPERTY(bool seriesGridLoading READ seriesGridLoading NOTIFY viewingChanged)
    Q_PROPERTY(bool seriesGridUnreachable READ seriesGridUnreachable NOTIFY viewingChanged)
    Q_PROPERTY(QString seriesGridError READ seriesGridError NOTIFY viewingChanged)
    Q_PROPERTY(QVariantMap movieDetail READ movieDetail NOTIFY viewingChanged)
    Q_PROPERTY(QVariantList movieCredits READ movieCredits NOTIFY viewingChanged)
    Q_PROPERTY(bool movieDetailLoading READ movieDetailLoading NOTIFY viewingChanged)
    Q_PROPERTY(bool movieDetailUnreachable READ movieDetailUnreachable NOTIFY viewingChanged)
    Q_PROPERTY(QString movieDetailError READ movieDetailError NOTIFY viewingChanged)
    Q_PROPERTY(QVariantMap seriesDetail READ seriesDetail NOTIFY viewingChanged)
    Q_PROPERTY(QVariantList seriesEpisodes READ seriesEpisodes NOTIFY viewingChanged)
    Q_PROPERTY(QVariantList seriesCredits READ seriesCredits NOTIFY viewingChanged)
    Q_PROPERTY(bool seriesDetailLoading READ seriesDetailLoading NOTIFY viewingChanged)
    Q_PROPERTY(bool seriesDetailUnreachable READ seriesDetailUnreachable NOTIFY viewingChanged)
    Q_PROPERTY(QString seriesDetailError READ seriesDetailError NOTIFY viewingChanged)
    Q_PROPERTY(QVariantList creditExcludedMembers READ creditExcludedMembers NOTIFY creditWarningChanged)
    Q_PROPERTY(QString creditWarning READ creditWarning NOTIFY creditWarningChanged)

    Q_PROPERTY(QVariantMap nowPlaying READ nowPlaying NOTIFY nowPlayingChanged)
    /** Seconds in `nowPlaying`: of a book in the whole of it, however many files it has. */
    Q_PROPERTY(double playingPosition READ playingPosition NOTIFY playingPositionChanged)
    Q_PROPERTY(bool canUndoClearQueue READ canUndoClearQueue NOTIFY nowPlayingChanged)
    Q_PROPERTY(bool playerOpen READ playerOpen NOTIFY playerOpenChanged)
    Q_PROPERTY(QString playerTitle READ playerTitle NOTIFY playerTitleChanged)
    /**
     * What the server knows of the film that is open in TV mode: its `name`, its `line`, whether it `hasPrevious` or
     * `hasNext` episodes, and whether that is still `reading`.
     */
    Q_PROPERTY(QVariantMap playerFacts READ playerFacts NOTIFY playerFactsChanged)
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
    QObject *sendArbitratorObject() { return &sendArbitrator_; }

    bool watchingTogether() const { return watchTogether_.isWatchingTogether(); }

    QVariantMap settingsMember() const;
    bool settingsHasPin() const;
    bool pinApprovalActive() const { return !pinApprovalMemberId_.isEmpty(); }
    QString pinApprovalName() const;

    bool boxRefreshRateMatching() const { return boxRefreshRateMatching_; }
    QString boxKeyStorageSummary() const;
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
    QObject *memberClientObject() const { return memberClient_; }
    QVariant mediaKinds() const { return memberClient_ == nullptr ? QVariant() : memberClient_->mediaKinds(); }

    QVariantList movieRows() const { return movieRows_; }
    QVariantList movieGenres() const { return movieGenres_; }
    QVariantList tvRows() const { return tvRows_; }
    bool moviesLoading() const { return titlePages_.moviesHome().load.loading; }
    bool moviesUnreachable() const { return titlePages_.moviesHome().load.unreachable; }
    QString moviesError() const { return core::toQt(titlePages_.moviesHome().load.error); }
    bool tvLoading() const { return titlePages_.seriesHome().load.loading; }
    bool tvUnreachable() const { return titlePages_.seriesHome().load.unreachable; }
    QString tvError() const { return core::toQt(titlePages_.seriesHome().load.error); }
    QVariantList movies() const { return movies_; }
    bool moviesGridLoading() const { return titlePages_.movies().load.loading; }
    bool moviesGridUnreachable() const { return titlePages_.movies().load.unreachable; }
    QString moviesGridError() const { return core::toQt(titlePages_.movies().load.error); }
    QVariantList someMovies() const { return someMovies_; }
    bool someMoviesLoading() const { return titlePages_.someMovies().load.loading; }
    bool someMoviesUnreachable() const { return titlePages_.someMovies().load.unreachable; }
    QString someMoviesError() const { return core::toQt(titlePages_.someMovies().load.error); }
    QVariantList series() const { return series_; }
    bool seriesGridLoading() const { return titlePages_.series().load.loading; }
    bool seriesGridUnreachable() const { return titlePages_.series().load.unreachable; }
    QString seriesGridError() const { return core::toQt(titlePages_.series().load.error); }
    QVariantMap movieDetail() const { return movieDetail_; }
    QVariantList movieCredits() const { return movieCredits_; }
    bool movieDetailLoading() const { return titlePages_.openMovie().load.loading; }
    bool movieDetailUnreachable() const { return titlePages_.openMovie().load.unreachable; }
    QString movieDetailError() const { return core::toQt(titlePages_.openMovie().load.error); }
    QVariantMap seriesDetail() const { return seriesDetail_; }
    QVariantList seriesEpisodes() const { return seriesEpisodes_; }
    QVariantList seriesCredits() const { return seriesCredits_; }
    bool seriesDetailLoading() const { return titlePages_.openSeries().load.loading; }
    bool seriesDetailUnreachable() const { return titlePages_.openSeries().load.unreachable; }
    QString seriesDetailError() const { return core::toQt(titlePages_.openSeries().load.error); }
    QVariantList creditExcludedMembers() const;
    QString creditWarning() const { return core::toQt(titleAccess_.warning()); }

    /** The members of the client core's PlayingItem. */
    QVariantMap nowPlaying() const;
    double playingPosition() const { return nowPlaying_->position(); }
    bool canUndoClearQueue() const { return nowPlaying_->canUndoClear(); }
    client::NowPlaying &nowPlayingCore() { return *nowPlaying_; }
    bool playerOpen() const { return coordinator_->isVideoOpen(); }
    QString playerTitle() const { return core::toQt(coordinator_->videoTitle()); }
    QVariantMap playerFacts() const;
    QString videoError() const { return core::toQt(coordinator_->videoError()); }
    QString playbackCreditWarning() const { return creditWarning(); }
    bool railPinPromptOpen() const { return sendArbitrator_.core().duePin().has_value(); }
    QString railPinMemberName() const { return core::toQt(railPin().name); }
    QString railPinErrorMessage() const { return core::toQt(railPin().message); }
    int railPinLockedForSeconds() const { return static_cast<int>(railPin().lockedFor.count()); }
    bool shuttingDown() const { return shuttingDown_; }
    bool shutdownComplete() const { return shutdownComplete_; }

    // QML entry points.
    Q_INVOKABLE bool saveServerUrl(const QString &text);
    /** Asks for another server. The present one stays until another is saved. */
    Q_INVOKABLE void openServerSetup();
    Q_INVOKABLE void closeServerSetup();
    Q_INVOKABLE void retrySignIn();
    /** Ends the sign-in, whose code is worth nothing from then on. */
    Q_INVOKABLE void cancelSignIn();
    Q_INVOKABLE void addMemberRequested();
    Q_INVOKABLE void startReapproval(const QString &memberId);
    Q_INVOKABLE void submitPickerPin(const QString &memberId, const QString &pin);
    Q_INVOKABLE void activateMember(const QString &memberId);
    /** Asks who is listening. Whoever listens now goes on until somebody else is chosen. */
    Q_INVOKABLE void openPicker();
    Q_INVOKABLE void startWatchTogether(const QVariantList &memberIds, const QString &starterId);
    Q_INVOKABLE void endWatchTogether();
    /** Takes the member off this device: their sign-in, their key and their PIN. memberSwitchFinished() says how it went. */
    Q_INVOKABLE void signOutMember(const QString &memberId);
    Q_INVOKABLE void setMemberPin(const QString &pin);
    Q_INVOKABLE void changeMemberPin(const QString &currentPin, const QString &newPin);
    /** Removes a PIN that nobody has to enter for it: the member approves this device again instead, on a phone. */
    Q_INVOKABLE void forgetPin(const QString &memberId);
    Q_INVOKABLE void cancelPinApproval();
    Q_INVOKABLE void setBoxRefreshRateMatching(bool enabled);
    /** The desktop shell's own setting, which holds instead of the box's while it is there. */
    void setDesktopRefreshRateMatching(std::optional<bool> enabled);

    /** What the buttons of a book or an episode do, on the device that plays it. */
    Q_INVOKABLE void togglePlaying() { nowPlaying_->togglePause(); }
    Q_INVOKABLE void playNext() { nowPlaying_->next(); }
    Q_INVOKABLE void playPrevious() { nowPlaying_->previous(); }
    Q_INVOKABLE void seekPlaying(double seconds) { nowPlaying_->seek(seconds); }

    Q_INVOKABLE void clearQueue() { nowPlaying_->clearQueue(); }
    Q_INVOKABLE bool undoClearQueue() { return nowPlaying_->undoClearQueue(); }

    Q_INVOKABLE void openMovieDetail(const QString &publicId);
    Q_INVOKABLE void reloadMovieDetail();
    Q_INVOKABLE void openSeriesDetail(const QString &publicId);
    Q_INVOKABLE void reloadSeriesDetail();
    Q_INVOKABLE void refreshMoviesHome();
    Q_INVOKABLE void refreshTvHome();
    Q_INVOKABLE void refreshMovies();
    Q_INVOKABLE void refreshSeries();
    Q_INVOKABLE void openMovieGenre(const QString &slug);
    Q_INVOKABLE void openFavoriteMovies();
    Q_INVOKABLE void refreshSomeMovies();
    Q_INVOKABLE void playMovieVideo(const QString &videoId, double startSeconds);
    Q_INVOKABLE void playEpisodeVideo(const QString &videoId, double startSeconds);
    Q_INVOKABLE void playViewingItem(const QVariantMap &item);
    /** The episode before the open one with -1, the one after it with 1. */
    Q_INVOKABLE void playEpisodeBeside(int direction);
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
    /** The person signs out: the report that playback here ends needs the session that this revokes. */
    void handleDesktopSigningOut();
    /** Adds the names of books and episodes to those of an app. They end with this controller. */
    void addSpokenNames(client::Registry &names);

    /**
     * Chooses whose account the shared engines use: the signed-in desktop session, or the active
     * TV member. A change stops playback, because media and progress belong to one account.
     */
    void setDesktopMode(bool desktop);
    /** The API client of that account, whose media this app shows and plays. */
    core::ApiClient *mediaApi() const;

    Q_INVOKABLE void shutdown();

    // Test and composition accessors.
    core::DeviceFlow &deviceFlow() { return deviceFlow_; }
    core::MemberStore &memberStore() { return memberStore_; }
    core::PinStore &pinStore() { return pinStore_; }
    core::KeyStorage &keyStorage() { return keyStorage_; }
    core::MemberLiveSessions &liveSessions() { return liveSessions_; }
    core::SendArbitrator &sendArbitrator() { return sendArbitrator_; }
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
    core::PlaybackAuthority &playbackAuthority() { return authority_; }
    core::PlaybackSessionClient &playbackSession() { return *playbackSession_; }
    playback::PartyPlayback &party() { return *party_; }
    /** Follows the desktop account's party on the live connection. */
    client::PartyClient &partyClient() { return partyClient_.coreClient(); }
    client::SpokenPlayer &spokenPlayer() { return spoken_; }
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
    void pinForgotten(bool ok, const QString &error);
    void watchingTogetherChanged();
    void boxSettingsChanged();
    void memberSignedIn(const QString &memberId);
    void memberSwitchFinished(bool ok, const QString &error);
    void musicPlayingChanged();
    void memberClientChanged();
    void mediaKindsChanged();
    void viewingChanged();
    void movieRowsChanged();
    void tvRowsChanged();
    void creditWarningChanged();
    void nowPlayingChanged();
    void playingPositionChanged();
    void playerOpenChanged();
    void playerTitleChanged();
    void playerFactsChanged();
    void videoErrorChanged();
    void railPinChanged();
    void nowPlayingRequested();
    void shutdownChanged();
    void shutdownFinished();

private:
    bool serverConfigured() const;
    void startInitialRoute();
    void computeRoute();
    void setRoute(const QString &route);
    void handleDeviceFlowChanged();
    void applyRefreshRateMatching();
    void beginNewMemberSignIn();
    void onActiveMemberChanged();
    void attachLiveSession(const QString &memberId);
    void bindActiveMemberClient();
    void followMemberClient();
    client::ApiClient *mediaCoreApi() const;
    /** Has the players play for the desktop account from now on. */
    void playForDesktop();
    void sendViewingProgress(const QString &videoId, const QJsonObject &body,
                             std::function<void(bool ok, const QString &error)> done);
    void showPages(client::TitlePages::Part part);
    /** Has the pages of the TV mode say where the member left the video that has closed. */
    void readWatchedTitles();
    void updateMusicPlaying();
    void followShownTitle();
    void startVideo(const client::VideoRequest &request);
    client::DuePin railPin() const { return sendArbitrator_.core().duePin().value_or(client::DuePin()); }
    std::optional<client::VideoRequest> viewingItemRequest(const QVariantMap &item) const;
    void connectPlayback();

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
    core::WatchTogether watchTogether_;
    core::SendArbitrator sendArbitrator_;
    core::WatchTogetherReporter togetherReporter_;
    client::WatchTogetherAccess titleAccess_;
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
    client::SpokenPlayer spoken_;
    const client::DevicePlayers players_;
    client::PlaybackCommands playbackCommands_;
    std::unique_ptr<core::PlaybackSessionClient> playbackSession_;
    core::PartyClient partyClient_;
    std::unique_ptr<client::DevicePartyPlayer> partyPlayer_;
    std::unique_ptr<playback::PartyPlayback> party_;
    std::unique_ptr<client::PlaybackCoordinator> coordinator_;
    std::unique_ptr<client::NowPlaying> nowPlaying_;
    /** Has the players play for the members in TV mode. */
    std::unique_ptr<client::HouseholdPlayback> household_;
    /** Receives the end of the API client and the socket that the desktop account plays with. */
    std::unique_ptr<QObject> accountGuard_;
    client::TitlePages titlePages_{core::appLoop()};
    client::ShownTitle shownTitle_{core::appLoop()};
    std::unique_ptr<input::InputManager> input_;

    QPointer<core::ApiClient> activeApi_;
    /** A child, as are those of earlier turns until the event loop deletes them. */
    MemberClient *memberClient_ = nullptr;
    QPointer<core::ApiClient> desktopApi_;
    QString desktopAccount_;
    QString desktopUserId_;
    QPointer<core::LiveSocket> desktopSocket_;
    core::QtPrivateStorage desktopStorage_;
    core::QtLog log_;
    /** What the desktop account watched and heard and its server has yet to know. */
    client::AccountReports desktopReports_;
    bool desktopMode_ = false;
    QString route_ = QStringLiteral("signIn");
    QString returnRoute_;
    /** Whose PIN goes with the sign-in that is awaited. */
    QString pinApprovalMemberId_;
    bool boxRefreshRateMatching_ = true;
    std::optional<bool> desktopRefreshRateMatching_;
    QString boxServerUrl_;
    QString boxSettingsStatusMessage_;
    QString serverSetupErrorMessage_;
    bool liveSessionsStarted_ = false;
    bool shuttingDown_ = false;
    bool shutdownComplete_ = false;
    QString lastDeviceFlowState_;

    // The rows and titles of `titlePages_` as QML has them.
    QVariantList movieRows_;
    QVariantList movieGenres_;
    QVariantList tvRows_;
    QVariantList someMovies_;
    QVariantList movies_;
    QVariantList series_;
    QVariantMap movieDetail_;
    QVariantList movieCredits_;
    QVariantMap seriesDetail_;
    QVariantList seriesEpisodes_;
    QVariantList seriesCredits_;

    /** What the signals of the player were last emitted for. */
    bool playerOpen_ = false;
    QString playerTitle_;
    QString videoError_;
    /** What waits for the reports of a video that has closed. */
    client::Scope watched_;
    client::Scope scope_;
};

} // namespace baander::app
