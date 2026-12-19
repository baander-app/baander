#pragma once

#include "core/api_client.h"
#include "core/device_flow.h"
#include "core/file_key_store.h"
#include "core/key_storage.h"
#include "core/member_store.h"
#include "core/pin_store.h"
#include "core/qr_code.h"
#include "core/tpm_key_store.h"

#include <QDateTime>
#include <QDir>
#include <QElapsedTimer>
#include <QEventLoop>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QStringList>
#include <QTemporaryDir>
#include <QTest>
#include <QTimer>
#include <QUrl>
#include <QUrlQuery>
#include <QUuid>

#include <functional>
#include <memory>
#include <optional>

namespace preview_test {

using namespace baander::core;

struct PhoneSession
{
    QString email;
    QString subject;
    QString name;
    QString keyId;
    std::shared_ptr<DpopKey> key;
    std::unique_ptr<ApiClient> api;
};

struct DeviceSignInResult
{
    QString deviceName;
    QString userCode;
    QString verificationUri;
    QString verificationUriComplete;
    QVariantList qrMatrix;
    int intervalSeconds = 0;
    QString pendingClientId;
    QString pendingClientName;
    QStringList pendingScopes;
    bool approved = false;
    bool signedInSignal = false;
    QString memberId;
};

/**
 * One isolated preview server run with its own temporary member, key and PIN stores.
 * It logs a seeded member in through password login with a fresh DPoP key, then approves
 * the box's device code with that phone session. Each member and phone key lives only in
 * the fixture's temporary directory, while the device sign-in chain and device
 * registration stay in the preview database.
 */
class PreviewServerFixture
{
public:
    explicit PreviewServerFixture(const QUrl &baseUrl)
        : baseUrl_(baseUrl)
        , deviceId_(QUuid::createUuid().toString(QUuid::WithoutBraces))
        , runId_(QDateTime::currentDateTimeUtc().toString(QStringLiteral("yyyyMMdd-HHmmss")) + QLatin1Char('-')
                 + QUuid::createUuid().toString(QUuid::WithoutBraces).left(8))
        , deviceName_(QStringLiteral("Qt preview TV ") + runId_)
        , fileKeys(QDir(directory_.path()).filePath(QStringLiteral("keys")))
        , tpmKeys(QDir(directory_.path()).filePath(QStringLiteral("tpm")))
        , keyStorage(fileKeys, tpmKeys, [] { return TpmProbeResult::missing(); })
        , store(QDir(directory_.path()).filePath(QStringLiteral("members")))
        , pins(QDir(directory_.path()).filePath(QStringLiteral("pins")))
    {
    }

    bool isValid() const { return directory_.isValid(); }
    const QUrl &baseUrl() const { return baseUrl_; }
    const QString &deviceId() const { return deviceId_; }
    const QString &deviceName() const { return deviceName_; }
    const QString &runId() const { return runId_; }

    const PhoneSession &userPhone() const { return *userPhone_; }
    const PhoneSession &adminPhone() const { return *adminPhone_; }
    const DeviceSignInResult &userDevice() const { return userDevice_.value(); }
    const DeviceSignInResult &adminDevice() const { return adminDevice_.value(); }

    static QString responseSummary(const ApiResponse &response)
    {
        QString summary = QStringLiteral("HTTP %1").arg(response.status);
        if (!response.error.isEmpty()) summary += QStringLiteral(" (%1)").arg(response.error);
        if (!response.oauthError().isEmpty()) summary += QStringLiteral(" %1").arg(response.oauthError());
        if (!response.oauthErrorDescription().isEmpty()) summary += QStringLiteral(": %1").arg(response.oauthErrorDescription());
        if (!response.body.isEmpty()) {
            QString body = QString::fromUtf8(response.body.left(400));
            body.replace(QLatin1Char('\n'), QLatin1Char(' '));
            summary += QStringLiteral(" body: %1").arg(body);
        }
        return summary;
    }

    static bool waitUntil(const std::function<bool()> &condition, int timeoutMs)
    {
        QElapsedTimer timer;
        timer.start();
        while (!condition()) {
            if (timer.elapsed() >= timeoutMs) return false;
            QTest::qWait(25);
        }
        return true;
    }

