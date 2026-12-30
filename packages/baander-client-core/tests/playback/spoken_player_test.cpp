#include "baander/client/playback/spoken_player.h"

#include "playback/music_fixture.h"

#include <doctest/doctest.h>

#include <cmath>
#include <memory>
#include <optional>
#include <string>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;
using test::FakePlayer;

namespace {

using Strings = std::vector<std::string>;

/** Parts of ten minutes, with a chapter of 25 minutes across each two and a half of them. */
SpokenItem book(int parts = 3, const std::string &id = "book-1")
{
    SpokenItem item{.publicId = id, .title = "The Lighthouse Keeper", .byline = "Ellen Winther", .coverUrl = {}, .files = {}, .chapters = {}};
    for (int part = 1; part <= parts; ++part) {
        item.files.push_back({.publicId = id + "-part-" + std::to_string(part), .start = item.duration, .duration = 600});
        item.duration += 600;
    }
    return item;
}

struct Fixture : test::MusicFixture
{
    explicit Fixture(PlayerAbilities abilities = FakePlayer::allAbilities()) : MusicFixture(abilities) { use(); }

    /** The player and the queue of reports of the account. */
    void use()
    {
        spoken = std::make_unique<SpokenPlayer>(clock.loop, *playback, authority);
        spoken->setApiClient(&api);
        reports = std::make_unique<OfflineReportQueue>(api, [this] { return online; });
        spoken->setReports(reports.get());
    }

    void open(double seconds = 0, double rate = 1, bool paused = false)
    {
        spoken->open(book(), seconds, rate, paused);
        run();
    }

    /** The present part plays up to here, in steps that a player reports. */
    void playFor(int length)
    {
        for (int second = 0; second < length; ++second) {
            clock.advance(1s);
            player.playTo(player.items.at(0).position + player.speed);
        }
        run();
    }

    /** The places that were reported, as `part-1 at 12000`. */
    Strings reported() const
    {
        Strings places;
        for (const QueuedReport &report : reports->reports()) {
            CHECK(report.path == "/api/audiobooks/book-1/position");
            CHECK(report.method == "PUT");
            places.push_back(report.body["file"].string() + " at " + std::to_string(report.body["offsetMs"].integer()));
        }
        return places;
    }

    bool online = false;
    std::unique_ptr<OfflineReportQueue> reports;
    std::unique_ptr<SpokenPlayer> spoken;
};

Json delivered(const char *kind, const std::string &url)
{
    return Json::object({{"kind", kind}, {"url", url}}).setPresent("selection", std::string(kind) == "copy"
        ? Json::object({{"container", "mp4"}, {"transport", "file"}, {"audioStreamIndex", 0}}) : Json());
}

} // namespace

TEST_CASE("the files of a book play as one item, beside the queue")
{
    Fixture f;
    f.start(test::songs({"a", "b", "c", "d", "e", "f"}), 4);
    f.player.playTo(42);
    f.open(700);
    CHECK(f.deliveriesOf("book-1-part-2").front()["kind"].string() == "spoken");
    CHECK(f.inPlayer() == Strings{"book-1-part-2", "book-1-part-3"});
    CHECK(f.player.opens.back().start == 100);
    CHECK(f.spoken->state() == MusicState::Playing);
    CHECK(f.spoken->position() == 700);
    CHECK(f.playback->currentIndex() == -1);
    CHECK(f.playback->currentTrack().isNull());
    CHECK(f.queue.state().currentIndex == 4);
    CHECK_FALSE(f.queue.state().playing);

    // The next part follows without a gap, and the time goes on.
    f.player.playTo(599);
    CHECK(f.spoken->position() == 1199);
    f.player.end();
    f.run();
    CHECK(f.spoken->position() == 1200);
    f.player.playTo(30);
    CHECK(f.spoken->position() == 1230);

    // The queue can be edited meanwhile.
    CHECK(f.playback->removeFromQueue(0));
    CHECK(f.spoken->position() == 1230);
    f.playback->next();
    CHECK(f.playing() == "book-1-part-3");

    // The queue stands at its fifth song, where it was left.
    f.playback->returnToQueue();
    f.run();
    CHECK(f.playing() == "e");
    CHECK(f.player.opens.back().start == 42);
    CHECK(f.playback->isPaused());
    CHECK(f.queue.state().currentIndex == 3);
    CHECK_FALSE(f.spoken->item());
    // It was in the play history before, and the book never comes there.
    f.playback->resume();
    f.run();
    CHECK(f.playedIds() == Strings{"e"});
}

