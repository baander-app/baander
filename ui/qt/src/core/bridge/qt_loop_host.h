#pragma once

#include "baander/client/base/loop.h"

#include <QTimer>

namespace baander::core {

/** Runs the client core's loop on the event loop of the thread it is created on. */
class QtLoopHost final : public client::LoopHost
{
public:
    QtLoopHost();

    client::Loop &loop() { return loop_; }

    client::MonotonicTime monotonicNow() override;
    client::WallTime wallNow() override;
    std::string randomBytes(std::size_t count) override;
    void wakeAt(std::optional<client::MonotonicTime> time) override;

private:
    QTimer timer_;
    std::optional<client::MonotonicTime> wake_;
    client::Loop loop_{*this};
};

/** The loop of the application's main thread, which every core object of the app shares. */
client::Loop &appLoop();

} // namespace baander::core
