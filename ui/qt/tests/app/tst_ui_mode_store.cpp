#include "app/ui_mode_store.h"

#include <QDir>
#include <QFile>
#include <QProcessEnvironment>
#include <QSettings>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;
using baander::app::UiModeStore;

class UiModeStoreTest : public QObject
{
    Q_OBJECT

private slots:
    void defaultsToDesktopOnANormalDesktopSession()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = QDir(directory.path()).filePath(u"desktop.ini"_s);
        QProcessEnvironment env;
        env.insert(u"HOME"_s, directory.path());
        UiModeStore store(path, QString(), env);
        QCOMPARE(store.mode(), u"desktop"_s);
        QVERIFY(store.isDesktop());
        QVERIFY(!store.isTv());
        QCOMPARE(store.settingsPath(), path);
        QVERIFY(!QFile::exists(path));
    }

    void tvDefaultComesFromKioskEnvOrTvDesktopSession()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = QDir(directory.path()).filePath(u"desktop.ini"_s);
        QProcessEnvironment kiosk;
        kiosk.insert(u"BAANDER_TV_KIOSK"_s, u"1"_s);
        QCOMPARE(UiModeStore(path, QString(), kiosk).mode(), u"tv"_s);
        QVERIFY(UiModeStore(path, u"desktop"_s, kiosk).isTvBox());

        QProcessEnvironment session;
        session.insert(u"XDG_SESSION_DESKTOP"_s, u"baander-tv"_s);
        QCOMPARE(UiModeStore(path, QString(), session).mode(), u"tv"_s);

        QProcessEnvironment otherSession;
        otherSession.insert(u"XDG_SESSION_DESKTOP"_s, u"KDE"_s);
        QCOMPARE(UiModeStore(path, QString(), otherSession).mode(), u"desktop"_s);
        QVERIFY(!UiModeStore(path, u"tv"_s, otherSession).isTvBox());
    }

    void persistedValueBeatsTheEnvironmentDefault()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = QDir(directory.path()).filePath(u"desktop.ini"_s);
        {
            QSettings settings(path, QSettings::IniFormat);
            settings.setValue(u"uiMode"_s, u"tv"_s);
            settings.sync();
        }
        QProcessEnvironment desktop;
        QCOMPARE(UiModeStore(path, QString(), desktop).mode(), u"tv"_s);
        {
            QSettings settings(path, QSettings::IniFormat);
            settings.setValue(u"uiMode"_s, u"desktop"_s);
            settings.sync();
        }
        QProcessEnvironment kiosk;
        kiosk.insert(u"BAANDER_TV_KIOSK"_s, u"1"_s);
        QCOMPARE(UiModeStore(path, QString(), kiosk).mode(), u"desktop"_s);
    }

    void unknownPersistedValueFallsBackToTheEnvironmentDefault()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = QDir(directory.path()).filePath(u"desktop.ini"_s);
        {
            QSettings settings(path, QSettings::IniFormat);
            settings.setValue(u"uiMode"_s, u"cinema"_s);
            settings.sync();
        }
        QProcessEnvironment kiosk;
        kiosk.insert(u"BAANDER_TV_KIOSK"_s, u"1"_s);
        QCOMPARE(UiModeStore(path, QString(), kiosk).mode(), u"tv"_s);
    }

    void cliOverrideWinsForOneStartWithoutBeingPersisted()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = QDir(directory.path()).filePath(u"desktop.ini"_s);
        QProcessEnvironment desktop;
        {
            UiModeStore store(path, u"tv"_s, desktop);
            QCOMPARE(store.mode(), u"tv"_s);
            QVERIFY(!QFile::exists(path));
        }
        QCOMPARE(UiModeStore(path, QString(), desktop).mode(), u"desktop"_s);

        QProcessEnvironment kiosk;
        kiosk.insert(u"BAANDER_TV_KIOSK"_s, u"1"_s);
        {
            UiModeStore store(path, u"desktop"_s, kiosk);
            QCOMPARE(store.mode(), u"desktop"_s);
        }
        QCOMPARE(UiModeStore(path, QString(), kiosk).mode(), u"tv"_s);
    }

    void switchingPersistsAndNotifies()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = QDir(directory.path()).filePath(u"desktop.ini"_s);
        QProcessEnvironment desktop;
        UiModeStore store(path, QString(), desktop);
        QSignalSpy changed(&store, &UiModeStore::modeChanged);

        QVERIFY(store.switchToTv());
        QCOMPARE(store.mode(), u"tv"_s);
        QCOMPARE(changed.count(), 1);
        QVERIFY(UiModeStore(path, QString(), desktop).isTv());

        QVERIFY(store.switchToDesktop());
        QCOMPARE(store.mode(), u"desktop"_s);
        QCOMPARE(changed.count(), 2);
        QVERIFY(UiModeStore(path, QString(), desktop).isDesktop());

        store.toggleMode();
        QCOMPARE(store.mode(), u"tv"_s);
        QCOMPARE(changed.count(), 3);

        QVERIFY(!store.setMode(u"cinema"_s));
        QCOMPARE(store.mode(), u"tv"_s);
        QCOMPARE(changed.count(), 3);
        QCOMPARE(QSettings(path, QSettings::IniFormat).value(u"uiMode"_s).toString(), u"tv"_s);
    }

    void explicitSwitchAfterCliOverridePersistsTheChosenMode()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = QDir(directory.path()).filePath(u"desktop.ini"_s);
        QProcessEnvironment desktop;
        UiModeStore store(path, u"tv"_s, desktop);
        QCOMPARE(store.mode(), u"tv"_s);
        QVERIFY(store.setMode(u"tv"_s));
        QCOMPARE(QSettings(path, QSettings::IniFormat).value(u"uiMode"_s).toString(), u"tv"_s);
        QCOMPARE(UiModeStore(path, QString(), desktop).mode(), u"tv"_s);
    }

    void theWayBackFromTheTvModeIsExplainedOncePerDevice()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = QDir(directory.path()).filePath(u"desktop.ini"_s);
        QProcessEnvironment desktop;
        UiModeStore store(path, QString(), desktop);
        QVERIFY(!store.tvModeExplained());
        QVERIFY2(store.switchToTv() && store.switchToDesktop() && !store.tvModeExplained(), "A switch alone explains nothing.");
        store.setTvModeExplained();
        QVERIFY(store.tvModeExplained());
        QVERIFY(store.isDesktop());
        QVERIFY(UiModeStore(path, QString(), desktop).tvModeExplained());
    }

    void theSizeOfTheTvModeIsKeptOnTheDevice()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = QDir(directory.path()).filePath(u"desktop.ini"_s);
        QProcessEnvironment desktop;
        UiModeStore store(path, QString(), desktop);
        QSignalSpy changed(&store, &UiModeStore::tvSizeChanged);
        QCOMPARE(store.tvSize(), u"normal"_s);
        for (const QString &size : {u"large"_s, u"small"_s, u"normal"_s, u"large"_s}) {
            store.changeTvSize();
            QCOMPARE(store.tvSize(), size);
            QCOMPARE(UiModeStore(path, QString(), desktop).tvSize(), size);
        }
        QCOMPARE(changed.count(), 4);

        QSettings(path, QSettings::IniFormat).setValue(u"tvSize"_s, u"gigantic"_s);
        QCOMPARE(UiModeStore(path, QString(), desktop).tvSize(), u"normal"_s);
        QProcessEnvironment box;
        box.insert(u"BAANDER_TV_KIOSK"_s, u"1"_s);
        QCOMPARE(UiModeStore(path, QString(), box).tvSize(), u"large"_s);
    }

    void defaultConstructorUsesSharedBaanderDesktopSettings()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QByteArray oldConfig = qgetenv("XDG_CONFIG_HOME");
        qputenv("XDG_CONFIG_HOME", directory.path().toUtf8());
        {
            UiModeStore store;
            QVERIFY2(store.settingsPath().endsWith(u"/baander/desktop.ini"_s),
                     qPrintable(store.settingsPath()));
            QCOMPARE(store.mode(), u"desktop"_s);
        }
        if (oldConfig.isNull()) qunsetenv("XDG_CONFIG_HOME");
        else qputenv("XDG_CONFIG_HOME", oldConfig);
    }

    void parsesModeCommandLineOption()
    {
        bool present = false;
        QString error;
        QStringList args = {u"baander"_s};
        QCOMPARE(UiModeStore::parseCliMode(args, &present, &error), QString());
        QVERIFY(!present);
        QVERIFY(error.isEmpty());

        args = {u"baander"_s, u"--mode"_s, u"tv"_s};
        QCOMPARE(UiModeStore::parseCliMode(args, &present, &error), u"tv"_s);
        QVERIFY(present);
        QVERIFY(error.isEmpty());

        args = {u"baander"_s, u"--mode=desktop"_s};
        QCOMPARE(UiModeStore::parseCliMode(args, &present, &error), u"desktop"_s);
        QVERIFY(present);

        args = {u"baander"_s, u"--mode"_s, u"cinema"_s};
        QCOMPARE(UiModeStore::parseCliMode(args, &present, &error), QString());
        QVERIFY(error.contains(u"cinema"_s));

        args = {u"baander"_s, u"--mode"_s};
        QCOMPARE(UiModeStore::parseCliMode(args, &present, &error), QString());
        QVERIFY(!error.isEmpty());
    }
};

QTEST_GUILESS_MAIN(UiModeStoreTest)
#include "tst_ui_mode_store.moc"
