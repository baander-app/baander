#include "baander/client/playback/video_session.h"

#include "playback/video_fixture.h"
#include "support/fake_storage.h"

#include <doctest/doctest.h>

#include <chrono>
#include <string>
#include <tuple>
#include <vector>

using namespace baander::client;
using test::FakeHttp;
using test::FakePlayer;
using State = VideoSession::State;
using Information = VideoSession::Information;

namespace {

using Names = std::vector<std::string>;

Json audioTrack(const char *key, int index, const char *language, bool isDefault = false)
{
    return Json::object({{"key", key}, {"index", index}, {"language", language}, {"codec", "aac"}, {"channels", 2}, {"isDefault", isDefault}});
}

Json subtitleTrack(const std::string &key, int index, const char *language, const char *title = "")
{
    return Json::object({{"key", key}, {"index", index}, {"language", language}, {"title", title}, {"sourceKind", "embedded"},
                         {"listingRevision", "listed-1"}});
}

/** A subtitle in a file next to the video. */
Json subtitleFile(const std::string &key, const char *language, const char *title)
{
    return Json::object({{"key", key}, {"language", language}, {"title", title}, {"sourceKind", "sidecar"}, {"listingRevision", "listed-1"}});
}

Json information(Json::Array audioTracks, Json::Array subtitleTracks)
{
    return Json::object({{"audioTracks", std::move(audioTracks)}, {"subtitleTracks", std::move(subtitleTracks)}});
}

Json quality(const char *id, int height)
{
    return Json::object({{"id", id}, {"label", id}, {"width", height * 16 / 9}, {"height", height}});
}

Json viewing(const char *episodeId, const char *videoId, const char *title, double position = 0)
{
    return Json::object({{"titleKind", "episode"}, {"titleId", episodeId}, {"videoId", videoId}, {"title", title}, {"positionSeconds", position}});
}

Json intros(std::vector<std::pair<double, double>> places)
{
    Json::Array segments;
    for (const auto &[start, end] : places) {
        segments.push_back(Json::object({{"type", "intro"}, {"episodePublicId", "ep-1"}, {"start", start}, {"end", end}}));
    }
    return Json::object({{"segments", std::move(segments)}});
}

Json setting(const char *key, bool value) { return Json::object({{"key", key}, {"value", value}}); }

struct Fixture : test::VideoFixture
{
    explicit Fixture(PlayerAbilities abilities = FakePlayer::allAbilities(), std::optional<milliseconds> patience = {})
        : VideoFixture(abilities, patience)
    {
        inform("video-1", information({audioTrack("a-en", 1, "eng", true), audioTrack("a-da", 2, "dan")}, {subtitleTrack("s-en", 3, "eng"), subtitleTrack("s-da", 4, "dan")}));
        inform("video-2", information({audioTrack("b-en", 1, "eng", true)}, {}));
        data["/api/user/settings"] = Json::Array{};
        choose("video-1", "ep-1", "a-en", nullptr);
        choose("video-2", "ep-2", "b-en", nullptr);
        choose("video-1", "", "a-en", nullptr);
        scope.connect(session.changed, [this](const VideoSessionChange &change) { said.push_back(change); });
        session.setApiClient(&api);
    }

    static VideoRequest episode(double position = 0)
    {
        VideoRequest request;
        request.videoId = "video-1";
        request.title = "Pilot";
        request.titleKind = "episode";
        request.titleId = "ep-1";
        request.startPosition = position;
        return request;
    }

    void inform(const std::string &video, Json of) { data["/api/videos/" + video + "/playback-information"] = std::move(of); }

    /** The tracks that the member's saved choices mean for this video. */
    void choose(const std::string &video, const std::string &episode, const char *audioKey, const char *subtitleKey)
    {
        const std::string query = "?videoId=" + video + (episode.empty() ? std::string() : "&episodeId=" + episode);
        const auto selection = [](const char *key) {
            return Json::object({{"version", 1}, {"effectiveTrackKey", key == nullptr ? Json() : Json(key)}, {"source", "series"}});
        };
        data["/api/user/audio-track-preferences" + query] = selection(audioKey);
        data["/api/user/subtitle-preferences" + query] = selection(subtitleKey);
    }

    void follow(Json successor, double credits = 100, const std::string &path = "/api/tv/episodes/ep-1/videos/video-1")
    {
        successor.set("sourceEpisodeId", "ep-1");
        successor.set("sourceVideoId", "video-1");
        successor.set("creditsStartSeconds", credits);
        data[path + "/up-next"] = std::move(successor);
    }

    void openTo(double position, VideoRequest request = episode())
    {
        session.open(std::move(request));
        run();
        player.reportDuration(120);
        player.playTo(position);
        run();
    }

    /** Lets time pass in which the video stands still. */
    void wait(milliseconds duration) { advance(duration); }

    int told(bool VideoSessionChange::*part) const { return static_cast<int>(std::ranges::count(said, true, part)); }
    std::optional<int> track(TrackKind kind) const { return item().tracks.at(kind); }

    VideoSession session{clock.loop, *video, progress};
    std::vector<VideoSessionChange> said;
    /** What was saved for the series, as `kind key`. */
    Names saves;
    int refusedSaves = 0;
    bool holdsSaves = false;

protected:
    bool answer(std::size_t index) override
    {
        FakeHttp::Exchange &exchange = http.at(index);
        if (exchange.request.method != "PUT") return VideoFixture::answer(index);
        if (holdsSaves) return false;
        const Json key = exchange.json()["trackKey"];
        saves.push_back((target(index).contains("subtitle") ? "subtitle " : "audio ") + key.string("none"));
        if (refusedSaves > 0) return --refusedSaves, exchange.answer(500, test::refusal("Not saved.")), true;
        return exchange.answer(200, Json::object({{"data", Json::object({{"version", 2}, {"effectiveTrackKey", key}, {"source", "series"}})}})), true;
    }
};

} // namespace

TEST_CASE("a title starts with the tracks that the member chose for the series")
{
    Fixture f;
    f.choose("video-1", "ep-1", "a-da", "s-da");
    f.session.open(f.episode(42));
    CHECK(f.session.state() == State::Loading);
    CHECK(f.session.informationState() == Information::Loading);
    CHECK(f.waiting() == "start");
    CHECK(f.video->playhead() == 42);
    CHECK(f.deliveries.empty());
    f.run();
    CHECK(f.session.state() == State::Ready);
    CHECK(f.session.informationState() == Information::Ready);
    CHECK(f.session.episodeId() == "ep-1");
    CHECK(f.session.audioKey() == "a-da");
    CHECK(f.session.subtitleKey() == "s-da");
    REQUIRE(f.deliveries.size() == 1);
    CHECK(f.deliveries[0]["audioStreamIndex"].integer() == 2);
    CHECK(f.deliveries[0]["selectedSubtitleKey"].string() == "s-da");
    CHECK(f.deliveries[0]["selectedSubtitleRevision"].string() == "listed-1");
    CHECK(f.video->request().subtitle.title == "DAN");
    CHECK(f.player.current().start == 42);
    CHECK(f.track(TrackKind::Subtitle) == 4);
    CHECK(f.session.notice().empty());
    CHECK(f.saves.empty());
}

