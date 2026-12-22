#include "desktop/desktop_error.h"

#include "core/bridge/convert.h"

namespace baander::desktop {

DesktopApiError parseDesktopApiError(const baander::core::ApiResponse &response, const QString &fallback)
{
    const client::Failure &failure = response.failure;
    return {
        .message = failure.explained || fallback.isEmpty() ? core::toQt(failure.message) : fallback,
        .code = core::toQt(failure.code),
        .reason = core::toQt(failure.reason),
        .status = failure.status,
        .retryAfterSeconds = static_cast<int>(failure.retryAfter.count()),
    };
}

QString normalizeDeviceUserCode(const QString &text)
{
    QString normalized;
    normalized.reserve(8);
    for (const QChar character : text) {
        const QChar upper = character.toUpper();
        if ((upper >= QLatin1Char('A') && upper <= QLatin1Char('Z'))
            || (upper >= QLatin1Char('0') && upper <= QLatin1Char('9'))) {
            normalized.append(upper);
            if (normalized.size() == 8) break;
        }
    }
    return normalized;
}

} // namespace baander::desktop
