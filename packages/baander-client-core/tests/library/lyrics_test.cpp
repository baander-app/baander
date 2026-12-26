#include "baander/client/library/lyrics.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <optional>
#include <string>
#include <utility>

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

struct Fixture : test::LiveDataFixture
{
    LyricsFinder::Report told()
    {
        outcome.reset();
        return [this](std::expected<Json, Failure> what) { outcome = std::move(what); };
    }
    std::string refusal() const { return outcome && !*outcome ? outcome->error().message : "none"; }
    std::string asked() { return http.last().request.method + ' ' + http.last().target().substr(std::string_view("https://music.baander.app").size()); }

    LyricsFinder finder{clock.loop, api};
    std::optional<std::expected<Json, Failure>> outcome;
};

struct PlayingFixture : test::LiveDataFixture
{
    PlayingFixture()
    {
        lyrics.setApiClient(&api);
        listening = lyrics.changed.connect([this] { ++changes; });
    }

    PlayingLyrics lyrics{clock.loop};
    int changes = 0;
    Connection listening;
};

} // namespace

TEST_CASE("lyrics with times are lines, and all of them say whether there is something to read")
{
    Json lyrics = json(R"({"syncedLyrics": "[offset:0]\n[00:10.00][01:05.50]Again\n[00:20.00]"})");
    describeLyrics(lyrics);
    CHECK(lyrics["lines"] == json(R"([{"timestamp": 10, "timeText": "00:10", "content": "Again"}, {"timestamp": 20, "timeText": "00:20", "content": ""},
                                      {"timestamp": 65.5, "timeText": "01:05", "content": "Again"}])"));
    CHECK(lyrics["hasText"] == Json(true));

    Json plain = json(R"({"plainLyrics": "Words", "syncedLyrics": null})");
    describeLyrics(plain);
    CHECK(plain["lines"] == Json::array());
    CHECK(plain["hasText"] == Json(true));

    Json none = json(R"({"plainLyrics": " \n", "isInstrumental": true})");
    describeLyrics(none);
    CHECK(none["hasText"] == Json(false));
}

TEST_CASE("a result of a search says whose it is and how it begins")
{
    Json result = json(R"({"artistName": "ABBA", "albumName": "Arrival", "duration": 230.4, "instrumental": true})");
    describeLyricsResult(result);
    CHECK(result["detailText"] == Json("ABBA · Arrival · 3:50 · Instrumental"));
    CHECK(result["excerpt"] == Json(""));

    Json words = Json::object({{"albumName", nullptr}, {"plainLyrics", "  My my,\r\n\n at Waterloo " + std::string(200, 'x')}});
    describeLyricsResult(words);
    CHECK(words["detailText"] == Json(""));
    CHECK(words["excerpt"] == Json("My my, at Waterloo " + std::string(101, 'x')));
    std::string accents;
    for (int i = 0; i < 130; ++i) accents += "\u00E9";
    Json foreign = Json::object({{"plainLyrics", accents}});
    describeLyricsResult(foreign);
    CHECK(foreign["excerpt"].string().size() == 240);
}

TEST_CASE_FIXTURE(Fixture, "a search needs two characters and ends with the one who asked")
{
    Connection searching = finder.search(" a ", told());
    CHECK(refusal() == "Search for at least two characters.");
    CHECK(http.count() == 0);
    searching = finder.search(" abba dancing ", told());
    CHECK(asked() == "GET /api/lyrics/search?q=abba%20dancing");
    http.last().answer(200, json(R"({"data": [{"id": 1, "artistName": "ABBA"}]})"));
    CHECK((**outcome)["rows"].at(0)["detailText"] == Json("ABBA"));
    searching = finder.search("abba", told());
    http.last().answer(503);
    CHECK(refusal() == "LRCLIB is unavailable. Try again later.");
    searching = finder.search("abba", told());
    searching = {};
    CHECK(http.last().cancelled);
}

TEST_CASE_FIXTURE(Fixture, "lyrics are looked up and stored")
{
    finder.fetch("s 1", told());
    CHECK(asked() == "POST /api/songs/s%201/lyrics/fetch");
    http.last().answer(200, json(R"({"data": {"plainLyrics": "a"}})"));
    CHECK(**outcome == json(R"({"found": true, "message": "Lyrics fetched"})"));
    finder.fetch("s", told());
    http.last().answer(200, json(R"({"data": []})"));
    CHECK(**outcome == json(R"({"found": false, "message": "No lyrics found on LRCLIB"})"));
    finder.apply("42", "s", told());
    CHECK(asked() == "POST /api/lyrics/search/42/apply");
    CHECK(http.last().json() == json(R"({"songPublicId": "s"})"));
    http.last().answer(200, json(R"({"data": {"plainLyrics": "a"}})"));
    CHECK((**outcome)["message"] == Json("Lyrics applied"));
}

