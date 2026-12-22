#pragma once

#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <QString>

namespace baander::core {

/** Keeps the client core's private entries as 0600 files below one directory. */
class QtPrivateStorage final : public client::Storage
{
public:
    explicit QtPrivateStorage(QString directory) : directory_(std::move(directory)) {}

    const QString &directory() const { return directory_; }
    QString path(std::string_view name) const;

    std::expected<std::optional<std::string>, std::string> read(std::string_view name) override;
    std::expected<void, std::string> write(std::string_view name, std::string_view bytes) override;
    std::expected<void, std::string> remove(std::string_view name) override;
    std::vector<std::string> list(std::string_view folder) override;

private:
    QString directory_;
};

/** Writes the client core's log lines to Qt's log. */
class QtLog final : public client::Log
{
public:
    void warning(std::string_view line) override;
};

} // namespace baander::core
