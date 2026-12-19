#include "app/viewing_bridge.h"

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

} // namespace

QVariantMap viewingItemToMap(const core::ViewingItem &item)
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

QVariantList viewingItemsToList(const QList<core::ViewingItem> &items)
{
    QVariantList result;
    result.reserve(items.size());
    for (const core::ViewingItem &item : items) result.append(viewingItemToMap(item));
    return result;
}

QVariantMap videoFileToMap(const core::VideoFile &video)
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

QVariantList videoFilesToList(const QList<core::VideoFile> &videos)
{
    QVariantList result;
    result.reserve(videos.size());
    for (const core::VideoFile &video : videos) result.append(videoFileToMap(video));
    return result;
}

QVariantMap movieToMap(const core::Movie &movie)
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
        {QStringLiteral("videos"), videoFilesToList(movie.videos)},
    };
}

QVariantList moviesToList(const QList<core::Movie> &movies)
{
    QVariantList result;
    result.reserve(movies.size());
    for (const core::Movie &movie : movies) result.append(movieToMap(movie));
    return result;
}

QVariantMap seriesToMap(const core::Series &series)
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

QVariantList seriesToList(const QList<core::Series> &series)
{
    QVariantList result;
    result.reserve(series.size());
    for (const core::Series &entry : series) result.append(seriesToMap(entry));
    return result;
}

QVariantMap episodeToMap(const core::Episode &episode)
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
        {QStringLiteral("videos"), videoFilesToList(episode.videos)},
    };
}

QVariantList episodesToList(const QList<core::Episode> &episodes)
{
    QVariantList result;
    result.reserve(episodes.size());
    for (const core::Episode &episode : episodes) result.append(episodeToMap(episode));
    return result;
}

QVariantMap creditToMap(const core::Credit &credit)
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

QVariantList creditsToList(const QList<core::Credit> &credits)
{
    QVariantList result;
    result.reserve(credits.size());
    for (const core::Credit &credit : credits) result.append(creditToMap(credit));
    return result;
}

} // namespace baander::app
