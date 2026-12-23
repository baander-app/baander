#pragma once

#include "baander/client/platform/installation_lock.h"

#include <QLockFile>
#include <QString>

namespace baander::core {

/** The client core's InstallationLock as a lock file, which counts for as long as its process runs. */
class QtInstallationLock final : public client::InstallationLock
{
public:
    /** The file's directory is made if it is not there. */
    explicit QtInstallationLock(const QString &file);

    bool hold() override;

private:
    QLockFile lock_;
};

} // namespace baander::core
