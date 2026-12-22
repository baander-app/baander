#pragma once

#include "core/api_client.h"
#include "core/file_key_store.h"
#include "core/key_storage.h"
#include "core/key_store.h"
#include "core/tpm_key_store.h"
#include "desktop/desktop_auth_store.h"
#include "desktop/desktop_server_config.h"

#include "baander/client/auth/pending_logouts.h"

#include <QJSValue>
#include <QJsonObject>
#include <QNetworkAccessManager>
#include <QObject>
#include <QString>
#include <QStringList>
#include <QVariantMap>

#include <functional>
#include <memory>

namespace baander::desktop {

struct DesktopAuthOptions {
    /** Settings file to use instead of the shared baander/desktop IniFormat file. */
    QString settingsFile;
    /** Directory for keys, the session file and the desktop auth store. */
    QString dataDirectory;
    /** Optional shared network manager; the controller owns one when null. */
    QNetworkAccessManager *networkManager = nullptr;
    /** Overrides the TPM probe so tests and desktops can force the file key backend. */
    std::function<baander::core::TpmProbeResult()> tpmProbe;
};

/**
 * The desktop mode's first-party session: password/TOTP login, registration, password reset,
 * email verification, guest setup, profile refresh, logout and OAuth device/consent pages.
 * Tokens and the profile are persisted in a 0600 file and restored on launch; DPoP keys use
 * the TPM backend when available and the 0600 file backend otherwise. A logout ends the local
 * session at once; the core's PendingLogouts tells the server afterwards. A session of another server
 * than the configured one stays stored and unused until its address returns or someone signs in.
 */
class DesktopAuthController : public QObject
{
    Q_OBJECT
    Q_PROPERTY(bool authenticated READ isAuthenticated NOTIFY authenticatedChanged)
    Q_PROPERTY(bool initialized READ isInitialized NOTIFY stateChanged)
    Q_PROPERTY(bool initializing READ isInitializing NOTIFY initializingChanged)
    Q_PROPERTY(bool loading READ isLoading NOTIFY loadingChanged)
    Q_PROPERTY(QVariantMap user READ user NOTIFY profileChanged)
    Q_PROPERTY(QVariantMap profile READ profile NOTIFY profileChanged)
    Q_PROPERTY(QString publicId READ publicId NOTIFY profileChanged)
    Q_PROPERTY(QString name READ name NOTIFY profileChanged)
    Q_PROPERTY(QString email READ email NOTIFY profileChanged)
    Q_PROPERTY(QStringList roles READ roles NOTIFY profileChanged)
    Q_PROPERTY(bool guest READ isGuest NOTIFY profileChanged)
    Q_PROPERTY(bool hasPassword READ hasPassword NOTIFY profileChanged)
    Q_PROPERTY(bool emailVerified READ emailVerified NOTIFY profileChanged)
    Q_PROPERTY(QString emailVerifiedAt READ emailVerifiedAt NOTIFY profileChanged)
    /** The server refuses the account everything but its own profile until its address is verified. */
    Q_PROPERTY(bool awaitsVerification READ awaitsVerification NOTIFY profileChanged)
    Q_PROPERTY(bool totpEnabled READ totpEnabled NOTIFY profileChanged)
    Q_PROPERTY(QString pendingEmail READ pendingEmail NOTIFY profileChanged)
    Q_PROPERTY(QString guestExpiresAt READ guestExpiresAt NOTIFY profileChanged)
    Q_PROPERTY(bool isAdmin READ isAdmin NOTIFY profileChanged)
    Q_PROPERTY(bool isSuperAdmin READ isSuperAdmin NOTIFY profileChanged)
    Q_PROPERTY(bool totpRequired READ totpRequired NOTIFY totpRequiredChanged)
    Q_PROPERTY(QString errorMessage READ errorMessage NOTIFY errorMessageChanged)
    Q_PROPERTY(QString errorCode READ errorCode NOTIFY errorMessageChanged)
    Q_PROPERTY(QString errorReason READ errorReason NOTIFY errorMessageChanged)
    Q_PROPERTY(int retryAfterSeconds READ retryAfterSeconds NOTIFY errorMessageChanged)
    Q_PROPERTY(QString notice READ notice NOTIFY noticeChanged)
    Q_PROPERTY(QString serverUrl READ serverUrl NOTIFY serverUrlChanged)
    Q_PROPERTY(bool hasServerUrl READ hasServerUrl NOTIFY serverUrlChanged)
    Q_PROPERTY(QString keyStorageBackend READ keyStorageBackend NOTIFY keyStorageChanged)
    Q_PROPERTY(QString keyStorageSummary READ keyStorageSummary NOTIFY keyStorageChanged)
    Q_PROPERTY(bool registrationOpen READ isRegistrationOpen NOTIFY registrationChanged)
    Q_PROPERTY(bool registrationChecked READ isRegistrationChecked NOTIFY registrationChanged)
    Q_PROPERTY(QString guestSetupStatus READ guestSetupStatus NOTIFY guestSetupChanged)
    Q_PROPERTY(QString guestSetupName READ guestSetupName NOTIFY guestSetupChanged)
    Q_PROPERTY(QString guestSetupRefusal READ guestSetupRefusal NOTIFY guestSetupChanged)
    Q_PROPERTY(QString guestSetupExpiresAt READ guestSetupExpiresAt NOTIFY guestSetupChanged)
    Q_PROPERTY(QString deviceState READ deviceState NOTIFY deviceChanged)
    Q_PROPERTY(QVariantMap deviceRequest READ deviceRequest NOTIFY deviceChanged)
    Q_PROPERTY(QString deviceError READ deviceError NOTIFY deviceChanged)
    Q_PROPERTY(QString deviceErrorReason READ deviceErrorReason NOTIFY deviceChanged)
    Q_PROPERTY(QString authorizationState READ authorizationState NOTIFY authorizationChanged)
    Q_PROPERTY(QVariantMap authorizationRequest READ authorizationRequest NOTIFY authorizationChanged)
    Q_PROPERTY(QString authorizationError READ authorizationError NOTIFY authorizationChanged)
    Q_PROPERTY(QString authorizationErrorCode READ authorizationErrorCode NOTIFY authorizationChanged)
    Q_PROPERTY(QString authorizationRedirectUri READ authorizationRedirectUri NOTIFY authorizationChanged)
    Q_PROPERTY(bool emailChanged READ emailChanged NOTIFY emailChangedChanged)

private:
    enum class RetryKind {
        None,
        Login,
        Register,
        RequestPasswordReset,
        ResetPassword,
        VerifyEmail,
        ResendVerification,
        GuestSetupInspect,
        GuestSetupPassword,
        RefreshProfile,
    };
    struct RetryRequest {
        RetryKind kind = RetryKind::None;
        QString first;
        QString second;
        QString third;
        QString fourth;
    };

public:
    explicit DesktopAuthController(QObject *parent = nullptr);
    explicit DesktopAuthController(const DesktopAuthOptions &options, QObject *parent = nullptr);
    ~DesktopAuthController() override;

