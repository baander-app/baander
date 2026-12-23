#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"

#include <functional>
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
/** Reads the title, which is empty without a client and when the server has none. `done` does not come within the call. */
void readVideoTitle(Loop &loop, ApiClient *api, const Json &media, std::function<void(const VideoTitle &)> done);

} // namespace baander::client
