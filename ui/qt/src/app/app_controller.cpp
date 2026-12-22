#include "app/app_controller.h"

#include "app/party_player.h"
#include "app/playback_adapter.h"
#include "app/viewing_bridge.h"
#include "core/platform_key_store.h"
#include "core/viewing_model.h"

#include <QDir>
#include <QJsonObject>
#include <QPointer>
#include <QStandardPaths>
#include <QUuid>

#include <algorithm>
#include <cmath>
#include <memory>

namespace baander::app {

namespace {

QString resolveDataDirectory(const QString &configured)
{
    if (!configured.isEmpty()) return configured;
    return QStandardPaths::writableLocation(QStandardPaths::AppDataLocation);
}

QString describePinFailure(const core::PinStore::Result &result)
{
    switch (result.status) {
    case core::PinStore::Status::InvalidPin:
        return QStringLiteral("A PIN is 4 to 12 digits.");
    case core::PinStore::Status::Wrong:
        if (result.remainingAttempts > 0) {
            return QStringLiteral("That PIN is incorrect. %1 attempts left.").arg(result.remainingAttempts);
        }
        return QStringLiteral("That PIN is incorrect.");
    case core::PinStore::Status::Locked:
        return QStringLiteral("Locked for %1 seconds.").arg(result.lockedForSeconds);
    case core::PinStore::Status::NoPin:
        return QStringLiteral("This member has no PIN.");
    case core::PinStore::Status::Error:
        return result.error.isEmpty() ? QStringLiteral("The PIN could not be checked.") : result.error;
    case core::PinStore::Status::Ok:
        break;
    }
    return {};
}

bool looksUnreachable(const QString &error)
{
    const QString lowered = error.toLower();
    return lowered.contains(QStringLiteral("connect"))
           || lowered.contains(QStringLiteral("reach"))
           || lowered.contains(QStringLiteral("network"))
           || lowered.contains(QStringLiteral("timed out"))
           || lowered.contains(QStringLiteral("timeout"))
           || lowered.contains(QStringLiteral("host"));
}

} // namespace

AppOptions AppOptions::fromBoxConfig(const core::BoxConfig &config, const QString &dataDirectory)
{
    AppOptions options;
    options.dataDirectory = dataDirectory;
    options.serverBaseUrl = config.serverBaseUrl();
    options.deviceName = config.deviceName();
    options.boxConfigPath = config.path();
    options.refreshRateMatching = config.refreshRateMatching();
    options.cecDevicePath = config.cecDevice();
    options.cecPhysicalAddress = config.cecPhysicalAddress();
    return options;
}

AppController::AppController(const AppOptions &options, QObject *parent)
    : QObject(parent)
    , options_(options)
    , fileKeys_(QDir(resolveDataDirectory(options.dataDirectory)).filePath(QStringLiteral("keys")))
    , tpmKeys_(QDir(resolveDataDirectory(options.dataDirectory)).filePath(QStringLiteral("tpm")))
    , platformKeys_(core::createPlatformKeyStore())
    , keyStorage_(fileKeys_, tpmKeys_, options.tpmProbe, platformKeys_.get())
    , memberStore_(QDir(resolveDataDirectory(options.dataDirectory)).filePath(QStringLiteral("members")))
    , pinStore_(QDir(resolveDataDirectory(options.dataDirectory)).filePath(QStringLiteral("pins")))
    , memberManager_(memberStore_, keyStorage_, options.serverBaseUrl)
    , flowApi_()
    , deviceFlow_(&flowApi_, keyStorage_, memberStore_)
    , pinService_(pinStore_, deviceFlow_)
    , liveSessions_(memberStore_, keyStorage_, options.serverBaseUrl, options.deviceId, options.deviceName)
    , activeMember_(memberStore_, &liveSessions_)
    , pickerModel_(memberStore_, pinStore_, &activeMember_)
    , settingsModel_(memberStore_, pinStore_, pinService_, keyStorage_)
    , sendArbitrator_(memberStore_, activeMember_, &liveSessions_, pinStore_)
    , watchTogether_(memberStore_)
    , accessChecks_(memberStore_, {})
    , togetherReporter_(&watchTogether_)
    , playbackQueue_()
    , homeModel_()
    , gridModel_()
    , detailModel_()
    , searchModel_()
    , lyricsModel_()
    , musicEngine_()
    , videoEngine_()
    , playerSession_()
    , discMenu_()
{
    const QString dataDirectory = resolveDataDirectory(options_.dataDirectory);
    memberStore_.setServerBaseUrl(options_.serverBaseUrl);
    memberManager_.setPinStore(&pinStore_);
    flowApi_.setBaseUrl(options_.serverBaseUrl);
    flowApi_.setClientId(QString::fromLatin1(core::kTvDeviceClientId));
    if (options_.deviceFlowTimeScale > 0.0 && options_.deviceFlowTimeScale != 1.0) {
        deviceFlow_.setTimeScale(options_.deviceFlowTimeScale);
    }

    sendArbitrator_.setGroupState(&watchTogether_);
    input::InputOptions inputOptions;
    inputOptions.cecDevicePath = options_.cecDevicePath;
    inputOptions.cecPhysicalAddress = options_.cecPhysicalAddress;
    inputOptions.cecDeviceFactory = options_.cecDeviceFactory;
    inputOptions.gamepadSourceFactory = options_.gamepadSourceFactory;
    input_ = std::make_unique<input::InputManager>(inputOptions);
    sendArbitrator_.setWakeFunction([this] {
        if (input_) input_->sendWake();
        emit wakeRequested();
    });
    accessChecks_.setApiResolver([this](const QString &memberId) { return apiForMember(memberId); });
    togetherReporter_.setApiResolver([this](const QString &memberId) { return apiForMember(memberId); });
    togetherReporter_.setQueue([this](const QString &memberId, const QString &path, const QJsonObject &body) {
        if (core::MemberLiveSession *session = liveSessions_.session(memberId)) {
            session->queueReport(path, body);
            return;
        }
        if (core::ApiClient *api = apiForMember(memberId)) {
            api->postJson(path, body, [](const core::ApiResponse &) {});
        }
    });

    musicEngine_.setQueue(&playbackQueue_);
    detailModel_.setPlaybackQueue(&playbackQueue_);
    musicEngine_.setLoudnessCachePath(options_.loudnessCachePath.isEmpty()
                                          ? QDir(dataDirectory).filePath(QStringLiteral("loudness-cache.json"))
                                          : options_.loudnessCachePath);
    if (options_.musicBackendFactory) musicEngine_.setBackendFactory(options_.musicBackendFactory);
    if (options_.videoBackendFactory) videoEngine_.setBackendFactory(options_.videoBackendFactory);
    videoEngine_.setInputConfPath(playback::defaultMpvInputConfPath());
    boxRefreshRateMatching_ = options_.refreshRateMatching;
    boxServerUrl_ = options_.serverBaseUrl.toString();
    if (!options_.boxConfigPath.isEmpty()) {
        const core::BoxConfig config = core::BoxConfig::load(options_.boxConfigPath);
        if (config.isValid()) {
            boxRefreshRateMatching_ = config.refreshRateMatching();
            boxServerUrl_ = config.serverBaseUrl().toString();
        }
    }
    videoEngine_.setRefreshRateMatchingEnabled(boxRefreshRateMatching_);
    playerSession_.setEngine(&videoEngine_);
    playerSession_.setWatchTogetherReporter(&togetherReporter_);
    discMenu_.setTitlePlaybackHandler([this](const playback::VideoPlaybackRequest &request) {
        onDiscMenuTitle(request);
    });
    discMenu_.setPresentationHandler([this](const QUrl &source, const playback::DiscMenuPresentation &presentation) {
        videoEngine_.playPresentation(source, presentation.mode == QStringLiteral("loop"),
                                      presentation.sequence);
    });
    connect(&videoEngine_, &playback::VideoPlaybackEngine::presentationEnded, this,
            [this](int sequence) { discMenu_.presentationEnded(sequence); });
    connect(&videoEngine_, &playback::VideoPlaybackEngine::presentationFailed, this,
            [this](int) { discMenu_.failPlayback(); });
    connect(&discMenu_, &playback::DiscMenuClient::presentationChanged, this, [this] {
        if (discMenu_.presentationSource().isEmpty() && videoEngine_.presentationActive()) {
            videoEngine_.stop();
        }
    });
    connect(&discMenu_, &playback::DiscMenuClient::menuReappeared, this, [this] {
        if (!videoEngine_.presentationActive()) videoEngine_.stop();
    });

    adapter_ = std::make_unique<EnginePlaybackAdapter>(&playbackQueue_, &musicEngine_, &videoEngine_,
                                                       &playerSession_, this);
    tvAdapter_ = std::make_unique<core::GatedPlaybackAdapter>(adapter_.get(), [this] { return !desktopMode_; });
    adapter_->setAuthority(&authority_);
    musicEngine_.setAuthority(&authority_);
    videoEngine_.setAuthority(&authority_);
    playbackSession_ = std::make_unique<core::PlaybackSessionClient>(
        &authority_, adapter_.get(), &songLookup_,
        options_.desktopDataDirectory.isEmpty() ? QDir(dataDirectory).filePath(QStringLiteral("desktop"))
                                                : options_.desktopDataDirectory);
    connectPlaybackSession();
    partyPlayer_ = std::make_unique<EnginePartyPlayer>(&musicEngine_, &videoEngine_, &playerSession_, &authority_,
                                                       playbackSession_.get(), &songLookup_);
    party_ = std::make_unique<playback::PartyPlayback>(&partyClient_, partyPlayer_.get(), &authority_,
                                                       playbackSession_->endpoint().endpointId());
    connectParty();

    videoEngine_.setProgressSender([this](const QString &videoId, const QJsonObject &body,
                                          std::function<void(bool, const QString &)> done) {
        sendViewingProgress(videoId, body, std::move(done));
    });

    connect(&memberStore_, &core::MemberStore::membersChanged, this, &AppController::membersChanged);
    connect(&memberStore_, &core::MemberStore::membersChanged, this, [this] {
        emit pickerEntriesChanged();
        if (route_ == QStringLiteral("picker") && memberStore_.count() == 0) computeRoute();
    });
    connect(&pickerModel_, &core::MemberPickerModel::entriesChanged, this, &AppController::pickerEntriesChanged);
    connect(&activeMember_, &core::ActiveMember::activeMemberChanged, this, &AppController::onActiveMemberChanged);
    connect(&settingsModel_, &core::MemberSettingsModel::changed, this, &AppController::memberSettingsChanged);
    connect(&settingsModel_, &core::MemberSettingsModel::keyStorageChanged, this, &AppController::memberSettingsChanged);
    connect(&settingsModel_, &core::MemberSettingsModel::errorMessageChanged, this, &AppController::memberSettingsChanged);
    connect(&settingsModel_, &core::MemberSettingsModel::clearingPinChanged, this, &AppController::memberSettingsChanged);
    connect(&settingsModel_, &core::MemberSettingsModel::clearPinFinished, this,
            [this](bool ok, const QString &error) {
        settingsStatusMessage_ = ok ? QStringLiteral("PIN cleared.") : error;
        emit memberSettingsChanged();
    });

    connect(&deviceFlow_, &core::DeviceFlow::stateChanged, this, &AppController::handleDeviceFlowChanged);
    connect(&deviceFlow_, &core::DeviceFlow::serverBaseUrlChanged, this, &AppController::handleDeviceFlowChanged);
    connect(&deviceFlow_, &core::DeviceFlow::codeChanged, this, &AppController::handleDeviceFlowChanged);
    connect(&deviceFlow_, &core::DeviceFlow::errorChanged, this, &AppController::handleDeviceFlowChanged);
    connect(&deviceFlow_, &core::DeviceFlow::noticeChanged, this, &AppController::handleDeviceFlowChanged);
    connect(&deviceFlow_, &core::DeviceFlow::mismatchChanged, this, &AppController::handleDeviceFlowChanged);
    connect(&deviceFlow_, &core::DeviceFlow::memberSignedIn, this, [this](const QString &memberId) {
        emit memberSignedIn(memberId);
        emit signInChanged();
        if (route_ == QStringLiteral("signIn")) computeRoute();
    });

    connect(&pinService_, &core::PinService::clearPinApprovalStarted, this, [this](const QString &) {
        pinApprovalActive_ = true;
        settingsStatusMessage_.clear();
        emit pinApprovalChanged();
        emit memberSettingsChanged();
    });
    connect(&pinService_, &core::PinService::clearPinApprovalFinished, this,
            [this](const QString &, bool, const QString &) {
        pinApprovalActive_ = false;
        emit pinApprovalChanged();
        emit memberSettingsChanged();
    });

    connect(&liveSessions_, &core::MemberLiveSessions::sessionStarted, this, &AppController::attachLiveSession);
    connect(&liveSessions_, &core::MemberLiveSessions::memberError, this,
            [](const QString &, const QString &message) { qWarning("%s", qPrintable(message)); });
    if (options_.webSocketUrl.isValid()) liveSessions_.setWebSocketUrl(options_.webSocketUrl);

    connect(&sendArbitrator_, &core::SendArbitrator::railPinPromptRequested, this,
            [this](const QString &, const QString &displayName) {
        railPinMemberName_ = displayName;
        railPinErrorMessage_ = sendArbitrator_.railPinErrorMessage();
        railPinLockedForSeconds_ = sendArbitrator_.railPinLockedForSeconds();
        railPinPromptOpen_ = true;
        emit railPinChanged();
    });
    connect(&sendArbitrator_, &core::SendArbitrator::railPinCleared, this, [this](const QString &) {
        if (!railPinPromptOpen_) return;
        railPinPromptOpen_ = false;
        railPinErrorMessage_.clear();
        railPinLockedForSeconds_ = 0;
        emit railPinChanged();
    });

    connect(adapter_.get(), &EnginePlaybackAdapter::musicStarted, this, [this](const QString &) {
        discMenu_.close();
        setPlayerOpen(false);
        emit nowPlayingRequested();
    });
    connect(adapter_.get(), &EnginePlaybackAdapter::videoStarted, this, [this](const QString &) {
        discMenu_.close();
        setPlayerOpen(true);
    });
    connect(adapter_.get(), &EnginePlaybackAdapter::stopped, this, [this] {
        setPlayerOpen(false);
        setVideoError({});
    });

    connect(&playbackQueue_, &core::PlaybackQueue::playingChanged, this, &AppController::updateMusicPlaying);
    connect(&musicEngine_, &playback::MusicEngine::stateChanged, this, [this] {
        updateMusicPlaying();
        updateWatchTogetherPlaybackActive();
    });
    connect(&videoEngine_, &playback::VideoPlaybackEngine::stateChanged, this, [this] {
        updateWatchTogetherPlaybackActive();
        const QString state = videoEngine_.state();
        if (state == QStringLiteral("error")) {
            setVideoError(videoEngine_.errorMessage());
        } else if (state == QStringLiteral("playing") || state == QStringLiteral("negotiating")
                   || state == QStringLiteral("loading") || state == QStringLiteral("paused")) {
            setVideoError({});
        }
    });
    connect(&videoEngine_, &playback::VideoPlaybackEngine::errorOccurred, this,
            [this](const QString &message) { setVideoError(message); });
    connect(&playerSession_, &playback::VideoPlayerSession::stateChanged, this, [this] {
        if (playerSession_.state() == QStringLiteral("error")) setVideoError(playerSession_.errorMessage());
    });
    connect(&playerSession_, &playback::VideoPlayerSession::errorMessageChanged, this, [this] {
        if (playerSession_.state() == QStringLiteral("error")) setVideoError(playerSession_.errorMessage());
    });
    connect(&playerSession_, &playback::VideoPlayerSession::nextEpisodeStarted, this,
            [this](const QString &, const QString &, const QString &title) {
        playerTitle_ = title;
        emit playerOpenChanged();
    });

    // Create the per-member sessions and endpoints first so the initial route reflects the
    // stored members and an approved member is live immediately. An unconfigured box has no
    // server to connect to yet, so its sessions start after the setup screen saves one.
    input_->start();
    if (serverConfigured()) {
        liveSessions_.start();
        liveSessionsStarted_ = true;
    }
    startInitialRoute();
}

AppController::~AppController()
{
    if (input_) input_->stop();
    if (playerOpen_) {
        videoEngine_.stop();
        discMenu_.close();
    }
    party_.reset();
    playbackSession_.reset();
    musicEngine_.setAccount({});
    musicEngine_.stop();
    delete adapter_.release();
    delete viewingClient_.release();
}

QString AppController::serverBaseUrl() const
{
    return options_.serverBaseUrl.toString();
}

QString AppController::signInState() const { return deviceFlow_.stateName(); }
QString AppController::userCode() const { return deviceFlow_.userCode(); }
QString AppController::verificationUri() const { return deviceFlow_.verificationUri(); }
QString AppController::verificationUriComplete() const { return deviceFlow_.verificationUriComplete(); }
QVariantList AppController::qrMatrix() const { return deviceFlow_.qrMatrix(); }
QString AppController::signInErrorMessage() const { return deviceFlow_.errorMessage(); }
QString AppController::noticeMessage() const { return deviceFlow_.notice(); }
QString AppController::mismatchDisplayName() const { return deviceFlow_.mismatchDisplayName(); }

QVariantList AppController::pickerEntries() const { return pickerModel_.entries(); }
QString AppController::activeMemberId() const { return activeMember_.memberId(); }
QString AppController::keyStorageSummary() const { return keyStorage_.status().summary; }

QVariantList AppController::shellMembers() const
{
    QVariantList result;
    for (const QVariant &entry : pickerModel_.entries()) {
        QVariantMap map = entry.toMap();
        map.insert(QStringLiteral("name"), map.value(QStringLiteral("displayName")).toString());
        map.insert(QStringLiteral("label"), map.value(QStringLiteral("displayName")).toString());
        result.append(map);
    }
    return result;
}

QVariantMap AppController::settingsMember() const
{
    if (settingsModel_.memberId().isEmpty()) return {};
    return QVariantMap{
        {QStringLiteral("id"), settingsModel_.memberId()},
        {QStringLiteral("displayName"), settingsModel_.displayName()},
        {QStringLiteral("avatar"), settingsModel_.avatar()},
    };
}

bool AppController::settingsHasPin() const { return settingsModel_.hasPin(); }
QString AppController::settingsKeyStorageSummary() const { return settingsModel_.keyStorageSummary(); }
QString AppController::settingsKeyStorageBackend() const { return settingsModel_.keyStorageBackend(); }
QString AppController::settingsErrorMessage() const { return settingsModel_.errorMessage(); }
bool AppController::settingsClearingPin() const { return settingsModel_.clearingPin(); }

QString AppController::boxKeyStorageSummary() const { return keyStorage_.status().summary; }

QString AppController::boxKeyStorageBackend() const
{
    return core::keyBackendName(keyStorage_.status().newKeyBackend);
}

QString AppController::boxConfigPath() const
{
    return options_.boxConfigPath.isEmpty() ? core::BoxConfig::defaultPath() : options_.boxConfigPath;
}

void AppController::openBoxSettings()
{
    boxSettingsStatusMessage_.clear();
    setRoute(QStringLiteral("boxSettings"));
    emit boxSettingsChanged();
}

void AppController::closeBoxSettings()
{
    boxSettingsStatusMessage_.clear();
    emit boxSettingsChanged();
    if (activeMember_.hasActiveMember()) setRoute(QStringLiteral("shell"));
    else if (memberStore_.count() > 0) setRoute(QStringLiteral("picker"));
    else setRoute(QStringLiteral("signIn"));
}

void AppController::setBoxRefreshRateMatching(bool enabled)
{
    QString error;
    if (!core::BoxConfig::persistRefreshRateMatching(boxConfigPath(), enabled, &error)) {
        boxSettingsStatusMessage_ = error.isEmpty()
            ? QStringLiteral("The box settings could not be saved.") : error;
        emit boxSettingsChanged();
        return;
    }
    boxRefreshRateMatching_ = enabled;
    options_.refreshRateMatching = enabled;
    videoEngine_.setRefreshRateMatchingEnabled(enabled);
    boxSettingsStatusMessage_ = enabled ? QStringLiteral("Refresh-rate matching is on.")
                                        : QStringLiteral("Refresh-rate matching is off.");
    emit boxSettingsChanged();
}

void AppController::toggleBoxRefreshRateMatching()
{
    setBoxRefreshRateMatching(!boxRefreshRateMatching_);
}

bool AppController::musicPlaying() const
{
    return playbackQueue_.isPlaying();
}

void AppController::handleDeviceFlowChanged()
{
    const QString state = deviceFlow_.stateName();
    lastDeviceFlowState_ = state;
    emit signInChanged();
}

bool AppController::serverConfigured() const
{
    return options_.serverBaseUrl.isValid() && !options_.serverBaseUrl.isEmpty();
}

void AppController::startInitialRoute()
{
    lastDeviceFlowState_ = deviceFlow_.stateName();
    if (!serverConfigured()) {
        route_ = QStringLiteral("serverSetup");
        emit routeChanged();
        return;
    }
    if (memberStore_.count() == 0) {
        route_ = QStringLiteral("signIn");
        beginNewMemberSignIn();
        emit routeChanged();
        return;
    }
    route_ = activeMember_.hasActiveMember() ? QStringLiteral("shell") : QStringLiteral("picker");
    emit routeChanged();
}

void AppController::computeRoute()
{
    QString next;
    if (!serverConfigured()) next = QStringLiteral("serverSetup");
    else if (memberStore_.count() == 0) next = QStringLiteral("signIn");
    else if (activeMember_.hasActiveMember()) next = QStringLiteral("shell");
    else next = QStringLiteral("picker");
    setRoute(next);
}

void AppController::setRoute(const QString &route)
{
    if (route_ == route) return;
    route_ = route;
    emit routeChanged();
}

bool AppController::saveServerUrl(const QString &text)
{
    QString error;
    const QString normalized = core::BoxConfig::normalizeServerUrl(text, &error);
    if (normalized.isEmpty()) {
        serverSetupErrorMessage_ = error.isEmpty()
            ? QStringLiteral("Enter a valid server address.") : error;
        emit serverSetupChanged();
        return false;
    }
    const QUrl url(normalized);
    if (!core::BoxConfig::persistServerUrl(boxConfigPath(), url, &error)) {
        serverSetupErrorMessage_ = error.isEmpty()
            ? QStringLiteral("The server address could not be saved.") : error;
        emit serverSetupChanged();
        return false;
    }
    serverSetupErrorMessage_.clear();
    options_.serverBaseUrl = url;
    flowApi_.setBaseUrl(url);
    memberManager_.setServerBaseUrl(url);
    liveSessions_.setServerBaseUrl(url);
    memberStore_.setServerBaseUrl(url);
    boxServerUrl_ = normalized;
    const core::BoxConfig saved = core::BoxConfig::load(boxConfigPath());
    if (saved.isValid()) {
        boxRefreshRateMatching_ = saved.refreshRateMatching();
        options_.refreshRateMatching = boxRefreshRateMatching_;
        options_.deviceName = saved.deviceName();
        videoEngine_.setRefreshRateMatchingEnabled(boxRefreshRateMatching_);
    }
    emit boxSettingsChanged();
    emit serverSetupChanged();
    if (!liveSessionsStarted_) {
        liveSessions_.start();
        liveSessionsStarted_ = true;
    }
    if (memberStore_.count() == 0) {
        setRoute(QStringLiteral("signIn"));
        beginNewMemberSignIn();
        return true;
    }
    route_ = activeMember_.hasActiveMember() ? QStringLiteral("shell") : QStringLiteral("picker");
    emit routeChanged();
    return true;
}

void AppController::beginNewMemberSignIn()
{
    deviceFlow_.setActive(true);
    deviceFlow_.startNewMemberSignIn(options_.deviceName);
    emit signInChanged();
}

void AppController::retrySignIn()
{
    deviceFlow_.setActive(true);
    deviceFlow_.retryNow();
    emit signInChanged();
}

void AppController::addMemberRequested()
{
    setRoute(QStringLiteral("signIn"));
    explicitSignIn_ = true;
    beginNewMemberSignIn();
}

void AppController::startReapproval(const QString &memberId)
{
    deviceFlow_.setActive(true);
    deviceFlow_.startReapproval(memberId, options_.deviceName);
    emit signInChanged();
}

void AppController::submitPickerPin(const QString &memberId, const QString &pin)
{
    const core::PinStore::Result result = pinService_.checkPin(memberId, pin);
    emit pickerEntriesChanged();
    if (result.ok()) {
        emit pickerPinResult(true, {}, result.remainingAttempts, 0);
        return;
    }
    emit pickerPinResult(false, describePinFailure(result), result.remainingAttempts,
                        result.lockedForSeconds);
}

core::ApiClient *AppController::apiForMember(const QString &memberId) const
{
    if (memberId.isEmpty()) return nullptr;
    if (core::MemberLiveSession *session = liveSessions_.session(memberId)) return session->apiClient();
    if (activeMember_.memberId() == memberId) return activeApi_.data();
    return nullptr;
}

void AppController::attachLiveSession(const QString &memberId)
{
    core::MemberLiveSession *session = liveSessions_.session(memberId);
    if (session == nullptr) return;
    session->setAdapter(tvAdapter_.get());
    if (memberId == activeMember_.memberId()) bindActiveMemberClient(memberId);
}

void AppController::handleDesktopSessionEnded()
{
    playbackSession_->handleSessionEnded();
    partyClient_.handleSessionEnded();
}

void AppController::setDesktopSession(core::ApiClient *api, const QString &account, core::LiveSocket *socket,
                                      const QString &userId)
{
    const bool sameAccount = desktopAccount_ == account && desktopSocket_ == socket;
    desktopAccount_ = account;
    desktopSocket_ = socket;
    desktopUserId_ = userId;
    if (desktopApi_ == api) {
        if (!desktopMode_ || sameAccount) return;
        partyClient_.attach(nullptr, {}, nullptr);
        // The account keeps its own queue, so the session gives back the one it showed first.
        playbackSession_->attach(nullptr, {}, nullptr);
        musicEngine_.setAccount(account);
        playbackSession_->attach(api, account, socket);
        partyClient_.attach(api, userId, socket);
        return;
    }
    partyClient_.attach(nullptr, {}, nullptr);
    playbackSession_->leave();
    // Saves the queue that the reset clears.
    musicEngine_.setAccount({});
    if (desktopMode_) resetPlaybackForMemberSwitch();
    desktopApi_ = api;
    bindActiveMemberClient(activeMember_.memberId());
}

void AppController::setDesktopMode(bool desktop)
{
    if (desktopMode_ == desktop) return;
    partyClient_.attach(nullptr, {}, nullptr);
    playbackSession_->leave();
    musicEngine_.setAccount({});
    resetPlaybackForMemberSwitch();
    desktopMode_ = desktop;
    // The TV's arbitration has no screen to ask on in desktop mode, and its members' media would
    // play as the desktop account.
    sendArbitrator_.setReceiving(!desktop);
    playerSession_.setWatchTogetherReporter(desktop ? nullptr : &togetherReporter_);
    clearViewingData();
    clearCreditWarning();
    bindActiveMemberClient(activeMember_.memberId());
    if (!desktop && activeMember_.hasActiveMember()) {
        homeModel_.reload();
        refreshViewingAll();
    }
}

void AppController::sendViewingProgress(const QString &videoId, const QJsonObject &body,
                                        std::function<void(bool, const QString &)> done)
{
    const QString path = playback::ViewingProgressReporter::progressPath(videoId);
    core::MemberLiveSession *session = desktopMode_ ? nullptr : liveSessions_.session(activeMember_.memberId());
    if (session != nullptr) {
        session->queueReport(path, body);
        if (done) done(true, {});
        return;
    }
    core::ApiClient *api = desktopMode_ ? desktopApi_.data() : activeApi_.data();
    if (api == nullptr) {
        if (done) done(false, QStringLiteral("No authenticated API client is available."));
        return;
    }
    api->postJson(path, body, [done](const core::ApiResponse &response) {
        if (!done) return;
        // A refused report never succeeds later and would hold back every report after it; only a
        // lost connection, a throttled request or a server failure is worth another attempt.
        const bool retriable = response.status == 0 || response.status == 401 || response.status == 408
                               || response.status == 429 || response.status >= 500;
        done(!retriable, retriable ? response.error : QString());
    });
}

void AppController::bindActiveMemberClient(const QString &memberId)
{
    activeApi_ = nullptr;
    if (!memberId.isEmpty()) {
        if (core::MemberLiveSession *session = liveSessions_.session(memberId)) {
            activeApi_ = session->apiClient();
        }
    }
    core::ApiClient *playbackApi = desktopMode_ ? desktopApi_.data() : activeApi_.data();
    homeModel_.setApiClient(playbackApi);
    gridModel_.setApiClient(playbackApi);
    detailModel_.setApiClient(playbackApi);
    searchModel_.setApiClient(playbackApi);
    lyricsModel_.setApiClient(playbackApi);
    adapter_->setLocalPlayback(desktopMode_);
    adapter_->setCatalog(&songLookup_, playbackApi);
    songLookup_.setApiClient(playbackApi);
    musicEngine_.setLocalPlayback(desktopMode_);
    musicEngine_.setApiClient(playbackApi);
    if (desktopMode_) musicEngine_.setAccount(desktopAccount_);
    videoEngine_.setApiClient(playbackApi);
    playerSession_.setApiClient(playbackApi);
    discMenu_.setApiClient(playbackApi);
    core::MemberLiveSession *session = liveSessions_.session(memberId);
    discMenu_.setLiveSocket(desktopMode_ ? desktopSocket_.data() : session != nullptr ? session->socket() : nullptr);
    viewingClient_ = playbackApi != nullptr ? std::make_unique<core::ViewingClient>(playbackApi)
                                            : std::unique_ptr<core::ViewingClient>();
    if (desktopMode_) {
        playbackSession_->attach(desktopApi_, desktopAccount_, desktopSocket_);
        partyClient_.attach(desktopApi_, desktopUserId_, desktopSocket_);
    }
}

void AppController::connectPlaybackSession()
{
    core::PlaybackSessionClient *session = playbackSession_.get();
    connect(session, &core::PlaybackSessionClient::mirrorRequested, &musicEngine_, &playback::MusicEngine::mirrorQueue);
    connect(session, &core::PlaybackSessionClient::mirrorEnded, &musicEngine_, &playback::MusicEngine::endMirror);
    connect(session, &core::PlaybackSessionClient::releaseRequested, this,
            [this] { adapter_->stop([](const core::PlaybackAdapterResult &) {}); });
    connect(session, &core::PlaybackSessionClient::playRequested, this, &AppController::playIntent);

    const auto changed = [session] { session->localPlaybackChanged(); };
    connect(&playbackQueue_, &core::PlaybackQueue::queueChanged, session, [this] {
        songLookup_.remember(playbackQueue_.queue());
    });
    connect(&musicEngine_, &playback::MusicEngine::stateChanged, session, changed);
    connect(&musicEngine_, &playback::MusicEngine::currentTrackChanged, session, changed);
    connect(&videoEngine_, &playback::VideoPlaybackEngine::stateChanged, session, changed);
    connect(&videoEngine_, &playback::VideoPlaybackEngine::trackTimingChanged, session, changed);
    connect(&playerSession_, &playback::VideoPlayerSession::stateChanged, session, changed);
    connect(&playerSession_, &playback::VideoPlayerSession::tracksChanged, session, changed);
    connect(&musicEngine_, &playback::MusicEngine::positionChanged, session,
            &core::PlaybackSessionClient::localPositionChanged);
    connect(&videoEngine_, &playback::VideoPlaybackEngine::positionChanged, session,
            &core::PlaybackSessionClient::localPositionChanged);
}

void AppController::connectParty()
{
    using playback::PartyPlayback;
    // Closing the player steps out of a watch party, so while this device follows one it is open.
    const auto showVideo = [this] {
        if (party_->mode() != PartyPlayback::Mode::Following || !partyPlayer_->hasVideo()) return;
        if (playerTitle_ != partyPlayer_->title()) {
            playerTitle_ = partyPlayer_->title();
            emit playerOpenChanged();
        }
        setPlayerOpen(true);
    };
    connect(party_.get(), &PartyPlayback::changed, this, showVideo);
    connect(partyPlayer_.get(), &playback::PartyPlayer::changed, this, showVideo);
    connect(partyPlayer_.get(), &EnginePartyPlayer::videoDismissed, this, &AppController::finishLeavePlayer);
    connect(party_.get(), &PartyPlayback::pendingStartChanged, this, [this] {
        if (!party_->pendingStart().isEmpty()) musicEngine_.dropStart();
    });
    connect(party_.get(), &PartyPlayback::playRequested, this, [this](const core::PlaybackIntent &intent) {
        if (!authority_.offer(intent)) playIntent(intent);
    });
}

void AppController::playIntent(const core::PlaybackIntent &intent)
{
    using Action = core::PlaybackIntent::Action;
    if (intent.start) return intent.start();
    const QString id = intent.media.value(QStringLiteral("publicId")).toString();
    const QString kind = intent.media.value(QStringLiteral("kind")).toString();
    if (intent.action == Action::Next) return musicEngine_.next();
    if (intent.action == Action::Previous) return musicEngine_.previous();
    if (intent.action != Action::Load) {
        if (kind == QStringLiteral("video")) videoEngine_.resume();
        else musicEngine_.play();
        return;
    }
    if (kind == QStringLiteral("song")) {
        musicEngine_.startQueue(intent.tracks, intent.index, intent.value, false);
        return;
    }
    const QJsonObject viewing = intent.media.value(QStringLiteral("viewing")).toObject();
    startVideoPlayback(buildVideoRequest(id, viewing.value(QStringLiteral("titleKind")).toString(),
                                         viewing.value(QStringLiteral("titleId")).toString(), intent.title,
                                         intent.value));
}

void AppController::onActiveMemberChanged()
{
    const QString memberId = activeMember_.memberId();
    bindActiveMemberClient(memberId);
    resetPlaybackForMemberSwitch();
    clearCreditWarning();
    emit activeMemberIdChanged();
    if (!memberId.isEmpty()) {
        homeModel_.reload();
        refreshViewingAll();
        if (route_ != QStringLiteral("memberSettings")) setRoute(QStringLiteral("shell"));
    } else {
        homeModel_.reload();
        clearViewingData();
        if (route_ == QStringLiteral("shell") || route_ == QStringLiteral("picker")) computeRoute();
    }
}

void AppController::activateMember(const QString &memberId)
{
    const auto member = memberStore_.find(memberId);
    if (!member) {
        emit memberSwitchFinished(false, QStringLiteral("The member entry does not exist."));
        return;
    }
    if (member->needsApproval) {
        setRoute(QStringLiteral("picker"));
        emit memberSwitchFinished(false, QStringLiteral("This member needs to approve the box again."));
        return;
    }
    QPointer<AppController> self(this);
    activeMember_.switchTo(memberId, [self, memberId](bool ok, const QString &error) {
        if (!self) return;
        if (!ok) {
            emit self->memberSwitchFinished(false, error);
            return;
        }
        if (self->activeMember_.memberId() == memberId) self->setRoute(QStringLiteral("shell"));
        emit self->memberSwitchFinished(true, {});
    });
}

void AppController::chooseShellMember(const QString &memberId)
{
    const auto member = memberStore_.find(memberId);
    if (!member) return;
    if (member->needsApproval || pinStore_.hasPin(memberId)) {
        setRoute(QStringLiteral("picker"));
        return;
    }
    activateMember(memberId);
}

void AppController::startWatchTogether(const QVariantList &memberIds, const QString &starterId)
{
    QStringList ids;
    for (const QVariant &value : memberIds) {
        const QString id = value.toString();
        if (!id.isEmpty() && !ids.contains(id)) ids.append(id);
    }
    if (!watchTogether_.start(ids, starterId)) {
        emit memberSwitchFinished(false, watchTogether_.lastError());
        return;
    }
    const QString starter = watchTogether_.starterId();
    QPointer<AppController> self(this);
    activeMember_.switchTo(starter, [self](bool ok, const QString &error) {
        if (!self) return;
        if (!ok) {
            emit self->memberSwitchFinished(false, error);
            return;
        }
        self->setRoute(QStringLiteral("shell"));
        emit self->memberSwitchFinished(true, {});
    });
}

void AppController::openMemberSettings(const QString &memberId)
{
    settingsModel_.setMemberId(memberId);
    settingsMemberId_ = memberId;
    settingsStatusMessage_.clear();
    setRoute(QStringLiteral("memberSettings"));
    emit memberSettingsChanged();
}

void AppController::closeMemberSettings()
{
    if (pinService_.isApprovingClear()) pinService_.cancelClearPin();
    settingsStatusMessage_.clear();
    settingsModel_.setMemberId(QString());
    settingsMemberId_.clear();
    emit memberSettingsChanged();
    if (activeMember_.hasActiveMember()) setRoute(QStringLiteral("shell"));
    else if (memberStore_.count() > 0) setRoute(QStringLiteral("picker"));
    else setRoute(QStringLiteral("signIn"));
}

void AppController::setMemberPin(const QString &pin)
{
    const bool ok = settingsModel_.setPin(pin);
    settingsStatusMessage_.clear();
    emit memberSettingsChanged();
    if (ok) {
        emit memberSettingsPinResult(true, {}, core::PinStore::kMaxFailedAttempts, 0);
        return;
    }
    const QString memberId = settingsModel_.memberId();
    const int attempts = memberId.isEmpty() ? 0 : pinStore_.remainingAttempts(memberId);
    emit memberSettingsPinResult(false, settingsModel_.errorMessage(), attempts,
                                 settingsModel_.lockedForSeconds());
}

void AppController::changeMemberPin(const QString &currentPin, const QString &newPin)
{
    const bool ok = settingsModel_.changePin(currentPin, newPin);
    settingsStatusMessage_.clear();
    emit memberSettingsChanged();
    if (ok) {
        emit memberSettingsPinResult(true, {}, core::PinStore::kMaxFailedAttempts, 0);
        return;
    }
    const QString memberId = settingsModel_.memberId();
    const int attempts = memberId.isEmpty() ? 0 : pinStore_.remainingAttempts(memberId);
    emit memberSettingsPinResult(false, settingsModel_.errorMessage(), attempts,
                                 settingsModel_.lockedForSeconds());
}

void AppController::clearMemberPin()
{
    settingsStatusMessage_.clear();
    settingsModel_.clearPin();
    emit memberSettingsChanged();
}

void AppController::cancelPinApproval()
{
    if (pinService_.isApprovingClear()) pinService_.cancelClearPin();
    pinApprovalActive_ = false;
    emit pinApprovalChanged();
    emit memberSettingsChanged();
}

void AppController::updateMusicPlaying()
{
    emit musicPlayingChanged();
}

void AppController::updateWatchTogetherPlaybackActive()
{
    const QString musicState = musicEngine_.state();
    const QString videoState = videoEngine_.state();
    const bool active = musicState == QStringLiteral("playing") || musicState == QStringLiteral("loading")
                        || musicState == QStringLiteral("paused")
                        || videoState == QStringLiteral("playing") || videoState == QStringLiteral("loading")
                        || videoState == QStringLiteral("negotiating") || videoState == QStringLiteral("paused");
    watchTogether_.setPlaybackActive(active);
}

void AppController::resetPlaybackForMemberSwitch()
{
    adapter_->stop([](const core::PlaybackAdapterResult &) {});
    if (musicEngine_.state() != QStringLiteral("idle")) musicEngine_.stop();
    if (videoEngine_.state() != QStringLiteral("idle")) videoEngine_.stop();
    videoEngine_.progressReporter()->discardPending();
    playbackQueue_.clear();
    discMenu_.close();
    discFeature_.reset();
    setPlayerOpen(false);
    setVideoError({});
    playerTitle_.clear();
    updateWatchTogetherPlaybackActive();
}

void AppController::clearViewingData()
{
    ++moviesHomeGeneration_;
    ++tvHomeGeneration_;
    ++moviesGridGeneration_;
    ++seriesGridGeneration_;
    ++movieDetailGeneration_;
    ++seriesDetailGeneration_;
    movieContinueWatching_.clear();
    tvContinueWatching_.clear();
    upNext_.clear();
    upNextItems_.clear();
    movies_.clear();
    movieItems_.clear();
    series_.clear();
    seriesItems_.clear();
    moviesLoading_ = false;
    moviesUnreachable_ = false;
    moviesError_.clear();
    tvLoading_ = false;
    tvUnreachable_ = false;
    tvError_.clear();
    moviesGridLoading_ = false;
    moviesGridUnreachable_ = false;
    moviesGridError_.clear();
    seriesGridLoading_ = false;
    seriesGridUnreachable_ = false;
    seriesGridError_.clear();
    clearViewingDetail();
    emit viewingChanged();
}

void AppController::clearViewingDetail()
{
    movieDetail_ = {};
    movieCredits_.clear();
    movieViewing_ = {};
    movieDetailLoading_ = false;
    movieDetailUnreachable_ = false;
    movieDetailError_.clear();
    currentMovieId_.clear();
    currentMovieTitle_.clear();
    seriesDetail_ = {};
    seriesEpisodes_.clear();
    seriesCredits_.clear();
    seriesNextEpisode_ = {};
    seriesNextEpisodeId_.clear();
    seriesDetailLoading_ = false;
    seriesDetailUnreachable_ = false;
    seriesDetailError_.clear();
    currentSeriesId_.clear();
    currentSeriesName_.clear();
    currentEpisodes_.clear();
    emit viewingChanged();
}

void AppController::refreshViewingAll()
{
    refreshMoviesHome();
    refreshTvHome();
    refreshMovies();
    refreshSeries();
}

void AppController::refreshViewing()
{
    refreshViewingAll();
}

void AppController::refreshMoviesHome()
{
    const quint64 generation = ++moviesHomeGeneration_;
    if (viewingClient_ == nullptr) {
        movieContinueWatching_.clear();
        moviesLoading_ = false;
        moviesError_.clear();
        moviesUnreachable_ = false;
        emit viewingChanged();
        return;
    }
    moviesLoading_ = true;
    moviesUnreachable_ = false;
    moviesError_.clear();
    emit viewingChanged();
    auto remaining = std::make_shared<int>(2);
    QPointer<AppController> self(this);
    const auto finishOne = [self, generation, remaining] {
        if (!self || generation != self->moviesHomeGeneration_) return;
        --(*remaining);
        if (*remaining <= 0) self->moviesLoading_ = false;
        emit self->viewingChanged();
    };
    viewingClient_->fetchContinueWatching(QStringLiteral("movie"),
        [self, generation, finishOne](bool ok, const QList<core::ViewingItem> &items, const QString &error) {
            if (!self || generation != self->moviesHomeGeneration_) return;
            if (ok) {
                self->movieContinueWatching_ = viewingItemsToList(items);
                self->moviesUnreachable_ = false;
            } else {
                self->moviesError_ = error;
                self->moviesUnreachable_ = looksUnreachable(error);
            }
            finishOne();
        });
    viewingClient_->fetchUpNext(
        [self, generation, finishOne](bool ok, const QList<core::ViewingItem> &items, const QString &error) {
            if (!self || generation != self->moviesHomeGeneration_) return;
            if (ok) {
                self->upNext_ = viewingItemsToList(items);
                self->upNextItems_ = items;
            } else {
                if (self->moviesError_.isEmpty()) self->moviesError_ = error;
                self->moviesUnreachable_ = self->moviesUnreachable_ || looksUnreachable(error);
            }
            finishOne();
        });
}

void AppController::refreshTvHome()
{
    const quint64 generation = ++tvHomeGeneration_;
    if (viewingClient_ == nullptr) {
        tvContinueWatching_.clear();
        tvLoading_ = false;
        tvError_.clear();
        tvUnreachable_ = false;
        emit viewingChanged();
        return;
    }
    tvLoading_ = true;
    tvUnreachable_ = false;
    tvError_.clear();
    emit viewingChanged();
    auto remaining = std::make_shared<int>(2);
    QPointer<AppController> self(this);
    const auto finishOne = [self, generation, remaining] {
        if (!self || generation != self->tvHomeGeneration_) return;
        --(*remaining);
        if (*remaining <= 0) self->tvLoading_ = false;
        emit self->viewingChanged();
    };
    viewingClient_->fetchContinueWatching(QStringLiteral("episode"),
        [self, generation, finishOne](bool ok, const QList<core::ViewingItem> &items, const QString &error) {
            if (!self || generation != self->tvHomeGeneration_) return;
            if (ok) {
                self->tvContinueWatching_ = viewingItemsToList(items);
                self->tvUnreachable_ = false;
            } else {
                self->tvError_ = error;
                self->tvUnreachable_ = looksUnreachable(error);
            }
            finishOne();
        });
    viewingClient_->fetchUpNext(
        [self, generation, finishOne](bool ok, const QList<core::ViewingItem> &items, const QString &error) {
            if (!self || generation != self->tvHomeGeneration_) return;
            if (ok) {
                self->upNext_ = viewingItemsToList(items);
                self->upNextItems_ = items;
            } else {
                if (self->tvError_.isEmpty()) self->tvError_ = error;
                self->tvUnreachable_ = self->tvUnreachable_ || looksUnreachable(error);
            }
            finishOne();
        });
}

void AppController::refreshMovies()
{
    const quint64 generation = ++moviesGridGeneration_;
    if (viewingClient_ == nullptr) {
        movies_.clear();
        moviesGridLoading_ = false;
        moviesGridError_.clear();
        moviesGridUnreachable_ = false;
        emit viewingChanged();
        return;
    }
    moviesGridLoading_ = true;
    moviesGridUnreachable_ = false;
    moviesGridError_.clear();
    emit viewingChanged();
    QPointer<AppController> self(this);
    viewingClient_->fetchMovies([self, generation](bool ok, const QList<core::Movie> &items, const QString &error) {
        if (!self || generation != self->moviesGridGeneration_) return;
        self->moviesGridLoading_ = false;
        if (ok) {
            self->movieItems_ = items;
            self->movies_ = moviesToList(items);
            self->moviesGridUnreachable_ = false;
            self->moviesGridError_.clear();
        } else {
            self->moviesGridError_ = error;
            self->moviesGridUnreachable_ = looksUnreachable(error);
        }
        emit self->viewingChanged();
    });
}

void AppController::refreshSeries()
{
    const quint64 generation = ++seriesGridGeneration_;
    if (viewingClient_ == nullptr) {
        series_.clear();
        seriesGridLoading_ = false;
        seriesGridError_.clear();
        seriesGridUnreachable_ = false;
        emit viewingChanged();
        return;
    }
    seriesGridLoading_ = true;
    seriesGridUnreachable_ = false;
    seriesGridError_.clear();
    emit viewingChanged();
    QPointer<AppController> self(this);
    viewingClient_->fetchSeries([self, generation](bool ok, const QList<core::Series> &items, const QString &error) {
        if (!self || generation != self->seriesGridGeneration_) return;
        self->seriesGridLoading_ = false;
        if (ok) {
            self->seriesItems_ = items;
            self->series_ = seriesToList(items);
            self->seriesGridUnreachable_ = false;
            self->seriesGridError_.clear();
        } else {
            self->seriesGridError_ = error;
            self->seriesGridUnreachable_ = looksUnreachable(error);
        }
        emit self->viewingChanged();
    });
}

void AppController::openMovieDetail(const QString &publicId)
{
    currentMovieId_ = publicId;
    currentMovieTitle_.clear();
    movieDetail_ = {};
    movieCredits_.clear();
    movieViewing_ = {};
    movieDetailLoading_ = true;
    movieDetailUnreachable_ = false;
    movieDetailError_.clear();
    emit viewingChanged();
    const quint64 generation = ++movieDetailGeneration_;
    if (viewingClient_ == nullptr) {
        movieDetailLoading_ = false;
        movieDetailError_ = QStringLiteral("No authenticated API client is available.");
        movieDetailUnreachable_ = false;
        emit viewingChanged();
        return;
    }
    QPointer<AppController> self(this);
    viewingClient_->fetchMovieDetail(publicId,
        [self, generation, publicId](bool ok, const core::MovieDetail &detail, const QString &error) {
            if (!self || generation != self->movieDetailGeneration_) return;
            self->movieDetailLoading_ = false;
            if (!ok) {
                self->movieDetailError_ = error;
                self->movieDetailUnreachable_ = looksUnreachable(error);
                emit self->viewingChanged();
                return;
            }
            self->movieDetail_ = movieToMap(detail.movie);
            self->movieCredits_ = creditsToList(detail.credits);
            self->currentMovieTitle_ = detail.movie.title;
            for (const QVariant &row : self->movieContinueWatching_) {
                const QVariantMap map = row.toMap();
                if (map.value(QStringLiteral("titleKind")).toString() == QStringLiteral("movie")
                    && map.value(QStringLiteral("titleId")).toString() == publicId) {
                    self->movieViewing_ = map;
                    break;
                }
            }
            self->movieDetailUnreachable_ = false;
            self->movieDetailError_.clear();
            emit self->viewingChanged();
            self->ensureAccess(QStringLiteral("movie"), publicId,
                               [](const QVariantList &, const QStringList &, const QString &) {});
        });
}

void AppController::reloadMovieDetail()
{
    if (!currentMovieId_.isEmpty()) openMovieDetail(currentMovieId_);
}

void AppController::openSeriesDetail(const QString &publicId)
{
    currentSeriesId_ = publicId;
    currentSeriesName_.clear();
    seriesDetail_ = {};
    seriesEpisodes_.clear();
    seriesCredits_.clear();
    seriesNextEpisode_ = {};
    seriesNextEpisodeId_.clear();
    currentEpisodes_.clear();
    seriesDetailLoading_ = true;
    seriesDetailUnreachable_ = false;
    seriesDetailError_.clear();
    emit viewingChanged();
    const quint64 generation = ++seriesDetailGeneration_;
    if (viewingClient_ == nullptr) {
        seriesDetailLoading_ = false;
        seriesDetailError_ = QStringLiteral("No authenticated API client is available.");
        seriesDetailUnreachable_ = false;
        emit viewingChanged();
        return;
    }
    QPointer<AppController> self(this);
    viewingClient_->fetchSeriesDetail(publicId, std::nullopt,
        [self, generation, publicId](bool ok, const core::SeriesDetail &detail, const QString &error) {
            if (!self || generation != self->seriesDetailGeneration_) return;
            self->seriesDetailLoading_ = false;
            if (!ok) {
                self->seriesDetailError_ = error;
                self->seriesDetailUnreachable_ = looksUnreachable(error);
                emit self->viewingChanged();
                return;
            }
            self->seriesDetail_ = seriesToMap(detail.series);
            self->seriesEpisodes_ = episodesToList(detail.episodes);
            self->seriesCredits_ = creditsToList(detail.credits);
            self->currentSeriesName_ = detail.series.name;
            self->currentEpisodes_ = detail.episodes;
            self->seriesNextEpisode_ = {};
            self->seriesNextEpisodeId_.clear();
            for (const core::ViewingItem &row : self->upNextItems_) {
                if (row.titleKind != QStringLiteral("episode")) continue;
                bool foundEpisode = false;
                for (const core::Episode &episode : detail.episodes) {
                    if (episode.publicId == row.titleId) {
                        foundEpisode = true;
                        break;
                    }
                }
                if (foundEpisode) {
                    self->seriesNextEpisode_ = viewingItemToMap(row);
                    self->seriesNextEpisodeId_ = row.titleId;
                    break;
                }
            }
            self->seriesDetailUnreachable_ = false;
            self->seriesDetailError_.clear();
            emit self->viewingChanged();
            self->ensureAccess(QStringLiteral("series"), publicId,
                               [](const QVariantList &, const QStringList &, const QString &) {});
        });
}

void AppController::reloadSeriesDetail()
{
    if (!currentSeriesId_.isEmpty()) openSeriesDetail(currentSeriesId_);
}

void AppController::applyAccessResult(const core::WatchTogetherAccess::Result &result, const QString &key,
                                      const QStringList &memberIds)
{
    accessTitleKey_ = key;
    accessMemberIds_ = memberIds;
    accessExcludedMembers_ = result.excludedMembers();
    accessExcludedIds_ = result.deniedIds;
    accessWarning_ = result.warningText();
    setCreditWarning(accessExcludedMembers_, accessWarning_);
    togetherReporter_.setExcludedMemberIds(result.deniedIds);
}

void AppController::clearCreditWarning()
{
    ++accessGeneration_;
    accessTitleKey_.clear();
    accessMemberIds_.clear();
    accessExcludedMembers_.clear();
    accessExcludedIds_.clear();
    accessWarning_.clear();
    excludedMemberIds_.clear();
    creditExcludedMembers_.clear();
    creditWarning_.clear();
    playbackCreditWarning_.clear();
    togetherReporter_.clearExcludedMemberIds();
    emit creditWarningChanged();
}

void AppController::setCreditWarning(const QVariantList &excluded, const QString &warning)
{
    creditExcludedMembers_ = excluded;
    creditWarning_ = warning;
    playbackCreditWarning_ = warning;
    emit creditWarningChanged();
}

void AppController::ensureAccess(const QString &titleKind, const QString &titleId,
                                 std::function<void(const QVariantList &, const QStringList &,
                                                    const QString &)> callback)
{
    if (desktopMode_ || !watchTogether_.isWatchingTogether() || titleId.isEmpty()) {
        clearCreditWarning();
        if (callback) callback({}, {}, {});
        return;
    }
    const QString key = titleKind + QLatin1Char(':') + titleId;
    const QStringList memberIds = watchTogether_.memberIds();
    if (accessTitleKey_ == key && accessMemberIds_ == memberIds) {
        if (callback) callback(accessExcludedMembers_, accessExcludedIds_, accessWarning_);
        return;
    }
    const quint64 generation = ++accessGeneration_;
    QPointer<AppController> self(this);
    accessChecks_.checkAccess(titleKind, titleId, memberIds,
        [self, generation, key, memberIds, callback](const core::WatchTogetherAccess::Result &result) {
            if (!self || generation != self->accessGeneration_) return;
            if (!self->watchTogether_.isWatchingTogether()) {
                self->clearCreditWarning();
                if (callback) callback({}, {}, {});
                return;
            }
            self->applyAccessResult(result, key, memberIds);
            if (callback) callback(result.excludedMembers(), result.deniedIds, result.warningText());
        });
}

playback::VideoPlaybackRequest AppController::buildVideoRequest(const QString &videoId,
                                                                const QString &titleKind,
                                                                const QString &titleId,
                                                                const QString &title,
                                                                double startSeconds) const
{
    playback::VideoPlaybackRequest request;
    request.videoId = videoId;
    request.titleKind = titleKind.isEmpty() ? QStringLiteral("movie") : titleKind;
    request.titleId = titleId.isEmpty() ? videoId : titleId;
    request.title = title.isEmpty() ? request.titleId : title;
    request.startPosition = std::max(0.0, startSeconds);
    return request;
}

bool AppController::videoHasDiscMenu(const QString &videoId) const
{
    if (videoId.isEmpty()) return false;
    const auto containsDiscMenu = [&videoId](const QVariantList &videos) {
        for (const QVariant &value : videos) {
            const QVariantMap video = value.toMap();
            if (video.value(QStringLiteral("publicId")).toString() != videoId) continue;
            return video.value(QStringLiteral("source")).toMap().value(QStringLiteral("menu")).toBool();
        }
        return false;
    };
    if (containsDiscMenu(movieDetail_.value(QStringLiteral("videos")).toList())) return true;
    for (const QVariant &value : seriesEpisodes_) {
        if (containsDiscMenu(value.toMap().value(QStringLiteral("videos")).toList())) return true;
    }
    for (const QVariant &movieValue : movies_) {
        if (containsDiscMenu(movieValue.toMap().value(QStringLiteral("videos")).toList())) return true;
    }
    return false;
}

void AppController::startVideoPlayback(playback::VideoPlaybackRequest request, bool discMenu)
{
    if (request.videoId.isEmpty()) return;
    if (desktopMode_) {
        core::PlaybackIntent intent;
        intent.action = core::PlaybackIntent::Action::Load;
        intent.media = videoMedia(request.videoId, request.titleKind, request.titleId);
        intent.value = request.startPosition;
        intent.title = request.title;
        // A disc menu, what it plays and a downloaded file exist only on this device.
        if (discMenu || request.discTitle || !request.localFile.isEmpty()) {
            intent.start = [this, request, discMenu] { startVideoPlayback(request, discMenu); };
        }
        if (authority_.offer(intent)) return;
    }
    if (musicEngine_.state() != QStringLiteral("idle")) musicEngine_.stop();
    playerTitle_ = request.title;
    setVideoError({});
    playbackCreditWarning_ = creditWarning_;
    emit creditWarningChanged();
    setPlayerOpen(true);
    // The TV opens a disc at its menu; the desktop pages have a separate action for it.
    if (discMenu || (!desktopMode_ && !request.discTitle && videoHasDiscMenu(request.videoId))) {
        discFeature_ = request;
        discMenu_.setRequestId(QUuid::createUuid().toString(QUuid::WithoutBraces));
        discMenu_.open(request.videoId);
        return;
    }
    discMenu_.close();
    discFeature_.reset();
    playerSession_.open(request);
}

void AppController::startAfterAccessCheck(const playback::VideoPlaybackRequest &request, bool discMenu)
{
    QPointer<AppController> self(this);
    ensureAccess(request.titleKind, request.titleId,
                 [self, request, discMenu](const QVariantList &, const QStringList &ids, const QString &warning) {
        if (!self) return;
        self->togetherReporter_.setExcludedMemberIds(ids);
        self->playbackCreditWarning_ = warning;
        emit self->creditWarningChanged();
        self->startVideoPlayback(request, discMenu);
    });
}

void AppController::playMovieVideo(const QString &videoId, double startSeconds)
{
    QString titleId = currentMovieId_;
    QString title = currentMovieTitle_;
    if (titleId.isEmpty()) {
        titleId = movieDetail_.value(QStringLiteral("publicId")).toString();
        title = movieDetail_.value(QStringLiteral("title")).toString();
    }
    if (titleId.isEmpty()) return;
    discExtras_.clear();
    startAfterAccessCheck(buildVideoRequest(videoId, QStringLiteral("movie"), titleId, title, startSeconds));
}

void AppController::playEpisodeVideo(const QString &videoId, double startSeconds)
{
    QString titleId;
    QString title;
    for (const core::Episode &episode : currentEpisodes_) {
        bool matches = episode.defaultVideoPublicId == videoId;
        if (!matches) {
            for (const core::VideoFile &video : episode.videos) {
                if (video.publicId == videoId) {
                    matches = true;
                    break;
                }
            }
        }
        if (!matches) continue;
        titleId = episode.publicId;
        title = episode.name;
        break;
    }
    if (titleId.isEmpty()) {
        titleId = videoId;
        title = currentSeriesName_;
    }
    discExtras_.clear();
    startAfterAccessCheck(buildVideoRequest(videoId, QStringLiteral("episode"), titleId, title, startSeconds));
}

std::optional<playback::VideoPlaybackRequest> AppController::viewingItemRequest(const QVariantMap &item) const
{
    const QString videoId = item.value(QStringLiteral("videoId")).toString();
    if (videoId.isEmpty()) return std::nullopt;
    return buildVideoRequest(videoId, item.value(QStringLiteral("titleKind")).toString(),
                             item.value(QStringLiteral("titleId")).toString(),
                             item.value(QStringLiteral("title")).toString(),
                             item.value(QStringLiteral("positionSeconds")).toDouble());
}

void AppController::playViewingItem(const QVariantMap &item)
{
    const auto request = viewingItemRequest(item);
    if (!request) return;
    discExtras_.clear();
    startAfterAccessCheck(*request);
}

void AppController::playDownload(const QVariantMap &download)
{
    playback::VideoPlaybackRequest request;
    request.videoId = download.value(QStringLiteral("videoPublicId")).toString();
    request.titleKind = download.value(QStringLiteral("titleKind")).toString();
    request.titleId = download.value(QStringLiteral("titleId")).toString();
    request.title = download.value(QStringLiteral("title")).toString();
    request.localFile = download.value(QStringLiteral("path")).toString();
    request.downloadId = download.value(QStringLiteral("downloadId")).toString();
    startVideoPlayback(request);
}

void AppController::openDiscMenu(const QVariantMap &item)
{
    const auto request = viewingItemRequest(item);
    if (!request) return;
    discExtras_.clear();
    const QVariantList extras = item.value(QStringLiteral("extras")).toList();
    for (const QVariant &value : extras) {
        const QVariantMap extra = value.toMap();
        const QString extraVideoId = extra.value(QStringLiteral("videoId")).toString();
        const QString extraTitleId = extra.value(QStringLiteral("titleId")).toString();
        if (!extraVideoId.isEmpty() && !extraTitleId.isEmpty()) discExtras_.insert(extraVideoId, extraTitleId);
    }
    discMenu_.setPopupSupported(item.value(QStringLiteral("format")).toString() == QStringLiteral("bluray"));
    startAfterAccessCheck(*request, true);
}

void AppController::playDiscFeature()
{
    if (!discFeature_) return;
    const playback::VideoPlaybackRequest feature = *discFeature_;
    discFeature_.reset();
    discMenu_.close();
    setVideoError({});
    playerTitle_ = feature.title;
    emit playerOpenChanged();
    playerSession_.open(feature);
}

void AppController::onDiscMenuTitle(const playback::VideoPlaybackRequest &titleRequest)
{
    playback::VideoPlaybackRequest merged = discFeature_.value_or(playback::VideoPlaybackRequest{});
    merged.videoId = titleRequest.videoId;
    merged.discTitle = true;
    merged.discTracks = titleRequest.discTracks;
    merged.requestId = titleRequest.requestId;
    merged.startPosition = titleRequest.startPosition;
    merged.startPaused = titleRequest.startPaused;
    if (!titleRequest.selectedSubtitleKey.isEmpty()) merged.selectedSubtitleKey = titleRequest.selectedSubtitleKey;
    if (titleRequest.frameRate > 0) merged.frameRate = titleRequest.frameRate;
    if (const QString extraId = discExtras_.value(titleRequest.videoId); !extraId.isEmpty()) {
        merged.titleKind = QStringLiteral("extra");
        merged.titleId = extraId;
    }
    if (merged.titleKind.isEmpty()) merged.titleKind = QStringLiteral("movie");
    if (merged.titleId.isEmpty()) {
        merged.titleId = currentMovieId_.isEmpty() ? merged.videoId : currentMovieId_;
    }
    if (merged.title.isEmpty()) {
        merged.title = currentMovieTitle_.isEmpty() ? merged.titleId : currentMovieTitle_;
    }
    playerTitle_ = merged.title;
    setVideoError({});
    setPlayerOpen(true);
    emit playerOpenChanged();
    if (!playerSession_.jumpWithinDiscTitle(merged)) playerSession_.open(merged);
}

void AppController::setPlayerOpen(bool open)
{
    if (playerOpen_ == open) return;
    playerOpen_ = open;
    emit playerOpenChanged();
}

void AppController::setVideoError(const QString &message)
{
    if (videoError_ == message) return;
    videoError_ = message;
    emit videoErrorChanged();
}

void AppController::requestLeavePlayer()
{
    if (!playerOpen_) return;
    if (partyPlayer_->hasVideo()) {
        // The party goes on, and coming back to it opens the player again.
        party_->stepOut();
        setPlayerOpen(false);
        return;
    }
    if (sendArbitrator_.leavePlayer()) {
        railPinMemberName_ = sendArbitrator_.railPinMemberName();
        railPinErrorMessage_ = sendArbitrator_.railPinErrorMessage();
        railPinLockedForSeconds_ = sendArbitrator_.railPinLockedForSeconds();
        railPinPromptOpen_ = true;
        emit railPinChanged();
        return;
    }
    finishLeavePlayer();
}

void AppController::finishLeavePlayer()
{
    // Closing the player is about this device, whoever has playback.
    const core::PlaybackAuthority::Driver driver(&authority_);
    // Pausing reports where the title was left.
    videoEngine_.pause();
    videoEngine_.stop();
    discMenu_.close();
    discFeature_.reset();
    setPlayerOpen(false);
    setVideoError({});
    updateWatchTogetherPlaybackActive();
}

void AppController::retryVideoPlayback()
{
    setVideoError({});
    if (partyPlayer_->hasVideo()) party_->retry();
    else playerSession_.retry();
}

void AppController::submitRailPin(const QString &pin)
{
    if (!railPinPromptOpen_) return;
    const QString memberId = activeMember_.memberId();
    const bool ok = sendArbitrator_.verifyRailPin(memberId, pin);
    railPinErrorMessage_ = sendArbitrator_.railPinErrorMessage();
    railPinLockedForSeconds_ = sendArbitrator_.railPinLockedForSeconds();
    if (ok) {
        railPinPromptOpen_ = false;
        railPinErrorMessage_.clear();
        railPinLockedForSeconds_ = 0;
        emit railPinChanged();
        finishLeavePlayer();
        return;
    }
    emit railPinChanged();
}

void AppController::cancelRailPin()
{
    if (!railPinPromptOpen_) return;
    railPinPromptOpen_ = false;
    railPinErrorMessage_.clear();
    railPinLockedForSeconds_ = 0;
    emit railPinChanged();
}

void AppController::shutdown()
{
    if (shuttingDown_) return;
    shuttingDown_ = true;
    if (input_) input_->stop();
    emit shutdownChanged();
    deviceFlow_.setActive(false);
    QPointer<AppController> self(this);
    const auto finished = [self, remaining = std::make_shared<int>(2)] {
        if (--*remaining > 0 || !self) return;
        self->shutdownComplete_ = true;
        emit self->shutdownChanged();
        emit self->shutdownFinished();
    };
    partyClient_.attach(nullptr, {}, nullptr);
    // Its report carries the position the engines are at.
    playbackSession_->leave(finished);
    if (musicEngine_.state() != QStringLiteral("idle")) musicEngine_.stop();
    if (videoEngine_.state() != QStringLiteral("idle")) videoEngine_.stop();
    discMenu_.close();
    liveSessions_.shutdown([finished](bool, const QString &) { finished(); });
}

} // namespace baander::app
