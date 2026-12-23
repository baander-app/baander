#include "baander/client/downloads/paths.h"

#include "support/fake_files.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

std::string stem(std::string_view title)
{
    return safeFileStem(test::FakeFiles(), title);
}

std::string repeated(std::string_view text, int times)
{
    std::string all;
    for (int i = 0; i < times; ++i) all += text;
    return all;
}

} // namespace

TEST_CASE("an account has the origin of its server and a public id")
{
    const auto account = [](std::string_view server, std::string_view user) { return downloadAccount(*Url::parse(server), user); };
    CHECK(account("HTTPS://Media.Baander.app:443/api", "user_1")->serverOrigin == "https://media.baander.app");
    CHECK(account("http://media.baander.app:8080", "user_1")->serverOrigin == "http://media.baander.app:8080");
    CHECK(account("http://[::1]:80/", "user_1")->serverOrigin == "http://[::1]");
    CHECK(account("https://media.baander.app", "user_1") != account("http://media.baander.app", "user_1"));
    CHECK_FALSE(account("https://user@media.baander.app", "user_1"));
    CHECK_FALSE(account("file:///tmp", "user_1"));
    CHECK_FALSE(account("https://media.baander.app", "a/b"));
    CHECK_FALSE(account("https://media.baander.app", ""));
}

TEST_CASE("an id of the server is short and has nothing of a path in it")
{
    CHECK(isServerId("aZ09_-"));
    CHECK(isServerId(std::string(128, 'a')));
    CHECK_FALSE(isServerId(std::string(129, 'a')));
    CHECK_FALSE(isServerId(".."));
    CHECK_FALSE(isServerId("a b"));
    CHECK_FALSE(isServerId(""));
}

TEST_CASE("a file name stays in its folder on every system")
{
    for (const char *name : {"A Film.mp4", "千と千尋の神隠し.mkv", ".hidden", "a..b.mp4", "Console.mp4"}) CHECK_MESSAGE(isFileName(name), name);
    for (const char *name : {"", ".", "..", "../escape.mp4", "/etc/passwd", "a/b.mp4", "..\\escape.mp4", "C:film.mp4", "film.mp4:stream",
                             "film.mp4.", "film.mp4 ", "a\nb.mp4"}) {
        CHECK_FALSE_MESSAGE(isFileName(name), name);
    }
    CHECK_FALSE(isFileName(std::string_view("a\0b.mp4", 7)));
    CHECK(pathIn("/videos", "a.mp4") == "/videos/a.mp4");
    CHECK(pathIn("/", "a.mp4") == "/a.mp4");
}

TEST_CASE("the extension is that of a known container")
{
    CHECK(videoExtension("A Film.MKV") == "mkv");
    CHECK(videoExtension("Mr. Robot.avi") == "avi");
    for (const char *name : {"Tool.exe", "A Film.mkv.desktop", "A Film", "mkv", ""}) CHECK_MESSAGE(videoExtension(name).empty(), name);
    CHECK(stemOf("Mr. Robot.avi") == "Mr. Robot");
    CHECK(stemOf("A Film") == "A Film");
}

TEST_CASE("a title becomes a name that every system accepts")
{
    CHECK(stem("  Who: What? <1/2> \"x\" ") == "Who What 1 2 x");
    CHECK(stem("../..\\escape..") == "escape");
    CHECK(stem("Wait... what. Now") == "Wait what. Now");
    CHECK(stem("  ...  ") == "download");
    CHECK(stem("") == "download");
    CHECK(stem("A\tFilm\nin\x7fparts") == "A Film in parts");
    CHECK(stem("A\u0080Film\u009B2J") == "A Film 2J");
    CHECK(stem("A Film\u202E4pm") == "A Film 4pm");
    CHECK(stem("A\u2066 Film\u2069") == "A Film");
    CHECK(stem(".hidden") == "hidden");
    CHECK(stem("千と千尋の神隠し") == "千と千尋の神隠し");
}

TEST_CASE("every white space of Unicode is a space, and none stays at an end")
{
    CHECK(stem("Qui a tué mon père\u202F?") == "Qui a tué mon père");
    CHECK(stem("千と\u3000千尋") == "千と 千尋");
    CHECK(stem("\u2003a\u00A0\u200Ab\u0085") == "a b");
    CHECK(stem("a\u200Bb") == "a\u200Bb");
}

TEST_CASE("names that Windows keeps for devices are not used")
{
    for (const char *title : {"CON", "con.", "aux.1", "Prn .x", "NUL", "COM1", "lpt9.txt", "COM\u00B9"}) CHECK_MESSAGE(stem(title) == "download", title);
    for (const char *title : {"Console", "COM", "COM10", "Con Air", "LPT0"}) CHECK_MESSAGE(stem(title) == title, title);
}

TEST_CASE("a title with a device's name, a dot at the end and combining characters gets one name")
{
    test::FakeFiles files;
    CHECK(chooseFileName(files, "/videos", "CON.", "mp4", {}) == "download.mp4");
    CHECK(chooseFileName(files, "/videos", "Cafe\u0301 Go\u0308teborg.", "mp4", {}) == "Caf\u00E9 Go\u0308teborg.mp4");
    CHECK(chooseFileName(files, "/videos", "Caf\u00E9", "mp4", {}) == chooseFileName(files, "/videos", "Cafe\u0301", "mp4", {}));
}

TEST_CASE("a long title is cut between characters and leaves room for the rest of the name")
{
    CHECK(stem(repeated("千", 300)) == repeated("千", 66));
    CHECK(stem(repeated("🎬", 80)) == repeated("🎬", 50));
    CHECK(stem(std::string(300, 'a')) == std::string(200, 'a'));
    CHECK(stem(std::string(199, 'a') + " b") == std::string(199, 'a'));
    CHECK(stem(std::string(200, 'a')) == std::string(200, 'a'));
}

TEST_CASE("a name that is taken in any spelling gets a number")
{
    test::FakeFiles files;
    const auto name = [&](const char *title, const UsedPaths &used = {}) { return chooseFileName(files, "/videos", title, "mp4", used); };
    CHECK(name("Film") == "Film.mp4");
    files.contents["/videos/Film.mp4"] = "another program's";
    CHECK(name("Film") == "Film (2).mp4");
    files.contents["/videos/Film (2).mp4.part"] = "";
    CHECK(name("Film") == "Film (3).mp4");
    CHECK(name("FILM", {"/videos/film.mp4", "/videos/film (2).mp4"}) == "FILM (3).mp4");
    CHECK(chooseFileName(files, "/other", "Film", "mp4", {}) == "Film.mp4");
}
