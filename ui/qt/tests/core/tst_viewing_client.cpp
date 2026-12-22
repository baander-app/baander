#include "core/api_client.h"
#include "core/file_key_store.h"
#include "core/key_storage.h"
#include "core/member_manager.h"
#include "core/member_store.h"
#include "core/tpm_key_store.h"
#include "core/viewing_client.h"

#include "local_http_server.h"

#include <QDateTime>
#include <QDir>
#include <QJsonDocument>
#include <QJsonObject>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::core;

namespace {

LocalHttpServer::Response jsonResponse(int status, const QByteArray &body)
{
    return LocalHttpServer::Response{
        status,
        {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("application/json")}},
        body,
    };
}

const QByteArray continueWatchingBody = R"({
    "data": {
        "items": [
            {
                "titleKind": "movie",
                "titleId": "movie-arrival",
                "videoId": "video-arrival",
                "title": "Arrival",
                "posterUrl": "/api/movies/arrival/poster",
                "seriesTitle": null,
                "seasonNumber": null,
                "episodeNumber": null,
                "positionSeconds": 2525,
                "lastPlayedAt": "2026-12-17T20:00:00Z",
                "expiresAt": null
            }
        ],
        "nextOffset": null,
        "expiresAt": "2026-12-18T20:00:00Z"
    }
})";

const QByteArray upNextBody = R"({
    "data": {
        "items": [
            {
                "titleKind": "episode",
                "titleId": "episode-s2e5",
                "videoId": "video-s2e5",
                "title": "Troy",
                "posterUrl": null,
                "seriesTitle": "Severance",
                "seasonNumber": 2,
                "episodeNumber": 5,
                "positionSeconds": 0,
                "lastPlayedAt": null,
                "expiresAt": null
            }
        ],
        "nextOffset": null,
        "expiresAt": null
    }
})";

const QByteArray moviesBody = R"({
    "data": [
        {
            "publicId": "movie-arrival",
            "title": "Arrival",
            "year": 2016,
            "overview": "A linguist meets visitors.",
            "posterUrl": "/api/movies/arrival/poster",
            "backdropUrl": "/api/movies/arrival/backdrop",
            "runtime": 116,
            "rating": 7.6,
            "genres": [{"slug": "sci-fi", "name": "Science Fiction"}],
            "videos": [
                {
                    "publicId": "video-arrival",
                    "duration": 6960,
                    "positionSeconds": 2525,
                    "source": {"kind": "file", "format": null, "menu": false, "playable": true, "unavailableReason": null}
                }
            ],
            "defaultVideoPublicId": "video-arrival",
            "watched": false,
            "progress": 0.36,
            "libraryPublicId": "library-movies",
            "metadataSource": "tmdb"
        }
    ]
})";

const QByteArray movieDetailBody = R"({
    "data": {
        "publicId": "movie-arrival",
        "title": "Arrival",
        "year": 2016,
        "overview": "A linguist meets visitors.",
        "posterUrl": "/api/movies/arrival/poster",
        "backdropUrl": "/api/movies/arrival/backdrop",
        "runtime": 116,
        "rating": 7.6,
        "genres": [{"slug": "sci-fi", "name": "Science Fiction"}],
        "videos": [
            {
                "publicId": "video-arrival",
                "duration": 6960,
                "positionSeconds": 2525,
                "source": {"kind": "file", "format": null, "menu": false, "playable": true, "unavailableReason": null}
            }
        ],
        "defaultVideoPublicId": "video-arrival",
        "watched": false,
        "progress": 0.36,
        "libraryPublicId": "library-movies",
        "metadataSource": "tmdb"
    }
})";

const QByteArray creditsBody = R"({
    "data": [
        {
            "publicId": "credit-1",
            "personPublicId": "person-1",
            "name": "Amy Adams",
            "profileUrl": "/api/people/person-1/profile",
            "role": {
                "role": "cast",
                "job": "Actor",
                "characterName": "Louise Banks",
                "department": "Acting",
                "creditedName": "Amy Adams",
                "billingOrder": 1
            }
        }
    ]
})";

const QByteArray seriesBody = R"({
    "data": [
        {
            "publicId": "series-severance",
            "name": "Severance",
            "overview": "Work-life balance, severed.",
            "posterUrl": "/api/tv/series/severance/poster",
            "backdropUrl": "/api/tv/series/severance/backdrop",
            "libraryPublicId": "library-tv",
            "metadataSource": "tvdb",
            "unseasonedCount": 0,
            "seasons": [
                {"publicId": "season-1", "number": 1, "name": "Season 1", "ownedCount": 9, "totalCount": 9, "watchedCount": 9},
                {"publicId": "season-2", "number": 2, "name": "Season 2", "ownedCount": 10, "totalCount": 10, "watchedCount": 4}
            ]
        }
    ]
})";

