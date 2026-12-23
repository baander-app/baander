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
 * The movies and series that an app for a remote control shows: the two home pages, the two grids, and the
 * movie and the series that are open. Every row and title is the server's with what describeMovie() and its
 * like add. What was read stays until the next answer, also when that is a failure.
 */
class TitlePages
{
public:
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

    /** The rows to watch next are a part of both home pages. */
    enum class Part { Everything, MoviesHome, SeriesHome, Movies, Series, OpenMovie, OpenSeries };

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

    /** Reads both home pages and both grids. */
    void loadPages();
    /** The movies that were begun, and the episodes to watch next. */
    void loadMoviesHome();
    /** The episodes that were begun, and those to watch next. */
    void loadSeriesHome();
    void loadMovies();
    void loadSeries();
    void openMovie(std::string movieId);
    void openSeries(std::string seriesId);

    const Rows &moviesHome() const { return moviesHome_; }
    const Rows &seriesHome() const { return seriesHome_; }
    const Json &upNext() const { return upNext_; }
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
    void loadHome(Part part, Rows &home, std::string_view titleKind);
    template<class Title>
    void loadGrid(Part part, Rows &grid, void (ViewingClient::*fetch)(ViewingClient::Done<std::vector<Title>>), void (*describe)(Json &));
    /** The answers that a part waits for. */
    Scope &waiting(Part part) { return waiting_[static_cast<std::size_t>(part)]; }

    Loop &loop_;
    std::optional<ViewingClient> viewing_;
    Rows moviesHome_;
    Rows seriesHome_;
    Json upNext_ = Json::array();
    Rows movies_;
    Rows series_;
    OpenMovie openMovie_;
    OpenSeries openSeries_;
    std::array<Scope, 7> waiting_;
};

} // namespace baander::client
