#pragma once

#include "baander/client/playback/endpoint_client.h"

#include <QJsonObject>
#include <QObject>
#include <QString>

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
    /** Another object of the core owns the endpoint, which outlives this one. */
    explicit PlaybackEndpointClient(client::PlaybackEndpointClient &endpoint, QObject *parent = nullptr);

    PlaybackEndpointInfo endpoint() const;
    QJsonObject snapshot() const;
    bool isRegistered() const { return endpoint_.isRegistered(); }

private:
    client::PlaybackEndpointClient &endpoint_;
};

} // namespace baander::core
