#pragma once

#include <QMap>
#include <QProcessEnvironment>
#include <QString>
#include <QStringList>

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

struct MpvOutputPlan
{
    OutputCapabilities capabilities;
    bool hdr = false;
    QString dynamicRange;
    QString sdrReason;
    QMap<QString, QString> options;
};

QString defaultMpvInputConfPath();
MpvOutputPlan buildMpvOutputPlan(const OutputCapabilities &capabilities,
                                 const QString &inputConfPath = {});
QMap<QString, QString> buildVideoMpvOptions(const OutputCapabilities &capabilities,
                                            const QMap<QString, QString> &overrides = {},
                                            const QString &inputConfPath = {});
QMap<QString, QString> buildRenderContextVideoMpvOptions(const OutputCapabilities &capabilities,
                                                         const QMap<QString, QString> &overrides = {},
                                                         const QString &inputConfPath = {});
QString informationLineHeadline(const OutputCapabilities &capabilities);

} // namespace baander::playback
