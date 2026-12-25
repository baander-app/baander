#include "baander/client/downloads/download_list.h"

#include "downloads/download_requests_fixture.h"

using namespace baander::client;
using namespace baander::client::test;

namespace {

struct Fixture : DownloadRequestsFixture
{
    void open()
    {
        list.open();
        list.setShown(true);
    }
    /** Answers a read of what the server prepares or keeps. */
    void read(const Json &downloads, int undelivered = 0)
    {
        REQUIRE(asked() == "GET /api/devices");
        answer(Json::array({thisDevice(), tablet()}));
        REQUIRE(lastQuery() == "?list=kept");
        answerList(downloads, undelivered);
    }
    /** Answers a read of a page of those that never reached a device. */
    void readUndelivered(const Json &downloads, const Json &cursor = {})
    {
        REQUIRE(lastQuery().contains("list=undelivered"));
        answerList(downloads, 0, cursor);
    }
    /** Of the last request for a list, or empty for another request. */
    std::string lastQuery()
    {
        const std::string target = http.last().target();
        const auto query = target.find("/api/downloads?");
        return query == std::string::npos ? std::string() : target.substr(query + std::string_view("/api/downloads").size());
    }
    /** `a saved, b queued` */
    std::string rows() const
    {
        std::string all;
        for (const Json &row : list.state().rows) all += (all.empty() ? "" : ", ") + row["id"].string() + ' ' + row["state"].string();
        return all;
    }
    int reads() { return asked("/api/downloads"); }
    /** The server tells of a change, and answers the read that follows. */
    void readAgain(const Json &downloads, int undelivered)
    {
        change("downloads");
        clock.advance(std::chrono::seconds(1));
        read(downloads, undelivered);
    }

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
    answer(serverDownload("a", "cancelled", Json::object({{"reason", "member"}})));
    CHECK(last->has_value());
    CHECK(rows() == "b queued, old saved");
    CHECK(asked() == "DELETE /api/downloads/a");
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
    read(Json::array());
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
    read(Json::array({readyDownload("a")}));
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
    read(Json::array(), 1);
    readUndelivered(Json::array({serverDownload("a", "failed", Json::object({{"reason", "source_changed"}}))}));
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
    read(Json::array(), 1);
    readUndelivered(Json::array({serverDownload("a", "failed")}));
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
    read(Json::array(), 1);
    readUndelivered(Json::array({serverDownload("a", "failed")}));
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
    read(Json::array({readyDownload("a")}));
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

TEST_CASE_FIXTURE(Fixture, "a list that begins anew tells nothing of the one before")
{
    local.refusal = failure("folder_missing", "The folder is gone.");
    open();
    read(Json::array({readyDownload("a")}), 1);
    readUndelivered(Json::array({serverDownload("b", "failed")}));
    std::vector<ResourceState> told;
    const Connection connection = list.changed.connect([&] { told.push_back(list.state()); });
    list.open();
    REQUIRE_FALSE(told.empty());
    for (const ResourceState &state : told) {
        CHECK(state.loading);
        CHECK(state.rows.empty());
        CHECK(state.value["problem"] == Json(""));
    }
}

TEST_CASE_FIXTURE(Fixture, "a hidden row is there again when the list is opened again")
{
    const auto show = [this] {
        read(Json::array(), 1);
        readUndelivered(Json::array({serverDownload("a", "released")}));
    };
    open();
    show();
    list.hide("a");
    CHECK(rows().empty());
    list.open();
    show();
    CHECK(rows() == "a released");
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
    Json downloads = Json::array();
    for (const char *id : {"quit", "lost", "user", "full", "other", "runs"}) downloads.append(readyDownload(id));
    read(downloads);
    CHECK(local.calls == std::vector<std::string>{"start quit", "start lost"});
}

TEST_CASE_FIXTURE(Fixture, "the undelivered downloads come in pages among the others, the newest first")
{
    const auto at = [](const char *time) { return Json::object({{"createdAt", time}}); };
    local.files = {localDownload("here", "ready")};
    local.files[0].order.requestedAt = parseIsoTime("2026-03-01T00:00:00Z");
    open();
    read(Json::array({readyDownload("new", at("2026-05-01T00:00:00Z")), readyDownload("old", at("2025-01-01T00:00:00Z"))}), 3);
    CHECK(lastQuery() == "?limit=50&list=undelivered");
    CHECK(rows() == "new toFetch, here saved, old toFetch");
    CHECK(list.state().loadingMore);
    CHECK_FALSE(list.state().complete);
    CHECK(local.calls == std::vector<std::string>{"start new", "start old"});

    readUndelivered(Json::array({serverDownload("failed", "failed", at("2026-04-01T00:00:00Z")), serverDownload("removed", "released", at("2026-02-01T00:00:00Z"))}),
                    "removed");
    CHECK(rows() == "new toFetch, failed failed, here saved, removed released, old toFetch");
    CHECK_FALSE(list.state().loadingMore);
    CHECK_FALSE(list.state().complete);

    list.more();
    CHECK(list.state().loadingMore);
    CHECK(lastQuery() == "?cursor=removed&limit=50&list=undelivered");
    SUBCASE("to the last one")
    {
        readUndelivered(Json::array({serverDownload("first", "cancelled", at("2024-01-01T00:00:00Z"))}));
        CHECK(rows() == "new toFetch, failed failed, here saved, removed released, old toFetch, first cancelled");
        CHECK(list.state().complete);
    }
    SUBCASE("and a page that does not come is asked for again")
    {
        refuse(400, "", "Not now.");
        CHECK(list.state().moreFailure->message == "Not now.");
        CHECK_FALSE(list.state().failure);
        CHECK_FALSE(list.state().complete);
        CHECK(list.state().rows.size() == 5);
        list.more();
        CHECK(lastQuery() == "?cursor=removed&limit=50&list=undelivered");
    }
}

TEST_CASE_FIXTURE(Fixture, "the first page of undelivered downloads leaves the other rows when it does not come")
{
    open();
    read(Json::array({serverDownload("a", "queued")}), 1);
    refuse(400, "", "Not now.");
    CHECK(rows() == "a queued");
    CHECK(list.state().moreFailure->message == "Not now.");
    CHECK_FALSE(list.state().complete);
    list.more();
    CHECK(list.state().loadingMore);
    CHECK_FALSE(list.state().moreFailure);
    readUndelivered(Json::array({serverDownload("b", "failed")}));
    CHECK(rows() == "a queued, b failed");
    CHECK(list.state().complete);
}

TEST_CASE_FIXTURE(Fixture, "the undelivered downloads are read again when their number changes")
{
    goLive();
    open();
    read(Json::array({serverDownload("a", "preparing"), serverDownload("b", "preparing")}));
    CHECK(lastQuery() == "?list=kept");
    CHECK(list.state().complete);

    std::vector<std::string> told;
    const Connection connection = list.changed.connect([&] { told.push_back(rows()); });
    readAgain(Json::array({serverDownload("b", "preparing")}), 1);
    FakeHttp::Exchange &undelivered = http.last();
    CHECK(lastQuery().contains("list=undelivered"));
    readAgain(Json::array({serverDownload("b", "preparing")}), 1);
    // The row stays while its new state is asked for.
    CHECK_FALSE(told.empty());
    for (const std::string &shown : told) CHECK(shown.contains("a preparing"));
    undelivered.answer(200, Json::object({
        {"data", Json::array({serverDownload("a", "failed", Json::object({{"reason", "encode_failed"}}))})},
        {"meta", Json::object({{"nextCursor", {}}, {"undelivered", 1}})},
    }));
    CHECK(rows() == "b preparing, a failed");
    CHECK(list.state().rows[1]["statusText"] == Json("Encoding failed"));
    readAgain(Json::array({serverDownload("b", "preparing")}), 1);
    CHECK(lastQuery() == "?list=kept");
    CHECK(rows() == "b preparing, a failed");
    readAgain(Json::array(), 0);
    CHECK(rows().empty());
    CHECK(lastQuery() == "?list=kept");
}

TEST_CASE_FIXTURE(Fixture, "the undelivered downloads are read again when others take their place")
{
    goLive();
    open();
    read(Json::array({serverDownload("a", "preparing")}), 1);
    readUndelivered(Json::array({serverDownload("b", "failed")}));
    SUBCASE("among them one that was kept")
    {
        readAgain(Json::array(), 1);
        CHECK(rows() == "b failed, a preparing");
        readUndelivered(Json::array({serverDownload("a", "failed")}));
        CHECK(rows() == "a failed");
    }
    SUBCASE("after one was asked for again elsewhere")
    {
        readAgain(Json::array({serverDownload("a", "preparing"), serverDownload("b", "queued")}), 1);
        readUndelivered(Json::array({serverDownload("c", "failed")}));
        CHECK(rows() == "a preparing, b queued, c failed");
    }
    SUBCASE("while no screen showed the list")
    {
        list.setShown(false);
        const int before = reads();
        list.setShown(true);
        CHECK(reads() == before + 1);
        readUndelivered(Json::array({serverDownload("c", "failed")}));
        CHECK(rows() == "a preparing, c failed");
    }
}

TEST_CASE_FIXTURE(Fixture, "a download that fails while the undelivered ones are read keeps its row until it is one of them")
{
    goLive();
    open();
    read(Json::array({serverDownload("a", "preparing")}), 1);
    FakeHttp::Exchange &first = http.last();
    readAgain(Json::array(), 2);
    CHECK(lastQuery() == "?list=kept");
    CHECK(rows() == "a preparing");
    first.answer(200, Json::object({{"data", Json::array({serverDownload("b", "failed")})}, {"meta", Json::object({{"nextCursor", {}}})}}));
    CHECK(rows() == "b failed, a preparing");
    readUndelivered(Json::array({serverDownload("a", "failed"), serverDownload("b", "failed")}));
    CHECK(rows() == "a failed, b failed");
}

TEST_CASE_FIXTURE(Fixture, "a download that has failed keeps its row when the undelivered ones do not come")
{
    goLive();
    open();
    read(Json::array({serverDownload("a", "preparing")}), 1);
    readUndelivered(Json::array({serverDownload("b", "failed")}));
    readAgain(Json::array(), 2);
    CHECK(lastQuery().contains("list=undelivered"));
    refuse(503);
    CHECK(rows() == "b failed, a preparing");
    CHECK(list.state().outdated);
    clock.advance(std::chrono::seconds(2));
    readUndelivered(Json::array({serverDownload("a", "failed"), serverDownload("b", "failed")}));
    CHECK(rows() == "a failed, b failed");
    CHECK_FALSE(list.state().outdated);
}

TEST_CASE_FIXTURE(Fixture, "every page that is shown is read again")
{
    goLive();
    open();
    read(Json::array(), 2);
    readUndelivered(Json::array({serverDownload("a", "failed")}), "a");
    list.more();
    readUndelivered(Json::array({serverDownload("b", "failed")}));
    CHECK(rows() == "a failed, b failed");
    const auto readPages = [this] {
        CHECK(rows() == "a failed, b failed");
        CHECK(lastQuery() == "?limit=50&list=undelivered");
        readUndelivered(Json::array({serverDownload("c", "failed"), serverDownload("a", "failed")}), "a");
        CHECK(rows() == "a failed, b failed");
        CHECK(lastQuery() == "?cursor=a&limit=50&list=undelivered");
        readUndelivered(Json::array({serverDownload("b", "failed")}));
        CHECK(rows() == "c failed, a failed, b failed");
    };
    SUBCASE("when their number has changed")
    {
        readAgain(Json::array(), 3);
        readPages();
    }
    SUBCASE("when the person asks for it")
    {
        list.refresh();
        read(Json::array(), 2);
        readPages();
    }
    SUBCASE("when the person tries again")
    {
        list.retry();
        read(Json::array(), 2);
        readPages();
    }
}

TEST_CASE_FIXTURE(Fixture, "a retry that fails again at once shows the new reason")
{
    goLive();
    open();
    read(Json::array(), 1);
    readUndelivered(Json::array({serverDownload("a", "failed", Json::object({{"reason", "encode_failed"}}))}));
    list.prepareAgain("a", heard());
    SUBCASE("in a later answer")
    {
        answer(serverDownload("a", "queued"));
        CHECK(rows() == "a queued");
        readAgain(Json::array(), 1);
    }
    SUBCASE("in the answer to it")
    {
        answer(serverDownload("a", "failed", Json::object({{"reason", "source_unavailable"}})));
        CHECK(rows() == "a failed");
        read(Json::array(), 1);
    }
    readUndelivered(Json::array({serverDownload("a", "failed", Json::object({{"reason", "source_unavailable"}}))}));
    CHECK(rows() == "a failed");
    CHECK(list.state().rows[0]["statusText"] == Json("Source unavailable"));
}

TEST_CASE_FIXTURE(Fixture, "a new download that has failed at once is in the list")
{
    open();
    read(Json::array());
    requests.create(*Json::parse(R"({"video": "video-1", "selection": {"original": true}})"), heard());
    answer(serverDownload("a", "failed", Json::object({{"reason", "server_storage_full"}})), 201);
    CHECK(rows() == "a failed");
    read(Json::array(), 1);
    readUndelivered(Json::array({serverDownload("a", "failed", Json::object({{"reason", "server_storage_full"}}))}));
    CHECK(rows() == "a failed");
}

TEST_CASE_FIXTURE(Fixture, "the undelivered downloads are not read while no screen shows the list")
{
    clock.settle();
    read(Json::array(), 2);
    CHECK(lastQuery() == "?list=kept");
    CHECK(list.state().complete);
    list.setShown(true);
    readUndelivered(Json::array({serverDownload("a", "failed"), serverDownload("b", "released")}));
    CHECK(rows() == "a failed, b released");

    list.setShown(false);
    list.refresh();
    read(Json::array());
    std::string told;
    const Connection connection = list.changed.connect([&] { told = "rows: " + rows(); });
    list.setShown(true);
    CHECK(told == "rows: ");

    local.isOnline = false;
    local.accountChanged();
    CHECK(rows().empty());
    CHECK(list.state().complete);
}
