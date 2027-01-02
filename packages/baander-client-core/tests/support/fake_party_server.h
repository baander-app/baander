#pragma once

#include "support/fake_playback_server.h"

#include <algorithm>
#include <chrono>
#include <functional>
#include <optional>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace baander::client::test {

/**
 * One party as the server keeps it, on the sockets and requests of a FakePlaybackServer: its timeline,
 * and the entry of the member under test with the device that plays for them and that device's lease. A
 * member without control who plays, pauses or seeks steps out.
 */
class FakePartyServer
{
    using Reply = FakePlaybackServer::Reply;

public:
    struct Item
    {
        std::string id;
        std::string mediaId;
        std::string title;
        double duration = 200;
    };

    static constexpr const char *kUser = "memberBo0000000000001";
    static constexpr const char *kHost = "hostAnna0000000000001";
    /** How long a device plays for its member without a report. */
    static constexpr seconds kLease{60};

    explicit FakePartyServer(Loop &loop, FakePlaybackServer &playbackServer, std::string partyKind = "jam")
        : server(playbackServer)
        , kind(std::move(partyKind))
        , loop_(loop)
    {
        server.heard = [this](const Json &message, const auto &reply) { receive(message, reply); };
        goOnline();
    }

    /** No request gets an answer, and the sockets close. */
    void goOffline()
    {
        server.intercept = [](const FakePlaybackServer::Request &) { return Reply{.status = 0, .body = {}, .error = HttpError::Unreachable}; };
        server.dropSockets();
    }

    void goOnline()
    {
        server.intercept = [this](const FakePlaybackServer::Request &request) { return answer(request); };
    }

    FakePlaybackServer &server;

    std::string id = "partyFriday0000000001";
    std::string kind;
    std::string host = kHost;
    bool controlShared = false;
    std::string playbackState = "paused";
    double anchorPosition = 0;
    std::optional<WallTime> anchorAt;
    std::optional<Item> item;
    std::vector<Item> queue;
    int revision = 1;
    /** What the server's clock is ahead of the device's. */
    milliseconds ahead = std::chrono::hours(24);

    /** The member under test: whether they take part, what plays for them, and how. */
    bool takesPart = true;
    std::string followDevice;
    std::string memberState = "following";

    /** Party requests over HTTP are answered with 503. */
    bool down = false;
    /** The items that were added to the queue. */
    std::vector<Json> added;

    WallTime now() const { return loop_.wallNow() + ahead; }

    Json state() const
    {
        const auto textOrNull = [](const std::string &text) { return text.empty() ? Json() : Json(text); };
        Json entries = Json::array();
        for (const Item &queued : queue) {
            entries.append(Json::object({{"publicId", queued.id}, {"mediaId", queued.mediaId}, {"title", queued.title}, {"subtitle", "ABBA"}}));
        }
        Json current;
        if (item) {
            current = Json::object({{"publicId", item->id}, {"mediaKind", kind == "jam" ? "song" : "video"},
                                    {"mediaId", item->mediaId}, {"duration", item->duration}});
        }
        return Json::object({
            {"publicId", id},
            {"kind", kind},
            {"hostUserId", host},
            {"revision", revision},
            {"controlShared", controlShared},
            {"playbackState", playbackState},
            {"anchorPosition", anchorPosition},
            {"anchorAt", anchorAt ? Json(isoTime(*anchorAt)) : Json()},
            {"serverTime", isoTime(now())},
            {"currentItem", std::move(current)},
            {"members", Json::array({
                Json::object({{"userId", kHost}, {"role", "host"}, {"state", "following"}, {"followDevice", Json()}}),
                Json::object({{"userId", kUser}, {"role", "member"}, {"state", memberState}, {"followDevice", textOrNull(followDevice)}}),
            })},
            {"queue", std::move(entries)},
        });
    }

    void setItem(const Item &next)
    {
        item = next;
        queue = {next};
        anchorPosition = 0;
        anchorAt = now();
    }

    /** What the host does from another device; the new state goes to the room. */
    void play(double position) { move("playing", position); }
    void pause(double position) { move("paused", position); }

