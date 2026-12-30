#include "core/api_client.h"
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
        auto authorization = std::make_shared<QByteArray>();
        server.setHandler([tokenRequests, refreshBody, authorization](const LocalHttpServer::Request &request) {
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
            *authorization = request.headers.value("authorization");
            return jsonResponse(200, paginated(QJsonArray{}));
        });

        MemberApi memberApi(fixture.store, fixture.keyStorage, server.baseUrl(), member.id);
        QVERIFY2(memberApi.isReady(), qPrintable(memberApi.error()));
        CatalogSearchModel search(memberApi.client());
        search.search(u"abba"_s);
        QTRY_COMPARE_WITH_TIMEOUT(search.state(), u"noResults"_s, 5000);
        QCOMPARE(*tokenRequests, 1);
        const QJsonObject body = QJsonDocument::fromJson(*refreshBody).object();
        QCOMPARE(body.value(u"grant_type"_s).toString(), u"refresh_token"_s);
        QCOMPARE(body.value(u"refresh_token"_s).toString(), u"refresh-member-b"_s);
        QCOMPARE(body.value(u"client_id"_s).toString(), u"baander_tv_device_001"_s);
        QCOMPARE(QString::fromUtf8(*authorization), u"DPoP access-new"_s);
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
