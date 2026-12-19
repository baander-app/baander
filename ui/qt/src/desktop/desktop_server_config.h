#pragma once

#include <QObject>
#include <QSettings>
#include <QString>
#include <QUrl>

#include <memory>

namespace baander::desktop {

/**
 * The desktop client's server address, persisted under the `serverUrl` key of the shared
 * IniFormat user settings (`baander`/`desktop`). When no saved address exists, the
 * BAANDER_SERVER_URL environment variable is used, then the TV box configuration's
 * `server_url`; without one the client shows its server setup screen.
 */
class DesktopServerConfig : public QObject
{
    Q_OBJECT

public:
    explicit DesktopServerConfig(const QString &settingsFile = {}, QObject *parent = nullptr);
    ~DesktopServerConfig() override;

    QString serverUrl() const { return serverUrl_; }
    QUrl baseUrl() const { return QUrl(serverUrl_); }
    bool hasServer() const { return !serverUrl_.isEmpty(); }
    QString settingsFilePath() const;

    /**
     * Validates and saves an http/https base URL with no path, query, credentials or fragment.
     * Passing an empty string clears the saved override and falls back to the environment or
     * box configuration.
     */
    bool setServerUrl(const QString &text, QString *error = nullptr);

    /** The normalized URL, or an empty string with `error` set for an unacceptable address. */
    static QString normalize(const QString &text, QString *error = nullptr);
    /** The configured default: BAANDER_SERVER_URL, then the box configuration, else empty. */
    static QString defaultServerUrl();

private:
    void resolve();

    std::unique_ptr<QSettings> settings_;
    QString serverUrl_;
};

} // namespace baander::desktop
