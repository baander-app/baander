#include "playback/display_mode_controller.h"

#include <QSignalSpy>
#include <QTest>

#include <cmath>

using namespace Qt::StringLiterals;
using namespace baander::playback;

namespace {

DisplayMode mode(const QString &id, int width, int height, double refresh, bool current = false)
{
    DisplayMode result;
    result.id = id;
    result.widthPx = width;
    result.heightPx = height;
    result.refreshHz = refresh;
    result.isCurrent = current;
    return result;
}

QList<DisplayMode> tvModes(bool with23 = true, bool with119 = true)
{
    QList<DisplayMode> modes;
    modes.append(mode(u"60"_s, 3840, 2160, 60.0, true));
    if (with23) modes.append(mode(u"23"_s, 3840, 2160, 23.976));
    modes.append(mode(u"24"_s, 3840, 2160, 24.0));
    modes.append(mode(u"50"_s, 3840, 2160, 50.0));
    modes.append(mode(u"59"_s, 3840, 2160, 59.94));
    if (with119) modes.append(mode(u"119"_s, 3840, 2160, 119.88));
    return modes;
}

const QString dualRateOutput = QStringLiteral(
    "Output: 1 DP-2\n"
    "\tenabled\n"
    "\tconnected\n"
    "\tGeometry: 2560,0 3840x2160\n"
    "\tModes:  1:3840x2160@60.00*!  2:3840x2160@23.976  3:3840x2160@24.00  4:3840x2160@59.94  5:3840x2160@50.00\n");

class FakeDisplayModeController final : public DisplayModeController
{
public:
    bool isSupported() const override { return supported; }

    QList<DisplayMode> availableModes(const QString &displayId) const override
    {
        return modes.value(displayId);
    }

    bool switchToRefreshRate(const QString &displayId, double targetFps, double toleranceRatio,
                             QString *appliedModeId, QString *errorOut) override
    {
        switches.append(displayId);
        if (appliedModeId != nullptr) appliedModeId->clear();
        QList<DisplayMode> &list = modes[displayId];
        const std::optional<DisplayMode> target = matchMode(list, targetFps, toleranceRatio);
        if (!target) {
            if (errorOut != nullptr) *errorOut = QStringLiteral("no match");
            return false;
        }
        if (appliedModeId != nullptr) *appliedModeId = target->id;
        DisplayMode *current = nullptr;
        for (DisplayMode &candidate : list) {
            if (candidate.isCurrent) {
                current = &candidate;
                break;
            }
        }
        if (current == nullptr) {
            if (errorOut != nullptr) *errorOut = QStringLiteral("no current");
            return false;
        }
        if (current->id != target->id) {
            if (!originalModes_.contains(displayId)) originalModes_.insert(displayId, *current);
            for (DisplayMode &candidate : list) candidate.isCurrent = candidate.id == target->id;
        }
        return true;
    }

    bool restoreOriginalMode(const QString &displayId, QString *errorOut = nullptr) override
    {
        restores.append(displayId);
        Q_UNUSED(errorOut);
        if (!originalModes_.contains(displayId)) return true;
        const DisplayMode original = originalModes_.take(displayId);
        for (DisplayMode &candidate : modes[displayId]) {
            candidate.isCurrent = candidate.id == original.id;
        }
        return true;
    }

    QString backendName() const override { return QStringLiteral("fake"); }

    bool hasOriginal(const QString &displayId) const { return originalModes_.contains(displayId); }
    DisplayMode original(const QString &displayId) const { return originalModes_.value(displayId); }

    QHash<QString, QList<DisplayMode>> modes;
    QStringList switches;
    QStringList restores;
    bool supported = true;
};

} // namespace

