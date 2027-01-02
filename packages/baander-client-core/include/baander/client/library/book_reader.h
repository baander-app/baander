#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/url.h"
#include "baander/client/library/book_files.h"
#include "baander/client/library/book_finds.h"
#include "baander/client/library/book_marks.h"
#include "baander/client/library/book_outline.h"
#include "baander/client/library/book_view.h"
#include "baander/client/library/find_steps.h"
#include "baander/client/library/reading_positions.h"
#include "baander/client/library/time_in_sight.h"

#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** The small cover of the book among its files in the browser view. The server has it with the other pictures of the library. */
inline constexpr std::string_view kBookCover = "cover";

/**
 * One open book. An engine in a browser view of the app lays its pages out; the package `ui/book-view` has it. The reader
 * tells the engine what to show and hears what happens on the pages: the app carries the messages of both, which are JSON.
 * It knows the book, its files and the member's marks in it, and reports where the member stands. The book is read when it
 * opens, because another device may have left a later place than a list knows, and not again, because an open page must not
 * turn by itself. Once its end is in sight the reader looks for the next one of its series.
 *
 * It opens at the place that is asked for, as by the result of a search, or without one where the member stopped. A turn and a
 * scroll tell where somebody reads, and so does a longer stay at the place that a jump or a search led to. At the end of the
 * book, and in notes that only a link leads to, a stay tells nothing, because the server would call the book read.
 */
class BookReader
{
public:
    /** How a book is opened. */
    struct Opening
    {
        /** The place that a link names, as the result of a search does. */
        std::optional<BookPlace> place{};
        /** What was searched to find it. */
        std::string searched{};
        /** The address in the browser view that the app answers with the files of books. It ends with a slash. */
        std::string address{};
        /** Whether the app has a way out of what a hand enlarges: a picture, a wide table or a page that is laid out as a whole. */
        bool enlarges = false;
        BookStage stage{};
    };

    /** The first four have to outlive it. The marks are those of the book that it opens. */
    BookReader(Loop &loop, ApiClient &api, ReadingPositions &positions, BookViews &views, std::shared_ptr<BookMarks> marks, Opening opening);
    /** Reports the place that it was left at. */
    ~BookReader();
    BookReader(const BookReader &) = delete;
    BookReader &operator=(const BookReader &) = delete;

    /** Reads or opens the book again, when that has failed. */
    void retry();
    /** While it is out of sight the marks are not read again. The app may end then, so the place goes out at once. */
    void setShown(bool shown);
    /** Whether something of the app lies over all of the pages, such as a panel in a narrow window. */
    void setCovered(bool covered);

    /** An event of the engine, as its messages name them. */
    void hear(const Json &event);
    /** The commands for the engine that nobody has taken yet, in their order. */
    Json takeCommands();
    /**
     * Gets a file for the browser view, whose `path` follows the address of the opening. Nothing but a file of this book is
     * asked of the server. Without a sink the body comes with the answer.
     */
    [[nodiscard]] Connection fetch(const std::string &path, std::shared_ptr<HttpSink> sink, BookFiles::Answered answered);

    /** Turns to the next pages, or with -1 to those before. */
    void turn(int step);
    void goTo(const BookPlace &place);
    void goToShare(double share);
    /** Moves by a share of the book, and past the pages in sight in any case, as a key on the slider asks. */
    void moveBy(double share);
    /** Back to where the last jump began, and then to where the one before it did. */
    void goBack();
    /** A key by its name, `right` or `pageDown` for example. Tells whether it meant anything. */
    bool press(std::string_view key, bool selects);
    /** Loads the parts in sight again that have failed. */
    void retrySections();
    /** Turns without a movement, or with null as the system has it. */
    void setStill(Json still);
    /** The width of the browser view, and what the controls take of its lower edge. */
    void resize(double width, double roomBelow);
    /** Ends what a hand has enlarged. */
    void shrink();

