#include "baander/client/members/pin_store.h"

#include "baander/client/base/encoding.h"
#include "baander/client/base/json.h"
#include "baander/client/base/sha256.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

using Status = PinResult::Status;

constexpr std::size_t kShortest = 4;
constexpr std::size_t kLongest = 12;
constexpr std::size_t kSaltSize = 16;
constexpr std::size_t kHashSize = 32;

PinResult failed(std::string reason)
{
    return {.status = Status::Failed, .attemptsLeft = PinStore::kAttempts, .message = std::move(reason)};
}

bool isPin(std::string_view text)
{
    return text.size() >= kShortest && text.size() <= kLongest
        && std::ranges::all_of(text, [](char character) { return character >= '0' && character <= '9'; });
}

PinResult wrong(std::string message, int left)
{
    message += ' ' + std::to_string(left) + (left == 1 ? " attempt left." : " attempts left.");
    return {.status = Status::Wrong, .attemptsLeft = left, .message = std::move(message)};
}

/** Takes the same time wherever the texts differ. */
bool sameSecret(std::string_view left, std::string_view right)
{
    if (left.size() != right.size()) return false;
    unsigned char difference = 0;
    for (std::size_t i = 0; i < left.size(); ++i) difference |= static_cast<unsigned char>(left[i] ^ right[i]);
    return difference == 0;
}

bool isBearable(const Argon2Cost &cost)
{
    return cost.lanes >= 1 && cost.lanes <= 16 && cost.iterations >= 1 && cost.iterations <= 100
        && cost.memoryKiB >= 8 * cost.lanes && cost.memoryKiB <= 1024 * 1024;
}

/** 0, which no hash accepts, for a number out of range. */
std::uint32_t costOf(const Json &number, std::uint32_t standard)
{
    const std::int64_t value = number.integer(standard);
    return value > 0 && value <= 1024 * 1024 ? static_cast<std::uint32_t>(value) : 0;
}

} // namespace

std::string PinStore::entry(std::string_view memberId)
{
    return "pins/" + hexEncode(sha256(memberId)) + ".pin.json";
}

PinStore::Read PinStore::read(std::string_view memberId) const
{
    auto bytes = storage_.read(entry(memberId));
    if (!bytes) return std::unexpected(std::move(bytes.error()));
    if (!*bytes) return std::nullopt;
    const auto json = Json::parse(**bytes);
    if (json && json->isObject() && (*json)["version"].integer() != 1) {
        return std::unexpected("The PIN file for member " + std::string(memberId) + " has an unknown version.");
    }
    if (json && json->isObject()) {
        const Argon2Cost standard;
        const Record record{
            .salt = base64Decode((*json)["salt"].string()).value_or(std::string()),
            .hash = base64Decode((*json)["hash"].string()).value_or(std::string()),
            .cost = {
                .memoryKiB = costOf((*json)["memoryKiB"], standard.memoryKiB),
                .iterations = costOf((*json)["iterations"], standard.iterations),
                .lanes = costOf((*json)["lanes"], standard.lanes),
            },
            .failedAttempts = static_cast<int>(std::clamp<std::int64_t>((*json)["failedAttempts"].integer(), 0, kAttempts)),
            .lockedUntil = WallTime(milliseconds(std::max<std::int64_t>(0, (*json)["lockedUntilMs"].integer()))),
        };
        if (record.salt.size() == kSaltSize && record.hash.size() == kHashSize && isBearable(record.cost)) return record;
    }
    return std::unexpected("The PIN file for member " + std::string(memberId) + " is malformed.");
}

std::expected<void, std::string> PinStore::save(std::string_view memberId, const Record &record)
{
    return storage_.write(entry(memberId), Json::object({
        {"version", 1},
        {"salt", base64Encode(record.salt)},
        {"hash", base64Encode(record.hash)},
        {"memoryKiB", record.cost.memoryKiB},
        {"iterations", record.cost.iterations},
        {"lanes", record.cost.lanes},
        {"failedAttempts", record.failedAttempts},
        {"lockedUntilMs", record.lockedUntil.time_since_epoch().count()},
    }).dump());
}

bool PinStore::has(std::string_view memberId) const
{
    if (memberId.empty()) return false;
    const auto bytes = storage_.read(entry(memberId));
    return !bytes || bytes->has_value();
}

