#include "baander/client/media/viewing_progress.h"

#include "baander/client/base/url.h"

#include <algorithm>
#include <cmath>
#include <utility>

namespace baander::client {

ProgressReport progressReport(const WatchedTitle &title, std::string_view action, double positionSeconds, WallTime at)
{
    Json body = Json::object({
        {"titleKind", title.titleKind},
        {"titleId", title.titleId},
        {"positionSeconds", positionSeconds},
        {"action", action},
        {"reportedAt", isoTime(at)},
    });
    if (!title.sourceGeneration.empty()) body.set("sourceGeneration", title.sourceGeneration);
    return {.videoId = title.videoId, .body = std::move(body)};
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

void ViewingProgress::watch(WatchedTitle title)
{
    title_ = std::move(title);
    lastTick_.reset();
    wasPlaying_ = false;
    played_ = {};
}

void ViewingProgress::setOnline(bool online)
{
    online_ = online;
    flush();
}

void ViewingProgress::tick(double positionSeconds, bool playing, WallTime now)
{
    if (lastTick_ && wasPlaying_ && playing) played_ += std::max(milliseconds(0), now - *lastTick_);
    lastTick_ = now;
    wasPlaying_ = playing;
    if (playing && played_ >= kInterval) report("progress", positionSeconds, now);
}

void ViewingProgress::report(std::string_view action, double positionSeconds, WallTime now)
{
    if (title_.videoId.empty() || !std::isfinite(positionSeconds) || positionSeconds < 0) return;
    played_ = {};
    // The server drops a report that has the same time as the one before it.
    if (lastReport_) now = std::max(now, *lastReport_ + milliseconds(1));
    lastReport_ = now;
    const ProgressReport report = progressReport(title_, action, positionSeconds, now);
    pending_.push_back(report);
    // A listener may destroy this.
    auto send = scope_.callback([this] { flush(); });
    reported(report);
    send();
}

void ViewingProgress::flush()
{
    if (!online_ || sending_ != 0 || pending_.empty()) return;
    sending_ = ++lastSent_;
    const ProgressReport report = pending_.front();
    sender_(report, scope_.callback([this, id = sending_](bool taken) { answered(id, taken); }));
}

void ViewingProgress::answered(std::uint64_t id, bool taken)
{
    if (id != sending_) return;
    sending_ = 0;
    if (!taken) return;
    pending_.pop_front();
    // A sender that answers at once would otherwise send the whole queue inside one call.
    scope_.post(loop_, [this] { flush(); });
}

void ViewingProgress::discardPending()
{
    pending_.clear();
    sending_ = 0;
}

} // namespace baander::client
