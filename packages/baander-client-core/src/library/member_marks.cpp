#include "baander/client/library/member_marks.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"

#include <algorithm>
#include <array>
#include <utility>

namespace baander::client {

namespace {

constexpr const char *kNoteNotSaved = "The note could not be saved. Try again.";
constexpr const char *kNotHighlighted = "The passage could not be highlighted. Try again.";
constexpr const char *kNewKey = "new-";
constexpr const char *kBookmarkKey = "bookmark-";

using Color = std::pair<std::string_view, std::string_view>;
constexpr auto kColors = std::to_array<Color>({
    {"yellow", "Yellow highlight"}, {"green", "Green highlight"}, {"blue", "Blue highlight"}, {"pink", "Pink highlight"},
});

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

bool isBookmark(const Json &mark) { return mark["kind"].string() == "bookmark"; }

std::string markKindText(const Json &mark)
{
    if (isBookmark(mark)) return "Bookmark";
    const auto color = std::ranges::find(kColors, mark["color"].string(), &Color::first);
    return color == kColors.end() ? "Highlight" : std::string(color->second);
}

bool hasChanged(const Failure &failure) { return failure.status == 409 && failure.reason == "book_changed"; }

std::string noteText(const std::string &note) { return note.empty() ? "The note was removed" : "The note was saved"; }

std::expected<std::optional<std::string>, Failure> enteredNote(std::optional<std::string> note)
{
    if (!note) return note;
    std::string text(trimmed(*note));
    if (characterCount(text) > kLongestNote) return refused("note_too_long", "A note has at most 2,000 characters.");
    return text;
}

std::string noMarksYet(bool hasWords, bool namesKey)
{
    return std::string("No bookmarks yet. While you read, press the ribbon in the upper bar") + (namesKey ? " or the key B" : "")
        + (hasWords ? ", or select words to highlight them." : ".");
}

std::string noMarksText(std::string_view words, bool namesKey)
{
    return trimmed(words).empty() ? noMarksYet(true, namesKey) : "No bookmark or highlight has these words.";
}

std::string marksAsText(const std::string &title, const Json::Array &marks, std::string (*placeOf)(const Json &mark))
{
    std::string text = title;
    for (const Json &mark : marks) {
        const std::string passage = mark["text"].string();
        const std::string note = mark["note"].string();
        text += "\n\n" + joinPresent({placeOf(mark) + (isBookmark(mark) ? ", bookmark" : ""), passage.empty() ? "" : "“" + passage + "”",
                                      note.empty() ? "" : "Note: " + note}, "\n");
    }
    return text;
}

MemberMarks::MemberMarks(Loop &loop, ApiClient &api, LiveUpdates &live, OwnChanges &changes, std::string publicationId, MarkRules rules)
    : loop_(loop)
    , api_(api)
    , changes_(changes)
    , publicationId_(std::move(publicationId))
    , rules_(std::move(rules))
    , schedule_(loop, live, [this] { read(); })
{
    schedule_.follow({"marks"});
}

Connection MemberMarks::show()
{
    if (viewers_++ == 0) schedule_.setShown(true);
    if (!loaded_ && !failure_ && !reading_) read();
    return Connection(scope_.callback([this] {
        if (--viewers_ == 0) schedule_.setShown(false);
    }));
}

void MemberMarks::retry()
{
    failure_.reset();
    read();
    changed();
}

std::string_view MemberMarks::keyIn(std::string_view which) const
{
    const bool isOfRow = which.size() > publicationId_.size() && which.starts_with(publicationId_) && which[publicationId_.size()] == '/';
    return isOfRow ? which.substr(publicationId_.size() + 1) : which;
}

Json MemberMarks::keyed(Json mark) const
{
    if (mark.isNull()) return mark;
    const std::string id = mark["publicId"].string();
    const auto made = keys_.find(id);
    mark.set("key", isBookmark(mark) ? kBookmarkKey + rules_.bookmarkKey(mark) : made == keys_.end() ? id : made->second);
    return mark;
}

void MemberMarks::place(Json::Array &marks, std::string_view key, const Json &mark) const
{
    const auto present = std::ranges::find_if(marks, [key](const Json &one) { return one["key"].string() == key; });
    if (mark.isNull()) {
        if (present != marks.end()) marks.erase(present);
    } else if (present != marks.end()) {
        *present = mark;
    } else {
        marks.insert(std::ranges::upper_bound(marks, mark, rules_.isBefore), mark);
    }
}

std::string MemberMarks::idOf(const std::string &key) const
{
    const auto mark = std::ranges::find_if(known_, [&key](const Json &one) { return one["key"].string() == key; });
    if (mark != known_.end()) return (*mark)["publicId"].string();
    // While the marks are not loaded here, the key is the id of a row in the list of all marks.
    return key.starts_with(kNewKey) || key.starts_with(kBookmarkKey) ? std::string() : key;
}

void MemberMarks::read()
{
    if (changing_ > 0) {
        readAfter_ = true;
        return;
    }
    reading_ = true;
    request_.disconnect();
    const auto id = api_.send(getRequest(rules_.path + "/marks"), scope_.callback([this](const ApiAnswer &answer) { answered(answer); }));
    request_ = api_.cancelAtEnd(id);
    schedule_.started();
}

void MemberMarks::answered(const ApiAnswer &answer)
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

int MemberMarks::setPending(const std::string &key, Json mark)
{
    if (!mark.isNull()) mark.set("key", key);
    pending_.insert_or_assign(key, Pending{.change = ++lastChange_, .mark = std::move(mark)});
    return lastChange_;
}

void MemberMarks::endPending(const std::string &key, int change)
{
    if (const auto pending = pending_.find(key); pending != pending_.end() && pending->second.change == change) pending_.erase(pending);
}

void MemberMarks::beginChange()
{
    ++changing_;
    if (!reading_) return;
    request_.disconnect();
    reading_ = false;
    readAfter_ = true;
    schedule_.ended(true);
}

void MemberMarks::endChange()
{
    if (--changing_ > 0 || !std::exchange(readAfter_, false)) return;
    if (viewers_ > 0 || !attempts_.empty()) read();
    else schedule_.expire();
}

void MemberMarks::inTurn(const std::string &key, std::function<void()> send)
{
    const auto [line, isFree] = line_.try_emplace(key);
    if (isFree) send();
    else line->second.push_back(std::move(send));
}

void MemberMarks::endTurn(const std::string &key)
{
    const auto line = line_.find(key);
    if (line == line_.end()) return;
    if (line->second.empty()) {
        line_.erase(line);
        return;
    }
    const std::function<void()> next = std::move(line->second.front());
    line->second.pop_front();
    next();
}

void MemberMarks::change(const std::string &key, Json mark, ApiRequest request, std::string sentence, Json result, Report report)
{
    const int change = setPending(key, std::move(mark));
    inTurn(key, [this, key, change, request = std::move(request), sentence = std::move(sentence), result = std::move(result), report = std::move(report)] {
        send(key, change, request, sentence, result, report);
    });
    arrange();
}

void MemberMarks::changeStored(const std::string &key, Json mark, RequestFor request, std::string sentence, Json result, Report report)
{
    const bool isKnown = !find(key).isNull();
    // Without the marks the id is all there is, and only a removal shows before the server has answered.
    const int change = isKnown || mark.isNull() ? setPending(key, std::move(mark)) : 0;
    inTurn(key, [this, key, change, request = std::move(request), sentence = std::move(sentence), result = std::move(result), report = std::move(report)] {
        const std::string id = idOf(key);
        if (!id.empty()) return send(key, change, request(rules_.markPath + percentEncoded(id)), sentence, result, report);
        endPending(key, change);
        endTurn(key);
        arrange();
        report(refused("mark_gone", key.starts_with(kBookmarkKey) ? "This bookmark is no longer there." : "This highlight is no longer there."));
    });
    arrange();
}

void MemberMarks::send(const std::string &key, int change, ApiRequest request, std::string sentence, Json result, Report report)
{
    beginChange();
    auto settle = scope_.callback([this, key, change](const std::expected<Json, Failure> &outcome) {
        if (outcome) place(known_, key, keyed(*outcome));
        // A request whose answer was lost may have been carried out.
        else readAfter_ = true;
        endPending(key, change);
        endTurn(key);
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

void MemberMarks::edit(std::string_view which, std::optional<std::string> color, std::optional<std::string> note, Json result, Report report)
{
    auto entered = enteredNote(std::move(note));
    if (!entered) return report(std::unexpected(std::move(entered.error())));
    if (color && !isHighlightColor(*color)) return report(refused("invalid_highlight", "There is no such color."));
    Json mark = find(which);
    Json body = Json::object();
    if (color) body.set("color", *color);
    if (*entered) body.set("note", **entered);
    const std::string key(mark.isNull() ? keyIn(which) : mark["key"].string());
    result.set("message", *entered ? noteText(**entered) : std::string());
    changeStored(key, merged(std::move(mark), body), [body](const std::string &path) { return jsonRequest("PUT", path, body); },
                 *entered ? kNoteNotSaved : "The color could not be changed. Try again.", std::move(result), std::move(report));
}

void MemberMarks::addHighlight(Json highlight, Json result, Report report)
{
    if (!isHighlightColor(highlight["color"].string())) return report(refused("invalid_highlight", kNotHighlighted));
    highlight.set("kind", "highlight");
    const std::string key = kNewKey + std::to_string(++made_);
    const int change = setPending(key, highlight);
    Attempt attempt{.key = key, .change = change, .mark = std::move(highlight), .result = std::move(result), .report = std::move(report)};
    // What follows waits for the id.
    line_.try_emplace(key);
    if (isUnclear_) {
        attempts_.push_back(std::move(attempt));
        read();
    } else {
        sendHighlight(std::move(attempt));
    }
    arrange();
}

void MemberMarks::sendHighlight(Attempt attempt)
{
    beginChange();
    Json body = Json::object({{"color", attempt.mark["color"]}, {"note", attempt.mark["note"]}});
    if (rules_.sendsText) body.set("text", attempt.mark["text"]);
    for (const std::string &member : rules_.place) body.set(member, attempt.mark[member]);
    if (!revision_.empty()) body.set("revision", revision_);
    changes_.send(jsonRequest("POST", rules_.path + "/highlights", body), kNotHighlighted,
                  scope_.callback([this, attempt = std::move(attempt)](std::expected<Json, Failure> outcome) mutable {
        highlightAnswered(std::move(attempt), std::move(outcome));
    }));
}

void MemberMarks::highlightAnswered(Attempt attempt, std::expected<Json, Failure> outcome)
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

void MemberMarks::finish(Attempt attempt, std::expected<Json, Failure> outcome)
{
    std::string id;
    if (outcome) {
        id = (*outcome)["publicId"].string();
        place(known_, id, {});
        keys_.insert_or_assign(id, attempt.key);
        place(known_, attempt.key, keyed(*outcome));
    }
    endPending(attempt.key, attempt.change);
    endTurn(attempt.key);
    arrange();
    if (outcome) attempt.report(attempt.result.set("markId", id));
    else attempt.report(std::unexpected(std::move(outcome.error())));
}

void MemberMarks::settleAttempts(std::set<std::string> before)
{
    for (Attempt &attempt : std::exchange(attempts_, {})) {
        const auto made = std::ranges::find_if(known_, [&](const Json &mark) {
            const auto isSame = [&](const std::string &member) { return mark[member] == attempt.mark[member]; };
            return isSame("kind") && isSame("color") && std::ranges::all_of(rules_.place, isSame) && !before.contains(mark["publicId"].string());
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

void MemberMarks::arrange()
{
    marks_ = known_;
    for (const auto &[key, pending] : pending_) place(marks_, key, pending.mark);
    changed();
}

const Json &MemberMarks::find(std::string_view which) const
{
    static const Json none;
    const std::string_view key = keyIn(which);
    if (key.empty()) return none;
    const auto mark = std::ranges::find_if(marks_, [key](const Json &one) { return one["key"].string() == key || one["publicId"].string() == key; });
    return mark == marks_.end() ? none : *mark;
}

ResourceState MemberMarks::state() const
{
    ResourceState state;
    state.loading = !loaded_ && !failure_;
    state.failure = failure_;
    state.rows = marks_;
    state.total = static_cast<std::int64_t>(marks_.size());
    return state;
}

} // namespace baander::client
