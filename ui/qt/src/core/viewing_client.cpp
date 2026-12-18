#include "core/viewing_client.h"

#include <QJsonDocument>
#include <QJsonObject>
#include <QPointer>
#include <QUrl>

#include <memory>

namespace baander::core {

namespace {

QString responseError(const ApiResponse &response)
{
    QString message = response.error;
    if (message.isEmpty()) message = response.oauthErrorDescription();
    if (message.isEmpty()) message = response.oauthError();
    if (message.isEmpty() && response.status > 0) {
        message = QStringLiteral("The server answered %1.").arg(response.status);
    }
    if (message.isEmpty()) message = QStringLiteral("The request failed.");
    return message;
}

QString encodedId(const QString &publicId)
{
    return QString::fromLatin1(QUrl::toPercentEncoding(publicId));
}

template <typename T, typename Parse>
void getParsed(ApiClient *api, const QString &path, Parse parse,
               std::function<void(bool ok, const T &value, const QString &error)> callback)
{
    if (api == nullptr) {
        callback(false, T{}, QStringLiteral("No API client is attached."));
        return;
    }
    api->get(path, [parse, callback](const ApiResponse &response) {
        if (!response.ok) {
            callback(false, T{}, responseError(response));
            return;
        }
        if (!response.json.isObject()) {
            callback(false, T{}, QStringLiteral("The server's response was not understood."));
            return;
        }
        callback(true, parse(response.json.object()), QString());
    });
}

} // namespace

ViewingClient::ViewingClient(ApiClient *api, QObject *parent)
    : QObject(parent)
    , api_(api)
{
}

void ViewingClient::fetchContinueWatching(const QString &kind, ViewingCallback callback)
{
    QString path = QStringLiteral("/api/user/continue-watching?limit=20");
    if (kind == QStringLiteral("movie") || kind == QStringLiteral("episode")) {
        path += QStringLiteral("&kind=") + kind;
    }
    getParsed<QList<ViewingItem>>(
        api_, path, [](const QJsonObject &root) { return parseViewingPage(root).items; }, std::move(callback));
}

void ViewingClient::fetchUpNext(ViewingCallback callback)
{
    getParsed<QList<ViewingItem>>(
        api_, QStringLiteral("/api/user/up-next?limit=20"),
        [](const QJsonObject &root) { return parseViewingPage(root).items; }, std::move(callback));
}

void ViewingClient::fetchMovies(MoviesCallback callback)
{
    getParsed<QList<Movie>>(
        api_, QStringLiteral("/api/movies/?limit=100&sort=title_asc"),
        [](const QJsonObject &root) { return parseMoviesPage(root); }, std::move(callback));
}

void ViewingClient::fetchMovie(const QString &publicId,
                               std::function<void(bool ok, const Movie &movie, const QString &error)> callback)
{
    getParsed<Movie>(
        api_, QStringLiteral("/api/movies/") + encodedId(publicId),
        [](const QJsonObject &root) { return parseMovieDetail(root).value_or(Movie{}); }, std::move(callback));
}

void ViewingClient::fetchMovieCredits(const QString &publicId,
                                      std::function<void(bool ok, const QList<Credit> &credits, const QString &error)> callback)
{
    getParsed<QList<Credit>>(
        api_, QStringLiteral("/api/movies/") + encodedId(publicId) + QStringLiteral("/credits?limit=100"),
        [](const QJsonObject &root) { return parseCreditsPage(root); }, std::move(callback));
}

void ViewingClient::fetchMovieDetail(const QString &publicId, MovieDetailCallback callback)
{
    struct State {
        int pending = 2;
        bool done = false;
        Movie movie;
        QList<Credit> credits;
    };
    auto state = std::make_shared<State>();
    auto finish = [state, callback]() {
        if (state->done) return;
        state->done = true;
        MovieDetail detail;
        detail.movie = state->movie;
        detail.credits = state->credits;
        callback(true, detail, QString());
    };
    auto fail = [state, callback](const QString &error) {
        if (state->done) return;
        state->done = true;
        callback(false, MovieDetail{}, error);
    };

    fetchMovie(publicId, [state, finish, fail](bool ok, const Movie &movie, const QString &error) {
        if (state->done) return;
        if (!ok) {
            fail(error);
            return;
        }
        state->movie = movie;
        if (--state->pending == 0) finish();
    });
    fetchMovieCredits(publicId, [state, finish, fail](bool ok, const QList<Credit> &credits, const QString &error) {
        if (state->done) return;
        if (!ok) {
            fail(error);
            return;
        }
        state->credits = credits;
        if (--state->pending == 0) finish();
    });
}

void ViewingClient::fetchSeries(SeriesCallback callback)
{
    getParsed<QList<Series>>(
        api_, QStringLiteral("/api/tv/series?limit=100"),
        [](const QJsonObject &root) { return parseSeriesPage(root); }, std::move(callback));
}

void ViewingClient::fetchSeriesDetailById(
    const QString &publicId,
    std::function<void(bool ok, const Series &series, const QString &error)> callback)
{
    getParsed<Series>(
        api_, QStringLiteral("/api/tv/series/") + encodedId(publicId),
        [](const QJsonObject &root) { return parseSeriesDetail(root).value_or(Series{}); }, std::move(callback));
}

void ViewingClient::fetchSeriesEpisodes(
    const QString &publicId, const QString &seasonPublicId, bool unseasoned,
    std::function<void(bool ok, const QList<Episode> &episodes, const QString &error)> callback)
{
    QString path = QStringLiteral("/api/tv/series/") + encodedId(publicId) + QStringLiteral("/episodes?limit=100");
    if (unseasoned) path += QStringLiteral("&unseasoned=true");
    else if (!seasonPublicId.isEmpty()) path += QStringLiteral("&season=") + encodedId(seasonPublicId);
    getParsed<QList<Episode>>(
        api_, path, [](const QJsonObject &root) { return parseEpisodesPage(root); }, std::move(callback));
}

void ViewingClient::fetchSeriesCredits(
    const QString &publicId,
    std::function<void(bool ok, const QList<Credit> &credits, const QString &error)> callback)
{
    getParsed<QList<Credit>>(
        api_, QStringLiteral("/api/tv/series/") + encodedId(publicId) + QStringLiteral("/credits?limit=100"),
        [](const QJsonObject &root) { return parseCreditsPage(root); }, std::move(callback));
}

void ViewingClient::fetchSeriesDetail(const QString &publicId, const std::optional<ViewingItem> &nextEpisode,
                                      SeriesDetailCallback callback)
{
    struct State {
        int pending = 3;
        bool done = false;
        Series series;
        QList<Episode> episodes;
        QList<Credit> credits;
    };
    auto state = std::make_shared<State>();
    auto finish = [state, nextEpisode, callback]() {
        if (state->done) return;
        state->done = true;
        SeriesDetail detail;
        detail.series = state->series;
        detail.episodes = state->episodes;
        detail.credits = state->credits;
        detail.initialSeasonPublicId = initialSeriesSeasonPublicId(state->series, nextEpisode);
        callback(true, detail, QString());
    };
    auto fail = [state, callback](const QString &error) {
        if (state->done) return;
        state->done = true;
        callback(false, SeriesDetail{}, error);
    };

    fetchSeriesDetailById(publicId, [state, finish, fail](bool ok, const Series &series, const QString &error) {
        if (state->done) return;
        if (!ok) {
            fail(error);
            return;
        }
        state->series = series;
        if (--state->pending == 0) finish();
    });
    fetchSeriesEpisodes(publicId, QString(), false,
                        [state, finish, fail](bool ok, const QList<Episode> &episodes, const QString &error) {
                            if (state->done) return;
                            if (!ok) {
                                fail(error);
                                return;
                            }
                            state->episodes = episodes;
                            if (--state->pending == 0) finish();
                        });
    fetchSeriesCredits(publicId, [state, finish, fail](bool ok, const QList<Credit> &credits, const QString &error) {
        if (state->done) return;
        if (!ok) {
            fail(error);
            return;
        }
        state->credits = credits;
        if (--state->pending == 0) finish();
    });
}

} // namespace baander::core
