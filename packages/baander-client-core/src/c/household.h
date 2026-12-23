#pragma once

#include "c/platform_services.h"

#include "baander/client/platform/pin_hasher.h"

#include <cstddef>
#include <expected>
#include <optional>
#include <string>
#include <string_view>

namespace baander::client::c {

/** The shared device of a household, as its app describes it. */
struct Household
{
    std::string deviceName;
    std::optional<baander_pin_hasher> pinHasher;
};

/** Nothing when a function is missing or a table is smaller than the core's. */
std::optional<Household> copyOf(const baander_household *table);

class PlatformPinHasher final : public PinHasher
{
public:
    PlatformPinHasher(Platform &platform, const baander_pin_hasher &table) : platform_(platform), table_(table) {}

    std::expected<std::string, std::string> argon2id(std::string_view pin, std::string_view salt, const Argon2Cost &cost, std::size_t bytes) override;

private:
    Platform &platform_;
    baander_pin_hasher table_;
};

} // namespace baander::client::c
