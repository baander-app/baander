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
    QString path() const { return path_; }
    QString error() const { return error_; }

private:
    bool valid_ = false;
    QUrl serverBaseUrl_;
    QString deviceName_;
    QString path_;
    QString error_;
};

QString defaultDeviceName();

} // namespace baander::core
