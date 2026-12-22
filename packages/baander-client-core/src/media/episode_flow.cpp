#include "baander/client/media/episode_flow.h"

#include "baander/client/api/fetch.h"

namespace baander::client {

std::vector<IntroSegment> readIntroSegments(const Json &answer)
{
    return readItems(answer["data"]["segments"], [](const Json &json) -> std::optional<IntroSegment> {
        const IntroSegment segment{
            .episodePublicId = json["episodePublicId"].string(),
            .start = json["start"].number(-1),
            .end = json["end"].number(),
        };
        const bool valid = json["type"].string() == "intro" && segment.start >= 0 && segment.end > segment.start;
        return valid ? std::optional(segment) : std::nullopt;
    });
}

std::optional<EpisodeSuccessor> readEpisodeSuccessor(const Json &answer)
{
    const Json &data = answer["data"];
    if (!data.contains("sourceEpisodeId")) return std::nullopt;
    return EpisodeSuccessor{
        .sourceEpisodeId = data["sourceEpisodeId"].string(),
        .sourceVideoId = data["sourceVideoId"].string(),
        .creditsStartSeconds = data["creditsStartSeconds"].maybeNumber(),
        .successor = readViewingItem(data["successor"]),
        .successorStartSeconds = data["successorStartSeconds"].maybeNumber(),
        .fileEndSuccessor = readViewingItem(data["fileEndSuccessor"]),
    };
}

std::optional<bool> readUserSwitch(const Json &answer, std::string_view key)
{
    for (const Json &setting : answer["data"].items()) {
        if (setting["key"].string() == key) return setting["value"].maybeBoolean();
    }
    return std::nullopt;
}

} // namespace baander::client
