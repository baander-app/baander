#include "baander/client/library/reader_view.h"

#include "baander/client/base/encoding.h"
#include "baander/client/base/sha256.h"

#include <algorithm>
#include <array>
#include <cstddef>
#include <string_view>
#include <utility>

namespace baander::client {

namespace {

template<class Value>
struct Choice
{
    Value value;
    const char *name;
    const char *label;
};

constexpr auto kLayouts = std::to_array<Choice<PageLayout>>({
    {PageLayout::Automatic, "automatic", "Two where they fit"},
    {PageLayout::One, "one", "One page"},
    {PageLayout::Two, "two", "Two pages"},
});
constexpr auto kFits = std::to_array<Choice<PageFit>>({
    {PageFit::Page, "page", "Fit page"},
    {PageFit::Width, "width", "Fit width"},
});
constexpr auto kPapers = std::to_array<Choice<ReaderPaper>>({
    {ReaderPaper::Printed, "printed", "As printed"},
    {ReaderPaper::Warm, "warm", "Warm"},
    {ReaderPaper::Dimmed, "dimmed", "Dimmed"},
    {ReaderPaper::Inverted, "inverted", "Inverted"},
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

template<class Value, std::size_t Count>
const char *nameOf(const std::array<Choice<Value>, Count> &choices, Value value)
{
    return std::ranges::find(choices, value, &Choice<Value>::value)->name;
}

/** False for a name that is no choice. Without one the field stays. */
template<class Value, std::size_t Count>
bool take(Value &field, const std::array<Choice<Value>, Count> &choices, const Json &given)
{
    if (given.isNull()) return true;
    const std::string name = given.string();
    const auto choice = std::ranges::find_if(choices, [&name](const Choice<Value> &one) { return one.name == name; });
    if (choice == choices.end()) return false;
    field = choice->value;
    return true;
}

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

Json entries(const auto &choices)
{
    Json entries = Json::array();
    for (const auto &choice : choices) entries.append(Json::object({{"value", choice.name}, {"label", choice.label}}));
    return entries;
}

std::string entryOf(std::string_view owner)
{
    return "reader-views/" + hexEncode(sha256(owner)) + ".json";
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

const Json &readerViewChoices()
{
    static const Json choices = Json::object({{"layout", entries(kLayouts)}, {"fit", entries(kFits)}, {"paper", entries(kPapers)}});
    return choices;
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
    const auto choice = std::ranges::find_if(kDirections, [name](const Choice<ReadingDirection> &one) { return one.name == name; });
    return choice == kDirections.end() ? std::nullopt : std::optional(choice->value);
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
    const std::string &user = account_.account().id;
    std::string present = user.empty() ? std::string() : account_.api().server().origin() + ' ' + user;
    if (owner_ == present) return;
    owner_ = std::move(present);
    view_ = {};
    issues_ = {};
    directions_.clear();
    if (owner_->empty()) return;
    const auto stored = storage_.read(entryOf(*owner_));
    if (!stored) return log_.warning("The view of the reader could not be read: " + stored.error());
    const Json kept = *stored ? Json::parse(**stored).value_or(Json()) : Json();
    view_ = withChanges(view_, kept).value_or(view_);
    issues_ = storedIssueView(kept["issues"]);
    for (const auto &[title, name] : kept["directions"].members()) {
        if (const auto direction = readingDirectionOf(name.string())) directions_.insert_or_assign(title, *direction);
    }
}

void ReaderViews::store()
{
    if (!owner_->empty()) {
        Json directions = Json::object();
        for (const auto &[title, direction] : directions_) directions.set(title, nameOf(direction));
        const Json kept = toJson(view_).set("issues", toJson(issues_)).set("directions", std::move(directions));
        if (const auto written = storage_.write(entryOf(*owner_), kept.dump()); !written) {
            log_.warning("The view of the reader could not be saved: " + written.error());
        }
    }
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
