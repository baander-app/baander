#pragma once

#include "core/api_client.h"

#include <QString>

namespace baander::desktop {

struct DesktopApiError {
    QString message;
    QString code;
    QString reason;
    int status = 0;
    int retryAfterSeconds = 0;
};

/** Why a request failed. The fallback replaces the general sentence of an answer that gives no reason. */
DesktopApiError parseDesktopApiError(const baander::core::ApiResponse &response,
                                     const QString &fallback = {});
QString normalizeDeviceUserCode(const QString &text);

} // namespace baander::desktop
