#include "baander/client/library/radio.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <optional>
#include <string>
#include <utility>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

Json json(const char *text) { return *Json::parse(text); }

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        families = {"radio"};
        goLive();
    }

    RadioChanges::Report told()
    {
        outcome.reset();
        return [this](std::expected<Json, Failure> what) { outcome = std::move(what); };
    }
    std::string refusal() const { return outcome && !*outcome ? outcome->error().message : "none"; }
    std::string askedAt(std::size_t back) { return http.at(http.count() - 1 - back).request.method + ' ' + target(http.count() - 1 - back); }
    std::string target(std::size_t index) { return http.at(index).target().substr(std::string_view("https://music.baander.app").size()); }
    std::string asked() { return askedAt(0); }
    /** The open request for this address. */
    test::FakeHttp::Exchange &open(std::string_view path)
    {
        for (std::size_t index = http.count(); index-- > 0;) {
            if (http.at(index).isOpen() && target(index).starts_with(path)) return http.at(index);
        }
        throw std::runtime_error("nothing asks for " + std::string(path));
    }

    RadioChanges radio{clock.loop, api};
    std::optional<std::expected<Json, Failure>> outcome;
};

struct CountriesFixture : Fixture
{
    CountriesFixture()
    {
        countries.tell(WatchCommand::Show);
        countries.open();
    }

    std::string codes() const
    {
        std::string text;
        for (const Json &country : countries.state().rows) text += (country["subscribed"].boolean() ? '+' : '-') + country["code"].string();
        return text;
    }

    const Json list = json(R"({"data": [{"code": "no", "name": "norway", "station_count": 5}, {"code": "SE", "name": "Sweden", "station_count": 9},
        {"code": "DK", "name": "Denmark", "station_count": 1}, {"code": "FI", "name": "Finland", "station_count": 5}]})");
    const Json subscribed = json(R"({"data": [{"countryCode": "dk", "sourceId": "s1"}, {"countryCode": "DK", "sourceId": "s2"}, {}]})");
    RadioCountries countries{clock.loop, api, live, radio.subscriptions};
};

struct StarsFixture : Fixture
{
    StarsFixture()
    {
        stars.tell(WatchCommand::Show);
        stars.open();
    }

    void star(std::initializer_list<const char *> ids)
    {
        Json rows = Json::array();
        for (const char *id : ids) rows.append(Json::object({{"stationId", id}}));
        open("/api/radio/starred").answer(200, Json::object({{"data", std::move(rows)}}));
    }
    void stations(std::initializer_list<const char *> ids)
    {
        Json rows = Json::array();
        for (const char *id : ids) rows.append(Json::object({{"publicId", id}}));
        open("/api/radio/stations").answer(200, Json::object({{"data", std::move(rows)}}));
    }
    std::string shown() const
    {
        std::string text;
        for (const Json &station : stars.state().rows) text += station["publicId"].string();
        return text;
    }

    StarredStations stars{clock.loop, api, live, radio.stars};
};

} // namespace

TEST_CASE("what a station plays and where it comes from")
{
    const auto described = [](const char *text) {
        Json station = json(text);
        describeStation(station);
        return station["streamText"].string() + " / " + station["formatText"].string() + " / " + station["placeText"].string();
    };
    CHECK(described(R"({"language": "Danish", "country": "DK", "genres": ["Pop", "Rock", "Soul", "Jazz"], "streams": [{"format": "mp3", "bitrate": 128}, {}]})")
          == "Danish · MP3 · 128 kbps · Pop, Rock, Soul / MP3 128 kbps / DK · Pop, Rock");
    CHECK(described(R"({"streams": [{"format": "flac", "bitrate": 1449}]})") == "FLAC · 1.4 Mbps / FLAC 1.4 Mbps / ");
    CHECK(described(R"({"streams": [{"format": "unknown", "bitrate": null}]})") == "UNKNOWN /  / ");
    CHECK(described(R"({"streams": [], "language": null, "genres": null})") == " /  / ");
}

TEST_CASE_FIXTURE(CountriesFixture, "subscribed countries come first, then those with the most stations")
{
    CHECK(countries.state().loading);
    open("/api/radio/countries").answer(200, list);
    CHECK(countries.state().loading);
    open("/api/radio/subscriptions").answer(200, subscribed);
    const ResourceState state = countries.state();
    CHECK(!state.loading);
    CHECK(codes() == "+DK-SE-FI-NO");
    CHECK(state.rows[0]["sourceId"] == Json("s1"));
    CHECK(state.rows[0]["stationsText"] == Json("1 station"));
    CHECK(state.value == json(R"({"subscribed": ["DK"], "awaited": ["DK"], "subscriptionsKnown": true, "subscriptionsFailure": ""})"));
}

TEST_CASE_FIXTURE(CountriesFixture, "a country's stations are awaited until one of its subscriptions has a sync")
{
    open("/api/radio/countries").answer(200, list);
    open("/api/radio/subscriptions").answer(200, json(R"({"data": [{"countryCode": "DK", "sourceId": "s1", "lastSyncedAt": null},
        {"countryCode": "dk", "sourceId": "s2", "lastSyncedAt": "2026-12-24T12:00:00+00:00"}, {"countryCode": "FI", "sourceId": "s1", "lastSyncedAt": null}]})"));
    CHECK(countries.state().value["awaited"] == json(R"(["FI"])"));
}

