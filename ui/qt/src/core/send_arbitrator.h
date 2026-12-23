#pragma once

#include "core/active_member.h"
#include "core/bridge/convert.h"
#include "core/member_live_sessions.h"
#include "core/member_store.h"
#include "core/pin_store.h"
#include "core/watch_together.h"

#include "baander/client/base/scope.h"
#include "baander/client/members/send_arbitrator.h"

#include <QObject>
#include <QString>

namespace baander::core {

/** What the TV's prompt and the notice of a failed send show of the client core's SendArbitrator. */
class SendArbitrator : public QObject
{
    Q_OBJECT
    Q_PROPERTY(bool promptOpen READ promptOpen NOTIFY promptChanged)
    Q_PROPERTY(QString promptSenderId READ promptSenderId NOTIFY promptChanged)
    Q_PROPERTY(QString promptSenderName READ promptSenderName NOTIFY promptChanged)
    Q_PROPERTY(QString promptTitle READ promptTitle NOTIFY promptChanged)
    Q_PROPERTY(QString promptMessage READ promptMessage NOTIFY promptChanged)
    Q_PROPERTY(int promptRemainingSeconds READ promptRemainingSeconds NOTIFY promptChanged)
    Q_PROPERTY(int promptTimeoutSeconds READ promptTimeoutSeconds CONSTANT)
    Q_PROPERTY(bool failureOpen READ failureOpen NOTIFY failureChanged)
    Q_PROPERTY(QString failureSenderName READ failureSenderName NOTIFY failureChanged)
    Q_PROPERTY(QString failureMessage READ failureMessage NOTIFY failureChanged)
    Q_PROPERTY(QString previousMemberName READ previousMemberName NOTIFY failureChanged)
    Q_PROPERTY(double previousPosition READ previousPosition NOTIFY failureChanged)
    Q_PROPERTY(QString resumeText READ resumeText NOTIFY failureChanged)

public:
    SendArbitrator(MemberStore &store, ActiveMember &active, MemberLiveSessions &sessions, PinStore &pins, WatchTogether &group,
                   QObject *parent = nullptr);

    client::SendArbitrator &core() { return arbitrator_; }
    const client::SendArbitrator &core() const { return arbitrator_; }

    bool promptOpen() const { return arbitrator_.question().has_value(); }
    QString promptSenderId() const { return toQt(question().member); }
    QString promptSenderName() const { return toQt(question().name); }
    QString promptTitle() const { return toQt(question().title); }
    QString promptMessage() const { return toQt(question().message); }
    int promptRemainingSeconds() const { return static_cast<int>(question().left.count()); }
    int promptTimeoutSeconds() const { return static_cast<int>(client::SendArbitrator::kAnswerTime.count()); }

    bool failureOpen() const { return arbitrator_.failure().has_value(); }
    QString failureSenderName() const { return toQt(failure().name); }
    QString failureMessage() const { return toQt(failure().message); }
    QString previousMemberName() const { return toQt(interrupted().name); }
    double previousPosition() const { return interrupted().playing.position; }
    /** Empty when nothing played before. */
    QString resumeText() const { return toQt(interrupted().resumeText); }

    Q_INVOKABLE bool acceptPrompt() { return arbitrator_.accept(); }
    Q_INVOKABLE bool declinePrompt() { return arbitrator_.decline(); }
    Q_INVOKABLE void dismissFailure() { arbitrator_.dismissFailure(); }
    Q_INVOKABLE bool resumePrevious() { return arbitrator_.resume(); }
    Q_INVOKABLE void noteMemberPicked(const QString &memberId) { arbitrator_.memberPicked(toCore(memberId)); }

signals:
    void promptChanged();
    void failureChanged();

private:
    client::SendQuestion question() const { return arbitrator_.question().value_or(client::SendQuestion{.left = client::SendArbitrator::kAnswerTime}); }
    client::SendFailure failure() const { return arbitrator_.failure().value_or(client::SendFailure()); }
    client::InterruptedPlayback interrupted() const { return failure().interrupted.value_or(client::InterruptedPlayback()); }

    client::SendArbitrator arbitrator_;
    client::Scope scope_;
};

} // namespace baander::core
