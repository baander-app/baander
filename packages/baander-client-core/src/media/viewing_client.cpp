#include "baander/client/media/viewing_client.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/url.h"
#include "baander/client/library/series.h"

#include <algorithm>
#include <iterator>
#include <memory>
#include <utility>

namespace baander::client {

namespace {

/** Reads a list that an answer has in its `data`, or in a member of it. */
template<class Read>
auto listReader(Read read, const char *member = nullptr)
{
    return [read, member](const Json &answer) {
        const Json &list = member == nullptr ? answer["data"] : answer["data"][member];
        return list.isArray() ? std::optional(readItems(list, read)) : std::nullopt;
    };
}

std::optional<GenreOfMovies> readGenreOfMovies(const Json &json)
{
    GenreOfMovies genre{.genre = {.slug = json["slug"].string(), .name = json["name"].string()}, .count = static_cast<int>(json["count"].integer())};
    return genre.genre.slug.empty() ? std::nullopt : std::optional(std::move(genre));
}

/** Reads a list of the server part by part, and calls `done` once with all of it or with the first failure. */
template<class Read, class Value>
void fetchAll(Loop &loop, ApiClient &api, std::string path, Query query, Read read, ViewingClient::Done<std::vector<Value>> done,
              std::vector<Value> before = {}, std::int64_t page = 1)
{
    struct Part
    {
        std::vector<Value> items;
        bool isLast = true;
    };
    const auto readPart = [read, page](const Json &answer) -> std::optional<Part> {
        auto items = listReader(read)(answer);
        if (!items) return std::nullopt;
        const bool isLast = items->empty() || page >= answer["meta"]["last_page"].integer();
        return Part{.items = *std::move(items), .isLast = isLast};
    };
    Query numbered = query;
    if (page > 1) numbered.add("page", std::to_string(page));
    fetch(loop, api, getRequest(numbered.appendedTo(path)), readPart,
          [&loop, &api, path, query, read, page, done = std::move(done), all = std::move(before)](std::expected<Part, Failure> part) mutable {
              if (!part) return done(std::unexpected(std::move(part.error())));
              std::ranges::move(part->items, std::back_inserter(all));
              if (part->isLast) return done(std::move(all));
              fetchAll<Read, Value>(loop, api, std::move(path), std::move(query), read, std::move(done), std::move(all), page + 1);
          });
}

template<class Read>
auto itemReader(Read read)
{
    return [read](const Json &answer) { return read(answer["data"]); };
}

/** Collects the parts of a detail from several requests. The first one that fails ends it. */
template<class Detail>
class DetailParts
{
public:
    DetailParts(int count, ViewingClient::Done<Detail> done) : state_(std::make_shared<State>(count, std::move(done))) {}

    template<class Part>
    auto into(Part Detail::*part) const
    {
        return [state = state_, part](std::expected<Part, Failure> result) {
            if (state->missing == 0) return;
            if (!result) {
                state->missing = 0;
                return state->done(std::unexpected(std::move(result.error())));
            }
            state->detail.*part = *std::move(result);
            if (--state->missing == 0) state->done(std::move(state->detail));
        };
    }

private:
    struct State
    {
        State(int count, ViewingClient::Done<Detail> callback) : missing(count), done(std::move(callback)) {}

        int missing;
        ViewingClient::Done<Detail> done;
        Detail detail;
    };

    std::shared_ptr<State> state_;
};

} // namespace

void ViewingClient::fetchContinueWatching(std::string_view titleKind, Done<std::vector<ViewingItem>> done)
{
    const Query query = Query{{"limit", "20"}}.addPresent("kind", titleKind);
    fetch(loop_, api_, getRequest(query.appendedTo("/api/user/continue-watching")), listReader(readViewingItem, "items"), std::move(done));
}

void ViewingClient::fetchUpNext(Done<std::vector<ViewingItem>> done)
{
    fetch(loop_, api_, getRequest("/api/user/up-next?limit=20"), listReader(readViewingItem, "items"), std::move(done));
}

void ViewingClient::fetchMovies(Done<std::vector<Movie>> done)
{
    fetchAll(loop_, api_, "/api/movies/", {{"limit", "100"}, {"sort", "title_asc"}}, readMovie, std::move(done));
}

void ViewingClient::fetchDiscovery(Done<MovieDiscovery> done)
{
    const auto read = [](const Json &answer) {
        const Json &discovery = answer["data"];
        return discovery.isObject() ? std::optional(MovieDiscovery{.recentlyAdded = readItems(discovery["recentlyAdded"], readMovie),
                                                                   .genres = readItems(discovery["genres"], readGenreOfMovies)})
                                    : std::nullopt;
    };
    fetch(loop_, api_, getRequest("/api/movies/discovery"), read, std::move(done));
}

void ViewingClient::fetchNewestOfGenre(std::string_view slug, Done<std::vector<Movie>> done)
{
    const Query query = Query{{"limit", "20"}, {"sort", "added_desc"}}.addPresent("genre", slug);
    fetch(loop_, api_, getRequest(query.appendedTo("/api/movies/")), listReader(readMovie), std::move(done));
}

void ViewingClient::fetchMoviesOfGenre(std::string_view slug, Done<std::vector<Movie>> done)
{
    fetchAll(loop_, api_, "/api/movies/", Query{{"limit", "100"}, {"sort", "title_asc"}}.addPresent("genre", slug), readMovie, std::move(done));
}

void ViewingClient::fetchFavoriteMovies(Done<std::vector<Movie>> done)
{
    fetchAll(loop_, api_, "/api/user/movies/loved", {{"limit", "100"}}, readMovie, std::move(done));
}

void ViewingClient::fetchMovieDetail(std::string_view publicId, Done<MovieDetail> done)
{
    const std::string path = "/api/movies/" + percentEncoded(publicId);
    const DetailParts<MovieDetail> parts(2, std::move(done));
    fetch(loop_, api_, getRequest(path), itemReader(readMovie), parts.into(&MovieDetail::movie));
    fetch(loop_, api_, getRequest(path + "/credits?limit=100"), listReader(readCredit), parts.into(&MovieDetail::credits));
}

void ViewingClient::fetchSeries(Done<std::vector<Series>> done)
{
    fetchAll(loop_, api_, "/api/tv/series", {{"limit", "100"}}, readSeries, std::move(done));
}

void ViewingClient::fetchSomeSeries(Done<std::vector<Series>> done)
{
    fetch(loop_, api_, getRequest("/api/tv/series?limit=20"), listReader(readSeries), std::move(done));
}

void ViewingClient::fetchSeriesDetail(std::string_view publicId, std::optional<ViewingItem> nextEpisode, Done<SeriesDetail> done)
{
    const std::string path = "/api/tv/series/" + percentEncoded(publicId);
    const DetailParts<SeriesDetail> parts(3, [next = std::move(nextEpisode), done = std::move(done)](std::expected<SeriesDetail, Failure> detail) {
        if (detail) detail->openingSeason = openingSeason(detail->series, next);
        done(std::move(detail));
    });
    fetch(loop_, api_, getRequest(path), itemReader(readSeries), parts.into(&SeriesDetail::series));
    fetchAll<decltype(&readEpisode), Episode>(loop_, api_, path + "/episodes", {{"limit", "100"}}, &readEpisode, parts.into(&SeriesDetail::episodes));
    fetch(loop_, api_, getRequest(path + "/credits?limit=100"), listReader(readCredit), parts.into(&SeriesDetail::credits));
}

} // namespace baander::client
