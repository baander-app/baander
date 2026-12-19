#include "playback/display_mode_controller.h"

#ifdef Q_OS_WIN

#ifndef NOMINMAX
#define NOMINMAX
#endif
#include <windows.h>

#include <algorithm>
#include <cmath>

namespace baander::playback {

namespace {

double reportedRefreshHz(DWORD frequency)
{
    switch (frequency) {
    case 23: return 23.976;
    case 59: return 59.94;
    case 119: return 119.88;
    default: return static_cast<double>(frequency);
    }
}

QString winErrorPrefix(const QString &prefix, LONG code)
{
    return QStringLiteral("%1 (Win32 error %2).").arg(prefix).arg(code);
}

bool readCurrentDevMode(const QString &displayId, DEVMODEW *out)
{
    std::wstring device;
    if (!displayId.isEmpty()) device = displayId.toStdWString();
    const wchar_t *name = device.empty() ? nullptr : device.c_str();
    *out = DEVMODEW{};
    out->dmSize = sizeof(DEVMODEW);
    return EnumDisplaySettingsExW(name, ENUM_CURRENT_SETTINGS, out, 0) != FALSE;
}

QList<DisplayMode> enumerateModes(const QString &displayId, const DEVMODEW &current)
{
    std::wstring device;
    if (!displayId.isEmpty()) device = displayId.toStdWString();
    const wchar_t *name = device.empty() ? nullptr : device.c_str();
    QList<DisplayMode> modes;
    for (DWORD index = 0;; ++index) {
        DEVMODEW mode{};
        mode.dmSize = sizeof(DEVMODEW);
        if (!EnumDisplaySettingsExW(name, index, &mode, 0)) break;
        if (mode.dmPelsWidth != current.dmPelsWidth || mode.dmPelsHeight != current.dmPelsHeight
            || mode.dmBitsPerPel != current.dmBitsPerPel) {
            continue;
        }
        DisplayMode entry;
        entry.id = QStringLiteral("win32:%1").arg(index);
        entry.widthPx = static_cast<int>(mode.dmPelsWidth);
        entry.heightPx = static_cast<int>(mode.dmPelsHeight);
        entry.refreshHz = reportedRefreshHz(mode.dmDisplayFrequency);
        entry.isCurrent = mode.dmDisplayFrequency == current.dmDisplayFrequency
            && mode.dmPelsWidth == current.dmPelsWidth
            && mode.dmPelsHeight == current.dmPelsHeight
            && mode.dmBitsPerPel == current.dmBitsPerPel;
        modes.append(entry);
    }
    return modes;
}

} // namespace

struct Win32DisplayModeController::Private
{
    QHash<QString, DEVMODEW> originals;
};

Win32DisplayModeController::Win32DisplayModeController()
    : d_(std::make_unique<Private>())
{
}

Win32DisplayModeController::~Win32DisplayModeController()
{
    const QStringList keys = d_->originals.keys();
    for (const QString &key : keys) restoreOriginalMode(key);
}

bool Win32DisplayModeController::isSupported() const
{
    return true;
}

QList<DisplayMode> Win32DisplayModeController::availableModes(const QString &displayId) const
{
    DEVMODEW current{};
    if (!readCurrentDevMode(displayId, &current)) return {};
    return enumerateModes(displayId, current);
}

bool Win32DisplayModeController::switchToRefreshRate(const QString &displayId, double targetFps,
                                                     double toleranceRatio,
                                                     QString *appliedModeId, QString *errorOut)
{
    if (appliedModeId != nullptr) appliedModeId->clear();
    if (!std::isfinite(targetFps) || targetFps <= 0) {
        if (errorOut != nullptr) *errorOut = QStringLiteral("The video frame rate is invalid.");
        return false;
    }
    DEVMODEW current{};
    if (!readCurrentDevMode(displayId, &current)) {
        if (errorOut != nullptr) *errorOut = QStringLiteral("EnumDisplaySettingsExW failed for the current display mode.");
        return false;
    }
    const QList<DisplayMode> modes = enumerateModes(displayId, current);
    const std::optional<DisplayMode> target = matchMode(modes, targetFps, toleranceRatio);
    if (!target) {
        if (errorOut != nullptr) *errorOut = QStringLiteral("No display mode matches %1 fps within tolerance.").arg(targetFps);
        return false;
    }
    if (appliedModeId != nullptr) *appliedModeId = target->id;
    const double currentRefresh = reportedRefreshHz(current.dmDisplayFrequency);
    if (target->widthPx == static_cast<int>(current.dmPelsWidth)
        && target->heightPx == static_cast<int>(current.dmPelsHeight)
        && std::abs(target->refreshHz - currentRefresh)
               <= kMaxRelativeDifference * std::max(target->refreshHz, currentRefresh)) {
        return true;
    }
    bool ok = false;
    const QString indexText = target->id.section(QLatin1Char(':'), 1);
    const DWORD index = indexText.toUInt(&ok);
    if (!ok) {
        if (errorOut != nullptr) *errorOut = QStringLiteral("Windows mode identifier %1 is invalid.").arg(target->id);
        return false;
    }
    std::wstring device;
    if (!displayId.isEmpty()) device = displayId.toStdWString();
    const wchar_t *name = device.empty() ? nullptr : device.c_str();
    DEVMODEW targetMode{};
    targetMode.dmSize = sizeof(DEVMODEW);
    if (!EnumDisplaySettingsExW(name, index, &targetMode, 0)) {
        if (errorOut != nullptr) *errorOut = QStringLiteral("Windows mode %1 is no longer available.").arg(target->id);
        return false;
    }
    const LONG result = ChangeDisplaySettingsExW(name, &targetMode, nullptr, CDS_FULLSCREEN, nullptr);
    if (result != DISP_CHANGE_SUCCESSFUL) {
        if (errorOut != nullptr) *errorOut = winErrorPrefix(QStringLiteral("ChangeDisplaySettingsExW failed"), result);
        return false;
    }
    const QString key = displayId.isEmpty() ? QStringLiteral("") : displayId;
    if (!d_->originals.contains(key)) {
        d_->originals.insert(key, current);
        DisplayMode original;
        for (const DisplayMode &mode : modes) {
            if (mode.isCurrent) {
                original.id = mode.id;
                break;
            }
        }
        original.widthPx = static_cast<int>(current.dmPelsWidth);
        original.heightPx = static_cast<int>(current.dmPelsHeight);
        original.refreshHz = currentRefresh;
        original.isCurrent = true;
        originalModes_.insert(key, original);
    }
    return true;
}

bool Win32DisplayModeController::restoreOriginalMode(const QString &displayId, QString *errorOut)
{
    const QString key = displayId.isEmpty() ? QStringLiteral("") : displayId;
    if (!d_->originals.contains(key)) return true;
    std::wstring device;
    if (!displayId.isEmpty()) device = displayId.toStdWString();
    const wchar_t *name = device.empty() ? nullptr : device.c_str();
    DEVMODEW original = d_->originals.value(key);
    original.dmSize = sizeof(DEVMODEW);
    const LONG result = ChangeDisplaySettingsExW(name, &original, nullptr, 0, nullptr);
    if (result != DISP_CHANGE_SUCCESSFUL) {
        if (errorOut != nullptr) *errorOut = winErrorPrefix(QStringLiteral("ChangeDisplaySettingsExW restore failed"), result);
        return false;
    }
    d_->originals.remove(key);
    originalModes_.remove(key);
    return true;
}

} // namespace baander::playback

#endif
