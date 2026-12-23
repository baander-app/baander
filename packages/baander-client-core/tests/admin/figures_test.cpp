#include "baander/client/admin/figures.h"

#include "support/print.h"

#include <doctest/doctest.h>

#include <array>

using namespace baander::client;

TEST_CASE("figures are written for a person")
{
    CHECK(fixedText(2.25, 1) == "2.3");
    CHECK(fixedText(-0.04, 1) == "0.0");
    CHECK(groupedText(999) == "999");
    CHECK(groupedText(1'234'567) == "1,234,567");
    CHECK(groupedText(-1234) == "-1,234");
    CHECK(groupedText(-123) == "-123");
    CHECK(percentageText(80) == "80.0%");
    CHECK(percentageText(33.36) == "33.4%");
    CHECK(bytesText(0) == "0 B");
    CHECK(bytesText(1536) == "1.5 KB");
    CHECK(bytesText(150.0 * 1024 * 1024) == "150 MB");
    CHECK(secondsText(59.9) == "59s");
    CHECK(secondsText(185) == "3m 5s");
    CHECK(secondsText(7800) == "2h 10m");
    CHECK(secondsText(86400 * 4 + 7800) == "4d 2h 10m");
    CHECK(uptimeText(59) == "0m");
    CHECK(uptimeText(7800) == "2h 10m");
    CHECK(playingTimeText(0) == "0s");
    CHECK(playingTimeText(300) == "5m");
    CHECK(playingTimeText(5400) == "1h 30m");
    CHECK(playingTimeText(183'600) == "2d 3h");
    CHECK(millisecondsText(850) == "850ms");
    CHECK(millisecondsText(1400) == "1.4s");
    CHECK(millisecondsText(119'600) == "2m 0s");
    CHECK(microsecondsText(900) == "900 µs");
    CHECK(microsecondsText(1400) == "1.4 ms");
    CHECK(figureText(Json()) == "—");
    CHECK(figureText(12) == "12");
    CHECK(figureText(1.5) == "1.5");
    CHECK(capitalized("queued") == "Queued");
    CHECK(capitalized("").empty());
}

TEST_CASE("a word that has no label stands for itself")
{
    constexpr auto kLabels = std::to_array<Label>({{"fixed_window", "Fixed Window"}});
    CHECK(labelIn(kLabels, "fixed_window") == "Fixed Window");
    CHECK(labelIn(kLabels, "token_bucket") == "token_bucket");
    CHECK(labelIn(kLabels, "token_bucket", "Unknown") == "Unknown");
}

TEST_CASE("a number is read as a person writes it")
{
    CHECK(enteredNumber(" 007 ") == Json(7));
    CHECK(enteredNumber("-12") == Json(-12));
    CHECK(enteredNumber("+0.5") == Json(0.5));
    CHECK(enteredNumber(" .5") == Json(0.5));
    CHECK(enteredNumber("0") == Json(0));
    for (const char *text : {"", " ", ".", "-", "- 5", "5s", "[1]", "null", "seven", "1 2", "0x10", "1,5", "true", "1e999"}) {
        CAPTURE(text);
        CHECK_FALSE(enteredNumber(text));
    }
}

TEST_CASE("a text loses what a terminal would obey and keeps its lines")
{
    CHECK(withoutTerminalCodes("\x1b[31mred\x1b[0m text\n\tnext") == "red text\n\tnext");
    CHECK(withoutTerminalCodes("\x1b]0;title\x07" "after\x7f") == "after");
    CHECK(withoutTerminalCodes("Bånder") == "Bånder");
}
