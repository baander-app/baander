#include "baander/client/library/page_marks.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/library/page_pictures.h"
#include "baander/client/library/reading.h"
#include "baander/client/library/resource.h"
#include "baander/client/library/word_selection.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

constexpr const char *kNotHighlighted = "The passage could not be highlighted. Try again.";

int pageIn(const Json &mark) { return intOf(mark["page"]); }

MarkRules rulesFor(const std::string &issueId)
{
    return {
        .path = "/api/reading/issues/" + percentEncoded(issueId),
        .markPath = "/api/reading/marks/",
        .bookmarkKey = [](const Json &mark) { return std::to_string(pageIn(mark)); },
        .isBefore = [](const Json &mark, const Json &other) { return pageIn(mark) < pageIn(other); },
        .place = {"page", "lines"},
        .sendsText = true,
    };
}

/** A mark past the end is one of an earlier file of the issue, and opens the last page. */
void describeMark(Json &mark, const std::string &issueId, int pageCount)
{
    const int page = pageIn(mark);
    const std::string number = std::to_string(page);
    const std::string note = mark["note"].string();
    const std::string passage = mark["text"].string();
    const std::string id = mark["publicId"].string();
    const std::string key = mark["key"].string(isBookmark(mark) ? "bookmark-" + number : id);
    mark.set("label", joinPresent({markKindText(mark) + ", page " + number, passage, note}, ", "));
    mark.set("key", issueId + '/' + key);
    mark.set("markId", id);
    mark.set("issueId", issueId);
    mark.set("note", note);
    mark.set("text", isBookmark(mark) ? note : passage);
    mark.set("color", mark["color"].string());
    mark.set("title", "Page " + number);
    mark.set("openPage", pageCount > 0 ? std::min(page, pageCount) : page);
}

} // namespace

void describeListedMark(Json &mark, const DateWords &words)
{
    describeIssue(mark.member("issue"), words);
    const Json issue = mark["issue"];
    const std::string kind = isBookmark(mark) ? std::string() : lowered(markKindText(mark));
    const std::string passage = mark["text"].string();
    describeMark(mark, issue["publicId"].string(), intOf(issue["pageCount"]));
    mark.set("issueName", issue["fullName"]);
    mark.set("coverUrl", issue["coverUrl"]);
    mark.set("language", issue["language"]);
    mark.set("pictureUrl", issue["coverUrl"]);
    if (saysNothing(mark)) {
        mark.set("pictureUrl", "/api/reading/issues/" + percentEncoded(issue["publicId"].string()) + "/pages/" + std::to_string(intOf(mark["openPage"]))
                                   + "?width=" + std::to_string(kSmallPageWidth));
    }
    mark.set("label", joinPresent({issue["fullName"].string(), kind, "page " + std::to_string(pageIn(mark)), passage, mark["note"].string()}, ", "));
}

bool saysNothing(const Json &mark) { return isBookmark(mark) && mark["note"].string().empty(); }

PageMarks::PageMarks(Loop &loop, ApiClient &api, LiveUpdates &live, OwnChanges &changes, std::string issueId)
    : marks_(loop, api, live, changes, issueId, rulesFor(issueId))
{
    scope_.connect(marks_.changed, [this] { arrange(); });
}

void PageMarks::set(int page, std::optional<std::string> note, bool restores, Report report)
{
    auto entered = enteredNote(std::move(note));
    if (!entered) return report(std::unexpected(std::move(entered.error())));
    const bool sets = restores || !*entered;
    const std::string name = "Page " + std::to_string(page);
    Json mark = bookmark(page);
    if (mark.isNull()) mark = Json::object({{"kind", "bookmark"}, {"page", page}});
    Json body = Json::object();
    if (*entered) {
        mark.set("note", **entered);
        body.set("note", **entered);
    }
    marks_.change(bookmarkKey(page), std::move(mark), jsonRequest("PUT", marks_.path() + "/bookmarks/" + std::to_string(page), body),
                  sets ? name + " could not be bookmarked. Try again." : "The note could not be saved. Try again.",
                  Json::object({{"page", page}, {"message", sets ? name + " is bookmarked" : noteText(**entered)}}), std::move(report));
}

void PageMarks::remove(int page, const std::string &note, Report report)
{
    const std::string name = "The bookmark of page " + std::to_string(page);
    const Json &present = bookmark(page);
    Json restore = Json::object({
        {"issueId", issueId()}, {"page", page}, {"note", present.isNull() ? note : present["note"].string()}, {"restores", true}});
    marks_.change(bookmarkKey(page), {}, deleteRequest(marks_.path() + "/bookmarks/" + std::to_string(page)),
                  name + " could not be removed. Try again.",
                  Json::object({{"page", page}, {"message", name + " was removed"}, {"restore", std::move(restore)}}), std::move(report));
}

