#pragma once

#include <string>
#include <vector>

namespace baander::client {

struct SubtitleFont
{
    std::string key;
    std::string bytes;
    std::string mimeType;

    friend bool operator==(const SubtitleFont &, const SubtitleFont &) = default;
};

/** A subtitle that is no part of the video's file, with the name and the fonts to show it with. */
struct SubtitleFile
{
    std::string bytes;
    /** `vtt` or `ass` */
    std::string format;
    std::string title;
    std::string language;
    std::vector<SubtitleFont> fonts;

    friend bool operator==(const SubtitleFile &, const SubtitleFile &) = default;
};

} // namespace baander::client
