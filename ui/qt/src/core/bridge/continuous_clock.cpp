#include "core/bridge/continuous_clock.h"

#include <QtGlobal>

#ifdef Q_OS_UNIX
#include <ctime>
#else
#include <QElapsedTimer>
#endif

namespace baander::core {

qint64 continuousMilliseconds()
{
#ifdef Q_OS_UNIX
#ifdef Q_OS_LINUX
    constexpr clockid_t clock = CLOCK_BOOTTIME;
#else
    constexpr clockid_t clock = CLOCK_MONOTONIC;
#endif
    timespec now{};
    clock_gettime(clock, &now);
    return static_cast<qint64>(now.tv_sec) * 1000 + now.tv_nsec / 1'000'000;
#else
    QElapsedTimer now;
    now.start();
    return now.msecsSinceReference();
#endif
}

} // namespace baander::core
