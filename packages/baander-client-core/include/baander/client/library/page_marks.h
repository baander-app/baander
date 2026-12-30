#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/issue_label.h"
#include "baander/client/library/own_changes.h"
#include "baander/client/library/page_spreads.h"
#include "baander/client/library/reload_schedule.h"

#include <cstddef>
#include <expected>
#include <functional>
#include <map>
#include <optional>
#include <set>
#include <string>
#include <string_view>

namespace baander::client {

/** The characters that a note may have. */
inline constexpr std::size_t kLongestNote = 2000;

/** Adds what a list of all marks says about one, whose `issue` it describes too; the package's README lists it. */
void describeListedMark(Json &mark, const DateWords &words);
/** What to say in the place of the marks of all issues when there are none, for the words of the filter. */
std::string noMarksText(std::string_view words);

/**
 * The bookmarks that the member has set in one issue. A change shows at once, and goes back when the server refuses it.
 * Those of the member's other devices come through the live updates while somebody looks.
 *
 * An answer that the server may have given before a change of this device is not believed, so a read never takes back
 * what was pressed.
 */
class PageMarks
{
public:
    /** The page that was changed and a sentence for the notice, and for a removal what brings the mark back. */
    using Report = std::function<void(std::expected<Json, Failure>)>;

    /** All of them have to outlive it. `changes` sends, so that a change arrives also when this has gone by then. */
    PageMarks(Loop &loop, ApiClient &api, LiveUpdates &live, OwnChanges &changes, std::string issueId);
    PageMarks(const PageMarks &) = delete;
    PageMarks &operator=(const PageMarks &) = delete;

    /** Somebody looks at the marks until the connection ends. The first one reads them. */
    [[nodiscard]] Connection show();
    /** Reads them again, as after a failure. */
    void retry();

    /** Without a `note` the one that is there stays, and an empty one goes. `restores` brings back what remove() took. */
    void set(int page, std::optional<std::string> note, bool restores, Report report);
    /** `note` is the one to bring back while the marks are not loaded here. */
    void remove(int page, const std::string &note, Report report);

    const std::string &issueId() const { return issueId_; }
    /** The bookmark of a page, or null. */
    const Json &bookmark(int page) const;
    bool isBookmarked(int page) const { return bookmarked_.contains(page); }
    /** Whether the server has yet to answer to a change on this page. */
    bool isPending(int page) const { return pending_.contains(page); }
    /** The page of a mark that the server has, 0 for one that is not there. */
    int pageOf(std::string_view markId) const;

    /** The marks as a state that is read from the server; the package's README describes the rows. */
    Json state(const Spread &shown, int pageCount) const;
    Signal<> changed;

private:
    /** What a page has while the server has yet to say so. */
    struct Pending
    {
        int change = 0;
        /** Null for a bookmark that was removed. */
        Json mark{};
    };

    void read();
    void answered(const ApiAnswer &answer);
    /** Shows `mark` on the page and sends the request. `result` is what the report says when the server has accepted it. */
    void change(int page, Json mark, ApiRequest request, std::string sentence, Json result, Report report);
    void settled(int page, int change, const std::expected<Json, Failure> &outcome);
    /** Makes the shown marks of the known and the pending ones, and tells of them. */
    void arrange();

    Loop &loop_;
    ApiClient &api_;
    OwnChanges &changes_;
    std::string issueId_;
    /** By page, as the server has them. */
    Json::Array known_;
    std::map<int, Pending> pending_;
    /** The known ones with the pending changes. */
    Json::Array marks_;
    /** The pages of the bookmarks among them. */
    std::set<int> bookmarked_;
    bool loaded_ = false;
    std::optional<Failure> failure_;
    int viewers_ = 0;
    int changing_ = 0;
    int lastChange_ = 0;
    /** A read was given up for a change and has to be made after it. */
    bool readAfter_ = false;
    bool reading_ = false;
    Connection request_;
    ReloadSchedule schedule_;
    Scope scope_;
};

} // namespace baander::client
