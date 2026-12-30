#include "baander/client/playback/playback_commands.h"
#include "playback/device_fixture.h"

#include <doctest/doctest.h>

#include <chrono>
#include <optional>
#include <string>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

using Strings = std::vector<std::string>;

struct CommandFixture : test::DeviceFixture
{
    explicit CommandFixture(bool local) { use(local); }

    static PlaybackCommand command(std::string type, Json payload)
    {
        return {.id = "command-" + type, .attemptId = "attempt", .type = type, .payload = std::move(payload)};
    }

    static Json song(const Strings &queue, int index, const std::string &id = {}, double position = 0)
    {
        Json ids = Json::array();
        for (const std::string &queued : queue) ids.append(queued);
        return Json::object({
            {"media", Json::object({{"kind", "song"}, {"publicId", id.empty() ? queue.at(static_cast<std::size_t>(index)) : id}})},
            {"queue", std::move(ids)}, {"currentTrackIndex", index}, {"position", position}, {"desiredState", "playing"}});
    }

    static Json movie(double position = 0)
    {
        return Json::object({
            {"media", videoMedia("video-1", "movie", "movie-1")}, {"queue", Json::array()}, {"currentTrackIndex", 0},
            {"position", position}, {"desiredState", "playing"}});
    }

    static Json book(double position, std::string state = "playing", const std::string &id = "book-1")
    {
        return Json::object({
            {"media", Json::object({{"kind", "spoken"}, {"publicId", id}})}, {"queue", Json::array({"s1", "s2"})}, {"currentTrackIndex", 1},
            {"position", position}, {"rate", 1.5}, {"desiredState", std::move(state)}});
    }

    /** What a step reports, or nothing while it has not. */
    struct Step
    {
        std::optional<PlaybackOutcome> outcome;
        std::string state() const { return outcome && *outcome ? (*outcome)->state : std::string(); }
        std::string reason() const { return outcome && !*outcome ? outcome->error() : std::string(); }
    };

    PlaybackAdapter::Done to(Step &step)
    {
        return [&step](const PlaybackOutcome &outcome) {
            CHECK_FALSE(step.outcome);
            step.outcome = outcome;
        };
    }

    Step execute(const std::string &type, Json payload = {})
    {
        Step step;
        commands.execute(command(type, std::move(payload)), to(step));
        CHECK(until([&] { return step.outcome.has_value(); }));
        return step;
    }

    Step prepare(Json payload)
    {
        Step step;
        commands.prepare(command("prepare", std::move(payload)), to(step));
        CHECK(until([&] { return step.outcome.has_value(); }));
        return step;
    }
};

} // namespace

TEST_CASE("a volume from another device reaches music and video")
{
    CommandFixture f(false);
    CHECK(f.commands.observe() == PlaybackObservation{.state = "stopped", .position = 0, .volume = 1.0});
    CHECK(f.execute("volume", Json::object({{"volume", 0.4}})).outcome->value().volume == 0.4);
    CHECK(f.musicPlayer.volume == 0.4);
    CHECK(f.videoPlayer.volume == 0.4);

    REQUIRE(f.execute("start", f.song({"s1", "s2"}, 0)).state() == "playing");
    f.music.setVolume(0.8);
    CHECK(f.commands.observe().volume == 0.8);
    REQUIRE(f.execute("start", f.movie()).state() == "playing");
    f.video.setVolume(0.3);
    CHECK(f.commands.observe().volume == 0.3);

    for (const Json &bad : {Json(-0.1), Json(1.1), Json("0.5"), Json()}) {
        CHECK(f.execute("volume", Json::object({{"volume", bad}})).reason() == "unknown");
    }
    CHECK(f.musicPlayer.volume == 0.8);
}

TEST_CASE("a telephone reports no volume to the other devices")
{
    CommandFixture f(true);
    f.music.setLocalPlayback(true, "mobile");
    CHECK(f.commands.observe() == PlaybackObservation{.state = "stopped", .position = 0, .volume = {}});
    CHECK(f.execute("start", f.movie()).outcome->value().volume == std::nullopt);
}