const QByteArray seriesDetailBody = R"({
    "data": {
        "publicId": "series-severance",
        "name": "Severance",
        "overview": "Work-life balance, severed.",
        "posterUrl": "/api/tv/series/severance/poster",
        "backdropUrl": "/api/tv/series/severance/backdrop",
        "libraryPublicId": "library-tv",
        "metadataSource": "tvdb",
        "unseasonedCount": 0,
        "seasons": [
            {"publicId": "season-1", "number": 1, "name": "Season 1", "ownedCount": 9, "totalCount": 9, "watchedCount": 9},
            {"publicId": "season-2", "number": 2, "name": "Season 2", "ownedCount": 10, "totalCount": 10, "watchedCount": 4}
        ]
    }
})";

const QByteArray episodesBody = R"({
    "data": [
        {
            "publicId": "episode-s1e1",
            "name": "Good News",
            "overview": null,
            "stillUrl": "/api/tv/episodes/s1e1/still",
            "airDate": "2022-02-18",
            "seasonNumber": 1,
            "episodeNumber": 1,
            "absoluteNumber": 1,
            "seriesPublicId": "series-severance",
            "seriesName": "Severance",
            "seasonPublicId": "season-1",
            "defaultVideoPublicId": "video-s1e1",
            "watched": true,
            "progress": 1,
            "videos": [
                {"publicId": "video-s1e1", "duration": 3000, "positionSeconds": 0}
            ]
        },
        {
            "publicId": "episode-s2e5",
            "name": "Troy",
            "overview": null,
            "stillUrl": "/api/tv/episodes/s2e5/still",
            "airDate": "2025-03-07",
            "seasonNumber": 2,
            "episodeNumber": 5,
            "absoluteNumber": 14,
            "seriesPublicId": "series-severance",
            "seriesName": "Severance",
            "seasonPublicId": "season-2",
            "defaultVideoPublicId": "video-s2e5",
            "watched": false,
            "progress": 0.4,
            "videos": [
                {"publicId": "video-s2e5", "duration": 2800, "positionSeconds": 1200}
            ]
        }
    ]
})";

struct ClientFixture {
    QTemporaryDir directory;
    FileKeyStore fileStore;
    TpmKeyStore tpmStore;
    KeyStorage keyStorage;
    MemberStore memberStore;
    Member member;

    explicit ClientFixture()
        : fileStore(QDir(directory.path()).filePath(u"keys"_s))
        , tpmStore(QDir(directory.path()).filePath(u"tpm"_s))
        , keyStorage(fileStore, tpmStore, [] { return TpmProbeResult::missing(); })
        , memberStore(QDir(directory.path()).filePath(u"members"_s))
    {
        const auto key = fileStore.create(u"key-member-a"_s);
        Q_ASSERT(key != nullptr);
        member.id = u"member-a"_s;
        member.subject = u"subject-a"_s;
        member.displayName = u"Alex"_s;
        member.keyId = u"key-member-a"_s;
        member.keyBackend = KeyBackend::File;
        const bool added = memberStore.add(member);
        Q_ASSERT(added);
        TokenPair tokens;
        tokens.accessToken = u"access-member-a"_s;
        tokens.refreshToken = u"refresh-member-a"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        tokens.scope = u"profile library playlist preferences live"_s;
        const bool saved = memberStore.saveTokens(member.id, tokens);
        Q_ASSERT(saved);
    }

    bool configure(ApiClient &api, const QUrl &baseUrl, MemberManager &manager)
    {
        QString error;
        const auto tokens = memberStore.loadTokens(member.id, &error);
        if (!tokens) return false;
        const auto key = keyStorage.loadKey(member.keyId, member.keyBackend, &error);
        if (!key) return false;
        api.setBaseUrl(baseUrl);
        api.setClientId(u"baander_tv_device_001"_s);
        api.setDpopKey(key);
        api.setTokens(*tokens);
        manager.trackClient(member.id, &api);
        return true;
    }
};

} // namespace

