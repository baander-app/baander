#pragma once

#include <QString>
#include <QUrl>

namespace baander::core {

/**
 * The TV box configuration file: `key=value` lines, comments starting with `#`.
 * `server_url` is the server's base URL (the APP_URL origin); `device_name` is the name
 * the box sends in the device authorization request. The installed file lives in the
 * user's XDG config directory at `$XDG_CONFIG_HOME/baander/box.conf` (usually
 * `~/.config/baander/box.conf`); tests load a path of their own.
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

    /**
     * Changes refresh-rate matching and rewrites the configuration atomically, keeping
     * comments and unrelated keys. The file stays 0600 or 0644 (never group/world writable).
     */
    bool setRefreshRateMatching(bool enabled, QString *error = nullptr);
    /** Writes this configuration atomically, preserving comments and unrelated keys. */
    bool save(QString *error = nullptr) const;

    /**
     * Validates an http/https origin with no path, query, credentials or fragment and returns
     * it normalized, or an empty string with `error` set. Accepts an empty result as failure.
     */
    static QString normalizeServerUrl(const QString &text, QString *error = nullptr);

    /**
     * Updates server_url in `path` atomically without loading the rest of the file.
     * Creates the file with 0644 when absent; preserves 0600/0644 on an existing regular file.
     */
    static bool persistServerUrl(const QString &path, const QUrl &serverBaseUrl,
                                 QString *error = nullptr);

    /**
     * Updates refresh_rate_matching in `path` atomically without loading the rest of the file.
     * Creates the file with 0644 when absent; preserves 0600/0644 on an existing regular file.
     */
    static bool persistRefreshRateMatching(const QString &path, bool enabled,
                                           QString *error = nullptr);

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
