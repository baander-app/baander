#include "baander/client/library/book_marks.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/library/books.h"

#include <algorithm>
#include <cstddef>
#include <memory>
#include <utility>

namespace baander::client {

namespace {

/** The server takes no longer one. */
constexpr std::size_t kLongestPassage = 4000;

BookPlace placeIn(const Json &mark)
{
    return {.section = intOf(mark["section"]), .character = intOf(mark["start"])};
}

std::string placeKey(const Json &mark)
{
    const BookPlace place = placeIn(mark);
    return std::to_string(place.section) + '-' + std::to_string(place.character);
}

std::string keyOfBookmark(const BookPlace &place)
{
    return "bookmark-" + std::to_string(place.section) + '-' + std::to_string(place.character);
}

MarkRules rulesFor(const std::string &bookId)
{
    return {
        .path = "/api/books/" + percentEncoded(bookId),
        .markPath = "/api/books/marks/",
        .bookmarkKey = placeKey,
        .isBefore = [](const Json &mark, const Json &other) { return placeIn(mark) < placeIn(other); },
        .place = {"section", "start", "end"},
    };
}

void describeMark(Json &mark, const std::string &bookId)
{
    const std::string id = mark["publicId"].string();
    const std::string title = placeName(mark["chapter"].string(), mark["progress"].number());
    const std::string note = mark["note"].string();
    const std::string passage = mark["text"].string();
    mark.set("key", bookId + '/' + mark["key"].string(isBookmark(mark) ? keyOfBookmark(placeIn(mark)) : id));
    mark.set("markId", id);
    mark.set("bookId", bookId);
    mark.set("title", title);
    mark.set("text", passage);
    mark.set("note", note);
    mark.set("color", mark["color"].string());
    mark.set("noteText", note.empty() ? "Add a note" : "Edit the note");
    mark.set("removeText", isBookmark(mark) ? "Remove the bookmark" : "Remove the highlight");
    mark.set("label", joinPresent({markKindText(mark), title, passage, note}, ", "));
    mark.set("place", toJson(placeIn(mark)));
}

/** `bookmark in The Road North, 38 %` */
std::string nameOf(const Json &mark)
{
    const std::string chapter = mark["chapter"].string();
    return mark["kind"].string() + (chapter.empty() ? " at " : " in ") + placeName(chapter, mark["progress"].number());
}

/** What becomes of several changes that are one for the member: the first failure, once all have their answer. */
class Together
{
public:
    Together(std::size_t count, Json result, MemberMarks::Report report) : left_(count), result_(std::move(result)), report_(std::move(report)) {}

