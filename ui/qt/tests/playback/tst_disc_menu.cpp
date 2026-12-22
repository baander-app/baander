#include "playback/disc_menu_client.h"

#include "core/api_client.h"
#include "core/file_key_store.h"
#include "core/live_socket.h"

#include "fake_disc_menu_server.h"

#include <QDateTime>
#include <QFile>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>
#include <QUrlQuery>

#include <memory>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::playback;

namespace {

const QString kRequestId = u"0190a4e2-7c1d-7000-8000-00000000d15c"_s;
const QString kSessionId = u"0190a4e2-7c1d-7000-8000-00000000d15c"_s;
const QString kVideoId = u"0123456789abABCD_-xyz"_s;

QString queryValue(const QByteArray &target, const QString &key)
{
    const QUrl url(QStringLiteral("http://localhost") + QString::fromUtf8(target));
    return QUrlQuery(url).queryItemValue(key);
}

QJsonObject presentation(int sequence, const QString &mode, bool ready, const QJsonValue &stillSeconds = QJsonValue::Null)
{
    return QJsonObject{
        {u"sequence"_s, sequence},
        {u"mode"_s, mode},
        {u"aspect"_s, u"16:9"_s},
        {u"width"_s, 1920},
        {u"height"_s, 1080},
        {u"ready"_s, ready},
        {u"stillSeconds"_s, stillSeconds},
    };
}

QJsonObject overlay(int revision, bool popup = false, const QJsonValue &actionUrl = QJsonValue::Null)
{
    return QJsonObject{
        {u"revision"_s, revision},
        {u"presentation"_s, 1},
        {u"button"_s, 1},
        {u"buttons"_s, QJsonArray{
            QJsonObject{{u"number"_s, 1}, {u"x1"_s, 100}, {u"y1"_s, 100}, {u"x2"_s, 299}, {u"y2"_s, 199}},
            QJsonObject{{u"number"_s, 2}, {u"x1"_s, 400}, {u"y1"_s, 100}, {u"x2"_s, 599}, {u"y2"_s, 199}},
        }},
        {u"width"_s, 1920},
        {u"height"_s, 1080},
        {u"popup"_s, popup},
        {u"actionUrl"_s, actionUrl},
    };
}

QJsonObject title(int sequence, double startSeconds)
{
    return QJsonObject{
        {u"videoPublicId"_s, kVideoId},
        {u"number"_s, 2},
        {u"sequence"_s, sequence},
        {u"chapter"_s, 3},
        {u"startSeconds"_s, startSeconds},
        {u"audioStream"_s, 1},
        {u"audioLanguage"_s, u"en"_s},
        {u"subtitleStream"_s, QJsonValue::Null},
        {u"subtitleLanguage"_s, QJsonValue::Null},
    };
}

QJsonObject session(const QString &status, int revision,
                    const QJsonValue &overlayValue = QJsonValue::Null,
                    const QJsonArray &presentations = QJsonArray(),
                    const QJsonValue &titleValue = QJsonValue::Null,
                    const QJsonValue &error = QJsonValue::Null)
{
    return QJsonObject{
        {u"id"_s, kSessionId},
        {u"status"_s, status},
        {u"revision"_s, revision},
        {u"presentations"_s, presentations},
        {u"overlay"_s, overlayValue},
        {u"title"_s, titleValue},
        {u"error"_s, error},
    };
}

QByteArray readFile(const QUrl &url)
{
    QFile file(url.toLocalFile());
    if (!file.open(QIODevice::ReadOnly)) return {};
    return file.readAll();
}

struct Fixture
{
    QTemporaryDir directory;
    FileKeyStore keys;
    FakeDiscMenuServer server;
    ApiClient api;
    std::unique_ptr<LiveSocket> socket;
    DiscMenuClient client;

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
        socket = std::make_unique<LiveSocket>(&api);
        socket->setWebSocketUrl(server.webSocketUrl());
        socket->setReconnectPolicy(50, 100);
        socket->setKeepaliveInterval(100000);
        client.setApiClient(&api);
        client.setLiveSocket(socket.get());
        client.setRequestId(kRequestId);
        client.setPollIntervals(30, 5000, 30, 400);
        server.overlayBytes.insert(1, QByteArrayLiteral("png-one"));
        server.overlayBytes.insert(2, QByteArrayLiteral("png-two"));
        server.overlayBytes.insert(4, QByteArrayLiteral("png-popup"));
        server.actionBytes.insert(1, QByteArrayLiteral("png-action"));
    }

