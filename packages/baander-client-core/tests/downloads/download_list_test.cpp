#include "baander/client/downloads/download_list.h"

#include "downloads/download_requests_fixture.h"

using namespace baander::client;
using namespace baander::client::test;

namespace {

struct Fixture : DownloadRequestsFixture
{
    void open()
    {
        list.setShown(true);
        list.open();
    }
    void read(const Json &downloads)
    {
        REQUIRE(asked() == "GET /api/devices");
        answer(Json::array({thisDevice(), tablet()}));
        REQUIRE(asked() == "GET /api/downloads");
        answer(downloads);
    }
    /** `a saved, b queued` */
    std::string rows() const
    {
        std::string all;
        for (const Json &row : list.state().rows) all += (all.empty() ? "" : ", ") + row["id"].string() + ' ' + row["state"].string();
        return all;
    }
    int reads() { return asked("/api/downloads"); }

    DownloadRequests::Done heard()
    {
        return [this](std::expected<Json, Failure> outcome) { last = std::move(outcome); };
    }

    DownloadRequests requests{clock.loop, api, local, device};
    DownloadList list{clock.loop, api, live, local, requests};
    std::optional<std::expected<Json, Failure>> last;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "local and server downloads of one title form one row and a deleted one disappears at once")
{
    local.files = {localDownload("old", "ready"), localDownload("a", "ready")};
    open();
    // The files here do not wait for the server.
    CHECK(list.state().loading);
    CHECK(rows() == "a saved, old saved");
    read(Json::array({serverDownload("b", "queued"), readyDownload("a", Json::object({{"state", "fetched"}}))}));
    CHECK_FALSE(list.state().loading);
    CHECK(rows() == "b queued, a saved, old saved");
    CHECK(list.state().value["devices"].size() == 2);

    list.remove("a", heard());
    CHECK(rows() == "b queued, old saved");
    CHECK(local.calls == std::vector<std::string>{"remove a"});
    CHECK(asked() == "DELETE /api/downloads/a");
    answer(serverDownload("a", "released"));
    CHECK(last->has_value());
    CHECK(rows() == "b queued, old saved");
}

TEST_CASE_FIXTURE(Fixture, "a download whose deletion the server refuses comes back and is not fetched again")
{
    local.files = {localDownload("a", "transferring")};
    open();
    read(Json::array({readyDownload("a")}));
    list.remove("a", heard());
    CHECK(rows().empty());
    refuse(503, "", "Try later.");
    CHECK(last->error().message == "Try later.");
    CHECK(rows() == "a toFetch");
    list.refresh();
    read(Json::array({readyDownload("a")}));
    CHECK(local.calls == std::vector<std::string>{"remove a"});
}

TEST_CASE_FIXTURE(Fixture, "a file that cannot be deleted keeps its row and the server's copy")
{
    local.files = {localDownload("a", "ready")};
    open();
    read(Json::array({readyDownload("a")}));
    local.refusal = failure("file_busy", "The file is in use.");
    const auto before = http.count();
    list.remove("a", heard());
    CHECK(last->error().message == "The file is in use.");
    CHECK(http.count() == before);
    CHECK(rows() == "a saved");
}

TEST_CASE_FIXTURE(Fixture, "what the server has let go of needs no request")
{
    local.files = {localDownload("a", "missing"), localDownload("b", "ready")};
    open();
    read(Json::array({serverDownload("a", "expired")}));
    const auto before = http.count();
    list.remove("a", heard());
    list.remove("b", heard());
    CHECK(http.count() == before);
    CHECK(rows().empty());
}

TEST_CASE_FIXTURE(Fixture, "a download that is deleted before the server's list is there is deleted on the server too")
{
    local.files = {localDownload("a", "paused")};
    open();
    auto &reading = http.last();
    SUBCASE("while the list is on its way") {}
    SUBCASE("after its read has failed") { refuse(503); }
    const bool isReading = reading.isOpen();
    list.remove("a", heard());
    CHECK(local.calls == std::vector<std::string>{"remove a"});
    CHECK(rows().empty());
    REQUIRE(asked() == "DELETE /api/downloads/a");
    CHECK_FALSE(last);
    SUBCASE("which the server does")
    {
        answer(serverDownload("a", "cancelled", Json::object({{"reason", "member"}})));
        CHECK(last->has_value());
        CHECK(rows().empty());
    }
    SUBCASE("which has never had it")
    {
        refuse(404);
        CHECK(last->has_value());
    }
    SUBCASE("which refuses, and then the row comes back and is not fetched again")
    {
        refuse(503, "", "Try later.");
        CHECK(last->error().message == "Try later.");
        if (isReading) reading.answer(200, Json::object({{"data", Json::array({thisDevice()})}}));
        else {
            list.retry();
            answer(Json::array({thisDevice()}));
        }
        answer(Json::array({readyDownload("a")}));
        CHECK(rows() == "a toFetch");
        CHECK(local.calls == std::vector<std::string>{"remove a"});
    }
}

TEST_CASE_FIXTURE(Fixture, "a deleted download that the server still has is fetched again only when it is asked for")
{
    local.files = {localDownload("a", "ready")};
    SUBCASE("after the server could not be told")
    {
        open();
        read(Json::array({readyDownload("a")}));
        list.remove("a", heard());
        refuse(503);
    }
    SUBCASE("after it was deleted while signed out")
    {
        local.isOnline = false;
        open();
        list.remove("a", heard());
        CHECK(last->has_value());
        CHECK(http.count() == 0);
        local.isOnline = true;
    }
    list.open();
    read(Json::array({readyDownload("a")}));
    CHECK(rows() == "a toFetch");
    CHECK(local.calls == std::vector<std::string>{"remove a"});
    CHECK(list.fetch("a"));
    CHECK(local.calls == std::vector<std::string>{"remove a", "start a"});
    CHECK(local.deletedIds.empty());
}

TEST_CASE_FIXTURE(Fixture, "deleted downloads are remembered until the server has let go of them")
{
    local.deletedIds = {"a", "b", "c", "d"};
    open();
    CHECK(local.deletedIds.size() == 4);
    read(Json::array({readyDownload("a"), serverDownload("b", "cancelled"), serverDownload("c", "expired")}));
    CHECK(local.deletedIds == DownloadIds{"a"});
}

TEST_CASE_FIXTURE(Fixture, "the question before deleting tells of the server's copy when the list is not there yet")
{
    local.files = {localDownload("a", "ready")};
    const auto question = [this] { return list.state().rows.at(0)["deleteText"].string(); };
    open();
    CHECK(question() == "“Night Signal” is deleted from this computer, and the server deletes its copy if it has one.");
    read(Json::array());
    CHECK(question() == "“Night Signal” is deleted from this computer.");
    local.isOnline = false;
    local.accountChanged();
    CHECK(question() == "“Night Signal” is deleted from this computer.");
}

TEST_CASE_FIXTURE(Fixture, "a finished download of this device is fetched once")
{
    goLive();
    open();
    read(Json::array({serverDownload("a", "preparing"), readyDownload("b", Json::object({{"device", "dev-2"}})), serverDownload("c", "fetched")}));
    CHECK(local.calls.empty());
    change("downloads");
    clock.advance(std::chrono::seconds(3));
    read(Json::array({readyDownload("a")}));
    CHECK(local.calls == std::vector<std::string>{"start a"});
    change("downloads");
    clock.advance(std::chrono::seconds(3));
    read(Json::array({readyDownload("a")}));
    CHECK(local.calls == std::vector<std::string>{"start a"});
    CHECK(list.state().value["problem"] == Json(""));
}

TEST_CASE_FIXTURE(Fixture, "a file that could not be fetched by itself says why")
{
    local.refusal = failure("folder_missing", "The folder is gone.");
    open();
    read(Json::array({readyDownload("a")}));
    CHECK(list.state().value["problem"] == Json("The folder is gone."));
    CHECK(rows() == "a toFetch");
}

TEST_CASE_FIXTURE(Fixture, "a failed read is told once and later ones keep the rows")
{
    local.files = {localDownload("old", "ready")};
    open();
    refuse(503, "", "Downloads are not available.");
    CHECK(list.state().failure->message == "Downloads are not available.");
    CHECK(rows() == "old saved");
    list.retry();
    CHECK(list.state().loading);
    CHECK_FALSE(list.state().failure);
    read(Json::array({serverDownload("a", "queued")}));
    list.refresh();
    CHECK_FALSE(list.state().loading);
    refuse(503);
    CHECK_FALSE(list.state().failure);
    CHECK(list.state().outdated);
    CHECK(rows() == "a queued, old saved");
}

TEST_CASE_FIXTURE(Fixture, "signed out the files here stay and the server is not asked")
{
    local.isOnline = false;
    local.files = {localDownload("a", "ready")};
    open();
    CHECK(http.count() == 0);
    CHECK_FALSE(list.state().loading);
    CHECK(rows() == "a saved");

    local.isOnline = true;
    local.accountChanged();
    read(Json::array({serverDownload("b", "queued")}));
    CHECK(rows() == "b queued, a saved");

    local.isOnline = false;
    local.accountChanged();
    CHECK(rows() == "a saved");
}

TEST_CASE_FIXTURE(Fixture, "a queue is looked at again while a download waits in it")
{
    goLive();
    open();
    read(Json::array({serverDownload("a", "queued")}));
    const int before = reads();
    pass(std::chrono::seconds(31));
    read(Json::array({serverDownload("a", "preparing")}));
    CHECK(reads() == before + 1);
    pass(std::chrono::minutes(2));
    CHECK(reads() == before + 1);
}

TEST_CASE_FIXTURE(Fixture, "a confirmed file changes the server's row")
{
    open();
    read(Json::array({readyDownload("a")}));
    local.confirmed("a");
    read(Json::array({serverDownload("a", "fetched")}));
    CHECK(reads() == 2);
}

TEST_CASE_FIXTURE(Fixture, "a retry of a changed source is another download with the same title")
{
    local.titles["a"] = {.kind = "movie", .id = "movie-1", .name = "Night Signal"};
    open();
    read(Json::array({serverDownload("a", "failed", Json::object({{"reason", "source_changed"}}))}));
    list.prepareAgain("a", heard());
    CHECK(list.state().rows[0]["busy"] == Json(true));
    CHECK(asked() == "POST /api/downloads/a/retry");
    SUBCASE("which the server makes")
    {
        answer(serverDownload("b", "queued"), 201);
        CHECK(rows() == "b queued");
        CHECK(list.state().rows[0]["title"] == Json("Night Signal"));
        CHECK(**last == Json::object({{"id", "b"}}));
    }
    SUBCASE("which the server refuses")
    {
        SUBCASE("for good")
        {
            refuse(409, "not_retryable");
            CHECK(last->error().message == "This download cannot be retried.");
        }
        SUBCASE("because the rate no longer has room beside the audio")
        {
            refuse(409, "rate_too_low");
            CHECK(last->error().message == "The target size or bitrate leaves no room for the video beside its audio.");
        }
        CHECK(rows() == "a failed");
        CHECK(list.state().rows[0]["busy"] == Json(false));
    }
}

TEST_CASE_FIXTURE(Fixture, "an answer to an earlier account is not for the list of the next one")
{
    open();
    read(Json::array({serverDownload("a", "failed")}));
    list.prepareAgain("a", heard());
    auto &retry = http.last();
    local.accountChanged();
    read(Json::array());
    retry.answer(200, Json::object({{"data", serverDownload("a", "queued")}}));
    CHECK(rows().empty());
    REQUIRE_FALSE(last->has_value());
    CHECK(last->error().code == "account_changed");
}

TEST_CASE_FIXTURE(Fixture, "an answer that is older than a change does not take it back")
{
    open();
    read(Json::array({serverDownload("a", "failed")}));
    list.refresh();
    auto &older = http.last();
    list.prepareAgain("a", heard());
    older.answer(200, Json::object({{"data", Json::array({thisDevice()})}}));
    CHECK(asked() == "POST /api/downloads/a/retry");
    answer(serverDownload("a", "queued"));
    CHECK(rows() == "a queued");
}

TEST_CASE_FIXTURE(Fixture, "a transfer goes on with the server's address where there is one")
{
    local.files = {localDownload("a", "failed"), localDownload("b", "failed"), localDownload("c", "paused")};
    open();
    read(Json::array({readyDownload("a"), serverDownload("b", "expired")}));
    for (const char *id : {"a", "b", "c"}) CHECK(list.fetch(id));
    CHECK(local.calls == std::vector<std::string>{"start a", "resume b", "resume c"});
}

TEST_CASE_FIXTURE(Fixture, "a new download is in the list at once")
{
    open();
    read(Json::array());
    requests.create(*Json::parse(R"({"video": "video-1", "selection": {"original": true}})"), heard());
    answer(readyDownload("a"), 201);
    CHECK(rows() == "a toFetch");
    // Creating it has started its transfer already.
    CHECK(local.calls == std::vector<std::string>{"start a"});
}

TEST_CASE_FIXTURE(Fixture, "a hidden row is there again when the list is opened again")
{
    open();
    read(Json::array({serverDownload("a", "expired")}));
    list.hide("a");
    CHECK(rows().empty());
    list.open();
    read(Json::array({serverDownload("a", "expired")}));
    CHECK(rows() == "a expired");
}

TEST_CASE_FIXTURE(Fixture, "a finished file is fetched while no screen shows the list")
{
    clock.settle();
    read(Json::array({serverDownload("a", "preparing")}));
    goLive();
    pass(std::chrono::seconds(40));
    const int before = reads();
    change("downloads");
    clock.advance(std::chrono::seconds(1));
    read(Json::array({readyDownload("a")}));
    CHECK(reads() == before + 1);
    CHECK(local.calls == std::vector<std::string>{"start a"});

    // The server tells of every percent of an encode.
    for (int percent = 0; percent < 20; ++percent) {
        change("downloads");
        pass(std::chrono::seconds(1));
    }
    CHECK(reads() == before + 1);
    list.setShown(true);
    clock.advance(std::chrono::milliseconds(100));
    read(Json::array({readyDownload("a")}));
    CHECK(reads() == before + 2);
}

TEST_CASE_FIXTURE(Fixture, "a member who signs in gets the files that wait for this device")
{
    local.isOnline = false;
    clock.settle();
    CHECK(http.count() == 0);
    local.isOnline = true;
    local.accountChanged();
    read(Json::array({readyDownload("a"), readyDownload("b", Json::object({{"device", "dev-2"}}))}));
    CHECK(local.calls == std::vector<std::string>{"start a"});
}

TEST_CASE_FIXTURE(Fixture, "a transfer goes on by itself only when neither the person nor the disk stopped it")
{
    const auto stopped = [](const char *id, const char *status, std::string pause, std::string failure = {}) {
        DownloadRow row = localDownload(id, status);
        row.pauseReason = std::move(pause);
        row.failure = std::move(failure);
        return row;
    };
    local.files = {stopped("quit", "paused", "interrupted"), stopped("lost", "failed", "", "network_error"), stopped("user", "paused", "user"),
                   stopped("full", "paused", "low_space"), stopped("other", "failed", "", "checksum_mismatch"),
                   stopped("gone", "paused", "interrupted"), localDownload("runs", "transferring")};
    open();
    Json downloads = Json::array({serverDownload("gone", "expired")});
    for (const char *id : {"quit", "lost", "user", "full", "other", "runs"}) downloads.append(readyDownload(id));
    read(downloads);
    CHECK(local.calls == std::vector<std::string>{"start quit", "start lost"});
}
