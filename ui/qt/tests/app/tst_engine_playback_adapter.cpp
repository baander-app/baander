#include "app_test_fixture.h"

#include "app/playback_adapter.h"
#include "core/api_client.h"
#include "core/file_key_store.h"
#include "core/playback_queue.h"
#include "playback/music_engine.h"
#include "playback/output_capabilities.h"
#include "playback/video_playback_engine.h"
#include "playback/video_player_session.h"

#include "../core/local_http_server.h"

#include <QDateTime>
#include <QElapsedTimer>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::app;
using namespace baander::core;
using namespace baander::playback;

namespace {

class AdapterFixture
{
public:
    QTemporaryDir directory;
    FileKeyStore keys;
    LocalHttpServer server;
    ApiClient api;
    PlaybackQueue queue;
    MusicEngine music;
    VideoPlaybackEngine video;
    VideoPlayerSession session;
    FakeMusicBackend *musicBackend = nullptr;
    FakeVideoBackend *videoBackend = nullptr;
    std::unique_ptr<EnginePlaybackAdapter> adapter;

    AdapterFixture()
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

        auto musicFake = std::make_unique<FakeMusicBackend>(180);
        musicBackend = musicFake.get();
        music.setQueue(&queue);
        music.setBackend(std::move(musicFake));
        music.setLoudnessCachePath(directory.filePath(u"loudness.json"_s));
        music.setLoudnessMeasurer(nullptr);
        music.setMpvOptionOverrides({{u"ao"_s, u"null"_s}});
        music.setApiClient(&api);

        auto videoFake = std::make_unique<FakeVideoBackend>();
        videoBackend = videoFake.get();
        video.setBackend(std::move(videoFake));
        video.setApiClient(&api);
        OutputCapabilities capabilities;
        capabilities.compositorColorManagement = true;
        capabilities.vulkan = true;
        video.setOutputCapabilities(capabilities);
        video.setMpvOptionOverrides({{u"vo"_s, u"null"_s}, {u"ao"_s, u"null"_s}});
        session.setApiClient(&api);
        session.setEngine(&video);

        server.setHandler([](const LocalHttpServer::Request &request) {
            return mediaFixtureHandler(request);
        });

        adapter = std::make_unique<EnginePlaybackAdapter>(&queue, &music, &video, &session);
    }

    PlaybackCommand command(const QString &type, const QJsonObject &payload = {}) const
    {
        PlaybackCommand command;
        command.id = u"command-"_s + type;
        command.attemptId = u"attempt-"_s + type;
        command.revision = 1;
        command.incarnationId = u"incarnation-1"_s;
        command.epoch = 1;
        command.type = type;
        command.payload = payload;
        command.expiresAt = QDateTime::currentDateTimeUtc().addSecs(60);
        return command;
    }

    PlaybackAdapterResult execute(const QString &type, const QJsonObject &payload = {})
    {
        bool done = false;
        PlaybackAdapterResult result;
        adapter->execute(command(type, payload), [&](const PlaybackAdapterResult &value) {
            result = value;
            done = true;
        });
        QElapsedTimer timer;
        timer.start();
        while (!done && timer.elapsed() < 5000) {
            QCoreApplication::processEvents(QEventLoop::AllEvents, 20);
            QTest::qWait(5);
        }
        if (!done) {
            result.ok = false;
            result.error = QStringLiteral("adapter callback timed out");
        }
        return result;
    }

    QJsonObject songPayload(const QJsonArray &queueIds, int index = 0,
                            const QString &currentId = {}) const
    {
        const QString mediaId = currentId.isEmpty()
            ? queueIds.at(index).toString() : currentId;
        return QJsonObject{
            {u"media"_s, QJsonObject{{u"kind"_s, u"song"_s}, {u"publicId"_s, mediaId}}},
            {u"queue"_s, queueIds},
            {u"currentTrackIndex"_s, index},
            {u"position"_s, 0},
            {u"desiredState"_s, u"playing"_s},
        };
    }
};

