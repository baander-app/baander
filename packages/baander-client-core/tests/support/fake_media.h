#pragma once

#include "support/fake_playback_server.h"

#include <chrono>
#include <map>
#include <optional>
#include <set>
#include <string>
#include <utility>
#include <vector>

namespace baander::client::test {

/** What a server answers about the songs, videos and stations that a device plays. */
struct FakeMedia
{
    /** What the server knows of the tracks of a video, by its id. */
    std::map<std::string, Json> information;
    /** The answers by path, in place of the usual ones. */
    std::map<std::string, FakePlaybackServer::Reply> data;
    std::vector<Json> deliveries;
    /** Why this device cannot play what it asks for, empty when it can. */
    std::string incompatibility;
    /** What that is about; empty for everything. */
    std::set<std::string> incompatibleIds;

    std::optional<FakePlaybackServer::Reply> answer(WallTime now, const FakePlaybackServer::Request &request)
    {
        const auto good = [](Json body) { return FakePlaybackServer::Reply{.status = 200, .body = std::move(body)}; };
        if (const auto found = data.find(request.path); found != data.end()) return found->second;
        if (request.path == "/api/stream/delivery") {
            deliveries.push_back(request.body);
            const bool plays = !incompatibleIds.empty() && !incompatibleIds.contains(request.body["id"].string());
            if (!incompatibility.empty() && !plays) {
                return good(Json::object({{"requestId", request.body["requestId"]}, {"kind", "incompatible"}, {"reason", incompatibility}}));
            }
            const auto expires = std::chrono::duration_cast<seconds>((now + std::chrono::hours(6)).time_since_epoch()).count();
            return good(Json::object({
                {"requestId", request.body["requestId"]}, {"kind", "original"},
                {"url", "https://media.baander.app/original?exp=" + std::to_string(expires) + "&of=/" + request.body["id"].string()}}));
        }
        if (request.path.starts_with("/api/videos/") && request.path.ends_with("/playback-information")) {
            Json known = Json::object({{"audioTracks", Json::array()}, {"subtitleTracks", Json::array()}});
            const auto found = information.find(request.path.substr(12, request.path.rfind('/') - 12));
            if (found != information.end()) {
                for (const auto &[name, value] : found->second.members()) known.set(name, value);
            }
            return good(Json::object({{"data", std::move(known)}}));
        }
        if (request.path == "/api/activity/play") return FakePlaybackServer::Reply{.status = 201, .body = Json::object({{"data", Json::object()}})};
        if (request.path.starts_with("/api/radio/")) return good(Json::object());
        return std::nullopt;
    }
};

} // namespace baander::client::test
