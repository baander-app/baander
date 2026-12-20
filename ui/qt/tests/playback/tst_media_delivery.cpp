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
    void tvBoxRequestListsDecodersPassthroughAndCapabilities()
    {
        const DestinationCapabilities capabilities = DestinationCapabilities::tvBox();
        MediaDeliveryRequest request;
        request.kind = QStringLiteral("video");
        request.id = QStringLiteral("video-arrival");
        request.requestId = QStringLiteral("11111111-1111-4111-8111-111111111111");
        const QJsonObject json = request.toJson(capabilities);

        QCOMPARE(json.value(u"kind"_s).toString(), u"video"_s);
        QCOMPARE(json.value(u"id"_s).toString(), u"video-arrival"_s);
        QCOMPARE(json.value(u"requestId"_s).toString(), u"11111111-1111-4111-8111-111111111111"_s);
        const QStringList videoCodecs = strings(json, u"videoCodecs"_s);
        QVERIFY(videoCodecs.contains(u"hevc"_s));
        QVERIFY(videoCodecs.contains(u"av1"_s));
        QVERIFY(videoCodecs.contains(u"vvc"_s));
        const QStringList audioCodecs = strings(json, u"audioCodecs"_s);
        QVERIFY(audioCodecs.contains(u"truehd"_s));
        QVERIFY(audioCodecs.contains(u"dts"_s));
        const QStringList passthrough = strings(json, u"passthroughAudioCodecs"_s);
        QCOMPARE(passthrough, QStringList({u"ac3"_s, u"eac3"_s, u"dts"_s, u"truehd"_s}));
        QVERIFY(strings(json, u"containers"_s).contains(u"matroska"_s));
        QVERIFY(strings(json, u"containers"_s).contains(u"mp4"_s));
        QVERIFY(strings(json, u"pixelFormats"_s).contains(u"yuv420p10le"_s));
        QCOMPARE(json.value(u"supportsHdr"_s).toBool(), true);
        QCOMPARE(json.value(u"maxBitDepth"_s).toInt(), 10);
        QCOMPARE(json.value(u"selectsTracksInFile"_s).toBool(), true);
        QCOMPARE(json.value(u"transports"_s).toArray().first().toString(), u"file"_s);
    }

    void discTitleRequestsSourceQualityTier()
    {
        MediaDeliveryRequest request;
        request.kind = QStringLiteral("video");
        request.id = QStringLiteral("video-title");
        request.requestId = QStringLiteral("11111111-1111-4111-8111-111111111111");
        request.discTitle = true;
        request.audioStreamIndex = 2;
        const QJsonObject json = request.toJson(DestinationCapabilities::tvBox());
        QCOMPARE(json.value(u"qualityTier"_s).toString(), u"source"_s);
        QCOMPARE(json.value(u"audioStreamIndex"_s).toInt(), 2);

        MediaDeliveryRequest ordinary = request;
        ordinary.discTitle = false;
        ordinary.qualityTier = QStringLiteral("1080p");
        QCOMPARE(ordinary.toJson(DestinationCapabilities::tvBox()).value(u"qualityTier"_s).toString(),
                 u"1080p"_s);
        ordinary.qualityTier.reset();
        QVERIFY(!ordinary.toJson(DestinationCapabilities::tvBox()).contains(u"qualityTier"_s));
    }

    void parsesDeliveryKindsAndSelection()
    {
        const QString requestId = u"11111111-1111-4111-8111-111111111111"_s;
        const QJsonObject original{
            {u"kind"_s, u"original"_s},
            {u"url"_s, u"https://baander.app/api/stream/video?id=abc&sig=sig&exp=100"_s},
            {u"requestId"_s, requestId},
            {u"reason"_s, QJsonValue::Null},
            {u"sourceQualityAvailable"_s, true},
            {u"selection"_s, QJsonValue::Null},
        };
        const MediaDeliveryOutcome parsed = parseMediaDeliveryJson(original, requestId);
        QVERIFY2(parsed.ok, qPrintable(parsed.error));
        QCOMPARE(parsed.delivery.kind, DeliveryKind::Original);
        QVERIFY(parsed.delivery.hasPlayableUrl());
        QCOMPARE(parsed.delivery.sourceQualityAvailable.value_or(false), true);
        QCOMPARE(parsed.delivery.urlExpiresAtMs().value_or(0), 101000);

        const QJsonObject copy{
            {u"kind"_s, u"copy"_s},
            {u"url"_s, u"https://baander.app/api/stream/copy?id=1&exp=200"_s},
            {u"requestId"_s, requestId},
            {u"jobId"_s, u"job-1"_s},
            {u"selection"_s, QJsonObject{
                 {u"container"_s, u"mp4"_s},
                 {u"transport"_s, u"hls"_s},
                 {u"videoStreamIndex"_s, 0},
                 {u"audioStreamIndex"_s, 2},
             }},
        };
        const MediaDeliveryOutcome copyOutcome = parseMediaDeliveryJson(copy, requestId);
        QVERIFY2(copyOutcome.ok, qPrintable(copyOutcome.error));
        QCOMPARE(copyOutcome.delivery.kind, DeliveryKind::Copy);
        QCOMPARE(copyOutcome.delivery.selection->transport, u"hls"_s);
        QCOMPARE(copyOutcome.delivery.selection->audioStreamIndex.value_or(-1), 2);

        const QJsonObject encoded{
            {u"kind"_s, u"encoded"_s},
            {u"url"_s, QJsonValue::Null},
            {u"requestId"_s, requestId},
            {u"jobId"_s, u"job-2"_s},
            {u"selection"_s, QJsonObject{{u"container"_s, u"mp4"_s}, {u"transport"_s, u"hls"_s}}},
        };
        const MediaDeliveryOutcome encodedOutcome = parseMediaDeliveryJson(encoded, requestId);
        QVERIFY2(encodedOutcome.ok, qPrintable(encodedOutcome.error));
        QCOMPARE(encodedOutcome.delivery.kind, DeliveryKind::Encoded);
        QVERIFY(encodedOutcome.delivery.requiresSigning());
        QVERIFY(!encodedOutcome.delivery.hasPlayableUrl());

        const QJsonObject incompatible{
            {u"kind"_s, u"incompatible"_s},
            {u"reason"_s, u"video_hdr_unsupported"_s},
            {u"requestId"_s, requestId},
        };
        const MediaDeliveryOutcome refused = parseMediaDeliveryJson(incompatible, requestId);
        QVERIFY(refused.ok);
        QCOMPARE(refused.delivery.kind, DeliveryKind::Incompatible);
        QCOMPARE(refused.delivery.reason, u"video_hdr_unsupported"_s);
    }

    void rejectsMismatchedRequestAndMissingUrl()
    {
        const QString requestId = u"11111111-1111-4111-8111-111111111111"_s;
        const QJsonObject wrongId{
            {u"kind"_s, u"original"_s},
            {u"url"_s, u"https://baander.app/stream"_s},
            {u"requestId"_s, u"22222222-2222-4222-8222-222222222222"_s},
        };
        QVERIFY(!parseMediaDeliveryJson(wrongId, requestId).ok);

        const QJsonObject noUrl{
            {u"kind"_s, u"original"_s},
            {u"requestId"_s, requestId},
        };
        QVERIFY(!parseMediaDeliveryJson(noUrl, requestId).ok);

        const QJsonObject copyWithoutSelection{
            {u"kind"_s, u"copy"_s},
            {u"url"_s, u"https://baander.app/stream"_s},
            {u"requestId"_s, requestId},
        };
        QVERIFY(!parseMediaDeliveryJson(copyWithoutSelection, requestId).ok);
    }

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
        QCOMPARE(outcome.delivery.requestId, request.requestId);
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