PinResult PinStore::check(std::string_view memberId, std::string_view pin)
{
    if (memberId.empty()) return failed("No member was named.");
    auto stored = read(memberId);
    if (!stored) return failed(std::move(stored.error()));
    if (*stored) return check(memberId, std::move(**stored), pin);
    return {.status = Status::NoPin, .attemptsLeft = kAttempts, .message = "This member has no PIN."};
}

PinResult PinStore::check(std::string_view memberId, Record record, std::string_view pin)
{
    if (record.lockedUntil > loop_.wallNow() + kLock) return lock(memberId, record);
    if (const seconds left = lockLeft(record); left > seconds(0)) {
        return {.status = Status::Locked, .lockedFor = left, .message = "Locked for " + std::to_string(left.count()) + " seconds."};
    }
    const bool wasLocked = record.lockedUntil != WallTime();
    if (wasLocked) record.failedAttempts = 0;
    record.lockedUntil = {};
    if (record.failedAttempts >= kAttempts) return lock(memberId, record);

    auto hash = hasher_.argon2id(pin, record.salt, record.cost, record.hash.size());
    if (!hash) return failed(std::move(hash.error()));
    const bool matches = sameSecret(*hash, record.hash);
    if (matches && !wasLocked && record.failedAttempts == 0) return {.attemptsLeft = kAttempts};

    record.failedAttempts = matches ? 0 : record.failedAttempts + 1;
    if (record.failedAttempts >= kAttempts) return lock(memberId, record);
    if (auto saved = save(memberId, record); !saved) return failed(std::move(saved.error()));
    if (matches) return {.attemptsLeft = kAttempts};
    return wrong("That PIN is incorrect.", kAttempts - record.failedAttempts);
}

PinResult PinStore::lock(std::string_view memberId, Record &record)
{
    record.lockedUntil = loop_.wallNow() + kLock;
    if (auto saved = save(memberId, record); !saved) return failed(std::move(saved.error()));
    return {.status = Status::Locked, .lockedFor = kLock, .message = "Locked for " + std::to_string(kLock.count()) + " seconds."};
}

PinResult PinStore::change(std::string_view memberId, std::string_view current, std::string_view next)
{
    if (memberId.empty()) return failed("No member was named.");
    if (!isPin(next)) return {.status = Status::Invalid, .attemptsLeft = kAttempts, .message = "A PIN is 4 to 12 digits."};
    if (const PinResult checked = check(memberId, current); !checked.ok() && checked.status != Status::NoPin) {
        return checked.status == Status::Wrong ? wrong("The current PIN is incorrect.", checked.attemptsLeft) : checked;
    }
    Record record{.salt = loop_.randomBytes(kSaltSize)};
    auto hash = hasher_.argon2id(next, record.salt, record.cost, kHashSize);
    if (!hash) return failed(std::move(hash.error()));
    record.hash = std::move(*hash);
    if (auto saved = save(memberId, record); !saved) return failed(std::move(saved.error()));
    changed(std::string(memberId));
    return {.attemptsLeft = kAttempts};
}

std::expected<void, std::string> PinStore::erase(std::string_view memberId)
{
    if (!has(memberId)) return {};
    if (auto removed = storage_.remove(entry(memberId)); !removed) return removed;
    changed(std::string(memberId));
    return {};
}

seconds PinStore::lockLeft(const Record &record) const
{
    const WallTime now = loop_.wallNow();
    if (record.lockedUntil <= now) return seconds(0);
    // A clock that was set back makes the lock longer. It lasts a minute from the next attempt then.
    return std::min(kLock, std::chrono::ceil<seconds>(record.lockedUntil - now));
}

seconds PinStore::lockedFor(std::string_view memberId) const
{
    const Read stored = memberId.empty() ? Read(std::nullopt) : read(memberId);
    return stored && *stored ? lockLeft(**stored) : seconds(0);
}

int PinStore::attemptsLeft(std::string_view memberId) const
{
    const Read stored = memberId.empty() ? Read(std::nullopt) : read(memberId);
    if (!stored || !*stored) return kAttempts;
    if (lockLeft(**stored) > seconds(0)) return 0;
    return (*stored)->lockedUntil == WallTime() ? kAttempts - (*stored)->failedAttempts : kAttempts;
}

} // namespace baander::client
