#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/account_entry.h"
#include "baander/client/library/reader_view.h"

#include <optional>

namespace baander::client {

/** How the text of a book stands. `Fitting` shows two pages where they fit. */
enum class BookPages { Fitting, One, Two, Scroll };
enum class BookMargins { Narrow, Normal, Wide };
enum class BookLines { Printed, Wide, Wider };
/** The tabs of the panel that its button opens. */
enum class BookTab { Contents, Bookmarks };

struct BookView
{
    BookPages pages = BookPages::Fitting;
    /** In percent of what the publisher set, one of a row of sizes. */
    int size = 100;
    BookMargins margins = BookMargins::Normal;
    BookLines lines = BookLines::Printed;
    /** Leaves out the fonts and colors of the publisher. */
    bool isSimple = false;
    ReaderPaper paper = ReaderPaper::Printed;
    /** The one that was shown last. */
    BookTab panel = BookTab::Contents;

    friend bool operator==(const BookView &, const BookView &) = default;
};

/** `pages`, `size`, `margins`, `lines`, `simple`, `paper` and `panel`, by their names. */
Json toJson(const BookView &view);
/** The same as the engine for books takes it. `simpleFont` and `still` are what the app knows, or null. */
Json engineLook(const BookView &view, const Json &simpleFont, const Json &still);

/** The entries of the menu for `pages`, `margins`, `lines` and `paper`, each with `value` and `label`. */
const Json &bookViewChoices();
/** What stands above the entries of each, the size of the text among them. */
Json bookViewHeadings(const BookView &view);
/** The steps of the size, each with the `size` that it leads to, its `label` and whether it is `possible`. */
Json bookSizeSteps(const BookView &view);
/** The size after or before that of the view, or with 0 the ordinary one. The same at the end of the row. */
int nextBookSize(const BookView &view, int step);

/**
 * How an account reads books on this device, in all of them. A telephone and a wide screen need different choices, so the
 * server does not know them.
 */
class BookViews
{
public:
    /** All of them have to outlive it. */
    BookViews(Storage &storage, Log &log, SignedInAccount &account) : entry_(storage, log, account, "book-views", "The view of the books") {}

    /** That of the account that is signed in now. */
    const BookView &chosen();
    /** Takes some of the members by name. False, and nothing changes, for a value that is no choice. */
    bool choose(const Json &given);
    /** The size of text on the device, in percent. An account that has chosen nothing gets the nearest one of the row. */
    void setSystemSize(int percent) { systemSize_ = percent; }

    Signal<> changed;

private:
    AccountEntry entry_;
    BookView view_;
    /** Whether the account has chosen anything on this device. */
    bool isKept_ = false;
    std::optional<int> systemSize_;
};

} // namespace baander::client
