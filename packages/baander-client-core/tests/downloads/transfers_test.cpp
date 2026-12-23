#include "baander/client/downloads/transfers.h"

#include "downloads/transfer_fixture.h"
#include "support/stored_entries.h"

#include <doctest/doctest.h>

using namespace baander::client;
using namespace baander::client::test;
using namespace std::chrono_literals;

namespace {

/** Bytes that differ from place to place, as the fixtures' files have them. */
std::string content(std::size_t size, int seed = 0)
{
    std::string bytes(size, '\0');
    for (std::size_t i = 0; i < size; ++i) bytes[i] = static_cast<char>((static_cast<int>(i) * 31 + seed) % 251);
    return bytes;
}

const std::string kFilm = content(500);
const std::string kPath = "/videos/A Film.mp4";

} // namespace

TEST_CASE("a file is stored under its name when its checksum is right")
{
    TransferFixture f;
    std::vector<std::string> changed;
    const Connection connection = f.transfers->changed.connect([&](const DownloadAccount &account, const std::string &id) {
        CHECK(account == f.anna);
        changed.push_back(id);
    });
    REQUIRE(f.start(kFilm));
    CHECK(changed.empty());
    CHECK(f.files.folders.contains("/videos"));
    CHECK(f.entry().status == DownloadStatus::Transferring);

    const HttpRequest &request = f.http.last().request;
    CHECK(request.url.text() == "https://media.baander.app/api/downloads/download_000000000001/file?chain=chain&token=token");
    CHECK(request.headers == HttpHeaders{{"Accept-Encoding", "identity"}});
    CHECK_FALSE(request.followRedirects);
    REQUIRE(request.sink != nullptr);

    f.server.head(kFilm);
    f.server.send(500);
    f.server.finish();
    CHECK(f.entry().status == DownloadStatus::Transferring);
    CHECK(f.entry().receivedBytes == 500);
    CHECK_FALSE(f.files.exists(kPath));
    f.files.finishDigests();

    const DownloadEntry entry = f.entry();
    CHECK(entry.status == DownloadStatus::Ready);
    CHECK(entry.confirmationPending);
    CHECK(entry.path() == kPath);
    CHECK(entry.title.name == "A Film");
    CHECK(f.file(kPath) == kFilm);
    CHECK(f.files.contents.size() == 1);
    CHECK(f.files.open.empty());
    f.clock.settle();
    CHECK(changed.back() == kDownload);
}

TEST_CASE("a paused transfer asks for the rest after a restart")
{
    TransferFixture f;
    f.startAndPause(kFilm, 200);
    CHECK(f.http.last().cancelled);
    CHECK(f.files.open.empty());
    f.restart();
    CHECK(f.entry().status == DownloadStatus::Paused);
    CHECK(f.entry().pause == DownloadPause::User);
    CHECK(f.entry().receivedBytes == 200);

    CHECK(f.transfers->resume(f.anna, kDownload));
    CHECK(f.http.last().header("Range") == "bytes=200-");
    CHECK(f.http.last().header("If-Range") == "\"one\"");
    f.server.serve(kFilm);
    f.files.finishDigests();
    CHECK(f.entry().status == DownloadStatus::Ready);
    CHECK(f.file(kPath) == kFilm);
}

TEST_CASE("a transfer of a client that quit goes on where its part ends")
{
    TransferFixture f;
    REQUIRE(f.start(kFilm));
    f.server.head(kFilm);
    f.server.send(200);
    f.restart();
    CHECK(f.http.last().cancelled);
    CHECK(f.files.open.empty());
    CHECK(f.entry().pause == DownloadPause::Interrupted);
    CHECK(f.entry().receivedBytes == 200);
    CHECK(f.transfers->resume(f.anna, kDownload));
    CHECK(f.http.last().header("Range") == "bytes=200-");
}