    baander::core::ApiClient *apiClient() const { return api_; }
    DesktopServerConfig &serverConfig() { return serverConfig_; }
    DesktopAuthStore &authStore() { return store_; }
    QString dataDirectory() const { return dataDirectory_; }

    bool isAuthenticated() const { return authenticated_; }
    bool isInitialized() const { return initialized_; }
    bool isInitializing() const { return initializing_; }
    bool isLoading() const { return loading_; }
    QVariantMap user() const { return profile_; }
    QVariantMap profile() const { return profile_; }
    QString publicId() const { return profile_.value(QStringLiteral("publicId")).toString(); }
    QString name() const { return profile_.value(QStringLiteral("name")).toString(); }
    QString email() const { return profile_.value(QStringLiteral("email")).toString(); }
    QStringList roles() const;
    bool isGuest() const { return profile_.value(QStringLiteral("guest")).toBool(); }
    bool hasPassword() const { return profile_.value(QStringLiteral("hasPassword")).toBool(); }
    bool emailVerified() const { return !emailVerifiedAt().isEmpty(); }
    QString emailVerifiedAt() const;
    bool awaitsVerification() const;
    bool totpEnabled() const { return profile_.value(QStringLiteral("totpEnabled")).toBool(); }
    QString pendingEmail() const;
    QString guestExpiresAt() const;
    bool isAdmin() const { return roles().contains(QStringLiteral("ROLE_ADMIN")) || isSuperAdmin(); }
    bool isSuperAdmin() const { return roles().contains(QStringLiteral("ROLE_SUPER_ADMIN")); }
    bool totpRequired() const { return totpRequired_; }
    QString errorMessage() const { return errorMessage_; }
    QString errorCode() const { return errorCode_; }
    QString errorReason() const { return errorReason_; }
    int retryAfterSeconds() const { return retryAfterSeconds_; }
    QString notice() const { return notice_; }
    QString serverUrl() const { return serverUrl_; }
    bool hasServerUrl() const { return !serverUrl_.isEmpty(); }
    QString keyStorageBackend() const;
    QString keyStorageSummary() const;
    bool isRegistrationOpen() const { return registrationOpen_; }
    bool isRegistrationChecked() const { return registrationChecked_; }
    QString guestSetupStatus() const { return guestSetupStatus_; }
    QString guestSetupName() const { return guestSetupName_; }
    QString guestSetupRefusal() const { return guestSetupRefusal_; }
    QString guestSetupExpiresAt() const { return guestSetupExpiresAt_; }
    QString deviceState() const { return deviceState_; }
    QVariantMap deviceRequest() const { return deviceRequest_; }
    QString deviceError() const { return deviceError_; }
    QString deviceErrorReason() const { return deviceErrorReason_; }
    QString authorizationState() const { return authorizationState_; }
    QVariantMap authorizationRequest() const { return authorizationRequest_; }
    QString authorizationError() const { return authorizationError_; }
    QString authorizationErrorCode() const { return authorizationErrorCode_; }
    QString authorizationRedirectUri() const { return authorizationRedirectUri_; }
    bool emailChanged() const { return emailChanged_; }