TEST_CASE("a queue from another device leaves the current song playing")
{
    CommandFixture f(false);
    REQUIRE(f.execute("start", f.song({"s1", "s2", "s3"}, 0)).state() == "playing");
    const std::size_t opened = f.musicPlayer.opens.size();
    CHECK(f.execute("queue", f.song({"s1", "s2", "s3", "s4"}, 0)).state() == "playing");
    CHECK(f.execute("queue", f.song({"new", "s2", "s1", "s4"}, 2)).state() == "playing");
    CHECK(f.queued() == Strings{"new", "s2", "s1", "s4"});
    CHECK(f.queue.state().tracks[0]["title"].string() == "Title new");
    CHECK(f.queue.state().currentIndex == 2);
    CHECK(f.music.currentIndex() == 2);
    CHECK(f.execute("queue", f.song({}, 0, "s1")).state() == "playing");
    CHECK(f.queued().empty());
    CHECK(f.musicPlayer.opens.size() == opened);
    CHECK(f.execute("stop").state() == "stopped");
}

TEST_CASE("a queue that names no place in it is refused")
{
    CommandFixture f(false);
    REQUIRE(f.execute("start", f.song({"s1", "s2"}, 0)).state() == "playing");
    const auto queue = [](Json ids, Json index) { return Json::object({{"queue", std::move(ids)}, {"currentTrackIndex", std::move(index)}}); };
    for (const Json &payload : {queue(Json::array({"s1"}), 2), queue(Json::array(), 1), queue(Json::array({"s1"}), -1),
                                queue(Json::array({"s1"}), 0.5), queue("s1", 0), queue(Json::array({1}), 0), queue(Json::array({""}), 0)}) {
        CAPTURE(payload.dump());
        CHECK(f.execute("queue", payload).reason() == "unknown");
    }
    CHECK(f.queued() == Strings{"s1", "s2"});
    CHECK(f.music.state() == MusicState::Playing);
}

TEST_CASE("a song goes on where it was on the other device")
{
    bool local = false;
    SUBCASE("on the listener's own device") { local = true; }
    SUBCASE("on a box") { local = false; }
    CommandFixture f(local);
    // The session's intents reach the other device until this one has taken over.
    if (local) f.authority.take(PlaybackOwner::Remote, [](const PlaybackIntent &) { return true; });
    // The same song twice, and the second one plays.
    Json payload = f.song({"s1", "s2", "s1"}, 2, {}, 42);
    CHECK(f.prepare(payload).outcome->has_value());
    CHECK(f.music.state() == MusicState::Idle);
    CHECK(f.execute("start", payload).state() == "playing");
    CHECK(f.queue.state().currentIndex == 2);
    CHECK(f.queued() == Strings{"s1", "s2", "s1"});
    CHECK(f.musicPlayer.opens.back().start == 42);
    CHECK(f.queue.state().playing);
    CHECK(f.queue.state().tracks[1]["title"].string() == "Title s2");
    if (local) {
        const PlaybackContent held = f.commands.content();
        CHECK((held.loaded && held.busy));
        CHECK(held.queue == Strings{"s1", "s2", "s1"});
        CHECK(held.index == 2);
    }
    payload.set("desiredState", "paused");
    CHECK(f.execute("start", payload).state() == "paused");
    CHECK_FALSE(f.queue.state().playing);
}

TEST_CASE("a session that has stopped starts nothing")
{
    bool local = false;
    SUBCASE("on the listener's own device") { local = true; }
    SUBCASE("on a box") { local = false; }
    CommandFixture f(local);
    Json payload = f.song({"s1"}, 0, {}, 42);
    payload.set("desiredState", "stopped");
    const auto step = f.execute("start", payload);
    CHECK(step.state() == "stopped");
    CHECK(step.outcome->value().position == 42);
    CHECK(f.music.state() == MusicState::Idle);
    CHECK(f.musicPlayer.opens.empty());
}

TEST_CASE("a song that is not in the queue of the session plays alone")
{
    bool local = false;
    SUBCASE("on the listener's own device") { local = true; }
    SUBCASE("on a box") { local = false; }
    CommandFixture f(local);
    CHECK(f.execute("start", f.song({"s1", "s2"}, 1, "s9")).state() == "playing");
    CHECK(f.queued() == Strings{"s9"});
}

