#pragma once

#include <QObject>

#ifdef BAANDER_QT_HAVE_DBUS
#include <QDBusConnection>

#include <optional>
#endif

namespace baander::platform {

/**
 * Keeps the display on while active: the session's `org.freedesktop.ScreenSaver` service, the
 * thread's execution state on Windows, an IOKit power assertion on macOS. Each of them ends by
 * itself when the process does.
 */
class SleepInhibitor : public QObject
{
    Q_OBJECT

public:
    explicit SleepInhibitor(QObject *parent = nullptr);
    ~SleepInhibitor() override;

    void setActive(bool active);

private:
    void apply();

    bool active_ = false;
#ifdef BAANDER_QT_HAVE_DBUS
    QDBusConnection bus_ = QDBusConnection::sessionBus();
    /** The service has not answered the last request yet, so there is no cookie to give back. */
    bool requesting_ = false;
    std::optional<uint> cookie_;
#elif defined(Q_OS_MACOS)
    quint32 assertion_ = 0;
#endif
};

} // namespace baander::platform
