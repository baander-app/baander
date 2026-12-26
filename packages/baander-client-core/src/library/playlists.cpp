#include "baander/client/library/playlists.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/library/music.h"

#include <algorithm>
#include <array>
#include <expected>
#include <functional>
#include <iterator>
#include <map>
#include <optional>
#include <set>
#include <string_view>
#include <utility>

namespace baander::client {

namespace {

constexpr std::size_t kLongestName = 255;
constexpr std::size_t kLongestDescription = 2000;
constexpr std::size_t kLongestValue = 255;
/** The covers that make a square. */
constexpr std::size_t kSquare = 4;
constexpr const char *kTooManyRules = "A smart playlist holds at most 50 rules.";

struct Choice
{
    const char *value;
    const char *label;
    bool needsValue = true;
};

constexpr auto kFields = std::to_array<Choice>({
    {"genre", "Genre"}, {"year", "Year"}, {"artist", "Artist"}, {"album", "Album"}, {"play_count", "Play Count"},
    {"date_added", "Date Added"}, {"duration", "Duration"},
});

constexpr auto kOperators = std::to_array<Choice>({
    {"equals", "Equals"}, {"not_equals", "Does not equal"}, {"contains", "Contains"}, {"greater_than", "Greater than"},
    {"less_than", "Less than"}, {"is_empty", "Is empty", false}, {"is_not_empty", "Is not empty", false},
});

std::string pathOf(const std::string &playlist, std::string_view part = {})
{
    return "/api/playlists/" + percentEncoded(playlist) + std::string(part);
}

std::unexpected<Failure> refused(std::string sentence)
{
    return client::refused("invalid_playlist", std::move(sentence));
}

/** The text as the server takes it. */
std::expected<Json, Failure> nameOf(const std::string &text, const char *whenEmpty)
{
    const std::string_view name = trimmed(text);
    if (name.empty()) return refused(whenEmpty);
    if (characterCount(name) > kLongestName) return refused("Playlist name must be 255 characters or fewer.");
    return name;
}

std::expected<Json, Failure> descriptionOf(const std::string &text)
{
    const std::string_view description = trimmed(text);
    if (characterCount(description) > kLongestDescription) return refused("Description must be 2000 characters or fewer.");
    return description.empty() ? Json() : Json(description);
}

std::expected<Json, Failure> rulesOf(const Json::Array &wanted)
{
    if (wanted.size() > Playlists::kMostRules) return refused(kTooManyRules);
    Json rules = Json::array();
    for (const Json &rule : wanted) {
        const std::string comparison = rule["operator"].string("equals");
        const auto known = std::ranges::find(kOperators, comparison, [](const Choice &choice) { return std::string_view(choice.value); });
        const std::string value = known != kOperators.end() && !known->needsValue ? std::string() : rule["value"].string();
        if (characterCount(value) > kLongestValue) return refused("A smart rule value must be 255 characters or fewer.");
        rules.append(Json::object({{"field", rule["field"].string("genre")}, {"operator", comparison}, {"value", value}}));
    }
    return rules;
}

OwnChanges::Report saying(std::string message, Playlists::Report report)
{
    return [message = std::move(message), report = std::move(report)](std::expected<Json, Failure> outcome) {
        if (!outcome) return report(std::move(outcome));
        report(Json::object({{"message", message}}));
    };
}

bool isCollaborator(const Json &playlist, const std::string &viewer)
{
    return !viewer.empty() && std::ranges::contains(playlist["collaboratorPublicIds"].items(), Json(viewer));
}

bool isOwner(const Json &playlist, const std::string &viewer)
{
    return !viewer.empty() && playlist["ownerPublicId"].string() == viewer;
}

/** The songs of a smart playlist follow from its rules. */
bool mayEditSongs(const Json &playlist, const std::string &viewer)
{
    return !playlist["isSmart"].boolean()
        && (isOwner(playlist, viewer) || (isCollaborator(playlist, viewer) && playlist["isCollaborative"].boolean()));
}

std::vector<std::string> songsOf(const Json &playlist)
{
    std::vector<std::string> ids;
    for (const Json &song : playlist["songs"].items()) ids.push_back(song["publicId"].string());
    return ids;
}

/** Each of `songs` once, and none of `others`. */
std::vector<std::string> without(const std::vector<std::string> &songs, const std::vector<std::string> &others)
{
    std::set<std::string_view> seen(others.begin(), others.end());
    std::vector<std::string> rest;
    for (const std::string &song : songs) {
        if (seen.insert(song).second) rest.push_back(song);
    }
    return rest;
}

Json idList(const std::vector<std::string> &ids)
{
    Json list = Json::array();
    for (const std::string &id : ids) list.append(id);
    return list;
}

/** Why a change of several songs stopped, after what went through before. */
Failure stoppedAfter(std::size_t done, std::size_t count, const std::string &what, Failure why)
{
    if (done > 0) {
        why.message = std::to_string(done) + " of " + std::to_string(count) + " songs " + (done == 1 ? "was " : "were ") + what + ". " + why.message;
        why.explained = true;
    }
    return why;
}

/** Four covers make a square, and fewer do not, so the first of them stands alone. */
Json artworkUrls(const Json &playlist)
{
    Json urls = Json::array();
    for (const Json &cover : playlist["coverImages"].items()) {
        if (std::string url = cover["url"].string(); !url.empty() && urls.size() < kSquare) urls.append(std::move(url));
    }
    return urls.size() == kSquare || urls.size() == 0 ? urls : Json::array({urls.at(0)});
}

} // namespace

std::vector<std::string> movedTogether(const std::vector<std::string> &order, const std::vector<std::string> &moved, std::size_t gap)
{
    const std::set<std::string_view> all(moved.begin(), moved.end());
    const auto isMoved = [&all](const std::string &song) { return all.contains(song); };
    const auto split = order.begin() + static_cast<std::ptrdiff_t>(std::min(gap, order.size()));
    std::vector<std::string> result;
    std::ranges::remove_copy_if(order.begin(), split, std::back_inserter(result), isMoved);
    std::ranges::copy_if(order, std::back_inserter(result), isMoved);
    std::ranges::remove_copy_if(split, order.end(), std::back_inserter(result), isMoved);
    return result;
}

void describePlaylist(Json &playlist, const std::string &viewer)
{
    const std::string songs = countText(playlist["songCount"].integer(), "song", "songs");
    playlist.set("songsText", songs);
    playlist.set("artworkUrls", artworkUrls(playlist));
    playlist.set("detailText", dotted({playlist["description"].string(), songs}));
    playlist.set("isOwned", isOwner(playlist, viewer));
    playlist.set("isShared", !viewer.empty() && !isOwner(playlist, viewer));
    playlist.set("takesSongs", viewer.empty() ? !playlist["isSmart"].boolean() : mayEditSongs(playlist, viewer));
}

void describePlaylistPage(Json &playlist, const std::string &viewer)
{
    if (!playlist["songs"].isArray()) playlist.set("songs", Json::array());
    Json::Array &songs = playlist.member("songs").mutableItems();
    double length = 0;
    bool playable = false;
    for (std::size_t i = 0; i < songs.size(); ++i) {
        Json &song = songs[i];
        describeSong(song);
        song.set("numberText", std::to_string(song["position"].integer(static_cast<std::int64_t>(i)) + 1));
        song.set("creditText", dotted({song["artistName"].maybeString().value_or("Unknown artist"), song["albumName"].string()}));
        length += std::max(0.0, song["length"].number());
        playable = playable || song["available"].boolean(true);
    }
    const auto count = static_cast<std::int64_t>(songs.size());
    playlist.set("detailText", dotted({playlist["description"].string(), countText(count, "song", "songs"), roughLength(length),
                                       playlist["isSmart"].boolean() ? "Smart" : ""}));
    playlist.set("artworkUrls", artworkUrls(playlist));
    playlist.set("playable", playable);
    playlist.set("isOwned", isOwner(playlist, viewer));
    playlist.set("isCollaborator", isCollaborator(playlist, viewer));
    playlist.set("mayEditSongs", mayEditSongs(playlist, viewer));
    playlist.set("mayLeave", isCollaborator(playlist, viewer) && !isOwner(playlist, viewer));
}

Json playlistRules()
{
    Json fields = Json::array();
    for (const Choice &field : kFields) fields.append(Json::object({{"value", field.value}, {"label", field.label}}));
    Json operators = Json::array();
    for (const Choice &choice : kOperators) {
        operators.append(Json::object({{"value", choice.value}, {"label", choice.label}, {"needsValue", choice.needsValue}}));
    }
    return Json::object({{"fields", std::move(fields)}, {"operators", std::move(operators)},
                         {"most", Playlists::kMostRules}, {"longest", kLongestValue}, {"full", kTooManyRules}});
}

void Playlists::create(NewPlaylist wanted, Report report)
{
    auto name = nameOf(wanted.name, "Playlist name is required.");
    if (!name) return report(std::unexpected(std::move(name.error())));
    auto description = descriptionOf(wanted.description);
    if (!description) return report(std::unexpected(std::move(description.error())));
    auto rules = rulesOf(wanted.isSmart ? wanted.rules : Json::Array());
    if (!rules) return report(std::unexpected(std::move(rules.error())));

    const Json body = Json::object({
        {"name", std::move(*name)},
        {"description", std::move(*description)},
        {"isPublic", false},
        {"isCollaborative", false},
        {"isSmart", wanted.isSmart},
        {"smartRules", std::move(*rules)},
    });
    // What shows the playlists waits for the first songs too.
    const auto held = std::make_shared<Connection>(changes_.hold());
    changes_.send(jsonRequest("POST", "/api/playlists/", body), "Failed to create playlist.",
                  [this, held, wanted = std::move(wanted), report = std::move(report)](std::expected<Json, Failure> created) {
        if (!created || wanted.songs.empty()) held->disconnect();
        if (!created) return report(std::move(created));
        Json value = Json::object({{"playlist", *created}, {"message", wanted.isSmart ? "Smart playlist created." : "Playlist created."}, {"notice", ""}});
        if (wanted.songs.empty()) return report(std::move(value));
        const std::string id = (*created)["publicId"].string();
        if (id.empty()) {
            held->disconnect();
            return report(refused("The created playlist has no public id."));
        }
        addAll(id, wanted.songs, [held, value = std::move(value), report, count = wanted.songs.size()](std::size_t done, std::optional<Failure> stopped) mutable {
            held->disconnect();
            if (stopped) {
                const Failure why = stoppedAfter(done, count, "added", std::move(*stopped));
                value.set("notice", why.explained ? why.message : "Playlist created, but the song could not be added.");
            } else {
                value.set("message", addedText(count, count, value["playlist"]["name"].maybeString().value_or("the playlist")));
            }
            report(std::move(value));
        });
    });
}

void Playlists::update(const std::string &playlist, const Json &values, Report report)
{
    Json body = Json::object();
    if (values.contains("name")) {
        auto name = nameOf(values["name"].string(), "Playlist name cannot be empty.");
        if (!name) return report(std::unexpected(std::move(name.error())));
        body.set("name", std::move(*name));
    }
    if (values.contains("description")) {
        auto description = descriptionOf(values["description"].string());
        if (!description) return report(std::unexpected(std::move(description.error())));
        body.set("description", std::move(*description));
    }
    for (const char *name : {"isPublic", "isCollaborative"}) {
        if (const auto value = values[name].maybeBoolean()) body.set(name, *value);
    }
    changes_.send(jsonRequest("PATCH", pathOf(playlist), body), "The playlist could not be updated.", saying("Playlist updated.", std::move(report)));
}

void Playlists::remove(const std::string &playlist, Report report)
{
    changes_.send(deleteRequest(pathOf(playlist)), "Failed to delete playlist.", saying("Playlist deleted.", std::move(report)));
}

/** One request for each song, one after the other. */
struct Playlists::Batch
{
    std::vector<std::string> songs;
    std::function<ApiRequest(const std::string &song)> request;
    const char *sentence;
    /** How many went through, and what stopped the rest. */
    std::function<void(std::size_t done, std::optional<Failure> stopped)> ended;
    Connection held;
    std::size_t done = 0;
};

void Playlists::next(const std::shared_ptr<Batch> &batch)
{
    if (batch->done == batch->songs.size()) {
        batch->held.disconnect();
        return batch->ended(batch->done, {});
    }
    changes_.send(batch->request(batch->songs[batch->done]), batch->sentence, [this, batch](std::expected<Json, Failure> outcome) {
        if (outcome) {
            ++batch->done;
            return next(batch);
        }
        batch->held.disconnect();
        batch->ended(batch->done, std::move(outcome.error()));
    });
}

void Playlists::addAll(const std::string &playlist, std::vector<std::string> songs,
                       std::function<void(std::size_t done, std::optional<Failure>)> ended)
{
    next(std::make_shared<Batch>(Batch{
        .songs = std::move(songs),
        .request = [playlist](const std::string &song) { return jsonRequest("POST", pathOf(playlist, "/songs"), Json::object({{"songId", song}})); },
        .sentence = "Failed to add song to playlist.",
        .ended = std::move(ended),
        .held = changes_.hold(),
    }));
}

void Playlists::addSongs(const std::string &playlist, const std::vector<std::string> &songs, Report report)
{
    if (songs.empty()) return report(refused("There are no songs to add."));
    const auto held = std::make_shared<Connection>(changes_.hold());
    changes_.send(getRequest(pathOf(playlist)), "Failed to add song to playlist.",
                  [this, held, playlist, songs, report = std::move(report)](std::expected<Json, Failure> shown) {
        if (!shown) {
            held->disconnect();
            return report(std::move(shown));
        }
        const std::string name = (*shown)["name"].maybeString().value_or("the playlist");
        const std::vector<std::string> present = songsOf(*shown);
        const std::vector<std::string> wanted = without(songs, {});
        const std::vector<std::string> missing = without(songs, present);
        addAll(playlist, missing, [held, name, missing, wanted = wanted.size(), report](std::size_t done, std::optional<Failure> stopped) {
            held->disconnect();
            if (stopped) return report(std::unexpected(stoppedAfter(done, missing.size(), "added to " + name, std::move(*stopped))));
            report(Json::object({{"message", addedText(missing.size(), wanted, name)}, {"added", idList(missing)}}));
        });
    });
}

void Playlists::removeSongs(const std::string &playlist, std::vector<std::string> songs, Report report)
{
    if (songs.empty()) return report(refused("There are no songs to remove."));
    next(std::make_shared<Batch>(Batch{
        .songs = songs,
        .request = [playlist](const std::string &song) { return deleteRequest(pathOf(playlist, "/songs/") + percentEncoded(song)); },
        .sentence = "The song could not be removed.",
        .ended = [songs, report = std::move(report)](std::size_t done, std::optional<Failure> stopped) {
            if (stopped && done == 0) return report(std::unexpected(std::move(*stopped)));
            const Json refusal = stopped ? Json::object({{"code", stopped->code}}) : Json();
            std::string message = done == 1 ? "Song removed." : std::to_string(done) + " songs removed.";
            if (stopped) message = stoppedAfter(done, songs.size(), "removed", std::move(*stopped)).message;
            const std::vector<std::string> removed(songs.begin(), songs.begin() + static_cast<std::ptrdiff_t>(done));
            report(Json::object({{"message", std::move(message)}, {"removed", idList(removed)}, {"refusal", refusal}}));
        },
        .held = changes_.hold(),
    }));
}

void Playlists::restoreSongs(const std::string &playlist, const std::vector<std::string> &removed, std::vector<std::string> order, Report report)
{
    const auto held = std::make_shared<Connection>(changes_.hold());
    const auto told = [held, report = std::move(report)](std::expected<Json, Failure> outcome) {
        held->disconnect();
        report(std::move(outcome));
    };
    addAll(playlist, removed, [this, playlist, order = std::move(order), told, count = removed.size()](std::size_t done, std::optional<Failure> stopped) {
        if (stopped && done == 0) return told(std::unexpected(std::move(*stopped)));
        std::expected<Json, Failure> back = Json::object({{"message", count == 1 ? "The song is back in the playlist." : std::to_string(count) + " songs are back in the playlist."}});
        if (stopped) back = std::unexpected(stoppedAfter(done, count, "put back", std::move(*stopped)));
        // Those that are back stand at the end for now, also when others were refused.
        const auto placed = [told, back](std::expected<Json, Failure> outcome) {
            if (outcome || !back) return told(back);
            outcome.error().message = "The songs are back, but at the end of the playlist.";
            told(std::move(outcome));
        };
        changes_.send(getRequest(pathOf(playlist)), "Could not load the playlist.", [this, playlist, order, placed](std::expected<Json, Failure> shown) {
            if (!shown) return placed(std::move(shown));
            const std::vector<std::string> present = songsOf(*shown);
            const std::set<std::string_view> known(present.begin(), present.end());
            std::vector<std::string> wanted = order;
            std::erase_if(wanted, [&known](const std::string &song) { return !known.contains(song); });
            std::ranges::copy(without(present, wanted), std::back_inserter(wanted));
            if (wanted == present) return placed(Json());
            const Json body = Json::object({{"expectedRevision", (*shown)["revision"]}, {"songIds", idList(wanted)}});
            changes_.send(jsonRequest("POST", pathOf(playlist, "/reorder"), body), "The songs could not be reordered.", placed);
        });
    });
}

void Playlists::reorder(const std::string &playlist, const std::vector<std::string> &songs, const std::string &revision, Report report)
{
    const auto show = [playlist, songs](Resource &shown, const Json &saved) {
        if (shown.state().value["publicId"].string() != playlist) return;
        Json::Array ordered = shown.state().value["songs"].items();
        std::map<std::string_view, std::size_t> places;
        for (std::size_t i = 0; i < songs.size(); ++i) places.try_emplace(songs[i], i);
        std::ranges::stable_sort(ordered, {}, [&](const Json &song) {
            const std::string id = song["publicId"].string();
            const auto place = places.find(id);
            return place == places.end() ? songs.size() : place->second;
        });
        for (std::size_t i = 0; i < ordered.size(); ++i) ordered[i].set("position", i);
        shown.merge(Json::object({{"publicId", playlist}, {"revision", saved["revision"]}, {"songs", std::move(ordered)}}));
    };
    const Json body = Json::object({{"expectedRevision", revision}, {"songIds", idList(songs)}});
    changes_.send(jsonRequest("POST", pathOf(playlist, "/reorder"), body), "The songs could not be reordered.",
                  [report = std::move(report)](std::expected<Json, Failure> outcome) {
        if (outcome) return report(Json::object({{"message", "Songs reordered."}}));
        Failure &why = outcome.error();
        // The server asks to read the playlist again, which has happened by itself.
        if (why.status == 409) why.message = "The playlist changed and was read again. Move the song once more.";
        report(std::move(outcome));
    }, show);
}

void Playlists::addCollaborator(const std::string &playlist, const std::string &member, Report report)
{
    const std::string_view id = trimmed(member);
    if (id.empty()) return report(refused("Enter a collaborator public id."));
    changes_.send(jsonRequest("PUT", pathOf(playlist, "/collaborators/") + percentEncoded(id), Json::object()),
                  "The collaborator could not be added.", saying("Playlist updated.", std::move(report)));
}

void Playlists::removeCollaborator(const std::string &playlist, const std::string &member, Report report)
{
    changes_.send(deleteRequest(pathOf(playlist, "/collaborators/") + percentEncoded(member)), "The collaborator could not be removed.",
                  saying("Playlist updated.", std::move(report)));
}

void Playlists::leave(const std::string &playlist, const std::string &viewer, Report report)
{
    changes_.send(deleteRequest(pathOf(playlist, "/collaborators/") + percentEncoded(viewer)), "You could not leave the playlist.",
                  saying("You left the playlist.", std::move(report)));
}

} // namespace baander::client