TEST_CASE("a song that the library lacks is refused before anything stops")
{
    CommandFixture f(true);
    REQUIRE(f.playSongs({"s9"}));
    CHECK(f.prepare(f.song({"gone-1", "s2"}, 0)).reason() == "media_unavailable");
    CHECK(f.prepare(f.song({"s2", "gone-1"}, 0)).state() == "playing");
    CHECK(f.execute("start", f.song({"gone-1", "s2"}, 0)).reason() == "media_unavailable");
    CHECK(f.music.state() == MusicState::Playing);
    CHECK(f.queue.state().sourceTitle == "Album");
    for (const Json &media : {Json("s1"), Json::object({{"kind", "book"}, {"publicId", "b1"}}), Json::object({{"kind", "song"}})}) {
        CHECK(f.prepare(Json::object({{"media", media}})).reason() == "media_unavailable");
    }
}

TEST_CASE("what moves away from the listener's own device is paused and keeps its queue")
{
    CommandFixture f(true);
    REQUIRE(f.playSongs({"s1"}));
    CommandFixture::Step step;
    f.commands.quiesce(f.to(step));
    CHECK(step.state() == "paused");
    CHECK(f.commands.content().loaded);

    CommandFixture::Step end;
    f.commands.stop(f.to(end));
    CHECK(end.state() == "stopped");
    CHECK(f.queued() == Strings{"s1"});
    const PlaybackContent held = f.commands.content();
    CHECK_FALSE((held.loaded || held.busy));
    CHECK(held.media["publicId"].string() == "s1");
}

TEST_CASE("a film that waits for a yes is paused to the other devices, and can move away")
{
    CommandFixture f(true);
    f.information["video-1"] = Json::object({{"qualityChoices", Json::array({Json::object({{"id", "source"}, {"width", 1920}, {"height", 1080}})})}});
    REQUIRE(f.execute("start", f.movie(42)).state() == "playing");
    f.videoSession.setQualityLimit(720);
    REQUIRE_FALSE(f.videoSession.question().empty());
    CHECK(f.commands.observe() == PlaybackObservation{.state = "paused", .position = 42, .volume = 1.0});
    CHECK(f.commands.content().loaded);
    CommandFixture::Step step;
    f.commands.quiesce(f.to(step));
    CHECK(step.state() == "paused");
    CommandFixture::Step end;
    f.commands.stop(f.to(end));
    CHECK(end.state() == "stopped");
    CHECK(f.videoSession.question().empty());
}

TEST_CASE("a box forgets what it was sent when that moves away")
{
    CommandFixture f(false);
    REQUIRE(f.execute("start", f.song({"s1"}, 0)).state() == "playing");
    f.musicPlayer.playTo(30);
    int stops = 0;
    const Connection told = f.commands.stopped.connect([&] { ++stops; });
    CommandFixture::Step step;
    f.commands.quiesce(f.to(step));
    CHECK(step.outcome->value() == PlaybackObservation{.state = "stopped", .position = 30, .volume = 1.0});
    CHECK(f.queued().empty());
    CHECK(stops == 1);
    CHECK(f.execute("pause").reason() == "unknown");
    CHECK(f.execute("play").reason() == "unknown");
}

TEST_CASE("a radio stream is nothing that another device could play")
{
    CommandFixture f(true);
    REQUIRE(f.radio.play(f.station()));
    REQUIRE(f.musicIs(MusicState::Playing));
    const PlaybackContent held = f.commands.content();
    CHECK(held.busy);
    CHECK_FALSE(held.loaded);
    CHECK(held.media.isNull());
    CHECK(f.commands.observe().state == "stopped");
}

TEST_CASE("neither is a downloaded film or a disc")
{
    CommandFixture f(true);
    VideoRequest request = f.film();
    SUBCASE("a file") { request.localFile = "/films/Arrival.mp4"; }
    SUBCASE("a disc") { request.discTitle = true; }
    f.videoSession.open(request);
    REQUIRE(f.videoIs(VideoState::Playing));
    CHECK(f.commands.content().busy);
    CHECK(f.commands.content().media.isNull());
}

TEST_CASE("what another device sends to a box has its name")
{
    CommandFixture f(false);
    REQUIRE(f.execute("start", f.song({"s1", "s2"}, 0)).state() == "playing");
    CHECK(f.queue.state().tracks[0]["title"].string() == "Title s1");
    CHECK(f.execute("start", f.song({"gone-1", "s2"}, 0)).reason() == "media_unavailable");
    CHECK(f.queued() == Strings{"s1", "s2"});
    CHECK(f.execute("pause").state() == "paused");

    REQUIRE(f.execute("start", f.movie(600)).state() == "playing");
    CHECK(f.video.request().title == "Arrival");
    CHECK(f.queued().empty());

    // The film goes on when a song cannot start.
    CHECK(f.execute("start", f.song({"gone-1"}, 0)).reason() == "media_unavailable");
    CHECK(f.commands.observe().state == "playing");
    CHECK(f.execute("pause").state() == "paused");
    CHECK(f.video.state() == VideoState::Paused);
}

