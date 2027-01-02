#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/book_view.h"
#include "baander/client/library/find_steps.h"
#include "baander/client/library/issue_label.h"
#include "baander/client/library/page_marks.h"
#include "baander/client/library/page_paragraphs.h"
#include "baander/client/library/page_pictures.h"
#include "baander/client/library/page_search.h"
#include "baander/client/library/page_words.h"
#include "baander/client/library/reader_hands.h"
#include "baander/client/library/reader_pages.h"
#include "baander/client/library/reader_selection.h"
#include "baander/client/library/reader_view.h"
#include "baander/client/library/reading_positions.h"
#include "baander/client/library/reload_schedule.h"
#include "baander/client/library/time_in_sight.h"
#include "baander/client/live/live_updates.h"

#include <functional>
#include <map>
#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/**
 * One open issue: it reads the issue, holds the pictures and the words of the pages that are shown, knows the member's
 * marks in it, and reports where the member stands. The issue is read when it opens, because another device may have left
 * a later page than a list knows. What is read of it afterwards is only whether it has words by now, as long as it has
 * none: an open page must not turn by itself.
 *
 * It opens at the page that is asked for, as by the result of a search, or without one where the member stopped. A page
 * that was asked for, or that the member jumped to, is reported once it has been in sight for a while, or after another one
 * was turned to. The last page is not, because a look at it does not mean that the issue is read.
 *
 * A comic never has words, so nothing of it is searched, selected or waited for. Those of a magazine can be read as text in
 * the place of its pages, for small print on a small screen.
 */
class IssueReader
{
public:
    /** How an issue is opened. */
    struct Opening
    {
        /** The page that a link names, as the result of a search does. */
        std::optional<int> page{};
        /** What was searched to find it. */
        std::string searched{};
        /** The highlight on that page that a link leads to, by its key or id. */
        std::string mark{};
        /** Whether the app can show all pages one below the other. */
        bool scrolls = false;
        DateWords words{};
    };

    /** The first six have to outlive it. `bookViews` have the size of text that the member reads. The marks are those of the issue that it opens. */
    IssueReader(Loop &loop, ApiClient &api, LiveUpdates &live, ReadingPositions &positions, ReaderViews &views, BookViews &bookViews,
                std::shared_ptr<PageMarks> marks, Opening opening);
    /** Reports the page that it was left at. */
    ~IssueReader();
    IssueReader(const IssueReader &) = delete;
    IssueReader &operator=(const IssueReader &) = delete;

    /** Reads the issue again, when it could not be loaded or opened. */
    void retry();
    /** `pixelRatio` is how many pixels of the screen one point of the stage has. */
    void resize(const StageSize &stage, double pixelRatio);
    /** Changes the pages and shows what comes of it. Nothing happens before they are there. */
    void change(const std::function<void(ReaderPages &pages)> &change);
    /** Passes on what a hand does. */
    void touch(const std::function<void(ReaderHands &hands)> &touch);
    /** Zooms at a point of the stage, unless text has the place of the pages. */
    void zoomBy(double factor, const StagePoint &at);
    /** Changes what is selected, and shows what comes of it. Nothing happens before the pages are there. */
    void select(const std::function<void(ReaderSelection &selection)> &change);
    /** The selection on the pages, or null before they are there. */
    const ReaderSelection *selection() const { return selection_ ? &*selection_ : nullptr; }
    struct Pressed
    {
        /** Whether the key meant anything. */
        bool isTaken = false;
        /** How far the app moves the text that is read in the place of the pages, as a share of its window. */
        double textBy = 0;
    };
    /** Whether that text stands at its start or its end, where a key turns. */
    struct TextEdges
    {
        bool atStart = false;
        bool atEnd = false;
    };
    /**
     * A key by its name, for the words where they take it and for the pages or their text otherwise. `escape`, which an app also
     * calls for the Back of its system, ends what is selected, then leads from the text to the pages and from an enlarged page to
     * the fitted one. It means nothing further, so the app leaves the reader then.
     */
    Pressed press(std::string_view key, bool selects, const TextEdges &edges);
    /** Jumps to a page, and brings a highlight on it into sight. */
    void goTo(int page, std::string mark);
    void retryPage(int page);
    /** Asks again for each shown page that has failed. */
    void retryShown();
    /** Looks for words on the pages of the issue, with the same words once more. */
    void find(std::string_view words);
    /** What is looked for, as the server takes it. */
    const std::string &searched() const { return search_.words(); }
    /** Goes to the page with finds after the last one, or with -1 to the one before. Tells whether there is one. */
    bool stepFind(int step);
    /** Goes to a page with finds as a step does. */
    void goToFind(int page);
    /** Shows the words of the pages in the place of the pages. */
    void readAsText(bool on);
    bool isAsText() const { return isAsText_; }
    /** Offers the note of a bookmark that was just set, until its page goes out of sight. */
    void offerNote(int page);
    /** The overview shows the pages from `first` to `last`, or none of them for 0. */
    void overlook(int first, int last);
    /** The list of the marks shows its rows from `first` to `last`, counted from 0, or none of them where `last` is less. */
    void seeMarks(int first, int last);
    /** Turns the title round, for the account on this device. Nothing happens before the issue is known. */
    void chooseDirection(ReadingDirection direction);
    /** While it is out of sight nothing is read again. The app may end then, so the position goes out at once. */
    void setShown(bool shown);
    /** Whether something of the app lies over all of the pages, such as a panel in a narrow window. */
    void setCovered(bool covered);

