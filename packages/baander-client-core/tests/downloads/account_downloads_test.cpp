#include "baander/client/downloads/account_downloads.h"

#include "downloads/transfer_fixture.h"
#include "media/api_fixture.h"
#include "support/stored_entries.h"

#include <doctest/doctest.h>

#include <memory>

using namespace baander::client;
using namespace baander::client::test;
using namespace std::chrono_literals;

namespace {

const std::string kAlice = "user_00000000000000001";
const std::string kBob = "user_00000000000000002";
const std::string kHome = "https://tv.baander.app";
const std::string kFile = "the bytes of a prepared film";
const Json kTaken = Json::object({{"data", Json::object()}});
const DownloadTitle kTitle{.kind = "movie", .id = "movie_000000000000001", .name = "A Film"};

Json serverRow(const std::string &id = kDownload)
{
    return Json::object({
        {"id", id},
        {"video", "video_000000000000001"},
        {"state", "ready"},
        {"transferUrl", "/api/downloads/" + id + "/file?chain=chain&token=token"},
        {"sha256", digestOf(kFile)},
        {"fileBytes", kFile.size()},
        {"selection", Json::object({{"original", false}})},
    });
}

/** A client whose member's requests and transfers go to servers of the test. */
struct Fixture : ApiFixture
{
    explicit Fixture(bool hasFiles = true) : files_(hasFiles ? &files : nullptr) { restart(); }

    void restart()
    {
        downloads.reset();
        downloads = std::make_unique<AccountDownloads>(clock.loop, api, fileHttp, storage, files_, log,
                                                       AccountDownloads::Options{.defaultFolder = "/videos"});
    }

    void signIn(const std::string &user) { downloads->setMember(user); }
    void signOut() { downloads->setMember(std::nullopt); }

    /** Fetches a file to its end. The confirmation waits for its answer. */
    void fetch(const std::string &id = kDownload)
    {
        REQUIRE(downloads->start(serverRow(id), kTitle));
        server.serve(kFile);
        files.finishDigests();
        clock.settle();
        REQUIRE(downloads->find(id) != nullptr);
        REQUIRE(downloads->find(id)->status == "ready");
    }

    /** The requests to the member's server for this action, in their order. */
    std::vector<FakeHttp::Exchange *> asked(std::string_view action)
    {
        std::vector<FakeHttp::Exchange *> found;
        for (std::size_t i = 0; i < http.count(); ++i) {
            if (http.at(i).request.url.path().ends_with(action)) found.push_back(&http.at(i));
        }
        return found;
    }
    std::vector<std::string> ids() const
    {
        std::vector<std::string> found;
        for (const DownloadRow &row : downloads->rows()) found.push_back(row.downloadId);
        return found;
    }

    FakeHttp fileHttp;
    FakeStorage storage;
    FakeFiles files;
    FakeLog log;
    FileServer server{fileHttp, files, {}};
    std::unique_ptr<AccountDownloads> downloads;

private:
    Files *files_;
};

Connection countedBy(int &count, Signal<> &signal)
{
    return signal.connect([&count] { ++count; });
}

} // namespace

TEST_CASE("a finished file is confirmed once")
{
    Fixture f;
    f.signIn(kAlice);
    CHECK(f.downloads->shown() == memberOf(kAlice, kHome));
    CHECK(f.downloads->online());
    std::vector<std::string> confirmed;
    const Connection connection = f.downloads->confirmed.connect([&](const std::string &id) { confirmed.push_back(id); });
    f.files.free = 1'000'000;
    f.fetch();

    const DownloadRow &row = f.downloads->rows().at(0);
    CHECK(row.title == kTitle);
    CHECK(row.path == "/videos/A Film.mp4");
    CHECK(f.downloads->storedBytes() == static_cast<std::int64_t>(kFile.size()));
    CHECK(f.downloads->freeBytes() == 1'000'000);
    CHECK(f.fileHttp.last().header("Authorization").empty());

    REQUIRE(f.asked("/fetched").size() == 1);
    FakeHttp::Exchange &request = *f.asked("/fetched")[0];
    CHECK(request.target() == "https://tv.baander.app/api/downloads/download_000000000001/fetched");
    CHECK(request.json() == Json::object({{"sha256", digestOf(kFile)}}));
    CHECK(request.header("Authorization") == "DPoP access");
    f.downloads->sync();
    CHECK(f.asked("/fetched").size() == 1);
    request.answer(200, kTaken);
    CHECK(confirmed == std::vector{kDownload});

    f.restart();
    f.signIn(kAlice);
    CHECK(f.downloads->find(kDownload)->status == "ready");
    CHECK(f.asked("/fetched").size() == 1);
}