TEST_CASE("songs whose names the server does not tell")
{
    bool local = false;
    SUBCASE("are refused on the listener's own device") { local = true; }
    SUBCASE("play on a box") { local = false; }
    CommandFixture f(local);
    f.server.intercept = [](const test::FakePlaybackServer::Request &request) -> std::optional<test::FakePlaybackServer::Reply> {
        if (request.path != "/api/songs/") return std::nullopt;
        return test::FakePlaybackServer::refusal(503, "Later.");
    };
    const auto start = f.execute("start", f.song({"s1", "s2"}, 0));
    if (local) {
        CHECK(start.reason() == "unknown");
        CHECK(f.musicPlayer.opens.empty());
        return;
    }
    CHECK(start.state() == "playing");
    CHECK(f.queued() == Strings{"s1", "s2"});
    CHECK(f.queue.state().tracks[0]["title"].string() == "Unknown track");
    CHECK(f.execute("queue", f.song({"s1", "s3"}, 0)).state() == "playing");
    CHECK(f.queued() == Strings{"s1", "s3"});
}

TEST_CASE("a queue whose names arrive after its member has left changes nothing")
{
    CommandFixture f(false);
    REQUIRE(f.execute("start", f.song({"s1"}, 0)).state() == "playing");
    CommandFixture::Step step;
    f.commands.execute(f.command("queue", f.song({"s1", "s2"}, 0)), f.to(step));
    CHECK_FALSE(step.outcome);
    f.commands.setApiClient(nullptr);
    f.songs.setApiClient(nullptr);
    CHECK(f.until([&] { return step.outcome.has_value(); }));
    CHECK(step.reason() == "unknown");
    CHECK(f.queued() == Strings{"s1"});
}

TEST_CASE("a film from another device gets its name and leaves the music queue")
{
    CommandFixture f(true);
    REQUIRE(f.playSongs({"s1"}));
    Strings films;
    const Connection told = f.commands.videoStarted.connect([&](const std::string &title) { films.push_back(title); });
    Json payload = f.movie(600);
    CHECK(f.execute("start", payload).state() == "playing");
    CHECK(films == Strings{"Arrival"});
    CHECK(f.video.request().title == "Arrival");
    CHECK(f.videoPlayer.opens.back().start == 600);
    CHECK(f.queued() == Strings{"s1"});
    CHECK(f.music.state() == MusicState::Idle);
    const Json media = f.commands.content().media;
    CHECK(media["publicId"].string() == "video-1");
    CHECK(media["viewing"] == Json::object({{"titleKind", "movie"}, {"titleId", "movie-1"}}));
    CHECK(media["selectedSubtitleKey"].string() == "off");

    // An extra has no title of its own.
    payload.set("media", videoMedia("video-2", "extra", "extra-1"));
    CHECK(f.execute("start", payload).state() == "playing");
    CHECK(f.video.request().title == "Video");
}

TEST_CASE("a song that starts ends a film that still waits for the server")
{
    CommandFixture f(true);
    f.server.intercept = [&](const test::FakePlaybackServer::Request &request) -> std::optional<test::FakePlaybackServer::Reply> {
        if (!request.path.ends_with("/playback-information")) return std::nullopt;
        return test::FakePlaybackServer::Reply{.status = 200, .body = Json::object({{"data", Json::object()}}), .delay = 5s};
    };
    f.videoSession.open(f.film());
    CHECK(f.commands.observe().state == "unknown");
    CHECK(f.execute("start", f.song({"s1"}, 0)).state() == "playing");
    f.clock.advance(10s);
    CHECK(f.video.state() == VideoState::Idle);
    CHECK(f.music.state() == MusicState::Playing);
}

