#include "baander/client/downloads/manifest.h"

#include "downloads/transfer_fixture.h"
#include "support/stored_entries.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

struct Fixture
{
    Fixture() { restart(); }
    void restart() { manifest.emplace(clock.loop, storage, files, log, "/videos"); }

    /** The entries that a manifest which could not be read in full was kept as. */
    std::vector<std::string> setAside()
    {
        std::vector<std::string> names;
        for (const auto &[name, bytes] : storage.entries) {
            if (name.starts_with("downloads.json.damaged-")) names.push_back(name);
        }
        return names;
    }

    test::ManualLoop clock;
    test::FakeStorage storage;
    test::FakeFiles files;
    test::FakeLog log;
    std::optional<DownloadManifest> manifest;
    DownloadAccount anna = test::memberOf("user_anna0000000000001");
    DownloadAccount bo = test::memberOf("user_bo000000000000001");
};

DownloadEntry entryNamed(const std::string &id)
{
    return {
        .downloadId = id,
        .videoId = "video_000000000000001",
        .title = {.kind = "episode", .id = "episode_0000000000001", .name = "Pilot"},
        .order = {.choice = "1080p · HEVC", .meanScore = 95.5, .requestedAt = parseIsoTime("2026-12-21T10:00:00Z")},
        .folder = "/videos",
        .fileName = id + ".mp4",
        .url = "https://media.baander.app/api/downloads/x/file?chain=a%2Bb&token=c%2Fd",
        .original = true,
        .sha256 = std::string(64, 'a'),
        .status = DownloadStatus::Ready,
        .pause = DownloadPause::None,
        .failure = {},
        .sizeBytes = 5'000'000'000,
        .receivedBytes = 5'000'000'000,
        .etag = "\"etag\"",
        .confirmationPending = true,
        .createdAt = *parseIsoTime("2026-12-22T10:00:00.123Z"),
        .updatedAt = *parseIsoTime("2026-12-22T10:00:00.123Z"),
    };
}

} // namespace

TEST_CASE("entries, titles and the folder survive a restart")
{
    Fixture f;
    CHECK(f.manifest->folder() == "/videos");
    DownloadEntry watched = entryNamed("one");
    CHECK(f.manifest->put(f.anna, watched));
    watched.positionSeconds = 61.5;
    f.manifest->putPosition(f.anna, "one", 61.5);
    f.manifest->putTitle(f.anna, "queued", {.kind = "movie", .id = "movie_1", .name = "A Film"});
    CHECK(f.manifest->setFolder("/other"));
    f.restart();
    CHECK(f.manifest->folder() == "/other");
    CHECK(f.manifest->entry(f.anna, "one") == watched);
    CHECK(f.manifest->title(f.anna, "queued") == DownloadTitle{.kind = "movie", .id = "movie_1", .name = "A Film"});
    CHECK_FALSE(f.manifest->title(f.bo, "queued"));
}

TEST_CASE("deleted downloads are kept for their account")
{
    Fixture f;
    f.manifest->setDeleted(f.anna, {"one", "two"});
    const int writes = f.storage.writes;
    f.manifest->setDeleted(f.anna, {"one", "two"});
    CHECK(f.storage.writes == writes);
    f.restart();
    CHECK(f.manifest->deleted(f.anna) == DownloadIds{"one", "two"});
    CHECK(f.manifest->deleted(f.bo).empty());
    CHECK(f.manifest->accounts().empty());
}

