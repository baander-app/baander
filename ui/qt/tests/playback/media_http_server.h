#pragma once

#include <QByteArray>
#include <QHash>
#include <QHostAddress>
#include <QList>
#include <QObject>
#include <QPair>
#include <QString>
#include <QTcpServer>
#include <QTcpSocket>
#include <QUrl>

/** In-memory HTTP server with Range support for the libmpv playback tests. */
class MediaHttpServer : public QObject
{
public:
    explicit MediaHttpServer(QByteArray body, QObject *parent = nullptr)
        : QObject(parent)
        , body_(std::move(body))
    {
        connect(&server_, &QTcpServer::newConnection, this, [this] {
            while (QTcpSocket *socket = server_.nextPendingConnection()) serve(socket);
        });
        if (!server_.listen(QHostAddress::LocalHost, 0)) {
            qFatal("Could not listen on a local port for the media HTTP server.");
        }
    }

    QString url(const QString &path = QStringLiteral("/media.y4m"),
                const QString &query = QStringLiteral("exp=4102444800&sig=test")) const
    {
        return QStringLiteral("http://127.0.0.1:%1%2?%3").arg(server_.serverPort()).arg(path, query);
    }

    void setBody(QByteArray body) { body_ = std::move(body); }

private:
    void serve(QTcpSocket *socket)
    {
        connect(socket, &QTcpSocket::readyRead, this, [this, socket] {
            QByteArray request = socket->property("requestBuffer").toByteArray();
            request += socket->readAll();
            socket->setProperty("requestBuffer", request);
            const qsizetype headerEnd = request.indexOf("\r\n\r\n");
            if (headerEnd < 0) return;
            if (socket->property("responded").toBool()) return;
            socket->setProperty("responded", true);
            const QList<QByteArray> lines = request.left(headerEnd).split('\n');
            QHash<QByteArray, QByteArray> headers;
            for (int i = 1; i < lines.size(); ++i) {
                const QByteArray line = lines.at(i).trimmed();
                const qsizetype colon = line.indexOf(':');
                if (colon <= 0) continue;
                headers.insert(line.left(colon).trimmed().toLower(), line.mid(colon + 1).trimmed());
            }
            qsizetype start = 0;
            qsizetype end = body_.size() - 1;
            bool partial = false;
            const QByteArray range = headers.value("range");
            if (range.startsWith("bytes=")) {
                const QList<QByteArray> parts = range.mid(6).split('-');
                bool startOk = false;
                const qlonglong requestedStart = parts.value(0).toLongLong(&startOk);
                if (startOk) {
                    start = static_cast<qsizetype>(requestedStart);
                    partial = true;
                }
                if (parts.size() > 1 && !parts.at(1).isEmpty()) {
                    bool endOk = false;
                    const qlonglong requestedEnd = parts.at(1).toLongLong(&endOk);
                    if (endOk) end = static_cast<qsizetype>(requestedEnd);
                }
            }
            start = qBound<qsizetype>(0, start, body_.size());
            end = qBound<qsizetype>(start, end, body_.size() - 1);
            const QByteArray slice = body_.mid(start, end - start + 1);
            QByteArray response = partial ? "HTTP/1.1 206 Partial Content\r\n" : "HTTP/1.1 200 OK\r\n";
            response += "Content-Type: application/octet-stream\r\n";
            response += "Accept-Ranges: bytes\r\n";
            if (partial) {
                response += "Content-Range: bytes " + QByteArray::number(start) + '-'
                    + QByteArray::number(end) + '/' + QByteArray::number(body_.size()) + "\r\n";
            }
            response += "Content-Length: " + QByteArray::number(slice.size()) + "\r\n";
            response += "Connection: close\r\n\r\n";
            socket->write(response);
            socket->write(slice);
            socket->disconnectFromHost();
        });
        connect(socket, &QTcpSocket::disconnected, socket, &QObject::deleteLater);
    }

    QTcpServer server_;
    QByteArray body_;
};
