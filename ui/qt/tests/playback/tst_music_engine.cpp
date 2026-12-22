#include "playback/music_engine.h"

#include "music_fixture.h"

#include <QDateTime>
#include <QFile>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QMutex>
#include <QSignalSpy>
#include <QTest>
#include <QThread>
#include <QUrl>
#include <QUrlQuery>
#include <QWaitCondition>

#include <cmath>
#include <memory>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::playback;

namespace {

class ControllableMeasurer : public LoudnessMeasurer
{
public:
    LoudnessMeasurement measure(const QString &url) override
    {
        QMutexLocker locker(&mutex);
        measuredUrl = url;
        thread = QThread::currentThread();
        started = true;
        condition.wakeAll();
        while (!released) condition.wait(&mutex);
        LoudnessMeasurement measurement;
        measurement.valid = true;
        measurement.integratedLufs = -8.0;
        measurement.samplePeakDbfs = -1.0;
        measurement.truePeakDbtp = -0.8;
        measurement.sampleRate = 48000;
        measurement.channels = 2;
        measurement.sampleFormat = QStringLiteral("s16");
        return measurement;
    }

    void waitUntilStarted()
    {
        QMutexLocker locker(&mutex);
        while (!started) condition.wait(&mutex, 5000);
    }

    void release()
    {
        QMutexLocker locker(&mutex);
        released = true;
        condition.wakeAll();
    }

    QMutex mutex;
    QWaitCondition condition;
    bool started = false;
    bool released = false;
    QString measuredUrl;
    QThread *thread = nullptr;
};

MusicAudioPreferences transparentPreferences()
{
    MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
    preferences.eqEnabled = false;
    preferences.normalizationEnabled = false;
    preferences.masterGain = 0;
    return preferences;
}

} // namespace

class MusicEngineTest : public QObject
{
    Q_OBJECT

private slots:
    void insertAfterCurrentAndAddToQueueEditTheQueueInPlace()
    {
        MusicFixture fixture;
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.queue.currentIndex(), 0);

        const QVariantMap inserted{{u"publicId"_s, u"song-3"_s}, {u"title"_s, u"Three"_s}};
        QVERIFY(fixture.engine.insertAfterCurrent({inserted}));
        QCOMPARE(fixture.queue.queue().size(), 3);
        QCOMPARE(fixture.queue.currentIndex(), 0);
        QCOMPARE(fixture.queue.queue().at(1).toMap().value(u"publicId"_s).toString(), u"song-3"_s);
        QCOMPARE(fixture.queue.queue().at(2).toMap().value(u"publicId"_s).toString(), u"song-2"_s);
        QCOMPARE(fixture.queue.currentTrack().value(u"publicId"_s).toString(), u"song-1"_s);
        QCOMPARE(fixture.engine.state(), u"playing"_s);

        const QVariantMap duplicate{{u"publicId"_s, u"song-2"_s}, {u"title"_s, u"Two"_s}};
        const QVariantMap appended{{u"publicId"_s, u"song-4"_s}, {u"title"_s, u"Four"_s}};
        QVERIFY(fixture.engine.addToQueue({duplicate, appended}));
        QCOMPARE(fixture.queue.queue().size(), 4);
        QCOMPARE(fixture.queue.queue().at(3).toMap().value(u"publicId"_s).toString(), u"song-4"_s);
        QCOMPARE(fixture.queue.currentIndex(), 0);
        QVERIFY(fixture.engine.addToQueue({duplicate, appended}));
        QCOMPARE(fixture.queue.queue().size(), 4);

