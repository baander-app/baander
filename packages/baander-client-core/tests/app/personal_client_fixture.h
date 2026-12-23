#pragma once

#include "baander/client/app/personal_client.h"

#include "app/client_fixture.h"

#include <doctest/doctest.h>

#include <memory>
#include <string_view>

namespace baander::client::test {

inline Json user(const Json &verifiedAt = "2026-01-02T03:04:05Z")
{
    return Json::object({
        {"publicId", "user_anna"}, {"name", "Anna"}, {"email", "anna@baander.app"}, {"roles", Json::array({"ROLE_ADMIN"})},
        {"emailVerifiedAt", verifiedAt},
    });
}

inline Json signedIn(const Json &account = user())
{
    return Json::object({{"data", Json::object({
        {"user", account}, {"accessToken", "access"}, {"refreshToken", "refresh"}, {"expiresIn", 900},
    })}});
}

/** The client of a person on one device, with everything around it. */
struct PersonalClientFixture : ClientFixture
{
    explicit PersonalClientFixture(std::string_view address = "https://music.baander.app") : ClientFixture(address) { open(); }

    void open()
    {
        close();
        names.emplace();
        client = std::make_unique<PersonalClient>(services(), *names);
    }

    std::shared_ptr<Heard> login() { return call("session.login", Json::object({{"email", "anna@baander.app"}, {"password", "secret123"}})); }
    void signIn(const Json &account = user())
    {
        const auto heard = login();
        asked("/api/auth/login").answer(200, signedIn(account));
        heard->value();
        clock.settle();
    }
};

} // namespace baander::client::test
