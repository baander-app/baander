#include "playback/music_engine.h"

#include "music_fixture.h"

#include <QFile>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QMutex>
#include <QSignalSpy>
#include <QTest>
#include <QThread>
#include <QWaitCondition>

#include <algorithm>
#include <cmath>
#include <functional>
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
    void whatChangesInTheCoreReachesTheScreens()
    {
        MusicFixture fixture;
        MusicEngine &engine = fixture.engine;
        engine.setLocalPlayback(true);
        const auto told = [&engine](auto signal, const std::function<void()> &act) {
            QSignalSpy spy(&engine, signal);
            act();
            return QTest::qWaitFor([&spy] { return !spy.isEmpty(); });
        };
        QSignalSpy ready(&engine, &MusicEngine::trackReady);
        QSignalSpy settled(&engine, &MusicEngine::playbackSettled);
        QVERIFY(told(&MusicEngine::currentTrackChanged, [&] { fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks()); }));
        QCOMPARE(engine.currentTrack(), fixture.queue.queue().first().toMap());
        QTRY_COMPARE(engine.state(), u"playing"_s);
        QTRY_VERIFY(!settled.isEmpty());
        QCOMPARE(ready.first().first().toString(), u"song-1"_s);
        QVERIFY(told(&MusicEngine::durationChanged, [&] { fixture.mainBackend->emitDuration(90); }));
        QCOMPARE(engine.duration(), 90.0);
        QVERIFY(told(&MusicEngine::positionChanged, [&] { fixture.mainBackend->emitPosition(12); }));
        QCOMPARE(engine.position(), 12.0);
        QVERIFY(told(&MusicEngine::pausedChanged, [&] { engine.pause(); }));
        QVERIFY(engine.paused());
        QVERIFY(told(&MusicEngine::volumeChanged, [&] { engine.setVolume(0.5); }));
        QVERIFY(told(&MusicEngine::playbackModesChanged, [&] { engine.toggleRepeat(); }));
        QCOMPARE(engine.repeat(), u"all"_s);
        engine.toggleRepeat();
        engine.toggleRepeat();
        engine.resume();
        QVERIFY(told(&MusicEngine::recoveringChanged, [&] { fixture.mainBackend->emitFinished(u"error"_s); }));
        QVERIFY(told(&MusicEngine::playbackFinished, [&] {
            engine.playAt(1);
            QTRY_COMPARE(engine.state(), u"playing"_s);
            fixture.mainBackend->emitPosition(90);
            fixture.mainBackend->emitFinished();
        }));

        QVERIFY(engine.playRadioStream(u"https://radio.baander.app/live"_s, u"Radio One"_s, u"station-1"_s, u"logo"_s));
        QCOMPARE(engine.radioStationId(), u"station-1"_s);
        QCOMPARE(engine.currentTrack().value(u"artworkUrl"_s).toString(), u"logo"_s);
        QTRY_COMPARE(engine.state(), u"playing"_s);
        QVERIFY(told(&MusicEngine::errorOccurred, [&] { fixture.mainBackend->emitFinished(); }));
        QCOMPARE(engine.errorMessage(), u"The radio stream ended."_s);
        engine.stopRadioStream();
        QVERIFY(!engine.isRadioActive());

        const QVariantMap partys = musicTrack(u"song-9"_s, u"Nine"_s, 200);
        engine.loadPartyTrack(u"party-1"_s, partys, 20);
        QCOMPARE(engine.currentTrack().value(u"publicId"_s).toString(), u"song-9"_s);
        QCOMPARE(engine.duration(), 200.0);
        QTRY_VERIFY(!engine.isSettling());
        QCOMPARE(fixture.server.deliveries.last().value(u"party"_s).toString(), u"party-1"_s);
        QCOMPARE(fixture.mainBackend->loads.last().start, 20.0);
    }

    void aStationReachesTheScreensAndTheServer()
    {
        MusicFixture fixture;
        RadioPlayer &radio = *fixture.engine.radio();
        QSignalSpy changed(&radio, &RadioPlayer::changed);
        QVERIFY(radio.station().value<std::nullptr_t>() == nullptr);
        QCOMPARE(radio.play({{u"name"_s, u"Silent"_s}}), u"Silent has no streams."_s);
        QVERIFY(changed.isEmpty());

        const auto stream = [](const QString &name, double reliability) {
            return QVariantMap{{u"url"_s, QString(u"https://radio.baander.app/"_s + name)}, {u"reliability"_s, reliability}};
        };
        const QVariantMap station{{u"publicId"_s, u"st-1"_s}, {u"name"_s, u"Radio One"_s}, {u"country"_s, u"DK"_s},
                                  {u"streams"_s, QVariantList{stream(u"spare"_s, 0), stream(u"best"_s, 1)}}};
        fixture.mainBackend->outcome = u"error"_s;
        QCOMPARE(radio.play(station), QString());
        QCOMPARE(radio.state(), u"connecting"_s);
        QCOMPARE(fixture.mainBackend->loadedUrl, u"https://radio.baander.app/best"_s);
        fixture.mainBackend->outcome = u"loaded"_s;
        fixture.mainBackend->emitFinished(u"error"_s);
        QTRY_COMPARE(radio.state(), u"playing"_s);
        QCOMPARE(fixture.mainBackend->loadedUrl, u"https://radio.baander.app/spare"_s);
        QCOMPARE(radio.statusText(), u"LIVE"_s);
        QCOMPARE(radio.station().toMap().value(u"placeText"_s).toString(), u"DK"_s);
        QVERIFY(!changed.isEmpty());

        const auto told = [&fixture](const char *path) {
            const auto requests = fixture.server.http.requests();
            return std::ranges::count(requests, QByteArray(path), &LocalHttpServer::Request::path);
        };
        QTRY_COMPARE(told("/api/radio/session/start"), 1);
        QCOMPARE(radio.toggle(station), QString());
        QCOMPARE(radio.state(), QString());
        QTRY_COMPARE(told("/api/radio/session/stop"), 1);
        QCOMPARE(told("/api/radio/session/start"), 1);
    }

    void theEngineOutlivesWhatItIsGiven()
    {
        MusicEngine engine;
        engine.setBackend(std::make_unique<FakeMusicBackend>());
        {
            ApiClient api;
            PlaybackQueue queue;
            PlaybackAuthority authority;
            engine.setApiClient(&api);
            engine.setAuthority(&authority);
            engine.setQueue(&queue);
            QVERIFY(queue.startPlaylist(u"album"_s, u"Album"_s, {musicTrack(u"song-1"_s, u"One"_s)}));
        }
        QCOMPARE(engine.apiClient(), nullptr);
        QCOMPARE(engine.queue(), nullptr);
        engine.play();
        engine.next();
        engine.refreshPreferences();
        QCOMPARE(engine.currentTrack(), QVariantMap());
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

    void aCrossfadeEndsOnTheSecondHandle()
    {
        MusicFixture fixture(true);
        PlayerPreferences player = PlayerPreferences::defaults();
        player.crossfadeEnabled = true;
        player.crossfadeDuration = 0.2;
        fixture.engine.setPlayerPreferences(player);
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.mainBackend->emitDuration(10.0);
        fixture.mainBackend->emitPosition(9.7);
        QVERIFY(!fixture.engine.crossfadeActive());
        fixture.mainBackend->emitPosition(9.8);
        QTRY_VERIFY(fixture.engine.crossfadeActive());
        QTRY_VERIFY(!fixture.engine.crossfadeActive());

        QCOMPARE(fixture.secondaryBackend->loads.size(), 1);
        QVERIFY(fixture.secondaryBackend->loads.first().url.contains(u"id=song-2"_s));
        const QList<double> in = fixture.secondaryBackend->volumeHistory();
        QCOMPARE(in.first(), 0.0);
        QVERIFY(std::ranges::is_sorted(in));
        QVERIFY(std::ranges::any_of(in, [](double volume) { return volume > 0 && volume < 100; }));
        QCOMPARE(in.last(), 100.0);
        QCOMPARE(fixture.mainBackend->volumeHistory().last(), 100.0);
        QVERIFY(fixture.mainBackend->stopCount >= 1);
        QCOMPARE(fixture.engine.currentIndex(), 1);
        QCOMPARE(fixture.queue.currentIndex(), 1);
        QCOMPARE(fixture.engine.state(), u"playing"_s);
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
