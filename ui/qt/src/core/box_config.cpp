#include "core/box_config.h"

#include <QDir>
#include <QFile>
#include <QFileInfo>
#include <QHash>
#include <QList>
#include <QStandardPaths>
#include <QStringList>
#include <QUuid>

#include <cerrno>
#include <cstring>
#include <fcntl.h>
#include <sys/stat.h>
#include <unistd.h>

namespace baander::core {

namespace {

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

QString errnoText()
{
    return QString::fromLocal8Bit(std::strerror(errno));
}

QString replaceConfigValue(QString text, const QString &key, const QString &value, bool *found)
{
    const QString newline = text.contains(QStringLiteral("\r\n")) ? QStringLiteral("\r\n")
                                                                  : QStringLiteral("\n");
    bool replaced = false;
    QStringList lines = text.split(QLatin1Char('\n'));
    for (QString &line : lines) {
        const bool carriageReturn = line.endsWith(QLatin1Char('\r'));
        QString content = line;
        if (carriageReturn) content.chop(1);
        const QString trimmed = content.trimmed();
        if (trimmed.isEmpty() || trimmed.startsWith(QLatin1Char('#'))) continue;
        const qsizetype separator = content.indexOf(QLatin1Char('='));
        if (separator <= 0) continue;
        const QString lineKey = content.left(separator).trimmed();
        const bool legacyRefresh = key == QStringLiteral("refresh_rate_matching")
                                   && lineKey == QStringLiteral("refresh_rate_switching");
        if (lineKey != key && !legacyRefresh) continue;
        if (legacyRefresh) {
            const qsizetype keyStart = content.indexOf(lineKey);
            qsizetype valueStart = separator + 1;
            while (valueStart < content.size() && content.at(valueStart).isSpace()) ++valueStart;
            const QString gap = content.mid(separator + 1, valueStart - separator - 1);
            content = content.left(keyStart) + key + QLatin1Char('=') + gap + value;
        } else {
            qsizetype valueStart = separator + 1;
            while (valueStart < content.size() && content.at(valueStart).isSpace()) ++valueStart;
            content = content.left(valueStart) + value;
        }
        line = content + (carriageReturn ? QStringLiteral("\r") : QString());
        replaced = true;
    }
    QString result = lines.join(QLatin1Char('\n'));
    if (!replaced) {
        if (!result.isEmpty() && !result.endsWith(QLatin1Char('\n'))) result += newline;
        result += key + QLatin1Char('=') + value + newline;
    }
    if (found != nullptr) *found = replaced;
    return result;
}

bool atomicWriteConfig(const QString &path, const QByteArray &data, QString *error)
{
    const QFileInfo info(path);
    const QString directoryPath = info.absolutePath();
    if (!QDir().mkpath(directoryPath)) {
        setError(error, QStringLiteral("Could not create directory %1.").arg(directoryPath));
        return false;
    }

    const QByteArray target = QFile::encodeName(path);
    mode_t mode = 0644;
    struct stat existing {};
    if (::lstat(target.constData(), &existing) == 0) {
        if (S_ISLNK(existing.st_mode)) {
            setError(error, QStringLiteral("Refusing to write box configuration %1 because it is a symbolic link.").arg(path));
            return false;
        }
        if (!S_ISREG(existing.st_mode)) {
            setError(error, QStringLiteral("Box configuration %1 is not a regular file.").arg(path));
            return false;
        }
        const mode_t current = existing.st_mode & 0777;
        mode = (current & 0044) != 0 ? 0644 : 0600;
    } else if (errno != ENOENT) {
        setError(error, QStringLiteral("Could not inspect %1: %2").arg(path, errnoText()));
        return false;
    }

    const QString temporary = path + QStringLiteral(".tmp-") + QUuid::createUuid().toString(QUuid::Id128);
    const QByteArray temporaryBytes = QFile::encodeName(temporary);
    const int fd = ::open(temporaryBytes.constData(), O_WRONLY | O_CREAT | O_EXCL | O_NOFOLLOW | O_CLOEXEC, 0600);
    if (fd < 0) {
        setError(error, QStringLiteral("Could not create %1: %2").arg(temporary, errnoText()));
        return false;
    }
    if (::fchmod(fd, mode) != 0) {
        const QString message = errnoText();
        ::close(fd);
        ::unlink(temporaryBytes.constData());
        setError(error, QStringLiteral("Could not set permissions on %1: %2").arg(temporary, message));
        return false;
    }

    qsizetype written = 0;
    while (written < data.size()) {
        const ssize_t result = ::write(fd, data.constData() + written,
                                       static_cast<size_t>(data.size() - written));
        if (result < 0) {
            if (errno == EINTR) continue;
            const QString message = errnoText();
            ::close(fd);
            ::unlink(temporaryBytes.constData());
            setError(error, QStringLiteral("Could not write %1: %2").arg(temporary, message));
            return false;
        }
        written += result;
    }
    if (::fsync(fd) != 0) {
        const QString message = errnoText();
        ::close(fd);
        ::unlink(temporaryBytes.constData());
        setError(error, QStringLiteral("Could not sync %1: %2").arg(temporary, message));
        return false;
    }
    if (::close(fd) != 0) {
        const QString message = errnoText();
        ::unlink(temporaryBytes.constData());
        setError(error, QStringLiteral("Could not close %1: %2").arg(temporary, message));
        return false;
    }
    if (::rename(temporaryBytes.constData(), target.constData()) != 0) {
        const QString message = errnoText();
        ::unlink(temporaryBytes.constData());
        setError(error, QStringLiteral("Could not move %1 into place: %2").arg(path, message));
        return false;
    }

    const QByteArray directoryBytes = QFile::encodeName(directoryPath);
    const int directoryFd = ::open(directoryBytes.constData(), O_RDONLY | O_DIRECTORY | O_CLOEXEC);
    if (directoryFd >= 0) {
        ::fsync(directoryFd);
        ::close(directoryFd);
    }
    return true;
}

bool readConfigText(const QString &path, QString *text, QString *error)
{
    QFileInfo info(path);
    if (info.isSymLink()) {
        setError(error, QStringLiteral("Refusing to write box configuration %1 because it is a symbolic link.").arg(path));
        return false;
    }
    QFile file(path);
    if (!QFileInfo::exists(path)) {
        text->clear();
        return true;
    }
    if (!file.open(QIODevice::ReadOnly | QIODevice::Text)) {
        setError(error, QStringLiteral("Could not read the box configuration %1: %2")
                            .arg(path, file.errorString()));
        return false;
    }
    *text = QString::fromUtf8(file.readAll());
    return true;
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

QString normalizedServerUrl(const QString &text, QString *error)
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

bool validCecPhysicalAddress(const QString &text)
{
    const QStringList parts = text.trimmed().split(QLatin1Char('.'));
    if (parts.size() != 4) return false;
    quint16 value = 0;
    for (const QString &part : parts) {
        if (part.size() != 1) return false;
        bool ok = false;
        const uint digit = part.toUInt(&ok, 16);
        if (!ok || digit > 0xF) return false;
        value = static_cast<quint16>((value << 4) | digit);
    }
    return value != 0 && value != 0xFFFF;
}

} // namespace

QString defaultDeviceName()
{
    return QStringLiteral("Bånder TV");
}

QString BoxConfig::defaultPath()
{
    QString configHome = QStandardPaths::writableLocation(QStandardPaths::GenericConfigLocation);
    if (configHome.isEmpty()) configHome = QDir::homePath() + QStringLiteral("/.config");
    return QDir(configHome).filePath(QStringLiteral("baander/box.conf"));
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
    const QString cecDevice = values.value(QStringLiteral("cec_device")).trimmed();
    if (!cecDevice.isEmpty()) {
        if (!cecDevice.startsWith(QLatin1Char('/'))) {
            const QString message = QStringLiteral("The box configuration %1 has an invalid cec_device: %2")
                                        .arg(path, cecDevice);
            config.error_ = message;
            setError(error, message);
            return config;
        }
        config.cecDevice_ = cecDevice;
    }
    const QString cecPhysicalAddress = values.value(QStringLiteral("cec_physical_address")).trimmed();
    if (!cecPhysicalAddress.isEmpty()) {
        if (!validCecPhysicalAddress(cecPhysicalAddress)) {
            const QString message = QStringLiteral("The box configuration %1 has an invalid cec_physical_address: %2")
                                        .arg(path, cecPhysicalAddress);
            config.error_ = message;
            setError(error, message);
            return config;
        }
        config.cecPhysicalAddress_ = cecPhysicalAddress;
    }
    config.valid_ = true;
    config.error_.clear();
    setError(error, {});
    return config;
}

QString BoxConfig::normalizeServerUrl(const QString &text, QString *error)
{
    return normalizedServerUrl(text, error);
}

bool BoxConfig::persistServerUrl(const QString &path, const QUrl &serverBaseUrl, QString *error)
{
    const QString normalized = normalizedServerUrl(serverBaseUrl.toString(), error);
    if (normalized.isEmpty()) return false;
    QString text;
    if (!readConfigText(path, &text, error)) return false;
    bool found = false;
    text = replaceConfigValue(text, QStringLiteral("server_url"), normalized, &found);
    if (!atomicWriteConfig(path, text.toUtf8(), error)) return false;
    setError(error, {});
    return true;
}

bool BoxConfig::persistRefreshRateMatching(const QString &path, bool enabled, QString *error)
{
    QString text;
    if (!readConfigText(path, &text, error)) return false;
    bool found = false;
    text = replaceConfigValue(text, QStringLiteral("refresh_rate_matching"),
                              enabled ? QStringLiteral("on") : QStringLiteral("off"), &found);
    if (!atomicWriteConfig(path, text.toUtf8(), error)) return false;
    setError(error, {});
    return true;
}

bool BoxConfig::setRefreshRateMatching(bool enabled, QString *error)
{
    if (path_.isEmpty()) {
        setError(error, QStringLiteral("The box configuration has no file path."));
        return false;
    }
    if (!persistRefreshRateMatching(path_, enabled, error)) return false;
    refreshRateMatching_ = enabled;
    error_.clear();
    return true;
}

bool BoxConfig::save(QString *error) const
{
    if (path_.isEmpty()) {
        setError(error, QStringLiteral("The box configuration has no file path."));
        return false;
    }
    QString text;
    if (!readConfigText(path_, &text, error)) return false;
    if (!serverBaseUrl_.isEmpty()) {
        text = replaceConfigValue(text, QStringLiteral("server_url"),
                                  serverBaseUrl_.toString(QUrl::FullyEncoded), nullptr);
    }
    if (!deviceName_.isEmpty()) {
        text = replaceConfigValue(text, QStringLiteral("device_name"), deviceName_, nullptr);
    }
    text = replaceConfigValue(text, QStringLiteral("refresh_rate_matching"),
                              refreshRateMatching_ ? QStringLiteral("on") : QStringLiteral("off"), nullptr);
    if (!atomicWriteConfig(path_, text.toUtf8(), error)) return false;
    setError(error, {});
    return true;
}

} // namespace baander::core
