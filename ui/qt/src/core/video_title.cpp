#include "core/video_title.h"

#include "core/api_client.h"
#include "core/bridge/convert.h"

#include "baander/client/playback/video_title.h"

#include <utility>

namespace baander::core {

void readVideoTitle(ApiClient *api, const QJsonObject &media, std::function<void(const VideoTitle &)> done)
{
    const client::Json named = jsonToCore(media);
    const std::string path = client::videoTitlePath(named);
    if (api == nullptr || path.empty()) {
        done({});
        return;
    }
    client::ApiRequest request;
    request.path = path;
    api->coreClient().send(std::move(request), [named, done = std::move(done)](const client::ApiAnswer &answer) {
        const client::VideoTitle title = client::videoTitleFrom(named, answer.ok() ? answer.json() : client::Json());
        done({.name = toQt(title.name), .duration = title.duration, .artworkUrl = toQt(title.artworkUrl)});
    });
}

} // namespace baander::core
