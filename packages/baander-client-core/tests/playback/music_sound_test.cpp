#include "playback/music_fixture.h"

#include "baander/client/media/equalizer_chain.h"

#include <doctest/doctest.h>

#include <cmath>
#include <string>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;
using test::song;
using test::songs;
using Fixture = test::MusicFixture;
using Ids = std::vector<std::string>;

namespace {

AudioPreferences plain()
{
    AudioPreferences preferences;
    preferences.equalizerEnabled = false;
    return preferences;
}

AudioPreferences normalized()
{
    AudioPreferences preferences = plain();
    preferences.normalizationEnabled = true;
    return preferences;
}

Loudness loudnessOf(double lufs)
{
    return {.integratedLufs = lufs, .samplePeakDbfs = -1, .truePeakDbtp = -0.8, .sampleRate = 44100, .channels = 2, .sampleFormat = "s16"};
}

bool hasGain(const std::vector<SoundStage> &sound, double factor)
{
    return std::ranges::any_of(sound, [factor](const SoundStage &stage) {
        const Gain *gain = std::get_if<Gain>(&stage);
        return gain != nullptr && std::abs(gain->factor - factor) < 1e-3;
    });
}

/** Tracks of ten seconds that fade into each other for five. */
struct FadeFixture : Fixture
{
    explicit FadeFixture(PlayerAbilities abilities = test::FakePlayer::allAbilities()) : Fixture(abilities)
    {
        prefer([](PlayerPreferences &preferences) {
            preferences.crossfadeEnabled = true;
            preferences.crossfadeDuration = 5;
        });
        start({song("a", 10), song("b", 20), song("c", 30)});
        player.reportDuration(10);
    }

    void fade()
    {
        player.playTo(5);
        run();
        REQUIRE(player.beside);
    }

    std::string besideTrack() const { return player.beside ? trackOf(player.beside->opened) : std::string(); }
};

} // namespace

TEST_CASE("without a setting that changes the sound the output is taken for this app alone")
{
    Fixture f;
    f.start(songs({"a", "b"}));
    CHECK(f.playback->sound().empty());
    CHECK(f.player.current().sound.empty());
    CHECK_FALSE(f.player.current().isVideo);
    CHECK(f.player.exclusive);
    CHECK(f.playback->isExact());
    CHECK_FALSE(f.playback->canAnalyse());

    AudioPreferences preferences;
    preferences.bands[0].gain = 4;
    f.playback->setAudioPreferences(preferences);
    CHECK_FALSE(f.player.exclusive);
    CHECK_FALSE(f.playback->isExact());
    CHECK(f.playback->canAnalyse());
    CHECK_FALSE(f.playback->sound().empty());
    CHECK(f.player.items.front().sound == f.playback->sound());

    f.playback->setAudioPreferences(plain());
    CHECK(f.player.exclusive);
    CHECK(f.playback->isExact());
    CHECK(f.player.items.front().sound.empty());
    f.playback->setVolume(0.9);
    CHECK_FALSE(f.playback->isExact());
    f.playback->setVolume(1);
    f.player.exact = false;
    f.changes.clear();
    f.player.handlers().exactnessChanged();
    CHECK(f.count(&MusicChange::exactness) == 1);
    CHECK_FALSE(f.playback->isExact());
    f.playback->stop();
    CHECK_FALSE(f.playback->isExact());
}

TEST_CASE("each processing step and the crossfade change the sound")
{
    Fixture f;
    f.start(songs({"a"}));
    const auto processed = [&f](auto change) {
        AudioPreferences preferences = plain();
        change(preferences);
        f.playback->setAudioPreferences(preferences);
        return !f.playback->sound().empty();
    };
    CHECK(processed([](AudioPreferences &p) { p.equalizerEnabled = true; }));
    CHECK(processed([](AudioPreferences &p) { p.normalizationEnabled = true; }));
    CHECK(processed([](AudioPreferences &p) { p.compressionEnabled = true; }));
    CHECK(processed([](AudioPreferences &p) { p.stereoEnabled = true; }));
    CHECK(processed([](AudioPreferences &p) { p.crossfeedEnabled = true; }));
    CHECK(processed([](AudioPreferences &p) { p.loudnessContourEnabled = true; }));
    CHECK(processed([](AudioPreferences &p) { p.masterGain = 1.5; }));
    CHECK_FALSE(processed([](AudioPreferences &) {}));
    f.prefer([](PlayerPreferences &preferences) { preferences.crossfadeEnabled = true; });
    CHECK_FALSE(f.playback->sound().empty());
}

