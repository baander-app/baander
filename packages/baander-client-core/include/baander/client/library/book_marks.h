#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/book_outline.h"
#include "baander/client/library/member_marks.h"

#include <functional>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** What a member marks in a book: the characters from `start` up to, but not including, `end`. */
struct BookPassage
{
    int section = 1;
    int start = 0;
    int end = 0;
    std::string text;

    BookPlace place() const { return {.section = section, .character = start}; }
};

/** Why these words cannot be highlighted, or an empty text. */
std::string passageProblem(const BookPassage &passage);

/** Adds what a list of all marks says about one, whose `book` it describes too; the package's README lists it. */
void describeListedBookMark(Json &mark);
/** What to say in the place of the marks of all books when there are none, for the words of the filter. */
std::string noBookMarksText(std::string_view words);

/** The bookmarks and highlights that the member has made in one book. They stand at its words and are named by chapter and share. */
class BookMarks
{
public:
    using Report = MemberMarks::Report;

    /** All of them have to outlive it. */
    BookMarks(Loop &loop, ApiClient &api, LiveUpdates &live, OwnChanges &changes, std::string bookId);

    [[nodiscard]] Connection show() { return marks_.show(); }
    void retry() { marks_.retry(); }
    /** That of the book as it was loaded. A mark is refused when the text has changed since. */
    void setRevision(std::string revision) { marks_.setRevision(std::move(revision)); }

    /** `chapter` and `share` name the place until the server has answered. The report has the `mark` as a row. */
    void addBookmark(const BookPlace &place, const std::string &chapter, double share, Report report);
    void addHighlight(const BookPassage &passage, const std::string &chapter, double share, const std::string &color, const std::string &note, Report report);
    /** Changes the mark with this key or id. What is not given stays. */
    void edit(const std::string &which, std::optional<std::string> color, std::optional<std::string> note, Report report);
    /**
     * Removes several marks, or one, as one change. The report has `restore`, which restore() takes. `listed` has rows of the
     * list of all marks, for a book whose marks are not loaded here.
     */
    void remove(const std::vector<std::string> &which, const Json::Array &listed, Report report);
    void restore(const Json &marks, Report report);

    const std::string &bookId() const { return marks_.publicationId(); }
    /** The key of a row without the book before it. */
    std::string_view keyIn(std::string_view which) const { return marks_.keyIn(which); }
    /** The mark with this key or id as a row, or null. */
    Json find(std::string_view which) const;
    const Json::Array &all() const { return marks_.all(); }
    /** The highlights as the engine draws them, each under the key that it keeps. */
    Json drawn() const;

    /** The marks as a state that is read from the server; the package's README describes the rows. `isShown` says which places are in sight. */
    Json state(const std::function<bool(const BookPlace &place)> &isShown) const;
    /** All of them as one text to copy. */
    std::string asText(const std::string &title) const;
    Signal<> changed;

private:
    /** What sets a bookmark at a place, with what else is to be in it. */
    ApiRequest bookmarkRequest(const BookPlace &place, Json body) const;

    MemberMarks marks_;
    Scope scope_;
};

} // namespace baander::client
