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

/** What stands in the place of a page that has no picture. */
std::string pageProblem(const std::string &failure)
{
    if (failure.empty()) return {};
    const std::string problem = issueProblem(failure);
    return problem.empty() ? "This page could not be loaded." : problem;
}

bool mayRetryPage(const std::string &failure)
{
    return !failure.empty() && (issueProblem(failure).empty() || mayComeBack(failure));
}

} // namespace

IssueReader::IssueReader(Loop &loop, ApiClient &api, ReadingPositions &positions, std::string issueId, std::optional<int> askedPage, DateWords words)
    : loop_(loop)
    , api_(api)
    , positions_(positions)
    , issueId_(std::move(issueId))
    , askedPage_(askedPage)
    , words_(std::move(words))
    , pictures_(loop, api, issueId_)
    , hands_(loop, [this]() -> ReaderPages & { return *pages_; })
    , search_(loop, api, issueId_)
{
    scope_.connect(pictures_.changed, [this] { changed(); });
    scope_.connect(search_.changed, [this] { searchChanged(); });
    scope_.connect(hands_.tapped, [this] {
        ++taps_;
        changed();
    });
    read();
}

IssueReader::~IssueReader()
{
    positions_.leave();
}

void IssueReader::read()
{
    reading_ = true;
    api_.send(getRequest("/api/reading/issues/" + percentEncoded(issueId_)), scope_.callback([this](const ApiAnswer &answer) { opened(answer); }));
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
    failure_.reset();
    issue_ = {};
    if (!answer.ok()) {
        failure_ = withFallback(failureOf(answer, loop_.wallNow()), kNotLoaded);
        if (failure_->status == 404) failure_->message = "This issue is not in your libraries.";
        return changed();
    }
    issue_ = answer.json()["data"];
    describeIssue(issue_, words_);
    std::vector<PageSize> sizes = readPageSizes(issue_["pageSizes"]);
    const int pageCount = issue_["state"].string() == "readable" ? static_cast<int>(issue_["pageCount"].integer(static_cast<std::int64_t>(sizes.size()))) : 0;
    if (pageCount <= 0) return changed();
    pages_.emplace(pageCount, std::move(sizes), askedPage_ ? askedPage_ : maybeInt(issue_["reading"]["page"]));
    pages_->resize(stage_);
    searchChanged();
    show();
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

void IssueReader::retryPage(int page)
{
    pictures_.retry(page);
}

void IssueReader::find(std::string_view words)
{
    search_.find(words);
}

Json IssueReader::searchState() const
{
    return pages_ ? search_.state(issue_["hasText"].boolean(), shown_.pages) : Json::object();
}

bool IssueReader::needsLargePictures(const Spread &shown) const
{
    return pages_->place(shown, 0).width / static_cast<double>(shown.size()) * pixelRatio_ > kUsualPageWidth;
}

void IssueReader::show()
{
    // How many pages stand side by side is known with the size of the stage.
    if (stage_.width > 0 && stage_.height > 0) {
        const Spread shown = pages_->around().shown;
        PagePictures::Shown wanted{
            .pages = shown, .pageCount = pages_->pageCount(), .forward = pages_->isForward(), .large = needsLargePictures(shown)};
        if (wanted != shown_) {
            shown_ = std::move(wanted);
            pictures_.show(shown_);
            readTexts(shown);
            searchChanged();
        }
        const int page = pages_->readPage();
        const bool isRead = !askedPage_ && page == pages_->pageCount();
        if (page != stood_ && (pages_->hasTurned() || isRead)) {
            stood_ = page;
            positions_.stand(issueId_, page);
        }
    }
    changed();
}

void IssueReader::readTexts(const Spread &shown)
{
    std::erase_if(texts_, [&shown](const auto &text) { return !std::ranges::contains(shown, text.first); });
    if (!issue_["hasText"].boolean()) return;
    for (const int page : shown) {
        if (!texts_.try_emplace(page).second) continue;
        // Without its words a page is still a picture, so a failure is not worth a word.
        api_.send(getRequest("/api/reading/issues/" + percentEncoded(issueId_) + "/pages/" + std::to_string(page) + "/text"),
                  scope_.callback([this, page](const ApiAnswer &answer) {
            const auto text = texts_.find(page);
            if (!answer.ok() || text == texts_.end()) return;
            text->second = answer.json()["data"]["text"].string();
            changed();
        }));
    }
}

Json IssueReader::sheet(const Spread &spread, int side) const
{
    const SheetPlace place = pages_->place(spread, side);
    Json pages = Json::array();
    std::string key;
    double left = 0;
    for (const int page : spread) {
        const PagePicture picture = pictures_.state(page);
        const double width = place.width * pages_->shareOf(spread, page);
        const auto text = texts_.find(page);
        pages.append(Json::object({
            {"page", page},
            {"left", left},
            {"width", width},
            {"picture", picture.usual ? kUsualPageWidth : 0},
            {"sharpPicture", picture.large ? kLargePageWidth : 0},
            {"problemText", pageProblem(picture.failure)},
            {"mayRetry", mayRetryPage(picture.failure)},
            {"text", side == 0 && text != texts_.end() ? text->second : std::string()},
        }));
        key += (key.empty() ? "" : "-") + std::to_string(page);
        left += width;
    }
    return Json::object({
        {"key", key},
        {"side", side},
        {"offset", side * (stage_.width + kSheetGap) + pages_->swipe()},
        {"left", place.left},
        {"top", place.top},
        {"width", place.width},
        {"height", place.height},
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
    if (!failure_ && !issue_.isNull() && !pages_) state.set("message", issue_["problemText"].maybeString().value_or("This issue has no pages."));
    if (!pages_) return state;
    const ReaderPages::Around around = pages_->around();
    state.set("pageCount", pages_->pageCount());
    state.set("page", pages_->page());
    state.set("shownText", spreadName(around.shown, pages_->pageCount()));
    state.set("before", !around.before.empty());
    state.set("after", !around.after.empty());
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
