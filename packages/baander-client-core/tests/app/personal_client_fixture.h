#pragma once

#include "baander/client/app/personal_client.h"

#include "support/fake_http.h"
#include "support/fake_keys.h"
#include "support/fake_storage.h"
#include "support/fake_web_socket.h"
#include "support/manual_host.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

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
struct PersonalClientFixture
{
    /** What one call or watch reported. */
    struct Heard
    {
        std::vector<NamedOutcome> outcomes;
        std::shared_ptr<Signal<WatchCommand>> commands = std::make_shared<Signal<WatchCommand>>();
        Connection connection;

        const Json &value() const
        {
            REQUIRE_FALSE(outcomes.empty());
            REQUIRE(outcomes.back());
            return outcomes.back()->value;
        }
        std::string failure() const
        {
            REQUIRE(outcomes.size() == 1);
            REQUIRE_FALSE(outcomes.back());
            return outcomes.back().error().code + ": " + outcomes.back().error().message;
        }
    };

    explicit PersonalClientFixture(std::string_view address = "https://music.baander.app")
    {
        if (!address.empty()) REQUIRE(StoredServerAddress(storage).save(address));
        open();
    }

    void open()
    {
        names.reset();
        client.reset();
        names.emplace();
        client = std::make_unique<PersonalClient>(
            PersonalClient::Services{.loop = clock.loop, .http = http, .webSocket = webSocket, .storage = storage, .keyStores = {&files}, .log = log},
            *names);
    }
    ~PersonalClientFixture() { names.reset(); }

    std::shared_ptr<Heard> call(std::string_view name, Json parameters = Json::object())
    {
        auto heard = std::make_shared<Heard>();
        heard->connection = names->call(name, {.parameters = std::move(parameters)},
                                        [to = heard.get()](NamedOutcome outcome) { to->outcomes.push_back(std::move(outcome)); });
        return heard;
    }
    std::shared_ptr<Heard> watch(std::string_view name, Json parameters = Json::object())
    {
        auto heard = std::make_shared<Heard>();
        heard->connection = names->watch(name, {.parameters = std::move(parameters), .commands = heard->commands},
                                         [to = heard.get()](NamedOutcome outcome) { to->outcomes.push_back(std::move(outcome)); });
        return heard;
    }

    FakeHttp::Exchange &asked(std::string_view path)
    {
        clock.settle();
        for (std::size_t i = http.count(); i-- > 0;) {
            if (http.at(i).isOpen() && http.at(i).request.url.path() == path) return http.at(i);
        }
        FAIL("No open request to " << path);
        return http.last();
    }

    std::shared_ptr<Heard> login() { return call("session.login", Json::object({{"email", "anna@baander.app"}, {"password", "secret123"}})); }
    void signIn(const Json &account = user())
    {
        const auto heard = login();
        asked("/api/auth/login").answer(200, signedIn(account));
        heard->value();
        clock.settle();
    }

    ManualLoop clock;
    FakeHttp http;
    FakeWebSocket webSocket;
    FakeStorage storage;
    FakeKeyStore files{"file"};
    FakeLog log;
    std::unique_ptr<PersonalClient> client;
    /** Goes before the client, as in the C interface. */
    std::optional<Registry> names;
};

} // namespace baander::client::test
