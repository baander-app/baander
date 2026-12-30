#include "baander/client/media/playback_information.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/text.h"

#include <utility>

namespace baander::client {

namespace {

std::optional<QualityChoice> readQuality(const Json &json)
{
    const std::string id = json["id"].string();
    if (id.empty()) return std::nullopt;
    return QualityChoice{
        .id = id,
        .label = json["label"].maybeString().value_or(id),
        .width = intOf(json["width"]),
        .height = intOf(json["height"]),
    };
}

std::optional<AudioTrack> readAudioTrack(const Json &json)
{
    AudioTrack track{
        .key = json["key"].string(),
        .index = maybeInt(json["index"]),
        .language = json["language"].string(),
        .title = json["title"].string(),
        .codec = json["codec"].string(),
        .channels = intOf(json["channels"]),
        .isDefault = json["isDefault"].boolean(),
        .isCommentary = json["isCommentary"].boolean(),
    };
    return track.key.empty() ? std::nullopt : std::optional(std::move(track));
}

std::optional<SubtitleTrack> readSubtitleTrack(const Json &json)
{
    SubtitleTrack track{
        .key = json["key"].string(),
        .sourceKind = json["sourceKind"].string(),
        .listingRevision = json["listingRevision"].string(),
        .fontKeys = readItems(json["fontKeys"], [](const Json &key) { return key.maybeString(); }),
        .index = maybeInt(json["index"]),
        .language = json["language"].string(),
        .title = json["title"].string(),
        .codec = json["codec"].string(),
        .isDefault = json["isDefault"].boolean(),
        .isForced = json["isForced"].boolean(),
        .isSdh = json["isSdh"].boolean(),
        .isText = json["isText"].boolean(true),
    };
    return track.key.empty() ? std::nullopt : std::optional(std::move(track));
}

std::optional<Chapter> readChapter(const Json &json)
{
    const double start = json["start"].number();
    return Chapter{.start = start, .end = json["end"].number(start), .title = json["title"].string()};
}

std::optional<TimelinePreview> readPreview(const Json &json)
{
    const TimelinePreview preview{
        .interval = json["interval"].number(),
        .width = intOf(json["width"]),
        .height = intOf(json["height"]),
        .columns = intOf(json["columns"]),
        .count = intOf(json["count"]),
    };
    const bool hasFrames = preview.interval > 0 && preview.width > 0 && preview.height > 0 && preview.columns > 0
        && preview.count > 0;
    return json["state"].string() == "ready" && hasFrames ? std::optional(preview) : std::nullopt;
}

/** The text without the spaces around it, and nothing for `und`, with which a file says that nobody stated the language. */
std::string stated(const std::string &text)
{
    std::string result(trimmed(text));
    return uppered(result) == "UND" ? std::string() : result;
}

std::string label(const std::string &title, const std::string &language, std::vector<std::string> details)
{
    std::string name = stated(title);
    std::string code = uppered(stated(language));
    if (name.empty()) name = std::exchange(code, {});
    if (name.empty()) name = "Unknown language";
    if (!code.empty() && code != uppered(name)) details.insert(details.begin(), std::move(code));
    details.insert(details.begin(), std::move(name));
    return join(details, " · ");
}

} // namespace

std::optional<PlaybackInformation> readPlaybackInformation(const Json &answer)
{
    const Json &data = answer["data"];
    if (!data["audioTracks"].isArray() || !data["subtitleTracks"].isArray()) return std::nullopt;
    return PlaybackInformation{
        .qualityChoices = readItems(data["qualityChoices"], readQuality),
        .audioTracks = readItems(data["audioTracks"], readAudioTrack),
        .subtitleTracks = readItems(data["subtitleTracks"], readSubtitleTrack),
        .chapters = readItems(data["chapters"], readChapter),
        .preview = readPreview(data["preview"]),
    };
}

std::string audioTrackLabel(const AudioTrack &track)
{
    std::vector<std::string> details;
    if (!track.codec.empty()) details.push_back(uppered(track.codec));
    if (track.channels > 0) details.push_back(std::to_string(track.channels) + " ch");
    if (track.isCommentary) details.emplace_back("Commentary");
    return label(track.title, track.language, std::move(details));
}

std::string subtitleTrackLabel(const SubtitleTrack &track)
{
    std::vector<std::string> details;
    if (track.isForced) details.emplace_back("Forced");
    if (track.isSdh) details.emplace_back("SDH");
    return label(track.title, track.language, std::move(details));
}

bool isSidecarSubtitleKey(std::string_view key)
{
    return key.size() == 33 && key.front() == 'x' && key.find_first_not_of("0123456789abcdef", 1) == std::string_view::npos;
}

} // namespace baander::client
