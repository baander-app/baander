#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/library/metadata_form.h"

#include <functional>
#include <memory>
#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/** The edits of one album, artist or song. Each value is an object with fields by the server's names. */
struct MetadataDraftState
{
    /** `album`, `artist` or `song`; empty without an item. */
    std::string kind;
    std::string publicId;
    /** The server's values that the edits are based on. */
    Json stored = Json::object();
    /** The edits of the running save. */
    std::optional<Json> sending;
    Json edits = Json::object();
    /** The server's value of each field that was edited here and has changed there. */
    Json conflicts = Json::object();
    /** Why the last save was refused. Its edits are among the edits again. */
    std::optional<Failure> failure;

    /** The value to show. */
    const Json &value(std::string_view field) const;
    bool isLocked(std::string_view field) const;
    /** Why the server would not take the edit of this field; empty when it would. */
    std::string problem(std::string_view field) const;
};

/**
 * What a form shows: `kind`, `publicId`, `title`, `fields` by name, the names in `lockedFields`, `locks` with
 * each field that can be locked, `conflicts` in words, `saving` and the sentence `saveError`.
 */
Json toJson(const MetadataDraftState &state);

/** What has become of the edits of an item, which may no longer be the shown one. */
struct MetadataNews
{
    enum class Tone { Success, Warning, Error };
    std::string kind;
    /** The new values of the item once they are saved, or null. */
    Json item;
    std::string message;
    Tone tone = Tone::Success;
};

Json toJson(const MetadataNews &news);

/**
 * The unsaved edits of one item and the requests that save them. An edit is saved 800 ms after the last
 * change, with the edited fields only, and a lock at once. One save runs at a time.
 *
 * A field without an edit follows the server. One that was edited here and has changed there is a conflict,
 * and nothing is saved until the person has chosen a side.
 */
class MetadataDraft
{
public:
    /** Both have to outlive it. */
    MetadataDraft(Loop &loop, ApiClient &api) : loop_(loop), api_(api), autosave_(loop, [this] { save(); }) {}

    const MetadataDraftState &state() const { return state_; }

    /**
     * Takes the version of an item that the server gave. Another item than the shown one takes its place, and
     * one of a kind without a form leaves the draft empty.
     */
    void receive(const std::string &kind, const std::string &publicId, const Json &item);
    /** False when the shown item has no such field or it takes no edits. A number may come as text. */
    bool edit(std::string_view field, Json value);
    void setLocked(const std::string &field, bool locked);
    void save();
    /** Settles the conflicts for the person's edits. */
    void keep();
    /** Settles the conflicts for the server's values. */
    void adopt();
    /**
     * Lets go of the item. Edits that were not sent yet are saved now, after a save that is still running.
     * Edits in conflict are dropped, because the person has not said which side to keep.
     */
    void leave();

    Signal<> changed;
    Signal<const MetadataNews &> news;

private:
    /** One save. What is left of the edits when the person leaves during it follows it. */
    struct Run
    {
        std::function<void()> next;
    };
    using Saved = std::function<void(const std::optional<Failure> &failure, const Json &item)>;

    void set(const std::string &field, Json value);
    /** The edits that the server would take, out of the state's edits; the others stay there. */
    static Json takeSendable(MetadataDraftState &state);
    void send(const std::string &kind, const std::string &publicId, const Json &changes, Saved saved);
    void settle(bool keepEdits);

    Loop &loop_;
    ApiClient &api_;
    MetadataDraftState state_;
    /** The key of the account that opened the item. */
    std::shared_ptr<DpopKey> account_;
    std::shared_ptr<Run> run_;
    Timer autosave_;
    Scope scope_;
};

} // namespace baander::client