TEST_CASE("a part that an earlier client stored is finished")
{
    TransferFixture f;
    f.storage = storedByEarlierClient();
    f.anna = memberOf("user_anna0000000000001", "http://media.baander.app");
    const std::string folder = "/tmp/anna/Videos/Baander/";
    f.files.contents[folder + "Nattog Night Train.mp4.part"] = f.storage.entries.at("videos/Nattog Night Train.mp4.part");
    f.restart();

    const std::string film = content(6000, 2);
    CHECK(f.transfers->resume(f.anna, "download_running000001"));
    CHECK(f.http.last().target() == "http://media.baander.app/api/downloads/download_running000001/file?chain=chain%2B1&token=invented");
    CHECK(f.http.last().header("Range") == "bytes=2500-");
    CHECK(f.http.last().header("If-Range") == "\"one\"");
    f.server.serve(film);
    f.files.finishDigests();
    CHECK(f.entry("download_running000001").status == DownloadStatus::Ready);
    CHECK(f.file(folder + "Nattog Night Train.mp4") == film);
}

TEST_CASE("a file that changed on the server is fetched from its beginning")
{
    const std::string replacement = content(300, 7);
    TransferFixture f;
    REQUIRE(f.start(replacement));
    f.server.head(kFilm);
    f.server.send(200);
    f.transfers->pause(f.anna, kDownload);
    f.transfers->resume(f.anna, kDownload);

    SUBCASE("the server sends the whole file for another validator")
    {
        f.server.serve(replacement, "\"two\"");
        CHECK(f.http.count() == 2);
    }
    SUBCASE("the server sends the rest of another file")
    {
        f.server.last().head(206, {{"ETag", "\"two\""}, {"Content-Range", "bytes 200-299/300"}});
        CHECK(f.http.at(1).cancelled);
        REQUIRE(f.http.count() == 3);
        CHECK(f.http.last().header("Range").empty());
        f.server.serve(replacement, "\"two\"");
    }
    SUBCASE("the part reaches past the end of the file")
    {
        f.server.last().head(416);
        REQUIRE(f.http.count() == 3);
        CHECK(f.http.last().header("Range").empty());
        CHECK(f.http.last().header("If-Range").empty());
        f.server.serve(replacement, "\"two\"");
    }
    f.files.finishDigests();
    CHECK(f.entry().status == DownloadStatus::Ready);
    CHECK(f.entry().etag == "\"two\"");
    CHECK(f.file(kPath) == replacement);
}

TEST_CASE("a transfer starts again once only")
{
    TransferFixture f;
    f.startAndPause(kFilm, 200);
    CHECK(f.transfers->resume(f.anna, kDownload));
    f.server.last().head(416);
    f.server.last().head(416);
    CHECK(f.http.count() == 3);
    CHECK(f.entry().status == DownloadStatus::Failed);
    CHECK(f.entry().failure == transfer_failure::kHttpError);
}

TEST_CASE("a part of the earlier file is never kept under the new validator")
{
    TransferFixture f;
    f.startAndPause(kFilm, 200);
    f.transfers->resume(f.anna, kDownload);
    f.files.free = 0;
    f.server.head(content(400, 7), "\"two\"");
    CHECK(f.entry().pause == DownloadPause::LowSpace);
    CHECK(f.entry().etag == "\"two\"");
    CHECK(f.entry().receivedBytes == 0);
    f.files.free.reset();
    f.transfers->resume(f.anna, kDownload);
    CHECK(f.http.last().header("Range").empty());
}

TEST_CASE("an answer for another place in the file writes nothing")
{
    TransferFixture f;
    f.startAndPause(kFilm, 200);
    for (const char *range : {"bytes 100-104/500", "bytes 200-", "bytes */500", "items 200-499/500", ""}) {
        CAPTURE(range);
        CHECK(f.transfers->resume(f.anna, kDownload));
        f.server.last().head(206, {{"Content-Range", range}});
        CHECK(f.entry().failure == transfer_failure::kHttpError);
        CHECK(f.file(kPath + ".part") == kFilm.substr(0, 200));
    }
    CHECK(f.transfers->resume(f.anna, kDownload));
    f.server.last().head(206, {{"Content-Range", " bytes 200-499/* "}});
    CHECK(f.entry().status == DownloadStatus::Transferring);
    CHECK(f.entry().sizeBytes == 500);
}