QJsonObject videoPayload()
{
    return QJsonObject{
        {u"media"_s, QJsonObject{
             {u"kind"_s, u"video"_s},
             {u"publicId"_s, u"video-movie-arrival"_s},
             {u"viewing"_s, QJsonObject{{u"titleKind"_s, u"movie"_s}, {u"titleId"_s, u"movie-arrival"_s}}},
         }},
        {u"queue"_s, QJsonArray{}},
        {u"currentTrackIndex"_s, 0},
        {u"position"_s, 0},
        {u"desiredState"_s, u"playing"_s},
        {u"title"_s, u"Arrival"_s},
    };
}

} // namespace

class EnginePlaybackAdapterTest : public QObject
{
    Q_OBJECT

private slots:
    void volumeCommandUpdatesEnginesPersistsAndObservationReportsActualVolume()
    {
        AdapterFixture fixture;
        QVERIFY(fixture.directory.isValid());

        const PlaybackObservation idle = fixture.adapter->observe();
        QCOMPARE(idle.observedState, u"stopped"_s);
        QVERIFY(idle.volume.has_value());
        QCOMPARE(*idle.volume, 1.0);

        PlaybackAdapterResult result = fixture.execute(u"volume"_s, QJsonObject{{u"volume"_s, 0.4}});
        QVERIFY2(result.ok, qPrintable(result.error));
        QVERIFY(result.observation.volume.has_value());
        QCOMPARE(*result.observation.volume, 0.4);
        QCOMPARE(fixture.music.volume(), 0.4);
        QCOMPARE(fixture.video.volume(), 0.4);
        QCOMPARE(fixture.musicBackend->volume(), 40.0);
        QCOMPARE(fixture.videoBackend->volume(), 40.0);

        result = fixture.execute(u"start"_s, fixture.songPayload({u"song-1"_s, u"song-2"_s}));
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(result.observation.observedState, u"playing"_s);
        QCOMPARE(*result.observation.volume, 0.4);
        QTRY_COMPARE(fixture.music.state(), u"playing"_s);
        QCOMPARE(fixture.musicBackend->volume(), 40.0);

        // Observation reads the engine's live volume rather than a cached command value.
        fixture.music.setVolume(0.8);
        QCOMPARE(*fixture.adapter->observe().volume, 0.8);
        QCOMPARE(fixture.musicBackend->volume(), 80.0);

        result = fixture.execute(u"volume"_s, QJsonObject{{u"volume"_s, 0.25}});
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(*result.observation.volume, 0.25);
        QCOMPARE(fixture.musicBackend->volume(), 25.0);

        // Volume survives a track change.
        fixture.music.next();
        QTRY_COMPARE(fixture.music.currentIndex(), 1);
        QTRY_COMPARE(fixture.music.state(), u"playing"_s);
        QCOMPARE(fixture.music.volume(), 0.25);
        QCOMPARE(fixture.musicBackend->volume(), 25.0);

        result = fixture.execute(u"stop"_s);
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(result.observation.observedState, u"stopped"_s);
        QVERIFY(result.observation.volume.has_value());
        QCOMPARE(*result.observation.volume, 0.25);
        QCOMPARE(fixture.music.state(), u"idle"_s);

        // Volume survives idle and applies to video playback too.
        QCOMPARE(*fixture.adapter->observe().volume, 0.25);
        result = fixture.execute(u"start"_s, videoPayload());
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(result.observation.observedState, u"playing"_s);
        QCOMPARE(*result.observation.volume, 0.25);
        QTRY_COMPARE(fixture.video.state(), u"playing"_s);
        QCOMPARE(fixture.videoBackend->volume(), 25.0);

        result = fixture.execute(u"volume"_s, QJsonObject{{u"volume"_s, 0.6}});
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(*result.observation.volume, 0.6);
        QCOMPARE(fixture.videoBackend->volume(), 60.0);
        QCOMPARE(fixture.musicBackend->volume(), 60.0);

        result = fixture.execute(u"stop"_s);
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(result.observation.observedState, u"stopped"_s);
        QVERIFY(result.observation.volume.has_value());
        QCOMPARE(*result.observation.volume, 0.6);
        QCOMPARE(fixture.video.state(), u"idle"_s);
        QCOMPARE(fixture.video.volume(), 0.6);

        // Out-of-range and non-numeric volumes are refused and leave the level unchanged.
        for (const QJsonValue &bad : {QJsonValue(-0.1), QJsonValue(1.1), QJsonValue(u"0.5"_s),
                                      QJsonValue(QJsonValue::Undefined)}) {
            QJsonObject payload;
            if (!bad.isUndefined()) payload.insert(u"volume"_s, bad);
            const PlaybackAdapterResult rejected = fixture.execute(u"volume"_s, payload);
            QVERIFY(!rejected.ok);
            QCOMPARE(rejected.rejectionReason, u"unknown"_s);
            QCOMPARE(fixture.music.volume(), 0.6);
            QCOMPARE(fixture.video.volume(), 0.6);
        }
    }

