#pragma once

#include <QList>
#include <QString>
#include <QStringList>

#include <functional>
#include <optional>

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

struct RefreshRatePlan
{
    QString outputName;
    OutputMode previous;
    OutputMode target;

    bool needsSwitch() const { return !target.id.isEmpty() && target.id != previous.id; }
};

/** Parses the output and mode listing of `kscreen-doctor -o`. */
QList<OutputInfo> parseKscreenDoctorOutput(const QString &text);
std::optional<OutputMode> closestOutputMode(const OutputInfo &output, double videoFrameRate);
CommandResult runKscreenDoctor(const QStringList &arguments);

/**
 * Matches a video frame rate to an output mode over `kscreen-doctor`, accepting only a
 * mode within 0.05 % of the video rate, and switches/restores the mode through it.
 */
class RefreshRateController
{
public:
    static constexpr double kMaxRelativeDifference = 0.0005;

    explicit RefreshRateController(CommandRunner runner = {});

    void setRunner(CommandRunner runner);
    QList<OutputInfo> outputs(QString *error = nullptr) const;
    std::optional<RefreshRatePlan> plan(double videoFrameRate, const QString &outputName = {},
                                        QString *error = nullptr) const;
    bool switchTo(const RefreshRatePlan &plan, QString *error = nullptr) const;
    bool restore(const RefreshRatePlan &plan, QString *error = nullptr) const;

private:
    CommandResult run(const QStringList &arguments) const;

    CommandRunner runner_;
};

} // namespace baander::playback
