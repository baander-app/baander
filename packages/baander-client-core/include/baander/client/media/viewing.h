#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/time.h"

#include <optional>
#include <string>
#include <vector>

namespace baander::client {

/** A row to resume or to watch next: a movie or an episode with the video it plays. */
struct ViewingItem
{
    /** `movie` or `episode` */
    std::string titleKind;
    std::string titleId;
    std::string videoId;
    std::string title;
    std::string posterUrl;
    std::string seriesTitle;
    std::optional<int> seasonNumber;
    std::optional<int> episodeNumber;
    double positionSeconds = 0;
    std::optional<WallTime> lastPlayedAt;
    std::optional<WallTime> expiresAt;

    friend bool operator==(const ViewingItem &, const ViewingItem &) = default;
};

/** A playable version of a movie or an episode. */
struct VideoFile
{
    std::string publicId;
    std::optional<int> width;
    std::optional<int> height;
    std::optional<double> duration;
    std::optional<double> positionSeconds;
    std::string sourceKind;
    std::string discFormat;
    bool hasDiscMenu = false;
    bool playable = true;
    std::string unavailableReason;

    friend bool operator==(const VideoFile &, const VideoFile &) = default;
};

struct Genre
{
    std::string slug;
    std::string name;

    friend bool operator==(const Genre &, const Genre &) = default;
};

struct Movie
{
    std::string publicId;
    std::string title;
    std::optional<int> year;
    std::string releaseDate;
    std::string overview;
    std::string summary;
    std::string tagline;
    std::string posterUrl;
    std::string backdropUrl;
    std::optional<int> runtime;
    std::optional<double> rating;
    std::string libraryPublicId;
    std::string metadataSource;
    std::string defaultVideoPublicId;
    bool watched = false;
    std::optional<double> progress;
    std::vector<Genre> genres;
    std::vector<VideoFile> videos;

    friend bool operator==(const Movie &, const Movie &) = default;
};

struct Credit
{
    std::string publicId;
    std::string personPublicId;
    std::string name;
    std::string profileUrl;
    std::string role;
    std::string job;
    std::string characterName;
    std::string department;

    friend bool operator==(const Credit &, const Credit &) = default;
};

struct Season
{
    std::string publicId;
    int number = 0;
    std::string name;
    int ownedCount = 0;
    int totalCount = 0;
    int watchedCount = 0;

    friend bool operator==(const Season &, const Season &) = default;
};

struct Series
{
    std::string publicId;
    std::string name;
    std::string overview;
    std::string posterUrl;
    std::string backdropUrl;
    std::string libraryPublicId;
    std::string metadataSource;
    int unseasonedCount = 0;
    std::vector<Season> seasons;

    friend bool operator==(const Series &, const Series &) = default;
};

struct Episode
{
    std::string publicId;
    std::string name;
    std::string overview;
    std::string stillUrl;
    std::string airDate;
    std::optional<int> seasonNumber;
    std::optional<int> episodeNumber;
    std::optional<int> absoluteNumber;
    std::string seriesPublicId;
    std::string seriesName;
    std::string seasonPublicId;
    std::string defaultVideoPublicId;
    bool watched = false;
    std::optional<double> progress;
    std::vector<VideoFile> videos;

    friend bool operator==(const Episode &, const Episode &) = default;
};

/** Nothing without the title and video to play. */
std::optional<ViewingItem> readViewingItem(const Json &json);
/** Also a video without an id, which nothing can play. */
VideoFile readVideoFile(const Json &json);
std::optional<Movie> readMovie(const Json &json);
std::optional<Series> readSeries(const Json &json);
std::optional<Episode> readEpisode(const Json &json);
std::optional<Credit> readCredit(const Json &json);

/** The members that the server has for them, null where nothing is known. */
Json toJson(const ViewingItem &item);
Json toJson(const Movie &movie);
Json toJson(const Series &series);
Json toJson(const Episode &episode);
Json toJson(const Credit &credit);

} // namespace baander::client
