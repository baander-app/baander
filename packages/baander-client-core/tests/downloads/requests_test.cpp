#include "downloads/download_requests_fixture.h"

using namespace baander::client;
using namespace baander::client::test;

namespace {

struct Fixture : DownloadRequestsFixture
{
    DownloadRequests::Done heard()
    {
        return [this](std::expected<Json, Failure> outcome) { last = std::move(outcome); };
    }
    std::string message() const { return last && !*last ? last->error().message : "(none)"; }

    void create(const char *more = "{}")
    {
        Json parameters = *Json::parse(R"({"video": "video-1", "selection": {"original": true}, "title": "Night Signal", "titleKind": "movie", "titleId": "movie-1"})");
        const Json changes = *Json::parse(more);
        for (const auto &[name, value] : changes.members()) parameters.set(name, value);
        requests.create(parameters, heard());
    }

    DownloadRequests requests{clock.loop, api, local, device};
    std::optional<std::expected<Json, Failure>> last;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "the device is registered on its first download and not again")
{
    create();
    CHECK(asked() == "GET /api/devices");
    answer(Json::array({tablet()}));
    CHECK(asked() == "POST /api/devices");
    CHECK(http.last().json() == Json::object({{"deviceId", kInstallation}, {"name", "Desk"}}));
    answer(Json::object({{"message", "Registered."}}));
    // The answer has no public id.
    CHECK(asked() == "GET /api/devices");
    answer(Json::array({tablet(), thisDevice()}));
    CHECK(asked() == "POST /api/downloads");
    CHECK(http.last().json()["deviceId"] == Json("dev-1"));
    answer(serverDownload("a", "queued"), 201);

    const auto before = http.count();
    create();
    CHECK(asked() == "POST /api/downloads");
    CHECK(http.count() == before + 1);
}

TEST_CASE_FIXTURE(Fixture, "a device that the account knows is not registered")
{
    create();
    answer(Json::array({thisDevice()}));
    CHECK(asked() == "POST /api/downloads");
}

TEST_CASE_FIXTURE(Fixture, "a device that cannot be registered downloads nothing")
{
    create();
    SUBCASE("because the list cannot be read") { refuse(503); }
    SUBCASE("because the server refuses it")
    {
        answer(Json::array());
        refuse(422);
    }
    SUBCASE("because it is not in the list afterwards")
    {
        answer(Json::array());
        answer({});
        answer(Json::array());
    }
    CHECK(message() == "Could not register this computer for downloads. Try again.");
    CHECK(asked("/api/downloads") == 0);
}

TEST_CASE_FIXTURE(Fixture, "a download is asked for with what this device plays, and its title is kept")
{
    create();
    answer(Json::array({thisDevice()}));
    const Json body = http.last().json();
    CHECK(body["video"] == Json("video-1"));
    CHECK(body["selection"] == Json::object({{"original", true}}));
    CHECK_FALSE(body.contains("presetId"));
    CHECK(body["device"] == Json::object({{"screenClass", "desktop"}}));
    CHECK(body["requestId"].string().size() == 36);
    CHECK_FALSE(body.contains("title"));

    answer(serverDownload("a", "queued"), 201);
    CHECK(local.titles.at("a") == DownloadTitle{.kind = "movie", .id = "movie-1", .name = "Night Signal"});
    CHECK(local.calls.empty());
    CHECK((*last)->at(0).isNull());
    CHECK(**last == Json::object({{"id", "a"}, {"problem", false}, {"message", "“Night Signal” is being prepared. The file is saved to this computer when it is ready."}}));
}

TEST_CASE_FIXTURE(Fixture, "a file that is ready is fetched at once")
{
    create();
    answer(Json::array({thisDevice()}));
    SUBCASE("by this device")
    {
        answer(readyDownload("a"), 201);
        CHECK(local.calls == std::vector<std::string>{"start a"});
        CHECK((**last)["message"] == Json(""));
    }
    SUBCASE("unless it cannot be")
    {
        local.refusal = failure("folder_missing", "The folder is gone.");
        answer(readyDownload("a"), 201);
        CHECK((**last)["message"] == Json("The folder is gone."));
        CHECK((**last)["problem"] == Json(true));
    }
}

TEST_CASE_FIXTURE(Fixture, "a download for another device needs no registration and stays there")
{
    create(R"({"deviceId": "dev-2", "presetId": "p-1", "title": ""})");
    CHECK(asked() == "POST /api/downloads");
    CHECK(http.last().json()["presetId"] == Json("p-1"));
    CHECK_FALSE(http.last().json().contains("selection"));
    answer(readyDownload("a", Json::object({{"device", "dev-2"}})), 201);
    CHECK(local.calls.empty());
    CHECK((**last)["message"] == Json("The download is being prepared. The other device fetches the file itself."));
}

TEST_CASE_FIXTURE(Fixture, "a download that is asked for again after a lost answer is the same one")
{
    const auto requestId = [this] { return http.last().json()["requestId"].string(); };
    create();
    answer(Json::array({thisDevice()}));
    const std::string first = requestId();
    SUBCASE("because the connection broke") { http.last().fail(HttpError::Interrupted); }
    SUBCASE("because the server was away") { refuse(503); }
    CHECK_FALSE(last->has_value());
    create(R"({"video": "video-2"})");
    CHECK(requestId() != first);
    create();
    CHECK(requestId() == first);
    answer(serverDownload("a", "queued"), 201);
    create();
    CHECK(requestId() != first);
}

TEST_CASE_FIXTURE(Fixture, "a refused download is asked for anew, and so is one of another account")
{
    create();
    answer(Json::array({thisDevice()}));
    const std::string first = http.last().json()["requestId"].string();
    SUBCASE("after a refusal")
    {
        refuse(422, "rate_too_low");
        CHECK(message() == "The target size or bitrate leaves no room for the video beside its audio.");
        create();
    }
    SUBCASE("after a sign-in")
    {
        http.last().fail(HttpError::Interrupted);
        local.accountChanged();
        create();
        answer(Json::array({thisDevice()}));
    }
    REQUIRE(asked() == "POST /api/downloads");
    CHECK(http.last().json()["requestId"].string() != first);
}

TEST_CASE_FIXTURE(Fixture, "a device that the server has forgotten is registered with the next download")
{
    create();
    answer(Json::array({thisDevice()}));
    refuse(404, "unknown_device");
    CHECK(message() == "This device is no longer registered.");
    CHECK((*last).error().reason == "unknown_device");
    create();
    CHECK(asked() == "GET /api/devices");
}

TEST_CASE_FIXTURE(Fixture, "what an earlier account asked for says nothing about the next one")
{
    create();
    answer(Json::array({thisDevice()}));
    CHECK(requests.deviceId() == "dev-1");
    local.accountChanged();
    CHECK(requests.deviceId().empty());
    CHECK(requests.devices().empty());
    answer(readyDownload("a"), 201);
    CHECK(last->error().code == "account_changed");
    CHECK(local.calls.empty());
    CHECK(local.titles.empty());
}

TEST_CASE_FIXTURE(Fixture, "the choices of a video are those of this device")
{
    requests.readChoices(Json::object({{"video", "video-1"}}), heard());
    CHECK(asked() == "POST /api/downloads/choices");
    CHECK(http.last().json() == *Json::parse(R"({"video": "video-1", "device": {"screenClass": "desktop"}})"));
    SUBCASE("which the server gives")
    {
        answer(Json::object({{"codecs", Json::array()}}));
        CHECK(**last == Json::object({{"codecs", Json::array()}}));
    }
    SUBCASE("or refuses")
    {
        refuse(403, "downloads_disabled");
        CHECK(message() == "Downloads are turned off for your account.");
    }
}
