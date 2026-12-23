#include "app/viewing_bridge.h"

#include "baander/client/library/media_facts.h"
#include "baander/client/library/movies.h"
#include "baander/client/library/series.h"
#include "baander/client/library/viewing.h"
#include "core/bridge/convert.h"

#include <QDateTime>

namespace baander::app {

namespace {

QVariant optionalIntValue(const std::optional<int> &value)
{
    return value ? QVariant(*value) : QVariant();
}

QVariant optionalDoubleValue(const std::optional<double> &value)
{
    return value ? QVariant(*value) : QVariant();
}

QVariant dateTimeValue(const std::optional<QDateTime> &value)
{
    return value ? QVariant(value->toUTC().toString(Qt::ISODateWithMs)) : QVariant();
}

QVariantMap viewingItemMap(const core::ViewingItem &item)
{
    return QVariantMap{
        {QStringLiteral("titleKind"), item.titleKind},
        {QStringLiteral("titleId"), item.titleId},
        {QStringLiteral("videoId"), item.videoId},
        {QStringLiteral("title"), item.title},
        {QStringLiteral("posterUrl"), item.posterUrl},
        {QStringLiteral("seriesTitle"), item.seriesTitle.isEmpty() ? QVariant() : QVariant(item.seriesTitle)},
        {QStringLiteral("seasonNumber"), optionalIntValue(item.seasonNumber)},
        {QStringLiteral("episodeNumber"), optionalIntValue(item.episodeNumber)},
        {QStringLiteral("positionSeconds"), item.positionSeconds},
        {QStringLiteral("lastPlayedAt"), dateTimeValue(item.lastPlayedAt)},
        {QStringLiteral("expiresAt"), dateTimeValue(item.expiresAt)},
    };
}

QVariantMap videoFileMap(const core::VideoFile &video)
{
    return QVariantMap{
        {QStringLiteral("publicId"), video.publicId},
        {QStringLiteral("width"), optionalIntValue(video.width)},
        {QStringLiteral("height"), optionalIntValue(video.height)},
        {QStringLiteral("duration"), optionalDoubleValue(video.duration)},
        {QStringLiteral("positionSeconds"), optionalDoubleValue(video.positionSeconds)},
        {QStringLiteral("source"), QVariantMap{
             {QStringLiteral("kind"), video.sourceKind},
             {QStringLiteral("format"), video.discFormat.isEmpty() ? QVariant() : QVariant(video.discFormat)},
             {QStringLiteral("menu"), video.hasDiscMenu},
             {QStringLiteral("playable"), video.playable},
             {QStringLiteral("unavailableReason"), video.unavailableReason.isEmpty() ? QVariant()
                                                                                      : QVariant(video.unavailableReason)},
         }},
    };
}

QVariantList videoFileList(const QList<core::VideoFile> &videos)
{
    QVariantList result;
    result.reserve(videos.size());
    for (const core::VideoFile &video : videos) result.append(videoFileMap(video));
    return result;
}

QVariantMap movieMap(const core::Movie &movie)
{
    QVariantList genres;
    for (const core::Genre &genre : movie.genres) {
        genres.append(QVariantMap{{QStringLiteral("slug"), genre.slug}, {QStringLiteral("name"), genre.name}});
    }
    return QVariantMap{
        {QStringLiteral("publicId"), movie.publicId},
        {QStringLiteral("title"), movie.title},
        {QStringLiteral("year"), optionalIntValue(movie.year)},
        {QStringLiteral("releaseDate"), movie.releaseDate},
        {QStringLiteral("overview"), movie.overview},
        {QStringLiteral("summary"), movie.summary},
        {QStringLiteral("tagline"), movie.tagline},
        {QStringLiteral("posterUrl"), movie.posterUrl},
        {QStringLiteral("backdropUrl"), movie.backdropUrl},
        {QStringLiteral("runtime"), optionalIntValue(movie.runtime)},
        {QStringLiteral("rating"), optionalDoubleValue(movie.rating)},
        {QStringLiteral("libraryPublicId"), movie.libraryPublicId},
        {QStringLiteral("metadataSource"), movie.metadataSource},
        {QStringLiteral("defaultVideoPublicId"), movie.defaultVideoPublicId},
        {QStringLiteral("watched"), movie.watched},
        {QStringLiteral("progress"), optionalDoubleValue(movie.progress)},
        {QStringLiteral("genres"), genres},
        {QStringLiteral("videos"), videoFileList(movie.videos)},
    };
}

QVariantMap seriesMap(const core::Series &series)
{
    QVariantList seasons;
    for (const core::Season &season : series.seasons) {
        seasons.append(QVariantMap{
            {QStringLiteral("publicId"), season.publicId},
            {QStringLiteral("number"), season.number},
            {QStringLiteral("name"), season.name},
            {QStringLiteral("ownedCount"), season.ownedCount},
            {QStringLiteral("totalCount"), season.totalCount},
            {QStringLiteral("watchedCount"), season.watchedCount},
        });
    }
    return QVariantMap{
        {QStringLiteral("publicId"), series.publicId},
        {QStringLiteral("name"), series.name},
        {QStringLiteral("overview"), series.overview},
        {QStringLiteral("posterUrl"), series.posterUrl},
        {QStringLiteral("backdropUrl"), series.backdropUrl},
        {QStringLiteral("libraryPublicId"), series.libraryPublicId},
        {QStringLiteral("metadataSource"), series.metadataSource},
        {QStringLiteral("unseasonedCount"), series.unseasonedCount},
        {QStringLiteral("seasons"), seasons},
    };
}

QVariantMap episodeMap(const core::Episode &episode)
{
    return QVariantMap{
        {QStringLiteral("publicId"), episode.publicId},
        {QStringLiteral("name"), episode.name},
        {QStringLiteral("overview"), episode.overview},
        {QStringLiteral("stillUrl"), episode.stillUrl},
        {QStringLiteral("airDate"), episode.airDate},
        {QStringLiteral("seasonNumber"), optionalIntValue(episode.seasonNumber)},
        {QStringLiteral("episodeNumber"), optionalIntValue(episode.episodeNumber)},
        {QStringLiteral("absoluteNumber"), optionalIntValue(episode.absoluteNumber)},
        {QStringLiteral("seriesPublicId"), episode.seriesPublicId},
        {QStringLiteral("seriesName"), episode.seriesName},
        {QStringLiteral("seasonPublicId"), episode.seasonPublicId},
        {QStringLiteral("defaultVideoPublicId"), episode.defaultVideoPublicId},
        {QStringLiteral("watched"), episode.watched},
        {QStringLiteral("progress"), optionalDoubleValue(episode.progress)},
        {QStringLiteral("videos"), videoFileList(episode.videos)},
    };
}

QVariantMap creditMap(const core::Credit &credit)
{
    return QVariantMap{
        {QStringLiteral("publicId"), credit.publicId},
        {QStringLiteral("personPublicId"), credit.personPublicId},
        {QStringLiteral("name"), credit.name},
        {QStringLiteral("profileUrl"), credit.profileUrl},
        {QStringLiteral("role"), QVariantMap{
             {QStringLiteral("role"), credit.role},
             {QStringLiteral("job"), credit.job},
             {QStringLiteral("characterName"), credit.characterName},
             {QStringLiteral("department"), credit.department},
         }},
        {QStringLiteral("job"), credit.job},
        {QStringLiteral("characterName"), credit.characterName},
    };
}

client::Json rowToCore(const QVariantMap &row)
{
    return core::jsonToCore(QJsonObject::fromVariantMap(row));
}

QVariantMap rowToQt(const client::Json &row)
{
    return core::objectToQt(row).toVariantMap();
}

QVariantMap described(const QVariantMap &row, void (*describe)(client::Json &))
{
    client::Json json = rowToCore(row);
    describe(json);
    return rowToQt(json);
}

template<class Value>
QVariantList describedList(const QList<Value> &values, QVariantMap (*toMap)(const Value &), void (*describe)(client::Json &))
{
    QVariantList rows;
    rows.reserve(values.size());
    for (const Value &value : values) rows.append(described(toMap(value), describe));
    return rows;
}

} // namespace

QVariantList viewingItemsToList(const QList<core::ViewingItem> &items)
{
    return describedList(items, viewingItemMap, client::describeViewingItem);
}

QVariantMap movieToMap(const core::Movie &movie)
{
    return described(movieMap(movie), client::describeMovie);
}

QVariantList moviesToList(const QList<core::Movie> &movies)
{
    return describedList(movies, movieMap, client::describeMovie);
}

QVariantList seriesToList(const QList<core::Series> &series)
{
    return describedList(series, seriesMap, client::describeSeries);
}

QVariantMap seriesToMap(const core::Series &series, const QVariantList &episodes, const QVariantList &upNext)
{
    client::Json json = rowToCore(seriesMap(series));
    client::describeSeries(json);
    client::describeEpisodesOf(json, core::tracksToCore(episodes), core::tracksToCore(upNext));
    return rowToQt(json);
}

QVariantList episodesToList(const QList<core::Episode> &episodes)
{
    return describedList(episodes, episodeMap, client::describeEpisode);
}

QVariantList creditsToList(const QList<core::Credit> &credits)
{
    return describedList(credits, creditMap, client::describeCredit);
}

} // namespace baander::app