TEST_CASE("a title that comes from another device keeps the subtitle that was chosen there")
{
    Fixture f;
    f.choose("video-1", "ep-1", "a-en", "s-en");
    VideoRequest request = f.episode(42);
    request.subtitleOffsetMs = 300;
    SUBCASE("a track")
    {
        request.subtitle.key = "s-da";
        f.session.open(request);
        // Other devices hear of the choice from the start.
        CHECK(f.session.subtitleKey() == "s-da");
        f.openTo(42, request);
        CHECK(f.session.subtitleKey() == "s-da");
        CHECK(f.track(TrackKind::Subtitle) == 4);
        CHECK(f.deliveries[0]["selectedSubtitleKey"].string() == "s-da");
        CHECK(f.deliveries[0]["selectedSubtitleRevision"].string() == "listed-1");
        CHECK(f.video->request().subtitleOffsetMs == 300);

        REQUIRE(f.session.retry());
        f.run();
        CHECK(f.session.subtitleKey() == "s-da");
    }
    SUBCASE("none")
    {
        request.subtitle.key = "off";
        f.openTo(42, request);
        CHECK(f.session.subtitleKey().empty());
        CHECK(f.track(TrackKind::Subtitle) == std::nullopt);
        CHECK_FALSE(f.deliveries[0].contains("selectedSubtitleKey"));
    }
    SUBCASE("one that this title does not have")
    {
        request.subtitle.key = "s-gone";
        f.openTo(42, request);
        CHECK(f.session.subtitleKey() == "s-en");
    }
    SUBCASE("nothing said about it")
    {
        f.openTo(42, request);
        CHECK(f.session.subtitleKey() == "s-en");
    }
    CHECK(f.saves.empty());
}

TEST_CASE("a title starts when what is asked for it cannot be read")
{
    Fixture f;
    f.data.clear();
    f.session.open(f.episode());
    f.run();
    CHECK(f.session.state() == State::Ready);
    CHECK(f.session.informationState() == Information::Failed);
    CHECK(f.state() == "playing");
    CHECK(f.track(TrackKind::Subtitle) == std::nullopt);

    // Once it can be read, the tracks the title would have opened with play.
    f.inform("video-1", information({audioTrack("a-en", 1, "eng", true)}, {subtitleTrack("s-en", 3, "eng")}));
    f.data["/api/user/subtitle-preferences?videoId=video-1&episodeId=ep-1"] = {};
    f.session.reloadInformation();
    CHECK(f.session.informationState() == Information::Loading);
    f.run();
    CHECK(f.session.informationState() == Information::Ready);
    CHECK(f.session.audioKey() == "a-en");
    CHECK(f.track(TrackKind::Audio) == 1);
    CHECK(f.player.opens.size() == 1);
    CHECK(f.saves.empty());
    const int asked = f.asked("/api/videos/video-1/playback-information");
    f.session.reloadInformation();
    f.run();
    CHECK(f.asked("/api/videos/video-1/playback-information") == asked);
}

TEST_CASE("nothing is asked for without a server or a video")
{
    Fixture f;
    CHECK_FALSE(f.session.retry());
    f.session.open(VideoRequest{});
    CHECK(f.session.state() == State::Failed);
    CHECK(f.session.errorMessage() == "No video was requested.");
    f.session.setApiClient(nullptr);
    f.session.open(f.episode());
    CHECK(f.session.state() == State::Failed);
    CHECK(f.session.errorMessage() == "No authenticated API client is available.");
    f.run();
    CHECK(f.http.count() == 0);
}

TEST_CASE("a title that still loads is asked for again through the member's next client")
{
    Fixture f;
    f.session.open(f.episode(42));
    f.video->setApiClient(nullptr);
    f.session.setApiClient(nullptr);
    f.run();
    CHECK(f.session.state() == State::Loading);
    ApiClient &next = f.signInAgain();
    f.video->setApiClient(&next);
    f.session.setApiClient(&next);
    f.run();
    CHECK(f.session.state() == State::Ready);
    CHECK(f.state() == "playing");
    CHECK(f.player.current().start == 42);
    CHECK(f.session.audioKey() == "a-en");

    // A title that plays keeps its place for the choices to save.
    ApiClient &last = f.signInAgain();
    f.video->setApiClient(&last);
    f.session.setApiClient(&last);
    REQUIRE(f.session.selectAudio("a-da"));
    f.run();
    CHECK(f.saves == Names{"audio a-da"});
    CHECK(f.target(f.http.count() - 1) == "/api/user/audio-track-preferences/series?videoId=video-1&episodeId=ep-1");
}

TEST_CASE("answers for a title before are of no use")
{
    Fixture f;
    f.inform("video-1", information({audioTrack("late", 9, "eng", true)}, {}));
    f.session.open(f.episode());
    f.clock.settle();
    const std::size_t asked = f.http.count();
    VideoRequest next = f.episode();
    next.videoId = "video-2";
    next.titleId = "ep-2";
    f.session.open(next);
    CHECK(f.http.count() == asked + 6);
    f.run();
    CHECK(f.session.audioKey() == "b-en");
    CHECK(f.player.opens.size() == 1);
    CHECK(f.deliveries.size() == 1);
}

TEST_CASE("the choice in the player is saved for the series, and one the server refuses is told")
{
    Fixture f;
    f.openTo(20);
    CHECK_FALSE(f.session.selectAudio("nothing"));
    REQUIRE(f.session.selectAudio("a-da"));
    CHECK(f.session.audioKey() == "a-da");
    CHECK(f.track(TrackKind::Audio) == 2);
    CHECK_FALSE(f.session.selectSubtitle("nothing"));
    REQUIRE(f.session.selectSubtitle("s-en"));
    CHECK(f.track(TrackKind::Subtitle) == 3);
    REQUIRE(f.session.selectSubtitle(""));
    CHECK(f.track(TrackKind::Subtitle) == std::nullopt);
    REQUIRE(f.session.selectSubtitle("s-da", false));
    f.run();
    CHECK(f.saves == Names{"audio a-da", "subtitle s-en", "subtitle none"});
    CHECK(f.session.notice().empty());

    f.refusedSaves = 1;
    REQUIRE(f.session.selectSubtitle("s-en"));
    f.run();
    CHECK(f.session.notice() == "Not saved.");
    CHECK(f.session.subtitleKey() == "s-en");
    CHECK(f.session.state() == State::Ready);
    f.session.dismissNotice();
    CHECK(f.session.notice().empty());

    // The choices of a film are nobody's for a series.
    f.saves.clear();
    f.openTo(20, f.film());
    REQUIRE(f.session.selectAudio("a-da"));
    f.run();
    CHECK(f.saves.empty());
}

TEST_CASE("a film without a sound output says so until the sound is back")
{
    Fixture f;
    f.openTo(20, f.film());
    const std::string silent = "No sound output could be opened. Check the audio output. The sound comes back by itself.";
    f.player.handlers().silentChanged(f.player.currentId(), true);
    CHECK(f.session.notice() == silent);
    CHECK(f.state() == "playing");
    f.refusedSaves = 1;
    f.openTo(20);
    CHECK(f.session.notice().empty());
    f.player.handlers().silentChanged(f.player.currentId(), true);
    REQUIRE(f.session.selectSubtitle("s-en"));
    f.run();
    CHECK(f.session.notice() == silent);
    f.player.handlers().silentChanged(f.player.currentId(), false);
    CHECK(f.session.notice() == "Not saved.");
    f.session.dismissNotice();
    f.player.handlers().silentChanged(f.player.currentId(), true);
    f.session.close();
    CHECK(f.session.notice().empty());
}

