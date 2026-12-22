#include "playback/output_capabilities.h"

#include "core/identity.h"
#include "playback/media_delivery.h"
#include "playback/mpv_player.h"

#include <QDir>
#include <QFileInfo>
#include <QLibrary>
#include <QProcessEnvironment>

#include <algorithm>

namespace baander::playback {

namespace {

constexpr const char *kDemuxerMaxBytes = "67108864"; // 64 MiB, about 7 s of a 70 Mbps remux.
constexpr const char *kDemuxerMaxBackBytes = "8388608"; // 8 MiB; re-seeking covers the rest.
// Without a time bound mpv reads ahead until the byte cap, so a low-bitrate file would cache
// up to the full byte cap. One minute keeps low-bitrate playback in a few tens of megabytes.
constexpr const char *kCacheSecs = "60";

QStringList defaultVulkanIcdDirectories(const QProcessEnvironment &environment)
{
    QStringList directories;
    const QStringList envPaths = {QStringLiteral("VK_DRIVER_FILES"), QStringLiteral("VK_ICD_FILENAMES")};
    for (const QString &name : envPaths) {
        const QString value = environment.value(name);
        if (!value.isEmpty()) {
            for (const QString &entry : value.split(QLatin1Char(':'), Qt::SkipEmptyParts)) {
                const QFileInfo info(entry);
                if (info.isDir()) directories.append(info.absoluteFilePath());
            }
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
        if (!dir.exists()) continue;
        if (!dir.entryList({QStringLiteral("*.json")}, QDir::Files).isEmpty()) return true;
    }
    return false;
}

bool defaultVulkanLoaderAvailable()
{
    QLibrary library(QStringLiteral("vulkan"));
    if (!library.load()) return false;
    const bool loaded = library.resolve("vkGetInstanceProcAddr") != nullptr;
    library.unload();
    return loaded;
}

} // namespace

QStringList OutputCapabilities::sdrReasons() const
{
    QStringList reasons;
    if (!compositorColorManagement) {
        reasons.append(QStringLiteral("compositor colour management unavailable"));
    }
    if (!vulkan) reasons.append(QStringLiteral("Vulkan unavailable"));
    return reasons;
}

OutputCapabilities detectOutputCapabilities()
{
    const QProcessEnvironment environment = QProcessEnvironment::systemEnvironment();
    return detectOutputCapabilities(environment, defaultVulkanIcdDirectories(environment),
                                    defaultVulkanLoaderAvailable());
}

OutputCapabilities detectOutputCapabilities(const QProcessEnvironment &environment,
                                            const QStringList &vulkanIcdDirectories,
                                            bool vulkanLoaderAvailable)
{
    OutputCapabilities capabilities;
    const bool wayland = environment.value(QStringLiteral("XDG_SESSION_TYPE")).compare(
                             QStringLiteral("wayland"), Qt::CaseInsensitive) == 0
        || !environment.value(QStringLiteral("WAYLAND_DISPLAY")).isEmpty();
    const QString desktop = environment.value(QStringLiteral("XDG_CURRENT_DESKTOP"));
    const bool kwin = desktop.contains(QStringLiteral("KDE"), Qt::CaseInsensitive)
        || !environment.value(QStringLiteral("KDE_FULL_SESSION")).isEmpty();
    capabilities.compositorColorManagement = wayland && kwin;
    capabilities.vulkan = vulkanLoaderAvailable && hasVulkanIcd(vulkanIcdDirectories);
    return capabilities;
}

QStringList mpvDecoderCodecs()
{
    static const QStringList codecs = [] {
        QStringList names;
        MpvPlayer probe;
        probe.initialize({
            {QStringLiteral("config"), QStringLiteral("no")},
            {QStringLiteral("vo"), QStringLiteral("null")},
            {QStringLiteral("ao"), QStringLiteral("null")},
        });
        for (const QVariant &decoder : probe.property(QStringLiteral("decoder-list")).toList()) {
            names.append(decoder.toMap().value(QStringLiteral("codec")).toString());
        }
        names.removeDuplicates();
        return names;
    }();
    return codecs;
}

QVariantMap downloadDeviceCapabilities(const QStringList &decoderCodecs, const OutputCapabilities &output,
                                       const DownloadDisplay &display)
{
    constexpr int kSmallestFrame = 1920;
    constexpr int kLargeScreenPoints = 3000;
    const auto decoded = [&decoderCodecs](QStringList codecs) {
        codecs.removeIf([&decoderCodecs](const QString &codec) { return !decoderCodecs.contains(codec); });
        return codecs;
    };
    // FFmpeg's decoders of these codecs take 10 bits and every transfer function.
    const QStringList tenBit = decoded({QStringLiteral("hevc"), QStringLiteral("av1"), QStringLiteral("vvc")});
    const bool hdr = display.nativeOutput && output.hdrAvailable();
    const bool dolbyVision = display.nativeOutput && decoderCodecs.contains(QStringLiteral("hevc"));
    const int frame = std::max(display.longestPixels, kSmallestFrame);
    const DestinationCapabilities player = DestinationCapabilities::tvBox();
    return {
        {QStringLiteral("containers"), player.containers},
        {QStringLiteral("videoCodecs"), decoded(player.videoCodecs)},
        {QStringLiteral("audioCodecs"), decoded(player.audioCodecs)},
        {QStringLiteral("maxWidth"), frame},
        {QStringLiteral("maxHeight"), frame},
        {QStringLiteral("maxBitDepth"), player.maxBitDepth},
        {QStringLiteral("pixelFormats"), player.pixelFormats},
        {QStringLiteral("tenBitVideoCodecs"), tenBit},
        {QStringLiteral("pqVideoCodecs"), tenBit},
        {QStringLiteral("hlgVideoCodecs"), tenBit},
        {QStringLiteral("dolbyVisionProfiles"), dolbyVision ? QVariantList{5, 7, 8} : QVariantList()},
        {QStringLiteral("hdrDisplay"), hdr},
        {QStringLiteral("screenClass"), display.longestPoints >= kLargeScreenPoints
                                            ? QStringLiteral("tv_2160p") : QStringLiteral("desktop")},
    };
}

QString defaultMpvInputConfPath()
{
    return QString::fromUtf8(qgetenv("BAANDER_QT_INPUT_CONF"));
}

QString informationLineHeadline(const OutputCapabilities &capabilities)
{
    if (capabilities.hdrAvailable()) return QStringLiteral("HDR");
    return QStringLiteral("SDR · %1").arg(capabilities.sdrReasons().join(QStringLiteral(" · ")));
}

MpvOutputPlan buildMpvOutputPlan(const OutputCapabilities &capabilities, const QString &inputConfPath)
{
    MpvOutputPlan plan;
    plan.capabilities = capabilities;
    plan.hdr = capabilities.hdrAvailable();
    plan.dynamicRange = capabilities.dynamicRange();
    plan.sdrReason = plan.hdr ? QString() : capabilities.sdrReasons().join(QStringLiteral(" · "));

    QMap<QString, QString> options;
    options.insert(QStringLiteral("config"), QStringLiteral("no"));
    options.insert(QStringLiteral("vo"), QStringLiteral("gpu-next"));
    options.insert(QStringLiteral("gpu-api"), capabilities.vulkan ? QStringLiteral("vulkan") : QStringLiteral("opengl"));
    options.insert(QStringLiteral("target-colorspace-hint"),
                   capabilities.hdrAvailable() ? QStringLiteral("yes") : QStringLiteral("no"));
    options.insert(QStringLiteral("hwdec"), QStringLiteral("auto"));
    // Compressed audio is decoded to PCM unless an explicit override requests passthrough.
    // Requesting audio-spdif on an output without an IEC 61937 path makes mpv fail the
    // audio stream (no target node on PipeWire) instead of falling back to PCM.
    options.insert(QStringLiteral("idle"), QStringLiteral("yes"));
    options.insert(QStringLiteral("force-window"), QStringLiteral("no"));
    options.insert(QStringLiteral("fullscreen"), QStringLiteral("yes"));
    options.insert(QStringLiteral("osd-level"), QStringLiteral("0"));
    // Preserve authored ASS/SSA styling; the server delivers the source script and its fonts.
    options.insert(QStringLiteral("sub-ass-override"), QStringLiteral("no"));
    options.insert(QStringLiteral("input-default-bindings"), QStringLiteral("no"));
    options.insert(QStringLiteral("input-vo-keyboard"), QStringLiteral("yes"));
    if (!inputConfPath.isEmpty()) options.insert(QStringLiteral("input-conf"), inputConfPath);
    options.insert(QStringLiteral("keep-open"), QStringLiteral("yes"));
    options.insert(QStringLiteral("keep-open-pause"), QStringLiteral("no"));
    options.insert(QStringLiteral("wayland-app-id"), core::identity::appId.toString());
    options.insert(QStringLiteral("x11-name"), core::identity::appId.toString());
    options.insert(QStringLiteral("title"), core::identity::displayName.toString());
    options.insert(QStringLiteral("demuxer-max-bytes"), QString::fromLatin1(kDemuxerMaxBytes));
    options.insert(QStringLiteral("demuxer-max-back-bytes"), QString::fromLatin1(kDemuxerMaxBackBytes));
    options.insert(QStringLiteral("cache-secs"), QString::fromLatin1(kCacheSecs));
    options.insert(QStringLiteral("msg-level"), QStringLiteral("all=info,vo=v"));
    plan.options = options;
    return plan;
}

QMap<QString, QString> buildVideoMpvOptions(const OutputCapabilities &capabilities,
                                            const QMap<QString, QString> &overrides,
                                            const QString &inputConfPath)
{
    MpvOutputPlan plan = buildMpvOutputPlan(capabilities, inputConfPath);
    for (auto it = overrides.cbegin(); it != overrides.cend(); ++it) {
        plan.options.insert(it.key(), it.value());
    }
    return plan.options;
}

QMap<QString, QString> buildRenderContextVideoMpvOptions(const OutputCapabilities &capabilities,
                                                         const QMap<QString, QString> &overrides,
                                                         const QString &inputConfPath)
{
    MpvOutputPlan plan = buildMpvOutputPlan(capabilities, inputConfPath);
    plan.options.remove(QStringLiteral("gpu-context"));
    plan.options.insert(QStringLiteral("vo"), QStringLiteral("libmpv"));
    plan.options.insert(QStringLiteral("gpu-api"), QStringLiteral("opengl"));
    plan.options.insert(QStringLiteral("hwdec"), QStringLiteral("auto-safe"));
    plan.options.insert(QStringLiteral("gpu-hwdec-interop"), QStringLiteral("auto"));
    plan.options.insert(QStringLiteral("target-colorspace-hint"), QStringLiteral("no"));
    plan.options.insert(QStringLiteral("force-window"), QStringLiteral("no"));
    for (auto it = overrides.cbegin(); it != overrides.cend(); ++it) {
        plan.options.insert(it.key(), it.value());
    }
    return plan.options;
}

} // namespace baander::playback