TEST_CASE("a file with a wrong checksum is refused, and the next attempt starts from its beginning")
{
    std::string damaged = kFilm;
    damaged[150] = static_cast<char>(damaged[150] + 1);
    TransferFixture f;
    REQUIRE(f.start(kFilm));
    f.server.serve(damaged);
    f.files.finishDigests();
    CHECK(f.entry().status == DownloadStatus::Failed);
    CHECK(f.entry().failure == transfer_failure::kChecksumMismatch);
    CHECK_FALSE(f.entry().confirmationPending);
    CHECK_FALSE(f.files.exists(kPath));

    CHECK(f.transfers->resume(f.anna, kDownload));
    CHECK(f.http.last().header("Range").empty());
    f.server.serve(kFilm);
    f.files.finishDigests();
    CHECK(f.entry().status == DownloadStatus::Ready);
    CHECK(f.entry().failure.empty());
}

TEST_CASE("a part that has every byte is checked without another request")
{
    TransferFixture f;
    f.startAndPause(kFilm, 500);
    CHECK(f.transfers->resume(f.anna, kDownload));
    CHECK(f.http.count() == 1);
    CHECK(f.files.isHashing());
    f.files.finishDigests();
    CHECK(f.entry().status == DownloadStatus::Ready);
}

TEST_CASE("a pause ends the check of a file")
{
    TransferFixture f;
    f.startAndPause(kFilm, 500);
    CHECK(f.transfers->resume(f.anna, kDownload));
    f.transfers->pause(f.anna, kDownload);
    CHECK_FALSE(f.files.isHashing());
    CHECK(f.entry().pause == DownloadPause::User);
    CHECK(f.entry().receivedBytes == 500);
}

TEST_CASE("a file that cannot be read back is not taken for finished")
{
    TransferFixture f;
    REQUIRE(f.start(kFilm));
    f.server.serve(kFilm);
    f.files.contents.clear();
    f.files.finishDigests();
    CHECK(f.entry().failure == transfer_failure::kStorageError);
}

TEST_CASE("low space pauses a transfer before its request, and it goes on when there is room")
{
    TransferFixture f;
    f.files.free = 499;
    REQUIRE(f.start(kFilm));
    CHECK(f.entry().status == DownloadStatus::Paused);
    CHECK(f.entry().pause == DownloadPause::LowSpace);
    CHECK(f.http.count() == 0);
    f.files.free = 500;
    CHECK(f.transfers->resume(f.anna, kDownload));
    f.server.serve(kFilm);
    f.files.finishDigests();
    CHECK(f.entry().status == DownloadStatus::Ready);
}

TEST_CASE("a size that only the answer tells is checked against the free space")
{
    TransferFixture f;
    f.files.free = 499;
    TransferRequest request = requestFor(kFilm);
    request.sizeBytes = 0;
    CHECK(f.transfers->start(f.anna, request));
    f.server.head(kFilm);
    CHECK(f.entry().pause == DownloadPause::LowSpace);
    CHECK(f.entry().sizeBytes == 500);
    CHECK_FALSE(f.files.exists(kPath + ".part"));
}

TEST_CASE("space that runs out during a transfer pauses it, and it goes on from there")
{
    constexpr std::size_t kMegabyte = 1024 * 1024;
    const std::string film(20 * kMegabyte, 'x');
    TransferFixture f;
    REQUIRE(f.start(film));
    f.server.head(film);
    f.server.send(7 * kMegabyte);
    f.files.free = kMegabyte;
    CHECK(f.entry().status == DownloadStatus::Transferring);
    f.server.send(kMegabyte);
    CHECK(f.entry().pause == DownloadPause::LowSpace);
    CHECK(f.entry().receivedBytes == 8 * kMegabyte);
    CHECK(f.http.last().cancelled);
    f.files.free = 12 * kMegabyte;
    CHECK(f.transfers->resume(f.anna, kDownload));
    CHECK(f.http.last().header("Range") == "bytes=8388608-");
}

TEST_CASE("a write that fails counts what the file has")
{
    TransferFixture f;
    REQUIRE(f.start(kFilm));
    f.server.head(kFilm);
    f.server.send(200);
    f.files.contents[kPath + ".part"] += kFilm.substr(200, 10);
    SUBCASE("on a full disk")
    {
        f.files.free = 0;
        f.server.finish(HttpError::NotStored);
        CHECK(f.entry().pause == DownloadPause::LowSpace);
    }
    SUBCASE("on a disk with room")
    {
        f.server.finish(HttpError::NotStored);
        CHECK(f.entry().failure == transfer_failure::kStorageError);
    }
    CHECK(f.entry().receivedBytes == 210);
}

