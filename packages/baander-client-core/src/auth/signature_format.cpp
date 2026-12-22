#include "baander/client/auth/signature_format.h"

#include <cstdint>

namespace baander::client {

namespace {

using Part = std::expected<std::string_view, std::string>;

constexpr char kSequence = 0x30;
constexpr char kInteger = 0x02;

constexpr bool isNegative(std::string_view integer)
{
    return (static_cast<std::uint8_t>(integer.front()) & 0x80) != 0;
}

/** Takes the contents of one element with this tag off the front of the text (X.690, DER). */
Part takeElement(std::string_view &der, char tag)
{
    if (der.size() < 2 || der.front() != tag) return std::unexpected("The signature lacks an expected DER element.");
    std::size_t length = static_cast<std::uint8_t>(der[1]);
    der.remove_prefix(2);
    if (length >= 0x80) {
        const std::size_t bytes = length & 0x7F;
        if (bytes == 0 || bytes > 2 || bytes > der.size()) return std::unexpected("The signature has a DER length that is not supported.");
        length = 0;
        for (const char byte : der.substr(0, bytes)) length = length << 8 | static_cast<std::uint8_t>(byte);
        der.remove_prefix(bytes);
        if (length < 0x80) return std::unexpected("The signature has a DER length that is not minimal.");
    }
    if (length > der.size()) return std::unexpected("The signature is cut off.");
    const std::string_view contents = der.substr(0, length);
    der.remove_prefix(length);
    return contents;
}

/** A positive DER integer without its sign byte, filled up to the width. */
std::expected<std::string, std::string> takeCoordinate(std::string_view &der, std::size_t width)
{
    const Part element = takeElement(der, kInteger);
    if (!element) return std::unexpected(element.error());
    std::string_view integer = *element;
    if (integer.empty() || isNegative(integer)) return std::unexpected("The signature holds a number that is not positive.");
    if (integer.size() > 1 && integer.front() == 0) {
        integer.remove_prefix(1);
        if (!isNegative(integer)) return std::unexpected("The signature holds a number that is not minimal.");
    }
    if (integer.size() > width) return std::unexpected("The signature belongs to a larger curve.");
    return std::string(width - integer.size(), '\0').append(integer);
}

} // namespace

std::expected<std::string, std::string> ecdsaDerToRaw(std::string_view der, std::size_t width)
{
    const Part sequence = takeElement(der, kSequence);
    if (!sequence) return std::unexpected(sequence.error());
    std::string_view numbers = *sequence;
    const auto r = takeCoordinate(numbers, width);
    if (!r) return r;
    const auto s = takeCoordinate(numbers, width);
    if (!s) return s;
    if (!der.empty() || !numbers.empty()) return std::unexpected("The signature is followed by other bytes.");
    return *r + *s;
}

} // namespace baander::client
