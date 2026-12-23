#include "baander/client/playback/song_lookup.h"

#include "baander/client/base/text.h"

#include <algorithm>
#include <set>
#include <utility>

namespace baander::client {

namespace {

/** The most songs the server gives in one answer. */
constexpr std::size_t kPageSize = 100;

Json trackFromSong(const Json &song)
{
    const std::string artist = song["artistName"].string();
    const std::string album = song["albumName"].string();
    const std::string albumId = song["albumId"].string();
    const double length = song["length"].number();
    return Json::object({
        {"kind", "song"},
        {"publicId", song["publicId"].string()},
        {"title", song["title"].string()},
        {"artistName", artist},
        {"albumName", album},
        {"subtitle", artist.empty() ? album : artist},
        {"albumId", albumId},
        {"albumPublicId", albumId},
        {"albumLanguage", song["albumLanguage"].string()},
        {"length", length},
        {"duration", length},
        {"available", song["available"].boolean(true)},
        {"year", song["year"]},
    });
}

} // namespace

void SongLookup::setApiClient(ApiClient *api)
{
    if (api_ == api) return;
    api_ = api;
    ++generation_;
    tracks_.clear();
}

void SongLookup::remember(const Json::Array &tracks)
{
    for (const Json &track : tracks) {
        const std::string id = track["publicId"].string();
        if (!id.empty() && !track.contains("unresolved")) tracks_.insert_or_assign(id, track);
    }
}

void SongLookup::resolve(const std::vector<std::string> &ids, std::function<void(bool)> done)
{
    std::vector<std::string> missing;
    std::set<std::string_view> seen;
    for (const std::string &id : ids) {
        if (!id.empty() && !isKnown(id) && seen.insert(id).second) missing.push_back(id);
    }
    if (missing.empty() || api_ == nullptr) {
        scope_.post(loop_, [done = std::move(done), ok = missing.empty()] { done(ok); });
        return;
    }
    readPage(std::move(missing), std::move(done));
}

void SongLookup::readPage(std::vector<std::string> missing, std::function<void(bool)> done)
{
    const auto end = missing.begin() + static_cast<std::ptrdiff_t>(std::min(missing.size(), kPageSize));
    const std::vector<std::string> page(missing.begin(), end);
    missing.erase(missing.begin(), end);
    ApiRequest request;
    request.path = "/api/songs/?limit=" + std::to_string(kPageSize) + "&publicIds=" + join(page, ",");
    api_->send(std::move(request), scope_.callback([this, generation = generation_, page, missing = std::move(missing),
                                                    done = std::move(done)](const ApiAnswer &answer) {
        if (generation_ != generation || !answer.ok()) return done(false);
        for (const Json &song : answer.json()["data"].items()) tracks_.insert_or_assign(song["publicId"].string(), trackFromSong(song));
        for (const std::string &id : page) {
            tracks_.try_emplace(id, Json::object({
                {"kind", "song"}, {"publicId", id}, {"title", "Unavailable track"}, {"available", false}}));
        }
        if (missing.empty()) return done(true);
        readPage(missing, done);
    }));
}

Json::Array SongLookup::tracks(const std::vector<std::string> &ids) const
{
    Json::Array result;
    result.reserve(ids.size());
    for (const std::string &id : ids) {
        if (const auto known = tracks_.find(id); known != tracks_.end()) {
            result.push_back(known->second);
            continue;
        }
        result.push_back(Json::object({
            {"kind", "song"}, {"publicId", id}, {"title", "Unknown track"}, {"unresolved", true}, {"available", true}}));
    }
    return result;
}

} // namespace baander::client