    bool isOpen() const { return pages_.has_value(); }
    const std::string &issueId() const { return issueId_; }
    Spread shownPages() const { return shown_.pages; }
    /** 0 before the pages are there. */
    int pageCount() const { return pages_ ? pages_->pageCount() : 0; }
    /** The first page of a step of the slider, counted from 1. Each pair of pages is one step. */
    int pageOfStep(int step) const { return spreadOfStep(step).front(); }
    /** What the slider and the page field say of a step while it is dragged, as the package's README describes it. */
    Json nameOfStep(int step) const;
    /** The marks of the issue, as the package's README describes them. Without any, `namesKey` has the sentence name the key. */
    Json marksState(bool namesKey) const;
    /** All marks as one text to copy. */
    std::string marksText() const;
    const PagePictures::Picture *picture(int page, int width) const { return pictures_.picture(page, width); }

    /** What there is to draw; the package's README describes it. */
    Json state() const;
    Signal<> changed;
    /** The search in the issue, as the package's README describes it, and an empty object before the pages are there. */
    Json searchState() const;
    Signal<> searchChanged;
    /** Every page with what the overview says of it, as the package's README describes it. */
    Json overview() const;
    /** The overview has changed, or which pages are shown. */
    Signal<> overviewChanged;

private:
    void read();
    void opened(const ApiAnswer &answer);
    ApiRequest issueRequest() const;
    /** Where its pages are reported. */
    std::string positionPath() const;
    bool hasText() const { return issue_["hasText"].boolean(); }
    IssueKind kind() const { return issueKindOf(issue_["kind"].string()); }
    /** Whether the issue has words or may get them. */
    bool isForWords() const { return kind() != IssueKind::Comic; }
    bool offersText() const { return hasText() && isForWords(); }
    ReadingDirection direction() const;
    /** Whether the member can choose the direction of the title. */
    bool offersDirection() const;
    /** Reads whether the server has recognized words of the issue. */
    void lookForText();
    /** The live updates count while the issue is in sight and has no words. */
    void followText();
    void textCame();
    void show();
    /** Counts the time that a page is looked at, where that can become the place of the member. */
    void followLook();
    void readTexts(const Spread &shown);
    /** Has the small pictures of the bookmarks without a note that the list of the marks shows or is about to show. */
    void pictureMarks();
    void readText(int page);
    /** The words of a page follow its picture. */
    void readWords();
    /** The shown pages that a larger picture would show more of. */
    std::vector<int> pagesToSharpen(const Spread &shown) const;
    /** That of the member, as far as the app can show it. */
    PageLayout layout() const;
    /** Takes over the choices of the member. */
    void followView();
    /** Turns on from pages without words, such as advertisements, when a turn of the text has come to them. */
    void passOver();
    Pressed pressInText(std::string_view key, const TextEdges &edges);
    /** Leads back from the text or an enlarged page, and tells whether it was there. */
    bool stepOut();
    FoundPlaces foundPages(const std::vector<int> &pages) const;
    /** The page with finds that somebody has stepped to, or 0. */
    int chosenPage() const;
    Json findStripState() const;
    /** Brings what a result or a list has led to into sight, on pages that are larger than the stage. */
    void showSought();
    /** The pages of a step of the slider, or those of the nearest one. */
    Spread spreadOfStep(int step) const;
    Json sheet(const Spread &spread, int side) const;
    Json sheets(const ReaderPages::Around &around) const;
    /** The words of the shown pages in the place of the pages. */
    Json textPages(const Spread &shown) const;
    /** Those of a shown page, which are worked out once: the text is told again with each movement of a finger. */
    const std::vector<Paragraph> &paragraphsOn(int page) const;
    /** Whether the page has nothing to read as text, for which its words have to be there. */
    bool hasNothingToRead(int page) const { return words_.state(page) == PageWords::State::Ready && paragraphsOn(page).empty(); }
    /** What the button at one side of the pages does, and a tap at that edge. */
    Json turnState(bool atRight, const ReaderPages::Around &around) const;
    /** The name of the shown pages, which also says what is bookmarked. */
    std::string shownText(const Spread &shown) const;
    Json bookmarkState() const;
    Json noteOffer() const;
    /** What the last page of the newest issue says and leads to, or null. */
    Json titleEnd() const;
    /** The strip of pages that scroll, or null. */
    Json scrollState() const;
    /** The issue `which`, `next` or `previous`, as the end of this one offers it, or null. */
    Json neighbour(const char *which, const char *words) const;

