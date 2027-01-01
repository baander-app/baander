#include "baander/client/playback/spoken_controls.h"

#include "baander/client/playback/now_playing.h"
#include "playback/device_fixture.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <chrono>
#include <functional>
#include <optional>
#include <string>
#include <utility>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

using Kind = PlayingItem::Kind;
using Strings = std::vector<std::string>;

const std::string kBook = "/api/audiobooks/book-1";
const std::string kEpisode = "/api/podcasts/episodes/episode-1";
const std::string kFile = kEpisode + "/file";
const std::string kShowSpeed = "/api/podcasts/shows/show-1/speed";

/** A book of forty parts of a quarter of an hour, with a chapter of twenty minutes from every multiple of twenty. */
Json bookOf(const std::string &id)
{
    Json files = Json::array();
    Json chapters = Json::array();
    for (int part = 0; part < 40; ++part) {
        files.append(Json::object({{"publicId", id + "-part-" + std::to_string(part + 1)}, {"start", part * 900}, {"duration", 900}}));
    }
    for (int chapter = 0; chapter < 30; ++chapter) {
        chapters.append(Json::object({{"title", chapter == 1 ? Json() : Json("Night " + std::to_string(chapter + 1))}, {"start", chapter * 1200},
                                      {"end", (chapter + 1) * 1200}}));
    }
    return Json::object({{"publicId", id}, {"title", "The Lighthouse Keeper"}, {"byline", "Ellen Winther"}, {"coverUrl", "/api/images/cover-1/file"},
                         {"duration", 36'000}, {"files", std::move(files)}, {"chapters", std::move(chapters)}});
}

/** An episode is one file, which has its ID. */
Json episodeOf(const std::string &id)
{
    return Json::object({{"publicId", id}, {"title", "The Old Pier"}, {"byline", "Harbour Talk"}, {"coverUrl", nullptr}, {"duration", 3600},
                         {"files", Json::array({Json::object({{"publicId", id}, {"start", 0}, {"duration", 3600}})})}, {"chapters", Json::array()}});
}

struct Fixture : test::WholeDevice
{
    explicit Fixture(std::string partyKind = "jam", std::string kind = "browser") : WholeDevice(std::move(partyKind), std::move(kind))
    {
        data["/api/spoken-items/book-1"] = {.status = 200, .body = Json::object({{"data", bookOf("book-1")}})};
        data["/api/spoken-items/book-2"] = {.status = 200, .body = Json::object({{"data", bookOf("book-2")}})};
        data["/api/spoken-items/episode-1"] = {.status = 200, .body = Json::object({{"data", episodeOf("episode-1")}})};
        heard(std::nullopt, 0s);
        setDefaultSpeed(100);
        scope.connect(controls.changed, [this] { ++changes; });
        scope.connect(now.jumped, [this] { ++jumps; });
    }

    /** What the server knows of the member's listening: the time in the book, how long ago that was, and the speed of the book. */
    void heard(std::optional<double> seconds, std::chrono::seconds ago, std::optional<double> speed = {})
    {
        const Json place = seconds ? Json::object({{"file", "part"}, {"offsetMs", 0}, {"timeMs", *seconds * 1000}}) : Json();
        const Json at = seconds ? Json(isoTime(clock.loop.wallNow() - ago)) : Json();
        const Json listening = Json::object({{"position", place}, {"updatedAt", at}, {"speed", speed}, {"finishedAt", nullptr}});
        for (const char *id : {"book-1", "book-2"}) {
            data["/api/audiobooks/" + std::string(id)] = {
                .status = 200, .body = Json::object({{"data", Json::object({{"title", "The Lighthouse Keeper"}, {"listening", listening}})}})};
        }
        data[kEpisode] = {.status = 200, .body = Json::object({{"data", Json::object({
            {"title", "The Old Pier"}, {"coverUrl", "/api/images/pier/file"}, {"show", Json::object({{"publicId", "show-1"}, {"title", "Harbour Talk"}})}, {"listening", listening}})}})};
    }

    void setDefaultSpeed(int percent)
    {
        data["/api/user/settings"] = {.status = 200, .body = Json::object({{"data", Json::array({
            Json::object({{"key", "video.autoplay_next_episode"}, {"value", true}}),
            Json::object({{"key", "spoken_audio.speed_percent"}, {"value", percent}})})}})};
    }

    bool start(std::optional<double> seconds = {}, const std::string &id = "book-1")
    {
        std::optional<bool> done;
        controls.start(id, seconds, [&](const std::expected<void, Failure> &started) { done = started.has_value(); });
        return until([&] { return done.has_value(); }) && *done;
    }
    /** It plays on this device and the session knows it. */
    bool plays(std::optional<double> seconds = {})
    {
        return start(seconds) && until([&] { return spoken.state() == MusicState::Playing && server.media["publicId"].string() == "book-1"
                                                 && server.clientIsActive(); });
    }
    /** The answers about this item take so long. */
    void answersLate(const std::string &id, milliseconds delay) { data["/api/spoken-items/" + id].delay = delay; }
    /** The server has no file yet for what is asked for from now on. */
    void prepares(bool isPreparing = true)
    {
        server.intercept = [isPreparing](const test::FakePlaybackServer::Request &request) -> std::optional<test::FakePlaybackServer::Reply> {
            if (!isPreparing || request.path != "/api/stream/delivery") return std::nullopt;
            return test::FakePlaybackServer::Reply{
                .status = 200, .body = Json::object({{"requestId", request.body["requestId"]}, {"kind", "encoded"}, {"url", nullptr}})};
        };
    }
    /** What the server says of the book once the member's last report has finished it. */
    void finished(WallTime at)
    {
        data[kBook] = {.status = 200, .body = Json::object({{"data", Json::object({{"title", "The Lighthouse Keeper"}, {"listening", Json::object({
            {"position", nullptr}, {"updatedAt", isoTime(at)}, {"speed", nullptr}, {"finishedAt", isoTime(at)}})}})}})};
    }
    /** The present file plays on for so many seconds of the book. */
    void playFor(double length, double step = 0.5)
    {
        for (double played = 0; played < length; played += step) {
            clock.advance(milliseconds(std::llround(step * 1000 / musicPlayer.speed)));
            if (spoken.state() != MusicState::Playing) return;
            musicPlayer.playTo(musicPlayer.items.at(0).position + step);
        }
        clock.settle();
    }
    /** A device in the kitchen plays the book from here. */
    bool playsElsewhere(double seconds)
    {
        server.addDevice("Kitchen").capabilities = Json::array({"song", "video", "spoken"});
        server.playOn("Kitchen", {"song-1", "song-2"}, 1, seconds);
        server.media = Json::object({{"kind", "spoken"}, {"publicId", "book-1"}});
        server.rate = 1.5;
        ++server.revision;
        return join() && until([&] { return controls.item() != nullptr; });
    }
    /** The device in the kitchen tells where it is. */
    void reportsElsewhere(double seconds)
    {
        server.position = server.device("Kitchen").position = seconds;
        server.push();
        clock.settle();
    }

    /** The server has to get the file of the episode first, and says this of it. */
    void awaitsFile(const std::string &state = "asked", Json percent = {}, Json failure = {})
    {
        const Json refusal = Json::object({{"message", "The server has to get this episode first."}, {"code", 409}, {"details", Json::object({{"reason", "file_awaited"}})}});
        data["/api/spoken-items/episode-1"] = {.status = 409, .body = Json::object({{"error", refusal}})};
        fileIs(state, std::move(percent), std::move(failure));
    }
    void fileIs(const std::string &state, Json percent = {}, Json failure = {})
    {
        data[kFile] = {.status = 200, .body = Json::object({{"data", Json::object({
            {"state", state}, {"percent", std::move(percent)}, {"failure", std::move(failure)}})}})};
    }
    void fileComes()
    {
        fileIs("kept", 100);
        data["/api/spoken-items/episode-1"] = {.status = 200, .body = Json::object({{"data", episodeOf("episode-1")}})};
    }
    /** How often the server was asked to get the file. */
    std::size_t fetches() const { return sent(kFile).size(); }
    bool showsGetting()
    {
        return until([&] { return controls.getting().has_value() && now.item().id == "episode-1"; });
    }

    /** What was sent to this path. */
    std::vector<Json> sent(const std::string &path) const
    {
        std::vector<Json> bodies;
        for (const auto &request : server.requests) {
            if (request.path == path && request.method != "GET") bodies.push_back(request.body);
        }
        return bodies;
    }

    NowPlaying now{clock.loop, players, {.commands = commands, .session = session, .parties = parties, .partyPlayer = partyPlayer, .party = partyPlayback}, coordinator};
    SpokenControls &controls = now.spoken();
    int changes = 0;
    int jumps = 0;
    Scope scope;
};

} // namespace

// Starting

TEST_CASE("a book starts where the member stopped, a little earlier after a pause and at the member's speed")
{
    Fixture f;
    REQUIRE(f.join());
    SUBCASE("a moment ago")
    {
        f.heard(16 * 900 + 720, 20s);
        REQUIRE(f.plays());
        CHECK(f.controls.position() == 16 * 900 + 720);
        CHECK(f.opened(f.musicPlayer) == "book-1-part-17");
        CHECK(f.musicPlayer.opens.back().start == 720);
        CHECK(f.controls.rate() == 1);
    }
    SUBCASE("two hours ago")
    {
        f.heard(5000, 2h);
        REQUIRE(f.plays());
        CHECK(f.controls.position() == 4990);
    }
    SUBCASE("never before")
    {
        f.setDefaultSpeed(125);
        REQUIRE(f.plays());
        CHECK(f.controls.position() == 0);
        CHECK(f.musicPlayer.speed == 1.25);
    }
    SUBCASE("a book with a speed of its own")
    {
        f.setDefaultSpeed(125);
        f.heard(100, 20s, 1.75);
        REQUIRE(f.plays());
        CHECK(f.controls.rate() == 1.75);
    }
    SUBCASE("at a time that was chosen")
    {
        f.heard(5000, 2h);
        REQUIRE(f.plays(2400));
        CHECK(f.controls.position() == 2400);
    }
}

TEST_CASE("a book does not start when the server cannot tell where the member is")
{
    Fixture f;
    REQUIRE(f.join());
    f.data[kBook] = {.status = 500, .body = {}};
    CHECK_FALSE(f.start());
    CHECK(f.music.state() == MusicState::Idle);
    CHECK(f.controls.item() == nullptr);
}

TEST_CASE("a book that is open goes on")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.plays(5000));
    f.playFor(10);
    // The server knows of an earlier place until the next report.
    f.heard(5000, 10s);
    REQUIRE(f.start());
    CHECK(f.controls.position() == 5010);
    f.now.pause();
    REQUIRE(f.start());
    CHECK(f.musicIs(MusicState::Playing));
    CHECK(f.controls.position() == 5010);
    REQUIRE(f.start(20));
    CHECK(f.until([&] { return f.controls.position() == 20; }));
}

