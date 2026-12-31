#pragma once

#include "baander/client/auth/signed_in_account.h"
#include "baander/client/base/json.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/page_geometry.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <optional>
#include <string>

namespace baander::client {

/** How many pages stand side by side. `Automatic` shows two where they fit. */
enum class PageLayout { Automatic, One, Two };
/** What the pages look like. An app colours the picture that it has. */
enum class ReaderPaper { Printed, Warm, Dimmed, Inverted };
/** The tabs of the panel that its button opens. */
enum class ReaderTab { Pages, Bookmarks };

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
    /** Leaves out the issues that are marked as read. */
    bool onlyUnread = false;

    friend bool operator==(const IssueView &, const IssueView &) = default;
};

/** `layout`, `fit`, `paper` and `panel` by their names. */
Json toJson(const ReaderView &view);
/** The entries of the menu for the first three, each with `value` and `label`. */
const Json &readerViewChoices();
/** What stands above the entries of each. */
const Json &readerViewHeadings();
/** `order` and `unread`, with `orderChoices` and `unreadLabel` for the controls. */
Json describedIssueView(const IssueView &view);

/**
 * How an account reads on this device, in all issues and in the issue lists of all titles. A telephone and a wide screen
 * need different choices, so the server does not know them.
 */
class ReaderViews
{
public:
    /** All of them have to outlive it. */
    ReaderViews(Storage &storage, Log &log, SignedInAccount &account) : storage_(storage), log_(log), account_(account) {}

    /** That of the account that is signed in now. */
    const ReaderView &chosen();
    /** Takes some of the members by name. False, and nothing changes, for a value that is no choice. */
    bool choose(const Json &given);
    /** The same for the lists of issues. */
    const IssueView &chosenIssues();
    bool chooseIssues(const Json &given);

    Signal<> changed;

private:
    /** Reads what is stored for the account, when another one is signed in now. */
    void follow();
    void store();

    Storage &storage_;
    Log &log_;
    SignedInAccount &account_;
    /** The server and the user that the view belongs to, nothing before one was asked for. */
    std::optional<std::string> owner_;
    ReaderView view_;
    IssueView issues_;
};

} // namespace baander::client