TEST_CASE("a lost connection keeps the bytes")
{
    TransferFixture f;
    REQUIRE(f.start(kFilm));
    SUBCASE("before the answer") { f.server.finish(HttpError::Unreachable); }
    SUBCASE("inside the body")
    {
        f.server.head(kFilm);
        f.server.send(200);
        f.server.finish(HttpError::Interrupted);
        CHECK(f.entry().receivedBytes == 200);
    }
    SUBCASE("when the body ends early without an error")
    {
        f.server.head(kFilm);
        f.server.send(200);
        f.server.finish();
        CHECK(f.entry().receivedBytes == 200);
    }
    CHECK(f.entry().status == DownloadStatus::Failed);
    CHECK(f.entry().failure == transfer_failure::kNetworkError);
    CHECK_FALSE(f.files.isHashing());
}

TEST_CASE("a refusal names its cause and stores no file")
{
    const std::vector<std::pair<int, std::string_view>> causes{
        {403, transfer_failure::kUrlRefused}, {409, transfer_failure::kSourceChanged}, {410, transfer_failure::kReleased},
        {500, transfer_failure::kHttpError},  {302, transfer_failure::kHttpError},     {204, transfer_failure::kHttpError}};
    for (const auto &[status, code] : causes) {
        CAPTURE(status);
        TransferFixture f;
        REQUIRE(f.start(kFilm));
        f.server.last().head(status, {{"Location", "https://elsewhere.baander.app/file"}});
        CHECK(f.entry().status == DownloadStatus::Failed);
        CHECK(f.entry().failure == code);
        CHECK(f.http.count() == 1);
        CHECK(f.files.contents.empty());
    }
}

TEST_CASE("a request that cannot be used is refused before anything is stored")
{
    TransferFixture f;
    const auto refusal = [&](std::string url, std::string sha256) {
        TransferRequest request = requestFor(kFilm);
        request.url = std::move(url);
        request.sha256 = std::move(sha256);
        const auto started = f.transfers->start(f.anna, request);
        return started ? "started" : started.error().code;
    };
    const std::string good = digestOf(kFilm);
    CHECK(refusal("https://cdn.baander.app/file", good) == "download_elsewhere");
    CHECK(refusal("//cdn.baander.app/file", good) == "download_elsewhere");
    CHECK(refusal("https://media.baander.app:8443/file", good) == "download_elsewhere");
    CHECK(refusal("http://media.baander.app/file", good) == "download_elsewhere");
    CHECK(refusal("https://user@media.baander.app/file", good) == "download_elsewhere");
    CHECK(refusal("file:///etc/hostname", good) == "download_elsewhere");
    CHECK(refusal("", good) == "download_not_ready");
    CHECK(refusal("/api/downloads/x/file", "") == "download_not_ready");
    CHECK(refusal("/api/downloads/x/file", std::string(64, 'g')) == "download_not_ready");
    CHECK(f.manifest->entries(f.anna).empty());
    CHECK(f.http.count() == 0);
    CHECK(f.files.folders.empty());
}

TEST_CASE("a stored address of another server is not asked")
{
    TransferFixture f;
    f.startAndPause(kFilm, 200);
    DownloadEntry entry = f.entry();
    entry.url = "https://cdn.baander.app/file";
    CHECK(f.manifest->put(f.anna, entry));
    CHECK(f.transfers->resume(f.anna, kDownload));
    CHECK(f.http.count() == 1);
    CHECK(f.entry().failure == transfer_failure::kUrlRefused);
    CHECK(f.entry().receivedBytes == 200);
}

