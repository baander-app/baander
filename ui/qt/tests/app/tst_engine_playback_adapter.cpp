#include "app_test_fixture.h"

#include "app/playback_adapter.h"
#include "core/api_client.h"
#include "core/file_key_store.h"
#include "core/playback_authority.h"
#include "core/playback_queue.h"
#include "core/song_lookup.h"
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
#include <QUrl>
#include <QUrlQuery>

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

/** The desktop's player: the listener uses the engines, and the session's commands reach them too. */
class LocalFixture : public AdapterFixture
{
public:
    SongLookup songs;
    PlaybackAuthority authority;

    LocalFixture()
    {
        server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/songs/") {
                QJsonArray songs;
                const QUrl url(QString::fromUtf8(request.target));
                for (const QString &id : QUrlQuery(url).queryItemValue(u"publicIds"_s).split(u',')) {
                    if (!id.startsWith(u"gone"_s)) songs.append(songJson(id, u"Title "_s + id));
                }
                return jsonResponse(200, QJsonObject{{u"data"_s, songs}});
            }
            if (request.path == "/api/movies/movie-arrival") {
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"title"_s, u"Arrival"_s}}}});
            }
            return mediaFixtureHandler(request);
        });
        songs.setApiClient(&api);
        music.setLocalPlayback(true);
        music.setAuthority(&authority);
        adapter->setLocalPlayback(true);
        adapter->setAuthority(&authority);
        adapter->setCatalog(&songs, &api);
    }

    PlaybackAdapterResult prepare(const QJsonObject &payload)
    {
        std::optional<PlaybackAdapterResult> result;
        adapter->prepare(command(u"prepare"_s, payload), [&](const PlaybackAdapterResult &value) { result = value; });
        if (!QTest::qWaitFor([&] { return result.has_value(); })) return {.ok = false, .error = u"no answer"_s};
        return *result;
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

    void aSongFromAnotherDeviceGoesOnWhereItWas()
    {
        LocalFixture fixture;
        // The session's intents reach the other device until this one has taken over.
        fixture.authority.take(PlaybackAuthority::Owner::Remote, [](const PlaybackIntent &) { return true; });
        // The same song twice, and the second one plays.
        QJsonObject payload = fixture.songPayload({u"song-1"_s, u"song-2"_s, u"song-1"_s}, 2);
        payload.insert(u"position"_s, 42);
        QVERIFY(fixture.prepare(payload).ok);
        QCOMPARE(fixture.music.state(), u"idle"_s);

        const PlaybackAdapterResult result = fixture.execute(u"start"_s, payload);
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(fixture.queue.queue().size(), 3);
        QCOMPARE(fixture.queue.currentIndex(), 2);
        QCOMPARE(fixture.queue.queue().at(1).toMap().value(u"title"_s).toString(), u"Title song-2"_s);
        QCOMPARE(fixture.musicBackend->loads.last().start, 42.0);
        QVERIFY(fixture.queue.isPlaying());

        const PlaybackContent content = fixture.adapter->content();
        QVERIFY(content.loaded && content.busy);
        QCOMPARE(content.queue, (QStringList{u"song-1"_s, u"song-2"_s, u"song-1"_s}));
        QCOMPARE(content.index, 2);

        payload.insert(u"desiredState"_s, u"paused"_s);
        QCOMPARE(fixture.execute(u"start"_s, payload).observation.observedState, u"paused"_s);
        QVERIFY(!fixture.queue.isPlaying());
    }

    void aSongSentToTheTvGoesOnWhereItWas()
    {
        AdapterFixture fixture;
        // The same song twice, and the second one plays.
        QJsonObject payload = fixture.songPayload({u"song-1"_s, u"song-2"_s, u"song-1"_s}, 2);
        payload.insert(u"position"_s, 42);
        const PlaybackAdapterResult result = fixture.execute(u"start"_s, payload);
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(result.observation.observedState, u"playing"_s);
        QCOMPARE(fixture.queue.queue().size(), 3);
        QCOMPARE(fixture.queue.currentIndex(), 2);
        QCOMPARE(fixture.musicBackend->loads.last().start, 42.0);
        QVERIFY(fixture.queue.isPlaying());

        payload.insert(u"desiredState"_s, u"paused"_s);
        QCOMPARE(fixture.execute(u"start"_s, payload).observation.observedState, u"paused"_s);
        QVERIFY(!fixture.queue.isPlaying());
    }

    void aSongOutsideTheSessionsQueuePlaysAlone_data()
    {
        QTest::addColumn<bool>("local");
        QTest::newRow("desktop") << true;
        QTest::newRow("tv") << false;
    }

    void aSongOutsideTheSessionsQueuePlaysAlone()
    {
        QFETCH(bool, local);
        LocalFixture fixture;
        fixture.adapter->setLocalPlayback(local);
        const PlaybackAdapterResult result = fixture.execute(
            u"start"_s, fixture.songPayload({u"song-1"_s, u"song-2"_s}, 1, u"song-9"_s));
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(fixture.queue.queue().size(), 1);
        QCOMPARE(fixture.music.currentTrack().value(u"publicId"_s).toString(), u"song-9"_s);
    }

    void aSubtitleChosenOnAnotherDeviceAppliesHere_data()
    {
        QTest::addColumn<bool>("local");
        QTest::newRow("desktop") << true;
        QTest::newRow("tv") << false;
    }

    void aSubtitleChosenOnAnotherDeviceAppliesHere()
    {
        QFETCH(bool, local);
        LocalFixture fixture;
        fixture.adapter->setLocalPlayback(local);
        QList<QByteArray> saved;
        fixture.server.setHandler([&saved](const LocalHttpServer::Request &request) {
            if (request.path.endsWith("/playback-information")) {
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
                    {u"audioTracks"_s, QJsonArray{}},
                    {u"subtitleTracks"_s, QJsonArray{QJsonObject{
                        {u"key"_s, u"s4"_s}, {u"sourceKind"_s, u"embedded"_s}, {u"listingRevision"_s, u"rev-1"_s},
                        {u"index"_s, 4}, {u"language"_s, u"eng"_s}, {u"title"_s, u"English"_s}, {u"codec"_s, u"subrip"_s},
                        {u"isDefault"_s, false}, {u"isForced"_s, false}, {u"isSdh"_s, false}, {u"isText"_s, true}}}},
                    {u"chapters"_s, QJsonArray{}},
                }}});
            }
            if (request.path.startsWith("/api/user/subtitle-preferences") && request.method != "GET") saved.append(request.body);
            return mediaFixtureHandler(request);
        });
        QJsonObject payload = videoPayload();
        QJsonObject media = payload.value(u"media"_s).toObject();
        media.insert(u"viewing"_s, QJsonObject{{u"titleKind"_s, u"episode"_s}, {u"titleId"_s, u"episode-1"_s}});
        payload.insert(u"media"_s, media);
        QVERIFY(fixture.execute(u"start"_s, payload).ok);
        QCOMPARE(fixture.session.selectedSubtitleKey(), u"off"_s);

        media.insert(u"selectedSubtitleKey"_s, u"s4"_s);
        media.insert(u"subtitleOffsetMs"_s, 300);
        payload.insert(u"media"_s, media);
        payload.insert(u"persistSubtitlePreference"_s, false);
        PlaybackAdapterResult result = fixture.execute(u"subtitle"_s, payload);
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(fixture.session.selectedSubtitleKey(), u"s4"_s);
        QCOMPARE(fixture.video.subtitleOffsetMs(), 300);

        // The server leaves the offset out at zero.
        media.remove(u"subtitleOffsetMs"_s);
        payload.insert(u"media"_s, media);
        QVERIFY(fixture.execute(u"subtitle"_s, payload).ok);
        QCOMPARE(fixture.video.subtitleOffsetMs(), 0);
        QVERIFY(saved.isEmpty());

        media.insert(u"selectedSubtitleKey"_s, u"s9"_s);
        payload.insert(u"media"_s, media);
        QVERIFY(!fixture.execute(u"subtitle"_s, payload).ok);
        QCOMPARE(fixture.session.selectedSubtitleKey(), u"s4"_s);

        media.insert(u"selectedSubtitleKey"_s, u"off"_s);
        payload.insert(u"media"_s, media);
        payload.remove(u"persistSubtitlePreference"_s);
        QVERIFY(fixture.execute(u"subtitle"_s, payload).ok);
        QTRY_COMPARE(saved.size(), 1);
    }

    void aSongTheLibraryLacksIsRefusedBeforeAnythingStops()
    {
        LocalFixture fixture;
        QVERIFY(fixture.queue.startPlaylist(u"p"_s, u"Mine"_s, {QVariantMap{{u"publicId"_s, u"song-9"_s}}}, 0));
        QTRY_COMPARE(fixture.music.state(), u"playing"_s);

        const PlaybackAdapterResult refused = fixture.prepare(fixture.songPayload({u"gone-1"_s, u"song-2"_s}));
        QVERIFY(!refused.ok);
        QCOMPARE(refused.rejectionReason, u"media_unavailable"_s);
        QVERIFY(fixture.prepare(fixture.songPayload({u"song-2"_s, u"gone-1"_s})).ok);
        QCOMPARE(fixture.music.state(), u"playing"_s);
        QCOMPARE(fixture.queue.sourceTitle(), u"Mine"_s);
    }

    void playbackThatMovesAwayIsPausedAndItsQueueStays()
    {
        LocalFixture fixture;
        QVERIFY(fixture.queue.startPlaylist(u"p"_s, u"Mine"_s, {QVariantMap{{u"publicId"_s, u"song-1"_s}}}, 0));
        QTRY_COMPARE(fixture.music.state(), u"playing"_s);

        PlaybackAdapterResult result;
        fixture.adapter->quiesce([&](const PlaybackAdapterResult &value) { result = value; });
        QCOMPARE(result.observation.observedState, u"paused"_s);
        QVERIFY(fixture.adapter->content().loaded);

        fixture.adapter->stop([&](const PlaybackAdapterResult &value) { result = value; });
        QCOMPARE(result.observation.observedState, u"stopped"_s);
        QCOMPARE(fixture.queue.queue().size(), 1);
        const PlaybackContent content = fixture.adapter->content();
        QVERIFY(!content.loaded && !content.busy);
        QCOMPARE(content.media.value(u"publicId"_s).toString(), u"song-1"_s);
    }

    void aRadioStreamHasNoContentForOtherDevices()
    {
        LocalFixture fixture;
        QVERIFY(fixture.music.playRadioStream(u"https://radio.baander.app/stream"_s, u"Radio"_s, u"station-1"_s));
        const PlaybackContent content = fixture.adapter->content();
        QVERIFY(content.busy && !content.loaded);
        QVERIFY(content.media.isEmpty());
        QCOMPARE(fixture.adapter->observe().observedState, u"stopped"_s);
    }

    void aVideoFromAnotherDeviceIsNamedAndKeepsTheMusicQueue()
    {
        LocalFixture fixture;
        QVERIFY(fixture.queue.startPlaylist(u"p"_s, u"Mine"_s, {QVariantMap{{u"publicId"_s, u"song-1"_s}}}, 0));
        QJsonObject payload = videoPayload();
        payload.remove(u"title"_s);
        payload.insert(u"position"_s, 600);
        const PlaybackAdapterResult result = fixture.execute(u"start"_s, payload);
        QVERIFY2(result.ok, qPrintable(result.error));
        QCOMPARE(fixture.video.title(), u"Arrival"_s);
        QCOMPARE(fixture.queue.queue().size(), 1);
        QCOMPARE(fixture.music.state(), u"idle"_s);

        const QJsonObject media = fixture.adapter->content().media;
        QCOMPARE(media.value(u"publicId"_s).toString(), u"video-movie-arrival"_s);
        QCOMPARE(media.value(u"viewing"_s).toObject(),
                 (QJsonObject{{u"titleKind"_s, u"movie"_s}, {u"titleId"_s, u"movie-arrival"_s}}));
        QCOMPARE(media.value(u"selectedSubtitleKey"_s).toString(), u"off"_s);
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
