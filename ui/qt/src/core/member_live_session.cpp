#include "core/member_live_session.h"

#include "core/box_config.h"
#include "core/device_flow.h"

#include <QJsonArray>
#include <QJsonValue>
#include <QPointer>
#include <QUuid>

#include <algorithm>

namespace baander::core {

namespace {

QString uuidString()
{
    return QUuid::createUuid().toString(QUuid::WithoutBraces);
}

} // namespace

MemberLiveSession::MemberLiveSession(MemberStore &store, KeyStorage &keys, const QString &memberId,
                                     QUrl serverBaseUrl, const QString &deviceId,
                                     const QString &deviceName, QNetworkAccessManager *manager,
                                     QObject *parent)
    : QObject(parent)
    , store_(store)
    , keys_(keys)
    , memberId_(memberId)
    , endpointId_(uuidString())
    , deviceId_(deviceId.isEmpty() ? uuidString() : deviceId)
    , deviceName_(deviceName.isEmpty() ? defaultDeviceName() : deviceName)
{
    memberApi_ = new MemberApi(store_, keys_, serverBaseUrl, memberId_, manager, this);
    api_ = memberApi_->client();
    if (api_ == nullptr) {
        error_ = memberApi_->error();
        return;
    }

    socket_ = new LiveSocket(api_, this);
    endpoint_ = new PlaybackEndpointClient(this);
    endpoint_->configure(deviceId_, endpointId_, deviceName_,
                         QStringList{QStringLiteral("song"), QStringLiteral("video"),
                                     QStringLiteral("volume"), QStringLiteral("subtitle-rendering")},
                         processPageIdentity());
    endpoint_->attach(api_, socket_);

    reports_ = new OfflineReportQueue(this);
    reports_->setApiClient(api_);
    reports_->setReadyPredicate([this] {
        return !shuttingDown_ && leavePhase_ == LeavePhase::None && isRegistered();
    });

    leaveTimer_.setSingleShot(true);
    connect(&leaveTimer_, &QTimer::timeout, this, [this] {
        if (leavePhase_ == LeavePhase::WaitingStop) finishStopAndClose();
    });

    connect(socket_, &LiveSocket::errorOccurred, this, &MemberLiveSession::errorOccurred);

    connect(endpoint_, &PlaybackEndpointClient::registered, this, &MemberLiveSession::onEndpointRegistered);
    connect(endpoint_, &PlaybackEndpointClient::errorOccurred, this, &MemberLiveSession::errorOccurred);
    connect(endpoint_, &PlaybackEndpointClient::socketClosed, this, [this] {
        if (!shuttingDown_) emit disconnected();
    });
    connect(endpoint_, &PlaybackEndpointClient::snapshotChanged, this, &MemberLiveSession::onSnapshotChanged);

    connect(api_, &ApiClient::refreshRejected, this,
            [this](const QString &oauthError, const QString &) {
        if (oauthError != QStringLiteral("invalid_grant")) return;
        QString ignored;
        store_.setNeedsApproval(memberId_, true, &ignored);
        socket_->stop();
        emit errorOccurred(QStringLiteral("The member's sign-in ended; approve the box again."));
    });
}

MemberLiveSession::~MemberLiveSession() = default;

bool MemberLiveSession::isConnected() const
{
    return socket_ != nullptr && socket_->isConnected();
}

bool MemberLiveSession::isRegistered() const
{
    return endpoint_ != nullptr && endpoint_->isRegistered();
}

void MemberLiveSession::setAdapter(PlaybackAdapter *adapter)
{
    if (endpoint_ != nullptr) endpoint_->setAdapter(adapter);
}

void MemberLiveSession::setPrepareDecision(std::function<QString(const PlaybackCommand &)> decision)
{
    if (endpoint_ != nullptr) endpoint_->setPrepareDecision(std::move(decision));
}

void MemberLiveSession::setPrepareGate(PlaybackEndpointClient::PrepareGate gate)
{
    if (endpoint_ != nullptr) endpoint_->setPrepareGate(std::move(gate));
}

void MemberLiveSession::setCapabilities(const QStringList &capabilities)
{
    if (endpoint_ == nullptr) return;
    endpoint_->configure(deviceId_, endpointId_, deviceName_, capabilities, processPageIdentity());
}

void MemberLiveSession::setObserveIntervalMs(int milliseconds)
{
    if (endpoint_ != nullptr) endpoint_->setObserveIntervalMs(milliseconds);
}

void MemberLiveSession::setReconnectPolicy(int initialDelayMs, int maxDelayMs)
{
    if (socket_ != nullptr) socket_->setReconnectPolicy(initialDelayMs, maxDelayMs);
}

void MemberLiveSession::setWebSocketUrl(const QUrl &url)
{
    if (socket_ != nullptr) socket_->setWebSocketUrl(url);
}

void MemberLiveSession::start()
{
    if (!error_.isEmpty()) {
        emit errorOccurred(error_);
        return;
    }
    if (socket_ != nullptr) socket_->start();
}

void MemberLiveSession::stop()
{
    if (leaveTimer_.isActive()) leaveTimer_.stop();
    if (socket_ != nullptr) socket_->stop();
    if (endpoint_ != nullptr) endpoint_->handleSocketClosed();
}

void MemberLiveSession::queueReport(const QString &path, const QJsonObject &body)
{
    if (reports_ != nullptr) reports_->enqueue(path, body);
}

void MemberLiveSession::onEndpointRegistered(const QJsonObject &snapshot)
{
    if (leavePhase_ == LeavePhase::WaitingFresh) {
        leavePhase_ = LeavePhase::None;
        const DoneCallback callback = std::move(leaveCallback_);
        leaveCallback_ = {};
        emit memberLeft();
        if (callback) callback(true, QString());
        return;
    }
    if (reports_ != nullptr) reports_->flush();
    emit registered();
}

void MemberLiveSession::onSnapshotChanged(const QJsonObject &snapshot)
{
    if (leavePhase_ != LeavePhase::WaitingStop) return;
    const int revision = snapshot.value(QStringLiteral("revision")).toInt(-1);
    const QJsonValue resultValue = snapshot.value(QStringLiteral("requestResult"));
    if (resultValue.isObject()) {
        const QJsonObject result = resultValue.toObject();
        if (result.value(QStringLiteral("requestId")).toString() == leaveRequestId_) {
            const QJsonValue outcome = result.value(QStringLiteral("outcome"));
            if (outcome.isString() && !outcome.toString().isEmpty()) {
                leaveTimer_.stop();
                finishStopAndClose();
                return;
            }
        }
    }
    const QJsonArray commands = snapshot.value(QStringLiteral("commands")).toArray();
    for (const QJsonValue &value : commands) {
        if (!value.isObject()) continue;
        const QJsonObject command = value.toObject();
        if (command.value(QStringLiteral("type")).toString() == QStringLiteral("stop")
            && command.value(QStringLiteral("incarnationId")).toString()
                   == endpoint_->endpoint().incarnationId) {
            leaveStopRevision_ = std::max(leaveStopRevision_, command.value(QStringLiteral("revision")).toInt());
        }
    }
    if (leaveStopRevision_ >= 0 && revision > leaveStopRevision_) {
        leaveTimer_.stop();
        finishStopAndClose();
    }
}

void MemberLiveSession::leaveMember(DoneCallback callback)
{
    if (leavePhase_ != LeavePhase::None) {
        if (callback) callback(false, QStringLiteral("The member is already being released."));
        return;
    }
    if (shuttingDown_) {
        if (callback) callback(false, QStringLiteral("The box is shutting down."));
        return;
    }
    leaveCallback_ = std::move(callback);
    leaveStopRevision_ = -1;
    leaveRequestId_.clear();
    if (isRegistered() && endpoint_ != nullptr && endpoint_->endpoint().isValid()) {
        const QString requestId = endpoint_->sendControlStop();
        if (!requestId.isEmpty()) {
            leaveRequestId_ = requestId;
            leavePhase_ = LeavePhase::WaitingStop;
            // The answer to the control carries the stop command; if it comes with a terminal
            // requestResult, the member was not the runner and there is no stop to acknowledge.
            leaveTimer_.start(5000);
            return;
        }
    }
    finishStopAndClose();
}

void MemberLiveSession::finishStopAndClose()
{
    if (leavePhase_ == LeavePhase::WaitingFresh) return;
    leavePhase_ = LeavePhase::None;
    stopLocalPlayback([this](const PlaybackObservation &) {
        if (shuttingDown_) {
            sendCloseReport([this] {
                const DoneCallback callback = std::move(leaveCallback_);
                leaveCallback_ = {};
                if (socket_ != nullptr) {
                    socket_->stop();
                    endpoint_->handleSocketClosed();
                }
                emit shutdownFinished();
                if (callback) callback(true, QString());
            });
            return;
        }
        sendCloseReport([this] {
            registerFreshIncarnation();
        });
    });
}

void MemberLiveSession::registerFreshIncarnation()
{
    if (leaveCallback_ == nullptr) return;
    if (!isConnected()) {
        leavePhase_ = LeavePhase::WaitingFresh;
        return;
    }
    leavePhase_ = LeavePhase::WaitingFresh;
    endpoint_->sendRegistration();
    if (!endpoint_->registrationPending()) {
        leavePhase_ = LeavePhase::None;
        const DoneCallback callback = std::move(leaveCallback_);
        leaveCallback_ = {};
        if (callback) callback(false, QStringLiteral("The fresh endpoint registration could not be sent."));
    }
}

void MemberLiveSession::sendCloseReport(std::function<void()> done)
{
    if (endpoint_ == nullptr) {
        done();
        return;
    }
    std::optional<double> position;
    if (hasObservation_ && !endpoint_->snapshot().value(QStringLiteral("media")).isNull()) {
        position = lastObservation_.position;
    }
    QPointer<MemberLiveSession> self(this);
    endpoint_->close(position, [self, done](bool) {
        if (self) done();
    });
}

void MemberLiveSession::stopLocalPlayback(std::function<void(const PlaybackObservation &)> done)
{
    PlaybackAdapter *adapter = endpoint_ != nullptr ? endpoint_->adapter() : nullptr;
    if (adapter == nullptr) {
        lastObservation_ = currentObservation();
        hasObservation_ = true;
        done(lastObservation_);
        return;
    }
    QPointer<MemberLiveSession> self(this);
    adapter->stop([self, done](const PlaybackAdapterResult &result) {
        if (!self) {
            done(result.observation);
            return;
        }
        self->lastObservation_ = result.observation;
        self->hasObservation_ = true;
        done(result.observation);
    });
}

PlaybackObservation MemberLiveSession::currentObservation() const
{
    if (endpoint_ != nullptr && endpoint_->adapter() != nullptr) return endpoint_->adapter()->observe();
    PlaybackObservation observation;
    if (endpoint_ != nullptr) {
        observation.position = endpoint_->snapshot().value(QStringLiteral("position")).toDouble(0.0);
    }
    return observation;
}

void MemberLiveSession::shutdown(DoneCallback callback)
{
    if (shuttingDown_) {
        if (callback) callback(true, QString());
        return;
    }
    shuttingDown_ = true;
    if (endpoint_ != nullptr) endpoint_->stopRegistering();
    if (leaveTimer_.isActive()) leaveTimer_.stop();
    leavePhase_ = LeavePhase::None;
    stopLocalPlayback([this, callback](const PlaybackObservation &) {
        sendCloseReport([this, callback] {
            if (socket_ != nullptr) {
                socket_->stop();
                endpoint_->handleSocketClosed();
            }
            emit shutdownFinished();
            if (callback) callback(true, QString());
        });
    });
}

} // namespace baander::core
