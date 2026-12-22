#include "core/viewing_client.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

#include <utility>

namespace baander::core {

namespace {

/** Hands an answer of the client core to a callback of the application. */
template<class Value, class Callback, class Convert>
auto converted(Callback callback, Convert convert)
{
    return [callback = std::move(callback), convert](const std::expected<Value, client::Failure> &answer) {
        if (answer) callback(true, convert(*answer), QString());
        else callback(false, {}, toQt(answer.error().message));
    };
}

} // namespace

ViewingClient::ViewingClient(ApiClient *api, QObject *parent)
    : QObject(parent)
    , viewing_(appLoop(), api->coreClient())
{
}

void ViewingClient::fetchContinueWatching(const QString &kind, ViewingCallback callback)
{
    using Items = std::vector<client::ViewingItem>;
    viewing_.fetchContinueWatching(toCore(kind), converted<Items>(std::move(callback), [](const Items &items) { return listToQt(items, itemToQt); }));
}

void ViewingClient::fetchUpNext(ViewingCallback callback)
{
    using Items = std::vector<client::ViewingItem>;
    viewing_.fetchUpNext(converted<Items>(std::move(callback), [](const Items &items) { return listToQt(items, itemToQt); }));
}

void ViewingClient::fetchMovies(MoviesCallback callback)
{
    using Movies = std::vector<client::Movie>;
    viewing_.fetchMovies(converted<Movies>(std::move(callback), [](const Movies &movies) { return listToQt(movies, movieToQt); }));
}

void ViewingClient::fetchMovieDetail(const QString &publicId, MovieDetailCallback callback)
{
    using Detail = client::MovieDetail;
    viewing_.fetchMovieDetail(toCore(publicId), converted<Detail>(std::move(callback), [](const Detail &detail) { return detailToQt(detail); }));
}

void ViewingClient::fetchSeries(SeriesCallback callback)
{
    using List = std::vector<client::Series>;
    viewing_.fetchSeries(converted<List>(std::move(callback), [](const List &series) { return listToQt(series, seriesToQt); }));
}

void ViewingClient::fetchSeriesDetail(const QString &publicId, const std::optional<ViewingItem> &nextEpisode,
                                      SeriesDetailCallback callback)
{
    using Detail = client::SeriesDetail;
    viewing_.fetchSeriesDetail(toCore(publicId), nextEpisode.transform(itemToCore),
                               converted<Detail>(std::move(callback), [](const Detail &detail) { return detailToQt(detail); }));
}

} // namespace baander::core
