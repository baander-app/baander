#include "baander/client/media/track_choice.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

AudioTrack audio(std::string key, std::string language, bool isDefault = false, bool commentary = false)
{
    return {.key = std::move(key), .index = {}, .language = std::move(language), .title = {}, .codec = {}, .channels = 2,
            .isDefault = isDefault, .isCommentary = commentary};
}

SubtitleTrack subtitle(std::string key, std::string kind, std::string language)
{
    SubtitleTrack track;
    track.key = std::move(key);
    track.sourceKind = std::move(kind);
    track.language = std::move(language);
    return track;
}

std::string keyOf(const auto *track)
{
    return track == nullptr ? "none" : track->key;
}

const std::vector<AudioTrack> kFilm{audio("commentary", "eng", true, true), audio("english", "eng"), audio("danish", "dan", true),
                                    audio("french", "fra", true)};

} // namespace

TEST_CASE("selections keep the choice and name the track of this episode")
{
    const auto audioSelection = readAudioSelection(*Json::parse(R"({"data": {"version": 4, "effectiveTrackKey": "a-eng", "source": "series",
        "choice": {"language": "eng", "channels": 6, "commentary": false}}})"));
    CHECK(audioSelection == AudioSelection{.version = 4, .choice = AudioChoice{.language = "eng", .channels = 6}, .effectiveTrackKey = "a-eng", .source = "series"});

    const auto subtitles = readSubtitleSelection(*Json::parse(R"({"data": {"version": 2, "effectiveTrackKey": null, "source": "series_substitute",
        "choice": {"mode": "track", "language": "eng", "forced": false, "sdh": true, "title": "English SDH"}}})"));
    REQUIRE(subtitles);
    CHECK(subtitles->choice == SubtitleChoice{.mode = "track", .language = "eng", .forced = false, .sdh = true, .title = "English SDH"});
    CHECK(subtitles->effectiveTrackKey.empty());
    CHECK(subtitles->source == "series_substitute");

    CHECK_FALSE(readAudioSelection(*Json::parse(R"({"data": {"version": 4}})")));
    CHECK(readSubtitleSelection(*Json::parse(R"({"data": {"version": 0, "effectiveTrackKey": null, "choice": null}})")) == SubtitleSelection{});
}

TEST_CASE("the server's track is played, else the first default one")
{
    CHECK(keyOf(chosenTrack(kFilm, AudioSelection{.version = 1, .choice = {}, .effectiveTrackKey = "english"})) == "english");
    CHECK(keyOf(chosenTrack(kFilm, AudioSelection{})) == "danish");
    CHECK(keyOf(chosenTrack({audio("a", "eng"), audio("b", "dan")}, AudioSelection{})) == "a");
    CHECK(keyOf(chosenTrack(std::vector<AudioTrack>{}, AudioSelection{})) == "none");
}

TEST_CASE("a commentary is played only for a member who chose commentaries")
{
    AudioSelection selection{.version = 1, .choice = {}, .effectiveTrackKey = "commentary"};
    CHECK(keyOf(chosenTrack(kFilm, selection)) == "danish");
    selection.choice = AudioChoice{.language = "eng", .channels = 2, .commentary = true};
    CHECK(keyOf(chosenTrack(kFilm, selection)) == "commentary");
    selection.effectiveTrackKey.clear();
    CHECK(keyOf(chosenTrack(kFilm, selection)) == "commentary");
}

TEST_CASE("a subtitle is shown only when the server names one the video has")
{
    const std::vector<SubtitleTrack> tracks{subtitle("s-eng", "embedded", "eng")};
    CHECK(keyOf(chosenTrack(tracks, SubtitleSelection{.version = 1, .choice = {}, .effectiveTrackKey = "s-eng"})) == "s-eng");
    CHECK(keyOf(chosenTrack(tracks, SubtitleSelection{.version = 1, .choice = {}, .effectiveTrackKey = "s-dan"})) == "none");
    CHECK(keyOf(chosenTrack(tracks, SubtitleSelection{})) == "none");
}

TEST_CASE("a disc's stream is found by its place, then by its language")
{
    const std::vector<AudioTrack> tracks{audio("en", "eng"), audio("fr", "fre"), audio("fr-2", "fra")};
    CHECK(keyOf(discTrack(tracks, 1, "fr")) == "fr");
    CHECK(keyOf(discTrack(tracks, 2, "")) == "fr-2");
    // The list skips the disc's undeclared second stream, so its third is the second track.
    CHECK(keyOf(discTrack(tracks, 3, "fr")) == "fr-2");
    CHECK(keyOf(discTrack(tracks, 0, "fr")) == "fr");
    CHECK(keyOf(discTrack(tracks, 5, "")) == "none");
    CHECK(keyOf(discTrack(tracks, -1, "fr")) == "none");
}

TEST_CASE("a disc's stream keeps its place when a language is unknown or missing from the list")
{
    CHECK(keyOf(discTrack({audio("a", "eng"), audio("b", "und"), audio("c", "dan")}, 1, "da")) == "b");
    CHECK(keyOf(discTrack({audio("a", "eng"), audio("b", "fra")}, 1, "xx")) == "b");
    CHECK(keyOf(discTrack({audio("a", "eng"), audio("b", "fra")}, 1, "da")) == "b");
    CHECK(keyOf(discTrack({audio("a", "eng"), audio("b", "fra"), audio("c", "heb")}, 1, "iw")) == "c");
}

TEST_CASE("a disc's subtitle is an embedded one")
{
    const std::vector<SubtitleTrack> tracks{subtitle("sidecar", "sidecar", "dan"), subtitle("en", "embedded", "eng"), subtitle("da", "embedded", "dan")};
    CHECK(keyOf(discTrack(tracks, 1, "da")) == "da");
    CHECK(keyOf(discTrack(tracks, 0, "da")) == "da");
}
