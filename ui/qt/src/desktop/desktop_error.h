#pragma once

#include "core/api_client.h"

#include <QByteArray>
#include <QJsonObject>
#include <QString>

namespace baander::desktop {

struct DesktopApiError {
    QString message;
    QString code;
    QString reason;
    int status = 0;
    int retryAfterSeconds = 0;
    bool network = false;
    bool hasValidationFields = false;
    QJsonObject fieldErrors;
};

/** Reads the server's ApiError, OAuth error or network failure into one predictable message. */
DesktopApiError parseDesktopApiError(const baander::core::ApiResponse &response,
                                     const QString &fallback = {});
QByteArray desktopHeader(const baander::core::ApiResponse &response, const QByteArray &name);
QString normalizeDeviceUserCode(const QString &text);

} // namespace baander::desktop
