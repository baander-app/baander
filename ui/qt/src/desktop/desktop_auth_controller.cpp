#include "desktop/desktop_auth_controller.h"
#include "core/platform_key_store.h"

#include "core/api_client.h"
#include "core/box_config.h"
#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"
#include "core/dpop_proof.h"
#include "desktop/desktop_error.h"

#include <QDateTime>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QJsonValue>
#include <QPointer>
#include <QStandardPaths>
#include <QUrl>
#include <QUrlQuery>
#include <QUuid>

#include <utility>

namespace baander::desktop {

using baander::core::ApiRequest;
using baander::core::ApiResponse;
using baander::core::TokenPair;

namespace {

QString resolveDataDirectory(const QString &injected)
{
    if (!injected.isEmpty()) return injected;
    return QStandardPaths::writableLocation(QStandardPaths::AppDataLocation)
           + QStringLiteral("/desktop");
}

QJsonObject jsonFromResponseData(const ApiResponse &response)
{
    if (!response.json.isObject()) return {};
    const QJsonObject root = response.json.object();
    const QJsonValue data = root.value(QStringLiteral("data"));
    return data.isObject() ? data.toObject() : root;
}

QString dataMessage(const ApiResponse &response, const QString &fallback)
{
    if (!response.json.isObject()) return fallback;
    const QJsonObject data = response.json.object().value(QStringLiteral("data")).toObject();
    const QString message = data.value(QStringLiteral("message")).toString();
    return message.isEmpty() ? fallback : message;
}

QString percentEncoded(const QString &value)
{
    return QString::fromLatin1(QUrl::toPercentEncoding(value));
}

bool blockedRedirectScheme(const QUrl &url)
{
    const QString scheme = url.scheme().toLower();
    return scheme == QStringLiteral("javascript") || scheme == QStringLiteral("data")
           || scheme == QStringLiteral("vbscript") || scheme == QStringLiteral("blob")
           || scheme == QStringLiteral("file") || scheme == QStringLiteral("about");
}

QString checkedClientRedirect(const QString &candidate, const QString &expected)
{
    if (candidate.isEmpty()) return {};
    const QUrl target(candidate, QUrl::StrictMode);
    if (!target.isValid() || blockedRedirectScheme(target)) return {};
    if (!expected.isEmpty()) {
        const QUrl baseline(expected, QUrl::StrictMode);
        if (!baseline.isValid()) return {};
        if (target.scheme() != baseline.scheme() || target.host() != baseline.host()
            || target.port() != baseline.port() || target.path() != baseline.path()) {
            return {};
        }
    }
    return target.toString(QUrl::FullyEncoded);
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
    , store_(storage_)
    , pendingLogouts_(baander::core::appLoop(), logoutHttp_, storage_, keyStorage_.core(), log_)
    , api_(new baander::core::ApiClient(options.networkManager, this))
    , serverUrl_(serverConfig_.serverUrl())
{
    api_->setFirstPartyRefresh(true);
    api_->setBaseUrl(serverConfig_.baseUrl());
    connect(api_, &baander::core::ApiClient::tokensChanged, this,
            &DesktopAuthController::handleTokensChanged);
    connect(api_, &baander::core::ApiClient::refreshRejected, this,
            &DesktopAuthController::handleRefreshRejected);
    initialize();
    pendingLogouts_.deliver();
}

DesktopAuthController::~DesktopAuthController() = default;

QString DesktopAuthController::keyStorageBackend() const
{
    return baander::core::keyBackendName(keyStorage_.status().newKeyBackend);
}

QString DesktopAuthController::keyStorageSummary() const
{
    return keyStorage_.status().summary;
}

QStringList DesktopAuthController::roles() const
{
    QStringList result;
    const QVariantList values = profile_.value(QStringLiteral("roles")).toList();
    for (const QVariant &value : values) {
        if (value.isValid()) result.append(value.toString());
    }
    return result;
}

QString DesktopAuthController::emailVerifiedAt() const
{
    const QVariant value = profile_.value(QStringLiteral("emailVerifiedAt"));
    return value.isNull() ? QString() : value.toString();
}

bool DesktopAuthController::awaitsVerification() const
{
    // A profile that does not state the address's state holds nobody back.
    const auto verifiedAt = profile_.constFind(QStringLiteral("emailVerifiedAt"));
    return verifiedAt != profile_.constEnd() && verifiedAt->isNull();
}

QString DesktopAuthController::pendingEmail() const
{
    const QVariant value = profile_.value(QStringLiteral("pendingEmail"));
    return value.isNull() ? QString() : value.toString();
}

QString DesktopAuthController::guestExpiresAt() const
{
    const QVariant value = profile_.value(QStringLiteral("guestExpiresAt"));
    return value.isNull() ? QString() : value.toString();
}

void DesktopAuthController::initialize()
{
    if (initialized_) return;
    initialized_ = true;
    emit stateChanged();
    loadSavedSession();
}

void DesktopAuthController::loadSavedSession()
{
    DesktopPersistedSession saved;
    QString error;
    if (!store_.load(saved, &error, serverConfig_.baseUrl())) {
        if (!error.isEmpty()) {
            setErrorFields(error);
            emit stateChanged();
        }
        return;
    }
    if (saved.server != serverOrigin()) return;

    QString keyError;
    const auto key = keyStorage_.loadKey(saved.keyId, saved.keyBackend, &keyError);
    if (!key) {
        setErrorFields(keyError.isEmpty() ? QStringLiteral("The saved sign-in key could not be loaded.")
                                          : keyError);
        emit stateChanged();
        return;
    }

    keyId_ = saved.keyId;
    keyBackend_ = saved.keyBackend;
    hasKey_ = true;
    api_->setDpopKey(key);
    api_->setTokens(saved.tokens);
    api_->setDpopNonce(saved.nonce);
    setProfileFromJson(saved.profile);
    authenticated_ = true;
    initializing_ = true;
    emit authenticatedChanged();
    emit sessionChanged();
    emit stateChanged();
    emit initializingChanged();
    requestProfileInternal(true, false);
}

ApiRequest DesktopAuthController::jsonRequest(QByteArray method, const QString &path,
                                              const QJsonObject &body, bool authenticated,
                                              bool dpop) const
{
    ApiRequest request;
    request.method = std::move(method);
    request.path = path;
    if (!body.isEmpty()) {
        request.body = QJsonDocument(body).toJson(QJsonDocument::Compact);
        request.contentType = "application/json";
    }
    request.authenticated = authenticated;
    request.dpop = dpop;
    request.headers.append({QByteArrayLiteral("X-Requested-With"), QByteArrayLiteral("XMLHttpRequest")});
    return request;
}

bool DesktopAuthController::createPendingKey(QString *error)
{
    const QString keyId = QUuid::createUuid().toString(QUuid::WithoutBraces);
    baander::core::KeyBackend backend = baander::core::KeyBackend::File;
    QString keyError;
    const auto key = keyStorage_.createKey(keyId, &backend, &keyError);
    if (!key) {
        if (error != nullptr) {
            *error = keyError.isEmpty() ? QStringLiteral("Could not create a DPoP key.") : keyError;
        }
        return false;
    }
    keyId_ = keyId;
    keyBackend_ = backend;
    hasKey_ = true;
    api_->setDpopKey(key);
    return true;
}

void DesktopAuthController::discardPendingKey()
{
    if (hasKey_ && !keyId_.isEmpty()) {
        keyStorage_.removeKey(keyId_, keyBackend_);
    }
    keyId_.clear();
    keyBackend_ = baander::core::KeyBackend::File;
    hasKey_ = false;
    api_->setDpopKey(nullptr);
}

QString DesktopAuthController::serverOrigin() const
{
    return baander::core::toQt(api_->coreClient().server().origin());
}

void DesktopAuthController::persistSession()
{
    if (!authenticated_ || !hasKey_ || keyId_.isEmpty()) return;
    DesktopPersistedSession session;
    session.keyId = keyId_;
    session.keyBackend = keyBackend_;
    session.tokens = api_->tokens();
    session.profile = profileJson_;
    session.nonce = api_->dpopNonce();
    session.server = serverOrigin();
    QString error;
    if (!store_.save(session, &error)) {
        qWarning("%s", qPrintable(QStringLiteral("Could not save the desktop session: %1").arg(error)));
    }
}

void DesktopAuthController::endReplacedSession()
{
    DesktopPersistedSession stored;
    if (!store_.load(stored) || stored.keyId == keyId_) return;
    pendingLogouts_.add({
        .createdAt = baander::core::appLoop().wallNow(),
        .server = client::Url::parse(baander::core::toCore(stored.server)).value_or(client::Url()),
        .key = {.id = baander::core::toCore(stored.keyId),
                .store = baander::core::toCore(baander::core::keyBackendName(stored.keyBackend))},
        .tokens = baander::core::tokensToCore(stored.tokens),
    });
}

void DesktopAuthController::setProfileFromJson(const QJsonObject &profile)
{
    profileJson_ = profile;
    profile_ = profile.toVariantMap();
    emit profileChanged();
}

void DesktopAuthController::clearLocalSession(bool removeKey)
{
    if (removeKey && hasKey_ && !keyId_.isEmpty()) keyStorage_.removeKey(keyId_, keyBackend_);
    if (authenticated_) store_.clear();
    resetSession();
}

void DesktopAuthController::resetSession()
{
    api_->setTokens(TokenPair{});
    api_->setDpopKey(nullptr);
    api_->setDpopNonce({});
    keyId_.clear();
    keyBackend_ = baander::core::KeyBackend::File;
    hasKey_ = false;

    const bool wasAuthenticated = authenticated_;
    const bool hadProfile = !profile_.isEmpty();
    profile_.clear();
    profileJson_ = QJsonObject();
    authenticated_ = false;
    if (wasAuthenticated) emit authenticatedChanged();
    if (hadProfile) emit profileChanged();
    emit sessionChanged();
    emit stateChanged();
}

bool DesktopAuthController::adoptAuthResponse(const QJsonObject &root, const QString &, QString *error)
{
    const QJsonObject data = root.value(QStringLiteral("data")).toObject();
    const QJsonObject user = data.value(QStringLiteral("user")).toObject();
    if (user.isEmpty()) {
        if (error != nullptr) *error = QStringLiteral("The sign-in answer did not include the signed-in user.");
        return false;
    }
    QString tokenError;
    const auto tokens = baander::core::tokenPairFromFirstPartyJson(
        root, QDateTime::currentDateTimeUtc(), &tokenError);
    if (!tokens) {
        if (error != nullptr) {
            *error = tokenError.isEmpty() ? QStringLiteral("The sign-in answer had no tokens.") : tokenError;
        }
        return false;
    }
    api_->setTokens(*tokens);
    hasKey_ = true;
    setProfileFromJson(user);
    authenticated_ = true;
    endReplacedSession();
    persistSession();
    emit authenticatedChanged();
    emit sessionChanged();
    emit stateChanged();
    return true;
}

void DesktopAuthController::clearErrorState()
{
    if (errorMessage_.isEmpty() && errorCode_.isEmpty() && errorReason_.isEmpty()
        && retryAfterSeconds_ == 0) {
        return;
    }
    errorMessage_.clear();
    errorCode_.clear();
    errorReason_.clear();
    retryAfterSeconds_ = 0;
    emit errorMessageChanged();
}

void DesktopAuthController::setErrorFields(const QString &message, const QString &code,
                                           const QString &reason, int retryAfter)
{
    errorMessage_ = message;
    errorCode_ = code;
    errorReason_ = reason;
    retryAfterSeconds_ = retryAfter;
    emit errorMessageChanged();
}

void DesktopAuthController::setFailure(const QString &operation, const ApiResponse &response,
                                       const QString &fallback, RetryRequest retry)
{
    const DesktopApiError error = parseDesktopApiError(response, fallback);
    setErrorFields(error.message, error.code, error.reason, error.retryAfterSeconds);
    retryRequest_ = std::move(retry);
    finishOperation(operation, false, error.message);
}

void DesktopAuthController::setNoticeText(const QString &message)
{
    if (notice_ == message) return;
    notice_ = message;
    emit noticeChanged();
}

void DesktopAuthController::finishOperation(const QString &operation, bool ok, const QString &message)
{
    if (loading_) {
        loading_ = false;
        emit loadingChanged();
    }
    if (ok) retryRequest_ = {};
    emit operationFinished(operation, ok, message);
}

void DesktopAuthController::setTotpRequired(bool required)
{
    if (totpRequired_ == required) return;
    totpRequired_ = required;
    emit totpRequiredChanged();
}

void DesktopAuthController::setGuestSetupFields(const QString &status, const QString &name,
                                                const QString &refusal, const QString &expiresAt)
{
    guestSetupStatus_ = status;
    guestSetupName_ = name;
    guestSetupRefusal_ = refusal;
    guestSetupExpiresAt_ = expiresAt;
    emit guestSetupChanged();
}

void DesktopAuthController::clearError()
{
    clearErrorState();
}

void DesktopAuthController::clearNotice()
{
    setNoticeText({});
}

bool DesktopAuthController::hasRole(const QString &role) const
{
    return roles().contains(role);
}

void DesktopAuthController::login(const QString &email, const QString &password,
                                  const QString &totpCode, const QString &honeypot)
{
    if (loading_) return;
    ++generation_;
    loading_ = true;
    emit loadingChanged();
    clearErrorState();
    setNoticeText({});

    QString keyError;
    if (!createPendingKey(&keyError)) {
        setErrorFields(keyError);
        finishOperation(QStringLiteral("login"), false, keyError);
        return;
    }
    api_->setTokens(TokenPair{});
    api_->setDpopNonce({});

    const bool hadCode = !totpCode.isEmpty();
    QJsonObject body{
        {QStringLiteral("email"), email},
        {QStringLiteral("password"), password},
    };
    if (!totpCode.isEmpty()) body.insert(QStringLiteral("totpCode"), totpCode);
    if (!honeypot.isEmpty()) body.insert(QStringLiteral("username"), honeypot);

    const quint64 generation = generation_;
    QPointer<DesktopAuthController> self(this);
    api_->send(jsonRequest("POST", QStringLiteral("/api/auth/login"), body, false, true),
               [self, generation, email, password, totpCode, honeypot, hadCode](const ApiResponse &response) {
                   if (!self || self->generation_ != generation) return;
                   if (response.ok) {
                       QString parseError;
                       if (!self->adoptAuthResponse(response.json.object(), QStringLiteral("login"), &parseError)) {
                           self->discardPendingKey();
                           self->api_->setTokens(TokenPair{});
                           self->api_->setDpopNonce({});
                           self->setErrorFields(parseError);
                           self->finishOperation(QStringLiteral("login"), false, parseError);
                           return;
                       }
                       self->setTotpRequired(false);
                       self->clearErrorState();
                       self->setNoticeText({});
                       self->finishOperation(QStringLiteral("login"), true, {});
                       return;
                   }

                   self->discardPendingKey();
                   self->api_->setTokens(TokenPair{});
                   self->api_->setDpopNonce({});
                   DesktopApiError error = parseDesktopApiError(response);
                   if (error.code == QStringLiteral("AUTH_TOTP_REQUIRED")) {
                       self->setTotpRequired(true);
                   } else if (error.code == QStringLiteral("AUTH_INVALID_CREDENTIALS")
                              && hadCode && self->totpRequired_) {
                       error.message = QStringLiteral("That code was not accepted. Wait for the next code and try again.");
                   } else if (response.status == 429) {
                       error.message = QStringLiteral("Too many sign-in attempts. Wait a minute and try again.");
                   }
                   self->setErrorFields(error.message, error.code, error.reason, error.retryAfterSeconds);
                   self->retryRequest_ = RetryRequest{RetryKind::Login, email, password, totpCode, honeypot};
                   self->finishOperation(QStringLiteral("login"), false, error.message);
               });
}

void DesktopAuthController::registerUser(const QString &name, const QString &email,
                                         const QString &password)
{
    if (loading_) return;
    ++generation_;
    loading_ = true;
    emit loadingChanged();
    clearErrorState();
    setNoticeText({});

    const QJsonObject body{
        {QStringLiteral("name"), name},
        {QStringLiteral("email"), email},
        {QStringLiteral("password"), password},
    };
    const quint64 generation = generation_;
    QPointer<DesktopAuthController> self(this);
    api_->send(jsonRequest("POST", QStringLiteral("/api/auth/register"), body, false, false),
               [self, generation, name, email, password](const ApiResponse &response) {
                   if (!self || self->generation_ != generation) return;
                   if (response.ok) {
                       const QString message = dataMessage(
                           response, QStringLiteral("Registration received. Check your email for the next step."));
                       self->registrationOpen_ = true;
                       self->registrationChecked_ = true;
                       emit self->registrationChanged();
                       self->clearErrorState();
                       self->setNoticeText(message);
                       self->finishOperation(QStringLiteral("register"), true, message);
                       return;
                   }
                   DesktopApiError error = parseDesktopApiError(response);
                   if (error.reason == QStringLiteral("registration_closed")) {
                       self->registrationOpen_ = false;
                       self->registrationChecked_ = true;
                       emit self->registrationChanged();
                   }
                   self->setErrorFields(error.message, error.code, error.reason, error.retryAfterSeconds);
                   self->retryRequest_ = RetryRequest{RetryKind::Register, name, email, password, {}};
                   self->finishOperation(QStringLiteral("register"), false, error.message);
               });
}

void DesktopAuthController::checkRegistrationOpen()
{
    QPointer<DesktopAuthController> self(this);
    api_->send(jsonRequest("GET", QStringLiteral("/api/auth/registration"), {}, false, false),
               [self](const ApiResponse &response) {
                   if (!self) return;
                   self->registrationChecked_ = true;
                   if (response.ok) {
                       self->registrationOpen_ =
                           response.json.object().value(QStringLiteral("data")).toObject()
                               .value(QStringLiteral("open")).toBool(true);
                   } else {
                       self->registrationOpen_ = true;
                   }
                   emit self->registrationChanged();
               });
}

void DesktopAuthController::requestPasswordReset(const QString &email)
{
    if (loading_) return;
    ++generation_;
    loading_ = true;
    emit loadingChanged();
    clearErrorState();
    setNoticeText({});

    const QJsonObject body{{QStringLiteral("email"), email}};
    const quint64 generation = generation_;
    QPointer<DesktopAuthController> self(this);
    api_->send(jsonRequest("POST", QStringLiteral("/api/auth/password/reset-request"), body, false, false),
               [self, generation, email](const ApiResponse &response) {
                   if (!self || self->generation_ != generation) return;
                   if (response.ok) {
                       const QString message = dataMessage(
                           response,
                           QStringLiteral("If that address belongs to an account, a reset link is on its way. Check your inbox and spam folder."));
                       self->clearErrorState();
                       self->setNoticeText(message);
                       self->finishOperation(QStringLiteral("requestPasswordReset"), true, message);
                       return;
                   }
                   self->setFailure(QStringLiteral("requestPasswordReset"), response, {},
                                    RetryRequest{RetryKind::RequestPasswordReset, email, {}, {}, {}});
               });
}

void DesktopAuthController::resetPassword(const QString &token, const QString &password)
{
    if (loading_) return;
    if (token.trimmed().isEmpty()) {
        setErrorFields(QStringLiteral("This password reset link is invalid or has expired."),
                       QStringLiteral("invalid_link"));
        emit operationFinished(QStringLiteral("resetPassword"), false, errorMessage_);
        return;
    }
    if (password.size() < 8 || password.size() > 255) {
        setErrorFields(QStringLiteral("Use 8 to 255 characters."), QStringLiteral("password_length"));
        emit operationFinished(QStringLiteral("resetPassword"), false, errorMessage_);
        return;
    }
    ++generation_;
    loading_ = true;
    emit loadingChanged();
    clearErrorState();
    setNoticeText({});

    const QJsonObject body{
        {QStringLiteral("token"), token},
        {QStringLiteral("password"), password},
    };
    const quint64 generation = generation_;
    QPointer<DesktopAuthController> self(this);
    api_->send(jsonRequest("POST", QStringLiteral("/api/auth/password/reset"), body, false, false),
               [self, generation, token](const ApiResponse &response) {
                   if (!self || self->generation_ != generation) return;
                   if (response.ok) {
                       if (self->authenticated_) self->clearLocalSession(true);
                       const QString message = dataMessage(
                           response, QStringLiteral("Your password has been reset. Log in with your new password."));
                       self->clearErrorState();
                       self->setNoticeText(message);
                       self->finishOperation(QStringLiteral("resetPassword"), true, message);
                       return;
                   }
                   DesktopApiError error = parseDesktopApiError(response);
                   if (response.status == 400
                       && (error.message.isEmpty() || error.message.contains(QStringLiteral("token"), Qt::CaseInsensitive))) {
                       error.message = QStringLiteral("This password reset link is invalid or has expired.");
                   }
                   self->setErrorFields(error.message, error.code, error.reason, error.retryAfterSeconds);
                   self->retryRequest_ = {};
                   self->finishOperation(QStringLiteral("resetPassword"), false, error.message);
               });
}

void DesktopAuthController::verifyEmail(const QString &token)
{
    if (!authenticated_) {
        const QString message = QStringLiteral("Sign in to the account this link was sent for to verify the address.");
        setErrorFields(message, QStringLiteral("signInRequired"));
        retryRequest_ = RetryRequest{RetryKind::VerifyEmail, token, {}, {}, {}};
        emit operationFinished(QStringLiteral("verifyEmail"), false, message);
        return;
    }
    if (loading_) return;
    if (token.trimmed().isEmpty()) {
        const QString message = QStringLiteral("This verification link is invalid or has expired.");
        setErrorFields(message, QStringLiteral("invalid_link"));
        emit operationFinished(QStringLiteral("verifyEmail"), false, message);
        return;
    }
    ++generation_;
    loading_ = true;
    emit loadingChanged();
    clearErrorState();
    setNoticeText({});
    emailChanged_ = false;
    emit emailChangedChanged();

    const QJsonObject body{{QStringLiteral("token"), token}};
    const quint64 generation = generation_;
    QPointer<DesktopAuthController> self(this);
    api_->send(jsonRequest("POST", QStringLiteral("/api/auth/email/verify"), body, true, true),
               [self, generation, token](const ApiResponse &response) {
                   if (!self || self->generation_ != generation) return;
                   if (response.ok) {
                       const QJsonObject data = jsonFromResponseData(response);
                       self->emailChanged_ = data.value(QStringLiteral("emailChanged")).toBool(false);
                       emit self->emailChangedChanged();
                       const QString message = self->emailChanged_
                                                   ? QStringLiteral("Your account now uses this email address, and your other sessions were signed out.")
                                                   : dataMessage(response, QStringLiteral("Your email address is verified."));
                       self->clearErrorState();
                       self->setNoticeText(message);
                       self->finishOperation(QStringLiteral("verifyEmail"), true, message);
                       self->refreshProfileSilently();
                       return;
                   }
                   DesktopApiError error = parseDesktopApiError(response);
                   if (error.reason == QStringLiteral("verification_link_other_account")) {
                       error.message = QStringLiteral("This verification link was sent for another account. Sign out and continue to verify it.");
                   } else if (response.status == 400 || response.status == 422) {
                       error.message = QStringLiteral("This verification link is invalid or has expired.");
                   } else if (response.status == 403) {
                       error.reason = QStringLiteral("verification_link_other_account");
                   }
                   self->setErrorFields(error.message, error.code, error.reason, error.retryAfterSeconds);
                   self->retryRequest_ = RetryRequest{RetryKind::VerifyEmail, token, {}, {}, {}};
                   self->finishOperation(QStringLiteral("verifyEmail"), false, error.message);
               });
}

void DesktopAuthController::resendVerificationEmail()
{
    if (!authenticated_) {
        const QString message = QStringLiteral("Log in to request a new verification link.");
        setErrorFields(message, QStringLiteral("signInRequired"));
        emit operationFinished(QStringLiteral("resendVerificationEmail"), false, message);
        return;
    }
    if (loading_) return;
    ++generation_;
    loading_ = true;
    emit loadingChanged();
    clearErrorState();
    setNoticeText({});

    const quint64 generation = generation_;
    QPointer<DesktopAuthController> self(this);
    api_->send(jsonRequest("POST", QStringLiteral("/api/auth/me/email/verification"), {}, true, true),
               [self, generation](const ApiResponse &response) {
                   if (!self || self->generation_ != generation) return;
                   if (response.ok) {
                       const QString message = dataMessage(
                           response,
                           QStringLiteral("If your email address still needs verification, a new link is on its way. Check your inbox and spam folder."));
                       self->clearErrorState();
                       self->setNoticeText(message);
                       self->finishOperation(QStringLiteral("resendVerificationEmail"), true, message);
                       return;
                   }
                   self->setFailure(QStringLiteral("resendVerificationEmail"), response, {},
                                    RetryRequest{RetryKind::ResendVerification, {}, {}, {}, {}});
               });
}

void DesktopAuthController::guestSetupInspect(const QString &token)
{
    const QString trimmed = token.trimmed();
    if (trimmed.isEmpty()) {
        setGuestSetupFields(QStringLiteral("refused"), {}, QStringLiteral("invalid"));
        const QString message = QStringLiteral("This setup link is not valid. A newer link may have replaced it. Ask the person who sent it for a new link.");
        setErrorFields(message, QStringLiteral("invalid"));
        emit operationFinished(QStringLiteral("guestSetupInspect"), false, message);
        return;
    }
    setGuestSetupFields(QStringLiteral("checking"));
    clearErrorState();
    const QJsonObject body{{QStringLiteral("token"), trimmed}};
    QPointer<DesktopAuthController> self(this);
    api_->send(jsonRequest("POST", QStringLiteral("/api/auth/guest-setup/inspect"), body, false, false),
               [self, trimmed](const ApiResponse &response) {
                   if (!self) return;
                   if (response.ok) {
                       const QJsonObject data = jsonFromResponseData(response);
                       const QString name = data.value(QStringLiteral("name")).toString();
                       const QString expiresAt = data.value(QStringLiteral("expiresAt")).toString();
                       self->setGuestSetupFields(QStringLiteral("ready"), name, {}, expiresAt);
                       self->clearErrorState();
                       self->retryRequest_ = {};
                       emit self->operationFinished(QStringLiteral("guestSetupInspect"), true, name);
                       return;
                   }
                   DesktopApiError error = parseDesktopApiError(response);
                   if (response.status == 410 || response.status == 422) {
                       const QString refusal = error.reason.isEmpty() ? QStringLiteral("invalid") : error.reason;
                       self->setGuestSetupFields(QStringLiteral("refused"), {}, refusal);
                       if (error.message.isEmpty()) {
                           if (refusal == QStringLiteral("used")) {
                               error.message = QStringLiteral("This setup link has already been used. If you cannot sign in, ask the person who sent it for a new link.");
                           } else if (refusal == QStringLiteral("expired")) {
                               error.message = QStringLiteral("This setup link has expired. Ask the person who sent it for a new link.");
                           } else {
                               error.message = QStringLiteral("This setup link is not valid. A newer link may have replaced it. Ask the person who sent it for a new link.");
                           }
                       }
                   } else {
                       self->setGuestSetupFields(QStringLiteral("unreadable"));
                       if (error.message.isEmpty()) {
                           error.message = QStringLiteral("The setup link could not be checked. Check your connection and try again.");
                       }
                   }
                   self->setErrorFields(error.message, error.code, error.reason, error.retryAfterSeconds);
                   self->retryRequest_ = RetryRequest{RetryKind::GuestSetupInspect, trimmed, {}, {}, {}};
                   emit self->operationFinished(QStringLiteral("guestSetupInspect"), false, error.message);
               });
}

void DesktopAuthController::guestSetupPassword(const QString &token, const QString &email,
                                               const QString &password)
{
    if (authenticated_) {
        const QString message = QStringLiteral("You are signed in. Sign out to set up this guest account.");
        setErrorFields(message, QStringLiteral("signedIn"));
        emit operationFinished(QStringLiteral("guestSetupPassword"), false, message);
        return;
    }
    if (loading_) return;
    if (token.trimmed().isEmpty()) {
        setGuestSetupFields(QStringLiteral("refused"), {}, QStringLiteral("invalid"));
        const QString message = QStringLiteral("This setup link is not valid. A newer link may have replaced it. Ask the person who sent it for a new link.");
        setErrorFields(message, QStringLiteral("invalid"));
        emit operationFinished(QStringLiteral("guestSetupPassword"), false, message);
        return;
    }
    if (password.size() < 8 || password.size() > 255) {
        const QString message = QStringLiteral("Use 8 to 255 characters.");
        setErrorFields(message, QStringLiteral("password_length"));
        emit operationFinished(QStringLiteral("guestSetupPassword"), false, message);
        return;
    }
    ++generation_;
    loading_ = true;
    emit loadingChanged();
    clearErrorState();
    setNoticeText({});

    QString keyError;
    if (!createPendingKey(&keyError)) {
        setErrorFields(keyError);
        finishOperation(QStringLiteral("guestSetupPassword"), false, keyError);
        return;
    }
    api_->setTokens(TokenPair{});
    api_->setDpopNonce({});

    const QJsonObject body{
        {QStringLiteral("token"), token.trimmed()},
        {QStringLiteral("email"), email},
        {QStringLiteral("password"), password},
    };
    const quint64 generation = generation_;
    QPointer<DesktopAuthController> self(this);
    api_->send(jsonRequest("POST", QStringLiteral("/api/auth/guest-setup/password"), body, false, true),
               [self, generation, token, email](const ApiResponse &response) {
                   if (!self || self->generation_ != generation) return;
                   if (response.ok) {
                       QString parseError;
                       if (!self->adoptAuthResponse(response.json.object(), QStringLiteral("guestSetupPassword"), &parseError)) {
                           self->discardPendingKey();
                           self->api_->setTokens(TokenPair{});
                           self->api_->setDpopNonce({});
                           self->setErrorFields(parseError);
                           self->finishOperation(QStringLiteral("guestSetupPassword"), false, parseError);
                           return;
                       }
                       self->clearErrorState();
                       const QString message = QStringLiteral("Your guest account is set up.");
                       self->setNoticeText(message);
                       self->finishOperation(QStringLiteral("guestSetupPassword"), true, message);
                       return;
                   }

                   self->discardPendingKey();
                   self->api_->setTokens(TokenPair{});
                   self->api_->setDpopNonce({});
                   DesktopApiError error = parseDesktopApiError(response);
                   if (response.status == 410) {
                       const QString refusal = error.reason.isEmpty() ? QStringLiteral("invalid") : error.reason;
                       self->setGuestSetupFields(QStringLiteral("refused"), self->guestSetupName_, refusal,
                                                 self->guestSetupExpiresAt_);
                       if (error.message.isEmpty()) {
                           error.message = refusal == QStringLiteral("used")
                                               ? QStringLiteral("This setup link has already been used. If you cannot sign in, ask the person who sent it for a new link.")
                                               : refusal == QStringLiteral("expired")
                                                     ? QStringLiteral("This setup link has expired. Ask the person who sent it for a new link.")
                                                     : QStringLiteral("This setup link is not valid. A newer link may have replaced it. Ask the person who sent it for a new link.");
                       }
                   }
                   self->setErrorFields(error.message, error.code, error.reason, error.retryAfterSeconds);
                   self->retryRequest_ = {};
                   self->finishOperation(QStringLiteral("guestSetupPassword"), false, error.message);
               });
}

void DesktopAuthController::logout()
{
    ++generation_;
    clearErrorState();
    setNoticeText({});
    if (authenticated_) {
        emit signingOut();
        const client::ApiClient &session = api_->coreClient();
        pendingLogouts_.add({
            .createdAt = baander::core::appLoop().wallNow(),
            .server = session.server(),
            .key = {.id = baander::core::toCore(keyId_),
                    .store = baander::core::toCore(baander::core::keyBackendName(keyBackend_))},
            .tokens = session.tokens(),
        });
        clearLocalSession(false);
    } else {
        clearLocalSession(true);
    }
    finishOperation(QStringLiteral("logout"), true, {});
}

void DesktopAuthController::requestProfileInternal(bool duringInitialize, bool silent,
                                                   const std::function<void(bool)> &done)
{
    if (!authenticated_) {
        if (duringInitialize && initializing_) {
            initializing_ = false;
            emit initializingChanged();
        }
        return;
    }
    if (duringInitialize) {
        initializing_ = true;
        emit initializingChanged();
    } else if (!silent) {
        loading_ = true;
        emit loadingChanged();
    }
    const quint64 generation = silent || duringInitialize ? generation_ : ++generation_;
    const QString requestKeyId = keyId_;
    QPointer<DesktopAuthController> self(this);
    api_->send(jsonRequest("GET", QStringLiteral("/api/auth/me"), {}, true, true),
               [self, generation, duringInitialize, silent, requestKeyId, done](const ApiResponse &response) {
                   if (!self) return;
                   const bool sameSession = self->authenticated_ && self->keyId_ == requestKeyId;
                   if (!sameSession || (!silent && !duringInitialize && self->generation_ != generation)) {
                       if (self->initializing_ && duringInitialize) {
                           self->initializing_ = false;
                           emit self->initializingChanged();
                       }
                       done(false);
                       return;
                   }
                   self->handleProfileResponse(response, duringInitialize, silent,
                                               QStringLiteral("refreshProfile"), generation);
                   done(response.ok);
               });
}

void DesktopAuthController::refreshProfileSilently(const QJSValue &done)
{
    const auto report = [done](bool ok) {
        if (done.isCallable()) done.call({QJSValue(ok)});
    };
    if (authenticated_) requestProfileInternal(false, true, report);
    else report(false);
}

void DesktopAuthController::handleProfileResponse(const ApiResponse &response, bool duringInitialize,
                                                  bool silent, const QString &operation,
                                                  quint64)
{
    if (response.ok) {
        const QJsonObject data = jsonFromResponseData(response);
        if (!data.isEmpty()) {
            if (authenticated_) {
                setProfileFromJson(data);
                persistSession();
            }
        }
        if (!silent) clearErrorState();
        if (duringInitialize) {
            initializing_ = false;
            emit initializingChanged();
        }
        if (!duringInitialize && !silent) {
            finishOperation(operation, true, {});
        }
        return;
    }

    DesktopApiError error = parseDesktopApiError(response);
    if (response.status == 401 && authenticated_) {
        clearLocalSession(true);
        const QString message = QStringLiteral("Your session has expired. Sign in again.");
        setErrorFields(message, QStringLiteral("session_expired"));
        setNoticeText({});
        emit sessionExpired();
    } else if (response.status == 401 && !authenticated_) {
        if (error.message.isEmpty()) error.message = QStringLiteral("Your session has expired. Sign in again.");
    } else if (!silent) {
        setErrorFields(error.message, error.code, error.reason, error.retryAfterSeconds);
    }
    if (!silent || duringInitialize) retryRequest_ = RetryRequest{RetryKind::RefreshProfile, {}, {}, {}, {}};
    if (duringInitialize) {
        initializing_ = false;
        emit initializingChanged();
    }
    if (!duringInitialize && !silent) {
        finishOperation(operation, false, error.message.isEmpty() ? errorMessage_ : error.message);
    }
}

void DesktopAuthController::refreshProfile()
{
    if (!authenticated_) {
        const QString message = QStringLiteral("Sign in to refresh your profile.");
        setErrorFields(message, QStringLiteral("signInRequired"));
        emit operationFinished(QStringLiteral("refreshProfile"), false, message);
        return;
    }
    if (loading_) return;
    clearErrorState();
    requestProfileInternal(false, false);
}

void DesktopAuthController::retry()
{
    if (loading_) return;
    const RetryRequest retry = retryRequest_;
    switch (retry.kind) {
    case RetryKind::None:
        if (authenticated_) refreshProfile();
        return;
    case RetryKind::Login:
        login(retry.first, retry.second, retry.third, retry.fourth);
        return;
    case RetryKind::Register:
        registerUser(retry.first, retry.second, retry.third);
        return;
    case RetryKind::RequestPasswordReset:
        requestPasswordReset(retry.first);
        return;
    case RetryKind::ResetPassword:
        return;
    case RetryKind::VerifyEmail:
        verifyEmail(retry.first);
        return;
    case RetryKind::ResendVerification:
        resendVerificationEmail();
        return;
    case RetryKind::GuestSetupInspect:
        guestSetupInspect(retry.first);
        return;
    case RetryKind::GuestSetupPassword:
        return;
    case RetryKind::RefreshProfile:
        refreshProfile();
        return;
    }
}

bool DesktopAuthController::setServerUrl(const QString &url)
{
    QString error;
    if (!serverConfig_.setServerUrl(url, &error)) {
        setErrorFields(error);
        emit operationFinished(QStringLiteral("setServerUrl"), false, error);
        return false;
    }
    const bool moved = serverUrl_ != serverConfig_.serverUrl();
    if (moved) {
        serverUrl_ = serverConfig_.serverUrl();
        ++generation_;
        if (loading_) {
            loading_ = false;
            emit loadingChanged();
        }
        if (authenticated_) resetSession();
        else clearLocalSession(true);
        api_->setBaseUrl(serverConfig_.baseUrl());
        api_->setDpopNonce({});
        emit serverUrlChanged();
    }
    clearErrorState();
    const QString message = serverUrl_.isEmpty() ? QStringLiteral("Server address cleared.")
                                                 : QStringLiteral("Server address saved.");
    setNoticeText(message);
    retryRequest_ = {};
    if (moved) loadSavedSession();
    emit operationFinished(QStringLiteral("setServerUrl"), true, message);
    return true;
}

void DesktopAuthController::handleTokensChanged()
{
    if (!authenticated_) return;
    persistSession();
    emit sessionChanged();
}

void DesktopAuthController::handleRefreshRejected(const QString &, const QString &)
{
    if (!authenticated_) return;
    clearLocalSession(true);
    const QString message = QStringLiteral("Your session has expired. Sign in again.");
    setErrorFields(message, QStringLiteral("session_expired"));
    setNoticeText({});
    emit sessionExpired();
}

void DesktopAuthController::resetDeviceAuthorization()
{
    deviceState_ = QStringLiteral("idle");
    deviceRequest_.clear();
    deviceError_.clear();
    deviceErrorReason_.clear();
    deviceUserCode_.clear();
    emit deviceChanged();
}

void DesktopAuthController::verifyDeviceCode(const QString &userCode)
{
    const QString normalized = normalizeDeviceUserCode(userCode);
    if (normalized.size() != 8) {
        deviceState_ = QStringLiteral("idle");
        deviceRequest_.clear();
        deviceError_ = QStringLiteral("Enter the 8-character code shown on your device.");
        deviceErrorReason_.clear();
        emit deviceChanged();
        emit operationFinished(QStringLiteral("verifyDeviceCode"), false, deviceError_);
        return;
    }
    if (!authenticated_) {
        deviceError_ = QStringLiteral("Sign in to connect a device.");
        deviceErrorReason_.clear();
        deviceState_ = QStringLiteral("idle");
        emit deviceChanged();
        emit operationFinished(QStringLiteral("verifyDeviceCode"), false, deviceError_);
        return;
    }
    ++generation_;
    deviceState_ = QStringLiteral("lookingUp");
    deviceUserCode_ = normalized;
    deviceRequest_.clear();
    deviceError_.clear();
    deviceErrorReason_.clear();
    emit deviceChanged();

    const QString path = QStringLiteral("/api/oauth/device/verify?user_code=%1").arg(percentEncoded(normalized));
    const quint64 generation = generation_;
    QPointer<DesktopAuthController> self(this);
    api_->send(jsonRequest("GET", path, {}, true, true),
               [self, generation](const ApiResponse &response) {
                   if (!self || self->generation_ != generation) return;
                   self->handleDeviceVerifyResponse(response);
               });
}

void DesktopAuthController::handleDeviceVerifyResponse(const ApiResponse &response)
{
    if (response.ok) {
        const QJsonObject data = jsonFromResponseData(response);
        QVariantMap request;
        request.insert(QStringLiteral("userCode"), data.value(QStringLiteral("userCode")).toString());
        request.insert(QStringLiteral("clientId"), data.value(QStringLiteral("clientId")).toString());
        request.insert(QStringLiteral("clientName"), data.value(QStringLiteral("clientName")).toString());
        request.insert(QStringLiteral("scopes"), data.value(QStringLiteral("scopes")).toArray().toVariantList());
        request.insert(QStringLiteral("expiresAt"), data.value(QStringLiteral("expiresAt")).toString());
        deviceRequest_ = request;
        deviceState_ = QStringLiteral("confirm");
        deviceError_.clear();
        deviceErrorReason_.clear();
        emit deviceChanged();
        finishOperation(QStringLiteral("verifyDeviceCode"), true, {});
        return;
    }
    const DesktopApiError error = parseDesktopApiError(response);
    deviceState_ = QStringLiteral("idle");
    deviceError_ = error.message;
    deviceErrorReason_ = response.status == 400 ? error.reason : QString();
    if (deviceError_.isEmpty()) deviceError_ = QStringLiteral("This code is unknown or has expired.");
    emit deviceChanged();
    retryRequest_ = RetryRequest{RetryKind::None};
    finishOperation(QStringLiteral("verifyDeviceCode"), false, deviceError_);
}

void DesktopAuthController::decideDeviceAuthorization(const QString &userCode, const QString &decision)
{
    if (decision != QStringLiteral("approve") && decision != QStringLiteral("deny")) return;
    if (!authenticated_) {
        deviceError_ = QStringLiteral("Sign in to connect a device.");
        deviceErrorReason_.clear();
        emit deviceChanged();
        emit operationFinished(QStringLiteral("decideDeviceAuthorization"), false, deviceError_);
        return;
    }
    const QString normalized = normalizeDeviceUserCode(userCode);
    if (normalized.size() != 8) {
        deviceError_ = QStringLiteral("Enter the 8-character code shown on your device.");
        deviceErrorReason_.clear();
        emit deviceChanged();
        emit operationFinished(QStringLiteral("decideDeviceAuthorization"), false, deviceError_);
        return;
    }
    ++generation_;
    deviceError_.clear();
    deviceErrorReason_.clear();
    emit deviceChanged();
    const QJsonObject body{
        {QStringLiteral("userCode"), normalized},
        {QStringLiteral("decision"), decision},
    };
    const quint64 generation = generation_;
    QPointer<DesktopAuthController> self(this);
    api_->send(jsonRequest("POST", QStringLiteral("/api/oauth/device/approve"), body, true, true),
               [self, generation](const ApiResponse &response) {
                   if (!self || self->generation_ != generation) return;
                   self->handleDeviceDecisionResponse(response);
               });
}

void DesktopAuthController::handleDeviceDecisionResponse(const ApiResponse &response)
{
    if (response.ok) {
        const QJsonObject data = jsonFromResponseData(response);
        const QString decision = data.value(QStringLiteral("decision")).toString();
        deviceState_ = decision == QStringLiteral("denied") ? QStringLiteral("denied")
                                                            : QStringLiteral("approved");
        deviceError_.clear();
        deviceErrorReason_.clear();
        emit deviceChanged();
        const QString message = data.value(QStringLiteral("message")).toString();
        setNoticeText(message);
        finishOperation(QStringLiteral("decideDeviceAuthorization"), true, message);
        return;
    }
    const DesktopApiError error = parseDesktopApiError(response);
    deviceState_ = QStringLiteral("idle");
    deviceError_ = error.message;
    deviceErrorReason_ = error.reason;
    emit deviceChanged();
    finishOperation(QStringLiteral("decideDeviceAuthorization"), false, error.message);
}

void DesktopAuthController::resetAuthorization()
{
    authorizationState_ = QStringLiteral("idle");
    authorizationRequest_.clear();
    authorizationError_.clear();
    authorizationErrorCode_.clear();
    authorizationRedirectUri_.clear();
    emit authorizationChanged();
}

void DesktopAuthController::lookupAuthorization(const QString &clientId, const QString &requestUri)
{
    if (!authenticated_) {
        authorizationState_ = QStringLiteral("failed");
        authorizationRequest_.clear();
        authorizationError_ = QStringLiteral("Sign in to allow access.");
        authorizationErrorCode_.clear();
        authorizationRedirectUri_.clear();
        emit authorizationChanged();
        emit operationFinished(QStringLiteral("lookupAuthorization"), false, authorizationError_);
        return;
    }
    if (clientId.isEmpty() || requestUri.isEmpty()) {
        authorizationState_ = QStringLiteral("rejected");
        authorizationRequest_.clear();
        authorizationError_ = QStringLiteral("This sign-in request is not valid, so you can't continue. Go back to the app and try again.");
        authorizationErrorCode_ = QStringLiteral("invalid_request");
        authorizationRedirectUri_.clear();
        emit authorizationChanged();
        emit operationFinished(QStringLiteral("lookupAuthorization"), false, authorizationError_);
        return;
    }
    ++generation_;
    authorizationState_ = QStringLiteral("loading");
    authorizationRequest_.clear();
    authorizationError_.clear();
    authorizationErrorCode_.clear();
    authorizationRedirectUri_.clear();
    emit authorizationChanged();

    const QString path = QStringLiteral("/api/oauth/authorize?client_id=%1&request_uri=%2")
                             .arg(percentEncoded(clientId), percentEncoded(requestUri));
    const quint64 generation = generation_;
    QPointer<DesktopAuthController> self(this);
    api_->send(jsonRequest("GET", path, {}, true, true),
               [self, generation](const ApiResponse &response) {
                   if (!self || self->generation_ != generation) return;
                   self->handleAuthorizationLookupResponse(response);
               });
}

void DesktopAuthController::handleAuthorizationLookupResponse(const ApiResponse &response)
{
    const QJsonObject root = response.json.isObject() ? response.json.object() : QJsonObject{};
    if (response.ok) {
        const QString clientName = root.value(QStringLiteral("client_name")).toString();
        const QString clientType = root.value(QStringLiteral("client_type")).toString();
        const QJsonValue scopesValue = root.value(QStringLiteral("scopes"));
        const QString redirectUri = root.value(QStringLiteral("redirect_uri")).toString();
        if (clientName.isEmpty() || !scopesValue.isArray() || redirectUri.isEmpty()) {
            authorizationState_ = QStringLiteral("failed");
            authorizationError_ = QStringLiteral("The authorization endpoint returned an unexpected answer.");
            authorizationErrorCode_.clear();
            emit authorizationChanged();
            finishOperation(QStringLiteral("lookupAuthorization"), false, authorizationError_);
            return;
        }
        authorizationRequest_ = QVariantMap{
            {QStringLiteral("clientId"), root.value(QStringLiteral("client_id")).toString()},
            {QStringLiteral("clientName"), clientName},
            {QStringLiteral("clientType"), clientType},
            {QStringLiteral("scopes"), scopesValue.toArray().toVariantList()},
            {QStringLiteral("redirectUri"), redirectUri},
        };
        authorizationState_ = QStringLiteral("consent");
        authorizationError_.clear();
        authorizationErrorCode_.clear();
        authorizationRedirectUri_.clear();
        emit authorizationChanged();
        finishOperation(QStringLiteral("lookupAuthorization"), true, {});
        return;
    }

    if (response.status == 400) {
        const QString candidate = root.value(QStringLiteral("redirect_uri")).toString();
        if (!candidate.isEmpty()) {
            const QString safe = checkedClientRedirect(candidate, {});
            if (safe.isEmpty()) {
                authorizationState_ = QStringLiteral("unsafeRedirect");
                authorizationError_ = QStringLiteral("The server answered with an unexpected return address, so you were not sent back to the app. Close this page and start signing in again from the app.");
                authorizationErrorCode_.clear();
                emit authorizationChanged();
                finishOperation(QStringLiteral("lookupAuthorization"), false, authorizationError_);
                return;
            }
            authorizationState_ = QStringLiteral("leaving");
            authorizationRedirectUri_ = safe;
            authorizationError_.clear();
            authorizationErrorCode_.clear();
            emit authorizationChanged();
            emit authorizationRedirectRequested(safe);
            finishOperation(QStringLiteral("lookupAuthorization"), true, {});
            return;
        }
        const QString code = root.value(QStringLiteral("error")).toString();
        const QString description = root.value(QStringLiteral("error_description")).toString();
        authorizationState_ = QStringLiteral("rejected");
        authorizationErrorCode_ = code;
        authorizationError_ = description.isEmpty() ? code : description;
        emit authorizationChanged();
        finishOperation(QStringLiteral("lookupAuthorization"), false, authorizationError_);
        return;
    }

    const DesktopApiError error = parseDesktopApiError(response);
    authorizationState_ = QStringLiteral("failed");
    authorizationError_ = error.message;
    authorizationErrorCode_ = error.code;
    emit authorizationChanged();
    finishOperation(QStringLiteral("lookupAuthorization"), false, error.message);
}

void DesktopAuthController::decideAuthorization(const QString &clientId, const QString &requestUri,
                                                const QString &decision)
{
    if (decision != QStringLiteral("approve") && decision != QStringLiteral("deny")) return;
    if (!authenticated_) {
        authorizationState_ = QStringLiteral("failed");
        authorizationError_ = QStringLiteral("Sign in to allow access.");
        authorizationErrorCode_.clear();
        emit authorizationChanged();
        emit operationFinished(QStringLiteral("decideAuthorization"), false, authorizationError_);
        return;
    }
    ++generation_;
    authorizationError_.clear();
    authorizationErrorCode_.clear();
    authorizationRedirectUri_.clear();
    emit authorizationChanged();
    const QString expected = authorizationRequest_.value(QStringLiteral("redirectUri")).toString();
    const QJsonObject body{
        {QStringLiteral("client_id"), clientId},
        {QStringLiteral("request_uri"), requestUri},
        {QStringLiteral("decision"), decision},
    };
    const quint64 generation = generation_;
    QPointer<DesktopAuthController> self(this);
    api_->send(jsonRequest("POST", QStringLiteral("/api/oauth/authorize"), body, true, true),
               [self, generation, expected](const ApiResponse &response) {
                   if (!self || self->generation_ != generation) return;
                   self->handleAuthorizationDecisionResponse(response);
               });
}

void DesktopAuthController::handleAuthorizationDecisionResponse(const ApiResponse &response)
{
    const QJsonObject root = response.json.isObject() ? response.json.object() : QJsonObject{};
    if (response.ok) {
        const QString candidate = root.value(QStringLiteral("redirect_uri")).toString();
        const QString expected = authorizationRequest_.value(QStringLiteral("redirectUri")).toString();
        const QString safe = checkedClientRedirect(candidate, expected);
        if (safe.isEmpty()) {
            authorizationState_ = QStringLiteral("unsafeRedirect");
            authorizationError_ = QStringLiteral("The server answered with an unexpected return address, so you were not sent back to the app. Close this page and start signing in again from the app.");
            authorizationErrorCode_.clear();
            authorizationRedirectUri_.clear();
            emit authorizationChanged();
            finishOperation(QStringLiteral("decideAuthorization"), false, authorizationError_);
            return;
        }
        authorizationState_ = QStringLiteral("leaving");
        authorizationRedirectUri_ = safe;
        authorizationError_.clear();
        authorizationErrorCode_.clear();
        emit authorizationChanged();
        emit authorizationRedirectRequested(safe);
        finishOperation(QStringLiteral("decideAuthorization"), true, {});
        return;
    }
    if (response.status == 400) {
        const QString candidate = root.value(QStringLiteral("redirect_uri")).toString();
        if (!candidate.isEmpty()) {
            const QString expected = authorizationRequest_.value(QStringLiteral("redirectUri")).toString();
            const QString safe = checkedClientRedirect(candidate, expected);
            if (safe.isEmpty()) {
                authorizationState_ = QStringLiteral("unsafeRedirect");
                authorizationError_ = QStringLiteral("The server answered with an unexpected return address, so you were not sent back to the app. Close this page and start signing in again from the app.");
                authorizationErrorCode_.clear();
                emit authorizationChanged();
                finishOperation(QStringLiteral("decideAuthorization"), false, authorizationError_);
                return;
            }
            authorizationState_ = QStringLiteral("leaving");
            authorizationRedirectUri_ = safe;
            authorizationError_.clear();
            authorizationErrorCode_.clear();
            emit authorizationChanged();
            emit authorizationRedirectRequested(safe);
            finishOperation(QStringLiteral("decideAuthorization"), true, {});
            return;
        }
        const QString code = root.value(QStringLiteral("error")).toString();
        const QString description = root.value(QStringLiteral("error_description")).toString();
        authorizationState_ = QStringLiteral("rejected");
        authorizationErrorCode_ = code;
        authorizationError_ = description.isEmpty() ? code : description;
        emit authorizationChanged();
        finishOperation(QStringLiteral("decideAuthorization"), false, authorizationError_);
        return;
    }
    const DesktopApiError error = parseDesktopApiError(response);
    authorizationState_ = QStringLiteral("failed");
    authorizationError_ = error.message;
    authorizationErrorCode_ = error.code;
    emit authorizationChanged();
    finishOperation(QStringLiteral("decideAuthorization"), false, error.message);
}

} // namespace baander::desktop
