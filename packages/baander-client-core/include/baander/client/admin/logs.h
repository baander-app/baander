#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/reload_schedule.h"

#include <cstddef>
#include <expected>
#include <optional>
#include <set>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/**
 * A filter of the logs as the server takes it. `range` is `5m`, `15m`, `30m`, `1h`, `3h`, `6h`, `12h`,
 * `1w`, `1mo` or `1y` before `now`; with any other, `since` and `until` count, each an ISO time or empty.
 * What does not limit the logs is left out.
 */
std::expected<Json, Failure> resolvedLogFilter(const Json &filter, WallTime now);

/** Whether the filter's time range moves on with the clock. */
bool isMovingLogRange(const Json &filter);

/** Cleans every text of a record from terminal codes, and adds `line`, the beginning of its message in one line. */
void describeLogRecord(Json &record);

/** Turns the cells of a query's answer into text. */
void describeLogTable(Json &answer);

/** Log records that are shown, each once, newest first, and never more than the limit. */
class LogRecords
{
public:
    /** Records that went into the list at this place. */
    struct Insertion
    {
        std::size_t at = 0;
        Json::Array records;
    };
    /** What a copy of the list has to follow: the insertions in this order, then the new length. */
    struct Change
    {
        bool reset = false;
        std::vector<Insertion> inserted;
        std::size_t count = 0;
    };

    static constexpr std::size_t kLimit = 5000;

    explicit LogRecords(std::size_t limit = kLimit) : limit_(limit) {}

    const Json::Array &records() const { return records_; }
    std::size_t size() const { return records_.size(); }
    bool isFull() const { return records_.size() >= limit_; }
    bool holds(std::string_view id) const { return ids_.contains(id); }

    void clear();
    /** Adds the records that are not here yet; they may come in any order. Returns how many were new. */
    std::size_t merge(Json::Array incoming);
    void dropBefore(WallTime time);

    /** The changes since the last call. */
    Change takeChange();

private:
    void keep(std::size_t length);

    std::size_t limit_;
    Json::Array records_;
    std::set<std::string, std::less<>> ids_;
    Change change_;
};

/**
 * The log records of one filter: the history, whose older parts a person asks for, and the newest
 * records, which are read again while the view follows the server. Both go into one list.
 */
class LogView
{
public:
    /** The services have to outlive it. The filter is one that resolvedLogFilter() takes. */
    LogView(Loop &loop, ApiClient &api, LiveUpdates &live, Json filter);
    ~LogView();
    LogView(const LogView &) = delete;
    LogView &operator=(const LogView &) = delete;

    /** Reads the history from its newest record on, in the time range as it is now. */
    void reload();
    /** Reads the newest records now. */
    void refresh();
    /** Reads the next older part of the history. */
    void more();

    void setShown(bool shown) { schedule_.setShown(shown); }
    /** Stops following the server. The release reads the newest records at once. */
    void setPaused(bool paused);

    bool isLoading() const { return reading_ == Reading::History; }
    const std::optional<Failure> &failure() const { return failure_; }
    const LogRecords &records() const { return records_; }
    /**
     * The state with what has happened to the list since the last call in `change`: `reset`,
     * `inserted` with `at` and `records`, and `count`.
     */
    Json takeState();

    /** The state has changed. */
    Signal<> changed;

private:
    enum class Reading { None, History, Older, Newest };

    void read(Reading reading, const Json &filter);
    void answered(Reading reading, const ApiAnswer &answer);
    /** `read` counts the records of the answer; those of them that are shown already are not in `records`. */
    void takeNewest(const Json &page, Json::Array records, std::size_t read);

    Loop &loop_;
    ApiClient &api_;
    Json filter_;
    /** The filter of the history with fixed times, as its cursor needs it. */
    Json historyFilter_;
    LogRecords records_;
    std::string cursor_;
    Json snapshot_;
    Json::Array historyCoverage_;
    Json newestCoverage_;
    /** More records came between two reads than one read holds. */
    bool skipped_ = false;
    std::optional<Failure> failure_;
    std::optional<Failure> olderFailure_;
    std::optional<Failure> newestFailure_;
    Reading reading_ = Reading::None;
    /** The beginning of the moving range of the newest read. */
    std::optional<WallTime> since_;
    ApiClient::RequestId asked_ = 0;
    ReloadSchedule schedule_;
};

} // namespace baander::client
