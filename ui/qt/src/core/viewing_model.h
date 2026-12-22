#pragma once

#include "baander/client/media/viewing_client.h"

#include <QDateTime>
#include <QList>
#include <QString>

#include <optional>

namespace baander::core {

/** One resume or up-next row: a movie or an episode with its default file. */
struct ViewingItem
{
    QString titleKind;
    QString titleId;
    QString videoId;
    QString title;
    QString posterUrl;
    QString seriesTitle;
    std::optional<int> seasonNumber;
    std::optional<int> episodeNumber;
    double positionSeconds = 0;
    std::optional<QDateTime> lastPlayedAt;
    std::optional<QDateTime> expiresAt;
};

/** A playable version of a movie or episode. */
struct VideoFile
{
    QString publicId;
    std::optional<int> width;
    std::optional<int> height;
    std::optional<double> duration;
    std::optional<double> positionSeconds;
    QString sourceKind;
    QString discFormat;
    bool hasDiscMenu = false;
    bool playable = true;
    QString unavailableReason;
};

struct Genre
{
    QString slug;
    QString name;
};

struct Movie
{
    QString publicId;
    QString title;
    std::optional<int> year;
    QString releaseDate;
    QString overview;
    QString summary;
    QString tagline;
    QString posterUrl;
    QString backdropUrl;
    std::optional<int> runtime;
    std::optional<double> rating;
    QString libraryPublicId;
    QString metadataSource;
    QString defaultVideoPublicId;
    bool watched = false;
    std::optional<double> progress;
    QList<Genre> genres;
    QList<VideoFile> videos;
};

struct Credit
{
    QString publicId;
    QString personPublicId;
    QString name;
    QString profileUrl;
    QString role;
    QString job;
    QString characterName;
    QString department;
};

struct Season
{
    QString publicId;
    int number = 0;
    QString name;
    int ownedCount = 0;
    int totalCount = 0;
    int watchedCount = 0;
};

struct Series
{
    QString publicId;
    QString name;
    QString overview;
    QString posterUrl;
    QString backdropUrl;
    QString libraryPublicId;
    QString metadataSource;
    int unseasonedCount = 0;
    QList<Season> seasons;
};

struct Episode
{
    QString publicId;
    QString name;
    QString overview;
    QString stillUrl;
    QString airDate;
    std::optional<int> seasonNumber;
    std::optional<int> episodeNumber;
    std::optional<int> absoluteNumber;
    QString seriesPublicId;
    QString seriesName;
    QString seasonPublicId;
    QString defaultVideoPublicId;
    bool watched = false;
    std::optional<double> progress;
    QList<VideoFile> videos;
};

struct MovieDetail
{
    Movie movie;
    QList<Credit> credits;
};

struct SeriesDetail
{
    Series series;
    QList<Episode> episodes;
    QList<Credit> credits;
    QString initialSeasonPublicId;
};

ViewingItem itemToQt(const client::ViewingItem &item);
client::ViewingItem itemToCore(const ViewingItem &item);
Movie movieToQt(const client::Movie &movie);
Series seriesToQt(const client::Series &series);
MovieDetail detailToQt(const client::MovieDetail &detail);
SeriesDetail detailToQt(const client::SeriesDetail &detail);

} // namespace baander::core
