#pragma once

#include "core/api_client.h"
#include "core/bridge/qt_storage.h"
#include "desktop/desktop_auth_controller.h"
#include "desktop/desktop_api.h"

#include "../core/local_http_server.h"

#include "baander/client/auth/session_store.h"

#include <QDateTime>
#include <QElapsedTimer>
#include <QFileInfo>
#include <QJsonArray>
#include <functional>
#include <QDir>
#include <QJsonDocument>
#include <QJsonObject>
#include <QSettings>
#include <QTemporaryDir>
#include <QTest>

#include <memory>
#include <optional>

namespace desktop_test {

using baander::core::ApiResponse;
using baander::core::TokenPair;
using baander::desktop::DesktopApi;
using baander::desktop::DesktopAuthController;
using baander::desktop::DesktopAuthOptions;

inline LocalHttpServer::Response jsonResponse(int status, const QJsonObject &object,
                                              const QList<QPair<QByteArray, QByteArray>> &headers = {})
{
    QList<QPair<QByteArray, QByteArray>> all{{
        QByteArrayLiteral("Content-Type"), QByteArrayLiteral("application/json")}};
    all.append(headers);
    return LocalHttpServer::Response{status, all, QJsonDocument(object).toJson(QJsonDocument::Compact)};
}

inline QJsonObject proofClaims(const LocalHttpServer::Request &request)
{
    const QString proof = QString::fromUtf8(request.headers.value(QByteArrayLiteral("dpop")));
    const QStringList parts = proof.split(QLatin1Char('.'));
    if (parts.size() != 3) return {};
    return QJsonDocument::fromJson(QByteArray::fromBase64(parts.at(1).toLatin1(), QByteArray::Base64UrlEncoding)).object();
}

inline QJsonObject proofHeader(const LocalHttpServer::Request &request)
{
    const QString proof = QString::fromUtf8(request.headers.value(QByteArrayLiteral("dpop")));
    const QStringList parts = proof.split(QLatin1Char('.'));
    if (parts.size() != 3) return {};
    return QJsonDocument::fromJson(QByteArray::fromBase64(parts.at(0).toLatin1(), QByteArray::Base64UrlEncoding)).object();
}

inline QJsonObject profileJson(const QString &publicId = QStringLiteral("user_00000000000000001"),
                               const QString &name = QStringLiteral("Alice"),
                               const QString &email = QStringLiteral("alice@baander.test"),
                               const QStringList &roles = {QStringLiteral("ROLE_USER")},
                               bool emailVerified = false,
                               bool guest = false,
                               bool totpEnabled = false,
                               bool hasPassword = true)
{
    return QJsonObject{
        {QStringLiteral("publicId"), publicId},
        {QStringLiteral("name"), name},
        {QStringLiteral("email"), email.isEmpty() ? QJsonValue(QJsonValue::Null) : QJsonValue(email)},
        {QStringLiteral("emailVerifiedAt"),
         emailVerified ? QJsonValue(QStringLiteral("2026-12-19T10:00:00+00:00")) : QJsonValue(QJsonValue::Null)},
        {QStringLiteral("createdAt"), QStringLiteral("2026-12-01T10:00:00+00:00")},
        {QStringLiteral("roles"), QJsonArray::fromStringList(roles)},
        {QStringLiteral("totpEnabled"), totpEnabled},
        {QStringLiteral("hasPassword"), hasPassword},
        {QStringLiteral("guest"), guest},
        {QStringLiteral("guestExpiresAt"), QJsonValue(QJsonValue::Null)},
        {QStringLiteral("pendingEmail"), QJsonValue(QJsonValue::Null)},
    };
}

inline QJsonObject tokenObject(const QString &accessToken, const QString &refreshToken, int expiresIn = 3600)
{
    return QJsonObject{
        {QStringLiteral("accessToken"), accessToken},
        {QStringLiteral("tokenType"), QStringLiteral("DPoP")},
        {QStringLiteral("expiresIn"), expiresIn},
        {QStringLiteral("refreshToken"), refreshToken},
    };
}

inline QJsonObject authResponse(const QString &accessToken, const QString &refreshToken,
                                const QJsonObject &user, int expiresIn = 3600)
{
    return QJsonObject{
        {QStringLiteral("data"), QJsonObject{
             {QStringLiteral("accessToken"), accessToken},
             {QStringLiteral("tokenType"), QStringLiteral("DPoP")},
             {QStringLiteral("expiresIn"), expiresIn},
             {QStringLiteral("refreshToken"), refreshToken},
             {QStringLiteral("user"), user},
         }},
    };
}

inline LocalHttpServer::Response dpopNonceChallenge(const QByteArray &nonce)
{
    return LocalHttpServer::Response{
        400,
        {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("application/json")},
         {QByteArrayLiteral("DPoP-Nonce"), nonce}},
        QByteArrayLiteral("{\"error\":\"use_dpop_nonce\",\"error_description\":\"Authorization server requires nonce in DPoP proof.\"}"),
    };
}

