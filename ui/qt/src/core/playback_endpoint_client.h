#pragma once

#include "core/playback_adapter.h"

#include "baander/client/base/scope.h"
#include "baander/client/playback/endpoint_client.h"

#include <QJsonObject>
#include <QObject>
#include <QString>
#include <QStringList>

#include <functional>
#include <memory>
#include <optional>

namespace baander::core {

class ApiClient;
class LiveSocket;

/** The playback page identity of this process: created once and shared by every endpoint. */
QString processPageIdentity();

struct PlaybackEndpointInfo
{
    QString destinationId;
    QString incarnationId;
    int epoch = 0;
    QString capability;

    bool isValid() const { return !incarnationId.isEmpty() && !capability.isEmpty(); }
};

/** The client core's PlaybackEndpointClient in Qt's types and on the app's loop. */
class PlaybackEndpointClient : public QObject
{
    Q_OBJECT

public:
    /** The core's PrepareGate. */
    using PrepareGate = std::function<void(const PlaybackCommand &, std::function<void(const QString &)>)>;

    explicit PlaybackEndpointClient(QObject *parent = nullptr);

    void configure(const QString &deviceId, const QString &endpointId, const QString &name,
                   const QStringList &capabilities, const QString &pageId);
    /** Follows the socket until one of the two is destroyed. */
    void attach(ApiClient *api, LiveSocket *socket);
    void setAdapter(PlaybackAdapter *adapter);
    /** Refuses a prepare that the gate lets pass when it answers with a reason. */
    void setPrepareDecision(std::function<QString(const PlaybackCommand &)> decision) { prepareDecision_ = std::move(decision); }
    void setPrepareGate(PrepareGate gate) { prepareGate_ = std::move(gate); }
    void setObserveIntervalMs(int milliseconds) { endpoint_.setObserveInterval(client::milliseconds(milliseconds)); }

    void sendRegistration() { endpoint_.sendRegistration(); }
    void stopRegistering() { endpoint_.stopRegistering(); }
    void handleSocketClosed() { endpoint_.handleSocketClosed(); }
    void close(std::optional<double> position, std::function<void(bool ok)> done) { endpoint_.close(position, std::move(done)); }
    QString sendControlStop();

    PlaybackEndpointInfo endpoint() const;
    QJsonObject snapshot() const;
    bool isRegistered() const { return endpoint_.isRegistered(); }
    bool registrationPending() const { return endpoint_.isRegistrationPending(); }
    PlaybackAdapter *adapter() const { return player_ ? player_->player() : nullptr; }

signals:
    void socketClosed();
    void registered(const QJsonObject &snapshot);
    void snapshotChanged(const QJsonObject &snapshot);
    void commandRejected(const QString &commandId, const QString &reason);
    void commandAcknowledged(const QString &commandId, const QJsonObject &ack);
    void errorOccurred(const QString &message);

private:
    void decide(const client::PlaybackCommand &command, const std::function<void(std::string_view)> &answer);

    std::function<QString(const PlaybackCommand &)> prepareDecision_;
    PrepareGate prepareGate_;
    std::optional<CorePlaybackAdapter> player_;
    client::PlaybackEndpointClient endpoint_;
    /** Receives the end of the attached objects. */
    std::unique_ptr<QObject> attached_;
    client::Scope scope_;
};

} // namespace baander::core
