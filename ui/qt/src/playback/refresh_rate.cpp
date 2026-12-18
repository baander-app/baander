#include "playback/refresh_rate.h"

#include <QProcess>
#include <QRegularExpression>
#include <QSet>

#include <algorithm>
#include <cmath>
#include <limits>

namespace baander::playback {

namespace {

QString outputNameFromLine(const QString &rest)
{
    const QString trimmed = rest.trimmed();
    const QStringList tokens = trimmed.split(QRegularExpression(QStringLiteral("\\s+")), Qt::SkipEmptyParts);
    if (tokens.isEmpty()) return {};
    if (tokens.size() >= 2) {
        bool numeric = false;
        tokens.first().toInt(&numeric);
        if (numeric) return tokens.at(1);
    }
    return tokens.first();
}

OutputMode modeFromMatch(const QRegularExpressionMatch &match)
{
    OutputMode mode;
    mode.id = match.captured(1);
    mode.width = match.captured(2).toInt();
    mode.height = match.captured(3).toInt();
    mode.rateHz = match.captured(4).toDouble();
    const QString markers = match.captured(5);
    mode.current = markers.contains(QLatin1Char('*'));
    return mode;
}

} // namespace

QList<OutputInfo> parseKscreenDoctorOutput(const QString &text)
{
    QList<OutputInfo> outputs;
    static const QRegularExpression outputLine(
        QStringLiteral("^\\s*Output:\\s*(.+?)\\s*$"));
    static const QRegularExpression modePattern(
        QStringLiteral("(\\d+)\\s*:\\s*(\\d+)\\s*x\\s*(\\d+)\\s*@\\s*([0-9]+(?:\\.[0-9]+)?)\\s*([*!]*)"));
    static const QRegularExpression refreshLine(
        QStringLiteral("^\\s*Refresh Rate:\\s*([0-9]+(?:\\.[0-9]+)?)"));

    QList<QPair<OutputInfo, std::optional<double>>> parsed;
    for (const QString &line : text.split(QLatin1Char('\n'))) {
        const QRegularExpressionMatch outputMatch = outputLine.match(line);
        if (outputMatch.hasMatch()) {
            OutputInfo info;
            info.name = outputNameFromLine(outputMatch.captured(1));
            parsed.append({info, std::nullopt});
            continue;
        }
        if (parsed.isEmpty()) continue;
        const QRegularExpressionMatch refreshMatch = refreshLine.match(line);
        if (refreshMatch.hasMatch()) {
            parsed.last().second = refreshMatch.captured(1).toDouble();
        }
        auto matches = modePattern.globalMatch(line);
        while (matches.hasNext()) {
            const QRegularExpressionMatch modeMatch = matches.next();
            const OutputMode mode = modeFromMatch(modeMatch);
            parsed.last().first.modes.append(mode);
            if (mode.current) parsed.last().first.currentModeId = mode.id;
        }
    }

    for (auto &entry : parsed) {
        OutputInfo &info = entry.first;
        if (info.currentModeId.isEmpty() && entry.second && *entry.second > 0) {
            double bestDifference = std::numeric_limits<double>::max();
            for (const OutputMode &mode : info.modes) {
                const double difference = std::abs(mode.rateHz - *entry.second);
                if (difference < bestDifference) {
                    bestDifference = difference;
                    info.currentModeId = mode.id;
                }
            }
            for (OutputMode &mode : info.modes) {
                mode.current = mode.id == info.currentModeId;
            }
        } else if (!info.currentModeId.isEmpty()) {
            for (OutputMode &mode : info.modes) mode.current = mode.id == info.currentModeId;
        }
        if (!info.name.isEmpty()) outputs.append(info);
    }
    return outputs;
}

std::optional<OutputMode> closestOutputMode(const OutputInfo &output, double videoFrameRate)
{
    if (!std::isfinite(videoFrameRate) || videoFrameRate <= 0) return std::nullopt;
    int currentWidth = 0;
    int currentHeight = 0;
    for (const OutputMode &mode : output.modes) {
        if (mode.id == output.currentModeId) {
            currentWidth = mode.width;
            currentHeight = mode.height;
            break;
        }
    }
    std::optional<OutputMode> best;
    double bestDifference = std::numeric_limits<double>::max();
    for (const OutputMode &mode : output.modes) {
        if (!std::isfinite(mode.rateHz) || mode.rateHz <= 0) continue;
        const double difference = std::abs(mode.rateHz - videoFrameRate) / videoFrameRate;
        if (difference > RefreshRateController::kMaxRelativeDifference + 1e-12) continue;
        const bool closer = difference < bestDifference - 1e-12;
        const bool sameDifference = std::abs(difference - bestDifference) <= 1e-12;
        const bool sameResolution = mode.width == currentWidth && mode.height == currentHeight;
        const bool betterTie = sameDifference && sameResolution
            && !(best->width == currentWidth && best->height == currentHeight);
        if (!best || closer || betterTie) {
            best = mode;
            bestDifference = difference;
        }
    }
    return best;
}

CommandResult runKscreenDoctor(const QStringList &arguments)
{
    CommandResult result;
    QProcess process;
    process.start(QStringLiteral("kscreen-doctor"), arguments);
    if (!process.waitForStarted(5000)) {
        result.error = QStringLiteral("kscreen-doctor could not be started: %1").arg(process.errorString());
        return result;
    }
    result.started = true;
    if (!process.waitForFinished(5000)) {
        result.error = QStringLiteral("kscreen-doctor did not finish in time.");
        process.kill();
        process.waitForFinished(1000);
        return result;
    }
    result.exitCode = process.exitStatus() == QProcess::NormalExit ? process.exitCode() : -1;
    result.standardOutput = QString::fromUtf8(process.readAllStandardOutput());
    if (result.exitCode != 0) {
        const QString errorOutput = QString::fromUtf8(process.readAllStandardError()).trimmed();
        result.error = errorOutput.isEmpty()
            ? QStringLiteral("kscreen-doctor exited with status %1.").arg(result.exitCode)
            : errorOutput;
    }
    return result;
}

RefreshRateController::RefreshRateController(CommandRunner runner)
    : runner_(runner ? std::move(runner)
                     : CommandRunner([](const QStringList &arguments) { return runKscreenDoctor(arguments); }))
{
}

void RefreshRateController::setRunner(CommandRunner runner)
{
    runner_ = runner ? std::move(runner)
                     : CommandRunner([](const QStringList &arguments) { return runKscreenDoctor(arguments); });
}

CommandResult RefreshRateController::run(const QStringList &arguments) const
{
    if (!runner_) {
        CommandResult result;
        result.error = QStringLiteral("No kscreen-doctor runner is configured.");
        return result;
    }
    return runner_(arguments);
}

QList<OutputInfo> RefreshRateController::outputs(QString *error) const
{
    const CommandResult result = run({QStringLiteral("-o")});
    if (!result.succeeded()) {
        if (error != nullptr) {
            *error = result.error.isEmpty()
                ? QStringLiteral("kscreen-doctor -o failed with status %1.").arg(result.exitCode)
                : result.error;
        }
        return {};
    }
    QList<OutputInfo> parsed = parseKscreenDoctorOutput(result.standardOutput);
    if (parsed.isEmpty() && error != nullptr) *error = QStringLiteral("kscreen-doctor reported no outputs.");
    return parsed;
}

std::optional<RefreshRatePlan> RefreshRateController::plan(double videoFrameRate,
                                                          const QString &outputName,
                                                          QString *error) const
{
    if (!std::isfinite(videoFrameRate) || videoFrameRate <= 0) {
        if (error != nullptr) *error = QStringLiteral("The video frame rate is invalid.");
        return std::nullopt;
    }
    const QList<OutputInfo> available = outputs(error);
    if (available.isEmpty()) return std::nullopt;

    const OutputInfo *chosen = nullptr;
    if (!outputName.isEmpty()) {
        for (const OutputInfo &output : available) {
            if (output.name.compare(outputName, Qt::CaseInsensitive) == 0) {
                chosen = &output;
                break;
            }
        }
        if (chosen == nullptr) {
            if (error != nullptr) *error = QStringLiteral("Output %1 is not listed by kscreen-doctor.").arg(outputName);
            return std::nullopt;
        }
    } else {
        for (const OutputInfo &output : available) {
            if (!output.currentModeId.isEmpty()) {
                chosen = &output;
                break;
            }
        }
        if (chosen == nullptr) chosen = &available.first();
    }

    const auto previous = std::find_if(chosen->modes.cbegin(), chosen->modes.cend(),
                                       [&chosen](const OutputMode &mode) { return mode.id == chosen->currentModeId; });
    if (previous == chosen->modes.cend()) {
        if (error != nullptr) {
            *error = QStringLiteral("Output %1 has no known current mode.").arg(chosen->name);
        }
        return std::nullopt;
    }
    const auto target = closestOutputMode(*chosen, videoFrameRate);
    if (!target) return std::nullopt;

    RefreshRatePlan result;
    result.outputName = chosen->name;
    result.previous = *previous;
    result.target = *target;
    return result;
}

bool RefreshRateController::switchTo(const RefreshRatePlan &plan, QString *error) const
{
    if (!plan.needsSwitch()) return true;
    const CommandResult result = run({QStringLiteral("output.%1.mode.%2").arg(plan.outputName, plan.target.id)});
    if (!result.succeeded()) {
        if (error != nullptr) {
            *error = result.error.isEmpty()
                ? QStringLiteral("kscreen-doctor could not switch to mode %1.").arg(plan.target.id)
                : result.error;
        }
        return false;
    }
    return true;
}

bool RefreshRateController::restore(const RefreshRatePlan &plan, QString *error) const
{
    if (!plan.needsSwitch()) return true;
    const CommandResult result = run({QStringLiteral("output.%1.mode.%2").arg(plan.outputName, plan.previous.id)});
    if (!result.succeeded()) {
        if (error != nullptr) {
            *error = result.error.isEmpty()
                ? QStringLiteral("kscreen-doctor could not restore mode %1.").arg(plan.previous.id)
                : result.error;
        }
        return false;
    }
    return true;
}

} // namespace baander::playback
