#pragma once

#include "core/bridge/qt_http.h"
#include "core/dpop_proof.h"
#include "core/key_store.h"

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"

#include <QDateTime>
#include <QJsonDocument>
#include <QJsonObject>
#include <QList>
#include <QNetworkAccessManager>
#include <QObject>
#include <QPair>
#include <QString>
#include <QUrl>

#include <functional>
#include <memory>
#include <optional>

namespace baander::core {

struct TokenPair {
    QString accessToken;
    QString refreshToken;
    QDateTime expiresAt;
    QString scope;
};

client::Tokens tokensToCore(const TokenPair &tokens);
TokenPair tokensToQt(const client::Tokens &tokens);

/** Reads an answer of the OAuth token endpoint that arrived now. */
std::optional<TokenPair> tokenPairFromJson(const QJsonObject &json, const QDateTime &now, QString *error = nullptr);

/** Reads an answer of the first-party sign-in, shaped {data:{accessToken, refreshToken, expiresIn}}. */
std::optional<TokenPair> tokenPairFromFirstPartyJson(const QJsonObject &json, const QDateTime &now,
                                                     QString *error = nullptr);

struct ApiResponse {
    bool ok = false;
    /** 0 when no answer came. */
    int status = 0;
    QByteArray body;
    QJsonDocument json;
    /** The system's reason when no answer came, or else why the server refused. */
    QString error;
    /** Set when the request failed. */
    client::Failure failure;
    QList<QPair<QByteArray, QByteArray>> headers;

    QString oauthError() const;
    QString oauthErrorDescription() const;
};

struct ApiRequest {
    QByteArray method = "GET";
    /** A path on the server or a whole address. One of another server gets no credentials. */
    QString path;
    QByteArray body;
    QByteArray contentType;
    bool authenticated = true;
    bool dpop = true;
    QList<QPair<QByteArray, QByteArray>> headers;
    /** Fails the request when nothing is transferred for this long; 0 waits as long as the system does. */
    int timeoutMs = 0;
    /** Fails the request when the answer is larger; 0 for no limit. */
    qsizetype maximumBody = 0;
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

    std::function<void()> cancel_;
};

/** The client core's ApiClient for one signed-in member, in Qt's types and on the app's loop. */
class ApiClient : public QObject
{
    Q_OBJECT

public:
    using Callback = std::function<void(const ApiResponse &)>;

    explicit ApiClient(QObject *parent = nullptr);
    explicit ApiClient(QNetworkAccessManager *manager, QObject *parent = nullptr);
    /** Sends through a client that another object of the core owns and that outlives this one. */
    explicit ApiClient(client::ApiClient &client, QObject *parent = nullptr);

    void setBaseUrl(const QUrl &baseUrl);
    QUrl baseUrl() const;

    void setClientId(const QString &clientId);

    /** Another key means another account: nothing the earlier one started is sent or stored under it. */
    void setDpopKey(std::shared_ptr<DpopKey> key);
    std::shared_ptr<DpopKey> dpopKey() const { return client_.key(); }

    void setTokens(const TokenPair &tokens);
    TokenPair tokens() const { return tokensToQt(client_.tokens()); }

    /** Refreshes through the first-party /api/auth/refresh endpoint instead of the OAuth grant. */
    void setFirstPartyRefresh(bool enabled);

    void setDpopNonce(const QString &nonce);
    QString dpopNonce() const;

    void send(const ApiRequest &request, Callback callback);
    void get(const QString &path, Callback callback);
    void postJson(const QString &path, const QJsonObject &body, Callback callback);
    void postJson(const QString &path, const QJsonObject &body,
                  const QList<QPair<QByteArray, QByteArray>> &headers, Callback callback);
    void putJson(const QString &path, const QJsonObject &body, Callback callback);
    /** Asks whether the server takes requests, with no account needed. */
    void checkLive(std::function<void(bool live)> done);
    /** Starts an authenticated streaming GET once the caller has returned to the event loop. */
    std::unique_ptr<ApiStream> stream(const QString &path);

    /** Posts parameters to /api/oauth/token with a DPoP proof and no access token or ath. */
    void tokenRequest(const QJsonObject &parameters, Callback callback);

    client::ApiClient &coreClient() { return client_; }

signals:
    void tokensChanged();
    void refreshRejected(const QString &error, const QString &description);

private:
    void connectSignals();

    /** Only for a client of its own. */
    std::unique_ptr<QtHttp> http_;
    std::unique_ptr<client::ApiClient> own_;
    client::ApiClient &client_;
    client::Scope scope_;
};

} // namespace baander::core
