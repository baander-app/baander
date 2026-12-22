#include "core/send_arbitrator.h"

#include <QJsonValue>
#include <QPointer>

#include <algorithm>
#include <cmath>

namespace baander::core {

namespace {

QString describePinFailure(const PinStore::Result &result)
{
    switch (result.status) {
    case PinStore::Status::InvalidPin:
        return QStringLiteral("A PIN is 4 to 12 digits.");
    case PinStore::Status::Wrong:
        if (result.remainingAttempts > 0) {
            return QStringLiteral("That PIN is incorrect. %1 attempts left.").arg(result.remainingAttempts);
        }
        return QStringLiteral("That PIN is incorrect.");
    case PinStore::Status::Locked:
        return QStringLiteral("Locked for %1 seconds.").arg(result.lockedForSeconds);
    case PinStore::Status::NoPin:
        return QStringLiteral("This member has no PIN.");
    case PinStore::Status::Error:
        return result.error.isEmpty() ? QStringLiteral("The PIN could not be checked.") : result.error;
    case PinStore::Status::Ok:
        break;
    }
    return {};
}

} // namespace

SendArbitrator::SendArbitrator(MemberStore &store, ActiveMember &active, MemberLiveSessions *sessions,
                               PinStore &pins, QObject *parent)
    : QObject(parent)
    , store_(store)
    , active_(active)
    , sessions_(sessions)
    , pins_(pins)
{
    promptTimeoutTimer_.setSingleShot(true);
    connect(&promptTimeoutTimer_, &QTimer::timeout, this, [this] { declinePromptInternal(true); });
    promptTickTimer_.setSingleShot(false);
    promptTickTimer_.setInterval(1000);
    connect(&promptTickTimer_, &QTimer::timeout, this, [this] {
        if (!promptOpen_) return;
        if (promptRemainingSeconds_ > 0) --promptRemainingSeconds_;
        emit promptChanged();
        if (promptRemainingSeconds_ <= 0) promptTickTimer_.stop();
    });

    connect(&active_, &ActiveMember::activeMemberChanged, this, [this] {
        if (!sendGrantMemberId_.isEmpty() && active_.memberId() != sendGrantMemberId_) clearSendGrant();
    });
    connect(&store_, &MemberStore::membersChanged, this, [this] {
        if (promptOpen_ && !store_.find(promptSenderId_)) declinePromptInternal(false);
    });

    if (sessions_ != nullptr) {
        for (MemberLiveSession *session : sessions_->sessions()) hookSession(session);
        connect(sessions_, &MemberLiveSessions::sessionStarted, this, [this](const QString &memberId) {
            if (sessions_ != nullptr) hookSession(sessions_->session(memberId));
        });
    }
}

void SendArbitrator::setPromptTimeoutSeconds(int seconds)
{
    const int clamped = std::max(1, seconds);
    if (promptTimeoutSeconds_ == clamped) return;
    promptTimeoutSeconds_ = clamped;
    if (!promptOpen_) promptRemainingSeconds_ = clamped;
    emit promptChanged();
}

QString SendArbitrator::memberName(const QString &memberId) const
{
    const auto member = store_.find(memberId);
    if (!member) return memberId;
    return member->displayName.isEmpty() ? member->id : member->displayName;
}

void SendArbitrator::hookSession(MemberLiveSession *session)
{
    if (session == nullptr || hookedSessions_.contains(session)) return;
    hookedSessions_.insert(session);
    connect(session, &QObject::destroyed, this, [this, session] { hookedSessions_.remove(session); });
    const QString memberId = session->memberId();
    session->setPrepareGate([this, memberId](const PlaybackCommand &command, PrepareAnswer answer) {
        handlePrepare(memberId, command, std::move(answer));
    });
    PlaybackEndpointClient *endpoint = session->endpoint();
    if (endpoint == nullptr) return;
    connect(endpoint, &PlaybackEndpointClient::commandRejected, this,
            [this, memberId](const QString &commandId, const QString &reason) {
        onCommandRejected(memberId, commandId, reason);
    });
    connect(endpoint, &PlaybackEndpointClient::commandAcknowledged, this,
            [this, memberId](const QString &commandId, const QJsonObject &ack) {
        onCommandAcknowledged(memberId, commandId, ack);
    });
}

void SendArbitrator::wake() const
{
    if (wake_) wake_();
}

void SendArbitrator::handlePrepare(const QString &memberId, const PlaybackCommand &command, PrepareAnswer answer)
{
    ++prepareGateCalls_;
    if (!receiving_ || promptOpen_ || acceptedPending_) {
        emit sendBusy(memberId, memberName(memberId));
        answer(QStringLiteral("destination_busy"));
        return;
    }
    const auto member = store_.find(memberId);
    if (!member || member->needsApproval) {
        emit sendFailed(memberId, QStringLiteral("The sender is not signed in on this box."));
        answer(QStringLiteral("unknown"));
        return;
    }

    const QString activeId = active_.memberId();
    const QJsonObject media = command.payload.value(QStringLiteral("media")).toObject();
    const QString mediaKind = media.value(QStringLiteral("kind")).toString();

    if (group_ != nullptr && group_->isWatchingTogether() && group_->memberIds().contains(memberId)) {
        wake();
        const QString previousStarter = group_->starterId();
        if (memberId == previousStarter && activeId == memberId) {
            emit sendStarted(memberId, memberName(memberId), false);
            answer(QString());
            return;
        }
        const QString extraRelease = (!previousStarter.isEmpty() && previousStarter != memberId
                                      && previousStarter != activeId)
                                         ? previousStarter
                                         : QString();
        QPointer<SendArbitrator> self(this);
        switchActiveTo(memberId, extraRelease,
                       [self, memberId, answer](bool ok, const QString &error) {
            if (!self) {
                answer(QStringLiteral("unknown"));
                return;
            }
            if (!ok) {
                emit self->sendFailed(memberId, error);
                answer(QStringLiteral("unknown"));
                return;
            }
            if (self->group_ != nullptr) self->group_->setStarter(memberId);
            emit self->sendStarted(memberId, self->memberName(memberId), false);
            answer(QString());
        });
        return;
    }

    if (activeId == memberId) {
        wake();
        emit sendStarted(memberId, memberName(memberId), false);
        answer(QString());
        return;
    }

    if (activeId.isEmpty()) {
        const bool playerOnly = pins_.hasPin(memberId);
        wake();
        QPointer<SendArbitrator> self(this);
        switchActiveTo(memberId, {}, [self, memberId, playerOnly, answer](bool ok, const QString &error) {
            if (!self) {
                answer(QStringLiteral("unknown"));
                return;
            }
            if (!ok) {
                emit self->sendFailed(memberId, error);
                answer(QStringLiteral("unknown"));
                return;
            }
            if (playerOnly) self->setSendGrant(memberId);
            emit self->sendStarted(memberId, self->memberName(memberId), playerOnly);
            answer(QString());
        });
        return;
    }

    promptOpen_ = true;
    promptSenderId_ = memberId;
    promptSenderName_ = memberName(memberId);
    promptTitle_ = QStringLiteral("Switch to %1?").arg(promptSenderName_);
    const QString what = mediaKind == QStringLiteral("video") ? QStringLiteral("a movie") : QStringLiteral("music");
    promptMessage_ = QStringLiteral("%1 sent %2 to this TV.").arg(promptSenderName_, what);
    promptRemainingSeconds_ = promptTimeoutSeconds_;
    pendingContinue_ = std::move(answer);
    pendingCommandId_ = command.id;
    promptTimeoutTimer_.start(promptTimeoutSeconds_ * 1000);
    promptTickTimer_.start();
    wake();
    emit promptChanged();
    emit promptOpened(memberId);
}

void SendArbitrator::switchActiveTo(const QString &target, const QString &extraRelease, SwitchDone done)
{
    const QString current = active_.memberId();
    if (!extraRelease.isEmpty() && extraRelease != target && extraRelease != current
        && sessions_ != nullptr && sessions_->session(extraRelease) != nullptr) {
        QPointer<SendArbitrator> self(this);
        sessions_->leaveMember(extraRelease, [self, target, done](bool ok, const QString &error) {
            if (!self) {
                if (done) done(false, error);
                return;
            }
            if (!ok) {
                if (done) done(false, error);
                return;
            }
            self->active_.switchTo(target, done);
        });
        return;
    }
    active_.switchTo(target, std::move(done));
}

bool SendArbitrator::acceptPrompt()
{
    if (!promptOpen_) return false;
    promptTimeoutTimer_.stop();
    promptTickTimer_.stop();
    const QString senderId = promptSenderId_;
    const QString senderName = promptSenderName_;
    const QString commandId = pendingCommandId_;
    PrepareAnswer continuePrepare = std::move(pendingContinue_);
    pendingContinue_ = {};
    pendingCommandId_.clear();
    const PreviousPlayback previous = capturePrevious(active_.memberId());
    QString extraRelease;
    if (group_ != nullptr && group_->isWatchingTogether()) {
        extraRelease = group_->starterId();
        group_->endWatchingTogether();
    }
    clearPromptState();
    emit promptChanged();
    emit promptAccepted(senderId, senderName);

    QPointer<SendArbitrator> self(this);
    switchActiveTo(senderId, extraRelease,
                   [self, senderId, senderName, commandId, previous,
                    continuePrepare](bool ok, const QString &error) mutable {
        if (!self) {
            if (continuePrepare) continuePrepare(QStringLiteral("unknown"));
            return;
        }
        if (!ok) {
            emit self->sendFailed(senderId, error);
            if (continuePrepare) continuePrepare(QStringLiteral("unknown"));
            return;
        }
        self->setSendGrant(senderId);
        self->acceptedPending_ = true;
        self->acceptedSenderId_ = senderId;
        self->acceptedSenderName_ = senderName;
        self->acceptedCommandId_ = commandId;
        self->acceptedPrevious_ = previous;
        emit self->sendStarted(senderId, senderName, true);
        if (continuePrepare) continuePrepare(QString());
    });
    return true;
}

bool SendArbitrator::declinePrompt()
{
    return declinePromptInternal(false);
}

bool SendArbitrator::declinePromptInternal(bool timedOut)
{
    if (!promptOpen_) return false;
    promptTimeoutTimer_.stop();
    promptTickTimer_.stop();
    const QString senderId = promptSenderId_;
    const QString senderName = promptSenderName_;
    PrepareAnswer continuePrepare = std::move(pendingContinue_);
    pendingContinue_ = {};
    pendingCommandId_.clear();
    clearPromptState();
    emit promptChanged();
    emit promptDeclined(senderId, senderName, timedOut);
    if (continuePrepare) continuePrepare(QStringLiteral("declined_at_destination"));
    return true;
}

void SendArbitrator::clearPromptState()
{
    promptOpen_ = false;
    promptSenderId_.clear();
    promptSenderName_.clear();
    promptTitle_.clear();
    promptMessage_.clear();
    promptRemainingSeconds_ = promptTimeoutSeconds_;
}

void SendArbitrator::onCommandRejected(const QString &memberId, const QString &commandId, const QString &reason)
{
    if (!acceptedPending_ || commandId != acceptedCommandId_ || memberId != acceptedSenderId_) return;
    const PreviousPlayback previous = acceptedPrevious_;
    const QString senderId = acceptedSenderId_;
    const QString senderName = acceptedSenderName_;
    acceptedPending_ = false;
    acceptedCommandId_.clear();
    showFailure(senderId, senderName, reason, previous);
}

void SendArbitrator::onCommandAcknowledged(const QString &memberId, const QString &commandId, const QJsonObject &ack)
{
    if (!acceptedPending_ || commandId != acceptedCommandId_ || memberId != acceptedSenderId_) return;
    const QString outcome = ack.value(QStringLiteral("outcome")).toString();
    if (outcome == QStringLiteral("rejected")) {
        const PreviousPlayback previous = acceptedPrevious_;
        const QString senderId = acceptedSenderId_;
        const QString senderName = acceptedSenderName_;
        acceptedPending_ = false;
        acceptedCommandId_.clear();
        showFailure(senderId, senderName, ack.value(QStringLiteral("rejectionReason")).toString(), previous);
        return;
    }
    acceptedPending_ = false;
    acceptedCommandId_.clear();
    emit sendCompleted(acceptedSenderId_, commandId);
}

SendArbitrator::PreviousPlayback SendArbitrator::capturePrevious(const QString &memberId) const
{
    PreviousPlayback previous;
    previous.memberId = memberId;
    previous.displayName = memberName(memberId);
    if (memberId.isEmpty() || sessions_ == nullptr) return previous;
    MemberLiveSession *session = sessions_->session(memberId);
    if (session == nullptr || session->endpoint() == nullptr) return previous;
    const QJsonObject snapshot = session->endpoint()->snapshot();
    const QJsonValue media = snapshot.value(QStringLiteral("media"));
    if (media.isObject()) previous.media = media.toObject().toVariantMap();
    previous.position = snapshot.value(QStringLiteral("position")).toDouble(0);
    if (PlaybackAdapter *adapter = session->endpoint()->adapter()) {
        const PlaybackObservation observation = adapter->observe();
        if ((observation.observedState == QStringLiteral("playing")
             || observation.observedState == QStringLiteral("paused"))
            && std::isfinite(observation.position) && observation.position >= 0) {
            previous.position = observation.position;
        }
    }
    if (!std::isfinite(previous.position) || previous.position < 0) previous.position = 0;
    return previous;
}

void SendArbitrator::showFailure(const QString &senderId, const QString &senderName, const QString &reason,
                                 const PreviousPlayback &previous)
{
    failureOpen_ = true;
    failureSenderId_ = senderId;
    failureSenderName_ = senderName;
    failureReason_ = normalizedRejectionReason(reason);
    failureMessage_ = QStringLiteral("%1's send could not be played (%2).").arg(senderName, failureReason_);
    previousMemberId_ = previous.memberId;
    previousMemberName_ = previous.displayName;
    previousMedia_ = previous.media;
    previousPosition_ = previous.position;
    emit failureChanged();
    emit sendFailed(senderId, failureReason_);
}

void SendArbitrator::clearFailure()
{
    if (!failureOpen_) return;
    failureOpen_ = false;
    failureSenderId_.clear();
    failureSenderName_.clear();
    failureReason_.clear();
    failureMessage_.clear();
    previousMemberId_.clear();
    previousMemberName_.clear();
    previousMedia_.clear();
    previousPosition_ = 0;
    emit failureChanged();
}

bool SendArbitrator::dismissFailure()
{
    if (!failureOpen_) return false;
    clearFailure();
    return true;
}

QString SendArbitrator::resumeText() const
{
    if (previousMemberName_.isEmpty()) return QStringLiteral("Resume previous playback");
    const QString kind = previousMedia_.value(QStringLiteral("kind")).toString();
    const QString what = kind == QStringLiteral("video") ? QStringLiteral("movie") : QStringLiteral("music");
    return QStringLiteral("Resume %1's %2").arg(previousMemberName_, what);
}

bool SendArbitrator::resumePrevious()
{
    if (!failureOpen_) return false;
    const QString memberId = previousMemberId_;
    const QString memberNameText = previousMemberName_;
    const QVariantMap media = previousMedia_;
    const double position = previousPosition_;
    clearFailure();
    if (memberId.isEmpty()) return false;
    QPointer<SendArbitrator> self(this);
    switchActiveTo(memberId, {}, [self, memberId, memberNameText, media, position](bool ok, const QString &error) {
        if (!self) return;
        if (!ok) {
            emit self->sendFailed(memberId, error);
            return;
        }
        emit self->resumeRequested(memberId, memberNameText, media, position);
    });
    return true;
}

bool SendArbitrator::railPinRequired() const
{
    if (sendGrantMemberId_.isEmpty() || active_.memberId() != sendGrantMemberId_) return false;
    return pins_.hasPin(sendGrantMemberId_);
}

QString SendArbitrator::railPinMemberId() const
{
    return railPinRequired() ? active_.memberId() : QString();
}

void SendArbitrator::setSendGrant(const QString &memberId)
{
    if (memberId.isEmpty()) return;
    sendGrantMemberId_ = memberId;
    railPinMemberName_ = memberName(memberId);
    railPinErrorMessage_.clear();
    railPinLockedForSeconds_ = 0;
    emit railPinChanged();
}

void SendArbitrator::clearSendGrant()
{
    if (sendGrantMemberId_.isEmpty() && railPinErrorMessage_.isEmpty()
        && railPinLockedForSeconds_ == 0) {
        return;
    }
    sendGrantMemberId_.clear();
    railPinMemberName_.clear();
    railPinErrorMessage_.clear();
    railPinLockedForSeconds_ = 0;
    emit railPinChanged();
}

bool SendArbitrator::leavePlayer()
{
    const QString activeId = active_.memberId();
    if (activeId.isEmpty() || sendGrantMemberId_ != activeId || !pins_.hasPin(activeId)) {
        clearSendGrant();
        return false;
    }
    railPinMemberName_ = memberName(activeId);
    railPinErrorMessage_.clear();
    railPinLockedForSeconds_ = 0;
    emit railPinChanged();
    emit railPinPromptRequested(activeId, railPinMemberName_);
    return true;
}

bool SendArbitrator::verifyRailPin(const QString &memberId, const QString &pin)
{
    if (memberId.isEmpty() || memberId != active_.memberId() || sendGrantMemberId_ != memberId) {
        railPinErrorMessage_ = QStringLiteral("This member is not waiting for a PIN.");
        railPinLockedForSeconds_ = 0;
        emit railPinChanged();
        return false;
    }
    const PinStore::Result result = pins_.verifyPin(memberId, pin);
    if (result.ok()) {
        clearSendGrant();
        emit railPinCleared(memberId);
        return true;
    }
    railPinErrorMessage_ = describePinFailure(result);
    railPinLockedForSeconds_ = result.lockedForSeconds;
    emit railPinChanged();
    return false;
}

void SendArbitrator::noteMemberPicked(const QString &memberId)
{
    if (!sendGrantMemberId_.isEmpty()
        && (memberId == sendGrantMemberId_ || memberId == active_.memberId())) {
        clearSendGrant();
    }
}

} // namespace baander::core
