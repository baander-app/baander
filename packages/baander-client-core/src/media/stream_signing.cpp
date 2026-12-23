#include "baander/client/media/stream_signing.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/url.h"
#include "baander/client/media/signed_url.h"

#include <cmath>

namespace baander::client {

namespace {

Json requestBody(const StreamSignRequest &request)
{
    const char *manifest = request.transport == "dash" ? "/manifest.mpd" : "/master.m3u8";
    Json body = Json::object({
        {"path", "/api/transcode/" + percentEncoded(request.videoId) + manifest},
        {"requestId", request.requestId},
    });
    body.setPresent("audioStreamIndex", request.audioStreamIndex);
    body.setPresent("qualityTier", request.qualityTier);
    if (request.audioOffsetMs != 0) body.set("audioOffsetMs", request.audioOffsetMs);
    if (!request.selectedSubtitleKey.empty()) body.set("selectedSubtitleKey", request.selectedSubtitleKey);
    if (!request.selectedSubtitleRevision.empty()) body.set("selectedSubtitleRevision", request.selectedSubtitleRevision);
    if (request.subtitleOffsetMs != 0) body.set("subtitleOffsetMs", request.subtitleOffsetMs);
    if (!request.party.empty()) body.set("party", request.party);
    if (request.refresh) {
        body.set("refresh", true);
        body.set("jobIds", Json::Array(request.jobIds.begin(), request.jobIds.end()));
        if (!request.attachedSet.empty()) body.set("attachedSet", request.attachedSet);
    } else {
        body.set("position", std::isfinite(request.position) && request.position > 0 ? request.position : 0.0);
        body.set("status", request.paused ? "paused" : "running");
    }
    return body;
}

std::optional<SignedStream> readStream(const Json &answer)
{
    if (!answer.isObject()) return std::nullopt;
    SignedStream stream{
        .url = answer["url"].string(),
        .sessionId = answer["sessionId"].string(),
        .jobIds = readItems(answer["jobIds"], [](const Json &id) { return id.maybeString(); }),
        .duration = answer["duration"].number(),
        .startTime = answer["startTime"].maybeNumber(),
        .ready = answer["ready"].boolean(),
        .status = answer["status"].string(),
        .renditionSet = answer["renditionSet"].string(),
        .preparationStage = answer["preparationStage"].string(),
        .expiresAt = {},
    };
    if (!stream.url.empty() && !isWebAddress(stream.url)) return std::nullopt;
    const std::int64_t expires = answer["exp"].integer();
    stream.expiresAt = expires > 0 ? std::optional(WallTime(seconds(expires + 1))) : signedUrlExpiry(stream.url);
    return stream;
}

} // namespace

ApiClient::RequestId signStream(Loop &loop, ApiClient &api, const StreamSignRequest &request,
                                std::function<void(const std::expected<SignedStream, SignRefusal> &)> done)
{
    return api.send(jsonRequest("POST", "/api/stream/sign", requestBody(request)), [&loop, done = std::move(done)](const ApiAnswer &answer) {
        const Json &json = answer.json();
        if (answer.ok()) {
            if (const auto stream = readStream(json)) return done(*stream);
        }
        SignRefusal refusal{
            .failure = answer.ok() ? unreadable(answer, loop.wallNow()) : failureOf(answer, loop.wallNow()),
            .preparationStage = json["error"]["details"]["preparationStage"].string(),
        };
        // This answer has its error as a text and the reason next to it.
        if (refusal.failure.reason.empty()) refusal.failure.reason = json["reason"].string();
        done(std::unexpected(std::move(refusal)));
    });
}

} // namespace baander::client
