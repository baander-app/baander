#include "baander/client/downloads/manifest.h"

#include "baander/client/downloads/offline_progress.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

constexpr std::string_view kEntry = "downloads.json";
constexpr int kVersion = 1;

std::optional<DownloadStatus> statusNamed(std::string_view name)
{
    using enum DownloadStatus;
    for (const auto status : {Transferring, Paused, Ready, Failed}) {
        if (nameOf(status) == name) return status;
    }
    return std::nullopt;
}

DownloadPause pauseNamed(std::string_view name)
{
    using enum DownloadPause;
    for (const auto pause : {User, LowSpace, Interrupted}) {
        if (nameOf(pause) == name) return pause;
    }
    return None;
}

WallTime timeOf(const Json &json)
{
    return parseIsoTime(json.string()).value_or(WallTime());
}

DownloadTitle readTitle(const Json &stored)
{
    return {.kind = stored["titleKind"].string(), .id = stored["titleId"].string(), .name = stored["title"].string()};
}

Json toJson(const DownloadTitle &title)
{
    return Json::object({{"titleKind", title.kind}, {"titleId", title.id}, {"title", title.name}});
}

DownloadOrder readOrder(const Json &stored)
{
    return {.choice = stored["choice"].string(), .meanScore = stored["meanScore"].maybeNumber(), .requestedAt = parseIsoTime(stored["requestedAt"].string())};
}

Json toJson(const DownloadEntry &entry)
{
    Json stored = toJson(entry.title);
    const DownloadOrder &order = entry.order;
    if (!order.choice.empty()) stored.set("choice", order.choice);
    if (order.meanScore) stored.set("meanScore", *order.meanScore);
    if (order.requestedAt) stored.set("requestedAt", isoTime(*order.requestedAt));
    stored.set("downloadId", entry.downloadId)
        .set("videoPublicId", entry.videoId)
        .set("folder", entry.folder)
        .set("fileName", entry.fileName)
        .set("url", entry.url)
        .set("original", entry.original)
        .set("sha256", entry.sha256)
        .set("status", nameOf(entry.status))
        .set("pauseReason", nameOf(entry.pause))
        .set("failure", entry.failure)
        .set("sizeBytes", entry.sizeBytes)
        .set("receivedBytes", entry.receivedBytes)
        .set("etag", entry.etag)
        .set("confirmationPending", entry.confirmationPending)
        .set("createdAt", isoTime(entry.createdAt))
        .set("updatedAt", isoTime(entry.updatedAt));
    if (entry.positionSeconds > 0) stored.set("positionSeconds", entry.positionSeconds);
    return stored;
}

Json toJson(const ProgressReport &report)
{
    Json stored = report.body;
    stored.set("videoPublicId", report.videoId);
    return stored;
}

std::optional<ProgressReport> readReport(const Json &stored)
{
    const WatchedTitle title{
        .videoId = stored["videoPublicId"].string(),
        .titleKind = stored["titleKind"].string(),
        .titleId = stored["titleId"].string(),
        .sourceGeneration = {},
    };
    const auto at = parseIsoTime(stored["reportedAt"].string());
    if (!at) return std::nullopt;
    ProgressReport report = progressReport(title, stored["action"].string(), stored["positionSeconds"].number(-1), *at);
    return observedAt(report) ? std::optional(std::move(report)) : std::nullopt;
}

template<class Item>
Json listOf(const std::vector<Item> &items)
{
    Json list = Json::array();
    for (const Item &item : items) list.append(toJson(item));
    return list;
}

/** Adds the items that can be read, and says whether all of them can. */
template<class Item, class Read>
bool readList(const Json &list, std::vector<Item> &items, Read read)
{
    bool complete = list.isArray();
    for (const Json &stored : list.items()) {
        if (auto item = read(stored)) items.push_back(*std::move(item));
        else complete = false;
    }
    return complete;
}

template<class Item, class Id>
void replaceOrAdd(std::vector<Item> &items, const Item &item, Id Item::*id)
{
    const auto found = std::ranges::find(items, item.*id, id);
    if (found == items.end()) items.push_back(item);
    else *found = item;
}

} // namespace

std::string_view nameOf(DownloadStatus status)
{
    switch (status) {
    case DownloadStatus::Transferring: return "transferring";
    case DownloadStatus::Paused: return "paused";
    case DownloadStatus::Ready: return "ready";
    case DownloadStatus::Failed: break;
    }
    return "failed";
}

std::string_view nameOf(DownloadPause pause)
{
    switch (pause) {
    case DownloadPause::User: return "user";
    case DownloadPause::LowSpace: return "low_space";
    case DownloadPause::Interrupted: return "interrupted";
    case DownloadPause::None: break;
    }
    return "";
}