    void queueCommandAppliesEditsWithoutInterruptingPlayback()
    {
        AdapterFixture fixture;
        QVERIFY(fixture.directory.isValid());

        PlaybackAdapterResult result = fixture.execute(
            u"start"_s, fixture.songPayload({u"song-1"_s, u"song-2"_s, u"song-3"_s}, 0));
        QVERIFY2(result.ok, qPrintable(result.error));
        QTRY_COMPARE(fixture.music.state(), u"playing"_s);
        const int initialLoads = fixture.musicBackend->loadCount;
        const int initialStops = fixture.musicBackend->stopCount;
        QCOMPARE(fixture.queue.currentTrack().value(u"publicId"_s).toString(), u"song-1"_s);

        // Append.
        result = fixture.execute(u"queue"_s, fixture.songPayload(
            {u"song-1"_s, u"song-2"_s, u"song-3"_s, u"song-4"_s}, 0));
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(result.observation.observedState, u"playing"_s);
        QCOMPARE(fixture.queue.queue().size(), 4);
        QCOMPARE(fixture.queue.currentIndex(), 0);
        QCOMPARE(fixture.queue.currentTrack().value(u"publicId"_s).toString(), u"song-1"_s);
        QCOMPARE(fixture.music.currentIndex(), 0);
        QCOMPARE(fixture.music.state(), u"playing"_s);
        QCOMPARE(fixture.musicBackend->loadCount, initialLoads);
        QCOMPARE(fixture.musicBackend->stopCount, initialStops);

        // Move the current track to the middle of the queue.
        result = fixture.execute(u"queue"_s, fixture.songPayload(
            {u"song-2"_s, u"song-1"_s, u"song-3"_s, u"song-4"_s}, 1));
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(result.observation.observedState, u"playing"_s);
        QCOMPARE(fixture.queue.currentIndex(), 1);
        QCOMPARE(fixture.music.currentIndex(), 1);
        QCOMPARE(fixture.music.currentTrack().value(u"publicId"_s).toString(), u"song-1"_s);
        QCOMPARE(fixture.music.state(), u"playing"_s);
        QCOMPARE(fixture.musicBackend->loadCount, initialLoads);
        QCOMPARE(fixture.musicBackend->stopCount, initialStops);

        // Insert before the current track, then remove a different track.
        result = fixture.execute(u"queue"_s, fixture.songPayload(
            {u"song-new"_s, u"song-2"_s, u"song-1"_s, u"song-3"_s, u"song-4"_s}, 2));
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(fixture.queue.currentIndex(), 2);
        QCOMPARE(fixture.music.currentIndex(), 2);
        QVERIFY(fixture.queue.queue().first().toMap().value(u"publicId"_s).toString() == u"song-new"_s);

        result = fixture.execute(u"queue"_s, fixture.songPayload(
            {u"song-new"_s, u"song-1"_s, u"song-3"_s, u"song-4"_s}, 1));
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(fixture.queue.queue().size(), 4);
        QCOMPARE(fixture.queue.currentIndex(), 1);
        QCOMPARE(fixture.music.currentIndex(), 1);
        QCOMPARE(fixture.music.currentTrack().value(u"publicId"_s).toString(), u"song-1"_s);
        QCOMPARE(fixture.music.state(), u"playing"_s);
        QCOMPARE(fixture.musicBackend->loadCount, initialLoads);
        QCOMPARE(fixture.musicBackend->stopCount, initialStops);

        // Clearing the queue leaves the current track running until a stop arrives.
        result = fixture.execute(u"queue"_s, fixture.songPayload({}, 0, u"song-1"_s));
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(result.observation.observedState, u"playing"_s);
        QVERIFY(fixture.queue.queue().isEmpty());
        QVERIFY(!fixture.queue.hasQueue());
        QCOMPARE(fixture.queue.currentIndex(), 0);
        QCOMPARE(fixture.music.state(), u"playing"_s);
        QCOMPARE(fixture.musicBackend->loadCount, initialLoads);

        result = fixture.execute(u"stop"_s);
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(result.observation.observedState, u"stopped"_s);
        QVERIFY(fixture.queue.queue().isEmpty());
    }