void PageMarks::addHighlight(const Passage &passage, const std::string &color, const std::string &note, bool restores, Report report)
{
    auto entered = enteredNote(note);
    if (!entered) return report(std::unexpected(std::move(entered.error())));
    if (const std::string problem = passageProblem(passage.text, passage.lines); !problem.empty()) return report(refused("passage_too_long", problem));
    if (passage.lines.empty()) return report(refused("invalid_highlight", kNotHighlighted));
    Json lines = Json::array();
    for (const PageBox &line : passage.lines) lines.append(sidesOf(line));
    std::string message;
    if (restores) message = "Page " + std::to_string(passage.page) + " is highlighted";
    else if (!(*entered)->empty()) message = noteText(**entered);
    marks_.addHighlight(Json::object({{"page", passage.page}, {"text", passage.text}, {"color", color}, {"lines", std::move(lines)}, {"note", **entered}}),
                        Json::object({{"page", passage.page}, {"message", message}}), std::move(report));
}

void PageMarks::changeHighlight(const std::string &which, std::optional<std::string> color, std::optional<std::string> note, Report report)
{
    marks_.edit(which, std::move(color), std::move(note), Json::object({{"page", find(which)["page"]}}), std::move(report));
}

void PageMarks::removeHighlight(const std::string &which, const Json &listed, Report report)
{
    const Json known = find(which);
    const Json &source = known.isNull() ? listed : known;
    const std::string key(known.isNull() ? marks_.keyIn(which) : known["key"].string());
    const std::string name = "The highlight" + (source["page"].isNull() ? std::string() : " on page " + std::to_string(pageIn(source)));
    Json restore = Json::object({{"issueId", issueId()}, {"kind", "highlight"}, {"restores", true}, {"note", source["note"].string()}});
    for (const char *member : {"page", "text", "color", "lines"}) restore.set(member, source[member]);
    marks_.changeStored(key, {}, deleteRequest, name + " could not be removed. Try again.",
                        Json::object({{"page", source["page"]}, {"message", name + " was removed"}, {"restore", std::move(restore)}}), std::move(report));
}

void PageMarks::arrange()
{
    bookmarked_.clear();
    highlights_.clear();
    for (const Json &mark : marks_.all()) {
        if (isBookmark(mark)) {
            bookmarked_.insert(pageIn(mark));
            continue;
        }
        Json row = mark;
        describeMark(row, issueId(), 0);
        ShownHighlight shown{
            .key = row["key"].string(), .markId = row["markId"].string(), .color = row["color"].string(), .text = row["text"].string(),
            .note = row["note"].string(), .boxes = {}, .label = row["label"].string(),
        };
        for (const Json &line : mark["lines"].items()) shown.boxes.push_back(pageBoxOf(line));
        highlights_[pageIn(mark)].push_back(std::move(shown));
    }
    changed();
}

const Json &PageMarks::bookmark(int page) const
{
    return find(bookmarkKey(page));
}

Json PageMarks::noted(int page) const
{
    Json mark = bookmark(page);
    if (mark.isNull() || saysNothing(mark)) return {};
    describeMark(mark, issueId(), 0);
    return mark;
}

const std::vector<ShownHighlight> &PageMarks::highlights(int page) const
{
    static const std::vector<ShownHighlight> none;
    const auto onPage = highlights_.find(page);
    return onPage == highlights_.end() ? none : onPage->second;
}

const ShownHighlight *PageMarks::highlight(std::string_view which) const
{
    const Json &mark = find(which);
    if (mark.isNull() || isBookmark(mark)) return nullptr;
    const std::vector<ShownHighlight> &onPage = highlights(pageIn(mark));
    const auto shown = std::ranges::find(onPage, issueId() + '/' + mark["key"].string(), &ShownHighlight::key);
    return shown == onPage.end() ? nullptr : &*shown;
}

std::string PageMarks::asText(const std::string &title) const
{
    return marksAsText(title, marks_.all(), [](const Json &mark) { return "Page " + std::to_string(pageIn(mark)); });
}

Json PageMarks::state(const Spread &shown, int pageCount, const std::string &none) const
{
    ResourceState state = marks_.state();
    for (Json &row : state.rows) {
        describeMark(row, issueId(), pageCount);
        row.set("shown", std::ranges::contains(shown, intOf(row["openPage"])));
    }
    state.value = Json::object({{"message", marks_.isLoaded() && state.rows.empty() ? none : std::string()}});
    return toJson(state);
}

} // namespace baander::client
