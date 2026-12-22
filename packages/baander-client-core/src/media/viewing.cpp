#include "baander/client/media/viewing.h"

#include "baander/client/api/fetch.h"

#include <algorithm>
#include <cmath>

namespace baander::client {

namespace {

std::optional<VideoFile> readVideo(const Json &json)
{
    const Json &source = json["source"];
    VideoFile video{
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

std::string twoDigits(std::int64_t number)
{
    return (number >= 0 && number < 10 ? "0" : "") + std::to_string(number);
}

} // namespace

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

const VideoFile *defaultVideo(const std::string &defaultPublicId, const std::vector<VideoFile> &videos)
{
    if (videos.empty()) return nullptr;
    const auto named = std::ranges::find(videos, defaultPublicId, &VideoFile::publicId);
    return named == videos.end() ? &videos.front() : &*named;
}

double resumePosition(const std::string &defaultPublicId, const std::vector<VideoFile> &videos)
{
    const VideoFile *video = defaultVideo(defaultPublicId, videos);
    return video == nullptr ? 0 : video->positionSeconds.value_or(0);
}

std::string openingSeason(const Series &series, const std::optional<ViewingItem> &nextEpisode)
{
    if (nextEpisode && nextEpisode->titleKind == "episode" && nextEpisode->seasonNumber) {
        const auto next = std::ranges::find(series.seasons, *nextEpisode->seasonNumber, &Season::number);
        if (next != series.seasons.end()) return next->publicId;
    }
    const Season *first = nullptr;
    for (const Season &season : series.seasons) {
        if (season.number > 0 && (first == nullptr || season.number < first->number)) first = &season;
    }
    if (first != nullptr) return first->publicId;
    if (series.unseasonedCount > 0) return std::string(kUnseasoned);
    return series.seasons.empty() ? std::string() : series.seasons.front().publicId;
}

std::vector<Episode> episodesOfSeason(const std::vector<Episode> &episodes, std::string_view seasonPublicId)
{
    std::vector<Episode> selected;
    std::ranges::copy_if(episodes, std::back_inserter(selected), [seasonPublicId](const Episode &episode) {
        if (seasonPublicId.empty()) return true;
        if (seasonPublicId == kUnseasoned) return episode.seasonPublicId.empty() && episode.seasonNumber.value_or(0) == 0;
        return episode.seasonPublicId == seasonPublicId;
    });
    return selected;
}

std::string episodeLabel(std::optional<int> season, std::optional<int> episode, std::optional<int> absolute)
{
    if (season && episode) return "S" + twoDigits(*season) + " E" + twoDigits(*episode);
    if (season) return "S" + twoDigits(*season);
    if (episode) return "E" + twoDigits(*episode);
    return absolute ? "Episode " + std::to_string(*absolute) : std::string();
}

std::string mediaDuration(double seconds)
{
    if (!std::isfinite(seconds) || seconds < 0) return "—";
    const std::int64_t total = std::llround(seconds);
    const std::string minutesAndSeconds = twoDigits(total / 60 % 60) + ':' + twoDigits(total % 60);
    return total < 3600 ? minutesAndSeconds : twoDigits(total / 3600) + ':' + minutesAndSeconds;
}

} // namespace baander::client
