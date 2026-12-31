#include "baander/client/library/page_marks.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/library/reading.h"
#include "baander/client/library/resource.h"
#include "baander/client/library/word_selection.h"

#include <algorithm>
#include <array>
#include <utility>

namespace baander::client {

namespace {

constexpr const char *kNoMarks = "No bookmarks yet. Press Bookmark while you read a page, or select words to highlight them.";
constexpr const char *kNoBookmarks = "No bookmarks yet. Press Bookmark while you read a page.";
constexpr const char *kLongNote = "A note has at most 2,000 characters.";
constexpr const char *kNoteNotSaved = "The note could not be saved. Try again.";
constexpr const char *kNotHighlighted = "The passage could not be highlighted. Try again.";

using Color = std::pair<std::string_view, std::string_view>;
constexpr auto kColors = std::to_array<Color>({
    {"yellow", "Yellow highlight"}, {"green", "Green highlight"}, {"blue", "Blue highlight"}, {"pink", "Pink highlight"},
});

bool isBookmark(const Json &mark) { return mark["kind"].string() == "bookmark"; }

int pageIn(const Json &mark) { return intOf(mark["page"]); }

/** `Bookmark` or `Yellow highlight` */
std::string kindText(const Json &mark)
{
    if (isBookmark(mark)) return "Bookmark";
    const auto color = std::ranges::find(kColors, mark["color"].string(), &Color::first);
    return color == kColors.end() ? "Highlight" : std::string(color->second);
}

/** Puts the mark in the place of the one with its key or behind those of its page, and takes that one out for null. */
void place(Json::Array &marks, std::string_view key, const Json &mark)
{
    const auto present = std::ranges::find_if(marks, [key](const Json &one) { return one["key"].string() == key; });
    if (mark.isNull()) {
        if (present != marks.end()) marks.erase(present);
    } else if (present != marks.end()) {
        *present = mark;
    } else {
        marks.insert(std::ranges::upper_bound(marks, pageIn(mark), {}, pageIn), mark);
    }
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
    mark.set("label", joinPresent({kindText(mark) + ", page " + number, passage, note}, ", "));
    mark.set("key", issueId + '/' + key);
    mark.set("markId", id);
    mark.set("issueId", issueId);
    mark.set("note", note);
    mark.set("text", isBookmark(mark) ? note : passage);
    mark.set("color", mark["color"].string());
    mark.set("title", "Page " + number);
    mark.set("openPage", pageCount > 0 ? std::min(page, pageCount) : page);
}

bool isTooLong(const std::string &note) { return characterCount(note) > kLongestNote; }

std::string noteText(const std::string &note) { return note.empty() ? "The note was removed" : "The note was saved"; }

/** Whether the server may have done what the request asked for. */
bool isUnclear(const Failure &failure)
{
    return failure.status < 400 || failure.status == 408 || failure.status >= 500;
}

} // namespace

const Json &highlightColors()
{
    static const Json colors = [] {
        Json list = Json::array();
        for (const auto &[value, label] : kColors) list.append(Json::object({{"value", value}, {"label", label}}));
        return list;
    }();
    return colors;
}

bool isHighlightColor(std::string_view name)
{
    return std::ranges::contains(kColors, name, &Color::first);
}

void describeListedMark(Json &mark, const DateWords &words)
{
    describeIssue(mark.member("issue"), words);
    const Json issue = mark["issue"];
    const std::string kind = isBookmark(mark) ? std::string() : lowered(kindText(mark));
    const std::string passage = mark["text"].string();
    describeMark(mark, issue["publicId"].string(), intOf(issue["pageCount"]));
    mark.set("issueName", issue["fullName"]);
    mark.set("coverUrl", issue["coverUrl"]);
    mark.set("label", joinPresent({issue["fullName"].string(), kind, "page " + std::to_string(pageIn(mark)), passage, mark["note"].string()}, ", "));
}

std::string noMarksText(std::string_view words)
{
    return trimmed(words).empty() ? kNoMarks : "No bookmark or highlight has these words.";
}

std::string noMarksText(IssueKind kind)
{
    return kind == IssueKind::Comic ? kNoBookmarks : kNoMarks;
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

std::string_view PageMarks::keyIn(std::string_view which) const
{
    const bool isOfRow = which.size() > issueId_.size() && which.starts_with(issueId_) && which[issueId_.size()] == '/';
    return isOfRow ? which.substr(issueId_.size() + 1) : which;
}

Json PageMarks::keyed(Json mark) const
{
    if (mark.isNull()) return mark;
    const std::string id = mark["publicId"].string();
    const auto made = keys_.find(id);
    mark.set("key", isBookmark(mark) ? bookmarkKey(pageIn(mark)) : made == keys_.end() ? id : made->second);
    return mark;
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
        std::set<std::string> before;
        for (const Json &mark : known_) before.insert(mark["publicId"].string());
        known_.clear();
        const Json marks = answer.json()["data"];
        for (const Json &mark : marks.items()) known_.push_back(keyed(mark));
        loaded_ = true;
        isUnclear_ = false;
        failure_.reset();
        schedule_.ended(true);
        arrange();
        return settleAttempts(std::move(before));
    }
    const Failure failure = withFallback(failureOf(answer, loop_.wallNow()), "The bookmarks could not be loaded.");
    if (!loaded_) failure_ = failure;
    schedule_.ended(!mayPass(failure), failure.retryAfter);
    changed();
    for (Attempt &attempt : std::exchange(attempts_, {})) {
        Failure reason = attempt.failure.value_or(withFallback(failureOf(answer, loop_.wallNow()), kNotHighlighted));
        finish(std::move(attempt), std::unexpected(std::move(reason)));
    }
}

int PageMarks::setPending(const std::string &key, Json mark)
{
    if (!mark.isNull()) mark.set("key", key);
    pending_.insert_or_assign(key, Pending{.change = ++lastChange_, .mark = std::move(mark)});
    return lastChange_;
}

void PageMarks::endPending(const std::string &key, int change)
{
    if (const auto pending = pending_.find(key); pending != pending_.end() && pending->second.change == change) pending_.erase(pending);
}

void PageMarks::beginChange()
{
    ++changing_;
    if (!reading_) return;
    request_.disconnect();
    reading_ = false;
    readAfter_ = true;
    schedule_.ended(true);
}

void PageMarks::endChange()
{
    if (--changing_ > 0 || !std::exchange(readAfter_, false)) return;
    if (viewers_ > 0 || !attempts_.empty()) read();
    else schedule_.expire();
}

void PageMarks::set(int page, std::optional<std::string> note, bool restores, Report report)
{
    if (note) note = std::string(trimmed(*note));
    if (note && isTooLong(*note)) return report(refused("note_too_long", kLongNote));
    const bool sets = restores || !note;
    const std::string name = "Page " + std::to_string(page);
    Json mark = bookmark(page);
    if (mark.isNull()) mark = Json::object({{"kind", "bookmark"}, {"page", page}});
    Json body = Json::object();
    if (note) {
        mark.set("note", *note);
        body.set("note", *note);
    }
    change(bookmarkKey(page), std::move(mark),
           jsonRequest("PUT", "/api/reading/issues/" + percentEncoded(issueId_) + "/bookmarks/" + std::to_string(page), body),
           sets ? name + " could not be bookmarked. Try again." : kNoteNotSaved,
           Json::object({{"page", page}, {"message", sets ? name + " is bookmarked" : noteText(*note)}}), std::move(report));
}

void PageMarks::remove(int page, const std::string &note, Report report)
{
    const std::string name = "The bookmark of page " + std::to_string(page);
    const Json &present = bookmark(page);
    Json restore = Json::object({
        {"issueId", issueId_}, {"page", page}, {"note", present.isNull() ? note : present["note"].string()}, {"restores", true}});
    change(bookmarkKey(page), {}, deleteRequest("/api/reading/issues/" + percentEncoded(issueId_) + "/bookmarks/" + std::to_string(page)),
           name + " could not be removed. Try again.",
           Json::object({{"page", page}, {"message", name + " was removed"}, {"restore", std::move(restore)}}), std::move(report));
}

void PageMarks::change(const std::string &key, Json mark, ApiRequest request, std::string sentence, Json result, Report report)
{
    send(key, setPending(key, std::move(mark)), std::move(request), std::move(sentence), std::move(result), std::move(report));
    arrange();
}

void PageMarks::send(const std::string &key, int change, ApiRequest request, std::string sentence, Json result, Report report)
{
    beginChange();
    auto settle = scope_.callback([this, key, change](const std::expected<Json, Failure> &outcome) {
        if (outcome) place(known_, key, keyed(*outcome));
        // A request whose answer was lost may have been carried out.
        else readAfter_ = true;
        endPending(key, change);
        endChange();
        arrange();
    });
    changes_.send(std::move(request), std::move(sentence),
                  [settle, result = std::move(result), report = std::move(report)](std::expected<Json, Failure> outcome) mutable {
        settle(outcome);
        if (outcome) report(std::move(result));
        else report(std::unexpected(std::move(outcome.error())));
    });
}

void PageMarks::addHighlight(const Passage &passage, const std::string &color, const std::string &note, bool restores, Report report)
{
    const std::string text(trimmed(note));
    if (isTooLong(text)) return report(refused("note_too_long", kLongNote));
    if (const std::string problem = passageProblem(passage.text, passage.lines); !problem.empty()) return report(refused("passage_too_long", problem));
    if (!isHighlightColor(color) || passage.lines.empty()) return report(refused("invalid_highlight", kNotHighlighted));
    Json lines = Json::array();
    for (const PageBox &line : passage.lines) lines.append(sidesOf(line));
    Json mark = Json::object({
        {"kind", "highlight"}, {"page", passage.page}, {"text", passage.text}, {"color", color}, {"lines", std::move(lines)}, {"note", text}});
    std::string message;
    if (restores) message = "Page " + std::to_string(passage.page) + " is highlighted";
    else if (!text.empty()) message = noteText(text);
    const std::string key = "new-" + std::to_string(++made_);
    const int change = setPending(key, mark);
    Attempt attempt{.key = key, .change = change, .mark = std::move(mark),
                    .result = Json::object({{"page", passage.page}, {"message", message}}), .report = std::move(report)};
    if (isUnclear_) {
        attempts_.push_back(std::move(attempt));
        read();
    } else {
        sendHighlight(std::move(attempt));
    }
    arrange();
}

void PageMarks::sendHighlight(Attempt attempt)
{
    beginChange();
    Json body = attempt.mark;
    body.remove("kind");
    changes_.send(jsonRequest("POST", "/api/reading/issues/" + percentEncoded(issueId_) + "/highlights", body), kNotHighlighted,
                  scope_.callback([this, attempt = std::move(attempt)](std::expected<Json, Failure> outcome) mutable {
        highlightAnswered(std::move(attempt), std::move(outcome));
    }));
}

void PageMarks::highlightAnswered(Attempt attempt, std::expected<Json, Failure> outcome)
{
    if (outcome || !isUnclear(outcome.error())) {
        endChange();
        return finish(std::move(attempt), std::move(outcome));
    }
    isUnclear_ = true;
    readAfter_ = true;
    attempt.failure = std::move(outcome.error());
    attempts_.push_back(std::move(attempt));
    endChange();
}

void PageMarks::finish(Attempt attempt, std::expected<Json, Failure> outcome)
{
    std::string id;
    if (outcome) {
        id = (*outcome)["publicId"].string();
        place(known_, id, {});
        keys_.insert_or_assign(id, attempt.key);
        place(known_, attempt.key, keyed(*outcome));
    }
    endPending(attempt.key, attempt.change);
    if (auto waiting = waiting_.extract(attempt.key)) {
        for (const auto &use : waiting.mapped()) use(id);
    }
    arrange();
    if (outcome) attempt.report(attempt.result.set("markId", id));
    else attempt.report(std::unexpected(std::move(outcome.error())));
}

void PageMarks::settleAttempts(std::set<std::string> before)
{
    for (Attempt &attempt : std::exchange(attempts_, {})) {
        const auto made = std::ranges::find_if(known_, [&](const Json &mark) {
            const auto isSame = [&](const char *member) { return mark[member] == attempt.mark[member]; };
            return isSame("kind") && isSame("page") && isSame("color") && isSame("lines") && !before.contains(mark["publicId"].string());
        });
        if (made != known_.end()) {
            Json mark = *made;
            before.insert(mark["publicId"].string());
            finish(std::move(attempt), std::move(mark));
        } else if (attempt.failure) {
            Failure failure = *attempt.failure;
            finish(std::move(attempt), std::unexpected(std::move(failure)));
        } else {
            sendHighlight(std::move(attempt));
        }
    }
}

void PageMarks::sendStored(const std::string &key, const std::string &id, int change, std::function<ApiRequest(const std::string &path)> request,
                           std::string sentence, Json result, Report report)
{
    auto use = [this, key, change, request = std::move(request), sentence = std::move(sentence), result = std::move(result),
                report = std::move(report)](const std::string &markId) {
        if (!markId.empty()) return send(key, change, request("/api/reading/marks/" + percentEncoded(markId)), sentence, result, report);
        endPending(key, change);
        report(refused("mark_gone", "This highlight is no longer there."));
    };
    if (id.empty()) waiting_[key].push_back(std::move(use));
    else use(id);
    arrange();
}

void PageMarks::changeHighlight(const std::string &which, std::optional<std::string> color, std::optional<std::string> note, Report report)
{
    if (note) note = std::string(trimmed(*note));
    if (note && isTooLong(*note)) return report(refused("note_too_long", kLongNote));
    if (color && !isHighlightColor(*color)) return report(refused("invalid_highlight", "There is no such color."));
    Json mark = find(which);
    Json body = Json::object();
    if (color) body.set("color", *color);
    if (note) body.set("note", *note);
    // Without the marks of the issue the id is all there is, and nothing is shown before the server has answered.
    const bool isKnown = !mark.isNull();
    const std::string key(isKnown ? mark["key"].string() : keyIn(which));
    const std::string id = isKnown ? mark["publicId"].string() : key;
    const Json page = mark["page"];
    const int change = isKnown ? setPending(key, merged(std::move(mark), body)) : 0;
    sendStored(key, id, change, [body](const std::string &path) { return jsonRequest("PUT", path, body); },
               note ? kNoteNotSaved : "The color could not be changed. Try again.",
               Json::object({{"page", page}, {"message", note ? noteText(*note) : std::string()}}), std::move(report));
}

void PageMarks::removeHighlight(const std::string &which, const Json &listed, Report report)
{
    const Json known = find(which);
    const Json &source = known.isNull() ? listed : known;
    const std::string key(known.isNull() ? keyIn(which) : known["key"].string());
    const std::string id = known.isNull() ? key : known["publicId"].string();
    const std::string name = "The highlight" + (source["page"].isNull() ? std::string() : " on page " + std::to_string(pageIn(source)));
    Json restore = Json::object({{"issueId", issueId_}, {"kind", "highlight"}, {"restores", true}, {"note", source["note"].string()}});
    for (const char *member : {"page", "text", "color", "lines"}) restore.set(member, source[member]);
    sendStored(key, id, setPending(key, {}), deleteRequest, name + " could not be removed. Try again.",
               Json::object({{"page", source["page"]}, {"message", name + " was removed"}, {"restore", std::move(restore)}}), std::move(report));
}

void PageMarks::arrange()
{
    marks_ = known_;
    for (const auto &[key, pending] : pending_) place(marks_, key, pending.mark);
    bookmarked_.clear();
    highlights_.clear();
    for (const Json &mark : marks_) {
        if (isBookmark(mark)) {
            bookmarked_.insert(pageIn(mark));
            continue;
        }
        Json row = mark;
        describeMark(row, issueId_, 0);
        ShownHighlight shown{
            .key = row["key"].string(), .markId = row["markId"].string(), .color = row["color"].string(), .text = row["text"].string(),
            .note = row["note"].string(), .boxes = {}, .label = row["label"].string(),
        };
        for (const Json &line : mark["lines"].items()) shown.boxes.push_back(pageBoxOf(line));
        highlights_[pageIn(mark)].push_back(std::move(shown));
    }
    changed();
}

const Json &PageMarks::find(std::string_view which) const
{
    static const Json none;
    const std::string_view key = keyIn(which);
    if (key.empty()) return none;
    const auto mark = std::ranges::find_if(marks_, [key](const Json &one) { return one["key"].string() == key || one["publicId"].string() == key; });
    return mark == marks_.end() ? none : *mark;
}

const Json &PageMarks::bookmark(int page) const
{
    return find(bookmarkKey(page));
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
    const auto shown = std::ranges::find(onPage, issueId_ + '/' + mark["key"].string(), &ShownHighlight::key);
    return shown == onPage.end() ? nullptr : &*shown;
}

Json PageMarks::state(const Spread &shown, int pageCount, const std::string &none) const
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
    state.value = Json::object({{"message", loaded_ && state.rows.empty() ? none : std::string()}});
    return toJson(state);
}

} // namespace baander::client
