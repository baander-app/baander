#include "baander/client/downloads/download_form.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

/** What the server offers of a Full HD film in SDR. It has H.264, and HEVC with HDR; the device plays no AV1. */
Json choices()
{
    return json(R"({
        "original": {"available": true, "reason": null},
        "resolutions": [
            {"id": "source", "width": 1920, "height": 1080, "available": true, "reason": null},
            {"id": "480p", "width": 854, "height": 480, "available": true, "reason": null},
            {"id": "720p", "width": 1280, "height": 720, "available": true, "reason": null},
            {"id": "1080p", "width": 1920, "height": 1080, "available": true, "reason": null},
            {"id": "1440p", "width": 2560, "height": 1440, "available": false, "reason": "above_source"},
            {"id": "4K", "width": 3840, "height": 2160, "available": false, "reason": "above_source"}
        ],
        "codecs": [
            {"codec": "h264", "available": true, "reason": null, "hdr": {"available": false, "reason": "server_cannot_encode", "rateModes": []},
             "rateModes": [{"mode": "quality", "available": true}, {"mode": "bitrate", "available": true}, {"mode": "size", "available": true}]},
            {"codec": "hevc", "available": true, "reason": null,
             "rateModes": [{"mode": "quality", "available": true}, {"mode": "bitrate", "available": true}],
             "hdr": {"available": true, "rateModes": [{"mode": "quality", "available": false, "reason": "quality_policy"}, {"mode": "bitrate", "available": true}]}},
            {"codec": "av1", "available": false, "reason": "device_cannot_decode", "rateModes": [], "hdr": {"available": false, "reason": "above_source"}}
        ],
        "audioTracks": [
            {"streamIndex": 1, "codec": "aac", "channels": 2, "language": "en", "title": "English", "default": true, "action": "copy"},
            {"streamIndex": 2, "codec": "ac3", "channels": 6, "language": "de", "title": null, "default": false, "action": "convert"},
            {"streamIndex": 3, "codec": null, "channels": 1, "language": null, "title": null, "default": false, "action": "convert"}
        ],
        "subtitleTracks": [
            {"key": "s4", "language": "en", "title": "Signs", "default": false, "forced": true, "sdh": false, "delivery": "soft", "reason": null},
            {"key": "s5", "language": "en", "title": "English", "default": true, "forced": false, "sdh": false, "delivery": "soft", "reason": null},
            {"key": "s6", "language": "de", "title": null, "default": false, "forced": false, "sdh": false, "delivery": "burn_in", "reason": "image_subtitle"},
            {"key": "x1", "language": "de", "title": "Untertitel", "default": false, "forced": false, "sdh": true, "delivery": "soft", "reason": null},
            {"key": "s7", "language": "fr", "title": null, "default": false, "forced": false, "sdh": false, "delivery": "burn_in", "reason": "image_subtitle"}
        ]
    })");
}

Json changed(const Json &offered, const char *change, const Json &form = {})
{
    return changedDownloadForm(offered, form.isNull() ? newDownloadForm(offered) : form, json(change));
}
Json described(const char *change) { return describeDownloadForm(choices(), changed(choices(), change)); }

/** The choices with one entry of a list changed. */
Json refusing(const char *list, std::size_t index, const char *reason)
{
    Json offered = choices();
    offered.member(list).mutableItems().at(index).set("available", false).set("reason", reason);
    return offered;
}

} // namespace

TEST_CASE("a new form takes the usual choices of what the server offers")
{
    CHECK(newDownloadForm(choices()) == json(R"({"original": false, "resolution": "1080p", "videoCodec": "h264", "rateMode": "quality", "qualityLevel": 3,
        "bitrateText": "8", "sizeText": "2", "keepHdr": false, "audioStreams": [1], "subtitles": [], "burnInSubtitle": "", "presetId": ""})"));
    CHECK(newDownloadForm(refusing("resolutions", 3, "user_cap"))["resolution"] == Json("source"));
    CHECK(newDownloadForm(refusing("codecs", 0, "server_cannot_encode"))["videoCodec"] == Json("hevc"));

    Json capped = refusing("resolutions", 3, "user_cap");
    capped.member("resolutions").mutableItems().at(0).set("available", false);
    CHECK(newDownloadForm(capped)["resolution"] == Json("720p"));
}