TEST_CASE("an episode starts at the member's place in it and keeps its speed at the show")
{
    Fixture f;
    REQUIRE(f.join());
    f.heard(600, 20s, 1.5);
    REQUIRE(f.start({}, "episode-1"));
    REQUIRE(f.until([&] { return f.spoken.state() == MusicState::Playing; }));
    CHECK(f.controls.position() == 600);
    CHECK(f.controls.rate() == 1.5);
    CHECK(f.now.item().episode);
    CHECK(f.now.item().subtitle == "Harbour Talk");
    f.controls.setRate(1.75);
    CHECK(f.until([&] { return f.musicPlayer.speed == 1.75; }));
    REQUIRE(f.until([&] { return !f.sent(kShowSpeed).empty(); }));
    CHECK(f.sent(kShowSpeed) == std::vector<Json>{Json::object({{"speed", 1.75}})});
    // The last of two quick choices is kept.
    f.controls.setRate(2);
    f.controls.setRate(1.25);
    f.clock.advance(5s);
    CHECK(f.sent(kShowSpeed).back() == Json::object({{"speed", 1.25}}));
    // The show is known since the start.
    CHECK(f.asked(kEpisode) == 1);
}

TEST_CASE("an open episode takes the speed that its show was given on a page")
{
    Fixture f;
    REQUIRE(f.join());
    f.setDefaultSpeed(125);
    REQUIRE(f.start({}, "episode-1"));
    REQUIRE(f.until([&] { return f.spoken.state() == MusicState::Playing; }));
    CHECK(f.controls.rate() == 1.25);
    f.heard(600, 0s, 2);
    f.controls.followShow("show-2");
    f.clock.advance(1s);
    CHECK(f.controls.rate() == 1.25);
    f.controls.followShow("show-1");
    CHECK(f.until([&] { return f.controls.rate() == 2; }));
    // A show without a speed of its own has the member's again.
    f.heard(600, 0s);
    f.controls.followShow("show-1");
    CHECK(f.until([&] { return f.controls.rate() == 1.25; }));
    CHECK(f.sent(kShowSpeed).empty());
}

namespace {

constexpr int kOvertaken = 10;

/** One for a start that has come about. */
int toldOf(const std::expected<void, Failure> &started)
{
    return started ? 1 : started.error().code == "overtaken" ? kOvertaken : 100;
}

} // namespace

TEST_CASE("only the last of two starts plays")
{
    Fixture f;
    REQUIRE(f.join());
    int first = 0;
    f.controls.start("book-2", 0, [&](const std::expected<void, Failure> &started) { first += toldOf(started); });
    REQUIRE(f.start());
    REQUIRE(f.until([&] { return f.controls.item() != nullptr; }));
    f.clock.advance(5s);
    CHECK(first == kOvertaken);
    CHECK(f.controls.item()->publicId == "book-1");
    CHECK(f.asked("/api/audiobooks/book-2") == 0);
}

TEST_CASE("whatever the listener does next ends a start that waits for its answers")
{
    Fixture f;
    REQUIRE(f.join());
    int told = 0;
    const auto startsSlowly = [&](const std::string &id) {
        f.answersLate(id, 3s);
        f.controls.start(id, {}, [&told](const std::expected<void, Failure> &started) { told += toldOf(started); });
    };
    SUBCASE("with the open book")
    {
        REQUIRE(f.plays(5000));
        f.playFor(10);
        startsSlowly("book-2");
        SUBCASE("another start of it") { f.controls.start("book-1", {}, {}); }
        SUBCASE("a seek") { f.now.seek(200); }
        SUBCASE("a skip") { f.controls.skipForward(); }
        SUBCASE("a chapter") { f.controls.playChapter(7); }
        SUBCASE("the sleep timer that runs out")
        {
            f.answersLate("book-2", 20min);
            f.controls.start("book-2", {}, {});
            f.controls.sleepAfter(15);
            f.clock.advance(15min);
        }
        CHECK(told == kOvertaken);
        f.clock.advance(25min);
        CHECK(f.controls.item()->publicId == "book-1");
    }
    SUBCASE("with something else")
    {
        startsSlowly("book-1");
        SUBCASE("a song")
        {
            REQUIRE(f.playSongs({"s1", "s2"}));
            f.clock.advance(5s);
            CHECK(f.opened(f.musicPlayer) == "s1");
        }
        SUBCASE("a station")
        {
            REQUIRE(f.radio.play(f.station()));
            f.clock.advance(5s);
            CHECK(f.music.radio().has_value());
        }
        SUBCASE("a film")
        {
            f.coordinator.playVideo(f.film());
            f.clock.advance(5s);
            CHECK(f.coordinator.isVideoOpen());
        }
        SUBCASE("a party")
        {
            f.answersLate("book-1", 1min);
            f.controls.start("book-1", {}, [&told](const std::expected<void, Failure> &started) { told += toldOf(started); });
            REQUIRE(f.followParty());
            f.clock.advance(2min);
            CHECK(f.partyPlayback.playsHere());
            CHECK_FALSE(f.partyPlayback.pendingStart());
            told -= kOvertaken;
        }
        CHECK(told == kOvertaken);
        CHECK_FALSE(f.spoken.item());
    }
}

TEST_CASE("play and pause are for the book that was chosen last, also before it has opened")
{
    Fixture f("jam", "mobile");
    int told = 0;
    const auto choose = [&](const std::string &id) {
        f.answersLate(id, 3s);
        f.controls.start(id, 2400, [&told](const std::expected<void, Failure> &started) { told += toldOf(started); });
        f.clock.advance(1s);
    };
    const auto opens = [&](const std::string &id) {
        CHECK(told == 0);
        return f.until([&] { return f.controls.item() != nullptr && f.controls.item()->publicId == id; });
    };
    SUBCASE("when nothing plays")
    {
        REQUIRE(f.join());
        choose("book-1");
        bool isPaused = true;
        SUBCASE("a pause") { f.now.pause(); }
        SUBCASE("the button that toggles") { f.now.togglePause(); }
        SUBCASE("the button and play")
        {
            f.now.togglePause();
            f.now.play();
            isPaused = false;
        }
        SUBCASE("the button twice")
        {
            f.now.togglePause();
            f.now.togglePause();
            isPaused = false;
        }
        SUBCASE("play")
        {
            f.now.play();
            isPaused = false;
        }
        REQUIRE(opens("book-1"));
        CHECK(told == 1);
        f.clock.advance(5s);
        CHECK(f.controls.isPlaying() != isPaused);
        CHECK(f.controls.position() == 2400);
        if (isPaused) f.now.togglePause();
        REQUIRE(f.musicIs(MusicState::Playing));
        CHECK(f.controls.position() == 2400);
    }
    SUBCASE("when something else plays, which is silent at once")
    {
        REQUIRE(f.join());
        SUBCASE("music") { REQUIRE(f.playSongs({"s1", "s2"})); }
        SUBCASE("another book") { REQUIRE(f.plays(5000)); }
        choose("book-2");
        f.now.togglePause();
        CHECK(f.music.isPaused());
        REQUIRE(opens("book-2"));
        f.clock.advance(5s);
        CHECK(f.music.isPaused());
        CHECK(f.controls.position() == 2400);
    }
    SUBCASE("when another device plays, which opens it")
    {
        REQUIRE(f.playsElsewhere(1300));
        choose("book-2");
        f.now.togglePause();
        f.clock.settle();
        CHECK(f.server.observed == "paused");
        REQUIRE(opens("book-2"));
        f.clock.advance(5s);
        CHECK(f.controls.position() == 2400);
        CHECK_FALSE(f.controls.isPlaying());
    }
}

