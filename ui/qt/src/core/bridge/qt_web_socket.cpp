#include "core/bridge/qt_web_socket.h"

#include "core/bridge/convert.h"

#include <QObject>
#include <QPointer>
#include <QScopedValueRollback>
#include <QWebSocket>

#include <utility>

namespace baander::core {

namespace {

/** Reports one socket to the core. It lives as long as the socket. */
class Link : public QObject
{
public:
    Link(QWebSocket *socket, client::WebSocketHandlers handlers)
        : QObject(socket)
        , socket_(socket)
        , handlers_(std::move(handlers))
    {
        connect(socket_, &QWebSocket::connected, this, [this] {
            opened_ = true;
            handlers_.opened();
        });
        connect(socket_, &QWebSocket::textMessageReceived, this, [this](const QString &text) { handlers_.received(toCore(text)); });
        connect(socket_, &QWebSocket::errorOccurred, this, [this] {
            broken_ = true;
            // An open socket also reports that it has disconnected.
            if (!opened_) reportEnd();
        });
        connect(socket_, &QWebSocket::disconnected, this, &Link::reportEnd);
    }

    void open(const QUrl &url)
    {
        const QScopedValueRollback calling(calledByCore_, true);
        socket_->open(url);
    }

    bool send(std::string_view text)
    {
        const QScopedValueRollback calling(calledByCore_, true);
        return !ended_ && opened_ && socket_->sendTextMessage(toQt(text)) == static_cast<qint64>(text.size());
    }

    /** Ends the connection without another call of a handler, also from inside one. */
    void abandon()
    {
        if (ended_) return;
        release();
        socket_->abort();
    }

private:
    /** A socket reports an address it cannot use inside open(), where no handler may run. */
    void reportEnd()
    {
        if (calledByCore_) QMetaObject::invokeMethod(this, &Link::end, Qt::QueuedConnection);
        else end();
    }

    void end()
    {
        if (ended_) return;
        // A message over the limit makes the socket close with this code, without an error.
        const bool tooLarge = socket_->closeCode() == QWebSocketProtocol::CloseCodeTooMuchData;
        const bool failed = !opened_ || broken_ || tooLarge;
        const QString said = socket_->closeReason();
        client::WebSocketEnd how{.failed = failed, .reason = toCore(failed && said.isEmpty() ? socket_->errorString() : said)};
        release();
        handlers_.ended(std::move(how));
    }

    void release()
    {
        ended_ = true;
        socket_->disconnect(this);
        socket_->deleteLater();
    }

    QWebSocket *socket_;
    client::WebSocketHandlers handlers_;
    bool opened_ = false;
    bool broken_ = false;
    bool ended_ = false;
    bool calledByCore_ = false;
};

class Connection final : public client::WebSocketConnection
{
public:
    explicit Connection(Link *link) : link_(link) {}
    ~Connection() override
    {
        if (link_) link_->abandon();
    }

    bool send(std::string_view text) override { return link_ && link_->send(text); }

private:
    QPointer<Link> link_;
};

} // namespace

std::unique_ptr<client::WebSocketConnection> QtWebSocket::open(client::WebSocketRequest request, client::WebSocketHandlers handlers)
{
    auto *socket = new QWebSocket(toQt(request.origin));
    if (request.maximumMessage > 0) socket->setMaxAllowedIncomingMessageSize(request.maximumMessage);
    auto *link = new Link(socket, std::move(handlers));
    link->open(urlToQt(request.url));
    return std::make_unique<Connection>(link);
}

} // namespace baander::core
