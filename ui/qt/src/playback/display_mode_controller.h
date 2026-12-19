#pragma once

#include "playback/refresh_rate.h"

#include <QHash>
#include <QList>
#include <QString>

#include <memory>
#include <optional>

namespace baander::playback {

struct DisplayMode
{
    QString id;
    int widthPx = 0;
    int heightPx = 0;
    double refreshHz = 0;
    bool isCurrent = false;
};

/**
 * Switches a display to a mode matching a video's frame rate and restores the original
 * pre-playback mode. The base class owns the platform-independent tolerance matching and
 * remembers the first original mode per display so back-to-back videos restore correctly.
 */
class DisplayModeController
{
public:
    static constexpr double kMaxRelativeDifference = 0.0005;

    virtual ~DisplayModeController() = default;

    virtual bool isSupported() const = 0;
    virtual QList<DisplayMode> availableModes(const QString &displayId) const = 0;
    virtual bool switchToRefreshRate(const QString &displayId, double targetFps,
                                     double toleranceRatio = kMaxRelativeDifference,
                                     QString *appliedModeId = nullptr,
                                     QString *errorOut = nullptr) = 0;
    virtual bool restoreOriginalMode(const QString &displayId, QString *errorOut = nullptr) = 0;
    virtual QString backendName() const = 0;

    /** Shared tolerance and integer-multiple matcher used by every backend. */
    static std::optional<DisplayMode> matchMode(const QList<DisplayMode> &modes, double targetFps,
                                                double toleranceRatio = kMaxRelativeDifference);

protected:
    QHash<QString, DisplayMode> originalModes_;
};

/** Linux KWin/Wayland backend using `kscreen-doctor`. */
class KScreenDisplayModeController final : public DisplayModeController
{
public:
    explicit KScreenDisplayModeController(CommandRunner runner = {});
    ~KScreenDisplayModeController() override;

    bool isSupported() const override { return supported_; }
    QList<DisplayMode> availableModes(const QString &displayId) const override;
    bool switchToRefreshRate(const QString &displayId, double targetFps,
                             double toleranceRatio = kMaxRelativeDifference,
                             QString *appliedModeId = nullptr,
                             QString *errorOut = nullptr) override;
    bool restoreOriginalMode(const QString &displayId, QString *errorOut = nullptr) override;
    QString backendName() const override { return QStringLiteral("kscreen-doctor"); }

private:
    bool readOutput(const QString &displayId, OutputInfo *output, QString *error) const;
    CommandRunner runner_;
    bool supported_ = false;
};

/** macOS CoreGraphics backend. */
class CoreGraphicsDisplayModeController final : public DisplayModeController
{
public:
    CoreGraphicsDisplayModeController();
    ~CoreGraphicsDisplayModeController() override;

    bool isSupported() const override;
    QList<DisplayMode> availableModes(const QString &displayId) const override;
    bool switchToRefreshRate(const QString &displayId, double targetFps,
                             double toleranceRatio = kMaxRelativeDifference,
                             QString *appliedModeId = nullptr,
                             QString *errorOut = nullptr) override;
    bool restoreOriginalMode(const QString &displayId, QString *errorOut = nullptr) override;
    QString backendName() const override { return QStringLiteral("coregraphics"); }

private:
    struct Private;
    std::unique_ptr<Private> d_;
};

/** Windows Win32/User32 backend. */
class Win32DisplayModeController final : public DisplayModeController
{
public:
    Win32DisplayModeController();
    ~Win32DisplayModeController() override;

    bool isSupported() const override;
    QList<DisplayMode> availableModes(const QString &displayId) const override;
    bool switchToRefreshRate(const QString &displayId, double targetFps,
                             double toleranceRatio = kMaxRelativeDifference,
                             QString *appliedModeId = nullptr,
                             QString *errorOut = nullptr) override;
    bool restoreOriginalMode(const QString &displayId, QString *errorOut = nullptr) override;
    QString backendName() const override { return QStringLiteral("win32"); }

private:
    struct Private;
    std::unique_ptr<Private> d_;
};

/** Platform default: CoreGraphics on macOS, Win32 on Windows, kscreen-doctor elsewhere. */
std::unique_ptr<DisplayModeController> createPlatformDisplayModeController();

} // namespace baander::playback
