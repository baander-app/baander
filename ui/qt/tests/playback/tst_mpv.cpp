#include "playback/mpv_player.h"
#include "playback/output_capabilities.h"
#include "playback/video_playback_engine.h"

#include "media_http_server.h"

#include <QDir>
#include <QElapsedTimer>
#include <QFile>
#include <QFileInfo>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>
#include <QUrl>

#include <cmath>

using namespace Qt::StringLiterals;
using namespace baander::playback;

namespace {

QByteArray makeY4m(int width, int height, int fps, int frames)
{
    QByteArray data = QStringLiteral("YUV4MPEG2 W%1 H%2 F%3:1 Ip A1:1 C420jpeg\n")
                          .arg(width)
                          .arg(height)
                          .arg(fps)
                          .toUtf8();
    const int frameSize = width * height * 3 / 2;
    data.reserve(data.size() + frames * (frameSize + 6));
    for (int i = 0; i < frames; ++i) {
        data.append("FRAME\n");
        data.append(QByteArray(frameSize, '\0'));
    }
    return data;
}

QMap<QString, QString> mpvTestOptions(const QString &inputConf = {})
{
    OutputCapabilities capabilities;
    capabilities.compositorColorManagement = true;
    capabilities.vulkan = true;
    QMap<QString, QString> options = buildVideoMpvOptions(capabilities, {}, inputConf);
    options.insert(QStringLiteral("vo"), QStringLiteral("null"));
    options.insert(QStringLiteral("ao"), QStringLiteral("null"));
    options.insert(QStringLiteral("config"), QStringLiteral("no"));
    options.insert(QStringLiteral("fullscreen"), QStringLiteral("no"));
    return options;
}

} // namespace

