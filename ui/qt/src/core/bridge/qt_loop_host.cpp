#include "core/bridge/qt_loop_host.h"

#include "core/bridge/continuous_clock.h"

#include <QRandomGenerator>

#include <algorithm>
#include <chrono>

namespace baander::core {

namespace {

/** The timer does not count sleep, so the loop is asked at least this often whether its next task is due. */
constexpr client::milliseconds kLongestWait = std::chrono::seconds(30);

} // namespace

QtLoopHost::QtLoopHost()
{
    timer_.setSingleShot(true);
    timer_.setTimerType(Qt::PreciseTimer);
    QObject::connect(&timer_, &QTimer::timeout, &timer_, [this] {
        wake_.reset();
        loop_.run();
    });
}

client::MonotonicTime QtLoopHost::monotonicNow()
{
    return client::MonotonicTime(client::milliseconds(continuousMilliseconds()));
}

client::WallTime QtLoopHost::wallNow()
{
    return std::chrono::floor<client::milliseconds>(std::chrono::system_clock::now());
}

std::string QtLoopHost::randomBytes(std::size_t count)
{
    std::string bytes(count, '\0');
    auto *generator = QRandomGenerator::system();
    std::ranges::generate(bytes, [generator] { return static_cast<char>(generator->bounded(256)); });
    return bytes;
}

void QtLoopHost::wakeAt(std::optional<client::MonotonicTime> time)
{
    if (time == wake_ && timer_.isActive() == time.has_value()) return;
    wake_ = time;
    if (!time) return timer_.stop();
    timer_.start(std::clamp(*time - monotonicNow(), client::milliseconds(0), kLongestWait));
}

} // namespace baander::core
