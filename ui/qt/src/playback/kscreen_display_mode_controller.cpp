#include "playback/display_mode_controller.h"

#include <QStandardPaths>

#include <cmath>

namespace baander::playback {

namespace {

QList<DisplayMode> displayModesFromOutput(const OutputInfo &output)
{
    QList<DisplayMode> modes;
    for (const OutputMode &mode : output.modes) {
        DisplayMode entry;
        entry.id = mode.id;
        entry.widthPx = mode.width;
        entry.heightPx = mode.height;
        entry.refreshHz = mode.rateHz;
        entry.isCurrent = mode.id == output.currentModeId || mode.current;
        modes.append(entry);
    }
    return modes;
}

} // namespace

KScreenDisplayModeController::KScreenDisplayModeController(CommandRunner runner)
    : runner_(std::move(runner))
{
    supported_ = runner_ != nullptr
        || !QStandardPaths::findExecutable(QStringLiteral("kscreen-doctor")).isEmpty();
    if (!runner_) {
        runner_ = [](const QStringList &arguments) { return runKscreenDoctor(arguments); };
    }
}

KScreenDisplayModeController::~KScreenDisplayModeController()
{
    const QStringList keys = originalModes_.keys();
    for (const QString &key : keys) restoreOriginalMode(key);
}

bool KScreenDisplayModeController::readOutput(const QString &displayId, OutputInfo *output,
                                              QString *error) const
{
    const CommandResult result = runner_({QStringLiteral("-o")});
    if (!result.succeeded()) {
        if (error != nullptr) {
            *error = result.error.isEmpty()
                ? QStringLiteral("kscreen-doctor -o failed with status %1.").arg(result.exitCode)
                : result.error;
        }
        return false;
    }
    const QList<OutputInfo> outputs = parseKscreenDoctorOutput(result.standardOutput);
    if (outputs.isEmpty()) {
        if (error != nullptr) *error = QStringLiteral("kscreen-doctor reported no outputs.");
        return false;
    }
    const OutputInfo *chosen = nullptr;
    if (!displayId.isEmpty()) {
        for (const OutputInfo &candidate : outputs) {
            if (candidate.name.compare(displayId, Qt::CaseInsensitive) == 0) {
                chosen = &candidate;
                break;
            }
        }
        if (chosen == nullptr) {
            if (error != nullptr) {
                *error = QStringLiteral("Output %1 is not listed by kscreen-doctor.").arg(displayId);
            }
            return false;
        }
    } else {
        for (const OutputInfo &candidate : outputs) {
            if (!candidate.currentModeId.isEmpty()) {
                chosen = &candidate;
                break;
            }
        }
        if (chosen == nullptr) chosen = &outputs.first();
    }
    if (output != nullptr) *output = *chosen;
    return true;
}

QList<DisplayMode> KScreenDisplayModeController::availableModes(const QString &displayId) const
{
    OutputInfo output;
    if (!readOutput(displayId, &output, nullptr)) return {};
    return displayModesFromOutput(output);
}

bool KScreenDisplayModeController::switchToRefreshRate(const QString &displayId, double targetFps,
                                                       double toleranceRatio,
                                                       QString *appliedModeId, QString *errorOut)
{
    if (appliedModeId != nullptr) appliedModeId->clear();
    if (!supported_) {
        if (errorOut != nullptr) *errorOut = QStringLiteral("kscreen-doctor is not available.");
        return false;
    }
    if (!std::isfinite(targetFps) || targetFps <= 0) {
        if (errorOut != nullptr) *errorOut = QStringLiteral("The video frame rate is invalid.");
        return false;
    }
    OutputInfo output;
    QString error;
    if (!readOutput(displayId, &output, &error)) {
        if (errorOut != nullptr) *errorOut = error;
        return false;
    }
    const QList<DisplayMode> modes = displayModesFromOutput(output);
    if (modes.isEmpty()) {
        if (errorOut != nullptr) *errorOut = QStringLiteral("kscreen-doctor reported no outputs.");
        return false;
    }
    const std::optional<DisplayMode> target = DisplayModeController::matchMode(modes, targetFps, toleranceRatio);
    if (!target) {
        if (errorOut != nullptr) {
            *errorOut = QStringLiteral("No display mode matches %1 fps within tolerance.").arg(targetFps);
        }
        return false;
    }
    const DisplayMode *current = nullptr;
    for (const DisplayMode &mode : modes) {
        if (mode.isCurrent) {
            current = &mode;
            break;
        }
    }
    if (current == nullptr) {
        if (errorOut != nullptr) *errorOut = QStringLiteral("Output %1 has no known current mode.").arg(output.name);
        return false;
    }
    if (appliedModeId != nullptr) *appliedModeId = target->id;
    if (target->id == current->id) return true;

    const QString key = output.name;
    const CommandResult result = runner_({QStringLiteral("output.%1.mode.%2").arg(output.name, target->id)});
    if (!result.succeeded()) {
        if (errorOut != nullptr) {
            *errorOut = result.error.isEmpty()
                ? QStringLiteral("kscreen-doctor could not switch to mode %1.").arg(target->id)
                : result.error;
        }
        return false;
    }
    if (!originalModes_.contains(key)) originalModes_.insert(key, *current);
    return true;
}

bool KScreenDisplayModeController::restoreOriginalMode(const QString &displayId, QString *errorOut)
{
    QString key;
    if (!displayId.isEmpty()) {
        for (const QString &candidate : originalModes_.keys()) {
            if (candidate.compare(displayId, Qt::CaseInsensitive) == 0) {
                key = candidate;
                break;
            }
        }
        if (key.isEmpty()) key = displayId;
    } else if (originalModes_.size() == 1) {
        key = originalModes_.keys().first();
    } else {
        OutputInfo output;
        if (!readOutput(QString(), &output, nullptr)) return true;
        key = output.name;
        for (const QString &candidate : originalModes_.keys()) {
            if (candidate.compare(key, Qt::CaseInsensitive) == 0) {
                key = candidate;
                break;
            }
        }
    }
    if (!originalModes_.contains(key)) return true;
    const DisplayMode original = originalModes_.value(key);
    const CommandResult result = runner_({QStringLiteral("output.%1.mode.%2").arg(key, original.id)});
    if (!result.succeeded()) {
        if (errorOut != nullptr) {
            *errorOut = result.error.isEmpty()
                ? QStringLiteral("kscreen-doctor could not restore mode %1.").arg(original.id)
                : result.error;
        }
        return false;
    }
    originalModes_.remove(key);
    return true;
}

} // namespace baander::playback