TEST_CASE("the title of a queued download names its file after a restart")
{
    Fixture f;
    f.signIn(kAlice);
    f.downloads->rememberTitle(kDownload, kTitle);
    CHECK(f.downloads->rows().empty());
    CHECK(f.downloads->accounts().empty());
    f.restart();
    f.signIn(kAlice);
    CHECK(f.downloads->titleOf(kDownload) == kTitle);
    CHECK_FALSE(f.downloads->titleOf("download_000000000002"));
    REQUIRE(f.downloads->start(serverRow()));
    CHECK(f.downloads->rows().empty());
    f.clock.settle();
    CHECK(f.downloads->find(kDownload)->fileName == "A Film.mp4");
    CHECK(f.downloads->find(kDownload)->title == kTitle);
    f.signIn(kBob);
    CHECK_FALSE(f.downloads->titleOf(kDownload));
}

TEST_CASE("a download that this screen has not asked for has the name and the title of the server's row")
{
    Fixture f;
    f.signIn(kAlice);
    f.downloads->rememberTitle("remembered", {.kind = "", .id = "", .name = "My Pilot"});
    Json row = serverRow();
    row.set("fileName", "Night Signal - S01E02 - Pilot.mkv").set("selection", Json::object({{"original", true}})).set("createdAt", "2026-12-21T09:00:00Z");
    row.set("title", *Json::parse(R"({"name": "Pilot", "kind": "episode", "id": "episode_0000000000001", "year": 2020, "series": "Night Signal",
        "seasonNumber": 1, "episodeNumber": 2})"));
    REQUIRE(f.downloads->start(row));
    f.server.serve(kFile, "\"one\"", {{"Content-Disposition", "attachment"}});
    f.files.finishDigests();
    f.clock.settle();
    const DownloadRow &saved = *f.downloads->find(kDownload);
    CHECK(saved.path == "/videos/Night Signal - S01E02 - Pilot.mkv");
    CHECK(saved.order == DownloadOrder{.choice = "Original", .meanScore = {}, .requestedAt = parseIsoTime("2026-12-21T09:00:00Z")});
    CHECK(saved.title == DownloadTitle{.kind = "episode", .id = "episode_0000000000001", .name = "Night Signal · S01 E02 · Pilot"});
    CHECK(f.downloads->reportProgress(kDownload, 30, "pause"));
    REQUIRE(f.asked("/progress").size() == 1);
    CHECK(f.asked("/progress")[0]->json()["titleKind"] == Json("episode"));
    CHECK(f.asked("/progress")[0]->json()["titleId"] == Json("episode_0000000000001"));

    // What the screen remembered stays, and the row adds what it lacks.
    row.set("id", "remembered");
    REQUIRE(f.downloads->start(row));
    f.clock.settle();
    CHECK(f.downloads->find("remembered")->title == DownloadTitle{.kind = "episode", .id = "episode_0000000000001", .name = "My Pilot"});

    // A title that is gone, or one that playback cannot be reported for.
    for (const char *title : {"null", R"({"name": "", "kind": "disc", "id": "x"})", R"({"name": "", "kind": "movie", "id": "../x"})"}) {
        row.set("id", "gone").set("title", *Json::parse(title)).set("fileName", {});
        REQUIRE(f.downloads->start(row));
        f.clock.settle();
        CHECK(f.downloads->find("gone")->title == DownloadTitle{.kind = "", .id = "", .name = "video_000000000000001"});
        CHECK(f.downloads->find("gone")->fileName == "video_000000000000001.mp4");
        CHECK(f.downloads->remove("gone"));
        f.clock.settle();
    }
}

