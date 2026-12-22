#pragma once

#include "core/api_client.h"
#include "core/viewing_model.h"

#include <QObject>
#include <QString>

#include <functional>
#include <optional>

namespace baander::core {

/** The client core's ViewingClient for one member's client, which stays with the caller. */
class ViewingClient : public QObject
{
    Q_OBJECT

public:
    using ViewingCallback = std::function<void(bool ok, const QList<ViewingItem> &items, const QString &error)>;
    using MoviesCallback = std::function<void(bool ok, const QList<Movie> &movies, const QString &error)>;
    using SeriesCallback = std::function<void(bool ok, const QList<Series> &series, const QString &error)>;
    using MovieDetailCallback = std::function<void(bool ok, const MovieDetail &detail, const QString &error)>;
    using SeriesDetailCallback = std::function<void(bool ok, const SeriesDetail &detail, const QString &error)>;

    explicit ViewingClient(ApiClient *api, QObject *parent = nullptr);

    void fetchContinueWatching(const QString &kind, ViewingCallback callback);
    void fetchUpNext(ViewingCallback callback);
    void fetchMovies(MoviesCallback callback);
    void fetchMovieDetail(const QString &publicId, MovieDetailCallback callback);
    void fetchSeries(SeriesCallback callback);
    void fetchSeriesDetail(const QString &publicId, const std::optional<ViewingItem> &nextEpisode,
                           SeriesDetailCallback callback);

private:
    client::ViewingClient viewing_;
};

} // namespace baander::core
