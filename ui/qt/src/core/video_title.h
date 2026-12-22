#pragma once

#include <QJsonObject>
#include <QString>

#include <functional>

namespace baander::core {

class ApiClient;

struct VideoTitle
{
    /** Empty when the server has no title for it, as for an extra. */
    QString name;
    /** Seconds; 0 when unknown. */
    double duration = 0;
    /** The film's poster or the episode's still; empty without one. */
    QString artworkUrl;
};

/** Reads what to call the video that playback media (`publicId`, `viewing`) names. */
void readVideoTitle(ApiClient *api, const QJsonObject &media, std::function<void(const VideoTitle &)> done);

} // namespace baander::core
