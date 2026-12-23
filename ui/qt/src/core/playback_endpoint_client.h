#pragma once

#include "core/playback_adapter.h"

#include "baander/client/base/scope.h"
#include "baander/client/playback/endpoint_client.h"

#include <QJsonObject>
#include <QObject>
#include <QString>

#include <functional>

namespace baander::core {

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

/** A PlaybackEndpointClient of the client core in Qt's types. */
class PlaybackEndpointClient : public QObject
{
    Q_OBJECT

public:
    /** The core's PrepareGate. */
    using PrepareGate = std::function<void(const PlaybackCommand &, std::function<void(const QString &)>)>;

    /** Another object of the core owns the endpoint, which outlives this one. */
    explicit PlaybackEndpointClient(client::PlaybackEndpointClient &endpoint, QObject *parent = nullptr);

    void setPrepareGate(PrepareGate gate);

    PlaybackEndpointInfo endpoint() const;
    QJsonObject snapshot() const;
    bool isRegistered() const { return endpoint_.isRegistered(); }

signals:
    void commandRejected(const QString &commandId, const QString &reason);
    void commandAcknowledged(const QString &commandId, const QJsonObject &ack);

private:
    client::PlaybackEndpointClient &endpoint_;
    client::Scope scope_;
};

} // namespace baander::core
