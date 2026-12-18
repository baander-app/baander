#pragma once

#include "core/api_client.h"
#include "core/key_storage.h"
#include "core/member_store.h"
#include "core/qr_code.h"

#include <QDateTime>
#include <QObject>
#include <QPointer>
#include <QString>
#include <QTimer>
#include <QUrl>
#include <QVariantList>

#include <memory>

namespace baander::core {

/** The fixed public ID and scopes of Bånder's built-in TV device client. */
inline constexpr QLatin1StringView kTvDeviceClientId("baander_tv_device_001");
inline constexpr QLatin1StringView kTvDeviceScopes("profile library playlist preferences live");

/**
 * The RFC 8628 device authorization flow for the TV box: request a code with the TV
 * client ID, show it and its QR code, poll at the server's interval, renew expired codes
 * and denied requests, fetch the approved account and add or restore its member entry.
 * Network failures enter ServerUnreachable and retry without user action.
 */
class DeviceFlow : public QObject
{
    Q_OBJECT
    Q_PROPERTY(State state READ state NOTIFY stateChanged)
    Q_PROPERTY(QString serverBaseUrl READ serverBaseUrl NOTIFY serverBaseUrlChanged)
    Q_PROPERTY(QString userCode READ userCode NOTIFY codeChanged)
    Q_PROPERTY(QString verificationUri READ verificationUri NOTIFY codeChanged)
    Q_PROPERTY(QString verificationUriComplete READ verificationUriComplete NOTIFY codeChanged)
    Q_PROPERTY(QVariantList qrMatrix READ qrMatrix NOTIFY codeChanged)
    Q_PROPERTY(int intervalSeconds READ intervalSeconds NOTIFY intervalSecondsChanged)
    Q_PROPERTY(QString errorMessage READ errorMessage NOTIFY errorChanged)
    Q_PROPERTY(QString notice READ notice NOTIFY noticeChanged)
    Q_PROPERTY(QString mismatchDisplayName READ mismatchDisplayName NOTIFY mismatchChanged)
    Q_PROPERTY(bool offerAddMember READ offerAddMember NOTIFY mismatchChanged)
    Q_PROPERTY(bool active READ isActive WRITE setActive NOTIFY activeChanged)

public:
    enum class State {
        Idle,
        RequestingCode,
        WaitingForApproval,
        ServerUnreachable,
        SubjectMismatch,
        Failed,
        Completed,
    };
    Q_ENUM(State)

    DeviceFlow(ApiClient *api, KeyStorage &keyStorage, MemberStore &memberStore, QObject *parent = nullptr);
    ~DeviceFlow() override;

    State state() const { return state_; }
    QString stateName() const;
    QString serverBaseUrl() const;
    QString userCode() const { return userCode_; }
    QString verificationUri() const { return verificationUri_; }
    QString verificationUriComplete() const { return verificationUriComplete_; }
    QVariantList qrMatrix() const { return qr_.toVariantList(); }
    int intervalSeconds() const { return intervalSeconds_; }
    QString errorMessage() const { return errorMessage_; }
    QString notice() const { return notice_; }
    QString mismatchDisplayName() const { return mismatchDisplayName_; }
    bool offerAddMember() const { return offerAddMember_; }

    bool isActive() const { return active_; }
    void setActive(bool active);

    bool isTimersScaled() const { return timeScale_ != 1.0; }
    double timeScale() const { return timeScale_; }
    /** Scales poll, code-expiry and retry delays; the app keeps the default of 1.0. */
    void setTimeScale(double scale);
    int retryIntervalSeconds() const { return retryIntervalSeconds_; }
    void setRetryIntervalSeconds(int seconds);

    Q_INVOKABLE void startNewMemberSignIn(const QString &deviceName = {});
    Q_INVOKABLE void startReapproval(const QString &memberId, const QString &deviceName = {});
    Q_INVOKABLE void retryNow();
    Q_INVOKABLE void cancel();

signals:
    void stateChanged();
    void serverBaseUrlChanged();
    void codeChanged();
    void intervalSecondsChanged();
    void errorChanged();
    void noticeChanged();
    void mismatchChanged();
    void activeChanged();
    void memberSignedIn(const QString &memberId);
    void codeDenied();
    void subjectMismatch(const QString &memberId, const QString &subject, const QString &displayName);
    void serverUnreachable(const QString &baseUrl, const QString &message);
    void failed(const QString &message);

private:
    enum class Target {
        NewMember,
        Reapproval,
    };
    enum class RetryAction {
        None,
        Authorize,
        Poll,
        FetchIdentity,
    };

    void beginAuthorization();
    void handleAuthorize(const ApiResponse &response);
    void poll();
    void handlePoll(const ApiResponse &response);
    void fetchIdentity();
    void handleIdentity(const ApiResponse &response);
    void completeSignIn(const QString &subject, const QString &displayName, const QString &avatar);
    void finishWithMember(const QString &memberId);
    void refuseMismatch(const QString &subject, const QString &displayName);

    void enterUnreachable(const ApiResponse &response, RetryAction action);
    void scheduleRetry();
    void dispatchRetry();
    void fail(const QString &message);
    void renewCode();

    void schedulePoll(int seconds);
    void scheduleExpiry();
    void handlePollTimeout();
    void handleExpiryTimeout();
    void handleRetryTimeout();

    void clearCode();
    void clearAttempt(bool removePendingKey);
    void removePendingKey();
    bool requestUnreachable(const ApiResponse &response) const;
    QString oauthMessage(const ApiResponse &response, const QString &fallback) const;
    qint64 nowMs() const;
    int scaledDelayMs(int seconds) const;

    QPointer<ApiClient> api_;
    KeyStorage &keyStorage_;
    MemberStore &memberStore_;

    std::shared_ptr<DpopKey> key_;
    Target target_ = Target::NewMember;
    QString targetMemberId_;
    QString deviceName_;
    QString pendingKeyId_;
    KeyBackend pendingKeyBackend_ = KeyBackend::File;
    bool pendingKeyCreated_ = false;
    bool pendingKeyKept_ = false;

    QString deviceCode_;
    QString userCode_;
    QString verificationUri_;
    QString verificationUriComplete_;
    QrCode qr_;
    int expiresInSeconds_ = 0;
    int intervalSeconds_ = 0;
    qint64 codeExpiresAtMs_ = 0;
    qint64 pollDueAtMs_ = 0;

    State state_ = State::Idle;
    QString errorMessage_;
    QString notice_;
    QString mismatchMemberId_;
    QString mismatchSubject_;
    QString mismatchDisplayName_;
    bool offerAddMember_ = false;

    TokenPair pendingTokens_;
    bool havePendingTokens_ = false;

    RetryAction retryAction_ = RetryAction::None;
    double timeScale_ = 1.0;
    int retryIntervalSeconds_ = 5;
    bool active_ = true;
    quint64 requestGeneration_ = 0;

    QTimer pollTimer_;
    QTimer expiryTimer_;
    QTimer retryTimer_;
};

} // namespace baander::core
