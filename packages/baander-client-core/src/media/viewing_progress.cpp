#include "baander/client/media/viewing_progress.h"

#include "baander/client/base/url.h"

#include <utility>

namespace baander::client {

ProgressReport WatchedTitle::report(std::string_view action, double positionSeconds, WallTime at) const
{
    Json body = Json::object({
        {"titleKind", titleKind},
        {"titleId", titleId},
        {"positionSeconds", positionSeconds},
        {"action", action},
        {"reportedAt", isoTime(at)},
    });
    if (!sourceGeneration.empty()) body.set("sourceGeneration", sourceGeneration);
    return {.videoId = videoId, .body = std::move(body)};
}

std::string progressPath(std::string_view videoId)
{
    return "/api/activity/videos/" + percentEncoded(videoId) + "/progress";
}

ApiRequest progressRequest(const ProgressReport &report)
{
    return jsonRequest("POST", progressPath(report.videoId), report.body);
}

bool settlesReport(const ApiAnswer &answer)
{
    const int status = answer.status;
    if (status == 401 || status == 408 || status == 429 || refusesProof(answer) || !answer.isFromBaander()) return false;
    return (status >= 200 && status < 300) || (status >= 400 && status < 500);
}

void sendProgress(ApiClient *api, const ProgressReport &report, std::function<void(bool taken)> done)
{
    if (api == nullptr) return done(false);
    api->send(progressRequest(report), [done = std::move(done)](const ApiAnswer &answer) { done(settlesReport(answer)); });
}

} // namespace baander::client
