#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/media/viewing.h"

#include <expected>
#include <functional>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

struct MovieDetail
{
    Movie movie;
    std::vector<Credit> credits;
};

struct SeriesDetail
{
    Series series;
    std::vector<Episode> episodes;
    std::vector<Credit> credits;
    std::string openingSeason;
};

struct GenreOfMovies
{
    Genre genre;
    int count = 0;
};

/** What the start page of the movies shows of the library. */
struct MovieDiscovery
{
    std::vector<Movie> recentlyAdded;
    std::vector<GenreOfMovies> genres;
};

/**
 * Reads a member's viewing rows and the movies and series. It keeps nothing, so an answer arrives also
 * when this object is gone, as long as the ApiClient is there.
 */
class ViewingClient
{
public:
    template<class Value>
    using Done = std::function<void(std::expected<Value, Failure>)>;

    ViewingClient(Loop &loop, ApiClient &api) : loop_(loop), api_(api) {}

    /** What was started and not finished, `movie` or `episode` only when a kind is named. */
    void fetchContinueWatching(std::string_view titleKind, Done<std::vector<ViewingItem>> done);
    void fetchUpNext(Done<std::vector<ViewingItem>> done);
    void fetchMovies(Done<std::vector<Movie>> done);
    void fetchDiscovery(Done<MovieDiscovery> done);
    /** The newest movies of a genre, as many as a row shows. */
    void fetchNewestOfGenre(std::string_view slug, Done<std::vector<Movie>> done);
    void fetchMoviesOfGenre(std::string_view slug, Done<std::vector<Movie>> done);
    void fetchFavoriteMovies(Done<std::vector<Movie>> done);
    void fetchMovieDetail(std::string_view publicId, Done<MovieDetail> done);
    void fetchSeries(Done<std::vector<Series>> done);
    /** The first series of the library, as many as a row shows. */
    void fetchSomeSeries(Done<std::vector<Series>> done);
    /** The season of the episode to watch next is the one to open. */
    void fetchSeriesDetail(std::string_view publicId, std::optional<ViewingItem> nextEpisode, Done<SeriesDetail> done);

private:
    Loop &loop_;
    ApiClient &api_;
};

} // namespace baander::client
