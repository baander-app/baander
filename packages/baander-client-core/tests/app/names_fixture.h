#pragma once

#include "baander/client/app/registry.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

#include <cstddef>
#include <memory>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace baander::client::test {

/** The names that one function adds for a signed-in member, over a server that announces the catalog and the member's activity. */
struct NamesFixture : LiveDataFixture
{
    using AddNames = void (*)(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live);

    explicit NamesFixture(AddNames add)
    {
        families = {"catalog", "activity"};
        add(names, clock.loop, api, live);
        goLive();
        clock.settle();
    }

    struct Watch
    {
        const Json &value() const
        {
            REQUIRE_FALSE(outcomes.empty());
            REQUIRE(outcomes.back());
            return outcomes.back()->value;
        }
        const Json &row(std::size_t index) const { return value()["rows"].at(index); }
        std::vector<NamedOutcome> outcomes;
        std::shared_ptr<Signal<WatchCommand>> commands = std::make_shared<Signal<WatchCommand>>();
        Connection connection;
    };

    std::unique_ptr<Watch> watch(std::string_view name, const char *parameters = "{}")
    {
        auto watch = std::make_unique<Watch>();
        watch->connection = names.watch(name, {.parameters = *Json::parse(parameters), .commands = watch->commands},
                                        [watch = watch.get()](NamedOutcome outcome) { watch->outcomes.push_back(std::move(outcome)); });
        clock.settle();
        return watch;
    }
    void call(std::string_view name, const char *parameters, std::string body = {}, std::string bodyType = {})
    {
        answers.clear();
        calls.push_back(names.call(name, {.parameters = *Json::parse(parameters), .body = std::move(body), .bodyType = std::move(bodyType)},
                                   [this](NamedOutcome outcome) { answers.push_back(std::move(outcome)); }));
        clock.settle();
    }

    /** `GET /api/x?y` of every request that waits for its answer. */
    std::vector<std::string> asking()
    {
        clock.settle();
        std::vector<std::string> open;
        for (std::size_t i = 0; i < http.count(); ++i) {
            if (http.at(i).isOpen()) open.push_back(askedBy(http.at(i)));
        }
        return open;
    }
    static std::string askedBy(const FakeHttp::Exchange &call)
    {
        return call.request.method + ' ' + call.target().substr(std::string_view("https://music.baander.app").size());
    }
    FakeHttp::Exchange &asked(std::string_view request)
    {
        clock.settle();
        for (std::size_t i = http.count(); i-- > 0;) {
            if (http.at(i).isOpen() && askedBy(http.at(i)) == request) return http.at(i);
        }
        FAIL("No open request " << request);
        return http.last();
    }
    void answer(std::string_view request, const std::string &data, int status = 200)
    {
        asked(request).answer(status, Json::object({{status < 400 ? "data" : "error", *Json::parse(data)}}));
        clock.settle();
    }

    Registry names;
    std::vector<Connection> calls;
    std::vector<NamedOutcome> answers;
};

} // namespace baander::client::test