TEST_CASE("the place in a file is kept for its next playback, with or without a server")
{
    Fixture f;
    f.signIn(kAlice);
    f.fetch();
    Json unknown = serverRow("unknown");
    REQUIRE(f.downloads->start(unknown));
    f.clock.settle();
    int lists = 0;
    const Connection connection = countedBy(lists, f.downloads->rowsChanged);
    CHECK(f.downloads->reportProgress(kDownload, 2400, "pause"));
    CHECK(f.downloads->find(kDownload)->positionSeconds == 2400);
    CHECK(lists == 1);
    // Its title is not known to the server, but the person goes on where they left it.
    CHECK_FALSE(f.downloads->reportProgress("unknown", 90, "pause"));
    CHECK(f.downloads->find("unknown")->positionSeconds == 90);

    f.restart();
    f.signIn(kAlice);
    CHECK(f.downloads->find(kDownload)->positionSeconds == 2400);
    CHECK(f.downloads->reportProgress(kDownload, 600, "pause"));
    CHECK(f.downloads->find(kDownload)->positionSeconds == 600);
    CHECK(f.downloads->reportProgress(kDownload, 7200, "end"));
    CHECK(f.downloads->find(kDownload)->positionSeconds == 0);
}

TEST_CASE("a file that is prepared and fetched again during its confirmation is confirmed again")
{
    Fixture f;
    f.signIn(kAlice);
    f.fetch();
    REQUIRE(f.asked("/fetched").size() == 1);
    f.files.contents.clear();
    const std::string prepared = "the bytes of another encode";
    Json row = serverRow();
    row.set("sha256", digestOf(prepared)).set("fileBytes", prepared.size());
    REQUIRE(f.downloads->start(row));
    f.server.serve(prepared, "\"two\"");
    f.files.finishDigests();
    f.clock.settle();
    CHECK(f.asked("/fetched").size() == 1);
    f.asked("/fetched")[0]->answer(200, kTaken);
    REQUIRE(f.asked("/fetched").size() == 2);
    CHECK(f.asked("/fetched")[1]->json()["sha256"].string() == digestOf(prepared));
    f.asked("/fetched")[1]->answer(200, kTaken);
    f.clock.advance(5min);
    CHECK(f.asked("/fetched").size() == 2);
}

TEST_CASE("a download that was deleted while signed out is remembered for its account")
{
    Fixture f;
    f.signIn(kAlice);
    f.fetch();
    f.signOut();
    CHECK(f.downloads->remove(kDownload));
    f.downloads->setDeleted({kDownload});
    f.clock.settle();
    CHECK(f.downloads->deleted().empty());
    f.restart();
    f.signIn(kBob);
    CHECK(f.downloads->deleted().empty());
    f.signIn(kAlice);
    CHECK(f.downloads->deleted() == DownloadIds{kDownload});
}

TEST_CASE("an undelivered confirmation is repeated each minute until the server takes it")
{
    Fixture f;
    f.signIn(kAlice);
    f.fetch();
    f.asked("/fetched").back()->answer(503);
    f.clock.advance(59s);
    CHECK(f.asked("/fetched").size() == 1);
    f.clock.advance(1s);
    REQUIRE(f.asked("/fetched").size() == 2);
    f.asked("/fetched").back()->fail(HttpError::Unreachable);
    f.restart();
    f.signIn(kAlice);
    REQUIRE(f.asked("/fetched").size() == 3);
    f.asked("/fetched").back()->answer(200, kTaken);
    f.clock.advance(5min);
    CHECK(f.asked("/fetched").size() == 3);
}

TEST_CASE("a refused confirmation is not repeated, and one for a file prepared again waits for the next occasion")
{
    Fixture f;
    f.signIn(kAlice);
    f.fetch();
    f.asked("/fetched").back()->answer(409, refusal("No."));
    f.clock.advance(5min);
    CHECK(f.asked("/fetched").size() == 1);
    f.downloads->sync();
    REQUIRE(f.asked("/fetched").size() == 2);
    int confirmed = 0;
    const Connection connection = f.downloads->confirmed.connect([&](const std::string &) { ++confirmed; });
    f.asked("/fetched").back()->answer(410, refusal("No."));
    f.downloads->sync();
    CHECK(f.asked("/fetched").size() == 2);
    CHECK(confirmed == 0);
    CHECK(f.downloads->find(kDownload)->status == "ready");
}

