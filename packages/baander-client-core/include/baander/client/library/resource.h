#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/library/reload_schedule.h"

#include <cstdint>
#include <functional>
#include <optional>
#include <string>
#include <vector>

namespace baander::client {

/** How the server takes the place of a part of a list. */
enum class Parts {
    /** The answer is whole. */
    None,
    /** `page` from 1 on; `meta.last_page` ends the list. */
    Page,
    /** `offset` in rows; `meta.total` ends the list, or a `nextOffset` of null beside the rows. */
    Offset,
    /** `cursor` from the part before, in the `meta` of an answer or beside its rows. */
    Cursor,
};

struct ResourceRequest
{
    /** Empty while there is nothing to read. */
    std::string path;
    /** The members are parameters of the address; null is left out. */
    Json parameters{};
    Parts parts = Parts::None;
    /** Rows in one part. */
    int size = 100;
    /** Reads every part before it shows the first, and several pages at a time. */
    bool whole = false;
    /** The member of the answer's data that holds the rows; empty when the data is the list. */
    std::string rowsIn{};
    /** A row leaves the list at its `expiresAt`, and the list is read again then. */
    bool rowsExpire = false;
    /** A change in one of these families of live data reads again. */
    std::vector<std::string> families{};
    /**
     * Adds what the core knows about a row or a value and the server does not say, such as a length as
     * text. A screen gets it as further members.
     */
    std::function<void(Json &row)> describeRow{};
    std::function<void(Json &value)> describeValue{};
    /**
     * Makes the rows to show of the described rows of every part, for a list that leaves some of them out,
     * orders them itself or shows them in groups.
     */
    std::function<Json::Array(const Json::Array &rows)> arrange{};
    /** For data whose changes the server does not announce; 0 for never. */
    seconds sampleEvery{0};
    /** What to say when the server gives no reason. */
    std::string failure = "Could not load this view. Try again.";
    std::string moreFailure = "Could not load more. Try again.";
};

struct ResourceState
{
    /** The answer to the last request has not come yet; what is here belongs to the one before. */
    bool loading = false;
    bool loadingMore = false;
    /** The person has asked for what is shown again. */
    bool refreshing = false;
    /** The data of the answer. For a list it is what the first part says besides its rows. */
    Json value{};
    /** The rows of every part that is shown. */
    Json::Array rows{};
    /** Rows of the whole list on the server. */
    std::int64_t total = 0;
    /** The first part that is shown, and how many there are, from 1 on. */
    int page = 1;
    int pages = 1;
    /** Nothing follows the shown rows. */
    bool complete = true;
    /** There is nothing to show. A status of 403 or 404 means the account may not see it or it is gone. */
    std::optional<Failure> failure{};
    std::optional<Failure> moreFailure{};
    /** The last read again failed, so the shown data may be old. */
    bool outdated = false;
    /** Why it failed. */
    std::optional<Failure> refreshFailure{};
    /** The server has newer data, which only the hold keeps from being read. */
    bool newerHeld = false;
};

Json toJson(const ResourceState &state);

/**
 * One read of the server's data that a screen shows, kept current by the live updates. Reading again
 * keeps what is shown until the whole answer is there, also when it takes several parts or fails. Only
 * the newest read is answered.
 */
class Resource
{
public:
    /** All three have to outlive it. */
    Resource(Loop &loop, ApiClient &api, LiveUpdates &live);
    ~Resource();
    Resource(const Resource &) = delete;
    Resource &operator=(const Resource &) = delete;

    const ResourceState &state() const { return state_; }

    /** Reads this instead, from a part of the list on, which is 1 for the first. */
    void open(ResourceRequest request, int page = 1);
    /** Reads the same again and says so, as after a failure. */
    void retry();
    /** Reads what is shown again, as a person asks for it. */
    void refresh();
    /** What is shown is old. It is read again as soon as it is shown and not held. */
    void expire() { schedule_.expire(); }
    /** Reads the next part too. */
    void more();

    void setShown(bool shown);
    /** Reads again when no live session will tell of what the player has left behind. */
    void playerClosed();
    /** During the screen's own writes and a person's edits. The answer of a read before them is dropped. */
    void setHeld(bool held);

    /**
     * Puts the new values of a saved item where its `publicId` is shown. A read that began before may
     * not know them and starts again.
     */
    void merge(const Json &item);

    /** The state has changed. */
    Signal<> changed;

private:
    /** One read, which may take several parts. */
    struct Run
    {
        int wanted = 1;
        int parts = 0;
        /** The page number, the offset or the cursor of the part that is being read. */
        Json place{};
        Json value{};
        Json::Array rows{};
        /** The pages of a whole list from `place` on that were asked for, and how many of them are there. */
        std::vector<Json::Array> rest{};
        std::size_t restCame = 0;
        /** What the answer to the latest of these requests says of the list, and which one that is. */
        Json restMeta{};
        std::size_t restLatest = 0;
    };

    void readShown();
    void readAgain(int parts);
    void readPart();
    void answered(const ApiAnswer &answer);
    void readRest(const Json &meta);
    void readNextOfRest();
    void restAnswered(std::size_t index, const ApiAnswer &answer);
    void ask(const Json &place, std::function<void(const ApiAnswer &)> done);
    void stopAsking();
    /** Takes the rows out of the data of an answer. */
    Json::Array takeRows(Json &data) const;
    void show(const Json &meta, Json next);
    void fail(const ApiAnswer &answer);
    void drop();
    void clear();
    void awaitExpiry();

    /** The rows of the server that are shown, before arrange(). */
    const Json::Array &serverRows() const { return request_.arrange ? serverRows_ : state_.rows; }
    void showRows(Json::Array rows);

    template<class Value>
    void set(Value &member, Value value)
    {
        if (member == value) return;
        member = std::move(value);
        touched_ = true;
    }
    /** Tells of what set() has changed. */
    void tell();

    Loop &loop_;
    ApiClient &api_;
    ResourceRequest request_;
    ResourceState state_;
    bool touched_ = false;
    /** The page that is shown first. */
    int page_ = 1;
    int shownParts_ = 0;
    /** Empty for a list that shows every row as it comes. */
    Json::Array serverRows_;
    Json nextPlace_;
    std::optional<Run> run_;
    /** The parts that are on their way, and those of the same run that have come. */
    std::vector<ApiClient::RequestId> asked_;
    /** When the first of the shown rows runs out, and whether that is still waited for. */
    std::optional<WallTime> firstExpiry_;
    bool expiryAhead_ = false;
    ReloadSchedule schedule_;
    Timer expiry_;
    Scope scope_;
};

} // namespace baander::client