TEST_CASE("the loudness contour follows the volume")
{
    Fixture f;
    AudioPreferences preferences = plain();
    preferences.loudnessContourEnabled = true;
    f.playback->setAudioPreferences(preferences);
    f.start(songs({"a"}));
    CHECK(hasGain(f.player.items.front().sound, 1));
    f.playback->setVolume(0.2);
    CHECK(hasGain(f.player.items.front().sound, 1.3));
}

TEST_CASE("a track without a measurement plays as it is until it has one")
{
    Fixture f;
    f.playback->setAudioPreferences(normalized());
    f.start(songs({"a", "b"}));
    CHECK(f.playback->normalizationGainDb() == 0);
    CHECK_FALSE(f.playback->loudness("a"));
    REQUIRE(f.meter.asked.size() == 2);
    CHECK(f.meter.asked[0].first == f.player.current().url);

    f.meter.asked[0].second(loudnessOf(-8));
    CHECK(f.changes.back().measuredTrack == "a");
    CHECK(f.playback->normalizationGainDb() == doctest::Approx(-6));
    CHECK(hasGain(f.player.items.front().sound, 0.501187));
    f.meter.asked[1].second(loudnessOf(-20));
    CHECK(f.playback->normalizationGainDb() == doctest::Approx(-6));
    f.player.end();
    CHECK(f.playback->normalizationGainDb() > 0);

    // It is kept on the device, and nothing is measured twice.
    f.restart();
    f.playback->setAudioPreferences(normalized());
    f.start(songs({"a"}));
    CHECK(f.playback->normalizationGainDb() == doctest::Approx(-6));
    CHECK(f.meter.asked.size() == 2);
}

TEST_CASE("the songs that follow begin with their own sound of now")
{
    Fixture f;
    f.playback->setAudioPreferences(normalized());
    f.start(songs({"a", "b", "c"}));
    REQUIRE(f.player.items.size() == 3);
    // The player has them already.
    f.meter.asked.at(1).second(loudnessOf(-8));
    CHECK(hasGain(f.player.items[1].sound, 0.501187));
    CHECK_FALSE(hasGain(f.player.items[0].sound, 0.501187));

    AudioPreferences quieter = normalized();
    quieter.masterGain = -6;
    f.playback->setAudioPreferences(quieter);
    for (const auto &item : f.player.items) CHECK(hasGain(item.sound, 0.501187));
}

TEST_CASE("the songs that follow are handed over again when the output changes its mode")
{
    Fixture f;
    f.start(songs({"a", "b", "c"}));
    const auto following = [&f] { return std::pair(f.player.items.at(1).opened.id, f.player.items.at(2).opened.id); };
    const auto before = following();
    CHECK(f.player.exclusive);

    f.playback->setAudioPreferences(normalized());
    f.run();
    CHECK_FALSE(f.player.exclusive);
    REQUIRE(f.player.items.size() == 3);
    const auto processed = following();
    CHECK(processed.first > before.second);
    CHECK_FALSE(f.player.items[1].sound.empty());

    AudioPreferences quieter = normalized();
    quieter.masterGain = -6;
    f.playback->setAudioPreferences(quieter);
    f.run();
    CHECK(following() == processed);

    f.playback->setAudioPreferences(plain());
    f.run();
    CHECK(f.player.exclusive);
    CHECK(following() != processed);
    CHECK(f.player.items[2].sound.empty());
}

