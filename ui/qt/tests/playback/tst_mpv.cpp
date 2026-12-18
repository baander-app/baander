#include "playback/mpv_player.h"
#include "playback/output_capabilities.h"

#include "media_http_server.h"

#include <QDir>
#include <QFileInfo>
#include <QTest>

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
        QCOMPARE(player.propertyInt64(u"demuxer-max-bytes"_s), 1073741824LL);
        QCOMPARE(player.propertyString(u"target-colorspace-hint"_s), u"yes"_s);
        QCOMPARE(player.propertyString(u"input-conf"_s), u"/tmp/baander-input.conf"_s);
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
};

QTEST_GUILESS_MAIN(MpvPlayerTest)
#include "tst_mpv.moc"