TEST_CASE("progress made offline is sent for its own account only")
{
    Fixture f;
    f.signIn(kAlice);
    f.fetch();
    f.asked("/fetched").back()->answer(200, kTaken);

    f.signOut();
    CHECK_FALSE(f.downloads->online());
    CHECK(f.downloads->shown() == memberOf(kAlice, kHome));
    CHECK(f.downloads->rows().size() == 1);
    CHECK(f.downloads->reportProgress(kDownload, 61.5, "pause"));
    f.clock.advance(5min);

    f.signIn(kBob);
    CHECK(f.downloads->shown() == memberOf(kBob, kHome));
    CHECK(f.downloads->online());
    CHECK(f.downloads->rows().empty());
    CHECK(f.downloads->accounts() == std::vector{memberOf(kAlice, kHome)});
    // The film that Alice started plays on.
    CHECK(f.downloads->reportProgress(kDownload, 90, "pause"));
    f.clock.advance(5min);
    CHECK(f.asked("/progress").empty());

    // The same public id at another server is another person.
    f.api.setServer(*Url::parse("https://other.baander.app"));
    f.signIn(kAlice);
    CHECK(f.downloads->rows().empty());
    CHECK(f.asked("/progress").empty());

    f.api.setServer(*Url::parse(kHome));
    f.signIn(kAlice);
    REQUIRE(f.asked("/progress").size() == 1);
    FakeHttp::Exchange &request = *f.asked("/progress")[0];
    CHECK(request.target() == "https://tv.baander.app/api/activity/videos/video_000000000000001/progress");
    CHECK(request.json() == *Json::parse(R"({"titleKind": "movie", "titleId": "movie_000000000000001", "positionSeconds": 90,
        "action": "pause", "reportedAt": "2026-12-22T12:05:00.000Z"})"));
    request.answer(200, kTaken);
    f.downloads->sync();
    CHECK(f.asked("/progress").size() == 1);
}

TEST_CASE("what an earlier client left is sent, each for its account")
{
    Fixture f;
    f.storage = storedByEarlierClient();
    f.restart();
    f.api.setServer(*Url::parse("http://media.baander.app"));
    CHECK(f.downloads->accounts().size() == 2);
    CHECK_FALSE(f.downloads->shown());
    f.signIn("user_bo000000000000001");
    CHECK(f.ids() == std::vector<std::string>{"download_paused0000001", "download_refused000001"});
    CHECK(f.asked("/fetched").empty());
    REQUIRE(f.asked("/progress").size() == 1);
    CHECK(f.asked("/progress")[0]->json()["titleId"].string() == "movie_bosfilm000000001");

    f.signIn("user_anna0000000000001");
    CHECK(f.ids() == std::vector<std::string>{"download_ready00000001", "download_running000001"});
    CHECK(f.downloads->find("download_ready00000001")->status == "missing");
    CHECK(f.downloads->find("download_running000001")->pauseReason == "interrupted");
    REQUIRE(f.asked("/fetched").size() == 1);
    CHECK(f.asked("/fetched")[0]->request.url.path() == "/api/downloads/download_ready00000001/fetched");
    REQUIRE(f.asked("/progress").size() == 2);
    CHECK(f.asked("/progress")[1]->json()["titleId"].string() == "movie_havetsoe00000001");
}

TEST_CASE("a refused report is dropped, and one that was not delivered holds up the later ones")
{
    Fixture f;
    f.signIn(kAlice);
    std::vector<std::string> dropped;
    const Connection connection = f.downloads->progressDropped.connect([&](const std::string &video) { dropped.push_back(video); });
    for (const char *id : {"first", "second", "third"}) {
        Json row = serverRow(id);
        row.set("video", std::string("video_") + id);
        REQUIRE(f.downloads->start(row, kTitle));
        f.server.serve(kFile);
        f.files.finishDigests();
    }
    f.clock.settle();
    f.signOut();
    for (const char *id : {"first", "second", "third"}) {
        CHECK(f.downloads->reportProgress(id, 5, "end"));
        f.clock.advance(1min);
    }
    f.signIn(kAlice);
    f.asked("/progress").back()->answer(404, refusal("No."));
    CHECK(dropped == std::vector<std::string>{"video_first"});
    REQUIRE(f.asked("/progress").size() == 2);
    f.asked("/progress").back()->answer(503);
    CHECK(f.asked("/progress").size() == 2);
    f.clock.advance(1min);
    REQUIRE(f.asked("/progress").size() == 3);
    CHECK(f.asked("/progress").back()->request.url.path() == "/api/activity/videos/video_second/progress");
    f.asked("/progress").back()->answer(200, kTaken);
    CHECK(f.asked("/progress").back()->request.url.path() == "/api/activity/videos/video_third/progress");
    f.asked("/progress").back()->answer(200, kTaken);
    CHECK(dropped.size() == 1);
    f.clock.advance(5min);
    CHECK(f.asked("/progress").size() == 4);
}

