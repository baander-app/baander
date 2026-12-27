#include "desktop/desktop_appearance.h"
#include "desktop/desktop_settings.h"

#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>

using baander::desktop::DesktopAppearance;
using baander::desktop::DesktopSettings;

class DesktopAppearanceTest : public QObject
{
    Q_OBJECT

private slots:
    void init()
    {
        directory_ = std::make_unique<QTemporaryDir>();
        file_ = directory_->filePath(QStringLiteral("desktop.ini"));
    }

    void aFirstStartFollowsTheSystem()
    {
        DesktopSettings settings(file_);
        DesktopAppearance appearance(settings);
        QCOMPARE(appearance.mood(), QStringLiteral("dark"));
        QVERIFY(appearance.accent().isEmpty());
        QSignalSpy changed(&appearance, &DesktopAppearance::changed);
        appearance.setSystemLight(true);
        QCOMPARE(changed.count(), 1);
        QCOMPARE(appearance.mood(), QStringLiteral("balanced"));
        // The server says so for an account that has never chosen too.
        appearance.readMood(QStringLiteral("dark"));
        QCOMPARE(appearance.mood(), QStringLiteral("balanced"));
    }

    void theNextStartKnowsOfEastAsianText()
    {
        QVERIFY(!DesktopSettings(file_).showsEastAsian());
        QVERIFY(DesktopSettings(file_).setShowsEastAsian());
        QVERIFY(DesktopSettings(file_).showsEastAsian());
    }

    void theNextStartHasTheThemeOfTheAccount()
    {
        {
            DesktopSettings settings(file_);
            DesktopAppearance appearance(settings);
            appearance.readMood(QStringLiteral("warm"));
            appearance.setAccent(QStringLiteral("rose"));
        }
        DesktopSettings settings(file_);
        DesktopAppearance appearance(settings);
        QCOMPARE(appearance.mood(), QStringLiteral("warm"));
        QCOMPARE(appearance.accent(), QStringLiteral("rose"));
        QVERIFY(!appearance.followsSystem());
    }

    void aPickedMoodStaysWhateverTheSystemHas()
    {
        {
            DesktopSettings settings(file_);
            DesktopAppearance appearance(settings);
            QVERIFY(appearance.followsSystem());
            appearance.setSystemLight(true);
            appearance.chooseMood(QStringLiteral("dark"));
            QVERIFY(!appearance.followsSystem());
            QCOMPARE(appearance.mood(), QStringLiteral("dark"));
        }
        DesktopSettings settings(file_);
        DesktopAppearance appearance(settings);
        appearance.setSystemLight(true);
        QCOMPARE(appearance.mood(), QStringLiteral("dark"));
    }

    void theSwitchTakesTheLightMoodOfTheAccountByDay()
    {
        DesktopSettings settings(file_);
        DesktopAppearance appearance(settings);
        appearance.chooseMood(QStringLiteral("cool"));
        QVERIFY(appearance.setFollowsSystem(true));
        QCOMPARE(appearance.mood(), QStringLiteral("dark"));
        appearance.setSystemLight(true);
        QCOMPARE(appearance.mood(), QStringLiteral("cool"));
    }

    void aFileThatCannotBeWrittenLeavesTheSwitchButNotTheMood()
    {
        DesktopSettings settings(directory_->path());
        DesktopAppearance appearance(settings);
        appearance.chooseMood(QStringLiteral("warm"));
        QCOMPARE(appearance.mood(), QStringLiteral("warm"));
        QVERIFY(!appearance.setFollowsSystem(true));
        QVERIFY(!appearance.followsSystem());
    }

private:
    std::unique_ptr<QTemporaryDir> directory_;
    QString file_;
};

QTEST_GUILESS_MAIN(DesktopAppearanceTest)
#include "tst_desktop_appearance.moc"
