#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/library/own_changes.h"
#include "baander/client/library/resource.h"

#include <cstddef>
#include <functional>
#include <memory>
#include <optional>
#include <string>
#include <vector>

namespace baander::client {

/** What a member fills in for a new playlist. */
struct NewPlaylist
{
    std::string name;
    std::string description{};
    /** It finds its songs by its rules, each with `field`, `operator` and `value`. */
    bool isSmart = false;
    Json::Array rules{};
    /** The ids of its first songs. */
    std::vector<std::string> songs{};
};

/** The covers that stand for a playlist. Four make a square, and fewer do not, so the first of them stands alone. */
Json artworkUrls(const Json &playlist);
/**
 * A playlist in a list gets `songsText`; `artworkUrls`, four covers, or one, or none; `detailText` with its description before that; `isOwned` and
 * `isShared`, both false without a `viewer`, the id of the member who looks; and `takesSongs`, which
 * is true as well while nobody says who looks.
 */
void describePlaylist(Json &playlist, const std::string &viewer);
/**
 * The one playlist of a page gets `artworkUrls` too, and `detailText`, now with its length; `isOwned`, `isCollaborator`,
 * `mayEditSongs` and `mayLeave`; and `playable`, whether one of its songs can be played. Its songs get what
 * describeSong() adds, `numberText` and `creditText`, their artist and album.
 */
void describePlaylistPage(Json &playlist, const std::string &viewer);

/**
 * What a rule can be made of: `fields` and `operators`, each with a `value` and a `label`; an operator also
 * `needsValue`. `most` rules fit into a playlist, and `longest` characters into a value.
 */
Json playlistRules();

/**
 * `order` with the `moved` songs together, in the order that they have in it, in front of the song that is at `gap` now;
 * the number of songs stands for the end.
 */
std::vector<std::string> movedTogether(const std::vector<std::string> &order, const std::vector<std::string> &moved, std::size_t gap);

/**
 * Changes playlists. What shows them is held meanwhile and shows the change once the server has it. An
 * operation reports a value with a `message` for the member.
 */
class Playlists
{
public:
    using Report = OwnChanges::Report;

    static constexpr std::size_t kMostRules = 50;

    /** Both have to outlive it. */
    Playlists(Loop &loop, ApiClient &api) : changes_(loop, api) {}

    void follow(Resource &resource, Scope &scope) { changes_.follow(resource, scope); }

    /** The value has the `playlist`, and a `notice` when its songs could not be added. */
    void create(NewPlaylist wanted, Report report);
    /** `values` has the members to change: `name`, `description`, `isPublic` and `isCollaborative`. */
    void update(const std::string &playlist, const Json &values, Report report);
    void remove(const std::string &playlist, Report report);

    /**
     * Adds the songs in order, without those that the playlist has already, and stops at the first one that is refused.
     * The failure then says how many were added. The value has the ids of the `added` ones.
     */
    void addSongs(const std::string &playlist, const std::vector<std::string> &songs, Report report);
    /**
     * Stops at the first song that is refused, and fails when that is the very first. The value has the ids of the
     * `removed` ones, which restoreSongs() takes, and a `message` that also says what stopped the rest. `refusal`
     * has the `code` of that failure, and is null without one.
     */
    void removeSongs(const std::string &playlist, std::vector<std::string> songs, Report report);
    /** Takes a removal back: adds the `removed` songs, and puts the playlist into `order` as far as it still has the songs. */
    void restoreSongs(const std::string &playlist, const std::vector<std::string> &removed, std::vector<std::string> order, Report report);
    /** `songs` is the new order of all songs, and `revision` that of the playlist it was made from. */
    void reorder(const std::string &playlist, const std::vector<std::string> &songs, const std::string &revision, Report report);

    void addCollaborator(const std::string &playlist, const std::string &member, Report report);
    void removeCollaborator(const std::string &playlist, const std::string &member, Report report);
    void leave(const std::string &playlist, const std::string &viewer, Report report);

private:
    struct Batch;

    void addAll(const std::string &playlist, std::vector<std::string> songs, std::function<void(std::size_t done, std::optional<Failure>)> ended);
    void next(const std::shared_ptr<Batch> &batch);

    OwnChanges changes_;
};

} // namespace baander::client