inline LocalHttpServer::Response apiError(int status, const QString &code, const QString &message,
                                          const QJsonObject &details = {})
{
    QJsonObject error{
        {QStringLiteral("message"), message},
        {QStringLiteral("code"), code},
    };
    if (!details.isEmpty()) error.insert(QStringLiteral("details"), details);
    return jsonResponse(status, QJsonObject{{QStringLiteral("error"), error}});
}

struct Fixture {
    QTemporaryDir directory;
    QString settingsFile;
    QString dataDirectory;

    Fixture()
        : settingsFile(QDir(directory.path()).filePath(QStringLiteral("desktop.ini")))
        , dataDirectory(QDir(directory.path()).filePath(QStringLiteral("data")))
    {
    }

    void setServerUrl(const QString &url)
    {
        QSettings settings(settingsFile, QSettings::IniFormat);
        settings.setValue(QStringLiteral("serverUrl"), url);
        settings.sync();
    }

    DesktopAuthOptions options(QNetworkAccessManager *manager = nullptr) const
    {
        qputenv("BAANDER_KEY_STORAGE", "file");
        DesktopAuthOptions options;
        options.settingsFile = settingsFile;
        options.dataDirectory = dataDirectory;
        options.networkManager = manager;
        options.tpmProbe = [] { return baander::core::TpmProbeResult::missing(); };
        return options;
    }

    std::unique_ptr<DesktopAuthController> controller(QNetworkAccessManager *manager = nullptr)
    {
        return std::make_unique<DesktopAuthController>(options(manager));
    }

    int fileKeyCount() const
    {
        return QDir(QDir(dataDirectory).filePath(QStringLiteral("keys")))
            .entryList({QStringLiteral("*.key")}, QDir::Files)
            .size();
    }

    bool sessionFileExists() const
    {
        return QFileInfo::exists(sessionFile());
    }

    QString sessionFile() const { return QDir(dataDirectory).filePath(QStringLiteral("session.json")); }

    std::optional<baander::client::StoredSession> storedSession() const
    {
        baander::core::QtPrivateStorage storage(dataDirectory);
        return baander::client::SessionStore(storage).load({}).value_or(std::nullopt);
    }
};

inline bool waitUntil(const std::function<bool()> &condition, int timeoutMs = 5000)
{
    QElapsedTimer timer;
    timer.start();
    while (!condition()) {
        if (timer.elapsed() >= timeoutMs) return false;
        QTest::qWait(10);
    }
    return true;
}

/** Performs one completed password login against a server that answers the nonce challenge. */
inline bool login(DesktopAuthController &controller, const QString &email = QStringLiteral("alice@baander.test"),
                  const QString &password = QStringLiteral("secret123"))
{
    bool finished = false;
    bool ok = false;
    QObject::connect(&controller, &DesktopAuthController::operationFinished, &controller,
                     [&](const QString &operation, bool success, const QString &) {
                         if (operation == QStringLiteral("login")) {
                             finished = true;
                             ok = success;
                         }
                     });
    controller.login(email, password);
    if (!waitUntil([&] { return finished; }, 5000)) return false;
    return ok && controller.isAuthenticated();
}

inline bool waitForQml(QObject *object, QByteArray property, int timeoutMs = 5000)
{
    return waitUntil([&] { return object->property(property.constData()).toBool(); }, timeoutMs);
}

} // namespace desktop_test
