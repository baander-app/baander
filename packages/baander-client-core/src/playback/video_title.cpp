#include "baander/client/playback/video_title.h"

#include "baander/client/api/fetch.h"

#include <utility>

namespace baander::client {

namespace {

bool isEpisode(const Json &media)
{
    return media["viewing"]["titleKind"].string() == "episode";
}

} // namespace

std::string videoTitlePath(const Json &media)
{
    const Json &viewing = media["viewing"];
    if (isEpisode(media)) return "/api/tv/episodes/" + viewing["titleId"].string();
    return viewing["titleKind"].string() == "movie" ? "/api/movies/" + viewing["titleId"].string() : std::string();
}

VideoTitle videoTitleFrom(const Json &media, const Json &answer)
{
    const Json &data = answer["data"];
    const bool episode = isEpisode(media);
    VideoTitle title{
        .name = data[episode ? "name" : "title"].string(),
        .duration = 0,
        .artworkUrl = data[episode ? "stillUrl" : "posterUrl"].string(),
    };
    for (const Json &video : data["videos"].items()) {
        if (video["publicId"] == media["publicId"]) title.duration = video["duration"].number();
    }
    return title;
}

void readVideoTitle(Loop &loop, ApiClient *api, const Json &media, std::function<void(const VideoTitle &)> done)
{
    const std::string path = videoTitlePath(media);
    if (api == nullptr || path.empty()) return loop.post([done = std::move(done)] { done({}); });
    api->send(getRequest(path), [media, done = std::move(done)](const ApiAnswer &answer) {
        done(answer.ok() ? videoTitleFrom(media, answer.json()) : VideoTitle());
    });
}

} // namespace baander::client