class DisplayModeControllerTest : public QObject
{
    Q_OBJECT

private slots:
    void matchesExactResolutionAndPrefersOneTimes()
    {
        const auto exact = DisplayModeController::matchMode(tvModes(), 24000.0 / 1001.0);
        QVERIFY(exact.has_value());
        QCOMPARE(exact->id, u"23"_s);

        QList<DisplayMode> onlyFive = tvModes(false, true);
        const auto multiple = DisplayModeController::matchMode(onlyFive, 24000.0 / 1001.0);
        QVERIFY(multiple.has_value());
        QCOMPARE(multiple->id, u"119"_s);

        QList<DisplayMode> resolutions;
        resolutions.append(mode(u"current"_s, 3840, 2160, 60.0, true));
        resolutions.append(mode(u"other-resolution"_s, 1920, 1080, 23.976));
        const auto sameResolution = DisplayModeController::matchMode(
            [&] {
                QList<DisplayMode> list = resolutions;
                list.append(mode(u"same-resolution"_s, 3840, 2160, 23.976));
                return list;
            }(),
            24000.0 / 1001.0);
        QVERIFY(sameResolution.has_value());
        QCOMPARE(sameResolution->id, u"same-resolution"_s);

        // When the exact resolution has no matching rate, the shared matcher falls back to
        // another resolution instead of failing.
        const auto fallback = DisplayModeController::matchMode(resolutions, 24000.0 / 1001.0);
        QVERIFY(fallback.has_value());
        QCOMPARE(fallback->id, u"other-resolution"_s);
    }

    void prefersACloserHighRefreshMultipleButNotATie()
    {
        QList<DisplayMode> modes;
        modes.append(mode(u"current"_s, 3840, 2160, 60.0, true));
        modes.append(mode(u"23.98"_s, 3840, 2160, 23.98));
        modes.append(mode(u"119.88"_s, 3840, 2160, 119.88));
        const auto closest = DisplayModeController::matchMode(modes, 23.976);
        QVERIFY(closest.has_value());
        // 119.88 is exact 5x; 23.98 is slightly off so the closer multiple wins.
        QCOMPARE(closest->id, u"119.88"_s);

        modes.append(mode(u"23.976"_s, 3840, 2160, 23.976));
        const auto tie = DisplayModeController::matchMode(modes, 23.976);
        QVERIFY(tie.has_value());
        // Equal error prefers the native 1x rate over the high-refresh multiple.
        QCOMPARE(tie->id, u"23.976"_s);
    }

    void enforcesTheRelativeToleranceAtFiveHundredthsOfAPercent()
    {
        QList<DisplayMode> modes;
        modes.append(mode(u"current"_s, 3840, 2160, 60.0, true));
        modes.append(mode(u"24"_s, 3840, 2160, 24.0));
        QVERIFY(!DisplayModeController::matchMode(modes, 24000.0 / 1001.0).has_value());
        QVERIFY(DisplayModeController::matchMode(modes, 23.989).has_value());
        QVERIFY(!DisplayModeController::matchMode(modes, 23.987).has_value());
        QVERIFY(!DisplayModeController::matchMode(modes, 0.0).has_value());
        QVERIFY(!DisplayModeController::matchMode(modes, -24.0).has_value());
    }

