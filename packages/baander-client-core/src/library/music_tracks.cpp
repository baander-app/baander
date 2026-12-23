#include "baander/client/library/music_tracks.h"

#include "baander/client/api/query.h"
#include "baander/client/base/url.h"
#include "baander/client/library/music.h"
#include "baander/client/media/queue_navigation.h"

#include <algorithm>
#include <iterator>
#include <utility>

namespace baander::client {

namespace {

using What = MusicChoice::What;

/** The most songs the server gives in one answer. */
constexpr int kPageSize = 100;

/** The name, the id and the cover of the album or artist stand for those that its songs do not say. */
Json sourceOf(const MusicChoice &choice)
{
    Json item = choice.item;
    if (choice.what == What::Album) {
        describeAlbum(item);
        return Json::object({{"albumName", item["title"]}, {"albumId", item["publicId"]}, {"albumLanguage", item["language"]},
                             {"artistName", item["artistName"]}, {"artworkUrl", item["artworkUrl"]}});
    }
    if (choice.what == What::Artist) {
        describeArtist(item);
        return Json::object({{"artistName", item["name"]}, {"artworkUrl", item["artworkUrl"]}});
    }
    return choice.from;
}

std::expected<Json, Failure> tracksOf(const MusicChoice &choice, bool shortened, const Loop &loop)
{
    const Json from = sourceOf(choice);
    Json::Array tracks;
    std::optional<std::size_t> first;
    for (std::size_t i = 0; i < choice.songs.size(); ++i) {
        const Json &song = choice.songs[i];
        const std::string id = song["publicId"].string();
        if (id.empty() || !isAvailable(song)) continue;
        if (!first && (choice.index ? *choice.index == i : !choice.songId.empty() && choice.songId == id)) first = tracks.size();
        tracks.push_back(trackFromSong(song, from));
    }
    if (choice.songs.empty() && choice.what == What::Album) return std::unexpected(failure("album_empty", "This album has no songs."));
    if (!first && (choice.index || !choice.songId.empty())) return std::unexpected(failure("song_unavailable", "This song is unavailable."));
    if (tracks.empty()) return std::unexpected(failure("nothing_playable", "There are no playable songs here."));
    if (choice.shuffled) {
        Json::Array drawn;
        for (const int index : shuffledOrder(static_cast<int>(tracks.size()), first ? static_cast<int>(*first) : -1, loop)) {
            drawn.push_back(std::move(tracks[static_cast<std::size_t>(index)]));
        }
        tracks = std::move(drawn);
        first = 0;
    }

    std::string name = choice.name;
    std::string sourceId = choice.sourceId;
    if (name.empty()) name = choice.item[choice.what == What::Artist ? "name" : "title"].string();
    if (sourceId.empty() && choice.what == What::Song) sourceId = tracks.front()["albumId"].string();
    if (sourceId.empty()) sourceId = choice.item["publicId"].string();
    return Json::object({
        {"sourceId", sourceId.empty() ? "music" : std::move(sourceId)},
        {"name", name.empty() ? "Music" : std::move(name)},
        {"tracks", std::move(tracks)},
        {"index", first.value_or(0)},
        {"notice", shortened ? "A queue holds at most 10,000 songs, so the artist's later songs were left out." : ""},
    });
}

} // namespace

struct MusicTracks::Reading
{
    MusicChoice choice;
    Report report;
    /** Of the next part of an artist's songs. */
    std::string cursor;
    /** The request on its way, which ends with this. */
    Connection request;

    void end(std::expected<Json, Failure> outcome)
    {
        if (const Report told = std::exchange(report, nullptr)) told(std::move(outcome));
    }
};

Connection MusicTracks::collect(MusicChoice choice, Report report)
{
    if (!choice.queued) {
        if (const auto before = std::exchange(playing_, {}).lock()) {
            before->request.disconnect();
            before->end(std::unexpected(failure("overtaken", "Something else was played.")));
        }
    }
    if (choice.what == What::Song) {
        choice.songs = {choice.item};
        choice.index = 0;
    }
    if (choice.what == What::Album && choice.songs.empty()) choice.songs = choice.item["songs"].items();
    const bool isRead = (choice.what == What::Album || choice.what == What::Artist) && choice.songs.empty();
    if (!isRead || choice.item["publicId"].string().empty()) {
        report(tracksOf(choice, false, loop_));
        return {};
    }
    auto reading = std::make_shared<Reading>(Reading{.choice = std::move(choice), .report = std::move(report), .cursor = {}, .request = {}});
    if (!reading->choice.queued) playing_ = reading;
    read(reading);
    return Connection([reading]() mutable { reading.reset(); });
}

void MusicTracks::read(const std::shared_ptr<Reading> &reading)
{
    const MusicChoice &choice = reading->choice;
    const std::string id = choice.item["publicId"].string();
    ApiRequest request;
    if (choice.what == What::Album) {
        request.path = "/api/albums/" + percentEncoded(id);
    } else {
        Json parameters = Json::object({{"artistId", id}, {"limit", kPageSize}});
        if (!reading->cursor.empty()) parameters.set("cursor", reading->cursor);
        request.path = withQuery("/api/songs/", parameters);
    }
    const auto asked = api_.send(std::move(request), scope_.callback([this, waiting = std::weak_ptr(reading)](const ApiAnswer &answer) {
        if (const auto answeredReading = waiting.lock()) answered(answeredReading, answer);
    }));
    reading->request = api_.cancelAtEnd(asked);
}

void MusicTracks::answered(const std::shared_ptr<Reading> &reading, const ApiAnswer &answer)
{
    MusicChoice &choice = reading->choice;
    const bool isAlbum = choice.what == What::Album;
    if (!answer.ok()) {
        Failure refused = failureOf(answer, loop_.wallNow());
        if (!refused.explained) refused.message = isAlbum ? "Failed to load album." : "The artist's songs could not be loaded.";
        return reading->end(std::unexpected(std::move(refused)));
    }
    const Json &body = answer.json();
    const Json &data = body.contains("data") ? body["data"] : body;
    const Json::Array &songs = (isAlbum ? data["songs"] : data).items();
    std::ranges::copy(songs, std::back_inserter(choice.songs));
    const std::string next = isAlbum || !body["meta"]["has_next_page"].boolean() ? std::string() : body["meta"]["next_cursor"].string();
    const bool follows = !next.empty() && next != reading->cursor;
    if (follows && choice.songs.size() < kLongestQueue) {
        reading->cursor = next;
        return read(reading);
    }
    // What is reported may ask to play something else.
    if (playing_.lock() == reading) playing_.reset();
    reading->end(tracksOf(choice, follows, loop_));
}

} // namespace baander::client
