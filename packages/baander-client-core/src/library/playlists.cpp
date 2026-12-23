#include "baander/client/library/playlists.h"

#include "baander/client/api/failure.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/library/music.h"

#include <algorithm>
#include <array>
#include <expected>
#include <functional>
#include <optional>
#include <string_view>
#include <utility>

namespace baander::client {

namespace {

constexpr std::size_t kLongestName = 255;
constexpr std::size_t kLongestDescription = 2000;
constexpr std::size_t kLongestValue = 255;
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

ApiRequest deletionOf(std::string path)
{
    ApiRequest request;
    request.method = "DELETE";
    request.path = std::move(path);
    return request;
}

std::unexpected<Failure> refused(std::string sentence)
{
    return std::unexpected(failure("invalid_playlist", std::move(sentence)));
}

/** The text as the server takes it. */
std::expected<Json, Failure> nameOf(const std::string &text, const char *whenEmpty)
{
    const std::string_view name = trimmed(text);
    if (name.empty()) return refused(whenEmpty);
    if (characterCount(name) > kLongestName) return refused("Playlist name must be 255 characters or fewer.");
    return name;
}

/** Null when there is none. */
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

/** Reports the sentence once the server has the change. */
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

} // namespace

void describePlaylist(Json &playlist, const std::string &viewer)
{
    const std::string songs = countText(playlist["songCount"].integer(), "song", "songs");
    playlist.set("songsText", songs);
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
    playlist.set("detailText", dotted({playlist["description"].string(), countText(count, "song", "songs"), knownLength(length),
                                       playlist["isSmart"].boolean() ? "Smart" : ""}));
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
        addSongs(id, wanted.songs, [held, value = std::move(value), report](std::expected<Json, Failure> added) mutable {
            held->disconnect();
            if (!added) {
                const Failure &why = added.error();
                value.set("notice", why.explained ? why.message : "Playlist created, but the song could not be added.");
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
    changes_.send(deletionOf(pathOf(playlist)), "Failed to delete playlist.", saying("Playlist deleted.", std::move(report)));
}

struct Playlists::Adding
{
    std::string playlist;
    std::vector<std::string> songs;
    Report report;
    Connection held;
    std::size_t next = 0;
};

void Playlists::addSongs(const std::string &playlist, std::vector<std::string> songs, Report report)
{
    if (songs.empty()) return report(refused("There are no songs to add."));
    addNext(std::make_shared<Adding>(Adding{.playlist = playlist, .songs = std::move(songs), .report = std::move(report), .held = changes_.hold()}));
}

void Playlists::addNext(const std::shared_ptr<Adding> &adding)
{
    const Json body = Json::object({{"songId", adding->songs[adding->next]}});
    changes_.send(jsonRequest("POST", pathOf(adding->playlist, "/songs"), body), "Failed to add song to playlist.",
                  [this, adding](std::expected<Json, Failure> outcome) {
        if (outcome && ++adding->next < adding->songs.size()) return addNext(adding);
        adding->held.disconnect();
        if (!outcome) return adding->report(std::move(outcome));
        const std::size_t count = adding->songs.size();
        adding->report(Json::object({{"message", count == 1 ? "Song added." : std::to_string(count) + " songs added."}}));
    });
}

void Playlists::removeSong(const std::string &playlist, const std::string &song, Report report)
{
    changes_.send(deletionOf(pathOf(playlist, "/songs/") + percentEncoded(song)), "The song could not be removed.",
                  saying("Song removed.", std::move(report)));
}

void Playlists::reorder(const std::string &playlist, const std::vector<std::string> &songs, const std::string &revision, Report report)
{
    Json ids = Json::array();
    for (const std::string &song : songs) ids.append(song);
    const auto show = [playlist, songs](Resource &shown, const Json &saved) {
        if (shown.state().value["publicId"].string() != playlist) return;
        Json::Array ordered = shown.state().value["songs"].items();
        std::ranges::stable_sort(ordered, {}, [&songs](const Json &song) { return std::ranges::find(songs, song["publicId"].string()) - songs.begin(); });
        for (std::size_t i = 0; i < ordered.size(); ++i) ordered[i].set("position", i);
        shown.merge(Json::object({{"publicId", playlist}, {"revision", saved["revision"]}, {"songs", std::move(ordered)}}));
    };
    const Json body = Json::object({{"expectedRevision", revision}, {"songIds", std::move(ids)}});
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
    changes_.send(deletionOf(pathOf(playlist, "/collaborators/") + percentEncoded(member)), "The collaborator could not be removed.",
                  saying("Playlist updated.", std::move(report)));
}

void Playlists::leave(const std::string &playlist, const std::string &viewer, Report report)
{
    changes_.send(deletionOf(pathOf(playlist, "/collaborators/") + percentEncoded(viewer)), "You could not leave the playlist.",
                  saying("You left the playlist.", std::move(report)));
}

} // namespace baander::client
