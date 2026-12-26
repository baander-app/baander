#include "desktop/desktop_settings.h"
#include "desktop/window_placement.h"

#include <QGuiApplication>
#include <QScreen>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>

using namespace baander::desktop;

class WindowPlacementTest : public QObject
{
    Q_OBJECT

private slots:
    void aWindowIsFittedIntoItsScreen_data()
    {
        QTest::addColumn<QRect>("stored");
        QTest::addColumn<QRect>("expected");
        QTest::newRow("on the first screen") << QRect(100, 50, 1000, 700) << QRect(100, 50, 1000, 700);
        QTest::newRow("on the second screen") << QRect(2000, 200, 1000, 700) << QRect(2000, 200, 1000, 700);
        QTest::newRow("mostly on the second screen") << QRect(1800, 100, 1000, 700) << QRect(1920, 100, 1000, 700);
        QTest::newRow("larger than its screen") << QRect(0, 0, 2560, 1440) << QRect(0, 0, 1920, 1040);
        QTest::newRow("over the lower right edge") << QRect(4000, 1300, 800, 600) << QRect(3680, 840, 800, 600);
    }

    void aWindowIsFittedIntoItsScreen()
    {
        QFETCH(QRect, stored);
        QFETCH(QRect, expected);
        const WindowPlace place = fittedInto({.size = stored.size(), .position = stored.topLeft()}, screens_);
        QCOMPARE(place.size, expected.size());
        QCOMPARE(place.position, std::optional(expected.topLeft()));
    }

    void aPlaceOfAMissingScreenIsForgotten()
    {
        const WindowPlace place = fittedInto({.size = {2400, 1300}, .position = QPoint(6000, 0), .maximized = true}, screens_);
        QCOMPARE(place, (WindowPlace{.size = {1920, 1040}, .position = std::nullopt, .maximized = true}));
    }

    void aWindowWithoutAPlaceFitsTheLargestScreen()
    {
        QCOMPARE(fittedInto({.size = {2400, 1300}}, screens_).size, QSize(2400, 1300));
        QCOMPARE(fittedInto({.size = {3000, 1300}}, screens_).size, QSize(2560, 1300));
    }

    void theNextStartOpensTheWindowWhereItWas()
    {
        const QTemporaryDir directory;
        const QString file = directory.filePath(QStringLiteral("desktop.ini"));
        const QPoint corner = QGuiApplication::primaryScreen()->availableGeometry().topLeft();
        {
            DesktopSettings settings(file);
            WindowPlacement placement(settings);
            QWindow window;
            window.setFlags(Qt::FramelessWindowHint);
            window.resize(500, 400);
            QVERIFY(!placement.restore(&window));
            QCOMPARE(window.size(), QSize(500, 400));
            window.show();
            window.setGeometry(QRect(corner + QPoint(40, 30), QSize(600, 450)));
            QTRY_COMPARE(settings.windowPlace().size, QSize(600, 450));
            window.showMaximized();
            QTRY_VERIFY(settings.windowPlace().maximized);
            // What the window goes back to stays known, and full screen changes nothing.
            window.showFullScreen();
            QTest::qWait(700);
            QCOMPARE(settings.windowPlace(), (WindowPlace{.size = {600, 450}, .position = corner + QPoint(40, 30), .maximized = true}));
        }
        DesktopSettings settings(file);
        WindowPlacement placement(settings);
        QWindow window;
        window.setFlags(Qt::FramelessWindowHint);
        window.resize(500, 400);
        QVERIFY(placement.restore(&window));
        QCOMPARE(window.geometry(), QRect(corner + QPoint(40, 30), QSize(600, 450)));
    }

    void aChangeJustBeforeTheWindowGoesIsKept_data()
    {
        QTest::addColumn<bool>("closes");
        QTest::newRow("closed") << true;
        QTest::newRow("hidden to the tray") << false;
    }

    void aChangeJustBeforeTheWindowGoesIsKept()
    {
        QFETCH(bool, closes);
        const QTemporaryDir directory;
        DesktopSettings settings(directory.filePath(QStringLiteral("desktop.ini")));
        WindowPlacement placement(settings);
        QWindow window;
        window.setFlags(Qt::FramelessWindowHint);
        window.resize(500, 400);
        placement.restore(&window);
        window.show();
        QVERIFY(QTest::qWaitForWindowExposed(&window));
        QSignalSpy resized(&window, &QWindow::heightChanged);
        window.resize(620, 480);
        QTRY_COMPARE(resized.size(), 1);
        if (closes) window.close();
        else window.hide();
        QCOMPARE(settings.windowPlace().size, QSize(620, 480));
    }

private:
    const QList<QRect> screens_{QRect(0, 0, 1920, 1040), QRect(1920, 0, 2560, 1440)};
};

QTEST_MAIN(WindowPlacementTest)
#include "tst_window_placement.moc"
