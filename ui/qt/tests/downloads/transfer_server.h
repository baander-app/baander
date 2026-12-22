#pragma once

#include <QByteArray>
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
};
