#include "app/app_controller.h"

#include "core/bridge/convert.h"
#include "core/platform_key_store.h"

#include <QDir>
#include <QJsonArray>
#include <QJsonObject>
#include <QPointer>
#include <QStandardPaths>

#include <initializer_list>
#include <map>
#include <memory>
#include <string>
#include <utility>

namespace baander::app {

namespace {

QString resolveDataDirectory(const QString &configured)
{
    if (!configured.isEmpty()) return configured;
    return QStandardPaths::writableLocation(QStandardPaths::AppDataLocation);
}

QVariantList rowsToQt(const client::Json &rows)
{
    return core::jsonToQt(rows).toArray().toVariantList();
}

QVariantMap titleToQt(const client::Json &title)
{
    return core::objectToQt(title).toVariantMap();
}

} // namespace

QString AppOptions::defaultAudioDriver()
{
#if defined(Q_OS_WIN)
    return QStringLiteral("wasapi");
#elif defined(Q_OS_MACOS)
    return QStringLiteral("coreaudio");
#else
    return QStringLiteral("pipewire");
#endif
}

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
    , playerSession_(&videoEngine_)
    , discMenu_()
    , players_{.authority = authority_.coreAuthority(),
               .queue = playbackQueue_.coreQueue(),
               .music = musicEngine_.coreMusic(),
               .radio = musicEngine_.radio()->corePlayer(),
               .video = videoEngine_.coreVideo(),
               .videoSession = playerSession_.coreSession(),
               .progress = videoEngine_.progressReporter()->coreProgress(),
               .songs = songLookup_.coreLookup()}
    , playbackCommands_(core::appLoop(), players_)
    , tvPlayer_(playbackCommands_, [this] { return !desktopMode_; })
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
    musicEngine_.setAudioDriver(options_.audioDriver);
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
    playerSession_.setWatchTogetherReporter(&togetherReporter_);
    discMenu_.setTitlePlaybackHandler([this](const playback::VideoPlaybackRequest &request) {
        coordinator_->playDiscTitle(request.toCore());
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

    musicEngine_.setAuthority(&authority_);
    videoEngine_.setAuthority(&authority_);
    connectPlayback();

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

    connect(&playbackQueue_, &core::PlaybackQueue::playingChanged, this, &AppController::updateMusicPlaying);
    connect(&musicEngine_, &playback::MusicEngine::stateChanged, this, [this] {
        updateMusicPlaying();
        updateWatchTogetherPlaybackActive();
    });
    connect(&videoEngine_, &playback::VideoPlaybackEngine::stateChanged, this,
            &AppController::updateWatchTogetherPlaybackActive);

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
    if (playerOpen()) {
        videoEngine_.stop();
        discMenu_.close();
    }
    nowPlaying_.reset();
    coordinator_.reset();
    party_.reset();
    partyPlayer_.reset();
    playbackSession_.reset();
    musicEngine_.setAccount({});
    musicEngine_.stop();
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

QVariantMap AppController::nowPlaying() const
{
    return core::objectToQt(client::toJson(nowPlaying_->item())).toVariantMap();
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
    emit pickerPinResult(false, result.error, result.remainingAttempts,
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
    session->setPlayer(&tvPlayer_);
    if (memberId != activeMember_.memberId()) return;
    bindActiveMemberClient();
    playForAccount();
}

void AppController::handleDesktopSessionEnded()
{
    coordinator_->handleSessionEnded();
}

void AppController::setDesktopSession(core::ApiClient *api, const QString &account, core::LiveSocket *socket,
                                      const QString &userId)
{
    desktopApi_ = api;
    desktopAccount_ = account;
    desktopSocket_ = socket;
    desktopUserId_ = userId;
    if (!desktopMode_) return;
    bindActiveMemberClient();
    playForAccount();
}

void AppController::setDesktopMode(bool desktop)
{
    if (desktopMode_ == desktop) return;
    desktopMode_ = desktop;
    // The TV's arbitration has no screen to ask on in desktop mode, and its members' media would
    // play as the desktop account.
    sendArbitrator_.setReceiving(!desktop);
    playerSession_.setWatchTogetherReporter(desktop ? nullptr : &togetherReporter_);
    titlePages_.clear();
    clearCreditWarning();
    bindActiveMemberClient();
    playForAccount();
    if (!desktop && activeMember_.hasActiveMember()) {
        homeModel_.reload();
        titlePages_.loadPages();
    }
}

void AppController::sendViewingProgress(const QString &videoId, const QJsonObject &body,
                                        std::function<void(bool, const QString &)> done)
{
    // The account of the players and not the active one: this may be what the last member watched.
    const client::PlaybackAccount &account = coordinator_->account();
    core::MemberLiveSession *session = account.local ? nullptr : liveSessions_.session(core::toQt(account.name));
    if (session != nullptr) {
        session->queueReport(playback::ViewingProgressReporter::progressPath(videoId), body);
        done(true, {});
        return;
    }
    client::sendProgress(account.api, {.videoId = core::toCore(videoId), .body = core::jsonToCore(body)},
                         [done](bool taken) { done(taken, {}); });
}

core::ApiClient *AppController::mediaApi() const
{
    return desktopMode_ ? desktopApi_.data() : activeApi_.data();
}

client::ApiClient *AppController::mediaCoreApi() const
{
    core::ApiClient *api = mediaApi();
    return api == nullptr ? nullptr : &api->coreClient();
}

void AppController::bindActiveMemberClient()
{
    core::MemberLiveSession *session = liveSessions_.session(activeMember_.memberId());
    activeApi_ = session == nullptr ? nullptr : session->apiClient();
    core::ApiClient *api = mediaApi();
    homeModel_.setApiClient(api);
    gridModel_.setApiClient(api);
    detailModel_.setApiClient(api);
    searchModel_.setApiClient(api);
    lyricsModel_.setApiClient(api);
    titlePages_.setApiClient(mediaCoreApi());
    discMenu_.setApiClient(api);
    discMenu_.setLiveSocket(desktopMode_ ? desktopSocket_.data() : session != nullptr ? session->socket() : nullptr);
}

void AppController::playForAccount()
{
    core::ApiClient *api = mediaApi();
    core::LiveSocket *socket = desktopMode_ ? desktopSocket_.data() : nullptr;
    coordinator_->setAccount({
        .api = mediaCoreApi(),
        .socket = socket == nullptr ? nullptr : &socket->coreSocket(),
        .name = core::toCore(desktopMode_ ? desktopAccount_ : activeMember_.memberId()),
        .user = core::toCore(desktopMode_ ? desktopUserId_ : QString()),
        .local = desktopMode_,
    });
    accountGuard_ = std::make_unique<QObject>();
    for (QObject *part : std::initializer_list<QObject *>{api, socket}) {
        if (part != nullptr) connect(part, &QObject::destroyed, accountGuard_.get(), [this] { coordinator_->forgetClient(); });
    }
}

void AppController::connectPlayback()
{
    playbackSession_ = std::make_unique<core::PlaybackSessionClient>(
        &authority_, playbackCommands_, &songLookup_,
        options_.desktopDataDirectory.isEmpty()
            ? QDir(resolveDataDirectory(options_.dataDirectory)).filePath(QStringLiteral("desktop"))
            : options_.desktopDataDirectory);
    partyPlayer_ = std::make_unique<client::DevicePartyPlayer>(players_, playbackSession_->coreSession());
    party_ = std::make_unique<playback::PartyPlayback>(&partyClient_, *partyPlayer_, &authority_,
                                                       playbackSession_->endpointId());
    const client::PlaybackCoordinator::Parts parts{.commands = playbackCommands_,
                                                   .session = playbackSession_->coreSession(),
                                                   .parties = partyClient_.coreClient(),
                                                   .partyPlayer = *partyPlayer_,
                                                   .party = party_->corePlayback()};
    coordinator_ = std::make_unique<client::PlaybackCoordinator>(
        core::appLoop(), players_, parts,
        client::DiscMenus{.open = [this](const std::string &videoId, const std::string &request) {
                              discMenu_.setRequestId(core::toQt(request));
                              discMenu_.open(core::toQt(videoId));
                          },
                          .close = [this] { discMenu_.close(); }});
    nowPlaying_ = std::make_unique<client::NowPlaying>(core::appLoop(), players_, parts, *coordinator_);
    scope_.connect(titlePages_.changed, [this](client::TitlePages::Part part) { showPages(part); });
    scope_.connect(nowPlaying_->changed, [this] { emit nowPlayingChanged(); });
    scope_.connect(playbackCommands_.musicStarted, [this] { emit nowPlayingRequested(); });
    scope_.connect(coordinator_->changed, [this] {
        const bool newError = std::exchange(videoError_, videoError()) != videoError_;
        emit playerOpenChanged();
        if (newError) emit videoErrorChanged();
    });
}

void AppController::onActiveMemberChanged()
{
    const QString memberId = activeMember_.memberId();
    bindActiveMemberClient();
    if (!desktopMode_) playForAccount();
    clearCreditWarning();
    emit activeMemberIdChanged();
    if (!memberId.isEmpty()) {
        homeModel_.reload();
        titlePages_.changeMember(mediaCoreApi());
        if (route_ != QStringLiteral("memberSettings")) setRoute(QStringLiteral("shell"));
    } else {
        homeModel_.reload();
        titlePages_.clear();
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

void AppController::showPages(client::TitlePages::Part part)
{
    using Part = client::TitlePages::Part;
    const auto has = [part](Part one) { return part == one || part == Part::Everything; };
    const client::TitlePages &pages = titlePages_;
    if (has(Part::MoviesHome)) movieContinueWatching_ = rowsToQt(pages.moviesHome().items);
    if (has(Part::SeriesHome)) tvContinueWatching_ = rowsToQt(pages.seriesHome().items);
    if (has(Part::MoviesHome) || has(Part::SeriesHome)) upNext_ = rowsToQt(pages.upNext());
    if (has(Part::Movies)) movies_ = rowsToQt(pages.movies().items);
    if (has(Part::Series)) series_ = rowsToQt(pages.series().items);
    if (has(Part::OpenMovie)) {
        movieDetail_ = titleToQt(pages.openMovie().movie);
        movieCredits_ = rowsToQt(pages.openMovie().credits);
    }
    if (has(Part::OpenSeries)) {
        seriesDetail_ = titleToQt(pages.openSeries().series);
        seriesEpisodes_ = rowsToQt(pages.openSeries().episodes);
        seriesCredits_ = rowsToQt(pages.openSeries().credits);
    }
    emit viewingChanged();
    if (part == Part::OpenMovie && !pages.openMovie().movie.isNull()) {
        ensureAccess(QStringLiteral("movie"), core::toQt(pages.openMovie().id));
    } else if (part == Part::OpenSeries && !pages.openSeries().series.isNull()) {
        ensureAccess(QStringLiteral("series"), core::toQt(pages.openSeries().id));
    }
}

void AppController::refreshViewing() { titlePages_.loadPages(); }
void AppController::refreshMoviesHome() { titlePages_.loadMoviesHome(); }
void AppController::refreshTvHome() { titlePages_.loadSeriesHome(); }
void AppController::refreshMovies() { titlePages_.loadMovies(); }
void AppController::refreshSeries() { titlePages_.loadSeries(); }
void AppController::openMovieDetail(const QString &publicId) { titlePages_.openMovie(core::toCore(publicId)); }
void AppController::openSeriesDetail(const QString &publicId) { titlePages_.openSeries(core::toCore(publicId)); }

void AppController::reloadMovieDetail()
{
    if (const std::string &id = titlePages_.openMovie().id; !id.empty()) titlePages_.openMovie(id);
}

void AppController::reloadSeriesDetail()
{
    if (const std::string &id = titlePages_.openSeries().id; !id.empty()) titlePages_.openSeries(id);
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

void AppController::startAfterAccessCheck(const client::VideoRequest &title, std::function<void()> start)
{
    QPointer<AppController> self(this);
    ensureAccess(core::toQt(title.titleKind), core::toQt(title.titleId),
                 [self, start = std::move(start)](const QVariantList &, const QStringList &ids, const QString &warning) {
        if (!self) return;
        self->togetherReporter_.setExcludedMemberIds(ids);
        self->playbackCreditWarning_ = warning;
        emit self->creditWarningChanged();
        start();
    });
}

void AppController::startVideo(const client::VideoRequest &request)
{
    startAfterAccessCheck(request, [this, request] {
        // The TV opens a disc at its menu; the desktop pages have a separate action for it.
        if (!desktopMode_ && titlePages_.hasDiscMenu(request.videoId)) coordinator_->openDiscMenu(request);
        else coordinator_->playVideo(request);
    });
}

void AppController::playMovieVideo(const QString &videoId, double startSeconds)
{
    if (const auto request = titlePages_.movieVideo(core::toCore(videoId), startSeconds)) startVideo(*request);
}

void AppController::playEpisodeVideo(const QString &videoId, double startSeconds)
{
    startVideo(titlePages_.episodeVideo(core::toCore(videoId), startSeconds));
}

std::optional<client::VideoRequest> AppController::viewingItemRequest(const QVariantMap &item) const
{
    const auto text = [&item](const char *name) { return core::toCore(item.value(QLatin1String(name)).toString()); };
    const std::string videoId = text("videoId");
    if (videoId.empty()) return std::nullopt;
    return client::videoOf(videoId, text("titleKind"), text("titleId"), text("title"),
                           item.value(QStringLiteral("positionSeconds")).toDouble());
}

void AppController::playViewingItem(const QVariantMap &item)
{
    if (const auto request = viewingItemRequest(item)) startVideo(*request);
}

void AppController::playDownload(const QVariantMap &download)
{
    const auto text = [&download](const char *name) { return core::toCore(download.value(QLatin1String(name)).toString()); };
    client::VideoRequest request;
    request.videoId = text("videoPublicId");
    request.titleKind = text("titleKind");
    request.titleId = text("titleId");
    request.title = text("title");
    request.localFile = text("path");
    request.downloadId = text("downloadId");
    coordinator_->playVideo(request);
}

void AppController::openDiscMenu(const QVariantMap &item)
{
    const auto film = viewingItemRequest(item);
    if (!film) return;
    std::map<std::string, std::string> extras;
    for (const QVariant &value : item.value(QStringLiteral("extras")).toList()) {
        const QVariantMap extra = value.toMap();
        const QString videoId = extra.value(QStringLiteral("videoId")).toString();
        const QString titleId = extra.value(QStringLiteral("titleId")).toString();
        if (!videoId.isEmpty() && !titleId.isEmpty()) extras.emplace(core::toCore(videoId), core::toCore(titleId));
    }
    discMenu_.setPopupSupported(item.value(QStringLiteral("format")).toString() == QStringLiteral("bluray"));
    startAfterAccessCheck(*film, [this, film = *film, extras] { coordinator_->openDiscMenu(film, extras); });
}

void AppController::playDiscFeature()
{
    coordinator_->playDiscFilm();
}

void AppController::requestLeavePlayer()
{
    if (!playerOpen()) return;
    // The party goes on, and coming back to it opens the player again.
    if (!coordinator_->showsParty() && sendArbitrator_.leavePlayer()) return showRailPin();
    coordinator_->leaveVideo();
}

void AppController::showRailPin()
{
    railPinMemberName_ = sendArbitrator_.railPinMemberName();
    railPinErrorMessage_ = sendArbitrator_.railPinErrorMessage();
    railPinLockedForSeconds_ = sendArbitrator_.railPinLockedForSeconds();
    railPinPromptOpen_ = true;
    emit railPinChanged();
}

void AppController::retryVideoPlayback()
{
    coordinator_->retryVideo();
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
        coordinator_->leaveVideo();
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
    coordinator_->shutDown(finished);
    liveSessions_.shutdown([finished](bool, const QString &) { finished(); });
}

} // namespace baander::app
