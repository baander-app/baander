#include "core/bridge/qt_http.h"

#include "core/bridge/convert.h"

#include <QNetworkReply>
#include <QNetworkRequest>
#include <QObject>

#include <chrono>
#include <optional>
#include <utility>

namespace baander::core {

namespace {

using namespace std::chrono_literals;

/** A server allows about a hundred on one connection, but it does not work on so many at once. */
constexpr std::size_t kHttp2Streams = 20;

int statusOf(const QNetworkReply &reply)
{
    return reply.attribute(QNetworkRequest::HttpStatusCodeAttribute).toInt();
}

client::HttpError errorOf(const QNetworkReply &reply)
{
    const auto error = reply.error();
    const int status = statusOf(reply);
    // Nothing but the transfer timeout cancels a reply that still reports to its transfer.
    if (error == QNetworkReply::OperationCanceledError || error == QNetworkReply::TimeoutError) return client::HttpError::TimedOut;
    if (status == 0) return client::HttpError::Unreachable;
    if (error == QNetworkReply::NoError) return client::HttpError::None;
    // Qt also reports a refusal of the server as an error, though its answer arrived whole.
    if (error < QNetworkReply::ContentAccessDenied) return client::HttpError::Interrupted;
    return status < 400 ? client::HttpError::Invalid : client::HttpError::None;
}

QNetworkRequest networkRequest(const client::HttpRequest &request)
{
    QNetworkRequest network(urlToQt(request.url));
    network.setAttribute(QNetworkRequest::RedirectPolicyAttribute,
                         request.followRedirects ? QNetworkRequest::NoLessSafeRedirectPolicy
                                                 : QNetworkRequest::ManualRedirectPolicy);
    network.setTransferTimeout(request.inactivityTimeout);
    for (const auto &[name, value] : request.headers) network.setRawHeader(bytesToQt(name), bytesToQt(value));
    return network;
}

/** For a body that a QtHttpBlockSink takes, which can be long and slow. */
void prepareForBlocks(QNetworkRequest &network)
{
    // The limit of the read buffer holds the server back only over HTTP/1.1, where the connection carries one body.
    network.setAttribute(QNetworkRequest::Http2AllowedAttribute, false);
    // Without keep-alive probes a peer that vanished, as after a suspend, leaves the transfer waiting forever.
    network.setTcpKeepAliveIdleTimeBeforeProbes(30s);
    network.setTcpKeepAliveIntervalBetweenProbes(10s);
    network.setTcpKeepAliveProbeCount(3);
    // Cookies are credentials, and the core has named none.
    network.setAttribute(QNetworkRequest::CookieLoadControlAttribute, QNetworkRequest::Manual);
    network.setAttribute(QNetworkRequest::CookieSaveControlAttribute, QNetworkRequest::Manual);
}

/** Reports one reply to the core. It lives as long as the reply. */
class Transfer : public QObject
{
public:
    Transfer(QNetworkReply *reply, const client::HttpRequest &request, client::HttpHandlers handlers)
        : QObject(reply)
        , reply_(reply)
        , handlers_(std::move(handlers))
        , sink_(std::dynamic_pointer_cast<QtHttpSink>(request.sink))
        , blockSink_(std::dynamic_pointer_cast<QtHttpBlockSink>(request.sink))
        , maximumBody_(static_cast<qint64>(request.maximumBody))
        , followsRedirects_(request.followRedirects)
    {
        if (!sink_ && !blockSink_) place_ = client::HttpBody::Memory;
        if (blockSink_) reply_->setReadBufferSize(kHttpBlockBytes);
        connect(reply_, &QNetworkReply::metaDataChanged, this, &Transfer::readHead);
        connect(reply_, &QNetworkReply::readyRead, this, &Transfer::readBody);
        connect(reply_, &QNetworkReply::finished, this, &Transfer::finish);
    }

    void receive(client::HttpBody place)
    {
        place_ = place;
        if (place == client::HttpBody::Memory) reply_->setReadBufferSize(0);
        if (reply_->isFinished()) finish();
        else readBody();
    }