TEST_CASE("music that goes on by itself does not end a start")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1", "s2"}));
    f.answersLate("book-1", 3s);
    f.controls.start("book-1", {}, {});
    f.musicPlayer.end();
    f.clock.advance(1s);
    CHECK(f.controls.item() == nullptr);
    f.controls.setRate(2);
    f.music.setVolume(0.5);
    CHECK(f.until([&] { return f.controls.item() != nullptr; }));
}

// An episode whose file the server has yet to get

TEST_CASE("an episode without a file is fetched and then plays from the member's place")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1", "s2"}));
    f.heard(600, 20s, 1.5);
    f.awaitsFile();
    REQUIRE(f.start({}, "episode-1"));
    REQUIRE(f.showsGetting());
    CHECK(f.now.item() == PlayingItem{.kind = Kind::Spoken, .id = "episode-1", .title = "The Old Pier", .subtitle = "Harbour Talk", .episode = true,
                                      .artworkUrl = "/api/images/pier/file", .playing = true, .preparing = true, .volume = 1});
    CHECK(f.now.item().pace() == 0);
    CHECK(f.now.position() == 0);
    CHECK(f.controls.getting()->text() == "Getting the episode…");
    // It has taken the place of the music.
    CHECK(f.music.isPaused());

    const int looks = f.asked(kFile);
    f.fileIs("fetching", 42);
    f.clock.advance(10s);
    CHECK(f.asked(kFile) == looks + 10);
    CHECK(f.controls.getting()->text() == "Getting the episode… 42\u00a0%");
    CHECK(f.controls.getting()->message() == "Getting the episode…");
    f.fileComes();
    REQUIRE(f.until([&] { return f.spoken.state() == MusicState::Playing; }));
    CHECK_FALSE(f.controls.getting());
    CHECK(f.controls.position() == 600);
    CHECK(f.controls.rate() == 1.5);
    CHECK(f.fetches() == 1);
    CHECK(f.until([&] { return f.now.item().canSeek && !f.now.item().preparing; }));
}

TEST_CASE("a file that is there when the server is asked makes nobody wait")
{
    Fixture f;
    REQUIRE(f.join());
    f.awaitsFile("kept", 100);
    f.server.intercept = [&](const test::FakePlaybackServer::Request &request) -> std::optional<test::FakePlaybackServer::Reply> {
        if (request.path == kFile) f.fileComes();
        return std::nullopt;
    };
    const int before = f.changes;
    REQUIRE(f.start(30, "episode-1"));
    CHECK(f.spoken.isOpen("episode-1"));
    CHECK(f.controls.position() == 30);
    CHECK(f.changes > before);
    CHECK(f.asked(kFile) == 1);
}

TEST_CASE("the same press twice asks for a file once")
{
    Fixture f;
    REQUIRE(f.join());
    f.awaitsFile();
    int first = 0;
    f.controls.start("episode-1", {}, [&first](const std::expected<void, Failure> &started) { first += toldOf(started); });
    SUBCASE("before the server has answered")
    {
        REQUIRE(f.start(900, "episode-1"));
        CHECK(first == kOvertaken);
    }
    SUBCASE("while the file comes")
    {
        REQUIRE(f.showsGetting());
        CHECK(first == 1);
        REQUIRE(f.start(900, "episode-1"));
    }
    f.clock.advance(3s);
    CHECK(f.fetches() == 1);
    f.fileComes();
    REQUIRE(f.until([&] { return f.controls.item() != nullptr; }));
    CHECK(f.controls.position() == 900);
}

TEST_CASE("whatever ends a start ends the wait for a file, and nothing plays when it is there")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1", "s2"}));
    REQUIRE(f.until([&] { return f.server.clientIsActive(); }));
    f.awaitsFile();
    REQUIRE(f.start({}, "episode-1"));
    REQUIRE(f.showsGetting());
    SUBCASE("another song") { f.music.playAt(1); }
    SUBCASE("a station") { REQUIRE(f.radio.play(f.station())); }
    SUBCASE("a film") { f.coordinator.playVideo(f.film()); }
    SUBCASE("another book") { REQUIRE(f.start()); }
    SUBCASE("the listener, who waits no longer")
    {
        f.controls.stopGetting();
        REQUIRE(f.until([&] { return f.now.item().title == "The s1"; }));
        CHECK_FALSE(f.now.item().playing);
        f.now.play();
        CHECK(f.musicIs(MusicState::Playing));
    }
    SUBCASE("the way back to the music")
    {
        f.controls.returnToMusic();
        CHECK(f.until([&] { return f.now.item().title == "The s1"; }));
    }
    SUBCASE("a command of another device")
    {
        f.commands.execute({.type = "load", .payload = Json::object({{"media", f.server.song("s2")}, {"queue", Json::array({"s1", "s2"})}, {"currentTrackIndex", 1}})},
                           [](const PlaybackOutcome &) {});
    }
    SUBCASE("another device that begins to play")
    {
        f.server.addDevice("Kitchen");
        f.server.playOn("Kitchen", {"song-1"}, 0, 10);
    }
    SUBCASE("signing out") { f.coordinator.setAccount({}); }
    REQUIRE(f.until([&] { return !f.controls.getting(); }));
    const int looks = f.asked(kFile);
    f.fileComes();
    f.clock.advance(10s);
    CHECK(f.asked(kFile) == looks);
    CHECK_FALSE(f.spoken.isOpen("episode-1"));
    CHECK_FALSE(f.controls.isStarting());
}

TEST_CASE("an answer about a file that comes after the wait has ended starts nothing")
{
    Fixture f;
    REQUIRE(f.join());
    f.awaitsFile();
    REQUIRE(f.start({}, "episode-1"));
    REQUIRE(f.showsGetting());
    f.fileComes();
    f.data[kFile].delay = 5s;
    f.clock.advance(2s);
    f.controls.stopGetting();
    f.clock.advance(1min);
    CHECK_FALSE(f.spoken.item());
    CHECK_FALSE(f.controls.getting());
}

TEST_CASE("the wait for a file ends with the connection, and can be tried again")
{
    Fixture f;
    REQUIRE(f.join());
    f.awaitsFile("fetching", 10);
    REQUIRE(f.start({}, "episode-1"));
    REQUIRE(f.showsGetting());
    f.data[kFile] = {.status = 0, .body = {}, .error = HttpError::Interrupted};
    f.clock.advance(2s);
    // One lost answer is none yet.
    CHECK_FALSE(f.controls.getting()->hasFailed());
    f.clock.advance(5s);
    REQUIRE(f.controls.getting());
    CHECK(f.controls.getting()->message() == "The connection to the server was lost.");
    CHECK_FALSE(f.now.item().playing);
    CHECK(f.now.item().message == "The connection to the server was lost.");
    const int looks = f.asked(kFile);
    f.clock.advance(1min);
    CHECK(f.asked(kFile) == looks);

    f.fileIs("fetching", 20);
    SUBCASE("by its name") { CHECK(f.controls.tryAgain()); }
    SUBCASE("with play") { f.now.play(); }
    SUBCASE("with the button that toggles") { f.now.togglePause(); }
    SUBCASE("with another start") { REQUIRE(f.start({}, "episode-1")); }
    CHECK(f.until([&] { return f.controls.getting()->percent == 20; }));
    CHECK(f.now.item().playing);
    CHECK_FALSE(f.controls.tryAgain());
    CHECK(f.fetches() == 2);
    f.fileComes();
    CHECK(f.until([&] { return f.spoken.state() == MusicState::Playing; }));
}

