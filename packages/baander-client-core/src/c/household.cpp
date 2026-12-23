#include "c/household.h"

#include <utility>

namespace baander::client::c {

std::optional<Household> householdWith(const baander_pin_hasher *table)
{
    if (table == nullptr) return Household{};
    if (table->size < sizeof(baander_pin_hasher) || !table->argon2id) return std::nullopt;
    return Household{.pinHasher = *table};
}

std::expected<std::string, std::string> PlatformPinHasher::argon2id(std::string_view pin, std::string_view salt, const Argon2Cost &cost,
                                                                    std::size_t bytes)
{
    if (platform_.ended) return std::unexpected("The client has ended.");
    const baander_pin request{
        .size = sizeof(baander_pin),
        .digits = bytesOf(pin),
        .salt = bytesOf(salt),
        .memory_kib = static_cast<std::int32_t>(cost.memoryKiB),
        .iterations = static_cast<std::int32_t>(cost.iterations),
        .lanes = static_cast<std::int32_t>(cost.lanes),
        .hash_size = bytes,
    };
    baander_output output;
    if (table_.argon2id(platform_.table.context, &request, &output) != BAANDER_DONE) return std::unexpected(std::move(output.text));
    if (output.text.size() != bytes) return std::unexpected("The hash of the PIN has the wrong size.");
    return std::move(output.text);
}

} // namespace baander::client::c