    static bool sendRequest(ApiClient &api, const ApiRequest &request, ApiResponse &response,
                            int timeoutMs, QString *error)
    {
        struct WaitState
        {
            bool done = false;
            bool abandoned = false;
            ApiResponse response;
            QEventLoop *loop = nullptr;
        };
        auto state = std::make_shared<WaitState>();
        QEventLoop loop;
        state->loop = &loop;
        QTimer timer;
        timer.setSingleShot(true);
        QObject::connect(&timer, &QTimer::timeout, &loop, &QEventLoop::quit);

        api.send(request, [state](const ApiResponse &answer) {
            if (state->abandoned) return;
            state->response = answer;
            state->done = true;
            if (state->loop != nullptr) state->loop->quit();
        });
        if (!state->done) {
            timer.start(timeoutMs);
            loop.exec();
        }
        state->abandoned = !state->done;
        state->loop = nullptr;
        if (!state->done) {
            if (error != nullptr) {
                *error = QStringLiteral("Request %1 %2 timed out after %3 ms.")
                             .arg(QString::fromLatin1(request.method), request.path)
                             .arg(timeoutMs);
            }
            return false;
        }
        response = state->response;
        return true;
    }

    bool getJson(ApiClient &api, const QString &path, ApiResponse &response,
                 int timeoutMs = 15000, QString *error = nullptr)
    {
        ApiRequest request;
        request.method = "GET";
        request.path = path;
        return sendRequest(api, request, response, timeoutMs, error);
    }

    bool getJsonWithHeaders(ApiClient &api, const QString &path,
                            const QList<QPair<QByteArray, QByteArray>> &headers,
                            ApiResponse &response, int timeoutMs = 15000, QString *error = nullptr)
    {
        ApiRequest request;
        request.method = "GET";
        request.path = path;
        request.headers = headers;
        return sendRequest(api, request, response, timeoutMs, error);
    }

    bool sendJson(ApiClient &api, const QByteArray &method, const QString &path, const QJsonObject &body,
                  ApiResponse &response, int timeoutMs = 15000, QString *error = nullptr)
    {
        ApiRequest request;
        request.method = method;
        request.path = path;
        if (!body.isEmpty()) {
            request.body = QJsonDocument(body).toJson(QJsonDocument::Compact);
            request.contentType = "application/json";
        }
        return sendRequest(api, request, response, timeoutMs, error);
    }

    bool sendJsonWithHeaders(ApiClient &api, const QByteArray &method, const QString &path,
                             const QJsonObject &body,
                             const QList<QPair<QByteArray, QByteArray>> &headers,
                             ApiResponse &response, int timeoutMs = 15000, QString *error = nullptr)
    {
        ApiRequest request;
        request.method = method;
        request.path = path;
        if (!body.isEmpty()) {
            request.body = QJsonDocument(body).toJson(QJsonDocument::Compact);
            request.contentType = "application/json";
        }
        request.headers = headers;
        return sendRequest(api, request, response, timeoutMs, error);
    }

    bool postJson(ApiClient &api, const QString &path, const QJsonObject &body, ApiResponse &response,
                  int timeoutMs = 15000, QString *error = nullptr)
    {
        return sendJson(api, "POST", path, body, response, timeoutMs, error);
    }