    void find(std::string_view words);
    /** What is looked for, as the server takes it. */
    const std::string &searched() const { return finds_.words(); }
    /** Goes to the find after the last one, or with -1 to the one before. Tells whether there is one. */
    bool stepFind(int step);
    /** Goes to a find as a step does, by its place in the list. */
    void goToFind(int find);
    /** Opens the bar over a highlight that is in sight, or closes it for an empty key. */
    void openHighlight(const std::string &which);
    /** Ends the selection and closes the bar. */
    void clearSelection();
    /** The text of the selected words or of the open highlight. */
    std::string selectedText() const;
    /** Makes a highlight of the selected words. When that fails they are selected again. */
    void highlight(const std::string &color, const std::string &note, BookMarks::Report report);
    /**
     * Sets a bookmark on one of the pages in sight, or takes those of that page away. Without the number of a page, counted from
     * 0, it is the one with the character that the engine holds on to, and the bookmark stands at that.
     */
    void switchBookmark(std::optional<int> page, BookMarks::Report report);
    /** Whether there are words to search and to highlight, which is so as long as nobody knows the book. */
    bool hasWords() const { return book_.isNull() || outline_.hasWords(); }
    /** The offer to add a note to the last bookmark is over. */
    void endNoteOffer();
    /** All marks as one text to copy. */
    std::string marksText() const;
    void closeNote();
    /** Jumps to the note that is open. */
    void goToNote();
    /** The question about a link out of the book has its answer. */
    void closeLink();
    /** Says something to a screen reader. */
    void say(std::string text);

    const std::string &bookId() const { return bookId_; }
    /** Whether the pages can be read. */
    bool isOpen() const { return isReadable() && files_.state() == BookFiles::State::Open; }
    bool isShown(const BookPlace &place) const;
    /** How the place under a share of the book is called, for the label of the slider. */
    std::string nameOfShare(double share) const;

    /** What there is to draw beside the pages; the package's README describes it. */
    Json state() const;
    Signal<> changed;
    /** The chapters with the one in sight, as the package's README describes them. */
    Json contents() const;
    /** The chapters are there, or another one is in sight. */
    Signal<> contentsChanged;
    Json searchState() const;
    /** The search is another, or which finds and marks are in sight. */
    Signal<> sightChanged;

private:
    /** A page in sight, or the window while the text scrolls. */
    struct Page
    {
        BookPlace start;
        BookPlace end;
        Json box;
        std::string text;

        bool holds(const BookPlace &place) const { return place == start || (place > start && place < end); }
    };
    struct Sight
    {
        BookPlace start;
        BookPlace end;
        /** A character that stays in sight when the size or the look of the pages changes. */
        BookPlace held;
        double shareStart = 0;
        double shareEnd = 0;
        std::optional<std::size_t> chapter;
        std::vector<Page> pages;
    };
    /** What was in sight before a jump. */
    struct Left
    {
        BookPlace place;
        std::string chapter;
        /** That the lower bar showed there. */
        std::string share;
        /** Whether these were the first pages, whose share would name no place. */
        bool isBeginning = false;
        /** Whether nobody had read there yet. The way back is a look again then. */
        bool isLook = false;
    };
    /** While somebody goes from find to find. All such steps are one jump. */
    struct FindRun
    {
        bool hasWayBack = false;
        /** Whether the pages that come next are those of a step. */
        bool isOnItsWay = false;
    };
    struct Selected
    {
        BookPassage passage;
        Json box;
        /** False while a hand still changes it. */
        bool isSettled = true;
        /** The Enter key has asked for the bar. */
        bool isAsked = false;
    };
    /** Something that happens again and again, with the last text of it. */
    struct Message
    {
        int count = 0;
        std::string text{};

        void say(std::string sentence)
        {
            ++count;
            text = std::move(sentence);
        }
    };

    void read();
    void opened(const ApiAnswer &answer);
    void filesChanged();
    /** Loads the book anew after the server has found another text. The place of the member and the marks are moved there. */
    void readChanged();
    /** Tells `report`, and loads the book anew when the text has changed. */
    BookMarks::Report noticing(BookMarks::Report report);
    bool isReadable() const;
    /** Where its places are reported. */
    std::string positionPath() const { return "/api/books/" + percentEncoded(bookId_) + "/position"; }
    /** What stands before the names of the files in the browser view. Another text has another one, so that nothing old is shown. */
    std::string filesFolder() const { return bookId_ + '/' + files_.revision() + '/'; }

