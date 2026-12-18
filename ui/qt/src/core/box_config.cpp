#include "core/box_config.h"

#include <QFile>
#include <QHash>
#include <QList>
#include <QStringList>

namespace baander::core {

namespace {

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

QString unquote(QString value)
{
    value = value.trimmed();
    if (value.size() >= 2) {
        const QChar first = value.front();
        const QChar last = value.back();
        if ((first == QLatin1Char('"') && last == QLatin1Char('"'))
            || (first == QLatin1Char('\'') && last == QLatin1Char('\''))) {
            value = value.mid(1, value.size() - 2);
        }
    }
    return value;
}

QUrl parseServerUrl(const QString &text)
{
    const QUrl url(text, QUrl::StrictMode);
    if (!url.isValid() || url.isEmpty()) return {};
    if (url.scheme() != QStringLiteral("http") && url.scheme() != QStringLiteral("https")) return {};
    if (url.host().isEmpty()) return {};
    if (url.hasQuery() || url.hasFragment() || !url.userName().isEmpty() || !url.password().isEmpty()) return {};
    if (!url.path().isEmpty() && url.path() != QStringLiteral("/")) return {};
    return url;
}

} // namespace

QString defaultDeviceName()
{
    return QStringLiteral("Bånder TV");
}

QString BoxConfig::defaultPath()
{
    return QStringLiteral("/etc/baander/box.conf");
}

BoxConfig BoxConfig::load(const QString &path, QString *error)
{
    BoxConfig config;
    config.path_ = path;

    QFile file(path);
    if (!file.open(QIODevice::ReadOnly | QIODevice::Text)) {
        const QString message = QStringLiteral("Could not read the box configuration %1: %2")
                                    .arg(path, file.errorString());
        config.error_ = message;
        setError(error, message);
        return config;
    }

    QHash<QString, QString> values;
    const QStringList lines = QString::fromUtf8(file.readAll()).split(QLatin1Char('\n'));
    for (const QString &rawLine : lines) {
        const QString line = rawLine.trimmed();
        if (line.isEmpty() || line.startsWith(QLatin1Char('#'))) continue;
        const qsizetype separator = line.indexOf(QLatin1Char('='));
        if (separator <= 0) continue;
        const QString key = line.left(separator).trimmed();
        const QString value = unquote(line.mid(separator + 1));
        values.insert(key, value);
    }

    const QString serverText = values.value(QStringLiteral("server_url"),
                                             values.value(QStringLiteral("server.base_url")));
    if (serverText.isEmpty()) {
        const QString message = QStringLiteral("The box configuration %1 has no server_url.").arg(path);
        config.error_ = message;
        setError(error, message);
        return config;
    }
    const QUrl server = parseServerUrl(serverText);
    if (server.isEmpty()) {
        const QString message = QStringLiteral("The box configuration %1 has an invalid server_url: %2")
                                    .arg(path, serverText);
        config.error_ = message;
        setError(error, message);
        return config;
    }

    const QString deviceName = values.value(QStringLiteral("device_name"));
    config.serverBaseUrl_ = server;
    config.deviceName_ = deviceName.isEmpty() ? defaultDeviceName() : deviceName;
    QString refreshText = values.value(QStringLiteral("refresh_rate_matching"));
    if (refreshText.isEmpty()) refreshText = values.value(QStringLiteral("refresh_rate_switching"));
    if (!refreshText.isEmpty()) {
        const QString normalized = refreshText.trimmed().toLower();
        if (normalized == QStringLiteral("true") || normalized == QStringLiteral("yes")
            || normalized == QStringLiteral("on") || normalized == QStringLiteral("1")) {
            config.refreshRateMatching_ = true;
        } else if (normalized == QStringLiteral("false") || normalized == QStringLiteral("no")
                   || normalized == QStringLiteral("off") || normalized == QStringLiteral("0")) {
            config.refreshRateMatching_ = false;
        } else {
            const QString message = QStringLiteral("The box configuration %1 has an invalid refresh_rate_matching: %2")
                                        .arg(path, refreshText);
            config.error_ = message;
            setError(error, message);
            return config;
        }
    }
    config.valid_ = true;
    config.error_.clear();
    setError(error, {});
    return config;
}

} // namespace baander::core