TEST_CASE("a new address continues a refused transfer")
{
    TransferFixture f;
    f.startAndPause(kFilm, 200);
    CHECK(f.transfers->resume(f.anna, kDownload));
    f.server.last().head(403);
    CHECK(f.entry().failure == transfer_failure::kUrlRefused);

    TransferRequest renewed = requestFor(kFilm, "");
    renewed.title = {};
    renewed.url = "/api/downloads/" + kDownload + "/file?chain=new&token=new";
    CHECK(f.transfers->start(f.anna, renewed));
    CHECK(f.http.last().target().ends_with("/file?chain=new&token=new"));
    CHECK(f.http.last().header("Range") == "bytes=200-");
    f.server.serve(kFilm);
    f.files.finishDigests();
    CHECK(f.entry().status == DownloadStatus::Ready);
    CHECK(f.entry().title == DownloadTitle{.kind = "movie", .id = "movie_000000000000001", .name = "A Film"});
    CHECK(f.manifest->entries(f.anna).size() == 1);
}

TEST_CASE("a new checksum drops the bytes of the earlier file")
{
    const std::string prepared = content(500, 9);
    TransferFixture f;
    f.startAndPause(kFilm, 200);
    REQUIRE(f.start(prepared));
    CHECK(f.http.last().header("Range").empty());
    f.server.serve(prepared);
    f.files.finishDigests();
    CHECK(f.file(kPath) == prepared);
}

TEST_CASE("an original keeps the extension of its container")
{
    const auto nameFor = [](std::string disposition) {
        TransferFixture f;
        TransferRequest request = requestFor(kFilm);
        request.original = true;
        REQUIRE(f.transfers->start(f.anna, request));
        f.server.serve(kFilm, "\"one\"", {{"Content-Disposition", std::move(disposition)}});
        f.files.finishDigests();
        CHECK(f.entry().status == DownloadStatus::Ready);
        CHECK(f.files.contents.size() == 1);
        return f.entry().fileName;
    };
    CHECK(nameFor(R"(attachment; filename="A Film.mkv")") == "A Film.mkv");
    CHECK(nameFor(R"(attachment; filename=film.webm; filename*=utf-8''film.webm)") == "A Film.webm");
    const std::string escaped = nameFor(R"(attachment; filename="A \"Film\"; part 1.mkv")");
    CHECK(escaped == "A Film.mkv");
    CHECK(nameFor(R"(attachment; filename="Tool.exe")") == "A Film.mp4");
    CHECK(nameFor("attachment") == "A Film.mp4");
}

TEST_CASE("titles give names of their own inside the folder")
{
    TransferFixture f;
    std::vector<std::string> names;
    int number = 0;
    for (const char *title : {"Face/Off (1997)", "../../escape", "CON", "Face/Off (1997)", "face/off (1997)", "  "}) {
        const std::string id = "download_" + std::to_string(++number);
        REQUIRE(f.start(kFilm, title, id));
        names.push_back(f.entry(id).fileName);
        CHECK(f.entry(id).folder == "/videos");
    }
    CHECK(names == std::vector<std::string>{"Face Off (1997).mp4", "escape.mp4", "download.mp4", "Face Off (1997) (2).mp4",
                                            "face off (1997) (3).mp4", "video_000000000000001.mp4"});
}

TEST_CASE("a file that another program put there is not written over")
{
    TransferFixture f;
    f.startAndPause(kFilm, 200);
    f.files.contents[kPath] = "mine";
    CHECK(f.transfers->resume(f.anna, kDownload));
    f.server.serve(kFilm);
    f.files.finishDigests();
    CHECK(f.entry().fileName == "A Film (2).mp4");
    CHECK(f.file("/videos/A Film (2).mp4") == kFilm);
    CHECK(f.file(kPath) == "mine");
}

TEST_CASE("removing a download ends its transfer and deletes only its file")
{
    TransferFixture f;
    REQUIRE(f.start(kFilm));
    f.server.head(kFilm);
    f.server.send(200);
    CHECK(f.transfers->remove(f.anna, kDownload));
    CHECK(f.http.last().cancelled);
    CHECK(f.files.contents.empty());
    CHECK(f.manifest->entries(f.anna).empty());

    f.files.contents["/videos/Other.mp4"] = "other";
    REQUIRE(f.start(kFilm));
    f.server.serve(kFilm);
    f.files.finishDigests();
    CHECK_FALSE(f.transfers->remove(memberOf("member_00000000000002"), kDownload));
    CHECK(f.files.exists(kPath));
    CHECK(f.transfers->remove(f.anna, kDownload));
    CHECK(f.files.contents.size() == 1);
    CHECK_FALSE(f.transfers->remove(f.anna, kDownload));
}