TEST_CASE("a manifest of an earlier client is read")
{
    Fixture f;
    f.storage = test::storedByEarlierClient();
    f.files.contents["/tmp/anna/Videos/Baander/Nattog Night Train.mp4.part"] = f.storage.entries.at("videos/Nattog Night Train.mp4.part");
    f.restart();
    CHECK(f.log.lines.empty());
    f.anna.serverOrigin = f.bo.serverOrigin = "http://media.baander.app";
    CHECK(f.manifest->accounts() == std::vector{f.anna, f.bo});
    CHECK(f.manifest->folder() == "/videos");

    const DownloadEntry ready = f.manifest->entry(f.anna, "download_ready00000001").value();
    CHECK(ready.status == DownloadStatus::Ready);
    CHECK(ready.confirmationPending);
    CHECK(ready.order == DownloadOrder());
    CHECK(ready.title == DownloadTitle{.kind = "movie", .id = "movie_havetsoe00000001", .name = "Havets Ø: Del 2"});
    CHECK(ready.path() == "/tmp/anna/Videos/Baander/Havets Ø Del 2.mp4");
    CHECK(isoTime(ready.createdAt) == "2026-12-22T23:24:58.049Z");

    const DownloadEntry running = f.manifest->entry(f.anna, "download_running000001").value();
    CHECK(running.status == DownloadStatus::Paused);
    CHECK(running.pause == DownloadPause::Interrupted);
    CHECK(running.receivedBytes == 2500);
    CHECK(running.sizeBytes == 6000);
    CHECK(running.etag == "\"one\"");
    CHECK(running.url == "http://media.baander.app/api/downloads/download_running000001/file?chain=chain%2B1&token=invented");

    const DownloadEntry paused = f.manifest->entry(f.bo, "download_paused0000001").value();
    CHECK(paused.pause == DownloadPause::User);
    CHECK(paused.original);
    CHECK(f.manifest->entry(f.bo, "download_refused000001")->failure == "url_refused");
    CHECK(f.manifest->title(f.anna, "download_queued0000001")->name == "Vinterlys S01E03");

    REQUIRE(f.manifest->progress(f.anna).size() == 1);
    CHECK(f.manifest->progress(f.anna)[0].videoId == "video_havetsoe00000001");
    CHECK(f.manifest->progress(f.anna)[0].body == *Json::parse(R"({"titleKind": "movie", "titleId": "movie_havetsoe00000001",
        "positionSeconds": 1325.5, "action": "pause", "reportedAt": "2026-12-22T23:24:58.213Z"})"));

    // What this client writes is what the earlier one wrote, but for the download it found interrupted.
    const Json before = *Json::parse(f.storage.entries.at("downloads.json"));
    CHECK(f.manifest->setFolder({}));
    Json after = *Json::parse(f.storage.entries.at("downloads.json"));
    Json &interrupted = after.member("accounts").mutableItems()[0].member("downloads").mutableItems()[1];
    interrupted.set("status", "transferring").set("pauseReason", "").set("receivedBytes", 0);
    CHECK(after == before);
}

TEST_CASE("a transfer of a process that ended is interrupted and has the size of its part")
{
    Fixture f;
    DownloadEntry entry = entryNamed("one");
    entry.status = DownloadStatus::Transferring;
    entry.receivedBytes = 0;
    CHECK(f.manifest->put(f.anna, entry));
    f.files.contents[entry.partPath()] = "1234567";
    f.restart();
    const DownloadEntry loaded = f.manifest->entry(f.anna, "one").value();
    CHECK(loaded.status == DownloadStatus::Paused);
    CHECK(loaded.pause == DownloadPause::Interrupted);
    CHECK(loaded.receivedBytes == 7);
}

TEST_CASE("a damaged manifest is kept, and a new one begins")
{
    for (const std::string contents : {R"({"version": 1, "accounts": [{"serverOr)", R"({"version": 2, "accounts": []})", ""}) {
        CAPTURE(contents);
        Fixture f;
        f.storage.entries["downloads.json"] = contents;
        f.restart();
        CHECK(f.manifest->accounts().empty());
        CHECK(f.setAside() == std::vector<std::string>{"downloads.json.damaged-20261222120000000"});
        CHECK(f.storage.entries[f.setAside()[0]] == contents);
        CHECK(f.log.lines == std::vector<std::string>{
            "The downloads list could not be read in full. It is kept as downloads.json.damaged-20261222120000000."});
        CHECK(f.manifest->put(f.anna, entryNamed("one")));
        f.restart();
        CHECK(f.manifest->entries(f.anna).size() == 1);
        CHECK(f.setAside().size() == 1);
    }
}

