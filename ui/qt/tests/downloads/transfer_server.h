#pragma once

#include <QByteArray>
#include <QFile>
#include <QHash>
#include <QHostAddress>
#include <QList>
#include <QObject>
#include <QPointer>
#include <QTcpServer>
#include <QTcpSocket>
#include <QUrl>

#include <optional>
#include <utility>

#ifdef Q_OS_LINUX
#include <linux/sockios.h>
#include <sys/ioctl.h>
#endif

/**
 * Serves one file as the download transfer route does: strong ETag, byte ranges and If-Range. A
 * test can hold an answer after some bytes, cut the connection there, or replace the answer.
 */
class TransferServer : public QObject
{
public:
    struct Request {
        QByteArray target;
        QHash<QByteArray, QByteArray> headers;
    };

    explicit TransferServer(QByteArray content, QByteArray etag = "\"one\"")
        : content(std::move(content))
        , etag(std::move(etag))
    {
        connect(&server_, &QTcpServer::newConnection, this, [this] {
            while (QTcpSocket *socket = server_.nextPendingConnection()) serve(socket);
        });
        if (!server_.listen(QHostAddress::LocalHost, 0)) qFatal("Could not listen for the transfer test server.");
    }

    QUrl origin() const { return QUrl(QStringLiteral("http://127.0.0.1:%1").arg(server_.serverPort())); }

    /** Closes the connections that wait at `holdAfter`. */
    void cut()
    {
        for (const Held &held : std::exchange(held_, {})) {
            if (held.socket) held.socket->abort();
        }
    }

    /** Sends the rest of the answers that wait at `holdAfter`. */
    void release()
    {
        for (const Held &held : std::exchange(held_, {})) {
            if (!held.socket) continue;
            held.socket->write(held.rest);
            held.socket->disconnectFromHost();
        }
    }

#ifdef Q_OS_LINUX
    /** The bytes the client has read of the last answer: what was written to it, less what waits in this process and in the kernel. */
    qint64 readByClient() const
    {
        if (!last_) return 0;
        int unacknowledged = 0;
        ::ioctl(static_cast<int>(last_->socketDescriptor()), SIOCOUTQ, &unacknowledged);
        const auto address = [](quint16 port) { return "0100007F:" + QByteArray::number(port, 16).toUpper().rightJustified(4, '0'); };
        const QByteArray connection = address(last_->peerPort()) + ' ' + address(last_->localPort());
        QFile sockets(QStringLiteral("/proc/net/tcp"));
        qint64 unread = 0;
        if (sockets.open(QIODevice::ReadOnly)) {
            for (const QByteArray &line : sockets.readAll().split('\n')) {
                if (line.contains(connection)) unread = line.simplified().split(' ').at(4).split(':').at(1).toLongLong(nullptr, 16);
            }
        }
        return lastSize_ - last_->bytesToWrite() - unacknowledged - unread;
    }
#endif

    QByteArray content;
    QByteArray etag;
    /** Bytes of the body to send before the answer waits for cut() or release(); nullopt sends all of it. */
    std::optional<qsizetype> holdAfter;
    /** A whole raw answer to send instead of the file. */
    QByteArray answer;
    /** Added to the headers of a file answer. */
    QByteArray extraHeaders;
    QList<Request> requests;
    QList<int> statuses;

private:
    struct Held {
        QPointer<QTcpSocket> socket;
        QByteArray rest;
    };

    void serve(QTcpSocket *socket)
    {
        connect(socket, &QTcpSocket::disconnected, socket, &QObject::deleteLater);
        connect(socket, &QTcpSocket::readyRead, this, [this, socket, buffer = QByteArray()]() mutable {
            buffer += socket->readAll();
            if (!buffer.contains("\r\n\r\n")) return;
            const QList<QByteArray> lines = buffer.first(buffer.indexOf("\r\n\r\n")).split('\n');
            buffer.clear();
            Request request{lines.first().split(' ').value(1), {}};
            for (const QByteArray &line : lines.sliced(1)) {
                const qsizetype colon = line.indexOf(':');
                request.headers.insert(line.first(colon).toLower(), line.sliced(colon + 1).trimmed());
            }
            requests.append(request);
            respond(socket, request);
        });
    }

    void respond(QTcpSocket *socket, const Request &request)
    {
        if (!answer.isEmpty()) {
            statuses.append(answer.split(' ').value(1).toInt());
            socket->write(answer);
            socket->disconnectFromHost();
            return;
        }
        qsizetype start = 0;
        const QByteArray range = request.headers.value("range");
        const QByteArray condition = request.headers.value("if-range");
        const bool partial = !range.isEmpty() && (condition.isEmpty() || condition == etag);
        if (partial) start = range.sliced(6).split('-').first().toLongLong();
        const QByteArray total = QByteArray::number(content.size());
        if (partial && start >= content.size()) {
            statuses.append(416);
            socket->write("HTTP/1.1 416 Range Not Satisfiable\r\nContent-Range: bytes */" + total
                          + "\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            socket->disconnectFromHost();
            return;
        }
        statuses.append(partial ? 206 : 200);
        QByteArray head = partial ? "HTTP/1.1 206 Partial Content\r\nContent-Range: bytes " + QByteArray::number(start)
                + '-' + QByteArray::number(content.size() - 1) + '/' + total + "\r\n"
                                  : QByteArray("HTTP/1.1 200 OK\r\n");
        head += "Content-Length: " + QByteArray::number(content.size() - start) + "\r\nETag: " + etag
            + "\r\nAccept-Ranges: bytes\r\nConnection: close\r\n" + extraHeaders + "\r\n";
        socket->write(head);
        const QByteArray body = content.sliced(start);
        last_ = socket;
        lastSize_ = head.size() + body.size();
        if (holdAfter) {
            socket->write(body.first(*holdAfter));
            held_.append({socket, body.sliced(*holdAfter)});
            return;
        }
        socket->write(body);
        socket->disconnectFromHost();
    }

    QTcpServer server_;
    QList<Held> held_;
    QPointer<QTcpSocket> last_;
    qint64 lastSize_ = 0;
};
