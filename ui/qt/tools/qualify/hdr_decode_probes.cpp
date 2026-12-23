#include "system_probes.h"
#include "qualify_clips.h"
#include "system_probe_factories.h"

#include "core/identity.h"
#include "playback/display_mode_controller.h"
#include "playback/mpv_player.h"
#include "playback/output_capabilities.h"

#ifdef BAANDER_QT_QUALIFY_HAVE_LIBAV
extern "C" {
#include <libavcodec/avcodec.h>
}
#endif

#include <QCoreApplication>
#include <QDir>
#include <QElapsedTimer>
#include <QFile>
#include <QFileInfo>
#include <QJsonDocument>
#include <QLibrary>
#include <QProcessEnvironment>
#include <QRegularExpression>
#include <QTemporaryDir>
#include <QThread>
#include <QUrl>

#include <algorithm>
#include <cmath>
#include <functional>
#include <limits>

namespace baander::qualify {

namespace {

struct KwinCapabilities
{
    bool compositorColorManagement = false;
    bool vulkan = false;
};

QStringList vulkanIcdDirectories(const QProcessEnvironment &environment)
{
    QStringList directories;
    for (const QString &name : {QStringLiteral("VK_DRIVER_FILES"), QStringLiteral("VK_ICD_FILENAMES")}) {
        const QString value = environment.value(name);
        if (value.isEmpty()) continue;
        for (const QString &entry : value.split(QLatin1Char(':'), Qt::SkipEmptyParts)) {
            const QFileInfo info(entry);
            if (info.isDir()) directories.append(info.absoluteFilePath());
        }
    }
    directories.append(QStringLiteral("/usr/share/vulkan/icd.d"));
    directories.append(QStringLiteral("/etc/vulkan/icd.d"));
    return directories;
}

bool hasVulkanIcd(const QStringList &directories)
{
    for (const QString &directory : directories) {
        const QDir dir(directory);
        if (dir.exists() && !dir.entryList({QStringLiteral("*.json")}, QDir::Files).isEmpty()) return true;
    }
    return false;
}

bool vulkanLoaderAvailable()
{
    QLibrary library(QStringLiteral("vulkan"));
    if (!library.load()) return false;
    const bool loaded = library.resolve("vkGetInstanceProcAddr") != nullptr;
    library.unload();
    return loaded;
}

KwinCapabilities detectKwinCapabilities(const QProcessEnvironment &environment)
{
    KwinCapabilities capabilities;
    const bool wayland = environment.value(QStringLiteral("XDG_SESSION_TYPE")).compare(
                             QStringLiteral("wayland"), Qt::CaseInsensitive) == 0
        || !environment.value(QStringLiteral("WAYLAND_DISPLAY")).isEmpty();
    const QString desktop = environment.value(QStringLiteral("XDG_CURRENT_DESKTOP"));
    const bool kwin = desktop.contains(QStringLiteral("KDE"), Qt::CaseInsensitive)
        || !environment.value(QStringLiteral("KDE_FULL_SESSION")).isEmpty();
    capabilities.compositorColorManagement = wayland && kwin;
    capabilities.vulkan = vulkanLoaderAvailable() && hasVulkanIcd(vulkanIcdDirectories(environment));
    return capabilities;
}

bool isKwinWayland(const QProcessEnvironment &environment)
{
    const bool wayland = environment.value(QStringLiteral("XDG_SESSION_TYPE")).compare(
                             QStringLiteral("wayland"), Qt::CaseInsensitive) == 0
        || !environment.value(QStringLiteral("WAYLAND_DISPLAY")).isEmpty();
    const QString desktop = environment.value(QStringLiteral("XDG_CURRENT_DESKTOP"));
    const bool kwin = desktop.contains(QStringLiteral("KDE"), Qt::CaseInsensitive)
        || !environment.value(QStringLiteral("KDE_FULL_SESSION")).isEmpty();
    return wayland && kwin;
}

double currentOutputRate(const QString &rawOutput)
{
    const QList<playback::OutputInfo> outputs = playback::parseKscreenDoctorOutput(rawOutput);
    for (const playback::OutputInfo &output : outputs) {
        for (const playback::OutputMode &mode : output.modes) {
            if (mode.current) return mode.rateHz;
        }
    }
    return 0.0;
}

bool rateNear(double actual, double expected, double relativeTolerance)
{
    if (!std::isfinite(actual) || !std::isfinite(expected) || expected <= 0.0 || actual <= 0.0) return false;
    return std::abs(actual - expected) / expected <= relativeTolerance + 1e-12;
}

bool waitForCondition(const std::function<bool()> &condition, int timeoutMs)
{
    QElapsedTimer timer;
    timer.start();
    while (!condition() && timer.elapsed() < timeoutMs) {
        QCoreApplication::processEvents(QEventLoop::AllEvents, 20);
        QThread::msleep(10);
    }
    return condition();
}

QStringList vaapiDriverDirectories(const QProcessEnvironment &environment)
{
    QStringList directories;
    const QString configured = environment.value(QStringLiteral("LIBVA_DRIVERS_PATH"));
    for (const QString &entry : configured.split(QLatin1Char(':'), Qt::SkipEmptyParts)) {
        if (QFileInfo(entry).isDir()) directories.append(entry);
    }
    for (const QString &directory : {QStringLiteral("/usr/lib64/dri"), QStringLiteral("/usr/lib/x86_64-linux-gnu/dri"),
                                     QStringLiteral("/usr/lib/dri")}) {
        if (QFileInfo(directory).isDir() && !directories.contains(directory)) directories.append(directory);
    }
    return directories;
}

bool hasVaapiDriver(const QProcessEnvironment &environment)
{
    for (const QString &directory : vaapiDriverDirectories(environment)) {
        const QDir dir(directory);
        if (!dir.entryList({QStringLiteral("*_drv_video.so")}, QDir::Files).isEmpty()) return true;
    }
    return false;
}

bool hasRenderNode()
{
    const QDir dir(QStringLiteral("/dev/dri"));
    if (!dir.exists()) return false;
    return !dir.entryList({QStringLiteral("renderD*")}, QDir::System).isEmpty();
}

struct CodecCapability
{
    bool decoderPresent = false;
};

CodecCapability libavCodecCapability(const QString &codec)
{
    CodecCapability capability;
#ifdef BAANDER_QT_QUALIFY_HAVE_LIBAV
    const AVCodecID id = codec.compare(QStringLiteral("hevc"), Qt::CaseInsensitive) == 0 ? AV_CODEC_ID_HEVC
                                                                                       : AV_CODEC_ID_AV1;
    capability.decoderPresent = avcodec_find_decoder(id) != nullptr;
#else
    Q_UNUSED(codec);
#endif
    return capability;
}

class SystemHdrProbe final : public HdrProbe
{
public:
    explicit SystemHdrProbe(QProcessEnvironment environment = QProcessEnvironment::systemEnvironment(),
                            playback::CommandRunner runner = {})
        : environment_(std::move(environment))
        , runner_(std::move(runner))
    {
    }

