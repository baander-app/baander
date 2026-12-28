#include "core/api_client.h"
#include "core/catalog_detail_model.h"
#include "core/catalog_grid_model.h"
#include "core/catalog_home_model.h"
#include "core/catalog_search_model.h"
#include "core/file_key_store.h"
#include "core/key_storage.h"
#include "core/member_api.h"
#include "core/member_store.h"
#include "core/playback_queue.h"
#include "core/tpm_key_store.h"

#include "local_http_server.h"

#include <QDateTime>
#include <QDir>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::core;

namespace {

LocalHttpServer::Response jsonResponse(int status, const QJsonObject &object)
{
    return LocalHttpServer::Response{
        status,
        {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("application/json")}},
        QJsonDocument(object).toJson(QJsonDocument::Compact),
    };
}

QJsonObject dataObject(const QJsonArray &data)
{
    return QJsonObject{{u"data"_s, data}};
}

QJsonObject paginated(const QJsonArray &data)
{
    return QJsonObject{
        {u"data"_s, data},
        {u"meta"_s, QJsonObject{
            {u"current_page"_s, 1},
            {u"last_page"_s, 1},
            {u"per_page"_s, 50},
            {u"total"_s, data.size()},
        }},
    };
}

QJsonObject albumJson(const QString &id, const QString &title, const QString &artist = {})
{
    QJsonObject album{
        {u"publicId"_s, id},
        {u"title"_s, title},
        {u"type"_s, u"album"_s},
        {u"year"_s, 2024},
    };
    if (!artist.isEmpty()) {
        album.insert(u"artists"_s, QJsonArray{QJsonObject{{u"name"_s, artist}, {u"role"_s, u"primary"_s}}});
    }
    return album;
}

QJsonObject songJson(const QString &id, const QString &title, const QString &albumId = {})
{
    return QJsonObject{
        {u"publicId"_s, id},
        {u"albumId"_s, albumId},
        {u"available"_s, true},
        {u"title"_s, title},
        {u"artistName"_s, u"ABBA"_s},
        {u"albumName"_s, u"Gold"_s},
        {u"length"_s, 180.0},
    };
}

struct Fixture {
    QTemporaryDir directory;
    FileKeyStore fileKeys;
    TpmKeyStore tpmKeys;
    KeyStorage keyStorage;
    MemberStore store;

    explicit Fixture()
        : fileKeys(QDir(directory.path()).filePath(u"keys"_s))
        , tpmKeys(QDir(directory.path()).filePath(u"tpm"_s))
        , keyStorage(fileKeys, tpmKeys, [] { return TpmProbeResult::missing(); })
        , store(QDir(directory.path()).filePath(u"members"_s))
    {
    }

    Member addMember(const QString &id = u"member-a"_s, bool expired = false)
    {
        Member member;
        member.id = id;
        member.subject = u"subject-"_s + id;
        member.displayName = u"Alex"_s;
        member.keyId = u"key-"_s + id;
        member.keyBackend = KeyBackend::File;
        if (!fileKeys.create(member.keyId)) return {};
        if (!store.add(member)) return {};
        TokenPair tokens;
        tokens.accessToken = u"access-"_s + id;
        tokens.refreshToken = u"refresh-"_s + id;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(expired ? -60 : 3600);
        tokens.scope = u"profile library playlist preferences live"_s;
        if (!store.saveTokens(id, tokens)) return {};
        return member;
    }
};

} // namespace

