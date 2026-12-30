#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/media/viewing_client.h"
#include "baander/client/playback/video_playback.h"

#include <array>
#include <cstddef>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** How the last try to read something from the server went. */
struct LoadState
{
    bool loading = false;
    /** The last try got no answer. */
    bool unreachable = false;
    /** One or more sentences to show, empty without a failure. */
    std::string error;

    friend bool operator==(const LoadState &, const LoadState &) = default;
};

/**
 * The movies and series that an app for a remote control shows: the two start pages, the two grids, the movies
 * of one genre or the favorite ones, and the movie and the series that are open. Every row and title is the
 * server's with what describeMovie() and its like add. What was read stays until the next answer, also when
 * that is a failure.
 */
class TitlePages
{
public:
    /** Rows of titles below each other. */
    struct Home
    {
        /**
         * Objects with `id`, `title`, `kind` and `items`; one without items is left out. The items of the kind
         * `begun` are what the member goes on with, movies with their `backdropUrl` and their `progress` from 0 to
         * 1 as far as they are known. The others are of the kind `movie` or `series`.
         */
        Json rows = Json::array();
        LoadState load;
    };

    struct Rows
    {
        /** An array. */
        Json items = Json::array();
        LoadState load;
    };

    struct OpenMovie
    {
        std::string id;
        /** Null until it is read. */
        Json movie;
        Json credits = Json::array();
        LoadState load;
    };

    struct OpenSeries
    {
        std::string id;
        /** Null until it is read. It has the members of describeEpisodesOf(). */
        Json series;
        Json episodes = Json::array();
        Json credits = Json::array();
        LoadState load;
    };

    enum class Part { Everything, MoviesHome, SeriesHome, Movies, Series, SomeMovies, OpenMovie, OpenSeries };

    explicit TitlePages(Loop &loop) : loop_(loop) {}

    /**
     * The client that reads from now on, or none. It has to outlive this object or be replaced. What the
     * client before had not answered is asked again.
     */
    void setApiClient(ApiClient *api);
    /** Forgets what the member before could see, and reads the pages and the open titles again with this client. */
    void changeMember(ApiClient *api);
    /** Forgets everything that was read or asked for. */
    void clear();

    /** Reads both start pages and both grids. */
    void loadPages();
    /** Reads what a member changes by watching: both start pages and the open titles. All of it stays until the answers. */
    void loadWatched();
    /** The movies that were begun, the newest ones, and the newest of the two largest genres. */
    void loadMoviesHome();
    /** The episodes that were begun, those to watch next, and some of the series. */
    void loadSeriesHome();
    void loadMovies();
    void loadSeries();
    void openGenre(std::string slug);
    void openFavoriteMovies();
    /** Reads the genre or the favorite movies that are open again. */
    void loadSomeMovies();
    void openMovie(std::string movieId);
    void openSeries(std::string seriesId);

    const Home &moviesHome() const { return moviesHome_; }
    const Home &seriesHome() const { return seriesHome_; }
    /** The genres that have movies, read with the start page: `slug`, `name`, `count` and `countText`. */
    const Json &genres() const { return genres_; }
    /** The movies of the open genre, or the favorite ones. */
    const Rows &someMovies() const { return someMovies_; }
    const Rows &movies() const { return movies_; }
    const Rows &series() const { return series_; }
    const OpenMovie &openMovie() const { return openMovie_; }
    const OpenSeries &openSeries() const { return openSeries_; }

    /** A video of the open movie, nothing while none is open. */
    std::optional<VideoRequest> movieVideo(const std::string &videoId, double start) const;
    /** A video of an episode of the open series. */
    VideoRequest episodeVideo(const std::string &videoId, double start) const;
    /** Whether a video of a title that was read is a disc with a menu that can be shown. */
    bool hasDiscMenu(std::string_view videoId) const;

    Signal<Part> changed;

private:
    /** Some movies of a genre. */
    struct GenreRow
    {
        std::string slug;
        std::string name;
        Json movies = Json::array();
    };

    /** Begins to read a start page and returns what takes each of its answers. The last one shows the page. */
    auto homeReader(Part part, Home &home, int answers);
    void takeDiscovery(const MovieDiscovery &discovery);
    void arrange(Part home);
    /** What is known of a movie, null of one that has not been read. */
    const Json &movieOf(const std::string &movieId) const;
    void readMovie();
    void readSeries();
    /** Adds to the open series the episode to go on with, which its start page has read. */
    void describeOpenSeries();
    template<class Title>
    void loadGrid(Part part, Rows &grid, auto fetch, void (*describe)(Json &));
    /** The answers that a part waits for. */
    Scope &waiting(Part part) { return waiting_[static_cast<std::size_t>(part)]; }

    Loop &loop_;
    std::optional<ViewingClient> viewing_;
    Home moviesHome_;
    Json begunMovies_ = Json::array();
    Json newMovies_ = Json::array();
    Json genres_ = Json::array();
    std::vector<GenreRow> genreRows_;
    Home seriesHome_;
    Json begunEpisodes_ = Json::array();
    Json upNext_ = Json::array();
    Json firstSeries_ = Json::array();
    Rows movies_;
    Rows series_;
    /** Nothing while the favorite movies are open. */
    std::optional<std::string> openGenre_;
    Rows someMovies_;
    OpenMovie openMovie_;
    OpenSeries openSeries_;
    std::array<Scope, 8> waiting_;
};

} // namespace baander::client
