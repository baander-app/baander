#include "app/app_controller.h"

#include "core/bridge/convert.h"
#include "core/platform_key_store.h"

#include "baander/client/app/playback_names.h"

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

QString desktopDirectory(const AppOptions &options)
{
    if (!options.desktopDataDirectory.isEmpty()) return options.desktopDataDirectory;
    return QDir(resolveDataDirectory(options.dataDirectory)).filePath(QStringLiteral("desktop"));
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
    , watchTogether_(memberStore_)
    , sendArbitrator_(memberStore_, activeMember_, liveSessions_, pinStore_, watchTogether_)
    , togetherReporter_(&watchTogether_)
    , titleAccess_(core::appLoop(), memberStore_.core(), liveSessions_.core(), watchTogether_.coreGroup(), togetherReporter_.coreReporter())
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
    , spoken_(core::appLoop(), musicEngine_.coreMusic(), authority_.coreAuthority())
    , players_{.authority = authority_.coreAuthority(),
               .queue = playbackQueue_.coreQueue(),
               .music = musicEngine_.coreMusic(),
               .radio = musicEngine_.radio()->corePlayer(),
               .spoken = spoken_,
               .video = videoEngine_.coreVideo(),
               .videoSession = playerSession_.coreSession(),
               .progress = videoEngine_.progressReporter()->coreProgress(),
               .songs = songLookup_.coreLookup()}
    , playbackCommands_(core::appLoop(), players_)
    , desktopStorage_(desktopDirectory(options))
    , desktopReports_(desktopStorage_, log_)
{
    const QString dataDirectory = resolveDataDirectory(options_.dataDirectory);
    memberStore_.setServerBaseUrl(options_.serverBaseUrl);
    memberManager_.setPinStore(&pinStore_);
    flowApi_.setBaseUrl(options_.serverBaseUrl);
    flowApi_.setClientId(QString::fromLatin1(core::kTvDeviceClientId));
    if (options_.deviceFlowTimeScale > 0.0 && options_.deviceFlowTimeScale != 1.0) {
        deviceFlow_.setTimeScale(options_.deviceFlowTimeScale);
    }

    input::InputOptions inputOptions;
    inputOptions.cecDevicePath = options_.cecDevicePath;
    inputOptions.cecPhysicalAddress = options_.cecPhysicalAddress;
    inputOptions.cecDeviceFactory = options_.cecDeviceFactory;
    inputOptions.gamepadSourceFactory = options_.gamepadSourceFactory;
    input_ = std::make_unique<input::InputManager>(inputOptions);
    scope_.connect(sendArbitrator_.core().wanted, [this] { input_->sendWake(); });
    scope_.connect(sendArbitrator_.core().pinChanged, [this] { emit railPinChanged(); });
    scope_.connect(titleAccess_.changed, [this] { emit creditWarningChanged(); });
    togetherReporter_.setQueue([this](const QString &memberId, const QString &path, const QJsonObject &body) {
        if (core::MemberLiveSession *session = liveSessions_.session(memberId)) session->queueReport(path, body);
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
    applyRefreshRateMatching();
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

    connect(&playbackQueue_, &core::PlaybackQueue::playingChanged, this, &AppController::updateMusicPlaying);
    connect(&musicEngine_, &playback::MusicEngine::stateChanged, this, &AppController::updateMusicPlaying);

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
    // They use the players and hold sessions, whose network goes before the children of this object.
    qDeleteAll(findChildren<MemberClient *>(Qt::FindDirectChildrenOnly));
    if (input_) input_->stop();
    if (playerOpen()) {
        videoEngine_.stop();
        discMenu_.close();
    }
    nowPlaying_.reset();
    household_.reset();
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
    applyRefreshRateMatching();
    boxSettingsStatusMessage_ = enabled ? QStringLiteral("Refresh-rate matching is on.")
                                        : QStringLiteral("Refresh-rate matching is off.");
    emit boxSettingsChanged();
}

void AppController::setDesktopRefreshRateMatching(std::optional<bool> enabled)
{
    desktopRefreshRateMatching_ = enabled;
    applyRefreshRateMatching();
}

void AppController::applyRefreshRateMatching()
{
    videoEngine_.setRefreshRateMatchingEnabled(desktopRefreshRateMatching_.value_or(boxRefreshRateMatching_));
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
        applyRefreshRateMatching();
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

void AppController::attachLiveSession(const QString &memberId)
{
    if (memberId == activeMember_.memberId()) bindActiveMemberClient();
}

void AppController::handleDesktopSessionEnded()
{
    coordinator_->handleSessionEnded();
}

void AppController::handleDesktopSigningOut()
{
    // These reports need the session that signing out revokes.
    spoken_.reportPlace();
    playbackSession_->leave();
    desktopReports_.discard();
}

void AppController::addSpokenNames(client::Registry &names)
{
    client::addSpokenNames(names, core::appLoop(), *nowPlaying_, players_);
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
    playForDesktop();
}

void AppController::setDesktopMode(bool desktop)
{
    if (desktopMode_ == desktop) return;
    desktopMode_ = desktop;
    titlePages_.clear();
    bindActiveMemberClient();
    // The TV's arbitration has no screen to ask on in desktop mode, and its members' media would
    // play as the desktop account.
    household_->setOn(!desktop);
    if (desktop) playForDesktop();
    // The play history names the mode.
    musicEngine_.setLocalPlayback(desktop);
    if (!desktop && activeMember_.hasActiveMember()) {
        homeModel_.reload();
        titlePages_.loadPages();
    }
}

void AppController::sendViewingProgress(const QString &videoId, const QJsonObject &body,
                                        std::function<void(bool, const QString &)> done)
{
    // The account of the players and not the active one: this may be what the last member watched.
    client::sendProgress(coordinator_->account(), {.videoId = core::toCore(videoId), .body = core::jsonToCore(body)},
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
    followMemberClient();
}

void AppController::followMemberClient()
{
    const auto session = desktopMode_ ? nullptr : liveSessions_.core().find(core::toCore(activeMember_.memberId()));
    if (session == (memberClient_ == nullptr ? nullptr : memberClient_->session())) return;
    if (MemberClient *earlier = std::exchange(memberClient_, nullptr)) {
        earlier->end();
        // This may run in a callback of what it is made of.
        earlier->deleteLater();
    }
    if (session) {
        memberClient_ = new MemberClient(session, [this](client::Registry &names) { addSpokenNames(names); }, this);
        connect(memberClient_, &MemberClient::mediaKindsChanged, this, &AppController::mediaKindsChanged);
    }
    emit memberClientChanged();
    emit mediaKindsChanged();
}

void AppController::playForDesktop()
{
    core::ApiClient *api = desktopApi_.data();
    core::LiveSocket *socket = desktopSocket_.data();
    const std::string name = api == nullptr ? std::string() : core::toCore(desktopAccount_);
    if (name != desktopReports_.account()) {
        // What the players of the earlier account still report belongs into that one's queue.
        if (desktopReports_.queue() != nullptr) coordinator_->setAccount({});
        desktopReports_.close();
        if (!name.empty()) {
            desktopReports_.open(name, api->coreClient(), [this, name] { return desktopApi_ != nullptr && core::toCore(desktopAccount_) == name; });
        }
    }
    coordinator_->setAccount({
        .api = mediaCoreApi(),
        .socket = socket == nullptr ? nullptr : &socket->coreSocket(),
        .name = core::toCore(desktopAccount_),
        .user = core::toCore(desktopUserId_),
        .local = true,
        .reports = desktopReports_.queue(),
    });
    desktopReports_.flush();
    accountGuard_ = std::make_unique<QObject>();
    if (socket != nullptr) connect(socket, &core::LiveSocket::connected, accountGuard_.get(), [this] { desktopReports_.flush(); });
    for (QObject *part : std::initializer_list<QObject *>{api, socket}) {
        if (part == nullptr) continue;
        connect(part, &QObject::destroyed, accountGuard_.get(), [this] {
            if (desktopMode_) coordinator_->forgetClient();
        });
    }
}

void AppController::connectPlayback()
{
    playbackSession_ = std::make_unique<core::PlaybackSessionClient>(
        &authority_, playbackCommands_, &songLookup_, desktopStorage_.directory());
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
    household_ = std::make_unique<client::HouseholdPlayback>(client::HouseholdPlayback::Parts{
        .loop = core::appLoop(),
        .sessions = liveSessions_.core(),
        .active = activeMember_.core(),
        .sends = sendArbitrator_.core(),
        .group = watchTogether_.coreGroup(),
        .reporter = togetherReporter_.coreReporter(),
        .access = titleAccess_,
        .players = players_,
        .commands = playbackCommands_,
        .coordinator = *coordinator_,
        .showsPagesBesideMusic = true,
    });
    scope_.connect(titlePages_.changed, [this](client::TitlePages::Part part) { showPages(part); });
    scope_.connect(nowPlaying_->changed, [this] { emit nowPlayingChanged(); });
    scope_.connect(nowPlaying_->positionChanged, [this] { emit playingPositionChanged(); });
    scope_.connect(playbackCommands_.musicStarted, [this] { emit nowPlayingRequested(); });
    scope_.connect(coordinator_->changed, [this] {
        const bool isOpen = playerOpen();
        const QString title = playerTitle();
        const QString error = videoError();
        const bool newOpen = std::exchange(playerOpen_, isOpen) != isOpen;
        const bool newTitle = std::exchange(playerTitle_, title) != title;
        const bool newError = std::exchange(videoError_, error) != error;
        if (newTitle) emit playerTitleChanged();
        if (newOpen && !isOpen && !desktopMode_) readWatchedTitles();
        if (newOpen) emit playerOpenChanged();
        if (newError) emit videoErrorChanged();
    });
}

void AppController::onActiveMemberChanged()
{
    const QString memberId = activeMember_.memberId();
    bindActiveMemberClient();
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

void AppController::openPicker()
{
    if (route_ == QStringLiteral("shell")) setRoute(QStringLiteral("picker"));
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
    QPointer<AppController> self(this);
    household_->beginGroup([self](const std::optional<client::Failure> &failure) {
        if (!self) return;
        if (failure) {
            emit self->memberSwitchFinished(false, core::toQt(failure->message));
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

void AppController::showPages(client::TitlePages::Part part)
{
    using Part = client::TitlePages::Part;
    const auto has = [part](Part one) { return part == one || part == Part::Everything; };
    const client::TitlePages &pages = titlePages_;
    // QML makes the tiles of a row anew with every signal, so only other rows send one.
    if (has(Part::MoviesHome)) {
        movieGenres_ = rowsToQt(pages.genres());
        if (const QVariantList before = std::exchange(movieRows_, rowsToQt(pages.moviesHome().rows)); movieRows_ != before) emit movieRowsChanged();
    }
    if (has(Part::SeriesHome)) {
        if (const QVariantList before = std::exchange(tvRows_, rowsToQt(pages.seriesHome().rows)); tvRows_ != before) emit tvRowsChanged();
    }
    if (has(Part::SomeMovies)) someMovies_ = rowsToQt(pages.someMovies().items);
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
    if (part == Part::OpenMovie && !pages.openMovie().movie.isNull()) household_->look("movie", pages.openMovie().id);
    else if (part == Part::OpenSeries && !pages.openSeries().series.isNull()) household_->look("series", pages.openSeries().id);
}

void AppController::readWatchedTitles()
{
    core::MemberLiveSession *session = liveSessions_.session(activeMember_.memberId());
    if (session == nullptr) return;
    // The pages would show the place from before when the server has not heard of the last one.
    watched_.restart();
    if (session->reports().reports().empty()) return titlePages_.loadWatched();
    watched_.connect(session->reports().settled, [this] {
        watched_.restart();
        titlePages_.loadWatched();
    });
}

void AppController::refreshMoviesHome() { titlePages_.loadMoviesHome(); }
void AppController::refreshTvHome() { titlePages_.loadSeriesHome(); }
void AppController::refreshMovies() { titlePages_.loadMovies(); }
void AppController::refreshSeries() { titlePages_.loadSeries(); }
void AppController::openMovieGenre(const QString &slug) { titlePages_.openGenre(core::toCore(slug)); }
void AppController::openFavoriteMovies() { titlePages_.openFavoriteMovies(); }
void AppController::refreshSomeMovies() { titlePages_.loadSomeMovies(); }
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

QVariantList AppController::creditExcludedMembers() const
{
    QVariantList members;
    for (const client::Member &member : titleAccess_.denied()) {
        members.append(QVariantMap{{QStringLiteral("id"), core::toQt(member.id)}, {QStringLiteral("displayName"), core::toQt(member.shownName())}});
    }
    return members;
}

void AppController::startVideo(const client::VideoRequest &request)
{
    household_->beforeStart(request, [this, request] {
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
    request.startPosition = download.value(QStringLiteral("positionSeconds")).toDouble();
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
    const std::string disc = core::toCore(item.value(QStringLiteral("discVideoId")).toString());
    household_->beforeStart(*film, [this, film = *film, extras, disc] { coordinator_->openDiscMenu(film, extras, disc); });
}

void AppController::playDiscFeature()
{
    coordinator_->playDiscFilm();
}

void AppController::requestLeavePlayer()
{
    // A party goes on, and coming back to it opens the player again.
    if (playerOpen()) household_->leavePlayer();
}

void AppController::retryVideoPlayback()
{
    coordinator_->retryVideo();
}

void AppController::submitRailPin(const QString &pin)
{
    household_->enterPin(core::toCore(pin));
}

void AppController::cancelRailPin()
{
    sendArbitrator_.core().cancelPin();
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
    // The reports of the members carry the position the players are at, so they come before the players end.
    household_->suspend(finished);
    coordinator_->shutDown(finished);
}

} // namespace baander::app
