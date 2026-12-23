#include "playback/music_storage.h"

#include "core/bridge/convert.h"

#include <QDir>
#include <QFile>
#include <QFileInfo>
#include <QSaveFile>
#include <QStandardPaths>

namespace baander::playback {

namespace {

constexpr std::string_view kLoudness = "loudness-cache.json";

std::unexpected<std::string> failure(const QFileDevice &file)
{
    return std::unexpected(core::toCore(QStringLiteral("%1: %2").arg(file.fileName(), file.errorString())));
}

} // namespace

MusicStorage::MusicStorage()
    : queues_(QStandardPaths::writableLocation(QStandardPaths::AppDataLocation))
    , loudnessPath_(queues_.path(kLoudness))
{
}

std::expected<std::optional<std::string>, std::string> MusicStorage::read(std::string_view name)
{
    if (name != kLoudness) return queues_.read(name);
    QFile file(loudnessPath_);
    if (!file.exists()) return std::nullopt;
    if (!file.open(QIODevice::ReadOnly)) return failure(file);
    return file.readAll().toStdString();
}

std::expected<void, std::string> MusicStorage::write(std::string_view name, std::string_view bytes)
{
    if (name != kLoudness) return queues_.write(name, bytes);
    QDir().mkpath(QFileInfo(loudnessPath_).absolutePath());
    QSaveFile file(loudnessPath_);
    if (!file.open(QIODevice::WriteOnly)) return failure(file);
    file.write(bytes.data(), static_cast<qint64>(bytes.size()));
    if (!file.commit()) return failure(file);
    return {};
}

std::expected<void, std::string> MusicStorage::remove(std::string_view name)
{
    if (name != kLoudness) return queues_.remove(name);
    QFile file(loudnessPath_);
    if (file.exists() && !file.remove()) return failure(file);
    return {};
}

} // namespace baander::playback
