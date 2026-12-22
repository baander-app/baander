#pragma once

#include "core/active_member.h"
#include "core/member_live_sessions.h"
#include "core/member_store.h"
#include "core/playback_endpoint_client.h"
#include "core/pin_store.h"

#include <QJsonObject>
#include <QObject>
#include <QPointer>
#include <QSet>
#include <QString>
#include <QStringList>
#include <QTimer>
#include <QVariantMap>

#include <functional>

namespace baander::core {

/**
 * Seam for the watching-together group state. The group feature owns the membership and starter;
 * send arbitration only needs to ask whether a sender is in the group, change the starter on a
 * group send, and end the group when another member's send is accepted at the TV.
 */
class WatchTogetherState
{
public:
    virtual ~WatchTogetherState() = default;
    virtual bool isWatchingTogether() const = 0;
    virtual QStringList memberIds() const = 0;
    virtual QString starterId() const = 0;
    virtual void setStarter(const QString &memberId) = 0;
    virtual void endWatchingTogether() = 0;
};

/**
 * The TV's playback send arbitration. Every member's TV endpoint passes its transfer prepares
 * through this gate: a send from the active member, a group member or onto the idle picker
 * plays at once, while another member's send asks at the TV for up to 30 seconds. Accepting
 * releases the previous member through ActiveMember's member switch, and a second send during
 * an open prompt is refused as busy. The gate stays unanswered until the prompt is accepted,
 * declined or times out, so the server's prepare, and with it the sender's transfer result,
 * receives the TV's answer.
 */
class SendArbitrator : public QObject
{
    Q_OBJECT
    Q_PROPERTY(bool promptOpen READ promptOpen NOTIFY promptChanged)
    Q_PROPERTY(QString promptSenderId READ promptSenderId NOTIFY promptChanged)
    Q_PROPERTY(QString promptSenderName READ promptSenderName NOTIFY promptChanged)
    Q_PROPERTY(QString promptTitle READ promptTitle NOTIFY promptChanged)
    Q_PROPERTY(QString promptMessage READ promptMessage NOTIFY promptChanged)
    Q_PROPERTY(int promptRemainingSeconds READ promptRemainingSeconds NOTIFY promptChanged)
    Q_PROPERTY(int promptTimeoutSeconds READ promptTimeoutSeconds WRITE setPromptTimeoutSeconds NOTIFY promptChanged)
    Q_PROPERTY(bool failureOpen READ failureOpen NOTIFY failureChanged)
    Q_PROPERTY(QString failureSenderName READ failureSenderName NOTIFY failureChanged)
    Q_PROPERTY(QString failureReason READ failureReason NOTIFY failureChanged)
    Q_PROPERTY(QString failureMessage READ failureMessage NOTIFY failureChanged)
    Q_PROPERTY(QString previousMemberId READ previousMemberId NOTIFY failureChanged)
    Q_PROPERTY(QString previousMemberName READ previousMemberName NOTIFY failureChanged)
    Q_PROPERTY(QVariantMap previousMedia READ previousMedia NOTIFY failureChanged)
    Q_PROPERTY(double previousPosition READ previousPosition NOTIFY failureChanged)
    Q_PROPERTY(QString resumeText READ resumeText NOTIFY failureChanged)
    Q_PROPERTY(bool railPinRequired READ railPinRequired NOTIFY railPinChanged)
    Q_PROPERTY(QString railPinMemberId READ railPinMemberId NOTIFY railPinChanged)
    Q_PROPERTY(QString railPinMemberName READ railPinMemberName NOTIFY railPinChanged)
    Q_PROPERTY(QString railPinErrorMessage READ railPinErrorMessage NOTIFY railPinChanged)
    Q_PROPERTY(int railPinLockedForSeconds READ railPinLockedForSeconds NOTIFY railPinChanged)

public:
    SendArbitrator(MemberStore &store, ActiveMember &active, MemberLiveSessions *sessions,
                   PinStore &pins, QObject *parent = nullptr);

    /** While not receiving, every send is refused as busy, without a prompt or a member switch. */
    void setReceiving(bool receiving) { receiving_ = receiving; }

    void setGroupState(WatchTogetherState *group) { group_ = group; }
    WatchTogetherState *groupState() const { return group_; }

    /**
     * CEC wake seam: called when a send shows the prompt or plays at once. The input layer
     * installs its <Image View On> and <Active Source> sender here.
     */
    void setWakeFunction(std::function<void()> wake) { wake_ = std::move(wake); }

    int promptTimeoutSeconds() const { return promptTimeoutSeconds_; }
    void setPromptTimeoutSeconds(int seconds);

    bool promptOpen() const { return promptOpen_; }
    QString promptSenderId() const { return promptSenderId_; }
    QString promptSenderName() const { return promptSenderName_; }
    QString promptTitle() const { return promptTitle_; }
    QString promptMessage() const { return promptMessage_; }
    int promptRemainingSeconds() const { return promptRemainingSeconds_; }