TEST_CASE("a measurement that fails is tried again with the next start")
{
    Fixture f;
    f.start(songs({"a"}));
    f.meter.asked.at(0).second(std::nullopt);
    CHECK_FALSE(f.playback->loudness("a"));
    f.playback->playAt(0);
    f.run();
    CHECK(f.meter.asked.size() == 2);
}

TEST_CASE("songs that were not measured are asked for again when normalization is turned on")
{
    // An app can leave out the measurement while the loudness of a song changes nothing.
    Fixture f;
    f.start(songs({"a", "b"}));
    const auto refuse = [&f](std::size_t from) {
        for (std::size_t i = from; i < f.meter.asked.size(); ++i) f.meter.asked[i].second(std::nullopt);
    };
    REQUIRE(f.meter.asked.size() == 2);
    refuse(0);
    AudioPreferences preferences = plain();
    preferences.masterGain = -1;
    f.playback->setAudioPreferences(preferences);
    CHECK(f.meter.asked.size() == 2);

    f.playback->setAudioPreferences(normalized());
    REQUIRE(f.meter.asked.size() == 4);
    CHECK(f.meter.asked[2].first == f.player.current().url);
    f.meter.asked[2].second(loudnessOf(-8));
    CHECK(hasGain(f.player.items.front().sound, 0.501187));

    // Nothing is asked for without a song.
    refuse(3);
    f.playback->setAudioPreferences(plain());
    f.playback->stop();
    f.playback->setAudioPreferences(normalized());
    f.run();
    CHECK(f.meter.asked.size() == 4);
}

TEST_CASE("a player without processing gets the loudness as one gain, and the settings say what has no effect")
{
    PlayerAbilities abilities = test::FakePlayer::allAbilities();
    abilities.processing = abilities.analysis = abilities.exclusiveOutput = abilities.secondItem = false;
    Fixture f(abilities);
    CHECK(f.playback->unavailableSettings() == Ids{"eq", "compressor", "stereo", "crossfeed", "loudness", "crossfade"});
    f.playback->setAudioPreferences(normalized());
    f.start(songs({"a", "b"}));
    CHECK(f.player.current().sound.empty());
    CHECK(f.player.items.front().level == 1);
    f.meter.asked.at(0).second(loudnessOf(-8));
    CHECK(f.player.items.front().level == doctest::Approx(0.501187));
    // It never goes above the original.
    f.meter.asked.at(1).second(loudnessOf(-30));
    f.player.end();
    CHECK(f.shown() == "b");
    CHECK(f.player.items.front().level == 1);
    AudioPreferences quieter = normalized();
    quieter.masterGain = -30;
    f.playback->setAudioPreferences(quieter);
    CHECK(f.player.items.front().level < 0.2);
    CHECK_FALSE(f.playback->canAnalyse());

    // A crossfade that cannot happen leaves the next tracks behind the current one.
    f.prefer([](PlayerPreferences &preferences) { preferences.crossfadeEnabled = true; });
    f.start({song("a", 10), song("b", 10)});
    CHECK(f.inPlayer() == Ids{"a", "b"});

    CHECK(Fixture().playback->unavailableSettings().empty());
    // The loudness contour follows a volume that a telephone keeps to itself.
    Fixture telephone;
    telephone.playback->setLocalPlayback(true, "mobile");
    CHECK(telephone.playback->unavailableSettings() == Ids{"loudness"});
}

TEST_CASE("normalization has no effect in an app that measures nothing")
{
    Fixture f;
    f.playback->setLoudnessMeter(nullptr);
    CHECK(f.playback->unavailableSettings() == Ids{"normalization"});
}

TEST_CASE("the rate of the media sets the filters while it is not measured")
{
    Fixture f;
    AudioPreferences preferences;
    preferences.bands[5].gain = 6;
    f.playback->setAudioPreferences(preferences);
    f.start(songs({"a"}));
    const std::vector<SoundStage> before = f.playback->sound();
    f.player.handlers().sampleRate(f.player.currentId(), 96000);
    CHECK(f.playback->sound() != before);
    CHECK(f.player.items.front().sound == f.playback->sound());
}

