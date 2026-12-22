#include "core/api_client.h"
#include "core/file_key_store.h"
#include "core/lyrics_model.h"

#include "local_http_server.h"

#include <QDateTime>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::core;

namespace {

LocalHttpServer::Response jsonResponse(int status, const QJsonValue &data)
{
    QJsonObject root;
    if (!data.isNull()) root.insert(u"data"_s, data);
    if (status != 200) root.insert(u"error"_s, QJsonObject{{u"message"_s, u"Lyrics failed"_s}});
    return LocalHttpServer::Response{
        status,
        {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("application/json")}},
        QJsonDocument(root).toJson(QJsonDocument::Compact),
    };
}

struct Fixture
{
    QTemporaryDir directory;
    FileKeyStore keys;
    LocalHttpServer server;
    ApiClient api;

    Fixture()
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

} // namespace

class LyricsModelTest : public QObject
{
    Q_OBJECT

private slots:
    void loadsSyncedLyricsAndTracksCurrentLine()
    {
        Fixture fixture;
        fixture.server.setHandler([](const LocalHttpServer::Request &) {
            return jsonResponse(200, QJsonObject{
                {u"plainLyrics"_s, u"First line\nSecond line\nChorus line"_s},
                {u"syncedLyrics"_s, u"[00:10.00]First line\n[00:20.00]Second line\n[00:30.00]Chorus line"_s},
                {u"source"_s, u"lrclib"_s},
                {u"isInstrumental"_s, false},
            });
        });
        LyricsModel model(&fixture.api);
        QSignalSpy lyricsSpy(&model, &LyricsModel::lyricsChanged);
        QSignalSpy stateSpy(&model, &LyricsModel::stateChanged);
        QSignalSpy lineSpy(&model, &LyricsModel::currentLineChanged);

        model.load(u"song-waterloo"_s);
        QCOMPARE(model.state(), u"loading"_s);
        QTRY_COMPARE(model.state(), u"ready"_s);
        QVERIFY(!lyricsSpy.isEmpty());
        QVERIFY(!stateSpy.isEmpty());
        QCOMPARE(model.songId(), u"song-waterloo"_s);
        QVERIFY(model.hasSyncedLyrics());
        QVERIFY(model.hasPlainLyrics());
        QCOMPARE(model.source(), u"lrclib"_s);
        QCOMPARE(model.lines().size(), 3);
        const QVariantMap first = model.lines().at(0).toMap();
        QCOMPARE(first.value(u"content"_s).toString(), u"First line"_s);
        QVERIFY(qAbs(first.value(u"timestamp"_s).toDouble() - 9.85) < 0.0001);
        QCOMPARE(model.plainLines().size(), 3);

        QCOMPARE(model.currentLine(), -1);
        model.setPosition(12.0);
        QCOMPARE(model.currentLine(), 0);
        QCOMPARE(model.lineIndexForPosition(25.0), 1);
        model.setPosition(25.0);
        QCOMPARE(model.currentLine(), 1);
        QVERIFY(!lineSpy.isEmpty());
        model.setPosition(45.0);
        QCOMPARE(model.currentLine(), 2);

        QCOMPARE(fixture.server.requests().size(), 1);
        const LocalHttpServer::Request request = fixture.server.requests().first();
        QCOMPARE(QString::fromUtf8(request.path), u"/api/songs/song-waterloo/lyrics"_s);
        QCOMPARE(QString::fromUtf8(request.headers.value("authorization")), u"DPoP access"_s);
        QVERIFY(!request.headers.value("dpop").isEmpty());
    }

    void plainLyricsFallbackWhenSongHasNoSyncedLines()
    {
        Fixture fixture;
        fixture.server.setHandler([](const LocalHttpServer::Request &) {
            return jsonResponse(200, QJsonObject{
                {u"plainLyrics"_s, u"Line one\nLine two"_s},
                {u"syncedLyrics"_s, QJsonValue::Null},
                {u"source"_s, u"lrclib"_s},
                {u"isInstrumental"_s, false},
            });
        });
        LyricsModel model(&fixture.api);
        model.load(u"song-plain"_s);
        QTRY_COMPARE(model.state(), u"ready"_s);
        QVERIFY(!model.hasSyncedLyrics());
        QVERIFY(model.hasPlainLyrics());
        QVERIFY(model.lines().isEmpty());
        QCOMPARE(model.plainLyrics(), u"Line one\nLine two"_s);
        QCOMPARE(model.plainLines(), QStringList({u"Line one"_s, u"Line two"_s}));
        QCOMPARE(model.currentLine(), -1);
    }

    void emptyNotFoundInstrumentalAndErrorStates()
    {
        Fixture fixture;
        int mode = 0;
        fixture.server.setHandler([&mode](const LocalHttpServer::Request &) {
            if (mode == 0) return jsonResponse(200, QJsonArray{});
            if (mode == 1) return jsonResponse(200, QJsonObject{
                {u"isInstrumental"_s, true},
                {u"plainLyrics"_s, QJsonValue::Null},
                {u"syncedLyrics"_s, QJsonValue::Null},
            });
            if (mode == 2) return jsonResponse(404, QJsonValue::Null);
            if (mode == 3) return jsonResponse(500, QJsonValue::Null);
            LocalHttpServer::Response silent;
            silent.status = 500;
            return silent;
        });
        LyricsModel model(&fixture.api);

        mode = 0;
        model.load(u"song-empty"_s);
        QTRY_COMPARE(model.state(), u"empty"_s);
        QVERIFY(!model.hasPlainLyrics());
        QVERIFY(!model.hasSyncedLyrics());

        mode = 1;
        model.load(u"song-instrumental"_s);
        QTRY_COMPARE(model.state(), u"ready"_s);
        QVERIFY(model.isInstrumental());
        QVERIFY(!model.hasSyncedLyrics());
        QVERIFY(!model.hasPlainLyrics());

        mode = 2;
        model.load(u"song-missing"_s);
        QTRY_COMPARE(model.state(), u"empty"_s);

        mode = 3;
        model.load(u"song-error"_s);
        QTRY_COMPARE(model.state(), u"error"_s);
        QCOMPARE(model.errorMessage(), u"Lyrics failed"_s);
        QCOMPARE(model.songId(), u"song-error"_s);

        mode = 4;
        model.reload();
        QTRY_COMPARE(model.state(), u"error"_s);
        QCOMPARE(model.errorMessage(), u"The lyrics could not be loaded."_s);
    }

    void clearAndMissingApiClientReportPredictableState()
    {
        LyricsModel model;
        model.load(u"song-a"_s);
        QCOMPARE(model.state(), u"error"_s);
        model.clear();
        QCOMPARE(model.state(), u"idle"_s);
        QCOMPARE(model.songId(), QString());
        QVERIFY(model.lines().isEmpty());
        QVERIFY(model.plainLines().isEmpty());
    }
};

QTEST_GUILESS_MAIN(LyricsModelTest)
#include "tst_lyrics_model.moc"