TEST_CASE("a subtitle that takes long is announced and appears when it is ready")
{
    Fixture f;
    const std::string key = f.subtitleKey('a');
    f.inform("video-1", information({audioTrack("a-en", 1, "eng", true)}, {subtitleFile(key, "da", "Dansk"), subtitleTrack("s-en", 3, "eng")}));
    f.subtitles[key] = {"vtt", "WEBVTT"};
    f.preparesSubtitles = true;
    f.openTo(20);
    REQUIRE(f.session.selectSubtitle(key));
    const auto wait = [&f](int seconds) {
        for (int second = 0; second < seconds; ++second) {
            f.run();
            f.clock.advance(milliseconds(1000));
        }
        f.run();
    };
    wait(1);
    CHECK(f.session.notice().empty());
    wait(2);
    CHECK(f.session.notice() == "The subtitles are being prepared. They appear when they are ready.");
    wait(120);
    CHECK(f.session.subtitleKey() == key);
    CHECK(f.state() == "playing");

    SUBCASE("and the message goes when it is there")
    {
        f.preparesSubtitles = false;
        wait(5);
        CHECK(f.item().subtitleFile);
        CHECK(f.session.notice().empty());
    }
    SUBCASE("and the message goes when the viewer turns subtitles off")
    {
        REQUIRE(f.session.selectSubtitle({}));
        CHECK(f.session.notice().empty());
        const std::size_t asked = f.http.count();
        wait(10);
        CHECK(f.http.count() == asked);
    }
}

TEST_CASE("a subtitle that cannot be shown leaves the film playing and says so")
{
    Fixture f;
    const std::string key = f.subtitleKey('a');
    f.inform("video-1", information({audioTrack("a-en", 1, "eng", true)}, {subtitleFile(key, "da", "Dansk"), subtitleTrack("s-en", 3, "eng")}));
    f.openTo(20);
    REQUIRE(f.session.selectSubtitle(key));
    f.run();
    CHECK(f.session.notice() == "The selected subtitle is unavailable. Select another track.");
    CHECK(f.session.subtitleKey().empty());
    CHECK(f.state() == "playing");

    // A subtitle that plays again takes the message away.
    f.subtitles[key] = {"vtt", "WEBVTT"};
    REQUIRE(f.session.selectSubtitle(key));
    CHECK(f.session.notice().empty());
    f.run();
    REQUIRE(f.item().subtitleFile);
    CHECK(f.item().subtitleFile->title == "Dansk");
    CHECK(f.item().subtitleFile->language == "da");
    CHECK(f.session.subtitleKey() == key);

    // The choice that failed is none for a retry.
    f.subtitles.clear();
    REQUIRE(f.session.selectSubtitle(key));
    f.run();
    REQUIRE(f.session.retry());
    f.run();
    CHECK(f.session.subtitleKey().empty());
    CHECK(f.session.notice().empty());
}

TEST_CASE("without external subtitles a subtitle chosen during the film comes in the picture")
{
    PlayerAbilities abilities = FakePlayer::allAbilities();
    abilities.subtitles = false;
    Fixture f(abilities);
    f.kind = "encoded";
    f.openTo(20);
    f.delivery.set("subtitleDelivery", "burn-in");
    REQUIRE(f.session.selectSubtitle("s-da"));
    f.run();
    REQUIRE(f.deliveries.size() == 2);
    CHECK(f.deliveries[1]["selectedSubtitleKey"].string() == "s-da");
    CHECK_FALSE(f.deliveries[1]["subtitleRendererSupported"].boolean(true));
    CHECK(f.signs.back()["position"].number() == 20);
    CHECK(f.state() == "playing");
    CHECK(f.session.subtitleKey() == "s-da");
}

TEST_CASE("the player learns what the listing says of a track that is chosen")
{
    PlayerAbilities abilities = FakePlayer::allAbilities();
    abilities.styledSubtitles = false;
    Fixture f(abilities);
    Json styled = subtitleTrack("s4", 4, "dan");
    styled.set("codec", "ass");
    f.inform("video-1", information({audioTrack("a-en", 1, "eng", true), audioTrack("a-da", 2, "dan")}, {subtitleTrack("s-en", 3, "eng"), styled}));
    f.openTo(20);
    REQUIRE(f.session.selectAudio("a-da"));
    CHECK(f.player.choices.back() == TrackChoice{.kind = TrackKind::Audio, .stream = 2, .place = 1, .count = 2, .codec = "aac", .language = "dan", .channels = 2});

    f.kind = "encoded";
    f.delivery.set("subtitleDelivery", "burn-in");
    REQUIRE(f.session.selectSubtitle("s4"));
    f.run();
    REQUIRE(f.deliveries.size() == 2);
    CHECK_FALSE(f.deliveries[1]["subtitleRendererSupported"].boolean(true));
    CHECK(f.session.subtitleKey() == "s4");
}

TEST_CASE("the delivery is named by what the server does with the file")
{
    Fixture f;
    Json known = information({audioTrack("a-en", 1, "eng", true)}, {});
    known.set("qualityChoices", Json::Array{quality("720p", 720)});
    f.inform("video-1", known);
    CHECK(f.session.deliveryLabel().empty());
    f.openTo(18);
    CHECK(f.session.deliveryLabel() == "Direct play");

    f.kind = "cached";
    REQUIRE(f.session.selectQuality("720p"));
    f.run();
    CHECK(f.session.deliveryLabel() == "Cached transcode");
    REQUIRE(f.session.selectQuality("auto"));
    f.run();
    CHECK(f.session.deliveryLabel() == "Cached stream");
}

TEST_CASE("the qualities are listed from the best to the least")
{
    Fixture f;
    Json known = information({audioTrack("a-en", 1, "eng", true)}, {});
    known.set("qualityChoices", Json::Array{quality("720p", 720), quality("1080p", 1080), quality("source", 1080)});
    f.inform("video-1", known);
    f.openTo(18);
    const auto options = [&f] {
        Names ids;
        for (const QualityChoice &choice : f.session.qualityOptions()) ids.push_back(choice.id);
        return ids;
    };
    CHECK(options() == Names{"auto", "1080p", "720p"});
    CHECK(f.session.quality() == "auto");
    CHECK_FALSE(f.session.selectQuality("480p"));
    // The server cannot send this file as it is.
    CHECK_FALSE(f.session.selectQuality("source"));

    f.delivery.set("sourceQualityAvailable", true);
    REQUIRE(f.session.selectQuality("720p"));
    CHECK(f.session.quality() == "720p");
    f.run();
    CHECK(f.deliveries.back()["qualityTier"].string() == "720p");
    CHECK(options() == Names{"auto", "source", "1080p", "720p"});
    f.missingQuality = "1080p";
    REQUIRE(f.session.selectQuality("1080p"));
    f.run();
    CHECK(f.session.quality() == "auto");
    CHECK(f.session.qualityMessage() == "The chosen quality is not available for this video, so it plays in Auto quality.");
    CHECK(f.player.current().start == 18);

    REQUIRE(f.session.selectQuality("auto"));
    CHECK(f.session.qualityMessage().empty());
    f.run();
    CHECK_FALSE(f.deliveries.back().contains("qualityTier"));
    REQUIRE(f.session.selectQuality("source"));
    f.run();
    REQUIRE(f.session.retry());
    f.run();
    CHECK(f.deliveries.back()["qualityTier"].string() == "source");

    VideoRequest disc = f.episode();
    disc.discTitle = true;
    f.openTo(5, disc);
    CHECK_FALSE(f.session.selectQuality("720p"));
}

