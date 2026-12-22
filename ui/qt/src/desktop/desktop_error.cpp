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

} // namespace baander::desktop