TEST_CASE("a file that does not come says why")
{
    Fixture f;
    REQUIRE(f.join());
    const auto sentence = [&](const char *reason) {
        f.controls.stopGetting();
        f.awaitsFile();
        REQUIRE(f.start({}, "episode-1"));
        REQUIRE(f.showsGetting());
        f.fileIs("failed", {}, reason);
        REQUIRE(f.until([&] { return f.controls.getting()->hasFailed(); }));
        CHECK(f.controls.getting()->text() == f.controls.getting()->message());
        return f.controls.getting()->message();
    };
    CHECK(sentence("no_answer") == "The publisher's server did not answer.");
    CHECK(sentence("refused") == "The publisher's server refused to send this episode.");
    CHECK(sentence("not_found") == "The publisher no longer has this episode.");
    CHECK(sentence("not_public") == "The address of this episode leads to no public server.");
    CHECK(sentence("too_slow") == "The publisher's server is too slow.");
    CHECK(sentence("too_large") == "This episode is too large for this server.");
    CHECK(sentence("not_audio") == "What the publisher sent is no audio that Bånder plays.");
    CHECK(sentence("storage_full") == "There is no room for this episode. An administrator can raise the limit for podcasts.");
    CHECK(sentence("something_new") == "The server could not get this episode.");
}

TEST_CASE("a server that gets no file leaves what plays as it is")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1", "s2"}));
    f.awaitsFile();
    f.data[kFile] = f.server.refusal(429, "You asked for many episodes in the last hour.");
    std::string refusal;
    f.controls.start("episode-1", {}, [&refusal](const std::expected<void, Failure> &started) { refusal = started ? "" : started.error().message; });
    REQUIRE(f.until([&] { return !refusal.empty(); }));
    CHECK(refusal == "You asked for many episodes in the last hour.");
    CHECK_FALSE(f.controls.getting());
    CHECK(f.music.state() == MusicState::Playing);
}

TEST_CASE("a file that the server says to have and refuses nevertheless is asked for once")
{
    Fixture f;
    REQUIRE(f.join());
    f.awaitsFile("kept", 100);
    CHECK_FALSE(f.start({}, "episode-1"));
    f.clock.advance(1min);
    CHECK(f.asked(kFile) == 1);
}

TEST_CASE("an episode that is paused while its file comes opens paused")
{
    Fixture f;
    REQUIRE(f.join());
    f.awaitsFile();
    REQUIRE(f.start(300, "episode-1"));
    REQUIRE(f.showsGetting());
    f.now.togglePause();
    REQUIRE(f.until([&] { return !f.now.item().playing; }));
    CHECK(f.controls.getting()->message() == "Getting the episode…");
    bool isPaused = true;
    SUBCASE("and stays so") {}
    SUBCASE("and plays after another press")
    {
        f.now.togglePause();
        CHECK(f.until([&] { return f.now.item().playing; }));
        isPaused = false;
    }
    f.fileComes();
    REQUIRE(f.until([&] { return f.spoken.item().has_value(); }));
    f.clock.advance(3s);
    CHECK(f.controls.isPlaying() != isPaused);
    CHECK(f.controls.position() == 300);
}

TEST_CASE("an episode for another device is fetched before that device hears of it")
{
    Fixture f;
    f.server.addDevice("Kitchen").capabilities = Json::array({"song", "spoken"});
    REQUIRE(f.join());
    f.awaitsFile();
    std::optional<bool> done;
    f.controls.startOn(f.server.device("Kitchen").incarnationId, "episode-1", 60, [&done](const std::expected<void, Failure> &started) { done = started.has_value(); });
    REQUIRE(f.showsGetting());
    CHECK(done == true);
    f.clock.advance(5s);
    CHECK(f.server.media.isNull());
    f.fileComes();
    REQUIRE(f.until([&] { return f.server.media["publicId"] == Json("episode-1") && f.session.isPlaying(); }));
    CHECK_FALSE(f.spoken.item());
    CHECK(f.until([&] { return f.now.item().remote && f.now.item().title == "The Old Pier"; }));
}

TEST_CASE("play on an open episode whose file the server has let go gets the file again")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.start(300, "episode-1"));
    REQUIRE(f.until([&] { return f.spoken.state() == MusicState::Playing; }));
    f.now.pause();
    f.clock.advance(36h);
    f.awaitsFile();
    f.server.intercept = [&f](const test::FakePlaybackServer::Request &request) -> std::optional<test::FakePlaybackServer::Reply> {
        if (request.path != "/api/stream/delivery" || f.data["/api/spoken-items/episode-1"].status == 200) return std::nullopt;
        return test::FakePlaybackServer::Reply{.status = 409, .body = Json::object({{"error", Json::object({
            {"message", "Playback media is unavailable."}, {"code", 409}, {"details", Json::object({{"reason", "media_unavailable"}})}})}})};
    };
    f.now.seek(900);
    f.now.play();
    f.clock.advance(1s);
    f.data["/live"] = {.status = 200, .body = Json::object({{"status", "ok"}})};
    f.musicPlayer.end(PlayerEnd::Failed);
    REQUIRE(f.until([&] { return f.spoken.state() == MusicState::Error; }));
    f.now.play();
    REQUIRE(f.showsGetting());
    f.fileComes();
    REQUIRE(f.until([&] { return f.spoken.state() == MusicState::Playing; }));
    CHECK(f.controls.position() == 900);
}

// What is shown

TEST_CASE("a book is shown with its chapter, and the system's controls have the chapter")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1", "s2"}));
    REQUIRE(f.plays(1210));
    REQUIRE(f.until([&] { return f.now.item().kind == Kind::Spoken && f.now.item().playing; }));
    CHECK(f.now.item() == PlayingItem{.kind = Kind::Spoken, .id = "book-1", .title = "The Lighthouse Keeper", .subtitle = "Ellen Winther",
                                      .chapter = "Chapter 2", .chapterIndex = 1, .chapterStart = 1200, .chapterLength = 1200,
                                      .artworkUrl = "/api/images/cover-1/file", .playing = true, .duration = 36'000, .volume = 1,
                                      .canSkip = true, .canSeek = true});
    CHECK(f.now.position() == 1210);
    const PlayingItem shown = f.now.controlsItem();
    CHECK(shown.id == "book-1#1");
    CHECK(shown.title == "Chapter 2");
    CHECK(shown.album == "The Lighthouse Keeper");
    CHECK(shown.duration == 1200);
    CHECK(f.now.controlsPosition() == 10);
    f.now.seekControls(600);
    CHECK(f.now.position() == 1800);
    f.now.seekControls(9000);
    CHECK(f.now.position() == 2400);
    f.now.seekBy(-15);
    CHECK(f.now.position() == 2385);
    REQUIRE(f.until([&] { return f.now.item().chapterIndex == 1 && f.spoken.state() == MusicState::Playing; }));

    // The chapter changes while it plays.
    f.playFor(20);
    CHECK(f.now.item().chapter == "Night 3");
    CHECK(f.queued() == Strings{"s1", "s2"});
}

TEST_CASE("back to the music leads to the song where the book took its place")
{
    Fixture f;
    REQUIRE(f.join());
    CHECK_FALSE(f.controls.canReturnToMusic());
    REQUIRE(f.playSongs({"s1", "s2", "s3", "s4", "s5", "s6"}, 4));
    f.musicPlayer.playTo(42);
    REQUIRE(f.plays(100));
    CHECK(f.controls.canReturnToMusic());
    f.controls.returnToMusic();
    REQUIRE(f.until([&] { return f.now.item().title == "The s5" && f.server.media["publicId"].string() == "s5"; }));
    CHECK(f.music.isPaused());
    CHECK(f.now.position() == 42);
    CHECK(f.queue.state().currentIndex == 4);
    CHECK(f.until([&] { return f.server.desired == "paused"; }));
    f.now.play();
    CHECK(f.musicIs(MusicState::Playing));
    CHECK(f.opened(f.musicPlayer) == "s5");
}

TEST_CASE("the session knows the rate of the book that plays here")
{
    Fixture f;
    REQUIRE(f.join());
    f.heard(5000, 20s, 1.5);
    REQUIRE(f.plays());
    CHECK(f.server.rate == 1.5);
    f.controls.setRate(2.04);
    CHECK(f.musicPlayer.speed == 2.05);
    CHECK(f.until([&] { return f.server.rate == 2.05; }));
    CHECK(f.sent(kBook + "/speed") == std::vector<Json>{Json::object({{"speed", 2.05}})});
    f.now.pause();
    CHECK(f.until([&] { return f.server.desired == "paused"; }));
}

// Playing on

