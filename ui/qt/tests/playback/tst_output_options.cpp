#include "playback/media_backend.h"
#include "playback/mpv_player.h"
#include "playback/output_capabilities.h"
#include "playback/window_modes.h"

#include <QDir>
#include <QProcessEnvironment>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::playback;

class OutputOptionsTest : public QObject
{
    Q_OBJECT

private slots:
    void hdrPlanUsesVulkanAndColorSpaceHint()
    {
        OutputCapabilities capabilities;
        capabilities.compositorColorManagement = true;
        capabilities.vulkan = true;
        const MpvOutputPlan plan = buildMpvOutputPlan(capabilities, u"/tmp/input.conf"_s);
        QVERIFY(plan.hdr);
        QCOMPARE(plan.dynamicRange, u"HDR"_s);
        QCOMPARE(plan.options.value(u"vo"_s), u"gpu-next"_s);
        QCOMPARE(plan.options.value(u"gpu-api"_s), u"vulkan"_s);
        QCOMPARE(plan.options.value(u"target-colorspace-hint"_s), u"yes"_s);
        QCOMPARE(plan.options.value(u"wayland-app-id"_s), u"app.baander"_s);
        QCOMPARE(plan.options.value(u"x11-name"_s), u"app.baander"_s);
        QCOMPARE(plan.options.value(u"title"_s), u"Bånder"_s);
        QCOMPARE(plan.options.value(u"input-conf"_s), u"/tmp/input.conf"_s);
        QCOMPARE(plan.options.value(u"demuxer-max-bytes"_s), u"67108864"_s);
        QCOMPARE(plan.options.value(u"demuxer-max-back-bytes"_s), u"8388608"_s);
        QCOMPARE(plan.options.value(u"cache-secs"_s), u"60"_s);
        QCOMPARE(plan.options.value(u"audio-fallback-to-null"_s), u"yes"_s);
        QCOMPARE(plan.options.value(u"gapless-audio"_s), u"no"_s);
        QCOMPARE(plan.options.value(u"hwdec"_s), u"auto"_s);
        QVERIFY(!plan.options.contains(u"audio-spdif"_s));
        QCOMPARE(informationLineHeadline(capabilities, true), u"HDR"_s);
        QCOMPARE(informationLineHeadline(capabilities, false), u"SDR"_s);
    }

    void passthroughIsOnlyRequestedThroughAnExplicitOverride()
    {
        OutputCapabilities capabilities;
        const QMap<QString, QString> options =
            buildVideoMpvOptions(capabilities, {{u"audio-spdif"_s, u"eac3"_s}});
        QCOMPARE(options.value(u"audio-spdif"_s), u"eac3"_s);
    }

    void missingCompositorColorManagementFallsBackToSdr()
    {
        OutputCapabilities capabilities;
        capabilities.compositorColorManagement = false;
        capabilities.vulkan = true;
        const MpvOutputPlan plan = buildMpvOutputPlan(capabilities);
        QVERIFY(!plan.hdr);
        QCOMPARE(plan.dynamicRange, u"SDR"_s);
        QCOMPARE(plan.options.value(u"gpu-api"_s), u"vulkan"_s);
        QCOMPARE(plan.options.value(u"target-colorspace-hint"_s), u"no"_s);
        const QString line = informationLineHeadline(capabilities, false);
        QVERIFY(line.contains(u"SDR"_s));
        QVERIFY(line.contains(u"compositor colour management unavailable"_s));
        QVERIFY(plan.sdrReason.contains(u"compositor colour management unavailable"_s));
    }

    void missingVulkanFallsBackToSdrWithOpenGl()
    {
        OutputCapabilities capabilities;
        capabilities.compositorColorManagement = true;
        capabilities.vulkan = false;
        const MpvOutputPlan plan = buildMpvOutputPlan(capabilities);
        QVERIFY(!plan.hdr);
#ifdef Q_OS_MACOS
        QCOMPARE(plan.options.value(u"gpu-api"_s), u"auto"_s);
#else
        QCOMPARE(plan.options.value(u"gpu-api"_s), u"opengl"_s);
#endif
        QCOMPARE(plan.options.value(u"target-colorspace-hint"_s), u"no"_s);
        QVERIFY(informationLineHeadline(capabilities, false).contains(u"Vulkan unavailable"_s));
    }

