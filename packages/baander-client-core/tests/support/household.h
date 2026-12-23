#pragma once

#include "baander/client/auth/key_storage.h"
#include "baander/client/auth/member_store.h"
#include "baander/client/members/member_api.h"

#include "support/fake_keys.h"
#include "support/fake_playback_server.h"
#include "support/fake_storage.h"
#include "support/manual_host.h"

#include <doctest/doctest.h>

#include <chrono>
#include <map>
#include <memory>
#include <string>
#include <string_view>
#include <utility>

namespace baander::client::test {

/** One server with a playback session for each member. A request belongs to the member whose token it carries. */
class FakeHouseholdServer final : public Http, public WebSocket
{
public:
    explicit FakeHouseholdServer(Loop &loop) : loop_(loop) {}

    FakePlaybackServer &of(std::string_view memberId)
    {
        auto &server = servers_[std::string(memberId)];
        if (!server) {
            server = std::make_unique<FakePlaybackServer>(loop_);
            server->ticket = std::string(64, static_cast<char>('0' + servers_.size()));
        }
        return *server;
    }

    std::unique_ptr<HttpCall> start(HttpRequest request, HttpHandlers handlers) override
    {
        origins.push_back(request.url.origin());
        // A request for new tokens carries none.
        std::string token(headerValue(request.headers, "Authorization"));
        if (token.empty()) token = Json::parse(request.body).value_or(Json())["refresh_token"].string();
        return of(token.substr(token.find('-') + 1)).start(std::move(request), std::move(handlers));
    }

    std::unique_ptr<WebSocketConnection> open(WebSocketRequest request, WebSocketHandlers handlers) override
    {
        for (const auto &[id, server] : servers_) {
            if (request.url.query() == "ticket=" + server->ticket) return server->open(std::move(request), std::move(handlers));
        }
        FAIL("Nobody asked for this ticket.");
        return nullptr;
    }

    /** Where each request went. */
    std::vector<std::string> origins;

private:
    Loop &loop_;
    std::map<std::string, std::unique_ptr<FakePlaybackServer>, std::less<>> servers_;
};

/** What a shared device has stored, and its loop. */
struct Household
{
    Household() { members.setServer(address); }

    /** A member signs in: stored, and announced again with their tokens. */
    Member add(const std::string &id)
    {
        REQUIRE(files.create("key-" + id));
        Member member{.id = id, .subject = "user_" + id, .displayName = {}, .avatar = {}, .key = {"key-" + id, "file"}};
        REQUIRE(members.add(member));
        REQUIRE(members.saveTokens(id, {.accessToken = "access-" + id, .refreshToken = "refresh-" + id,
                                        .expiresAt = clock.loop.wallNow() + std::chrono::days(30), .scope = {}}));
        REQUIRE(members.update(member));
        return member;
    }

    MemberAccess access(Http &http) { return {clock.loop, http, members, keys, log, "tv"}; }

    Url address = *Url::parse("https://music.baander.app");
    ManualLoop clock;
    FakeStorage storage;
    FakeLog log;
    FakeKeyStore files{"file"};
    KeyStorage keys{{&files}};
    MemberStore members{storage, log};
};

} // namespace baander::client::test
