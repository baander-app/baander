#pragma once

#include <QString>
#include <QUrl>

namespace baander::core {

/**
 * The TV box configuration file: `key=value` lines, comments starting with `#`.
 * `server_url` is the server's base URL (the APP_URL origin); `device_name` is the name
 * the box sends in the device authorization request. The installed file lives at
 * /etc/baander/box.conf; tests load a path of their own.
 */
class BoxConfig
{
public:
    static QString defaultPath();

    static BoxConfig load(const QString &path = defaultPath(), QString *error = nullptr);

    bool isValid() const { return valid_; }
    QUrl serverBaseUrl() const { return serverBaseUrl_; }
    QString deviceName() const { return deviceName_; }
    /** Whether the box matches the TV's refresh rate to the video (default on). */
    bool refreshRateMatching() const { return refreshRateMatching_; }
    /** The kernel CEC device used for One Touch Play wake messages. */
    QString cecDevice() const { return cecDevice_; }
    /** The box's HDMI physical address, such as `1.0.0.0`. */
    QString cecPhysicalAddress() const { return cecPhysicalAddress_; }
    QString path() const { return path_; }
    QString error() const { return error_; }

private:
    bool valid_ = false;
    QUrl serverBaseUrl_;
    QString deviceName_;
    bool refreshRateMatching_ = true;
    QString cecDevice_ = QStringLiteral("/dev/cec0");
    QString cecPhysicalAddress_ = QStringLiteral("1.0.0.0");
    QString path_;
    QString error_;
};

QString defaultDeviceName();

} // namespace baander::core