TEST_CASE_FIXTURE(CountriesFixture, "the countries are there without the subscriptions, which are read again alone")
{
    open("/api/radio/countries").answer(200, list);
    open("/api/radio/subscriptions").answer(500);
    CHECK(codes() == "-SE-FI-NO-DK");
    CHECK(!countries.state().failure);
    CHECK(countries.state().value["subscriptionsKnown"] == Json(false));
    CHECK(countries.state().value["subscriptionsFailure"] == Json("Your subscriptions could not be loaded."));

    const auto count = http.count();
    countries.tell(WatchCommand::Retry);
    CHECK(http.count() == count + 1);
    open("/api/radio/subscriptions").answer(200, subscribed);
    CHECK(codes() == "+DK-SE-FI-NO");
}

TEST_CASE_FIXTURE(CountriesFixture, "a subscription is shown once the server has it")
{
    open("/api/radio/countries").answer(200, list);
    open("/api/radio/subscriptions").answer(200, subscribed);
    radio.subscribe("se", told());
    CHECK(asked() == "POST /api/radio/subscriptions");
    CHECK(http.last().json() == json(R"({"countryCode": "SE"})"));
    http.last().answer(201);
    CHECK(outcome->has_value());
    CHECK(asked() == "GET /api/radio/subscriptions");
    http.last().answer(200, json(R"({"data": [{"countryCode": "SE", "sourceId": "s3"}]})"));
    CHECK(codes() == "+SE-FI-NO-DK");

    radio.unsubscribe("SE", "s3", told());
    CHECK(asked() == "DELETE /api/radio/subscriptions/SE");
    CHECK(http.last().json() == json(R"({"sourceId": "s3"})"));
    http.last().answer(500);
    CHECK(refusal() == "The subscription could not be changed.");
}

TEST_CASE_FIXTURE(Fixture, "a country's stations are brought again")
{
    radio.updateStations("dk", "Denmark", told());
    CHECK(asked() == "POST /api/radio/subscriptions/DK/refresh");
    http.last().answer(202);
    CHECK((**outcome)["message"] == Json("The stations of Denmark are being updated."));
    radio.updateStations("dk", "Denmark", told());
    http.last().answer(500);
    CHECK(refusal() == "The stations could not be updated.");
}

TEST_CASE_FIXTURE(StarsFixture, "starred stations keep the order of the stars, without those that are gone")
{
    star({"a", "gone", "b"});
    CHECK(stars.state().loading);
    CHECK(asked() == "GET /api/radio/stations?limit=3&offset=0&publicIds=a%2Cgone%2Cb");
    stations({"b", "a"});
    CHECK(shown() == "ab");
    CHECK(!stars.state().loading);
    CHECK(stars.state().rows[0]["streamText"] == Json(""));

    radio.star("c", true, told());
    CHECK(asked() == "POST /api/radio/starred");
    CHECK(http.last().json() == json(R"({"stationId": "c"})"));
    http.last().answer(201);
    star({"a", "gone", "b", "c"});
    CHECK(shown() == "ab");
    CHECK(!stars.state().loading);
    stations({"a", "b", "c"});
    CHECK(shown() == "abc");

    radio.star("a", false, told());
    CHECK(asked() == "DELETE /api/radio/starred/a");
    http.last().answer(500);
    CHECK(refusal() == "The starred stations could not be changed.");
    CHECK(shown() == "abc");
}

TEST_CASE_FIXTURE(StarsFixture, "nobody is asked for the stations of no stars")
{
    star({});
    CHECK(asked() == "GET /api/radio/starred");
    CHECK(!stars.state().loading);
    CHECK(shown().empty());
}

TEST_CASE_FIXTURE(StarsFixture, "a retry reads what has failed")
{
    SUBCASE("the stars")
    {
        open("/api/radio/starred").answer(500);
        CHECK(stars.state().failure->message == "Your starred stations could not be loaded.");
        stars.tell(WatchCommand::Retry);
        CHECK(stars.state().loading);
        CHECK(asked() == "GET /api/radio/starred");
        star({"a"});
    }
    SUBCASE("the stations")
    {
        star({"a"});
        open("/api/radio/stations").answer(500);
        CHECK(stars.state().failure->message == "The stations could not be loaded.");
        stars.tell(WatchCommand::Retry);
        CHECK(asked() == "GET /api/radio/stations?limit=1&offset=0&publicIds=a");
    }
    stations({"a"});
    CHECK(shown() == "a");
}

TEST_CASE_FIXTURE(StarsFixture, "many stars take several requests")
{
    Json rows = Json::array();
    Json first = Json::array();
    for (int i = 0; i < 101; ++i) rows.append(Json::object({{"stationId", "s" + std::to_string(i)}}));
    for (int i = 0; i < 100; ++i) first.append(Json::object({{"publicId", "s" + std::to_string(i)}}));
    open("/api/radio/starred").answer(200, Json::object({{"data", std::move(rows)}}));
    CHECK(asked() == "GET /api/radio/stations?limit=1&offset=0&publicIds=s100");
    http.last().answer(200, json(R"({"data": [{"publicId": "s100"}]})"));
    open("/api/radio/stations?limit=100").answer(200, Json::object({{"data", std::move(first)}}));
    CHECK(stars.state().rows.size() == 101);
    CHECK(stars.state().rows.back()["publicId"] == Json("s100"));

    // Fewer stars need fewer of them.
    change("radio");
    pass(1s);
    star({"s1"});
    stations({"s1"});
    CHECK(shown() == "s1");
}
