#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/issue_label.h"
#include "baander/client/library/member_marks.h"
#include "baander/client/library/page_spreads.h"
#include "baander/client/library/page_words.h"

#include <map>
#include <optional>
#include <set>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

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
/** Whether it is a bookmark without a note, which only the picture of its page tells from the others. */
bool saysNothing(const Json &mark);

/** The bookmarks and highlights that the member has made in one issue, which stand on its pages. */
class PageMarks
{
public:
    using Report = MemberMarks::Report;

    /** All of them have to outlive it. */
    PageMarks(Loop &loop, ApiClient &api, LiveUpdates &live, OwnChanges &changes, std::string issueId);

    [[nodiscard]] Connection show() { return marks_.show(); }
    void retry() { marks_.retry(); }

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

    const std::string &issueId() const { return marks_.publicationId(); }
    /** The bookmark of a page, or null. */
    const Json &bookmark(int page) const;
    bool isBookmarked(int page) const { return bookmarked_.contains(page); }
    /** The bookmark of a page as a row, if it has a note, or null. */
    Json noted(int page) const;
    /** Whether the server has yet to answer to a change on this page. */
    bool isPending(int page) const { return marks_.isPending(bookmarkKey(page)); }
    /** The mark with this key or id, or null. */
    const Json &find(std::string_view which) const { return marks_.find(which); }
    /** All of them by page. */
    const Json::Array &all() const { return marks_.all(); }
    /** In the order they were made, so that the last one lies on top. */
    const std::vector<ShownHighlight> &highlights(int page) const;
    const ShownHighlight *highlight(std::string_view which) const;

    /** The marks as a state that is read from the server; the package's README describes the rows. `none` stands in the place of rows. */
    Json state(const Spread &shown, int pageCount, const std::string &none) const;
    /** All of them as one text to copy. */
    std::string asText(const std::string &title) const;
    Signal<> changed;

private:
    static std::string bookmarkKey(int page) { return "bookmark-" + std::to_string(page); }
    void arrange();

    MemberMarks marks_;
    /** The pages of the bookmarks among them. */
    std::set<int> bookmarked_;
    std::map<int, std::vector<ShownHighlight>> highlights_;
    Scope scope_;
};

} // namespace baander::client