TEST_CASE("one track fades into the next")
{
    FadeFixture f;
    CHECK(f.inPlayer() == Ids{"a"});
    f.player.playTo(4.9);
    f.run();
    CHECK_FALSE(f.playback->isCrossfading());
    f.fade();
    CHECK(f.playback->isCrossfading());
    CHECK(f.besideTrack() == "b");
    CHECK(f.player.beside->level == 0);
    CHECK(f.player.items.front().level == 1);

    f.advance(2500ms);
    CHECK(f.playback->crossfadeProgress() == doctest::Approx(0.5).epsilon(0.01));
    CHECK(f.player.beside->level == doctest::Approx(0.5).epsilon(0.01));
    CHECK(f.player.items.front().level == doctest::Approx(0.5).epsilon(0.01));
    CHECK(f.shown() == "a");
    f.advance(2500ms);
    CHECK_FALSE(f.playback->isCrossfading());
    CHECK(f.shown() == "b");
    CHECK(f.queue.state().currentIndex == 1);
    CHECK(f.playing() == "b");
    CHECK(f.player.items.front().level == 1);
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.playedIds() == Ids{"a", "b"});
    CHECK(f.player.opens.size() == 1);
}

TEST_CASE("a song that fades in has filters for its own rate, and keeps them")
{
    FadeFixture f;
    AudioPreferences preferences;
    preferences.bands[5].gain = 6;
    f.playback->setAudioPreferences(preferences);
    f.fade();
    REQUIRE(f.player.beside);
    const std::vector<SoundStage> before = f.player.beside->sound;
    f.player.handlers().sampleRate(f.player.beside->opened.id, 96000);
    CHECK(f.player.beside->sound == soundStages(preferences, std::nullopt, 96000, 100));
    CHECK(f.player.beside->sound != before);
    CHECK(f.playback->sound() == before);
    f.advance(5s);
    REQUIRE(f.playing() == "b");
    CHECK(f.playback->sound() == soundStages(preferences, std::nullopt, 96000, 100));
}

TEST_CASE("a song that fades in has the sound of now")
{
    FadeFixture f;
    f.fade();
    AudioPreferences quieter = normalized();
    quieter.masterGain = -6;
    f.playback->setAudioPreferences(quieter);
    REQUIRE(f.player.beside);
    CHECK(hasGain(f.player.beside->sound, 0.501187));
    CHECK(hasGain(f.player.items.front().sound, 0.501187));
}

TEST_CASE("an edit during a fade keeps its track or takes another")
{
    FadeFixture f;
    f.fade();
    CHECK(f.besideTrack() == "b");
    // The track that fades in leaves the queue, so the one behind it takes its place.
    CHECK(f.playback->removeFromQueue(1));
    CHECK_FALSE(f.playback->isCrossfading());
    CHECK(f.player.items.front().level == 1);
    CHECK_FALSE(f.player.beside);
    f.player.playTo(5.1);
    f.run();
    CHECK(f.besideTrack() == "c");

    // A track at the front moves both, and the fade goes on.
    CHECK(f.playback->editQueue({song("d"), song("a"), song("c")}, 1));
    CHECK(f.playback->isCrossfading());
    f.advance(5s);
    CHECK(f.queue.state().currentIndex == 2);
    CHECK(f.shown() == "c");
}

TEST_CASE("a seek and the end of the setting end a fade")
{
    FadeFixture f;
    f.fade();
    f.playback->seek(1);
    CHECK_FALSE(f.playback->isCrossfading());
    CHECK_FALSE(f.player.beside);
    CHECK(f.player.items.front().level == 1);
    f.run();
    f.fade();
    f.prefer([](PlayerPreferences &preferences) { preferences.crossfadeEnabled = false; });
    CHECK_FALSE(f.playback->isCrossfading());
    f.run();
    CHECK(f.inPlayer() == Ids{"a", "b", "c"});
}

