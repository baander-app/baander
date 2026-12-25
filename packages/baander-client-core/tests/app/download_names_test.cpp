#include "baander/client/app/download_names.h"

#include "downloads/download_requests_fixture.h"

using namespace baander::client;
using namespace baander::client::test;

namespace {

struct Fixture : DownloadRequestsFixture
{
    Fixture() { addDownloadNames(names, clock.loop, api, live, local, device); }

    /** What a watch or a call has told so far. */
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
    };
    std::shared_ptr<Heard> watch(const char *name, Json parameters = {})
    {
        auto heard = std::make_shared<Heard>();
        heard->connection = names.watch(name, {.parameters = std::move(parameters), .commands = heard->commands},
                                        [heard = heard.get()](NamedOutcome outcome) { heard->outcomes.push_back(std::move(outcome)); });
        return heard;
    }
    std::shared_ptr<Heard> call(const char *name, Json parameters = {})
    {
        auto heard = std::make_shared<Heard>();
        heard->connection = names.call(name, {.parameters = std::move(parameters)},
                                       [heard = heard.get()](NamedOutcome outcome) { heard->outcomes.push_back(std::move(outcome)); });
        return heard;
    }

    Registry names;
};

Json estimate(const char *state, const Json &more = {})
{
    Json answer = Json::object({{"id", "est-1"}, {"state", state}});
    for (const auto &[name, value] : more.members()) answer.set(name, value);
    return answer;
}

} // namespace

TEST_CASE_FIXTURE(Fixture, "a screen follows the list and the operations change it")
{
    local.files = {localDownload("a", "transferring")};
    const auto list = watch("downloads.list");
    CHECK(list->value()["loading"] == Json(true));
    CHECK(list->value()["rows"].at(0)["statusText"] == Json("512.0 MB of 1.0 GB"));
    answer(Json::array({thisDevice()}));
    answerList(Json::array({readyDownload("a")}), 2);
    answerList(Json::array({serverDownload("b", "failed")}), 2, "b");
    CHECK(list->value()["rows"].size() == 2);
    CHECK(list->value()["complete"] == Json(false));
    (*list->commands)(WatchCommand::More);
    CHECK(http.last().target().contains("cursor=b"));
    answerList(Json::array({serverDownload("c", "released")}), 2);
    CHECK(list->value()["rows"].size() == 3);
    CHECK(list->value()["complete"] == Json(true));
    CHECK(list->value()["rows"].at(0).contains("transferUrl") == false);

    // Arriving bytes are told too.
    local.files[0].receivedBytes = 805'306'368;
    local.progressed("a", 805'306'368, 1'073'741'824);
    CHECK(list->value()["rows"].at(0)["statusText"] == Json("768.0 MB of 1.0 GB"));
    CHECK(list->value()["rows"].at(0)["progress"] == Json(0.75));

    call("downloads.fetch", Json::object({{"downloadId", "a"}}))->value();
    CHECK(local.calls == std::vector<std::string>{"start a"});
    const auto retried = call("downloads.retry", Json::object({{"downloadId", "b"}}));
    answer(serverDownload("b", "queued"));
    CHECK(retried->value() == Json::object({{"id", "b"}}));
    const auto deleted = call("downloads.delete", Json::object({{"downloadId", "b"}}));
    answer(serverDownload("b", "cancelled", Json::object({{"reason", "member"}})));
    CHECK(deleted->value().isNull());
    CHECK(list->value()["rows"].size() == 2);
    for (const char *id : {"a", "c"}) call("downloads.hide", Json::object({{"downloadId", id}}))->value();
    CHECK(list->value()["rows"].empty());
}

TEST_CASE_FIXTURE(Fixture, "a list that is hidden or held is not read again")
{
    goLive();
    const auto list = watch("downloads.list");
    const auto read = [this] {
        answer(Json::array({thisDevice()}));
        answer(Json::array());
    };
    read();
    const auto reads = [this] {
        clock.advance(std::chrono::seconds(4));
        return asked("/api/downloads");
    };
    for (const auto &[stop, go] : {std::pair(WatchCommand::Hide, WatchCommand::Show), std::pair(WatchCommand::Hold, WatchCommand::Release)}) {
        const int before = asked("/api/downloads");
        (*list->commands)(stop);
        change("downloads");
        CHECK(reads() == before);
        (*list->commands)(go);
        clock.advance(std::chrono::seconds(3));
        read();
        CHECK(reads() == before + 1);
    }
    list->connection.disconnect();
    const auto before = http.count();
    change("downloads");
    clock.advance(std::chrono::seconds(4));
    CHECK(http.count() == before);
}

TEST_CASE_FIXTURE(Fixture, "a request goes on when the screen that made it has gone")
{
    call("downloads.create", *Json::parse(R"({"video": "video-1", "selection": {"original": true}, "title": "Night Signal"})"))->connection.disconnect();
    answer(Json::array({thisDevice()}));
    answer(readyDownload("a"), 201);
    CHECK(local.titles.contains("a"));
    CHECK(local.calls == std::vector<std::string>{"start a"});
}

TEST_CASE_FIXTURE(Fixture, "a menu gets the default preset without asking for the devices twice")
{
    const auto first = call("downloads.presets");
    answer(Json::array({thisDevice()}));
    answer(Json::array({Json::object({{"id", "p-1"}, {"name", "Travel"}, {"isDefault", true}})}));
    CHECK(first->value()["value"]["defaultPreset"]["name"] == Json("Travel"));
    CHECK(first->outcomes.size() == 1);
    call("downloads.presets");
    CHECK(asked("/api/devices") == 1);

    const auto dialog = watch("downloads.presets");
    CHECK(asked("/api/devices") == 2);
    refuse(503);
    CHECK(dialog->value()["failure"]["message"] == Json("Could not load the presets."));
    (*dialog->commands)(WatchCommand::Retry);
    CHECK(asked("/api/devices") == 3);
}

TEST_CASE_FIXTURE(Fixture, "the form is described, filled by a preset and changed")
{
    const Json choices = *Json::parse(R"({"original": {"available": true}, "resolutions": [{"id": "720p", "available": true}, {"id": "1080p", "available": true}],
        "codecs": [{"codec": "h264", "available": true, "hdr": {"available": false}, "rateModes": [{"mode": "quality", "available": true}]}]})");
    const Json first = call("downloads.form", Json::object({{"choices", choices}}))->value();
    CHECK(first["selection"]["resolution"] == Json("1080p"));
    const Json preset = *Json::parse(R"({"id": "p-1", "choices": {"resolution": "720p", "videoCodec": "h264", "rateMode": "quality", "rateValue": 5}})");
    const Json filled = call("downloads.form", Json::object({{"choices", choices}, {"form", first["form"]}, {"preset", preset}}))->value();
    CHECK(filled["form"]["presetId"] == Json("p-1"));
    CHECK(filled["selection"]["rateValue"] == Json(5));
    const Json changed = call("downloads.form", Json::object({{"choices", choices}, {"form", filled["form"]}, {"change", Json::object({{"qualityLevel", 4}})}}))->value();
    CHECK(changed["form"]["presetId"] == Json(""));
    CHECK(changed["selection"]["rateValue"] == Json(4));
}

