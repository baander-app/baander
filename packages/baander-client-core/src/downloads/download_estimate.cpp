#include "baander/client/downloads/download_estimate.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/url.h"
#include "baander/client/downloads/download_text.h"
#include "baander/client/library/media_facts.h"

#include <utility>

namespace baander::client {

namespace {

constexpr milliseconds kTypingPause{400};
constexpr milliseconds kPollInterval{1000};
constexpr const char *kNoEstimate = "The size could not be estimated.";

std::string textOf(const Json &estimate)
{
    const std::string state = estimate["state"].string();
    if (state == "ready") return "Estimated size: " + bytesText(estimate["estimatedBytes"].maybeInteger());
    if (state == "queued") return "Waiting for a slot… Position " + std::to_string(estimate["queuePosition"].integer(1));
    if (state == "running") return "Measuring sample encodes… " + std::to_string(estimate["progressPercent"].integer()) + '%';
    return "Estimating the size…";
}

std::string qualityText(const Json &quality)
{
    if (!quality.isObject()) return {};
    return dotted({
        "Quality score " + ratingText(quality["meanScore"].number()) + ", 5th percentile " + ratingText(quality["lowScore"].number()),
        std::to_string(quality["samples"].integer()) + " samples",
        quality["model"].string(),
        quality["basis"].string() == "sdr_approximation" ? "an SDR approximation of the HDR picture" : "",
    });
}

} // namespace

DownloadEstimate::DownloadEstimate(Loop &loop, ApiClient &api, const LocalDownloads &local, Json body)
    : loop_(loop), api_(api), local_(local), body_(std::move(body)), next_(loop, [this] { ask(); })
{
}

void DownloadEstimate::open()
{
    next_.start(kTypingPause);
}

void DownloadEstimate::retry()
{
    scope_.restart();
    estimate_ = {};
    failure_.reset();
    loading_ = true;
    next_.start(milliseconds(0));
    changed();
}

void DownloadEstimate::ask()
{
    if (estimate_.isNull()) return send(jsonRequest("POST", "/api/downloads/estimates", body_));
    send(getRequest("/api/downloads/estimates/" + percentEncoded(estimate_["id"].string())));
}

void DownloadEstimate::send(ApiRequest request)
{
    api_.send(std::move(request), scope_.callback([this](const ApiAnswer &answer) { answered(answer); }));
}

void DownloadEstimate::answered(const ApiAnswer &answer)
{
    const Json &estimate = answer.json()["data"];
    const std::string state = estimate["state"].string();
    if (answer.ok() && (state == "ready" || state == "queued" || state == "running")) {
        estimate_ = estimate;
        loading_ = state != "ready";
        if (loading_) next_.start(kPollInterval);
    } else {
        Failure failure = answer.ok() ? client::failure("estimate_failed", kNoEstimate) : failureOf(answer, loop_.wallNow());
        if (answer.ok()) failure.reason = estimate["reason"].string();
        failure_ = downloadFailure(std::move(failure), kNoEstimate);
        loading_ = false;
    }
    changed();
}

ResourceState DownloadEstimate::state() const
{
    ResourceState state;
    state.loading = loading_;
    state.failure = failure_;
    if (failure_) return state;
    state.value = Json::object({{"text", textOf(estimate_)}, {"estimatedBytes", {}}, {"qualityText", ""}, {"spaceText", ""}});
    if (loading_) return state;
    const auto size = estimate_["estimatedBytes"].maybeInteger();
    const auto free = local_.freeBytes();
    state.value.set("estimatedBytes", size).set("qualityText", qualityText(estimate_["quality"]));
    if (size && free && *size > *free) {
        state.value.set("spaceText", "This is larger than the free space in the downloads folder (" + bytesText(free) + ").");
    }
    return state;
}

} // namespace baander::client
