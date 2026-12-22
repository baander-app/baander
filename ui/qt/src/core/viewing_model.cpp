#include "core/viewing_model.h"

#include "core/bridge/convert.h"

#include <QTimeZone>

namespace baander::core {

namespace {

QDateTime timeToQt(client::WallTime time)
{
    return QDateTime::fromMSecsSinceEpoch(time.time_since_epoch().count(), QTimeZone::UTC);
}

client::WallTime timeToCore(const QDateTime &time)
{
    return client::WallTime(client::milliseconds(time.toMSecsSinceEpoch()));
}

VideoFile videoToQt(const client::VideoFile &video)
{
    return {
        .publicId = toQt(video.publicId),
        .width = video.width,
        .height = video.height,
        .duration = video.duration,
        .positionSeconds = video.positionSeconds,
        .sourceKind = toQt(video.sourceKind),
        .discFormat = toQt(video.discFormat),
        .hasDiscMenu = video.hasDiscMenu,
        .playable = video.playable,
        .unavailableReason = toQt(video.unavailableReason),
    };
}

Genre genreToQt(const client::Genre &genre)
{
    return {.slug = toQt(genre.slug), .name = toQt(genre.name)};
}

Credit creditToQt(const client::Credit &credit)
{
    return {
        .publicId = toQt(credit.publicId),
        .personPublicId = toQt(credit.personPublicId),
        .name = toQt(credit.name),
        .profileUrl = toQt(credit.profileUrl),
        .role = toQt(credit.role),
        .job = toQt(credit.job),
        .characterName = toQt(credit.characterName),
        .department = toQt(credit.department),
    };
}

Season seasonToQt(const client::Season &season)
{
    return {
        .publicId = toQt(season.publicId),
        .number = season.number,
        .name = toQt(season.name),
        .ownedCount = season.ownedCount,
        .totalCount = season.totalCount,
        .watchedCount = season.watchedCount,
    };
}

Episode episodeToQt(const client::Episode &episode)
{
    return {
        .publicId = toQt(episode.publicId),
        .name = toQt(episode.name),
        .overview = toQt(episode.overview),
        .stillUrl = toQt(episode.stillUrl),
        .airDate = toQt(episode.airDate),
        .seasonNumber = episode.seasonNumber,
        .episodeNumber = episode.episodeNumber,
        .absoluteNumber = episode.absoluteNumber,
        .seriesPublicId = toQt(episode.seriesPublicId),
        .seriesName = toQt(episode.seriesName),
        .seasonPublicId = toQt(episode.seasonPublicId),
        .defaultVideoPublicId = toQt(episode.defaultVideoPublicId),
        .watched = episode.watched,
        .progress = episode.progress,
        .videos = listToQt(episode.videos, videoToQt),
    };
}

} // namespace

ViewingItem itemToQt(const client::ViewingItem &item)
{
    return {
        .titleKind = toQt(item.titleKind),
        .titleId = toQt(item.titleId),
        .videoId = toQt(item.videoId),
        .title = toQt(item.title),
        .posterUrl = toQt(item.posterUrl),
        .seriesTitle = toQt(item.seriesTitle),
        .seasonNumber = item.seasonNumber,
        .episodeNumber = item.episodeNumber,
        .positionSeconds = item.positionSeconds,
        .lastPlayedAt = item.lastPlayedAt.transform(timeToQt),
        .expiresAt = item.expiresAt.transform(timeToQt),
    };
}

client::ViewingItem itemToCore(const ViewingItem &item)
{
    return {
        .titleKind = toCore(item.titleKind),
        .titleId = toCore(item.titleId),
        .videoId = toCore(item.videoId),
        .title = toCore(item.title),
        .posterUrl = toCore(item.posterUrl),
        .seriesTitle = toCore(item.seriesTitle),
        .seasonNumber = item.seasonNumber,
        .episodeNumber = item.episodeNumber,
        .positionSeconds = item.positionSeconds,
        .lastPlayedAt = item.lastPlayedAt.transform(timeToCore),
        .expiresAt = item.expiresAt.transform(timeToCore),
    };
}

Movie movieToQt(const client::Movie &movie)
{
    return {
        .publicId = toQt(movie.publicId),
        .title = toQt(movie.title),
        .year = movie.year,
        .releaseDate = toQt(movie.releaseDate),
        .overview = toQt(movie.overview),
        .summary = toQt(movie.summary),
        .tagline = toQt(movie.tagline),
        .posterUrl = toQt(movie.posterUrl),
        .backdropUrl = toQt(movie.backdropUrl),
        .runtime = movie.runtime,
        .rating = movie.rating,
        .libraryPublicId = toQt(movie.libraryPublicId),
        .metadataSource = toQt(movie.metadataSource),
        .defaultVideoPublicId = toQt(movie.defaultVideoPublicId),
        .watched = movie.watched,
        .progress = movie.progress,
        .genres = listToQt(movie.genres, genreToQt),
        .videos = listToQt(movie.videos, videoToQt),
    };
}

Series seriesToQt(const client::Series &series)
{
    return {
        .publicId = toQt(series.publicId),
        .name = toQt(series.name),
        .overview = toQt(series.overview),
        .posterUrl = toQt(series.posterUrl),
        .backdropUrl = toQt(series.backdropUrl),
        .libraryPublicId = toQt(series.libraryPublicId),
        .metadataSource = toQt(series.metadataSource),
        .unseasonedCount = series.unseasonedCount,
        .seasons = listToQt(series.seasons, seasonToQt),
    };
}

MovieDetail detailToQt(const client::MovieDetail &detail)
{
    return {.movie = movieToQt(detail.movie), .credits = listToQt(detail.credits, creditToQt)};
}

SeriesDetail detailToQt(const client::SeriesDetail &detail)
{
    return {
        .series = seriesToQt(detail.series),
        .episodes = listToQt(detail.episodes, episodeToQt),
        .credits = listToQt(detail.credits, creditToQt),
        .initialSeasonPublicId = toQt(detail.openingSeason),
    };
}

} // namespace baander::core
