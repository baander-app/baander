#pragma once

#include "baander/client/platform/files.h"

#include <QObject>
#include <QString>
#include <QThreadPool>

#include <functional>
#include <optional>

namespace baander::core {

/**
 * The files of this computer for the client core. Worker threads write and hash them, because a slow
 * disk would otherwise hold up the event loop.
 */
class QtFiles final : public client::Files
{
public:
    /** Bytes this person may store in a folder, or nothing when unknown. */
    using FreeSpace = std::function<std::optional<qint64>(const QString &folder)>;

    static std::optional<qint64> availableBytes(const QString &folder);

    explicit QtFiles(FreeSpace freeSpace = availableBytes);
    ~QtFiles() override;

    std::optional<std::int64_t> size(std::string_view path) const override;
    bool exists(std::string_view path) const override;
    std::optional<std::int64_t> freeSpace(std::string_view folder) const override;
    bool createFolder(std::string_view folder) override;
    bool canStoreIn(std::string_view folder) override;
    bool rename(std::string_view from, std::string_view to) override;
    bool remove(std::string_view path) override;
    std::unique_ptr<client::FileWriter> writer() override;
    std::unique_ptr<client::FileDigest> sha256(std::string_view path, std::function<void(std::optional<std::string>)> done) override;
    std::string composed(std::string_view text) const override;
    std::string caseFolded(std::string_view text) const override;

private:
    FreeSpace freeSpace_;
    /** Takes the results of the worker threads to this object's thread. */
    QObject results_;
    QThreadPool writing_;
    QThreadPool hashing_;
};

} // namespace baander::core