DownloadManifest::DownloadManifest(Loop &loop, Storage &storage, const Files &files, Log &log, std::string defaultFolder)
    : loop_(loop), storage_(storage), files_(files), log_(log), defaultFolder_(std::move(defaultFolder))
{
    load();
}

std::expected<void, std::string> DownloadManifest::setFolder(std::string folder)
{
    std::string previous = std::exchange(folder_, std::move(folder));
    auto saved = save();
    if (!saved) folder_ = std::move(previous);
    return saved;
}

std::vector<DownloadEntry> DownloadManifest::entries(const DownloadAccount &account) const
{
    const AccountState *found = find(account);
    return found == nullptr ? std::vector<DownloadEntry>() : found->entries;
}

std::optional<DownloadEntry> DownloadManifest::entry(const DownloadAccount &account, std::string_view downloadId) const
{
    const AccountState *found = find(account);
    if (found == nullptr) return std::nullopt;
    const auto entry = std::ranges::find(found->entries, downloadId, &DownloadEntry::downloadId);
    return entry == found->entries.end() ? std::nullopt : std::optional(*entry);
}

std::expected<void, std::string> DownloadManifest::put(const DownloadAccount &account, const DownloadEntry &entry)
{
    update(account, entry);
    return save();
}

void DownloadManifest::update(const DownloadAccount &account, const DownloadEntry &entry)
{
    replaceOrAdd(state(account).entries, entry, &DownloadEntry::downloadId);
}

void DownloadManifest::confirm(const DownloadAccount &account, std::string_view downloadId, std::string_view sha256)
{
    auto stored = entry(account, downloadId);
    if (!stored || stored->sha256 != sha256) return;
    stored->confirmationPending = false;
    update(account, *stored);
    saveOrWarn();
}

void DownloadManifest::putPosition(const DownloadAccount &account, std::string_view downloadId, double seconds)
{
    auto stored = entry(account, downloadId);
    if (!stored || stored->positionSeconds == seconds) return;
    stored->positionSeconds = seconds;
    update(account, *stored);
    saveOrWarn();
}

void DownloadManifest::remove(const DownloadAccount &account, std::string_view downloadId)
{
    std::erase_if(state(account).entries, [downloadId](const DownloadEntry &entry) { return entry.downloadId == downloadId; });
    saveOrWarn();
}

std::optional<DownloadTitle> DownloadManifest::title(const DownloadAccount &account, std::string_view downloadId) const
{
    const AccountState *found = find(account);
    if (found == nullptr) return std::nullopt;
    const auto title = found->titles.find(downloadId);
    return title == found->titles.end() ? std::nullopt : std::optional(title->second);
}

void DownloadManifest::putTitle(const DownloadAccount &account, std::string_view downloadId, DownloadTitle title)
{
    state(account).titles.insert_or_assign(std::string(downloadId), std::move(title));
    saveOrWarn();
}

DownloadIds DownloadManifest::deleted(const DownloadAccount &account) const
{
    const AccountState *found = find(account);
    return found == nullptr ? DownloadIds() : found->deleted;
}

void DownloadManifest::setDeleted(const DownloadAccount &account, DownloadIds downloadIds)
{
    if (deleted(account) == downloadIds) return;
    state(account).deleted = std::move(downloadIds);
    saveOrWarn();
}

std::vector<ProgressReport> DownloadManifest::progress(const DownloadAccount &account) const
{
    const AccountState *found = find(account);
    return found == nullptr ? std::vector<ProgressReport>() : found->progress;
}

std::expected<void, std::string> DownloadManifest::putProgress(const DownloadAccount &account, const ProgressReport &report)
{
    replaceOrAdd(state(account).progress, report, &ProgressReport::videoId);
    return save();
}

void DownloadManifest::removeProgress(const DownloadAccount &account, std::string_view videoId)
{
    std::erase_if(state(account).progress, [videoId](const ProgressReport &report) { return report.videoId == videoId; });
    saveOrWarn();
}

std::vector<DownloadAccount> DownloadManifest::accounts() const
{
    std::vector<DownloadAccount> found;
    for (const AccountState &state : accounts_) {
        if (!state.entries.empty() || !state.progress.empty()) found.push_back(state.account);
    }
    return found;
}

UsedPaths DownloadManifest::usedPaths() const
{
    UsedPaths paths;
    for (const AccountState &state : accounts_) {
        for (const DownloadEntry &entry : state.entries) paths.insert(files_.caseFolded(entry.path()));
    }
    return paths;
}

const DownloadManifest::AccountState *DownloadManifest::find(const DownloadAccount &account) const
{
    const auto found = std::ranges::find(accounts_, account, &AccountState::account);
    return found == accounts_.end() ? nullptr : &*found;
}

DownloadManifest::AccountState &DownloadManifest::state(const DownloadAccount &account)
{
    const auto found = std::ranges::find(accounts_, account, &AccountState::account);
    return found == accounts_.end() ? accounts_.emplace_back(AccountState{.account = account, .entries = {}, .progress = {}, .titles = {}, .deleted = {}}) : *found;
}

