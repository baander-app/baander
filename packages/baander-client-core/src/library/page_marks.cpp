#include "baander/client/library/page_marks.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/library/reading.h"
#include "baander/client/library/resource.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

constexpr const char *kNoMarks = "No bookmarks yet. Press Bookmark while you read a page.";

bool isBookmark(const Json &mark) { return mark["kind"].string() == "bookmark"; }

/** Gives the page this bookmark, or none for null. The marks stay in the order of the pages. */
void place(Json::Array &marks, int page, const Json &bookmark)
{
    const auto pageOf = [](const Json &mark) { return intOf(mark["page"]); };
    std::erase_if(marks, [&](const Json &mark) { return isBookmark(mark) && pageOf(mark) == page; });
    if (!bookmark.isNull()) marks.insert(std::ranges::upper_bound(marks, page, {}, pageOf), bookmark);
}

/** A mark past the end is one of an earlier file of the issue, and opens the last page. */
void describeMark(Json &mark, const std::string &issueId, int pageCount)
{
    const int page = intOf(mark["page"]);
    const std::string number = std::to_string(page);
    const std::string note = mark["note"].string();
    const std::string id = mark["publicId"].string();
    mark.set("key", issueId + '/' + (isBookmark(mark) ? "bookmark-" + number : id));
    mark.set("markId", id);
    mark.set("issueId", issueId);
    mark.set("note", note);
    mark.set("text", note);
    mark.set("title", "Page " + number);
    mark.set("label", joinPresent({"Bookmark, page " + number, note}, ", "));
    mark.set("openPage", pageCount > 0 ? std::min(page, pageCount) : page);
}

} // namespace

void describeListedMark(Json &mark, const DateWords &words)
{
    describeIssue(mark.member("issue"), words);
    const Json issue = mark["issue"];
    describeMark(mark, issue["publicId"].string(), intOf(issue["pageCount"]));
    mark.set("issueName", issue["fullName"]);
    mark.set("coverUrl", issue["coverUrl"]);
    mark.set("label", joinPresent({issue["fullName"].string(), "page " + std::to_string(intOf(mark["page"])), mark["note"].string()}, ", "));
}

std::string noMarksText(std::string_view words)
{
    return trimmed(words).empty() ? kNoMarks : "No bookmark has these words.";
}

PageMarks::PageMarks(Loop &loop, ApiClient &api, LiveUpdates &live, OwnChanges &changes, std::string issueId)
    : loop_(loop)
    , api_(api)
    , changes_(changes)
    , issueId_(std::move(issueId))
    , schedule_(loop, live, [this] { read(); })
{
    schedule_.follow({"activity"});
}

Connection PageMarks::show()
{
    if (viewers_++ == 0) schedule_.setShown(true);
    if (!loaded_ && !failure_ && !reading_) read();
    return Connection(scope_.callback([this] {
        if (--viewers_ == 0) schedule_.setShown(false);
    }));
}

void PageMarks::retry()
{
    failure_.reset();
    read();
    changed();
}

void PageMarks::read()
{
    if (changing_ > 0) {
        readAfter_ = true;
        return;
    }
    reading_ = true;
    request_.disconnect();
    const auto id = api_.send(getRequest("/api/reading/issues/" + percentEncoded(issueId_) + "/marks"),
                              scope_.callback([this](const ApiAnswer &answer) { answered(answer); }));
    request_ = api_.cancelAtEnd(id);
    schedule_.started();
}

void PageMarks::answered(const ApiAnswer &answer)
{
    reading_ = false;
    if (answer.ok()) {
        known_ = answer.json()["data"].items();
        loaded_ = true;
        failure_.reset();
        schedule_.ended(true);
        return arrange();
    }
    Failure failure = withFallback(failureOf(answer, loop_.wallNow()), "The bookmarks could not be loaded.");
    const bool settled = !mayPass(failure);
    const seconds wait = failure.retryAfter;
    if (!loaded_) failure_ = std::move(failure);
    schedule_.ended(settled, wait);
    changed();
}