    void startSocket()
    {
        socket->start();
        QTRY_VERIFY_WITH_TIMEOUT(socket->isConnected(), 5000);
    }
};

} // namespace

class DiscMenuClientTest : public QObject
{
    Q_OBJECT

private slots:
    void newOverlayRevisionReplacesDrawnImage()
    {
        Fixture fixture;
        fixture.server.setSession(session(u"preparing"_s, 1));
        fixture.startSocket();
        fixture.client.open(u"disc-video"_s);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.client.state(), u"preparing"_s, 5000);
        QCOMPARE(fixture.server.creates.size(), 1);
        QCOMPARE(fixture.server.creates.first().body.value(u"videoPublicId"_s).toString(), u"disc-video"_s);
        QCOMPARE(fixture.server.creates.first().body.value(u"requestId"_s).toString(), kRequestId);
        QTRY_VERIFY_WITH_TIMEOUT(!fixture.server.watchMessages.isEmpty(), 5000);
        const QJsonObject watch = fixture.server.watchMessages.last();
        QCOMPARE(watch.value(u"type"_s).toString(), u"disc_menu.watch"_s);
        QCOMPARE(watch.value(u"sessionId"_s).toString(), kSessionId);
        QCOMPARE(watch.value(u"requestId"_s).toString(), kRequestId);

        fixture.server.pushSession(session(u"menu"_s, 2, overlay(1)));
        QTRY_COMPARE_WITH_TIMEOUT(fixture.client.overlayImageRevision(), 1, 5000);
        QCOMPARE(fixture.client.overlayRevision(), 1);
        QVERIFY(fixture.client.overlayVisible());
        QVERIFY(fixture.client.menuShown());
        QVERIFY(fixture.client.accepting());
        QVERIFY(fixture.client.overlayImage().isLocalFile());
        const QUrl firstUrl = fixture.client.overlayImage();
        QCOMPARE(readFile(firstUrl), QByteArrayLiteral("png-one"));
        QCOMPARE(fixture.server.overlayRequests.last().path,
                 QByteArrayLiteral("/api/disc-menus/0190a4e2-7c1d-7000-8000-00000000d15c/overlays/1"));
        QCOMPARE(queryValue(fixture.server.overlayRequests.last().target, u"requestId"_s), kRequestId);

        fixture.server.pushSession(session(u"menu"_s, 3, overlay(2)));
        QTRY_COMPARE_WITH_TIMEOUT(fixture.client.overlayImageRevision(), 2, 5000);
        QCOMPARE(fixture.client.overlayRevision(), 2);
        const QUrl secondUrl = fixture.client.overlayImage();
        QVERIFY(secondUrl != firstUrl);
        QCOMPARE(readFile(secondUrl), QByteArrayLiteral("png-two"));
        QVERIFY(!QFile::exists(firstUrl.toLocalFile()));
        QCOMPARE(queryValue(fixture.server.overlayRequests.last().target, u"requestId"_s), kRequestId);

