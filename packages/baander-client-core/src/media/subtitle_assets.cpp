#include "baander/client/media/subtitle_assets.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

const char *sentence(std::string_view code)
{
    if (code == "subtitle_unavailable") return "The selected subtitle is unavailable. Select another track.";
    if (code == kSubtitleChanged) return "The selected subtitle source changed. Select the track again.";
    if (code == "subtitle_timeout") return "Subtitle preparation timed out. Select the track to retry.";
    return "Subtitle preparation failed. Select the track to retry.";
}

bool isPreparing(const ApiAnswer &answer)
{
    return answer.status == 503 && answer.json()["error"]["details"]["reason"].string() == "subtitle_preparation_pending";
}

bool isFontKey(std::string_view key)
{
    return key.size() > 1 && key.front() == 'f' && key.find_first_not_of("0123456789", 1) == std::string_view::npos;
}

} // namespace

void SubtitleAssetLoader::setRetryPolicy(int attempts, milliseconds delay)
{
    attempts_ = attempts;
    retryDelay_ = delay;
}

void SubtitleAssetLoader::load(SubtitleAssetRequest request, Callback callback, std::function<void()> slow)
{
    cancel();
    request_ = std::move(request);
    callback_ = std::move(callback);
    slow_ = std::move(slow);
    assets_ = {};
    attempt_ = 0;
    preparing_ = 0;
    sign();
}

void SubtitleAssetLoader::cancel()
{
    scope_.restart();
    retry_.stop();
    callback_ = nullptr;
    slow_ = nullptr;
}

std::optional<SubtitleAssetLoader::Grant> SubtitleAssetLoader::readGrant(const Json &answer)
{
    Grant grant{
        .url = answer["url"].string(),
        .revision = answer["revision"].string(),
        .sourceRevision = answer["sourceRevision"].string(),
        .format = answer["format"].string(),
        .mimeType = answer["mimeType"].string(),
    };
    if (trimmed(grant.url).empty() || grant.revision.empty() || grant.sourceRevision.empty()) return std::nullopt;
    return grant;
}

void SubtitleAssetLoader::sign()
{
    ++attempt_;
    const std::string path = "/api/videos/" + percentEncoded(request_.videoId) + "/subtitle-assets/" + percentEncoded(wantedKey()) + "/sign";
    api_.send(jsonRequest("POST", Query().addPresent("party", request_.party).appendedTo(path), Json::object()),
              scope_.callback([this](const ApiAnswer &answer) { granted(answer); }));
}

void SubtitleAssetLoader::granted(const ApiAnswer &answer)
{
    if (answer.status == 404) return fail(expectsRevision() ? kSubtitleChanged : "subtitle_unavailable", answer.status);
    const auto grant = answer.ok() ? readGrant(answer.json()) : std::nullopt;
    if (!grant) return fail("subtitle_failed", answer.status);
    const bool changed = wantsFont() ? grant->sourceRevision != assets_.sourceRevision
                                     : !request_.revision.empty() && grant->revision != request_.revision;
    if (changed) return fail(kSubtitleChanged, answer.status);
    if (wantsFont() ? grant->format != "font" : grant->format != "vtt" && grant->format != "ass") {
        return fail("subtitle_failed", answer.status);
    }
    ApiRequest request = getRequest(grant->url);
    request.credentials = Credentials::None;
    api_.send(std::move(request), scope_.callback([this, grant = *grant](const ApiAnswer &file) { received(grant, file); }));
}

void SubtitleAssetLoader::received(const Grant &grant, const ApiAnswer &answer)
{
    if (answer.ok()) {
        if (wantsFont()) {
            assets_.fonts.push_back({.key = wantedKey(), .bytes = answer.body, .mimeType = grant.mimeType});
        } else {
            assets_ = {.bytes = answer.body, .format = grant.format, .revision = grant.revision, .sourceRevision = grant.sourceRevision, .fonts = {}};
        }
        return next();
    }
    if (isPreparing(answer)) return prepares();
    if (answer.status == 503) {
        if (attempt_ >= attempts_) return fail("subtitle_timeout", answer.status);
        return retry_.start(retryDelay_);
    }
    const bool gone = answer.status == 403 || answer.status == 404 || answer.status == 409 || answer.status == 410;
    fail(gone && expectsRevision() ? kSubtitleChanged : "subtitle_failed", answer.status);
}

void SubtitleAssetLoader::prepares()
{
    --attempt_;
    ++preparing_;
    // Asked every second at first, and every five once the wait is long.
    retry_.start(preparing_ <= attempts_ ? retryDelay_ : 5 * retryDelay_);
    if (preparing_ == kSlowAfter && slow_) std::exchange(slow_, nullptr)();
}

void SubtitleAssetLoader::next()
{
    if (assets_.format == "ass" && assets_.fonts.size() < request_.fontKeys.size()) {
        if (!isFontKey(wantedKey())) return fail(kSubtitleChanged, 0);
        attempt_ = 0;
        return sign();
    }
    std::exchange(callback_, nullptr)(std::move(assets_));
}

void SubtitleAssetLoader::fail(std::string_view code, int status)
{
    Failure failure;
    failure.message = sentence(code);
    failure.code = code;
    failure.status = status;
    failure.explained = true;
    std::exchange(callback_, nullptr)(std::unexpected(std::move(failure)));
}

} // namespace baander::client
