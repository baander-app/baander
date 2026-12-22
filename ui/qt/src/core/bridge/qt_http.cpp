#include "core/bridge/qt_http.h"

#include "core/bridge/convert.h"

#include <QNetworkReply>
#include <QNetworkRequest>
#include <QObject>

#include <optional>
#include <utility>

namespace baander::core {

namespace {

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

/** Reports one reply to the core. It lives as long as the reply. */
class Transfer : public QObject
{
public:
    Transfer(QNetworkReply *reply, const client::HttpRequest &request, client::HttpHandlers handlers)
        : QObject(reply)
        , reply_(reply)
        , handlers_(std::move(handlers))
        , sink_(std::dynamic_pointer_cast<QtHttpSink>(request.sink))
        , maximumBody_(static_cast<qint64>(request.maximumBody))
        , followsRedirects_(request.followRedirects)
    {
        if (!sink_) place_ = client::HttpBody::Memory;
        connect(reply_, &QNetworkReply::metaDataChanged, this, &Transfer::readHead);
        connect(reply_, &QNetworkReply::readyRead, this, &Transfer::readBody);
        connect(reply_, &QNetworkReply::finished, this, &Transfer::finish);
    }

    void receive(client::HttpBody place)
    {
        place_ = place;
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
            const QByteArray bytes = reply_->readAll();
            if (!bytes.isEmpty()) sink_->write(bytes);
        } else if (place_ == client::HttpBody::Memory && maximumBody_ > 0 && reply_->bytesAvailable() > maximumBody_) {
            end({.error = client::HttpError::TooLarge, .detail = {}, .body = {}});
        }
    }

    void finish()
    {
        readBody();
        if (ended_ || (headRead_ && !place_)) return;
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
    QNetworkReply *reply = manager_->sendCustomRequest(networkRequest(request), bytesToQt(request.method), bytesToQt(request.body));
    return std::make_unique<Call>(new Transfer(reply, request, std::move(handlers)));
}

} // namespace baander::core