TEST_CASE("a pause holds a fade")
{
    FadeFixture f;
    f.fade();
    f.advance(2s);
    const double progress = f.playback->crossfadeProgress();
    f.playback->pause();
    CHECK(f.player.beside->paused);
    f.advance(1min);
    CHECK(f.playback->isCrossfading());
    CHECK(f.playback->crossfadeProgress() == progress);
    CHECK(f.playback->state() == MusicState::Paused);
    f.playback->resume();
    CHECK_FALSE(f.player.beside->paused);
    f.advance(2s);
    CHECK(f.playback->isCrossfading());
    f.advance(1s);
    CHECK_FALSE(f.playback->isCrossfading());
    CHECK(f.shown() == "b");
}

TEST_CASE("a next track shorter than the fade is followed by the one after it")
{
    FadeFixture f;
    f.fade();
    const ItemId next = f.player.beside->opened.id;
    f.advance(2s);
    f.player.handlers().ended(next, PlayerEnd::Finished);
    CHECK(f.playback->isCrossfading());
    f.advance(3s);
    CHECK(f.shown() == "c");
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.playedIds() == Ids{"a", "b", "c"});
}

TEST_CASE("a fade into a track that has not opened ends in a wait for it")
{
    FadeFixture f;
    f.player.opening = test::FakePlayer::Opening::NeverAnswers;
    f.fade();
    const ItemId next = f.player.beside->opened.id;
    f.advance(5s);
    CHECK(f.shown() == "b");
    CHECK(f.playback->state() == MusicState::Loading);
    CHECK(f.playedIds() == Ids{"a"});
    f.player.handlers().started(next);
    CHECK(f.playback->state() == MusicState::Playing);
    f.run();
    CHECK(f.playedIds() == Ids{"a", "b"});
}

TEST_CASE("a next track that fails during a fade is tried again after the current one")
{
    FadeFixture f;
    f.fade();
    f.player.handlers().ended(f.player.beside->opened.id, PlayerEnd::Failed);
    CHECK_FALSE(f.playback->isCrossfading());
    CHECK(f.player.items.front().level == 1);
    CHECK(f.shown() == "a");
    f.player.playTo(9.9);
    f.player.end();
    f.run();
    CHECK(f.playing() == "b");
    CHECK(f.playback->state() == MusicState::Playing);
}

TEST_CASE("a fade that begins late lasts for the rest of the track")
{
    FadeFixture f;
    f.playback->seek(9);
    f.player.playTo(9);
    f.run();
    REQUIRE(f.playback->isCrossfading());
    f.advance(500ms);
    CHECK(f.playback->crossfadeProgress() == doctest::Approx(0.5).epsilon(0.03));
    f.advance(500ms);
    CHECK_FALSE(f.playback->isCrossfading());
    CHECK(f.shown() == "b");
}

TEST_CASE("a seek during a fade opens the track again that has ended")
{
    FadeFixture f;
    f.fade();
    f.player.playTo(9.9);
    f.player.end();
    SUBCASE("and plays it")
    {
        f.playback->seek(1);
        f.run();
        CHECK(f.playback->state() == MusicState::Playing);
        CHECK_FALSE(f.player.items.at(0).paused);
    }
    SUBCASE("and keeps a pause")
    {
        f.playback->pause();
        f.playback->seek(1);
        f.run();
        CHECK(f.playback->state() == MusicState::Paused);
        CHECK(f.player.items.at(0).paused);
    }
    CHECK(f.playing() == "a");
    CHECK(f.player.opens.back().start == 1);
    CHECK_FALSE(f.player.beside);
}

TEST_CASE("playback goes on when a fade is ended after its track")
{
    FadeFixture f;
    f.fade();
    const ItemId next = f.player.beside->opened.id;
    f.player.playTo(9.9);
    f.player.end();
    CHECK(f.playback->isCrossfading());
    SUBCASE("by an edit")
    {
        CHECK(f.playback->removeFromQueue(1));
        f.run();
        CHECK(f.playing() == "c");
        CHECK(f.playback->state() == MusicState::Playing);
    }
    SUBCASE("by an edit during a pause")
    {
        f.playback->pause();
        CHECK(f.playback->removeFromQueue(1));
        f.run();
        CHECK(f.playing() == "c");
        CHECK(f.playback->state() == MusicState::Paused);
        CHECK(f.player.items.at(0).paused);
    }
    SUBCASE("by a next track that fails")
    {
        f.player.handlers().ended(next, PlayerEnd::Failed);
        f.run();
        CHECK(f.playing() == "b");
        CHECK(f.playback->state() == MusicState::Playing);
    }
    SUBCASE("by the setting")
    {
        f.prefer([](PlayerPreferences &preferences) { preferences.crossfadeEnabled = false; });
        f.run();
        CHECK(f.inPlayer() == Ids{"b", "c"});
        CHECK(f.playback->state() == MusicState::Playing);
    }
    CHECK_FALSE(f.playback->isCrossfading());
}

