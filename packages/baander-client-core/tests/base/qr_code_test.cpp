#include "baander/client/base/qr_code.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

std::string drawn(const QrCode &code, std::size_t row, std::size_t column, std::size_t count)
{
    std::string text;
    for (std::size_t i = 0; i < count; ++i) text += code.at(row).at(column + i) ? '#' : '.';
    return text;
}

} // namespace

TEST_CASE("a QR code has a light border around its finder patterns")
{
    const auto code = qrCode("https://baander.app/device?user_code=BCDF-GHJK");
    REQUIRE(code);
    const std::size_t size = code->size();
    CHECK(size == 41);
    for (const auto &row : *code) CHECK(row.size() == size);
    for (const std::size_t row : {std::size_t(0), std::size_t(3), size - 4, size - 1}) {
        CHECK(drawn(*code, row, 0, size) == std::string(size, '.'));
    }
    for (const std::size_t column : {std::size_t(4), size - 11}) {
        CHECK(drawn(*code, 4, column, 7) == "#######");
        CHECK(drawn(*code, 5, column, 7) == "#.....#");
        CHECK(drawn(*code, 6, column, 7) == "#.###.#");
        CHECK(drawn(*code, 10, column, 7) == "#######");
    }
    CHECK(drawn(*code, 10, 0, 4) == "....");
    CHECK(drawn(*code, 10, size - 4, 4) == "....");
}

TEST_CASE("each text has a QR code of its own, and one that is too long has none")
{
    const std::string text = "https://baander.app/device?user_code=AAAA-BBBB";
    CHECK(qrCode(text) == qrCode(text));
    CHECK(qrCode(text) != qrCode("https://baander.app/device?user_code=CCCC-DDDD"));
    const auto tooLong = qrCode(std::string(3000, 'a'));
    REQUIRE_FALSE(tooLong);
    CHECK(tooLong.error().starts_with("Could not encode the QR code: "));
}
