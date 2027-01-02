#include "baander/client/library/issue_reader.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/library/reading.h"
#include "baander/client/library/word_selection.h"

#include <algorithm>
#include <cmath>
#include <utility>

namespace baander::client {

namespace {

constexpr const char *kNotLoaded = "The issue could not be loaded.";
/** The controls of the reader go away after this time without input. */
constexpr milliseconds kControlsRest{3000};
/** Of pages that scroll so many on each side of those in sight are drawn. Their pictures come by the rules of the pictures. */
constexpr int kDrawnBeside = 4;
/** So many rows on each side of those in sight have the pictures of their pages loaded as well. */
constexpr int kMarksNearSight = 4;
/** How far a key moves the text of the pages, as a share of its window. */
constexpr double kArrowStep = 0.25;
constexpr double kPageStep = 0.85;
/** How long a new bookmark offers its note. */
constexpr milliseconds kNoteOfferRest{8000};

/** What stands in the place of these pages, which have no picture, and what asks for them again. Without a failure it is empty. */
void tellProblem(Json &place, const std::string &failure, const Spread &pages)
{
    const bool isPair = pages.size() > 1;
    const std::string first = std::to_string(pages.front());
    const std::string ofIssue = issueProblem(failure);
    const bool mayRetry = !failure.empty() && (ofIssue.empty() || mayComeBack(failure));
    const std::string ofPages = isPair ? "These pages could not be loaded." : "This page could not be loaded.";
    const std::string retry = isPair ? "Retry pages " + first + " and " + std::to_string(pages.back()) : "Retry page " + first;
    place.set("problemText", failure.empty() ? std::string() : ofIssue.empty() ? ofPages : ofIssue);
    place.set("mayRetry", mayRetry);
    place.set("retryLabel", mayRetry ? retry : std::string());
}

/** What a screen reader calls a page. */
std::string pageLabel(int page, bool bookmarked)
{
    return "Page " + std::to_string(page) + (bookmarked ? ", bookmarked" : "");
}

/** What there is of the small picture of a page. */
void tellSmallPicture(Json &row, const PagePictures &pictures, int page)
{
    row.set("picture", pictures.picture(page, kSmallPageWidth) != nullptr ? kSmallPageWidth : 0);
    row.set("failed", pictures.hasFailedSmall(page));
}

/** What the button for the bookmark of a page does. */
std::string bookmarkLabel(int page, bool bookmarked)
{
    return (bookmarked ? "Remove the bookmark of page " : "Bookmark page ") + std::to_string(page);
}

} // namespace

IssueReader::IssueReader(Loop &loop, ApiClient &api, LiveUpdates &live, ReadingPositions &positions, ReaderViews &views, BookViews &bookViews,
                         std::shared_ptr<PageMarks> marks, Opening opening)
    : loop_(loop)
    , api_(api)
    , positions_(positions)
    , views_(views)
    , bookViews_(bookViews)
    , marks_(std::move(marks))
    , issueId_(marks_->issueId())
    , opening_(std::move(opening))
    , pictures_(loop, api, issueId_)
    , words_(loop, api, issueId_)
    , hands_(loop, [this]() -> ReaderPages & { return *pages_; },
             [this]() -> HandsOnWords * { return selection_ && isForWords() && !isAsText_ ? &*selection_ : nullptr; }, [this] { return isAsText_; })
    , look_(loop, [this] { change([](ReaderPages &pages) { pages.stay(); }); })
    , search_(loop, api, issueId_)
    , schedule_(loop, live, [this] { lookForText(); })
{
    schedule_.follow({"catalog"});
    scope_.connect(pictures_.changed, [this] {
        readWords();
        changed();
    });
    scope_.connect(words_.changed, [this] {
        paragraphs_.clear();
        // Words that were recognized later are in the text of their page too.
        for (const int page : shown_.pages) {
            if (!words_.text(page).words.empty()) readText(page);
        }
        select([this](ReaderSelection &selection) { selection.follow(search_.words()); });
    });
    scope_.connect(pictures_.smallChanged, [this] { overviewChanged(); });
    scope_.connect(marks_->changed, [this] {
        select([this](ReaderSelection &selection) { selection.follow(search_.words()); });
        pictureMarks();
        overviewChanged();
    });
    scope_.connect(views_.changed, [this] {
        followView();
        show();
        overviewChanged();
    });
    scope_.connect(search_.changed, [this] {
        readWords();
        toldStrip_ = findStripState();
        searchChanged();
        show();
    });
    scope_.connect(positions_.lostChanged, [this] { changed(); });
    scope_.connect(bookViews_.changed, [this] {
        if (isAsText_) changed();
    });
    scope_.connect(hands_.held, [this] { show(); });
    scope_.connect(hands_.tapped, [this] {
        ++taps_;
        changed();
    });
    read();
    setShown(true);
}

IssueReader::~IssueReader()
{
    positions_.leave();
}

void IssueReader::read()
{
    reading_ = true;
    api_.send(issueRequest(), scope_.callback([this](const ApiAnswer &answer) { opened(answer); }));
    schedule_.started();
}

ApiRequest IssueReader::issueRequest() const
{
    return getRequest("/api/reading/issues/" + percentEncoded(issueId_));
}

std::string IssueReader::positionPath() const
{
    return "/api/reading/issues/" + percentEncoded(issueId_) + "/position";
}

void IssueReader::retry()
{
    if (reading_ || pages_) return;
    read();
    changed();
}

void IssueReader::opened(const ApiAnswer &answer)
{
    reading_ = false;
    schedule_.ended(true);
    failure_.reset();
    issue_ = {};
    if (!answer.ok()) {
        failure_ = withFallback(failureOf(answer, loop_.wallNow()), kNotLoaded);
        if (failure_->status == 404) failure_->message = "This issue is not in your libraries.";
        return changed();
    }
    issue_ = answer.json()["data"];
    describeIssue(issue_, opening_.words);
    std::vector<PageSize> sizes = readPageSizes(issue_["pageSizes"]);
    const int pageCount = issue_["state"].string() == "readable" ? static_cast<int>(issue_["pageCount"].integer(static_cast<std::int64_t>(sizes.size()))) : 0;
    if (pageCount <= 0) return changed();
    const auto unheard = maybeInt(positions_.unheard(positionPath(), issue_["reading"])["page"]);
    pages_.emplace(pageCount, std::move(sizes), opening_.page ? opening_.page : unheard ? unheard : maybeInt(issue_["reading"]["page"]));
    if (opening_.page) pages_->beginWithLook();
    selection_.emplace(*pages_, words_, *marks_, hasText());
    scope_.connect(selection_->changed, [this] { show(); });
    followView();
    pages_->resize(stage_);
    if (opening_.page && !(opening_.mark.empty() && opening_.searched.empty())) sought_ = Sought{.page = pages_->page(), .mark = opening_.mark};
    if (hasText()) search_.find(opening_.searched);
    followText();
    searchChanged();
    show();
    overviewChanged();
}

void IssueReader::followText()
{
    schedule_.setShown(inSight_ && pages_ && !hasText() && isForWords());
}

void IssueReader::lookForText()
{
    api_.send(issueRequest(), scope_.callback([this](const ApiAnswer &answer) {
        const Failure failure = answer.ok() ? Failure() : failureOf(answer, loop_.wallNow());
        schedule_.ended(answer.ok() || !mayPass(failure), failure.retryAfter);
        if (answer.ok() && answer.json()["data"]["hasText"].boolean()) textCame();
    }));
    schedule_.started();
}

void IssueReader::textCame()
{
    issue_.set("hasText", true);
    followText();
    selection_->textCame();
    readTexts(shown_.pages);
    readWords();
    search_.find(search_.words().empty() ? opening_.searched : search_.words());
    searchChanged();
    changed();
}

PageLayout IssueReader::layout() const
{
    const PageLayout chosen = views_.chosen().layout;
    return chosen == PageLayout::Scroll && !opening_.scrolls ? PageLayout::Automatic : chosen;
}

void IssueReader::followView()
{
    if (!pages_) return;
    // The text stands in the place of one page or a pair, which it follows by turns.
    pages_->setLayout(isAsText_ && layout() == PageLayout::Scroll ? PageLayout::One : layout());
    pages_->setFit(views_.chosen().fit);
    pages_->setRightToLeft(direction() == ReadingDirection::RightToLeft);
}

ReadingDirection IssueReader::direction() const
{
    const Json &title = issue_["publication"];
    return views_.directionIn(title["publicId"].string(), directionOf(title));
}

bool IssueReader::offersDirection() const
{
    // Also where another direction was chosen before an administrator corrected the title.
    return !issue_.isNull() && (kind() == IssueKind::Comic || directionOf(issue_["publication"]) == ReadingDirection::RightToLeft
                                || direction() == ReadingDirection::RightToLeft);
}

void IssueReader::chooseDirection(ReadingDirection direction)
{
    const Json &title = issue_["publication"];
    if (const auto id = title["publicId"].maybeString()) views_.chooseDirection(*id, directionOf(title), direction);
}

void IssueReader::setShown(bool shown)
{
    inSight_ = shown;
    marksShown_ = shown ? marks_->show() : Connection();
    followText();
    look_.setShown(shown);
    if (shown && selection_) selection_->askAgain();
    if (!shown) positions_.leave();
}

void IssueReader::setCovered(bool covered)
{
    isCovered_ = covered;
    followLook();
}

void IssueReader::followLook()
{
    const bool mayStay = pages_ && !shown_.pages.empty() && pages_->isLook() && !isCovered_ && !pages_->isAtEnd();
    look_.watch(mayStay ? std::optional(pages_->page()) : std::nullopt);
}

void IssueReader::goTo(int page, std::string mark)
{
    if (!mark.empty()) sought_ = Sought{.page = page, .mark = std::move(mark)};
    change([page](ReaderPages &pages) { pages.jumpTo(page); });
}

void IssueReader::showSought()
{
    if (!sought_ || stage_.width <= 0 || !std::ranges::contains(shown_.pages, sought_->page)) return;
    const ReaderPages::Standing now = pages_->standing();
    if (!sought_->stood) sought_->stood = now;
    const ReaderPages::Standing &before = *sought_->stood;
    if (before.view != now.view || before.scroll.top != now.scroll.top || before.scroll.left != now.scroll.left) return sought_.reset();
    const ShownHighlight *const highlight = sought_->mark.empty() ? nullptr : marks_->highlight(sought_->mark);
    const auto place = sought_->mark.empty() ? selection_->firstFindOn(sought_->page)
        : highlight == nullptr || highlight->boxes.empty() ? std::nullopt : std::optional(highlight->boxes.front());
    if (!place) return;
    const Sought sought = *std::exchange(sought_, std::nullopt);
    const StagePoint middle{.x = (place->left + place->right) / 2.0, .y = (place->top + place->bottom) / 2.0};
    const auto column = sought.mark.empty() && !isAsText_ ? columnUnder(words_.text(sought.page), middle) : std::nullopt;
    if (column) pages_->showFind(sought.page, *place, *column);
    else pages_->reveal(sought.page, *place);
}

int IssueReader::chosenPage() const
{
    if (!pages_ || !pages_->isStepping()) return 0;
    return std::ranges::contains(search_.pages(), steppedPage_) ? steppedPage_ : 0;
}

FoundPlaces IssueReader::foundPages(const std::vector<int> &pages) const
{
    const int firstShown = shown_.pages.empty() ? 1 : shown_.pages.front();
    FoundPlaces found{.count = static_cast<int>(pages.size()), .chosen = {}, .nextInSight = static_cast<int>(std::ranges::lower_bound(pages, firstShown) - pages.begin())};
    if (const int chosen = chosenPage(); chosen > 0) found.chosen = static_cast<int>(std::ranges::lower_bound(pages, chosen) - pages.begin());
    return found;
}

Json IssueReader::findStripState() const
{
    if (!pages_) return {};
    const FoundPlaces found = foundPages(search_.pages());
    const std::string count = countText(found.count, "page", "pages");
    return findStrip(found, found.chosen ? std::to_string(*found.chosen + 1) + " of " + count : count);
}

bool IssueReader::stepFind(int step)
{
    const std::vector<int> pages = search_.pages();
    const auto next = findAfter(foundPages(pages), step);
    if (next) goToFind(pages[static_cast<std::size_t>(*next)]);
    return next.has_value();
}

void IssueReader::goToFind(int page)
{
    steppedPage_ = page;
    steppedWords_ = search_.words();
    sought_ = Sought{.page = page};
    ++wakes_;
    change([page](ReaderPages &pages) { pages.goToFind(page); });
}

void IssueReader::readAsText(bool on)
{
    if (!pages_ || (on && !offersText()) || isAsText_ == on) return;
    isAsText_ = on;
    hands_.reset();
    pages_->forgetTurn();
    selection_->clear();
    followView();
    readWords();
    show();
}

void IssueReader::passOver()
{
    const Spread shown = pages_->around().shown;
    if (!isAsText_ || !pages_->cameByTurn() || shown != shown_.pages) return;
    const bool isEmpty = std::ranges::all_of(shown, [this](int page) { return hasNothingToRead(page); });
    if (isEmpty) pages_->turn(pages_->isForward() ? 1 : -1);
}

IssueReader::Pressed IssueReader::pressInText(std::string_view key, const TextEdges &edges)
{
    const auto known = readerKeyOf(key);
    if (!known) return {};
    const auto turn = [this](int step) {
        pages_->turn(step);
        return Pressed{.isTaken = true};
    };
    const auto enlarge = [this](int step) {
        bookViews_.choose(Json::object({{"size", nextBookSize(bookViews_.chosen(), step)}}));
        return Pressed{.isTaken = true};
    };
    const int toRight = pages_->isRightToLeft() ? -1 : 1;
    switch (*known) {
    case ReaderKey::Right: return turn(toRight);
    case ReaderKey::Left: return turn(-toRight);
    case ReaderKey::Down: return {.isTaken = true, .textBy = kArrowStep};
    case ReaderKey::Up: return {.isTaken = true, .textBy = -kArrowStep};
    case ReaderKey::PageDown: return edges.atEnd ? turn(1) : Pressed{.isTaken = true, .textBy = kPageStep};
    case ReaderKey::PageUp: return edges.atStart ? turn(-1) : Pressed{.isTaken = true, .textBy = -kPageStep};
    case ReaderKey::Home:
    case ReaderKey::End: pages_->press(*known); return {.isTaken = true};
    case ReaderKey::ZoomIn: return enlarge(1);
    case ReaderKey::ZoomOut: return enlarge(-1);
    case ReaderKey::ZoomReset: return enlarge(0);
    }
    return {};
}

bool IssueReader::stepOut()
{
    if (isAsText_) readAsText(false);
    else if (pages_->zoomPercent() != 100) pages_->endZoom();
    else return false;
    return true;
}

void IssueReader::offerNote(int page)
{
    offeredPage_ = page;
    show();
}

void IssueReader::overlook(int first, int last)
{
    if (pages_) pictures_.overlook(first, last, pages_->pageCount());
}

void IssueReader::resize(const StageSize &stage, double pixelRatio)
{
    stage_ = stage;
    pixelRatio_ = pixelRatio;
    // Pages in another place by this were not moved by anybody.
    if (sought_) sought_->stood.reset();
    change([&stage](ReaderPages &pages) { pages.resize(stage); });
}

void IssueReader::change(const std::function<void(ReaderPages &pages)> &change)
{
    if (!pages_) return;
    change(*pages_);
    show();
}

void IssueReader::touch(const std::function<void(ReaderHands &hands)> &touch)
{
    if (!pages_) return;
    touch(hands_);
    show();
}

void IssueReader::zoomBy(double factor, const StagePoint &at)
{
    if (!isAsText_) change([factor, &at](ReaderPages &pages) { pages.zoomBy(factor, at); });
}

void IssueReader::select(const std::function<void(ReaderSelection &selection)> &change)
{
    if (selection_) change(*selection_);
    show();
}

IssueReader::Pressed IssueReader::press(std::string_view key, bool selects, const TextEdges &edges)
{
    if (!selection_) return {};
    const auto pressed = [&]() -> Pressed {
        const auto forWords = isForWords() && !isAsText_ ? wordKeyOf(key) : std::nullopt;
        if (forWords && selection_->press(*forWords, selects)) return {.isTaken = true};
        // A key that selects never turns a page.
        if (selects) return {};
        if (key == "escape") return {.isTaken = stepOut()};
        if (isAsText_) return pressInText(key, edges);
        const auto forPages = readerKeyOf(key);
        if (forPages) pages_->press(*forPages);
        return {.isTaken = forPages.has_value()};
    }();
    show();
    return pressed;
}

void IssueReader::retryPage(int page)
{
    pictures_.retry({page});
}

void IssueReader::retryShown()
{
    pictures_.retry(shown_.pages);
}

void IssueReader::find(std::string_view words)
{
    if (!isForWords()) return;
    search_.find(words);
    if (pages_ && search_.words() != steppedWords_) pages_->endFindRun();
    if (selection_ && !search_.words().empty()) selection_->askAgain();
}

Json IssueReader::searchState() const
{
    if (!pages_) return Json::object();
    Json state = search_.state(hasText(), shown_.pages, chosenPage());
    if (!isForWords()) state.set("message", "");
    return state;
}

std::vector<int> IssueReader::pagesToSharpen(const Spread &shown) const
{
    std::vector<int> pages;
    const auto sideBySide = pages_->isScrolled() ? 1.0 : static_cast<double>(shown.size());
    if (pages_->place(shown, 0).width / sideBySide * pixelRatio_ > kUsualPageWidth) pages = shown;
    // A page of a comic is a picture already, and the server draws it no wider than it is.
    if (kind() == IssueKind::Comic) std::erase_if(pages, [this](int page) { return pages_->widthOf(page) <= kUsualPageWidth; });
    return pages;
}

void IssueReader::show()
{
    if (!pages_) return changed();
    // How many pages stand side by side is known with the size of the stage.
    if (stage_.width > 0 && stage_.height > 0) {
        passOver();
        const Spread shown = pages_->around().shown;
        PagePictures::Shown wanted{
            .pages = shown, .pageCount = pages_->pageCount(), .forward = pages_->isForward(), .large = pagesToSharpen(shown)};
        if (wanted != shown_) {
            shown_ = std::move(wanted);
            pictures_.show(shown_);
            readTexts(shown);
            readWords();
            searchChanged();
            current_ = 0;
        }
        const bool isOther = current_ != pages_->page() || isPaired_ != pages_->showsTwoPages() || isShifted_ != pages_->isShifted();
        current_ = pages_->page();
        isPaired_ = pages_->showsTwoPages();
        isShifted_ = pages_->isShifted();
        if (isOther) overviewChanged();
        const int page = pages_->readPage();
        // An issue of one page has nowhere to turn.
        const bool isRead = !pages_->isLook() && page == pages_->pageCount();
        if (page != stood_ && (pages_->hasTurned() || isRead)) {
            stood_ = page;
            positions_.stand(positionPath(), Json::object({{"page", page}}));
        }
        if (std::exchange(wasAtEnd_, pages_->isAtEnd()) != pages_->isAtEnd() && pages_->isAtEnd()) ++wakes_;
        if (offeredPage_ > 0 && (!std::ranges::contains(shown, offeredPage_) || !marks_->isBookmarked(offeredPage_))) offeredPage_ = 0;
        followLook();
        showSought();
        if (Json strip = findStripState(); strip != toldStrip_) {
            toldStrip_ = std::move(strip);
            searchChanged();
        }
    }
    changed();
}

void IssueReader::readTexts(const Spread &shown)
{
    std::erase_if(texts_, [&shown](const auto &text) { return !std::ranges::contains(shown, text.first); });
    if (!hasText()) return;
    for (const int page : shown) readText(page);
}

void IssueReader::readText(int page)
{
    if (!texts_.try_emplace(page).second) return;
    // Without its words a page is still a picture, so a failure is not worth a word.
    api_.send(getRequest("/api/reading/issues/" + percentEncoded(issueId_) + "/pages/" + std::to_string(page) + "/text"),
              scope_.callback([this, page](const ApiAnswer &answer) {
        const auto text = texts_.find(page);
        if (!answer.ok() || text == texts_.end()) return;
        text->second = answer.json()["data"]["text"].string();
        if (text->second.empty()) texts_.erase(text);
        else changed();
    }));
}

void IssueReader::readWords()
{
    if (!selection_) return;
    std::vector<int> pages = shown_.pages;
    // The words of a page follow its picture, which the text does not need.
    if (!isAsText_) std::erase_if(pages, [this](int page) { return !pictures_.state(page).usual; });
    if (!hasText()) pages.clear();
    words_.show(pages, search_.words());
    paragraphs_.clear();
    selection_->follow(search_.words());
}

Json IssueReader::sheet(const Spread &spread, int side) const
{
    const SheetPlace place = pages_->place(spread, side);
    const bool isPairLost = spread.size() > 1 && std::ranges::none_of(spread, [this](int page) { return pictures_.state(page).failure.empty(); });
    Json pages = Json::array();
    std::string key;
    const int chosen = side == 0 ? chosenPage() : 0;
    for (const int page : spread) {
        const PagePicture picture = pictures_.state(page);
        const double left = place.width * pages_->leftOf(spread, page);
        const auto text = texts_.find(page);
        Json noted = marks_->noted(page);
        // A page alone leaves its bookmark to the button in the upper bar, until there is a note to open.
        const bool hasButton = side == 0 && !pages_->isScrolled() && !isAsText_ && (spread.size() > 1 || !noted.isNull());
        Json drawn = Json::object({
            {"page", page},
            {"bookmarked", marks_->isBookmarked(page)},
            {"label", pageLabel(page, marks_->isBookmarked(page))},
            {"bookmarkLabel", noted.isNull() ? bookmarkLabel(page, marks_->isBookmarked(page)) : "Edit the note of page " + std::to_string(page)},
            {"noted", std::move(noted)},
            {"ribbonButton", hasButton},
            {"findsChosen", chosen == page},
            {"left", left},
            {"width", place.width * pages_->shareOf(spread, page)},
            {"ribbonAtLeft", spread.size() > 1 && left == 0},
            {"picture", picture.usual ? kUsualPageWidth : 0},
            {"sharpPicture", picture.large ? kLargePageWidth : 0},
            {"smallPicture", picture.small ? kSmallPageWidth : 0},
            {"waitingText", picture.waitsLong ? "Drawing page " + std::to_string(page) + "…" : std::string()},
            {"text", side == 0 && text != texts_.end() ? text->second : std::string()},
        });
        tellProblem(drawn, isPairLost ? std::string() : picture.failure, {page});
        selection_->describePage(drawn, side == 0);
        pages.append(std::move(drawn));
        key += (key.empty() ? "" : "-") + std::to_string(page);
    }
    Json sheet = Json::object({
        {"key", key},
        {"side", side},
        {"offset", pages_->offsetOf(side)},
        {"left", place.left},
        {"top", place.top},
        {"width", place.width},
        {"height", place.height},
        {"pages", std::move(pages)},
    });
    tellProblem(sheet, isPairLost ? pictures_.state(spread.front()).failure : std::string(), spread);
    return sheet;
}

Json IssueReader::sheets(const ReaderPages::Around &around) const
{
    Json sheets = Json::array();
    if (stage_.width <= 0 || stage_.height <= 0) return sheets;
    if (!pages_->isScrolled()) {
        if (!around.before.empty()) sheets.append(sheet(around.before, -1));
        sheets.append(sheet(around.shown, 0));
        if (!around.after.empty()) sheets.append(sheet(around.after, 1));
        return sheets;
    }
    const int first = std::max(1, around.shown.front() - kDrawnBeside);
    const int last = std::min(pages_->pageCount(), around.shown.back() + kDrawnBeside);
    for (int page = first; page <= last; ++page) sheets.append(sheet({page}, page < around.shown.front() ? -1 : page > around.shown.back() ? 1 : 0));
    return sheets;
}

const std::vector<Paragraph> &IssueReader::paragraphsOn(int page) const
{
    const auto known = paragraphs_.find(page);
    return known != paragraphs_.end() ? known->second : paragraphs_.emplace(page, paragraphsOf(words_.text(page), pages_->aspectOf(page))).first->second;
}

Json IssueReader::textPages(const Spread &shown) const
{
    Json pages = Json::array();
    for (const int page : shown) {
        const PageWords::State state = words_.state(page);
        Json paragraphs = Json::array();
        bool hasFinds = false;
        for (const Paragraph &paragraph : paragraphsOn(page)) {
            Json pieces = Json::array();
            for (const TextPiece &piece : paragraph.pieces) {
                pieces.append(Json::object({{"text", piece.text}, {"match", piece.match > 0}}));
                hasFinds = hasFinds || piece.match > 0;
            }
            paragraphs.append(Json::object({{"headline", paragraph.isHeadline}, {"pieces", std::move(pieces)}}));
        }
        const char *const message = state == PageWords::State::Ready ? "" : state == PageWords::State::Failed ? "The words of this page could not be read." : "Loading the words…";
        pages.append(Json::object({{"page", page}, {"title", "Page " + std::to_string(page)}, {"paragraphs", std::move(paragraphs)},
                                   {"findsChosen", hasFinds && chosenPage() == page}, {"message", message}}));
    }
    const bool isEmpty = std::ranges::all_of(shown, [this](int page) { return hasNothingToRead(page); });
    return Json::object({
        {"size", textPixels(bookViews_.chosen())},
        {"sizeHeading", bookViewHeadings(bookViews_.chosen())["size"]},
        {"sizeSteps", bookSizeSteps(bookViews_.chosen())},
        {"pages", std::move(pages)},
        {"message", !isEmpty ? "" : shown.size() > 1 ? "These pages have no words." : "This page has no words."},
    });
}

Json IssueReader::turnState(bool atRight, const ReaderPages::Around &around) const
{
    const bool goesOn = atRight != pages_->isRightToLeft();
    return Json::object({
        {"step", goesOn ? 1 : -1},
        {"label", goesOn ? "Next page" : "Previous page"},
        {"possible", !(goesOn ? around.after : around.before).empty()},
    });
}

Json IssueReader::marksState(bool namesKey) const
{
    Json state = marks_->state(shown_.pages, pageCount(), pages_ ? noMarksYet(isForWords(), namesKey) : std::string());
    for (Json &row : state.member("rows").mutableItems()) {
        const int page = intOf(row["openPage"]);
        row.set("showsPage", pages_ && saysNothing(row));
        if (!row["showsPage"].boolean()) continue;
        row.set("aspect", pages_->aspectOf(page));
        tellSmallPicture(row, pictures_, page);
    }
    return state;
}

void IssueReader::seeMarks(int first, int last)
{
    firstMark_ = first;
    lastMark_ = last;
    pictureMarks();
}

void IssueReader::pictureMarks()
{
    std::vector<int> pages;
    const Json::Array &marks = marks_->all();
    const int count = static_cast<int>(marks.size());
    const auto add = [&](int row) {
        if (row < 0 || row >= count) return;
        const Json &mark = marks[static_cast<std::size_t>(row)];
        if (saysNothing(mark)) pages.push_back(std::min(intOf(mark["page"]), pageCount()));
    };
    if (pages_ && lastMark_ >= firstMark_) {
        for (int row = firstMark_; row <= std::min(lastMark_, count); ++row) add(row);
        for (int beside = 1; beside <= kMarksNearSight; ++beside) {
            add(lastMark_ + beside);
            add(firstMark_ - beside);
        }
    }
    pictures_.showMarked(std::move(pages));
}

Spread IssueReader::spreadOfStep(int step) const
{
    const std::vector<Spread> steps = pages_->spreads();
    return steps[static_cast<std::size_t>(std::clamp(step, 1, static_cast<int>(steps.size())) - 1)];
}

Json IssueReader::nameOfStep(int step) const
{
    const Spread named = spreadOfStep(step);
    return Json::object({{"page", named.front()}, {"pageText", spreadNumbers(named)}, {"shownText", spreadName(named, pages_->pageCount())}});
}

std::string IssueReader::marksText() const
{
    return marks_->asText(issue_["fullName"].string());
}

std::string IssueReader::shownText(const Spread &shown) const
{
    const std::string name = spreadName(shown, pages_->pageCount());
    Spread marked = shown;
    std::erase_if(marked, [this](int page) { return !marks_->isBookmarked(page); });
    if (marked.empty()) return name;
    if (marked.size() == shown.size()) return name + (shown.size() > 1 ? ", both bookmarked" : ", bookmarked");
    return name + ", page " + std::to_string(marked.front()) + " bookmarked";
}

Json IssueReader::bookmarkState() const
{
    const int page = pages_->page();
    const bool isSet = marks_->isBookmarked(page);
    return Json::object({
        {"page", page},
        {"set", isSet},
        {"note", marks_->bookmark(page)["note"].string()},
        {"label", bookmarkLabel(page, isSet)},
        {"pending", marks_->isPending(page)},
    });
}

Json IssueReader::titleEnd() const
{
    if (!pages_->isAtEnd() || !issue_["next"].isNull()) return {};
    return Json::object({{"text", "This is the newest issue."}, {"label", "All issues"}, {"publicationId", issue_["publication"]["publicId"]}});
}

Json IssueReader::scrollState() const
{
    if (!pages_->isScrolled()) return {};
    const ReaderPages::ScrollPlace &place = pages_->scroll();
    return Json::object({{"width", std::max(stage_.width, pages_->strip().width)}, {"height", pages_->strip().height}, {"top", place.top}, {"left", place.left},
                         {"orders", place.orders}});
}

Json IssueReader::noteOffer() const
{
    if (offeredPage_ == 0) return {};
    const std::string note = marks_->bookmark(offeredPage_)["note"].string();
    return Json::object({{"page", offeredPage_}, {"label", note.empty() ? "Add a note" : "Edit the note"}, {"rest", kNoteOfferRest.count()}});
}

Json IssueReader::neighbour(const char *which, const char *words) const
{
    const Json &issue = issue_[which];
    if (issue.isNull()) return {};
    const std::string name = issueLabel(issue_["publication"]["title"].string(), issueKindOf(issue["kind"].string()),
                                        readDesignation(issue["designation"]), opening_.words).name;
    return Json::object({{"issueId", issue["publicId"]}, {"name", name}, {"label", std::string(words) + ": " + name}});
}

Json IssueReader::overview() const
{
    const bool isPaired = pages_ && pages_->showsTwoPages();
    std::vector<int> places;
    if (isPaired) places = spreadPlaces(pages_->spreads());
    else for (int page = 1; page <= pageCount(); ++page) places.push_back(page);
    Json pages = Json::array();
    for (std::size_t at = 0; at < places.size(); ++at) {
        const int page = places[at];
        if (page == 0) {
            const int beside = places[at % 2 == 0 ? at + 1 : at - 1];
            pages.append(Json::object({{"key", "beside-" + std::to_string(beside)}, {"page", 0}}));
            continue;
        }
        const bool isBookmarked = marks_->isBookmarked(page);
        Json row = Json::object({
            {"key", std::to_string(page)},
            {"page", page},
            {"number", std::to_string(page)},
            {"aspect", pages_->aspectOf(page)},
            {"shown", std::ranges::contains(shown_.pages, page)},
            {"bookmarked", isBookmarked},
            {"hasNote", isBookmarked && !saysNothing(marks_->bookmark(page))},
            {"label", pageLabel(page, isBookmarked)},
        });
        tellSmallPicture(row, pictures_, page);
        pages.append(std::move(row));
    }
    return Json::object({
        {"loading", !pages_},
        {"current", pages_ ? pages_->page() : 0},
        {"rightToLeft", pages_ && pages_->isRightToLeft()},
        {"paired", isPaired},
        {"pages", std::move(pages)},
    });
}

Json IssueReader::state() const
{
    Json state = Json::object({
        {"status", reading_ && issue_.isNull() && !failure_ ? "opening" : failure_ ? "failed" : pages_ ? "reading" : "unreadable"},
        {"issue", issue_},
        {"busy", reading_},
        {"message", failure_ ? failure_->message : std::string()},
        {"mayRetry", failure_ ? failure_->status != 404 : !pages_ && mayComeBack(issue_["state"].string())},
        {"taps", taps_},
        {"controlsRest", kControlsRest.count()},
    });
    ReaderView view = views_.chosen();
    view.layout = layout();
    state = merged(std::move(state), toJson(view));
    state.set("viewChoices", readerViewChoices(opening_.scrolls));
    state.set("viewHeadings", readerViewHeadings());
    if (offersDirection()) state.member("viewChoices").set("direction", directionChoices());
    state.set("direction", nameOf(direction()));
    state.set("rightToLeft", direction() == ReadingDirection::RightToLeft);
    state.set("offersSearch", isForWords());
    state.set("noteLimit", kLongestNote);
    state.set("highlightColors", highlightColors());
    if (!failure_ && !issue_.isNull() && !pages_) state.set("message", issue_["problemText"].maybeString().value_or("This issue has no pages."));
    if (!pages_) return state;
    const ReaderPages::Around around = pages_->around();
    state.set("pageCount", pages_->pageCount());
    state.set("page", pages_->page());
    // Of pages that scroll the one in the middle is named.
    const Spread named = pages_->isScrolled() ? Spread{pages_->page()} : around.shown;
    state.set("pageText", spreadNumbers(named));
    state.set("shownText", shownText(named));
    const std::vector<Spread> steps = pages_->spreads();
    const auto step = std::ranges::find_if(steps, [this](const Spread &one) { return std::ranges::contains(one, pages_->page()); });
    state.set("step", step - steps.begin() + 1);
    state.set("stepCount", std::ssize(steps));
    state.set("bookmark", bookmarkState());
    const auto message = [](const ReaderSelection::Message &said) { return Json::object({{"count", said.count}, {"text", said.text}}); };
    state.set("selection", selection_->state());
    state.set("wordCursor", selection_->hasCursor());
    state.set("barAsked", selection_->barAsked());
    state.set("spoken", message(selection_->spoken()));
    state.set("notice", message(selection_->notice()));
    const int back = pages_->returnPage();
    state.set("returnPage", back);
    state.set("returnLabel", back > 0 ? "Back to page " + std::to_string(back) : std::string());
    const bool isAtEnd = pages_->isAtEnd();
    state.set("nextIssue", isAtEnd ? neighbour("next", "Next issue") : Json());
    state.set("previousIssue", around.before.empty() ? neighbour("previous", "Previous issue") : Json());
    state.set("titleEnd", titleEnd());
    state.set("before", !around.before.empty());
    state.set("after", !around.after.empty());
    state.set("leftTurn", turnState(false, around));
    state.set("rightTurn", turnState(true, around));
    state.set("turned", pages_->hasTurned());
    state.set("fitsWidth", pages_->fit() == PageFit::Width);
    state.set("shifted", pages_->isShifted());
    state.set("twoPages", pages_->showsTwoPages());
    state.set("zoom", pages_->view().zoom);
    const std::string zoomed = pages_->zoomPercent() == 100 ? std::string() : std::to_string(pages_->zoomPercent()) + "\u00a0%";
    state.set("zoomText", zoomed);
    if (!zoomed.empty()) state.member("viewHeadings").set("fit", "Size, " + zoomed);
    // Pages that scroll have one size, and text has its own.
    if (layout() == PageLayout::Scroll || isAsText_) state.member("viewChoices").remove("fit");
    state.set("offersText", offersText());
    state.set("text", isAsText_ ? textPages(around.shown) : Json());
    state.set("findStrip", findStripState());
    state.set("noteOffer", noteOffer());
    state.set("placeProblem", positions_.isLost(positionPath()) ? kPlaceNotSaved : "");
    state.set("wakes", wakes_);
    state.set("scroll", scrollState());
    state.set("movable", pages_->room().any());
    state.set("settles", pages_->settles());
    state.set("sheets", sheets(around));
    return state;
}

} // namespace baander::client