TEST_CASE("a book goes on where it was on the other device, at its rate")
{
    CommandFixture f(true);
    REQUIRE(f.playSongs({"s1", "s2"}));
    int started = 0;
    const Connection starts = f.commands.musicStarted.connect([&] { ++started; });
    REQUIRE(f.prepare(f.book(3700)).outcome->has_value());
    CHECK(f.music.state() == MusicState::Playing);
    CHECK(f.opened(f.musicPlayer) == "s1");
    const auto begun = f.execute("start", f.book(3700));
    CHECK(begun.outcome->value() == PlaybackObservation{.state = "playing", .position = 3700, .volume = 1.0, .rate = 1.5});
    CHECK(started == 1);
    CHECK(f.opened(f.musicPlayer) == "part-2");
    CHECK(f.musicPlayer.opens.back().start == 100);
    CHECK(f.asked("/api/spoken-items/book-1") == 1);
    const PlaybackContent held = f.commands.content();
    CHECK(held.media == Json::object({{"kind", "spoken"}, {"publicId", "book-1"}}));
    CHECK(held.loaded);
    CHECK(held.queue.empty());
    CHECK(held.songs->ids == Strings{"s1", "s2"});

    CHECK(f.execute("rate", Json::object({{"rate", 0.8}})).outcome->value().rate == 0.8);
    CHECK(f.musicPlayer.speed == 0.8);
    CHECK(f.execute("seek", Json::object({{"position", 40}})).outcome->value().position == 40);
    CHECK(f.execute("pause").state() == "paused");
    CHECK(f.execute("play", f.book(40)).state() == "playing");
    // The queue changes behind the book.
    CHECK(f.execute("queue", Json::object({{"queue", Json::array({"s3"})}, {"currentTrackIndex", 0}})).state() == "playing");
    CHECK(f.queued() == Strings{"s3"});
    CHECK(f.opened(f.musicPlayer) == "part-1");

    // One that moves away from here pauses, and goes once the other device has it.
    CommandFixture::Step quiesced;
    f.commands.quiesce(f.to(quiesced));
    CHECK(quiesced.state() == "paused");
    CHECK(f.spoken.item());
    CHECK(f.execute("stop").state() == "stopped");
    CHECK_FALSE(f.spoken.item());
    CHECK(f.execute("start", f.book(50, "paused")).state() == "paused");
    CHECK(f.execute("rate", Json()).outcome->value().rate == 1);
}

TEST_CASE("a book that the server still prepares counts as playing")
{
    CommandFixture f(true);
    f.data["/api/stream/delivery"] = {.status = 200, .body = Json::object({{"kind", "encoded"}, {"url", nullptr}})};
    CHECK(f.execute("start", f.book(100)).state() == "playing");
    f.clock.advance(30s);
    CHECK(f.commands.observe().state == "playing");
    CHECK(f.commands.observe().position == 100);
    CHECK(f.execute("pause").state() == "paused");
}

TEST_CASE("a book that cannot play is refused")
{
    CommandFixture f(true);
    CHECK(f.prepare(f.book(0, "playing", "gone")).reason() == "media_unavailable");
    CHECK(f.execute("start", f.book(0, "playing", "gone")).reason() == "media_unavailable");
    REQUIRE(f.execute("start", f.song({"s1"}, 0)).state() == "playing");
    CHECK(f.execute("rate", Json::object({{"rate", 2}})).reason() == "unknown");
    CHECK(f.musicPlayer.speed == 1);
    f.incompatibility = "audio_too_long_to_convert";
    CHECK(f.execute("start", f.book(0)).reason() == "audio_too_long_to_convert");
    CHECK(f.commands.observe().state == "stopped");
}

TEST_CASE("a subtitle chosen on another device is shown here")
{
    CommandFixture f(true);
    f.information["video-1"] = Json::object({{"subtitleTracks", Json::array({
        Json::object({{"key", "s4"}, {"index", 4}, {"language", "eng"}, {"codec", "subrip"}, {"isText", true}})})}});
    REQUIRE(f.execute("start", f.movie()).state() == "playing");
    Json payload = f.movie();
    const auto choose = [&](const std::string &key, Json offset) {
        Json media = videoMedia("video-1", "movie", "movie-1");
        media.set("selectedSubtitleKey", key);
        media.setPresent("subtitleOffsetMs", std::move(offset));
        payload.set("media", std::move(media));
        return f.execute("subtitle", payload);
    };
    CHECK(choose("s4", 300).state() == "playing");
    CHECK(f.videoSession.subtitleKey() == "s4");
    CHECK(f.video.request().subtitleOffsetMs == 300);
    CHECK(f.commands.content().media["selectedSubtitleKey"].string() == "s4");
    // The server leaves the offset out at zero.
    CHECK(choose("s4", {}).state() == "playing");
    CHECK(f.video.request().subtitleOffsetMs == 0);
    CHECK(choose("s9", {}).reason() == "unknown");
    CHECK(f.videoSession.subtitleKey() == "s4");
    CHECK(choose("off", {}).state() == "playing");
    CHECK(f.videoSession.subtitleKey().empty());
}

