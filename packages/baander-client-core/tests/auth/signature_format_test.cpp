#include "baander/client/auth/signature_format.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

std::string element(char tag, std::string contents)
{
    return std::string{tag, static_cast<char>(contents.size())} + contents;
}

std::string signature(std::string r, std::string s)
{
    return element(0x30, element(0x02, std::move(r)) + element(0x02, std::move(s)));
}

const std::string kLong = '\0' + std::string(32, '\xAB');
const std::string kShort = "\x01";

} // namespace

TEST_CASE("a DER signature becomes two numbers of the same width")
{
    CHECK(ecdsaDerToRaw(signature(kLong, kShort), 32) == std::string(32, '\xAB') + std::string(31, '\0') + '\x01');
    CHECK(ecdsaDerToRaw(signature(std::string(1, '\0'), kShort), 2) == std::string("\0\0\0\1", 4));
}

TEST_CASE("a DER length of more than 127 takes its own bytes")
{
    const std::string number = std::string(66, '\x11');
    const std::string numbers = element(0x02, number) + element(0x02, number);
    CHECK(ecdsaDerToRaw("\x30\x81" + std::string(1, static_cast<char>(numbers.size())) + numbers, 66) == number + number);
}

TEST_CASE("another text is refused")
{
    const std::string whole = signature(kLong, kShort);
    for (std::size_t length = 0; length < whole.size(); ++length) {
        CAPTURE(length);
        CHECK_FALSE(ecdsaDerToRaw(whole.substr(0, length), 32));
    }
    CHECK_FALSE(ecdsaDerToRaw(whole + '\0', 32));
    CHECK_FALSE(ecdsaDerToRaw(whole, 31));
    CHECK_FALSE(ecdsaDerToRaw(signature("\xAB", kShort), 32));
    CHECK_FALSE(ecdsaDerToRaw(signature("", kShort), 32));
    CHECK_FALSE(ecdsaDerToRaw(signature(std::string("\0\x01", 2), kShort), 32));
    CHECK_FALSE(ecdsaDerToRaw(element(0x30, element(0x02, kShort) + element(0x02, kShort) + element(0x02, kShort)), 32));
    CHECK_FALSE(ecdsaDerToRaw(std::string("\x30\x81\x06\x02\x01\x01\x02\x01\x01", 9), 32));
}
