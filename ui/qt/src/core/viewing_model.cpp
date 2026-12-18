#include "core/viewing_model.h"

#include <QJsonArray>
#include <QJsonValue>
#include <QStringList>

#include <algorithm>
#include <cmath>

namespace baander::core {

namespace {

QString stringValue(const QJsonObject &object, const QString &key)
{
    return object.value(key).toString();
}

std::optional<int> optionalInt(const QJsonObject &object, const QString &key)
{
    const QJsonValue value = object.value(key);
    if (value.isDouble()) return value.toInt();
    return std::nullopt;
}

std::optional<double> optionalDouble(const QJsonObject &object, const QString &key)
{
    const QJsonValue value = object.value(key);
    if (value.isDouble()) return value.toDouble();
    return std::nullopt;
}

std::optional<QDateTime> optionalDateTime(const QJsonObject &object, const QString &key)
{
    const QJsonValue value = object.value(key);
    if (!value.isString()) return std::nullopt;
    const QString text = value.toString();
    if (text.isEmpty()) return std::nullopt;
    QDateTime parsed = QDateTime::fromString(text, Qt::ISODateWithMs);
    if (!parsed.isValid()) parsed = QDateTime::fromString(text, Qt::ISODate);
    if (!parsed.isValid()) return std::nullopt;
    return parsed;
}

QList<VideoFile> videosFromArray(const QJsonValue &value)
{
    QList<VideoFile> videos;
    const QJsonArray array = value.toArray();
    for (const QJsonValue &entry : array) {
        if (!entry.isObject()) continue;
        const QJsonObject object = entry.toObject();
        const QJsonObject source = object.value(QStringLiteral("source")).toObject();
        VideoFile video;
        video.publicId = stringValue(object, QStringLiteral("publicId"));
        video.width = optionalInt(object, QStringLiteral("width"));
        video.height = optionalInt(object, QStringLiteral("height"));
        video.duration = optionalDouble(object, QStringLiteral("duration"));
        video.positionSeconds = optionalDouble(object, QStringLiteral("positionSeconds"));
        video.sourceKind = stringValue(source, QStringLiteral("kind"));
        video.discFormat = stringValue(source, QStringLiteral("format"));
        video.hasDiscMenu = source.value(QStringLiteral("menu")).toBool(false);
        video.playable = source.contains(QStringLiteral("playable"))
                             ? source.value(QStringLiteral("playable")).toBool(true)
                             : true;
        video.unavailableReason = stringValue(source, QStringLiteral("unavailableReason"));
        if (!video.publicId.isEmpty()) videos.append(video);
    }
    return videos;
}

QString episodeNumberLabel(const std::optional<int> &season, const std::optional<int> &episode)
{
    if (!season && !episode) return {};
    QStringList parts;
    if (season) parts.append(QStringLiteral("S%1").arg(*season, 2, 10, QLatin1Char('0')));
    if (episode) parts.append(QStringLiteral("E%1").arg(*episode, 2, 10, QLatin1Char('0')));
    return parts.join(QLatin1Char(' '));
}

const QJsonObject dataObjectOrSelf(const QJsonObject &object)
{
    const QJsonValue data = object.value(QStringLiteral("data"));
    return data.isObject() ? data.toObject() : object;
}

} // namespace

QString ViewingItem::episodeLabel() const
{
    if (!isEpisode()) return {};
    return episodeNumberLabel(seasonNumber, episodeNumber);
}

QString Episode::episodeLabel() const
{
    const QString label = episodeNumberLabel(seasonNumber, episodeNumber);
    if (!label.isEmpty()) return label;
    if (absoluteNumber) return QStringLiteral("Episode %1").arg(*absoluteNumber);
    return {};
}

double Episode::resumeSeconds() const
{
    return defaultVideoPosition(defaultVideoPublicId, videos);
}

std::optional<ViewingItem> viewingItemFromJson(const QJsonObject &object)
{
    if (object.isEmpty()) return std::nullopt;
    ViewingItem item;
    item.titleKind = stringValue(object, QStringLiteral("titleKind"));
    item.titleId = stringValue(object, QStringLiteral("titleId"));
    item.videoId = stringValue(object, QStringLiteral("videoId"));
    item.title = stringValue(object, QStringLiteral("title"));
    item.posterUrl = stringValue(object, QStringLiteral("posterUrl"));
    item.seriesTitle = stringValue(object, QStringLiteral("seriesTitle"));
    item.seasonNumber = optionalInt(object, QStringLiteral("seasonNumber"));
    item.episodeNumber = optionalInt(object, QStringLiteral("episodeNumber"));
    item.positionSeconds = optionalDouble(object, QStringLiteral("positionSeconds")).value_or(0);
    item.lastPlayedAt = optionalDateTime(object, QStringLiteral("lastPlayedAt"));
    item.expiresAt = optionalDateTime(object, QStringLiteral("expiresAt"));
    if (item.titleId.isEmpty() || item.videoId.isEmpty()) return std::nullopt;
    if (item.titleKind != QStringLiteral("movie") && item.titleKind != QStringLiteral("episode")) {
        return std::nullopt;
    }
    return item;
}

ViewingPage parseViewingPage(const QJsonObject &root)
{
    ViewingPage page;
    const QJsonObject data = root.value(QStringLiteral("data")).isObject()
                                 ? root.value(QStringLiteral("data")).toObject()
                                 : root;
    page.nextOffset = optionalInt(data, QStringLiteral("nextOffset"));
    page.expiresAt = optionalDateTime(data, QStringLiteral("expiresAt"));
    const QJsonArray items = data.value(QStringLiteral("items")).toArray();
    for (const QJsonValue &entry : items) {
        if (!entry.isObject()) continue;
        if (const auto item = viewingItemFromJson(entry.toObject())) page.items.append(*item);
    }
    return page;
}

std::optional<Movie> movieFromJson(const QJsonObject &object)
{
    if (object.isEmpty()) return std::nullopt;
    Movie movie;
    movie.publicId = stringValue(object, QStringLiteral("publicId"));
    movie.title = stringValue(object, QStringLiteral("title"));
    if (movie.publicId.isEmpty()) return std::nullopt;
    movie.year = optionalInt(object, QStringLiteral("year"));
    movie.releaseDate = stringValue(object, QStringLiteral("releaseDate"));
    movie.overview = stringValue(object, QStringLiteral("overview"));
    movie.summary = stringValue(object, QStringLiteral("summary"));
    movie.tagline = stringValue(object, QStringLiteral("tagline"));
    movie.posterUrl = stringValue(object, QStringLiteral("posterUrl"));
    movie.backdropUrl = stringValue(object, QStringLiteral("backdropUrl"));
    movie.runtime = optionalInt(object, QStringLiteral("runtime"));
    movie.rating = optionalDouble(object, QStringLiteral("rating"));
    movie.libraryPublicId = stringValue(object, QStringLiteral("libraryPublicId"));
    movie.metadataSource = stringValue(object, QStringLiteral("metadataSource"));
    movie.defaultVideoPublicId = stringValue(object, QStringLiteral("defaultVideoPublicId"));
    movie.watched = object.value(QStringLiteral("watched")).toBool(false);
    movie.progress = optionalDouble(object, QStringLiteral("progress"));
    const QJsonArray genres = object.value(QStringLiteral("genres")).toArray();
    for (const QJsonValue &entry : genres) {
        if (!entry.isObject()) continue;
        const QJsonObject genreObject = entry.toObject();
        Genre genre;
        genre.slug = stringValue(genreObject, QStringLiteral("slug"));
        genre.name = stringValue(genreObject, QStringLiteral("name"));
        if (!genre.name.isEmpty()) movie.genres.append(genre);
    }
    movie.videos = videosFromArray(object.value(QStringLiteral("videos")));
    return movie;
}

std::optional<Movie> parseMovieDetail(const QJsonObject &root)
{
    return movieFromJson(dataObjectOrSelf(root));
}

QList<Movie> parseMoviesPage(const QJsonObject &root)
{
    QList<Movie> movies;
    const QJsonArray data = root.value(QStringLiteral("data")).toArray();
    for (const QJsonValue &entry : data) {
        if (!entry.isObject()) continue;
        if (const auto movie = movieFromJson(entry.toObject())) movies.append(*movie);
    }
    return movies;
}

std::optional<Series> seriesFromJson(const QJsonObject &object)
{
    if (object.isEmpty()) return std::nullopt;
    Series series;
    series.publicId = stringValue(object, QStringLiteral("publicId"));
    series.name = stringValue(object, QStringLiteral("name"));
    if (series.publicId.isEmpty()) return std::nullopt;
    series.overview = stringValue(object, QStringLiteral("overview"));
    series.posterUrl = stringValue(object, QStringLiteral("posterUrl"));
    series.backdropUrl = stringValue(object, QStringLiteral("backdropUrl"));
    series.libraryPublicId = stringValue(object, QStringLiteral("libraryPublicId"));
    series.metadataSource = stringValue(object, QStringLiteral("metadataSource"));
    series.unseasonedCount = optionalInt(object, QStringLiteral("unseasonedCount")).value_or(0);
    const QJsonArray seasons = object.value(QStringLiteral("seasons")).toArray();
    for (const QJsonValue &entry : seasons) {
        if (!entry.isObject()) continue;
        const QJsonObject seasonObject = entry.toObject();
        Season season;
        season.publicId = stringValue(seasonObject, QStringLiteral("publicId"));
        season.number = optionalInt(seasonObject, QStringLiteral("number")).value_or(0);
        season.name = stringValue(seasonObject, QStringLiteral("name"));
        season.ownedCount = optionalInt(seasonObject, QStringLiteral("ownedCount")).value_or(0);
        season.totalCount = optionalInt(seasonObject, QStringLiteral("totalCount")).value_or(0);
        season.watchedCount = optionalInt(seasonObject, QStringLiteral("watchedCount")).value_or(0);
        if (!season.publicId.isEmpty()) series.seasons.append(season);
    }
    return series;
}

std::optional<Series> parseSeriesDetail(const QJsonObject &root)
{
    return seriesFromJson(dataObjectOrSelf(root));
}

QList<Series> parseSeriesPage(const QJsonObject &root)
{
    QList<Series> series;
    const QJsonArray data = root.value(QStringLiteral("data")).toArray();
    for (const QJsonValue &entry : data) {
        if (!entry.isObject()) continue;
        if (const auto item = seriesFromJson(entry.toObject())) series.append(*item);
    }
    return series;
}

std::optional<Episode> episodeFromJson(const QJsonObject &object)
{
    if (object.isEmpty()) return std::nullopt;
    Episode episode;
    episode.publicId = stringValue(object, QStringLiteral("publicId"));
    episode.name = stringValue(object, QStringLiteral("name"));
    if (episode.publicId.isEmpty()) return std::nullopt;
    episode.overview = stringValue(object, QStringLiteral("overview"));
    episode.stillUrl = stringValue(object, QStringLiteral("stillUrl"));
    episode.airDate = stringValue(object, QStringLiteral("airDate"));
    episode.seasonNumber = optionalInt(object, QStringLiteral("seasonNumber"));
    episode.episodeNumber = optionalInt(object, QStringLiteral("episodeNumber"));
    episode.absoluteNumber = optionalInt(object, QStringLiteral("absoluteNumber"));
    episode.seriesPublicId = stringValue(object, QStringLiteral("seriesPublicId"));
    episode.seriesName = stringValue(object, QStringLiteral("seriesName"));
    episode.seasonPublicId = stringValue(object, QStringLiteral("seasonPublicId"));
    episode.defaultVideoPublicId = stringValue(object, QStringLiteral("defaultVideoPublicId"));
    episode.watched = object.value(QStringLiteral("watched")).toBool(false);
    episode.progress = optionalDouble(object, QStringLiteral("progress"));
    episode.videos = videosFromArray(object.value(QStringLiteral("videos")));
    return episode;
}

QList<Episode> parseEpisodesPage(const QJsonObject &root)
{
    QList<Episode> episodes;
    const QJsonArray data = root.value(QStringLiteral("data")).toArray();
    for (const QJsonValue &entry : data) {
        if (!entry.isObject()) continue;
        if (const auto episode = episodeFromJson(entry.toObject())) episodes.append(*episode);
    }
    return episodes;
}

std::optional<Credit> creditFromJson(const QJsonObject &object)
{
    if (object.isEmpty()) return std::nullopt;
    Credit credit;
    credit.publicId = stringValue(object, QStringLiteral("publicId"));
    credit.personPublicId = stringValue(object, QStringLiteral("personPublicId"));
    credit.name = stringValue(object, QStringLiteral("name"));
    if (credit.name.isEmpty()) return std::nullopt;
    credit.profileUrl = stringValue(object, QStringLiteral("profileUrl"));
    const QJsonObject role = object.value(QStringLiteral("role")).toObject();
    credit.role = stringValue(role, QStringLiteral("role"));
    credit.job = stringValue(role, QStringLiteral("job"));
    credit.characterName = stringValue(role, QStringLiteral("characterName"));
    credit.department = stringValue(role, QStringLiteral("department"));
    return credit;
}

QList<Credit> parseCreditsPage(const QJsonObject &root)
{
    QList<Credit> credits;
    const QJsonArray data = root.value(QStringLiteral("data")).toArray();
    for (const QJsonValue &entry : data) {
        if (!entry.isObject()) continue;
        if (const auto credit = creditFromJson(entry.toObject())) credits.append(*credit);
    }
    return credits;
}

QString defaultVideoId(const QString &preferredId, const QList<VideoFile> &videos)
{
    if (!preferredId.isEmpty()) {
        for (const VideoFile &video : videos) {
            if (video.publicId == preferredId) return video.publicId;
        }
    }
    if (!videos.isEmpty()) return videos.first().publicId;
    return preferredId;
}

double defaultVideoPosition(const QString &preferredId, const QList<VideoFile> &videos)
{
    if (!videos.isEmpty()) {
        const VideoFile *chosen = nullptr;
        if (!preferredId.isEmpty()) {
            for (const VideoFile &video : videos) {
                if (video.publicId == preferredId) {
                    chosen = &video;
                    break;
                }
            }
        }
        if (chosen == nullptr) chosen = &videos.first();
        return chosen->positionSeconds.value_or(0);
    }
    return 0;
}

double movieResumeSeconds(const Movie &movie)
{
    return defaultVideoPosition(movie.defaultVideoPublicId, movie.videos);
}

QString seasonPublicIdForNextEpisode(const Series &series, const ViewingItem &nextEpisode)
{
    if (nextEpisode.titleKind != QStringLiteral("episode")) return {};
    if (!nextEpisode.seasonNumber) return {};
    for (const Season &season : series.seasons) {
        if (season.number == *nextEpisode.seasonNumber) return season.publicId;
    }
    return {};
}

QString initialSeriesSeasonPublicId(const Series &series, const std::optional<ViewingItem> &nextEpisode)
{
    if (nextEpisode) {
        const QString nextSeason = seasonPublicIdForNextEpisode(series, *nextEpisode);
        if (!nextSeason.isEmpty()) return nextSeason;
    }

    const Season *firstNumbered = nullptr;
    for (const Season &season : series.seasons) {
        if (season.number <= 0) continue;
        if (firstNumbered == nullptr || season.number < firstNumbered->number) firstNumbered = &season;
    }
    if (firstNumbered != nullptr) return firstNumbered->publicId;
    if (series.unseasonedCount > 0) return QString(unseasonedSeasonId);
    if (!series.seasons.isEmpty()) return series.seasons.first().publicId;
    return {};
}

QList<Episode> episodesForSeason(const QList<Episode> &episodes, const QString &seasonPublicId)
{
    if (seasonPublicId.isEmpty()) return episodes;
    const bool unseasoned = seasonPublicId == unseasonedSeasonId;
    QList<Episode> selected;
    for (const Episode &episode : episodes) {
        const bool episodeUnseasoned = episode.seasonPublicId.isEmpty()
                                       && (!episode.seasonNumber || *episode.seasonNumber == 0);
        if (unseasoned ? episodeUnseasoned : episode.seasonPublicId == seasonPublicId) {
            selected.append(episode);
        }
    }
    return selected;
}

QString formatMediaDuration(double seconds)
{
    if (!std::isfinite(seconds) || seconds < 0) return QStringLiteral("—");
    const qint64 totalSeconds = static_cast<qint64>(std::llround(seconds));
    const qint64 minutes = totalSeconds / 60;
    const qint64 secs = totalSeconds % 60;
    if (totalSeconds >= 3600) {
        const qint64 hours = totalSeconds / 3600;
        return QStringLiteral("%1:%2:%3")
            .arg(hours, 2, 10, QLatin1Char('0'))
            .arg(minutes % 60, 2, 10, QLatin1Char('0'))
            .arg(secs, 2, 10, QLatin1Char('0'));
    }
    return QStringLiteral("%1:%2").arg(minutes, 2, 10, QLatin1Char('0')).arg(secs, 2, 10, QLatin1Char('0'));
}

} // namespace baander::core
