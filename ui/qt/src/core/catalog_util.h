#pragma once

#include "core/api_client.h"

#include <QJsonObject>
#include <QString>

namespace baander::core {

inline bool isUnreachable(const ApiResponse &response)
{
    return response.status == 0 || response.status == 503;
}

inline QString apiErrorMessage(const ApiResponse &response, const QString &fallback)
{
    const QString description = response.oauthErrorDescription();
    if (!description.isEmpty()) return description;
    const QString oauthError = response.oauthError();
    if (!oauthError.isEmpty()) return oauthError;
    if (response.json.isObject()) {
        const QString message = response.json.object()
                                    .value(QStringLiteral("error"))
                                    .toObject()
                                    .value(QStringLiteral("message"))
                                    .toString();
        if (!message.isEmpty()) return message;
    }
    if (!response.error.isEmpty()) return response.error;
    if (response.status > 0) {
        return QStringLiteral("The server answered with status %1.").arg(response.status);
    }
    return fallback;
}

} // namespace baander::core
