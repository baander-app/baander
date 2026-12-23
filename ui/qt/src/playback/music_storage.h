#pragma once

#include "core/bridge/qt_storage.h"

#include <QString>

namespace baander::playback {

/** The files of the client core's MusicPlayback: 0600 ones for the queues, and one for the measured loudness. */
class MusicStorage final : public client::Storage
{
public:
    MusicStorage();

    /** The default is the application's data location. */
    void setQueueDirectory(const QString &directory) { queues_ = core::QtPrivateStorage(directory); }
    void setLoudnessPath(const QString &path) { loudnessPath_ = path; }

    std::expected<std::optional<std::string>, std::string> read(std::string_view name) override;
    std::expected<void, std::string> write(std::string_view name, std::string_view bytes) override;
    std::expected<void, std::string> remove(std::string_view name) override;
    std::vector<std::string> list(std::string_view folder) override { return queues_.list(folder); }

private:
    core::QtPrivateStorage queues_;
    QString loudnessPath_;
};

} // namespace baander::playback