void PageMarks::set(int page, std::optional<std::string> note, bool restores, Report report)
{
    if (note) note = std::string(trimmed(*note));
    if (note && characterCount(*note) > kLongestNote) return report(refused("note_too_long", "A note has at most 2,000 characters."));
    const bool sets = restores || !note;
    const std::string name = "Page " + std::to_string(page);
    const std::string message = sets ? name + " is bookmarked" : note->empty() ? "The note was removed" : "The note was saved";
    Json mark = bookmark(page);
    if (mark.isNull()) mark = Json::object({{"kind", "bookmark"}, {"page", page}});
    Json body = Json::object();
    if (note) {
        mark.set("note", *note);
        body.set("note", *note);
    }
    change(page, std::move(mark), jsonRequest("PUT", "/api/reading/issues/" + percentEncoded(issueId_) + "/bookmarks/" + std::to_string(page), body),
           sets ? name + " could not be bookmarked. Try again." : "The note could not be saved. Try again.",
           Json::object({{"page", page}, {"message", message}}), std::move(report));
}

void PageMarks::remove(int page, const std::string &note, Report report)
{
    const std::string name = "The bookmark of page " + std::to_string(page);
    const Json &present = bookmark(page);
    Json restore = Json::object({
        {"issueId", issueId_}, {"page", page}, {"note", present.isNull() ? note : present["note"].string()}, {"restores", true}});
    change(page, {}, deleteRequest("/api/reading/issues/" + percentEncoded(issueId_) + "/bookmarks/" + std::to_string(page)),
           name + " could not be removed. Try again.",
           Json::object({{"page", page}, {"message", name + " was removed"}, {"restore", std::move(restore)}}), std::move(report));
}

void PageMarks::change(int page, Json mark, ApiRequest request, std::string sentence, Json result, Report report)
{
    const int change = ++lastChange_;
    pending_.insert_or_assign(page, Pending{.change = change, .mark = std::move(mark)});
    ++changing_;
    if (reading_) {
        request_.disconnect();
        reading_ = false;
        readAfter_ = true;
        schedule_.ended(true);
    }
    arrange();
    changes_.send(std::move(request), std::move(sentence),
                  [settle = scope_.callback([this, page, change](const std::expected<Json, Failure> &outcome) { settled(page, change, outcome); }),
                   result = std::move(result), report = std::move(report)](std::expected<Json, Failure> outcome) mutable {
        settle(outcome);
        if (outcome) report(std::move(result));
        else report(std::unexpected(std::move(outcome.error())));
    });
}

void PageMarks::settled(int page, int change, const std::expected<Json, Failure> &outcome)
{
    if (outcome) place(known_, page, *outcome);
    // A request whose answer was lost may have been carried out.
    else readAfter_ = true;
    if (const auto pending = pending_.find(page); pending != pending_.end() && pending->second.change == change) pending_.erase(pending);
    if (--changing_ == 0 && std::exchange(readAfter_, false)) {
        if (viewers_ > 0) read();
        else schedule_.expire();
    }
    arrange();
}

void PageMarks::arrange()
{
    marks_ = known_;
    for (const auto &[page, pending] : pending_) place(marks_, page, pending.mark);
    bookmarked_.clear();
    for (const Json &mark : marks_) {
        if (isBookmark(mark)) bookmarked_.insert(intOf(mark["page"]));
    }
    changed();
}

const Json &PageMarks::bookmark(int page) const
{
    static const Json none;
    const auto mark = std::ranges::find_if(marks_, [page](const Json &one) { return isBookmark(one) && intOf(one["page"]) == page; });
    return mark == marks_.end() ? none : *mark;
}

int PageMarks::pageOf(std::string_view markId) const
{
    const auto mark = std::ranges::find_if(marks_, [markId](const Json &one) { return one["publicId"].string() == markId; });
    return mark == marks_.end() || markId.empty() ? 0 : intOf((*mark)["page"]);
}

Json PageMarks::state(const Spread &shown, int pageCount) const
{
    ResourceState state;
    state.loading = !loaded_ && !failure_;
    state.failure = failure_;
    state.rows = marks_;
    for (Json &row : state.rows) {
        describeMark(row, issueId_, pageCount);
        row.set("shown", std::ranges::contains(shown, intOf(row["openPage"])));
    }
    state.total = static_cast<std::int64_t>(state.rows.size());
    state.value = Json::object({{"message", loaded_ && state.rows.empty() ? kNoMarks : ""}});
    return toJson(state);
}

} // namespace baander::client
