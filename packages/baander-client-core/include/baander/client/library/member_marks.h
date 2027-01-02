#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/own_changes.h"
#include "baander/client/library/reload_schedule.h"
#include "baander/client/library/resource.h"

#include <cstddef>
#include <deque>
#include <expected>
#include <functional>
#include <map>
#include <optional>
#include <set>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** The characters that a note may have. */
inline constexpr std::size_t kLongestNote = 2000;

/** The colours of a highlight in the order of the bar, each with `value` and `label`. */
const Json &highlightColors();
bool isHighlightColor(std::string_view name);

bool isBookmark(const Json &mark);
/** `Bookmark` or `Yellow highlight` */
std::string markKindText(const Json &mark);
/** What was done to a note. */
std::string noteText(const std::string &note);
/** Whether the server refuses a place because it was counted in a text that has changed since. */
bool hasChanged(const Failure &failure);
/** The note as it is sent, or why it cannot be. */
std::expected<std::optional<std::string>, Failure> enteredNote(std::optional<std::string> note);

/** What to say while there are no marks. With `namesKey` there is a keyboard, and the sentence names the key as well. */
std::string noMarksYet(bool hasWords, bool namesKey);
/** What to say when the words of the filter are in none of them, or else noMarksYet(). */
std::string noMarksText(std::string_view words, bool namesKey);

/** All of these as one text below the title, each with the name of its place, its passage and its note. */
std::string marksAsText(const std::string &title, const Json::Array &marks, std::string (*placeOf)(const Json &mark));

/** What the marks of an issue and those of a book have apart. */
struct MarkRules
{
    /** The address of the issue or the book, with its marks and highlights below it. */
    std::string path;
    /** The id of a mark follows this address. */
    std::string markPath;
    /** The key of a bookmark, whose place no other one of the publication has. */
    std::string (*bookmarkKey)(const Json &mark) = nullptr;
    /** The order in the publication. */
    bool (*isBefore)(const Json &mark, const Json &other) = nullptr;
    /** The members that say where a highlight lies. */
    std::vector<std::string> place{};
    /** Whether a new highlight has its words along. The server of books takes them from the book. */
    bool sendsText = false;
};

/**
 * The bookmarks and highlights that the member has made in one issue or book. A change shows at once, and goes back when the
 * server refuses it. Those of the member's other devices come through the live updates while somebody looks.
 *
 * An answer that the server may have given before a change of this device is not believed, so a read never takes back
 * what was pressed. The changes of one mark go one after the other, because the server works on several requests at a time.
 *
 * Each request for a highlight makes one more. When it is unclear whether one arrived, the marks are read before
 * anything else is sent: a highlight that is there was made by it.
 */
class MemberMarks
{
public:
    /** What was changed and a sentence for the notice, and for a removal what brings the mark back. */
    using Report = std::function<void(std::expected<Json, Failure>)>;
    /** Makes the request for a mark with this address. */
    using RequestFor = std::function<ApiRequest(const std::string &path)>;

    /** The first four have to outlive it. `changes` sends, so that a change arrives also when this has gone by then. */
    MemberMarks(Loop &loop, ApiClient &api, LiveUpdates &live, OwnChanges &changes, std::string publicationId, MarkRules rules);
    MemberMarks(const MemberMarks &) = delete;
    MemberMarks &operator=(const MemberMarks &) = delete;

    /** Somebody looks at the marks until the connection ends. The first one reads them. */
    [[nodiscard]] Connection show();
    /** Reads them again, as after a failure. */
    void retry();

    /**
     * Shows `mark` under the key, or nothing there for null, and sends the request. `result` is what the report says when the
     * server has accepted it, and `sentence` what to say when it gives no reason.
     */
    void change(const std::string &key, Json mark, ApiRequest request, std::string sentence, Json result, Report report);
    /** The same for a mark that the server has. The request waits for the id of one that was made just now. */
    void changeStored(const std::string &key, Json mark, RequestFor request, std::string sentence, Json result, Report report);
    /** Changes the note of the mark with this key or id, or the colour of a highlight. What is not given stays, and `result` gets the message. */
    void edit(std::string_view which, std::optional<std::string> color, std::optional<std::string> note, Json result, Report report);
    /** `highlight` is as the server has them. The report has the `markId`. */
    void addHighlight(Json highlight, Json result, Report report);