TEST_CASE("a finished file of a client that quit before it stored the state is checked and not fetched again")
{
    TransferFixture f;
    f.quitBeforeReadyIsStored(kFilm);
    SUBCASE("when the transfer goes on") { CHECK(f.transfers->resume(f.anna, kDownload)); }
    SUBCASE("when the server's address is new") { CHECK(f.start(kFilm)); }
    CHECK(f.files.isHashing());
    CHECK(f.entry().status == DownloadStatus::Transferring);
    CHECK(f.entry().receivedBytes == 500);
    f.files.finishDigests();
    CHECK(f.http.count() == 1);
    CHECK(f.entry().status == DownloadStatus::Ready);
    CHECK(f.entry().confirmationPending);
    CHECK(f.entry().path() == kPath);
    CHECK(f.files.contents.size() == 1);
}

TEST_CASE("another file under the name of a download is not taken for it")
{
    TransferFixture f;
    f.quitBeforeReadyIsStored(kFilm);
    std::string other;
    SUBCASE("of the same size")
    {
        other = content(500, 7);
        f.files.contents[kPath] = other;
        CHECK(f.transfers->resume(f.anna, kDownload));
        CHECK(f.http.count() == 1);
        f.files.finishDigests();
    }
    SUBCASE("of another size")
    {
        other = "mine";
        f.files.contents[kPath] = other;
        CHECK(f.transfers->resume(f.anna, kDownload));
    }
    REQUIRE(f.http.count() == 2);
    CHECK(f.http.last().header("Range").empty());
    CHECK(f.entry().receivedBytes == 0);
    f.server.serve(kFilm);
    f.files.finishDigests();
    CHECK(f.entry().status == DownloadStatus::Ready);
    CHECK(f.entry().fileName == "A Film (2).mp4");
    CHECK(f.file(kPath) == other);
}

TEST_CASE("removing a download frees the finished file of a client that quit before it stored the state")
{
    TransferFixture f;
    f.quitBeforeReadyIsStored(kFilm);
    CHECK(f.transfers->remove(f.anna, kDownload));
    CHECK(f.files.isHashing());
    CHECK(f.files.exists(kPath));
    SUBCASE("at once") {}
    SUBCASE("in the next run when the client quits during the check")
    {
        f.restart();
        CHECK(f.files.exists(kPath));
        CHECK(f.transfers->remove(f.anna, kDownload));
    }
    SUBCASE("once when it is removed twice") { CHECK(f.transfers->remove(f.anna, kDownload)); }
    f.clock.settle();
    int changed = 0;
    const Connection connection = f.transfers->changed.connect([&](const DownloadAccount &, const std::string &) { ++changed; });
    f.files.finishDigests();
    f.clock.settle();
    CHECK(changed == 1);
    CHECK(f.files.contents.empty());
    CHECK(f.manifest->entries(f.anna).empty());
    CHECK(f.http.count() == 1);
}

TEST_CASE("removing a download leaves a file that is not known to be its own")
{
    TransferFixture f;
    SUBCASE("because its content is another")
    {
        f.quitBeforeReadyIsStored(kFilm);
        f.files.contents[kPath] = content(500, 7);
        CHECK(f.transfers->remove(f.anna, kDownload));
        f.files.finishDigests();
    }
    SUBCASE("because the download still has its part")
    {
        f.startAndPause(kFilm, 200);
        f.files.contents[kPath] = kFilm;
        CHECK(f.transfers->remove(f.anna, kDownload));
        CHECK_FALSE(f.files.isHashing());
    }
    SUBCASE("because another member's download has it")
    {
        f.quitBeforeReadyIsStored(kFilm);
        DownloadEntry other = f.entry();
        other.downloadId = "download_000000000002";
        CHECK(f.manifest->put(memberOf("member_00000000000002"), other));
        CHECK(f.transfers->remove(f.anna, kDownload));
        CHECK_FALSE(f.files.isHashing());
    }
    CHECK(f.files.contents.size() == 1);
    CHECK(f.files.exists(kPath));
    CHECK(f.manifest->entries(f.anna).empty());
}

