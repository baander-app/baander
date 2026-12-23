#pragma once

#include "../desktop/desktop_test_helpers.h"

#include <QJsonDocument>
#include <QJsonObject>

#include <memory>
#include <optional>

namespace preview_test {

inline constexpr int kTimeoutMs = 20'000;

/** One installation of the desktop client, signed in with its own key and data directory, that asks the server directly as well. */
struct Installation : desktop_test::Fixture
{
    std::unique_ptr<desktop_test::DesktopAuthController> auth;

    explicit Installation(const QUrl &server)
    {
        setServerUrl(server.toString());
        auth = controller();
    }

    /** The preview's accounts have their name as the password. */
    bool signIn(const QString &name = QStringLiteral("user"))
    {
        return desktop_test::login(*auth, name + QStringLiteral("@baander.test"), name);
    }

    baander::core::ApiResponse request(const QByteArray &method, const QString &path, const QJsonObject &body = {})
    {
        return send(method, path, body.isEmpty() ? QByteArray() : QJsonDocument(body).toJson(QJsonDocument::Compact), "application/json");
    }

    baander::core::ApiResponse send(const QByteArray &method, const QString &path, const QByteArray &body, const QByteArray &contentType)
    {
        baander::core::ApiRequest request;
        request.method = method;
        request.path = path;
        request.body = body;
        if (!body.isEmpty()) request.contentType = contentType;
        auto answer = std::make_shared<std::optional<baander::core::ApiResponse>>();
        auth->apiClient()->send(request, [answer](const baander::core::ApiResponse &response) { *answer = response; });
        desktop_test::waitUntil([&] { return answer->has_value(); }, kTimeoutMs);
        return answer->value_or(baander::core::ApiResponse{});
    }

    QJsonValue data(const QString &path) { return request("GET", path).json.object().value(QStringLiteral("data")); }
};

} // namespace preview_test
