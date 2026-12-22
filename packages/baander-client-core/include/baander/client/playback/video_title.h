#pragma once

#include "baander/client/base/json.h"

#include <string>

namespace baander::client {

struct VideoTitle
{
    /** Empty when the server has no title for it, as for an extra. */
    std::string name;
    /** Seconds; 0 when unknown. */
    double duration = 0;
    /** The film's poster or the episode's still; empty without one. */
    std::string artworkUrl;

    friend bool operator==(const VideoTitle &, const VideoTitle &) = default;
};

/** Where to read the title of the video that playback media (`publicId`, `viewing`) names; empty when it has none. */
std::string videoTitlePath(const Json &media);
/** What to call the video, from the answer at that path. */
VideoTitle videoTitleFrom(const Json &media, const Json &answer);

} // namespace baander::client
