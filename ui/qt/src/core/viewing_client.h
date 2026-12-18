#pragma once

#include "core/api_client.h"
#include "core/viewing_model.h"

#include <QObject>
#include <QString>

#include <functional>
#include <optional>

namespace baander::core {

/**
 * Reads a signed-in member's viewing rows and movie and series catalog through an authenticated
 * ApiClient. The client owning the token chain stays with the caller, so one repository can be
 * built per active member.
 */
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

    ApiClient *apiClient() const { return api_; }

    void fetchContinueWatching(const QString &kind, ViewingCallback callback);
    void fetchUpNext(ViewingCallback callback);

    void fetchMovies(MoviesCallback callback);
    void fetchMovie(const QString &publicId,
                    std::function<void(bool ok, const Movie &movie, const QString &error)> callback);
    void fetchMovieCredits(const QString &publicId,
                           std::function<void(bool ok, const QList<Credit> &credits, const QString &error)> callback);
    void fetchMovieDetail(const QString &publicId, MovieDetailCallback callback);

    void fetchSeries(SeriesCallback callback);
    void fetchSeriesDetailById(const QString &publicId,
                               std::function<void(bool ok, const Series &series, const QString &error)> callback);
    void fetchSeriesEpisodes(const QString &publicId, const QString &seasonPublicId, bool unseasoned,
                             std::function<void(bool ok, const QList<Episode> &episodes, const QString &error)> callback);
    void fetchSeriesCredits(const QString &publicId,
                            std::function<void(bool ok, const QList<Credit> &credits, const QString &error)> callback);
    void fetchSeriesDetail(const QString &publicId, const std::optional<ViewingItem> &nextEpisode,
                           SeriesDetailCallback callback);

private:
    ApiClient *api_ = nullptr;
};

} // namespace baander::core
