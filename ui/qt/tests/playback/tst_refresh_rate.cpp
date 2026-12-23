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
};

QTEST_GUILESS_MAIN(RefreshRateTest)
#include "tst_refresh_rate.moc"
