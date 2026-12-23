#include "baander/client/library/title_pages.h"

#include "baander/client/library/media_facts.h"
#include "baander/client/library/movies.h"
#include "baander/client/library/series.h"
#include "baander/client/library/viewing.h"

#include <algorithm>
#include <memory>
#include <utility>

namespace baander::client {

namespace {

template<class Value>
Json described(const Value &value, void (*describe)(Json &))
{
    Json row = toJson(value);
    describe(row);
    return row;
}

template<class Value>
Json described(const std::vector<Value> &values, void (*describe)(Json &))
{
    Json::Array rows;
    rows.reserve(values.size());
    for (const Value &value : values) rows.push_back(described(value, describe));
    return rows;
}

LoadState failed(const Failure &failure)
{
    return {.loading = false, .unreachable = isUnreachable(failure), .error = failure.message};
}

/** Several requests fill a page: the first failure is the one to show. */
void addFailure(LoadState &load, const Failure &failure)
{
    if (load.error.empty()) load.error = failure.message;
    load.unreachable = load.unreachable || isUnreachable(failure);
}

bool listsVideo(const Json &title, std::string_view videoId)
{
    return std::ranges::any_of(title["videos"].items(), [videoId](const Json &video) { return video["publicId"].string() == videoId; });
}

bool hasMenu(const Json &title, std::string_view videoId)
{
    return std::ranges::any_of(title["videos"].items(), [videoId](const Json &video) {
        return video["publicId"].string() == videoId && video["source"]["menu"].boolean();
    });
}

} // namespace

void TitlePages::setApiClient(ApiClient *api)
{
    if (api == nullptr) viewing_.reset();
    else viewing_.emplace(loop_, *api);
    if (moviesHome_.load.loading) loadMoviesHome();
    if (seriesHome_.load.loading) loadSeriesHome();
    if (movies_.load.loading) loadMovies();
    if (series_.load.loading) loadSeries();
    if (openMovie_.load.loading) openMovie(openMovie_.id);
    if (openSeries_.load.loading) openSeries(openSeries_.id);
}

void TitlePages::changeMember(ApiClient *api)
{
    const std::string movie = openMovie_.id;
    const std::string series = openSeries_.id;
    clear();
    setApiClient(api);
    if (api == nullptr) return;
    loadPages();
    if (!movie.empty()) openMovie(movie);
    if (!series.empty()) openSeries(series);
}

void TitlePages::clear()
{
    for (Scope &answers : waiting_) answers.restart();
    moviesHome_ = {};
    seriesHome_ = {};
    upNext_ = Json::array();
    movies_ = {};
    series_ = {};
    openMovie_ = {};
    openSeries_ = {};
    changed(Part::Everything);
}

void TitlePages::loadPages()
{
    loadMoviesHome();
    loadSeriesHome();
    loadMovies();
    loadSeries();
}

void TitlePages::loadMoviesHome()
{
    loadHome(Part::MoviesHome, moviesHome_, "movie");
}

void TitlePages::loadSeriesHome()
{
    loadHome(Part::SeriesHome, seriesHome_, "episode");
}

void TitlePages::loadHome(Part part, Rows &home, std::string_view titleKind)
{
    Scope &answers = waiting(part);
    answers.restart();
    if (!viewing_) {
        home = {};
        return changed(part);
    }
    home.load = {.loading = true, .unreachable = false, .error = {}};
    const auto take = [this, part, &home, missing = std::make_shared<int>(2)](Json &rows, const std::expected<std::vector<ViewingItem>, Failure> &answer) {
        if (answer) rows = described(*answer, describeViewingItem);
        else addFailure(home.load, answer.error());
        home.load.loading = --*missing > 0;
        changed(part);
    };
    viewing_->fetchContinueWatching(titleKind, answers.callback([take, &home](const auto &answer) { take(home.items, answer); }));
    viewing_->fetchUpNext(answers.callback([this, take](const auto &answer) { take(upNext_, answer); }));
    changed(part);
}

void TitlePages::loadMovies()
{
    loadGrid(Part::Movies, movies_, &ViewingClient::fetchMovies, describeMovie);
}

void TitlePages::loadSeries()
{
    loadGrid(Part::Series, series_, &ViewingClient::fetchSeries, describeSeries);
}

template<class Title>
void TitlePages::loadGrid(Part part, Rows &grid, void (ViewingClient::*fetch)(ViewingClient::Done<std::vector<Title>>), void (*describe)(Json &))
{
    Scope &answers = waiting(part);
    answers.restart();
    if (!viewing_) {
        grid = {};
        return changed(part);
    }
    grid.load = {.loading = true, .unreachable = false, .error = {}};
    ((*viewing_).*fetch)(answers.callback([this, part, &grid, describe](const std::expected<std::vector<Title>, Failure> &answer) {
        if (answer) grid = {.items = described(*answer, describe), .load = {}};
        else grid.load = failed(answer.error());
        changed(part);
    }));
    changed(part);
}

void TitlePages::openMovie(std::string movieId)
{
    Scope &answers = waiting(Part::OpenMovie);
    answers.restart();
    openMovie_ = {};
    openMovie_.id = std::move(movieId);
    if (!viewing_) {
        openMovie_.load.error = kNoClient;
        return changed(Part::OpenMovie);
    }
    openMovie_.load.loading = true;
    viewing_->fetchMovieDetail(openMovie_.id, answers.callback([this](const std::expected<MovieDetail, Failure> &answer) {
        if (answer) {
            openMovie_.movie = described(answer->movie, describeMovie);
            openMovie_.credits = described(answer->credits, describeCredit);
            openMovie_.load = {};
        } else {
            openMovie_.load = failed(answer.error());
        }
        changed(Part::OpenMovie);
    }));
    changed(Part::OpenMovie);
}

void TitlePages::openSeries(std::string seriesId)
{
    Scope &answers = waiting(Part::OpenSeries);
    answers.restart();
    openSeries_ = {};
    openSeries_.id = std::move(seriesId);
    if (!viewing_) {
        openSeries_.load.error = kNoClient;
        return changed(Part::OpenSeries);
    }
    openSeries_.load.loading = true;
    viewing_->fetchSeriesDetail(openSeries_.id, std::nullopt, answers.callback([this](const std::expected<SeriesDetail, Failure> &answer) {
        if (answer) {
            openSeries_.episodes = described(answer->episodes, describeEpisode);
            openSeries_.series = described(answer->series, describeSeries);
            describeEpisodesOf(openSeries_.series, openSeries_.episodes.items(), upNext_.items());
            openSeries_.credits = described(answer->credits, describeCredit);
            openSeries_.load = {};
        } else {
            openSeries_.load = failed(answer.error());
        }
        changed(Part::OpenSeries);
    }));
    changed(Part::OpenSeries);
}

std::optional<VideoRequest> TitlePages::movieVideo(const std::string &videoId, double start) const
{
    if (openMovie_.id.empty()) return std::nullopt;
    return videoOf(videoId, "movie", openMovie_.id, openMovie_.movie["title"].string(), start);
}

VideoRequest TitlePages::episodeVideo(const std::string &videoId, double start) const
{
    const Json::Array &episodes = openSeries_.episodes.items();
    const auto episode = std::ranges::find_if(episodes, [&videoId](const Json &one) {
        return one["defaultVideoPublicId"].string() == videoId || listsVideo(one, videoId);
    });
    if (episode == episodes.end()) return videoOf(videoId, "episode", {}, openSeries_.series["name"].string(), start);
    return videoOf(videoId, "episode", (*episode)["publicId"].string(), (*episode)["name"].string(), start);
}

bool TitlePages::hasDiscMenu(std::string_view videoId) const
{
    const auto shows = [videoId](const Json &title) { return hasMenu(title, videoId); };
    return shows(openMovie_.movie) || std::ranges::any_of(openSeries_.episodes.items(), shows)
        || std::ranges::any_of(movies_.items.items(), shows);
}

} // namespace baander::client
