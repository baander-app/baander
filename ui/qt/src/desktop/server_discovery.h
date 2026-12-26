#pragma once

#include "baander/client/base/scope.h"
#include "baander/client/live/server_announcements.h"

#include <QHostAddress>
#include <QList>
#include <QObject>
#include <QTimer>
#include <QUdpSocket>
#include <QVariantList>

#include <memory>
#include <optional>

namespace baander::desktop {

struct ServerDiscoveryOptions
{
    quint16 port = 41234;
    int broadcastIntervalMs = 1000;
    /** A server is dropped once it has not answered for this long. */
    int expiryMs = 5000;
    /** Destinations of the request; by default the broadcast addresses and this machine's hosts. */
    std::optional<QList<QHostAddress>> targets;
};

/**
 * Finds servers on the local network: sends the `BAANDER_DISCOVER` datagram at an interval and gives
 * the answers to the client core, which decides what the list shows. Names and versions are untrusted text.
 */
class ServerDiscovery : public QObject
{
    Q_OBJECT
    /** Maps of name, url (an origin), version, address (of the sender) and encrypted. */
    Q_PROPERTY(QVariantList servers READ servers NOTIFY serversChanged)
    Q_PROPERTY(bool searching READ searching NOTIFY searchingChanged)

public:
    explicit ServerDiscovery(const ServerDiscoveryOptions &options = {}, QObject *parent = nullptr);
    ~ServerDiscovery() override;

    QVariantList servers() const;
    bool searching() const { return socket_ != nullptr; }

    Q_INVOKABLE void start();
    Q_INVOKABLE void stop();

signals:
    void serversChanged();
    void searchingChanged();

private:
    void ask();
    void readAnswers();
    QList<QHostAddress> targets() const;

    ServerDiscoveryOptions options_;
    client::ServerAnnouncements nearby_;
    std::unique_ptr<QUdpSocket> socket_;
    QTimer timer_;
    client::Scope scope_;
};

} // namespace baander::desktop
