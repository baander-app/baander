#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/issue_label.h"
#include "baander/client/library/page_marks.h"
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
 * A comic never has words, so nothing of it is searched, selected or waited for.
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
        DateWords words{};
    };

    /** The first five have to outlive it. The marks are those of the issue that it opens. */
    IssueReader(Loop &loop, ApiClient &api, LiveUpdates &live, ReadingPositions &positions, ReaderViews &views, std::shared_ptr<PageMarks> marks,
                Opening opening);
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
    /** Changes what is selected, and shows what comes of it. Nothing happens before the pages are there. */
    void select(const std::function<void(ReaderSelection &selection)> &change);
    /** The selection on the pages, or null before they are there. */
    const ReaderSelection *selection() const { return selection_ ? &*selection_ : nullptr; }
    /** A key by its name, for the words where they take it and for the pages otherwise. Tells whether it meant anything. */
    bool press(std::string_view key, bool selects);
    void retryPage(int page);
    /** Asks again for each shown page that has failed. */
    void retryShown();
    /** Looks for words on the pages of the issue, with the same words once more. */
    void find(std::string_view words);
    /** The overview shows the pages from `first` to `last`, or none of them for 0. */
    void overlook(int first, int last);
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
    /** The sentence for an issue without marks, empty before the pages are there. */
    std::string noMarksText() const;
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
    void readText(int page);
    /** The words of a page follow its picture. */
    void readWords();
    /** The shown pages that a larger picture would show more of. */
    std::vector<int> pagesToSharpen(const Spread &shown) const;
    /** Takes over the choices of the member. */
    void followView();
    Json sheet(const Spread &spread, int side) const;
    /** What the button at one side of the pages does, and a tap at that edge. */
    Json turnState(bool atRight, const ReaderPages::Around &around) const;
    /** The name of the shown pages, which also says what is bookmarked. */
    std::string shownText(const Spread &shown) const;
    Json bookmarkState() const;
    /** The issue `which`, `next` or `previous`, as the end of this one offers it, or null. */
    Json neighbour(const char *which, const char *words) const;

    Loop &loop_;
    ApiClient &api_;
    ReadingPositions &positions_;
    ReaderViews &views_;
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
    /** The page that the overview was told of. */
    int current_ = 0;
    PageWords words_;
    std::optional<ReaderSelection> selection_;
    ReaderHands hands_;
    int taps_ = 0;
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