    HdrObservation observe(HdrPhase phase) override
    {
        HdrObservation observation;
        if (!isKwinWayland(environment_)) {
            observation.available = false;
            observation.unavailableReason = QStringLiteral(
                "No KWin Wayland display session detected (XDG_SESSION_TYPE=%1, WAYLAND_DISPLAY=%2, "
                "XDG_CURRENT_DESKTOP=%3).")
                .arg(environment_.value(QStringLiteral("XDG_SESSION_TYPE")),
                     environment_.value(QStringLiteral("WAYLAND_DISPLAY")),
                     environment_.value(QStringLiteral("XDG_CURRENT_DESKTOP")));
            return observation;
        }

        observation.available = true;
        const KwinCapabilities capabilities = detectKwinCapabilities(environment_);
        observation.compositorColorManagement = capabilities.compositorColorManagement;
        observation.vulkan = capabilities.vulkan;

        const playback::CommandResult initial = runKscreen({QStringLiteral("-o")});
        if (!initial.succeeded()) {
            const QString error = initial.error.isEmpty()
                ? QStringLiteral("kscreen-doctor -o failed with status %1.").arg(initial.exitCode)
                : initial.error;
            observation.kwinOutputState = QStringLiteral("kscreen-doctor -o unavailable (%1)").arg(error);
            observation.hdrActive = false;
            observation.refreshCycleVerified = false;
            observation.detail = error;
            return observation;
        }

        bool initialHdr = false;
        const QString initialState = describeKwinOutputState(initial.standardOutput, &initialHdr);
        observation.kwinOutputState = initialState;
        observation.hdrActive = initialHdr;
        if (phase != HdrPhase::RefreshCycle) {
            observation.detail = phase == HdrPhase::Resume
                ? QStringLiteral("Observed live KWin output state after resume.")
                : QStringLiteral("Observed live KWin output state.");
            return observation;
        }

        if (!capabilities.compositorColorManagement || !capabilities.vulkan) {
            observation.refreshCycleVerified = false;
            observation.detail = QStringLiteral("Refresh-rate switch not attempted: compositor colour management or Vulkan unavailable.");
            return observation;
        }

        constexpr double kFilmRate = 24000.0 / 1001.0;
        playback::KScreenDisplayModeController controller(runner_);
        const QList<playback::DisplayMode> modes = controller.availableModes({});
        const auto previous = std::ranges::find_if(modes, &playback::DisplayMode::isCurrent);
        const std::optional<playback::DisplayMode> target = playback::DisplayModeController::matchMode(modes, kFilmRate);
        if (previous == modes.end() || !target) {
            observation.refreshCycleVerified = false;
            observation.detail = QStringLiteral("No 23.976 Hz mode could be selected.");
            return observation;
        }
        if (!rateNear(previous->refreshHz, 60.0, 0.001) || !rateNear(target->refreshHz, kFilmRate, 0.0005)) {
            observation.refreshCycleVerified = false;
            observation.detail = QStringLiteral("Expected a 60 Hz current mode and a 23.976 Hz target; selected %1 Hz -> %2 Hz.")
                                     .arg(previous->refreshHz, 0, 'f', 3)
                                     .arg(target->refreshHz, 0, 'f', 3);
            return observation;
        }

        QString error;
        if (!controller.switchToRefreshRate({}, kFilmRate, playback::DisplayModeController::kMaxRelativeDifference, nullptr, &error)) {
            const playback::CommandResult afterFailure = runKscreen({QStringLiteral("-o")});
            if (afterFailure.succeeded()) {
                bool observedHdr = false;
                observation.kwinOutputState = QStringLiteral("%1; after failed switch: %2")
                                                  .arg(initialState, describeKwinOutputState(afterFailure.standardOutput, &observedHdr));
                observation.hdrActive = observedHdr;
            }
            observation.refreshCycleVerified = false;
            observation.detail = QStringLiteral("Switch to 23.976 Hz failed: %1").arg(error);
            return observation;
        }

        const playback::CommandResult at23976 = runKscreen({QStringLiteral("-o")});
        if (!at23976.succeeded()) {
            QString restoreError;
            controller.restoreOriginalMode({}, &restoreError);
            observation.kwinOutputState = initialState;
            observation.hdrActive = false;
            observation.refreshCycleVerified = false;
            observation.detail = QStringLiteral("kscreen-doctor -o failed after switching to 23.976 Hz: %1")
                                     .arg(at23976.error.isEmpty() ? restoreError : at23976.error);
            return observation;
        }

        bool hdr23 = false;
        const QString state23 = describeKwinOutputState(at23976.standardOutput, &hdr23);
        const double rate23 = currentOutputRate(at23976.standardOutput);
        const bool at23976Rate = rateNear(rate23, target->refreshHz, playback::DisplayModeController::kMaxRelativeDifference);

        QString restoreError;
        const bool restored = controller.restoreOriginalMode({}, &restoreError);
        bool hdr60 = false;
        bool at60Rate = false;
        QString state60 = QStringLiteral("not observed");
        if (restored) {
            const playback::CommandResult at60 = runKscreen({QStringLiteral("-o")});
            if (at60.succeeded()) {
                state60 = describeKwinOutputState(at60.standardOutput, &hdr60);
                at60Rate = rateNear(currentOutputRate(at60.standardOutput), previous->refreshHz,
                                    playback::DisplayModeController::kMaxRelativeDifference);
            } else {
                restoreError = at60.error;
            }
        }

        observation.kwinOutputState = QStringLiteral("23.976 Hz: %1 -> restored: %2").arg(state23, state60);
        observation.hdrActive = hdr23 && hdr60;
        observation.refreshCycleVerified = at23976Rate && hdr23 && restored && at60Rate && hdr60;
        if (!restored) {
            observation.detail = QStringLiteral("Restore to %1 Hz failed: %2")
                                     .arg(previous->refreshHz, 0, 'f', 3)
                                     .arg(restoreError);
        } else if (!observation.refreshCycleVerified) {
            QStringList issues;
            if (!at23976Rate) issues.append(QStringLiteral("output was not at 23.976 Hz"));
            if (!hdr23) issues.append(QStringLiteral("HDR10 was off at 23.976 Hz"));
            if (!at60Rate) issues.append(QStringLiteral("output did not restore the %1 Hz mode").arg(previous->refreshHz, 0, 'f', 3));
            if (!hdr60) issues.append(QStringLiteral("HDR10 was off after restoring the mode"));
            observation.detail = QStringLiteral("Refresh-rate switch check failed: %1").arg(issues.join(QStringLiteral("; ")));
        } else {
            observation.detail = QStringLiteral("Switched to 23.976 Hz and restored the %1 Hz mode.")
                                     .arg(previous->refreshHz, 0, 'f', 3);
        }
        return observation;
    }

private:
    playback::CommandResult runKscreen(const QStringList &arguments) const
    {
        if (runner_) return runner_(arguments);
        return playback::runKscreenDoctor(arguments);
    }

