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
            {"key": "s-1", "language": "en", "title": "English", "default": true, "delivery": "soft"},
            {"key": "s-2", "language": "de", "title": null, "default": false, "delivery": "burn_in"}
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
        "bitrateText": "8", "sizeText": "2", "keepHdr": false, "audioStreams": [1], "subtitleKey": "", "burnIn": false, "presetId": ""})"));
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
    CHECK(form["subtitles"].at(0)["label"] == Json("None"));
    CHECK(form["subtitles"].at(1)["label"] == Json("en · English · default"));
    CHECK(form["subtitles"].at(2)["label"] == Json("de · burn in only"));

    CHECK(described(R"({"videoCodec": "hevc"})")["hdrNote"] == Json(""));
    CHECK(described(R"({"videoCodec": "av1"})")["hdrNote"] == Json("The source has no HDR"));
}

TEST_CASE("the choices become the selection to send")
{
    const Json form = changed(choices(), R"({"videoCodec": "h264", "resolution": "720p", "rateMode": "size", "sizeText": " 1,5 ", "audioStreams": [2, 1]})");
    CHECK(describeDownloadForm(choices(), form)["selection"] == json(R"({"original": false, "resolution": "720p", "videoCodec": "h264",
        "rateMode": "size", "rateValue": 1610612736, "audioStreams": [1, 2], "keepHdr": false})"));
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
    CHECK(problem(choices(), R"({"resolution": "4K"})") == "Choose another resolution.");
    CHECK(problem(choices(), R"({"videoCodec": "av1"})") == "Choose another video codec.");
    CHECK(problem(choices(), R"({"keepHdr": true})") == "Choose another video codec.");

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

    form = changed(choices(), R"({"subtitleKey": "s-2"})", form);
    CHECK(form["burnIn"] == Json(true));
    form = changed(choices(), R"({"subtitleKey": "s-1"})", form);
    CHECK(form["burnIn"] == Json(true));
    form = changed(choices(), R"({"subtitleKey": ""})", form);
    CHECK(form["burnIn"] == Json(false));
}

TEST_CASE("a preset holds languages and not tracks")
{
    CHECK(described(R"({"audioStreams": [2, 1], "subtitleKey": "s-2"})")["presetChoices"] == json(R"({"resolution": "1080p", "videoCodec": "h264",
        "rateMode": "quality", "rateValue": 3, "audioLanguages": ["en", "de"], "subtitleLanguage": "de", "burnInSubtitles": true, "keepHdr": false})"));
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
    CHECK(form["resolution"] == Json("source"));
    CHECK(form["bitrateText"] == Json("2.5"));
    CHECK(form["audioStreams"] == json("[2]"));
    CHECK(form["subtitleKey"] == Json("s-2"));
    CHECK(form["burnIn"] == Json(true));
    CHECK(form["keepHdr"] == Json(true));

    CHECK(applied(choices(), preset("720p"))["resolution"] == Json("720p"));
    CHECK(applied(refusing("resolutions", 3, "user_cap"), preset("1080p"))["resolution"] == Json("720p"));
    CHECK(applied(choices(), preset("8K"))["resolution"] == Json("source"));

    const Json other = applied(choices(), preset("720p", R"({"videoCodec": "h264", "rateMode": "size", "rateValue": 2147483648, "audioLanguages": ["fr"], "subtitleLanguage": null})"));
    CHECK(other["keepHdr"] == Json(false));
    CHECK(other["sizeText"] == Json("2"));
    CHECK(other["audioStreams"] == json("[1]"));
    CHECK(other["subtitleKey"] == Json(""));
}
