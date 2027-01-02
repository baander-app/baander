#include "playback/display_mode_controller.h"

#ifdef Q_OS_MACOS

#include <CoreFoundation/CoreFoundation.h>
#include <CoreGraphics/CoreGraphics.h>
#include <CoreVideo/CoreVideo.h>

#include <algorithm>
#include <cmath>

namespace baander::playback {

namespace {

CGDirectDisplayID resolveDisplayId(const QString &displayId)
{
    if (!displayId.isEmpty()) {
        QString text = displayId;
        if (text.startsWith(QStringLiteral("cg:"))) text = text.mid(3);
        bool ok = false;
        const uint value = text.toUInt(&ok);
        if (ok && CGDisplayIsOnline(value)) return static_cast<CGDirectDisplayID>(value);
    }
    return CGMainDisplayID();
}

double displayRefreshRate(CGDisplayModeRef mode, CGDirectDisplayID displayId)
{
    const double direct = CGDisplayModeGetRefreshRate(mode);
    if (std::isfinite(direct) && direct > 0.1) return direct;
    CVDisplayLinkRef link = nullptr;
    if (CVDisplayLinkCreateWithCGDisplay(displayId, &link) == kCVReturnSuccess && link != nullptr) {
        const CVTime period = CVDisplayLinkGetNominalOutputVideoRefreshPeriod(link);
        CVDisplayLinkRelease(link);
        if (period.flags == 0 && period.timeValue > 0 && period.timeScale > 0) {
            const double refresh = static_cast<double>(period.timeScale)
                                   / static_cast<double>(period.timeValue);
            if (std::isfinite(refresh) && refresh > 0) return refresh;
        }
    }
    return 0.0;
}

QString modeKey(CGDisplayModeRef mode, double refreshHz)
{
    return QStringLiteral("%1x%2@%3")
        .arg(CGDisplayModeGetPixelWidth(mode))
        .arg(CGDisplayModeGetPixelHeight(mode))
        .arg(refreshHz, 0, 'f', 3);
}

struct ModeEntry
{
    DisplayMode mode;
    CGDisplayModeRef ref = nullptr;
};

QList<ModeEntry> copyUsableModes(CGDirectDisplayID displayId, CGDisplayModeRef currentMode,
                                double *currentRefreshOut = nullptr)
{
    const int pixelWidth = currentMode != nullptr ? CGDisplayModeGetPixelWidth(currentMode) : 0;
    const int pixelHeight = currentMode != nullptr ? CGDisplayModeGetPixelHeight(currentMode) : 0;
    const double currentRefresh = currentMode != nullptr
        ? displayRefreshRate(currentMode, displayId) : 0.0;
    if (currentRefreshOut != nullptr) *currentRefreshOut = currentRefresh;
    const void *keys[] = {kCGDisplayShowDuplicateLowResolutionModes};
    const void *values[] = {kCFBooleanFalse};
    CFDictionaryRef options = CFDictionaryCreate(kCFAllocatorDefault, keys, values, 1,
                                                 &kCFTypeDictionaryKeyCallBacks,
                                                 &kCFTypeDictionaryValueCallBacks);
    CFArrayRef rawModes = CGDisplayCopyAllDisplayModes(displayId, options);
    if (options != nullptr) CFRelease(options);
    QList<ModeEntry> result;
    if (rawModes == nullptr) return result;
    const CFIndex count = CFArrayGetCount(rawModes);
    for (CFIndex index = 0; index < count; ++index) {
        auto *raw = const_cast<void *>(CFArrayGetValueAtIndex(rawModes, index));
        auto *mode = static_cast<CGDisplayModeRef>(raw);
        if (mode == nullptr || !CGDisplayModeIsUsableForDesktopGUI(mode)) continue;
        const int width = static_cast<int>(CGDisplayModeGetPixelWidth(mode));
        const int height = static_cast<int>(CGDisplayModeGetPixelHeight(mode));
        if (width <= 0 || height <= 0) continue;
        // Keep only modes at the current pixel resolution; duplicate point-sized modes
        // for HiDPI displays are filtered above and must not replace the native pixel mode.
        if (pixelWidth > 0 && pixelHeight > 0 && (width != pixelWidth || height != pixelHeight)) continue;
        const double refresh = displayRefreshRate(mode, displayId);
        if (!std::isfinite(refresh) || refresh <= 0) continue;
        DisplayMode entry;
        entry.id = modeKey(mode, refresh);
        entry.widthPx = width;
        entry.heightPx = height;
        entry.refreshHz = refresh;
        entry.isCurrent = currentMode != nullptr && currentRefresh > 0
            && width == pixelWidth && height == pixelHeight
            && std::abs(refresh - currentRefresh) <= DisplayModeController::kMaxRelativeDifference * refresh;
        CGDisplayModeRetain(mode);
        result.append(ModeEntry{entry, mode});
    }
    CFRelease(rawModes);
    return result;
}

void releaseEntries(QList<ModeEntry> &entries)
{
    for (ModeEntry &entry : entries) {
        if (entry.ref != nullptr) {
            CGDisplayModeRelease(entry.ref);
            entry.ref = nullptr;
        }
    }
}

QString cgError(CGError error, const QString &prefix)
{
    return QStringLiteral("%1 (CGError %2).").arg(prefix).arg(static_cast<int>(error));
}

} // namespace

struct CoreGraphicsDisplayModeController::Private
{
    QHash<QString, CGDisplayModeRef> retainedOriginals;
};

CoreGraphicsDisplayModeController::CoreGraphicsDisplayModeController()
    : d_(std::make_unique<Private>())
{
}

CoreGraphicsDisplayModeController::~CoreGraphicsDisplayModeController()
{
    for (auto it = d_->retainedOriginals.begin(); it != d_->retainedOriginals.end(); ++it) {
        bool ok = false;
        const CGDirectDisplayID displayId = it.key().toUInt(&ok);
        if (ok && it.value() != nullptr) CGDisplaySetDisplayMode(displayId, it.value(), nullptr);
        if (it.value() != nullptr) CGDisplayModeRelease(it.value());
    }
    d_->retainedOriginals.clear();
    originalModes_.clear();
}

bool CoreGraphicsDisplayModeController::isSupported() const
{
    return true;
}

QList<DisplayMode> CoreGraphicsDisplayModeController::availableModes(const QString &displayId) const
{
    const CGDirectDisplayID display = resolveDisplayId(displayId);
    CGDisplayModeRef current = CGDisplayCopyDisplayMode(display);
    QList<ModeEntry> entries = copyUsableModes(display, current);
    QList<DisplayMode> modes;
    for (const ModeEntry &entry : entries) modes.append(entry.mode);
    releaseEntries(entries);
    if (current != nullptr) CGDisplayModeRelease(current);
    return modes;
}

bool CoreGraphicsDisplayModeController::switchToRefreshRate(const QString &displayId, double targetFps,
                                                            double toleranceRatio,
                                                            QString *appliedModeId, QString *errorOut)
{
    if (appliedModeId != nullptr) appliedModeId->clear();
    if (!std::isfinite(targetFps) || targetFps <= 0) {
        if (errorOut != nullptr) *errorOut = QStringLiteral("The video frame rate is invalid.");
        return false;
    }
    const CGDirectDisplayID display = resolveDisplayId(displayId);
    const QString key = QString::number(display);
    CGDisplayModeRef current = CGDisplayCopyDisplayMode(display);
    if (current == nullptr) {
        if (errorOut != nullptr) *errorOut = QStringLiteral("CoreGraphics found no current mode for display %1.").arg(display);
        return false;
    }
    QList<ModeEntry> entries = copyUsableModes(display, current);
    QList<DisplayMode> modes;
    for (const ModeEntry &entry : entries) modes.append(entry.mode);
    const std::optional<DisplayMode> target = matchMode(modes, targetFps, toleranceRatio);
    if (!target) {
        releaseEntries(entries);
        CGDisplayModeRelease(current);
        if (errorOut != nullptr) *errorOut = QStringLiteral("No display mode matches %1 fps within tolerance.").arg(targetFps);
        return false;
    }
    if (appliedModeId != nullptr) *appliedModeId = target->id;
    const double currentRefresh = displayRefreshRate(current, display);
    const int currentWidth = static_cast<int>(CGDisplayModeGetPixelWidth(current));
    const int currentHeight = static_cast<int>(CGDisplayModeGetPixelHeight(current));
    if (currentRefresh > 0 && target->widthPx == currentWidth && target->heightPx == currentHeight
        && std::abs(target->refreshHz - currentRefresh)
               <= kMaxRelativeDifference * std::max(target->refreshHz, currentRefresh)) {
        releaseEntries(entries);
        CGDisplayModeRelease(current);
        return true;
    }
    CGDisplayModeRef targetRef = nullptr;
    for (const ModeEntry &entry : entries) {
        if (entry.mode.id == target->id) {
            targetRef = entry.ref;
            break;
        }
    }
    if (targetRef == nullptr) {
        releaseEntries(entries);
        CGDisplayModeRelease(current);
        if (errorOut != nullptr) *errorOut = QStringLiteral("CoreGraphics mode %1 is no longer available.").arg(target->id);
        return false;
    }
    const CGError error = CGDisplaySetDisplayMode(display, targetRef, nullptr);
    if (error != kCGErrorSuccess) {
        releaseEntries(entries);
        CGDisplayModeRelease(current);
        if (errorOut != nullptr) *errorOut = cgError(error, QStringLiteral("CGDisplaySetDisplayMode failed"));
        return false;
    }
    releaseEntries(entries);
    if (!d_->retainedOriginals.contains(key) && current != nullptr) {
        DisplayMode original;
        original.id = modeKey(current, currentRefresh);
        original.widthPx = currentWidth;
        original.heightPx = currentHeight;
        original.refreshHz = currentRefresh;
        original.isCurrent = true;
        originalModes_.insert(key, original);
        d_->retainedOriginals.insert(key, current); // ownership transferred
        current = nullptr;
    }
    if (current != nullptr) CGDisplayModeRelease(current);
    return true;
}

bool CoreGraphicsDisplayModeController::restoreOriginalMode(const QString &displayId, QString *errorOut)
{
    QString key;
    if (!displayId.isEmpty()) key = QString::number(resolveDisplayId(displayId));
    else if (d_->retainedOriginals.size() == 1) key = d_->retainedOriginals.keys().first();
    else key = QString::number(CGMainDisplayID());
    if (!d_->retainedOriginals.contains(key)) return true;
    bool ok = false;
    const CGDirectDisplayID display = key.toUInt(&ok);
    CGDisplayModeRef original = d_->retainedOriginals.value(key, nullptr);
    if (!ok || original == nullptr) return true;
    const CGError error = CGDisplaySetDisplayMode(display, original, nullptr);
    if (error != kCGErrorSuccess) {
        if (errorOut != nullptr) *errorOut = cgError(error, QStringLiteral("CGDisplaySetDisplayMode restore failed"));
        return false;
    }
    CGDisplayModeRelease(original);
    d_->retainedOriginals.remove(key);
    originalModes_.remove(key);
    return true;
}

} // namespace baander::playback

#endif
