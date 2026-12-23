#include "baander/client/downloads/download_list.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/url.h"
#include "baander/client/downloads/download_rows.h"
#include "baander/client/downloads/download_text.h"

#include <algorithm>
#include <map>
#include <ranges>
#include <utility>

namespace baander::client {

namespace {

/** The server does not announce that a download has moved up in its queue. */
constexpr seconds kQueueSample{30};
constexpr seconds kPatience{30};

/** Whether asking again can bring another answer. */
bool mayPass(int status)
{
    return status < 400 || status >= 500 || status == 408 || status == 429;
}

std::string pathOf(const std::string &downloadId)
{
    return "/api/downloads/" + percentEncoded(downloadId);
}

} // namespace

DownloadList::DownloadList(Loop &loop, ApiClient &api, LiveUpdates &live, LocalDownloads &local, DownloadRequests &requests)
    : loop_(loop), api_(api), local_(local), requests_(requests), schedule_(loop, live, [this] { read(); })
{
    schedule_.follow({"downloads"});
    scope_.connect(local.accountChanged, [this] { startAnew(); });
    scope_.connect(local.rowsChanged, [this] { changed(); });
    scope_.connect(local.progressed, [this](const std::string &, std::int64_t, std::int64_t) { changed(); });
    scope_.connect(local.confirmed, [this](const std::string &) { refresh(); });
    scope_.connect(requests.created, [this](const Json &download) {
        // Its file is on its way already, or was refused with a message.
        if (requests_.canFetch(download)) settled_.insert(download["id"].string());
        adopt(download);
    });
}

DownloadList::~DownloadList() = default;

void DownloadList::open()
{
    ++screens_;
    startAnew();
}

void DownloadList::close()
{
    --screens_;
    if (screens_ == 0) drop();
}

void DownloadList::startAnew()
{
    drop();
    downloads_.clear();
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
    loading_ = isRead();
    if (loading_) read();
    changed();
}

void DownloadList::refresh()
{
    if (isRead()) read();
}

void DownloadList::setShown(bool shown)
{
    shown_ += shown ? 1 : -1;
    updateSchedule();
}

void DownloadList::setHeld(bool held)
{
    holds_ += held ? 1 : -1;
    updateSchedule();
}

void DownloadList::updateSchedule()
{
    schedule_.setShown(shown_ > 0 && local_.online());
    schedule_.setHeld(holds_ > 0 || changes_ > 0);
}

ResourceState DownloadList::state() const
{
    ResourceState state;
    state.loading = loading_;
    state.outdated = outdated_;
    state.failure = failure_;
    state.value = Json::object({{"devices", requests_.devices()}, {"problem", problem_}});
    const auto add = [&](const Json &server, const DownloadRow *local, const std::string &id) {
        if (hidden_.contains(id)) return;
        const auto title = local_.titleOf(id);
        Json row = describeDownload({.server = server, .local = local, .title = title ? title->name : std::string()}, requests_.devices());
        if (!row.isNull()) state.rows.push_back(std::move(row.set("busy", busy_.contains(id))));
    };
    for (const Json &download : downloads_) {
        const std::string id = download["id"].string();
        add(download, local_.find(id), id);
    }
    for (const DownloadRow &local : std::views::reverse(local_.rows())) {
        if (find(local.downloadId) == nullptr) add({}, &local, local.downloadId);
    }
    state.total = static_cast<std::int64_t>(state.rows.size());
    return state;
}

const Json *DownloadList::find(std::string_view downloadId) const
{
    const auto found = std::ranges::find_if(downloads_, [&](const Json &download) { return download["id"].string() == downloadId; });
    return found == downloads_.end() ? nullptr : &*found;
}

void DownloadList::read()
{
    const int id = ++lastRead_;
    reading_ = id;
    schedule_.started();
    requests_.readDevices(scope_.callback([this, id](const std::optional<Failure> &failure) {
        if (id != reading_) return;
        if (failure) return fail(*failure);
        ApiRequest request = getRequest("/api/downloads");
        request.inactivityTimeout = kPatience;
        api_.send(std::move(request), scope_.callback([this, id](const ApiAnswer &answer) {
            if (id != reading_) return;
            if (!answer.ok()) return fail(failureOf(answer, loop_.wallNow()));
            show(answer.json()["data"].items());
        }));
    }));
}

void DownloadList::show(Json::Array downloads)
{
    reading_ = 0;
    downloads_ = std::move(downloads);
    loading_ = false;
    outdated_ = false;
    failure_.reset();
    fetchFinished();
    sample();
    schedule_.ended(true);
    changed();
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
    const bool queues = std::ranges::any_of(downloads_, [](const Json &download) { return download["state"].string() == "queued"; });
    schedule_.sampleEvery(queues ? kQueueSample : seconds(0));
}

void DownloadList::fetchFinished()
{
    for (const Json &download : downloads_) {
        const std::string id = download["id"].string();
        if (download["state"].string() != "ready" || !requests_.canFetch(download) || local_.find(id) != nullptr) continue;
        if (!settled_.insert(id).second) continue;
        if (const auto started = local_.start(download); !started) problem_ = started.error().message;
    }
}

void DownloadList::adopt(const Json &download)
{
    const auto known = std::ranges::find(downloads_, download["id"], [](const Json &entry) { return entry["id"]; });
    if (known == downloads_.end()) downloads_.insert(downloads_.begin(), download);
    else *known = download;
    // The answer that is on its way may be older.
    if (reading_ != 0) read();
    if (screens_ > 0) fetchFinished();
    sample();
    changed();
}

void DownloadList::change(ApiRequest request, std::function<void(const ApiAnswer &)> answered)
{
    ++changes_;
    if (!loading_) drop();
    updateSchedule();
    api_.send(std::move(request), scope_.callback([this, answered = std::move(answered)](const ApiAnswer &answer) {
        --changes_;
        updateSchedule();
        answered(answer);
    }));
}

std::expected<void, Failure> DownloadList::fetch(const std::string &downloadId)
{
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
    hide(downloadId);
    const Json *download = find(downloadId);
    if (download == nullptr || !isKeptByServer(*download)) return done(Json());
    ApiRequest request;
    request.method = "DELETE";
    request.path = pathOf(downloadId);
    change(std::move(request), [this, downloadId, done = std::move(done)](const ApiAnswer &answer) {
        if (answer.ok()) {
            adopt(answer.json()["data"]);
            return done(Json());
        }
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
