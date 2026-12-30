#include "baander/client/library/title_pages.h"

#include "baander/client/library/media_facts.h"
#include "baander/client/library/movies.h"
#include "baander/client/library/series.h"
#include "baander/client/library/viewing.h"

#include <algorithm>
#include <functional>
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

/** From the length of the video, because what the list of all movies says of the progress is older than the position. */
double progressOf(const Json &begun, const Json &movie)
{
    const Json::Array &videos = movie["videos"].items();
    const std::string videoId = begun["videoId"].string();
    const auto video = std::ranges::find_if(videos, [&videoId](const Json &one) { return one["publicId"].string() == videoId; });
    const double length = video == videos.end() ? 0 : (*video)["duration"].number();
    return length > 0 ? std::min(1.0, begun["positionSeconds"].number() / length) : 0;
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
    if (someMovies_.load.loading) loadSomeMovies();
    if (openMovie_.load.loading) readMovie();
    if (openSeries_.load.loading) readSeries();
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
    for (Json *rows : {&begunMovies_, &newMovies_, &genres_, &begunEpisodes_, &upNext_, &firstSeries_}) *rows = Json::array();
    genreRows_.clear();
    seriesHome_ = {};
    movies_ = {};
    series_ = {};
    openGenre_.reset();
    someMovies_ = {};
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

auto TitlePages::homeReader(Part part, Home &home, int answers)
{
    home.load = {.loading = true, .unreachable = false, .error = {}};
    return [this, part, &home, missing = std::make_shared<int>(answers)](const auto &answer) {
        if (!answer) addFailure(home.load, answer.error());
        home.load.loading = --*missing > 0;
        // A row that comes later must not push away one that is there.
        if (!home.load.loading) arrange(part);
        changed(part);
    };
}

void TitlePages::loadWatched()
{
    loadMoviesHome();
    loadSeriesHome();
    if (!openMovie_.id.empty()) readMovie();
    if (!openSeries_.id.empty()) readSeries();
}

void TitlePages::loadMoviesHome()
{
    Scope &answers = waiting(Part::MoviesHome);
    answers.restart();
    if (!viewing_) {
        moviesHome_ = {};
        return changed(Part::MoviesHome);
    }
    const auto take = homeReader(Part::MoviesHome, moviesHome_, 2);
    viewing_->fetchContinueWatching("movie", answers.callback([this, take](const std::expected<std::vector<ViewingItem>, Failure> &answer) {
        if (answer) begunMovies_ = described(*answer, describeViewingItem);
        take(answer);
    }));
    viewing_->fetchDiscovery(answers.callback([this, take](const std::expected<MovieDiscovery, Failure> &answer) {
        if (answer) takeDiscovery(*answer);
        take(answer);
    }));
    changed(Part::MoviesHome);
}

void TitlePages::takeDiscovery(const MovieDiscovery &discovery)
{
    newMovies_ = described(discovery.recentlyAdded, describeMovie);
    genres_ = Json::array();
    for (const GenreOfMovies &genre : discovery.genres) {
        Json row = Json::object({{"slug", genre.genre.slug}, {"name", genre.genre.name}, {"count", genre.count}});
        describeMovieGroup(row);
        genres_.append(std::move(row));
    }

    std::vector<GenreOfMovies> largest = discovery.genres;
    std::ranges::stable_sort(largest, std::ranges::greater{}, &GenreOfMovies::count);
    if (largest.size() > 2) largest.resize(2);
    std::vector<GenreRow> before = std::exchange(genreRows_, {});
    for (const GenreOfMovies &genre : largest) {
        GenreRow row{.slug = genre.genre.slug, .name = genre.genre.name};
        const auto known = std::ranges::find(before, row.slug, &GenreRow::slug);
        if (known != before.end()) row.movies = std::move(known->movies);
        genreRows_.push_back(std::move(row));
        viewing_->fetchNewestOfGenre(genre.genre.slug, waiting(Part::MoviesHome).callback(
            [this, slug = genre.genre.slug](const std::expected<std::vector<Movie>, Failure> &answer) {
                if (answer) std::ranges::find(genreRows_, slug, &GenreRow::slug)->movies = described(*answer, describeMovie);
                else addFailure(moviesHome_.load, answer.error());
                if (!moviesHome_.load.loading) arrange(Part::MoviesHome);
                changed(Part::MoviesHome);
            }));
    }
}

void TitlePages::loadSeriesHome()
{
    Scope &answers = waiting(Part::SeriesHome);
    answers.restart();
    if (!viewing_) {
        seriesHome_ = {};
        return changed(Part::SeriesHome);
    }
    const auto take = homeReader(Part::SeriesHome, seriesHome_, 3);
    const auto takeEpisodes = [&answers, take](Json &rows) {
        return answers.callback([take, &rows](const std::expected<std::vector<ViewingItem>, Failure> &answer) {
            if (answer) rows = described(*answer, describeViewingItem);
            take(answer);
        });
    };
    viewing_->fetchContinueWatching("episode", takeEpisodes(begunEpisodes_));
    viewing_->fetchUpNext(takeEpisodes(upNext_));
    viewing_->fetchSomeSeries(answers.callback([this, take](const std::expected<std::vector<Series>, Failure> &answer) {
        if (answer) firstSeries_ = described(*answer, describeSeries);
        take(answer);
    }));
    changed(Part::SeriesHome);
}

void TitlePages::arrange(Part home)
{
    Json rows = Json::array();
    const auto add = [&rows](std::string id, std::string title, const char *kind, const Json &items) {
        if (items.empty()) return;
        rows.append(Json::object({{"id", std::move(id)}, {"title", std::move(title)}, {"kind", kind}, {"items", items}}));
    };
    if (home == Part::SeriesHome) {
        add("begun", "Continue watching", "begun", begunEpisodes_);
        add("next", "Up next", "begun", upNext_);
        add("series", "Shows", "series", firstSeries_);
        seriesHome_.rows = std::move(rows);
        if (openSeries_.series.isNull()) return;
        const Json before = openSeries_.series;
        describeOpenSeries();
        if (openSeries_.series != before) changed(Part::OpenSeries);
        return;
    }
    Json begun = begunMovies_;
    for (Json &item : begun.mutableItems()) {
        const Json &movie = movieOf(item["titleId"].string());
        item.set("backdropUrl", movie["backdropUrl"].string());
        item.set("progress", progressOf(item, movie));
    }
    add("begun", "Continue watching", "begun", begun);
    add("added", "Recently added", "movie", newMovies_);
    for (const GenreRow &genre : genreRows_) add("genre " + genre.slug, genre.name, "movie", genre.movies);
    moviesHome_.rows = std::move(rows);
}

const Json &TitlePages::movieOf(const std::string &movieId) const
{
    static const Json unknown;
    for (const Json *movies : {&movies_.items, &newMovies_}) {
        const auto movie = std::ranges::find_if(movies->items(), [&movieId](const Json &one) { return one["publicId"].string() == movieId; });
        if (movie != movies->items().end()) return *movie;
    }
    return unknown;
}

void TitlePages::loadMovies()
{
    loadGrid<Movie>(Part::Movies, movies_, [this](auto done) { viewing_->fetchMovies(std::move(done)); }, describeMovie);
}

void TitlePages::loadSeries()
{
    loadGrid<Series>(Part::Series, series_, [this](auto done) { viewing_->fetchSeries(std::move(done)); }, describeSeries);
}

void TitlePages::openGenre(std::string slug)
{
    openGenre_ = std::move(slug);
    someMovies_ = {};
    loadSomeMovies();
}

void TitlePages::openFavoriteMovies()
{
    openGenre_.reset();
    someMovies_ = {};
    loadSomeMovies();
}

void TitlePages::loadSomeMovies()
{
    const auto fetch = [this](auto done) {
        if (openGenre_) viewing_->fetchMoviesOfGenre(*openGenre_, std::move(done));
        else viewing_->fetchFavoriteMovies(std::move(done));
    };
    loadGrid<Movie>(Part::SomeMovies, someMovies_, fetch, describeMovie);
}

template<class Title>
void TitlePages::loadGrid(Part part, Rows &grid, auto fetch, void (*describe)(Json &))
{
    Scope &answers = waiting(part);
    answers.restart();
    if (!viewing_) {
        grid = {};
        return changed(part);
    }
    grid.load = {.loading = true, .unreachable = false, .error = {}};
    fetch(answers.callback([this, part, &grid, describe](const std::expected<std::vector<Title>, Failure> &answer) {
        if (answer) grid = {.items = described(*answer, describe), .load = {}};
        else grid.load = failed(answer.error());
        changed(part);
        if (part != Part::Movies || begunMovies_.empty() || moviesHome_.load.loading) return;
        // The begun movies have their backdrops from the grid.
        const Json before = std::exchange(moviesHome_.rows, Json::array());
        arrange(Part::MoviesHome);
        if (moviesHome_.rows != before) changed(Part::MoviesHome);
    }));
    changed(part);
}

void TitlePages::openMovie(std::string movieId)
{
    openMovie_ = {};
    openMovie_.id = std::move(movieId);
    readMovie();
}

void TitlePages::readMovie()
{
    Scope &answers = waiting(Part::OpenMovie);
    answers.restart();
    if (!viewing_) {
        openMovie_.load = {.loading = false, .unreachable = false, .error = kNoClient};
        return changed(Part::OpenMovie);
    }
    openMovie_.load = {.loading = true, .unreachable = false, .error = {}};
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
    openSeries_ = {};
    openSeries_.id = std::move(seriesId);
    readSeries();
}

void TitlePages::readSeries()
{
    Scope &answers = waiting(Part::OpenSeries);
    answers.restart();
    if (!viewing_) {
        openSeries_.load = {.loading = false, .unreachable = false, .error = kNoClient};
        return changed(Part::OpenSeries);
    }
    openSeries_.load = {.loading = true, .unreachable = false, .error = {}};
    viewing_->fetchSeriesDetail(openSeries_.id, std::nullopt, answers.callback([this](const std::expected<SeriesDetail, Failure> &answer) {
        if (answer) {
            openSeries_.episodes = described(answer->episodes, describeEpisode);
            openSeries_.series = described(answer->series, describeSeries);
            describeOpenSeries();
            openSeries_.credits = described(answer->credits, describeCredit);
            openSeries_.load = {};
        } else {
            openSeries_.load = failed(answer.error());
        }
        changed(Part::OpenSeries);
    }));
    changed(Part::OpenSeries);
}

void TitlePages::describeOpenSeries()
{
    Json goOn = begunEpisodes_;
    for (const Json &row : upNext_.items()) goOn.append(row);
    describeEpisodesOf(openSeries_.series, openSeries_.episodes.items(), goOn.items());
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