class CatalogModelsTest : public QObject
{
    Q_OBJECT

private slots:
    void musicHomeShowsFourRowsAndNeverCallsRecommendations()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        const Member member = fixture.addMember();
        QVERIFY(!member.id.isEmpty());

        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/user/recent") {
                return jsonResponse(200, dataObject(QJsonArray{QJsonObject{
                    {u"publicId"_s, u"activity-1"_s},
                    {u"activityType"_s, u"play"_s},
                    {u"songTitle"_s, u"Waterloo"_s},
                    {u"songPublicId"_s, u"song-waterloo"_s},
                    {u"albumTitle"_s, u"Waterloo"_s},
                    {u"albumPublicId"_s, u"album-waterloo"_s},
                    {u"artistName"_s, u"ABBA"_s},
                    {u"playCount"_s, 4},
                }}));
            }
            if (request.path == "/api/albums/") {
                return jsonResponse(200, paginated(QJsonArray{albumJson(u"album-new"_s, u"New Album"_s, u"The New"_s)}));
            }
            if (request.path == "/api/user/albums/not-played") {
                return jsonResponse(200, dataObject(QJsonArray{QJsonObject{
                    {u"publicId"_s, u"album-stale"_s},
                    {u"activityType"_s, u"play"_s},
                    {u"albumTitle"_s, u"Old Album"_s},
                    {u"albumPublicId"_s, u"album-stale"_s},
                    {u"artistName"_s, u"Old Artist"_s},
                    {u"playCount"_s, 30},
                }}));
            }
            if (request.path == "/api/user/albums/loved") {
                return jsonResponse(200, paginated(QJsonArray{QJsonObject{
                    {u"publicId"_s, u"album-fav"_s},
                    {u"title"_s, u"Favourite Album"_s},
                    {u"type"_s, u"album"_s},
                    {u"year"_s, 2020},
                }}));
            }
            return jsonResponse(404, QJsonObject{{u"error"_s, u"not_found"_s}});
        });

        MemberApi memberApi(fixture.store, fixture.keyStorage, server.baseUrl(), member.id);
        QVERIFY2(memberApi.isReady(), qPrintable(memberApi.error()));
        CatalogHomeModel home(memberApi.client());
        home.reload();
        QTRY_COMPARE_WITH_TIMEOUT(home.state(), u"ready"_s, 5000);

        const QVariantList rows = home.rows();
        QCOMPARE(rows.size(), 4);
        QStringList rowIds;
        QStringList rowTitles;
        for (const QVariant &value : rows) {
            const QVariantMap row = value.toMap();
            rowIds.append(row.value(u"id"_s).toString());
            rowTitles.append(row.value(u"title"_s).toString());
        }
        QCOMPARE(rowIds, QStringList({u"recentlyPlayed"_s, u"recentlyAdded"_s, u"notPlayed"_s, u"favourites"_s}));
        QCOMPARE(rowTitles, QStringList({u"Recently played"_s, u"Recently added"_s,
                                         u"Not played in a while"_s, u"Favourites"_s}));
        QCOMPARE(rows.at(0).toMap().value(u"shape"_s).toString(), u"square"_s);
        QCOMPARE(rows.at(0).toMap().value(u"items"_s).toList().at(0).toMap().value(u"title"_s).toString(),
                 u"Waterloo"_s);
        QCOMPARE(rows.at(1).toMap().value(u"items"_s).toList().at(0).toMap().value(u"subtitle"_s).toString(),
                 u"The New"_s);
        QCOMPARE(rows.at(2).toMap().value(u"items"_s).toList().at(0).toMap().value(u"title"_s).toString(),
                 u"Old Album"_s);
        QCOMPARE(rows.at(3).toMap().value(u"items"_s).toList().at(0).toMap().value(u"title"_s).toString(),
                 u"Favourite Album"_s);

        QSet<QString> paths;
        for (const LocalHttpServer::Request &request : server.requests()) {
            paths.insert(QString::fromUtf8(request.path));
            QVERIFY2(!QString::fromUtf8(request.path).contains(u"recommendation"_s),
                     "Music home must not call the recommendation engine");
            QCOMPARE(QString::fromUtf8(request.headers.value("authorization")),
                     u"DPoP access-member-a"_s);
            QVERIFY(!request.headers.value("dpop").isEmpty());
            if (request.path == "/api/user/recent") {
                QVERIFY(QString::fromUtf8(request.target).contains(u"mediaType=music"_s));
            }
            if (request.path == "/api/albums/") {
                const QString target = QString::fromUtf8(request.target);
                QVERIFY(target.contains(u"sort=added"_s));
                QVERIFY(target.contains(u"order=desc"_s));
            }
        }
        QCOMPARE(paths.size(), 4);
        QVERIFY(paths.contains(u"/api/user/recent"_s));
        QVERIFY(paths.contains(u"/api/albums/"_s));
        QVERIFY(paths.contains(u"/api/user/albums/not-played"_s));
        QVERIFY(paths.contains(u"/api/user/albums/loved"_s));
    }

    void musicHomeHidesEmptyRowsAndShowsEmptyHome()
    {
        Fixture fixture;
        const Member member = fixture.addMember();
        LocalHttpServer server;
        auto onlyFavourites = std::make_shared<bool>(true);
        server.setHandler([onlyFavourites](const LocalHttpServer::Request &request) {
            if (!*onlyFavourites) return jsonResponse(200, paginated(QJsonArray{}));
            if (request.path == "/api/user/albums/loved") {
                return jsonResponse(200, paginated(QJsonArray{albumJson(u"album-fav"_s, u"Only Favourite"_s)}));
            }
            if (request.path == "/api/user/recent") return jsonResponse(200, dataObject(QJsonArray{}));
            if (request.path == "/api/albums/") return jsonResponse(200, paginated(QJsonArray{}));
            if (request.path == "/api/user/albums/not-played") return jsonResponse(200, dataObject(QJsonArray{}));
            return jsonResponse(404, QJsonObject{});
        });

        MemberApi memberApi(fixture.store, fixture.keyStorage, server.baseUrl(), member.id);
        CatalogHomeModel home(memberApi.client());
        home.reload();
        QTRY_COMPARE_WITH_TIMEOUT(home.state(), u"ready"_s, 5000);
        QCOMPARE(home.rows().size(), 1);
        QCOMPARE(home.rows().at(0).toMap().value(u"id"_s).toString(), u"favourites"_s);

        *onlyFavourites = false;
        home.reload();
        QTRY_COMPARE_WITH_TIMEOUT(home.state(), u"emptyHome"_s, 5000);
        QCOMPARE(home.rows().size(), 0);
    }

    void musicHomeReportsUnreachableAndRowError()
    {
        Fixture fixture;
        const Member member = fixture.addMember();
        LocalHttpServer server;
        auto status = std::make_shared<int>(503);
        server.setHandler([status](const LocalHttpServer::Request &) {
            return jsonResponse(*status, QJsonObject{{u"error"_s, QJsonObject{{u"message"_s, u"Down"_s}}}});
        });

        MemberApi memberApi(fixture.store, fixture.keyStorage, server.baseUrl(), member.id);
        CatalogHomeModel home(memberApi.client());
        home.reload();
        QTRY_COMPARE_WITH_TIMEOUT(home.state(), u"serverUnreachable"_s, 5000);
        QCOMPARE(home.rows().size(), 0);
        QVERIFY(!home.errorMessage().isEmpty());

        *status = 500;
        home.reload();
        QTRY_COMPARE_WITH_TIMEOUT(home.state(), u"rowError"_s, 5000);
    }

    void catalogGridsLoadAlbumsArtistsAndPlaylists()
    {
        Fixture fixture;
        const Member member = fixture.addMember();
        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/albums/") {
                return jsonResponse(200, paginated(QJsonArray{albumJson(u"album-1"_s, u"Arrival"_s, u"ABBA"_s)}));
            }
            if (request.path == "/api/artists/") {
                return jsonResponse(200, paginated(QJsonArray{QJsonObject{
                    {u"publicId"_s, u"artist-1"_s},
                    {u"name"_s, u"ABBA"_s},
                    {u"disambiguation"_s, u"Swedish pop group"_s},
                }}));
            }
            if (request.path == "/api/playlists/") {
                return jsonResponse(200, QJsonObject{
                    {u"data"_s, QJsonArray{QJsonObject{
                        {u"publicId"_s, u"playlist-1"_s},
                        {u"name"_s, u"Road Trip"_s},
                        {u"description"_s, u"Drive music"_s},
                        {u"songCount"_s, 3},
                    }}},
                    {u"meta"_s, QJsonObject{{u"total"_s, 1}, {u"limit"_s, 100}, {u"offset"_s, 0}}},
                });
            }
            return jsonResponse(404, QJsonObject{});
        });

        MemberApi memberApi(fixture.store, fixture.keyStorage, server.baseUrl(), member.id);
        CatalogGridModel grid(memberApi.client());
        grid.load(u"albums"_s);
        QTRY_COMPARE_WITH_TIMEOUT(grid.state(), u"ready"_s, 5000);
        QCOMPARE(grid.items().size(), 1);
        QCOMPARE(grid.items().at(0).toMap().value(u"title"_s).toString(), u"Arrival"_s);
        QCOMPARE(grid.items().at(0).toMap().value(u"kind"_s).toString(), u"album"_s);
        QCOMPARE(grid.items().at(0).toMap().value(u"subtitle"_s).toString(), u"ABBA"_s);

        grid.load(u"artists"_s);
        QTRY_COMPARE_WITH_TIMEOUT(grid.state(), u"ready"_s, 5000);
        QCOMPARE(grid.kind(), u"artists"_s);
        QCOMPARE(grid.items().at(0).toMap().value(u"title"_s).toString(), u"ABBA"_s);
        QCOMPARE(grid.items().at(0).toMap().value(u"subtitle"_s).toString(), u"Swedish pop group"_s);

        grid.load(u"playlists"_s);
        QTRY_COMPARE_WITH_TIMEOUT(grid.state(), u"ready"_s, 5000);
        QCOMPARE(grid.items().at(0).toMap().value(u"title"_s).toString(), u"Road Trip"_s);
        QCOMPARE(grid.items().at(0).toMap().value(u"subtitle"_s).toString(), u"Drive music"_s);

        QSet<QString> paths;
        for (const LocalHttpServer::Request &request : server.requests()) paths.insert(QString::fromUtf8(request.path));
        QVERIFY(paths.contains(u"/api/albums/"_s));
        QVERIFY(paths.contains(u"/api/artists/"_s));
        QVERIFY(paths.contains(u"/api/playlists/"_s));
    }

    void playlistDetailQueuesTracksAndPlayStartsPlayback()
    {
        Fixture fixture;
        const Member member = fixture.addMember();
        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/playlists/playlist-1") {
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
                    {u"publicId"_s, u"playlist-1"_s},
                    {u"name"_s, u"Road Trip"_s},
                    {u"description"_s, u"Drive music"_s},
                    {u"songCount"_s, 2},
                    {u"coverImages"_s, QJsonArray{QJsonObject{{u"url"_s, u"/api/images/cover/file"_s}}}},
                    {u"songs"_s, QJsonArray{
                        songJson(u"song-1"_s, u"Track One"_s, u"album-1"_s),
                        songJson(u"song-2"_s, u"Track Two"_s, u"album-2"_s),
                    }},
                }}});
            }
            return jsonResponse(404, QJsonObject{});
        });

        MemberApi memberApi(fixture.store, fixture.keyStorage, server.baseUrl(), member.id);
        PlaybackQueue queue;
        CatalogDetailModel detail(memberApi.client());
        detail.setPlaybackQueue(&queue);
        QSignalSpy started(&queue, &PlaybackQueue::playlistStarted);
        QSignalSpy nowPlaying(&queue, &PlaybackQueue::nowPlayingRequested);
        QSignalSpy requested(&detail, &CatalogDetailModel::playbackRequested);

        detail.load(u"playlist"_s, u"playlist-1"_s);
        QTRY_COMPARE_WITH_TIMEOUT(detail.state(), u"ready"_s, 5000);
        QCOMPARE(detail.title(), u"Road Trip"_s);
        QCOMPARE(detail.description(), u"Drive music"_s);
        QCOMPARE(detail.subtitle(), u"2 songs"_s);
        QCOMPARE(detail.artworkUrls(), QStringList{u"/api/images/cover/file"_s});
        QCOMPARE(detail.tracks().size(), 2);
        QCOMPARE(detail.tracks().at(0).toMap().value(u"title"_s).toString(), u"Track One"_s);

        QVERIFY(detail.play());
        QVERIFY(queue.hasQueue());
        QCOMPARE(queue.sourceId(), u"playlist-1"_s);
        QCOMPARE(queue.sourceTitle(), u"Road Trip"_s);
        QCOMPARE(queue.queue().size(), 2);
        QCOMPARE(queue.currentIndex(), 0);
        QCOMPARE(queue.currentTitle(), u"Track One"_s);
        QCOMPARE(queue.currentSubtitle(), u"ABBA"_s);
        QVERIFY(queue.isPlaying());
        QCOMPARE(started.count(), 1);
        QCOMPARE(started.at(0).at(0).toString(), u"playlist-1"_s);
        QCOMPARE(nowPlaying.count(), 1);
        QCOMPARE(requested.count(), 1);

        QVERIFY(detail.playFrom(1));
        QCOMPARE(queue.currentIndex(), 1);
        QCOMPARE(queue.currentTitle(), u"Track Two"_s);
        QCOMPARE(started.count(), 2);
    }

    void albumArtistAndSongDetailsLoadTracks()
    {
        Fixture fixture;
        const Member member = fixture.addMember();
        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/albums/album-1") {
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
                    {u"publicId"_s, u"album-1"_s},
                    {u"title"_s, u"Arrival"_s},
                    {u"type"_s, u"album"_s},
                    {u"year"_s, 1976},
                    {u"label"_s, u"Polar"_s},
                    {u"songs"_s, QJsonArray{songJson(u"song-1"_s, u"Dancing Queen"_s, u"album-1"_s)}},
                }}});
            }
            if (request.path == "/api/artists/artist-1") {
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
                    {u"publicId"_s, u"artist-1"_s},
                    {u"name"_s, u"ABBA"_s},
                    {u"type"_s, u"group"_s},
                    {u"disambiguation"_s, u"Swedish band"_s},
                }}});
            }
            if (request.path == "/api/songs/song-1") {
                return jsonResponse(200, QJsonObject{{u"data"_s, songJson(u"song-1"_s, u"Dancing Queen"_s, u"album-1"_s)}});
            }
            if (request.path == "/api/albums/") {
                return jsonResponse(200, paginated(QJsonArray{albumJson(u"album-1"_s, u"Arrival"_s)}));
            }
            if (request.path == "/api/songs/") {
                return jsonResponse(200, QJsonObject{
                    {u"data"_s, QJsonArray{songJson(u"song-1"_s, u"Dancing Queen"_s, u"album-1"_s)}},
                    {u"meta"_s, QJsonObject{
                        {u"next_cursor"_s, QJsonValue::Null},
                        {u"prev_cursor"_s, QJsonValue::Null},
                        {u"has_next_page"_s, false},
                        {u"has_previous_page"_s, false},
                        {u"total"_s, 1},
                        {u"per_page"_s, 100},
                        {u"stale_cursor"_s, false},
                    }},
                });
            }
            return jsonResponse(404, QJsonObject{});
        });

        MemberApi memberApi(fixture.store, fixture.keyStorage, server.baseUrl(), member.id);
        CatalogDetailModel detail(memberApi.client());

        detail.load(u"album"_s, u"album-1"_s);
        QTRY_COMPARE_WITH_TIMEOUT(detail.state(), u"ready"_s, 5000);
        QCOMPARE(detail.title(), u"Arrival"_s);
        QCOMPARE(detail.subtitle(), u"1976"_s);
        QCOMPARE(detail.description(), u"Polar"_s);
        QCOMPARE(detail.tracks().size(), 1);
        QCOMPARE(detail.tracks().at(0).toMap().value(u"title"_s).toString(), u"Dancing Queen"_s);

        detail.load(u"artist"_s, u"artist-1"_s);
        QTRY_COMPARE_WITH_TIMEOUT(detail.state(), u"ready"_s, 5000);
        QCOMPARE(detail.title(), u"ABBA"_s);
        QCOMPARE(detail.subtitle(), u"Swedish band"_s);
        QCOMPARE(detail.albums().size(), 1);
        QCOMPARE(detail.albums().at(0).toMap().value(u"title"_s).toString(), u"Arrival"_s);
        QCOMPARE(detail.tracks().size(), 1);

        detail.load(u"song"_s, u"song-1"_s);
        QTRY_COMPARE_WITH_TIMEOUT(detail.state(), u"ready"_s, 5000);
        QCOMPARE(detail.title(), u"Dancing Queen"_s);
        QCOMPARE(detail.tracks().size(), 1);
        QCOMPARE(detail.tracks().at(0).toMap().value(u"albumId"_s).toString(), u"album-1"_s);

        bool sawArtistAlbumRequest = false;
        bool sawArtistSongRequest = false;
        for (const LocalHttpServer::Request &request : server.requests()) {
            const QString target = QString::fromUtf8(request.target);
            if (request.path == "/api/albums/" && target.contains(u"artistId=artist-1"_s)) sawArtistAlbumRequest = true;
            if (request.path == "/api/songs/" && target.contains(u"artistId=artist-1"_s)) sawArtistSongRequest = true;
        }
        QVERIFY(sawArtistAlbumRequest);
        QVERIFY(sawArtistSongRequest);
    }

    void searchListsMusicMoviesAndSeries()
    {
        Fixture fixture;
        const Member member = fixture.addMember();
        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &request) {
            const QString target = QString::fromUtf8(request.target);
            const bool emptyQuery = target.contains(u"q=zzzz"_s);
            if (request.path == "/api/albums/") {
                return jsonResponse(200, paginated(emptyQuery ? QJsonArray{}
                    : QJsonArray{QJsonObject{{u"publicId"_s, u"album-abba"_s}, {u"title"_s, u"ABBA Gold"_s}, {u"type"_s, u"album"_s}, {u"year"_s, 1992}}}));
            }
            if (request.path == "/api/artists/") {
                return jsonResponse(200, paginated(emptyQuery ? QJsonArray{}
                    : QJsonArray{QJsonObject{{u"publicId"_s, u"artist-abba"_s}, {u"name"_s, u"ABBA"_s}}}));
            }
            if (request.path == "/api/songs/") {
                return jsonResponse(200, QJsonObject{
                    {u"data"_s, emptyQuery ? QJsonArray{}
                        : QJsonArray{songJson(u"song-abba"_s, u"Dancing Queen"_s, u"album-abba"_s)}},
                });
            }
            if (request.path == "/api/movies/") {
                return jsonResponse(200, paginated(emptyQuery ? QJsonArray{}
                    : QJsonArray{QJsonObject{{u"publicId"_s, u"movie-mamma"_s}, {u"title"_s, u"Mamma Mia!"_s}, {u"year"_s, 2008}}}));
            }
            if (request.path == "/api/tv/series") {
                return jsonResponse(200, paginated(emptyQuery ? QJsonArray{}
                    : QJsonArray{QJsonObject{{u"publicId"_s, u"series-mamma"_s}, {u"name"_s, u"Mamma Mia Series"_s}, {u"overview"_s, u"Stage story"_s}}}));
            }
            return jsonResponse(404, QJsonObject{});
        });

        MemberApi memberApi(fixture.store, fixture.keyStorage, server.baseUrl(), member.id);
        CatalogSearchModel search(memberApi.client());
        search.search(u"abba"_s);
        QTRY_COMPARE_WITH_TIMEOUT(search.state(), u"ready"_s, 5000);

        QStringList groupIds;
        for (const QVariant &value : search.groups()) groupIds.append(value.toMap().value(u"id"_s).toString());
        QCOMPARE(groupIds, QStringList({u"albums"_s, u"artists"_s, u"songs"_s, u"movies"_s, u"series"_s}));
        QCOMPARE(search.results().size(), 5);
        QCOMPARE(search.results().at(0).toMap().value(u"kind"_s).toString(), u"album"_s);
        QCOMPARE(search.results().at(1).toMap().value(u"kind"_s).toString(), u"artist"_s);
        QCOMPARE(search.results().at(2).toMap().value(u"kind"_s).toString(), u"song"_s);
        QCOMPARE(search.results().at(3).toMap().value(u"title"_s).toString(), u"Mamma Mia!"_s);
        QCOMPARE(search.results().at(4).toMap().value(u"kind"_s).toString(), u"series"_s);

        QSet<QString> paths;
        for (const LocalHttpServer::Request &request : server.requests()) {
            paths.insert(QString::fromUtf8(request.path));
            QVERIFY(QString::fromUtf8(request.target).contains(u"q=abba"_s));
        }
        QCOMPARE(paths.size(), 5);
        QVERIFY(paths.contains(u"/api/albums/"_s));
        QVERIFY(paths.contains(u"/api/artists/"_s));
        QVERIFY(paths.contains(u"/api/songs/"_s));
        QVERIFY(paths.contains(u"/api/movies/"_s));
        QVERIFY(paths.contains(u"/api/tv/series"_s));

        search.search(u"zzzz"_s);
        QTRY_COMPARE_WITH_TIMEOUT(search.state(), u"noResults"_s, 5000);
        QCOMPARE(search.groups().size(), 0);
        QCOMPARE(search.results().size(), 0);

        search.clear();
        QCOMPARE(search.state(), u"idle"_s);
        QCOMPARE(search.query(), QString());
    }

    void memberApiLoadsStoredTokensAndPersistsRefresh()
    {
        Fixture fixture;
        const Member member = fixture.addMember(u"member-b"_s, true);
        LocalHttpServer server;
        auto tokenRequests = std::make_shared<int>(0);
        auto refreshBody = std::make_shared<QByteArray>();
        auto recentAuthorization = std::make_shared<QByteArray>();
        server.setHandler([tokenRequests, refreshBody, recentAuthorization](const LocalHttpServer::Request &request) {
            if (request.path == "/api/oauth/token") {
                ++*tokenRequests;
                *refreshBody = request.body;
                return jsonResponse(200, QJsonObject{
                    {u"access_token"_s, u"access-new"_s},
                    {u"token_type"_s, u"DPoP"_s},
                    {u"expires_in"_s, 3600},
                    {u"refresh_token"_s, u"refresh-new"_s},
                    {u"scope"_s, u"profile library playlist preferences live"_s},
                });
            }
            if (request.path == "/api/user/recent") {
                *recentAuthorization = request.headers.value("authorization");
                return jsonResponse(200, dataObject(QJsonArray{}));
            }
            if (request.path == "/api/albums/" || request.path == "/api/user/albums/not-played"
                || request.path == "/api/user/albums/loved") {
                return jsonResponse(200, request.path == "/api/albums/" ? paginated(QJsonArray{})
                                                                        : dataObject(QJsonArray{}));
            }
            return jsonResponse(404, QJsonObject{});
        });

        MemberApi memberApi(fixture.store, fixture.keyStorage, server.baseUrl(), member.id);
        QVERIFY2(memberApi.isReady(), qPrintable(memberApi.error()));
        CatalogHomeModel home(memberApi.client());
        home.reload();
        QTRY_COMPARE_WITH_TIMEOUT(home.state(), u"emptyHome"_s, 5000);
        QCOMPARE(*tokenRequests, 1);
        const QJsonObject body = QJsonDocument::fromJson(*refreshBody).object();
        QCOMPARE(body.value(u"grant_type"_s).toString(), u"refresh_token"_s);
        QCOMPARE(body.value(u"refresh_token"_s).toString(), u"refresh-member-b"_s);
        QCOMPARE(body.value(u"client_id"_s).toString(), u"baander_tv_device_001"_s);
        QCOMPARE(QString::fromUtf8(*recentAuthorization), u"DPoP access-new"_s);
        const auto tokens = fixture.store.loadTokens(member.id);
        QVERIFY(tokens.has_value());
        QCOMPARE(tokens->accessToken, u"access-new"_s);
        QCOMPARE(tokens->refreshToken, u"refresh-new"_s);

        MemberApi missingApi(fixture.store, fixture.keyStorage, server.baseUrl(), u"missing"_s);
        QVERIFY(!missingApi.isReady());
        QVERIFY(!missingApi.error().isEmpty());
    }
};

QTEST_GUILESS_MAIN(CatalogModelsTest)
#include "tst_catalog_models.moc"