        MusicFixture empty;
        QVERIFY(empty.engine.insertAfterCurrent({inserted}));
        QCOMPARE(empty.queue.queue().size(), 1);
        QCOMPARE(empty.queue.currentIndex(), 0);
        QCOMPARE(empty.queue.currentTrack().value(u"publicId"_s).toString(), u"song-3"_s);
    }

    void processedAndBitPerfectIndicatorFollowSettingsAndFormats()
    {
        MusicFixture fixture;
        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        preferences.eqEnabled = true;
        preferences.bands[0].gain = 4;
        fixture.engine.setAudioPreferences(preferences);
        fixture.mainBackend->setAudioFormat(u"s16"_s);
        QVERIFY(fixture.queue.startPlaylist(u"playlist-1"_s, u"Mix"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.engine.outputMode(), u"processed"_s);
        QVERIFY(!fixture.engine.bitPerfect());
        QVERIFY(fixture.engine.filterGraph().contains(u"biquad="_s));
        QCOMPARE(fixture.mainBackend->initializedOptions.value(u"audio-exclusive"_s), u"no"_s);
        QVERIFY(!fixture.mainBackend->initializedOptions.contains(u"audio-spdif"_s));
        QVERIFY(fixture.mainBackend->initializedOptions.value(u"af"_s).contains(u"biquad="_s));

        // Turning equalizer, normalisation and crossfade off switches to the exclusive
        // bit-perfect path once the output format matches the source.
        fixture.engine.setPlayerPreferences(PlayerPreferences::defaults());
        fixture.engine.setAudioPreferences(transparentPreferences());
        QCOMPARE(fixture.engine.outputMode(), u"bit-perfect"_s);
        QVERIFY(fixture.engine.bitPerfect());
        QVERIFY(fixture.engine.filterGraph().isEmpty());
        auto hasWrite = [](const FakeMusicBackend *backend, const QString &name, const QString &value) {
            for (const auto &write : backend->propertyWrites) {
                if (write.first == name && write.second == value) return true;
            }
            return false;
        };
        QVERIFY(hasWrite(fixture.mainBackend, u"audio-exclusive"_s, u"yes"_s));
        QVERIFY(hasWrite(fixture.mainBackend, u"af"_s, QString()));

        fixture.mainBackend->setAudioFormat(u"s16"_s, 48000, 2, u"s16"_s, 44100, 2);
        QCOMPARE(fixture.engine.outputMode(), u"processed"_s);
        fixture.mainBackend->setAudioFormat(u"s16"_s, 48000, 2, u"s16"_s, 48000, 2);
        QCOMPARE(fixture.engine.outputMode(), u"bit-perfect"_s);
        fixture.mainBackend->setVolume(90);
        QCOMPARE(fixture.engine.outputMode(), u"processed"_s);
        fixture.mainBackend->setVolume(100);
        QCOMPARE(fixture.engine.outputMode(), u"bit-perfect"_s);
        fixture.engine.stop();
    }

    void customDspStagesStayProcessedAndLoudnessContourTracksVolume()
    {
        MusicFixture fixture;
        MusicAudioPreferences preferences = transparentPreferences();
        preferences.compressionEnabled = true;
        preferences.compressorThreshold = -18;
        preferences.compressorRatio = 4;
        preferences.stereoEnabled = true;
        preferences.stereoWidth = 1.5;
        preferences.crossfeedEnabled = true;
        preferences.crossfeedPreset = u"heavy"_s;
        preferences.masterGain = 1.5;
        preferences.chainOrder = {u"compressor"_s, u"stereo"_s, u"crossfeed"_s,
                                  u"eq"_s, u"masterGain"_s, u"loudness"_s};
        fixture.engine.setAudioPreferences(preferences);
        fixture.mainBackend->setAudioFormat(u"s16"_s);
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.engine.outputMode(), u"processed"_s);
        QVERIFY(!fixture.engine.bitPerfect());
        const QString graph = fixture.engine.filterGraph();
        QVERIFY(graph.contains(u"acompressor="_s));
        QVERIFY(graph.contains(u"pan=stereo"_s));
        QVERIFY(graph.contains(u"volume=1.18850222744"_s));
        QVERIFY(fixture.engine.audioPreferences().chainOrder.first() == u"compressor"_s);
        QCOMPARE(fixture.engine.unavailableSettings(), QStringList());

        MusicAudioPreferences contour = transparentPreferences();
        contour.loudnessContourEnabled = true;
        fixture.engine.setAudioPreferences(contour);
        QVERIFY(fixture.engine.filterGraph().contains(u"volume=1"_s));
        fixture.engine.setVolume(0.2);
        QVERIFY(fixture.engine.filterGraph().contains(u"volume=1.3"_s));
        bool loudnessCommand = false;
        for (const QStringList &command : fixture.mainBackend->afCommands()) {
            if (command.size() >= 5 && command.at(2) == u"volume"_s
                && command.at(4) == u"Parsed_volume_0"_s
                && std::abs(command.at(3).toDouble() - 1.3) < 1e-6) {
                loudnessCommand = true;
            }
        }
        QVERIFY(loudnessCommand);
        fixture.engine.setVolume(1.0);
        fixture.engine.setAudioPreferences(transparentPreferences());
        QTRY_COMPARE(fixture.engine.outputMode(), u"bit-perfect"_s);
        QVERIFY(fixture.engine.filterGraph().isEmpty());
        fixture.engine.stop();
    }

    void playsRadioStreamDirectlyWithoutClearingTheQueue()
    {
        MusicFixture fixture;
        QVERIFY(fixture.queue.startPlaylist(u"playlist-1"_s, u"Mix"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        const int loadsBefore = fixture.mainBackend->loads.size();
        QVERIFY(fixture.engine.playRadioStream(u"https://radio.baander.app/stream"_s,
                                               u"Radio One"_s, u"station-1"_s));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.mainBackend->loads.size(), loadsBefore + 1);
        QCOMPARE(fixture.mainBackend->loads.last().url, u"https://radio.baander.app/stream"_s);
        QVERIFY(fixture.engine.isRadioActive());
        QCOMPARE(fixture.engine.radioStationId(), u"station-1"_s);
        QCOMPARE(fixture.engine.currentTrack().value(QStringLiteral("title")).toString(), u"Radio One"_s);
        QVERIFY(fixture.engine.currentTrack().value(QStringLiteral("isRadio")).toBool());
        QCOMPARE(fixture.engine.currentIndex(), -1);
        QVERIFY(fixture.queue.hasQueue());
        QVERIFY(!fixture.queue.isPlaying());

        fixture.engine.pause();
        QCOMPARE(fixture.engine.state(), u"paused"_s);
        fixture.engine.resume();
        QCOMPARE(fixture.engine.state(), u"playing"_s);
        fixture.engine.next();
        QCOMPARE(fixture.queue.currentIndex(), 0);
        fixture.engine.stopRadioStream();
        QCOMPARE(fixture.engine.state(), u"idle"_s);
        QVERIFY(!fixture.engine.isRadioActive());
        QVERIFY(fixture.queue.hasQueue());
    }

    void queuesTracksIntoMpvPlaylistWithPrefetchAndAdvancesTheQueue()
    {
        MusicFixture fixture;
        fixture.engine.setAudioPreferences(transparentPreferences());
        QVERIFY(fixture.queue.startPlaylist(u"album-1"_s, u"Album"_s, fixture.threeTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QTRY_COMPARE(fixture.mainBackend->playlistUrls().size(), 3);
        QCOMPARE(fixture.mainBackend->loads.size(), 1);
        QVERIFY(fixture.mainBackend->loads.first().url.contains(u"id=song-1"_s));
        QVERIFY(fixture.mainBackend->playlistUrls().at(1).contains(u"id=song-2"_s));
        QVERIFY(fixture.mainBackend->playlistUrls().at(2).contains(u"id=song-3"_s));
        QVERIFY(fixture.mainBackend->initializedOptions.value(u"prefetch-playlist"_s) == u"yes"_s);
        QVERIFY(fixture.mainBackend->initializedOptions.value(u"gapless-audio"_s) == u"weak"_s
                || fixture.mainBackend->initializedOptions.value(u"gapless-audio"_s) == u"yes"_s);
        int appendCommands = 0;
        for (const QStringList &command : fixture.mainBackend->commands) {
            if (command.size() >= 5 && command.at(0) == u"loadfile"_s && command.at(2) == u"append-play"_s) {
                ++appendCommands;
                QCOMPARE(command.at(3), u"-1"_s);
                QCOMPARE(command.at(4), u"start=0.000"_s);
            }
        }
        QCOMPARE(appendCommands, 2);

        fixture.mainBackend->emitAdvance(180);
        QCOMPARE(fixture.queue.currentIndex(), 1);
        QCOMPARE(fixture.engine.currentIndex(), 1);
        QCOMPARE(fixture.engine.currentTrack().value(u"title"_s).toString(), u"Two"_s);
        fixture.mainBackend->emitAdvance(200);
        QCOMPARE(fixture.queue.currentIndex(), 2);
        QCOMPARE(fixture.engine.currentIndex(), 2);
        QSignalSpy finishedSpy(&fixture.engine, &MusicEngine::playbackFinished);
        fixture.mainBackend->emitFinished();
        QTRY_COMPARE(fixture.engine.state(), u"idle"_s);
        QCOMPARE(finishedSpy.count(), 1);
        QVERIFY(!fixture.queue.isPlaying());
    }

    void unmeasuredTrackStartsAtZeroDbThenAppliesMeasuredGainInWorkerThread()
    {
        MusicFixture fixture;
        auto measurer = std::make_shared<ControllableMeasurer>();
        fixture.engine.setLoudnessMeasurer(measurer);
        MusicAudioPreferences preferences = transparentPreferences();
        preferences.normalizationEnabled = true;
        preferences.targetLufs = -14;
        fixture.engine.setAudioPreferences(preferences);
        fixture.mainBackend->setAudioFormat(u"s16"_s);

        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.engine.normalizationGainDb(), 0.0);
        QVERIFY(fixture.engine.filterGraph().contains(u"volume=1"_s));
        QVERIFY(fixture.engine.filterGraph().contains(u"alimiter="_s));

        measurer->waitUntilStarted();
        QVERIFY(measurer->thread != QThread::currentThread());
        QVERIFY(measurer->measuredUrl.contains(u"id=song-1"_s));
        QSignalSpy measuredSpy(&fixture.engine, &MusicEngine::loudnessMeasured);
        measurer->release();
        QTRY_VERIFY(measuredSpy.count() >= 1);
        QTRY_VERIFY(std::abs(fixture.engine.normalizationGainDb() + 6.0) < 0.05);
        QVERIFY(fixture.engine.filterGraph().contains(u"volume=0.501187"_s));

        bool volumeCommand = false;
        for (const QStringList &command : fixture.mainBackend->afCommands()) {
            if (command.size() >= 5 && command.at(2) == u"volume"_s && command.at(4) == u"Parsed_volume_0"_s) {
                QVERIFY(std::abs(command.at(3).toDouble() - std::pow(10.0, -6.0 / 20.0)) < 0.001);
                volumeCommand = true;
            }
        }
        QVERIFY2(volumeCommand, "normalization gain was not pushed to the live volume filter");
        QVERIFY(QFile::exists(fixture.directory.filePath(u"loudness.json"_s)));
        fixture.engine.stop();
    }

    void usesCachedMeasurementWithoutStartingTheWorkerAgain()
    {
        MusicFixture fixture;
        auto measurer = std::make_shared<ControllableMeasurer>();
        fixture.engine.setLoudnessMeasurer(measurer);
        MusicAudioPreferences preferences = transparentPreferences();
        preferences.normalizationEnabled = true;
        preferences.targetLufs = -14;
        fixture.engine.setAudioPreferences(preferences);
        fixture.mainBackend->setAudioFormat(u"s16"_s);
        const QVariantList singleTrack{fixture.twoTracks().first()};
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, singleTrack));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        measurer->waitUntilStarted();
        measurer->release();
        QTRY_VERIFY(std::abs(fixture.engine.normalizationGainDb() + 6.0) < 0.05);
        fixture.engine.stop();

        auto secondMeasurer = std::make_shared<ControllableMeasurer>();
        fixture.engine.setLoudnessMeasurer(secondMeasurer);
        fixture.queue.clear();
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, singleTrack));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QTRY_VERIFY(std::abs(fixture.engine.normalizationGainDb() + 6.0) < 0.05);
        QVERIFY(!secondMeasurer->started);
        fixture.engine.stop();
    }

    void fiveSecondCrossfadeStartsSecondHandleAndRampsBothVolumes()
    {
        MusicFixture fixture(true);
        QDateTime now = QDateTime::fromMSecsSinceEpoch(10000);
        fixture.engine.setClock([&now] { return now; });
        MusicAudioPreferences audio = transparentPreferences();
        fixture.engine.setAudioPreferences(audio);
        PlayerPreferences player = PlayerPreferences::defaults();
        player.crossfadeEnabled = true;
        player.crossfadeDuration = 5.0;
        fixture.engine.setPlayerPreferences(player);
        fixture.mainBackend->setAudioFormat(u"s16"_s);

        QSignalSpy readySpy(&fixture.engine, &MusicEngine::trackReady);
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        const auto nextReady = [&readySpy] {
            for (const QList<QVariant> &args : readySpy) {
                if (args.value(0).toString() == u"song-2"_s) return true;
            }
            return false;
        };
        QTRY_VERIFY_WITH_TIMEOUT(nextReady(), 5000);
        fixture.mainBackend->emitDuration(10.0);
        fixture.mainBackend->emitPosition(4.9);
        QVERIFY(!fixture.engine.crossfadeActive());
        fixture.mainBackend->emitPosition(5.0);
        QVERIFY(fixture.engine.crossfadeActive());
        QCOMPARE(fixture.secondaryBackend->loads.size(), 1);
        QVERIFY(fixture.secondaryBackend->loads.first().url.contains(u"id=song-2"_s));
        QCOMPARE(fixture.mainBackend->volumeHistory().last(), 100.0);
        QCOMPARE(fixture.secondaryBackend->volumeHistory().last(), 0.0);

        now = now.addMSecs(2500);
        fixture.engine.tickCrossfade();
        QVERIFY(std::abs(fixture.mainBackend->volumeHistory().last() - 50.0) < 0.01);
        QVERIFY(std::abs(fixture.secondaryBackend->volumeHistory().last() - 50.0) < 0.01);

        now = now.addMSecs(2500);
        fixture.engine.tickCrossfade();
        QVERIFY(!fixture.engine.crossfadeActive());
        QCOMPARE(fixture.engine.currentIndex(), 1);
        QCOMPARE(fixture.queue.currentIndex(), 1);
        QVERIFY(fixture.mainBackend->stopCount >= 1);
        QCOMPARE(fixture.mainBackend->volumeHistory().last(), 100.0);
        QCOMPARE(fixture.secondaryBackend->volumeHistory().last(), 100.0);
        QCOMPARE(fixture.engine.state(), u"playing"_s);
        fixture.engine.stop();
    }

    void queueEditsDuringACrossfadeKeepOrReplaceItsTrack()
    {
        MusicFixture fixture(true);
        QDateTime now = QDateTime::fromMSecsSinceEpoch(10000);
        fixture.engine.setClock([&now] { return now; });
        PlayerPreferences player = PlayerPreferences::defaults();
        player.crossfadeEnabled = true;
        player.crossfadeDuration = 5.0;
        fixture.engine.setPlayerPreferences(player);
        const auto fadingIn = [&fixture] { return QUrlQuery(QUrl(fixture.secondaryBackend->loadedUrl)).queryItemValue(u"id"_s); };

        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.threeTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.mainBackend->emitDuration(10.0);
        fixture.mainBackend->emitPosition(5.0);
        QTRY_VERIFY(fixture.engine.crossfadeActive());
        QCOMPARE(fadingIn(), u"song-2"_s);

        // The track that fades in leaves the queue, so the one behind it takes its place.
        QVERIFY(fixture.engine.removeFromQueue(1));
        QVERIFY(!fixture.engine.crossfadeActive());
        QCOMPARE(fixture.mainBackend->volume(), 100.0);
        fixture.mainBackend->emitPosition(5.1);
        QTRY_VERIFY(fixture.engine.crossfadeActive());
        QCOMPARE(fadingIn(), u"song-3"_s);

        // A track placed at the front moves both, and the fade goes on.
        QVERIFY(fixture.engine.applyQueueEdit(
            {musicTrack(u"song-4"_s, u"Four"_s), musicTrack(u"song-1"_s, u"One"_s), musicTrack(u"song-3"_s, u"Three"_s)}, 1));
        QVERIFY(fixture.engine.crossfadeActive());
        now = now.addMSecs(5000);
        fixture.engine.tickCrossfade();
        QCOMPARE(fixture.queue.currentIndex(), 2);
        QCOMPARE(fixture.engine.currentTrack().value(u"publicId"_s).toString(), u"song-3"_s);
        fixture.engine.stop();
    }

    void aDraftIsHeardWithoutARequest()
    {
        MusicFixture fixture;
        QTRY_VERIFY(fixture.server.http.requests().size() >= 2);
        fixture.engine.setAudioPreferences(transparentPreferences());
        fixture.mainBackend->setAudioFormat(u"s16"_s);
        QVERIFY(fixture.queue.startPlaylist(u"playlist-1"_s, u"Mix"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.engine.outputMode(), u"bit-perfect"_s);
        QVERIFY(fixture.engine.bitPerfect());
        QVERIFY(fixture.engine.filterGraph().isEmpty());

        QJsonObject payload = transparentPreferences().toPayload();
        payload.insert(u"enabled"_s, true);
        payload.insert(u"eqMode"_s, u"graphic"_s);
        QJsonArray bands;
        for (int i = 0; i < 10; ++i) {
            bands.append(QJsonObject{{u"gain"_s, i == 0 ? 4 : 0}, {u"q"_s, 0.7}});
        }
        payload.insert(u"bands"_s, bands);
        payload.insert(u"normalizationEnabled"_s, true);
        payload.insert(u"targetLufs"_s, -16);
        const QVariantMap map = payload.toVariantMap();

        const auto audioPreferenceRequests = [&fixture] {
            int count = 0;
            for (const LocalHttpServer::Request &request : fixture.server.http.requests()) {
                if (request.path == QByteArrayLiteral("/api/user/audio-preferences/")) ++count;
            }
            return count;
        };
        const int audioRequestsBefore = audioPreferenceRequests();
        QSignalSpy changedSpy(&fixture.engine, &MusicEngine::preferencesChanged);
        fixture.engine.audioSettings()->setDraft(map, 0);
        QCOMPARE(changedSpy.count(), 1);
        QVERIFY(fixture.engine.audioPreferences().eqEnabled);
        QCOMPARE(fixture.engine.audioPreferences().bands.first().gain, 4.0);
        QVERIFY(fixture.engine.audioPreferences().normalizationEnabled);
        QCOMPARE(fixture.engine.audioPreferences().targetLufs, -16.0);
        QVERIFY(fixture.engine.filterGraph().contains(u"biquad="_s));
        QCOMPARE(fixture.engine.outputMode(), u"processed"_s);
        QVERIFY(!fixture.engine.bitPerfect());
        QCOMPARE(audioPreferenceRequests(), audioRequestsBefore);

        fixture.engine.audioSettings()->setDraft({}, 0);
        QCOMPARE(fixture.engine.audioPreferences().bands.first().gain, 4.0);
        QCOMPARE(fixture.engine.audioPreferences().targetLufs, -16.0);
        QCOMPARE(audioPreferenceRequests(), audioRequestsBefore);
        fixture.engine.stop();
    }

    void anEditedBandReachesTheRunningFilterAsCommands()
    {
        MusicFixture fixture;
        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        fixture.engine.setAudioPreferences(preferences);
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        const qsizetype commandsBefore = fixture.mainBackend->afCommands().size();
        fixture.mainBackend->propertyWrites.clear();

        preferences.bands[5].gain = 6;
        fixture.engine.setAudioPreferences(preferences);

        // The preamp is stage 0, so band 5 is stage 6.
        const QList<QStringList> commands = fixture.mainBackend->afCommands().mid(commandsBefore);
        QVERIFY(!commands.isEmpty());
        QStringList keys;
        for (const QStringList &command : commands) {
            QCOMPARE(command.at(1), u"baander"_s);
            QCOMPARE(command.at(4), u"Parsed_biquad_6"_s);
            keys.append(command.at(2));
        }
        QVERIFY(keys.contains(u"b0"_s));
        QCOMPARE(QSet<QString>(keys.cbegin(), keys.cend()).size(), keys.size());
        QVERIFY(std::ranges::none_of(fixture.mainBackend->propertyWrites,
                                     [](const auto &write) { return write.first == u"af"_s; }));

        // mpv builds a new graph from the property for a seek.
        fixture.engine.seek(12);
        const auto held = [&fixture] { return fixture.mainBackend->properties.value(u"af"_s).toString(); };
        const auto wanted = [&fixture] { return u"@baander:lavfi=[%1]"_s.arg(fixture.engine.filterGraph()); };
        QCOMPARE(held(), wanted());
        preferences.bands[5].gain = 3;
        fixture.engine.setAudioPreferences(preferences);
        QVERIFY(held() != wanted());

        // It also does for the next track, which has started by then: commands bring it up to date.
        const qsizetype edits = fixture.mainBackend->afCommands().size();
        const QList<QStringList> lastEdit = fixture.mainBackend->afCommands().sliced(commandsBefore + commands.size());
        fixture.mainBackend->propertyWrites.clear();
        fixture.mainBackend->emitAdvance(180);
        QCOMPARE(fixture.engine.currentIndex(), 1);
        QCOMPARE(fixture.mainBackend->afCommands().sliced(edits), lastEdit);
        QVERIFY(std::ranges::none_of(fixture.mainBackend->propertyWrites,
                                     [](const auto &write) { return write.first == u"af"_s; }));
        fixture.engine.stop();
    }

    void anEditTheRunningFilterRefusesReplacesIt()
    {
        MusicFixture fixture;
        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        fixture.engine.setAudioPreferences(preferences);
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);

        fixture.mainBackend->commandsSucceed = false;
        preferences.bands[5].gain = 6;
        fixture.engine.setAudioPreferences(preferences);
        QCOMPARE(fixture.mainBackend->properties.value(u"af"_s).toString(),
                 u"@baander:lavfi=[%1]"_s.arg(fixture.engine.filterGraph()));
        fixture.engine.stop();
    }

    void aDraftOutlastsAReloadOfTheSavedPreferences()
    {
        MusicFixture fixture;
        double savedGain = -1;
        int savedVersion = 5;
        fixture.server.http.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path != "/api/user/audio-preferences/") return noContent();
            MusicAudioPreferences saved = transparentPreferences();
            saved.masterGain = savedGain;
            return jsonResponse(200, {{u"data"_s, QJsonObject{{u"payload"_s, saved.toPayload()}, {u"version"_s, savedVersion}}}});
        });
        AudioSettings &settings = *fixture.engine.audioSettings();
        QSignalSpy loaded(&fixture.engine, &MusicEngine::preferencesLoaded);
        QTRY_VERIFY(loaded.count() >= 1);
        fixture.engine.refreshPreferences();
        QTRY_COMPARE(settings.savedVersion(), 5);
        QCOMPARE(fixture.engine.audioPreferences().masterGain, -1.0);

        QVariantMap edited = settings.saved();
        edited.insert(u"masterGain"_s, -7);
        settings.setDraft(edited, settings.savedVersion());
        QCOMPARE(fixture.engine.audioPreferences().masterGain, -7.0);

        savedGain = 3;
        savedVersion = 6;
        fixture.engine.refreshPreferences();
        QTRY_COMPARE(settings.savedVersion(), 6);
        QCOMPARE(fixture.engine.audioPreferences().masterGain, -7.0);
        QCOMPARE(settings.draftVersion(), 5);

        settings.discardDraft();
        QCOMPARE(fixture.engine.audioPreferences().masterGain, 3.0);
    }

    void theAnalysisJoinsAndLeavesTheFiltersWithoutTouchingTheEqualizer()
    {
        MusicFixture fixture;
        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        fixture.engine.setAudioPreferences(preferences);
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        const auto filters = [&fixture] { return fixture.mainBackend->properties.value(u"af"_s).toString(); };
        const QString equalizer = filters();
        QVERIFY(!equalizer.contains(u"@analysis"_s));
        preferences.preampDb = -3;
        fixture.engine.setAudioPreferences(preferences);

        auto viewer = std::make_unique<QObject>();
        fixture.engine.audioAnalysis()->watch(viewer.get());
        QVERIFY(filters().startsWith(u"@analysis:lavfi=["_s));
        QVERIFY(filters().endsWith(u","_s + equalizer));
        viewer.reset();
        QCOMPARE(filters(), equalizer);

        // The bit-perfect path runs no filter, watched or not.
        QObject other;
        fixture.engine.audioAnalysis()->watch(&other);
        fixture.engine.setAudioPreferences(transparentPreferences());
        QCOMPARE(filters(), QString());
        QVERIFY(!fixture.engine.audioAnalysis()->isAvailable());
        fixture.engine.setAudioPreferences(preferences);
        QVERIFY(fixture.engine.audioAnalysis()->isAvailable());
        QVERIFY(filters().startsWith(u"@analysis:"_s));
        fixture.engine.stop();
    }

    void loadsPreferencesFromTheServer()
    {
        MusicFixture fixture;
        fixture.server.http.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == QStringLiteral("/api/user/audio-preferences/")) {
                QJsonObject payload = transparentPreferences().toPayload();
                payload.insert(u"enabled"_s, true);
                payload.insert(u"eqMode"_s, u"graphic"_s);
                QJsonArray bands;
                for (int i = 0; i < 10; ++i) {
                    bands.append(QJsonObject{{u"gain"_s, i == 0 ? 4 : 0}, {u"q"_s, 0.7}});
                }
                payload.insert(u"bands"_s, bands);
                payload.insert(u"normalizationEnabled"_s, true);
                payload.insert(u"targetLufs"_s, -16);
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"payload"_s, payload}, {u"version"_s, 3}}}});
            }
            if (request.path == QStringLiteral("/api/user/player-preferences/")) {
                const QJsonObject payload{
                    {u"shuffle"_s, false}, {u"repeat"_s, u"off"_s}, {u"volume"_s, 0.8},
                    {u"muted"_s, false}, {u"crossfadeEnabled"_s, true}, {u"crossfadeDuration"_s, 5},
                    {u"replayGainEnabled"_s, false}, {u"replayGainMode"_s, u"track"_s},
                    {u"replayGainPreAmp"_s, 0}};
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"payload"_s, payload}, {u"version"_s, 2}}}});
            }
            if (request.path == QStringLiteral("/api/stream/delivery")) return jsonResponse(200, QJsonObject{});
            return jsonResponse(404, QJsonObject{});
        });
        QSignalSpy loadedSpy(&fixture.engine, &MusicEngine::preferencesLoaded);
        fixture.engine.refreshPreferences();
        QTRY_VERIFY(loadedSpy.count() >= 1);
        QVERIFY(fixture.engine.audioPreferences().eqEnabled);
        QCOMPARE(fixture.engine.audioPreferences().bands.first().gain, 4.0);
        QVERIFY(fixture.engine.audioPreferences().normalizationEnabled);
        QCOMPARE(fixture.engine.audioPreferences().targetLufs, -16.0);
        QVERIFY(fixture.engine.playerPreferences().crossfadeEnabled);
        QCOMPARE(fixture.engine.playerPreferences().crossfadeDuration, 5.0);
        QVERIFY(fixture.engine.unavailableSettings().isEmpty());
    }
};

QTEST_GUILESS_MAIN(MusicEngineTest)
#include "tst_music_engine.moc"