TEST_CASE("play goes back a little after a pause")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.plays(5000));
    f.playFor(10);
    f.now.pause();
    REQUIRE(f.until([&] { return !f.now.item().playing; }));
    const int asked = f.asked(kBook);
    SUBCASE("not after less than a minute")
    {
        f.clock.advance(50s);
        f.now.togglePause();
        CHECK(f.asked(kBook) == asked);
        CHECK(f.controls.position() == 5010);
    }
    SUBCASE("three seconds after a minute, also without an answer of the server")
    {
        f.clock.advance(61s);
        f.data[kBook] = {.status = 500, .body = {}};
        f.now.togglePause();
        REQUIRE(f.musicIs(MusicState::Playing));
        CHECK(f.controls.position() == 5007);
    }
    SUBCASE("from where another app has reported meanwhile")
    {
        f.clock.advance(3h);
        f.heard(7000, 2h);
        f.now.play();
        REQUIRE(f.musicIs(MusicState::Playing));
        CHECK(f.controls.position() == 6990);
        CHECK(f.opened(f.musicPlayer) == "book-1-part-8");
    }
    SUBCASE("not to what is older than the listening here")
    {
        f.clock.advance(3h);
        f.heard(7000, 5h);
        f.now.play();
        REQUIRE(f.musicIs(MusicState::Playing));
        CHECK(f.controls.position() == 5000);
    }
    SUBCASE("not after a pause that came before the answer")
    {
        f.clock.advance(3h);
        f.now.play();
        f.now.pause();
        f.clock.advance(5s);
        CHECK(f.music.isPaused());
        CHECK(f.controls.position() == 5010);
    }
}

namespace {

/**
 * A phone on which the book stands paused for ten minutes, there or on a device in the kitchen, before play. Its server
 * answers after two seconds, and another app has perhaps heard as far as `further` five minutes ago.
 */
struct AskingFixture : Fixture
{
    explicit AskingFixture(bool isElsewhere, std::optional<double> further = {}, bool isAnswered = true) : Fixture("jam", "mobile")
    {
        if (isElsewhere) {
            REQUIRE(playsElsewhere(5010));
        } else {
            REQUIRE(join());
            REQUIRE(plays(5000));
            playFor(10);
        }
        now.pause();
        REQUIRE(until([this] { return !now.item().playing && server.observed == "paused"; }));
        clock.advance(10min);
        if (further) heard(*further, 5min);
        data[kBook].delay = 2s;
        if (!isAnswered) data[kBook].status = 500;
        from = now.position();
        now.play();
        clock.advance(100ms);
    }

    double from = 0;
};

void playAndWait(bool isElsewhere)
{
    AskingFixture f(isElsewhere);
    CHECK(f.now.item().playing);
    CHECK(f.now.item().waiting);
    f.clock.advance(1s);
    CHECK(f.now.position() == f.from);
    CHECK(f.controls.isPlaying());
    // Nothing sounds yet, so no other device hears of it.
    CHECK(f.server.observed == "paused");

    SUBCASE("until it plays")
    {
        // The second play asks for nothing new.
        f.now.play();
        const int jumps = f.jumps;
        f.clock.advance(950ms);
        CHECK(f.until([&] { return f.now.item().playing && !f.now.item().waiting; }));
        CHECK(f.controls.isPlaying());
        CHECK(f.now.position() == doctest::Approx(f.from - 10).epsilon(0.002));
        CHECK(f.jumps > jumps);
        CHECK(f.server.clientIsActive() != isElsewhere);
    }
    SUBCASE("until the button is pressed again")
    {
        f.now.togglePause();
        f.clock.advance(50ms);
        CHECK_FALSE(f.now.item().playing);
        CHECK_FALSE(f.now.item().waiting);
        f.clock.advance(10s);
        CHECK_FALSE(f.controls.isPlaying());
        CHECK(f.now.position() == f.from);
    }
    SUBCASE("until another book is chosen")
    {
        f.answersLate("book-2", 4s);
        f.controls.start("book-2", {}, {});
        const auto opens = f.musicPlayer.opens.size();
        f.clock.advance(3s);
        CHECK_FALSE(f.controls.isPlaying());
        CHECK(f.musicPlayer.opens.size() == opens);
        CHECK(f.until([&] { return f.spoken.isOpen("book-2") && f.spoken.state() == MusicState::Playing; }));
    }
}

void playAndGoElsewhere(bool isElsewhere)
{
    AskingFixture f(isElsewhere);
    double target = 0;
    SUBCASE("with the slider")
    {
        f.now.seek(7000);
        target = 7000;
    }
    SUBCASE("with a chapter of the list")
    {
        f.controls.playChapter(2);
        target = 2400;
    }
    f.clock.advance(1s);
    CHECK(f.controls.isPlaying());
    CHECK(f.controls.position() >= target);
    CHECK(f.controls.position() < target + 3);
    // The answer comes too late to move it.
    f.clock.advance(2s);
    CHECK(f.controls.isPlaying());
    CHECK(f.controls.position() < target + 6);
}

/** Presses that lead from one place to another wait for the place too. Three seconds are the way back after ten minutes. */
void playAndSkip(bool isElsewhere)
{
    std::optional<double> further = 20'000;
    double target = 19'997;
    std::function<void(AskingFixture &)> press;
    SUBCASE("back")
    {
        press = [](AskingFixture &f) { f.controls.skipBack(); };
        target -= 15;
    }
    SUBCASE("on and on and back")
    {
        press = [](AskingFixture &f) {
            f.controls.skipForward();
            f.controls.skipForward();
            f.controls.skipBack();
        };
        target += 45;
    }
    SUBCASE("by any number of seconds")
    {
        press = [](AskingFixture &f) { f.now.seekBy(-600); };
        target -= 600;
    }
    SUBCASE("to the next chapter")
    {
        press = [](AskingFixture &f) { f.now.next(); };
        target = 20'400;
    }
    SUBCASE("to the beginning of the chapter")
    {
        press = [](AskingFixture &f) { f.now.previous(); };
        target = 19'200;
    }
    SUBCASE("to the next chapter, when the way back leads out of the present one")
    {
        further = 19'201;
        press = [](AskingFixture &f) { f.now.next(); };
        target = 20'400;
    }
    SUBCASE("on to the chapter after the next")
    {
        further = 19'201;
        press = [](AskingFixture &f) {
            f.now.next();
            f.now.next();
        };
        target = 21'600;
    }
    SUBCASE("to the beginning of the chapter, when the way back leads close to it")
    {
        further = 19'205;
        press = [](AskingFixture &f) { f.now.previous(); };
        target = 19'200;
    }
    SUBCASE("to the chapter before")
    {
        press = [](AskingFixture &f) {
            f.now.previous();
            f.now.previous();
        };
        target = 18'000;
    }
    bool isAnswered = true;
    SUBCASE("back, when the server cannot say it")
    {
        press = [](AskingFixture &f) { f.controls.skipBack(); };
        isAnswered = false;
    }
    AskingFixture f(isElsewhere, further, isAnswered);
    if (!isAnswered) target = f.from - 18;
    const double most = target + 3;
    const auto told = f.sent(kBook + "/position").size();
    press(f);
    f.clock.advance(1s);
    CHECK(f.now.item().playing);
    CHECK(f.now.item().waiting);
    CHECK(f.now.position() == f.from);
    if (!isElsewhere) CHECK(f.spoken.state() == MusicState::Paused);
    f.clock.advance(1500ms);
    CHECK(f.controls.isPlaying());
    CHECK_FALSE(f.now.item().waiting);
    CHECK(f.controls.position() >= target);
    CHECK(f.controls.position() < most);
    CHECK(f.sent(kBook + "/position").size() == told);
}

} // namespace

TEST_CASE("a skip that is pressed before the server has said where the member was counts from there")
{
    SUBCASE("on this device") { playAndSkip(false); }
    SUBCASE("on another one") { playAndSkip(true); }
}

TEST_CASE("a skip that waits with play goes with it")
{
    AskingFixture f(false);
    f.controls.skipForward();
    SUBCASE("when it is paused") { f.now.pause(); }
    SUBCASE("when another place is chosen")
    {
        f.now.seek(f.from);
        f.now.pause();
    }
    f.clock.advance(10min);
    f.now.play();
    f.clock.advance(3s);
    CHECK(f.controls.isPlaying());
    CHECK(f.controls.position() == doctest::Approx(f.from - 3));
}

TEST_CASE("play that asks for the place first is shown at once as playing that waits")
{
    SUBCASE("on this device") { playAndWait(false); }
    SUBCASE("on another one") { playAndWait(true); }
}

TEST_CASE("a place that is chosen before the server has said where the member was plays at once")
{
    SUBCASE("on this device") { playAndGoElsewhere(false); }
    SUBCASE("on another one") { playAndGoElsewhere(true); }
}