TEST_CASE_FIXTURE(Fixture, "why lyrics were not stored")
{
    const auto refused = [this](int status, const char *body) {
        finder.fetch("s", told());
        http.last().answer(status, json(body));
        return refusal();
    };
    CHECK(refused(500, "{}") == "Failed to fetch lyrics.");
    CHECK(refused(503, R"({"error": {"message": "upstream"}})") == "LRCLIB is unavailable. Try again later.");
    CHECK(refused(409, R"({"error": {"details": {"reason": "song_has_lyrics"}}})") == "This song already has lyrics. They were left unchanged.");
    CHECK(refused(409, R"({"error": {"details": {"reason": "song_has_no_artist"}}})") == "This song has no artist, which LRCLIB needs to look up its lyrics.");
    CHECK(refused(409, R"({"error": {"details": {"reason": "song_has_no_length"}}})") == "This song has no length, which LRCLIB needs to look up its lyrics.");
    CHECK(refused(409, R"({"error": {"details": {"reason": "lrclib_rejected"}}})") == "LRCLIB rejected the request.");
    CHECK(refused(409, "{}") == "The lyrics request could not be completed.");
    finder.apply("1", "s", told());
    http.last().answer(500);
    CHECK(refusal() == "Failed to apply lyrics.");
}

TEST_CASE_FIXTURE(PlayingFixture, "the lyrics of the song that plays and the line at its position")
{
    lyrics.load(" s/1 ");
    CHECK(lyrics.song() == "s/1");
    CHECK(lyrics.state() == PlayingLyrics::State::Loading);
    CHECK(http.last().target() == "https://music.baander.app/api/songs/s%2F1/lyrics");
    http.last().answer(200, json(R"({"data": {"syncedLyrics": "[offset:0]\n[00:10]One\n[00:20]Two", "source": "lrclib"}})"));
    CHECK(lyrics.state() == PlayingLyrics::State::Ready);
    CHECK(lyrics.source() == "lrclib");
    CHECK(changes == 2);
    CHECK(lyrics.currentLine() == -1);
    lyrics.setPosition(21);
    CHECK(lyrics.currentLine() == 1);
    CHECK(changes == 2);

    lyrics.clear();
    CHECK(lyrics.state() == PlayingLyrics::State::Idle);
    CHECK(lyrics.lines().empty());
}

TEST_CASE_FIXTURE(PlayingFixture, "a song without lyrics is empty, and an instrumental one says what it is")
{
    lyrics.load("a");
    http.last().answer(404, json(R"({"error": {"message": "None"}})"));
    CHECK(lyrics.state() == PlayingLyrics::State::Empty);
    CHECK(lyrics.errorMessage().empty());
    lyrics.load("b");
    http.last().answer(200, json(R"({"data": {"plainLyrics": " "}})"));
    CHECK(lyrics.state() == PlayingLyrics::State::Empty);
    lyrics.load("c");
    http.last().answer(200, json(R"({"data": {"isInstrumental": true}})"));
    CHECK(lyrics.state() == PlayingLyrics::State::Ready);
    CHECK(lyrics.isInstrumental());
    lyrics.reload();
    http.last().answer(500);
    CHECK(lyrics.state() == PlayingLyrics::State::Error);
    CHECK(lyrics.errorMessage() == "The lyrics could not be loaded.");
    CHECK(!lyrics.isInstrumental());
}

TEST_CASE_FIXTURE(PlayingFixture, "only the newest song is answered, through the client of the member who is signed in")
{
    lyrics.load("a");
    auto &first = http.last();
    lyrics.load("b");
    CHECK(first.cancelled);
    lyrics.setApiClient(nullptr);
    CHECK(http.last().cancelled);
    CHECK(lyrics.state() == PlayingLyrics::State::Error);
    CHECK(lyrics.errorMessage() == "No API client is available.");
    lyrics.setApiClient(&api);
    CHECK(lyrics.state() == PlayingLyrics::State::Loading);
    CHECK(lyrics.errorMessage().empty());
    CHECK(http.last().target() == "https://music.baander.app/api/songs/b/lyrics");
}