    void detectsKwinWaylandColorManagementAndVulkan()
    {
        QProcessEnvironment env;
        env.insert(u"XDG_SESSION_TYPE"_s, u"wayland"_s);
        env.insert(u"WAYLAND_DISPLAY"_s, u"wayland-0"_s);
        env.insert(u"XDG_CURRENT_DESKTOP"_s, u"KDE"_s);
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QList<QString> emptyDirs{directory.path()};
        OutputCapabilities noIcd = detectOutputCapabilities(env, emptyDirs, true);
        QVERIFY(noIcd.compositorColorManagement);
        QVERIFY(!noIcd.vulkan);
        QVERIFY(!noIcd.hdrAvailable());

        QFile icd(directory.filePath(u"intel.json"_s));
        QVERIFY(icd.open(QIODevice::WriteOnly));
        icd.write("{}");
        icd.close();
        OutputCapabilities ready = detectOutputCapabilities(env, emptyDirs, true);
        QVERIFY(ready.hdrAvailable());
        QCOMPARE(ready.dynamicRange(), u"HDR"_s);

        QProcessEnvironment x11;
        x11.insert(u"XDG_SESSION_TYPE"_s, u"x11"_s);
        x11.insert(u"XDG_CURRENT_DESKTOP"_s, u"KDE"_s);
        OutputCapabilities desktop = detectOutputCapabilities(x11, emptyDirs, true);
        QVERIFY(!desktop.compositorColorManagement);
    }

    void renderContextPlanUsesLibmpvAndHardwareInterop()
    {
        OutputCapabilities capabilities;
        capabilities.compositorColorManagement = true;
        capabilities.vulkan = true;
        const QMap<QString, QString> options =
            buildRenderContextVideoMpvOptions(capabilities, {{u"audio-spdif"_s, u"ac3"_s}},
                                              u"/tmp/input.conf"_s);
        QCOMPARE(options.value(u"vo"_s), u"libmpv"_s);
        QCOMPARE(options.value(u"hwdec"_s), u"auto-safe"_s);
        QCOMPARE(options.value(u"gpu-hwdec-interop"_s), u"auto"_s);
        // mpv would wait for a frame's time on the thread that draws the window.
        QCOMPARE(options.value(u"video-timing-offset"_s), u"0"_s);
        QCOMPARE(buildVideoMpvOptions(capabilities).value(u"video-timing-offset"_s), u"0.05"_s);
        QCOMPARE(options.value(u"target-colorspace-hint"_s), u"no"_s);
        QCOMPARE(options.value(u"force-window"_s), u"no"_s);
        QVERIFY(!options.contains(u"gpu-context"_s));
        QCOMPARE(options.value(u"audio-spdif"_s), u"ac3"_s);
        QCOMPARE(options.value(u"config"_s), u"no"_s);
    }

    void keyboardModeIsNoneDuringPlaybackAndExclusiveOutside()
    {
        QCOMPARE(keyboardModeForPlayback(true), KeyboardMode::None);
        QCOMPARE(keyboardModeForPlayback(false), KeyboardMode::Exclusive);
        QCOMPARE(keyboardModeName(keyboardModeForPlayback(true)), u"none"_s);
        QCOMPARE(keyboardModeName(keyboardModeForPlayback(false)), u"exclusive"_s);
    }

    void loadOptionsCarryResumeStart()
    {
        QCOMPARE(MpvPlayer::loadOptions(0), u"start=0.000"_s);
        QCOMPARE(MpvPlayer::loadOptions(754.25), u"start=754.250"_s);
        QCOMPARE(MpvPlayer::loadOptions(-5), u"start=0.000"_s);
    }

    void tracksMapStreamIndexesToMpvTrackIds()
    {
        const QVariantList raw{
            QVariantMap{
                {u"id"_s, 1}, {u"type"_s, u"video"_s}, {u"ff-index"_s, 0}, {u"codec"_s, u"hevc"_s},
                {u"decoder"_s, u"hevc"_s}, {u"selected"_s, true},
            },
            QVariantMap{
                {u"id"_s, 7}, {u"type"_s, u"audio"_s}, {u"ff-index"_s, 2}, {u"codec"_s, u"truehd"_s},
                {u"demux-channels"_s, u"7.1"_s}, {u"demux-channel-count"_s, 8}, {u"selected"_s, false},
            },
            QVariantMap{
                {u"id"_s, 9}, {u"type"_s, u"sub"_s}, {u"ff-index"_s, 3}, {u"codec"_s, u"subrip"_s},
            },
        };
        QCOMPARE(mpvTrackIdForStreamIndex(raw, u"video"_s, 0), 1);
        QCOMPARE(mpvTrackIdForStreamIndex(raw, u"audio"_s, 2), 7);
        QCOMPARE(mpvTrackIdForStreamIndex(raw, u"subtitle"_s, 3), 9);
        QCOMPARE(mpvTrackIdForStreamIndex(raw, u"audio"_s, 1), -1);
        QCOMPARE(mpvStreamIndexForTrackId(raw, u"audio"_s, 7), 2);
        QCOMPARE(mpvStreamIndexForTrackId(raw, u"audio"_s, 99), -1);

        const QVariantList normalized = normalizeTrackList(raw);
        QCOMPARE(normalized.size(), 3);
        const QVariantMap audio = normalized.at(1).toMap();
        QCOMPARE(audio.value(u"id"_s).toInt(), 7);
        QCOMPARE(audio.value(u"ffIndex"_s).toInt(), 2);
        QCOMPARE(audio.value(u"codec"_s).toString(), u"truehd"_s);
        QCOMPARE(audio.value(u"selected"_s).toBool(), false);
        QCOMPARE(audio.value(u"channels"_s).toString(), u"7.1"_s);
    }

