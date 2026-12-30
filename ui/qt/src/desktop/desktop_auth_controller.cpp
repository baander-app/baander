#include "desktop/desktop_auth_controller.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"
#include "core/platform_key_store.h"

#include <QPointer>
#include <QStandardPaths>

#include <expected>
#include <optional>
#include <string>
#include <utility>

namespace baander::desktop {

using baander::core::toCore;

namespace {

QString resolveDataDirectory(const QString &injected)
{
    if (!injected.isEmpty()) return injected;
    return QStandardPaths::writableLocation(QStandardPaths::AppDataLocation)
           + QStringLiteral("/desktop");
}

client::Url serverOf(const DesktopServerConfig &config)
{
    return core::urlToCore(config.baseUrl()).value_or(client::Url());
}

/** The name `operationFinished` has for it. */
QString nameOf(client::AccountOperation operation)
{
    using enum client::AccountOperation;
    switch (operation) {
    case Login: return QStringLiteral("login");
    case Register: return QStringLiteral("register");
    case RequestPasswordReset: return QStringLiteral("requestPasswordReset");
    case ResetPassword: return QStringLiteral("resetPassword");
    case VerifyEmail: return QStringLiteral("verifyEmail");
    case ResendVerificationEmail: return QStringLiteral("resendVerificationEmail");
    case GuestSetupInspect: return QStringLiteral("guestSetupInspect");
    case GuestSetupPassword: return QStringLiteral("guestSetupPassword");
    case Logout: return QStringLiteral("logout");
    case RefreshProfile: return QStringLiteral("refreshProfile");
    case SetServer: return QStringLiteral("setServerUrl");
    case VerifyDeviceCode: return QStringLiteral("verifyDeviceCode");
    case DecideDeviceAuthorization: return QStringLiteral("decideDeviceAuthorization");
    case LookupAuthorization: return QStringLiteral("lookupAuthorization");
    case DecideAuthorization: return QStringLiteral("decideAuthorization");
    }
    return {};
}

std::optional<client::AuthorizationDecision> decisionOf(const QString &decision)
{
    if (decision == QStringLiteral("approve")) return client::AuthorizationDecision::Approve;
    if (decision == QStringLiteral("deny")) return client::AuthorizationDecision::Deny;
    return std::nullopt;
}

} // namespace

DesktopAuthController::DesktopAuthController(QObject *parent)
    : DesktopAuthController(DesktopAuthOptions{}, parent)
{
}

DesktopAuthController::DesktopAuthController(const DesktopAuthOptions &options, QObject *parent)
    : QObject(parent)
    , serverConfig_(options.settingsFile, this)
    , dataDirectory_(resolveDataDirectory(options.dataDirectory))
    , fileKeys_(dataDirectory_ + QStringLiteral("/keys"))
    , tpmKeys_(dataDirectory_ + QStringLiteral("/tpm"))
    , platformKeys_(baander::core::createPlatformKeyStore())
    , keyStorage_(fileKeys_, tpmKeys_,
                  options.tpmProbe
                      ? options.tpmProbe
                      : std::function<baander::core::TpmProbeResult()>(
                            [] { return baander::core::TpmKeyStore::probeSigning(); }),
                  platformKeys_.get())
    , storage_(dataDirectory_)
    , http_(options.networkManager != nullptr ? options.networkManager : new QNetworkAccessManager(this))
    , session_(baander::core::appLoop(), http_, logoutHttp_, storage_, keyStorage_.core(), log_)
    , api_(session_.api())
{
    connectSession();
    initialize();
}

DesktopAuthController::~DesktopAuthController() = default;

void DesktopAuthController::connectSession()
{
    const auto forward = [this](client::Signal<> &from, void (DesktopAuthController::*to)()) {
        scope_.connect(from, [this, to] { emit (this->*to)(); });
    };
    forward(session_.authenticatedChanged, &DesktopAuthController::authenticatedChanged);
    forward(session_.initializingChanged, &DesktopAuthController::initializingChanged);
    forward(session_.loadingChanged, &DesktopAuthController::loadingChanged);
    forward(session_.serverChanged, &DesktopAuthController::serverUrlChanged);
    forward(session_.keyStorageChanged, &DesktopAuthController::keyStorageChanged);
    forward(session_.failureChanged, &DesktopAuthController::errorMessageChanged);
    forward(session_.noticeChanged, &DesktopAuthController::noticeChanged);
    forward(session_.secondFactorRequiredChanged, &DesktopAuthController::totpRequiredChanged);
    forward(session_.registrationChanged, &DesktopAuthController::registrationChanged);
    forward(session_.guestSetupChanged, &DesktopAuthController::guestSetupChanged);
    forward(session_.deviceAuthorizationChanged, &DesktopAuthController::deviceChanged);
    forward(session_.clientAuthorizationChanged, &DesktopAuthController::authorizationChanged);
    forward(session_.emailChangedChanged, &DesktopAuthController::emailChangedChanged);
    forward(session_.sessionExpired, &DesktopAuthController::sessionExpired);
    forward(session_.signingOut, &DesktopAuthController::signingOut);
    scope_.connect(session_.sessionChanged, [this] {
        emit sessionChanged();
        emit stateChanged();
    });
    scope_.connect(session_.profileChanged, [this] {
        profile_ = core::mapToQt(session_.profile());
        emit profileChanged();
    });
    scope_.connect(session_.finished, [this](client::AccountOperation operation, bool ok, const std::string &message) {
        emit operationFinished(nameOf(operation), ok, core::toQt(message));
    });
    scope_.connect(session_.authorizationRedirectRequested, [this](const std::string &redirectUri) {
        emit authorizationRedirectRequested(core::toQt(redirectUri));
    });
}

void DesktopAuthController::initialize()
{
    if (initialized_) return;
    initialized_ = true;
    emit stateChanged();
    session_.start(serverOf(serverConfig_));
}

QString DesktopAuthController::publicId() const { return core::toQt(session_.account().id); }
QString DesktopAuthController::name() const { return core::toQt(session_.account().name); }
QString DesktopAuthController::email() const { return core::toQt(session_.account().email); }
QStringList DesktopAuthController::roles() const { return core::listToQt(session_.account().roles); }
QString DesktopAuthController::emailVerifiedAt() const { return core::toQt(session_.account().emailVerifiedAt); }
QString DesktopAuthController::pendingEmail() const { return core::toQt(session_.account().pendingEmail); }
QString DesktopAuthController::guestExpiresAt() const { return core::toQt(session_.account().guestExpiresAt); }

QString DesktopAuthController::errorMessage() const
{
    return session_.failure() ? core::toQt(session_.failure()->message) : QString();
}

QString DesktopAuthController::errorCode() const
{
    return session_.failure() ? core::toQt(session_.failure()->code) : QString();
}

QString DesktopAuthController::errorReason() const
{
    return session_.failure() ? core::toQt(session_.failure()->reason) : QString();
}

int DesktopAuthController::retryAfterSeconds() const
{
    return session_.failure() ? static_cast<int>(session_.failure()->retryAfter.count()) : 0;
}

QString DesktopAuthController::notice() const { return core::toQt(session_.notice()); }
QString DesktopAuthController::serverUrl() const { return serverConfig_.serverUrl(); }

QString DesktopAuthController::keyStorageBackend() const
{
    return baander::core::keyBackendName(keyStorage_.status().newKeyBackend);
}

QString DesktopAuthController::keyStorageSummary() const
{
    return keyStorage_.status().summary;
}

QString DesktopAuthController::guestSetupStatus() const
{
    using enum client::GuestSetup::Status;
    switch (session_.guestSetup().status) {
    case Idle: return QStringLiteral("idle");
    case Checking: return QStringLiteral("checking");
    case Ready: return QStringLiteral("ready");
    case Refused: return QStringLiteral("refused");
    case Unreadable: return QStringLiteral("unreadable");
    }
    return {};
}

QString DesktopAuthController::guestSetupName() const { return core::toQt(session_.guestSetup().name); }
QString DesktopAuthController::guestSetupRefusal() const { return core::toQt(session_.guestSetup().refusal); }
QString DesktopAuthController::guestSetupExpiresAt() const { return core::toQt(session_.guestSetup().expiresAt); }

QString DesktopAuthController::deviceState() const
{
    using enum client::DeviceAuthorization::State;
    switch (session_.deviceAuthorization().state) {
    case Idle: return QStringLiteral("idle");
    case LookingUp: return QStringLiteral("lookingUp");
    case Confirm: return QStringLiteral("confirm");
    case Approved: return QStringLiteral("approved");
    case Denied: return QStringLiteral("denied");
    }
    return {};
}

QVariantMap DesktopAuthController::deviceRequest() const
{
    const auto &request = session_.deviceAuthorization().request;
    if (!request) return {};
    return {
        {QStringLiteral("userCode"), core::toQt(request->userCode)},
        {QStringLiteral("clientId"), core::toQt(request->clientId)},
        {QStringLiteral("clientName"), core::toQt(request->clientName)},
        {QStringLiteral("scopes"), core::listToQt(request->scopes)},
        {QStringLiteral("expiresAt"), core::toQt(request->expiresAt)},
        {QStringLiteral("readsAllLibraries"), request->readsAllLibraries},
    };
}

QString DesktopAuthController::deviceError() const { return core::toQt(session_.deviceAuthorization().error); }
QString DesktopAuthController::deviceErrorReason() const { return core::toQt(session_.deviceAuthorization().errorReason); }

QString DesktopAuthController::authorizationState() const
{
    using enum client::ClientAuthorization::State;
    switch (session_.clientAuthorization().state) {
    case Idle: return QStringLiteral("idle");
    case Loading: return QStringLiteral("loading");
    case Consent: return QStringLiteral("consent");
    case Leaving: return QStringLiteral("leaving");
    case Rejected: return QStringLiteral("rejected");
    case Failed: return QStringLiteral("failed");
    case UnsafeRedirect: return QStringLiteral("unsafeRedirect");
    }
    return {};
}

QVariantMap DesktopAuthController::authorizationRequest() const
{
    const auto &request = session_.clientAuthorization().request;
    if (!request) return {};
    return {
        {QStringLiteral("clientId"), core::toQt(request->clientId)},
        {QStringLiteral("clientName"), core::toQt(request->clientName)},
        {QStringLiteral("clientType"), core::toQt(request->clientType)},
        {QStringLiteral("scopes"), core::listToQt(request->scopes)},
        {QStringLiteral("redirectUri"), core::toQt(request->redirectUri)},
    };
}

QString DesktopAuthController::authorizationError() const { return core::toQt(session_.clientAuthorization().error); }
QString DesktopAuthController::authorizationErrorCode() const { return core::toQt(session_.clientAuthorization().errorCode); }
QString DesktopAuthController::authorizationRedirectUri() const { return core::toQt(session_.clientAuthorization().redirectUri); }

void DesktopAuthController::login(const QString &email, const QString &password, const QString &totpCode, const QString &honeypot)
{
    session_.login(toCore(email), toCore(password), toCore(totpCode), toCore(honeypot));
}

void DesktopAuthController::registerUser(const QString &name, const QString &email, const QString &password)
{
    session_.registerUser(toCore(name), toCore(email), toCore(password));
}

void DesktopAuthController::checkRegistrationOpen() { session_.checkRegistrationOpen(); }
void DesktopAuthController::requestPasswordReset(const QString &email) { session_.requestPasswordReset(toCore(email)); }

void DesktopAuthController::resetPassword(const QString &token, const QString &password)
{
    session_.resetPassword(toCore(token), toCore(password));
}

void DesktopAuthController::verifyEmail(const QString &token) { session_.verifyEmail(toCore(token)); }
void DesktopAuthController::resendVerificationEmail() { session_.resendVerificationEmail(); }
void DesktopAuthController::guestSetupInspect(const QString &token) { session_.guestSetupInspect(toCore(token)); }

void DesktopAuthController::guestSetupPassword(const QString &token, const QString &email, const QString &password)
{
    session_.guestSetupPassword(toCore(token), toCore(email), toCore(password));
}

void DesktopAuthController::logout() { session_.logout(); }
void DesktopAuthController::refreshProfile() { session_.refreshProfile(); }

void DesktopAuthController::refreshProfileSilently(const QJSValue &done)
{
    const auto report = [done](bool ok) {
        if (done.isCallable()) done.call({QJSValue(ok)});
    };
    if (isAuthenticated()) session_.refreshProfileSilently(report);
    else report(false);
}

void DesktopAuthController::retry() { session_.retry(); }

void DesktopAuthController::probeServer(const QJSValue &done)
{
    apiClient()->checkLive([self = QPointer(this), done](bool live) {
        if (self && done.isCallable()) done.call({QJSValue(live)});
    });
}

bool DesktopAuthController::setServerUrl(const QString &url)
{
    QString error;
    const bool saved = serverConfig_.setServerUrl(url, &error);
    session_.setServer(saved ? std::expected<client::Url, std::string>(serverOf(serverConfig_)) : std::unexpected(toCore(error)));
    return saved;
}

void DesktopAuthController::clearError() { session_.clearError(); }
void DesktopAuthController::clearNotice() { session_.clearNotice(); }

void DesktopAuthController::resetDeviceAuthorization() { session_.resetDeviceAuthorization(); }
void DesktopAuthController::verifyDeviceCode(const QString &userCode) { session_.verifyDeviceCode(toCore(userCode)); }

void DesktopAuthController::decideDeviceAuthorization(const QString &userCode, const QString &decision)
{
    if (const auto decided = decisionOf(decision)) session_.decideDeviceAuthorization(toCore(userCode), *decided);
}

void DesktopAuthController::lookupAuthorization(const QString &clientId, const QString &requestUri)
{
    session_.lookupAuthorization(toCore(clientId), toCore(requestUri));
}

void DesktopAuthController::decideAuthorization(const QString &clientId, const QString &requestUri, const QString &decision)
{
    if (const auto decided = decisionOf(decision)) session_.decideAuthorization(toCore(clientId), toCore(requestUri), *decided);
}

void DesktopAuthController::resetAuthorization() { session_.resetAuthorization(); }

} // namespace baander::desktop
