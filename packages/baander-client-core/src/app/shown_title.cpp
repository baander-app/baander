#include "baander/client/app/shown_title.h"

#include "baander/client/api/fetch.h"
#include "baander/client/app/video_names.h"
#include "baander/client/base/url.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/library/movies.h"
#include "baander/client/library/series.h"

#include <utility>

namespace baander::client {

void ShownTitle::show(ApiClient *api, const std::string &kind, const std::string &id)
{
    if (api == api_ && kind == kind_ && id == id_) return;
    api_ = api;
    kind_ = kind;
    id_ = id;
    name_.clear();
    line_.clear();
    previous_ = {};
    next_ = {};
    request_ = {};
    const bool isEpisode = kind == "episode";
    isReading_ = api != nullptr && !id.empty() && (isEpisode || kind == "movie");
    if (isReading_) {
        const std::string path = (isEpisode ? "/api/tv/episodes/" : "/api/movies/") + percentEncoded(id);
        request_ = api->cancelAtEnd(api->send(getRequest(path), [this, api, isEpisode](const ApiAnswer &answer) {
            Json title = answer.ok() ? answer.json()["data"] : Json();
            isReading_ = false;
            if (isEpisode) {
                describeEpisode(title);
                name_ = title["displayName"].string();
                line_ = dotted({title["seriesName"].string(), title["placeLine"].string()});
                readBeside(*api, title);
            } else {
                describeMovie(title);
                name_ = title["title"].string();
                line_ = title["detailLine"].string();
            }
            changed();
        }));
    }
    changed();
}

void ShownTitle::readBeside(ApiClient &api, const Json &episode)
{
    if (episode["seasonKey"].string().empty()) return;
    isReading_ = true;
    request_ = readEpisodesBeside(loop_, api, episode, [this](const NamedOutcome &beside) {
        isReading_ = false;
        if (beside) {
            previous_ = beside->value["previous"];
            const Json::Array &following = beside->value["following"].items();
            if (!following.empty()) next_ = following.front();
        }
        changed();
    });
}

std::optional<VideoRequest> ShownTitle::videoOfEpisode(const Json &episode)
{
    if (episode["playsVideoId"].string().empty()) return std::nullopt;
    return videoOf(episode["playsVideoId"].string(), "episode", episode["publicId"].string(), episode["displayName"].string(),
                   episode["positionSeconds"].number());
}

} // namespace baander::client
