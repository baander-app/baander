#pragma once

#include "baander/client/auth/signed_in_account.h"
#include "baander/client/base/json.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/account_entry.h"
#include "baander/client/library/issue_label.h"
#include "baander/client/library/page_geometry.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <map>
#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/** How many pages stand side by side, or all of them one below the other. `Automatic` shows two where they fit. */
enum class PageLayout { Automatic, One, Two, Scroll };
/** What the pages look like. An app colours the picture that it has. */
enum class ReaderPaper { Printed, Warm, Dimmed, Inverted };
/** The tabs of the panel that its button opens. */
enum class ReaderTab { Pages, Bookmarks };
/** On which side a page begins and the next one follows. */
enum class ReadingDirection { LeftToRight, RightToLeft };

struct ReaderView
{
    PageLayout layout = PageLayout::Automatic;
    PageFit fit = PageFit::Page;
    ReaderPaper paper = ReaderPaper::Printed;
    /** The one that was shown last. */
    ReaderTab panel = ReaderTab::Pages;

    friend bool operator==(const ReaderView &, const ReaderView &) = default;
};

/** How the issues of a title stand in their list. */
struct IssueView
{
    bool oldestFirst = false;
    /** The same for the titles of comics, which are read from their first issue on. */
    bool oldestComicsFirst = true;
    /** Leaves out the issues that are marked as read. */
    bool onlyUnread = false;

    friend bool operator==(const IssueView &, const IssueView &) = default;
};

/** `layout`, `fit`, `paper` and `panel` by their names. */
Json toJson(const ReaderView &view);
/** The entries of the menu for the first three, each with `value` and `label`. The layout `scroll` is there for an app that `scrolls`. */
Json readerViewChoices(bool scrolls);
/** What stands above the entries of each. */
const Json &readerViewHeadings();
/** `leftToRight` or `rightToLeft` */
const char *nameOf(ReadingDirection direction);
std::optional<ReadingDirection> readingDirectionOf(std::string_view name);
/** That of a title as the server sends it, or as an issue has it. */
ReadingDirection directionOf(const Json &publication);
/** The entries for the direction of a title, as those of the menu. */
const Json &directionChoices();
/** `order` and `unread` for the titles with issues of this kind, with `orderChoices` and `unreadLabel` for the controls. */
Json describedIssueView(const IssueView &view, IssueKind kind);

/**
 * How an account reads on this device: in all issues, in the issue lists of all titles, and in which direction where the
 * member has chosen another one for a title. A telephone and a wide screen need different choices, so the server does not
 * know them.
 */
class ReaderViews
{
public:
    /** All of them have to outlive it. */
    ReaderViews(Storage &storage, Log &log, SignedInAccount &account) : entry_(storage, log, account, "reader-views", "The view of the reader") {}

    /** That of the account that is signed in now. */
    const ReaderView &chosen();
    /** Takes some of the members by name. False, and nothing changes, for a value that is no choice. */
    bool choose(const Json &given);
    /** The same for the lists of issues. */
    const IssueView &chosenIssues();
    /** The `order` is that of the titles with issues of the given `kind`. */
    bool chooseIssues(const Json &given);
    /** The direction that the member reads this title in, or `own`, that of the title. */
    ReadingDirection directionIn(const std::string &publicationId, ReadingDirection own);
    /** Keeps the direction for the title. Its own one is kept as no choice, so that it follows a correction of the title. */
    void chooseDirection(const std::string &publicationId, ReadingDirection own, ReadingDirection chosen);

    Signal<> changed;

private:
    /** Reads what is stored for the account, when another one is signed in now. */
    void follow();
    void store();

    AccountEntry entry_;
    ReaderView view_;
    IssueView issues_;
    /** By the id of the title. */
    std::map<std::string, ReadingDirection> directions_;
};

} // namespace baander::client
