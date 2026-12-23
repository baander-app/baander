#include "baander/client/downloads/presets.h"

#include "downloads/download_requests_fixture.h"

using namespace baander::client;
using namespace baander::client::test;

namespace {

Json preset(const char *id, const char *name, bool isDefault = false)
{
    return Json::object({{"id", id}, {"name", name}, {"isDefault", isDefault}});
}

struct Fixture : DownloadRequestsFixture
{
    DownloadRequests::Done heard()
    {
        return [this](std::expected<Json, Failure> outcome) { last = std::move(outcome); };
    }
    /** `Travel, Small*`, with a star for the default. */
    std::string names() const
    {
        std::string all;
        for (const Json &row : presets.state().rows) all += (all.empty() ? "" : ", ") + row["name"].string() + (row["isDefault"].boolean() ? "*" : "");
        return all;
    }
    void openOwn()
    {
        presets.open("");
        answer(Json::array({thisDevice(), tablet()}));
        answer(Json::array({preset("p-1", "Travel", true), preset("p-2", "Small")}));
    }

    DownloadRequests requests{clock.loop, api, local, device};
    DownloadPresets presets{api, requests};
    std::optional<std::expected<Json, Failure>> last;
};

const std::string kPath = "/api/devices/dev-1/download-presets";

} // namespace

TEST_CASE_FIXTURE(Fixture, "the presets of a device are listed with its default one")
{
    presets.open("");
    CHECK(presets.state().loading);
    CHECK(asked() == "GET /api/devices");
    answer(Json::array({thisDevice(), tablet()}));
    CHECK(asked() == "GET " + kPath);
    answer(Json::array({preset("p-1", "Travel"), preset("p-2", "Small", true)}));
    CHECK(names() == "Travel, Small*");
    CHECK_FALSE(presets.state().loading);
    CHECK(presets.state().value["defaultPreset"]["id"] == Json("p-2"));
    CHECK(presets.state().value["devices"].size() == 2);
    CHECK(presets.state().value["devices"].at(0) == *Json::parse(R"({"publicId": "dev-1", "name": "Desk", "isThis": true})"));

    presets.open("dev-2");
    CHECK(asked() == "GET /api/devices/dev-2/download-presets");
    CHECK(names().empty());
}

TEST_CASE_FIXTURE(Fixture, "a device that is not registered has no presets")
{
    presets.open("");
    answer(Json::array({tablet()}));
    CHECK_FALSE(presets.state().loading);
    CHECK_FALSE(presets.state().failure);
    CHECK(presets.state().value["defaultPreset"].isNull());
    CHECK(http.count() == 1);
}

TEST_CASE_FIXTURE(Fixture, "presets that cannot be read can be read again")
{
    presets.open("");
    refuse(503);
    CHECK(presets.state().failure->message == "Could not load the presets.");
    presets.retry();
    CHECK(presets.state().loading);
    CHECK_FALSE(presets.state().failure);
    answer(Json::array({thisDevice()}));
    refuse(500);
    CHECK(presets.state().failure);
}

TEST_CASE_FIXTURE(Fixture, "only the presets that were asked for last are shown")
{
    presets.open("dev-2");
    auto &late = http.last();
    presets.open("dev-3");
    late.answer(200, Json::object({{"data", Json::array({preset("p-9", "Late")})}}));
    CHECK(presets.state().loading);
    answer(Json::array({preset("p-1", "Travel")}));
    CHECK(names() == "Travel");
}

TEST_CASE_FIXTURE(Fixture, "a preset is saved, changed and deleted with one request each")
{
    openOwn();
    const auto before = http.count();
    requests.savePreset(*Json::parse(R"({"name": " Large ", "isDefault": true, "choices": {"resolution": "4K"}})"), heard());
    CHECK(asked() == "POST " + kPath);
    CHECK(http.last().json() == *Json::parse(R"({"name": "Large", "isDefault": true, "choices": {"resolution": "4K"}})"));
    answer(preset("p-3", "Large", true), 201);
    CHECK((**last)["id"] == Json("p-3"));
    // The server keeps one default of a device.
    CHECK(names() == "Travel, Small, Large*");

    requests.changePreset(*Json::parse(R"({"presetId": "p-1", "name": " Trip"})"), heard());
    CHECK(asked() == "PATCH " + kPath + "/p-1");
    CHECK(http.last().json() == *Json::parse(R"({"name": "Trip"})"));
    answer(preset("p-1", "Trip"));
    CHECK(names() == "Trip, Small, Large*");

    requests.changePreset(*Json::parse(R"({"presetId": "p-1", "isDefault": true})"), heard());
    answer(preset("p-1", "Trip", true));
    CHECK(names() == "Trip*, Small, Large");

    requests.deletePreset(*Json::parse(R"({"presetId": "p-2"})"), heard());
    CHECK(asked() == "DELETE " + kPath + "/p-2");
    SUBCASE("which the server does") { answer({}); }
    SUBCASE("which another client has done") { refuse(404); }
    CHECK(last->has_value());
    CHECK(names() == "Trip*, Large");
    CHECK(http.count() == before + 4);
}

TEST_CASE_FIXTURE(Fixture, "a refused preset stays as it was")
{
    openOwn();
    requests.savePreset(*Json::parse(R"({"name": "Travel", "choices": {}})"), heard());
    refuse(409, "name_taken");
    CHECK(last->error().message == "A preset with that name already exists.");
    requests.deletePreset(*Json::parse(R"({"presetId": "p-2"})"), heard());
    http.last().fail(HttpError::Unreachable);
    CHECK_FALSE(last->has_value());
    CHECK(names() == "Travel*, Small");

    const auto before = http.count();
    requests.savePreset(*Json::parse(R"({"name": "  ", "choices": {}})"), heard());
    CHECK(last->error().code == "name_missing");
    requests.changePreset(*Json::parse(R"({"presetId": "p-1", "name": ""})"), heard());
    CHECK(last->error().code == "name_missing");
    CHECK(http.count() == before);
}

TEST_CASE_FIXTURE(Fixture, "a preset of another device does not come into this list")
{
    openOwn();
    requests.savePreset(*Json::parse(R"({"deviceId": "dev-2", "name": "Travel", "choices": {}})"), heard());
    CHECK(asked() == "POST /api/devices/dev-2/download-presets");
    answer(preset("p-9", "Travel"), 201);
    CHECK(names() == "Travel*, Small");
}

TEST_CASE_FIXTURE(Fixture, "the first preset registers the device")
{
    requests.savePreset(*Json::parse(R"({"name": "Travel", "choices": {}})"), heard());
    answer(Json::array());
    CHECK(asked() == "POST /api/devices");
    answer({});
    answer(Json::array({thisDevice()}));
    CHECK(asked() == "POST " + kPath);
}