class ViewingClientTest : public QObject
{
    Q_OBJECT

private slots:
    void fetchesViewingHomesAuthenticatedAsMember()
    {
        ClientFixture fixture;
        QVERIFY(fixture.directory.isValid());
        LocalHttpServer server;
        server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == "/api/user/continue-watching") return jsonResponse(200, continueWatchingBody);
            if (request.path == "/api/user/up-next") return jsonResponse(200, upNextBody);
            return jsonResponse(404, R"({"error":"not_found"})");
        });

        ApiClient api;
        MemberManager manager(fixture.memberStore, fixture.keyStorage, server.baseUrl());
        QVERIFY(fixture.configure(api, server.baseUrl(), manager));
        ViewingClient viewing(&api);

        bool continueDone = false;
        bool continueOk = false;
        QList<ViewingItem> continueItems;
        QString continueError;
        viewing.fetchContinueWatching(u"movie"_s, [&](bool ok, const QList<ViewingItem> &items, const QString &error) {
            continueDone = true;
            continueOk = ok;
            continueItems = items;
            continueError = error;
        });
        QTRY_VERIFY_WITH_TIMEOUT(continueDone, 5000);
        QVERIFY2(continueOk, qPrintable(continueError));
        QCOMPARE(continueItems.size(), 1);
        QCOMPARE(continueItems.at(0).titleKind, u"movie"_s);
        QCOMPARE(continueItems.at(0).titleId, u"movie-arrival"_s);
        QCOMPARE(continueItems.at(0).positionSeconds, 2525.0);

        bool upNextDone = false;
        bool upNextOk = false;
        QList<ViewingItem> upNextItems;
        QString upNextError;
        viewing.fetchUpNext([&](bool ok, const QList<ViewingItem> &items, const QString &error) {
            upNextDone = true;
            upNextOk = ok;
            upNextItems = items;
            upNextError = error;
        });
        QTRY_VERIFY_WITH_TIMEOUT(upNextDone, 5000);
        QVERIFY2(upNextOk, qPrintable(upNextError));
        QCOMPARE(upNextItems.size(), 1);
        QCOMPARE(upNextItems.at(0).titleKind, u"episode"_s);
        QCOMPARE(upNextItems.at(0).seasonNumber.value_or(0), 2);
        QCOMPARE(upNextItems.at(0).episodeNumber.value_or(0), 5);
        QCOMPARE(upNextItems.at(0).seriesTitle, u"Severance"_s);

        QCOMPARE(server.requests().size(), 2);
        const QByteArray continueTarget = server.requests().at(0).target;
        QVERIFY(continueTarget.startsWith("/api/user/continue-watching?"));
        QVERIFY(continueTarget.contains("kind=movie"));
        QCOMPARE(server.requests().at(1).path, QByteArrayLiteral("/api/user/up-next"));
        for (const auto &request : server.requests()) {
            QCOMPARE(request.method, QByteArrayLiteral("GET"));
            QCOMPARE(request.headers.value("authorization"), QByteArrayLiteral("DPoP access-member-a"));
            QVERIFY(!request.headers.value("dpop").isEmpty());
        }
    }

    void fetchesMovieGridAndResumableDetailWithCast()
    {
        ClientFixture fixture;
        QVERIFY(fixture.directory.isValid());
        LocalHttpServer server;
        server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == "/api/movies/") return jsonResponse(200, moviesBody);
            if (request.path == "/api/movies/movie-arrival") return jsonResponse(200, movieDetailBody);
            if (request.path == "/api/movies/movie-arrival/credits") return jsonResponse(200, creditsBody);
            return jsonResponse(404, R"({"error":"not_found"})");
        });

        ApiClient api;
        MemberManager manager(fixture.memberStore, fixture.keyStorage, server.baseUrl());
        QVERIFY(fixture.configure(api, server.baseUrl(), manager));
        ViewingClient viewing(&api);

        bool gridDone = false;
        bool gridOk = false;
        QList<Movie> movies;
        QString gridError;
        viewing.fetchMovies([&](bool ok, const QList<Movie> &result, const QString &error) {
            gridDone = true;
            gridOk = ok;
            movies = result;
            gridError = error;
        });
        QTRY_VERIFY_WITH_TIMEOUT(gridDone, 5000);
        QVERIFY2(gridOk, qPrintable(gridError));
        QCOMPARE(movies.size(), 1);
        QCOMPARE(movies.at(0).title, u"Arrival"_s);
        QCOMPARE(movies.at(0).year.value_or(0), 2016);

        bool detailDone = false;
        bool detailOk = false;
        MovieDetail detail;
        QString detailError;
        viewing.fetchMovieDetail(u"movie-arrival"_s, [&](bool ok, const MovieDetail &result, const QString &error) {
            detailDone = true;
            detailOk = ok;
            detail = result;
            detailError = error;
        });
        QTRY_VERIFY_WITH_TIMEOUT(detailDone, 5000);
        QVERIFY2(detailOk, qPrintable(detailError));
        QCOMPARE(detail.movie.publicId, u"movie-arrival"_s);
        QCOMPARE(detail.movie.videos.at(0).positionSeconds.value_or(0), 2525.0);
        QCOMPARE(detail.credits.size(), 1);
        QCOMPARE(detail.credits.at(0).name, u"Amy Adams"_s);
        QCOMPARE(detail.credits.at(0).characterName, u"Louise Banks"_s);

        QCOMPARE(server.requests().size(), 3);
        bool sawGrid = false;
        bool sawMovie = false;
        bool sawCredits = false;
        for (const auto &request : server.requests()) {
            QCOMPARE(request.headers.value("authorization"), QByteArrayLiteral("DPoP access-member-a"));
            QVERIFY(!request.headers.value("dpop").isEmpty());
            if (request.path == "/api/movies/") sawGrid = true;
            if (request.path == "/api/movies/movie-arrival") sawMovie = true;
            if (request.path == "/api/movies/movie-arrival/credits") sawCredits = true;
        }
        QVERIFY(sawGrid);
        QVERIFY(sawMovie);
        QVERIFY(sawCredits);
    }

    void fetchesSeriesGridAndDetailOnNextEpisodeSeason()
    {
        ClientFixture fixture;
        QVERIFY(fixture.directory.isValid());
        LocalHttpServer server;
        server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == "/api/tv/series") return jsonResponse(200, seriesBody);
            if (request.path == "/api/tv/series/series-severance") return jsonResponse(200, seriesDetailBody);
            if (request.path == "/api/tv/series/series-severance/episodes") return jsonResponse(200, episodesBody);
            if (request.path == "/api/tv/series/series-severance/credits") return jsonResponse(200, creditsBody);
            return jsonResponse(404, R"({"error":"not_found"})");
        });

        ApiClient api;
        MemberManager manager(fixture.memberStore, fixture.keyStorage, server.baseUrl());
        QVERIFY(fixture.configure(api, server.baseUrl(), manager));
        ViewingClient viewing(&api);

        bool gridDone = false;
        bool gridOk = false;
        QList<Series> series;
        QString gridError;
        viewing.fetchSeries([&](bool ok, const QList<Series> &result, const QString &error) {
            gridDone = true;
            gridOk = ok;
            series = result;
            gridError = error;
        });
        QTRY_VERIFY_WITH_TIMEOUT(gridDone, 5000);
        QVERIFY2(gridOk, qPrintable(gridError));
        QCOMPARE(series.size(), 1);
        QCOMPARE(series.at(0).name, u"Severance"_s);
        QCOMPARE(series.at(0).seasons.size(), 2);

        ViewingItem next;
        next.titleKind = u"episode"_s;
        next.titleId = u"episode-s2e5"_s;
        next.seasonNumber = 2;
        next.episodeNumber = 5;

        bool detailDone = false;
        bool detailOk = false;
        SeriesDetail detail;
        QString detailError;
        viewing.fetchSeriesDetail(u"series-severance"_s, next,
                                  [&](bool ok, const SeriesDetail &result, const QString &error) {
                                      detailDone = true;
                                      detailOk = ok;
                                      detail = result;
                                      detailError = error;
                                  });
        QTRY_VERIFY_WITH_TIMEOUT(detailDone, 5000);
        QVERIFY2(detailOk, qPrintable(detailError));
        QCOMPARE(detail.series.publicId, u"series-severance"_s);
        QCOMPARE(detail.initialSeasonPublicId, u"season-2"_s);
        QCOMPARE(detail.episodes.size(), 2);
        QCOMPARE(detail.credits.size(), 1);
        const Episode &troy = detail.episodes.at(1);
        QCOMPARE(troy.name, u"Troy"_s);
        QCOMPARE(troy.seasonPublicId, u"season-2"_s);
        QCOMPARE(troy.videos.at(0).positionSeconds.value_or(0), 1200.0);

        QCOMPARE(server.requests().size(), 4);
        for (const auto &request : server.requests()) {
            QCOMPARE(request.headers.value("authorization"), QByteArrayLiteral("DPoP access-member-a"));
            QVERIFY(!request.headers.value("dpop").isEmpty());
        }
    }

    void reportsServerFailureToTheCallback()
    {
        ClientFixture fixture;
        QVERIFY(fixture.directory.isValid());
        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &) {
            return jsonResponse(500, R"({"error":"internal_error","error_description":"Boom"})");
        });

        ApiClient api;
        MemberManager manager(fixture.memberStore, fixture.keyStorage, server.baseUrl());
        QVERIFY(fixture.configure(api, server.baseUrl(), manager));
        ViewingClient viewing(&api);

        bool done = false;
        bool ok = true;
        QString error;
        viewing.fetchMovies([&](bool resultOk, const QList<Movie> &, const QString &resultError) {
            done = true;
            ok = resultOk;
            error = resultError;
        });
        QTRY_VERIFY_WITH_TIMEOUT(done, 5000);
        QVERIFY(!ok);
        QVERIFY(!error.isEmpty());
    }
};

QTEST_GUILESS_MAIN(ViewingClientTest)
#include "tst_viewing_client.moc"
