#pragma once

#include "baander/client/api/api_client.h"

#include "support/fake_http.h"
#include "support/fake_keys.h"
#include "support/manual_host.h"
#include "support/print.h"

#include <memory>
#include <string>

namespace baander::client::test {

/** A member's client whose requests the test answers. */
struct ApiFixture
{
    ApiFixture()
    {
        api.setServer(*Url::parse("https://tv.baander.app"));
        api.setKey(std::make_shared<FakeKey>());
        api.setTokens({.accessToken = "access", .refreshToken = "refresh", .expiresAt = clock.loop.wallNow() + std::chrono::hours(1), .scope = {}});
    }

    /** The path and query of a request to the server. */
    std::string target(std::size_t index) const
    {
        const std::string text = http.at(index).target();
        return text.substr(std::string_view("https://tv.baander.app").size());
    }

    ManualLoop clock;
    mutable FakeHttp http;
    ApiClient api{clock.loop, http};
};

inline Json refusal(const char *message, Json details = {})
{
    Json error = Json::object({{"message", message}});
    error.setPresent("details", std::move(details));
    return Json::object({{"error", std::move(error)}});
}

} // namespace baander::client::test