TEST_CASE("a retry goes on where the title failed, with the tracks and the offsets chosen since")
{
    Fixture f;
    f.openTo(20, f.film(10));
    CHECK(f.session.resumedAt() == 10);
    REQUIRE(f.session.selectAudio("a-da"));
    REQUIRE(f.session.selectSubtitle("s-en"));
    f.session.setSubtitleOffset(300);
    f.session.setAudioOffset(-200);
    f.player.playTo(90);
    f.refusedDelivery = {500, Json::object()};
    f.player.end(PlayerEnd::Failed);
    f.run();
    REQUIRE(f.state() == "error");
    CHECK(f.session.state() == State::Ready);

    f.refusedDelivery.reset();
    REQUIRE(f.session.retry());
    CHECK(f.video->request().subtitleOffsetMs == 300);
    f.run();
    CHECK(f.state() == "playing");
    CHECK(f.player.current().start == 90);
    CHECK(f.session.audioKey() == "a-da");
    CHECK(f.deliveries.back()["audioStreamIndex"].integer() == 2);
    CHECK(f.session.subtitleKey() == "s-en");
    CHECK(f.video->request().audioOffsetMs == -200);
    CHECK(f.session.resumedAt() == 10);

    // The end is no place to go on from.
    f.player.playTo(118);
    f.player.end();
    REQUIRE(f.state() == "ended");
    REQUIRE(f.session.retry());
    f.run();
    CHECK(f.player.current().start == 118);
}

TEST_CASE("a title that was picked up says where, until the viewer starts over")
{
    Fixture f;
    f.openTo(42, f.episode(42));
    CHECK(f.session.resumedAt() == 42);
    f.session.dismissResume();
    CHECK(f.session.resumedAt() == 0);
    f.openTo(42, f.episode(42));
    f.session.startOver();
    CHECK(f.player.seeks.back() == 0);
    CHECK(f.session.resumedAt() == 0);
    f.openTo(0);
    CHECK(f.session.resumedAt() == 0);

    // A party decides where its video is.
    VideoRequest party = f.episode(42);
    party.party = "party 1";
    f.session.open(party);
    CHECK(f.session.resumedAt() == 0);
    f.run();
    CHECK(f.asked("/api/videos/video-1/playback-information?party=party%201") == 1);
}

TEST_CASE("what the viewer does while a title still loads holds for its start")
{
    Fixture f;
    f.openTo(1900, f.film());
    f.player.seeks.clear();
    f.session.open(f.episode(42));
    REQUIRE(f.session.state() == State::Loading);
    CHECK(f.video->position() == 42);
    CHECK(f.video->duration() == 0);
    const std::size_t reports = f.reported.size();
    double start = 0;
    bool paused = false;
    SUBCASE("starting over")
    {
        f.session.startOver();
        CHECK(f.session.resumedAt() == 0);
    }
    SUBCASE("a skip")
    {
        f.video->seekRelative(30);
        f.video->seekRelative(30);
        start = 102;
    }
    SUBCASE("a pause")
    {
        f.video->pause();
        CHECK(f.video->isPaused());
        start = 42;
        paused = true;
    }
    SUBCASE("a pause that is taken back")
    {
        f.video->togglePause();
        f.video->togglePause();
        CHECK_FALSE(f.video->isPaused());
        start = 42;
    }
    CHECK(f.waiting() == "start");
    CHECK(f.video->playhead() == start);
    CHECK(f.reported.size() == reports);
    f.run();
    CHECK(f.player.current().start == start);
    CHECK(f.player.seeks.empty());
    CHECK(f.state() == (paused ? "paused" : "playing"));
    CHECK(f.video->position() == start);
}

TEST_CASE("a skip while a title still loads holds for a retry too")
{
    Fixture f;
    f.session.open(f.episode(42));
    f.video->seek(90);
    f.refusedDelivery = {500, Json::object()};
    f.run();
    REQUIRE(f.state() == "error");
    f.refusedDelivery.reset();
    REQUIRE(f.session.retry());
    f.run();
    CHECK(f.player.current().start == 90);
}

TEST_CASE("a pause while a title still loads is offered to the party that has playback")
{
    Fixture f;
    std::vector<PlaybackIntent> asked;
    f.authority.take(PlaybackOwner::Party, [&asked](const PlaybackIntent &intent) {
        asked.push_back(intent);
        return true;
    });
    VideoRequest party = f.film();
    party.party = "party-1";
    party.startPaused = true;
    f.session.open(party);
    REQUIRE(f.session.state() == State::Loading);
    CHECK(f.video->isPaused());
    f.video->togglePause();
    f.video->seek(30);
    REQUIRE(asked.size() == 2);
    CHECK(asked[0].action == PlaybackIntent::Action::TogglePause);
    CHECK(asked[0].media["publicId"].string() == "video-1");
    CHECK(asked[1].value == 30);
    f.run();
    CHECK(f.state() == "paused");
    CHECK(f.player.current().start == 0);
}

TEST_CASE("a disc title plays its menu's tracks and follows a jump within it")
{
    Fixture f;
    VideoRequest disc = f.film();
    disc.discTitle = true;
    disc.discTracks = DiscTracks{.audioStream = 1, .audioLanguage = "da", .subtitleStream = 1, .subtitleLanguage = "da"};
    f.openTo(5, disc);
    CHECK(f.session.audioKey() == "a-da");
    CHECK(f.session.subtitleKey() == "s-da");

    VideoRequest jump = disc;
    jump.startPosition = 61.5;
    jump.discTracks = DiscTracks{.audioStream = 0, .audioLanguage = "en", .subtitleStream = {}, .subtitleLanguage = {}};
    VideoRequest other = jump;
    other.videoId = "video-2";
    CHECK_FALSE(f.session.jumpWithinDiscTitle(other));
    CHECK_FALSE(f.session.jumpWithinDiscTitle(f.film()));
    // The disc's choice replaces the viewer's.
    REQUIRE(f.session.selectAudio("a-da"));
    REQUIRE(f.session.jumpWithinDiscTitle(jump));
    CHECK(f.player.seeks.back() == 61.5);
    CHECK(f.session.audioKey() == "a-en");
    CHECK(f.session.subtitleKey().empty());
    f.run();
    CHECK(f.deliveries.size() == 1);
    f.video->playPresentation("/menu/intro.mp4", false, 1);
    CHECK_FALSE(f.session.jumpWithinDiscTitle(jump));
}

TEST_CASE("chapters and the sheet of frames come with the information")
{
    Fixture f;
    Json known = information({}, {});
    known.set("chapters", Json::Array{Json::object({{"start", 0}, {"end", 60}, {"title", "Opening"}})});
    CHECK(f.session.previewPath().empty());
    f.data["/api/videos/video-1/playback-information?party=party-1"] = known;
    VideoRequest party = f.film();
    party.party = "party-1";
    f.openTo(1, party);
    CHECK(f.session.information().chapters.size() == 1);
    CHECK(f.session.previewPath().empty());
    known.set("preview", Json::object({{"state", "ready"}, {"interval", 10}, {"width", 160}, {"height", 90}, {"columns", 10}, {"count", 12}}));
    f.data["/api/videos/video-1/playback-information?party=party-1"] = known;
    f.openTo(1, party);
    CHECK(f.session.previewPath() == "/api/videos/video-1/timeline-preview?party=party-1");
}

