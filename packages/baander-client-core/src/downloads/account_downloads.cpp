#include "baander/client/downloads/account_downloads.h"

#include "baander/client/downloads/download_rows.h"

#include <algorithm>
#include <cmath>
#include <utility>

namespace baander::client {

namespace {

/** The files of a device that has none. */
class NoFiles final : public Files
{
public:
    std::optional<std::int64_t> size(std::string_view) const override { return std::nullopt; }
    bool exists(std::string_view) const override { return false; }
    std::optional<std::int64_t> freeSpace(std::string_view) const override { return std::nullopt; }
    bool createFolder(std::string_view) override { return false; }
    bool canStoreIn(std::string_view) override { return false; }
    bool rename(std::string_view, std::string_view) override { return false; }
    bool remove(std::string_view) override { return false; }
    std::unique_ptr<FileWriter> writer() override { return nullptr; }
    std::unique_ptr<FileDigest> sha256(std::string_view, std::function<void(std::optional<std::string>)>) override { return nullptr; }
    std::string composed(std::string_view text) const override { return std::string(text); }
    std::string caseFolded(std::string_view text) const override { return std::string(text); }
};

std::unexpected<Failure> unavailable()
{
    return refused("downloads_unavailable", "This device cannot keep downloads.");
}

DownloadRow rowOf(const DownloadEntry &entry, const Files &files)
{
    const bool missing = entry.status == DownloadStatus::Ready && !files.size(entry.path());
    return {
        .downloadId = entry.downloadId,
        .videoId = entry.videoId,
        .title = entry.title,
        .order = entry.order,
        .folder = entry.folder,
        .fileName = entry.fileName,
        .path = entry.path(),
        .original = entry.original,
        .status = std::string(missing ? "missing" : nameOf(entry.status)),
        .pauseReason = std::string(nameOf(entry.pause)),
        .failure = entry.failure,
        .sizeBytes = entry.sizeBytes,
        .receivedBytes = missing ? 0 : entry.receivedBytes,
        .positionSeconds = entry.positionSeconds,
        .createdAt = entry.createdAt,
        .updatedAt = entry.updatedAt,
    };
}

enum class Delivery { Accepted, Refused, Later };

Delivery deliveryOf(const ApiAnswer &answer)
{
    if (!answer.isFromBaander()) return Delivery::Later;
    if (answer.ok()) return Delivery::Accepted;
    const int status = answer.status;
    const bool later = status < 400 || status >= 500 || status == 401 || status == 408 || status == 409 || status == 429;
    return later ? Delivery::Later : Delivery::Refused;
}

} // namespace

AccountDownloads::AccountDownloads(Loop &loop, ApiClient &api, Http &http, Storage &storage, Files *files, Log &log, Options options)
    : loop_(loop)
    , api_(api)
    , retryInterval_(options.retryInterval)
    , noFiles_(files == nullptr ? std::make_unique<NoFiles>() : nullptr)
    , files_(files == nullptr ? *noFiles_ : *files)
    , manifest_(loop, storage, files_, log, std::move(options.defaultFolder))
    , progress_(manifest_)
    , transfers_(loop, http, files_, manifest_, log)
    , retry_(loop, [this] { sync(); })
{
    scope_.connect(transfers_.changed, [this](const DownloadAccount &account, const std::string &id) { entryChanged(account, id); });
    scope_.connect(transfers_.progressed, [this](const DownloadAccount &account, const std::string &id, std::int64_t received, std::int64_t size) {
        entryProgressed(account, id, received, size);
    });
    refresh();
}

AccountDownloads::~AccountDownloads() = default;

void AccountDownloads::setMember(std::optional<std::string> userId)
{
    member_ = std::move(userId);
    ++session_;
    chosen_.reset();
    confirming_.clear();
    sendingReport_ = false;
    // A listener may destroy this.
    auto deliver = scope_.callback([this] { sync(); });
    refresh();
    deliver();
}

void AccountDownloads::show(std::optional<DownloadAccount> account)
{
    chosen_ = std::move(account);
    refresh();
}

const DownloadRow *LocalDownloads::find(std::string_view downloadId) const
{
    const auto found = std::ranges::find(rows(), downloadId, &DownloadRow::downloadId);
    return found == rows().end() ? nullptr : &*found;
}

void AccountDownloads::rememberTitle(std::string_view downloadId, DownloadTitle title)
{
    if (const auto account = signedIn()) manifest_.putTitle(*account, downloadId, std::move(title));
}

std::optional<DownloadTitle> AccountDownloads::titleOf(std::string_view downloadId) const
{
    return shown_ ? manifest_.title(*shown_, downloadId) : std::nullopt;
}

DownloadIds AccountDownloads::deleted() const
{
    return shown_ ? manifest_.deleted(*shown_) : DownloadIds();
}

void AccountDownloads::setDeleted(DownloadIds downloadIds)
{
    if (shown_) manifest_.setDeleted(*shown_, std::move(downloadIds));
}

std::expected<void, Failure> AccountDownloads::start(const Json &download, std::optional<DownloadTitle> title)
{
    if (!available()) return unavailable();
    const auto account = signedIn();
    if (!account) return refused("signed_out", "Sign in to fetch this download.");
    const std::string downloadId = download["id"].string();
    if (!title) title = manifest_.title(*account, downloadId);
    DownloadTitle named = title.value_or(DownloadTitle());
    const DownloadTitle served = titleInItem(download);
    if (named.name.empty()) named.name = served.name;
    if (named.kind.empty() || named.id.empty()) {
        named.kind = served.kind;
        named.id = served.id;
    }
    return transfers_.start(*account, {
        .downloadId = downloadId,
        .videoId = download["video"].string(),
        .title = std::move(named),
        .order = orderInItem(download),
        .fileName = download["fileName"].string(),
        .url = download["transferUrl"].string(),
        .sha256 = download["sha256"].string(),
        .original = download["selection"]["original"].boolean(),
        .sizeBytes = download["fileBytes"].integer(),
    });
}

void AccountDownloads::pause(std::string_view downloadId)
{
    if (shown_) transfers_.pause(*shown_, downloadId);
}

std::expected<void, Failure> AccountDownloads::resume(std::string_view downloadId)
{
    if (shown_ && transfers_.resume(*shown_, downloadId)) return {};
    return refused("download_not_resumable", "This download can no longer be resumed.");
}

std::expected<void, Failure> AccountDownloads::remove(std::string_view downloadId)
{
    if (shown_ && transfers_.remove(*shown_, downloadId)) return {};
    return refused("download_not_deleted", "Could not delete the file from the downloads folder.");
}

std::expected<std::string, Failure> AccountDownloads::file(std::string_view downloadId)
{
    const auto entry = shown_ ? manifest_.entry(*shown_, downloadId) : std::nullopt;
    const bool there = entry && entry->status == DownloadStatus::Ready && files_.size(entry->path());
    refresh();
    if (there) return entry->path();
    return refused("download_missing", "The file is no longer in its folder.");
}

std::expected<void, Failure> AccountDownloads::setFolder(std::string folder)
{
    if (!available()) return unavailable();
    if (folder.empty()) return refused("folder_not_local", "Choose a folder on this computer.");
    if (!files_.createFolder(folder) || !files_.canStoreIn(folder)) {
        return refused("folder_not_writable", "Bånder cannot store files in " + folder + ". Choose another folder.");
    }
    if (!manifest_.setFolder(std::move(folder))) return refused("folder_not_saved", "Could not save the downloads folder.");
    announce({{true, &folderChanged}, {measure(), &storageChanged}});
    return {};
}

void AccountDownloads::refresh()
{
    const auto shown = accountToShow();
    const bool online = shown && shown == signedIn();
    std::vector<DownloadRow> rows;
    if (shown) {
        for (const DownloadEntry &entry : manifest_.entries(*shown)) rows.push_back(rowOf(entry, files_));
    }
    // Every value is the present one before the first signal, because a listener may read any of them.
    const bool accountDiffers = std::exchange(shown_, shown) != shown;
    const bool onlineDiffers = std::exchange(online_, online) != online;
    std::vector<DownloadAccount> accounts = manifest_.accounts();
    const bool accountsDiffer = accounts != accounts_;
    accounts_ = std::move(accounts);
    const bool rowsDiffer = rows != rows_;
    rows_ = std::move(rows);
    const bool storageDiffers = measure();
    announce({
        {accountDiffers || onlineDiffers, &accountChanged},
        {accountsDiffer, &accountsChanged},
        {rowsDiffer, &rowsChanged},
        {storageDiffers, &storageChanged},
    });
}

bool AccountDownloads::reportProgress(std::string_view downloadId, double positionSeconds, std::string_view action)
{
    const auto owner = ownerOf(downloadId);
    if (!owner) return false;
    const DownloadEntry entry = *manifest_.entry(*owner, downloadId);
    manifest_.putPosition(*owner, downloadId, action != "end" && std::isfinite(positionSeconds) ? std::max(0.0, positionSeconds) : 0);
    const WatchedTitle title{.videoId = entry.videoId, .titleKind = entry.title.kind, .titleId = entry.title.id, .sourceGeneration = {}};
    const bool kept = progress_.add(*owner, progressReport(title, action, positionSeconds, loop_.wallNow()));
    if (kept && owner == signedIn()) sync();
    refresh();
    return kept;
}

void AccountDownloads::sync()
{
    retry_.stop();
    const auto account = signedIn();
    if (!account) return;
    for (const DownloadEntry &entry : manifest_.entries(*account)) {
        if (entry.confirmationPending && !confirming_.contains(entry.downloadId)) confirm(*account, entry);
    }
    if (!sendingReport_) sendNextReport(*account);
}

std::optional<DownloadAccount> AccountDownloads::signedIn() const
{
    return member_ ? downloadAccount(api_.server(), *member_) : std::nullopt;
}

std::optional<DownloadAccount> AccountDownloads::accountToShow() const
{
    if (member_) return signedIn();
    if (chosen_) return chosen_;
    const std::vector<DownloadAccount> known = manifest_.accounts();
    return known.size() == 1 ? std::optional(known.front()) : std::nullopt;
}

std::optional<DownloadAccount> AccountDownloads::ownerOf(std::string_view downloadId) const
{
    // One server reached at two addresses gives both accounts the same download.
    if (shown_ && manifest_.entry(*shown_, downloadId)) return shown_;
    for (const DownloadAccount &account : manifest_.accounts()) {
        if (manifest_.entry(account, downloadId)) return account;
    }
    return std::nullopt;
}

bool AccountDownloads::measure()
{
    std::int64_t stored = 0;
    for (const DownloadRow &row : rows_) stored += row.receivedBytes;
    const auto free = files_.freeSpace(folder());
    const bool storedDiffers = std::exchange(storedBytes_, stored) != stored;
    const bool freeDiffers = std::exchange(freeBytes_, free) != free;
    return storedDiffers || freeDiffers;
}

void AccountDownloads::announce(std::initializer_list<std::pair<bool, const Signal<> *>> changes)
{
    // A listener may destroy this, and the signals with it.
    auto emit = scope_.callback([](const Signal<> *signal) { (*signal)(); });
    for (const auto &[changed, signal] : changes) {
        if (changed) emit(signal);
    }
}

void AccountDownloads::entryChanged(const DownloadAccount &account, const std::string &downloadId)
{
    const auto entry = manifest_.entry(account, downloadId);
    auto deliver = scope_.callback([this] { sync(); });
    refresh();
    if (entry && entry->confirmationPending) deliver();
}

void AccountDownloads::entryProgressed(const DownloadAccount &account, const std::string &downloadId, std::int64_t received, std::int64_t size)
{
    if (account != shown_) return;
    for (DownloadRow &row : rows_) {
        if (row.downloadId != downloadId) continue;
        row.receivedBytes = received;
        row.sizeBytes = size;
    }
    auto storage = scope_.callback([this] { announce({{measure(), &storageChanged}}); });
    progressed(downloadId, received, size);
    storage();
}

void AccountDownloads::confirm(const DownloadAccount &account, const DownloadEntry &entry)
{
    confirming_.insert(entry.downloadId);
    api_.send(jsonRequest("POST", "/api/downloads/" + entry.downloadId + "/fetched", Json::object({{"sha256", entry.sha256}})),
              scope_.callback([this, account, id = entry.downloadId, sha256 = entry.sha256, session = session_](const ApiAnswer &answer) {
        const bool current = session_ == session;
        if (current) confirming_.erase(id);
        const Delivery delivery = deliveryOf(answer);
        if (delivery == Delivery::Later) {
            // 409: the server prepares the file again, which can take hours; the next sync() asks.
            if (current && answer.status != 409) deliverLater();
            return;
        }
        manifest_.confirm(account, id, sha256);
        // It has been fetched anew while the server answered about the earlier file.
        if (const auto stored = manifest_.entry(account, id); current && stored && stored->confirmationPending) confirm(account, *stored);
        if (delivery == Delivery::Accepted) confirmed(id);
    }));
}

void AccountDownloads::sendNextReport(const DownloadAccount &account)
{
    const std::vector<ProgressReport> pending = progress_.pending(account);
    sendingReport_ = !pending.empty();
    if (!sendingReport_) return;
    api_.send(progressRequest(pending.front()),
              scope_.callback([this, account, report = pending.front(), session = session_](const ApiAnswer &answer) {
        const Delivery delivery = deliveryOf(answer);
        auto dropped = scope_.callback([this, &report] { progressDropped(report.videoId); });
        auto goOn = scope_.callback([this, &account, session, delivery] {
            if (session_ != session) return;
            if (delivery != Delivery::Later) return sendNextReport(account);
            sendingReport_ = false;
            deliverLater();
        });
        if (delivery != Delivery::Later) {
            progress_.settle(account, report);
            refresh();
        }
        if (delivery == Delivery::Refused) dropped();
        goOn();
    }));
}

void AccountDownloads::deliverLater()
{
    if (!retry_.isActive()) retry_.start(retryInterval_);
}

} // namespace baander::client