TEST_CASE_FIXTURE(Fixture, "a size is estimated a moment after the choice and followed until it is there")
{
    const Json selection = Json::object({{"original", true}});
    auto dialog = watch("downloads.estimate", Json::object({{"video", "video-1"}, {"selection", selection}}));
    CHECK(dialog->value()["value"]["text"] == Json("Estimating the size…"));
    clock.advance(std::chrono::milliseconds(399));
    CHECK(asked("/api/downloads/estimates") == 0);
    clock.advance(std::chrono::milliseconds(1));
    CHECK(asked() == "POST /api/downloads/estimates");
    CHECK(http.last().json() == *Json::parse(R"({"video": "video-1", "selection": {"original": true}, "device": {"screenClass": "desktop"}})"));
    answer(estimate("queued", Json::object({{"queuePosition", 2}})), 202);
    CHECK(dialog->value()["value"]["text"] == Json("Waiting for a slot… Position 2"));
    CHECK(dialog->value()["loading"] == Json(true));

    SUBCASE("which the server measures")
    {
        clock.advance(std::chrono::seconds(1));
        CHECK(asked() == "GET /api/downloads/estimates/est-1");
        answer(estimate("running", Json::object({{"progressPercent", 40}})));
        CHECK(dialog->value()["value"]["text"] == Json("Measuring sample encodes… 40%"));
        clock.advance(std::chrono::seconds(1));
        answer(estimate("ready", *Json::parse(R"({"estimatedBytes": 21474836480,
            "quality": {"model": "vmaf", "meanScore": 95.5, "lowScore": 88.2, "samples": 8, "basis": "sdr_approximation"}})")));
        const Json &value = dialog->value()["value"];
        CHECK(dialog->value()["loading"] == Json(false));
        CHECK(value["text"] == Json("Estimated size: 20.0 GB"));
        CHECK(value["qualityText"] == Json("Quality score 95.5, 5th percentile 88.2 · 8 samples · vmaf · an SDR approximation of the HDR picture"));
        CHECK(value["spaceText"] == Json("This is larger than the free space in the downloads folder (10.0 GB)."));
        const auto before = http.count();
        clock.advance(std::chrono::seconds(5));
        CHECK(http.count() == before);
    }
    SUBCASE("unless it cannot, and then it can be asked again")
    {
        clock.advance(std::chrono::seconds(1));
        answer(estimate("failed", Json::object({{"reason", "encoder_unavailable"}})));
        CHECK(dialog->value()["failure"]["message"] == Json("Encoder unavailable."));
        (*dialog->commands)(WatchCommand::Retry);
        CHECK(dialog->value()["loading"] == Json(true));
        clock.settle();
        CHECK(asked() == "POST /api/downloads/estimates");
        refuse(500);
        CHECK(dialog->value()["failure"]["message"] == Json("The request failed."));
    }
    SUBCASE("until the dialog is closed")
    {
        dialog->connection.disconnect();
        clock.advance(std::chrono::seconds(5));
        CHECK(asked("/api/downloads/estimates/est-1") == 0);
    }
}

TEST_CASE_FIXTURE(Fixture, "a choice that has no size says why")
{
    const auto refusalOf = [this](const char *reason) {
        const auto dialog = watch("downloads.estimate", *Json::parse(R"({"video": "video-1", "selection": {"original": false}})"));
        clock.advance(std::chrono::milliseconds(400));
        REQUIRE(asked() == "POST /api/downloads/estimates");
        refuse(422, reason);
        return dialog->value()["failure"]["message"].string();
    };
    CHECK(refusalOf("rate_too_low") == "The target size or bitrate leaves no room for the video beside its audio.");
    CHECK(refusalOf("duration_unknown") == "This choice needs the length of the video, which is unknown.");
}

TEST_CASE_FIXTURE(Fixture, "the storage is told in words")
{
    const auto storage = watch("downloads.storage");
    CHECK(storage->value() == *Json::parse(R"({"folder": "/videos", "storedText": "1.5 KB", "freeText": "10.0 GB"})"));
    local.free = {};
    local.storageChanged();
    clock.settle();
    CHECK(storage->value()["freeText"] == Json("Unknown"));
}
