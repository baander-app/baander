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
/** The face of simple text. `Readable` tells similar letters apart and stands wider. */
enum class BookTypeface { Sans, Serif, Readable };
/** The tabs of the panel that its button opens. */
enum class BookTab { Contents, Bookmarks };

struct BookView
{
    BookPages pages = BookPages::Fitting;
    /** In percent of what the publisher set, one of a row of sizes. */
    int size = 100;
    BookMargins margins = BookMargins::Normal;
    BookLines lines = BookLines::Printed;
    /** Leaves out the fonts and colors of the publisher, for the typeface. */
    bool isSimple = false;
    /** It is kept while the text stands as printed. */
    BookTypeface typeface = BookTypeface::Sans;
    ReaderPaper paper = ReaderPaper::Printed;
    /** The one that was shown last. */
    BookTab panel = BookTab::Contents;

    friend bool operator==(const BookView &, const BookView &) = default;
};

/** What an app knows of its fonts and its screen. */
struct BookStage
{
    /** The font families of simple text as CSS writes them, which also have the characters that another typeface lacks. Null for those of the browser. */
    Json simpleFont{};
    /** The same for the other typefaces that the app has, by their names. */
    Json typefaces{};
    /** Turns without a movement, or null as the system has it. */
    Json still{};
    /** What the controls take of the lower edge of the pages, so that the words end above it. */
    double roomBelow = 0;
};

/** `pages`, `size`, `margins`, `lines`, `simple`, `typeface`, `paper` and `panel`, by their names, as the device keeps them. */
Json toJson(const BookView &view);
/** The same as an app shows it: `typeface` is `printed` for the fonts of the publisher, and there is no `simple`. */
Json shownBookView(const BookView &view, const BookStage &stage);
/** The same as the engine for books takes it. */
Json engineLook(const BookView &view, const BookStage &stage);

/**
 * The entries of the panel for `pages`, `typeface`, `margins`, `lines` and `paper`, each with `value` and `label`. Of the
 * typefaces there are `printed` and those that the app has.
 */
Json bookViewChoices(const BookStage &stage);
/** The size of ordinary text in CSS pixels, or points. */
double textPixels(const BookView &view);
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
    /**
     * Takes some of the members by name. A `typeface` makes simple text, and `printed` leads back from it. False, and nothing
     * changes, for a value that is no choice.
     */
    bool choose(const Json &given);
    /** The size of text on the device, in percent. An account that has chosen nothing gets the nearest one of the row. */
    void setSystemSize(int percent);

    Signal<> changed;

private:
    AccountEntry entry_;
    BookView view_;
    /** Whether the account has chosen anything on this device. */
    bool isKept_ = false;
    std::optional<int> systemSize_;
};

} // namespace baander::client