    void kscreenBackendSwitchesRetainsOriginalPerDisplayAndRestoresOnDestruction()
    {
        QStringList commands;
        const auto runner = [&](const QStringList &arguments) {
            commands.append(arguments.join(QLatin1Char(' ')));
            CommandResult result;
            result.started = true;
            result.exitCode = 0;
            if (arguments == QStringList{QStringLiteral("-o")}) result.standardOutput = dualRateOutput;
            return result;
        };
        {
            KScreenDisplayModeController controller(runner);
            QCOMPARE(controller.backendName(), u"kscreen-doctor"_s);
            QVERIFY(controller.isSupported());
            const QList<DisplayMode> modes = controller.availableModes(u"DP-2"_s);
            QCOMPARE(modes.size(), 5);
            QVERIFY(modes.first().isCurrent);
            QCOMPARE(controller.availableModes(u"HDMI-9"_s).size(), 0);

            QString applied;
            QString error;
            QVERIFY2(controller.switchToRefreshRate(u"DP-2"_s, 24000.0 / 1001.0,
                                                    DisplayModeController::kMaxRelativeDifference,
                                                    &applied, &error),
                     qPrintable(error));
            QCOMPARE(applied, u"2"_s);
            QCOMPARE(commands.last(), u"output.DP-2.mode.2"_s);
            const int readsAfterFirst = commands.count(u"-o"_s);
            QCOMPARE(commands.last(), u"output.DP-2.mode.2"_s);

            QVERIFY2(controller.switchToRefreshRate(u"DP-2"_s, 50.0,
                                                    DisplayModeController::kMaxRelativeDifference,
                                                    &applied, &error),
                     qPrintable(error));
            QCOMPARE(applied, u"5"_s);
            QCOMPARE(commands.count(u"-o"_s), readsAfterFirst + 1);
            QCOMPARE(commands.last(), u"output.DP-2.mode.5"_s);
        }
        // The first original mode (60 Hz id 1) is retained across switches and restored on
        // destruction, not the last target mode.
        QCOMPARE(commands.last(), u"output.DP-2.mode.1"_s);
    }

    void kscreenReportsTheExistingErrorMessages()
    {
        const auto runner = [](const QStringList &arguments) {
            CommandResult result;
            result.started = true;
            result.exitCode = 0;
            if (arguments == QStringList{QStringLiteral("-o")}) result.standardOutput = dualRateOutput;
            return result;
        };
        KScreenDisplayModeController controller(runner);
        QString error;
        QVERIFY(!controller.switchToRefreshRate(u"HDMI-9"_s, 24.0, 0.0005, nullptr, &error));
        QCOMPARE(error, u"Output HDMI-9 is not listed by kscreen-doctor."_s);
        QVERIFY(!controller.switchToRefreshRate(u"DP-2"_s, 33.3, 0.0005, nullptr, &error));
        QVERIFY(error.contains(u"No display mode matches"_s));
        QVERIFY(!controller.switchToRefreshRate(u"DP-2"_s, -1.0, 0.0005, nullptr, &error));
        QCOMPARE(error, u"The video frame rate is invalid."_s);
        const auto refusing = [&runner](const QStringList &arguments) {
            CommandResult result = runner(arguments);
            if (arguments != QStringList{QStringLiteral("-o")}) {
                result.exitCode = 1;
                result.error = u"mode refused"_s;
            }
            return result;
        };
        KScreenDisplayModeController refused(refusing);
        QVERIFY(!refused.switchToRefreshRate(u"DP-2"_s, 24.0, 0.0005, nullptr, &error));
        QCOMPARE(error, u"mode refused"_s);
    }

    void fakeControllerFeedsEngineAndRestoresOnShutdown()
    {
        FakeDisplayModeController controller;
        controller.modes.insert(u"DP-2"_s, tvModes());
        controller.modes.insert(u"HDMI-A-1"_s, [] {
            QList<DisplayMode> list;
            list.append(mode(u"1"_s, 1920, 1080, 60.0, true));
            list.append(mode(u"2"_s, 1920, 1080, 24.0));
            return list;
        }());
        QCOMPARE(controller.backendName(), u"fake"_s);
        QString applied;
        QString error;
        QVERIFY(controller.switchToRefreshRate(u"DP-2"_s, 23.976, 0.0005, &applied, &error));
        QCOMPARE(applied, u"23"_s);
        QVERIFY(controller.switchToRefreshRate(u"DP-2"_s, 50.0, 0.0005, &applied, &error));
        QCOMPARE(applied, u"50"_s);
        QVERIFY(controller.hasOriginal(u"DP-2"_s));
        QCOMPARE(controller.original(u"DP-2"_s).id, u"60"_s);
        QVERIFY(controller.restoreOriginalMode(u"DP-2"_s));
        QVERIFY(!controller.hasOriginal(u"DP-2"_s));
    }
};

QTEST_GUILESS_MAIN(DisplayModeControllerTest)
#include "tst_display_mode_controller.moc"
