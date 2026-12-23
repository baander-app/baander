#include "baander/client/app/radio_names.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <memory>
#include <string>
#include <utility>
#include <vector>

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        families = {"radio"};
        addRadioNames(names, clock.loop, api, live);
        goLive();
        clock.settle();
    }

    void call(std::string_view name, const char *parameters)
    {
        outcomes.clear();
        connection = names.call(name, {.parameters = json(parameters)}, [this](NamedOutcome outcome) { outcomes.push_back(std::move(outcome)); });
    }
    std::string asked() { return http.last().request.method + ' ' + http.last().target().substr(std::string_view("https://music.baander.app").size()); }

    Registry names;
    std::vector<NamedOutcome> outcomes;
    Connection connection;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "a call for the countries is answered once both parts are there")
{
    call("radio.countries", "{}");
    CHECK(asked() == "GET /api/radio/subscriptions");
    http.last().answer(200, json(R"({"data": []})"));
    CHECK(outcomes.empty());
    http.at(http.count() - 2).answer(200, json(R"({"data": [{"code": "SE"}]})"));
    REQUIRE(outcomes.size() == 1);
    CHECK(outcomes[0]->value["rows"].size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "a star is there for everything that shows the stars")
{
    const auto commands = std::make_shared<Signal<WatchCommand>>();
    Json shown;
    const Connection watch = names.watch("radio.starred", {.parameters = Json::object(), .commands = commands},
                                         [&shown](NamedOutcome outcome) { shown = outcome->value; });
    http.last().answer(200, json(R"({"data": []})"));
    call("radio.star", R"({"stationId": "a"})");
    CHECK(asked() == "POST /api/radio/starred");
    http.last().answer(201);
    CHECK(asked() == "GET /api/radio/starred");
    http.last().answer(200, json(R"({"data": [{"stationId": "a"}]})"));
    CHECK(shown["rows"].size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "the names of the radio and their requests")
{
    const auto expect = [this](const char *name, const char *parameters, const char *request) {
        CAPTURE(name);
        call(name, parameters);
        CHECK(asked() == request);
    };
    expect("radio.stations", R"({"country": "DK", "q": "Three"})", "GET /api/radio/stations?country=DK&limit=200&offset=0&q=Three");
    expect("radio.starredStations", "{}", "GET /api/radio/starred");
    expect("radio.subscribe", R"({"countryCode": "SE"})", "POST /api/radio/subscriptions");
    expect("radio.unsubscribe", R"({"countryCode": "SE", "sourceId": "s"})", "DELETE /api/radio/subscriptions/SE");
    expect("radio.updateStations", R"({"countryCode": "SE", "name": "Sweden"})", "POST /api/radio/subscriptions/SE/refresh");
    expect("radio.unstar", R"({"stationId": "a"})", "DELETE /api/radio/starred/a");
}