    Q_INVOKABLE void initialize();
    Q_INVOKABLE void login(const QString &email, const QString &password,
                           const QString &totpCode = {}, const QString &honeypot = {});
    Q_INVOKABLE void registerUser(const QString &name, const QString &email, const QString &password);
    Q_INVOKABLE void checkRegistrationOpen();
    Q_INVOKABLE void requestPasswordReset(const QString &email);
    Q_INVOKABLE void resetPassword(const QString &token, const QString &password);
    Q_INVOKABLE void verifyEmail(const QString &token);
    Q_INVOKABLE void resendVerificationEmail();
    Q_INVOKABLE void guestSetupInspect(const QString &token);
    Q_INVOKABLE void guestSetupPassword(const QString &token, const QString &email, const QString &password);
    Q_INVOKABLE void logout();
    Q_INVOKABLE void refreshProfile();
    /**
     * Reads the profile again without `loading`, an error or `operationFinished`. `done(ok)` tells
     * the caller whether it was read.
     */
    Q_INVOKABLE void refreshProfileSilently(const QJSValue &done = {});
    Q_INVOKABLE void retry();
    Q_INVOKABLE bool setServerUrl(const QString &url);
    Q_INVOKABLE void clearError();
    Q_INVOKABLE void clearNotice();
    Q_INVOKABLE bool hasRole(const QString &role) const;
    Q_INVOKABLE void resetDeviceAuthorization();
    Q_INVOKABLE void verifyDeviceCode(const QString &userCode);
    Q_INVOKABLE void decideDeviceAuthorization(const QString &userCode, const QString &decision);
    Q_INVOKABLE void lookupAuthorization(const QString &clientId, const QString &requestUri);
    Q_INVOKABLE void decideAuthorization(const QString &clientId, const QString &requestUri,
                                         const QString &decision);
    Q_INVOKABLE void resetAuthorization();

signals:
    void authenticatedChanged();
    void stateChanged();
    void initializingChanged();
    void loadingChanged();
    void profileChanged();
    void sessionChanged();
    void serverUrlChanged();
    void keyStorageChanged();
    void errorMessageChanged();
    void noticeChanged();
    void totpRequiredChanged();
    void registrationChanged();
    void guestSetupChanged();
    void deviceChanged();
    void authorizationChanged();
    void emailChangedChanged();
    void operationFinished(const QString &operation, bool ok, const QString &message);
    void authorizationRedirectRequested(const QString &redirectUri);
    void sessionExpired();
    /** Requests started now still belong to the session that logout() is about to revoke. */
    void signingOut();

private:
    void loadSavedSession();
    void requestProfileInternal(bool duringInitialize, bool silent = false,
                                const std::function<void(bool)> &done = [](bool) {});
    void handleProfileResponse(const baander::core::ApiResponse &response, bool duringInitialize,
                               bool silent, const QString &operation, quint64 generation);
    bool createPendingKey(QString *error);
    void discardPendingKey();
    bool adoptAuthResponse(const QJsonObject &root, const QString &operation, QString *error);
    QString serverOrigin() const;
    void persistSession();
    /** Ends the stored session of another account or server like a logout, before this one takes its place. */
    void endReplacedSession();
    void setProfileFromJson(const QJsonObject &profile);
    /** Ends the signed-in session on this device; without one it only drops the key of an unfinished sign-in. */
    void clearLocalSession(bool removeKey);
    /** Forgets the session here and leaves it stored. */
    void resetSession();
    void handleTokensChanged();
    void handleRefreshRejected(const QString &error, const QString &description);
    void handleDeviceVerifyResponse(const baander::core::ApiResponse &response);
    void handleDeviceDecisionResponse(const baander::core::ApiResponse &response);
    void handleAuthorizationLookupResponse(const baander::core::ApiResponse &response);
    void handleAuthorizationDecisionResponse(const baander::core::ApiResponse &response);

