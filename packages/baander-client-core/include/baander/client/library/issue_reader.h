#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/issue_label.h"
#include "baander/client/library/page_pictures.h"
#include "baander/client/library/page_search.h"
#include "baander/client/library/reader_hands.h"
#include "baander/client/library/reader_pages.h"
#include "baander/client/library/reading_positions.h"

#include <functional>
#include <map>
#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/**
 * One open issue: it reads the issue, holds the pictures and the words of the pages that are shown, and reports where
 * the member stands. The issue is read once, because another device may have left a later page than a list knows, and is
 * not read again, because an open page must not turn by itself.
 *
 * It opens at the page that is asked for, as by the result of a search, or without one where the member stopped. A page
 * that was asked for is reported only after another one was turned to: a look at the last page does not mean that the
 * issue is read.
 */
class IssueReader
{
public:
    /** The first three have to outlive it. */
    IssueReader(Loop &loop, ApiClient &api, ReadingPositions &positions, std::string issueId, std::optional<int> askedPage, DateWords words);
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
    void retryPage(int page);
    /** Looks for words on the pages of the issue. */
    void find(std::string_view words);
    /** The app may end now, so the position goes out without waiting for the pages to rest. */
    void leave() { positions_.leave(); }

    bool isOpen() const { return pages_.has_value(); }
    const std::string &issueId() const { return issueId_; }
    const PagePictures::Picture *picture(int page, int width) const { return pictures_.picture(page, width); }

    /** What there is to draw; the package's README describes it. */
    Json state() const;
    Signal<> changed;
    /** The search in the issue, as the package's README describes it, and an empty object before the pages are there. */
    Json searchState() const;
    Signal<> searchChanged;

private:
    void read();
    void opened(const ApiAnswer &answer);
    void show();
    void readTexts(const Spread &shown);
    bool needsLargePictures(const Spread &shown) const;
    Json sheet(const Spread &spread, int side) const;

    Loop &loop_;
    ApiClient &api_;
    ReadingPositions &positions_;
    std::string issueId_;
    std::optional<int> askedPage_;
    DateWords words_;

    bool reading_ = false;
    Json issue_;
    std::optional<Failure> failure_;
    StageSize stage_;
    double pixelRatio_ = 1;
    std::optional<ReaderPages> pages_;
    PagePictures pictures_;
    PagePictures::Shown shown_;
    ReaderHands hands_;
    int taps_ = 0;
    /** The page that was reported last, 0 for none. */
    int stood_ = 0;
    /** The words of the shown pages, empty while they are on their way. */
    std::map<int, std::string> texts_;
    IssueSearch search_;
    Scope scope_;
};

} // namespace baander::client
