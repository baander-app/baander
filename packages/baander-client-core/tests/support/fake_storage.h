#pragma once

#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <functional>
#include <map>
#include <string>
#include <vector>

namespace baander::client::test {

/** Keeps entries in memory and fails when a test says so. */
class FakeStorage final : public Storage
{
public:
    std::expected<std::optional<std::string>, std::string> read(std::string_view name) override
    {
        if (!readFailure.empty()) return std::unexpected(readFailure);
        const auto found = entries.find(name);
        return found == entries.end() ? std::nullopt : std::optional(found->second);
    }

    std::expected<void, std::string> write(std::string_view name, std::string_view bytes) override
    {
        if (!writeFailure.empty()) return std::unexpected(writeFailure);
        entries.insert_or_assign(std::string(name), std::string(bytes));
        ++writes;
        return {};
    }

    std::expected<void, std::string> remove(std::string_view name) override
    {
        if (!writeFailure.empty()) return std::unexpected(writeFailure);
        if (const auto found = entries.find(name); found != entries.end()) entries.erase(found);
        return {};
    }

    std::vector<std::string> list(std::string_view folder) override
    {
        std::vector<std::string> names;
        for (const auto &[name, bytes] : entries) {
            if (name.starts_with(folder)) names.push_back(name);
        }
        return names;
    }

    std::map<std::string, std::string, std::less<>> entries;
    std::string readFailure;
    /** Fails removals too. */
    std::string writeFailure;
    int writes = 0;
};

class FakeLog final : public Log
{
public:
    void warning(std::string_view line) override { lines.emplace_back(line); }

    std::vector<std::string> lines;
};

} // namespace baander::client::test