TEST_CASE("a downloaded file tells its own tracks, and the server nothing")
{
    Fixture f;
    VideoRequest file = f.file();
    file.titleKind = "episode";
    file.titleId = "ep-1";
    f.run();
    const std::size_t asked = f.http.count();
    f.session.open(file);
    CHECK(f.session.state() == State::Ready);
    CHECK(f.session.informationState() == Information::Loading);
    CHECK(f.session.episodeId().empty());
    f.run();
    CHECK(f.state() == "playing");
    ItemContents contents;
    contents.audioTracks = {{.key = "1", .index = 1, .language = "eng", .title = {}, .codec = "eac3", .channels = 6},
                            {.key = "2", .index = 2, .language = "dan", .title = {}, .codec = "aac", .channels = 2}};
    contents.subtitleTracks = {{.key = "3", .sourceKind = "embedded", .listingRevision = {}, .fontKeys = {}, .index = 3, .language = "dan",
                                .title = {}, .codec = "subrip"}};
    contents.chapters = {{.start = 0, .end = 90, .title = "Opening"}};
    contents.playingAudio = 2;
    f.player.handlers().contentsChanged(f.player.currentId(), contents);
    CHECK(f.session.informationState() == Information::Ready);
    CHECK(f.session.information().audioTracks == contents.audioTracks);
    CHECK(f.session.information().chapters == contents.chapters);
    CHECK(f.session.audioKey() == "2");
    CHECK(f.session.subtitleKey().empty());

    REQUIRE(f.session.selectAudio("1"));
    REQUIRE(f.session.selectSubtitle("3"));
    f.player.handlers().contentsChanged(f.player.currentId(), contents);
    CHECK(f.session.audioKey() == "1");
    f.player.playTo(40);
    f.player.end(PlayerEnd::Failed);
    REQUIRE(f.state() == "error");
    REQUIRE(f.session.retry());
    f.run();
    CHECK(f.player.current().start == 40);
    CHECK(f.track(TrackKind::Audio) == 1);
    CHECK(f.track(TrackKind::Subtitle) == 3);
    CHECK(f.session.audioKey() == "1");
    CHECK(f.session.subtitleKey() == "3");
    CHECK(f.http.count() == asked);
}

TEST_CASE("the intro can be skipped while it plays")
{
    Fixture f;
    f.data["/api/tv/episodes/ep-1/videos/video-1/intro-segments"] = intros({{10, 30}, {110, 130}});
    f.openTo(5);
    f.session.skipIntro();
    CHECK(f.player.seeks.empty());
    CHECK_FALSE(f.session.canSkipIntro());
    f.player.playTo(10);
    CHECK(f.session.canSkipIntro());
    f.session.skipIntro();
    CHECK(f.player.seeks == std::vector<double>{30});
    CHECK_FALSE(f.session.canSkipIntro());
    f.player.playTo(12);
    CHECK(f.session.canSkipIntro());
    // It goes on beyond the end of the video.
    f.player.playTo(115);
    CHECK_FALSE(f.session.canSkipIntro());

    // Whoever has playback moves the video in their own time.
    f.player.playTo(12);
    f.authority.take(PlaybackOwner::Party, [](const PlaybackIntent &) { return true; });
    f.session.skipIntro();
    CHECK(f.player.seeks.size() == 1);
    CHECK_FALSE(f.session.canSkipIntro());
}

TEST_CASE("intros are skipped by themselves when the member wants that")
{
    Fixture f;
    f.data["/api/tv/episodes/ep-1/videos/video-1/intro-segments"] = intros({{10, 30}});
    f.data["/api/user/settings"] = Json::Array{setting("video.auto_skip_intro", true)};
    f.openTo(5);
    CHECK(f.session.skipsIntros());
    CHECK(f.told(&VideoSessionChange::settings) == 1);
    f.player.playTo(11);
    CHECK(f.player.seeks == std::vector<double>{30});
    CHECK_FALSE(f.session.canSkipIntro());
    CHECK(f.told(&VideoSessionChange::intro) == 1);

    // What is set here holds for the next title too.
    f.session.setSkipsIntros(false);
    f.openTo(11);
    CHECK_FALSE(f.session.skipsIntros());
    CHECK(f.session.canSkipIntro());
    f.session.setSkipsIntros(true);
    CHECK(f.player.seeks.size() == 2);
}

