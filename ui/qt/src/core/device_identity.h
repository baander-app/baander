#pragma once

#include <QString>

namespace baander::core {

/**
 * The installation's device ID: a random UUID that servers see when this client registers as a
 * device or a playback destination. It is created once in `directory` and is the same for every
 * account and server.
 */
class DeviceIdentity
{
public:
    explicit DeviceIdentity(const QString &directory);

    QString id() const { return id_; }

private:
    QString id_;
};

} // namespace baander::core