    bool failureOpen() const { return failureOpen_; }
    QString failureSenderName() const { return failureSenderName_; }
    QString failureReason() const { return failureReason_; }
    QString failureMessage() const { return failureMessage_; }
    QString previousMemberId() const { return previousMemberId_; }
    QString previousMemberName() const { return previousMemberName_; }
    QVariantMap previousMedia() const { return previousMedia_; }
    double previousPosition() const { return previousPosition_; }
    QString resumeText() const;

    bool railPinRequired() const;
    QString railPinMemberId() const;
    QString railPinMemberName() const { return railPinMemberName_; }
    QString railPinErrorMessage() const { return railPinErrorMessage_; }
    int railPinLockedForSeconds() const { return railPinLockedForSeconds_; }

    Q_INVOKABLE bool acceptPrompt();
    Q_INVOKABLE bool declinePrompt();
    Q_INVOKABLE bool dismissFailure();
    Q_INVOKABLE bool resumePrevious();

    /**
     * Called when the player leaves its screen for the rail. Returns true and emits
     * railPinRequired when the active member's PIN was bypassed by a send and must now be asked.
     */
    Q_INVOKABLE bool leavePlayer();
    Q_INVOKABLE bool verifyRailPin(const QString &memberId, const QString &pin);
    /** The picker already verified this member's PIN (or the member has none). */
    Q_INVOKABLE void noteMemberPicked(const QString &memberId);

    bool acceptedPreparePending() const { return acceptedPending_; }
    int prepareGateCalls() const { return prepareGateCalls_; }

signals:
    void promptChanged();
    void promptOpened(const QString &senderId);
    void promptAccepted(const QString &senderId, const QString &senderName);
    void promptDeclined(const QString &senderId, const QString &senderName, bool timedOut);
    void sendStarted(const QString &memberId, const QString &memberName, bool playerOnly);
    void sendBusy(const QString &memberId, const QString &memberName);
    void sendFailed(const QString &memberId, const QString &reason);
    void sendCompleted(const QString &memberId, const QString &commandId);
    void failureChanged();
    void resumeRequested(const QString &memberId, const QString &memberName,
                         const QVariantMap &media, double position);
    void railPinChanged();
    void railPinPromptRequested(const QString &memberId, const QString &displayName);
    void railPinCleared(const QString &memberId);

private:
    struct PreviousPlayback
    {
        QString memberId;
        QString displayName;
        QVariantMap media;
        double position = 0;
    };

    using PrepareAnswer = std::function<void(const QString &reason)>;
    using SwitchDone = ActiveMember::DoneCallback;

    void hookSession(MemberLiveSession *session);
    void handlePrepare(const QString &memberId, const PlaybackCommand &command, PrepareAnswer answer);
    void onCommandRejected(const QString &memberId, const QString &commandId, const QString &reason);
    void onCommandAcknowledged(const QString &memberId, const QString &commandId, const QJsonObject &ack);
    void switchActiveTo(const QString &target, const QString &extraRelease, SwitchDone done);
    PreviousPlayback capturePrevious(const QString &memberId) const;
    void showFailure(const QString &senderId, const QString &senderName, const QString &reason,
                     const PreviousPlayback &previous);
    void clearFailure();
    bool declinePromptInternal(bool timedOut);
    void clearPromptState();
    void setSendGrant(const QString &memberId);
    void clearSendGrant();
    void wake() const;
    QString memberName(const QString &memberId) const;

    MemberStore &store_;
    ActiveMember &active_;
    MemberLiveSessions *sessions_ = nullptr;
    PinStore &pins_;
    WatchTogetherState *group_ = nullptr;
    std::function<void()> wake_;

    QSet<const MemberLiveSession *> hookedSessions_;

    bool promptOpen_ = false;
    QString promptSenderId_;
    QString promptSenderName_;
    QString promptTitle_;
    QString promptMessage_;
    int promptTimeoutSeconds_ = 30;
    int promptRemainingSeconds_ = 30;
    QTimer promptTimeoutTimer_;
    QTimer promptTickTimer_;
    PrepareAnswer pendingContinue_;
    QString pendingCommandId_;

    bool acceptedPending_ = false;
    QString acceptedSenderId_;
    QString acceptedSenderName_;
    QString acceptedCommandId_;
    PreviousPlayback acceptedPrevious_;

    bool failureOpen_ = false;
    QString failureSenderId_;
    QString failureSenderName_;
    QString failureReason_;
    QString failureMessage_;
    QString previousMemberId_;
    QString previousMemberName_;
    QVariantMap previousMedia_;
    double previousPosition_ = 0;

    QString sendGrantMemberId_;
    QString railPinMemberName_;
    QString railPinErrorMessage_;
    int railPinLockedForSeconds_ = 0;
    int prepareGateCalls_ = 0;
    bool receiving_ = true;
};

} // namespace baander::core
