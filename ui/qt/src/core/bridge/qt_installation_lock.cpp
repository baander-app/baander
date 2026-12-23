#include "core/bridge/qt_installation_lock.h"

#include <QDir>
#include <QFileInfo>

namespace baander::core {

QtInstallationLock::QtInstallationLock(const QString &file)
    : lock_(file)
{
    QDir().mkpath(QFileInfo(file).path());
    // The age of the file says nothing about its process.
    lock_.setStaleLockTime(0);
}

bool QtInstallationLock::hold()
{
    return lock_.isLocked() || lock_.tryLock(0);
}

} // namespace baander::core
