#include "core/video_title.h"

#include "core/api_client.h"

#include <QJsonArray>

namespace baander::core {

void readVideoTitle(ApiClient *api, const QJsonObject &media, std::function<void(const VideoTitle &)> done)
{
    const QJsonObject viewing = media.value(QStringLiteral("viewing")).toObject();
    const QString kind = viewing.value(QStringLiteral("titleKind")).toString();
    const bool episode = kind == QStringLiteral("episode");
    if (api == nullptr || (!episode && kind != QStringLiteral("movie"))) {
        done({});
        return;
    }
    const QString path = (episode ? QStringLiteral("/api/tv/episodes/") : QStringLiteral("/api/movies/"))
                         + viewing.value(QStringLiteral("titleId")).toString();
    api->get(path, [media, episode, done = std::move(done)](const ApiResponse &response) {
        const QJsonObject data = response.ok ? response.json.object().value(QStringLiteral("data")).toObject()
                                             : QJsonObject();
        VideoTitle title;
        title.name = data.value(episode ? QStringLiteral("name") : QStringLiteral("title")).toString();
        title.artworkUrl = data.value(episode ? QStringLiteral("stillUrl") : QStringLiteral("posterUrl")).toString();
        for (const QJsonValue &value : data.value(QStringLiteral("videos")).toArray()) {
            const QJsonObject video = value.toObject();
            if (video.value(QStringLiteral("publicId")) == media.value(QStringLiteral("publicId"))) {
                title.duration = video.value(QStringLiteral("duration")).toDouble();
            }
        }
        done(title);
    });
}

} // namespace baander::core
