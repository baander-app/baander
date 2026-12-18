#include "playback/refresh_rate.h"

#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::playback;

namespace {

const QString dualRateOutput = QStringLiteral(
    "Output: 1 DP-2\n"
    "\tenabled\n"
    "\tconnected\n"
    "\tpriority 1\n"
    "\tGeometry: 2560,0 3840x2160\n"
    "\tModes:  1:3840x2160@60.00*!  2:3840x2160@23.976  3:3840x2160@24.00  4:3840x2160@59.94  5:3840x2160@50.00\n");

const QString only24Output = QStringLiteral(
    "Output: 1 HDMI-A-1\n"
    "\tenabled\n"
    "\tModes: 1:1920x1080@60*  2:1920x1080@24\n");

} // namespace

class RefreshRateTest : public QObject
{
    Q_OBJECT

private slots:
    void parsesModesAndCurrentMode()
    {
        const QList<OutputInfo> outputs = parseKscreenDoctorOutput(dualRateOutput);
        QCOMPARE(outputs.size(), 1);
        const OutputInfo &output = outputs.first();
        QCOMPARE(output.name, u"DP-2"_s);
        QCOMPARE(output.currentModeId, u"1"_s);
        QCOMPARE(output.modes.size(), 5);
        QCOMPARE(output.modes.at(0).rateHz, 60.0);
        QVERIFY(output.modes.at(0).current);
        QCOMPARE(output.modes.at(1).rateHz, 23.976);
        QCOMPARE(output.modes.at(1).width, 3840);
        QCOMPARE(output.modes.at(1).height, 2160);
        QVERIFY(!output.modes.at(1).current);
    }

    void parsesModesOnSeparateLinesAndRefreshRateFallback()
    {
        const QString text = QStringLiteral(
            "Output: 1 eDP-1\n"
            "\tenabled\n"
            "\tModes:\n"
            "\t\t1: 1920x1080@60.00\n"
            "\t\t2: 1920x1080@23.976\n"
            "\tRefresh Rate: 60\n");
        const QList<OutputInfo> outputs = parseKscreenDoctorOutput(text);
        QCOMPARE(outputs.size(), 1);
        QCOMPARE(outputs.first().name, u"eDP-1"_s);
        QCOMPARE(outputs.first().modes.size(), 2);
        QCOMPARE(outputs.first().currentModeId, u"1"_s);
    }

    void matchesNearestModeWithinFiveHundredthsOfAPercent()
    {
        const QList<OutputInfo> outputs = parseKscreenDoctorOutput(dualRateOutput);
        const OutputInfo &output = outputs.first();

        const auto ntsc = closestOutputMode(output, 24000.0 / 1001.0);
        QVERIFY(ntsc.has_value());
        QCOMPARE(ntsc->id, u"2"_s);
        QCOMPARE(ntsc->rateHz, 23.976);

        const auto film = closestOutputMode(output, 24.0);
        QVERIFY(film.has_value());
        QCOMPARE(film->id, u"3"_s);
        QCOMPARE(film->rateHz, 24.0);

        const auto sixty = closestOutputMode(output, 60.0);
        QVERIFY(sixty.has_value());
        QCOMPARE(sixty->id, u"1"_s);

        const auto ntscSixty = closestOutputMode(output, 60000.0 / 1001.0);
        QVERIFY(ntscSixty.has_value());
        QCOMPARE(ntscSixty->id, u"4"_s);
    }

    void refusesAModeOutsideTheTolerance()
    {
        const QList<OutputInfo> outputs = parseKscreenDoctorOutput(only24Output);
        QVERIFY(!closestOutputMode(outputs.first(), 24000.0 / 1001.0).has_value());
        const auto film = closestOutputMode(outputs.first(), 24.0);
        QVERIFY(film.has_value());
        QCOMPARE(film->id, u"2"_s);
        QVERIFY(!closestOutputMode(outputs.first(), 25.0).has_value());
    }

    void planSwitchesFromSixtyToTwentyThreePointNineSevenSixAndRestores()
    {
        QStringList calls;
        RefreshRateController controller([&](const QStringList &arguments) {
            calls.append(arguments.join(QLatin1Char(' ')));
            CommandResult result;
            result.started = true;
            result.exitCode = 0;
            if (arguments == QStringList{QStringLiteral("-o")}) result.standardOutput = dualRateOutput;
            return result;
        });

        QString error;
        const auto plan = controller.plan(24000.0 / 1001.0, {}, &error);
        QVERIFY2(plan.has_value(), qPrintable(error));
        QVERIFY(plan->needsSwitch());
        QCOMPARE(plan->outputName, u"DP-2"_s);
        QCOMPARE(plan->previous.id, u"1"_s);
        QCOMPARE(plan->previous.rateHz, 60.0);
        QCOMPARE(plan->target.id, u"2"_s);
        QCOMPARE(calls, QStringList({u"-o"_s}));

        QVERIFY2(controller.switchTo(*plan, &error), qPrintable(error));
        QCOMPARE(calls.last(), u"output.DP-2.mode.2"_s);
        QVERIFY2(controller.restore(*plan, &error), qPrintable(error));
        QCOMPARE(calls.last(), u"output.DP-2.mode.1"_s);
    }

    void planUsesTwentyFourForTwentyFourFpsWhenBothModesExist()
    {
        QStringList calls;
        RefreshRateController controller([&](const QStringList &arguments) {
            calls.append(arguments.join(QLatin1Char(' ')));
            CommandResult result;
            result.started = true;
            result.exitCode = 0;
            if (arguments == QStringList{QStringLiteral("-o")}) result.standardOutput = dualRateOutput;
            return result;
        });
        QString error;
        const auto plan = controller.plan(24.0, {}, &error);
        QVERIFY2(plan.has_value(), qPrintable(error));
        QCOMPARE(plan->target.id, u"3"_s);
        QCOMPARE(plan->target.rateHz, 24.0);
    }

    void planDoesNothingWhenNoModeMatches()
    {
        RefreshRateController controller([](const QStringList &arguments) {
            CommandResult result;
            result.started = true;
            result.exitCode = 0;
            if (arguments == QStringList{QStringLiteral("-o")}) result.standardOutput = only24Output;
            return result;
        });
        QString error;
        const auto plan = controller.plan(24000.0 / 1001.0, {}, &error);
        QVERIFY(!plan.has_value());
        QVERIFY(error.isEmpty());
    }

    void switchFailureIsReported()
    {
        RefreshRateController controller([](const QStringList &arguments) {
            CommandResult result;
            result.started = true;
            if (arguments == QStringList{QStringLiteral("-o")}) {
                result.exitCode = 0;
                result.standardOutput = dualRateOutput;
            } else {
                result.exitCode = 1;
                result.error = u"mode refused"_s;
            }
            return result;
        });
        QString error;
        const auto plan = controller.plan(24000.0 / 1001.0, {}, &error);
        QVERIFY(plan.has_value());
        QVERIFY(!controller.switchTo(*plan, &error));
        QCOMPARE(error, u"mode refused"_s);
    }
};

QTEST_GUILESS_MAIN(RefreshRateTest)
#include "tst_refresh_rate.moc"
