#pragma once

#include "core/api_client.h"
#include "core/live_socket.h"
#include "core/playback_adapter.h"
#include "core/playback_endpoint_client.h"

#include "baander/client/base/scope.h"
#include "baander/client/members/member_live_session.h"

#include <QJsonObject>
#include <QObject>
#include <QString>

#include <memory>
#include <optional>

namespace baander::core {

/** A MemberLiveSession of the client core in Qt's types. */
class MemberLiveSession : public QObject
{
    Q_OBJECT

public:
    /** Keeps the session until this is deleted. The device is the one the session was made with. */
    MemberLiveSession(std::shared_ptr<client::MemberLiveSession> session, client::PlaybackDevice device, QObject *parent = nullptr);

    QString memberId() const;
    QString deviceId() const;
    QString deviceName() const;
    QString pageId() const;
    bool isRegistered() const { return endpoint_.isRegistered(); }
    bool isConnected() const { return socket_.isConnected(); }

    ApiClient *apiClient() { return &api_; }
    LiveSocket *socket() { return &socket_; }
    PlaybackEndpointClient *endpoint() { return &endpoint_; }

    void setPlayer(client::PlaybackAdapter *player);
    void setAdapter(PlaybackAdapter *adapter);
    client::PlaybackAdapter *player() const { return player_; }
    void setPrepareGate(PlaybackEndpointClient::PrepareGate gate) { endpoint_.setPrepareGate(std::move(gate)); }

    void stop() { session_->end(); }
    void queueReport(const QString &path, const QJsonObject &body);

signals:
    void errorOccurred(const QString &message);

private:
    std::shared_ptr<client::MemberLiveSession> session_;
    client::PlaybackDevice device_;
    ApiClient api_;
    LiveSocket socket_;
    PlaybackEndpointClient endpoint_;
    client::PlaybackAdapter *player_ = nullptr;
    /** A player with Qt's types. */
    std::optional<CorePlaybackAdapter> adapter_;
    client::Scope scope_;
};

} // namespace baander::core