    bool loginPhone(const QString &email, const QString &password, PhoneSession &session, QString *error)
    {
        session.email = email;
        session.keyId = QStringLiteral("phone-") + QUuid::createUuid().toString(QUuid::WithoutBraces);
        session.key = fileKeys.create(session.keyId, error);
        if (!session.key) return false;

        session.api = std::make_unique<ApiClient>();
        session.api->setBaseUrl(baseUrl_);
        session.api->setDpopKey(session.key);

        ApiRequest request;
        request.method = "POST";
        request.path = QStringLiteral("/api/auth/login");
        request.body = QJsonDocument(QJsonObject{
            {QStringLiteral("email"), email},
            {QStringLiteral("password"), password},
        }).toJson(QJsonDocument::Compact);
        request.contentType = "application/json";
        request.authenticated = false;
        request.dpop = true;

        ApiResponse response;
        QString sendError;
        if (!sendRequest(*session.api, request, response, 15000, &sendError)) {
            if (error != nullptr) *error = sendError;
            return false;
        }
        if (!response.ok || response.status != 200) {
            if (error != nullptr) {
                *error = QStringLiteral("Password login for %1 failed: %2").arg(email, responseSummary(response));
            }
            return false;
        }
        const QJsonObject data = response.json.object().value(QStringLiteral("data")).toObject();
        const QString accessToken = data.value(QStringLiteral("accessToken")).toString();
        const QString refreshToken = data.value(QStringLiteral("refreshToken")).toString();
        const int expiresIn = data.value(QStringLiteral("expiresIn")).toInt();
        const QJsonObject user = data.value(QStringLiteral("user")).toObject();
        session.subject = user.value(QStringLiteral("publicId")).toString();
        session.name = user.value(QStringLiteral("name")).toString();
        if (accessToken.isEmpty() || refreshToken.isEmpty() || expiresIn <= 0 || session.subject.isEmpty()) {
            if (error != nullptr) {
                *error = QStringLiteral("Password login for %1 answered an incomplete token/user payload: %2")
                             .arg(email, responseSummary(response));
            }
            return false;
        }
        TokenPair tokens;
        tokens.accessToken = accessToken;
        tokens.refreshToken = refreshToken;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(expiresIn);
        session.api->setTokens(tokens);
        return true;
    }

    bool signInDevice(PhoneSession &phone, DeviceSignInResult &result, QString *error)
    {
        result.deviceName = deviceName_;
        ApiClient tvApi;
        tvApi.setBaseUrl(baseUrl_);
        DeviceFlow flow(&tvApi, keyStorage, store);
        bool signedInSignal = false;
        QString signalMemberId;
        QObject::connect(&flow, &DeviceFlow::memberSignedIn, &flow, [&](const QString &memberId) {
            signedInSignal = true;
            signalMemberId = memberId;
        });

        flow.startNewMemberSignIn(deviceName_);
        const auto failed = [&flow] {
            return flow.state() == DeviceFlow::State::Failed
                || flow.state() == DeviceFlow::State::ServerUnreachable
                || flow.state() == DeviceFlow::State::SubjectMismatch;
        };
        if (!waitUntil([&] { return flow.state() == DeviceFlow::State::WaitingForApproval || failed(); }, 20000)) {
            if (error != nullptr) {
                *error = QStringLiteral("Device authorization did not reach code display (state %1: %2).")
                             .arg(flow.stateName(), flow.errorMessage());
            }
            return false;
        }
        if (flow.state() != DeviceFlow::State::WaitingForApproval) {
            if (error != nullptr) {
                *error = QStringLiteral("Device authorization failed (state %1: %2 %3).")
                             .arg(flow.stateName(), flow.errorMessage(), flow.notice());
            }
            return false;
        }

        result.userCode = flow.userCode();
        result.verificationUri = flow.verificationUri();
        result.verificationUriComplete = flow.verificationUriComplete();
        result.qrMatrix = flow.qrMatrix();
        result.intervalSeconds = flow.intervalSeconds();

        const QString verifyPath = QStringLiteral("/api/oauth/device/verify?user_code=")
                                   + QString::fromLatin1(QUrl::toPercentEncoding(result.userCode));
        ApiResponse verifyResponse;
        if (!getJson(*phone.api, verifyPath, verifyResponse, 15000, error)) return false;
        if (!verifyResponse.ok || verifyResponse.status != 200) {
            if (error != nullptr) {
                *error = QStringLiteral("Device verification lookup failed: %1").arg(responseSummary(verifyResponse));
            }
            return false;
        }
        const QJsonObject verifyData = verifyResponse.json.object().value(QStringLiteral("data")).toObject();
        result.pendingClientId = verifyData.value(QStringLiteral("clientId")).toString();
        result.pendingClientName = verifyData.value(QStringLiteral("clientName")).toString();
        for (const QJsonValue &value : verifyData.value(QStringLiteral("scopes")).toArray()) {
            if (value.isString()) result.pendingScopes.append(value.toString());
        }

        ApiResponse approveResponse;
        if (!postJson(*phone.api, QStringLiteral("/api/oauth/device/approve"),
                      QJsonObject{{QStringLiteral("userCode"), result.userCode},
                                  {QStringLiteral("decision"), QStringLiteral("approve")}},
                      approveResponse, 15000, error)) {
            return false;
        }
        if (!approveResponse.ok || approveResponse.status != 200) {
            if (error != nullptr) {
                *error = QStringLiteral("Device approval failed: %1").arg(responseSummary(approveResponse));
            }
            return false;
        }
        result.approved = approveResponse.json.object()
                              .value(QStringLiteral("data"))
                              .toObject()
                              .value(QStringLiteral("decision"))
                              .toString()
                          == QStringLiteral("approved");
        if (!result.approved) {
            if (error != nullptr) {
                *error = QStringLiteral("Device approval did not answer approved: %1").arg(responseSummary(approveResponse));
            }
            return false;
        }

        const int waitMs = std::max(20000, (result.intervalSeconds + 10) * 1000);
        if (!waitUntil([&] { return flow.state() == DeviceFlow::State::Completed || failed(); }, waitMs)) {
            if (error != nullptr) {
                *error = QStringLiteral("Device token poll did not complete (state %1: %2).")
                             .arg(flow.stateName(), flow.errorMessage());
            }
            return false;
        }
        if (flow.state() != DeviceFlow::State::Completed) {
            if (error != nullptr) {
                *error = QStringLiteral("Device sign-in was refused (state %1: %2).")
                             .arg(flow.stateName(), flow.errorMessage());
            }
            return false;
        }
        if (!signedInSignal || signalMemberId.isEmpty()) {
            if (error != nullptr) *error = QStringLiteral("DeviceFlow completed without memberSignedIn.");
            return false;
        }
        const auto member = store.find(signalMemberId);
        if (!member) {
            if (error != nullptr) {
                *error = QStringLiteral("The signed-in member %1 was not stored.").arg(signalMemberId);
            }
            return false;
        }
        result.signedInSignal = true;
        result.memberId = signalMemberId;
        return true;
    }