class MpvPlayerTest : public QObject
{
    Q_OBJECT

private slots:
    void initializesInProcessWithBoxOptionsAndBuffer()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        MpvPlayer player;
        QString error;
        const QMap<QString, QString> options = mpvTestOptions(u"/tmp/baander-input.conf"_s);
        QVERIFY2(player.initialize(options, &error), qPrintable(error));
        QVERIFY(error.isEmpty());
        QVERIFY(player.isAvailable());
        QVERIFY(!MpvPlayer::libraryVersion().isEmpty());
        QVERIFY(player.propertyString(u"mpv-version"_s).contains(u"mpv"_s));
        QCOMPARE(player.propertyString(u"wayland-app-id"_s), u"app.baander"_s);
        QCOMPARE(player.propertyString(u"title"_s), u"Bånder"_s);
        QCOMPARE(player.propertyInt64(u"demuxer-max-bytes"_s), 67108864LL);
        QCOMPARE(player.propertyInt64(u"demuxer-max-back-bytes"_s), 8388608LL);
        QCOMPARE(player.propertyDouble(u"cache-secs"_s), 60.0);
        QCOMPARE(player.propertyString(u"target-colorspace-hint"_s), u"yes"_s);
        QCOMPARE(player.propertyString(u"input-conf"_s), u"/tmp/baander-input.conf"_s);
    }

    void boundsLowBitrateReadAheadByCacheSeconds()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        const int seconds = 300;
        MediaHttpServer server(makeY4m(32, 18, 24, 24 * seconds));
        MpvPlayer player;
        int loaded = 0;
        connect(&player, &MediaBackend::fileLoaded, this, [&] { ++loaded; });
        QString error;
        QVERIFY2(player.initialize(mpvTestOptions(), &error), qPrintable(error));
        QVERIFY(player.load(server.url(), 0.0, true));
        QTRY_VERIFY_WITH_TIMEOUT(loaded > 0, 5000);
        const int cacheSeconds = mpvTestOptions().value(u"cache-secs"_s).toInt();
        QCOMPARE(cacheSeconds, 60);
        QTRY_VERIFY_WITH_TIMEOUT([&] {
            const QVariantMap cache = player.property(u"demuxer-cache-state"_s).toMap();
            return cache.value(u"cache-duration"_s).toDouble() >= cacheSeconds * 0.75;
        }(), 5000);
        QTest::qWait(500);
        const QVariantMap cache = player.property(u"demuxer-cache-state"_s).toMap();
        const double duration = cache.value(u"cache-duration"_s).toDouble();
        QVERIFY2(duration > 0.0 && duration <= cacheSeconds + 5.0,
                 qPrintable(QStringLiteral("cache-duration %1").arg(duration)));
        const qint64 totalBytes = (qint64(32) * 18 * 3 / 2 + 6) * 24 * seconds;
        QVERIFY2(cache.value(u"fw-bytes"_s).toLongLong() < totalBytes,
                 qPrintable(QStringLiteral("fw-bytes %1 of %2")
                                .arg(cache.value(u"fw-bytes"_s).toLongLong())
                                .arg(totalBytes)));
        player.stop();
    }

    void initializesSdrFallbackOptions()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        OutputCapabilities capabilities;
        capabilities.compositorColorManagement = false;
        capabilities.vulkan = false;
        QMap<QString, QString> options = buildVideoMpvOptions(capabilities);
        options.insert(QStringLiteral("vo"), QStringLiteral("null"));
        options.insert(QStringLiteral("ao"), QStringLiteral("null"));
        options.insert(QStringLiteral("config"), QStringLiteral("no"));
        options.insert(QStringLiteral("fullscreen"), QStringLiteral("no"));
        MpvPlayer player;
        QString error;
        QVERIFY2(player.initialize(options, &error), qPrintable(error));
        QCOMPARE(player.propertyString(u"target-colorspace-hint"_s), u"no"_s);
        QCOMPARE(player.propertyString(u"gpu-api"_s), u"opengl"_s);
    }

    void coalescesPositionNotificationsForUiBindings()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        MediaHttpServer server(makeY4m(160, 90, 24, 240));
        MpvPlayer player;
        QElapsedTimer clock;
        clock.start();
        QList<qint64> emittedAt;
        connect(&player, &MediaBackend::positionChanged, this, [&] { emittedAt.append(clock.elapsed()); });
        QString error;
        QVERIFY2(player.initialize(mpvTestOptions(), &error), qPrintable(error));
        QVERIFY(player.load(server.url(), 0, false));
        QTRY_VERIFY_WITH_TIMEOUT(emittedAt.size() >= 2, 5000);
        QTest::qWait(900);
        QVERIFY2(emittedAt.size() >= 4, qPrintable(QStringLiteral("emissions: %1").arg(emittedAt.size())));
        QVERIFY2(emittedAt.size() <= 18, qPrintable(QStringLiteral("emissions: %1").arg(emittedAt.size())));
        for (qsizetype i = 1; i < emittedAt.size(); ++i) {
            const qint64 gap = emittedAt.at(i) - emittedAt.at(i - 1);
            QVERIFY2(gap >= 70, qPrintable(QStringLiteral("gap %1 ms at %2").arg(gap).arg(i)));
        }
        QVERIFY(player.position() > 0.2);
        player.stop();
    }

    void loadsSignedUrlWithStartPositionAndSelectsTracks()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        MediaHttpServer server(makeY4m(160, 90, 24, 96));
        MpvPlayer player;
        int loaded = 0;
        connect(&player, &MediaBackend::fileLoaded, this, [&] { ++loaded; });
        QString error;
        QVERIFY2(player.initialize(mpvTestOptions(), &error), qPrintable(error));
        QVERIFY(player.load(server.url(), 1.5, true));
        QTRY_VERIFY_WITH_TIMEOUT(loaded > 0, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(!player.tracks().isEmpty(), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(std::abs(player.position() - 1.5) < 0.35, 3000);
        QVERIFY(player.isPaused());
        QVERIFY(std::abs(player.duration() - 4.0) < 0.3);

        const QVariantMap track = player.tracks().first().toMap();
        QCOMPARE(track.value(u"type"_s).toString(), u"video"_s);
        QCOMPARE(track.value(u"ffIndex"_s).toInt(), 0);
        QVERIFY(player.selectTrackByStreamIndex(u"video"_s, 0));
        QVERIFY(!player.selectTrackByStreamIndex(u"video"_s, 99));
        QVERIFY(!player.selectTrackByStreamIndex(u"audio"_s, 0));

        player.setPaused(false);
        QTRY_VERIFY_WITH_TIMEOUT(player.position() > 1.75, 3000);
        player.stop();
    }

    void mapsBoxVolumePercentToOneHundredToMpvVolume()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        MpvPlayer player;
        QString error;
        QVERIFY2(player.initialize(mpvTestOptions(), &error), qPrintable(error));
        QVERIFY(player.setPropertyString(u"volume"_s, u"35.0000"_s));
        QVERIFY(std::abs(player.propertyDouble(u"volume"_s) - 35.0) < 0.01);
        QVERIFY(player.setPropertyString(u"volume"_s, u"70.0000"_s));
        QVERIFY(std::abs(player.propertyDouble(u"volume"_s) - 70.0) < 0.01);
        QVERIFY(player.setPropertyString(u"volume"_s, u"0.0000"_s));
        QVERIFY(std::abs(player.propertyDouble(u"volume"_s)) < 0.01);
    }

    void convertsMpvInputConfKeysToClientMessages()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        const QString inputConf = QDir(QStringLiteral(QT_TESTCASE_SOURCEDIR))
                                      .filePath(u"../src/app/input.conf"_s);
        QVERIFY2(QFileInfo::exists(inputConf), qPrintable(inputConf));
        MediaHttpServer server(makeY4m(160, 90, 24, 96));
        MpvPlayer player;
        int loaded = 0;
        QString messageName;
        QStringList messageArgs;
        connect(&player, &MediaBackend::fileLoaded, this, [&] { ++loaded; });
        connect(&player, &MediaBackend::clientMessage, this,
                [&](const QString &name, const QStringList &args) {
                    messageName = name;
                    messageArgs = args;
                });
        QString error;
        QVERIFY2(player.initialize(mpvTestOptions(inputConf), &error), qPrintable(error));
        QVERIFY(player.load(server.url(), 0.0, true));
        QTRY_VERIFY_WITH_TIMEOUT(loaded > 0, 5000);
        QVERIFY(player.command({QStringLiteral("keypress"), QStringLiteral("LEFT")}));
        QTRY_COMPARE_WITH_TIMEOUT(messageName, u"key"_s, 3000);
        QCOMPARE(messageArgs, QStringList{u"left"_s});
        player.stop();
    }

    void addsAppliesDelayAndRemovesExternalSidecarSubtitle()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString subtitlePath = directory.filePath(u"sidecar.vtt"_s);
        QFile subtitle(subtitlePath);
        QVERIFY(subtitle.open(QIODevice::WriteOnly | QIODevice::Truncate));
        subtitle.write("WEBVTT\n\n00:01.000 --> 00:02.000\nSidecar\n");
        subtitle.close();

        MediaHttpServer server(makeY4m(160, 90, 24, 96));
        MpvPlayer player;
        int loaded = 0;
        connect(&player, &MediaBackend::fileLoaded, this, [&] { ++loaded; });
        QString error;
        const QMap<QString, QString> options = mpvTestOptions();
        QVERIFY2(player.initialize(options, &error), qPrintable(error));
        QCOMPARE(player.propertyString(u"sub-ass-override"_s), u"no"_s);
        QVERIFY(player.load(server.url(), 0.0, true));
        QTRY_VERIFY_WITH_TIMEOUT(loaded > 0, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(!player.tracks().isEmpty(), 5000);

        QVERIFY(player.setPropertyString(u"sub-fonts-dir"_s, directory.path()));
        QVERIFY(player.setPropertyString(u"sub-delay"_s, u"0.750"_s));
        QCOMPARE(player.propertyDouble(u"sub-delay"_s, 0.0), 0.75);
        QVERIFY(player.addSubtitleFile(subtitlePath, u"English"_s, u"en"_s));
        QTRY_VERIFY_WITH_TIMEOUT([&] {
            for (const QVariant &entry : player.tracks()) {
                const QVariantMap track = entry.toMap();
                if (track.value(u"type"_s).toString() == u"sub"_s
                    && track.value(u"external"_s).toBool()) {
                    return true;
                }
            }
            return false;
        }(), 5000);
        bool sawExternal = false;
        for (const QVariant &entry : player.tracks()) {
            const QVariantMap track = entry.toMap();
            if (track.value(u"type"_s).toString() != u"sub"_s || !track.value(u"external"_s).toBool()) continue;
            sawExternal = true;
            QCOMPARE(track.value(u"title"_s).toString(), u"English"_s);
            QCOMPARE(track.value(u"lang"_s).toString(), u"en"_s);
        }
        QVERIFY(sawExternal);
        QVERIFY(player.propertyString(u"sid"_s) != u"no"_s);
        QVERIFY(player.removeExternalSubtitles());
        QTRY_VERIFY_WITH_TIMEOUT([&] {
            for (const QVariant &entry : player.tracks()) {
                const QVariantMap track = entry.toMap();
                if (track.value(u"type"_s).toString() == u"sub"_s
                    && track.value(u"external"_s).toBool()) {
                    return false;
                }
            }
            return true;
        }(), 5000);
        player.stop();
    }

    void enginePresentationEndsLoopsAndFailsWithNullOutput()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString clipPath = directory.filePath(u"menu.y4m"_s);
        QFile clip(clipPath);
        QVERIFY(clip.open(QIODevice::WriteOnly | QIODevice::Truncate));
        clip.write(makeY4m(160, 90, 24, 24));
        clip.close();

        VideoPlaybackEngine engine;
        engine.setMpvOptionOverrides({{u"vo"_s, u"null"_s}, {u"ao"_s, u"null"_s},
                                      {u"config"_s, u"no"_s}, {u"fullscreen"_s, u"no"_s}});
        QSignalSpy ended(&engine, &VideoPlaybackEngine::presentationEnded);
        QSignalSpy failed(&engine, &VideoPlaybackEngine::presentationFailed);

        engine.playPresentation(QUrl::fromLocalFile(clipPath), false, 42);
        QTRY_VERIFY_WITH_TIMEOUT(ended.count() == 1, 10000);
        QCOMPARE(ended.first().at(0).toInt(), 42);
        QCOMPARE(engine.state(), u"ended"_s);

        engine.playPresentation(QUrl::fromLocalFile(clipPath), true, 43);
        QTRY_COMPARE_WITH_TIMEOUT(engine.state(), u"playing"_s, 5000);
        QTest::qWait(1500);
        QCOMPARE(ended.count(), 1);
        QCOMPARE(engine.state(), u"playing"_s);
        QCOMPARE(engine.presentationLoop(), true);

        const QString missingPath = directory.filePath(u"missing.mp4"_s);
        engine.playPresentation(QUrl::fromLocalFile(missingPath), false, 44);
        QTRY_VERIFY_WITH_TIMEOUT(failed.count() >= 1, 5000);
        QCOMPARE(failed.first().at(0).toInt(), 44);
        QCOMPARE(engine.state(), u"idle"_s);
        QCOMPARE(engine.presentationActive(), false);
    }
};

QTEST_GUILESS_MAIN(MpvPlayerTest)
#include "tst_mpv.moc"
