#include "playback/media_delivery.h"

#include "core/api_client.h"
#include "core/file_key_store.h"

#include "../core/local_http_server.h"

#include <QDateTime>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QTemporaryDir>
#include <QTest>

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

QStringList strings(const QJsonObject &object, const QString &key)
{
    QStringList values;
    for (const QJsonValue &value : object.value(key).toArray()) values.append(value.toString());
    return values;
}

} // namespace

class MediaDeliveryTest : public QObject
{
    Q_OBJECT

private slots:
    void negotiatorPostsTheRequestAndReadsTheDecision()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        FileKeyStore keys(directory.filePath(u"keys"_s));
        const auto key = keys.create(u"key-a"_s);
        QVERIFY(key != nullptr);

        LocalHttpServer server;
        server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path != "/api/stream/delivery") {
                return jsonResponse(404, QJsonObject{{u"error"_s, u"not_found"_s}});
            }
            const QJsonObject body = QJsonDocument::fromJson(request.body).object();
            return jsonResponse(200, QJsonObject{
                {u"kind"_s, u"original"_s},
                {u"url"_s, u"http://127.0.0.1/stream/video?exp=9999999999&sig=x"_s},
                {u"requestId"_s, body.value(u"requestId"_s).toString()},
            });
        });

        ApiClient api;
        api.setBaseUrl(server.baseUrl());
        api.setClientId(u"baander_tv_device_001"_s);
        api.setDpopKey(key);
        TokenPair tokens;
        tokens.accessToken = u"access"_s;
        tokens.refreshToken = u"refresh"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        api.setTokens(tokens);

        DeliveryNegotiator negotiator(&api);
        MediaDeliveryRequest request;
        request.kind = QStringLiteral("video");
        request.id = QStringLiteral("video-arrival");
        request.requestId = QStringLiteral("11111111-1111-4111-8111-111111111111");
        request.discTitle = true;

        bool done = false;
        MediaDeliveryOutcome outcome;
        negotiator.negotiate(request, DestinationCapabilities::tvBox(), [&](const MediaDeliveryOutcome &result) {
            outcome = result;
            done = true;
        });
        QTRY_VERIFY_WITH_TIMEOUT(done, 5000);
        QVERIFY2(outcome.ok, qPrintable(outcome.error));
        QCOMPARE(outcome.delivery.kind, DeliveryKind::Original);
        QCOMPARE(server.requests().size(), 1);
        const QJsonObject sent = QJsonDocument::fromJson(server.requests().first().body).object();
        QCOMPARE(sent.value(u"qualityTier"_s).toString(), u"source"_s);
        QVERIFY(strings(sent, u"videoCodecs"_s).contains(u"hevc"_s));
        QVERIFY(strings(sent, u"videoCodecs"_s).contains(u"av1"_s));
        QVERIFY(strings(sent, u"videoCodecs"_s).contains(u"vvc"_s));
        QVERIFY(strings(sent, u"audioCodecs"_s).contains(u"truehd"_s));
        QVERIFY(strings(sent, u"audioCodecs"_s).contains(u"dts"_s));
        QCOMPARE(sent.value(u"supportsHdr"_s).toBool(), true);
        QCOMPARE(sent.value(u"maxBitDepth"_s).toInt(), 10);
    }
};

QTEST_GUILESS_MAIN(MediaDeliveryTest)
#include "tst_media_delivery.moc"
