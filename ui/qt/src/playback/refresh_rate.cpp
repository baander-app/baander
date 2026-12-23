#include "playback/refresh_rate.h"

#include <QProcess>
#include <QRegularExpression>

#include <cmath>
#include <limits>
#include <optional>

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

} // namespace baander::playback