TEST_CASE("play that waits here ends when another device plays the book meanwhile")
{
    Fixture f("jam", "mobile");
    f.server.addDevice("Kitchen").capabilities = Json::array({"song", "video", "spoken"});
    REQUIRE(f.join());
    REQUIRE(f.plays(5000));
    f.now.pause();
    REQUIRE(f.until([&] { return f.server.observed == "paused"; }));
    f.clock.advance(10min);
    f.heard(5400, 0s);
    f.data[kBook].delay = 2s;
    const auto orders = f.sent("/api/session/control").size();
    f.now.play();
    f.server.playOn("Kitchen", {"s1"}, 0, 5400);
    f.server.media = spokenMedia("book-1");
    f.reportsElsewhere(5400);
    f.clock.advance(10s);
    CHECK(f.session.isRemote());
    CHECK(f.sent("/api/session/control").size() == orders);
    CHECK(f.controls.isPlaying());
    CHECK_FALSE(f.spoken.item());
}

namespace {

/** The listener moves the playback a moment after play, before the server has said where they were. */
struct MovingFixture : AskingFixture
{
    /** With `isSlow` the device that is asked first answers only after the server has. */
    MovingFixture(bool isElsewhere, bool isSlow) : AskingFixture(isElsewhere), slow(isSlow)
    {
        server.addDevice(isElsewhere ? "Garden" : "Kitchen").capabilities = Json::array({"song", "video", "spoken"});
        server.device("Kitchen").silent = isSlow;
        clock.settle();
        controls.skipForward();
        REQUIRE(now.item().waiting);
        opens = musicPlayer.opens.size();
    }

    /** The move that has just been asked for takes place. */
    void moves(const std::vector<const char *> &steps)
    {
        clock.advance(10ms);
        CHECK_FALSE(now.item().waiting);
        clock.advance(3s);
        if (!slow) return;
        CHECK(session.isBusy());
        for (const char *step : steps) {
            REQUIRE(until([&] { return server.hasCommandFor("Kitchen", step); }));
            server.answerFor("Kitchen");
        }
    }

    /** It plays there, and nothing sounds here. */
    void playsOn(const std::string &name, const Json &media, double seconds)
    {
        CHECK(until([&] { return session.isRemote() && session.activeName() == name && session.isPlaying(); }));
        clock.advance(10s);
        CHECK(session.isRemote());
        CHECK(session.message().empty());
        CHECK(server.active == server.device(name).incarnationId);
        CHECK(server.device(name).observed == "playing");
        CHECK(server.media == media);
        CHECK(server.position == doctest::Approx(seconds).epsilon(0.001));
        CHECK_FALSE(spoken.item());
        CHECK(musicPlayer.opens.size() == opens);
    }

    bool slow;
    std::size_t opens = 0;
};

void playAndMove(bool isSlow)
{
    SUBCASE("from here")
    {
        MovingFixture f(false, isSlow);
        f.session.transferTo(f.server.device("Kitchen").incarnationId);
        f.moves({"prepare", "start"});
        f.playsOn("Kitchen", spokenMedia("book-1"), f.from);
    }
    SUBCASE("from one device to another")
    {
        MovingFixture f(true, isSlow);
        f.session.transferTo(f.server.device("Garden").incarnationId);
        f.moves({"quiesce"});
        f.playsOn("Garden", spokenMedia("book-1"), f.from);
        CHECK(f.server.rate == 1.5);
    }
    SUBCASE("for another title")
    {
        MovingFixture f(false, isSlow);
        PlaybackIntent song;
        song.action = PlaybackIntent::Action::Load;
        song.media = Json::object({{"kind", "song"}, {"publicId", "s1"}});
        song.tracks = {Json::object({{"publicId", "s1"}})};
        f.session.startOn(f.server.device("Kitchen").incarnationId, song);
        f.moves({"prepare", "start"});
        f.playsOn("Kitchen", song.media, 0);
    }
    SUBCASE("to here")
    {
        MovingFixture f(true, isSlow);
        f.session.playHere();
        f.moves({"quiesce"});
        CHECK(f.until([&] { return f.server.clientIsActive() && f.spoken.state() == MusicState::Playing; }));
        CHECK(f.spoken.position() == doctest::Approx(f.from).epsilon(0.001));
        CHECK(f.spoken.rate() == 1.5);
        f.clock.advance(10s);
        CHECK(f.controls.isPlaying());
        CHECK(f.server.clientIsActive());
        CHECK(f.session.message().empty());
    }
}

} // namespace

TEST_CASE("a move to another device ends the wait of play, and it plays there")
{
    SUBCASE("at once") { playAndMove(false); }
    SUBCASE("after the answer of the server") { playAndMove(true); }
}

TEST_CASE("play goes on here when the move to another device cannot begin")
{
    AskingFixture f(false);
    const std::string kitchen = f.server.addDevice("Kitchen").incarnationId;
    f.server.dropSockets();
    f.clock.settle();
    REQUIRE_FALSE(f.session.isConnected());
    f.session.transferTo(kitchen);
    CHECK_FALSE(f.session.message().empty());
    CHECK(f.now.item().waiting);
    f.clock.advance(3s);
    CHECK(f.spoken.state() == MusicState::Playing);
}

TEST_CASE("the end of the chapter pauses no book that has yet to play")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.plays(1195));
    f.controls.sleepAtChapterEnd();
    f.playFor(4.5);
    REQUIRE(f.controls.position() == 1199.5);
    f.now.pause();
    f.clock.advance(10min);
    f.data[kBook].delay = 2s;
    f.now.play();
    f.clock.advance(1500ms);
    CHECK(f.controls.isPlaying());
    CHECK(f.controls.sleepTimer());
    CHECK(f.until([&] { return f.spoken.state() == MusicState::Playing; }));
}

TEST_CASE("chapters and skips go through the whole book")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.plays(3605));
    f.controls.skipForward();
    CHECK(f.controls.position() == 3635);
    f.controls.skipBack();
    f.controls.skipBack();
    CHECK(f.controls.position() == 3605);
    f.now.previous();
    CHECK(f.controls.position() == 3600);
    f.now.previous();
    CHECK(f.controls.position() == 2400);
    f.now.next();
    CHECK(f.controls.position() == 3600);
    f.controls.skipBack();
    CHECK(f.controls.position() == 3585);

    f.now.pause();
    f.controls.playChapter(29);
    REQUIRE(f.musicIs(MusicState::Playing));
    CHECK(f.controls.position() == 29 * 1200);
    f.now.next();
    CHECK(f.controls.position() == 29 * 1200);
    f.controls.playChapter(30);
    f.controls.playChapter(-1);
    CHECK(f.controls.position() == 29 * 1200);
    f.controls.seek(0);
    f.controls.skipBack();
    CHECK(f.controls.position() == 0);
}

// The sleep timer

TEST_CASE("the sleep timer pauses the book after its minutes")
{
    Fixture f;
    REQUIRE(f.join());
    f.controls.sleepAfter(15);
    CHECK_FALSE(f.controls.sleepTimer());
    REQUIRE(f.plays(100));
    f.controls.sleepAfter(20);
    CHECK_FALSE(f.controls.sleepTimer());
    f.controls.sleepAfter(15);
    CHECK(f.controls.sleepTimer() == SleepTimer{.minutes = 15, .minutesLeft = 15});
    f.clock.advance(1min);
    CHECK(f.controls.sleepTimer()->minutesLeft == 14);
    f.clock.advance(13min + 59s);
    CHECK(f.controls.sleepTimer()->minutesLeft == 1);
    CHECK(f.controls.isPlaying());
    f.clock.advance(1s);
    CHECK_FALSE(f.controls.sleepTimer());
    CHECK(f.music.isPaused());

    f.now.play();
    f.controls.sleepAfter(30);
    f.controls.stayAwake();
    f.clock.advance(31min);
    CHECK(f.controls.isPlaying());
}

TEST_CASE("the sleep timer pauses the book at the end of the chapter")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.plays(1100));
    f.controls.setRate(2);
    f.controls.sleepAtChapterEnd();
    CHECK(f.controls.sleepTimer() == SleepTimer{});
    SUBCASE("exactly")
    {
        f.playFor(99.5);
        CHECK(f.controls.isPlaying());
        f.clock.advance(249ms);
        CHECK(f.controls.isPlaying());
        f.clock.advance(1ms);
        CHECK(f.music.isPaused());
    }
    SUBCASE("of the one that a seek went to")
    {
        f.controls.seek(2390);
        f.clock.settle();
        CHECK(f.controls.isPlaying());
        f.playFor(9);
        CHECK(f.controls.isPlaying());
        f.playFor(2);
        CHECK(f.music.isPaused());
    }
    CHECK_FALSE(f.controls.sleepTimer());
}

