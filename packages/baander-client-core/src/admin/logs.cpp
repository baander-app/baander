#include "baander/client/admin/logs.h"

#include "baander/client/admin/figures.h"
#include "baander/client/api/query.h"
#include "baander/client/base/text.h"

#include <algorithm>
#include <array>
#include <iterator>
#include <string_view>
#include <utility>

namespace baander::client {

namespace {

using namespace std::chrono_literals;

/** Records in one read. */
constexpr int kPart = 200;
constexpr seconds kSample{5};
/** A line of the list shows no more of a message, which can hold a whole stack trace. */
constexpr std::size_t kLineBytes = 2000;

struct Range
{
    std::string_view name;
    std::chrono::minutes length{0};
    /** For a range that is as long as the calendar has it. */
    int months = 0;
};

constexpr std::array kRanges{
    Range{"5m", 5min}, Range{"15m", 15min}, Range{"30m", 30min}, Range{"1h", 1h}, Range{"3h", 3h},
    Range{"6h", 6h}, Range{"12h", 12h}, Range{"1w", 24h * 7}, Range{"1mo", 0min, 1}, Range{"1y", 0min, 12},
};

const Range *rangeOf(const Json &filter)
{
    const auto found = std::ranges::find(kRanges, filter["range"].string(), &Range::name);
    return found == kRanges.end() ? nullptr : &*found;
}

/** The same day in an earlier month, or its last day where that month is shorter. */
WallTime monthsBefore(WallTime time, int months)
{
    using namespace std::chrono;
    const auto day = floor<days>(time);
    year_month_day date = year_month_day(day) - std::chrono::months(months);
    if (!date.ok()) date = date.year() / date.month() / last;
    return sys_days(date) + (time - day);
}

std::expected<Json, Failure> timeOf(const Json &filter, const char *name, const char *label)
{
    const std::string text = filter[name].string();
    if (text.empty()) return Json();
    const auto time = parseIsoTime(text);
    if (!time) return std::unexpected(failure("invalid_filter", std::string(label) + " must be a valid ISO date/time."));
    return Json(isoTime(*time));
}

std::string commaJoined(const Json &list)
{
    std::vector<std::string> parts;
    for (const Json &item : list.items()) parts.push_back(item.string());
    return join(parts, ",");
}

/** What the address of the records takes for a resolved filter. */
Json parametersOf(const Json &filter)
{
    Json parameters = filter;
    parameters.remove("channels");
    for (const char *name : {"sources", "levels"}) {
        if (filter.contains(name)) parameters.set(name, commaJoined(filter[name]));
    }
    parameters.setPresent("channels[]", filter["channels"]);
    parameters.set("limit", kPart);
    parameters.set("order", "desc");
    return parameters;
}

Json cleaned(const Json &value)
{
    if (value.isString()) return withoutTerminalCodes(value.string());
    if (value.isArray()) {
        Json list = Json::array();
        for (const Json &item : value.items()) list.append(cleaned(item));
        return list;
    }
    if (!value.isObject()) return value;
    Json object = Json::object();
    for (const auto &[name, member] : value.members()) object.set(name, cleaned(member));
    return object;
}

/** The first bytes of a text in one line, without half a character at the end. */
std::string lineOf(std::string_view text)
{
    std::size_t length = std::min(text.size(), kLineBytes);
    while (length < text.size() && length > 0 && (static_cast<unsigned char>(text[length]) & 0xC0) == 0x80) --length;
    std::string line;
    for (const char c : text.substr(0, length)) {
        const bool space = c == ' ' || c == '\t' || c == '\n' || c == '\r';
        if (!space) line += c;
        else if (!line.ends_with(' ')) line += ' ';
    }
    return line;
}

/** Newest first; records of one moment are in the order of their ids. */
bool isNewer(const Json &left, const Json &right)
{
    const std::string leftTime = left["timestamp"].string();
    const std::string rightTime = right["timestamp"].string();
    return leftTime != rightTime ? leftTime > rightTime : left["id"].string() > right["id"].string();
}

} // namespace

std::expected<Json, Failure> resolvedLogFilter(const Json &filter, WallTime now)
{
    Json resolved = Json::object();
    for (const char *name : {"sources", "levels", "channels"}) {
        if (!filter[name].empty()) resolved.set(name, filter[name]);
    }
    for (const char *name : {"search", "correlationId"}) resolved.setPresent(name, filter[name].maybeString());
    if (const Range *range = rangeOf(filter)) {
        resolved.set("since", isoTime(range->months > 0 ? monthsBefore(now, range->months) : now - range->length));
        resolved.set("until", isoTime(now));
        return resolved;
    }
    auto since = timeOf(filter, "since", "Since");
    if (!since) return since;
    auto until = timeOf(filter, "until", "Until");
    if (!until) return until;
    if (!since->isNull() && !until->isNull() && since->string() > until->string()) {
        return std::unexpected(failure("invalid_filter", "Since must be before or equal to Until."));
    }
    resolved.setPresent("since", std::move(*since));
    resolved.setPresent("until", std::move(*until));
    return resolved;
}

bool isMovingLogRange(const Json &filter)
{
    return rangeOf(filter) != nullptr;
}

void describeLogRecord(Json &record)
{
    record = cleaned(record);
    record.set("line", lineOf(record["message"].string()));
}

void describeLogTable(Json &answer)
{
    for (Json &row : answer.member("rows").mutableItems()) {
        for (Json &cell : row.mutableItems()) {
            cell = cell.isNull() ? "NULL" : withoutTerminalCodes(cell.isString() ? cell.string() : cell.dump());
        }
    }
}

void LogRecords::clear()
{
    records_.clear();
    ids_.clear();
    change_ = {.reset = true, .inserted = {}, .count = 0};
}

std::size_t LogRecords::merge(Json::Array incoming)
{
    std::erase_if(incoming, [this](const Json &record) { return !ids_.insert(record["id"].string()).second; });
    if (incoming.empty()) return 0;
    std::ranges::sort(incoming, isNewer);

    Json::Array merged;
    merged.reserve(records_.size() + incoming.size());
    auto shown = records_.begin();
    for (auto fresh = incoming.begin(); fresh != incoming.end();) {
        while (shown != records_.end() && isNewer(*shown, *fresh)) merged.push_back(std::move(*shown++));
        const auto end = shown == records_.end() ? incoming.end()
            : std::find_if(fresh, incoming.end(), [&](const Json &record) { return !isNewer(record, *shown); });
        change_.inserted.push_back({.at = merged.size(), .records = Json::Array(fresh, end)});
        merged.insert(merged.end(), std::make_move_iterator(fresh), std::make_move_iterator(end));
        fresh = end;
    }
    merged.insert(merged.end(), std::make_move_iterator(shown), std::make_move_iterator(records_.end()));
    records_ = std::move(merged);
    keep(std::min(limit_, records_.size()));
    return incoming.size();
}

void LogRecords::dropBefore(WallTime time)
{
    const auto isOlder = [time](const Json &record) {
        const auto at = parseIsoTime(record["timestamp"].string());
        return at && *at < time;
    };
    std::size_t length = records_.size();
    while (length > 0 && isOlder(records_[length - 1])) --length;
    keep(length);
}

void LogRecords::keep(std::size_t length)
{
    for (std::size_t at = length; at < records_.size(); ++at) ids_.erase(records_[at]["id"].string());
    records_.resize(length);
    change_.count = length;
}

LogRecords::Change LogRecords::takeChange()
{
    return std::exchange(change_, {.reset = false, .inserted = {}, .count = records_.size()});
}

LogView::LogView(Loop &loop, ApiClient &api, LiveUpdates &live, Json filter)
    : loop_(loop)
    , api_(api)
    , filter_(std::move(filter))
    , schedule_(loop, live, [this] { refresh(); })
{
    schedule_.follow({"admin-runtime"});
    schedule_.sampleEvery(kSample);
}

LogView::~LogView()
{
    api_.cancel(asked_);
}

void LogView::reload()
{
    const auto resolved = resolvedLogFilter(filter_, loop_.wallNow());
    records_.clear();
    historyFilter_ = resolved ? *resolved : Json();
    historyCoverage_.clear();
    newestCoverage_ = {};
    skipped_ = false;
    cursor_.clear();
    failure_ = resolved ? std::nullopt : std::optional(resolved.error());
    olderFailure_.reset();
    newestFailure_.reset();
    if (resolved) read(Reading::History, historyFilter_);
    changed();
}

void LogView::refresh()
{
    if (reading_ == Reading::History || reading_ == Reading::Older) return schedule_.expire();
    const auto resolved = resolvedLogFilter(filter_, loop_.wallNow());
    if (!resolved) return;
    since_ = isMovingLogRange(filter_) ? parseIsoTime((*resolved)["since"].string()) : std::nullopt;
    read(Reading::Newest, *resolved);
}

void LogView::more()
{
    if (cursor_.empty() || records_.isFull() || reading_ == Reading::History || reading_ == Reading::Older) return;
    olderFailure_.reset();
    Json filter = historyFilter_;
    filter.set("cursor", cursor_);
    read(Reading::Older, filter);
    changed();
}

void LogView::setPaused(bool paused)
{
    if (schedule_.isHeld() == paused) return;
    if (paused && reading_ == Reading::Newest) {
        api_.cancel(std::exchange(asked_, 0));
        reading_ = Reading::None;
        schedule_.dropped();
    }
    schedule_.setHeld(paused);
    if (!paused) refresh();
}

void LogView::read(Reading reading, const Json &filter)
{
    api_.cancel(asked_);
    reading_ = reading;
    ApiRequest request;
    request.path = withQuery("/api/admin/logs/entries", parametersOf(filter));
    asked_ = api_.send(std::move(request), [this, reading](const ApiAnswer &answer) { answered(reading, answer); });
    schedule_.started(reading != Reading::Older);
}

void LogView::answered(Reading reading, const ApiAnswer &answer)
{
    asked_ = 0;
    reading_ = Reading::None;
    std::optional<Failure> &failure = reading == Reading::History ? failure_ : reading == Reading::Older ? olderFailure_ : newestFailure_;
    failure.reset();
    if (!answer.ok()) {
        failure = failureOf(answer, loop_.wallNow());
        // Only the person asks for the history again.
        schedule_.ended(reading != Reading::Newest, failure->retryAfter);
        return changed();
    }
    Json page = answer.json()["data"];
    Json::Array records;
    records.swap(page.member("items").mutableItems());
    std::ranges::for_each(records, describeLogRecord);
    snapshot_ = page["snapshot"];
    if (reading == Reading::Newest) {
        takeNewest(page, std::move(records));
    } else {
        records_.merge(std::move(records));
        historyCoverage_.push_back(page["coverage"]);
        cursor_ = page["nextCursor"].string();
    }
    schedule_.ended(true);
    changed();
}

void LogView::takeNewest(const Json &page, Json::Array records)
{
    const bool hadRecords = records_.size() > 0;
    const std::size_t read = records.size();
    const std::size_t added = records_.merge(std::move(records));
    if (hadRecords && read == kPart && added == read) skipped_ = true;
    if (since_) records_.dropBefore(*since_);
    newestCoverage_ = page["coverage"];
}

Json LogView::takeState()
{
    bool complete = !skipped_;
    std::vector<std::string> reasons;
    const auto add = [&](const Json &coverage) {
        complete = complete && coverage["complete"].boolean(true);
        for (const Json &reason : coverage["reasons"].items()) {
            const std::string text = withoutTerminalCodes(reason.string());
            if (std::ranges::find(reasons, text) == reasons.end()) reasons.push_back(text);
        }
    };
    std::ranges::for_each(historyCoverage_, add);
    add(newestCoverage_);
    if (skipped_) {
        reasons.push_back("Live sampling exceeded " + std::to_string(kPart) + " records; reload history to inspect the skipped interval.");
    }
    LogRecords::Change change = records_.takeChange();
    Json inserted = Json::array();
    for (LogRecords::Insertion &insertion : change.inserted) {
        inserted.append(Json::object({{"at", insertion.at}, {"records", std::move(insertion.records)}}));
    }
    const auto json = [](const std::optional<Failure> &failure) { return failure ? toJson(*failure) : Json(); };
    return Json::object({
        {"loading", reading_ == Reading::History},
        {"loadingMore", reading_ == Reading::Older},
        {"complete", cursor_.empty()},
        {"failure", json(failure_)},
        {"moreFailure", json(olderFailure_)},
        {"refreshFailure", json(newestFailure_)},
        {"outdated", newestFailure_.has_value()},
        {"value", Json::object({
            {"snapshot", snapshot_},
            {"complete", complete},
            {"reasons", Json::Array(reasons.begin(), reasons.end())},
            {"count", records_.size()},
            {"limited", records_.isFull()},
        })},
        {"change", Json::object({{"reset", change.reset}, {"inserted", std::move(inserted)}, {"count", change.count}})},
    });
}

} // namespace baander::client