void DownloadManifest::load()
{
    const auto bytes = storage_.read(kEntry);
    if (!bytes) {
        unreadable_ = "The downloads list cannot be read: " + bytes.error();
        return log_.warning(*unreadable_);
    }
    if (!*bytes) return;
    if (read(Json::parse(**bytes).value_or(Json()))) return;

    std::string time = isoTime(loop_.wallNow());
    std::erase_if(time, [](char c) { return c < '0' || c > '9'; });
    const std::string aside = std::string(kEntry) + ".damaged-" + time;
    constexpr std::string_view kDamaged = "The downloads list could not be read in full. ";
    if (const auto kept = storage_.write(aside, **bytes); !kept) {
        unreadable_ = std::string(kDamaged) + "It could not be set aside: " + kept.error();
        return log_.warning(*unreadable_);
    }
    log_.warning(std::string(kDamaged) + "It is kept as " + aside + '.');
    saveOrWarn();
}

bool DownloadManifest::read(const Json &stored)
{
    if (stored["version"].integer() != kVersion) return false;
    folder_ = stored["folder"].string();
    bool complete = stored["accounts"].isArray();
    for (const Json &item : stored["accounts"].items()) {
        const auto server = Url::parse(item["serverOrigin"].string());
        const auto account = server ? downloadAccount(*server, item["userId"].string()) : std::nullopt;
        if (!account) {
            complete = false;
            continue;
        }
        AccountState &target = state(*account);
        complete &= readList(item["downloads"], target.entries, [this](const Json &json) { return readEntry(json); });
        complete &= readList(item["progress"], target.progress, readReport);
        for (const auto &[id, title] : item["titles"].members()) target.titles.insert_or_assign(id, readTitle(title));
        for (const Json &id : item["deleted"].items()) target.deleted.insert(id.string());
    }
    return complete;
}

std::optional<DownloadEntry> DownloadManifest::readEntry(const Json &stored) const
{
    const auto status = statusNamed(stored["status"].string());
    DownloadEntry entry{
        .downloadId = stored["downloadId"].string(),
        .videoId = stored["videoPublicId"].string(),
        .title = readTitle(stored),
        .order = readOrder(stored),
        .folder = stored["folder"].string(),
        .fileName = stored["fileName"].string(),
        .url = stored["url"].string(),
        .original = stored["original"].boolean(),
        .sha256 = stored["sha256"].string(),
        .status = status.value_or(DownloadStatus::Failed),
        .pause = pauseNamed(stored["pauseReason"].string()),
        .failure = stored["failure"].string(),
        .sizeBytes = stored["sizeBytes"].integer(),
        .receivedBytes = stored["receivedBytes"].integer(),
        .etag = stored["etag"].string(),
        .confirmationPending = stored["confirmationPending"].boolean(),
        .positionSeconds = std::max(0.0, stored["positionSeconds"].number()),
        .createdAt = timeOf(stored["createdAt"]),
        .updatedAt = timeOf(stored["updatedAt"]),
    };
    if (!status || !isServerId(entry.downloadId) || entry.folder.empty() || !isFileName(entry.fileName)) return std::nullopt;
    if (entry.status == DownloadStatus::Transferring) {
        entry.status = DownloadStatus::Paused;
        entry.pause = DownloadPause::Interrupted;
        entry.failure.clear();
        entry.receivedBytes = files_.size(entry.partPath()).value_or(0);
    }
    return entry;
}

void DownloadManifest::saveOrWarn()
{
    if (const auto saved = save(); !saved) log_.warning("Could not save the downloads list: " + saved.error());
}

std::expected<void, std::string> DownloadManifest::save()
{
    if (unreadable_) return std::unexpected(*unreadable_);
    Json accounts = Json::array();
    for (const AccountState &state : accounts_) {
        if (state.entries.empty() && state.progress.empty() && state.titles.empty() && state.deleted.empty()) continue;
        Json titles = Json::object();
        for (const auto &[id, title] : state.titles) titles.set(id, toJson(title));
        Json stored = Json::object({
            {"serverOrigin", state.account.serverOrigin},
            {"userId", state.account.userId},
            {"downloads", listOf(state.entries)},
            {"progress", listOf(state.progress)},
            {"titles", std::move(titles)},
        });
        if (!state.deleted.empty()) {
            Json deleted = Json::array();
            for (const std::string &id : state.deleted) deleted.append(id);
            stored.set("deleted", std::move(deleted));
        }
        accounts.append(std::move(stored));
    }
    const Json stored = Json::object({{"version", kVersion}, {"folder", folder_}, {"accounts", std::move(accounts)}});
    return storage_.write(kEntry, stored.dump());
}

} // namespace baander::client