    bool ensureUser(QString *error = nullptr)
    {
        if (userDevice_.has_value()) return true;
        if (!directory_.isValid()) {
            if (error != nullptr) *error = QStringLiteral("The temporary preview fixture directory is invalid.");
            return false;
        }
        if (!userPhone_) {
            auto phone = std::make_unique<PhoneSession>();
            if (!loginPhone(QStringLiteral("user@baander.test"), QStringLiteral("user"), *phone, error)) return false;
            userPhone_ = std::move(phone);
        }
        DeviceSignInResult result;
        if (!signInDevice(*userPhone_, result, error)) return false;
        userDevice_ = result;
        return true;
    }

    bool ensureAdmin(QString *error = nullptr)
    {
        if (adminDevice_.has_value()) return true;
        if (!directory_.isValid()) {
            if (error != nullptr) *error = QStringLiteral("The temporary preview fixture directory is invalid.");
            return false;
        }
        if (!adminPhone_) {
            auto phone = std::make_unique<PhoneSession>();
            if (!loginPhone(QStringLiteral("admin@baander.test"), QStringLiteral("admin"), *phone, error)) return false;
            adminPhone_ = std::move(phone);
        }
        DeviceSignInResult result;
        if (!signInDevice(*adminPhone_, result, error)) return false;
        adminDevice_ = result;
        return true;
    }

    bool ensureBoth(QString *error = nullptr)
    {
        return ensureUser(error) && ensureAdmin(error);
    }

private:
    QTemporaryDir directory_;
    QUrl baseUrl_;
    QString deviceId_;
    QString runId_;
    QString deviceName_;

public:
    FileKeyStore fileKeys;
    TpmKeyStore tpmKeys;
    KeyStorage keyStorage;
    MemberStore store;
    PinStore pins;

private:
    std::unique_ptr<PhoneSession> userPhone_;
    std::unique_ptr<PhoneSession> adminPhone_;
    std::optional<DeviceSignInResult> userDevice_;
    std::optional<DeviceSignInResult> adminDevice_;
};

} // namespace preview_test
