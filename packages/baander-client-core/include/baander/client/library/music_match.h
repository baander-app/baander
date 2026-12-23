#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"

#include <expected>
#include <functional>
#include <map>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

struct MusicMatchState
{
    /** `album`, `song` or `artist`; empty without an item. */
    std::string itemType;
    std::string publicId;
    /** What was searched for, as the server understood it. */
    std::string title;
    std::string artist;
    bool searching = false;
    std::string searchError;
    /** As of musicCandidates(); null before the first answer. */
    Json candidates;

    /** The candidate that the item is compared with, or empty. */
    std::string candidate;
    bool comparing = false;
    std::string comparisonError;
    bool compared = false;
    /** Names what has changed since the comparison that this one replaced. */
    std::string notice;
    /** By the key of a row or of an artist action. */
    std::map<std::string, bool> ticks;
    /** The keys of the merges and removals that stand: each needs every credits row that it names to be ticked. */
    std::vector<std::string> artistActions;

    bool applying = false;
    std::string applyError;
    /** The item has changed since the comparison, which has to be read again before an apply. */
    bool stale = false;
};

/** The state, with the sentence `nothingFound` for a search without candidates. */
Json toJson(const MusicMatchState &state);

/**
 * Matches one album, song or artist with MusicBrainz: a search for candidates, the comparison with the one
 * that was picked, and an apply that writes the ticked rows.
 */
class MusicMatch
{
public:
    /** Both have to outlive it. */
    MusicMatch(Loop &loop, ApiClient &api) : loop_(loop), api_(api) {}
    ~MusicMatch();
    MusicMatch(const MusicMatch &) = delete;
    MusicMatch &operator=(const MusicMatch &) = delete;

    const MusicMatchState &state() const { return state_; }
    /** As of comparisonRows(); empty without a comparison. */
    const Json &rows() const { return rows_; }

    /** Searches for the candidates of another item, by its tags. */
    void open(std::string itemType, std::string publicId, std::string title, std::string artist);
    /** Lets go of the item. An apply that is on its way still reports. */
    void close();
    /** Searches by this title, and by this artist for an album or a song. */
    void search(std::string title, std::string artist);
    void pick(std::string candidate);
    /** Reads the comparison with the picked candidate again; every tick goes back to its default. */
    void compare();
    void back();
    void tick(const std::string &key, bool on);

    /** What the server has written, with a `message` that names it. */
    using Applied = std::function<void(std::expected<Json, Failure>)>;
    /** False without a comparison and during another apply. */
    bool apply(Applied applied);

    Signal<> changed;
    Signal<> rowsChanged;

private:
    void readCandidates(const Json &query);
    /** Sends a read, and drops the one before: only the newest is answered. */
    void read(const char *what, const Json &query, std::function<void(const ApiAnswer &)> answered);
    void drop();
    void show(const Json &comparison);
    void clearComparison();
    /** The rows of fields and of credits that can be written: a track that has no counterpart is not. */
    std::vector<const Json *> writable(bool credits) const;
    void findStanding();
    Json applyBody() const;
    std::string path(const char *what) const;

    Loop &loop_;
    ApiClient &api_;
    MusicMatchState state_;
    Json comparison_;
    Json rows_ = Json::array();
    ApiClient::RequestId asked_ = 0;
    /** Another one is another item, or the same opened again. */
    int opening_ = 0;
    Scope scope_;
};

} // namespace baander::client