    Loop &loop_;
    ApiClient &api_;
    ReadingPositions &positions_;
    ReaderViews &views_;
    BookViews &bookViews_;
    std::shared_ptr<PageMarks> marks_;
    bool inSight_ = false;
    bool isCovered_ = false;
    /** While the reader is in sight. */
    Connection marksShown_;
    std::string issueId_;
    Opening opening_;

    bool reading_ = false;
    Json issue_;
    std::optional<Failure> failure_;
    StageSize stage_;
    double pixelRatio_ = 1;
    std::optional<ReaderPages> pages_;
    PagePictures pictures_;
    PagePictures::Shown shown_;
    /** The page that the overview was told of, and how its pages stood beside each other then. */
    int current_ = 0;
    bool isPaired_ = false;
    bool isShifted_ = false;
    /** The rows that the list of the marks shows. */
    int firstMark_ = 0;
    int lastMark_ = -1;
    PageWords words_;
    /** Of the words that are there now. */
    mutable std::map<int, std::vector<Paragraph>> paragraphs_;
    std::optional<ReaderSelection> selection_;
    ReaderHands hands_;
    int taps_ = 0;
    /** How often the controls had a reason to come back by themselves, as at the last page. */
    int wakes_ = 0;
    bool wasAtEnd_ = false;
    bool isAsText_ = false;
    /** The page of the last step to a find, and the words that were looked for then. */
    int steppedPage_ = 0;
    std::string steppedWords_;
    Json toldStrip_;
    struct Sought
    {
        int page = 0;
        /** A highlight, or nothing for the first find. */
        std::string mark{};
        /** Where the pages stood when it was looked for first. Who has moved them since is left alone. */
        std::optional<ReaderPages::Standing> stood{};
    };
    std::optional<Sought> sought_;
    /** The page whose new bookmark offers a note, or 0. */
    int offeredPage_ = 0;
    TimeInSight look_;
    /** The page that was reported last, 0 for none. */
    int stood_ = 0;
    /** The words of the shown pages, empty while they are on their way. A page whose text was empty has none. */
    std::map<int, std::string> texts_;
    IssueSearch search_;
    ReloadSchedule schedule_;
    Scope scope_;
};

} // namespace baander::client
