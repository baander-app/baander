#include "core/playback_endpoint_client.h"

#include "core/api_client.h"
#include "core/live_socket.h"

#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonValue>
#include <QUuid>

#include <algorithm>

namespace baander::core {

namespace {

QString uuidString()
{
    return QUuid::createUuid().toString(QUuid::WithoutBraces);
}

QString outcomeFor(const QString &type)
{
    if (type == QStringLiteral("prepare")) return QStringLiteral("prepared");
    if (type == QStringLiteral("quiesce")) return QStringLiteral("quiesced");
    if (type == QStringLiteral("start")) return QStringLiteral("started");
    if (type == QStringLiteral("stop")) return QStringLiteral("stopped");
    if (type == QStringLiteral("play")) return QStringLiteral("playing");
    if (type == QStringLiteral("pause")) return QStringLiteral("paused");
    return QStringLiteral("applied");
}

// The answer to a registration that never arrives is asked for again; the server treats a repeated
// registration of the same page as the same endpoint's successor.
constexpr int kRegistrationAnswerMs = 15000;
constexpr int kRegistrationRetryMs = 1000;

} // namespace

QString processPageIdentity()
{
    static const QString identity = uuidString();
    return identity;
}

QJsonObject PlaybackEndpointInfo::toJson() const
{
    return QJsonObject{
        {QStringLiteral("destinationId"), destinationId},
        {QStringLiteral("incarnationId"), incarnationId},
        {QStringLiteral("epoch"), epoch},
        {QStringLiteral("capability"), capability},
    };
}

PlaybackEndpointClient::PlaybackEndpointClient(QObject *parent)
    : QObject(parent)
{
    observeTimer_.setSingleShot(false);
    connect(&observeTimer_, &QTimer::timeout, this, &PlaybackEndpointClient::sendObserve);
    registrationTimer_.setSingleShot(true);
    connect(&registrationTimer_, &QTimer::timeout, this, &PlaybackEndpointClient::registerDevice);
}

void PlaybackEndpointClient::configure(const QString &deviceId, const QString &endpointId,
                                       const QString &name, const QStringList &capabilities,
                                       const QString &pageId)
{
    deviceId_ = deviceId;
    endpointId_ = endpointId;
    name_ = name;
    capabilities_ = capabilities;
    pageId_ = pageId;
}

void PlaybackEndpointClient::attach(ApiClient *api, LiveSocket *socket)
{
    detach();
    api_ = api;
    socket_ = socket;
    if (!api_ || !socket_) return;
    registering_ = true;
    connect(socket_, &LiveSocket::connected, this, [this] {
        deviceRequestRunning_ = false;
        registerDevice();
    });
    connect(socket_, &LiveSocket::disconnected, this, [this] {
        handleSocketClosed();
        emit socketClosed();
    });
    connect(socket_, &LiveSocket::messageReceived, this, &PlaybackEndpointClient::handleMessage);
    registerDevice();
}

void PlaybackEndpointClient::detach()
{
    if (socket_) socket_->disconnect(this);
    stopRegistering();
    handleSocketClosed();
    ++attachment_;
    api_ = nullptr;
    socket_ = nullptr;
    endpoint_ = {};
    registration_ = {};
    snapshot_ = {};
    snapshotRevision_ = -1;
    runnerRevision_ = -1;
    ++generation_;
    pending_.clear();
    incarnations_.clear();
    pageNamed_ = false;
}

bool PlaybackEndpointClient::send(const QJsonObject &message)
{
    return socket_ && socket_->send(message);
}

void PlaybackEndpointClient::registerDevice()
{
    if (!registering_ || !api_ || !socket_ || !socket_->isConnected() || deviceRequestRunning_ || bound_) return;
    registrationTimer_.stop();
    deviceRequestRunning_ = true;
    const QJsonObject body{
        {QStringLiteral("deviceId"), deviceId_},
        {QStringLiteral("name"), name_},
    };
    QPointer<PlaybackEndpointClient> self(this);
    api_->postJson(QStringLiteral("/api/devices"), body, [self, attachment = attachment_](const ApiResponse &response) {
        if (!self || self->attachment_ != attachment) return;
        self->deviceRequestRunning_ = false;
        if (!self->registering_ || !self->socket_ || !self->socket_->isConnected()) return;
        if (!response.ok) {
            emit self->errorOccurred(response.error.isEmpty()
                ? QStringLiteral("Could not register this device (%1).").arg(response.status) : response.error);
            self->retryRegistration();
            return;
        }
        self->sendRegistration();
        self->registrationTimer_.start(kRegistrationAnswerMs);
    });
}

void PlaybackEndpointClient::retryRegistration()
{
    if (registering_ && !bound_ && !registrationTimer_.isActive()) registrationTimer_.start(kRegistrationRetryMs);
}

void PlaybackEndpointClient::stopRegistering()
{
    registering_ = false;
    deviceRequestRunning_ = false;
    registrationTimer_.stop();
}

void PlaybackEndpointClient::setAdapter(PlaybackAdapter *adapter)
{
    adapter_ = adapter;
}

void PlaybackEndpointClient::setPrepareDecision(std::function<QString(const PlaybackCommand &)> decision)
{
    prepareDecision_ = std::move(decision);
}

void PlaybackEndpointClient::setPrepareGate(PrepareGate gate)
{
    prepareGate_ = std::move(gate);
}

void PlaybackEndpointClient::setObserveIntervalMs(int milliseconds)
{
    observeMs_ = std::max(1, milliseconds);
    if (observeTimer_.isActive()) observeTimer_.start(observeMs_);
}

void PlaybackEndpointClient::sendRegistration()
{
    QJsonArray capabilityArray;
    for (const QString &capability : capabilities_) capabilityArray.append(capability);
    QJsonObject message{
        {QStringLiteral("type"), QStringLiteral("session.endpoint")},
        {QStringLiteral("deviceId"), deviceId_},
        {QStringLiteral("endpointId"), endpointId_},
        {QStringLiteral("name"), name_},
        {QStringLiteral("kind"), kind_},
        {QStringLiteral("capabilities"), capabilityArray},
        {QStringLiteral("pageId"), pageId_},
    };
    if (!recoveryTabId_.isEmpty()) {
        message.insert(QStringLiteral("tabId"), recoveryTabId_);
        message.insert(QStringLiteral("localRecoveryEligible"), true);
    }
    registrationPending_ = send(message);
}

void PlaybackEndpointClient::handleSocketClosed()
{
    bound_ = false;
    registrationPending_ = false;
    observeTimer_.stop();
}

void PlaybackEndpointClient::handleMessage(const QJsonObject &message)
{
    const QString type = message.value(QStringLiteral("type")).toString();
    if (type == QStringLiteral("session.error")) {
        registrationPending_ = false;
        QString text = message.value(QStringLiteral("message")).toString();
        if (text.isEmpty()) text = QStringLiteral("Playback coordination was refused.");
        retryRegistration();
        emit errorOccurred(text);
        return;
    }
    if (type == QStringLiteral("session.snapshot")) {
        const QJsonValue data = message.value(QStringLiteral("data"));
        if (!data.isObject()) {
            emit errorOccurred(QStringLiteral("The server sent an invalid playback snapshot."));
            return;
        }
        applySnapshot(data.toObject());
    }
}

void PlaybackEndpointClient::applySnapshot(const QJsonObject &incoming)
{
    if (incoming.value(QStringLiteral("schemaVersion")).toInt() != 1
        || incoming.value(QStringLiteral("revision")).toInt(-1) < 0
        || incoming.value(QStringLiteral("publicId")).toString().isEmpty()
        || !incoming.value(QStringLiteral("destinations")).isArray()
        || !incoming.value(QStringLiteral("commands")).isArray()) {
        emit errorOccurred(QStringLiteral("The server sent an invalid playback snapshot."));
        return;
    }
    const int incomingRevision = incoming.value(QStringLiteral("revision")).toInt();
    const QJsonValue endpointJson = incoming.value(QStringLiteral("endpoint"));
    const bool registrationAnswer = endpointJson.isObject()
                                    && !endpointJson.toObject().value(QStringLiteral("capability")).toString().isEmpty();
    // The snapshot may already name the new registration as the one that plays.
    if (registrationAnswer) incarnations_.insert(endpointJson.toObject().value(QStringLiteral("incarnationId")).toString());
    const bool stale = snapshotRevision_ >= 0 && incomingRevision < snapshotRevision_;
    if (!stale) {
        snapshot_ = incoming;
        snapshotRevision_ = incomingRevision;
        emit snapshotChanged(snapshot_);
    }
    if (registrationAnswer) bindEndpoint(endpointJson.toObject());
    if (bound_ && !registrationAnswer) letGoUnlessNamed(snapshot_);
    if (bound_) dispatchCommands(snapshot_);
}

void PlaybackEndpointClient::bindEndpoint(const QJsonObject &json)
{
    PlaybackEndpointInfo info;
    info.destinationId = json.value(QStringLiteral("destinationId")).toString();
    info.incarnationId = json.value(QStringLiteral("incarnationId")).toString();
    info.epoch = json.value(QStringLiteral("epoch")).toInt(0);
    info.capability = json.value(QStringLiteral("capability")).toString();
    if (!info.isValid()) return;
    endpoint_ = info;
    registration_ = json;
    registrationTimer_.stop();
    bound_ = true;
    registrationPending_ = false;
    observeTimer_.start(observeMs_);
    emit registered(snapshot_);
}

bool PlaybackEndpointClient::namesPage(const QJsonObject &snapshot) const
{
    if (incarnations_.contains(snapshot.value(QStringLiteral("activeIncarnationId")).toString())) return true;
    const QJsonValue transferValue = snapshot.value(QStringLiteral("transfer"));
    if (transferValue.isObject()) {
        const QJsonObject transfer = transferValue.toObject();
        if (incarnations_.contains(transfer.value(QStringLiteral("sourceIncarnationId")).toString())) return true;
        if (incarnations_.contains(transfer.value(QStringLiteral("targetIncarnationId")).toString())) return true;
    }
    return false;
}

bool PlaybackEndpointClient::isPageNamedBySnapshot() const
{
    return namesPage(snapshot_);
}

void PlaybackEndpointClient::letGoUnlessNamed(const QJsonObject &snapshot)
{
    const bool named = namesPage(snapshot);
    if (named) {
        pageNamed_ = true;
        return;
    }
    if (!pageNamed_ || adapter_ == nullptr) {
        pageNamed_ = named;
        return;
    }
    pageNamed_ = false;
    adapter_->dropPreparation();
    if (adapter_->observe().observedState == QStringLiteral("playing")) {
        adapter_->silenceLostPlayback();
    }
}

void PlaybackEndpointClient::dispatchCommands(const QJsonObject &snapshot)
{
    if (!bound_ || snapshot.value(QStringLiteral("revision")).toInt(-1) != snapshotRevision_) return;
    const int revision = snapshot.value(QStringLiteral("revision")).toInt();
    const QJsonArray commands = snapshot.value(QStringLiteral("commands")).toArray();
    for (const QJsonValue &value : commands) {
        if (!value.isObject()) continue;
        const auto command = PlaybackCommand::fromJson(value.toObject());
        if (!command) continue;
        acceptCommand(*command, revision);
    }
}

void PlaybackEndpointClient::acceptCommand(const PlaybackCommand &command, int revision)
{
    if (revision > runnerRevision_) {
        runnerRevision_ = revision;
        ++generation_;
        pending_.clear();
    }
    if (!bound_ || endpoint_.incarnationId != command.incarnationId || endpoint_.epoch != command.epoch
        || command.revision != revision || revision != runnerRevision_
        || command.expiresAt <= QDateTime::currentDateTimeUtc()) {
        return;
    }
    std::shared_ptr<PendingEffect> effect = pending_.value(command.id);
    if (!effect) {
        effect = std::make_shared<PendingEffect>();
        pending_.insert(command.id, effect);
        const int generation = generation_;
        executeCommand(command, generation, [this, effect, generation](const PlaybackAdapterResult &result) {
            if (generation != generation_) return;
            effect->done = true;
            effect->result = result;
            const QList<std::function<void()>> waiters = effect->waiters;
            effect->waiters.clear();
            for (const auto &waiter : waiters) waiter();
        });
    }
    const auto finish = [this, command, effect]() {
        if (!bound_ || endpoint_.incarnationId != command.incarnationId || endpoint_.epoch != command.epoch
            || runnerRevision_ != command.revision) {
            return;
        }
        sendAck(command, effect->result);
    };
    if (effect->done) finish();
    else effect->waiters.append(finish);
}

void PlaybackEndpointClient::executeCommand(const PlaybackCommand &command, int generation,
                                            std::function<void(const PlaybackAdapterResult &)> done)
{
    const auto finish = [done](const PlaybackAdapterResult &result) { done(result); };
    const QString type = command.type;
    const QJsonValue mediaValue = command.payload.value(QStringLiteral("media"));
    const bool hasMedia = mediaValue.isObject();
    const QString desiredState = command.payload.value(QStringLiteral("desiredState")).toString();
    const double payloadPosition = command.payload.value(QStringLiteral("position")).toDouble(0.0);

    if ((type == QStringLiteral("prepare") || type == QStringLiteral("start"))
        && !hasMedia && desiredState == QStringLiteral("playing")) {
        PlaybackAdapterResult result;
        result.ok = false;
        result.rejectionReason = QStringLiteral("unknown");
        result.error = QStringLiteral("There is no media to play.");
        finish(result);
        return;
    }

    if (!hasMedia && (type == QStringLiteral("prepare") || type == QStringLiteral("start")
                      || type == QStringLiteral("stop") || type == QStringLiteral("quiesce")
                      || type == QStringLiteral("observe"))) {
        if (type == QStringLiteral("quiesce") && adapter_ != nullptr) {
            adapter_->quiesce([finish, desiredState, type, payloadPosition](const PlaybackAdapterResult &result) {
                PlaybackAdapterResult out = result;
                if (out.ok && out.observation.observedState != QStringLiteral("stopped")
                    && out.observation.observedState != QStringLiteral("paused")) {
                    out.ok = false;
                    out.error = QStringLiteral("Playback did not stop.");
                }
                if (!out.ok) out.rejectionReason = normalizedRejectionReason(out.rejectionReason);
                finish(out);
            });
            return;
        }
        if ((type == QStringLiteral("stop") || type == QStringLiteral("quiesce")) && adapter_ != nullptr) {
            adapter_->stop([finish](const PlaybackAdapterResult &result) {
                PlaybackAdapterResult out = result;
                if (out.ok) out.observation.observedState = QStringLiteral("stopped");
                if (!out.ok) out.rejectionReason = normalizedRejectionReason(out.rejectionReason);
                finish(out);
            });
            return;
        }
        PlaybackAdapterResult result;
        result.ok = true;
        result.observation.observedState = type == QStringLiteral("start") ? desiredState : QStringLiteral("stopped");
        result.observation.position = payloadPosition;
        if (adapter_ != nullptr && (type == QStringLiteral("prepare") || type == QStringLiteral("start")
                                    || type == QStringLiteral("observe"))) {
            const PlaybackObservation observation = adapter_->observe();
            if (!observation.observedState.isEmpty()) result.observation = observation;
            if (type == QStringLiteral("start")) result.observation.observedState = desiredState;
        }
        finish(result);
        return;
    }

    if (type == QStringLiteral("prepare")) {
        const auto proceed = [this, command, finish, generation]() {
            if (generation != generation_) return;
            if (prepareDecision_) {
                const QString reason = prepareDecision_(command);
                if (!reason.isEmpty()) {
                    PlaybackAdapterResult result;
                    result.ok = false;
                    result.rejectionReason = normalizedRejectionReason(reason);
                    result.error = QStringLiteral("This device refused the preparation: %1").arg(result.rejectionReason);
                    finish(result);
                    return;
                }
            }
            if (adapter_ == nullptr) {
                PlaybackAdapterResult result;
                result.ok = false;
                result.rejectionReason = QStringLiteral("unknown");
                result.error = QStringLiteral("This device has no player to prepare media.");
                finish(result);
                return;
            }
            adapter_->prepare(command, [finish](const PlaybackAdapterResult &result) {
                PlaybackAdapterResult out = result;
                if (!out.ok) {
                    out.rejectionReason = normalizedRejectionReason(out.rejectionReason);
                    if (out.error.isEmpty()) {
                        out.error = QStringLiteral("The preparation failed: %1").arg(out.rejectionReason);
                    }
                }
                finish(out);
            });
        };
        if (prepareGate_) {
            prepareGate_(command, [this, generation, finish, proceed](const QString &reason) {
                if (generation != generation_) return;
                if (!reason.isEmpty()) {
                    PlaybackAdapterResult result;
                    result.ok = false;
                    result.rejectionReason = normalizedRejectionReason(reason);
                    result.error = QStringLiteral("This device refused the preparation: %1").arg(result.rejectionReason);
                    finish(result);
                    return;
                }
                proceed();
            });
            return;
        }
        proceed();
        return;
    }

    if (type == QStringLiteral("quiesce")) {
        if (adapter_ == nullptr) {
            PlaybackAdapterResult result;
            result.ok = false;
            result.rejectionReason = QStringLiteral("unknown");
            result.error = QStringLiteral("This device has no player to quiesce.");
            finish(result);
            return;
        }
        adapter_->quiesce([finish](const PlaybackAdapterResult &result) {
            PlaybackAdapterResult out = result;
            if (out.ok && out.observation.observedState != QStringLiteral("stopped")
                && out.observation.observedState != QStringLiteral("paused")) {
                out.ok = false;
                out.error = QStringLiteral("Playback did not stop.");
            }
            if (!out.ok) out.rejectionReason = normalizedRejectionReason(out.rejectionReason);
            finish(out);
        });
        return;
    }

    if (adapter_ == nullptr) {
        PlaybackAdapterResult result;
        result.ok = false;
        result.rejectionReason = QStringLiteral("unknown");
        result.error = QStringLiteral("This device has no player for this command.");
        finish(result);
        return;
    }
    adapter_->execute(command, [finish, type, desiredState](const PlaybackAdapterResult &result) {
        PlaybackAdapterResult out = result;
        if (out.ok) {
            const QString state = out.observation.observedState;
            if ((type == QStringLiteral("play")
                 || (type == QStringLiteral("start") && desiredState == QStringLiteral("playing")))
                && state != QStringLiteral("playing")) {
                out.ok = false;
                out.error = QStringLiteral("Playback did not start.");
            } else if ((type == QStringLiteral("load") || type == QStringLiteral("start")
                        || type == QStringLiteral("advance"))
                       && state != desiredState) {
                out.ok = false;
                out.error = QStringLiteral("Playback did not reach its requested state.");
            } else if (type == QStringLiteral("stop") && state != QStringLiteral("stopped")) {
                out.ok = false;
                out.error = QStringLiteral("Playback did not stop.");
            } else if (type == QStringLiteral("pause") && state != QStringLiteral("paused")) {
                out.ok = false;
                out.error = QStringLiteral("Playback did not pause.");
            } else if (type == QStringLiteral("volume")
                       && (!out.observation.volume.has_value()
                           || !std::isfinite(*out.observation.volume)
                           || *out.observation.volume < 0.0 || *out.observation.volume > 1.0)) {
                out.ok = false;
                out.error = QStringLiteral("The destination did not report its volume.");
            }
        }
        if (!out.ok) out.rejectionReason = normalizedRejectionReason(out.rejectionReason);
        finish(out);
    });
}

void PlaybackEndpointClient::sendAck(const PlaybackCommand &command, const PlaybackAdapterResult &result)
{
    QJsonObject ack{
        {QStringLiteral("type"), QStringLiteral("session.ack")},
        {QStringLiteral("commandId"), command.id},
        {QStringLiteral("attemptId"), command.attemptId},
        {QStringLiteral("revision"), command.revision},
        {QStringLiteral("incarnationId"), command.incarnationId},
        {QStringLiteral("epoch"), command.epoch},
        {QStringLiteral("outcome"), result.ok ? outcomeFor(command.type) : QStringLiteral("rejected")},
    };
    if (result.ok) {
        double position = result.observation.position;
        if (!std::isfinite(position) || position < 0) position = 0;
        ack.insert(QStringLiteral("position"), position);
        if (result.observation.volume.has_value()) ack.insert(QStringLiteral("volume"), *result.observation.volume);
    } else {
        const QString reason = normalizedRejectionReason(result.rejectionReason);
        ack.insert(QStringLiteral("rejectionReason"), reason);
        emit commandRejected(command.id, reason);
    }
    lastAck_ = QJsonDocument(ack).toJson(QJsonDocument::Compact);
    // The outcome names the delivery being answered, which may be a successor incarnation that a
    // reconnect registered while the effect already ran.
    if (send(ack)) {
        ++ackCount_;
        emit commandAcknowledged(command.id, ack);
    }
}

PlaybackObservation PlaybackEndpointClient::currentObservation() const
{
    if (adapter_ != nullptr) return adapter_->observe();
    PlaybackObservation observation;
    observation.position = snapshot_.value(QStringLiteral("position")).toDouble(0.0);
    return observation;
}

QString PlaybackEndpointClient::validState(const QString &state) const
{
    if (state == QStringLiteral("playing") || state == QStringLiteral("paused")
        || state == QStringLiteral("stopped") || state == QStringLiteral("unknown")) {
        return state;
    }
    return QStringLiteral("unknown");
}

void PlaybackEndpointClient::sendObserve()
{
    if (!bound_ || !endpoint_.isValid()) return;
    const PlaybackObservation observation = currentObservation();
    QJsonObject message{
        {QStringLiteral("type"), QStringLiteral("session.observe")},
        {QStringLiteral("incarnationId"), endpoint_.incarnationId},
        {QStringLiteral("expectedRevision"), snapshotRevision_},
        {QStringLiteral("observedState"), validState(observation.observedState)},
        {QStringLiteral("position"), std::max(0.0, observation.position)},
    };
    if (observation.volume.has_value()) message.insert(QStringLiteral("volume"), *observation.volume);
    send(message);
}

void PlaybackEndpointClient::close(std::optional<double> position, std::function<void(bool)> done)
{
    if (!api_ || !endpoint_.isValid() || snapshot_.isEmpty()) {
        done(false);
        return;
    }
    double at = position.value_or(snapshot_.value(QStringLiteral("position")).toDouble(0.0));
    if (!std::isfinite(at) || at < 0) at = 0;
    const QJsonObject body{
        {QStringLiteral("incarnationId"), endpoint_.incarnationId},
        {QStringLiteral("checkpoint"), QJsonObject{
            {QStringLiteral("media"), snapshot_.value(QStringLiteral("media"))},
            {QStringLiteral("revision"), snapshotRevision_},
            {QStringLiteral("currentTrackIndex"), snapshot_.value(QStringLiteral("currentTrackIndex")).toInt()},
            {QStringLiteral("position"), at},
        }},
    };
    const QList<QPair<QByteArray, QByteArray>> headers{
        {QByteArrayLiteral("X-Baander-Playback-Endpoint"), endpoint_.capability.toUtf8()},
    };
    api_->postJson(QStringLiteral("/api/session/close"), body, headers,
                   [done = std::move(done)](const ApiResponse &response) { done(response.ok); });
}

QString PlaybackEndpointClient::sendControl(const QString &action, const QJsonObject &extra)
{
    if (!bound_ || !endpoint_.isValid() || snapshotRevision_ < 0) return {};
    const QString requestId = uuidString();
    QJsonObject message = extra;
    message.insert(QStringLiteral("type"), QStringLiteral("session.control"));
    message.insert(QStringLiteral("requestId"), requestId);
    message.insert(QStringLiteral("expectedRevision"), snapshotRevision_);
    message.insert(QStringLiteral("action"), action);
    message.insert(QStringLiteral("incarnationId"), endpoint_.incarnationId);
    return send(message) ? requestId : QString();
}

QString PlaybackEndpointClient::sendControlStop()
{
    return sendControl(QStringLiteral("stop"));
}

} // namespace baander::core