TEST_CASE("a track that fails during a fade goes on where it was when the next one fails too")
{
    FadeFixture f;
    f.fade();
    const ItemId next = f.player.beside->opened.id;
    f.down = true;
    f.player.end(PlayerEnd::Failed);
    f.player.handlers().ended(next, PlayerEnd::Failed);
    CHECK(f.playback->isRecovering());
    f.down = false;
    f.advance(20s);
    CHECK(f.player.opens.at(1).start == 5);
    CHECK(f.trackOf(f.player.opens.at(1)) == "a");
}

TEST_CASE("the audible settings are what plays")
{
    Fixture f;
    AudioPreferences saved = plain();
    saved.masterGain = -1;
    f.data["/api/user/audio-preferences/"] = Json::object({{"payload", saved.toPayload()}, {"version", 5}});
    f.playback->refreshPreferences();
    f.run();
    CHECK(f.settings.savedVersion() == 5);
    CHECK(f.playback->audioPreferences().masterGain == -1);
    const std::size_t requests = f.http.count();
    AudioPreferences edited = saved;
    edited.masterGain = -7;
    f.settings.setDraft(edited.toPayload(), 5);
    CHECK(f.playback->audioPreferences().masterGain == -7);
    CHECK(f.http.count() == requests);

    saved.masterGain = 3;
    f.data["/api/user/audio-preferences/"] = Json::object({{"payload", saved.toPayload()}, {"version", 6}});
    f.playback->refreshPreferences();
    f.run();
    CHECK(f.settings.savedVersion() == 6);
    CHECK(f.playback->audioPreferences().masterGain == -7);
    f.settings.discardDraft();
    CHECK(f.playback->audioPreferences().masterGain == 3);
}

TEST_CASE("music plays on the chosen output, and on the default while that is missing")
{
    Fixture f;
    f.playback->setAccount("https://music.baander.app user_anna0000000000001");
    CHECK(f.player.output.empty());
    f.player.outputs = {{.name = "speakers", .label = "Speakers"}, {.name = "headphones", .label = "Headphones"}};
    f.playback->followOutputs();
    f.run();
    CHECK(f.outputs.available() == f.player.outputs);
    f.outputs.select("headphones");
    CHECK(f.player.output == "headphones");
    f.player.handlers().outputsChanged({{.name = "speakers", .label = "Speakers"}});
    CHECK(f.player.output.empty());
    f.player.handlers().outputsChanged(f.player.outputs);
    CHECK(f.player.output == "headphones");

    // The choice comes back with the account, and its list is asked for before anything plays.
    f.advance(1s);
    f.playback->setAccount({});
    CHECK(f.player.output.empty());
    f.playback->setAccount("https://music.baander.app user_anna0000000000001");
    CHECK(f.outputs.selected().label == "Headphones");
    f.run();
    CHECK(f.player.output == "headphones");
    f.playback->setLocalPlayback(false, "tv");
    CHECK(f.player.output.empty());
    CHECK(f.outputs.selected().name.empty());
}

TEST_CASE("a player without a choice of outputs is not asked for one")
{
    PlayerAbilities abilities = test::FakePlayer::allAbilities();
    abilities.outputs = false;
    Fixture f(abilities);
    f.playback->followOutputs();
    f.outputs.setAvailable({{.name = "speakers", .label = "Speakers"}});
    f.outputs.select("speakers");
    CHECK(f.player.output.empty());
}