    QProcessEnvironment environment_;
    playback::CommandRunner runner_;
};

class SystemDecodeProbe final : public DecodeProbe
{
public:
    explicit SystemDecodeProbe(QProcessEnvironment environment = QProcessEnvironment::systemEnvironment())
        : environment_(std::move(environment))
    {
    }

    DecodeObservation inspect(const DecodeTarget &target, double windowSeconds) override
    {
        DecodeObservation observation;
        if (!playback::MpvPlayer::available()) {
            observation.available = false;
            observation.skipReason = QStringLiteral("This build has no libmpv; hardware video decoding cannot be probed.");
            return observation;
        }
#ifndef BAANDER_QT_QUALIFY_HAVE_LIBAV
        observation.available = false;
        observation.skipReason = QStringLiteral("The libav decoder capability probe is unavailable (built without pinned FFmpeg).");
        return observation;
#else
        const bool display = !environment_.value(QStringLiteral("WAYLAND_DISPLAY")).isEmpty()
            || !environment_.value(QStringLiteral("DISPLAY")).isEmpty();
        if (!display) {
            observation.available = false;
            observation.skipReason = QStringLiteral("No display session for video playback (WAYLAND_DISPLAY and DISPLAY are unset).");
            return observation;
        }
        if (!hasRenderNode()) {
            observation.available = false;
            observation.skipReason = QStringLiteral("No GPU render node (/dev/dri/renderD*) found.");
            return observation;
        }
        const KwinCapabilities capabilities = detectKwinCapabilities(environment_);
        const bool haveVulkan = capabilities.vulkan;
        const bool haveVaapi = hasVaapiDriver(environment_);
        if (!haveVulkan && !haveVaapi) {
            observation.available = false;
            observation.skipReason = QStringLiteral("No Vulkan or VAAPI hardware decoding driver found.");
            return observation;
        }

        observation.available = true;
        const CodecCapability capability = libavCodecCapability(target.codec);
        observation.decoderPresent = capability.decoderPresent;

        QTemporaryDir directory;
        if (!directory.isValid()) {
            observation.failureReason = QStringLiteral("Could not create a temporary directory for the decode clip.");
            return observation;
        }
        QString clipPath;
        const QString envKey = target.codec.compare(QStringLiteral("hevc"), Qt::CaseInsensitive) == 0
            ? QStringLiteral("BAANDER_QT_QUALIFY_HEVC_CLIP")
            : QStringLiteral("BAANDER_QT_QUALIFY_AV1_CLIP");
        const QString configuredClip = environment_.value(envKey);
        if (!configuredClip.isEmpty() && QFileInfo::exists(configuredClip)) {
            clipPath = configuredClip;
        } else {
            const QByteArray bytes = target.codec.compare(QStringLiteral("hevc"), Qt::CaseInsensitive) == 0
                ? hevc10QualificationClip()
                : av1QualificationClip();
            clipPath = directory.filePath(QStringLiteral("qualification-%1.mp4").arg(target.codec));
            QFile clip(clipPath);
            if (!clip.open(QIODevice::WriteOnly) || clip.write(bytes) != bytes.size()) {
                observation.failureReason = QStringLiteral("Could not write the %1 decode clip.").arg(target.codec.toUpper());
                return observation;
            }
        }

        QMap<QString, QString> options;
        options.insert(QStringLiteral("config"), QStringLiteral("no"));
        options.insert(QStringLiteral("vo"), QStringLiteral("gpu-next"));
        options.insert(QStringLiteral("gpu-api"), haveVulkan ? QStringLiteral("vulkan") : QStringLiteral("opengl"));
        options.insert(QStringLiteral("hwdec"), QStringLiteral("auto"));
        options.insert(QStringLiteral("aid"), QStringLiteral("no"));
        options.insert(QStringLiteral("ao"), QStringLiteral("null"));
        options.insert(QStringLiteral("idle"), QStringLiteral("yes"));
        options.insert(QStringLiteral("force-window"), QStringLiteral("yes"));
        options.insert(QStringLiteral("fullscreen"), QStringLiteral("no"));
        options.insert(QStringLiteral("geometry"), QStringLiteral("256x144+0+0"));
        options.insert(QStringLiteral("loop-file"), QStringLiteral("inf"));
        options.insert(QStringLiteral("input-default-bindings"), QStringLiteral("no"));
        options.insert(QStringLiteral("input-vo-keyboard"), QStringLiteral("no"));
        options.insert(QStringLiteral("osd-level"), QStringLiteral("0"));
        options.insert(QStringLiteral("title"), QStringLiteral("Bånder qualification"));
        options.insert(QStringLiteral("wayland-app-id"), core::identity::appId.toString());
        options.insert(QStringLiteral("x11-name"), core::identity::appId.toString());

        playback::MpvPlayer player;
        QString error;
        if (!player.initialize(options, &error)) {
            observation.failureReason = QStringLiteral("mpv could not initialize for the decode probe: %1").arg(error);
            return observation;
        }
        bool loaded = false;
        QObject::connect(&player, &playback::MediaBackend::fileLoaded, &player, [&loaded] { loaded = true; });
        if (!player.load(QUrl::fromLocalFile(clipPath).toString(), 0.0, false)) {
            observation.failureReason = QStringLiteral("mpv could not load the %1 decode clip.").arg(target.codec.toUpper());
            player.stop();
            return observation;
        }
        if (!waitForCondition([&loaded] { return loaded; }, 10000)) {
            observation.failureReason = QStringLiteral("Timed out loading the %1 decode clip in mpv.").arg(target.codec.toUpper());
            player.stop();
            return observation;
        }

        waitForCondition([&player] {
            const QString hwdec = player.propertyString(QStringLiteral("hwdec-current"));
            return !hwdec.isEmpty() && hwdec != QStringLiteral("no");
        }, 2000);

        const int droppedStart = static_cast<int>(player.propertyInt64(QStringLiteral("frame-drop-count"), 0));
        QElapsedTimer timer;
        timer.start();
        const qint64 windowMs = static_cast<qint64>(std::max(0.0, windowSeconds) * 1000.0);
        while (timer.elapsed() < windowMs) {
            QCoreApplication::processEvents(QEventLoop::AllEvents, 20);
            QThread::msleep(10);
        }
        const int droppedEnd = static_cast<int>(player.propertyInt64(QStringLiteral("frame-drop-count"), 0));
        const QString hwdec = player.propertyString(QStringLiteral("hwdec-current"));
        const QString videoCodec = player.propertyString(QStringLiteral("video-codec"));
        player.stop();
        QCoreApplication::processEvents(QEventLoop::AllEvents, 20);

        observation.droppedFramesStart = droppedStart;
        observation.droppedFramesEnd = droppedEnd;
        observation.hardwareDecodeActive = !hwdec.isEmpty() && hwdec != QStringLiteral("no");
        observation.decoder = observation.hardwareDecodeActive ? hwdec : videoCodec;
        observation.metrics.insert(QStringLiteral("windowSeconds"), windowSeconds);
        observation.metrics.insert(QStringLiteral("hwdecCurrent"), hwdec);
        observation.metrics.insert(QStringLiteral("videoCodec"), videoCodec);
        return observation;
#endif
    }

private:
    QProcessEnvironment environment_;
};

} // namespace

QString describeKwinOutputState(const QString &kscreenDoctorOutput, bool *hdrActive)
{
    bool hdrOn = false;
    bool hdrKnown = false;
    QStringList hdrLines;
    static const QRegularExpression hdrWord(QStringLiteral("\\bhdr\\b"), QRegularExpression::CaseInsensitiveOption);
    static const QRegularExpression hdrEnabled(
        QStringLiteral("\\bhdr\\b[^\\n]*(?:enabled|enable|on|true|yes|1)\\b"), QRegularExpression::CaseInsensitiveOption);
    static const QRegularExpression hdrDisabled(
        QStringLiteral("\\bhdr\\b[^\\n]*(?:disabled|disable|off|false|no|0)\\b"), QRegularExpression::CaseInsensitiveOption);
    for (const QString &line : kscreenDoctorOutput.split(QLatin1Char('\n'))) {
        const QString trimmed = line.trimmed();
        if (trimmed.isEmpty() || !hdrWord.match(trimmed).hasMatch()) continue;
        hdrLines.append(trimmed);
        if (hdrDisabled.match(trimmed).hasMatch()) {
            hdrKnown = true;
            hdrOn = false;
        } else if (hdrEnabled.match(trimmed).hasMatch()) {
            hdrKnown = true;
            hdrOn = true;
        }
    }

    QStringList parts;
    const QList<playback::OutputInfo> outputs = playback::parseKscreenDoctorOutput(kscreenDoctorOutput);
    for (const playback::OutputInfo &output : outputs) {
        QString part = output.name;
        const auto current = std::find_if(output.modes.cbegin(), output.modes.cend(),
                                          [&output](const playback::OutputMode &mode) {
                                              return mode.id == output.currentModeId;
                                          });
        if (current != output.modes.cend()) {
            part += QStringLiteral(" %1x%2@%3 Hz")
                        .arg(current->width)
                        .arg(current->height)
                        .arg(current->rateHz, 0, 'f', 3);
        }
        parts.append(part);
    }
    if (parts.isEmpty()) {
        QString raw = kscreenDoctorOutput.trimmed();
        raw.replace(QLatin1Char('\n'), QStringLiteral(" / "));
        if (raw.size() > 240) raw = raw.left(237) + QStringLiteral("...");
        parts.append(raw.isEmpty() ? QStringLiteral("kscreen-doctor returned no outputs") : raw);
    }

    QString state = parts.join(QStringLiteral(", "));
    if (hdrLines.isEmpty()) {
        state += QStringLiteral("; HDR state not reported");
    } else {
        state += QStringLiteral("; ") + hdrLines.join(QStringLiteral("; "));
    }
    if (hdrActive != nullptr) *hdrActive = hdrKnown && hdrOn;
    return state;
}

std::shared_ptr<HdrProbe> makeSystemHdrProbe()
{
    return std::make_shared<SystemHdrProbe>();
}

std::shared_ptr<DecodeProbe> makeSystemDecodeProbe()
{
    return std::make_shared<SystemDecodeProbe>();
}

} // namespace baander::qualify
