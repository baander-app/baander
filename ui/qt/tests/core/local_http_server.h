#pragma once

#include <QDateTime>
#include <QDebug>

#include <QByteArray>
#include <QHash>
#include <QHostAddress>
#include <QList>
#include <QObject>
#include <QTcpServer>
#include <QTcpSocket>
#include <QTimer>
#include <QUrl>

#include <functional>
#include <memory>

/** Minimal in-process HTTP/1.1 server for the API client tests; closes each connection after one answer. */
class LocalHttpServer : public QObject
{
public:
    struct Request {
        QByteArray method;
        QByteArray target;
        QByteArray path;
        QHash<QByteArray, QByteArray> headers;
        QByteArray body;
    };

    struct Response {
        int status = 200;
        QList<QPair<QByteArray, QByteArray>> headers;
        QByteArray body;
        int delayMs = 0;
    };

    using Handler = std::function<Response(const Request &)>;

    explicit LocalHttpServer(QObject *parent = nullptr)
        : LocalHttpServer(0, parent)
    {
    }

    LocalHttpServer(quint16 port, QObject *parent = nullptr)
        : QObject(parent)
    {
        connect(&server_, &QTcpServer::newConnection, this, &LocalHttpServer::acceptConnections);
        if (!server_.listen(QHostAddress::LocalHost, port)) {
            qFatal("Could not listen on a local port for the HTTP test server.");
        }
    }

    quint16 port() const { return server_.serverPort(); }

    QUrl baseUrl() const
    {
        return QUrl(QStringLiteral("http://127.0.0.1:%1").arg(server_.serverPort()));
    }

    void setHandler(Handler handler) { handler_ = std::move(handler); }
    const QList<Request> &requests() const { return requests_; }

private:
    static QByteArray reasonPhrase(int status)
    {
        switch (status) {
        case 200:
            return "OK";
        case 204:
            return "No Content";
        case 400:
            return "Bad Request";
        case 401:
            return "Unauthorized";
        case 403:
            return "Forbidden";
        case 404:
            return "Not Found";
        case 500:
            return "Internal Server Error";
        default:
            return "Status";
        }
    }

    void acceptConnections()
    {
        while (QTcpSocket *socket = server_.nextPendingConnection()) {
            auto buffer = std::make_shared<QByteArray>();
            auto handled = std::make_shared<bool>(false);
            connect(socket, &QTcpSocket::readyRead, this, [this, socket, buffer, handled]() {
                if (*handled) return;
                buffer->append(socket->readAll());
                const qsizetype headerEnd = buffer->indexOf("\r\n\r\n");
                if (headerEnd < 0) return;
                const QList<QByteArray> lines = buffer->left(headerEnd).split('\n');
                if (lines.isEmpty()) return;
                const QList<QByteArray> requestLine = lines.first().trimmed().split(' ');
                if (requestLine.size() < 2) return;

                Request request;
                request.method = requestLine.at(0).toUpper();
                request.target = requestLine.at(1);
                const qsizetype queryIndex = request.target.indexOf('?');
                request.path = queryIndex >= 0 ? request.target.left(queryIndex) : request.target;
                for (int i = 1; i < lines.size(); ++i) {
                    const QByteArray line = lines.at(i).trimmed();
                    const qsizetype colon = line.indexOf(':');
                    if (colon <= 0) continue;
                    request.headers.insert(line.left(colon).trimmed().toLower(), line.mid(colon + 1).trimmed());
                }
                qsizetype contentLength = 0;
                bool lengthOk = false;
                const qlonglong parsedLength = request.headers.value("content-length").toLongLong(&lengthOk);
                if (lengthOk) contentLength = static_cast<qsizetype>(parsedLength);
                const qsizetype bodyStart = headerEnd + 4;
                if (buffer->size() < bodyStart + contentLength) return;
                request.body = buffer->mid(bodyStart, contentLength);
                *handled = true;
                requests_.append(request);
                qInfo().noquote() << QDateTime::currentDateTime().toString("mm:ss.zzz") << request.method << request.path << request.body.left(160);

                Response response = handler_ ? handler_(request) : Response{};
                bool hasLength = false;
                bool hasConnection = false;
                for (const auto &header : response.headers) {
                    if (header.first.compare("Content-Length", Qt::CaseInsensitive) == 0) hasLength = true;
                    if (header.first.compare("Connection", Qt::CaseInsensitive) == 0) hasConnection = true;
                }
                if (!hasLength) response.headers.append({QByteArrayLiteral("Content-Length"), QByteArray::number(response.body.size())});
                if (!hasConnection) response.headers.append({QByteArrayLiteral("Connection"), QByteArrayLiteral("close")});

                QByteArray raw = "HTTP/1.1 " + QByteArray::number(response.status) + ' ' + reasonPhrase(response.status) + "\r\n";
                for (const auto &header : response.headers) {
                    raw += header.first + ": " + header.second + "\r\n";
                }
                raw += "\r\n";
                raw += response.body;
                const auto send = [socket, raw] {
                    socket->write(raw);
                    socket->disconnectFromHost();
                };
                if (response.delayMs > 0) QTimer::singleShot(response.delayMs, socket, send);
                else send();
            });
            connect(socket, &QTcpSocket::disconnected, socket, &QObject::deleteLater);
        }
    }

    QTcpServer server_;
    Handler handler_;
    QList<Request> requests_;
};