TEST_CASE("the sleep timer for the end of the chapter ends with the book")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.plays(35'995));
    f.controls.sleepAtChapterEnd();
    f.playFor(4);
    f.musicPlayer.end();
    f.clock.settle();
    CHECK_FALSE(f.controls.isPlaying());
    CHECK_FALSE(f.controls.sleepTimer());
    f.now.play();
    REQUIRE(f.musicIs(MusicState::Playing));
    CHECK(f.controls.position() == 0);
}

TEST_CASE("the last chapter ends with the book, and nothing else sleeps with a book")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.plays(35'995));
    f.controls.sleepAfter(15);
    f.playFor(4);
    f.musicPlayer.end();
    f.clock.settle();
    CHECK(f.controls.position() == 36'000);
    CHECK_FALSE(f.controls.isPlaying());
    REQUIRE(f.playSongs({"s1"}));
    CHECK_FALSE(f.controls.sleepTimer());
    f.clock.advance(16min);
    CHECK(f.music.state() == MusicState::Playing);
}

TEST_CASE("a place that was chosen stays chosen when play is paused before it is heard")
{
    Fixture f;
    REQUIRE(f.join());
    f.heard(5010, 2h);
    f.prepares();
    SUBCASE("a chapter of the open book")
    {
        REQUIRE(f.start(5010));
        f.controls.playChapter(20);
    }
    SUBCASE("a chapter after a pause")
    {
        REQUIRE(f.start(5010));
        f.now.pause();
        f.heard(5010, 0s);
        f.clock.advance(10min);
        f.controls.playChapter(20);
    }
    SUBCASE("a start at that time") { REQUIRE(f.start(24'000)); }
    f.clock.advance(5s);
    CHECK(f.controls.position() == 24'000);
    f.now.pause();
    f.clock.advance(5s);
    f.prepares(false);
    f.now.play();
    REQUIRE(f.until([&] { return f.spoken.state() == MusicState::Playing; }));
    CHECK(f.controls.position() == 24'000);
}

TEST_CASE("a book that is paused in its last minute goes on there, and starts again from its page")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.plays(35'900));
    f.playFor(50);
    f.now.pause();
    f.clock.settle();
    f.finished(f.clock.loop.wallNow());
    SUBCASE("with the mark of its own report")
    {
        f.clock.advance(70s);
        f.now.play();
        f.clock.advance(5s);
        CHECK(f.controls.position() == 35'947);
    }
    SUBCASE("with the mark of a report after a seek")
    {
        f.clock.advance(20s);
        f.controls.seek(35'960);
        f.clock.settle();
        f.clock.advance(4s);
        f.finished(f.clock.loop.wallNow() - 4s);
        f.clock.advance(70s);
        f.now.play();
        f.clock.advance(5s);
        CHECK(f.controls.position() == 35'957);
    }
    SUBCASE("unless it was marked elsewhere since")
    {
        f.clock.advance(70s);
        f.finished(f.clock.loop.wallNow() - 30s);
        f.now.play();
        f.clock.advance(5s);
        CHECK(f.controls.position() == 0);
    }
    SUBCASE("from its page")
    {
        REQUIRE(f.plays(35'900));
        REQUIRE(f.start({}, "book-2"));
        REQUIRE(f.start());
        f.clock.advance(5s);
        CHECK(f.controls.position() == 0);
    }
}

TEST_CASE("a book that comes back at its end begins again with one press")
{
    Fixture f;
    REQUIRE(f.join());
    f.spoken.start("book-1", 36'000, 1, true);
    REQUIRE(f.until([&] { return f.spoken.item().has_value(); }));
    f.clock.advance(2s);
    CHECK(f.controls.position() == 36'000);
    CHECK(f.spoken.state() == MusicState::Paused);
    f.now.play();
    REQUIRE(f.until([&] { return f.spoken.state() == MusicState::Playing; }));
    CHECK(f.controls.position() == 0);
}

TEST_CASE("the speed of an episode is sent later when the server is away")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.start({}, "episode-1"));
    REQUIRE(f.until([&] { return f.spoken.state() == MusicState::Playing; }));
    f.data[kEpisode] = {.status = 503, .body = {}};
    f.controls.setRate(1.5);
    f.clock.advance(5s);
    REQUIRE(f.sent(kShowSpeed).size() == 1);
    CHECK(f.sent(kShowSpeed).back()["speed"] == Json(1.5));
}

TEST_CASE("back to the music does nothing without a book")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1", "s2", "s3"}, 1));
    f.musicPlayer.playTo(42);
    SUBCASE("while a song plays")
    {
        f.controls.returnToMusic();
        f.clock.advance(2s);
        CHECK(f.music.state() == MusicState::Playing);
    }
    SUBCASE("the second time")
    {
        REQUIRE(f.plays(100));
        f.controls.returnToMusic();
        f.controls.returnToMusic();
        f.clock.advance(2s);
        CHECK(f.music.isPaused());
    }
    CHECK(f.now.position() == 42);
}

TEST_CASE("a jump into another chapter is told with the new chapter")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.plays(1210));
    f.playFor(5);
    std::vector<std::pair<std::string, double>> told;
    f.scope.connect(f.now.jumped, [&] { told.emplace_back(f.now.controlsItem().id, f.now.controlsPosition()); });
    f.controls.seek(12'100);
    f.clock.settle();
    REQUIRE_FALSE(told.empty());
    for (const auto &[id, position] : told) {
        CHECK(id == "book-1#10");
        CHECK(position == 100);
    }
}

TEST_CASE("time stands still while the server prepares the file")
{
    Fixture f;
    REQUIRE(f.join());
    f.prepares();
    REQUIRE(f.start(5000));
    CHECK(f.until([&] { return f.server.clientIsActive() && f.server.observed == "playing"; }));
    CHECK(f.now.item().preparing);
    const auto reports = f.server.said("session.observe").size();
    const int jumps = f.jumps;
    f.clock.advance(1min);
    // The others hear every ten seconds that it has not moved.
    CHECK(f.server.said("session.observe").size() >= reports + 5);
    CHECK(f.server.said("session.observe").back()["position"] == Json(5000));
    f.prepares(false);
    REQUIRE(f.until([&] { return f.spoken.state() == MusicState::Playing; }));
    CHECK(f.controls.position() == 5000);
    CHECK(f.jumps == jumps);
}

// Another device

TEST_CASE("a phone leads on the book that plays or stands on another device with its player")
{
    Fixture f("jam", "mobile");
    REQUIRE(f.playsElsewhere(1300));
    f.clock.advance(10s);
    SUBCASE("while it plays")
    {
        SUBCASE("with its page") { f.controls.start("book-1", {}, {}); }
        SUBCASE("with a chapter of its page") { f.controls.start("book-1", 6000, {}); }
    }
    SUBCASE("after a pause")
    {
        f.now.pause();
        REQUIRE(f.until([&] { return !f.controls.isPlaying(); }));
        SUBCASE("with play after two minutes")
        {
            f.clock.advance(2min);
            f.now.play();
        }
        SUBCASE("with a chapter") { f.controls.playChapter(5); }
    }
    f.clock.advance(5s);
    CHECK(f.controls.isPlaying());
    CHECK(f.server.active == f.server.device("Kitchen").incarnationId);
    CHECK(f.musicPlayer.opens.empty());
}

TEST_CASE("the page of a book plays it on this phone when the other device that has it is only paused")
{
    std::string kind = "mobile";
    std::optional<double> chapter;
    double place = 1590;
    bool waits = false;
    SUBCASE("at the newest place") {}
    SUBCASE("at a chapter")
    {
        chapter = 6000;
        place = 6000;
    }
    SUBCASE("also while play of the other one waits") { waits = true; }
    SUBCASE("and leaves it to the other device on a computer") { kind = "browser"; }
    const bool here = kind == "mobile";
    Fixture f("jam", kind);
    REQUIRE(f.playsElsewhere(1300));
    f.now.pause();
    REQUIRE(f.until([&] { return !f.controls.isPlaying(); }));
    f.clock.advance(3h);
    // Its last report has told the server more than the session knows.
    f.heard(1600, 2h, 1.5);
    if (waits) f.now.play();
    REQUIRE(f.start(chapter));
    f.clock.advance(5s);
    CHECK(f.spoken.isOpen("book-1") == here);
    CHECK(f.server.clientIsActive() == here);
    CHECK(f.controls.isPlaying());
    CHECK(f.server.device("Kitchen").observed == (here ? "paused" : "playing"));
    if (!here) return;
    CHECK(f.controls.position() == place);
    CHECK(f.controls.rate() == 1.5);
    CHECK(f.server.media["publicId"] == Json("book-1"));
    CHECK(f.server.position == place);
}

TEST_CASE("a book starts on this device while a TV has the account's playback")
{
    std::string kind = "mobile";
    SUBCASE("on a phone") {}
    SUBCASE("on a computer") { kind = "browser"; }
    Fixture f("jam", kind);
    f.heard(5000, 20s, 1.25);
    f.server.addDevice("TV", "tv");
    f.server.playOn("TV", {"song-1", "song-2"}, 0, 10);
    REQUIRE(f.join());
    REQUIRE(f.until([&] { return f.session.isRemote(); }));
    REQUIRE(f.start());
    CHECK(f.until([&] { return f.spoken.state() == MusicState::Playing && f.server.clientIsActive(); }));
    CHECK(f.spoken.isOpen("book-1"));
    CHECK(f.controls.position() == 5000);
    CHECK(f.controls.rate() == 1.25);
    CHECK(f.server.device("TV").observed == "paused");
    CHECK(f.session.message().empty());
}

TEST_CASE("the place on another device stands still while its reports do")
{
    Fixture f;
    REQUIRE(f.playsElsewhere(1300));
    f.clock.advance(5s);
    CHECK(f.controls.position() > 1305);
    for (int reports = 0; reports < 3; ++reports) {
        f.clock.advance(10s);
        f.reportsElsewhere(1300);
    }
    CHECK(f.controls.position() == 1300);
    const int jumps = f.jumps;
    f.clock.advance(9s);
    CHECK(f.controls.position() == 1300);
    // A panel that counts on by itself is told again.
    f.reportsElsewhere(1300);
    CHECK(f.jumps > jumps);

    f.reportsElsewhere(1301);
    f.clock.advance(4s);
    CHECK(f.controls.position() == doctest::Approx(1307));
}

TEST_CASE("the item on another device is asked for again after a failed answer")
{
    Fixture f;
    const auto book = std::exchange(f.data["/api/spoken-items/book-1"], {.status = 503, .body = {}});
    f.server.addDevice("Kitchen").capabilities = Json::array({"song", "video", "spoken"});
    f.server.playOn("Kitchen", {"song-1"}, 0, 1300);
    f.server.media = Json::object({{"kind", "spoken"}, {"publicId", "book-1"}});
    ++f.server.revision;
    REQUIRE(f.join());
    f.clock.advance(3s);
    CHECK(f.controls.item() == nullptr);
    f.data["/api/spoken-items/book-1"] = book;
    f.reportsElsewhere(1310);
    f.clock.advance(3s);
    REQUIRE(f.controls.item() != nullptr);
    CHECK(f.now.item().canSeek);
    const int asked = f.asked("/api/spoken-items/book-1");
    f.reportsElsewhere(1320);
    f.clock.advance(3s);
    CHECK(f.asked("/api/spoken-items/book-1") == asked);

    // One that the member may not hear is not asked for over and over.
    f.data["/api/spoken-items/book-2"] = {.status = 404, .body = {}};
    f.server.media = Json::object({{"kind", "spoken"}, {"publicId", "book-2"}});
    ++f.server.revision;
    for (const double seconds : {10.0, 20.0, 30.0}) {
        f.reportsElsewhere(seconds);
        f.clock.advance(3s);
    }
    CHECK(f.asked("/api/spoken-items/book-2") == 1);
}

TEST_CASE("the same controls lead a book on another device")
{
    Fixture f;
    REQUIRE(f.playsElsewhere(1300));
    CHECK(f.now.item().chapter == "Chapter 2");
    CHECK(f.now.item().rate == 1.5);
    const double before = f.controls.position();
    const int jumps = f.jumps;
    f.clock.advance(10s);
    CHECK(f.controls.position() == doctest::Approx(before + 15));
    CHECK(f.jumps == jumps);

    f.controls.seek(2000);
    CHECK(f.until([&] { return f.server.position == 2000; }));
    f.controls.setRate(1.25);
    CHECK(f.controls.rate() == 1.25);
    CHECK(f.until([&] { return f.server.rate == 1.25; }));
    CHECK(f.controls.rate() == 1.25);
    CHECK(f.sent(kBook + "/speed").size() == 1);
    f.now.pause();
    CHECK(f.until([&] { return !f.controls.isPlaying(); }));

    // After an hour the other device begins ten seconds earlier.
    const double paused = f.controls.position();
    f.clock.advance(1h);
    f.now.play();
    CHECK(f.until([&] { return f.controls.isPlaying(); }));
    CHECK(f.server.position == doctest::Approx(paused - 10));
    CHECK(f.server.rate == 1.25);
    CHECK(f.music.state() == MusicState::Idle);

    f.controls.playChapter(5);
    CHECK(f.until([&] { return f.server.position == 6000; }));
}

TEST_CASE("the sleep timer stops another device at the end of the chapter")
{
    Fixture f;
    REQUIRE(f.playsElsewhere(1170));
    f.controls.sleepAtChapterEnd();
    // Thirty seconds at one and a half times the speed.
    f.clock.advance(10s);
    f.reportsElsewhere(1185);
    f.clock.advance(9s);
    CHECK(f.controls.isPlaying());
    f.clock.advance(2s);
    CHECK_FALSE(f.controls.isPlaying());
    CHECK_FALSE(f.controls.sleepTimer());
}

TEST_CASE("a book is started on the device that has the account's playback")
{
    Fixture f;
    REQUIRE(f.playsElsewhere(1300));
    f.heard(5000, 2h, 2);
    REQUIRE(f.start({}, "book-2"));
    CHECK(f.until([&] { return f.server.position == 4990; }));
    CHECK(f.server.media["publicId"].string() == "book-2");
    CHECK(f.server.rate == 2);
    CHECK(f.music.state() == MusicState::Idle);

    // The music waits there too.
    f.controls.returnToMusic();
    CHECK(f.until([&] { return f.server.media["kind"].string() == "song"; }));
    CHECK(f.server.desired == "paused");
}

TEST_CASE("the way back to the music stays while the book is on another device")
{
    Fixture f;
    f.server.addDevice("Kitchen").capabilities = Json::array({"song", "video", "spoken"});
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1", "s2", "s3"}, 1));
    REQUIRE(f.until([&] { return f.server.clientIsActive(); }));
    f.musicPlayer.playTo(42);
    REQUIRE(f.plays(100));
    f.session.transferTo(f.server.device("Kitchen").incarnationId);
    REQUIRE(f.until([&] { return f.session.isRemote() && !f.session.isBusy() && !f.spoken.item() && f.controls.item() != nullptr; }));
    f.controls.returnToMusic();
    CHECK(f.until([&] { return f.server.media["publicId"].string() == "s2"; }));
    CHECK(f.server.position == 42);
    CHECK(f.server.desired == "paused");
}

TEST_CASE("a book is started on a device that is chosen for it")
{
    Fixture f;
    f.heard(5000, 20s, 1.5);
    f.server.addDevice("Kitchen").capabilities = Json::array({"song", "video", "spoken"});
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1"}));
    const auto deviceOf = [&](bool local) {
        const auto devices = f.session.destinations();
        return std::ranges::find(devices, local, &PlaybackDestination::local)->incarnationId;
    };
    std::vector<bool> done;
    const auto note = [&](const std::expected<void, Failure> &started) { done.push_back(started.has_value()); };
    REQUIRE(f.until([&] { return f.server.clientIsActive(); }));
    f.controls.startOn(deviceOf(false), "book-1", {}, note);
    REQUIRE(f.until([&] { return f.server.active == f.server.device("Kitchen").incarnationId; }));
    CHECK(f.server.media["publicId"].string() == "book-1");
    CHECK(f.server.position == 5000);
    CHECK(f.server.rate == 1.5);
    CHECK_FALSE(f.spoken.item());

    f.controls.startOn(deviceOf(true), "book-2", 60, note);
    REQUIRE(f.until([&] { return f.spoken.isOpen("book-2") && f.spoken.state() == MusicState::Playing; }));
    CHECK(f.spoken.position() == 60);
    CHECK(f.until([&] { return f.server.clientIsActive(); }));
    CHECK(done == std::vector<bool>{true, true});
}

TEST_CASE("a book moves here with its place and its rate")
{
    Fixture f;
    REQUIRE(f.playsElsewhere(16 * 900 + 720));
    f.controls.sleepAtChapterEnd();
    f.session.playHere();
    REQUIRE(f.until([&] { return f.spoken.state() == MusicState::Playing; }));
    CHECK(f.spoken.position() == doctest::Approx(16 * 900 + 720).epsilon(0.001));
    CHECK(f.musicPlayer.speed == 1.5);
    CHECK(f.controls.sleepTimer());
}
