#pragma once

#include "baander/client/app/app_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/auth/server_address.h"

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

/** A client of either kind with everything around it, and what its names report. */
struct ClientFixture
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

    explicit ClientFixture(std::string_view address)
    {
        if (!address.empty()) REQUIRE(StoredServerAddress(storage).save(address));
    }

    ClientServices services() { return {.loop = clock.loop, .http = http, .webSocket = webSocket, .storage = storage, .keyStores = {&files}, .log = log}; }

    /** Ends the client as the C interface does: what it has started, its names, and the client itself. */
    void close()
    {
        for (const auto &one : heard_) {
            if (const auto heard = one.lock()) heard->connection.disconnect();
        }
        heard_.clear();
        names.reset();
        client.reset();
    }

    std::shared_ptr<Heard> call(std::string_view name, Json parameters = Json::object())
    {
        const auto heard = hear();
        heard->connection = names->call(name, {.parameters = std::move(parameters)},
                                        [to = heard.get()](NamedOutcome outcome) { to->outcomes.push_back(std::move(outcome)); });
        return heard;
    }
    std::shared_ptr<Heard> watch(std::string_view name, Json parameters = Json::object())
    {
        const auto heard = hear();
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

    ManualLoop clock;
    FakeHttp http;
    FakeWebSocket webSocket;
    FakeStorage storage;
    FakeKeyStore files{"file"};
    FakeLog log;
    std::unique_ptr<AppClient> client;
    /** Goes before the client. */
    std::optional<Registry> names;

private:
    std::shared_ptr<Heard> hear()
    {
        auto heard = std::make_shared<Heard>();
        heard_.push_back(heard);
        return heard;
    }

    std::vector<std::weak_ptr<Heard>> heard_;
};

} // namespace baander::client::test