    /** The version of the text that places are counted in, which goes along with each new mark. Empty for a publication without. */
    void setRevision(std::string revision) { revision_ = std::move(revision); }
    const std::string &revision() const { return revision_; }

    const std::string &publicationId() const { return publicationId_; }
    const std::string &path() const { return rules_.path; }
    /** The key of a row without the publication before it. */
    std::string_view keyIn(std::string_view which) const;
    /** The mark with this key or id, or null. */
    const Json &find(std::string_view which) const;
    /** Whether the server has yet to answer to a change of the mark with this key. */
    bool isPending(std::string_view key) const { return pending_.contains(key); }
    /** All of them in their order, each with its `key`. Those of one place are in the order they were made, so that the last one lies on top. */
    const Json::Array &all() const { return marks_; }
    bool isLoaded() const { return loaded_; }
    /** As a list that is read from the server, with `all()` as its rows. */
    ResourceState state() const;
    /** Another one, or another failure to read them. */
    Signal<> changed;

private:
    /** What stands under a key while the server has yet to say so. */
    struct Pending
    {
        int change = 0;
        /** Null for a mark that was removed. */
        Json mark{};
    };
    /** A highlight on its way to the server. */
    struct Attempt
    {
        std::string key;
        int change = 0;
        Json mark;
        Json result;
        Report report;
        /** Of the request whose answer was lost, nothing for one that waits to be sent. */
        std::optional<Failure> failure{};
    };

    /** The mark with its key, which stays the one that it had before the server gave it an id. */
    Json keyed(Json mark) const;
    /** Puts the mark in the place of the one with its key or behind those of its place, and takes that one out for null. */
    void place(Json::Array &marks, std::string_view key, const Json &mark) const;
    /** The id that the server has given to the mark with this key, or an empty text. */
    std::string idOf(const std::string &key) const;

    void read();
    void answered(const ApiAnswer &answer);
    /** Shows the mark under the key until the change with the returned number has its answer. */
    int setPending(const std::string &key, Json mark);
    void endPending(const std::string &key, int change);
    void beginChange();
    void endChange();
    /** Calls it once nothing for the mark with this key is on its way. */
    void inTurn(const std::string &key, std::function<void()> send);
    void endTurn(const std::string &key);
    void send(const std::string &key, int change, ApiRequest request, std::string sentence, Json result, Report report);

    void sendHighlight(Attempt attempt);
    void highlightAnswered(Attempt attempt, std::expected<Json, Failure> outcome);
    void finish(Attempt attempt, std::expected<Json, Failure> outcome);
    /** Looks for the attempts among the marks that were read. `before` has the ids that were known earlier. */
    void settleAttempts(std::set<std::string> before);

    /** Makes the shown marks of the known and the pending ones, and tells of them. */
    void arrange();

    Loop &loop_;
    ApiClient &api_;
    OwnChanges &changes_;
    std::string publicationId_;
    std::string revision_;
    MarkRules rules_;
    /** In their order, as the server has them. */
    Json::Array known_;
    std::map<std::string, Pending, std::less<>> pending_;
    /** The keys of the highlights that were made here, by their ids. */
    std::map<std::string, std::string, std::less<>> keys_;
    /** Those that the marks have to be read for, before they are sent or given up. */
    std::vector<Attempt> attempts_;
    /** What waits for the answer to an earlier change of the same mark, by its key. */
    std::map<std::string, std::deque<std::function<void()>>> line_;
    /** The known ones with the pending changes. */
    Json::Array marks_;
    int made_ = 0;
    /** It is unclear which highlights the server has, so no other one is sent before the marks were read. */
    bool isUnclear_ = false;
    bool loaded_ = false;
    std::optional<Failure> failure_;
    int viewers_ = 0;
    int changing_ = 0;
    int lastChange_ = 0;
    /** A read was given up for a change and has to be made after it. */
    bool readAfter_ = false;
    bool reading_ = false;
    Connection request_;
    ReloadSchedule schedule_;
    Scope scope_;
};

} // namespace baander::client
