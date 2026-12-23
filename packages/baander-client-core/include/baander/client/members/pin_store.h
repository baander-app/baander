#pragma once

#include "baander/client/base/loop.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/time.h"
#include "baander/client/platform/pin_hasher.h"
#include "baander/client/platform/storage.h"

#include <expected>
#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

struct PinResult
{
    enum class Status {
        Ok,
        NoPin,
        Wrong,
        Locked,
        /** Not 4 to 12 digits. */
        Invalid,
        /** The stored PIN could not be read, hashed or saved. */
        Failed,
    };

    Status status = Status::Ok;
    int attemptsLeft = 0;
    seconds lockedFor{0};
    /** What to show, empty when all is well. */
    std::string message{};

    bool ok() const { return status == Status::Ok; }
};

/**
 * The PINs of the members of a shared device, kept as salted Argon2id hashes. Five wrong ones in a row
 * lock that member's entry for a minute, also across a restart.
 *
 * A stored PIN that cannot be read still guards its member: nothing matches it and no new PIN replaces
 * it. Only erase() removes it, which the app may call after the member has signed in again.
 */
class PinStore
{
public:
    static constexpr int kAttempts = 5;
    static constexpr seconds kLock{60};

    PinStore(Storage &storage, PinHasher &hasher, Loop &loop) : storage_(storage), hasher_(hasher), loop_(loop) {}

    /** The storage entry of this member's PIN. */
    static std::string entry(std::string_view memberId);

    bool has(std::string_view memberId) const;
    PinResult check(std::string_view memberId, std::string_view pin);
    /** Sets the first PIN of a member too, who needs no current one. */
    PinResult change(std::string_view memberId, std::string_view current, std::string_view next);
    std::expected<void, std::string> erase(std::string_view memberId);

    int attemptsLeft(std::string_view memberId) const;
    /** Whole seconds, rounded up; 0 when the member may try. */
    seconds lockedFor(std::string_view memberId) const;

    /** The id of a member whose PIN was set, changed or erased. */
    Signal<const std::string &> changed;
    /** The id of a member who may try no PIN for a while. Nothing announces the end of that. */
    Signal<const std::string &> locked;

private:
    struct Record
    {
        std::string salt;
        std::string hash{};
        Argon2Cost cost{};
        int failedAttempts = 0;
        /** The epoch when there is no lock. */
        WallTime lockedUntil{};
    };
    using Read = std::expected<std::optional<Record>, std::string>;

    Read read(std::string_view memberId) const;
    std::expected<void, std::string> save(std::string_view memberId, const Record &record);
    PinResult check(std::string_view memberId, Record record, std::string_view pin);
    PinResult lock(std::string_view memberId, Record &record);
    seconds lockLeft(const Record &record) const;

    Storage &storage_;
    PinHasher &hasher_;
    Loop &loop_;
};

} // namespace baander::client