    /** Ends the transfer without another call of a handler, also from inside one. */
    void abandon()
    {
        ended_ = true;
        reply_->disconnect(this);
        reply_->abort();
        reply_->deleteLater();
    }

private:
    void readHead()
    {
        const int status = statusOf(*reply_);
        const bool redirected = followsRedirects_ && status >= 300 && status < 400 && status != 304;
        if (headRead_ || ended_ || status == 0 || (redirected && !reply_->isFinished())) return;
        headRead_ = true;
        client::HttpHead head{.status = status, .headers = {}};
        for (const auto &[name, value] : reply_->rawHeaderPairs()) head.headers.emplace_back(name.toStdString(), value.toStdString());
        handlers_.head(head);
    }

    void readBody()
    {
        readHead();
        if (ended_ || !headRead_) return;
        if (place_ == client::HttpBody::Sink) {
            if (blockSink_) return writeBlock();
            const QByteArray bytes = reply_->readAll();
            if (bytes.isEmpty()) return;
            sink_->write(bytes);
            if (handlers_.stored) handlers_.stored(static_cast<std::size_t>(bytes.size()));
        } else if (place_ == client::HttpBody::Memory && maximumBody_ > 0 && reply_->bytesAvailable() > maximumBody_) {
            end({.error = client::HttpError::TooLarge, .detail = {}, .body = {}});
        }
    }

    void writeBlock()
    {
        if (writing_) return;
        const QByteArray block = reply_->read(kHttpBlockBytes);
        if (block.isEmpty()) return;
        writing_ = true;
        blockSink_->write(block, [transfer = QPointer(this), bytes = block.size()](bool stored) {
            if (transfer && !transfer->ended_) transfer->wrote(bytes, stored);
        });
    }

    void wrote(qsizetype bytes, bool stored)
    {
        writing_ = false;
        if (!stored) return end({.error = client::HttpError::NotStored, .detail = {}, .body = {}});
        if (handlers_.stored) handlers_.stored(static_cast<std::size_t>(bytes));
        if (ended_) return;
        if (reply_->isFinished()) finish();
        else readBody();
    }

    void finish()
    {
        readBody();
        if (ended_ || writing_ || (headRead_ && !place_)) return;
        const client::HttpError error = errorOf(*reply_);
        client::HttpResult result{.error = error, .detail = {}, .body = {}};
        if (error != client::HttpError::None && error != client::HttpError::TimedOut) result.detail = toCore(reply_->errorString());
        if (place_ == client::HttpBody::Memory) result.body = bytesToCore(reply_->readAll());
        end(std::move(result));
    }

    void end(client::HttpResult result)
    {
        abandon();
        handlers_.done(std::move(result));
    }

    QNetworkReply *reply_;
    client::HttpHandlers handlers_;
    std::shared_ptr<QtHttpSink> sink_;
    std::shared_ptr<QtHttpBlockSink> blockSink_;
    /** Whether the block sink still has a block. */
    bool writing_ = false;
    /** Unknown until the core has seen the head of a request with a sink. */
    std::optional<client::HttpBody> place_;
    qint64 maximumBody_;
    bool followsRedirects_;
    bool headRead_ = false;
    bool ended_ = false;
};

class Call final : public client::HttpCall
{
public:
    explicit Call(Transfer *transfer) : transfer_(transfer) {}
    ~Call() override
    {
        if (transfer_) transfer_->abandon();
    }

    void receive(client::HttpBody place) override
    {
        if (transfer_) transfer_->receive(place);
    }

private:
    QPointer<Transfer> transfer_;
};

} // namespace

std::unique_ptr<client::HttpCall> QtHttp::start(client::HttpRequest request, client::HttpHandlers handlers)
{
    if (!manager_) return std::make_unique<Call>(nullptr);
    QNetworkRequest network = networkRequest(request);
    const QByteArray method = bytesToQt(request.method);
    const bool blocks = std::dynamic_pointer_cast<QtHttpBlockSink>(request.sink) != nullptr;
    if (blocks) prepareForBlocks(network);
    // With a body, even an empty one, Qt sends the request later and misses a limit of the read buffer set before that.
    QNetworkReply *reply = blocks && request.body.empty()
        ? manager_->sendCustomRequest(network, method, static_cast<QIODevice *>(nullptr))
        : manager_->sendCustomRequest(network, method, bytesToQt(request.body));
    QObject::connect(reply, &QNetworkReply::metaDataChanged, reply, [reply, connections = connections_] {
        if (reply->attribute(QNetworkRequest::Http2WasUsedAttribute).toBool()) *connections = kHttp2Streams;
    });
    return std::make_unique<Call>(new Transfer(reply, request, std::move(handlers)));
}

} // namespace baander::core
