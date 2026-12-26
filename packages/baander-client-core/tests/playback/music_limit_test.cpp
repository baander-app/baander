#include "playback/music_fixture.h"

#include <doctest/doctest.h>

#include <string>
#include <utility>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;
using test::song;
using Ids = std::vector<std::string>;

namespace {

constexpr const char *kOriginalPlays = "The server cannot send this song within your quality limit, so its original plays.";

/** A telephone, whose app skips the songs that are refused for themselves. */
struct Fixture : test::MusicFixture
{
    Fixture()
    {
        platform = "mobile";
        skipsRefused = true;
        restart();
    }

    /** A song of 200 seconds without loss, far above any limit. */
    static Json large(const std::string &id) { return song(id, 200, 900); }

    /** The tracks in the player that it reads from a buffer; it asks for the address of all others. */
    std::vector<bool> readsBuffer() const
    {
        std::vector<bool> reads;
        for (const test::FakePlayer::Item &item : player.items) reads.push_back(item.opened.buffer != 0);
        return reads;
    }

    /** The player wants the bytes of the item at this place, 0 for the current one, and gives what was asked for. */
    std::string want(std::size_t place)
    {
        const std::size_t before = encodes.size();
        player.handlers().bufferWanted(player.items.at(place).opened.buffer);
        run();
        return encodes.size() == before ? std::string() : target(encodes.back());
    }

    /** The server refuses the encode that was asked for last, and the player comes to the item that reads it. */
    void refuseEncode(int status = 403)
    {
        http.at(encodes.back()).answer(status, test::refusal("Audio transcoding is turned off on this server."));
        clock.settle();
    }

    /** The current song plays to its end. */
    void finish()
    {
        player.playTo(199);
        player.end();
        run();
    }

    void failItem()
    {
        player.end(PlayerEnd::Failed);
        run();
    }
};

} // namespace

TEST_CASE("the limit holds from the song after the one that plays")
{
    Fixture f;
    f.start({f.large("a"), f.large("b"), f.large("c"), f.large("d")});
    f.player.playTo(60);
    REQUIRE(f.inPlayer() == Ids{"a", "b", "c"});

    f.playback->setQualityLimit(160);
    f.run();
    CHECK(f.player.opens.size() == 1);
    CHECK(f.playing() == "a");
    CHECK(f.playback->position() == 60);
    CHECK(f.readsBuffer() == std::vector{false, true, true});
    CHECK(f.want(1) == "/api/stream/track?bitrate=160000&format=opus&id=b");
    CHECK(f.want(2) == "/api/stream/track?bitrate=160000&format=opus&id=c");
    CHECK(f.deliveriesOf("b").size() == 1);
    // The same limit once more leaves the player what it has.
    f.playback->setQualityLimit(160);
    CHECK_FALSE(f.player.buffers[f.player.items.at(1).opened.buffer].dropped);
    CHECK(f.http.at(f.encodes.at(0)).isOpen());
    f.http.at(f.encodes.at(0)).answer(200);
    f.clock.settle();

    f.finish();
    CHECK(f.shown() == "b");
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.playback->errorMessage().empty());
    const BufferId plays = f.player.current().buffer;
    const BufferId waits = f.player.items.at(1).opened.buffer;

    // The song goes on from its encode when the limit no longer holds, and the next ones come as their files.
    f.playback->setQualityLimit({});
    f.run();
    CHECK(f.player.current().buffer == plays);
    CHECK_FALSE(f.player.buffers[plays].dropped);
    CHECK(f.player.buffers[waits].dropped);
    CHECK(f.inPlayer() == Ids{"", "c", "d"});
    CHECK(f.playedIds() == Ids{"a", "b"});
}

TEST_CASE("a song that fits the limit plays from its file")
{
    Fixture f;
    f.playback->setQualityLimit(160);
    f.start({song("a", 200, 128), song("b", 200, 160)});
    CHECK(f.inPlayer() == Ids{"a", "b"});
    CHECK(f.playback->errorMessage().empty());
    CHECK(f.encodes.empty());
}

TEST_CASE("a song whose way to play is still being asked for obeys a limit that comes meanwhile")
{
    Fixture f;
    f.silentTracks = {"a"};
    f.start({f.large("a"), f.large("b")});
    REQUIRE(f.player.opens.empty());
    f.playback->setQualityLimit(96);
    f.run();
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.readsBuffer() == std::vector{true, true});
    CHECK(f.want(0) == "/api/stream/track?bitrate=96000&format=opus&id=a");
}

