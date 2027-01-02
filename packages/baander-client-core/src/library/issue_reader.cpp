#include "baander/client/library/issue_reader.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/url.h"
#include "baander/client/library/reading.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

constexpr const char *kNotLoaded = "The issue could not be loaded.";
/** The controls of the reader go away after this time without input. */
constexpr milliseconds kControlsRest{3000};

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

} // namespace

IssueReader::IssueReader(Loop &loop, ApiClient &api, LiveUpdates &live, ReadingPositions &positions, ReaderViews &views, std::shared_ptr<PageMarks> marks,
                         Opening opening)
    : loop_(loop)
    , api_(api)
    , positions_(positions)
    , views_(views)
    , marks_(std::move(marks))
    , issueId_(marks_->issueId())
    , opening_(std::move(opening))
    , pictures_(loop, api, issueId_)
    , words_(loop, api, issueId_)
    , hands_(loop, [this]() -> ReaderPages & { return *pages_; }, [this]() -> HandsOnWords * { return selection_ && isForWords() ? &*selection_ : nullptr; })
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
        // Words that were recognized later are in the text of their page too.
        for (const int page : shown_.pages) {
            if (!words_.text(page).words.empty()) readText(page);
        }
        select([this](ReaderSelection &selection) { selection.follow(search_.words()); });
    });
    scope_.connect(pictures_.smallChanged, [this] { overviewChanged(); });
    scope_.connect(marks_->changed, [this] {
        select([this](ReaderSelection &selection) { selection.follow(search_.words()); });
        overviewChanged();
    });
    scope_.connect(views_.changed, [this] {
        followView();
        show();
        overviewChanged();
    });
    scope_.connect(search_.changed, [this] {
        readWords();
        searchChanged();
        changed();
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
    selection_.emplace(*pages_, words_, *marks_, hasText());
    scope_.connect(selection_->changed, [this] { show(); });
    followView();
    pages_->resize(stage_);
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

void IssueReader::followView()
{
    if (!pages_) return;
    const ReaderView &view = views_.chosen();
    pages_->setLayout(view.layout);
    pages_->setFit(view.fit);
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
    const bool isLook = pages_ && !shown_.pages.empty() && !pages_->hasTurned() && (opening_.page || pages_->returnPage() > 0);
    const bool mayStay = isLook && !isCovered_ && shown_.pages.back() != pages_->pageCount();
    look_.watch(mayStay ? std::optional(shown_.pages.front()) : std::nullopt);
}

void IssueReader::overlook(int first, int last)
{
    if (pages_) pictures_.overlook(first, last, pages_->pageCount());
}

void IssueReader::resize(const StageSize &stage, double pixelRatio)
{
    stage_ = stage;
    pixelRatio_ = pixelRatio;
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

void IssueReader::select(const std::function<void(ReaderSelection &selection)> &change)
{
    if (selection_) change(*selection_);
    show();
}

bool IssueReader::press(std::string_view key, bool selects)
{
    if (!selection_) return false;
    const auto forWords = isForWords() ? wordKeyOf(key) : std::nullopt;
    const auto forPages = readerKeyOf(key);
    const bool isTaken = forWords && selection_->press(*forWords, selects);
    // A key that selects never turns a page.
    if (!isTaken && forPages && !selects) pages_->press(*forPages);
    show();
    return isTaken || (forPages && !selects);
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
    if (selection_ && !search_.words().empty()) selection_->askAgain();
}

Json IssueReader::searchState() const
{
    if (!pages_) return Json::object();
    Json state = search_.state(hasText(), shown_.pages);
    if (!isForWords()) state.set("message", "");
    return state;
}

std::vector<int> IssueReader::pagesToSharpen(const Spread &shown) const
{
    std::vector<int> pages;
    if (pages_->place(shown, 0).width / static_cast<double>(shown.size()) * pixelRatio_ > kUsualPageWidth) pages = shown;
    // A page of a comic is a picture already, and the server draws it no wider than it is.
    if (kind() == IssueKind::Comic) std::erase_if(pages, [this](int page) { return pages_->widthOf(page) <= kUsualPageWidth; });
    return pages;
}

void IssueReader::show()
{
    if (!pages_) return changed();
    // How many pages stand side by side is known with the size of the stage.
    if (stage_.width > 0 && stage_.height > 0) {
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
        if (std::exchange(current_, pages_->page()) != pages_->page()) overviewChanged();
        const int page = pages_->readPage();
        const bool isRead = !opening_.page && pages_->returnPage() == 0 && page == pages_->pageCount();
        if (page != stood_ && (pages_->hasTurned() || isRead)) {
            stood_ = page;
            positions_.stand(positionPath(), Json::object({{"page", page}}));
        }
        followLook();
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
    std::erase_if(pages, [this](int page) { return !pictures_.state(page).usual; });
    if (!hasText()) pages.clear();
    words_.show(pages, search_.words());
    selection_->follow(search_.words());
}

Json IssueReader::sheet(const Spread &spread, int side) const
{
    const SheetPlace place = pages_->place(spread, side);
    const bool isPairLost = spread.size() > 1 && std::ranges::none_of(spread, [this](int page) { return pictures_.state(page).failure.empty(); });
    Json pages = Json::array();
    std::string key;
    for (const int page : spread) {
        const PagePicture picture = pictures_.state(page);
        const double left = place.width * pages_->leftOf(spread, page);
        const auto text = texts_.find(page);
        Json drawn = Json::object({
            {"page", page},
            {"bookmarked", marks_->isBookmarked(page)},
            {"label", pageLabel(page, marks_->isBookmarked(page))},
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

Json IssueReader::turnState(bool atRight, const ReaderPages::Around &around) const
{
    const bool goesOn = atRight != pages_->isRightToLeft();
    return Json::object({
        {"step", goesOn ? 1 : -1},
        {"label", goesOn ? "Next page" : "Previous page"},
        {"possible", !(goesOn ? around.after : around.before).empty()},
    });
}

std::string IssueReader::noMarksText() const
{
    return pages_ ? baander::client::noMarksText(kind()) : std::string();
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
        {"label", (isSet ? "Remove the bookmark of page " : "Bookmark page ") + std::to_string(page)},
        {"pending", marks_->isPending(page)},
    });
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
    Json pages = Json::array();
    for (int page = 1; page <= pageCount(); ++page) {
        const bool isBookmarked = marks_->isBookmarked(page);
        pages.append(Json::object({
            {"key", std::to_string(page)},
            {"page", page},
            {"number", std::to_string(page)},
            {"aspect", pages_->aspectOf(page)},
            {"shown", std::ranges::contains(shown_.pages, page)},
            {"bookmarked", isBookmarked},
            {"label", pageLabel(page, isBookmarked)},
            {"picture", pictures_.picture(page, kSmallPageWidth) != nullptr ? kSmallPageWidth : 0},
            {"failed", pictures_.hasFailedSmall(page)},
        }));
    }
    return Json::object({
        {"loading", !pages_},
        {"current", pages_ ? pages_->page() : 0},
        {"rightToLeft", pages_ && pages_->isRightToLeft()},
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
    state = merged(std::move(state), toJson(views_.chosen()));
    state.set("viewChoices", readerViewChoices());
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
    state.set("shownText", shownText(around.shown));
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
    state.set("nextIssue", around.after.empty() ? neighbour("next", "Next issue") : Json());
    state.set("previousIssue", around.before.empty() ? neighbour("previous", "Previous issue") : Json());
    state.set("before", !around.before.empty());
    state.set("after", !around.after.empty());
    state.set("leftTurn", turnState(false, around));
    state.set("rightTurn", turnState(true, around));
    state.set("turned", pages_->hasTurned());
    state.set("fitsWidth", pages_->fit() == PageFit::Width);
    state.set("shifted", pages_->isShifted());
    state.set("twoPages", pages_->showsTwoPages());
    state.set("zoom", pages_->view().zoom);
    state.set("movable", pages_->room().any());
    state.set("settles", pages_->settles());
    Json sheets = Json::array();
    if (stage_.width > 0 && stage_.height > 0) {
        if (!around.before.empty()) sheets.append(sheet(around.before, -1));
        sheets.append(sheet(around.shown, 0));
        if (!around.after.empty()) sheets.append(sheet(around.after, 1));
    }
    state.set("sheets", std::move(sheets));
    return state;
}

} // namespace baander::client