    void theTracksOfAnMp4HaveTheirTitlesAndNoCover()
    {
        const auto name = [](const QString &text) { return QVariantMap{{u"handler_name"_s, u"SoundHandler"_s}, {u"name"_s, text}}; };
        const QVariantList normalized = normalizeTrackList({
            QVariantMap{{u"id"_s, 1}, {u"type"_s, u"video"_s}, {u"ff-index"_s, 4}, {u"codec"_s, u"mjpeg"_s},
                        {u"image"_s, true}, {u"albumart"_s, true}},
            QVariantMap{{u"id"_s, 2}, {u"type"_s, u"video"_s}, {u"ff-index"_s, 0}, {u"codec"_s, u"hevc"_s}, {u"selected"_s, true}},
            QVariantMap{{u"id"_s, 1}, {u"type"_s, u"audio"_s}, {u"ff-index"_s, 1}, {u"metadata"_s, name(u"Comments"_s)}},
            QVariantMap{{u"id"_s, 2}, {u"type"_s, u"audio"_s}, {u"ff-index"_s, 2}, {u"title"_s, u"Music"_s},
                        {u"metadata"_s, name(u"Other"_s)}},
            QVariantMap{{u"id"_s, 1}, {u"type"_s, u"sub"_s}, {u"ff-index"_s, 3},
                        {u"metadata"_s, QVariantMap{{u"handler_name"_s, u"SubtitleHandler"_s}}}},
        });
        QStringList titles;
        for (const QVariant &track : normalized) titles.append(track.toMap().value(u"title"_s).toString());
        QCOMPARE(titles, (QStringList{QString(), u"Comments"_s, u"Music"_s, QString()}));
        QCOMPARE(normalized.first().toMap().value(u"codec"_s).toString(), u"hevc"_s);
        QCOMPARE(mpvTrackIdForStreamIndex(normalized, u"video"_s, 0), 2);
    }

    void downloadsAreLimitedToWhatMpvDecodesAndTheDisplayShows()
    {
        const OutputCapabilities hdr{.compositorColorManagement = true, .vulkan = true};
        const QStringList decoders{u"h264"_s, u"hevc"_s, u"vvc"_s, u"aac"_s, u"eac3"_s, u"subrip"_s};
        const QVariantMap native = downloadDeviceCapabilities(decoders, hdr, {.longestPixels = 3840, .longestPoints = 1920});
        QCOMPARE(native.value(u"videoCodecs"_s).toStringList(), (QStringList{u"h264"_s, u"hevc"_s, u"vvc"_s}));
        QCOMPARE(native.value(u"audioCodecs"_s).toStringList(), (QStringList{u"aac"_s, u"eac3"_s}));
        for (const QString &list : {u"tenBitVideoCodecs"_s, u"pqVideoCodecs"_s, u"hlgVideoCodecs"_s}) {
            QCOMPARE(native.value(list).toStringList(), (QStringList{u"hevc"_s, u"vvc"_s}));
        }
        QVERIFY(native.value(u"containers"_s).toStringList().contains(u"mp4"_s));
        QCOMPARE(native.value(u"maxWidth"_s).toInt(), 3840);
        QCOMPARE(native.value(u"maxHeight"_s).toInt(), 3840);
        QCOMPARE(native.value(u"maxBitDepth"_s).toInt(), 10);
        QCOMPARE(native.value(u"dolbyVisionProfiles"_s).toList(), (QVariantList{5, 7, 8}));
        QCOMPARE(native.value(u"hdrDisplay"_s).toBool(), true);
        QCOMPARE(native.value(u"screenClass"_s).toString(), u"desktop"_s);
    }
};

QTEST_GUILESS_MAIN(OutputOptionsTest)
#include "tst_output_options.moc"