        // An older revision that arrives late changes nothing.
        fixture.server.pushSession(session(u"menu"_s, 2, overlay(1)));
        QTest::qWait(80);
        QCOMPARE(fixture.client.revision(), 3);
        QCOMPARE(fixture.client.overlayImageRevision(), 2);
        fixture.client.close();
    }

    void menuInputRoutesArrowsAndOkOnlyWhileMenuShown()
    {
        Fixture fixture;
        fixture.server.setSession(session(u"menu"_s, 2, overlay(1)));
        fixture.startSocket();
        fixture.client.open(u"disc-video"_s);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.client.state(), u"menu"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(fixture.client.accepting(), 5000);
        QVERIFY(fixture.client.key(u"right"_s));
        QVERIFY(fixture.client.key(u"enter"_s));
        QTRY_COMPARE_WITH_TIMEOUT(fixture.server.inputs.size(), 2, 5000);
        QCOMPARE(fixture.server.inputs.at(0).body.value(u"kind"_s).toString(), u"key"_s);
        QCOMPARE(fixture.server.inputs.at(0).body.value(u"key"_s).toString(), u"right"_s);
        QCOMPARE(fixture.server.inputs.at(1).body.value(u"key"_s).toString(), u"enter"_s);
        for (const FakeDiscMenuServer::RequestRecord &input : fixture.server.inputs) {
            QCOMPARE(QString::fromUtf8(input.path), u"/api/disc-menus/"_s + kSessionId + u"/input"_s);
            QCOMPARE(queryValue(input.target, u"requestId"_s), kRequestId);
        }

        // On the title the overlay is gone and arrows belong to the player; no input is sent.
        fixture.server.pushSession(session(u"content"_s, 3, QJsonValue::Null, QJsonArray(), title(1, 912.5)));
        QTRY_COMPARE_WITH_TIMEOUT(fixture.client.state(), u"content"_s, 5000);
        QVERIFY(!fixture.client.overlayVisible());
        QVERIFY(!fixture.client.accepting());
        QVERIFY(!fixture.client.key(u"left"_s));
        QTest::qWait(60);
        QCOMPARE(fixture.server.inputs.size(), 2);

        // A Blu-ray pop-up over the title takes menu input again.
        fixture.server.pushSession(session(u"content"_s, 4, overlay(4, true), QJsonArray(), title(1, 912.5)));
        QTRY_VERIFY_WITH_TIMEOUT(fixture.client.accepting(), 5000);
        QVERIFY(fixture.client.overlayVisible());
        QVERIFY(fixture.client.key(u"down"_s));
        QTRY_COMPARE_WITH_TIMEOUT(fixture.server.inputs.size(), 3, 5000);
        QCOMPARE(fixture.server.inputs.last().body.value(u"key"_s).toString(), u"down"_s);

        // The end of the title is reported once, and a root menu call names the title and time.
        fixture.server.pushSession(session(u"content"_s, 5, QJsonValue::Null, QJsonArray(), title(1, 912.5)));
        QTRY_VERIFY_WITH_TIMEOUT(fixture.client.titlePlaying(), 5000);
        fixture.client.titleEnded();
        fixture.client.titleEnded();
        QTRY_COMPARE_WITH_TIMEOUT(fixture.server.inputs.size(), 4, 5000);
        QCOMPARE(fixture.server.inputs.last().body.value(u"kind"_s).toString(), u"ended"_s);
        QCOMPARE(fixture.server.inputs.last().body.value(u"title"_s).toInt(), 2);
        QTest::qWait(60);
        QCOMPARE(fixture.server.inputs.size(), 4);

        QSignalSpy menuSpy(&fixture.client, &DiscMenuClient::menuReappeared);
        QVERIFY(fixture.client.returnToMenu(120.5));
        QTRY_COMPARE_WITH_TIMEOUT(fixture.server.inputs.size(), 5, 5000);
        const QJsonObject menuInput = fixture.server.inputs.last().body;
        QCOMPARE(menuInput.value(u"kind"_s).toString(), u"menu"_s);
        QCOMPARE(menuInput.value(u"menu"_s).toString(), u"root"_s);
        QCOMPARE(menuInput.value(u"title"_s).toInt(), 2);
        QCOMPARE(menuInput.value(u"seconds"_s).toDouble(), 120.5);
        fixture.server.pushSession(session(u"menu"_s, 6, overlay(1)));
        QTRY_COMPARE_WITH_TIMEOUT(fixture.client.state(), u"menu"_s, 5000);
        QCOMPARE(menuSpy.size(), 1);
        QVERIFY(fixture.client.accepting());
        fixture.client.close();
    }

    void choosingTitleStartsPresentationThroughEngineSeam()
    {
        Fixture fixture;
        QList<VideoPlaybackRequest> played;
        fixture.client.setTitlePlaybackHandler([&played](const VideoPlaybackRequest &request) {
            played.append(request);
        });
        QSignalSpy titleSpy(&fixture.client, &DiscMenuClient::titleRequested);
        fixture.server.setSession(session(u"menu"_s, 2, overlay(1)));
        fixture.startSocket();
        fixture.client.open(u"disc-video"_s);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.client.state(), u"menu"_s, 5000);

        fixture.server.pushSession(session(u"content"_s, 3, QJsonValue::Null, QJsonArray(), title(1, 912.5)));
        QTRY_COMPARE_WITH_TIMEOUT(played.size(), 1, 5000);
        QCOMPARE(played.first().videoId, kVideoId);
        QCOMPARE(played.first().requestId, kRequestId);
        QVERIFY(played.first().discTitle);
        QCOMPARE(played.first().startPosition, 912.5);
        QCOMPARE(titleSpy.size(), 1);
        const QVariantMap request = titleSpy.first().first().toMap();
        QCOMPARE(request.value(u"videoId"_s).toString(), kVideoId);
        QCOMPARE(request.value(u"requestId"_s).toString(), kRequestId);
        QVERIFY(request.value(u"discTitle"_s).toBool());
        QCOMPARE(request.value(u"startPosition"_s).toDouble(), 912.5);
        QCOMPARE(request.value(u"titleNumber"_s).toInt(), 2);
        QCOMPARE(request.value(u"titleSequence"_s).toInt(), 1);
        QCOMPARE(request.value(u"audioStreamIndex"_s).toInt(), 1);
        // The disc numbers its streams itself, so they are not FFmpeg stream indexes.
        QVERIFY(!played.first().audioStreamIndex.has_value());
        QVERIFY(played.first().discTracks.has_value());
        QCOMPARE(played.first().discTracks->audioStream.value_or(-1), 1);
        QCOMPARE(played.first().discTracks->audioLanguage, u"en"_s);
        QVERIFY(!played.first().discTracks->subtitleStream.has_value());

        // Another state for the same title start does not start it again.
        fixture.server.pushSession(session(u"content"_s, 4, QJsonValue::Null, QJsonArray(), title(1, 912.5)));
        QTest::qWait(80);
        QCOMPARE(played.size(), 1);

        // Returning to the menu and choosing again starts the title anew where the disc starts it.
        fixture.server.pushSession(session(u"menu"_s, 5, overlay(1)));
        QTRY_COMPARE_WITH_TIMEOUT(fixture.client.state(), u"menu"_s, 5000);
        fixture.server.pushSession(session(u"content"_s, 6, QJsonValue::Null, QJsonArray(), title(2, 120.0)));
        QTRY_COMPARE_WITH_TIMEOUT(played.size(), 2, 5000);
        QCOMPARE(played.last().startPosition, 120.0);
        fixture.client.close();
    }

    void losingTheMenuDuringATitleIsKeptApartFromAMenuFailure()
    {
        Fixture fixture;
        fixture.server.setSession(session(u"menu"_s, 2, overlay(1)));
        fixture.startSocket();
        fixture.client.open(u"disc-video"_s);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.client.state(), u"menu"_s, 5000);
        fixture.server.pushSession(session(u"content"_s, 3, QJsonValue::Null, QJsonArray(), title(1, 0.0)));
        QTRY_VERIFY_WITH_TIMEOUT(fixture.client.titlePlaying(), 5000);
        QVERIFY(!fixture.client.lostDuringTitle());
        fixture.client.failPlayback();
        QCOMPARE(fixture.client.state(), u"failed"_s);
        QVERIFY(fixture.client.lostDuringTitle());

        fixture.server.setSession(session(u"menu"_s, 2, overlay(1)));
        fixture.client.open(u"disc-video"_s);
        QVERIFY(!fixture.client.lostDuringTitle());
        QTRY_COMPARE_WITH_TIMEOUT(fixture.client.state(), u"menu"_s, 5000);
        fixture.client.failPlayback();
        QCOMPARE(fixture.client.state(), u"failed"_s);
        QVERIFY(!fixture.client.lostDuringTitle());
    }

    void followsPresentationListAndAdvancesAfterEnded()
    {
        Fixture fixture;
        fixture.server.presentationBytes.insert(1, QByteArrayLiteral("mp4-one"));
        fixture.server.presentationBytes.insert(2, QByteArrayLiteral("mp4-two"));
        fixture.server.setSession(session(u"menu"_s, 2, QJsonValue::Null, QJsonArray{
            presentation(1, u"once"_s, true),
            presentation(2, u"loop"_s, false),
        }));
        fixture.startSocket();
        fixture.client.open(u"disc-video"_s);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.client.currentPresentationSequence(), 1, 5000);
        QCOMPARE(fixture.client.presentationMode(), u"once"_s);
        QVERIFY(!fixture.client.presentationLoop());
        QVERIFY(!fixture.client.canSkip());
        QVERIFY(fixture.client.presentationSource().isLocalFile());
        const QUrl firstUrl = fixture.client.presentationSource();
        QCOMPARE(readFile(firstUrl), QByteArrayLiteral("mp4-one"));

        fixture.client.presentationEnded(1);
        QTest::qWait(50);
        QCOMPARE(fixture.client.currentPresentationSequence(), 1);

        fixture.server.pushSession(session(u"menu"_s, 3, QJsonValue::Null, QJsonArray{
            presentation(1, u"once"_s, true),
            presentation(2, u"loop"_s, true),
        }));
        QTRY_COMPARE_WITH_TIMEOUT(fixture.client.currentPresentationSequence(), 2, 5000);
        QVERIFY(fixture.client.presentationLoop());
        QCOMPARE(fixture.client.presentationMode(), u"loop"_s);
        const QUrl secondUrl = fixture.client.presentationSource();
        QVERIFY(secondUrl != firstUrl);
        QCOMPARE(readFile(secondUrl), QByteArrayLiteral("mp4-two"));
        QVERIFY(!QFile::exists(firstUrl.toLocalFile()));
        QVERIFY(!fixture.client.canSkip());
        fixture.client.close();
    }

    void watchRefusalFallsBackToHttpReads()
    {
        Fixture fixture;
        fixture.server.rejectWatch = true;
        fixture.server.setSession(session(u"preparing"_s, 1));
        fixture.startSocket();
        fixture.client.open(u"disc-video"_s);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.client.state(), u"preparing"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(fixture.server.watchMessages.size() >= 1, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(fixture.server.shows.size() >= 1, 5000);
        QCOMPARE(queryValue(fixture.server.shows.last().target, u"requestId"_s), kRequestId);

        fixture.server.setSession(session(u"menu"_s, 2, overlay(1)));
        QTRY_COMPARE_WITH_TIMEOUT(fixture.client.overlayImageRevision(), 1, 5000);
        QVERIFY(fixture.client.accepting());
        fixture.client.close();
    }

    void closeReleasesSessionStopsWatchingAndRemovesFiles()
    {
        Fixture fixture;
        fixture.server.setSession(session(u"menu"_s, 2, overlay(1)));
        fixture.startSocket();
        fixture.client.open(u"disc-video"_s);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.client.overlayImageRevision(), 1, 5000);
        const QString overlayPath = fixture.client.overlayImage().toLocalFile();
        QVERIFY(QFile::exists(overlayPath));

        fixture.client.close();
        QTRY_COMPARE_WITH_TIMEOUT(fixture.client.state(), u"closed"_s, 5000);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.server.deletes.size(), 1, 5000);
        QCOMPARE(fixture.server.deletes.first().method, QByteArrayLiteral("DELETE"));
        QCOMPARE(QString::fromUtf8(fixture.server.deletes.first().path), u"/api/disc-menus/"_s + kSessionId);
        QCOMPARE(queryValue(fixture.server.deletes.first().target, u"requestId"_s), kRequestId);
        QTRY_VERIFY_WITH_TIMEOUT(!fixture.server.unwatchMessages.isEmpty(), 5000);
        QCOMPARE(fixture.server.unwatchMessages.last().value(u"sessionId"_s).toString(), kSessionId);
        QVERIFY(!fixture.client.overlayVisible());
        QVERIFY(!fixture.client.accepting());
        QVERIFY(fixture.client.overlayImage().isEmpty());
        QVERIFY(!QFile::exists(overlayPath));
        const int showsAfterClose = fixture.server.shows.size();
        QTest::qWait(120);
        QCOMPARE(fixture.server.shows.size(), showsAfterClose);

        // Closing is idempotent and a new opening creates a new session.
        fixture.client.close();
        QTest::qWait(30);
        QCOMPARE(fixture.server.deletes.size(), 1);
        fixture.server.setSession(session(u"preparing"_s, 1));
        fixture.client.open(u"disc-video"_s);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.client.state(), u"preparing"_s, 5000);
        QCOMPARE(fixture.server.creates.size(), 2);
        fixture.client.close();
    }

    void failedSessionAndCreateErrorsShowMessages()
    {
        Fixture fixture;
        fixture.server.createStatus = 409;
        fixture.server.createError = QJsonObject{
            {u"error"_s, QJsonObject{
                {u"message"_s, u"This video does not come from a disc backup with a menu."_s},
                {u"code"_s, 409},
                {u"details"_s, QJsonObject{{u"reason"_s, u"disc_menu_unavailable"_s}}},
            }},
        };
        fixture.startSocket();
        fixture.client.open(u"disc-video"_s);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.client.state(), u"failed"_s, 5000);
        QCOMPARE(fixture.client.errorMessage(), u"This video does not come from a disc backup with a menu."_s);
        QVERIFY(fixture.client.overlayVisible());
        QVERIFY(!fixture.client.accepting());

        Fixture second;
        second.server.setSession(session(u"menu"_s, 2, overlay(1)));
        second.startSocket();
        second.client.open(u"disc-video"_s);
        QTRY_COMPARE_WITH_TIMEOUT(second.client.state(), u"menu"_s, 5000);
        second.server.pushSession(session(u"failed"_s, 3, QJsonValue::Null, QJsonArray(), QJsonValue::Null,
                                          u"The disc menu stopped working. Close it and open it again."_s));
        QTRY_COMPARE_WITH_TIMEOUT(second.client.state(), u"failed"_s, 5000);
        QCOMPARE(second.client.errorMessage(), u"The disc menu stopped working. Close it and open it again."_s);
        QTRY_COMPARE_WITH_TIMEOUT(second.server.deletes.size(), 1, 5000);
        QVERIFY(second.client.overlayVisible());
    }

    void presentationHandlerReceivesMetadataAndSkipJumpsToLastReady()
    {
        Fixture fixture;
        fixture.server.presentationBytes.insert(1, QByteArrayLiteral("mp4-one"));
        fixture.server.presentationBytes.insert(3, QByteArrayLiteral("mp4-three"));
        struct SeenPresentation
        {
            QUrl source;
            DiscMenuPresentation presentation;
        };
        QList<SeenPresentation> seen;
        fixture.client.setPresentationHandler([&](const QUrl &source, const DiscMenuPresentation &presentation) {
            seen.append(SeenPresentation{source, presentation});
        });
        fixture.server.setSession(session(u"menu"_s, 2, QJsonValue::Null, QJsonArray{
            presentation(1, u"once"_s, true),
            presentation(2, u"loop"_s, false),
            presentation(3, u"still"_s, true, 2.5),
        }));
        fixture.startSocket();
        fixture.client.open(u"disc-video"_s);
        QTRY_COMPARE_WITH_TIMEOUT(seen.size(), 1, 5000);
        QCOMPARE(fixture.client.currentPresentationSequence(), 1);
        QCOMPARE(seen.first().presentation.sequence, 1);
        QCOMPARE(seen.first().presentation.mode, u"once"_s);
        QVERIFY(!fixture.client.presentationLoop());
        QVERIFY(QFile::exists(seen.first().source.toLocalFile()));
        QVERIFY(fixture.client.canSkip());

        const QString firstPath = seen.first().source.toLocalFile();
        QVERIFY(fixture.client.skipToMenu());
        QTRY_COMPARE_WITH_TIMEOUT(seen.size(), 2, 5000);
        QCOMPARE(fixture.client.currentPresentationSequence(), 3);
        QCOMPARE(seen.last().presentation.sequence, 3);
        QCOMPARE(seen.last().presentation.mode, u"still"_s);
        QCOMPARE(seen.last().presentation.stillSeconds.value_or(0.0), 2.5);
        QVERIFY(!fixture.client.presentationLoop());
        QVERIFY(seen.last().source != seen.first().source);
        QCOMPARE(readFile(seen.last().source), QByteArrayLiteral("mp4-three"));
        QVERIFY(!QFile::exists(firstPath));
        QVERIFY(!fixture.client.canSkip());

        // The still has no ready successor; reporting its end keeps it on screen.
        fixture.client.presentationEnded(3);
        QTest::qWait(50);
        QCOMPARE(seen.size(), 2);
        QCOMPARE(fixture.client.currentPresentationSequence(), 3);
        fixture.client.close();
        QVERIFY(fixture.client.presentationSource().isEmpty());
        QVERIFY(!QFile::exists(seen.last().source.toLocalFile()));
    }
};

QTEST_GUILESS_MAIN(DiscMenuClientTest)
#include "tst_disc_menu.moc"
