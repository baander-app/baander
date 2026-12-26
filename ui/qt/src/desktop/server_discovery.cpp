#include "desktop/server_discovery.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

#include <QNetworkDatagram>
#include <QNetworkInterface>

namespace baander::desktop {

ServerDiscovery::ServerDiscovery(const ServerDiscoveryOptions &options, QObject *parent)
    : QObject(parent), options_(options), nearby_(core::appLoop(), client::milliseconds(options.expiryMs))
{
    scope_.connect(nearby_.changed, [this] { emit serversChanged(); });
    timer_.setInterval(options_.broadcastIntervalMs);
    connect(&timer_, &QTimer::timeout, this, &ServerDiscovery::ask);
}

ServerDiscovery::~ServerDiscovery() = default;

QVariantList ServerDiscovery::servers() const
{
    QVariantList result;
    for (const client::AnnouncedServer &server : nearby_.servers()) {
        result.append(QVariantMap{
            {QStringLiteral("name"), core::toQt(server.name)},
            {QStringLiteral("url"), core::toQt(server.url)},
            {QStringLiteral("version"), core::toQt(server.version)},
            {QStringLiteral("address"), core::toQt(server.sender)},
            {QStringLiteral("encrypted"), server.isEncrypted()},
        });
    }
    return result;
}

void ServerDiscovery::start()
{
    if (socket_) return;
    auto socket = std::make_unique<QUdpSocket>();
    if (!socket->bind(QHostAddress::AnyIPv4, 0)) {
        qWarning().noquote() << "Server discovery cannot open a socket:" << socket->errorString();
        return;
    }
    socket_ = std::move(socket);
    connect(socket_.get(), &QUdpSocket::readyRead, this, &ServerDiscovery::readAnswers);
    timer_.start();
    emit searchingChanged();
    ask();
}

void ServerDiscovery::stop()
{
    if (!socket_) return;
    timer_.stop();
    socket_.reset();
    emit searchingChanged();
    nearby_.clear();
}

void ServerDiscovery::ask()
{
    // A destination that cannot be reached fails alone; the others still receive the request.
    for (const QHostAddress &target : targets()) {
        socket_->writeDatagram(QByteArrayLiteral("BAANDER_DISCOVER"), target, options_.port);
    }
}

QList<QHostAddress> ServerDiscovery::targets() const
{
    if (options_.targets) return *options_.targets;
    // The limited broadcast leaves by one interface only, so each interface's own broadcast
    // address is added. The last two are the Colima and Docker Desktop virtual machines.
    QList<QHostAddress> result{QHostAddress(QHostAddress::Broadcast), QHostAddress(QHostAddress::LocalHost),
                               QHostAddress(QStringLiteral("192.168.64.2")),
                               QHostAddress(QStringLiteral("192.168.65.2"))};
    const auto add = [&result](const QHostAddress &address) {
        if (!address.isNull() && !result.contains(address)) result.append(address);
    };
    for (const QNetworkInterface &interface : QNetworkInterface::allInterfaces()) {
        if (!interface.flags().testFlag(QNetworkInterface::IsUp)) continue;
        for (const QNetworkAddressEntry &entry : interface.addressEntries()) {
            if (entry.ip().protocol() != QAbstractSocket::IPv4Protocol || entry.ip().isLoopback()) continue;
            add(entry.ip());
            add(entry.broadcast());
        }
    }
    return result;
}

void ServerDiscovery::readAnswers()
{
    while (socket_ && socket_->hasPendingDatagrams()) {
        const QNetworkDatagram datagram = socket_->receiveDatagram();
        nearby_.receive(core::bytesToCore(datagram.data()), core::toCore(datagram.senderAddress().toString()));
    }
}

} // namespace baander::desktop
