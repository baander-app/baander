#pragma once

#include "core/api_client.h"
#include "core/bridge/qt_http.h"
#include "core/bridge/qt_storage.h"
#include "core/file_key_store.h"
#include "core/key_storage.h"
#include "core/key_store.h"
#include "core/tpm_key_store.h"
#include "desktop/desktop_server_config.h"

#include "baander/client/auth/account_session.h"

#include <QJSValue>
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
    /** Directory for the keys, the session and the logouts that wait for their server. */
    QString dataDirectory;
    /** Optional shared network manager; the controller owns one when null. */
    QNetworkAccessManager *networkManager = nullptr;
    /** Overrides the TPM probe so tests and desktops can force the file key backend. */
    std::function<baander::core::TpmProbeResult()> tpmProbe;
};

/**
 * The client core's AccountSession for QML, over the desktop's settings, private files and key stores.
 * DPoP keys go to the TPM or the system's key store where there is one, and to 0600 files otherwise.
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
    /** A decision is on its way, and another one would not be sent. */
    Q_PROPERTY(bool deviceDeciding READ isDeviceDeciding NOTIFY deviceChanged)
    Q_PROPERTY(QString authorizationState READ authorizationState NOTIFY authorizationChanged)
    Q_PROPERTY(QVariantMap authorizationRequest READ authorizationRequest NOTIFY authorizationChanged)
    Q_PROPERTY(QString authorizationError READ authorizationError NOTIFY authorizationChanged)
    Q_PROPERTY(QString authorizationErrorCode READ authorizationErrorCode NOTIFY authorizationChanged)
    Q_PROPERTY(bool authorizationDeciding READ isAuthorizationDeciding NOTIFY authorizationChanged)
    Q_PROPERTY(QString authorizationRedirectUri READ authorizationRedirectUri NOTIFY authorizationChanged)
    Q_PROPERTY(bool emailChanged READ emailChanged NOTIFY emailChangedChanged)

public:
    explicit DesktopAuthController(QObject *parent = nullptr);
    explicit DesktopAuthController(const DesktopAuthOptions &options, QObject *parent = nullptr);
    ~DesktopAuthController() override;

    baander::core::ApiClient *apiClient() { return &api_; }
    client::AccountSession &session() { return session_; }
    client::Storage &storage() { return storage_; }
    client::Log &log() { return log_; }
    QString dataDirectory() const { return dataDirectory_; }

    bool isAuthenticated() const { return session_.isAuthenticated(); }
    bool isInitialized() const { return initialized_; }
    bool isInitializing() const { return session_.isInitializing(); }
    bool isLoading() const { return session_.isLoading(); }
    QVariantMap user() const { return profile_; }
    QVariantMap profile() const { return profile_; }
    QString publicId() const;
    QString name() const;
    QString email() const;
    QStringList roles() const;
    bool isGuest() const { return session_.account().guest; }
    bool hasPassword() const { return session_.account().hasPassword; }
    bool emailVerified() const { return !session_.account().emailVerifiedAt.empty(); }
    QString emailVerifiedAt() const;
    bool awaitsVerification() const { return session_.account().awaitsVerification; }
    bool totpEnabled() const { return session_.account().totpEnabled; }
    QString pendingEmail() const;
    QString guestExpiresAt() const;
    bool isAdmin() const { return session_.account().isAdmin(); }
    bool isSuperAdmin() const { return session_.account().isSuperAdmin(); }
    bool totpRequired() const { return session_.secondFactorRequired(); }
    QString errorMessage() const;
    QString errorCode() const;
    QString errorReason() const;
    int retryAfterSeconds() const;
    QString notice() const;
    QString serverUrl() const;
    bool hasServerUrl() const { return !serverUrl().isEmpty(); }
    QString keyStorageBackend() const;
    QString keyStorageSummary() const;
    bool isRegistrationOpen() const { return session_.registration().open; }
    bool isRegistrationChecked() const { return session_.registration().checked; }
    QString guestSetupStatus() const;
    QString guestSetupName() const;
    QString guestSetupRefusal() const;
    QString guestSetupExpiresAt() const;
    QString deviceState() const;
    QVariantMap deviceRequest() const;
    QString deviceError() const;
    QString deviceErrorReason() const;
    bool isDeviceDeciding() const { return session_.deviceAuthorization().deciding; }
    bool isAuthorizationDeciding() const { return session_.clientAuthorization().deciding; }
    QString authorizationState() const;
    QVariantMap authorizationRequest() const;
    QString authorizationError() const;
    QString authorizationErrorCode() const;
    QString authorizationRedirectUri() const;
    bool emailChanged() const { return session_.emailChanged(); }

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
    /** Reads the profile again without `loading`, an error or `operationFinished`, and calls `done(ok)`. */
    Q_INVOKABLE void refreshProfileSilently(const QJSValue &done = {});
    Q_INVOKABLE void retry();
    /** Calls `done(live)` with whether the configured server takes requests; needs no signed-in account. */
    Q_INVOKABLE void probeServer(const QJSValue &done);
    Q_INVOKABLE bool setServerUrl(const QString &url);
    Q_INVOKABLE void clearError();
    Q_INVOKABLE void clearNotice();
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
    /** Requests started now still belong to the session that logout() is about to end. */
    void signingOut();

private:
    void connectSession();

    DesktopServerConfig serverConfig_;
    QString dataDirectory_;
    baander::core::FileKeyStore fileKeys_;
    baander::core::TpmKeyStore tpmKeys_;
    std::unique_ptr<baander::core::KeyStore> platformKeys_;
    baander::core::KeyStorage keyStorage_;
    baander::core::QtPrivateStorage storage_;
    baander::core::QtLog log_;
    baander::core::QtHttp http_;
    QNetworkAccessManager logoutNetwork_;
    baander::core::QtHttp logoutHttp_{&logoutNetwork_};
    client::AccountSession session_;
    baander::core::ApiClient api_;
    QVariantMap profile_;
    bool initialized_ = false;
    client::Scope scope_;
};

} // namespace baander::desktop
