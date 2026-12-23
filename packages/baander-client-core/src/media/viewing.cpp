#include "baander/client/media/viewing.h"

#include "baander/client/api/fetch.h"

#include <utility>

namespace baander::client {

namespace {

std::optional<VideoFile> readVideo(const Json &json)
{
    VideoFile video = readVideoFile(json);
    return video.publicId.empty() ? std::nullopt : std::optional(std::move(video));
}

std::optional<Genre> readGenre(const Json &json)
{
    Genre genre{.slug = json["slug"].string(), .name = json["name"].string()};
    return genre.name.empty() ? std::nullopt : std::optional(std::move(genre));
}

std::optional<Season> readSeason(const Json &json)
{
    Season season{
        .publicId = json["publicId"].string(),
        .number = intOf(json["number"]),
        .name = json["name"].string(),
        .ownedCount = intOf(json["ownedCount"]),
        .totalCount = intOf(json["totalCount"]),
        .watchedCount = intOf(json["watchedCount"]),
    };
    return season.publicId.empty() ? std::nullopt : std::optional(std::move(season));
}

template<class Value>
Json listJson(const std::vector<Value> &values, Json (*write)(const Value &))
{
    Json::Array list;
    list.reserve(values.size());
    for (const Value &value : values) list.push_back(write(value));
    return list;
}

Json textOrNull(const std::string &text)
{
    return text.empty() ? Json() : Json(text);
}

Json videoJson(const VideoFile &video)
{
    return Json::object({
        {"publicId", video.publicId},
        {"width", video.width},
        {"height", video.height},
        {"duration", video.duration},
        {"positionSeconds", video.positionSeconds},
        {"source", Json::object({
             {"kind", video.sourceKind},
             {"format", textOrNull(video.discFormat)},
             {"menu", video.hasDiscMenu},
             {"playable", video.playable},
             {"unavailableReason", textOrNull(video.unavailableReason)},
         })},
    });
}

Json genreJson(const Genre &genre)
{
    return Json::object({{"slug", genre.slug}, {"name", genre.name}});
}

Json seasonJson(const Season &season)
{
    return Json::object({
        {"publicId", season.publicId},
        {"number", season.number},
        {"name", season.name},
        {"ownedCount", season.ownedCount},
        {"totalCount", season.totalCount},
        {"watchedCount", season.watchedCount},
    });
}

} // namespace

VideoFile readVideoFile(const Json &json)
{
    const Json &source = json["source"];
    return {
        .publicId = json["publicId"].string(),
        .width = maybeInt(json["width"]),
        .height = maybeInt(json["height"]),
        .duration = json["duration"].maybeNumber(),
        .positionSeconds = json["positionSeconds"].maybeNumber(),
        .sourceKind = source["kind"].string(),
        .discFormat = source["format"].string(),
        .hasDiscMenu = source["menu"].boolean(),
        .playable = source["playable"].boolean(true),
        .unavailableReason = source["unavailableReason"].string(),
    };
}

std::optional<ViewingItem> readViewingItem(const Json &json)
{
    ViewingItem item{
        .titleKind = json["titleKind"].string(),
        .titleId = json["titleId"].string(),
        .videoId = json["videoId"].string(),
        .title = json["title"].string(),
        .posterUrl = json["posterUrl"].string(),
        .seriesTitle = json["seriesTitle"].string(),
        .seasonNumber = maybeInt(json["seasonNumber"]),
        .episodeNumber = maybeInt(json["episodeNumber"]),
        .positionSeconds = json["positionSeconds"].number(),
        .lastPlayedAt = parseIsoTime(json["lastPlayedAt"].string()),
        .expiresAt = parseIsoTime(json["expiresAt"].string()),
    };
    const bool known = item.titleKind == "movie" || item.titleKind == "episode";
    if (!known || item.titleId.empty() || item.videoId.empty()) return std::nullopt;
    return item;
}

std::optional<Movie> readMovie(const Json &json)
{
    Movie movie{
        .publicId = json["publicId"].string(),
        .title = json["title"].string(),
        .year = maybeInt(json["year"]),
        .releaseDate = json["releaseDate"].string(),
        .overview = json["overview"].string(),
        .summary = json["summary"].string(),
        .tagline = json["tagline"].string(),
        .posterUrl = json["posterUrl"].string(),
        .backdropUrl = json["backdropUrl"].string(),
        .runtime = maybeInt(json["runtime"]),
        .rating = json["rating"].maybeNumber(),
        .libraryPublicId = json["libraryPublicId"].string(),
        .metadataSource = json["metadataSource"].string(),
        .defaultVideoPublicId = json["defaultVideoPublicId"].string(),
        .watched = json["watched"].boolean(),
        .progress = json["progress"].maybeNumber(),
        .genres = readItems(json["genres"], readGenre),
        .videos = readItems(json["videos"], readVideo),
    };
    return movie.publicId.empty() ? std::nullopt : std::optional(std::move(movie));
}

std::optional<Series> readSeries(const Json &json)
{
    Series series{
        .publicId = json["publicId"].string(),
        .name = json["name"].string(),
        .overview = json["overview"].string(),
        .posterUrl = json["posterUrl"].string(),
        .backdropUrl = json["backdropUrl"].string(),
        .libraryPublicId = json["libraryPublicId"].string(),
        .metadataSource = json["metadataSource"].string(),
        .unseasonedCount = intOf(json["unseasonedCount"]),
        .seasons = readItems(json["seasons"], readSeason),
    };
    return series.publicId.empty() ? std::nullopt : std::optional(std::move(series));
}

std::optional<Episode> readEpisode(const Json &json)
{
    Episode episode{
        .publicId = json["publicId"].string(),
        .name = json["name"].string(),
        .overview = json["overview"].string(),
        .stillUrl = json["stillUrl"].string(),
        .airDate = json["airDate"].string(),
        .seasonNumber = maybeInt(json["seasonNumber"]),
        .episodeNumber = maybeInt(json["episodeNumber"]),
        .absoluteNumber = maybeInt(json["absoluteNumber"]),
        .seriesPublicId = json["seriesPublicId"].string(),
        .seriesName = json["seriesName"].string(),
        .seasonPublicId = json["seasonPublicId"].string(),
        .defaultVideoPublicId = json["defaultVideoPublicId"].string(),
        .watched = json["watched"].boolean(),
        .progress = json["progress"].maybeNumber(),
        .videos = readItems(json["videos"], readVideo),
    };
    return episode.publicId.empty() ? std::nullopt : std::optional(std::move(episode));
}

std::optional<Credit> readCredit(const Json &json)
{
    const Json &role = json["role"];
    Credit credit{
        .publicId = json["publicId"].string(),
        .personPublicId = json["personPublicId"].string(),
        .name = json["name"].string(),
        .profileUrl = json["profileUrl"].string(),
        .role = role["role"].string(),
        .job = role["job"].string(),
        .characterName = role["characterName"].string(),
        .department = role["department"].string(),
    };
    return credit.name.empty() ? std::nullopt : std::optional(std::move(credit));
}

Json toJson(const ViewingItem &item)
{
    return Json::object({
        {"titleKind", item.titleKind},
        {"titleId", item.titleId},
        {"videoId", item.videoId},
        {"title", item.title},
        {"posterUrl", item.posterUrl},
        {"seriesTitle", textOrNull(item.seriesTitle)},
        {"seasonNumber", item.seasonNumber},
        {"episodeNumber", item.episodeNumber},
        {"positionSeconds", item.positionSeconds},
        {"lastPlayedAt", item.lastPlayedAt.transform(isoTime)},
        {"expiresAt", item.expiresAt.transform(isoTime)},
    });
}

Json toJson(const Movie &movie)
{
    return Json::object({
        {"publicId", movie.publicId},
        {"title", movie.title},
        {"year", movie.year},
        {"releaseDate", movie.releaseDate},
        {"overview", movie.overview},
        {"summary", movie.summary},
        {"tagline", movie.tagline},
        {"posterUrl", movie.posterUrl},
        {"backdropUrl", movie.backdropUrl},
        {"runtime", movie.runtime},
        {"rating", movie.rating},
        {"libraryPublicId", movie.libraryPublicId},
        {"metadataSource", movie.metadataSource},
        {"defaultVideoPublicId", movie.defaultVideoPublicId},
        {"watched", movie.watched},
        {"progress", movie.progress},
        {"genres", listJson(movie.genres, genreJson)},
        {"videos", listJson(movie.videos, videoJson)},
    });
}

Json toJson(const Series &series)
{
    return Json::object({
        {"publicId", series.publicId},
        {"name", series.name},
        {"overview", series.overview},
        {"posterUrl", series.posterUrl},
        {"backdropUrl", series.backdropUrl},
        {"libraryPublicId", series.libraryPublicId},
        {"metadataSource", series.metadataSource},
        {"unseasonedCount", series.unseasonedCount},
        {"seasons", listJson(series.seasons, seasonJson)},
    });
}

Json toJson(const Episode &episode)
{
    return Json::object({
        {"publicId", episode.publicId},
        {"name", episode.name},
        {"overview", episode.overview},
        {"stillUrl", episode.stillUrl},
        {"airDate", episode.airDate},
        {"seasonNumber", episode.seasonNumber},
        {"episodeNumber", episode.episodeNumber},
        {"absoluteNumber", episode.absoluteNumber},
        {"seriesPublicId", episode.seriesPublicId},
        {"seriesName", episode.seriesName},
        {"seasonPublicId", episode.seasonPublicId},
        {"defaultVideoPublicId", episode.defaultVideoPublicId},
        {"watched", episode.watched},
        {"progress", episode.progress},
        {"videos", listJson(episode.videos, videoJson)},
    });
}

Json toJson(const Credit &credit)
{
    return Json::object({
        {"publicId", credit.publicId},
        {"personPublicId", credit.personPublicId},
        {"name", credit.name},
        {"profileUrl", credit.profileUrl},
        {"role", Json::object({
             {"role", credit.role},
             {"job", credit.job},
             {"characterName", credit.characterName},
             {"department", credit.department},
         })},
        {"job", credit.job},
        {"characterName", credit.characterName},
    });
}

} // namespace baander::client
