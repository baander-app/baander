#pragma once

#include <expected>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/**
 * Small named entries that outlive the app, such as `session.json` or `members/members.json`. A name
 * is ASCII and its parts are separated by `/`.
 *
 * The app decides where they are. What holds tokens gets a store that only this user can read. A
 * failure is the system's reason, for a person to read.
 */
class Storage
{
public:
    virtual ~Storage() = default;

    /** Nothing when there is no such entry, which is not a failure. */
    virtual std::expected<std::optional<std::string>, std::string> read(std::string_view name) = 0;
    /** Replaces the whole entry. A write that fails or is cut off leaves the earlier one. */
    virtual std::expected<void, std::string> write(std::string_view name, std::string_view bytes) = 0;
    /** An entry that does not exist counts as removed. */
    virtual std::expected<void, std::string> remove(std::string_view name) = 0;
    /** The full names of the entries in this folder, `logouts/` for example. */
    virtual std::vector<std::string> list(std::string_view folder) = 0;
};

} // namespace baander::client
