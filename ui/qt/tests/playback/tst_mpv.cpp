#include "playback/mpv_player.h"
#include "playback/output_capabilities.h"
#include "playback/video_playback_engine.h"
#include "playback/video_player_session.h"

#include "core/api_client.h"
#include "core/file_key_store.h"

#include "../core/local_http_server.h"
#include "media_http_server.h"

#include <QDir>
#include <QElapsedTimer>
#include <QFile>
#include <QFileInfo>
#include <QImage>
#include <QJsonDocument>
#include <QJsonObject>
#include <QProcess>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>
#include <QUrl>

#ifdef BAANDER_QT_HAVE_MPV
#include <mpv/render.h>
#endif

#include <algorithm>
#include <cmath>
#include <memory>

using namespace Qt::StringLiterals;
using namespace baander::playback;

namespace {

QByteArray makeY4m(int width, int height, int fps, int frames, char level = '\0')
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
        data.append(QByteArray(frameSize, level));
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

/** Writes a six-second film with two audio tracks, two subtitle tracks and two chapters. */
QString makeFilm(const QTemporaryDir &directory)
{
    const QHash<QString, QByteArray> files{
        {u"first.srt"_s, "1\n00:00:00,500 --> 00:00:02,000\nHeptapods\n"},
        {u"second.srt"_s, "1\n00:00:00,500 --> 00:00:02,000\nHeptapoder\n"},
        {u"chapters.txt"_s, ";FFMETADATA1\n[CHAPTER]\nTIMEBASE=1/1\nSTART=0\nEND=4\ntitle=Opening\n"
                            "[CHAPTER]\nTIMEBASE=1/1\nSTART=4\nEND=6\ntitle=Ending\n"},
    };
    for (auto it = files.cbegin(); it != files.cend(); ++it) {
        QFile file(directory.filePath(it.key()));
        if (!file.open(QIODevice::WriteOnly) || file.write(it.value()) != it.value().size()) return {};
    }
    QProcess ffmpeg;
    ffmpeg.setWorkingDirectory(directory.path());
    ffmpeg.setProcessChannelMode(QProcess::ForwardedErrorChannel);
    ffmpeg.start(QStringLiteral(BAANDER_QT_FFMPEG),
                 u"-v error -f lavfi -i testsrc2=s=320x180:r=24:d=6 -f lavfi -i sine=440:d=6 -f lavfi -i sine=880:d=6 "
                 "-i first.srt -i second.srt -i chapters.txt -f lavfi -i color=red:s=64x96:r=1:d=1 "
                 "-map 0:v -map 1:a -map 2:a -map 3:s -map 4:s -map 6:v "
                 "-map_metadata 5 -map_chapters 5 -c:v:0 mpeg4 -c:v:1 mjpeg -disposition:v:1 attached_pic -c:a aac -c:s mov_text "
                 "-metadata:s:a:1 title=Kommentar -metadata:s:s:1 title=Skilte "
                 "-metadata:s:a:0 language=eng -metadata:s:a:1 language=dan "
                 "-metadata:s:s:0 language=eng -metadata:s:s:1 language=dan film.mp4"_s.split(u' '));
    return ffmpeg.waitForFinished() && ffmpeg.exitCode() == 0 ? directory.filePath(u"film.mp4"_s) : QString();
}

/** One segment of a Blu-ray subtitle: what it is, when it holds, and its fields as numbers of a given count of bytes. */
QByteArray pgsSegment(int type, double seconds, const QList<QPair<quint32, int>> &fields)
{
    const auto bytes = [](quint32 value, int count) {
        QByteArray data;
        for (int shift = 8 * (count - 1); shift >= 0; shift -= 8) data.append(static_cast<char>(value >> shift & 0xff));
        return data;
    };
    QByteArray content;
    for (const auto &[value, count] : fields) content += bytes(value, count);
    return "PG" + bytes(static_cast<quint32>(seconds * 90'000), 4) + bytes(0, 4) + bytes(type, 1) + bytes(content.size(), 2) + content;
}

/** A Blu-ray subtitle for a picture of 640x360: from the first to the third second two white bars, 200x30 each, at the lines 20 and 300. */
QByteArray pgsBars()
{
    constexpr int palette = 0x14, object = 0x15, composition = 0x16, windows = 0x17, end = 0x80;
    QList<QPair<quint32, int>> bar{{0, 2}, {0, 1}, {0xc0, 1}, {4 + 30 * 6, 3}, {200, 2}, {30, 2}};
    for (int line = 0; line < 30; ++line) bar += {{0, 1}, {0xc000 | 200, 2}, {1, 1}, {0, 2}};
    return pgsSegment(composition, 1, {{640, 2}, {360, 2}, {0x10, 1}, {0, 2}, {0x80, 1}, {0, 1}, {0, 1}, {2, 1},
                                       {0, 2}, {0, 1}, {0, 1}, {220, 2}, {20, 2}, {0, 2}, {1, 1}, {0, 1}, {220, 2}, {300, 2}})
        + pgsSegment(windows, 1, {{2, 1}, {0, 1}, {220, 2}, {20, 2}, {200, 2}, {30, 2}, {1, 1}, {220, 2}, {300, 2}, {200, 2}, {30, 2}})
        + pgsSegment(palette, 1, {{0, 1}, {0, 1}, {1, 1}, {235, 1}, {128, 1}, {128, 1}, {255, 1}})
        + pgsSegment(object, 1, bar) + pgsSegment(end, 1, {})
        + pgsSegment(composition, 3, {{640, 2}, {360, 2}, {0x10, 1}, {1, 2}, {0, 1}, {0, 1}, {0, 1}, {0, 1}})
        + pgsSegment(windows, 3, {{0, 1}}) + pgsSegment(end, 3, {});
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

    void tellsTheSoundServerTheNameOfTheClient()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        QMap<QString, QString> options = mpvTestOptions();
        MpvPlayer player;
        QVERIFY(player.initialize(options));
        QCOMPARE(player.propertyString(u"audio-client-name"_s), u"Bånder"_s);

        options.insert(u"audio-client-name"_s, u"Preview"_s);
        MpvPlayer named;
        QVERIFY(named.initialize(options));
        QCOMPARE(named.propertyString(u"audio-client-name"_s), u"Preview"_s);
    }

    void listsTheCodecsOfItsDecoders()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        const QStringList codecs = mpvDecoderCodecs();
        for (const QString &codec : {u"h264"_s, u"hevc"_s, u"aac"_s}) QVERIFY2(codecs.contains(codec), qPrintable(codec));
        QCOMPARE(codecs.count(u"h264"_s), 1);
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
        QTRY_VERIFY_WITH_TIMEOUT(loaded > 0, 15000);
        const int cacheSeconds = mpvTestOptions().value(u"cache-secs"_s).toInt();
        QCOMPARE(cacheSeconds, 60);
        QTRY_VERIFY_WITH_TIMEOUT([&] {
            const QVariantMap cache = player.property(u"demuxer-cache-state"_s).toMap();
            return cache.value(u"cache-duration"_s).toDouble() >= cacheSeconds * 0.75;
        }(), 15000);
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
#ifdef Q_OS_MACOS
        QCOMPARE(player.propertyString(u"gpu-api"_s), u"auto"_s);
#else
        QCOMPARE(player.propertyString(u"gpu-api"_s), u"opengl"_s);
#endif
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
        QTRY_VERIFY_WITH_TIMEOUT(emittedAt.size() >= 2, 15000);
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
        QTRY_VERIFY_WITH_TIMEOUT(loaded > 0, 15000);
        QTRY_VERIFY_WITH_TIMEOUT(!player.tracks().isEmpty(), 15000);
        QTRY_VERIFY_WITH_TIMEOUT(std::abs(player.position() - 1.5) < 0.35, 15000);
        QVERIFY(player.isPaused());
        QVERIFY(std::abs(player.duration() - 4.0) < 0.3);

        const QVariantMap track = player.tracks().first().toMap();
        QCOMPARE(track.value(u"type"_s).toString(), u"video"_s);
        QCOMPARE(track.value(u"ffIndex"_s).toInt(), 0);
        QVERIFY(player.selectTrackByStreamIndex(u"video"_s, 0));
        QVERIFY(!player.selectTrackByStreamIndex(u"video"_s, 99));
        QVERIFY(!player.selectTrackByStreamIndex(u"audio"_s, 0));

        player.setPaused(false);
        QTRY_VERIFY_WITH_TIMEOUT(player.position() > 1.75, 15000);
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
        QTRY_VERIFY_WITH_TIMEOUT(loaded > 0, 15000);
        const QMap<QString, QString> names{{u"LEFT"_s, u"left"_s}, {u"k"_s, u"k"_s}, {u"m"_s, u"m"_s},
                                           {u"f"_s, u"f"_s}, {u"F11"_s, u"f11"_s}, {u"MENU"_s, u"menu"_s},
                                           {u"Shift+F10"_s, u"menu"_s}, {u"Ctrl+UP"_s, u"volumeUp"_s}, {u"Ctrl+DOWN"_s, u"volumeDown"_s},
                                           {u"TAB"_s, u"tab"_s}, {u"Shift+TAB"_s, u"tab"_s},
                                           {u"MOUSE_MOVE"_s, u"pointer"_s}};
        for (const auto &[key, name] : names.asKeyValueRange()) {
            messageArgs.clear();
            QVERIFY(player.command({u"keypress"_s, key}));
            QTRY_COMPARE_WITH_TIMEOUT(messageArgs, QStringList{name}, 15000);
            QCOMPARE(messageName, u"key"_s);
        }
        QVERIFY(player.command({u"keypress"_s, u"Ctrl+w"_s}));
        QTRY_COMPARE_WITH_TIMEOUT(messageName, u"window"_s, 15000);
        QCOMPARE(messageArgs, QStringList{u"close"_s});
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
        QCOMPARE(player.propertyString(u"sub-ass-override"_s), u"yes"_s);
        QVERIFY(player.load(server.url(), 0.0, true));
        QTRY_VERIFY_WITH_TIMEOUT(loaded > 0, 15000);
        QTRY_VERIFY_WITH_TIMEOUT(!player.tracks().isEmpty(), 15000);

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
        }(), 15000);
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
        }(), 15000);
        player.stop();
    }

    void reportsWhenThePictureMovesAgainAndHowMuchIsBuffered()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        MediaHttpServer server(makeY4m(160, 90, 24, 24 * 20));
        MpvPlayer player;
        QString error;
        QVERIFY2(player.initialize(mpvTestOptions(), &error), qPrintable(error));
        QVERIFY(player.observeProperty(u"demuxer-cache-time"_s));
        double buffered = 0;
        connect(&player, &MediaBackend::propertyChanged, this, [&](const QString &name, const QVariant &value) {
            if (name == u"demuxer-cache-time"_s && value.isValid()) buffered = value.toDouble();
        });
        QSignalSpy restarted(&player, &MediaBackend::playbackRestarted);
        QVERIFY(player.load(server.url(), 5.0, true));
        QTRY_COMPARE_WITH_TIMEOUT(restarted.count(), 1, 15000);
        QTRY_VERIFY_WITH_TIMEOUT(buffered > 5.0 && buffered <= 20.1, 15000);
        player.seek(10.0);
        QTRY_COMPARE_WITH_TIMEOUT(restarted.count(), 2, 15000);
        player.stop();
    }

    void subtitleAppearanceAndTimingChangeWhatIsDrawn()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString subtitlePath = directory.filePath(u"sidecar.srt"_s);
        QFile subtitle(subtitlePath);
        QVERIFY(subtitle.open(QIODevice::WriteOnly | QIODevice::Truncate));
        subtitle.write("1\n00:00:01,000 --> 00:00:03,000\nHeptapods\n");
        subtitle.close();
        MediaHttpServer server(makeY4m(640, 360, 24, 24 * 4, '\x80'));

        VideoPlaybackEngine engine;
        auto backend = std::make_unique<MpvPlayer>();
        MpvPlayer *player = backend.get();
        engine.setBackend(std::move(backend));
        engine.setMpvOptionOverrides({{u"vo"_s, u"null"_s}, {u"ao"_s, u"null"_s},
                                      {u"config"_s, u"no"_s}, {u"fullscreen"_s, u"no"_s}});
        // The engine sets the look when it prepares its backend, before any file is loaded.
        engine.setSubtitleAppearance(u"normal"_s, true);
        engine.playPresentation(QUrl(server.url()), false, 1);
        QCOMPARE(player->propertyDouble(u"sub-font-size"_s, 0.0), 36.0);
        QCOMPARE(player->propertyString(u"sub-border-style"_s), u"background-box"_s);
        QSignalSpy restarted(player, &MediaBackend::playbackRestarted);
        QTRY_VERIFY_WITH_TIMEOUT(restarted.count() > 0, 15000);
        player->setPaused(true);
        // The bundled font draws the text on a machine without any fonts of its own.
        const QString fonts = directory.filePath(u"fonts"_s);
        QVERIFY(QDir().mkpath(fonts));
        QVERIFY(QFile::copy(QFINDTESTDATA("../../fonts/Geist.woff2"), fonts + u"/Geist.woff2"_s));
        QVERIFY(player->setPropertyString(u"sub-fonts-dir"_s, fonts));
        QVERIFY(player->setPropertyString(u"sub-font"_s, u"Geist"_s));
        QVERIFY(player->addSubtitleFile(subtitlePath, u"English"_s, u"en"_s));

        // Counts the pixels far darker and far lighter than the grey picture: box and letters.
        int shots = 0;
        const auto drawnAt = [&](double seconds) {
            const qsizetype before = restarted.count();
            player->seek(seconds);
            if (!QTest::qWaitFor([&] { return restarted.count() > before; }, 15000)) return qMakePair(-1, -1);
            const QString path = directory.filePath(QStringLiteral("shot-%1.png").arg(++shots));
            QString error;
            if (!player->command({u"screenshot-to-file"_s, path, u"subtitles"_s}, &error)) return qMakePair(-2, -2);
            const QImage image(path);
            if (image.isNull()) return qMakePair(-3, -3);
            int dark = 0;
            int light = 0;
            for (int y = 0; y < image.height(); ++y) {
                for (int x = 0; x < image.width(); ++x) {
                    const int level = qGray(image.pixel(x, y));
                    if (level < 60) ++dark;
                    if (level > 220) ++light;
                }
            }
            return qMakePair(dark, light);
        };

        const auto normalBox = drawnAt(2.0);
        QVERIFY2(normalBox.first > 0 && normalBox.second > 0,
                 qPrintable(QStringLiteral("dark %1 light %2").arg(normalBox.first).arg(normalBox.second)));
        engine.setSubtitleAppearance(u"large"_s, true);
        const auto largeBox = drawnAt(2.1);
        QVERIFY(largeBox.first > normalBox.first && largeBox.second > normalBox.second);
        engine.setSubtitleAppearance(u"large"_s, false);
        const auto largePlain = drawnAt(2.0);
        QVERIFY(largePlain.first < largeBox.first);
        engine.setSubtitleAppearance(u"small"_s, false);
        const auto smallPlain = drawnAt(2.1);
        QVERIFY(smallPlain.second < largePlain.second);
        engine.resetSubtitleAppearance();
        QVERIFY(player->propertyDouble(u"sub-font-size"_s, 0.0) > 36.0);

        // Two seconds later, the subtitle has not come up yet at the time it was drawn before.
        engine.setSubtitleOffsetMs(2000);
        QCOMPARE(drawnAt(2.0), qMakePair(0, 0));
        engine.setSubtitleOffsetMs(0);
        QVERIFY(drawnAt(2.1).second > 0);
        engine.setAudioOffsetMs(-300);
        QCOMPARE(player->propertyDouble(u"audio-delay"_s, 0.0), -0.3);
        engine.stop();
    }

    void raisedSubtitlesLeaveSignsWhereTheyAre_data()
    {
        QTest::addColumn<QString>("file");
        QTest::addColumn<QByteArray>("content");
        // The columns of the picture where the subtitle and the sign are.
        QTest::addColumn<int>("signEnd");
        QTest::newRow("text") << u"line.srt"_s << QByteArray("1\n00:00:01,000 --> 00:00:03,000\nHeptapods\n") << 0;
        QTest::newRow("script") << u"script.ass"_s
            << QByteArray("[Script Info]\nScriptType: v4.00+\nPlayResX: 640\nPlayResY: 360\n\n[V4+ Styles]\n"
                          "Format: Name, Fontname, Fontsize, PrimaryColour, Alignment, MarginL, MarginR, MarginV\n"
                          "Style: Default,Geist,24,&H00FFFFFF,2,10,10,10\n\n[Events]\n"
                          "Format: Layer, Start, End, Style, Text\n"
                          "Dialogue: 0,0:00:01.00,0:00:03.00,Default,Heptapods\n"
                          "Dialogue: 0,0:00:01.00,0:00:03.00,Default,{\\an1\\pos(10,340)}Sign\n")
            << 160;
        QTest::newRow("picture") << u"disc.sup"_s << pgsBars() << 0;
    }

    void raisedSubtitlesLeaveSignsWhereTheyAre()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        QFETCH(QString, file);
        QFETCH(QByteArray, content);
        QFETCH(int, signEnd);
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        QFile subtitle(directory.filePath(file));
        QVERIFY(subtitle.open(QIODevice::WriteOnly) && subtitle.write(content) == content.size());
        subtitle.close();
        QVERIFY(QFile::copy(QFINDTESTDATA("../../fonts/Geist.woff2"), directory.filePath(u"Geist.woff2"_s)));
        MediaHttpServer server(makeY4m(640, 360, 24, 24 * 4, '\x80'));

        VideoPlaybackEngine engine;
        auto backend = std::make_unique<MpvPlayer>();
        MpvPlayer *player = backend.get();
        engine.setBackend(std::move(backend));
        engine.setMpvOptionOverrides({{u"vo"_s, u"null"_s}, {u"ao"_s, u"null"_s}, {u"config"_s, u"no"_s}, {u"fullscreen"_s, u"no"_s},
                                      {u"sub-fonts-dir"_s, directory.path()}, {u"sub-font"_s, u"Geist"_s}});
        engine.playPresentation(QUrl(server.url()), false, 1);
        QSignalSpy restarted(player, &MediaBackend::playbackRestarted);
        QTRY_VERIFY_WITH_TIMEOUT(restarted.count() > 0, 15000);
        QVERIFY(player->addSubtitleFile(subtitle.fileName(), u"English"_s, u"en"_s));
        // Not a jump: after one, a disc's subtitle that has begun before is missing.
        QTRY_VERIFY_WITH_TIMEOUT(player->position() > 1.3, 15000);
        player->setPaused(true);
        QVERIFY(player->position() < 2.8);

        const auto drawn = [&](const QString &name) {
            const QString path = directory.filePath(name + u".png");
            return player->command({u"screenshot-to-file"_s, path, u"subtitles"_s}) ? QImage(path) : QImage();
        };
        // The first and the last line with white in some columns of a half of the picture.
        const auto lines = [](const QImage &image, int left, int right, int top, int bottom) {
            QPair<int, int> found{-1, -1};
            for (int y = top; y < bottom; ++y) {
                for (int x = left; x < right; ++x) {
                    if (qGray(image.pixel(x, y)) > 220) found = {found.first < 0 ? y : found.first, y};
                }
            }
            return found;
        };

        const QImage usual = drawn(u"usual"_s);
        engine.raiseSubtitles(0.25);
        const QImage raised = drawn(u"raised"_s);
        engine.raiseSubtitles(0);
        const QImage back = drawn(u"back"_s);
        QCOMPARE(usual.size(), QSize(640, 360));
        QCOMPARE(raised.size(), usual.size());

        const auto low = lines(usual, signEnd, 640, 180, 360);
        const auto high = lines(raised, signEnd, 640, 180, 360);
        QVERIFY(low.first > 270);
        // Above the quarter of the picture that something covers, and not much higher.
        QVERIFY2(high.second < 270 && high.second >= low.second - 93, qPrintable(QStringLiteral("%1 and %2").arg(low.second).arg(high.second)));
        QCOMPARE(lines(back, signEnd, 640, 180, 360), low);
        // What a script or the disc puts elsewhere stays.
        QCOMPARE(lines(raised, 0, signEnd, 0, 360), lines(usual, 0, signEnd, 0, 360));
        QCOMPARE(lines(raised, signEnd, 640, 0, 180), lines(usual, signEnd, 640, 0, 180));
        QCOMPARE(lines(usual, 0, signEnd, 0, 360).first >= 0, file.endsWith(u".ass"));
        QCOMPARE(lines(usual, signEnd, 640, 0, 180).first >= 0, file.endsWith(u".sup"));
        engine.stop();
    }

    void aFilmWithoutASoundOutputGoesOnAndGetsItsSoundBack()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString film = makeFilm(directory);
        QVERIFY(!film.isEmpty());

        // An output that cannot be opened as long as the folder of its file is not there.
        const QString folder = directory.filePath(u"sound"_s);
        MpvVideoPlayer player([&] {
            QMap<QString, QString> options = buildVideoMpvOptions({}, {{u"vo"_s, u"null"_s}, {u"ao"_s, u"pcm"_s}, {u"fullscreen"_s, u"no"_s}}, {});
            options.insert(u"ao-pcm-file"_s, folder + u"/film.wav"_s);
            return options;
        });
        QList<bool> silent;
        bool failed = false;
        baander::client::PlayerHandlers handlers;
        handlers.silentChanged = [&](baander::client::ItemId, bool to) { silent.append(to); };
        handlers.ended = [&](baander::client::ItemId, baander::client::PlayerEnd end) { failed = end != baander::client::PlayerEnd::Finished; };
        player.setHandlers(std::move(handlers));
        baander::client::PlayerItem item;
        item.id = 1;
        item.url = film.toStdString();
        item.staysAtEnd = item.isVideo = true;
        QVERIFY(player.open(item, false).has_value());
        QTRY_COMPARE_WITH_TIMEOUT(silent, QList<bool>{true}, 15000);
        QTRY_VERIFY_WITH_TIMEOUT(player.position(1) > 0.3, 15000);

        // The next film comes before mpv has done with this one, and has no sound either.
        player.close(1);
        item.id = 2;
        QVERIFY(player.open(item, false).has_value());
        QTRY_COMPARE_WITH_TIMEOUT(silent, (QList<bool>{true, true}), 15000);

        QVERIFY(QDir().mkpath(folder));
        player.setPaused(2, true);
        QTRY_VERIFY_WITH_TIMEOUT(player.backend()->isPaused(), 15000);
        player.setPaused(2, false);
        QTRY_COMPARE_WITH_TIMEOUT(silent, (QList<bool>{true, true, false}), 15000);
        QVERIFY(!failed);
        player.close(2);
    }

    void aDownloadedFilmPlaysItsTracksSubtitlesAndChaptersWithoutAnAccount()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString film = makeFilm(directory);
        QVERIFY(!film.isEmpty());

        VideoPlaybackEngine engine;
        auto backend = std::make_unique<MpvPlayer>();
        MpvPlayer *player = backend.get();
        engine.setBackend(std::move(backend));
        engine.setMpvOptionOverrides({{u"vo"_s, u"null"_s}, {u"ao"_s, u"null"_s},
                                      {u"config"_s, u"no"_s}, {u"fullscreen"_s, u"no"_s}});
        VideoPlayerSession session(&engine);
        QSignalSpy progressed(&engine, &VideoPlaybackEngine::fileProgressed);
        const auto playing = [player](const QString &type) {
            for (const QVariant &entry : player->tracks()) {
                const QVariantMap track = entry.toMap();
                if (track.value(u"type"_s) == type && track.value(u"selected"_s).toBool()) {
                    return track.value(u"lang"_s).toString();
                }
            }
            return QString();
        };
        const auto labels = [](const QVariantList &tracks) {
            QStringList names;
            for (const QVariant &entry : tracks) names.append(entry.toMap().value(u"label"_s).toString());
            return names;
        };
        const auto keyOf = [](const QVariantList &tracks, const QString &language) {
            for (const QVariant &entry : tracks) {
                const QVariantMap track = entry.toMap();
                if (track.value(u"language"_s) == language) return track.value(u"key"_s).toString();
            }
            return QString();
        };

        VideoPlaybackRequest request;
        request.videoId = u"video-arrival"_s;
        request.title = u"Arrival"_s;
        request.titleKind = u"episode"_s;
        request.titleId = u"episode-arrival"_s;
        request.localFile = film;
        request.downloadId = u"dl_arrival"_s;
        session.open(request);
        QTRY_COMPARE_WITH_TIMEOUT(engine.state(), u"playing"_s, 15000);
        QTRY_COMPARE_WITH_TIMEOUT(session.informationState(), u"ready"_s, 15000);
        QTRY_COMPARE_WITH_TIMEOUT(playing(u"audio"_s), u"eng"_s, 15000);
        QCOMPARE(labels(session.audioTracks()), (QStringList{u"ENG · AAC · 1 ch"_s, u"Kommentar · DAN · AAC · 1 ch"_s}));
        // The film plays, not its cover. The width is known with the first decoded picture, which can come after the sound.
        QTRY_COMPARE_WITH_TIMEOUT(player->propertyInt64(u"width"_s), 320LL, 15000);
        QCOMPARE(std::ranges::count(player->tracks(), QVariant(u"video"_s),
                                    [](const QVariant &track) { return track.toMap().value(u"type"_s); }), 1);
        QTRY_COMPARE_WITH_TIMEOUT(session.selectedAudioKey(), keyOf(session.audioTracks(), u"eng"_s), 15000);
        QCOMPARE(labels(session.subtitleTracks()), (QStringList{u"ENG"_s, u"Skilte · DAN"_s}));
        QCOMPARE(session.selectedSubtitleKey(), u"off"_s);
        QTRY_COMPARE_WITH_TIMEOUT(playing(u"sub"_s), QString(), 15000);
        QCOMPARE(session.chapters(), (QVariantList{
            QVariantMap{{u"start"_s, 0.0}, {u"end"_s, 4.0}, {u"title"_s, u"Opening"_s}},
            QVariantMap{{u"start"_s, 4.0}, {u"end"_s, 6.0}, {u"title"_s, u"Ending"_s}},
        }));

        QVERIFY(session.selectAudioTrack(keyOf(session.audioTracks(), u"dan"_s)));
        QTRY_COMPARE_WITH_TIMEOUT(playing(u"audio"_s), u"dan"_s, 15000);
        QVERIFY(session.selectSubtitleTrack(keyOf(session.subtitleTracks(), u"dan"_s)));
        QTRY_COMPARE_WITH_TIMEOUT(playing(u"sub"_s), u"dan"_s, 15000);
        QVERIFY(session.notice().isEmpty());

        // Opened again after a failure, the film keeps the chosen tracks.
        QVERIFY(session.retry());
        QTRY_COMPARE_WITH_TIMEOUT(playing(u"audio"_s), u"dan"_s, 15000);
        QTRY_COMPARE_WITH_TIMEOUT(playing(u"sub"_s), u"dan"_s, 15000);

        QTRY_COMPARE_WITH_TIMEOUT(engine.state(), u"playing"_s, 15000);
        engine.seek(5.5);
        QTRY_COMPARE_WITH_TIMEOUT(engine.state(), u"ended"_s, 15000);
        QCOMPARE(progressed.last().at(0).toString(), u"dl_arrival"_s);
        QVERIFY(std::abs(progressed.last().at(1).toDouble() - 6.0) < 0.2);
        QCOMPARE(progressed.last().at(2).toString(), u"end"_s);
        const qsizetype reports = progressed.size();
        engine.togglePause();
        QTRY_VERIFY_WITH_TIMEOUT(engine.state() == u"playing"_s && player->position() > 0.2 && player->position() < 4, 15000);
        QCOMPARE(progressed.size(), reports);

        QVERIFY(QFile::remove(film));
        session.open(request);
        QTRY_COMPARE_WITH_TIMEOUT(engine.state(), u"error"_s, 15000);
        QCOMPARE(engine.errorMessage(), u"The offline file could not be played."_s);
        QCOMPARE(progressed.last().at(2).toString(), u"pause"_s);
    }

    void aFilmMovesBetweenOutputsInTheOpenFile()
    {
#ifndef BAANDER_QT_HAVE_MPV
        QSKIP("libmpv is not built into this client.", SkipSingle);
#else
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString film = makeFilm(directory);
        QVERIFY(!film.isEmpty());

        VideoPlaybackEngine engine;
        auto backend = std::make_unique<MpvPlayer>();
        MpvPlayer *player = backend.get();
        engine.setBackend(std::move(backend));
        engine.setMpvOptionOverrides({{u"ao"_s, u"null"_s}});
        engine.setUsesRenderContext(true);

        // The software renderer needs no graphics context, and mpv cannot tell it from a window's.
        constexpr int width = 320;
        constexpr int height = 180;
        QImage picture(width, height, QImage::Format_RGB32);
        int size[] = {width, height};
        size_t stride = static_cast<size_t>(picture.bytesPerLine());
        char format[] = "bgr0";
        mpv_render_param frame[] = {
            {MPV_RENDER_PARAM_SW_SIZE, size},
            {MPV_RENDER_PARAM_SW_FORMAT, format},
            {MPV_RENDER_PARAM_SW_STRIDE, &stride},
            {MPV_RENDER_PARAM_SW_POINTER, picture.bits()},
            {MPV_RENDER_PARAM_INVALID, nullptr},
        };
        const auto makeContext = [&engine] {
            mpv_render_param params[] = {
                {MPV_RENDER_PARAM_API_TYPE, const_cast<char *>(MPV_RENDER_API_TYPE_SW)},
                {MPV_RENDER_PARAM_INVALID, nullptr},
            };
            if (!engine.createRenderContext(params)) return false;
            engine.setRenderContextReady(true);
            return true;
        };
        connect(&engine, &VideoPlaybackEngine::renderContextLeft, &engine, [&engine] { engine.destroyRenderContext(); });
        connect(&engine, &VideoPlaybackEngine::renderUpdateRequested, &engine, [&] {
            if (engine.renderFrame(frame)) engine.reportFlip();
        });
        const auto drawn = [&] { return picture.pixelColor(width / 2, height / 2).lightness() > 0 || picture.pixelColor(20, 20).lightness() > 0; };
        const auto output = [player] { return player->propertyString(u"current-vo"_s); };

        VideoPlaybackRequest request;
        request.videoId = u"video-arrival"_s;
        request.titleKind = u"movie"_s;
        request.titleId = u"movie-arrival"_s;
        request.localFile = film;
        engine.play(request);
        QTRY_COMPARE_WITH_TIMEOUT(engine.state(), u"playing"_s, 15000);
        QTRY_COMPARE_WITH_TIMEOUT(output(), u"null"_s, 15000);
        QVERIFY(makeContext());
        QTRY_COMPARE_WITH_TIMEOUT(output(), u"libmpv"_s, 15000);
        QTRY_VERIFY_WITH_TIMEOUT(drawn(), 15000);

        QVERIFY(engine.selectAudioTrack(2));
        QVERIFY(engine.selectSubtitleTrack(4, u"danish"_s));
        engine.setVolume(0.4);
        engine.setSpeed(1.5);
        engine.setAudioOffsetMs(300);
        engine.setSubtitleOffsetMs(-200);
        engine.seek(2);
        engine.pause();
        QTRY_VERIFY_WITH_TIMEOUT(!engine.isSettling() && std::abs(player->position() - 2) < 0.05, 15000);
        const double position = player->position();
        const QStringList names{u"aid"_s, u"sid"_s, u"volume"_s, u"speed"_s, u"audio-delay"_s, u"sub-delay"_s, u"pause"_s};
        const auto values = [&] {
            QStringList found;
            for (const QString &name : names) found.append(player->propertyString(name));
            return found;
        };
        const QStringList before = values();
        QCOMPARE(before, (QStringList{u"2"_s, u"2"_s, u"40.000000"_s, u"1.500000"_s, u"0.300000"_s, u"-0.200000"_s, u"yes"_s}));
        QSignalSpy loads(player, &MediaBackend::fileLoaded);
        QSignalSpy ends(player, &MediaBackend::endFile);

        for (int round = 0; round < 3; ++round) {
            engine.setRenderContextReady(false);
            QTRY_COMPARE_WITH_TIMEOUT(output(), u"null"_s, 15000);
            picture.fill(Qt::black);
            QVERIFY(makeContext());
            QTRY_COMPARE_WITH_TIMEOUT(output(), u"libmpv"_s, 15000);
            QTRY_VERIFY_WITH_TIMEOUT(drawn(), 15000);
            QTRY_COMPARE_WITH_TIMEOUT(player->position(), position, 15000);
            QCOMPARE(values(), before);
        }
        QCOMPARE(loads.size(), 0);
        QCOMPARE(ends.size(), 0);

        // The context goes before mpv has left it, as with a window that is destroyed. The film plays on.
        engine.resume();
        engine.destroyRenderContext();
        engine.setRenderContextReady(false);
        QTRY_VERIFY_WITH_TIMEOUT(player->position() > position + 0.3, 15000);
        QCOMPARE(player->propertyString(u"vid"_s), u"1"_s);
        QVERIFY(makeContext());
        picture.fill(Qt::black);
        QTRY_VERIFY_WITH_TIMEOUT(drawn(), 15000);
        QCOMPARE(ends.size(), 0);
        QCOMPARE(engine.state(), u"playing"_s);
#endif
    }

    void aStreamedFilmEndsAndStartsAgain()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        QFile film(makeFilm(directory));
        QVERIFY(film.open(QIODevice::ReadOnly));
        MediaHttpServer media(film.readAll());
        LocalHttpServer server;
        server.setHandler([&media](const LocalHttpServer::Request &request) {
            const QJsonObject body = QJsonDocument::fromJson(request.body).object();
            const QJsonObject answer{{u"kind"_s, u"original"_s}, {u"url"_s, media.url(u"/film.mp4"_s)},
                                     {u"requestId"_s, body.value(u"requestId"_s).toString()},
                                     {u"reason"_s, QJsonValue::Null}};
            return LocalHttpServer::Response{
                200, {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("application/json")}},
                QJsonDocument(answer).toJson()};
        });
        baander::core::FileKeyStore keys(directory.filePath(u"keys"_s));
        const auto key = keys.create(u"key-a"_s);
        QVERIFY(key != nullptr);
        baander::core::ApiClient api;
        api.setBaseUrl(server.baseUrl());
        api.setClientId(u"baander_desktop_001"_s);
        api.setDpopKey(key);
        baander::core::TokenPair tokens;
        tokens.accessToken = u"access"_s;
        tokens.refreshToken = u"refresh"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        api.setTokens(tokens);

        VideoPlaybackEngine engine;
        engine.setApiClient(&api);
        auto backend = std::make_unique<MpvPlayer>();
        MpvPlayer *player = backend.get();
        engine.setBackend(std::move(backend));
        engine.setMpvOptionOverrides({{u"vo"_s, u"null"_s}, {u"ao"_s, u"null"_s},
                                      {u"config"_s, u"no"_s}, {u"fullscreen"_s, u"no"_s}});
        QStringList actions;
        engine.setProgressSender([&](const QString &, const QJsonObject &body,
                                     std::function<void(bool, const QString &)> done) {
            actions.append(body.value(u"action"_s).toString());
            done(true, {});
        });
        QSignalSpy finished(&engine, &VideoPlaybackEngine::finished);

        VideoPlaybackRequest request;
        request.videoId = u"video-arrival"_s;
        request.titleKind = u"movie"_s;
        request.titleId = u"movie-arrival"_s;
        engine.play(request);
        QTRY_VERIFY_WITH_TIMEOUT(player->position() > 0.2, 15000);
        engine.seek(5.5);
        QTRY_COMPARE_WITH_TIMEOUT(engine.state(), u"ended"_s, 15000);
        QCOMPARE(finished.size(), 1);
        QVERIFY(std::abs(engine.position() - 6.0) < 0.2);
        QCOMPARE(actions.last(), u"end"_s);
        QCOMPARE(actions.count(u"pause"_s), 0);

        engine.togglePause();
        QTRY_VERIFY_WITH_TIMEOUT(engine.state() == u"playing"_s && player->position() > 0.2 && player->position() < 4, 15000);
        QCOMPARE(finished.size(), 1);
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
        QTRY_VERIFY_WITH_TIMEOUT(ended.count() == 1, 15000);
        QCOMPARE(ended.first().at(0).toInt(), 42);
        QCOMPARE(engine.state(), u"ended"_s);

        engine.playPresentation(QUrl::fromLocalFile(clipPath), true, 43);
        QTRY_COMPARE_WITH_TIMEOUT(engine.state(), u"playing"_s, 15000);
        QTest::qWait(1500);
        QCOMPARE(ended.count(), 1);
        QCOMPARE(engine.state(), u"playing"_s);
        QCOMPARE(engine.presentationLoop(), true);

        const QString missingPath = directory.filePath(u"missing.mp4"_s);
        engine.playPresentation(QUrl::fromLocalFile(missingPath), false, 44);
        QTRY_VERIFY_WITH_TIMEOUT(failed.count() >= 1, 15000);
        QCOMPARE(failed.first().at(0).toInt(), 44);
        QCOMPARE(engine.state(), u"idle"_s);
        QCOMPARE(engine.presentationActive(), false);
    }
};

QTEST_GUILESS_MAIN(MpvPlayerTest)
#include "tst_mpv.moc"
