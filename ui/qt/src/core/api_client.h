#pragma once

#include "core/dpop_proof.h"
#include "core/key_store.h"

#include <QDateTime>
#include <QJsonDocument>
#include <QJsonObject>
#include <QNetworkAccessManager>
#include <QObject>
#include <QList>
#include <QPair>
#include <QPointer>
#include <QString>
#include <QUrl>

#include <functional>
#include <memory>
#include <optional>

class QNetworkReply;

namespace baander::core {

struct TokenPair {
    QString accessToken;
    QString refreshToken;
    QDateTime expiresAt;
    QString scope;
};

/** Parses an OAuth token response; expiresAt is computed from the supplied current time. */
std::optional<TokenPair> tokenPairFromJson(const QJsonObject &json, const QDateTime &now,
                                           const QString &previousRefreshToken = {},
                                           QString *error = nullptr);

/** Parses a first-party token response shaped {data:{accessToken, refreshToken, expiresIn}}. */
std::optional<TokenPair> tokenPairFromFirstPartyJson(const QJsonObject &json, const QDateTime &now,
                                                     const QString &previousRefreshToken = {},
                                                     QString *error = nullptr);

struct ApiResponse {
    bool ok = false;
    int status = 0;
    QByteArray body;
    QJsonDocument json;
    QString error;
    int networkError = 0;
    QList<QPair<QByteArray, QByteArray>> headers;

    QString oauthError() const;
    QString oauthErrorDescription() const;
};

struct ApiRequest {
    QByteArray method = "GET";
    QString path;
    QByteArray body;
    QByteArray contentType;
    bool authenticated = true;
    bool dpop = true;
    QList<QPair<QByteArray, QByteArray>> headers;
    /** Fails the request when nothing is transferred for this long; 0 waits as long as the system does. */
    int timeoutMs = 0;
};

/**
 * A GET whose body arrives in parts. Destroying it aborts the request; neither signal follows an
 * abort. Only the body of a 2xx answer is streamed, a refusal arrives whole in `finished`.
 */
class ApiStream : public QObject
{
    Q_OBJECT

public:
    ~ApiStream() override;

signals:
    void received(const QByteArray &bytes);
    void finished(const ApiResponse &response);

private:
    friend class ApiClient;
    explicit ApiStream(QObject *parent = nullptr) : QObject(parent) {}

    QPointer<QNetworkReply> reply_;
};

/**
 * DPoP-bound HTTP client for one signed-in member. It signs every request with a fresh proof,
 * answers `use_dpop_nonce` with exactly one retry, refreshes an expired access token once
 * (concurrent requests wait for that refresh), and keeps the server's next nonce.
 */
class ApiClient : public QObject
{
    Q_OBJECT

public:
    using Callback = std::function<void(const ApiResponse &)>;

    explicit ApiClient(QObject *parent = nullptr);
    explicit ApiClient(QNetworkAccessManager *manager, QObject *parent = nullptr);
    ~ApiClient() override;

    void setBaseUrl(const QUrl &baseUrl);
    QUrl baseUrl() const;

    void setClientId(const QString &clientId);
    QString clientId() const;

    /** Another key means another account: nothing the earlier one started is sent or stored under it. */
    void setDpopKey(std::shared_ptr<DpopKey> key);
    std::shared_ptr<DpopKey> dpopKey() const;

    void setTokens(const TokenPair &tokens);
    const TokenPair &tokens() const;

    void setRefreshLeewaySeconds(int seconds);
    int refreshLeewaySeconds() const;

    /**
     * Refreshes through the first-party /api/auth/refresh endpoint with the refreshToken body
     * field and a DPoP proof without an access token, instead of the delegated OAuth grant.
     */
    void setFirstPartyRefresh(bool enabled);
    bool firstPartyRefresh() const;

    void setClock(std::function<QDateTime()> clock);

    void setDpopNonce(const QString &nonce);
    QString dpopNonce() const;

    void send(const ApiRequest &request, Callback callback);
    void get(const QString &path, Callback callback);
    void postJson(const QString &path, const QJsonObject &body, Callback callback);
    void postJson(const QString &path, const QJsonObject &body,
                  const QList<QPair<QByteArray, QByteArray>> &headers, Callback callback);
    void putJson(const QString &path, const QJsonObject &body, Callback callback);
    /**
     * Asks whether the server takes requests, with no account needed. One that is unreachable,
     * silent for five seconds or shutting down does not.
     */
    void checkLive(std::function<void(bool live)> done);
    /** Starts an authenticated streaming GET once the caller has returned to the event loop. */
    std::unique_ptr<ApiStream> stream(const QString &path);

    /** Posts parameters to /api/oauth/token with a DPoP proof and no access token or ath. */
    void tokenRequest(const QJsonObject &parameters, Callback callback);

signals:
    void tokensChanged();
    void refreshRejected(const QString &error, const QString &description);

private:
    struct RequestState;
    using RefreshDone = std::function<void(bool ok, const ApiResponse &errorResponse)>;

    std::shared_ptr<RequestState> prepare(const ApiRequest &request, Callback callback) const;
    void dispatch(const std::shared_ptr<RequestState> &state);
    void startRequest(const std::shared_ptr<RequestState> &state);
    void handleReply(const std::shared_ptr<RequestState> &state, QNetworkReply *reply);
    void requestRefresh(RefreshDone done);
    bool tokensNeedRefresh() const;
    QUrl resolveUrl(const QString &path) const;

    QNetworkAccessManager *manager_ = nullptr;
    QUrl baseUrl_;
    QString clientId_;
    std::shared_ptr<DpopKey> key_;
    TokenPair tokens_;
    QString nonce_;
    int refreshLeewaySeconds_ = 30;
    std::function<QDateTime()> clock_;
    bool refreshInFlight_ = false;
    bool firstPartyRefresh_ = false;
    QList<RefreshDone> refreshWaiters_;
};

} // namespace baander::core
