#pragma once

#include <QMap>
#include <QProcessEnvironment>
#include <QString>
#include <QStringList>
#include <QVariantMap>

namespace baander::playback {

struct OutputCapabilities
{
    bool compositorColorManagement = false;
    bool vulkan = false;

    bool hdrAvailable() const { return compositorColorManagement && vulkan; }
    QString dynamicRange() const { return hdrAvailable() ? QStringLiteral("HDR") : QStringLiteral("SDR"); }
    QStringList sdrReasons() const;
};

/** Probes the Wayland session for KWin colour management and a Vulkan driver. */
OutputCapabilities detectOutputCapabilities();
OutputCapabilities detectOutputCapabilities(const QProcessEnvironment &environment,
                                            const QStringList &vulkanIcdDirectories,
                                            bool vulkanLoaderAvailable);

/** FFmpeg names of the codecs this libmpv decodes, read once from its `decoder-list`. */
QStringList mpvDecoderCodecs();

struct DownloadDisplay
{
    /** The longest side of the largest screen, in device pixels and in device-independent ones. */
    int longestPixels = 0;
    int longestPoints = 0;
    /** False when mpv draws into Qt Quick, where it neither shows HDR nor reshapes Dolby Vision. */
    bool nativeOutput = true;
};

/** What this computer plays from a file, in the names and fields of a download request's `device`. */
QVariantMap downloadDeviceCapabilities(const QStringList &decoderCodecs, const OutputCapabilities &output,
                                       const DownloadDisplay &display);

struct MpvOutputPlan
{
    OutputCapabilities capabilities;
    bool hdr = false;
    QString dynamicRange;
    QString sdrReason;
    QMap<QString, QString> options;
};

/** What a window of mpv's own draws with on a computer that has no Vulkan driver, as mpv's `gpu-api`. */
QString graphicsApiWithoutVulkan();
QString defaultMpvInputConfPath();
MpvOutputPlan buildMpvOutputPlan(const OutputCapabilities &capabilities,
                                 const QString &inputConfPath = {});
QMap<QString, QString> buildVideoMpvOptions(const OutputCapabilities &capabilities,
                                            const QMap<QString, QString> &overrides = {},
                                            const QString &inputConfPath = {});
/** libmpv's render API takes the graphics API from its context, never from an option. */
QMap<QString, QString> buildRenderContextVideoMpvOptions(const OutputCapabilities &capabilities,
                                                         const QMap<QString, QString> &overrides = {},
                                                         const QString &inputConfPath = {});
/** The dynamic range of what mpv's own window shows, and why it cannot show HDR. */
QString informationLineHeadline(const OutputCapabilities &capabilities, bool showsHdr);

} // namespace baander::playback
