#include "core/api_client.h"
#include "core/song_lookup.h"
#include "core/video_title.h"

#include "local_http_server.h"

#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QTest>
#include <QUrlQuery>

#include <expected>
#include <memory>
#include <optional>

using namespace Qt::StringLiterals;
using namespace baander::core;

namespace {

/** A key that signs with a fixed text, which this server does not check. */
class AnyKey final : public DpopKey
{
public:
    std::string algorithm() const override { return "EdDSA"; }
    baander::client::Json publicJwk() const override { return baander::client::Json::object({{"kty", "OKP"}}); }
    std::expected<std::string, std::string> sign(std::string_view) override { return "signature"; }
};

struct Fixture
{
    LocalHttpServer server;
    ApiClient api;
    SongLookup songs;
    /** Asked for by a request, in the order of the requests. */
    QList<QStringList> pages;

    Fixture()
    {
        api.setBaseUrl(server.baseUrl());
        api.setDpopKey(std::make_shared<AnyKey>());
        api.setTokens({.accessToken = u"access"_s, .refreshToken = {}, .expiresAt = {}, .scope = {}});
        songs.setApiClient(&api);
        server.setHandler([this](const LocalHttpServer::Request &request) { return answer(request); });
    }

    LocalHttpServer::Response answer(const LocalHttpServer::Request &request)
    {
        const QUrlQuery query(QUrl(QString::fromLatin1(request.target)));
        pages.append(query.queryItemValue(u"publicIds"_s).split(u','));
        QJsonArray songs;
        for (const QString &id : pages.last()) {
            if (id == u"gone"_s) continue;
            songs.append(QJsonObject{{u"publicId"_s, id}, {u"title"_s, u"Title "_s + id}, {u"albumName"_s, u"Nordlys"_s},
                                     {u"albumId"_s, u"album-1"_s}, {u"length"_s, 201.44}, {u"year"_s, 2024}});
        }
        return {.status = 200, .headers = {}, .body = QJsonDocument(QJsonObject{{u"data"_s, songs}}).toJson(), .delayMs = 0};
    }

    /** Whether the lookup succeeded, or nothing within the time a test waits. */
    std::optional<bool> resolve(const QStringList &ids)
    {
        std::optional<bool> result;
        songs.resolve(ids, [&result](bool ok) { result = ok; });
        return QTest::qWaitFor([&result] { return result.has_value(); }) ? result : std::nullopt;
    }
};

} // namespace

class SongLookupTest : public QObject
{
    Q_OBJECT

private slots:
    void songsAreReadIntoTrackMaps()
    {
        Fixture fixture;
        const QVariantMap own{{u"publicId"_s, u"own"_s}, {u"title"_s, u"Own"_s}, {u"artworkUrl"_s, u"/own"_s}};
        fixture.songs.remember({own});
        QCOMPARE(fixture.resolve({u"own"_s, u"a"_s, u"gone"_s}), std::optional(true));
        QCOMPARE(fixture.pages, QList<QStringList>{(QStringList{u"a"_s, u"gone"_s})});
        const QVariantList tracks = fixture.songs.tracks({u"a"_s, u"own"_s, u"gone"_s, u"other"_s});
        QCOMPARE(tracks.at(0).toMap(), (QVariantMap{
            {u"kind"_s, u"song"_s}, {u"publicId"_s, u"a"_s}, {u"title"_s, u"Title a"_s}, {u"artistName"_s, QString()},
            {u"albumName"_s, u"Nordlys"_s}, {u"subtitle"_s, u"Nordlys"_s}, {u"albumId"_s, u"album-1"_s}, {u"albumPublicId"_s, u"album-1"_s},
            {u"albumLanguage"_s, QString()}, {u"artworkUrl"_s, u"/api/albums/album-1/cover?preset=small"_s}, {u"length"_s, 201.44}, {u"duration"_s, 201.44}, {u"available"_s, true}, {u"year"_s, 2024}}));
        QCOMPARE(tracks.at(1).toMap(), own);
        QCOMPARE(tracks.at(2).toMap().value(u"title"_s).toString(), u"Unavailable track"_s);
        QCOMPARE(tracks.at(3).toMap().value(u"title"_s).toString(), u"Unknown track"_s);
    }

    void knownSongsAreAnsweredInTheSameCall()
    {
        Fixture fixture;
        fixture.songs.remember({QVariantMap{{u"publicId"_s, u"own"_s}, {u"title"_s, u"Own"_s}}});
        std::optional<bool> result;
        fixture.songs.resolve({u"own"_s}, [&result](bool ok) { result = ok; });
        QCOMPARE(result, std::optional(true));
        QCOMPARE(fixture.pages.size(), 0);
    }

    void aClientThatIsGoneIsNotAsked()
    {
        Fixture fixture;
        auto second = std::make_unique<ApiClient>();
        fixture.songs.setApiClient(second.get());
        second.reset();
        QCOMPARE(fixture.resolve({u"a"_s}), std::optional(false));
    }

    void aVideoIsNamedAfterItsFilm()
    {
        Fixture fixture;
        QByteArrayList asked;
        fixture.server.setHandler([&asked](const LocalHttpServer::Request &request) {
            asked.append(request.target);
            const QJsonObject data{{u"title"_s, u"Arrival"_s}, {u"posterUrl"_s, u"/poster"_s},
                                   {u"videos"_s, QJsonArray{QJsonObject{{u"publicId"_s, u"video"_s}, {u"duration"_s, 6960.5}}}}};
            return LocalHttpServer::Response{.status = request.path.endsWith("refused") ? 404 : 200, .headers = {},
                                             .body = QJsonDocument(QJsonObject{{u"data"_s, data}}).toJson(), .delayMs = 0};
        });
        const auto read = [&fixture](const QString &kind, const QString &id) {
            std::optional<VideoTitle> title;
            const QJsonObject media{{u"publicId"_s, u"video"_s}, {u"viewing"_s, QJsonObject{{u"titleKind"_s, kind}, {u"titleId"_s, id}}}};
            readVideoTitle(&fixture.api, media, [&title](const VideoTitle &answer) { title = answer; });
            return QTest::qWaitFor([&title] { return title.has_value(); }) ? *title : VideoTitle{.name = u"no answer"_s};
        };
        const VideoTitle film = read(u"movie"_s, u"film-1"_s);
        QCOMPARE(film.name, u"Arrival"_s);
        QCOMPARE(film.artworkUrl, u"/poster"_s);
        QCOMPARE(film.duration, 6960.5);
        QCOMPARE(read(u"movie"_s, u"refused"_s).name, QString());
        QCOMPARE(read(u"extra"_s, u"extra-1"_s).name, QString());
        QCOMPARE(asked, (QByteArrayList{"/api/movies/film-1", "/api/movies/refused"}));
    }
};

QTEST_GUILESS_MAIN(SongLookupTest)
#include "tst_song_lookup.moc"