    void push()
    {
        ++revision;
        pushState(state());
    }

    void pushState(const Json &party)
    {
        server.broadcast(Json::object({{"type", "party.state"}, {"sessionId", id}, {"party", party}}));
    }

    void notice(std::string_view name, std::string_view party = {})
    {
        server.broadcast(Json::object({{"type", "party.notice"}, {"sessionId", party.empty() ? Json(id) : Json(party)}, {"notice", name}}));
    }

    /** The server ends the lease of a device that has not reported for a minute. */
    void endStaleLease()
    {
        if (followDevice.empty() || now() <= leaseUntil_) return;
        followDevice.clear();
        memberState = "away";
        push();
    }

    std::vector<Json> heard(std::string_view type) const { return server.said(type); }

    Json last(std::string_view type) const
    {
        const std::vector<Json> all = heard(type);
        return all.empty() ? Json() : all.back();
    }

    /** Whether a `party.join` gets its answer. */
    bool answersJoins = true;

    /** The requests about parties, such as `GET /api/party/sessions/`. */
    std::vector<std::string> asked() const
    {
        std::vector<std::string> result;
        for (const FakePlaybackServer::Request &request : server.requests) {
            if (request.path.starts_with("/api/party/")) result.push_back(request.method + ' ' + request.path);
        }
        return result;
    }

private:
    void move(std::string state, double position)
    {
        playbackState = std::move(state);
        anchorPosition = position;
        anchorAt = now();
        push();
    }

    void follow(const std::string &device)
    {
        followDevice = device;
        leaseUntil_ = now() + kLease;
    }

    void receive(const Json &message, const std::function<void(const Json &)> &reply)
    {
        const std::string type = message["type"].string();
        if (type == "party.time") {
            return reply(Json::object({{"type", type}, {"clientTime", message["clientTime"]}, {"serverTime", isoTime(now())}}));
        }
        if (message["sessionId"].string() != id) return;
        const std::string device = message["deviceId"].string();
        if (type == "party.join") {
            if (!answersJoins) return;
            reply(Json::object({{"type", "party.joined"}, {"sessionId", id}, {"role", host == kUser ? "host" : "member"}}));
            if (device.empty()) return;
            follow(device);
            memberState = "following";
            push();
        } else if (type == "party.leave") {
            takesPart = false;
            followDevice.clear();
        } else if (type == "party.step" || type == "party.return") {
            memberState = type == "party.step" ? "stepped_out" : "following";
            push();
        } else if (type == "party.report") {
            if (followDevice.empty() || device == followDevice) follow(device);
        } else if (type == "party.command") {
            steer(message);
        }
    }

    void steer(const Json &command)
    {
        const std::string action = command["action"].string();
        if (host != kUser && !controlShared) {
            memberState = "stepped_out";
            push();
        } else if (action == "seek") {
            move(playbackState, command["position"].number());
        } else if (action == "play" || action == "pause") {
            const auto elapsed = playbackState == "playing" ? now() - *anchorAt : milliseconds(0);
            move(action == "play" ? "playing" : "paused", anchorPosition + std::chrono::duration<double>(elapsed).count());
        }
    }

    std::optional<Reply> answer(const FakePlaybackServer::Request &request)
    {
        constexpr std::string_view kRoot = "/api/party/sessions/";
        if (!request.path.starts_with("/api/party/")) return std::nullopt;
        const auto data = [](Json value) { return Reply{.status = 200, .body = Json::object({{"data", std::move(value)}})}; };
        if (down) return FakePlaybackServer::refusal(503, "Down.");
        if (request.path == kRoot) return data(takesPart ? Json::array({state()}) : Json::array());
        if (request.path == std::string(kRoot) + id) return data(state());
        if (request.path == std::string(kRoot) + id + "/leave") {
            takesPart = false;
            followDevice.clear();
            return data({});
        }
        if (request.path == std::string(kRoot) + id + "/queue") {
            added.push_back(request.body["item"]);
            return data(state());
        }
        return FakePlaybackServer::refusal(404, "Not found.");
    }

    Loop &loop_;
    WallTime leaseUntil_{};
};

} // namespace baander::client::test
