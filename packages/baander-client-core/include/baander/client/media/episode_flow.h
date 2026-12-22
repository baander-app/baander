#pragma once

#include "baander/client/base/json.h"
#include "baander/client/media/viewing.h"

#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** The intro of an episode, in seconds of its video. */
struct IntroSegment
{
    std::string episodePublicId;
    double start = 0;
    double end = 0;

    friend bool operator==(const IntroSegment &, const IntroSegment &) = default;
};

/** What plays after an episode. A video that holds several episodes continues with the next one in it. */
struct EpisodeSuccessor
{
    std::string sourceEpisodeId;
    std::string sourceVideoId;
    std::optional<double> creditsStartSeconds;
    std::optional<ViewingItem> successor;
    /** Where the successor starts when it is in the same video. */
    std::optional<double> successorStartSeconds;
    /** What follows once the whole video has played. */
    std::optional<ViewingItem> fileEndSuccessor;
};

std::vector<IntroSegment> readIntroSegments(const Json &answer);
std::optional<EpisodeSuccessor> readEpisodeSuccessor(const Json &answer);
/** A setting of the member that is on or off, from the answer of `/api/user/settings`. */
std::optional<bool> readUserSwitch(const Json &answer, std::string_view key);

} // namespace baander::client
