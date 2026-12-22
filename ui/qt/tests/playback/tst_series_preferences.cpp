#include "playback/series_track_preferences.h"

#include "core/api_client.h"
#include "core/file_key_store.h"

#include "../core/local_http_server.h"

#include <QDateTime>
#include <QJsonDocument>
#include <QJsonObject>
#include <QTemporaryDir>
#include <QTest>

#include <memory>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::playback;

namespace {

LocalHttpServer::Response jsonResponse(int status, const QJsonObject &object)
{
    return LocalHttpServer::Response{
        status,
        {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("application/json")}},
        QJsonDocument(object).toJson(QJsonDocument::Compact),
    };
}

QJsonObject audioSelection(const QString &language, int version, const QString &effective, const QString &source)
{
    return QJsonObject{{u"data"_s, QJsonObject{
        {u"version"_s, version},
        {u"choice"_s, QJsonObject{
            {u"language"_s, language}, {u"channels"_s, 2}, {u"commentary"_s, false},
        }},
        {u"effectiveTrackKey"_s, effective},
        {u"source"_s, source},
    }}};
}

QJsonObject subtitleSelection(const QString &language, int version, const QString &effective,
                              const QString &source, bool sdh = false)
{
    return QJsonObject{{u"data"_s, QJsonObject{
        {u"version"_s, version},
        {u"choice"_s, QJsonObject{
            {u"mode"_s, u"track"_s}, {u"language"_s, language}, {u"forced"_s, false},
            {u"sdh"_s, sdh}, {u"title"_s, language == u"eng"_s ? u"English"_s : u"Danish"_s},
        }},
        {u"effectiveTrackKey"_s, effective},
        {u"source"_s, source},
    }}};
}

struct Fixture {
    QTemporaryDir directory;
    FileKeyStore keys;
    LocalHttpServer server;
    ApiClient api;

    explicit Fixture()
        : keys(directory.filePath(u"keys"_s))
    {
        const auto key = keys.create(u"key-a"_s);
        Q_ASSERT(key != nullptr);
        api.setBaseUrl(server.baseUrl());
        api.setClientId(u"baander_tv_device_001"_s);
        api.setDpopKey(key);
        TokenPair tokens;
        tokens.accessToken = u"access"_s;
        tokens.refreshToken = u"refresh"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        api.setTokens(tokens);
    }
};

QJsonObject requestBody(const LocalHttpServer::Request &request)
{
    return QJsonDocument::fromJson(request.body).object();
}

QString queryValue(const QByteArray &target, const QString &key)
{
    const QString text = QString::fromUtf8(target);
    const int marker = text.indexOf(key + QLatin1Char('='));
    if (marker < 0) return {};
    int start = marker + key.size() + 1;
    int end = text.indexOf(QLatin1Char('&'), start);
    if (end < 0) end = text.size();
    return text.mid(start, end - start);
}

} // namespace

