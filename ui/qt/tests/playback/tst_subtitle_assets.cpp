#include "playback/subtitle_assets.h"

#include "core/api_client.h"
#include "core/file_key_store.h"

#include "../core/local_http_server.h"

#include <QDateTime>
#include <QJsonDocument>
#include <QJsonObject>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::playback;

namespace {

const QString kVideoId = u"video-sidecar"_s;
const QString kSidecarKey = u"x0123456789abcdef0123456789abcdef"_s;

LocalHttpServer::Response jsonResponse(int status, const QJsonObject &object)
{
    return LocalHttpServer::Response{
        status,
        {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("application/json")}},
        QJsonDocument(object).toJson(QJsonDocument::Compact),
    };
}

LocalHttpServer::Response bytesResponse(int status, const QByteArray &body, const QByteArray &type)
{
    return LocalHttpServer::Response{
        status,
        {{QByteArrayLiteral("Content-Type"), type}},
        body,
    };
}

QJsonObject grant(const QString &key, const QString &format, const QString &sourceRevision,
                  const QByteArray &basePrefix = {})
{
    Q_UNUSED(basePrefix);
    const QString path = u"/api/videos/%1/subtitle-assets/%2?principal=user-1&revision=rev-1&format=%3&sig=abc&exp=4102444800"_s
                             .arg(kVideoId, key, format);
    return QJsonObject{
        {u"url"_s, path},
        {u"sig"_s, u"abc"_s},
        {u"exp"_s, qint64{4102444800LL}},
        {u"revision"_s, u"rev-1"_s},
        {u"sourceRevision"_s, sourceRevision},
        {u"format"_s, format},
        {u"mimeType"_s, format == u"font"_s ? u"font/ttf"_s : (format == u"ass"_s ? u"text/x-ssa"_s : u"text/vtt"_s)},
    };
}

struct Fixture
{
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

} // namespace

class SubtitleAssetsTest : public QObject
{
    Q_OBJECT

private slots:
    void parsesSignGrantAndSidecarKeys()
    {
        QCOMPARE(isSidecarSubtitleKey(kSidecarKey), true);
        QCOMPARE(isSidecarSubtitleKey(u"x0123456789ABCDEF0123456789abcdef"_s), false);
        QCOMPARE(isSidecarSubtitleKey(u"s4"_s), false);
        QCOMPARE(isSidecarSubtitleKey(u"xshort"_s), false);

        QString error;
        const auto parsed = parseSubtitleAssetGrant(QJsonObject{
            {u"url"_s, u"https://baander.app/api/videos/v1/subtitle-assets/x/sign?exp=5"_s},
            {u"sig"_s, u"sig"_s},
            {u"exp"_s, 100},
            {u"revision"_s, u"rev-1"_s},
            {u"sourceRevision"_s, u"src-1"_s},
            {u"format"_s, u"vtt"_s},
            {u"mimeType"_s, u"text/vtt; charset=utf-8"_s},
        }, &error);
        QVERIFY(parsed.has_value());
        QVERIFY(error.isEmpty());
        QCOMPARE(parsed->url, u"https://baander.app/api/videos/v1/subtitle-assets/x/sign?exp=5"_s);
        QCOMPARE(parsed->revision, u"rev-1"_s);
        QCOMPARE(parsed->sourceRevision, u"src-1"_s);
        QCOMPARE(parsed->format, u"vtt"_s);
        QCOMPARE(parsed->mimeType, u"text/vtt; charset=utf-8"_s);
        QCOMPARE(parsed->expiresAtMs, 100000);

        QVERIFY(!parseSubtitleAssetGrant(QJsonObject{
            {u"url"_s, u"/asset"_s}, {u"revision"_s, u"r"_s}, {u"sourceRevision"_s, u"s"_s},
            {u"format"_s, u"unknown"_s}, {u"mimeType"_s, u"x"_s},
        }, &error).has_value());
        QVERIFY(!error.isEmpty());
    }

