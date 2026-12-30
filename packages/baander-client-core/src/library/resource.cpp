#include "baander/client/library/resource.h"

#include "baander/client/api/fetch.h"
#include "baander/client/api/query.h"

#include <algorithm>
#include <iterator>
#include <limits>
#include <utility>

namespace baander::client {

namespace {

/** For one part. A screen that waits for an answer reads nothing else. */
constexpr seconds kPatience{30};

/** The pages of a whole list that are read at the same time. A browser allows itself six requests to one server. */
constexpr std::size_t kPagesAtOnce = 4;

/** The cursor of the next part. The server names it in `meta`, in the data or beside it, in one of two spellings. */
Json cursorAfter(const Json &body)
{
    for (const Json *holder : {&body["meta"], &body["data"], &body}) {
        for (const auto &[cursor, follows] : {std::pair("next_cursor", "has_next_page"), std::pair("nextCursor", "hasNextPage")}) {
            if (holder->contains(cursor)) return (*holder)[follows].boolean(true) ? Json((*holder)[cursor].maybeString()) : Json();
        }
    }
    return {};
}

/** Null after the last part, which began at `place` and has `count` rows. */
Json placeAfter(Parts parts, const Json &place, std::size_t count, const Json &body)
{
    const Json &meta = body["meta"];
    Json next;
    switch (parts) {
    case Parts::None: break;
    case Parts::Page:
        if (place.integer() < meta["last_page"].integer()) next = place.integer() + 1;
        break;
    case Parts::Offset:
        if (body["data"].contains("nextOffset")) {
            next = Json(body["data"]["nextOffset"].maybeInteger());
            break;
        }
        next = place.integer() + static_cast<std::int64_t>(count);
        if (next.integer() >= meta["total"].integer()) next = {};
        break;
    case Parts::Cursor: next = cursorAfter(body); break;
    }
    // A server that stands still would be asked for ever.
    return next == place ? Json() : next;
}

/** Sets the item's members in each object that has its `publicId`. False when there is none. */
bool mergeInto(Json &value, const Json &item)
{
    bool found = false;
    if (value.isArray()) {
        for (Json &entry : value.mutableItems()) found |= mergeInto(entry, item);
        return found;
    }
    std::vector<std::string> nested;
    for (const auto &[name, member] : value.members()) {
        if (member.isArray() || member.isObject()) nested.push_back(name);
    }
    for (const std::string &name : nested) found |= mergeInto(value.member(name), item);
    if (value["publicId"] != item["publicId"]) return found;
    for (const auto &[name, member] : item.members()) value.set(name, member);
    return true;
}

} // namespace

Json toJson(const ResourceState &state)
{
    const auto failure = [](const std::optional<Failure> &of) { return of ? toJson(*of) : Json(); };
    return Json::object({
        {"loading", state.loading},
        {"loadingMore", state.loadingMore},
        {"refreshing", state.refreshing},
        {"value", state.value},
        {"rows", state.rows},
        {"total", state.total},
        {"page", state.page},
        {"pages", state.pages},
        {"complete", state.complete},
        {"failure", failure(state.failure)},
        {"moreFailure", failure(state.moreFailure)},
        {"outdated", state.outdated},
        {"refreshFailure", failure(state.refreshFailure)},
        {"newerHeld", state.newerHeld},
    });
}

Resource::Resource(Loop &loop, ApiClient &api, LiveUpdates &live)
    : loop_(loop)
    , api_(api)
    , schedule_(loop, live, [this] { readShown(); })
    , expiry_(loop, [this] {
        expiryAhead_ = false;
        // The schedule reads what has expired only with a live session.
        if (schedule_.isHeld()) schedule_.expire();
        else readShown();
    })
{
    scope_.connect(schedule_.newerHeldChanged, [this] {
        set(state_.newerHeld, schedule_.isNewerHeld());
        tell();
    });
}

Resource::~Resource()
{
    stopAsking();
}

void Resource::open(ResourceRequest request, int page)
{
    request_ = std::move(request);
    page_ = page;
    schedule_.follow(request_.families);
    schedule_.sampleEvery(request_.sampleEvery);
    retry();
}

void Resource::retry()
{
    set(state_.loading, true);
    set(state_.loadingMore, false);
    set(state_.refreshing, false);
    set(state_.failure, std::optional<Failure>());
    set(state_.moreFailure, std::optional<Failure>());
    if (request_.path.empty()) {
        drop();
        clear();
    } else {
        readAgain(1);
    }
    tell();
}

void Resource::refresh()
{
    if (request_.path.empty()) return;
    set(state_.refreshing, !state_.loading);
    readShown();
    tell();
}

void Resource::readShown()
{
    if (request_.path.empty()) return;
    readAgain(state_.loading ? 1 : std::max(1, shownParts_ + (state_.loadingMore ? 1 : 0)));
}

void Resource::more()
{
    if (state_.complete || state_.loading || state_.loadingMore) return;
    set(state_.loadingMore, true);
    set(state_.moreFailure, std::optional<Failure>());
    if (run_) {
        ++run_->wanted;
    } else if (schedule_.isExpired() && !schedule_.isHeld()) {
        readShown();
    } else {
        run_ = {.wanted = shownParts_ + 1, .parts = shownParts_, .place = nextPlace_, .value = state_.value, .rows = serverRows()};
        readPart();
        schedule_.started(false);
    }
    tell();
}

void Resource::setShown(bool shown)
{
    schedule_.setShown(shown);
    awaitExpiry();
}

void Resource::setHeld(bool held)
{
    if (held && run_ && !state_.loading) drop();
    schedule_.setHeld(held);
    tell();
}

void Resource::playerClosed()
{
    if (!schedule_.isLive()) readShown();
}

void Resource::merge(const Json &item)
{
    const Json &id = item["publicId"];
    if (id.isNull()) return;
    const auto merged = [&](Json &into, const std::function<void(Json &)> &describe) {
        if (mergeInto(into, item) && describe) describe(into);
    };
    Json value = state_.value;
    Json::Array rows = serverRows();
    if (const std::string &list = request_.rowsIn; !list.empty() && value["publicId"] == id && item[list].isArray()) {
        rows = item[list].items();
        if (request_.describeRow) std::ranges::for_each(rows, request_.describeRow);
    }
    merged(value, request_.describeValue);
    if (!request_.rowsIn.empty()) value.remove(request_.rowsIn);
    set(state_.value, std::move(value));
    for (Json &row : rows) merged(row, request_.describeRow);
    showRows(std::move(rows));
    if (run_) readShown();
    tell();
}

void Resource::readAgain(int parts)
{
    Json place;
    if (request_.parts == Parts::Page) place = page_;
    if (request_.parts == Parts::Offset) place = (page_ - 1) * request_.size;
    run_ = {.wanted = request_.whole ? std::numeric_limits<int>::max() : parts, .place = std::move(place)};
    readPart();
    schedule_.started();
}

void Resource::readPart()
{
    stopAsking();
    ask(run_->place, [this](const ApiAnswer &answer) { answered(answer); });
}

void Resource::ask(const Json &place, std::function<void(const ApiAnswer &)> done)
{
    Json parameters = request_.parameters;
    if (request_.parts != Parts::None) parameters.set("limit", request_.size);
    switch (request_.parts) {
    case Parts::None: break;
    case Parts::Page: parameters.set("page", place); break;
    case Parts::Offset: parameters.set("offset", place); break;
    case Parts::Cursor: parameters.setPresent("cursor", place); break;
    }
    ApiRequest request = getRequest(withQuery(request_.path, parameters));
    request.inactivityTimeout = kPatience;
    asked_.push_back(api_.send(std::move(request), std::move(done)));
}

void Resource::stopAsking()
{
    for (const ApiClient::RequestId id : std::exchange(asked_, {})) api_.cancel(id);
}

Json::Array Resource::takeRows(Json &data) const
{
    Json &list = request_.rowsIn.empty() ? data : data.member(request_.rowsIn);
    Json::Array rows;
    if (list.isArray()) rows.swap(list.mutableItems());
    if (request_.describeRow) std::ranges::for_each(rows, request_.describeRow);
    return rows;
}

void Resource::readRest(const Json &meta)
{
    run_->restMeta = meta;
    for (std::size_t i = 0; i < kPagesAtOnce; ++i) readNextOfRest();
}

void Resource::readNextOfRest()
{
    const std::size_t index = run_->rest.size();
    const std::int64_t page = run_->place.integer() + static_cast<std::int64_t>(index);
    if (page > run_->restMeta["last_page"].integer()) return;
    run_->rest.emplace_back();
    ask(page, [this, index](const ApiAnswer &answer) { restAnswered(index, answer); });
}

void Resource::restAnswered(std::size_t index, const ApiAnswer &answer)
{
    if (!answer.ok()) return fail(answer);
    const Json &body = answer.json();
    Json data = body.contains("data") ? body["data"] : body;
    run_->rest[index] = takeRows(data);
    // The list can grow or shrink meanwhile, and the answers come in any order.
    if (index >= run_->restLatest) {
        run_->restLatest = index;
        run_->restMeta = body["meta"];
    }
    readNextOfRest();
    if (++run_->restCame < run_->rest.size()) return;
    for (Json::Array &rows : run_->rest) {
        run_->rows.insert(run_->rows.end(), std::make_move_iterator(rows.begin()), std::make_move_iterator(rows.end()));
    }
    run_->parts += static_cast<int>(run_->rest.size());
    const Json meta = std::move(run_->restMeta);
    show(meta, {});
}

void Resource::answered(const ApiAnswer &answer)
{
    asked_.clear();
    if (!answer.ok()) return fail(answer);
    const Json &body = answer.json();
    Json data = body.contains("data") ? body["data"] : body;
    const Json &meta = body["meta"];
    Json::Array rows = takeRows(data);
    Json next = placeAfter(request_.parts, run_->place, rows.size(), body);
    if (run_->parts++ == 0) {
        if (data.isArray()) data = meta;
        else data.remove(request_.rowsIn);
        if (request_.describeValue) request_.describeValue(data);
        run_->value = std::move(data);
    }
    run_->rows.insert(run_->rows.end(), std::make_move_iterator(rows.begin()), std::make_move_iterator(rows.end()));
    if (!next.isNull() && run_->parts < run_->wanted) {
        run_->place = std::move(next);
        if (request_.whole && request_.parts == Parts::Page) return readRest(meta);
        return readPart();
    }
    show(meta, std::move(next));
}

void Resource::showRows(Json::Array rows)
{
    if (!request_.arrange) return set(state_.rows, std::move(rows));
    serverRows_ = std::move(rows);
    set(state_.rows, request_.arrange(serverRows_));
}

void Resource::show(const Json &meta, Json next)
{
    const std::int64_t serverTotal = meta["total"].integer(static_cast<std::int64_t>(run_->rows.size()));
    std::int64_t pages = 1;
    if (request_.parts == Parts::Page) pages = std::max<std::int64_t>(1, meta["last_page"].integer(1));
    if (request_.parts == Parts::Offset) pages = std::max<std::int64_t>(1, (serverTotal + request_.size - 1) / request_.size);
    if (run_->rows.empty() && page_ > pages) {
        // The last row of the shown page is gone, and with it the page.
        page_ = static_cast<int>(pages);
        return readAgain(1);
    }
    std::optional<Json::Array> arranged;
    if (request_.arrange) arranged = request_.arrange(run_->rows);
    if (arranged && arranged->empty() && !next.isNull()) {
        // Nothing of these parts is shown, but something of the next one may be.
        run_->place = std::move(next);
        return readPart();
    }
    const bool lacksPart = state_.moreFailure && run_->parts <= shownParts_;
    shownParts_ = run_->parts;
    nextPlace_ = std::move(next);
    set(state_.value, std::move(run_->value));
    if (arranged) serverRows_ = std::move(run_->rows);
    set(state_.rows, arranged ? std::move(*arranged) : std::move(run_->rows));
    set(state_.total, meta["total"].integer(static_cast<std::int64_t>(state_.rows.size())));
    set(state_.page, page_);
    set(state_.pages, static_cast<int>(pages));
    set(state_.complete, nextPlace_.isNull());
    set(state_.failure, std::optional<Failure>());
    set(state_.moreFailure, std::optional<Failure>());
    set(state_.outdated, false);
    set(state_.refreshFailure, std::optional<Failure>());
    set(state_.loading, false);
    set(state_.loadingMore, false);
    set(state_.refreshing, false);
    run_.reset();
    awaitExpiry();
    if (lacksPart) schedule_.endedWithoutPart();
    else schedule_.ended(true);
    tell();
}

void Resource::fail(const ApiAnswer &answer)
{
    Failure failure = withFallback(failureOf(answer, loop_.wallNow()), state_.loadingMore ? request_.moreFailure : request_.failure);
    const bool refused = failure.status == 403 || failure.status == 404;
    const bool settled = !mayPass(failure);
    const seconds wait = failure.retryAfter;
    if (state_.loading || refused) {
        clear();
        set(state_.failure, std::optional(std::move(failure)));
    } else {
        set(state_.loadingMore ? state_.moreFailure : state_.refreshFailure, std::optional(std::move(failure)));
        set(state_.outdated, true);
        set(state_.loadingMore, false);
        set(state_.refreshing, false);
    }
    stopAsking();
    run_.reset();
    schedule_.ended(settled, wait);
    tell();
}

void Resource::clear()
{
    shownParts_ = 0;
    nextPlace_ = {};
    set(state_.value, Json());
    set(state_.rows, Json::Array());
    serverRows_.clear();
    set<std::int64_t>(state_.total, 0);
    set(state_.complete, true);
    set(state_.outdated, false);
    set(state_.refreshFailure, std::optional<Failure>());
    set(state_.loading, false);
    set(state_.loadingMore, false);
    set(state_.refreshing, false);
    awaitExpiry();
}

void Resource::awaitExpiry()
{
    if (!request_.rowsExpire) return;
    std::optional<WallTime> first;
    for (const Json &row : state_.rows) {
        const auto expiry = parseIsoTime(row["expiresAt"].string());
        if (expiry && (!first || *expiry < *first)) first = expiry;
    }
    // Waited for once: a clock ahead of the server's would otherwise read without a pause.
    if (std::exchange(firstExpiry_, first) != first) expiryAhead_ = first.has_value();
    if (expiryAhead_ && schedule_.isShown()) expiry_.start(std::max(milliseconds(0), *first - loop_.wallNow()));
    else expiry_.stop();
}

void Resource::drop()
{
    stopAsking();
    run_.reset();
    set(state_.loadingMore, false);
    set(state_.refreshing, false);
    schedule_.dropped();
}

void Resource::tell()
{
    if (std::exchange(touched_, false)) changed();
}

} // namespace baander::client
