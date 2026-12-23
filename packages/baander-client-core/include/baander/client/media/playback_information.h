#pragma once

#include "baander/client/base/json.h"

#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

struct QualityChoice
{
    std::string id;
    std::string label;
    int width = 0;
    int height = 0;

    friend bool operator==(const QualityChoice &, const QualityChoice &) = default;
};

struct AudioTrack
{
    std::string key;
    /** The FFmpeg stream index in the file. */
    std::optional<int> index;
    std::string language;
    std::string title;
    std::string codec;
    int channels = 0;
    bool isDefault = false;
    bool isCommentary = false;

    friend bool operator==(const AudioTrack &, const AudioTrack &) = default;
};

struct SubtitleTrack
{
    std::string key;
    /** `embedded` in the video's file, or `sidecar`. */
    std::string sourceKind;
    std::string listingRevision;
    std::vector<std::string> fontKeys;
    std::optional<int> index;
    std::string language;
    std::string title;
    std::string codec;
    bool isDefault = false;
    bool isForced = false;
    bool isSdh = false;
    bool isText = true;

    friend bool operator==(const SubtitleTrack &, const SubtitleTrack &) = default;
};

struct Chapter
{
    double start = 0;
    double end = 0;
    std::string title;

    friend bool operator==(const Chapter &, const Chapter &) = default;
};

/** A sheet of video frames, one every `interval` seconds, in rows of `columns` cells of equal size. */
struct TimelinePreview
{
    double interval = 0;
    int width = 0;
    int height = 0;
    int columns = 0;
    int count = 0;

    friend bool operator==(const TimelinePreview &, const TimelinePreview &) = default;
};

/** What there is to choose from before and while a video plays. */
struct PlaybackInformation
{
    std::vector<QualityChoice> qualityChoices;
    std::vector<AudioTrack> audioTracks;
    std::vector<SubtitleTrack> subtitleTracks;
    std::vector<Chapter> chapters;
    /** Empty until the server has made the sheet. */
    std::optional<TimelinePreview> preview;
};

/** Reads the answer of `/api/videos/{id}/playback-information`. */
std::optional<PlaybackInformation> readPlaybackInformation(const Json &answer);

/** `Director’s comments · ENG · AAC · 6 ch`; without a title it begins with the language, and with neither with the key. */
std::string audioTrackLabel(const AudioTrack &track);
/** `Signs · ENG · Forced · SDH` */
std::string subtitleTrackLabel(const SubtitleTrack &track);

/** Whether a subtitle's key names a file next to the video: `x` and 32 hexadecimal digits. */
bool isSidecarSubtitleKey(std::string_view key);

} // namespace baander::client
