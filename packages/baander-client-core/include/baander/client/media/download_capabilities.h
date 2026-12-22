#pragma once

#include "baander/client/base/json.h"
#include "baander/client/media/delivery.h"

#include <string>
#include <vector>

namespace baander::client {

struct DownloadDisplay
{
    /** The longest side of the largest screen, in device pixels and in device-independent ones. */
    int longestPixels = 0;
    int longestPoints = 0;
    /** False when the player neither shows HDR nor reshapes Dolby Vision, whatever the screen can. */
    bool nativeOutput = true;
    bool hdr = false;
};

/** The `device` of a download request: what the player reads, limited to the codecs its decoders have. */
Json downloadCapabilities(const DestinationCapabilities &player, const std::vector<std::string> &decoders,
                          const DownloadDisplay &display);

} // namespace baander::client
