#include "core/bridge/qt_storage.h"

#include "core/bridge/convert.h"
#include "core/secure_file.h"

#include <QDir>
#include <QFile>
#include <QFileInfo>

namespace baander::core {

QString QtPrivateStorage::path(std::string_view name) const
{
    return QDir(directory_).filePath(toQt(name));
}

std::expected<std::optional<std::string>, std::string> QtPrivateStorage::read(std::string_view name)
{
    const QString file = path(name);
    // A link that leads nowhere is an entry that cannot be read.
    if (const QFileInfo info(file); !info.exists() && !info.isSymLink()) return std::nullopt;
    QString error;
    const auto contents = readPrivateFile(file, &error);
    if (!contents) return std::unexpected(toCore(error));
    return contents->toStdString();
}

std::expected<void, std::string> QtPrivateStorage::write(std::string_view name, std::string_view bytes)
{
    QString error;
    if (!writePrivateFile(path(name), QByteArrayView(bytes.data(), static_cast<qsizetype>(bytes.size())), true, &error)) {
        return std::unexpected(toCore(error));
    }
    return {};
}

std::expected<void, std::string> QtPrivateStorage::remove(std::string_view name)
{
    QFile file(path(name));
    if (file.exists() && !file.remove()) {
        return std::unexpected(toCore(QStringLiteral("Could not remove %1: %2").arg(file.fileName(), file.errorString())));
    }
    return {};
}

std::vector<std::string> QtPrivateStorage::list(std::string_view folder)
{
    std::vector<std::string> names;
    for (const QString &file : QDir(path(folder)).entryList(QDir::Files)) names.push_back(std::string(folder) + toCore(file));
    return names;
}

void QtLog::warning(std::string_view line)
{
    qWarning("%.*s", static_cast<int>(line.size()), line.data());
}

} // namespace baander::core
