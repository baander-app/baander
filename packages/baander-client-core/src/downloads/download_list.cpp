#include "baander/client/downloads/download_list.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/url.h"
#include "baander/client/downloads/download_rows.h"
#include "baander/client/downloads/download_text.h"
#include "baander/client/downloads/transfers.h"

#include <algorithm>
#include <map>
#include <ranges>
#include <utility>

namespace baander::client {

namespace {

/** The server does not announce that a download has moved up in its queue. */
constexpr seconds kQueueSample{30};
constexpr seconds kPatience{30};
/** Between two reads that no screen shows. The server tells of every percent of an encode. */
constexpr seconds kUnseenDistance{30};
constexpr milliseconds kShownDistance{500};

ResourceRequest undeliveredDownloads()
{
    return {
        .path = "/api/downloads",
        .parameters = Json::object({{"list", "undelivered"}}),
        .parts = Parts::Cursor,
        .size = 50,
        .failure = "Could not load the downloads that did not arrive. Try again.",
    };
}

std::string pathOf(const std::string &downloadId)
{
    return "/api/downloads/" + percentEncoded(downloadId);
}

/** Whether neither the person nor a lack of space stopped the transfer. */
bool wasInterrupted(const DownloadRow &local)
{
    return (local.status == "paused" && local.pauseReason == "interrupted")
        || (local.status == "failed" && local.failure == transfer_failure::kNetworkError);
}

} // namespace

DownloadList::DownloadList(Loop &loop, ApiClient &api, LiveUpdates &live, LocalDownloads &local, DownloadRequests &requests)
    : loop_(loop), api_(api), local_(local), requests_(requests), undelivered_(loop, api, live), schedule_(loop, live, [this] { read(); })
{
    schedule_.follow({"downloads"});
    scope_.connect(local.accountChanged, [this] { startAnew(); });
    scope_.connect(local.rowsChanged, [this] { changed(); });
    scope_.connect(local.progressed, [this](const std::string &, std::int64_t, std::int64_t) { changed(); });
    scope_.connect(local.confirmed, [this](const std::string &) {
        if (local_.online()) read();
    });
    scope_.connect(undelivered_.changed, [this] {
        // What closes it changes more than its rows, and tells of all at once.
        if (!undeliveredOpen_) return;
        const ResourceState &undelivered = undelivered_.state();
        if (undeliveredOld_) readUndelivered();
        else if (!isReadingUndelivered() && !undelivered.failure && !undelivered.outdated) left_.clear();
        changed();
    });
    scope_.connect(requests.created, [this](const Json &download) {
        // Its file is on its way already, or was refused with a message.
        if (requests_.canFetch(download)) settled_.insert(download["id"].string());
        adopt(download);
    });
    // Unless a screen or a sign-in has begun by then.
    scope_.post(loop, [this] {
        if (lastRead_ == 0 && local_.online()) startAnew();
    });
}

DownloadList::~DownloadList() = default;

void DownloadList::open()
{
    startAnew();
}

void DownloadList::startAnew()
{
    drop();
    kept_.clear();
    left_.clear();
    known_ = false;
    undeliveredCount_ = 0;
    undeliveredOpen_ = false;
    undelivered_.open({});
    hidden_.clear();
    settled_.clear();
    problem_.clear();
    failure_.reset();
    outdated_ = false;
    updateSchedule();
    retry();
}

void DownloadList::retry()
{
    failure_.reset();
    loading_ = local_.online();
    undeliveredOld_ = true;
    if (loading_) read();
    changed();
}

void DownloadList::refresh()
{
    undeliveredOld_ = true;
    if (local_.online()) read();
}

void DownloadList::more()
{
    if (undelivered_.state().failure) undelivered_.retry();
    else undelivered_.more();
}

void DownloadList::setShown(bool shown)
{
    shown_ += shown ? 1 : -1;
    updateSchedule();
    undelivered_.setShown(shown_ > 0);
    // While no screen is shown, the reads are too far apart to see every change.
    if (shown && shown_ == 1) undeliveredOld_ = true;
    readUndelivered();
    sample();
}

void DownloadList::setHeld(bool held)
{
    holds_ += held ? 1 : -1;
    updateSchedule();
}

void DownloadList::updateSchedule()
{
    schedule_.setDistance(shown_ > 0 ? kShownDistance : kUnseenDistance);
    schedule_.setShown(local_.online());
    schedule_.setHeld(holds_ > 0 || changes_ > 0);
}

ResourceState DownloadList::state() const
{
    const ResourceState &undelivered = undelivered_.state();
    ResourceState state;
    state.loading = loading_;
    state.outdated = outdated_ || undelivered.outdated;
    state.failure = failure_;
    state.loadingMore = undelivered.loading || undelivered.loadingMore;
    state.moreFailure = undelivered.failure ? undelivered.failure : undelivered.moreFailure;
    state.complete = undelivered.complete && !undelivered.loading && !undelivered.failure;
    state.value = Json::object({{"devices", requests_.devices()}, {"problem", problem_}});
    const bool unread = !known_ && local_.online();
    std::set<std::string, std::less<>> added;
    std::vector<std::pair<WallTime, Json>> rows;
    const auto add = [&](const Json &server, const DownloadRow *local, const std::string &id) {
        if (hidden_.contains(id) || !added.insert(id).second) return;
        const auto title = local_.titleOf(id);
        const KnownDownload download{
            .server = server, .unread = unread && server.isNull(), .local = local, .title = title ? title->name : std::string()};
        Json row = describeDownload(download, requests_.devices());
        row.set("busy", busy_.contains(id));
        const auto addedAt = parseIsoTime(row["addedAt"].string());
        rows.emplace_back(addedAt.value_or(WallTime()), std::move(row));
    };
    // The first one of an ID is shown: a retry makes a kept download of an undelivered one that was read before.
    for (const Json::Array *downloads : {&kept_, &undelivered.rows, &left_}) {
        for (const Json &download : *downloads) {
            const std::string id = download["id"].string();
            add(download, local_.find(id), id);
        }
    }
    for (const DownloadRow &local : std::views::reverse(local_.rows())) add({}, &local, local.downloadId);
    std::ranges::stable_sort(rows, std::ranges::greater(), &std::pair<WallTime, Json>::first);
    state.rows.reserve(rows.size());
    for (auto &[addedAt, row] : rows) state.rows.push_back(std::move(row));
    state.total = static_cast<std::int64_t>(state.rows.size());
    return state;
}

const Json *DownloadList::find(std::string_view downloadId) const
{
    const auto found = std::ranges::find_if(kept_, [&](const Json &download) { return download["id"].string() == downloadId; });
    return found == kept_.end() ? nullptr : &*found;
}

void DownloadList::read()
{
    const int id = ++lastRead_;
    reading_ = id;
    schedule_.started();
    requests_.readDevices(scope_.callback([this, id](const std::optional<Failure> &failure) {
        if (id != reading_) return;
        if (failure) return fail(*failure);
        readDownloads(id);
    }));
}

void DownloadList::readDownloads(int id)
{
    ApiRequest request = getRequest("/api/downloads?list=kept");
    request.inactivityTimeout = kPatience;
    api_.send(std::move(request), scope_.callback([this, id](const ApiAnswer &answer) {
        if (id != reading_) return;
        if (!answer.ok()) return fail(failureOf(answer, loop_.wallNow()));
        show(answer.json());
    }));
}

void DownloadList::show(const Json &answer)
{
    reading_ = 0;
    Json::Array before = std::exchange(kept_, answer["data"].items());
    DownloadIds kept;
    for (const Json &download : kept_) kept.insert(download["id"].string());
    for (Json &download : before) {
        if (!kept.contains(download["id"].string())) leave(std::move(download));
    }
    const std::int64_t count = answer["meta"]["undelivered"].integer();
    const bool isAnyBack = std::ranges::any_of(undelivered_.state().rows, [&](const Json &download) { return kept.contains(download["id"].string()); });
    if (count != undeliveredCount_ || isAnyBack) undeliveredOld_ = true;
    undeliveredCount_ = count;
    known_ = true;
    loading_ = false;
    outdated_ = false;
    failure_.reset();
    DownloadIds deleted = local_.deleted();
    std::erase_if(deleted, [this](const std::string &id) { return !mayBeKeptByServer(id); });
    local_.setDeleted(std::move(deleted));
    fetchFinished();
    sample();
    schedule_.ended(true);
    readUndelivered();
    changed();
}

void DownloadList::leave(Json download)
{
    left_.push_back(std::move(download));
    undeliveredOld_ = true;
}

void DownloadList::readUndelivered()
{
    if (shown_ == 0 || !known_ || !undeliveredOld_) return;
    if (undeliveredCount_ == 0) {
        undeliveredOld_ = false;
        undeliveredOpen_ = false;
        undelivered_.open({});
        left_.clear();
        changed();
    } else if (!isReadingUndelivered()) {
        undeliveredOld_ = false;
        if (std::exchange(undeliveredOpen_, true)) undelivered_.refresh();
        else undelivered_.open(undeliveredDownloads());
    }
}

void DownloadList::fail(Failure failure)
{
    reading_ = 0;
    const bool settled = !mayPass(failure.status);
    const seconds wait = failure.retryAfter;
    if (std::exchange(loading_, false) || failure_) failure_ = downloadFailure(std::move(failure), "Try again.");
    else outdated_ = true;
    schedule_.ended(settled, wait);
    changed();
}

void DownloadList::drop()
{
    if (std::exchange(reading_, 0) != 0) schedule_.dropped();
}

void DownloadList::sample()
{
    const bool queues = shown_ > 0 && std::ranges::any_of(kept_, [](const Json &download) { return download["state"].string() == "queued"; });
    schedule_.sampleEvery(queues ? kQueueSample : seconds(0));
}

bool DownloadList::mayBeKeptByServer(std::string_view downloadId) const
{
    const Json *download = find(downloadId);
    return download == nullptr ? !known_ : isKeptByServer(*download);
}

void DownloadList::fetchFinished()
{
    const DownloadIds deleted = local_.deleted();
    for (const Json &download : kept_) {
        const std::string id = download["id"].string();
        if (!requests_.canFetch(download) || deleted.contains(id)) continue;
        const DownloadRow *local = local_.find(id);
        const bool isNew = local == nullptr && download["state"].string() == "ready" && settled_.insert(id).second;
        if (!isNew && (local == nullptr || !wasInterrupted(*local))) continue;
        if (const auto started = local_.start(download); !started) problem_ = started.error().message;
    }
}

void DownloadList::adopt(const Json &download)
{
    const auto known = std::ranges::find(kept_, download["id"], [](const Json &entry) { return entry["id"]; });
    const bool isKept = isKeptByServer(download);
    if (!isKept && known != kept_.end()) kept_.erase(known);
    else if (isKept && known != kept_.end()) *known = download;
    else if (isKept) kept_.insert(kept_.begin(), download);
    // One that has failed at once is among the undelivered ones.
    const bool failed = !isKept && !hidden_.contains(download["id"].string());
    if (failed) leave(download);
    // The answer that is on its way may be older.
    if (reading_ != 0 || failed) read();
    fetchFinished();
    sample();
    changed();
}

void DownloadList::change(ApiRequest request, std::function<void(const ApiAnswer &)> answered)
{
    ++changes_;
    if (!loading_) drop();
    updateSchedule();
    requests_.send(std::move(request), scope_.callback([this, answered = std::move(answered)](const ApiAnswer &answer) {
        --changes_;
        updateSchedule();
        answered(answer);
    }));
}

std::expected<void, Failure> DownloadList::fetch(const std::string &downloadId)
{
    DownloadIds deleted = local_.deleted();
    deleted.erase(downloadId);
    local_.setDeleted(std::move(deleted));
    const Json *download = find(downloadId);
    // The server's address is of this sign-in, and the entry's may be of an earlier one.
    if (download != nullptr && (requests_.canFetch(*download) || local_.find(downloadId) == nullptr)) return local_.start(*download);
    return local_.resume(downloadId);
}

void DownloadList::prepareAgain(const std::string &downloadId, Done done)
{
    busy_.insert(downloadId);
    change(jsonRequest("POST", pathOf(downloadId) + "/retry", Json::object()), [this, downloadId, done = std::move(done)](const ApiAnswer &answer) {
        busy_.erase(downloadId);
        if (!answer.ok()) {
            changed();
            return done(std::unexpected(downloadFailure(failureOf(answer, loop_.wallNow()), "Could not start the download again.")));
        }
        const Json download = answer.json()["data"];
        const std::string id = download["id"].string();
        if (id != downloadId) {
            if (auto title = local_.titleOf(downloadId)) local_.rememberTitle(id, *std::move(title));
            hidden_.insert(downloadId);
        }
        adopt(download);
        done(Json::object({{"id", id}}));
    });
    changed();
}

void DownloadList::remove(const std::string &downloadId, Done done)
{
    settled_.insert(downloadId);
    if (local_.find(downloadId) != nullptr) {
        if (const auto removed = local_.remove(downloadId); !removed) return done(std::unexpected(removed.error()));
    }
    const bool mayBeKept = mayBeKeptByServer(downloadId);
    if (mayBeKept) {
        DownloadIds deleted = local_.deleted();
        deleted.insert(downloadId);
        local_.setDeleted(std::move(deleted));
    }
    hide(downloadId);
    if (!mayBeKept || !local_.online()) return done(Json());
    change(deleteRequest(pathOf(downloadId)), [this, downloadId, done = std::move(done)](const ApiAnswer &answer) {
        if (answer.ok()) {
            adopt(answer.json()["data"]);
            return done(Json());
        }
        if (answer.status == 404) return done(Json());
        hidden_.erase(downloadId);
        changed();
        done(std::unexpected(downloadFailure(failureOf(answer, loop_.wallNow()), "The server still keeps its copy. Try to delete it again.")));
    });
}

void DownloadList::hide(const std::string &downloadId)
{
    hidden_.insert(downloadId);
    changed();
}

} // namespace baander::client
