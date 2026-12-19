#include "desktop/desktop_server_config.h"

#include "core/box_config.h"

#include <QFileInfo>

namespace baander::desktop {

namespace {

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

} // namespace

DesktopServerConfig::DesktopServerConfig(const QString &settingsFile, QObject *parent)
    : QObject(parent)
{
    if (settingsFile.isEmpty()) {
        settings_ = std::make_unique<QSettings>(QSettings::IniFormat, QSettings::UserScope,
                                                QStringLiteral("baander"), QStringLiteral("desktop"));
    } else {
        settings_ = std::make_unique<QSettings>(settingsFile, QSettings::IniFormat);
    }
    resolve();
}

DesktopServerConfig::~DesktopServerConfig() = default;

QString DesktopServerConfig::settingsFilePath() const
{
    return settings_ ? settings_->fileName() : QString();
}

QString DesktopServerConfig::defaultServerUrl()
{
    const QString environment = qEnvironmentVariable("BAANDER_SERVER_URL").trimmed();
    if (!environment.isEmpty()) {
        QString error;
        const QString normalized = normalize(environment, &error);
        if (!normalized.isEmpty()) return normalized;
    }

    QString boxPath = qEnvironmentVariable("BAANDER_BOX_CONFIG").trimmed();
    if (boxPath.isEmpty()) boxPath = core::BoxConfig::defaultPath();
    if (QFileInfo::exists(boxPath)) {
        const core::BoxConfig box = core::BoxConfig::load(boxPath);
        if (box.isValid() && box.serverBaseUrl().isValid()) {
            QString error;
            const QString normalized = normalize(box.serverBaseUrl().toString(), &error);
            if (!normalized.isEmpty()) return normalized;
        }
    }
    return {};
}

QString DesktopServerConfig::normalize(const QString &text, QString *error)
{
    const QString trimmed = text.trimmed();
    if (trimmed.isEmpty()) {
        setError(error, QStringLiteral("Enter the server address."));
        return {};
    }
    const QUrl url(trimmed, QUrl::StrictMode);
    if (!url.isValid() || url.isEmpty()) {
        setError(error, QStringLiteral("Enter a valid server address."));
        return {};
    }
    const QString scheme = url.scheme().toLower();
    if (scheme != QStringLiteral("http") && scheme != QStringLiteral("https")) {
        setError(error, QStringLiteral("The server address must use http or https."));
        return {};
    }
    if (url.host().isEmpty()) {
        setError(error, QStringLiteral("The server address needs a host name."));
        return {};
    }
    if (url.hasQuery() || url.hasFragment() || !url.userName().isEmpty() || !url.password().isEmpty()) {
        setError(error, QStringLiteral("The server address cannot carry a query, fragment or credentials."));
        return {};
    }
    if (!url.path().isEmpty() && url.path() != QStringLiteral("/")) {
        setError(error, QStringLiteral("The server address cannot carry a path."));
        return {};
    }
    QUrl normalized(url);
    normalized.setScheme(scheme);
    normalized.setPath(QString());
    normalized.setQuery(QString());
    normalized.setFragment(QString());
    const QString result = normalized.toString(QUrl::FullyEncoded);
    if (result.isEmpty()) {
        setError(error, QStringLiteral("Enter a valid server address."));
        return {};
    }
    setError(error, {});
    return result;
}

void DesktopServerConfig::resolve()
{
    if (settings_) {
        const QString stored = settings_->value(QStringLiteral("serverUrl")).toString().trimmed();
        if (!stored.isEmpty()) {
            QString error;
            const QString normalized = normalize(stored, &error);
            if (!normalized.isEmpty()) {
                serverUrl_ = normalized;
                return;
            }
        }
    }
    serverUrl_ = defaultServerUrl();
}

bool DesktopServerConfig::setServerUrl(const QString &text, QString *error)
{
    if (text.trimmed().isEmpty()) {
        if (settings_) {
            settings_->remove(QStringLiteral("serverUrl"));
            settings_->sync();
        }
        serverUrl_ = defaultServerUrl();
        setError(error, {});
        return true;
    }

    QString normalizeError;
    const QString normalized = normalize(text, &normalizeError);
    if (normalized.isEmpty()) {
        setError(error, normalizeError);
        return false;
    }
    if (settings_) {
        settings_->setValue(QStringLiteral("serverUrl"), normalized);
        settings_->sync();
        if (settings_->status() != QSettings::NoError) {
            setError(error, QStringLiteral("Could not save the server address."));
            return false;
        }
    }
    serverUrl_ = normalized;
    setError(error, {});
    return true;
}

} // namespace baander::desktop