    void queueCommandRejectsInvalidCursorAndMalformedQueues()
    {
        AdapterFixture fixture;
        QVERIFY(fixture.directory.isValid());
        PlaybackAdapterResult result = fixture.execute(
            u"start"_s, fixture.songPayload({u"song-1"_s, u"song-2"_s}, 0));
        QVERIFY2(result.ok, qPrintable(result.error));
        QTRY_COMPARE(fixture.music.state(), u"playing"_s);
        const QVariantList before = fixture.queue.queue();

        const QList<QPair<QJsonObject, QString>> invalid{
            {fixture.songPayload({u"song-1"_s}, 2), u"index outside queue"_s},
            {fixture.songPayload({}, 1, u"song-1"_s), u"non-zero empty queue index"_s},
            {fixture.songPayload({u"song-1"_s}, -1), u"negative index"_s},
            {QJsonObject{{u"queue"_s, QJsonArray{u"song-1"_s}}, {u"currentTrackIndex"_s, 0.5}}, u"fractional index"_s},
            {QJsonObject{{u"queue"_s, u"song-1"_s}, {u"currentTrackIndex"_s, 0}}, u"non-array queue"_s},
            {QJsonObject{{u"queue"_s, QJsonArray{1}}, {u"currentTrackIndex"_s, 0}}, u"non-string queue entry"_s},
            {QJsonObject{{u"queue"_s, QJsonArray{u""_s}}, {u"currentTrackIndex"_s, 0}}, u"empty queue entry"_s},
        };
        for (const auto &entry : invalid) {
            const PlaybackAdapterResult rejected = fixture.execute(u"queue"_s, entry.first);
            QVERIFY2(!rejected.ok, qPrintable(entry.second));
            QCOMPARE(rejected.rejectionReason, u"unknown"_s);
            QCOMPARE(fixture.queue.queue(), before);
            QCOMPARE(fixture.queue.currentIndex(), 0);
            QCOMPARE(fixture.music.currentIndex(), 0);
            QCOMPARE(fixture.music.state(), u"playing"_s);
        }

        // The cursor can select a later track when a load starts it.
        result = fixture.execute(u"start"_s, fixture.songPayload({u"song-1"_s, u"song-2"_s}, 1));
        QVERIFY2(result.ok, qPrintable(result.error));
        QTRY_COMPARE(fixture.music.currentIndex(), 1);
        QCOMPARE(fixture.queue.currentTrack().value(u"publicId"_s).toString(), u"song-2"_s);
        QCOMPARE(fixture.music.state(), u"playing"_s);
    }
};

QTEST_GUILESS_MAIN(EnginePlaybackAdapterTest)
#include "tst_engine_playback_adapter.moc"