TEST_CASE("the options are described with the reason of those that are refused")
{
    const Json form = described("{}");
    CHECK(form["resolutions"].at(0) == Json::object({{"value", "source"}, {"label", "Source (1920 × 1080)"}, {"available", true}}));
    CHECK(form["resolutions"].at(4)["available"] == Json(false));
    CHECK(form["resolutionsNotes"] == json(R"(["1440p, 4K: This option is larger than the source"])"));
    CHECK(form["codecs"].at(2) == json(R"({"value": "av1", "label": "AV1", "available": false})"));
    CHECK(form["codecsNotes"] == json(R"(["AV1: This device cannot play this choice"])"));
    CHECK(form["hdrAvailable"] == Json(false));
    CHECK(form["hdrNote"] == Json("This server cannot encode this choice"));
    CHECK(form["audioTracks"] == json(R"([
        {"streamIndex": 1, "label": "English · en · AAC · 2 channels · copied · default"},
        {"streamIndex": 2, "label": "de · AC3 · 6 channels · converted to AAC"},
        {"streamIndex": 3, "label": "Track 4 · unknown codec · 1 channel · converted to AAC"}
    ])"));
    CHECK(form["subtitleTracks"] == json(R"([
        {"key": "s4", "label": "en · Signs · forced"},
        {"key": "s5", "label": "en · English · default"},
        {"key": "x1", "label": "de · Untertitel · SDH"}
    ])"));
    CHECK(form["subtitleTracksNotes"] == json(R"(["de, fr: Image subtitles can only be burned in"])"));
    CHECK(form["burnInTracks"].size() == 6);
    CHECK(form["burnInTracks"].at(0) == json(R"({"value": "", "label": "None", "available": true})"));
    CHECK(form["burnInTracks"].at(3) == json(R"({"value": "s6", "label": "de", "available": true})"));

    CHECK(described(R"({"videoCodec": "hevc"})")["hdrNote"] == Json(""));
    CHECK(described(R"({"videoCodec": "av1"})")["hdrNote"] == Json("The source has no HDR"));
}