TEST_CASE("on a server without conversion the originals play, and the listener hears of it once")
{
    Fixture f;
    f.playback->setQualityLimit(160);
    f.start({f.large("a"), f.large("b"), song("c", 200, 128), f.large("d")});
    f.want(0);
    f.refuseEncode();
    f.failItem();
    CHECK(f.shown() == "a");
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.inPlayer() == Ids{"a", "b", "c"});
    CHECK(f.playback->errorMessage() == kOriginalPlays);
    CHECK_FALSE(f.playback->isRecovering());
    // Its file has not failed.
    CHECK_FALSE(f.deliveriesOf("a").back().contains("sourcePlaybackFailed"));

    for (const char *id : {"b", "c", "d"}) {
        f.finish();
        CHECK(f.shown() == id);
        CHECK(f.playback->errorMessage().empty());
    }
    CHECK(f.encodes.size() == 1);
    CHECK(f.count(&MusicChange::failed) == 0);

    // On another connection the server is asked again, and the listener has heard of it.
    f.playback->setQualityLimit({});
    f.playback->setQualityLimit(160);
    f.start({f.large("e")});
    f.want(0);
    f.refuseEncode();
    f.failItem();
    CHECK(f.playing() == "e");
    CHECK(f.playback->errorMessage().empty());

    f.playback->setApiClient(nullptr);
    f.playback->setApiClient(&f.api);
    f.start({f.large("f")});
    f.want(0);
    f.refuseEncode();
    f.failItem();
    CHECK(f.playback->errorMessage() == kOriginalPlays);
}

TEST_CASE("a song that waits in the player is not skipped when its encode is refused")
{
    Fixture f;
    f.start({f.large("a"), f.large("b"), f.large("c")});
    f.playback->setQualityLimit(160);
    f.run();
    f.want(1);
    int status = 403;
    SUBCASE("on a server without conversion") {}
    SUBCASE("on a server without slots for it") { status = 409; }
    SUBCASE("because this song cannot be converted") { status = 500; }
    f.refuseEncode(status);
    f.finish();
    f.failItem();
    CHECK(f.shown() == "b");
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.playing() == "b");
    CHECK(f.player.current().start == 0);
    CHECK(f.playback->errorMessage() == kOriginalPlays);
    CHECK(f.readsBuffer() == std::vector{false, status == 500});
    CHECK(f.playedIds() == Ids{"a", "b"});
}

TEST_CASE("a song that only an encode could play is skipped under a limit too")
{
    Fixture f;
    f.incompatibility = "audio_transcoding_disabled";
    f.refusedTracks = {"wma"};
    f.playback->setQualityLimit(160);
    f.start({f.large("wma"), f.large("flac"), f.large("alac")});
    f.want(0);
    f.refuseEncode();
    f.failItem();
    REQUIRE(f.shown() == "flac");
    f.want(0);
    f.refuseEncode();
    f.failItem();
    CHECK(f.playing() == "flac");
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.playback->errorMessage() == kOriginalPlays);
}

TEST_CASE("an encode that plays stays one when the limit changes")
{
    Fixture f;
    f.playback->setQualityLimit(160);
    f.start({f.large("a")});
    const BufferId buffer = f.player.current().buffer;
    f.want(0);
    f.player.playTo(40);
    f.playback->setQualityLimit(96);
    CHECK(f.player.current().buffer == buffer);
    CHECK(f.http.at(f.encodes.at(0)).isOpen());
    SUBCASE("without a position before the whole of it has arrived")
    {
        f.playback->seek(90);
        f.run();
        CHECK(f.player.seeks.empty());
        CHECK(f.player.opens.back().start == 90);
    }
    SUBCASE("which its end shows when not all of it has arrived")
    {
        f.player.playTo(199);
        f.player.end();
        f.run();
        CHECK(f.player.opens.size() == 2);
        CHECK(f.player.opens.back().start == 199);
    }
}

TEST_CASE("a song that repeats comes within the limit the next time")
{
    Fixture f;
    f.playback->toggleRepeat();
    f.start({f.large("a")});
    f.playback->setQualityLimit(160);
    f.run();
    // The file that plays now is not taken for an encode of which bytes are missing.
    REQUIRE(f.readsBuffer() == std::vector{false, true, true});
    f.finish();
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.player.current().buffer != 0);
    CHECK(f.player.current().start == 0);
    CHECK(f.playedIds() == Ids{"a", "a"});
}

TEST_CASE("the song that fades in keeps its bytes when the limit changes")
{
    Fixture f;
    f.prefer([](PlayerPreferences &preferences) {
        preferences.crossfadeEnabled = true;
        preferences.crossfadeDuration = 4;
    });
    f.playback->setQualityLimit(160);
    f.start({song("a", 10, 900), song("b", 10, 900)});
    f.player.playTo(7);
    f.run();
    REQUIRE(f.player.beside);
    const BufferId fading = f.player.beside->opened.buffer;
    f.playback->setQualityLimit(96);
    f.run();
    CHECK_FALSE(f.player.buffers[fading].dropped);
    CHECK_FALSE(f.player.buffers[f.player.current().buffer].dropped);
    CHECK(f.playback->isCrossfading());
}

TEST_CASE("a party's song keeps to the limit, or plays as its original")
{
    Fixture f;
    f.playback->setQualityLimit(160);
    f.playback->loadPartyTrack("friday", f.large("a"), 30);
    f.run();
    CHECK(f.want(0) == "/api/stream/track?bitrate=160000&format=opus&id=a&party=friday");
    f.http.at(f.encodes.back()).answer(409, test::refusal("None.", Json::object({{"reason", "encoding_prohibited"}})));
    f.clock.settle();
    f.failItem();
    CHECK(f.playing() == "a");
    CHECK(f.player.current().start == 30);
    CHECK(f.playback->state() == MusicState::Paused);
}