TEST_CASE("something else at the server's address takes no report and confirms no file")
{
    Fixture f;
    f.signIn(kAlice);
    f.fetch();
    int dropped = 0;
    const Connection connection = f.downloads->progressDropped.connect([&](const std::string &) { ++dropped; });
    REQUIRE(f.downloads->reportProgress(kDownload, 61.5, "pause"));
    int status = 0;
    SUBCASE("which has a page for everything") { status = 200; }
    SUBCASE("which knows none of the requests") { status = 404; }
    f.asked("/fetched").back()->answer(status);
    f.asked("/progress").back()->answer(status);
    f.clock.advance(1min);
    REQUIRE(f.asked("/fetched").size() == 2);
    REQUIRE(f.asked("/progress").size() == 2);
    f.asked("/fetched").back()->answer(200, kTaken);
    f.asked("/progress").back()->answer(200, kTaken);
    f.clock.advance(5min);
    CHECK(f.asked("/fetched").size() == 2);
    CHECK(f.asked("/progress").size() == 2);
    CHECK(dropped == 0);
}

TEST_CASE("an answer to an earlier session starts nothing in the next one, but settles its report")
{
    Fixture f;
    f.signIn(kAlice);
    f.fetch();
    Json other = serverRow("download_000000000002");
    other.set("video", "video_000000000000002");
    CHECK(f.downloads->start(other, kTitle));
    CHECK(f.downloads->reportProgress(kDownload, 5, "pause"));
    CHECK(f.downloads->reportProgress("download_000000000002", 6, "pause"));
    REQUIRE(f.asked("/progress").size() == 1);
    f.signIn(kBob);
    f.asked("/fetched")[0]->answer(503);
    f.asked("/progress")[0]->answer(200, kTaken);
    f.clock.advance(5min);
    CHECK(f.asked("/progress").size() == 1);
    f.signIn(kAlice);
    CHECK(f.asked("/fetched").size() == 2);
    REQUIRE(f.asked("/progress").size() == 2);
    CHECK(f.asked("/progress")[1]->json()["positionSeconds"].number() == 6);
}

TEST_CASE("signed out the only account is shown, or the one that was chosen")
{
    Fixture f;
    f.signIn(kAlice);
    f.fetch("first");
    f.signOut();
    CHECK(f.downloads->shown() == memberOf(kAlice, kHome));
    CHECK(f.downloads->start(serverRow()).error().message == "Sign in to fetch this download.");

    f.signIn(kBob);
    f.fetch("second");
    // While somebody is signed in, nobody else's downloads are shown.
    f.downloads->show(memberOf(kAlice, kHome));
    CHECK(f.ids() == std::vector<std::string>{"second"});
    CHECK(f.downloads->remove("first").error().code == "download_not_deleted");
    CHECK(f.files.contents.size() == 2);

    f.signOut();
    CHECK_FALSE(f.downloads->shown());
    CHECK(f.downloads->rows().empty());
    CHECK(f.downloads->accounts().size() == 2);
    f.downloads->show(memberOf(kBob, kHome));
    CHECK(f.ids() == std::vector<std::string>{"second"});
    CHECK_FALSE(f.downloads->online());
    CHECK(f.downloads->remove("second"));
    f.clock.settle();
    f.signIn(kAlice);
    f.signOut();
    CHECK(f.downloads->shown() == memberOf(kAlice, kHome));
}

TEST_CASE("a member without a usable id sees nobody's downloads")
{
    Fixture f;
    f.signIn(kAlice);
    f.fetch();
    f.signIn("");
    CHECK_FALSE(f.downloads->shown());
    CHECK(f.downloads->rows().empty());
}