    void signsAndReadsSidecarVttWithoutDpopCredentials()
    {
        Fixture fixture;
        fixture.server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.method == "POST"
                && request.path == QByteArrayLiteral("/api/videos/video-sidecar/subtitle-assets/x0123456789abcdef0123456789abcdef/sign")) {
                return jsonResponse(200, grant(kSidecarKey, u"vtt"_s, u"src-1"_s));
            }
            if (request.method == "GET" && request.path == QByteArrayLiteral("/api/videos/video-sidecar/subtitle-assets/x0123456789abcdef0123456789abcdef")) {
                return bytesResponse(200, QByteArrayLiteral("WEBVTT\n\n00:01.000 --> 00:02.000\nHi\n"), QByteArrayLiteral("text/vtt"));
            }
            return jsonResponse(404, QJsonObject{{u"error"_s, QJsonObject{{u"message"_s, u"not_found"_s}}}});
        });

        SubtitleAssetLoader loader(&fixture.api);
        SubtitleAssetBundle result;
        bool called = false;
        loader.load(kVideoId, kSidecarKey, u"party-1"_s, QString(), {}, [&](const SubtitleAssetBundle &bundle) {
            called = true;
            result = bundle;
        });
        QTRY_VERIFY(called);
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(result.bytes, QByteArrayLiteral("WEBVTT\n\n00:01.000 --> 00:02.000\nHi\n"));
        QCOMPARE(result.format, u"vtt"_s);
        QCOMPARE(result.revision, u"rev-1"_s);
        QCOMPARE(result.sourceRevision, u"src-1"_s);
        QVERIFY(result.fonts.isEmpty());

        const LocalHttpServer::Request signRequest = fixture.server.requests().first();
        QCOMPARE(signRequest.method, QByteArrayLiteral("POST"));
        QVERIFY(QString::fromUtf8(signRequest.target).contains(u"?party=party-1"_s));
        QVERIFY(signRequest.headers.contains("authorization"));
        QVERIFY(signRequest.headers.contains("dpop"));
        const LocalHttpServer::Request assetRequest = fixture.server.requests().last();
        QCOMPARE(assetRequest.method, QByteArrayLiteral("GET"));
        QVERIFY(!assetRequest.headers.contains("authorization"));
        QVERIFY(!assetRequest.headers.contains("dpop"));
    }

    void fetchesAuthoredAssAndFontsWithSharedSourceRevision()
    {
        Fixture fixture;
        const QString fontKey = u"f5"_s;
        fixture.server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.method == "POST" && request.path.endsWith(QByteArrayLiteral("/sign"))) {
                if (request.path.contains(QByteArrayLiteral("/subtitle-assets/f5/sign"))) {
                    return jsonResponse(200, grant(fontKey, u"font"_s, u"src-1"_s));
                }
                return jsonResponse(200, grant(kSidecarKey, u"ass"_s, u"src-1"_s));
            }
            if (request.method == "GET" && request.path.contains(QByteArrayLiteral("/subtitle-assets/f5"))) {
                return bytesResponse(200, QByteArrayLiteral("FONTBYTES"), QByteArrayLiteral("font/ttf"));
            }
            if (request.method == "GET" && request.path.contains(QByteArrayLiteral("/subtitle-assets/x0123456789abcdef0123456789abcdef"))) {
                return bytesResponse(200, QByteArrayLiteral("[Script Info]\nTitle: test\n"), QByteArrayLiteral("text/x-ssa"));
            }
            return jsonResponse(404, QJsonObject{});
        });

        SubtitleAssetLoader loader(&fixture.api);
        SubtitleAssetBundle result;
        bool called = false;
        loader.load(kVideoId, kSidecarKey, QString(), QString(), QStringList{fontKey},
                    [&](const SubtitleAssetBundle &bundle) {
            called = true;
            result = bundle;
        });
        QTRY_VERIFY(called);
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(result.format, u"ass"_s);
        QCOMPARE(result.bytes, QByteArrayLiteral("[Script Info]\nTitle: test\n"));
        QCOMPARE(result.fonts.size(), 1);
        QCOMPARE(result.fonts.first().key, fontKey);
        QCOMPARE(result.fonts.first().bytes, QByteArrayLiteral("FONTBYTES"));
        QCOMPARE(result.fonts.first().mimeType, u"font/ttf"_s);

        QStringList signedKeys;
        for (const LocalHttpServer::Request &request : fixture.server.requests()) {
            if (request.method == "POST") {
                const QString path = QString::fromUtf8(request.path);
                signedKeys.append(path.contains(u"/f5/"_s) ? u"f5"_s : kSidecarKey);

            }
        }
        QCOMPARE(signedKeys, QStringList({kSidecarKey, fontKey}));
    }

    void reportsRevisionChangeWhenGrantDoesNotMatchExpectation()
    {
        Fixture fixture;
        fixture.server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.method == "POST") {
                return jsonResponse(200, grant(kSidecarKey, u"vtt"_s, u"src-2"_s));
            }
            return jsonResponse(400, QJsonObject{});
        });
        SubtitleAssetLoader loader(&fixture.api);
        SubtitleAssetBundle result;
        bool called = false;
        loader.load(kVideoId, kSidecarKey, QString(), u"rev-old"_s, {}, [&](const SubtitleAssetBundle &bundle) {
            called = true;
            result = bundle;
        });
        QTRY_VERIFY(called);
        QVERIFY(!result.ok);
        QVERIFY(result.revisionChanged);
        QVERIFY2(result.error.contains(u"source changed"_s), qPrintable(result.error));
        QCOMPARE(fixture.server.requests().size(), 1);
        QVERIFY(fixture.server.requests().first().method == "POST");
    }

    void retriesPendingPreparationAndTimesOut()
    {
        Fixture fixture;
        int assetReads = 0;
        fixture.server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.method == "POST") {
                return jsonResponse(200, grant(kSidecarKey, u"vtt"_s, u"src-1"_s));
            }
            ++assetReads;
            if (assetReads == 1) {
                return LocalHttpServer::Response{503, {{QByteArrayLiteral("Retry-After"), QByteArrayLiteral("1")}},
                                                 QByteArrayLiteral("{\"error\":{\"message\":\"Preparing\"}}")};
            }
            return bytesResponse(200, QByteArrayLiteral("WEBVTT\n"), QByteArrayLiteral("text/vtt"));
        });
        SubtitleAssetLoader loader(&fixture.api);
        loader.setRetryPolicy(3, 5);
        SubtitleAssetBundle result;
        bool called = false;
        loader.load(kVideoId, kSidecarKey, QString(), QString(), {}, [&](const SubtitleAssetBundle &bundle) {
            called = true;
            result = bundle;
        });
        QTRY_VERIFY_WITH_TIMEOUT(called, 5000);
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(assetReads, 2);

        Fixture alwaysPending;
        alwaysPending.server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.method == "POST") {
                return jsonResponse(200, grant(kSidecarKey, u"vtt"_s, u"src-1"_s));
            }
            return LocalHttpServer::Response{503, {}, QByteArrayLiteral("{}")};
        });
        SubtitleAssetLoader retrying(&alwaysPending.api);
        retrying.setRetryPolicy(2, 2);
        SubtitleAssetBundle timedOut;
        bool timeoutCalled = false;
        retrying.load(kVideoId, kSidecarKey, QString(), QString(), {}, [&](const SubtitleAssetBundle &bundle) {
            timeoutCalled = true;
            timedOut = bundle;
        });
        QTRY_VERIFY_WITH_TIMEOUT(timeoutCalled, 5000);
        QVERIFY(!timedOut.ok);
        QVERIFY2(timedOut.error.contains(u"timed out"_s), qPrintable(timedOut.error));
    }

    void reportsMissingAndFailedSidecarAssets()
    {
        Fixture fixture;
        fixture.server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.method == "POST") {
                return jsonResponse(404, QJsonObject{{u"error"_s, QJsonObject{{u"message"_s, u"Subtitle asset is unavailable."_s}}}});
            }
            return jsonResponse(404, QJsonObject{});
        });
        SubtitleAssetLoader loader(&fixture.api);
        SubtitleAssetBundle missing;
        bool called = false;
        loader.load(kVideoId, kSidecarKey, QString(), QString(), {}, [&](const SubtitleAssetBundle &bundle) {
            called = true;
            missing = bundle;
        });
        QTRY_VERIFY(called);
        QVERIFY(!missing.ok);
        QVERIFY2(missing.error.contains(u"unavailable"_s), qPrintable(missing.error));

        Fixture failing;
        failing.server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.method == "POST") {
                return jsonResponse(200, grant(kSidecarKey, u"vtt"_s, u"src-1"_s));
            }
            return bytesResponse(500, QByteArrayLiteral("fail"), QByteArrayLiteral("text/plain"));
        });
        SubtitleAssetLoader failedLoader(&failing.api);
        SubtitleAssetBundle failed;
        bool failedCalled = false;
        failedLoader.load(kVideoId, kSidecarKey, QString(), QString(), {}, [&](const SubtitleAssetBundle &bundle) {
            failedCalled = true;
            failed = bundle;
        });
        QTRY_VERIFY(failedCalled);
        QVERIFY(!failed.ok);
        QVERIFY2(failed.error.contains(u"preparation failed"_s), qPrintable(failed.error));
    }
};

QTEST_GUILESS_MAIN(SubtitleAssetsTest)
#include "tst_subtitle_assets.moc"
