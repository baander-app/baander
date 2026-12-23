#include "playback/media_backend.h"

#include <QVariantMap>

namespace baander::playback {

namespace {

QString normalizedType(const QString &type)
{
    if (type == QStringLiteral("audio")) return QStringLiteral("audio");
    if (type == QStringLiteral("video")) return QStringLiteral("video");
    if (type == QStringLiteral("sub") || type == QStringLiteral("subtitle")) return QStringLiteral("sub");
    return type;
}

int integerField(const QVariantMap &map, const QString &key, int fallback = -1)
{
    const QVariant value = map.value(key);
    if (value.canConvert<int>()) return value.toInt();
    return fallback;
}

} // namespace

int mpvTrackIdForStreamIndex(const QVariantList &trackList, const QString &type, int streamIndex)
{
    if (streamIndex < 0) return -1;
    const QString wantedType = normalizedType(type);
    for (const QVariant &entry : trackList) {
        const QVariantMap track = entry.toMap();
        if (normalizedType(track.value(QStringLiteral("type")).toString()) != wantedType) continue;
        const int ffIndex = integerField(track, QStringLiteral("ff-index"));
        const int id = integerField(track, QStringLiteral("id"));
        if (ffIndex == streamIndex && id >= 0) return id;
    }
    return -1;
}

int mpvStreamIndexForTrackId(const QVariantList &trackList, const QString &type, int trackId)
{
    if (trackId < 0) return -1;
    const QString wantedType = normalizedType(type);
    for (const QVariant &entry : trackList) {
        const QVariantMap track = entry.toMap();
        if (normalizedType(track.value(QStringLiteral("type")).toString()) != wantedType) continue;
        if (integerField(track, QStringLiteral("id")) == trackId) {
            return integerField(track, QStringLiteral("ff-index"));
        }
    }
    return -1;
}

QVariantList normalizeTrackList(const QVariantList &raw)
{
    QVariantList tracks;
    tracks.reserve(raw.size());
    for (const QVariant &entry : raw) {
        const QVariantMap track = entry.toMap();
        const QString type = track.value(QStringLiteral("type")).toString();
        if (type.isEmpty() || track.value(QStringLiteral("albumart")).toBool()) continue;
        // An MP4 names its tracks in `name`, which mpv does not take as their title.
        QVariant title = track.value(QStringLiteral("title"));
        if (title.toString().isEmpty()) title = track.value(QStringLiteral("metadata")).toMap().value(QStringLiteral("name"));
        QVariantMap normalized;
        normalized.insert(QStringLiteral("id"), track.value(QStringLiteral("id")));
        normalized.insert(QStringLiteral("type"), normalizedType(type));
        normalized.insert(QStringLiteral("ffIndex"), track.value(QStringLiteral("ff-index")));
        normalized.insert(QStringLiteral("ff-index"), track.value(QStringLiteral("ff-index")));
        normalized.insert(QStringLiteral("codec"), track.value(QStringLiteral("codec")));
        normalized.insert(QStringLiteral("decoder"), track.value(QStringLiteral("decoder")));
        normalized.insert(QStringLiteral("title"), title);
        normalized.insert(QStringLiteral("lang"), track.value(QStringLiteral("lang")));
        normalized.insert(QStringLiteral("language"), track.value(QStringLiteral("lang")));
        normalized.insert(QStringLiteral("selected"), track.value(QStringLiteral("selected")).toBool());
        normalized.insert(QStringLiteral("external"), track.value(QStringLiteral("external")).toBool());
        normalized.insert(QStringLiteral("forced"), track.value(QStringLiteral("forced")).toBool());
        normalized.insert(QStringLiteral("hearingImpaired"), track.value(QStringLiteral("hearing-impaired")).toBool());
        normalized.insert(QStringLiteral("channels"), track.value(QStringLiteral("demux-channels")).toString().isEmpty()
                              ? track.value(QStringLiteral("demux-channel-count"))
                              : track.value(QStringLiteral("demux-channels")));
        normalized.insert(QStringLiteral("demuxChannels"), track.value(QStringLiteral("demux-channels")));
        normalized.insert(QStringLiteral("demuxChannelCount"), track.value(QStringLiteral("demux-channel-count")));
        normalized.insert(QStringLiteral("audioChannels"), track.value(QStringLiteral("audio-channels")));
        normalized.insert(QStringLiteral("raw"), track);
        tracks.append(normalized);
    }
    return tracks;
}

} // namespace baander::playback