    void answered(const std::expected<Json, Failure> &outcome)
    {
        if (!outcome && !failure_) failure_ = outcome.error();
        if (--left_ > 0) return;
        if (failure_) report_(std::unexpected(std::move(*failure_)));
        else report_(std::move(result_));
    }

private:
    std::size_t left_;
    Json result_;
    std::optional<Failure> failure_;
    MemberMarks::Report report_;
};

MemberMarks::Report partOf(const std::shared_ptr<Together> &together)
{
    return [together](const std::expected<Json, Failure> &outcome) { together->answered(outcome); };
}

} // namespace

std::string passageProblem(const BookPassage &passage)
{
    return characterCount(passage.text) > kLongestPassage ? "A highlight has at most 4,000 characters. Select less." : std::string();
}

void describeListedBookMark(Json &mark)
{
    describeBook(mark.member("book"));
    const Json book = mark["book"];
    describeMark(mark, book["publicId"].string());
    mark.set("bookName", book["fullName"]);
    mark.set("coverUrl", book["coverUrl"]);
    mark.set("label", joinPresent({book["fullName"].string(), mark["label"].string()}, ", "));
}

std::string noBookMarksText(std::string_view words)
{
    return trimmed(words).empty() ? "No bookmarks yet. While you read, press the ribbon in the upper bar, or select words to highlight them."
                                  : "No bookmark or highlight has these words.";
}

BookMarks::BookMarks(Loop &loop, ApiClient &api, LiveUpdates &live, OwnChanges &changes, std::string bookId)
    : marks_(loop, api, live, changes, bookId, rulesFor(bookId))
{
    scope_.connect(marks_.changed, [this] { changed(); });
}

ApiRequest BookMarks::bookmarkRequest(const BookPlace &place, Json body) const
{
    if (!marks_.revision().empty()) body.set("revision", marks_.revision());
    return jsonRequest("PUT", marks_.path() + "/bookmarks/" + std::to_string(place.section) + '/' + std::to_string(place.character), body);
}

void BookMarks::addBookmark(const BookPlace &place, const std::string &chapter, double share, Report report)
{
    Json mark = Json::object({{"kind", "bookmark"}, {"section", place.section}, {"start", place.character}, {"end", nullptr}, {"note", nullptr},
                              {"chapter", chapter}, {"progress", share}});
    Json described = mark;
    describeMark(described, bookId());
    marks_.change(keyOfBookmark(place), std::move(mark), bookmarkRequest(place, Json::object()),
                  "The page could not be bookmarked. Try again.",
                  Json::object({{"message", "The page is bookmarked"}, {"mark", std::move(described)}}), std::move(report));
}

void BookMarks::addHighlight(const BookPassage &passage, const std::string &chapter, double share, const std::string &color, const std::string &note, Report report)
{
    auto entered = enteredNote(note);
    if (!entered) return report(std::unexpected(std::move(entered.error())));
    if (const std::string problem = passageProblem(passage); !problem.empty()) return report(refused("passage_too_long", problem));
    const std::string &text = **entered;
    marks_.addHighlight(Json::object({{"section", passage.section}, {"start", passage.start}, {"end", passage.end}, {"text", passage.text}, {"color", color},
                                      {"note", text.empty() ? Json() : Json(text)}, {"chapter", chapter}, {"progress", share}}),
                        Json::object({{"message", text.empty() ? std::string() : noteText(text)}}), std::move(report));
}

void BookMarks::edit(const std::string &which, std::optional<std::string> color, std::optional<std::string> note, Report report)
{
    marks_.edit(which, std::move(color), std::move(note), Json::object(), std::move(report));
}

void BookMarks::remove(const std::vector<std::string> &which, const Json::Array &listed, Report report)
{
    Json::Array marks;
    for (const std::string &one : which) {
        Json mark = marks_.find(one);
        const std::string key(marks_.keyIn(one));
        if (mark.isNull()) {
            const auto row = std::ranges::find_if(listed, [&key](const Json &known) { return known["markId"].string() == key; });
            mark = row == listed.end() ? Json::object() : *row;
            mark.set("key", key);
        }
        marks.push_back(std::move(mark));
    }
    if (marks.empty()) return report(refused("mark_gone", "This bookmark is no longer there."));
    const bool isOne = marks.size() == 1;
    const bool isNamed = isOne && !marks.front()["kind"].isNull();
    const std::string what = isNamed ? "The " + nameOf(marks.front()) : isOne ? "The mark" : std::to_string(marks.size()) + " bookmarks";
    const std::string sentence = (isOne ? what : "The bookmarks") + " could not be removed. Try again.";
    const auto together = std::make_shared<Together>(marks.size(), Json::object({
        {"message", what + (isOne ? " was removed" : " were removed")}, {"restore", Json::object({{"bookId", bookId()}, {"marks", marks}})}}), std::move(report));
    for (const Json &mark : marks) marks_.changeStored(mark["key"].string(), {}, deleteRequest, sentence, {}, partOf(together));
}

void BookMarks::restore(const Json &marks, Report report)
{
    if (marks.empty()) return report(refused("mark_gone", "There is nothing to bring back."));
    const bool isOne = marks.size() == 1;
    const auto together = std::make_shared<Together>(marks.size(), Json::object({
        {"message", isOne ? "The " + nameOf(marks.at(0)) + " is back" : std::to_string(marks.size()) + " bookmarks are back"}}), std::move(report));
    for (const Json &before : marks.items()) {
        Json mark = Json::object();
        for (const char *member : {"kind", "section", "start", "end", "text", "color", "note", "chapter", "progress"}) mark.set(member, before[member]);
        if (!isBookmark(mark)) {
            marks_.addHighlight(std::move(mark), {}, partOf(together));
            continue;
        }
        const BookPlace place = placeIn(mark);
        ApiRequest request = bookmarkRequest(place, Json::object({{"note", mark["note"]}}));
        marks_.change(keyOfBookmark(place), std::move(mark), std::move(request),
                      "The page could not be bookmarked. Try again.", {}, partOf(together));
    }
}

Json BookMarks::find(std::string_view which) const
{
    Json mark = marks_.find(which);
    if (!mark.isNull()) describeMark(mark, bookId());
    return mark;
}

Json BookMarks::drawn() const
{
    Json drawn = Json::array();
    for (const Json &mark : marks_.all()) {
        if (isBookmark(mark)) continue;
        drawn.append(Json::object({{"id", mark["key"]}, {"section", mark["section"]}, {"start", mark["start"]}, {"end", mark["end"]}, {"color", mark["color"]}}));
    }
    return drawn;
}

std::string BookMarks::asText(const std::string &title) const
{
    return marksAsText(title, marks_.all(), [](const Json &mark) { return placeName(mark["chapter"].string(), mark["progress"].number()); });
}

Json BookMarks::state(const std::function<bool(const BookPlace &place)> &isShown) const
{
    ResourceState state = marks_.state();
    for (Json &row : state.rows) {
        row.set("shown", isShown(placeIn(row)));
        describeMark(row, bookId());
    }
    state.value = Json::object({{"message", marks_.isLoaded() && state.rows.empty() ? noBookMarksText({}) : std::string()}});
    return toJson(state);
}

} // namespace baander::client
