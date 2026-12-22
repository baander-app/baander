#include "desktop/server_discovery.h"

#include "desktop/desktop_server_config.h"

#include <QJsonDocument>
#include <QJsonObject>
#include <QNetworkDatagram>
#include <QNetworkInterface>
#include <QUrl>

#include <algorithm>

namespace baander::desktop {

namespace {

constexpr qsizetype kMaxServers = 64;
constexpr qsizetype kMaxFieldLength = 256;

/** Loopback, RFC 1918 and unique local addresses, IPv4-mapped forms included, or an mDNS name. */
bool isLocalHost(const QString &host)
{
    if (host.endsWith(QLatin1String(".local")) && host.size() > 6) return true;
    QHostAddress address;
    if (!address.setAddress(host)) return false;
    bool mapped = false;
    const quint32 ipv4 = address.toIPv4Address(&mapped);
    if (mapped) address.setAddress(ipv4);
    static const QList<std::pair<QHostAddress, int>> localNetworks{
        QHostAddress::parseSubnet(QStringLiteral("127.0.0.0/8")),
        QHostAddress::parseSubnet(QStringLiteral("10.0.0.0/8")),
        QHostAddress::parseSubnet(QStringLiteral("172.16.0.0/12")),
        QHostAddress::parseSubnet(QStringLiteral("192.168.0.0/16")),
        QHostAddress::parseSubnet(QStringLiteral("::1/128")),
        QHostAddress::parseSubnet(QStringLiteral("fc00::/7")),
    };
    return std::ranges::any_of(localNetworks,
                               [&address](const auto &network) { return address.isInSubnet(network); });
}

/** The origin of an announced URL, or an empty string when it may not be offered. */
QString announcedOrigin(const QString &announced)
{
    const QUrl url(announced);
    const QString scheme = url.scheme();
    const bool encrypted = scheme == QLatin1String("https");
    if (!url.isValid() || url.host().isEmpty()) return {};
    if (!encrypted && (scheme != QLatin1String("http") || !isLocalHost(url.host()))) return {};
    QUrl origin;
    origin.setScheme(scheme);
    origin.setHost(url.host());
    if (url.port() != (encrypted ? 443 : 80)) origin.setPort(url.port());
    return DesktopServerConfig::normalize(origin.toString(QUrl::FullyEncoded));
}

} // namespace

ServerDiscovery::ServerDiscovery(const ServerDiscoveryOptions &options, QObject *parent)
    : QObject(parent), options_(options)
{
    timer_.setInterval(options_.broadcastIntervalMs);
    connect(&timer_, &QTimer::timeout, this, &ServerDiscovery::tick);
}

ServerDiscovery::~ServerDiscovery() = default;

QVariantList ServerDiscovery::servers() const
{
    QVariantList result;
    for (const Server &server : servers_) {
        result.append(QVariantMap{
            {QStringLiteral("name"), server.name},
            {QStringLiteral("url"), server.url},
            {QStringLiteral("version"), server.version},
            {QStringLiteral("address"), server.address},
            {QStringLiteral("encrypted"), server.encrypted},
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
    clock_.start();
    timer_.start();
    emit searchingChanged();
    tick();
}

void ServerDiscovery::stop()
{
    if (!socket_) return;
    timer_.stop();
    socket_.reset();
    emit searchingChanged();
    if (servers_.isEmpty()) return;
    servers_.clear();
    emit serversChanged();
}

void ServerDiscovery::tick()
{
    const qint64 oldest = clock_.elapsed() - options_.expiryMs;
    if (servers_.removeIf([oldest](const Server &server) { return server.lastSeen < oldest; }) > 0) {
        emit serversChanged();
    }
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
        acceptAnswer(datagram.data(), datagram.senderAddress());
    }
}

void ServerDiscovery::acceptAnswer(const QByteArray &payload, const QHostAddress &sender)
{
    const QJsonObject answer = QJsonDocument::fromJson(payload).object();
    for (const char *field : {"name", "url", "version", "api_version", "timestamp"}) {
        const QJsonValue value = answer.value(QLatin1String(field));
        if (!value.isString() || value.toString().size() > kMaxFieldLength) return;
    }
    const QString url = announcedOrigin(answer.value(QLatin1String("url")).toString());
    if (url.isEmpty()) return;
    const Server server{answer.value(QLatin1String("name")).toString(), url,
                        answer.value(QLatin1String("version")).toString(), sender.toString(),
                        url.startsWith(QLatin1String("https:")), clock_.elapsed()};

    const auto known = std::ranges::find(servers_, url, &Server::url);
    if (known != servers_.end()) {
        const bool changed = known->name != server.name || known->version != server.version
            || known->address != server.address;
        *known = server;
        // The list is only announced when it shows something else, which keeps its rows in place.
        if (changed) emit serversChanged();
        return;
    }
    if (servers_.size() >= kMaxServers) {
        servers_.erase(std::ranges::min_element(servers_, {}, &Server::lastSeen));
    }
    servers_.append(server);
    emit serversChanged();
}

} // namespace baander::desktop
