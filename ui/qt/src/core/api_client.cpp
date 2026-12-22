#include "core/api_client.h"

#include <QJsonParseError>
#include <QList>
#include <QNetworkReply>
#include <QNetworkRequest>

#include <utility>

namespace baander::core {

namespace {

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

QByteArray headerValue(const QNetworkReply *reply, const QByteArray &name)
{
    for (const auto &pair : reply->rawHeaderPairs()) {
        if (pair.first.compare(name, Qt::CaseInsensitive) == 0) return pair.second;
    }
    return {};
}

bool isSuccess(const QNetworkReply *reply)
{
    const int status = reply->attribute(QNetworkRequest::HttpStatusCodeAttribute).toInt();
    return status >= 200 && status < 300;
}

QString accountChanged()
{
    return QStringLiteral("The signed-in account changed before the request was sent.");
}

ApiResponse clientError(const QString &message)
{
    ApiResponse response;
    response.ok = false;
    response.status = 0;
    response.error = message;
    return response;
}

} // namespace

struct ApiClient::RequestState {
    ApiRequest request;
    QUrl url;
    Callback callback;
    /** The key of the account that made the request; every sign-in has its own. */
    std::shared_ptr<DpopKey> key;
    bool tokenEndpoint = false;
    bool nonceRetried = false;
    bool refreshRetried = false;
    QString usedAccessToken;
    bool streaming = false;
    QPointer<ApiStream> stream;
};

ApiStream::~ApiStream()
{
    // abort() finishes the reply synchronously.
    disconnect();
    if (reply_) reply_->abort();
}

QString ApiResponse::oauthError() const
{
    if (!json.isObject()) return {};
    return json.object().value(QStringLiteral("error")).toString();
}

QString ApiResponse::oauthErrorDescription() const
{
    if (!json.isObject()) return {};
    return json.object().value(QStringLiteral("error_description")).toString();
}

std::optional<TokenPair> tokenPairFromFirstPartyJson(const QJsonObject &json, const QDateTime &now,
                                                     const QString &previousRefreshToken, QString *error)
{
    QJsonObject data = json.value(QStringLiteral("data")).toObject();
    if (data.isEmpty()) data = json;
    const QString accessToken = data.value(QStringLiteral("accessToken")).toString();
    if (accessToken.isEmpty()) {
        setError(error, QStringLiteral("The token response has no accessToken."));
        return std::nullopt;
    }
    if (!data.value(QStringLiteral("expiresIn")).isDouble()) {
        setError(error, QStringLiteral("The token response has no expiresIn."));
        return std::nullopt;
    }
    const int expiresIn = data.value(QStringLiteral("expiresIn")).toInt();
    if (expiresIn <= 0) {
        setError(error, QStringLiteral("The token response has an invalid expiresIn."));
        return std::nullopt;
    }
    QString refreshToken = data.value(QStringLiteral("refreshToken")).toString();
    if (refreshToken.isEmpty()) refreshToken = previousRefreshToken;

    TokenPair pair;
    pair.accessToken = accessToken;
    pair.refreshToken = refreshToken;
    pair.expiresAt = now.addSecs(expiresIn);
    pair.scope = data.value(QStringLiteral("scope")).toString();
    return pair;
}

std::optional<TokenPair> tokenPairFromJson(const QJsonObject &json, const QDateTime &now,
                                           const QString &previousRefreshToken, QString *error)
{
    const QString accessToken = json.value(QStringLiteral("access_token")).toString();
    if (accessToken.isEmpty()) {
        setError(error, QStringLiteral("The token response has no access_token."));
        return std::nullopt;
    }
    if (!json.value(QStringLiteral("expires_in")).isDouble()) {
        setError(error, QStringLiteral("The token response has no expires_in."));
        return std::nullopt;
    }
    const int expiresIn = json.value(QStringLiteral("expires_in")).toInt();
    if (expiresIn <= 0) {
        setError(error, QStringLiteral("The token response has an invalid expires_in."));
        return std::nullopt;
    }
    QString refreshToken = json.value(QStringLiteral("refresh_token")).toString();
    if (refreshToken.isEmpty()) refreshToken = previousRefreshToken;

    TokenPair pair;
    pair.accessToken = accessToken;
    pair.refreshToken = refreshToken;
    pair.expiresAt = now.addSecs(expiresIn);
    pair.scope = json.value(QStringLiteral("scope")).toString();
    return pair;
}

ApiClient::ApiClient(QObject *parent)
    : QObject(parent)
    , manager_(new QNetworkAccessManager(this))
    , clock_([] { return QDateTime::currentDateTimeUtc(); })
{
}

ApiClient::ApiClient(QNetworkAccessManager *manager, QObject *parent)
    : QObject(parent)
    , manager_(manager != nullptr ? manager : new QNetworkAccessManager(this))
    , clock_([] { return QDateTime::currentDateTimeUtc(); })
{
}

ApiClient::~ApiClient() = default;

void ApiClient::setBaseUrl(const QUrl &baseUrl)
{
    baseUrl_ = baseUrl;
}

QUrl ApiClient::baseUrl() const
{
    return baseUrl_;
}

void ApiClient::setClientId(const QString &clientId)
{
    clientId_ = clientId;
}

QString ApiClient::clientId() const
{
    return clientId_;
}

void ApiClient::setDpopKey(std::shared_ptr<DpopKey> key)
{
    if (key_ == key) return;
    key_ = std::move(key);
    // The refresh in flight is the earlier account's, and its answer is ignored.
    refreshInFlight_ = false;
    QMetaObject::invokeMethod(this, [waiters = std::exchange(refreshWaiters_, {})] {
        for (const RefreshDone &waiter : waiters) waiter(false, clientError(accountChanged()));
    }, Qt::QueuedConnection);
}

std::shared_ptr<DpopKey> ApiClient::dpopKey() const
{
    return key_;
}

void ApiClient::setTokens(const TokenPair &tokens)
{
    tokens_ = tokens;
}

const TokenPair &ApiClient::tokens() const
{
    return tokens_;
}

void ApiClient::setRefreshLeewaySeconds(int seconds)
{
    refreshLeewaySeconds_ = seconds;
}

int ApiClient::refreshLeewaySeconds() const
{
    return refreshLeewaySeconds_;
}

void ApiClient::setFirstPartyRefresh(bool enabled)
{
    firstPartyRefresh_ = enabled;
}

bool ApiClient::firstPartyRefresh() const
{
    return firstPartyRefresh_;
}

void ApiClient::setClock(std::function<QDateTime()> clock)
{
    clock_ = clock ? std::move(clock) : std::function<QDateTime()>([] { return QDateTime::currentDateTimeUtc(); });
}

void ApiClient::setDpopNonce(const QString &nonce)
{
    nonce_ = nonce;
}

QString ApiClient::dpopNonce() const
{
    return nonce_;
}

QUrl ApiClient::resolveUrl(const QString &path) const
{
    const QUrl url(path);
    if (!url.isRelative()) return url;
    return baseUrl_.resolved(url);
}

bool ApiClient::tokensNeedRefresh() const
{
    if (tokens_.refreshToken.isEmpty()) return false;
    if (tokens_.accessToken.isEmpty() || !tokens_.expiresAt.isValid()) return true;
    const QDateTime now = clock_ ? clock_() : QDateTime::currentDateTimeUtc();
    return tokens_.expiresAt <= now.addSecs(refreshLeewaySeconds_);
}

std::shared_ptr<ApiClient::RequestState> ApiClient::prepare(const ApiRequest &request, Callback callback) const
{
    auto state = std::make_shared<RequestState>();
    state->request = request;
    state->url = resolveUrl(request.path);
    state->callback = std::move(callback);
    state->key = key_;
    return state;
}

void ApiClient::send(const ApiRequest &request, Callback callback)
{
    dispatch(prepare(request, std::move(callback)));
}

void ApiClient::dispatch(const std::shared_ptr<RequestState> &state)
{
    const ApiRequest &request = state->request;
    if (request.authenticated && tokens_.accessToken.isEmpty() && tokens_.refreshToken.isEmpty()) {
        state->callback(clientError(QStringLiteral("No signed-in member credentials.")));
        return;
    }
    if (request.authenticated && tokensNeedRefresh()) {
        requestRefresh([this, state](bool ok, const ApiResponse &errorResponse) {
            if (!ok) {
                state->callback(errorResponse);
                return;
            }
            startRequest(state);
        });
        return;
    }
    startRequest(state);
}

void ApiClient::get(const QString &path, Callback callback)
{
    ApiRequest request;
    request.method = "GET";
    request.path = path;
    send(request, std::move(callback));
}

void ApiClient::postJson(const QString &path, const QJsonObject &body, Callback callback)
{
    postJson(path, body, {}, std::move(callback));
}

void ApiClient::postJson(const QString &path, const QJsonObject &body,
                         const QList<QPair<QByteArray, QByteArray>> &headers, Callback callback)
{
    ApiRequest request;
    request.method = "POST";
    request.path = path;
    request.body = QJsonDocument(body).toJson(QJsonDocument::Compact);
    request.contentType = "application/json";
    request.headers = headers;
    send(request, std::move(callback));
}

void ApiClient::putJson(const QString &path, const QJsonObject &body, Callback callback)
{
    ApiRequest request;
    request.method = "PUT";
    request.path = path;
    request.body = QJsonDocument(body).toJson(QJsonDocument::Compact);
    request.contentType = "application/json";
    send(request, std::move(callback));
}

void ApiClient::checkLive(std::function<void(bool live)> done)
{
    ApiRequest request;
    request.path = QStringLiteral("/live");
    request.authenticated = false;
    request.dpop = false;
    request.timeoutMs = 5000;
    send(request, [done = std::move(done)](const ApiResponse &response) {
        done(response.ok && !response.json.object().value(QStringLiteral("draining")).toBool());
    });
}

std::unique_ptr<ApiStream> ApiClient::stream(const QString &path)
{
    std::unique_ptr<ApiStream> stream(new ApiStream);
    ApiRequest request;
    request.path = path;
    request.headers = {{"Accept", "*/*"}};
    const auto state = prepare(request, [target = QPointer<ApiStream>(stream.get())](const ApiResponse &response) {
        if (target) emit target->finished(response);
    });
    state->streaming = true;
    state->stream = stream.get();
    QMetaObject::invokeMethod(this, [this, state] { dispatch(state); }, Qt::QueuedConnection);
    return stream;
}

void ApiClient::tokenRequest(const QJsonObject &parameters, Callback callback)
{
    ApiRequest request;
    request.method = "POST";
    request.path = QStringLiteral("/api/oauth/token");
    request.body = QJsonDocument(parameters).toJson(QJsonDocument::Compact);
    request.contentType = "application/json";
    request.authenticated = false;
    request.dpop = true;
    const auto state = prepare(request, std::move(callback));
    state->tokenEndpoint = true;
    startRequest(state);
}

void ApiClient::startRequest(const std::shared_ptr<RequestState> &state)
{
    if (state->streaming && !state->stream) return;
    if (state->request.dpop && state->key != key_) {
        state->callback(clientError(accountChanged()));
        return;
    }
    if (state->request.dpop && !key_) {
        state->callback(clientError(QStringLiteral("No DPoP key is loaded.")));
        return;
    }

    QNetworkRequest networkRequest(state->url);
    networkRequest.setRawHeader("Accept", "application/json");
    for (const auto &header : state->request.headers) {
        networkRequest.setRawHeader(header.first, header.second);
    }
    networkRequest.setTransferTimeout(state->request.timeoutMs);
    if (!state->request.contentType.isEmpty()) {
        networkRequest.setHeader(QNetworkRequest::ContentTypeHeader,
                                 QString::fromLatin1(state->request.contentType));
    }

    const QString accessToken = state->request.authenticated ? tokens_.accessToken : QString();
    state->usedAccessToken = accessToken;
    if (state->request.dpop) {
        DpopProofOptions options;
        if (state->request.authenticated) options.accessToken = accessToken;
        options.nonce = nonce_;
        QString error;
        const QString proof = buildDpopProof(*key_, state->request.method, state->url, options, &error);
        if (proof.isEmpty()) {
            state->callback(clientError(error.isEmpty() ? QStringLiteral("Could not build a DPoP proof.") : error));
            return;
        }
        networkRequest.setRawHeader("DPoP", proof.toUtf8());
        if (!accessToken.isEmpty()) {
            networkRequest.setRawHeader("Authorization", QByteArrayLiteral("DPoP ") + accessToken.toUtf8());
        }
    }

    QNetworkReply *reply = manager_->sendCustomRequest(networkRequest, state->request.method, state->request.body);
    if (state->streaming) {
        state->stream->reply_ = reply;
        connect(reply, &QNetworkReply::readyRead, state->stream, [reply, stream = state->stream] {
            if (isSuccess(reply)) emit stream->received(reply->readAll());
        });
    }
    connect(reply, &QNetworkReply::finished, this, [this, reply, state]() { handleReply(state, reply); });
}

void ApiClient::handleReply(const std::shared_ptr<RequestState> &state, QNetworkReply *reply)
{
    const int status = reply->attribute(QNetworkRequest::HttpStatusCodeAttribute).toInt();
    const int networkError = static_cast<int>(reply->error());
    const QString networkErrorString = reply->error() == QNetworkReply::NoError ? QString() : reply->errorString();
    QByteArray body = reply->readAll();
    if (state->streaming && isSuccess(reply)) {
        if (state->stream && !body.isEmpty()) emit state->stream->received(body);
        body.clear();
    }
    const QByteArray nextNonce = headerValue(reply, "DPoP-Nonce");
    const QList<QPair<QByteArray, QByteArray>> headers = reply->rawHeaderPairs();
    reply->deleteLater();

    if (!nextNonce.isEmpty()) nonce_ = QString::fromLatin1(nextNonce);

    ApiResponse response;
    response.status = status;
    response.body = body;
    response.networkError = networkError;
    response.error = networkErrorString;
    response.headers = headers;
    if (!body.isEmpty()) {
        QJsonParseError parseError{};
        response.json = QJsonDocument::fromJson(body, &parseError);
        if (parseError.error != QJsonParseError::NoError) response.json = QJsonDocument();
    }
    response.ok = networkError == static_cast<int>(QNetworkReply::NoError) && status >= 200 && status < 300;

    const bool challenged = response.status == 400 && response.oauthError() == QStringLiteral("use_dpop_nonce");
    if (challenged && !state->nonceRetried && !nextNonce.isEmpty()) {
        state->nonceRetried = true;
        startRequest(state);
        return;
    }

    if (state->tokenEndpoint) {
        state->callback(response);
        return;
    }

    if (state->request.authenticated && state->request.dpop && status == 401 && !state->refreshRetried) {
        if (!tokens_.accessToken.isEmpty() && tokens_.accessToken != state->usedAccessToken) {
            state->refreshRetried = true;
            startRequest(state);
            return;
        }
        if (!tokens_.refreshToken.isEmpty()) {
            state->refreshRetried = true;
            requestRefresh([this, state, response](bool ok, const ApiResponse &errorResponse) {
                if (!ok) {
                    state->callback(errorResponse);
                    return;
                }
                startRequest(state);
            });
            return;
        }
    }

    state->callback(response);
}

void ApiClient::requestRefresh(RefreshDone done)
{
    if (refreshInFlight_) {
        refreshWaiters_.append(std::move(done));
        return;
    }
    if (tokens_.refreshToken.isEmpty() || !key_) {
        done(false, clientError(QStringLiteral("No refresh token or DPoP key is available.")));
        return;
    }

    refreshInFlight_ = true;
    refreshWaiters_.append(std::move(done));

    const auto finish = [this, key = key_](const ApiResponse &response) {
        if (key != key_) return;
        ApiResponse result = response;
        bool ok = false;
        if (response.ok) {
            const QDateTime now = clock_ ? clock_() : QDateTime::currentDateTimeUtc();
            QString parseError;
            const auto pair = firstPartyRefresh_
                                  ? tokenPairFromFirstPartyJson(response.json.object(), now,
                                                                tokens_.refreshToken, &parseError)
                                  : tokenPairFromJson(response.json.object(), now,
                                                      tokens_.refreshToken, &parseError);
            if (pair) {
                tokens_ = *pair;
                ok = true;
                emit tokensChanged();
            } else {
                result.ok = false;
                result.error = parseError;
            }
        } else {
            const QString oauthError = response.oauthError();
            const bool rejected = firstPartyRefresh_
                                      ? (response.status == 401
                                         || (response.status == 400 && !oauthError.isEmpty()
                                             && oauthError != QStringLiteral("use_dpop_nonce")))
                                      : (oauthError == QStringLiteral("invalid_grant")
                                         || oauthError == QStringLiteral("invalid_client")
                                         || oauthError == QStringLiteral("unauthorized_client"));
            if (rejected) {
                const QJsonObject root = response.json.object();
                const QJsonObject projectError = root.value(QStringLiteral("error")).toObject();
                const QString description = !response.oauthErrorDescription().isEmpty()
                                                ? response.oauthErrorDescription()
                                                : projectError.value(QStringLiteral("message")).toString();
                emit refreshRejected(firstPartyRefresh_
                                         ? QStringLiteral("refresh_rejected")
                                         : oauthError,
                                     description);
            }
            if (result.error.isEmpty()) {
                const QJsonObject root = response.json.object();
                const QJsonObject projectError = root.value(QStringLiteral("error")).toObject();
                result.error = !response.oauthErrorDescription().isEmpty()
                                   ? response.oauthErrorDescription()
                                   : !projectError.value(QStringLiteral("message")).toString().isEmpty()
                                         ? projectError.value(QStringLiteral("message")).toString()
                                         : !oauthError.isEmpty()
                                               ? oauthError
                                               : QStringLiteral("The refresh request failed.");
            }
        }

        refreshInFlight_ = false;
        const QList<RefreshDone> waiters = std::move(refreshWaiters_);
        refreshWaiters_.clear();
        for (const RefreshDone &waiter : waiters) waiter(ok, result);
    };

    if (firstPartyRefresh_) {
        ApiRequest request;
        request.method = "POST";
        request.path = QStringLiteral("/api/auth/refresh");
        request.body = QJsonDocument(QJsonObject{
            {QStringLiteral("refreshToken"), tokens_.refreshToken},
        }).toJson(QJsonDocument::Compact);
        request.contentType = "application/json";
        request.authenticated = false;
        request.dpop = true;

        startRequest(prepare(request, finish));
        return;
    }

    QJsonObject parameters{
        {QStringLiteral("grant_type"), QStringLiteral("refresh_token")},
        {QStringLiteral("refresh_token"), tokens_.refreshToken},
    };
    if (!clientId_.isEmpty()) parameters.insert(QStringLiteral("client_id"), clientId_);
    tokenRequest(parameters, finish);
}

} // namespace baander::core
