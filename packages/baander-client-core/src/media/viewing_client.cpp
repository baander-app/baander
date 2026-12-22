#include "baander/client/media/viewing_client.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/url.h"

#include <memory>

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

template<class Read>
auto itemReader(Read read)
{
    return [read](const Json &answer) { return read(answer["data"]); };
}

/** Collects the parts of a detail from several requests. The first one that fails ends it. */
template<class Detail>
class Parts
{
public:
    Parts(int count, ViewingClient::Done<Detail> done) : state_(std::make_shared<State>(count, std::move(done))) {}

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
    fetch(loop_, api_, getRequest("/api/movies/?limit=100&sort=title_asc"), listReader(readMovie), std::move(done));
}

void ViewingClient::fetchMovieDetail(std::string_view publicId, Done<MovieDetail> done)
{
    const std::string path = "/api/movies/" + percentEncoded(publicId);
    const Parts<MovieDetail> parts(2, std::move(done));
    fetch(loop_, api_, getRequest(path), itemReader(readMovie), parts.into(&MovieDetail::movie));
    fetch(loop_, api_, getRequest(path + "/credits?limit=100"), listReader(readCredit), parts.into(&MovieDetail::credits));
}

void ViewingClient::fetchSeries(Done<std::vector<Series>> done)
{
    fetch(loop_, api_, getRequest("/api/tv/series?limit=100"), listReader(readSeries), std::move(done));
}

void ViewingClient::fetchSeriesDetail(std::string_view publicId, std::optional<ViewingItem> nextEpisode, Done<SeriesDetail> done)
{
    const std::string path = "/api/tv/series/" + percentEncoded(publicId);
    const Parts<SeriesDetail> parts(3, [next = std::move(nextEpisode), done = std::move(done)](std::expected<SeriesDetail, Failure> detail) {
        if (detail) detail->openingSeason = openingSeason(detail->series, next);
        done(std::move(detail));
    });
    fetch(loop_, api_, getRequest(path), itemReader(readSeries), parts.into(&SeriesDetail::series));
    fetch(loop_, api_, getRequest(path + "/episodes?limit=100"), listReader(readEpisode), parts.into(&SeriesDetail::episodes));
    fetch(loop_, api_, getRequest(path + "/credits?limit=100"), listReader(readCredit), parts.into(&SeriesDetail::credits));
}

} // namespace baander::client
