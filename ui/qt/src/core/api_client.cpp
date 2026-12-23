#include "core/api_client.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

#include <QTimeZone>

#include <chrono>
#include <utility>

namespace baander::core {

namespace {

using Headers = QList<QPair<QByteArray, QByteArray>>;

client::WallTime timeToCore(const QDateTime &time)
{
    return client::WallTime(client::milliseconds(time.toMSecsSinceEpoch()));
}

QDateTime timeToQt(client::WallTime time)
{
    return QDateTime::fromMSecsSinceEpoch(time.time_since_epoch().count(), QTimeZone::UTC);
}

std::optional<TokenPair> tokenPair(client::TokenShape shape, const QJsonObject &json, const QDateTime &now, QString *error)
{
    const auto tokens = client::tokensFromAnswer(shape, jsonToCore(json), timeToCore(now));
    if (tokens) return tokensToQt(*tokens);
    if (error != nullptr) *error = toQt(tokens.error());
    return std::nullopt;
}

client::ApiRequest requestToCore(const ApiRequest &request)
{
    client::ApiRequest converted;
    converted.method = request.method.toStdString();
    converted.path = toCore(request.path);
    converted.body = request.body.toStdString();
    converted.contentType = request.contentType.toStdString();
    converted.credentials = !request.dpop          ? client::Credentials::None
                            : request.authenticated ? client::Credentials::Member
                                                    : client::Credentials::Key;
    for (const auto &[name, value] : request.headers) converted.headers.emplace_back(name.toStdString(), value.toStdString());
    converted.inactivityTimeout = client::milliseconds(request.timeoutMs);
    converted.maximumBody = static_cast<std::size_t>(request.maximumBody);
    return converted;
}

ApiResponse responseToQt(const client::ApiAnswer &answer)
{
    ApiResponse response;
    response.ok = answer.ok();
    response.status = answer.status;
    response.body = bytesToQt(answer.body);
    response.json = QJsonDocument::fromJson(response.body);
    for (const auto &[name, value] : answer.headers) response.headers.append({bytesToQt(name), bytesToQt(value)});
    if (!response.ok) {
        response.failure = client::failureOf(answer, appLoop().wallNow());
        const bool systemReason = answer.error == client::HttpError::Unreachable && !answer.detail.empty();
        response.error = toQt(systemReason ? answer.detail : response.failure.message);
    }
    return response;
}

ApiRequest jsonRequest(QByteArray method, const QString &path, const QJsonObject &body, const Headers &headers = {})
{
    ApiRequest request;
    request.method = std::move(method);
    request.path = path;
    request.body = QJsonDocument(body).toJson(QJsonDocument::Compact);
    request.contentType = "application/json";
    request.headers = headers;
    return request;
}

} // namespace

client::Tokens tokensToCore(const TokenPair &tokens)
{
    return {
        .accessToken = toCore(tokens.accessToken),
        .refreshToken = toCore(tokens.refreshToken),
        .expiresAt = tokens.expiresAt.isValid() ? std::optional(timeToCore(tokens.expiresAt)) : std::nullopt,
        .scope = toCore(tokens.scope),
    };
}

TokenPair tokensToQt(const client::Tokens &tokens)
{
    return {
        .accessToken = toQt(tokens.accessToken),
        .refreshToken = toQt(tokens.refreshToken),
        .expiresAt = tokens.expiresAt ? timeToQt(*tokens.expiresAt) : QDateTime(),
        .scope = toQt(tokens.scope),
    };
}

QString ApiResponse::oauthError() const
{
    return json.object().value(QStringLiteral("error")).toString();
}

QString ApiResponse::oauthErrorDescription() const
{
    return json.object().value(QStringLiteral("error_description")).toString();
}

std::optional<TokenPair> tokenPairFromJson(const QJsonObject &json, const QDateTime &now, QString *error)
{
    return tokenPair(client::TokenShape::OAuth, json, now, error);
}

std::optional<TokenPair> tokenPairFromFirstPartyJson(const QJsonObject &json, const QDateTime &now, QString *error)
{
    return tokenPair(client::TokenShape::FirstParty, json, now, error);
}

ApiClient::ApiClient(QObject *parent)
    : ApiClient(nullptr, parent)
{
}

ApiClient::ApiClient(QNetworkAccessManager *manager, QObject *parent)
    : QObject(parent)
    , http_(std::make_unique<QtHttp>(manager != nullptr ? manager : new QNetworkAccessManager(this)))
    , own_(std::make_unique<client::ApiClient>(appLoop(), *http_))
    , client_(*own_)
{
    connectSignals();
}

ApiClient::ApiClient(client::ApiClient &client, QObject *parent)
    : QObject(parent)
    , client_(client)
{
    connectSignals();
}

void ApiClient::connectSignals()
{
    scope_.connect(client_.tokensChanged, [this] { emit tokensChanged(); });
    scope_.connect(client_.refreshRejected, [this](const std::string &error, const std::string &description) {
        emit refreshRejected(toQt(error), toQt(description));
    });
}

void ApiClient::setBaseUrl(const QUrl &baseUrl)
{
    client_.setServer(urlToCore(baseUrl).value_or(client::Url()));
}

QUrl ApiClient::baseUrl() const
{
    return urlToQt(client_.server());
}

void ApiClient::setClientId(const QString &clientId)
{
    client_.setOAuthClient(toCore(clientId));
}

void ApiClient::setDpopKey(std::shared_ptr<DpopKey> key)
{
    client_.setKey(std::move(key));
}

void ApiClient::setTokens(const TokenPair &tokens)
{
    client_.setTokens(tokensToCore(tokens));
}

void ApiClient::setFirstPartyRefresh(bool enabled)
{
    client_.setTokenShape(enabled ? client::TokenShape::FirstParty : client::TokenShape::OAuth);
}

void ApiClient::setDpopNonce(const QString &nonce)
{
    client_.setNonce(toCore(nonce));
}

QString ApiClient::dpopNonce() const
{
    return toQt(client_.nonce());
}

void ApiClient::send(const ApiRequest &request, Callback callback)
{
    client_.send(requestToCore(request), [callback = std::move(callback)](const client::ApiAnswer &answer) {
        callback(responseToQt(answer));
    });
}

void ApiClient::get(const QString &path, Callback callback)
{
    ApiRequest request;
    request.path = path;
    send(request, std::move(callback));
}

void ApiClient::postJson(const QString &path, const QJsonObject &body, Callback callback)
{
    send(jsonRequest("POST", path, body), std::move(callback));
}

void ApiClient::postJson(const QString &path, const QJsonObject &body, const Headers &headers, Callback callback)
{
    send(jsonRequest("POST", path, body, headers), std::move(callback));
}

void ApiClient::putJson(const QString &path, const QJsonObject &body, Callback callback)
{
    send(jsonRequest("PUT", path, body), std::move(callback));
}

void ApiClient::checkLive(std::function<void(bool live)> done)
{
    client_.checkLive(std::move(done));
}

void ApiClient::tokenRequest(const QJsonObject &parameters, Callback callback)
{
    client_.requestToken(jsonToCore(parameters), [callback = std::move(callback)](const client::ApiAnswer &answer) {
        callback(responseToQt(answer));
    });
}

} // namespace baander::core