TEST_CASE("the controls of another device move what plays here")
{
    CommandFixture f(true);
    REQUIRE(f.playSongs({"s1", "s2"}));
    CHECK(f.execute("pause").state() == "paused");
    CHECK(f.execute("play").state() == "playing");
    const auto sought = f.execute("seek", Json::object({{"position", 90}}));
    CHECK(sought.outcome->value().position == 90);
    CHECK(f.musicPlayer.seeks.back() == 90);
    CHECK(f.execute("rewind").reason() == "unknown");
    CHECK(f.execute("observe").state() == "playing");

    // Stopped here since, so a play brings the media with it.
    f.music.stop();
    CHECK(f.execute("play", f.song({"s1", "s2"}, 1)).state() == "playing");
    CHECK(f.opened(f.musicPlayer) == "s2");
}

TEST_CASE("a player that cannot start says why")
{
    CommandFixture f(true);
    SUBCASE("a refusal")
    {
        f.incompatibility = "video_codec_unsupported";
        CHECK(f.execute("start", f.movie()).reason() == "video_codec_unsupported");
    }
    SUBCASE("a file that does not open")
    {
        f.videoPlayer.broken = "No such file";
        CHECK(f.execute("start", f.movie()).reason() == "unknown");
    }
    SUBCASE("no answer in time")
    {
        f.musicPlayer.opening = test::FakePlayer::Opening::NeverAnswers;
        const MonotonicTime before = f.clock.loop.now();
        CHECK(f.execute("start", f.song({"s1"}, 0)).reason() == "unknown");
        CHECK(f.clock.loop.now() - before == 15s);
    }
}

TEST_CASE("a device without a picture starts no film and goes on with its music")
{
    bool local = false;
    SUBCASE("of the listener") { local = true; }
    SUBCASE("that a household shares") {}
    CommandFixture f(local);
    f.commands.setShowsPicture(false);
    REQUIRE(f.execute("start", f.song({"s1", "s2"}, 0)).state() == "playing");
    CHECK(f.prepare(f.movie()).reason() == "destination_busy");
    for (const char *type : {"load", "start", "advance"}) CHECK(f.execute(type, f.movie()).reason() == "destination_busy");
    CHECK(f.music.state() == MusicState::Playing);
    CHECK(f.queued() == Strings{"s1", "s2"});
    CHECK(f.prepare(f.song({"s1", "s2"}, 1)).reason().empty());
    CHECK(f.execute("load", f.song({"s1", "s2"}, 1)).state() == "playing");

    f.commands.setShowsPicture(true);
    REQUIRE(f.execute("load", f.movie()).state() == "playing");
    REQUIRE(f.execute("pause").state() == "paused");
    f.commands.setShowsPicture(false);
    CHECK(f.execute("play", f.movie()).reason() == "destination_busy");
    CHECK(f.video.state() == VideoState::Paused);
}

TEST_CASE("the next start ends the one before it")
{
    CommandFixture f(true);
    f.musicPlayer.opening = test::FakePlayer::Opening::NeverAnswers;
    CommandFixture::Step first;
    f.commands.execute(f.command("start", f.song({"s1"}, 0)), f.to(first));
    f.clock.advance(1s);
    CHECK_FALSE(first.outcome);
    CHECK(f.execute("start", f.movie()).state() == "playing");
    CHECK(first.reason() == "unknown");
    CHECK(f.music.state() == MusicState::Idle);
}

TEST_CASE("playback that the session no longer names is silenced")
{
    bool local = false;
    SUBCASE("on the listener's own device") { local = true; }
    SUBCASE("on a box") { local = false; }
    CommandFixture f(local);
    REQUIRE(f.execute("start", f.song({"s1"}, 0)).state() == "playing");
    f.commands.silenceLostPlayback();
    CHECK(f.music.state() == MusicState::Idle);
    REQUIRE(f.execute("start", f.movie()).state() == "playing");
    f.commands.silenceLostPlayback();
    CHECK(f.video.state() == VideoState::Idle);
}
