#pragma once

#include "c/platform_services.h"

#include "baander/client/platform/pin_hasher.h"

#include <cstddef>
#include <expected>
#include <optional>
#include <string>
#include <string_view>

namespace baander::client::c {

/** What the app of a household does beside what every app does. */
struct Household
{
    std::optional<baander_pin_hasher> pinHasher;
};

/** Without a table nobody has a PIN. Nothing when its function is missing or it is smaller than the core's. */
std::optional<Household> householdWith(const baander_pin_hasher *table);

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