    void tell(Json command);
    void tellOpen();
    void tellMarks();
    void tellFinds();
    void tellLook();
    void closeBar();
    void go(Json target);
    void see(const Json &event);
    /** Reports the pages in sight as the place of the member. */
    void stand();
    /** Somebody has looked at the pages in sight for a while. */
    void stay();
    /** Counts the time that a place is looked at, where that can become the place of the member. */
    void followLook();
    /** Whether there are pages after those in sight, or before them. */
    bool hasPages(bool after) const;
    /** Whether the last page of the book is in this sight. In a section that only a link leads to the share is whole as well. */
    bool isAtEnd(const Sight &sight) const { return sight.shareEnd >= 1 && outline_.isInOrder(sight.start); }
    /** Whether the server calls the book read for what is in sight. */
    bool isRead() const { return sight_ && outline_.isReadAt(sight_->end); }
    /** Whether somebody has scrolled past all that was counted last. */
    bool hasPassed(const Sight &sight) const;
    /** Takes note of a turn, or of a height of the window that was scrolled. After a few of these nobody wants to go back. */
    void countTurn();
    std::optional<int> chosenFind() const;
    FoundPlaces found() const;
    /** Asks for the book that follows in the series. */
    void lookForNext();
    /** What the end of the book leads to, or null before that is known. */
    Json wayOn() const;
    void hearSelection(const Json &selected);
    void hearTap(const Json &event);
    void hearLink(const Json &to);
    void hearSection(const Json &event);
    void hearPictures(const Json &event);
    /** Says it once, as long as nothing else became of the pictures. */
    void sayOfPictures(const std::string &sentence);
    /** Whether the book begins with a picture that its small cover can stand in for. */
    bool hasCover() const;
    Connection fetchCover(std::shared_ptr<HttpSink> sink, BookFiles::Answered answered);
    /** The page of switchBookmark(), or null. */
    const Page *pageFor(std::optional<int> page) const;
    std::vector<std::string> bookmarksOn(const Page &page) const;
    Json noteOffer() const;
    Json pagesState() const;
    void sayFinds();

    Json selectionState() const;
    Json turnState(bool atRight) const;

    Loop &loop_;
    ApiClient &api_;
    ReadingPositions &positions_;
    BookViews &views_;
    std::shared_ptr<BookMarks> marks_;
    /** While the reader is in sight. */
    Connection marksShown_;
    std::string bookId_;
    Opening opening_;
    double width_ = 0;

    bool reading_ = false;
    Json book_;
    /** The same without its sections and chapters, of which a book can have thousands. */
    Json shownBook_;
    /** How often the files had another text than the book. */
    int mismatches_ = 0;
    BookOutline outline_;
    std::optional<Failure> failure_;
    BookFiles files_;
    BookFinds finds_;

    /** The engine takes commands. */
    bool isListening_ = false;
    /** The engine has been told to show this book. */
    bool isShowing_ = false;
    /** The app has fetched that command, so the engine can know of it. */
    bool isOpenTaken_ = false;
    /** The engine has begun with this book. What it says before that is about the text that it showed until then. */
    bool hasBegun_ = false;
    Json::Array commands_;
    int told_ = 0;
    /** What the engine draws now. */
    Json toldMarks_;
    Json toldFinds_;

    std::optional<Sight> sight_;
    /** Of each jump that was not taken back, the last one at the end. */
    std::vector<Left> jumps_;
    int turnsSinceJump_ = 0;
    /** What was in sight at the last turn that was counted. */
    std::optional<Sight> countedAt_;
    std::optional<FindRun> findRun_;
    /** The last step to a find, and the words that were looked for then. */
    int steppedFind_ = 0;
    std::string steppedWords_;
    /** Whether the pages that come next are those before a jump, which is none itself. */
    bool isReturning_ = false;
    bool returnsToLook_ = false;
    /** Whether a jump or a link led to the pages in sight, and nobody has stayed or read on there yet. */
    bool isLooking_ = false;
    bool isCovered_ = false;
    TimeInSight look_;
    bool hasTurned_ = false;
    /** Whether a place of this text was reported. */
    bool hasStood_ = false;
    std::optional<Selected> selected_;
    /** The highlight whose bar is open, by its key, and where it stands. */
    std::string pressed_;
    Json pressedBox_;
    /** The word cursor of the keyboard stands on a word. */
    bool hasCursor_ = false;
    /** The part of a page that is enlarged, or an empty text. */
    std::string enlarged_;
    /** The bookmark whose note is offered, by its key. */
    std::string offered_;
    bool isNextAsked_ = false;
    /** The book that follows, null for none, and nothing before the answer. */
    std::optional<Json> next_;
    Json note_;
    /** `address` and `name` of a link out of the book that the member has pressed. */
    Json link_;
    /** The part in sight that could not be loaded, 0 for none. */
    int failedSection_ = 0;
    /** Whether the files had another address since pictures began to fail. */
    bool hasRenewed_ = false;
    std::string saidOfPictures_;
    int taps_ = 0;
    int wakes_ = 0;
    /** How often other pages have come into sight, but for scrolling. */
    int shownCount_ = 0;
    int barAsked_ = 0;
    Message spoken_;
    Message notice_;
    Scope scope_;
};

} // namespace baander::client