TEST_CASE("another folder is for later downloads")
{
    Fixture f;
    f.signIn(kAlice);
    f.fetch();
    int changed = 0;
    const Connection connection = countedBy(changed, f.downloads->folderChanged);
    CHECK(f.downloads->setFolder("/films"));
    CHECK(changed == 1);
    CHECK(f.downloads->folder() == "/films");
    f.fetch("download_000000000002");
    CHECK(f.downloads->find("download_000000000002")->path == "/films/A Film.mp4");
    CHECK(f.downloads->find(kDownload)->path == "/videos/A Film.mp4");
    CHECK(f.downloads->storedBytes() == 2 * static_cast<std::int64_t>(kFile.size()));

    CHECK(f.downloads->setFolder("").error().message == "Choose a folder on this computer.");
    f.files.readOnly = true;
    CHECK(f.downloads->setFolder("/cdrom").error().message == "Bånder cannot store files in /cdrom. Choose another folder.");
    f.files.readOnly = false;
    f.storage.writeFailure = "No space left on device";
    CHECK(f.downloads->setFolder("/other").error().message == "Could not save the downloads folder.");
    CHECK(f.downloads->folder() == "/films");
    CHECK(changed == 1);
}

TEST_CASE("a file that went and came back")
{
    Fixture f;
    f.signIn(kAlice);
    f.fetch();
    CHECK(f.downloads->file(kDownload) == "/videos/A Film.mp4");
    auto file = f.files.contents.extract("/videos/A Film.mp4");
    CHECK(f.downloads->file(kDownload).error().message == "The file is no longer in its folder.");
    CHECK(f.downloads->find(kDownload)->status == "missing");
    CHECK(f.downloads->storedBytes() == 0);
    f.files.contents.insert(std::move(file));
    f.downloads->refresh();
    CHECK(f.downloads->find(kDownload)->status == "ready");

    int storage = 0;
    const Connection connection = countedBy(storage, f.downloads->storageChanged);
    CHECK(f.downloads->remove(kDownload));
    f.clock.settle();
    CHECK(f.downloads->rows().empty());
    CHECK(f.files.contents.empty());
    CHECK(storage == 1);
    CHECK(f.downloads->remove(kDownload).error().message == "Could not delete the file from the downloads folder.");
    CHECK(f.downloads->resume(kDownload).error().message == "This download can no longer be resumed.");
}

TEST_CASE("bytes that arrive change a row and not the list")
{
    Fixture f;
    f.signIn(kAlice);
    REQUIRE(f.downloads->start(serverRow(), kTitle));
    f.server.head(kFile);
    f.clock.settle();
    CHECK(f.downloads->find(kDownload)->status == "transferring");
    int lists = 0;
    const Connection listed = countedBy(lists, f.downloads->rowsChanged);
    std::int64_t told = 0;
    const Connection progress = f.downloads->progressed.connect([&](const std::string &id, std::int64_t received, std::int64_t size) {
        CHECK(id == kDownload);
        CHECK(size == static_cast<std::int64_t>(kFile.size()));
        CHECK(f.downloads->find(id)->receivedBytes == received);
        told = received;
    });
    f.clock.advance(1s);
    f.server.send(10);
    f.clock.settle();
    CHECK(told == 10);
    CHECK(f.downloads->storedBytes() == 10);
    CHECK(lists == 0);
}

TEST_CASE("a client without files offers no downloads")
{
    Fixture f(false);
    CHECK_FALSE(f.downloads->available());
    f.signIn(kAlice);
    CHECK(f.downloads->start(serverRow(), kTitle).error().code == "downloads_unavailable");
    CHECK(f.downloads->setFolder("/videos").error().message == "This device cannot keep downloads.");
    CHECK(f.downloads->rows().empty());
    CHECK_FALSE(f.downloads->freeBytes());
    CHECK(f.fileHttp.count() == 0);
    CHECK(Fixture().downloads->available());
}

TEST_CASE("a listener may end the downloads")
{
    Fixture f;
    f.signIn(kAlice);
    f.fetch();
    CHECK(f.downloads->reportProgress(kDownload, 5, "pause"));
    Connection connection;
    const auto end = [&](const auto &...) { f.downloads.reset(); };
    SUBCASE("when the account changes")
    {
        connection = f.downloads->accountChanged.connect(end);
        f.signIn(kBob);
    }
    SUBCASE("when a report is refused")
    {
        connection = f.downloads->progressDropped.connect(end);
        f.asked("/progress")[0]->answer(404, refusal("No."));
    }
    SUBCASE("when a file is confirmed")
    {
        connection = f.downloads->confirmed.connect(end);
        f.asked("/fetched")[0]->answer(200, kTaken);
    }
    SUBCASE("when the folder changes")
    {
        connection = f.downloads->folderChanged.connect(end);
        CHECK(f.downloads->setFolder("/films"));
    }
    CHECK(f.downloads == nullptr);
}