class SeriesTrackPreferencesTest : public QObject
{
    Q_OBJECT

private slots:
    void loadsAudioAndSubtitleSelectionsForEpisode()
    {
        Fixture fixture;
        fixture.server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/user/audio-track-preferences") {
                return jsonResponse(200, audioSelection(u"eng"_s, 3, u"a-eng"_s, u"series"_s));
            }
            if (request.path == "/api/user/subtitle-preferences") {
                return jsonResponse(200, subtitleSelection(u"eng"_s, 4, u"s-sub"_s, u"series_substitute"_s, true));
            }
            return jsonResponse(404, QJsonObject{});
        });
        SeriesTrackPreferences preferences(&fixture.api);
        preferences.configure(u"video-1"_s, u"episode-1"_s);
        bool done = false;
        bool ok = false;
        preferences.load([&](bool loaded, const QString &) {
            done = true;
            ok = loaded;
        });
        QTRY_VERIFY(done);
        QVERIFY(ok);
        QCOMPARE(preferences.audio().version, 3);
        QCOMPARE(preferences.audio().effectiveTrackKey, u"a-eng"_s);
        QCOMPARE(preferences.subtitle().version, 4);
        QCOMPARE(preferences.subtitle().effectiveTrackKey, u"s-sub"_s);
        QCOMPARE(preferences.subtitle().source, u"series_substitute"_s);
        QVERIFY(preferences.subtitle().choice.has_value());
        QVERIFY(preferences.subtitle().choice->sdh.value());
        for (const LocalHttpServer::Request &request : fixture.server.requests()) {
            QCOMPARE(queryValue(request.target, u"videoId"_s), u"video-1"_s);
            QCOMPARE(queryValue(request.target, u"episodeId"_s), u"episode-1"_s);
        }
        QCOMPARE(fixture.server.requests().size(), 2);
    }

    void savingOffSendsNullSubtitleTrackKey()
    {
        Fixture fixture;
        QJsonObject captured;
        fixture.server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == "/api/user/audio-track-preferences") {
                return jsonResponse(200, audioSelection(u"eng"_s, 1, u"a-eng"_s, u"source"_s));
            }
            if (request.path == "/api/user/subtitle-preferences") {
                return jsonResponse(200, subtitleSelection(u"eng"_s, 7, u"s-eng"_s, u"series"_s));
            }
            if (request.path == "/api/user/subtitle-preferences/series" && request.method == "PUT") {
                captured = requestBody(request);
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
                    {u"version"_s, 8},
                    {u"choice"_s, QJsonObject{
                        {u"mode"_s, u"off"_s}, {u"language"_s, QJsonValue::Null}, {u"forced"_s, QJsonValue::Null},
                        {u"sdh"_s, QJsonValue::Null}, {u"title"_s, QJsonValue::Null},
                    }},
                    {u"effectiveTrackKey"_s, QJsonValue::Null},
                    {u"source"_s, u"series"_s},
                }}});
            }
            return jsonResponse(404, QJsonObject{});
        });
        SeriesTrackPreferences preferences(&fixture.api);
        preferences.configure(u"video-1"_s, u"episode-1"_s);
        bool loaded = false;
        preferences.load([&](bool ok, const QString &) { loaded = ok; });
        QTRY_VERIFY(loaded);

        bool saved = false;
        bool saveOk = false;
        preferences.saveSubtitle(QString(), [&](bool ok, const QString &) {
            saved = true;
            saveOk = ok;
        });
        QTRY_VERIFY(saved);
        QVERIFY(saveOk);
        QCOMPARE(captured.value(u"expectedVersion"_s).toInt(), 7);
        QVERIFY(captured.contains(u"trackKey"_s));
        QVERIFY(captured.value(u"trackKey"_s).isNull());
        QCOMPARE(preferences.subtitle().version, 8);
        QVERIFY(preferences.subtitle().effectiveTrackKey.isEmpty());
        QVERIFY(preferences.subtitle().choice.has_value());
        QCOMPARE(preferences.subtitle().choice->mode, u"off"_s);
    }

    void aDeletedClientLeavesNoSaveBehind()
    {
        auto fixture = std::make_unique<Fixture>();
        SeriesTrackPreferences preferences(&fixture->api);
        preferences.configure(u"video-1"_s, u"episode-1"_s);
        preferences.saveAudio(u"a-dan"_s);
        QVERIFY(preferences.hasPendingSaves());
        fixture.reset();
        QVERIFY(!preferences.hasPendingSaves());
        bool idle = false;
        preferences.whenIdle([&] { idle = true; });
        QVERIFY(idle);

        Fixture next;
        preferences.setApiClient(&next.api);
        preferences.saveAudio(u"a-dan"_s);
        QTRY_COMPARE(next.server.requests().size(), 1);
        QCOMPARE(next.server.requests().first().target,
                 QByteArrayLiteral("/api/user/audio-track-preferences/series?videoId=video-1&episodeId=episode-1"));
    }
};

QTEST_GUILESS_MAIN(SeriesTrackPreferencesTest)
#include "tst_series_preferences.moc"
