#pragma once

#include <QList>
#include <QString>
#include <QStringList>

#include <functional>

namespace baander::playback {

struct OutputMode
{
    QString id;
    int width = 0;
    int height = 0;
    double rateHz = 0;
    bool current = false;
};

struct OutputInfo
{
    QString name;
    QList<OutputMode> modes;
    QString currentModeId;
};

struct CommandResult
{
    bool started = false;
    int exitCode = -1;
    QString standardOutput;
    QString error;

    bool succeeded() const { return started && exitCode == 0; }
};

using CommandRunner = std::function<CommandResult(const QStringList &arguments)>;

/** Parses the output and mode listing of `kscreen-doctor -o`. */
QList<OutputInfo> parseKscreenDoctorOutput(const QString &text);
CommandResult runKscreenDoctor(const QStringList &arguments);

} // namespace baander::playback
