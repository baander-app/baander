#include "baander/client/library/reader_view.h"

#include "baander/client/library/choices.h"
#include "baander/client/library/papers.h"

#include <array>
#include <string_view>
#include <utility>

namespace baander::client {

namespace {

constexpr auto kLayouts = std::to_array<Choice<PageLayout>>({
    {PageLayout::Automatic, "automatic", "Two where they fit"},
    {PageLayout::One, "one", "One page"},
    {PageLayout::Two, "two", "Two pages"},
    {PageLayout::Scroll, "scroll", "Scroll"},
});
constexpr auto kFits = std::to_array<Choice<PageFit>>({
    {PageFit::Page, "page", "Fit page"},
    {PageFit::Width, "width", "Fit width"},
});
constexpr auto kOrders = std::to_array<Choice<bool>>({
    {false, "newest", "Newest first"},
    {true, "oldest", "Oldest first"},
});
constexpr auto kDirections = std::to_array<Choice<ReadingDirection>>({
    {ReadingDirection::LeftToRight, "leftToRight", "Left to right"},
    {ReadingDirection::RightToLeft, "rightToLeft", "Right to left"},
});
constexpr auto kTabs = std::to_array<Choice<ReaderTab>>({
    {ReaderTab::Pages, "pages", "Pages"},
    {ReaderTab::Bookmarks, "bookmarks", "Bookmarks"},
});

std::optional<ReaderView> withChanges(ReaderView view, const Json &given)
{
    const bool isOffered = take(view.layout, kLayouts, given["layout"]) && take(view.fit, kFits, given["fit"])
        && take(view.paper, kPapers, given["paper"]) && take(view.panel, kTabs, given["panel"]);
    return isOffered ? std::optional(view) : std::nullopt;
}

std::optional<IssueView> withChanges(IssueView view, const Json &given)
{
    if (!given["unread"].isNull() && !given["unread"].isBool()) return std::nullopt;
    view.onlyUnread = given["unread"].boolean(view.onlyUnread);
    bool &order = issueKindOf(given["kind"].string()) == IssueKind::Comic ? view.oldestComicsFirst : view.oldestFirst;
    return take(order, kOrders, given["order"]) ? std::optional(view) : std::nullopt;
}

/** What is stored of it. */
Json toJson(const IssueView &view)
{
    return Json::object({
        {"order", nameOf(kOrders, view.oldestFirst)}, {"comicOrder", nameOf(kOrders, view.oldestComicsFirst)}, {"unread", view.onlyUnread}});
}

IssueView storedIssueView(const Json &kept)
{
    const Json comics = Json::object({{"kind", nameOf(IssueKind::Comic)}, {"order", kept["comicOrder"]}});
    const IssueView view = withChanges(IssueView(), kept).value_or(IssueView());
    return withChanges(view, comics).value_or(view);
}

} // namespace

Json toJson(const ReaderView &view)
{
    return Json::object({
        {"layout", nameOf(kLayouts, view.layout)},
        {"fit", nameOf(kFits, view.fit)},
        {"paper", nameOf(kPapers, view.paper)},
        {"panel", nameOf(kTabs, view.panel)},
    });
}

Json readerViewChoices(bool scrolls)
{
    Json layouts = entries(kLayouts);
    if (!scrolls) layouts.mutableItems().pop_back();
    Json papers = entries(kPapers);
    for (Json &paper : papers.mutableItems()) {
        // A page is one picture, and its photos are a part of that.
        if (paper["value"].string() == nameOf(kPapers, ReaderPaper::Inverted)) paper.set("label", "Inverted, photos too");
    }
    return Json::object({{"layout", std::move(layouts)}, {"fit", entries(kFits)}, {"paper", std::move(papers)}});
}

const Json &readerViewHeadings()
{
    static const Json headings = Json::object({{"layout", "Pages"}, {"direction", "Reading direction of this title"}, {"fit", "Size"}, {"paper", "Paper"}});
    return headings;
}

const char *nameOf(ReadingDirection direction)
{
    return nameOf(kDirections, direction);
}

std::optional<ReadingDirection> readingDirectionOf(std::string_view name)
{
    return valueOf(kDirections, name);
}

ReadingDirection directionOf(const Json &publication)
{
    return publication["rightToLeft"].boolean() ? ReadingDirection::RightToLeft : ReadingDirection::LeftToRight;
}

const Json &directionChoices()
{
    static const Json choices = entries(kDirections);
    return choices;
}

Json describedIssueView(const IssueView &view, IssueKind kind)
{
    static const Json choices = entries(kOrders);
    return Json::object({
        {"order", nameOf(kOrders, kind == IssueKind::Comic ? view.oldestComicsFirst : view.oldestFirst)},
        {"unread", view.onlyUnread},
        {"orderChoices", choices},
        {"unreadLabel", "Unread only"},
    });
}

void ReaderViews::follow()
{
    const auto kept = entry_.another();
    if (!kept) return;
    view_ = withChanges(ReaderView(), *kept).value_or(ReaderView());
    issues_ = storedIssueView((*kept)["issues"]);
    directions_.clear();
    for (const auto &[title, name] : (*kept)["directions"].members()) {
        if (const auto direction = readingDirectionOf(name.string())) directions_.insert_or_assign(title, *direction);
    }
}

void ReaderViews::store()
{
    Json directions = Json::object();
    for (const auto &[title, direction] : directions_) directions.set(title, nameOf(direction));
    entry_.keep(toJson(view_).set("issues", toJson(issues_)).set("directions", std::move(directions)));
    changed();
}

const ReaderView &ReaderViews::chosen()
{
    follow();
    return view_;
}

bool ReaderViews::choose(const Json &given)
{
    const auto view = withChanges(chosen(), given);
    if (!view) return false;
    if (std::exchange(view_, *view) != *view) store();
    return true;
}

const IssueView &ReaderViews::chosenIssues()
{
    follow();
    return issues_;
}

bool ReaderViews::chooseIssues(const Json &given)
{
    const auto view = withChanges(chosenIssues(), given);
    if (!view) return false;
    if (std::exchange(issues_, *view) != *view) store();
    return true;
}

ReadingDirection ReaderViews::directionIn(const std::string &publicationId, ReadingDirection own)
{
    follow();
    const auto chosen = directions_.find(publicationId);
    return chosen == directions_.end() ? own : chosen->second;
}

void ReaderViews::chooseDirection(const std::string &publicationId, ReadingDirection own, ReadingDirection chosen)
{
    follow();
    std::map<std::string, ReadingDirection> directions = directions_;
    if (chosen == own) directions.erase(publicationId);
    else directions.insert_or_assign(publicationId, chosen);
    if (std::exchange(directions_, directions) != directions) store();
}

} // namespace baander::client