    void clearErrorState();
    void setErrorFields(const QString &message, const QString &code = {},
                        const QString &reason = {}, int retryAfter = 0);
    void setFailure(const QString &operation, const baander::core::ApiResponse &response,
                    const QString &fallback, RetryRequest retry);
    void setNoticeText(const QString &message);
    void finishOperation(const QString &operation, bool ok, const QString &message);
    void setTotpRequired(bool required);
    void setGuestSetupFields(const QString &status, const QString &name = {},
                             const QString &refusal = {}, const QString &expiresAt = {});
    baander::core::ApiRequest jsonRequest(QByteArray method, const QString &path,
                                          const QJsonObject &body, bool authenticated, bool dpop) const;

    DesktopServerConfig serverConfig_;
    QString dataDirectory_;
    baander::core::FileKeyStore fileKeys_;
    baander::core::TpmKeyStore tpmKeys_;
    std::unique_ptr<baander::core::KeyStore> platformKeys_;
    baander::core::KeyStorage keyStorage_;
    baander::core::QtPrivateStorage storage_;
    baander::core::QtLog log_;
    DesktopAuthStore store_;
    QNetworkAccessManager logoutNetwork_;
    baander::core::QtHttp logoutHttp_{&logoutNetwork_};
    client::PendingLogouts pendingLogouts_;
    baander::core::ApiClient *api_ = nullptr;

    QString keyId_;
    baander::core::KeyBackend keyBackend_ = baander::core::KeyBackend::File;
    bool hasKey_ = false;
    QVariantMap profile_;
    QJsonObject profileJson_;
    bool authenticated_ = false;
    bool initialized_ = false;
    bool initializing_ = false;
    bool loading_ = false;
    bool totpRequired_ = false;
    QString errorMessage_;
    QString errorCode_;
    QString errorReason_;
    int retryAfterSeconds_ = 0;
    QString notice_;
    QString serverUrl_;
    quint64 generation_ = 0;
    RetryRequest retryRequest_;

    bool registrationOpen_ = true;
    bool registrationChecked_ = false;

    QString guestSetupStatus_ = QStringLiteral("idle");
    QString guestSetupName_;
    QString guestSetupRefusal_;
    QString guestSetupExpiresAt_;

    QString deviceState_ = QStringLiteral("idle");
    QVariantMap deviceRequest_;
    QString deviceError_;
    QString deviceErrorReason_;
    QString deviceUserCode_;

    QString authorizationState_ = QStringLiteral("idle");
    QVariantMap authorizationRequest_;
    QString authorizationError_;
    QString authorizationErrorCode_;
    QString authorizationRedirectUri_;
    bool emailChanged_ = false;
};

} // namespace baander::desktop
