#include "core/catalog_items.h"

#include <QJsonValue>
#include <QStringList>

namespace baander::core {

namespace {

QString artistNames(const QJsonValue &artistsValue)
{
    QStringList names;
    for (const QJsonValue &value : artistsValue.toArray()) {
        QString name;
        if (value.isObject()) name = value.toObject().value(QStringLiteral("name")).toString();
        else if (value.isString()) name = value.toString();
        if (!name.isEmpty()) names.append(name);
    }
    return names.join(QStringLiteral(", "));
}

QVariantMap trackFromSong(const QJsonObject &song)
{
    QVariantMap track;
    track.insert(QStringLiteral("kind"), QStringLiteral("song"));
    track.insert(QStringLiteral("publicId"), song.value(QStringLiteral("publicId")).toString());
    track.insert(QStringLiteral("title"), song.value(QStringLiteral("title")).toString());
    const QString artist = song.value(QStringLiteral("artistName")).toString();
    const QString album = song.value(QStringLiteral("albumName")).toString();
    track.insert(QStringLiteral("artistName"), artist);
    track.insert(QStringLiteral("albumName"), album);
    track.insert(QStringLiteral("albumId"), song.value(QStringLiteral("albumId")).toString());
    track.insert(QStringLiteral("subtitle"), !artist.isEmpty() ? artist : album);
    track.insert(QStringLiteral("length"), song.value(QStringLiteral("length")).toDouble());
    track.insert(QStringLiteral("available"), song.value(QStringLiteral("available")).toBool(true));
    return track;
}

} // namespace

QVariantMap albumItemFromJson(const QJsonObject &album)
{
    QVariantMap item;
    item.insert(QStringLiteral("kind"), QStringLiteral("album"));
    item.insert(QStringLiteral("publicId"), album.value(QStringLiteral("publicId")).toString());
    item.insert(QStringLiteral("title"), album.value(QStringLiteral("title")).toString());
    QString subtitle = artistNames(album.value(QStringLiteral("artists")));
    if (subtitle.isEmpty()) {
        const QJsonValue year = album.value(QStringLiteral("year"));
        if (year.isDouble()) subtitle = QString::number(year.toInt());
    }
    if (subtitle.isEmpty()) subtitle = album.value(QStringLiteral("type")).toString();
    item.insert(QStringLiteral("subtitle"), subtitle);
    item.insert(QStringLiteral("year"), album.value(QStringLiteral("year")).toInt());
    item.insert(QStringLiteral("type"), album.value(QStringLiteral("type")).toString());
    return item;
}

QVariantMap artistItemFromJson(const QJsonObject &artist)
{
    QVariantMap item;
    item.insert(QStringLiteral("kind"), QStringLiteral("artist"));
    item.insert(QStringLiteral("publicId"), artist.value(QStringLiteral("publicId")).toString());
    item.insert(QStringLiteral("title"), artist.value(QStringLiteral("name")).toString());
    QString subtitle = artist.value(QStringLiteral("disambiguation")).toString();
    if (subtitle.isEmpty()) subtitle = artist.value(QStringLiteral("type")).toString();
    item.insert(QStringLiteral("subtitle"), subtitle);
    item.insert(QStringLiteral("type"), artist.value(QStringLiteral("type")).toString());
    return item;
}

QVariantMap playlistItemFromJson(const QJsonObject &playlist)
{
    QVariantMap item;
    item.insert(QStringLiteral("kind"), QStringLiteral("playlist"));
    item.insert(QStringLiteral("publicId"), playlist.value(QStringLiteral("publicId")).toString());
    item.insert(QStringLiteral("title"), playlist.value(QStringLiteral("name")).toString());
    QString subtitle = playlist.value(QStringLiteral("description")).toString();
    if (subtitle.isEmpty()) {
        const int count = playlist.value(QStringLiteral("songCount")).toInt();
        subtitle = count == 1 ? QStringLiteral("1 song") : QStringLiteral("%1 songs").arg(count);
    }
    item.insert(QStringLiteral("subtitle"), subtitle);
    item.insert(QStringLiteral("songCount"), playlist.value(QStringLiteral("songCount")).toInt());
    return item;
}

QVariantMap songItemFromJson(const QJsonObject &song)
{
    QVariantMap item = trackFromSong(song);
    item.insert(QStringLiteral("albumId"), song.value(QStringLiteral("albumId")).toString());
    return item;
}

QVariantMap recentMusicItemFromJson(const QJsonObject &recent)
{
    const QString albumId = recent.value(QStringLiteral("albumPublicId")).toString();
    const QString songId = recent.value(QStringLiteral("songPublicId")).toString();
    const QString songTitle = recent.value(QStringLiteral("songTitle")).toString();
    const QString albumTitle = recent.value(QStringLiteral("albumTitle")).toString();
    const QString artistName = recent.value(QStringLiteral("artistName")).toString();

    QVariantMap item;
    const bool hasAlbum = !albumId.isEmpty();
    item.insert(QStringLiteral("kind"), hasAlbum ? QStringLiteral("album")
                                                  : (!songId.isEmpty() ? QStringLiteral("song")
                                                                       : QStringLiteral("album")));
    QString publicId = hasAlbum ? albumId
                                : (!songId.isEmpty() ? songId
                                                     : recent.value(QStringLiteral("publicId")).toString());
    item.insert(QStringLiteral("publicId"), publicId);
    item.insert(QStringLiteral("title"), !songTitle.isEmpty() ? songTitle
                                      : (!albumTitle.isEmpty() ? albumTitle
                                                               : recent.value(QStringLiteral("publicId")).toString()));
    QString subtitle = artistName;
    if (subtitle.isEmpty()) subtitle = albumTitle;
    item.insert(QStringLiteral("subtitle"), subtitle);
    item.insert(QStringLiteral("albumId"), albumId);
    item.insert(QStringLiteral("songId"), songId);
    const QString artworkUrl = recent.value(QStringLiteral("coverImage")).toObject()
                                   .value(QStringLiteral("url")).toString();
    item.insert(QStringLiteral("artworkUrl"), artworkUrl);
    item.insert(QStringLiteral("playCount"), recent.value(QStringLiteral("playCount")).toInt());
    item.insert(QStringLiteral("lastPlayedAt"), recent.value(QStringLiteral("lastPlayedAt")).toString());
    return item;
}

QVariantMap movieItemFromJson(const QJsonObject &movie)
{
    QVariantMap item;
    item.insert(QStringLiteral("kind"), QStringLiteral("movie"));
    item.insert(QStringLiteral("publicId"), movie.value(QStringLiteral("publicId")).toString());
    item.insert(QStringLiteral("title"), movie.value(QStringLiteral("title")).toString());
    const QJsonValue year = movie.value(QStringLiteral("year"));
    item.insert(QStringLiteral("subtitle"), year.isDouble() ? QString::number(year.toInt()) : QString());
    return item;
}

QVariantMap seriesItemFromJson(const QJsonObject &series)
{
    QVariantMap item;
    item.insert(QStringLiteral("kind"), QStringLiteral("series"));
    item.insert(QStringLiteral("publicId"), series.value(QStringLiteral("publicId")).toString());
    item.insert(QStringLiteral("title"), series.value(QStringLiteral("name")).toString());
    item.insert(QStringLiteral("subtitle"), series.value(QStringLiteral("overview")).toString());
    return item;
}

QVariantList songItemsFromJsonArray(const QJsonArray &songs)
{
    QVariantList items;
    items.reserve(songs.size());
    for (const QJsonValue &value : songs) {
        if (value.isObject()) items.append(trackFromSong(value.toObject()));
    }
    return items;
}

} // namespace baander::core