TEST_CASE("nothing of the queue's modes touches a book")
{
    Fixture f;
    f.prefer([](PlayerPreferences &preferences) {
        preferences.crossfadeEnabled = true;
        preferences.crossfadeDuration = 5;
        preferences.repeat = RepeatMode::One;
    });
    f.open(1795);
    f.player.reportDuration(600);
    f.player.playTo(598);
    f.run();
    CHECK_FALSE(f.playback->isCrossfading());
    CHECK(f.meter.asked.empty());
    CHECK(f.inPlayer() == Strings{"book-1-part-3"});
    CHECK(f.playback->sound().empty());

    f.player.end();
    f.run();
    CHECK(f.spoken->state() == MusicState::Paused);
    CHECK(f.spoken->position() == 1800);
    CHECK(f.plays.empty());
    CHECK(f.meter.asked.empty());

    // After its end it begins again.
    f.spoken->play();
    f.run();
    CHECK(f.playing() == "book-1-part-1");
    CHECK(f.spoken->state() == MusicState::Playing);
    CHECK(f.spoken->position() == 0);
}

TEST_CASE("a book keeps the volume and the equalizer, and its speed ends with it")
{
    Fixture f;
    f.playback->setVolume(0.5);
    f.open(0, 1.52);
    CHECK(f.spoken->rate() == 1.5);
    CHECK(f.player.speed == 1.5);
    CHECK(f.player.volume == 0.5);
    f.playback->setVolume(1);
    // The samples of a book at another speed are not those of its file.
    CHECK_FALSE(f.playback->isExact());
    f.spoken->setRate(1);
    CHECK(f.playback->isExact());
    AudioPreferences preferences = f.playback->audioPreferences();
    preferences.masterGain = -3;
    f.playback->setAudioPreferences(preferences);
    CHECK_FALSE(f.playback->sound().empty());

    f.spoken->setRate(2);
    f.start(test::songs({"a"}));
    CHECK(f.player.speed == 1);
    CHECK(f.playing() == "a");
    CHECK_FALSE(f.spoken->item());
}

TEST_CASE("a seek goes to the file that holds the place")
{
    Fixture f;
    f.open(10);
    f.spoken->seek(400);
    f.run();
    CHECK(f.player.seeks == std::vector<double>{400});
    f.spoken->seek(1300);
    CHECK(f.spoken->position() == 1300);
    f.run();
    CHECK(f.playing() == "book-1-part-3");
    CHECK(f.player.opens.back().start == 100);
    CHECK(f.spoken->state() == MusicState::Playing);
    // The end of a part is the beginning of the next one.
    f.spoken->pause();
    f.spoken->seek(600);
    f.run();
    CHECK(f.playing() == "book-1-part-2");
    CHECK(f.player.opens.back().start == 0);
    CHECK(f.spoken->state() == MusicState::Paused);
    f.spoken->seek(5000);
    CHECK(f.spoken->position() == 1800);
    f.spoken->seek(std::nan(""));
    CHECK(f.spoken->position() == 1800);
}

TEST_CASE("a book that is open goes on elsewhere in it at once")
{
    Fixture f;
    f.open(10);
    f.spoken->pause();
    f.open(7, 1.25);
    CHECK(f.player.opens.size() == 1);
    CHECK(f.player.seeks == std::vector<double>{7});
    CHECK(f.spoken->state() == MusicState::Playing);
    CHECK(f.player.speed == 1.25);
}

TEST_CASE("another book takes the place of the one that is open, also at the same part")
{
    Fixture f;
    f.open(10);
    f.playFor(5);
    f.spoken->open(book(1, "book-2"), 300, 1, false);
    f.run();
    CHECK(f.playing() == "book-2-part-1");
    CHECK(f.player.seeks.empty());
    CHECK(f.player.opens.back().start == 300);
    CHECK(f.spoken->position() == 300);
}

// Where the member is