TEST_CASE("the next episode follows ten seconds after the credits began")
{
    Fixture f;
    f.follow(Json::object({{"successor", viewing("ep-2", "video-2", "Second", 15)}}));
    VideoRequest request = f.episode();
    request.discTitle = false;
    request.requestId = "request-1";
    f.openTo(99, request);
    REQUIRE(f.session.selectAudio("a-da"));
    f.session.setSubtitleOffset(300);
    CHECK_FALSE(f.session.nextEpisode());
    f.player.playTo(100);
    REQUIRE(f.session.nextEpisode());
    CHECK(f.session.nextEpisode()->title == "Second");
    CHECK(f.session.countdown() == seconds(10));
    f.said.clear();
    f.wait(milliseconds(2'500));
    CHECK(f.session.countdown() == milliseconds(7'500));
    CHECK(f.told(&VideoSessionChange::countdown) == 2);

    // It waits while the viewer pauses.
    f.video->pause();
    f.wait(seconds(30));
    CHECK(f.session.countdown() == milliseconds(7'500));
    f.video->resume();
    f.wait(milliseconds(7'400));
    CHECK(f.session.request().videoId == "video-1");
    f.said.clear();
    f.wait(milliseconds(200));
    CHECK(f.session.request().videoId == "video-2");
    CHECK(f.session.request().title == "Second");
    CHECK(f.session.episodeId() == "ep-2");
    CHECK_FALSE(f.session.nextEpisode());
    CHECK(std::ranges::count(f.said, std::optional(NextEpisode{"ep-2", "video-2", "Second", 15}), &VideoSessionChange::nextEpisode) == 1);
    CHECK(f.state() == "playing");
    CHECK(f.player.current().start == 15);
    // The offsets were for the title before, and there is nothing to start over from.
    CHECK(f.video->request().subtitleOffsetMs == 0);
    CHECK(f.session.resumedAt() == 0);
    CHECK(f.deliveries.back()["requestId"].string() != "request-1");
    CHECK(f.deliveries.back()["audioStreamIndex"].integer() == 1);

    f.player.playTo(17);
    f.player.end(PlayerEnd::Failed);
    REQUIRE(f.session.retry());
    f.run();
    CHECK(f.deliveries.back()["id"].string() == "video-2");
    CHECK(f.player.current().start == 17);
}

TEST_CASE("the next episode waits for the choices that are being saved")
{
    Fixture f;
    f.follow(Json::object({{"successor", viewing("ep-2", "video-2", "Second")}}));
    f.session.setCountdownDuration(milliseconds(0));
    f.openTo(50);
    f.holdsSaves = true;
    REQUIRE(f.session.selectAudio("a-da"));
    f.player.playTo(101);
    f.wait(seconds(1));
    CHECK(f.session.request().videoId == "video-1");
    f.player.playTo(102);
    CHECK_FALSE(f.session.nextEpisode());
    f.holdsSaves = false;
    f.run();
    CHECK(f.saves == Names{"audio a-da"});
    CHECK(f.session.request().videoId == "video-2");

    // Another title that the viewer opens meanwhile stays.
    f.openTo(50);
    f.holdsSaves = true;
    REQUIRE(f.session.selectAudio("a-da"));
    f.player.playTo(101);
    f.wait(seconds(1));
    f.session.open(f.film());
    f.holdsSaves = false;
    f.run();
    CHECK(f.session.request().titleId == "movie-1");

    // And after the viewer closed the player nothing follows.
    f.openTo(50);
    f.holdsSaves = true;
    REQUIRE(f.session.selectAudio("a-da"));
    f.player.playTo(101);
    f.wait(seconds(1));
    f.session.close();
    f.holdsSaves = false;
    f.run();
    CHECK(f.session.request().videoId == "video-1");
    CHECK(f.state() == "idle");
}

TEST_CASE("no countdown begins without known credits, a successor and the member's wish")
{
    Fixture f;
    SUBCASE("no credits")
    {
        f.follow(Json::object({{"successor", viewing("ep-2", "video-2", "Second")}, {"fileEndSuccessor", viewing("ep-2", "video-2", "Second")}}));
        f.data["/api/tv/episodes/ep-1/videos/video-1/up-next"].set("creditsStartSeconds", {});
    }
    SUBCASE("no successor") { f.follow(Json::object()); }
    SUBCASE("of another video")
    {
        f.follow(Json::object({{"successor", viewing("ep-2", "video-2", "Second")}}));
        f.data["/api/tv/episodes/ep-1/videos/video-1/up-next"].set("sourceVideoId", "video-9");
    }
    SUBCASE("in the same video at an unknown place") { f.follow(Json::object({{"successor", viewing("ep-2", "video-1", "Second")}})); }
    SUBCASE("the member does not want it")
    {
        f.follow(Json::object({{"successor", viewing("ep-2", "video-2", "Second")}}));
        f.data["/api/user/settings"] = Json::Array{setting("video.autoplay_next_episode", false)};
    }
    SUBCASE("the credits are said to begin after the end") { f.follow(Json::object({{"successor", viewing("ep-2", "video-2", "Second")}}), 130); }
    f.openTo(110);
    CHECK_FALSE(f.session.nextEpisode());
    f.wait(seconds(15));
    CHECK(f.session.request().videoId == "video-1");
}

TEST_CASE("the countdown ends when the viewer goes back or cancels it")
{
    Fixture f;
    f.follow(Json::object({{"successor", viewing("ep-2", "video-2", "Second")}}));
    f.openTo(101);
    f.wait(seconds(3));
    f.video->seek(20);
    f.run();
    CHECK_FALSE(f.session.nextEpisode());
    CHECK(f.session.countdown() == seconds(0));
    f.wait(seconds(15));
    CHECK(f.session.request().videoId == "video-1");
    f.player.playTo(102);
    CHECK(f.session.countdown() == seconds(10));

    f.session.cancelCountdown();
    CHECK_FALSE(f.session.nextEpisode());
    f.player.playTo(105);
    CHECK_FALSE(f.session.nextEpisode());

    f.openTo(101);
    CHECK(f.session.nextEpisode());
    f.session.setPlaysNextEpisode(false);
    CHECK_FALSE(f.session.nextEpisode());
    f.session.setPlaysNextEpisode(true);
    CHECK(f.session.nextEpisode());
}

TEST_CASE("another episode can follow the end of the whole file than follows the credits")
{
    Fixture f;
    f.follow(Json::object({{"successor", viewing("ep-2", "video-1", "Second")}, {"successorStartSeconds", 60},
                           {"fileEndSuccessor", viewing("ep-3", "video-2", "Third")}}));
    f.openTo(105);
    REQUIRE(f.session.nextEpisode());
    CHECK(f.session.nextEpisode()->start == 60);
    f.wait(seconds(4));
    f.player.playTo(120);
    f.player.end();
    REQUIRE(f.state() == "ended");
    CHECK(f.session.nextEpisode()->title == "Third");
    CHECK(f.session.countdown() == seconds(10));
    f.wait(seconds(11));
    CHECK(f.session.request().videoId == "video-2");

    // Two episodes in one video.
    f.openTo(105);
    f.wait(seconds(11));
    CHECK(f.session.request().titleId == "ep-2");
    CHECK(f.player.current().start == 60);
}

TEST_CASE("those who watch together get the reports and the credits of the starter")
{
    Fixture f;
    test::FakeStorage storage;
    test::FakeLog log;
    MemberStore members(storage, log);
    for (const char *id : {"alice", "ben"}) {
        REQUIRE(members.add({.id = id, .subject = std::string("subject-") + id, .displayName = id, .avatar = {}, .key = {}}));
    }
    WatchTogether group(members);
    REQUIRE(group.start({"alice", "ben"}));
    Names sent;
    WatchTogetherReporter reporter(group, [&sent](const std::string &member, const std::string &path, const Json &body) {
        sent.push_back(member + " " + path + " " + Json(body["positionSeconds"]).dump());
    });
    f.session.setWatchTogether(&reporter);
    f.follow(Json::object({{"successor", viewing("ep-2", "video-2", "Second")}}));
    f.openTo(50);
    f.video->pause();
    CHECK(sent == Names{"ben /api/activity/videos/video-1/progress 50"});
    f.video->resume();
    f.player.playTo(101);
    f.player.playTo(102);
    CHECK(sent.back() == "ben /api/activity/videos/video-1/credits 101");
    CHECK(sent.size() == 2);

    f.session.setWatchTogether(nullptr);
    f.video->pause();
    CHECK(sent.size() == 2);
}

namespace {

constexpr const char *kAsks = "The server cannot send this video within your quality limit for metered connections. Play it anyway?";

/** Films with the qualities that the server makes of them, and the limit of a telephone. */
struct LimitedFixture : Fixture
{
    explicit LimitedFixture(std::optional<milliseconds> patience = {}) : Fixture(FakePlayer::allAbilities(), patience)
    {
        offer("video-1", {quality("source", 1080), quality("360p", 360), quality("480p", 480), quality("720p", 720), quality("1080p", 1080)});
        offer("video-2", {quality("source", 1080), quality("720p", 720), quality("1080p", 1080)});
    }

    void offer(const std::string &video, Json::Array choices)
    {
        Json known = information({audioTrack("a-en", 1, "eng", true), audioTrack("a-da", 2, "dan")}, {});
        known.set("qualityChoices", std::move(choices));
        inform(video, std::move(known));
    }

    /** The quality of each delivery, `auto` where the server is to choose. */
    Names asked() const
    {
        Names tiers;
        for (const Json &one : deliveries) tiers.push_back(one["qualityTier"].string("auto"));
        return tiers;
    }
    std::string question() const { return session.question(); }
};

} // namespace

TEST_CASE("a film that plays goes on within a limit that comes, and the next title without one plays as it is")
{
    LimitedFixture f;
    f.follow(Json::object({{"successor", viewing("ep-2", "video-2", "Second")}}));
    f.openTo(42);
    REQUIRE(f.asked() == Names{"auto"});
    f.session.setQualityLimit(720);
    f.run();
    CHECK(f.asked() == Names{"auto", "720p"});
    CHECK(f.state() == "playing");
    CHECK(f.player.current().start == 42);
    CHECK(f.session.quality() == "720p");
    CHECK(f.question().empty());

    // The film stays as it is when the limit no longer holds.
    f.session.setQualityLimit({});
    f.run();
    CHECK(f.deliveries.size() == 2);
    f.player.reportDuration(120);
    f.player.playTo(101);
    f.run();
    f.wait(std::chrono::seconds(11));
    REQUIRE(f.video->request().videoId == "video-2");
    CHECK(f.asked() == Names{"auto", "720p", "auto"});
    CHECK(f.session.quality() == "auto");
}

TEST_CASE("a title starts in its best quality within the limit")
{
    LimitedFixture f;
    f.session.setQualityLimit(720);
    std::string expected = "720p";
    SUBCASE("which is the limit") {}
    SUBCASE("which is less than the limit")
    {
        f.offer("video-1", {quality("source", 1080), quality("360p", 360), quality("480p", 480), quality("1080p", 1080)});
        expected = "480p";
    }
    SUBCASE("of a film that is wider than its lines tell")
    {
        f.offer("video-1", {Json::object({{"id", "source"}, {"width", 1920}, {"height", 800}}), quality("720p", 720)});
    }
    SUBCASE("of a film that stands upright")
    {
        const auto upright = [](const char *id, int lines) { return Json::object({{"id", id}, {"width", lines}, {"height", lines * 16 / 9}}); };
        f.offer("video-1", {upright("source", 1080), upright("480p", 480), upright("720p", 720)});
    }
    SUBCASE("which another one takes the place of when the limit is less")
    {
        f.openTo(30);
        REQUIRE(f.asked() == Names{"720p"});
        f.session.setQualityLimit(480);
        expected = "480p";
    }
    f.openTo(30);
    CHECK(f.asked().back() == expected);
    CHECK(f.session.quality() == expected);
    CHECK(f.state() == "playing");
}

TEST_CASE("a film within the limit is not asked for in another quality")
{
    LimitedFixture f;
    f.offer("video-1", {quality("source", 480), quality("360p", 360), quality("480p", 480)});
    SUBCASE("at its start")
    {
        f.session.setQualityLimit(720);
        f.openTo(30);
    }
    SUBCASE("while it plays")
    {
        f.openTo(30);
        f.session.setQualityLimit(720);
        f.run();
    }
    CHECK(f.asked() == Names{"auto"});
    CHECK(f.state() == "playing");
}

TEST_CASE("a quality that the viewer picks holds for its title")
{
    LimitedFixture f;
    f.follow(Json::object({{"successor", viewing("ep-2", "video-2", "Second")}}));
    f.session.setQualityLimit(720);
    f.openTo(30);
    REQUIRE(f.session.selectQuality("1080p"));
    f.run();
    CHECK(f.asked() == Names{"720p", "1080p"});
    f.session.setQualityLimit({});
    f.session.setQualityLimit(480);
    f.run();
    CHECK(f.deliveries.size() == 2);
    REQUIRE(f.session.retry());
    f.run();
    CHECK(f.asked().back() == "1080p");

    f.player.reportDuration(120);
    f.player.playTo(101);
    f.run();
    f.wait(std::chrono::seconds(11));
    REQUIRE(f.video->request().videoId == "video-2");
    // Nothing of the next one is within 480 lines.
    CHECK(f.question() == kAsks);
    CHECK(f.asked().back() == "1080p");
}

TEST_CASE("a retry asks for the quality anew when the limit chose it")
{
    LimitedFixture f;
    f.session.setQualityLimit(720);
    f.openTo(30);
    REQUIRE(f.asked() == Names{"720p"});
    f.session.setQualityLimit({});
    REQUIRE(f.session.retry());
    f.run();
    CHECK(f.asked() == Names{"720p", "auto"});
}

TEST_CASE("a film without a smaller quality waits for the viewer's yes")
{
    LimitedFixture f;
    f.session.setQualityLimit(720);
    f.offer("video-1", {quality("source", 1080)});
    f.session.open(f.episode(30));
    CHECK(f.question().empty());
    CHECK_FALSE(f.session.playAnyway());
    f.run();
    CHECK(f.question() == kAsks);
    CHECK(f.session.state() == State::Loading);
    CHECK(f.deliveries.empty());
    CHECK(f.player.opens.empty());
    // A play that is not the answer starts nothing.
    f.video->resume();
    f.run();
    CHECK(f.deliveries.empty());
    f.video->seek(50);

    SUBCASE("which plays it where it is to begin")
    {
        REQUIRE(f.session.playAnyway());
        CHECK(f.question().empty());
        f.run();
        CHECK(f.asked() == Names{"auto"});
        CHECK(f.state() == "playing");
        CHECK(f.player.current().start == 50);
        CHECK_FALSE(f.session.playAnyway());
        // The answer holds for the title.
        f.session.setQualityLimit(480);
        f.run();
        CHECK(f.question().empty());
        REQUIRE(f.session.retry());
        f.run();
        CHECK(f.state() == "playing");
        CHECK(f.question().empty());
    }
    SUBCASE("which it does not need when the limit no longer holds")
    {
        f.session.setQualityLimit({});
        f.run();
        CHECK(f.question().empty());
        CHECK(f.asked() == Names{"auto"});
        CHECK(f.player.current().start == 50);
    }
    SUBCASE("and ends with the title")
    {
        f.session.close();
        CHECK(f.question().empty());
        CHECK(f.session.state() == State::Idle);
        f.session.setQualityLimit({});
        f.run();
        CHECK(f.deliveries.empty());
    }
    SUBCASE("while a title that needs none takes its place")
    {
        VideoRequest other = f.episode();
        other.videoId = "video-2";
        f.session.open(other);
        CHECK(f.question().empty());
        f.run();
        CHECK(f.question().empty());
        CHECK(f.asked() == Names{"720p"});
    }
}

TEST_CASE("a film that plays stops for the viewer's yes, and goes on where it was")
{
    LimitedFixture f;
    f.offer("video-1", {quality("source", 1080)});
    f.openTo(42);
    REQUIRE(f.session.selectAudio("a-da"));
    const int paused = static_cast<int>(f.reported.size());
    f.session.setQualityLimit(720);
    f.run();
    CHECK(f.question() == kAsks);
    CHECK(f.player.items.empty());
    CHECK(f.deliveries.size() == 1);
    CHECK(f.video->position() == 42);
    // It may stay there, so the server learns how far it was watched.
    REQUIRE(f.reported.size() == paused + 1);
    CHECK(f.actions().back() == "pause 42");
    REQUIRE(f.session.playAnyway());
    f.run();
    CHECK(f.asked() == Names{"auto", "auto"});
    CHECK(f.state() == "playing");
    CHECK(f.player.current().start == 42);
    CHECK(f.track(TrackKind::Audio) == 2);
}

TEST_CASE("the countdown to the next episode waits with a film that waits for a yes")
{
    LimitedFixture f;
    f.offer("video-1", {quality("source", 1080)});
    f.follow(Json::object({{"successor", viewing("ep-2", "video-2", "Second")}}));
    f.openTo(101);
    REQUIRE(f.session.nextEpisode());
    f.session.setQualityLimit(720);
    f.wait(std::chrono::seconds(30));
    CHECK(f.session.request().videoId == "video-1");
    CHECK(f.question() == kAsks);
    REQUIRE(f.session.playAnyway());
    f.run();
    f.player.reportDuration(120);
    f.player.playTo(102);
    CHECK(f.session.countdown() == std::chrono::seconds(10));
}

TEST_CASE("a title of which nothing is known waits for the viewer's yes too")
{
    LimitedFixture f;
    f.data.clear();
    f.session.setQualityLimit(720);
    f.session.open(f.episode());
    f.run();
    REQUIRE(f.session.informationState() == Information::Failed);
    CHECK(f.question() == kAsks);
    CHECK(f.deliveries.empty());
}

TEST_CASE("a server that does not make the quality of the limit after all has the viewer asked")
{
    LimitedFixture f;
    f.missingQuality = "720p";
    SUBCASE("because it is no longer there") {}
    SUBCASE("because it encodes no video") { f.missingReason = "requested_quality_requires_encoding"; }
    SUBCASE("while the film plays") { f.openTo(42); }
    const std::size_t opened = f.player.opens.size();
    f.session.setQualityLimit(720);
    if (opened == 0) f.session.open(f.episode(42));
    f.run();
    CHECK(f.question() == kAsks);
    CHECK(f.session.qualityMessage().empty());
    CHECK(f.player.opens.size() == opened);
    CHECK(f.player.items.empty());
    REQUIRE(f.session.playAnyway());
    f.run();
    CHECK(f.state() == "playing");
    CHECK(f.player.current().start == 42);
    CHECK(f.asked().back() == "auto");
}

TEST_CASE("a quality of the limit that the server no longer makes is left when the limit no longer holds")
{
    LimitedFixture f;
    f.session.setQualityLimit(720);
    f.openTo(42);
    REQUIRE(f.asked() == Names{"720p"});
    f.session.setQualityLimit({});
    f.missingQuality = "720p";
    f.player.end(PlayerEnd::Failed);
    f.run();
    CHECK(f.asked() == Names{"720p", "720p", "auto"});
    CHECK(f.state() == "playing");
    CHECK(f.question().empty());
    CHECK(f.session.quality() == "auto");
    // The viewer chose nothing that is missing now.
    CHECK(f.session.qualityMessage().empty());
}

TEST_CASE("a limit that comes after the end holds when the viewer goes back into the film")
{
    LimitedFixture f;
    f.openTo(118);
    f.player.end();
    f.run();
    REQUIRE(f.state() == "ended");
    SUBCASE("in a smaller quality")
    {
        f.session.setQualityLimit(720);
        f.run();
        CHECK(f.deliveries.size() == 1);
        f.video->seek(30);
        f.run();
        CHECK(f.asked() == Names{"auto", "720p"});
        CHECK(f.player.current().start == 30);
        CHECK(f.question().empty());
    }
    SUBCASE("which waits for a yes without one")
    {
        f.session.setQualityLimit(240);
        f.run();
        CHECK(f.question().empty());
        f.video->seek(30);
        f.run();
        CHECK(f.question() == kAsks);
        CHECK(f.video->position() == 30);
    }
}

TEST_CASE("a limit that comes while the stream is renewed holds once that is over")
{
    LimitedFixture f;
    f.openTo(42);
    f.holdsDeliveries = true;
    f.player.end(PlayerEnd::Failed);
    f.run();
    REQUIRE(f.state() == "negotiating");
    f.session.setQualityLimit(720);
    f.run();
    f.holdsDeliveries = false;
    f.run();
    CHECK(f.asked() == Names{"auto", "auto", "720p"});
    CHECK(f.state() == "playing");
    CHECK(f.player.current().start == 42);
}

TEST_CASE("what plays from this device or from a disc knows no limit")
{
    LimitedFixture f;
    f.session.setQualityLimit(360);
    SUBCASE("a downloaded file")
    {
        f.session.open(f.file());
        f.run();
        CHECK(f.deliveries.empty());
    }
    SUBCASE("a title of a disc")
    {
        VideoRequest disc = f.episode();
        disc.discTitle = true;
        f.session.open(disc);
        f.run();
        CHECK(f.asked() == Names{"source"});
    }
    CHECK(f.state() == "playing");
    CHECK(f.question().empty());
}

namespace {

/** An app that waits for a server that has gone. */
struct WaitingFixture : LimitedFixture
{
    WaitingFixture() : LimitedFixture(std::chrono::minutes(10)) {}
};

} // namespace

TEST_CASE("a title that is opened without the server starts with its tracks once the server is back")
{
    WaitingFixture f;
    f.choose("video-1", "ep-1", "a-da", nullptr);
    f.down = true;
    f.session.open(f.episode(42));
    f.run();
    CHECK(f.session.state() == State::Loading);
    CHECK(f.waiting() == "start");
    CHECK(f.video->isReconnecting());
    SUBCASE("at its position")
    {
        f.advance(std::chrono::minutes(5));
        f.down = false;
        f.advance(std::chrono::seconds(15));
        CHECK(f.state() == "playing");
        CHECK(f.player.current().start == 42);
        CHECK(f.session.audioKey() == "a-da");
        CHECK(f.asked() == Names{"auto"});
    }
    SUBCASE("which a pause leaves to the viewer")
    {
        f.video->pause();
        f.down = false;
        f.video->networkChanged();
        f.advance(std::chrono::minutes(1));
        CHECK(f.deliveries.empty());
        f.video->resume();
        f.run();
        CHECK(f.state() == "playing");
    }
    SUBCASE("or fails after ten minutes and can be tried again")
    {
        f.advance(std::chrono::minutes(11));
        CHECK(f.session.state() == State::Failed);
        CHECK(f.session.errorMessage() == "Playback was interrupted and could not reconnect. Try again.");
        f.down = false;
        CHECK(f.session.retry());
        f.run();
        CHECK(f.state() == "playing");
        CHECK(f.player.current().start == 42);
    }
}

TEST_CASE("a film goes on within a limit that comes with the new connection")
{
    WaitingFixture f;
    f.openTo(42);
    f.down = true;
    f.player.end(PlayerEnd::Failed);
    f.advance(std::chrono::minutes(1));
    f.down = false;
    f.session.setQualityLimit(720);
    f.video->networkChanged();
    f.run();
    CHECK(f.state() == "playing");
    CHECK(f.asked() == Names{"auto", "720p"});
    CHECK(f.player.current().start == 42);
    CHECK(f.session.quality() == "720p");
}

TEST_CASE("neither an outage nor another connection starts a film that waits for a yes")
{
    WaitingFixture f;
    f.offer("video-1", {quality("source", 1080)});
    f.openTo(42);
    f.down = true;
    f.player.end(PlayerEnd::Failed);
    f.advance(std::chrono::minutes(1));
    f.session.setQualityLimit(720);
    CHECK_FALSE(f.question().empty());
    CHECK_FALSE(f.video->isReconnecting());
    f.down = false;
    f.video->networkChanged();
    f.advance(std::chrono::minutes(1));
    CHECK_FALSE(f.question().empty());
    CHECK(f.asked() == Names{"auto"});
    CHECK(f.session.playAnyway());
    f.run();
    CHECK(f.state() == "playing");
    CHECK(f.player.current().start == 42);
}

TEST_CASE("the next episode waits for the server too")
{
    WaitingFixture f;
    f.follow(Json::object({{"successor", viewing("ep-2", "video-2", "Second")}}));
    f.openTo(101);
    f.down = true;
    f.wait(std::chrono::minutes(1));
    CHECK(f.session.request().videoId == "video-2");
    CHECK(f.session.state() == State::Loading);
    f.down = false;
    f.wait(std::chrono::seconds(15));
    CHECK(f.state() == "playing");
    CHECK(f.video->request().videoId == "video-2");
    CHECK(f.session.informationState() == Information::Ready);
}