TEST_CASE("the choices become the selection to send")
{
    const Json form = changed(choices(), R"({"videoCodec": "h264", "resolution": "720p", "rateMode": "size", "sizeText": " 1,5 ", "audioStreams": [2, 1]})");
    CHECK(describeDownloadForm(choices(), form)["selection"] == json(R"({"original": false, "resolution": "720p", "videoCodec": "h264",
        "rateMode": "size", "rateValue": 1610612736, "audioStreams": [1, 2], "subtitles": [], "burnInSubtitle": null, "keepHdr": false})"));
    CHECK(described(R"({"rateMode": "bitrate", "bitrateText": "02.5"})")["selection"]["rateValue"] == Json(2'500'000));
    CHECK(described(R"({"rateMode": "bitrate", "bitrateText": ".5"})")["selection"]["rateValue"] == Json(500'000));
    CHECK(described(R"({"rateMode": "bitrate", "bitrateText": "5."})")["selection"]["rateValue"] == Json(5'000'000));
    CHECK(described(R"({"original": true})")["selection"] == json(R"({"original": true})"));
    CHECK(described(R"({"original": true})")["presetChoices"].isNull());
}

TEST_CASE("a rate that the codec or HDR does not have gives way to the first it has")
{
    const Json form = described(R"({"videoCodec": "hevc", "rateMode": "quality", "keepHdr": true})");
    CHECK(form["form"]["rateMode"] == Json("quality"));
    CHECK(form["rateMode"] == Json("bitrate"));
    CHECK(form["selection"]["rateMode"] == Json("bitrate"));
    CHECK(form["selection"]["rateValue"] == Json(8'000'000));
    CHECK(form["rateModesNotes"] == json(R"(["Quality: The quality policy does not allow this choice"])"));
}

TEST_CASE("the highest rates of the server can be chosen")
{
    const auto rate = [](const char *change) {
        return describeDownloadForm(choices(), changed(choices(), change))["selection"]["rateValue"].integer();
    };
    CHECK(rate(R"({"rateMode": "bitrate", "bitrateText": "1000"})") == 1'000'000'000);
    CHECK(rate(R"({"rateMode": "size", "sizeText": "1024"})") == 1'099'511'627'776);
}

TEST_CASE("an incomplete form says what is missing and sends nothing")
{
    const auto problem = [](const Json &offered, const char *change) {
        const Json form = describeDownloadForm(offered, changed(offered, change));
        CHECK(form["selection"].isNull());
        CHECK(form["presetChoices"].isNull());
        return form["problem"].string();
    };
    CHECK(problem(choices(), R"({"audioStreams": []})") == "Choose at least one audio track.");
    CHECK(problem(choices(), R"({"rateMode": "bitrate", "bitrateText": "fast"})") == "Enter a number above 0.");
    CHECK(problem(choices(), R"({"rateMode": "bitrate", "bitrateText": "-3"})") == "Enter a number above 0.");
    CHECK(problem(choices(), R"({"rateMode": "size", "sizeText": "0"})") == "Enter a number above 0.");
    CHECK(problem(choices(), R"({"rateMode": "size", "sizeText": ""})") == "Enter a number above 0.");
    CHECK(problem(choices(), R"({"rateMode": "bitrate", "bitrateText": "1000.1"})") == "Enter a bitrate of at most 1000 Mbps.");
    CHECK(problem(choices(), R"({"rateMode": "size", "sizeText": "1025"})") == "Enter a size of at most 1024 GB.");
    CHECK(problem(choices(), R"({"rateMode": "size", "sizeText": "1e300"})") == "Enter a size of at most 1024 GB.");
    CHECK(problem(choices(), R"({"resolution": "4K"})") == "Choose another resolution.");
    CHECK(problem(choices(), R"({"videoCodec": "av1"})") == "Choose another video codec.");
    CHECK(problem(choices(), R"({"keepHdr": true})") == "Turn off HDR or choose another video codec.");

    Json none = choices();
    for (Json &codec : none.member("codecs").mutableItems()) codec.set("available", false).set("reason", "no_download_slots");
    CHECK(problem(none, "{}") == "This server does not prepare downloads.");
}

TEST_CASE("a change brings what follows from it and leaves the preset")
{
    Json form = changed(choices(), R"({"videoCodec": "hevc", "keepHdr": true})");
    CHECK(form["keepHdr"] == Json(true));
    form.set("presetId", "p-1");
    form = changed(choices(), R"({"videoCodec": "h264"})", form);
    CHECK(form["keepHdr"] == Json(false));
    CHECK(form["presetId"] == Json(""));

}

TEST_CASE("a file carries several text subtitles and has at most one track in its picture")
{
    const auto selected = [](const Json &form) {
        const Json selection = describeDownloadForm(choices(), form)["selection"];
        return Json::array({selection["subtitles"], selection["burnInSubtitle"]});
    };
    // The title's default track comes first, and the player shows it by itself.
    Json form = changed(choices(), R"({"subtitles": ["x1", "s4", "s5"]})");
    CHECK(selected(form) == json(R"([["s5", "s4", "x1"], null])"));

    form = changed(choices(), R"({"burnInSubtitle": "s6"})", form);
    CHECK(selected(form) == json(R"([["s5", "s4", "x1"], "s6"])"));

    SUBCASE("a text track that is burned in is not carried as well")
    {
        form = changed(choices(), R"({"burnInSubtitle": "s4"})", form);
        CHECK(selected(form) == json(R"([["s5", "x1"], "s4"])"));
        form = changed(choices(), R"({"subtitles": ["s5", "x1", "s4"]})", form);
        CHECK(selected(form) == json(R"([["s5", "s4", "x1"], null])"));
    }
    SUBCASE("an image track is never carried")
    {
        form = changed(choices(), R"({"subtitles": ["s7", "s5"]})", form);
        CHECK(selected(form) == json(R"([["s5"], "s6"])"));
    }
    SUBCASE("the original takes neither choice")
    {
        form = changed(choices(), R"({"original": true})", form);
        CHECK(describeDownloadForm(choices(), form)["selection"] == json(R"({"original": true})"));
    }
}

TEST_CASE("tracks that the video no longer has are not asked for")
{
    const Json form = changed(choices(), R"({"audioStreams": [1, 2], "subtitles": ["s4", "s5"], "burnInSubtitle": "s6"})");
    Json fewer = choices();
    fewer.set("audioTracks", Json::array({choices()["audioTracks"].at(1)})).set("subtitleTracks", Json::array({choices()["subtitleTracks"].at(0)}));
    const Json described = describeDownloadForm(fewer, form);
    CHECK(described["selection"]["audioStreams"] == json("[2]"));
    CHECK(described["selection"]["subtitles"] == json(R"(["s4"])"));
    CHECK(described["selection"]["burnInSubtitle"].isNull());
    CHECK(described["form"]["burnInSubtitle"] == Json(""));
}

TEST_CASE("a video without an audio track is converted without one")
{
    Json silent = choices();
    silent.set("audioTracks", Json::array());
    const Json form = describeDownloadForm(silent, newDownloadForm(silent));
    CHECK(form["problem"] == Json(""));
    CHECK(form["selection"]["audioStreams"] == Json::array());
    CHECK(form["presetChoices"]["audioLanguages"] == Json::array());
}

TEST_CASE("an Original that the device cannot play says why")
{
    Json offered = choices();
    offered.set("original", Json::object({{"available", false}, {"reason", "dolby_vision_profile"}}));
    const Json form = describeDownloadForm(offered, newDownloadForm(offered));
    CHECK_FALSE(form["originalAvailable"].boolean());
    CHECK(form["originalNote"] == Json("This device or this server does not support the title’s Dolby Vision format"));
}

TEST_CASE("a rate that the video does not allow says why")
{
    Json offered = choices();
    Json &modes = offered.member("codecs").mutableItems().at(0).member("rateModes");
    modes.mutableItems().at(1).set("available", false).set("reason", "duration_unknown");
    CHECK(describeDownloadForm(offered, newDownloadForm(offered))["rateModesNotes"]
          == json(R"(["Average bitrate: This choice needs the length of the video, which is unknown"])"));
}

TEST_CASE("a preset holds languages and not tracks")
{
    CHECK(described(R"({"audioStreams": [2, 1], "burnInSubtitle": "s6"})")["presetChoices"] == json(R"({"resolution": "1080p", "videoCodec": "h264",
        "rateMode": "quality", "rateValue": 3, "audioLanguages": ["en", "de"], "subtitleLanguage": "de", "burnInSubtitles": true, "keepHdr": false})"));
    const auto subtitleOf = [](const char *change) {
        const Json preset = described(change)["presetChoices"];
        return Json::array({preset["subtitleLanguage"], preset["burnInSubtitles"]});
    };
    CHECK(subtitleOf(R"({"subtitles": ["x1", "s5"]})") == json(R"(["en", false])"));
    CHECK(subtitleOf(R"({"subtitles": ["s5"], "burnInSubtitle": "s7"})") == json(R"(["fr", true])"));
    CHECK(subtitleOf("{}") == json("[null, false]"));
}

TEST_CASE("a preset fills the form with what the video and the member's limit allow")
{
    const auto preset = [](const char *resolution, const char *more = "{}") {
        Json wanted = json(R"({"videoCodec": "hevc", "rateMode": "bitrate", "rateValue": 2500000, "audioLanguages": ["de", "fr"],
                               "subtitleLanguage": "de", "burnInSubtitles": true, "keepHdr": true})");
        wanted.set("resolution", resolution);
        const Json changes = json(more);
        for (const auto &[name, value] : changes.members()) wanted.set(name, value);
        return Json::object({{"id", "p-1"}, {"choices", wanted}});
    };
    const auto applied = [&](const Json &offered, const Json &chosen) { return presetDownloadForm(offered, newDownloadForm(offered), chosen); };

    const Json form = applied(choices(), preset("4K"));
    CHECK(form["presetId"] == Json("p-1"));
    CHECK(form["resolution"] == Json("1080p"));
    CHECK(form["bitrateText"] == Json("2.5"));
    CHECK(form["audioStreams"] == json("[2]"));
    CHECK(form["subtitles"] == Json::array());
    CHECK(form["burnInSubtitle"] == Json("s6"));
    CHECK(form["keepHdr"] == Json(true));

    CHECK(applied(choices(), preset("720p"))["resolution"] == Json("720p"));
    CHECK(applied(refusing("resolutions", 3, "user_cap"), preset("1080p"))["resolution"] == Json("720p"));
    CHECK(applied(choices(), preset("8K"))["resolution"] == Json("1080p"));
    CHECK(applied(choices(), preset("source"))["resolution"] == Json("source"));

    const Json other = applied(choices(), preset("720p", R"({"videoCodec": "h264", "rateMode": "size", "rateValue": 2147483648, "audioLanguages": ["fr"], "subtitleLanguage": null})"));
    CHECK(other["sizeText"] == Json("2"));
    CHECK(other["audioStreams"] == json("[1]"));
    CHECK(other["subtitles"] == Json::array());
    CHECK(other["burnInSubtitle"] == Json(""));

    const auto tracksFor = [&](const char *more) {
        const Json filled = applied(choices(), preset("720p", more));
        return Json::array({filled["audioStreams"], filled["subtitles"], filled["burnInSubtitle"]});
    };
    // The preset's order decides which track plays first, and a language has several codes.
    CHECK(tracksFor(R"({"audioLanguages": ["ger", "eng"], "subtitleLanguage": "eng", "burnInSubtitles": false})") == json(R"([[2, 1], ["s5"], ""])"));
    CHECK(tracksFor(R"({"audioLanguages": ["en", "eng"], "subtitleLanguage": "de", "burnInSubtitles": false})") == json(R"([[1], ["x1"], ""])"));
    CHECK(tracksFor(R"({"subtitleLanguage": "fr", "burnInSubtitles": false})") == json(R"([[2], [], ""])"));
    CHECK(tracksFor(R"({"subtitleLanguage": "sv"})") == json(R"([[2], [], ""])"));
}

TEST_CASE("a preset leaves a source its own frame when that is not above the preset's tier")
{
    const auto resolutionFor = [](std::int64_t width, std::int64_t height, const char *wanted) {
        Json offered = choices();
        offered.member("resolutions").mutableItems().at(0).set("width", width).set("height", height);
        const Json wishes = Json::object({{"resolution", wanted}, {"videoCodec", "h264"}, {"rateMode", "quality"}, {"rateValue", 3}});
        return presetDownloadForm(offered, newDownloadForm(offered), Json::object({{"id", "p-1"}, {"choices", wishes}}))["resolution"].string();
    };
    // 2048 × 858 has fewer pixels than 1920 × 1080, though the server can also make a 1080p file of it.
    CHECK(resolutionFor(2048, 858, "1080p") == "source");
    CHECK(resolutionFor(2048, 858, "720p") == "720p");
    CHECK(resolutionFor(1920, 1080, "1080p") == "1080p");
    // The server's margin above a tier.
    CHECK(resolutionFor(2048, 1152, "1080p") == "source");
    CHECK(resolutionFor(2560, 1440, "1080p") == "1080p");
}

TEST_CASE("a preset that keeps HDR says when the server cannot, and lets go of it for a source without it")
{
    const Json preset = json(R"({"id": "p-1", "choices": {"resolution": "1080p", "videoCodec": "h264", "rateMode": "quality", "rateValue": 3, "keepHdr": true}})");
    Json form = presetDownloadForm(choices(), newDownloadForm(choices()), preset);
    const Json refused = describeDownloadForm(choices(), form);
    CHECK(refused["problem"] == Json("Turn off HDR or choose another video codec."));
    CHECK(refused["hdrNote"] == Json("This server cannot encode this choice"));
    // Otherwise nobody could turn it off.
    CHECK(refused["hdrAvailable"] == Json(true));

    Json sdr = choices();
    sdr.member("codecs").mutableItems().at(0).member("hdr").set("reason", "above_source");
    form = presetDownloadForm(sdr, newDownloadForm(sdr), preset);
    CHECK(form["keepHdr"] == Json(false));
    CHECK(describeDownloadForm(sdr, form)["problem"] == Json(""));
}