TEST_CASE("a download that is asked for again while its finished file is checked for removal keeps the file")
{
    TransferFixture f;
    f.quitBeforeReadyIsStored(kFilm);
    CHECK(f.transfers->remove(f.anna, kDownload));
    REQUIRE(f.start(kFilm));
    f.files.finishDigests();
    CHECK(f.entry().status == DownloadStatus::Ready);
    CHECK(f.file(kPath) == kFilm);
    CHECK(f.http.count() == 1);
}

TEST_CASE("a finished file that cannot be deleted after its check keeps its entry")
{
    TransferFixture f;
    f.quitBeforeReadyIsStored(kFilm);
    CHECK(f.transfers->remove(f.anna, kDownload));
    f.files.readOnly = true;
    f.files.finishDigests();
    CHECK(f.manifest->entries(f.anna).size() == 1);
    CHECK(f.log.lines.back() == "Could not delete the finished file of download download_000000000001.");
}

TEST_CASE("a file that cannot be deleted keeps its entry")
{
    TransferFixture f;
    f.startAndPause(kFilm, 200);
    f.files.readOnly = true;
    CHECK_FALSE(f.transfers->remove(f.anna, kDownload));
    CHECK(f.manifest->entries(f.anna).size() == 1);
}

TEST_CASE("a finished file is left alone, and one that is missing is fetched again")
{
    TransferFixture f;
    REQUIRE(f.start(kFilm));
    REQUIRE(f.start(kFilm));
    CHECK(f.http.count() == 1);
    f.server.serve(kFilm);
    f.files.finishDigests();
    REQUIRE(f.start(kFilm));
    CHECK_FALSE(f.transfers->resume(f.anna, kDownload));
    CHECK(f.http.count() == 1);

    f.files.contents.clear();
    f.files.readOnly = true;
    const auto refused = f.transfers->start(f.anna, requestFor(kFilm));
    CHECK(refused.error().code == "download_not_stored");
    CHECK(refused.error().message == "Could not create the downloads folder /videos.");
    CHECK(f.entry().status == DownloadStatus::Ready);

    f.files.readOnly = false;
    REQUIRE(f.start(kFilm));
    f.server.serve(kFilm);
    f.files.finishDigests();
    CHECK(f.entry().path() == kPath);
    CHECK(f.file(kPath) == kFilm);
}

TEST_CASE("an entry that cannot be stored starts nothing")
{
    TransferFixture f;
    f.storage.writeFailure = "No space left on device";
    const auto refused = f.transfers->start(f.anna, requestFor(kFilm));
    CHECK(refused.error().message == "No space left on device");
    CHECK(f.http.count() == 0);
    CHECK(f.manifest->entries(f.anna).empty());
}

TEST_CASE("a state that cannot be saved is logged without the address")
{
    TransferFixture f;
    REQUIRE(f.start(kFilm));
    f.storage.writeFailure = "No space left on device";
    f.server.head(kFilm);
    CHECK(f.log.lines == std::vector<std::string>{"Could not save the state of download download_000000000001: No space left on device"});
}

TEST_CASE("progress is told four times a second, after the bytes are stored")
{
    TransferFixture f;
    std::vector<std::int64_t> told;
    const Connection connection = f.transfers->progressed.connect([&](const DownloadAccount &, const std::string &, std::int64_t received, std::int64_t size) {
        CHECK(size == 500);
        CHECK(f.entry().receivedBytes == received);
        told.push_back(received);
    });
    REQUIRE(f.start(kFilm));
    f.server.head(kFilm);
    f.server.send(100);
    f.clock.advance(249ms);
    f.server.send(100);
    f.clock.settle();
    CHECK(told.empty());
    f.clock.advance(1ms);
    f.server.send(100);
    CHECK(told.empty());
    f.clock.settle();
    CHECK(told == std::vector<std::int64_t>{300});
}

TEST_CASE("a listener may end the transfers")
{
    TransferFixture f;
    const Connection connection = f.transfers->changed.connect([&](const DownloadAccount &, const std::string &) { f.transfers.reset(); });
    REQUIRE(f.start(kFilm));
    f.server.head(kFilm);
    f.clock.settle();
    CHECK(f.http.last().cancelled);
    CHECK(f.files.open.empty());
}
