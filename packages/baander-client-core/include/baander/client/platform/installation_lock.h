#pragma once

namespace baander::client {

/** Tells the running processes of one installation apart, where the system lets the app run more than once. */
class InstallationLock
{
public:
    virtual ~InstallationLock() = default;

    /**
     * True in one process at a time: the first that asks holds the lock until it ends, however it ends.
     * An app that can only run once always holds it.
     */
    virtual bool hold() = 0;
};

} // namespace baander::client
