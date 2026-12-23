#include "baander/client/members/watch_together_reporter.h"

#include "baander/client/base/url.h"

#include <algorithm>
#include <cmath>
#include <utility>

namespace baander::client {

void WatchTogetherReporter::watch(WatchedTitle title)
{
    title_ = std::move(title);
    creditsReported_ = false;
}

std::vector<std::string> WatchTogetherReporter::recipients() const
{
    std::vector<std::string> members = group_.credited(title_.titleKind);
    std::erase_if(members, [this](const std::string &member) {
        return member == group_.starter() || std::ranges::contains(excluded_, member);
    });
    return members;
}

void WatchTogetherReporter::mirror(const ProgressReport &report)
{
    Json body = report.body;
    // It names the playback that the starter's account began.
    body.remove("sourceGeneration");
    const std::string path = progressPath(report.videoId);
    for (const std::string &member : recipients()) sender_(member, path, body);
}

void WatchTogetherReporter::reportCredits(double position, WallTime at)
{
    if (title_.titleKind != "episode" || !std::isfinite(position) || position < 0) return;
    if (!group_.isActive() || std::exchange(creditsReported_, true)) return;
    const std::string path = "/api/activity/videos/" + percentEncoded(title_.videoId) + "/credits";
    const Json body = Json::object({{"episodeId", title_.titleId}, {"positionSeconds", position}, {"reportedAt", isoTime(at)}});
    for (const std::string &member : recipients()) sender_(member, path, body);
}

} // namespace baander::client
