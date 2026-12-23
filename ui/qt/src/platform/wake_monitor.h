#pragma once

#include <QObject>

namespace baander::platform {

/**
 * Tells that the computer woke from sleep, in which no timer ran. It hears that from logind; on a
 * system without it the monitor stays silent, and the late timers are all there is.
 */
class WakeMonitor : public QObject
{
    Q_OBJECT

public:
    explicit WakeMonitor(QObject *parent = nullptr);

signals:
    void woke();

private slots:
    void prepareForSleep(bool starting);
};

} // namespace baander::platform
