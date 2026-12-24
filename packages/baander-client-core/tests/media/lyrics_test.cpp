#include "baander/client/media/lyrics.h"

#include <doctest/doctest.h>

#include <limits>

using namespace baander::client;

namespace {

/** The time of the one line, without an offset. */
double timeOf(std::string tag)
{
    const std::vector<LyricLine> lines = parseLrc("[offset:0]\n[" + tag + "]x");
    return lines.size() == 1 ? lines[0].timestamp : -1;
}

/** How much sooner than its time a line comes with this offset, in seconds. */
double leadOf(std::string value)
{
    return 10 - parseLrc("[offset:" + value + "]\n[00:10]x").at(0).timestamp;
}

} // namespace

TEST_CASE("a song's lines, sorted by the time they are sung")
{
    CHECK(parseLrc("\n[ti:Waterloo]\r\n[offset:500]\n[00:20.00]Second line\r[00:10.50][00:30.25]Repeated line\n[ar:ABBA]\nmalformed line\n[00:40]")
          == std::vector<LyricLine>{
              {10, "Repeated line", "00:10"}, {19.5, "Second line", "00:20"}, {29.75, "Repeated line", "00:30"}, {39.5, "", "00:40"}});
    CHECK(parseLrc("").empty());
}

TEST_CASE("lines without an offset come a moment early, and none before the start")
{
    const std::vector<LyricLine> lines = parseLrc("[00:10.00]Line\n[00:00.10]Start");
    REQUIRE(lines.size() == 2);
    CHECK(lines[0].timestamp == 0);
    CHECK(lines[1].timestamp == doctest::Approx(9.85));
}

TEST_CASE("brackets in the text of a line")
{
    const auto textOf = [](const char *text) { return parseLrc(text).at(0).text; };
    CHECK(textOf("[00:10.00][Chorus] Hey") == "[Chorus] Hey");
    CHECK(textOf("[00:10.00]Hey [hey]") == "Hey [hey]");
    CHECK(textOf("[00:10.00] [Agnetha: solo]") == "[Agnetha: solo]");
    CHECK(parseLrc("[00:10.00] [00:20.00]Hey").size() == 2);
}

TEST_CASE("the forms of a time")
{
    CHECK(timeOf("01:02.5") == 62.5);
    CHECK(timeOf("01:02:50") == 62.5);
    CHECK(timeOf("1:2") == 62);
    CHECK(timeOf("75:00.0") == 4500);
    CHECK(timeOf(" 01 : 02 . 5 ") == 62.5);
    CHECK(timeOf("00:08.070") == 8.07);
    const std::string endless(400, '9');
    for (const std::string &broken : {std::string(), std::string("01"), std::string("01:"), std::string(":02"), std::string("01:02."),
                                      std::string("01:02.5.1"), std::string("01:-2"), std::string("a1:02"), endless + ":00", "00:" + endless}) {
        CAPTURE(broken);
        CHECK(timeOf(broken) == -1);
    }
}

TEST_CASE("a line says its time as the text has it")
{
    const auto timeText = [](const char *text) { return parseLrc(text).at(0).timeText; };
    CHECK(timeText("[offset:5000]\n[01:02.99]x") == "01:02");
    CHECK(timeText("[00:00.00]x") == "00:00");
    CHECK(timeText("[123:45]x") == "123:45");
    CHECK(timeText("[1:75]x") == "02:15");
}

TEST_CASE("the forms of an offset, which shows the lines sooner when it is positive")
{
    CHECK(leadOf("250") == 0.25);
    CHECK(leadOf(" +250 ") == 0.25);
    CHECK(leadOf("-250.0") == -0.25);
    CHECK(leadOf("0250") == 0.25);
    CHECK(parseLrc("[ OFFSET :1000][00:10]x").at(0).timestamp == 9);
    CHECK(parseLrc("[offset:1000]\n[00:10]x\n[offset:2000]").at(0).timestamp == 8);
    for (const char *broken : {"", "soon", "--250", "+-250", "250ms"}) {
        CAPTURE(broken);
        CHECK(leadOf(broken) == doctest::Approx(0.15));
    }
}

TEST_CASE("the text of a line")
{
    CHECK(parseLrc("[00:01]  with [brackets] inside \t").at(0).text == "with [brackets] inside");
    CHECK(parseLrc("\u3000[00:01]\u3000\u00A0 君の名は \u3000").at(0).text == "君の名は");
    CHECK(parseLrc("[00:01][unclosed").at(0).text == "[unclosed");
}

TEST_CASE("the line at a position")
{
    const std::vector<LyricLine> lines{{10, "a"}, {20, "b"}, {20, "c"}, {30, "d"}};
    CHECK(lyricLineAt(lines, 9.99) == -1);
    CHECK(lyricLineAt(lines, 10) == 0);
    CHECK(lyricLineAt(lines, 19) == 0);
    CHECK(lyricLineAt(lines, 20) == 2);
    CHECK(lyricLineAt(lines, 400) == 3);
    CHECK(lyricLineAt(lines, std::numeric_limits<double>::quiet_NaN()) == -1);
    CHECK(lyricLineAt({}, 10) == -1);
}

TEST_CASE("a text at its line ends")
{
    CHECK(textLines("a\r\nb\n\nc\rd") == std::vector<std::string_view>{"a", "b", "", "c", "d"});
    CHECK(textLines("a\n") == std::vector<std::string_view>{"a", ""});
    CHECK(textLines("") == std::vector<std::string_view>{""});
}