TEST_CASE("what is damaged in one place leaves the rest, also after a restart without a change")
{
    Fixture f;
    CHECK(f.manifest->put(f.anna, entryNamed("one")));
    CHECK(f.manifest->put(f.anna, entryNamed("two")));
    CHECK(f.manifest->put(f.bo, entryNamed("three")));
    const Json whole = *Json::parse(f.storage.entries["downloads.json"]);

    const auto damage = [&](const char *member, Json value) {
        Json damaged = whole;
        damaged.member("accounts").mutableItems()[0].member("downloads").mutableItems()[0].set(member, std::move(value));
        f.storage.entries = {{"downloads.json", damaged.dump()}};
        f.restart();
        // Another reading of the damaged entry would keep a second copy.
        f.clock.advance(std::chrono::seconds(1));
        f.restart();
        std::vector<std::string> ids;
        for (const DownloadEntry &entry : f.manifest->entries(f.anna)) ids.push_back(entry.downloadId);
        CHECK(f.setAside().size() == 1);
        CHECK(f.manifest->entries(f.bo).size() == 1);
        return ids;
    };
    const std::vector<std::string> two{"two"};
    CHECK(damage("downloadId", "../1") == two);
    CHECK(damage("status", "gone") == two);
    CHECK(damage("folder", "") == two);
    // A name must not lead out of the downloads folder: the file would be written, played and deleted there.
    CHECK(damage("fileName", "../../.ssh/authorized_keys") == two);
    CHECK(damage("fileName", "/etc/passwd") == two);
    CHECK(damage("fileName", "..\\..\\film.mp4") == two);
    CHECK(damage("fileName", "..") == two);
    CHECK(damage("fileName", Json()) == two);
}

TEST_CASE("a manifest that cannot be read at all is reported and not written over")
{
    Fixture f;
    CHECK(f.manifest->put(f.anna, entryNamed("one")));
    const std::string stored = f.storage.entries["downloads.json"];
    f.storage.readFailure = "Permission denied";
    f.restart();
    CHECK(f.log.lines == std::vector<std::string>{"The downloads list cannot be read: Permission denied"});
    CHECK(f.manifest->put(f.anna, entryNamed("two")).error() == "The downloads list cannot be read: Permission denied");
    CHECK(f.storage.entries["downloads.json"] == stored);
}

TEST_CASE("a damaged manifest that cannot be kept is not written over")
{
    Fixture f;
    f.storage.entries["downloads.json"] = "{";
    f.storage.writeFailure = "No space left on device";
    f.restart();
    f.storage.writeFailure.clear();
    CHECK_FALSE(f.manifest->put(f.anna, entryNamed("one")));
    CHECK(f.storage.entries["downloads.json"] == "{");
}

TEST_CASE("accounts are kept apart, and their files are not")
{
    Fixture f;
    const DownloadAccount elsewhere = test::memberOf(f.anna.userId, "https://other.baander.app");
    CHECK(f.manifest->put(f.anna, entryNamed("one")));
    CHECK(f.manifest->put(f.bo, entryNamed("two")));
    CHECK(f.manifest->put(elsewhere, entryNamed("Three")));
    CHECK(f.manifest->entries(f.anna).size() == 1);
    CHECK_FALSE(f.manifest->entry(f.anna, "two"));
    CHECK_FALSE(f.manifest->entry(elsewhere, "one"));
    CHECK(f.manifest->accounts() == std::vector{f.anna, f.bo, elsewhere});
    CHECK(f.manifest->usedPaths() == UsedPaths{"/videos/one.mp4", "/videos/two.mp4", "/videos/three.mp4"});
    f.manifest->remove(f.anna, "two");
    CHECK(f.manifest->entry(f.bo, "two"));
    f.manifest->remove(f.bo, "two");
    CHECK(f.manifest->accounts() == std::vector{f.anna, elsewhere});
}

TEST_CASE("a confirmation is for the file that the entry has")
{
    Fixture f;
    CHECK(f.manifest->put(f.anna, entryNamed("one")));
    f.manifest->confirm(f.anna, "one", std::string(64, 'b'));
    CHECK(f.manifest->entry(f.anna, "one")->confirmationPending);
    f.manifest->confirm(f.anna, "one", std::string(64, 'a'));
    f.restart();
    CHECK_FALSE(f.manifest->entry(f.anna, "one")->confirmationPending);
}

TEST_CASE("a change that cannot be stored holds until the client quits, and is logged")
{
    Fixture f;
    CHECK(f.manifest->put(f.anna, entryNamed("one")));
    f.storage.writeFailure = "No space left on device";
    f.manifest->remove(f.anna, "one");
    CHECK(f.manifest->entries(f.anna).empty());
    CHECK(f.log.lines == std::vector<std::string>{"Could not save the downloads list: No space left on device"});
}

TEST_CASE("a folder that cannot be stored is not used")
{
    Fixture f;
    f.storage.writeFailure = "No space left on device";
    CHECK(f.manifest->setFolder("/other").error() == "No space left on device");
    CHECK(f.manifest->folder() == "/videos");
}
