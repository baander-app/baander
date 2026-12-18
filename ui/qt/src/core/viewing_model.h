#pragma once

#include <QDateTime>
#include <QJsonObject>
#include <QList>
#include <QString>
#include <QStringList>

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

    bool isMovie() const { return titleKind == QStringLiteral("movie"); }
    bool isEpisode() const { return titleKind == QStringLiteral("episode"); }
    bool isResumable() const { return positionSeconds > 0; }
    /** "S01 E02" for a numbered episode, empty otherwise. */
    QString episodeLabel() const;
};

struct ViewingPage
{
    QList<ViewingItem> items;
    std::optional<int> nextOffset;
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

    QString episodeLabel() const;
    double resumeSeconds() const;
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

/** Parse the envelope of /api/user/continue-watching and /api/user/up-next. */
ViewingPage parseViewingPage(const QJsonObject &root);

/** Parse one ViewingRowResource object; empty when it lacks a title id, video id or known kind. */
std::optional<ViewingItem> viewingItemFromJson(const QJsonObject &object);

/** Parse a single resource object or its `data` envelope. */
std::optional<Movie> movieFromJson(const QJsonObject &object);
std::optional<Movie> parseMovieDetail(const QJsonObject &root);
QList<Movie> parseMoviesPage(const QJsonObject &root);

std::optional<Series> seriesFromJson(const QJsonObject &object);
std::optional<Series> parseSeriesDetail(const QJsonObject &root);
QList<Series> parseSeriesPage(const QJsonObject &root);

std::optional<Episode> episodeFromJson(const QJsonObject &object);
QList<Episode> parseEpisodesPage(const QJsonObject &root);

std::optional<Credit> creditFromJson(const QJsonObject &object);
QList<Credit> parseCreditsPage(const QJsonObject &root);

/** The video a movie or episode plays by default: its named default, else its first version. */
QString defaultVideoId(const QString &preferredId, const QList<VideoFile> &videos);
double defaultVideoPosition(const QString &preferredId, const QList<VideoFile> &videos);
double movieResumeSeconds(const Movie &movie);

/**
 * The season a series detail opens on: the season of the member's next episode when it has one,
 * else the first numbered season, then unseasoned episodes, then the first listed season.
 * Returns "unseasoned" for episodes without a season.
 */
inline constexpr QLatin1StringView unseasonedSeasonId{"unseasoned"};
QString seasonPublicIdForNextEpisode(const Series &series, const ViewingItem &nextEpisode);
QString initialSeriesSeasonPublicId(const Series &series, const std::optional<ViewingItem> &nextEpisode = std::nullopt);

/** Episodes shown on a season tab; `seasonPublicId` may be "unseasoned". */
QList<Episode> episodesForSeason(const QList<Episode> &episodes, const QString &seasonPublicId);

/** Rounds seconds to mm:ss, or hh:mm:ss from one hour, as the web client does. */
QString formatMediaDuration(double seconds);

} // namespace baander::core
