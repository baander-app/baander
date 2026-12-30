#include "baander/client/media/playback_information.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

Json information(Json preview = {})
{
    Json data = *Json::parse(R"json({
        "qualityChoices": [
            {"id": "source", "label": "Source (1080p)", "width": 1920, "height": 1080},
            {"id": "720p", "width": 1280, "height": 720},
            {"label": "without an id"}
        ],
        "audioTracks": [
            {"key": "a-commentary", "index": 4, "language": "eng", "title": "ENG", "codec": "truehd", "channels": 2, "isDefault": true, "isCommentary": true},
            {"key": "a-eng", "index": 1, "language": "eng", "title": null, "codec": "truehd", "channels": 6, "isDefault": false, "isCommentary": false},
            {"index": 3}
        ],
        "subtitleTracks": [
            {"key": "s-eng", "sourceKind": "embedded", "listingRevision": "rev-1", "index": 3, "language": "eng", "title": "ENG",
             "codec": "subrip", "isDefault": true, "isForced": false, "isSdh": false, "isText": true},
            {"key": "xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa", "sourceKind": "sidecar", "listingRevision": "rev-2", "fontKeys": ["f2", "f5"],
             "index": null, "language": "en", "title": "English", "codec": "ass", "isSdh": true}
        ],
        "chapters": [{"start": 0, "end": 10, "title": "Intro"}, {"start": 12.5}]
    })json");
    data.set("preview", preview);
    return Json::object({{"data", data}});
}

} // namespace

TEST_CASE("playback information lists the qualities, tracks and chapters")
{
    const auto read = readPlaybackInformation(information());
    REQUIRE(read);
    REQUIRE(read->qualityChoices.size() == 2);
    CHECK(read->qualityChoices[0] == QualityChoice{.id = "source", .label = "Source (1080p)", .width = 1920, .height = 1080});
    CHECK(read->qualityChoices[1].label == "720p");
    REQUIRE(read->audioTracks.size() == 2);
    CHECK(read->audioTracks[0].isDefault);
    CHECK(read->audioTracks[0].isCommentary);
    CHECK(read->audioTracks[1] == AudioTrack{.key = "a-eng", .index = 1, .language = "eng", .title = {}, .codec = "truehd", .channels = 6});
    REQUIRE(read->subtitleTracks.size() == 2);
    CHECK(read->subtitleTracks[0].index == 3);
    CHECK(read->subtitleTracks[0].isText);
    const SubtitleTrack &sidecar = read->subtitleTracks[1];
    CHECK(sidecar.sourceKind == "sidecar");
    CHECK(sidecar.listingRevision == "rev-2");
    CHECK(sidecar.fontKeys == std::vector<std::string>{"f2", "f5"});
    CHECK_FALSE(sidecar.index);
    CHECK(sidecar.isSdh);
    CHECK(sidecar.isText);
    REQUIRE(read->chapters.size() == 2);
    CHECK(read->chapters[0] == Chapter{.start = 0, .end = 10, .title = "Intro"});
    CHECK(read->chapters[1].end == 12.5);
    CHECK_FALSE(read->preview);

    CHECK_FALSE(readPlaybackInformation(Json::object({{"data", Json::object({{"audioTracks", Json::array()}})}})));
}

TEST_CASE("a timeline preview needs a ready sheet with frames")
{
    const auto previewOf = [](const Json &preview) { return readPlaybackInformation(information(preview))->preview; };
    Json sheet = Json::object({{"state", "ready"}, {"interval", 9.5}, {"width", 160}, {"height", 90}, {"columns", 10}, {"count", 42}});
    CHECK(previewOf(sheet) == TimelinePreview{.interval = 9.5, .width = 160, .height = 90, .columns = 10, .count = 42});
    for (const char *state : {"pending", "failed", "unavailable"}) CHECK_FALSE(previewOf(Json(sheet).set("state", state)));
    CHECK_FALSE(previewOf(Json(sheet).set("count", 0)));
    CHECK_FALSE(previewOf(Json(sheet).set("interval", 0)));
}

TEST_CASE("a track is called by its title and its language, if the file states them")
{
    CHECK(audioTrackLabel({.key = "a-1", .index = {}, .language = "dan", .title = " Dansk ", .codec = "aac", .channels = 6}) == "Dansk · DAN · AAC · 6 ch");
    CHECK(audioTrackLabel({.key = "a-1", .index = {}, .language = "und", .title = "Comments", .codec = "aac"}) == "Comments · AAC");
    CHECK(audioTrackLabel({.key = "a-1", .index = {}, .language = "eng", .title = "Eng", .codec = "aac"}) == "Eng · AAC");
    CHECK(audioTrackLabel({.key = "a-1", .index = {}, .language = "pt-BR", .title = {}, .codec = {}, .channels = 2, .isDefault = false, .isCommentary = true})
          == "PT-BR · 2 ch · Commentary");
    CHECK(audioTrackLabel({.key = "a-1", .index = {}, .language = "dan", .title = {}, .codec = {}}) == "DAN");
    CHECK(audioTrackLabel({.key = "a-1", .index = {}, .language = {}, .title = {}, .codec = {}}) == "Unknown language");
    CHECK(audioTrackLabel({.key = "a-1", .index = {}, .language = "und", .title = "und", .codec = "aac", .channels = 1}) == "Unknown language · AAC · 1 ch");
    SubtitleTrack subtitle;
    subtitle.language = "xx";
    CHECK(subtitleTrackLabel(subtitle) == "XX");
    subtitle.isForced = subtitle.isSdh = true;
    CHECK(subtitleTrackLabel(subtitle) == "XX · Forced · SDH");
    subtitle.title = "Signs";
    CHECK(subtitleTrackLabel(subtitle) == "Signs · XX · Forced · SDH");
}

TEST_CASE("a sidecar's key is an x and 32 lower case hexadecimal digits")
{
    CHECK(isSidecarSubtitleKey("x0123456789abcdef0123456789abcdef"));
    CHECK_FALSE(isSidecarSubtitleKey("x0123456789ABCDEF0123456789abcdef"));
    CHECK_FALSE(isSidecarSubtitleKey("s4"));
    CHECK_FALSE(isSidecarSubtitleKey("xshort"));
}
