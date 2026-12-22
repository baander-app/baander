#include "baander/client/base/uuid.h"

#include "baander/client/base/encoding.h"

namespace baander::client {

std::string uuidFromRandom(std::string bytes)
{
    bytes.resize(16);
    bytes[6] = static_cast<char>((bytes[6] & 0x0F) | 0x40);
    bytes[8] = static_cast<char>((bytes[8] & 0x3F) | 0x80);
    std::string text = hexEncode(bytes);
    for (const std::size_t position : {20uz, 16uz, 12uz, 8uz}) text.insert(position, 1, '-');
    return text;
}

bool isUuid(std::string_view text)
{
    if (text.size() != 36) return false;
    for (std::size_t i = 0; i < text.size(); ++i) {
        const char c = text[i];
        const bool hyphen = i == 8 || i == 13 || i == 18 || i == 23;
        const bool digit = (c >= '0' && c <= '9') || (c >= 'a' && c <= 'f') || (c >= 'A' && c <= 'F');
        if (hyphen ? c != '-' : !digit) return false;
    }
    return true;
}

} // namespace baander::client
