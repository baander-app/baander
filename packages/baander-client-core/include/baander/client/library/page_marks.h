#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/issue_label.h"
#include "baander/client/library/own_changes.h"
#include "baander/client/library/page_words.h"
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
#include <vector>

namespace baander::client {

/** The characters that a note may have. */
inline constexpr std::size_t kLongestNote = 2000;

/** The colours of a highlight in the order of the bar, each with `value` and `label`. */
const Json &highlightColors();
bool isHighlightColor(std::string_view name);

/** What a member marks on a page. */
struct Passage
{
    int page = 0;
    std::string text;
    /** One box for each line of it. */
    std::vector<PageBox> lines;
};

/** A highlight as a page shows it. */
struct ShownHighlight
{
    std::string key;
    /** Empty until the server has answered. */
    std::string markId;
    std::string color;
    std::string text;
    std::string note;
    std::vector<PageBox> boxes;
    /** `Yellow highlight, page 40, the passage` */
    std::string label;
};

/** Adds what a list of all marks says about one, whose `issue` it describes too; the package's README lists it. */
void describeListedMark(Json &mark, const DateWords &words);
/** What to say in the place of the marks of all issues when there are none, for the words of the filter. */
std::string noMarksText(std::string_view words);
/** The same for an issue of this kind. A comic has no words to highlight. */
std::string noMarksText(IssueKind kind);

/**
 * The bookmarks and highlights that the member has made in one issue. A change shows at once, and goes back when the
 * server refuses it. Those of the member's other devices come through the live updates while somebody looks.
 *
 * An answer that the server may have given before a change of this device is not believed, so a read never takes back
 * what was pressed.
 *
 * Each request for a highlight makes one more. When it is unclear whether one arrived, the marks are read before
 * anything else is sent: a highlight that is there was made by it.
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

    /** The report has the `markId`. `restores` brings back what removeHighlight() took. */
    void addHighlight(const Passage &passage, const std::string &color, const std::string &note, bool restores, Report report);
    /** Changes the highlight with this key or id. What is not given stays. */
    void changeHighlight(const std::string &which, std::optional<std::string> color, std::optional<std::string> note, Report report);
    /** `listed` is what the app knows of the highlight while the marks are not loaded here. */
    void removeHighlight(const std::string &which, const Json &listed, Report report);

    const std::string &issueId() const { return issueId_; }
    /** The bookmark of a page, or null. */
    const Json &bookmark(int page) const;
    bool isBookmarked(int page) const { return bookmarked_.contains(page); }
    /** Whether the server has yet to answer to a change on this page. */
    bool isPending(int page) const { return pending_.contains(bookmarkKey(page)); }
    /** The mark with this key or id, or null. */
    const Json &find(std::string_view which) const;
    /** In the order they were made, so that the last one lies on top. */
    const std::vector<ShownHighlight> &highlights(int page) const;
    const ShownHighlight *highlight(std::string_view which) const;

    /** The marks as a state that is read from the server; the package's README describes the rows. `none` stands in the place of rows. */
    Json state(const Spread &shown, int pageCount, const std::string &none) const;
    Signal<> changed;

private:
    /** What stands under a key while the server has yet to say so. */
    struct Pending
    {
        int change = 0;
        /** Null for a mark that was removed. */
        Json mark{};
    };
    /** A highlight on its way to the server. */
    struct Attempt
    {
        std::string key;
        int change = 0;
        Json mark;
        Json result;
        Report report;
        /** Of the request whose answer was lost, nothing for one that waits to be sent. */
        std::optional<Failure> failure{};
    };

    static std::string bookmarkKey(int page) { return "bookmark-" + std::to_string(page); }
    /** The key of a row without the issue before it. */
    std::string_view keyIn(std::string_view which) const;
    /** The mark with its key, which stays the one that it had before the server gave it an id. */
    Json keyed(Json mark) const;

    void read();
    void answered(const ApiAnswer &answer);
    /** Shows the mark under the key until the change with the returned number has its answer. */
    int setPending(const std::string &key, Json mark);
    void endPending(const std::string &key, int change);
    void beginChange();
    void endChange();
    /** Shows `mark` under the key and sends the request. `result` is what the report says when the server has accepted it. */
    void change(const std::string &key, Json mark, ApiRequest request, std::string sentence, Json result, Report report);
    void send(const std::string &key, int change, ApiRequest request, std::string sentence, Json result, Report report);
    /** The same for a highlight. Without an `id` it was made just now, and the request waits for the one that the server gives it. */
    void sendStored(const std::string &key, const std::string &id, int change, std::function<ApiRequest(const std::string &path)> request,
                    std::string sentence, Json result, Report report);

    void sendHighlight(Attempt attempt);
    void highlightAnswered(Attempt attempt, std::expected<Json, Failure> outcome);
    void finish(Attempt attempt, std::expected<Json, Failure> outcome);
    /** Looks for the attempts among the marks that were read. `before` has the ids that were known earlier. */
    void settleAttempts(std::set<std::string> before);

    /** Makes the shown marks of the known and the pending ones, and tells of them. */
    void arrange();

    Loop &loop_;
    ApiClient &api_;
    OwnChanges &changes_;
    std::string issueId_;
    /** By page, as the server has them. */
    Json::Array known_;
    std::map<std::string, Pending, std::less<>> pending_;
    /** The keys of the highlights that were made here, by their ids. */
    std::map<std::string, std::string, std::less<>> keys_;
    /** Those that the marks have to be read for, before they are sent or given up. */
    std::vector<Attempt> attempts_;
    /** What waits for the id of a highlight, by its key. Without an id it is given up. */
    std::map<std::string, std::vector<std::function<void(const std::string &markId)>>, std::less<>> waiting_;
    /** The known ones with the pending changes. */
    Json::Array marks_;
    /** The pages of the bookmarks among them. */
    std::set<int> bookmarked_;
    std::map<int, std::vector<ShownHighlight>> highlights_;
    int made_ = 0;
    /** It is unclear which highlights the server has, so no other one is sent before the marks were read. */
    bool isUnclear_ = false;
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