TEST_CASE("the place is reported after half a minute of play, at a pause, after a seek and at the end")
{
    Fixture f;
    f.open(590);
    CHECK(f.reported().empty());
    f.playFor(9);
    f.player.end();
    f.run();
    f.playFor(20);
    CHECK(f.reported().empty());
    f.playFor(2);
    CHECK(f.reported() == Strings{"book-1-part-2 at 22000"});
    CHECK(f.reports->reports().front().body["observedAt"].string() == isoTime(f.clock.loop.wallNow()));

    // Only the newest place matters.
    f.playFor(3);
    f.spoken->pause();
    CHECK(f.reported() == Strings{"book-1-part-2 at 25000"});
    f.spoken->play();
    f.spoken->pause();
    CHECK(f.reported() == Strings{"book-1-part-2 at 25000"});

    f.spoken->seek(1700);
    f.run();
    CHECK(f.reported() == Strings{"book-1-part-3 at 500000"});
    f.spoken->play();
    f.playFor(5);
    f.player.playTo(599);
    f.player.end();
    f.run();
    CHECK(f.reported() == Strings{"book-1-part-3 at 600000"});
}

TEST_CASE("an episode reports its place under its own ID")
{
    Fixture f;
    f.spoken->open({.publicId = "episode-1", .title = "The Old Pier", .byline = "Harbour Talk", .coverUrl = {}, .duration = 3600,
                    .files = {{.publicId = "episode-1", .start = 0, .duration = 3600}}, .chapters = {}}, 600, 1, false);
    f.run();
    f.playFor(10);
    f.spoken->pause();
    f.run();
    REQUIRE_FALSE(f.reports->reports().empty());
    const QueuedReport &report = f.reports->reports().back();
    CHECK(report.path == "/api/podcasts/episodes/episode-1/position");
    CHECK(report.body["file"] == Json("episode-1"));
    CHECK(report.body["offsetMs"] == Json(610'000));
}

TEST_CASE("whatever ends a book reports the place first")
{
    Fixture f;
    f.open(100);
    f.playFor(7);
    SUBCASE("a song") { f.start(test::songs({"a"})); }
    SUBCASE("another book") { f.spoken->open(book(2, "book-2"), 0, 1, false); }
    SUBCASE("a stop") { f.playback->stop(); }
    SUBCASE("a radio station") { f.playback->playRadio({.url = "https://radio.baander.app/1", .title = "Radio Eins", .stationId = "1", .artworkUrl = {}}); }
    SUBCASE("a party") { f.playback->loadPartyTrack("party-1", test::song("p"), 3); }
    CHECK(f.reported() == Strings{"book-1-part-1 at 107000"});
}

TEST_CASE("the place outlives the app when it closes without a connection")
{
    Fixture f;
    Json kept;
    f.reports->keep({}, [&](const Json &waiting) { kept = waiting; });
    f.open(100);
    f.playFor(7);
    // As at the end of the app.
    f.playback->stop();
    f.spoken.reset();
    f.reports.reset();
    f.restart();
    f.use();
    CHECK(f.reports->reports().empty());
    f.reports->keep(kept, [&](const Json &waiting) { kept = waiting; });
    CHECK(f.reported() == Strings{"book-1-part-1 at 107000"});

    f.online = true;
    f.reports->flush();
    f.clock.settle();
    const auto &sent = f.http.last();
    CHECK(sent.request.method == "PUT");
    CHECK(sent.target() == "https://tv.baander.app/api/audiobooks/book-1/position");
    CHECK(sent.json()["offsetMs"].integer() == 107000);
    f.run();
    CHECK(kept.empty());
}

TEST_CASE("the report about a book that has been joined with another goes")
{
    Fixture f;
    f.open(100);
    f.playFor(7);
    f.spoken->pause();
    f.online = true;
    f.reports->flush();
    f.clock.settle();
    f.http.last().answer(404, test::refusal("The audiobook was not found."));
    CHECK(f.reports->reports().empty());
}

TEST_CASE("a report that found no account waits for it")
{
    Fixture f;
    f.spoken->setReports(nullptr);
    f.open(100);
    f.playFor(7);
    f.spoken->pause();
    f.spoken->setReports(f.reports.get());
    CHECK(f.reported() == Strings{"book-1-part-1 at 107000"});
}

// What the server has to prepare

TEST_CASE("a file that is still converted plays from its beginning only")
{
    Fixture f;
    f.deliveryOf["book-1-part-1"] = delivered("encoded", "https://media.baander.app/converted?of=/book-1-part-1");
    f.open();
    CHECK(f.spoken->state() == MusicState::Playing);
    CHECK(f.playing() == "book-1-part-1");
    CHECK_FALSE(f.spoken->isPreparing());
    f.playFor(12);

    // It has no other places until the server has converted all of it.
    f.spoken->seek(300);
    f.run();
    CHECK(f.player.seeks.empty());
    CHECK(f.spoken->isPreparing());
    CHECK(f.spoken->state() == MusicState::Loading);
    CHECK(f.spoken->position() == 300);
    CHECK(f.player.items.empty());
    f.advance(2min);
    CHECK(f.spoken->isPreparing());
    CHECK_FALSE(f.playback->isRecovering());
    // The member has not been there yet.
    CHECK(f.reported().empty());

    f.deliveryOf["book-1-part-1"] = delivered("cached", "https://media.baander.app/converted?of=/book-1-part-1");
    f.advance(5s);
    CHECK_FALSE(f.spoken->isPreparing());
    CHECK(f.spoken->state() == MusicState::Playing);
    CHECK(f.player.opens.back().start == 300);
    CHECK(f.reported() == Strings{"book-1-part-1 at 300000"});
}

TEST_CASE("a conversion that has yet to begin is asked for again")
{
    Fixture f;
    f.deliveryOf["book-1-part-1"] = Json::object({{"kind", "encoded"}, {"url", nullptr}});
    f.open();
    CHECK(f.spoken->isPreparing());
    f.spoken->pause();
    CHECK(f.spoken->state() == MusicState::Paused);
    f.deliveryOf.clear();
    f.advance(5s);
    CHECK(f.deliveriesOf("book-1-part-1").size() == 2);
    CHECK_FALSE(f.spoken->isPreparing());
    CHECK(f.spoken->state() == MusicState::Paused);
    CHECK(f.playing() == "book-1-part-1");
}

TEST_CASE("nobody asks for a conversion any more once something else plays")
{
    Fixture f;
    f.deliveryOf["book-1-part-1"] = delivered("encoded", {});
    f.open();
    f.start(test::songs({"a"}));
    f.advance(30s);
    CHECK(f.deliveriesOf("book-1-part-1").size() == 1);
    CHECK_FALSE(f.playback->isPreparing());
}

TEST_CASE("the player gets the address of a copy when the server has made it")
{
    Fixture f;
    f.deliveryOf["book-1-part-1"] = delivered("copy", "https://media.baander.app/copy?of=/book-1-part-1");
    SUBCASE("within the time that the server takes for an answer")
    {
        f.copyStatuses = {0};
        f.open(50);
        CHECK(f.spoken->isPreparing());
        CHECK(f.http.last().target() == "https://media.baander.app/copy?of=/book-1-part-1");
        CHECK(f.http.last().header("Authorization").empty());
        f.advance(40s);
        CHECK(f.spoken->isPreparing());
        f.copyStatuses.clear();
        f.run();
        CHECK(f.deliveriesOf("book-1-part-1").size() == 1);
    }
    SUBCASE("after a while in which it had no room")
    {
        f.copyStatuses = {503};
        f.open(50);
        f.advance(19s);
        CHECK(f.spoken->isPreparing());
        f.advance(1s);
        CHECK(f.deliveriesOf("book-1-part-1").size() == 2);
    }
    SUBCASE("after an address that it refused")
    {
        f.copyStatuses = {409};
        f.open(50);
        CHECK(f.deliveriesOf("book-1-part-1").size() == 2);
    }
    CHECK_FALSE(f.spoken->isPreparing());
    CHECK(f.spoken->state() == MusicState::Playing);
    CHECK(f.playing() == "book-1-part-1");
    CHECK(f.player.opens.back().start == 50);
}

TEST_CASE("a copy that is refused twice ends playback")
{
    Fixture f;
    f.deliveryOf["book-1-part-1"] = delivered("copy", "https://media.baander.app/copy?of=/book-1-part-1");
    f.copyStatuses = {409, 409};
    f.open(50);
    CHECK(f.spoken->state() == MusicState::Error);
    CHECK_FALSE(f.playback->errorMessage().empty());
    f.copyStatuses.clear();
    f.spoken->play();
    f.run();
    CHECK(f.spoken->state() == MusicState::Playing);
    CHECK(f.spoken->position() == 50);
}

TEST_CASE("a next part that the server still prepares does not hold up the present one")
{
    Fixture f;
    f.deliveryOf["book-1-part-2"] = delivered("encoded", {});
    f.open(590);
    CHECK(f.spoken->state() == MusicState::Playing);
    CHECK_FALSE(f.spoken->isPreparing());
    CHECK(f.inPlayer() == Strings{"book-1-part-1"});
    f.player.playTo(599);
    f.player.end();
    f.run();
    CHECK(f.spoken->isPreparing());
    CHECK(f.spoken->position() == 600);
    f.deliveryOf.clear();
    f.advance(5s);
    CHECK(f.spoken->state() == MusicState::Playing);
    CHECK(f.playing() == "book-1-part-2");
}

// Interruptions

TEST_CASE("an address that fails is asked for again before the file counts as unplayable")
{
    Fixture f;
    f.open(100);
    f.player.playTo(110);
    f.player.opening = FakePlayer::Opening::Fails;
    f.player.end(PlayerEnd::Failed);
    f.run();
    const auto asked = f.deliveriesOf("book-1-part-1");
    REQUIRE(asked.size() == 3);
    CHECK_FALSE(asked[1]["sourcePlaybackFailed"].boolean());
    CHECK(asked[2]["sourcePlaybackFailed"].boolean());
    CHECK(f.spoken->state() == MusicState::Error);

    f.player.opening = FakePlayer::Opening::Works;
    f.spoken->play();
    f.run();
    CHECK(f.spoken->state() == MusicState::Playing);
    CHECK(f.spoken->position() == 110);
}

TEST_CASE("a book goes on where it was after the server was away")
{
    Fixture f;
    f.open(700);
    f.player.playTo(150);
    f.down = true;
    f.player.end(PlayerEnd::Failed);
    f.run();
    CHECK(f.playback->isRecovering());
    CHECK(f.spoken->position() == 750);
    f.down = false;
    f.advance(30s);
    CHECK(f.spoken->state() == MusicState::Playing);
    CHECK(f.playing() == "book-1-part-2");
    CHECK(f.player.opens.back().start == 150);
}

TEST_CASE("a limit for songs does not touch a book")
{
    Fixture f;
    f.open(100);
    f.playback->setQualityLimit(128);
    f.run();
    f.spoken->seek(1300);
    f.run();
    CHECK(f.playing() == "book-1-part-3");
    CHECK(f.encodes.empty());
}

// Reading the item

TEST_CASE("what the member heard goes out before their session ends")
{
    Fixture f;
    f.online = true;
    f.open(100);
    f.playFor(12);
    // An earlier report has no answer yet.
    f.reports->add({.path = "/api/activity/play", .body = {}});
    const std::size_t before = f.http.count();
    f.spoken->reportPlace();
    f.reports->discard();
    f.run();
    REQUIRE(f.http.count() == before + 1);
    CHECK(f.http.last().target() == "https://tv.baander.app/api/audiobooks/book-1/position");
    CHECK(f.http.last().json()["offsetMs"] == Json(112'000));
    f.spoken->reportPlace();
    CHECK(f.http.count() == before + 1);
}

TEST_CASE("an item is read once for the starts of a few minutes")
{
    Fixture f;
    f.data["/api/spoken-items/book-1"] = *Json::parse(R"({"publicId": "book-1", "title": "The Lighthouse Keeper", "duration": 60,
        "files": [{"publicId": "part-1", "start": 0, "duration": 60}], "chapters": []})");
    std::vector<bool> done;
    const auto start = [&](double seconds) {
        f.spoken->start("book-1", seconds, 1, false, [&](const std::expected<void, Failure> &started) { done.push_back(started.has_value()); });
        f.run();
    };
    start(5);
    CHECK(f.spoken->position() == 5);
    const std::size_t requests = f.http.count();
    start(20);
    CHECK(f.http.count() == requests);
    CHECK(f.spoken->position() == 20);
    f.clock.advance(6min);
    start(30);
    CHECK(f.http.count() == requests + 1);

    f.down = true;
    f.spoken->start("book-2", 0, 1, false, [&](const std::expected<void, Failure> &started) { done.push_back(started.has_value()); });
    f.run();
    CHECK(done == std::vector<bool>{true, true, true, false});
    CHECK(f.spoken->isOpen("book-1"));
}
