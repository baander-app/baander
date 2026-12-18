#include "core/secure_file.h"

#include <QDir>
#include <QFile>
#include <QFileInfo>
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

bool checkRegularPrivateFile(const struct stat &st, const QString &path, QString *error)
{
    if (!S_ISREG(st.st_mode)) {
        setError(error, QStringLiteral("Secret path %1 is not a regular file.").arg(path));
        return false;
    }
    if (st.st_uid != ::geteuid()) {
        setError(error, QStringLiteral("Secret file %1 is not owned by this user.").arg(path));
        return false;
    }
    const mode_t mode = st.st_mode & 07777;
    if (mode != 0600) {
        setError(error, QStringLiteral("Refusing secret file %1 with permissions %2; expected 0600.")
                            .arg(path, QString::number(mode, 8).rightJustified(4, QLatin1Char('0'))));
        return false;
    }
    return true;
}

} // namespace

bool writePrivateFile(const QString &path, QByteArrayView data, bool overwrite, QString *error)
{
    const QFileInfo info(path);
    const QString directoryPath = info.absolutePath();
    const bool directoryExisted = QFileInfo::exists(directoryPath);
    if (!QDir().mkpath(directoryPath)) {
        setError(error, QStringLiteral("Could not create directory %1.").arg(directoryPath));
        return false;
    }
    if (!directoryExisted) {
        QFile::setPermissions(directoryPath, QFileDevice::ReadOwner | QFileDevice::WriteOwner | QFileDevice::ExeOwner);
    }

    const QByteArray target = QFile::encodeName(path);
    if (!overwrite) {
        struct stat existing {};
        if (::lstat(target.constData(), &existing) == 0) {
            setError(error, QStringLiteral("Secret file %1 already exists.").arg(path));
            return false;
        }
        if (errno != ENOENT) {
            setError(error, QStringLiteral("Could not inspect %1: %2").arg(path, errnoText()));
            return false;
        }
    }

    const QString temporary = path + QStringLiteral(".tmp-") + QUuid::createUuid().toString(QUuid::Id128);
    const QByteArray temporaryBytes = QFile::encodeName(temporary);
    const int fd = ::open(temporaryBytes.constData(), O_WRONLY | O_CREAT | O_EXCL | O_NOFOLLOW | O_CLOEXEC, 0600);
    if (fd < 0) {
        setError(error, QStringLiteral("Could not create %1: %2").arg(temporary, errnoText()));
        return false;
    }
    if (::fchmod(fd, 0600) != 0) {
        const QString message = errnoText();
        ::close(fd);
        ::unlink(temporaryBytes.constData());
        setError(error, QStringLiteral("Could not set permissions on %1: %2").arg(temporary, message));
        return false;
    }

    qsizetype written = 0;
    while (written < data.size()) {
        const ssize_t result = ::write(fd, data.data() + written, static_cast<size_t>(data.size() - written));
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
    return true;
}

std::optional<QByteArray> readPrivateFile(const QString &path, QString *error)
{
    const QByteArray encoded = QFile::encodeName(path);
    struct stat linkStat {};
    if (::lstat(encoded.constData(), &linkStat) != 0) {
        if (errno == ENOENT) setError(error, QStringLiteral("Secret file %1 does not exist.").arg(path));
        else setError(error, QStringLiteral("Could not inspect %1: %2").arg(path, errnoText()));
        return std::nullopt;
    }
    if (S_ISLNK(linkStat.st_mode)) {
        setError(error, QStringLiteral("Refusing secret file %1 because it is a symbolic link.").arg(path));
        return std::nullopt;
    }
    if (!checkRegularPrivateFile(linkStat, path, error)) return std::nullopt;

    const int fd = ::open(encoded.constData(), O_RDONLY | O_NOFOLLOW | O_CLOEXEC);
    if (fd < 0) {
        setError(error, QStringLiteral("Could not open %1: %2").arg(path, errnoText()));
        return std::nullopt;
    }
    struct stat fileStat {};
    if (::fstat(fd, &fileStat) != 0) {
        const QString message = errnoText();
        ::close(fd);
        setError(error, QStringLiteral("Could not inspect %1: %2").arg(path, message));
        return std::nullopt;
    }
    if (!checkRegularPrivateFile(fileStat, path, error)) {
        ::close(fd);
        return std::nullopt;
    }

    QByteArray contents;
    if (fileStat.st_size > 0) contents.reserve(static_cast<qsizetype>(fileStat.st_size));
    char buffer[4096];
    for (;;) {
        const ssize_t result = ::read(fd, buffer, sizeof(buffer));
        if (result < 0) {
            if (errno == EINTR) continue;
            const QString message = errnoText();
            ::close(fd);
            setError(error, QStringLiteral("Could not read %1: %2").arg(path, message));
            return std::nullopt;
        }
        if (result == 0) break;
        contents.append(buffer, static_cast<qsizetype>(result));
    }
    ::close(fd);
    return contents;
}

} // namespace baander::core
