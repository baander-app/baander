#include "../app/desktop_fixture.h"

#include "app/system_integration.h"
#include "app/ui_mode_store.h"
#include "platform/single_instance.h"
#include "platform/sleep_inhibitor.h"
#include "platform/wake_monitor.h"

#include <QApplication>
#include <QDBusConnection>
#include <QDBusMessage>
#include <QFileOpenEvent>
#include <QIcon>
#include <QPixmap>

using baander::platform::ApplicationMenu;
using baander::platform::SingleInstance;
using baander::platform::SleepInhibitor;
using baander::platform::WakeMonitor;

/** Stands in for the desktop's screen saver on the private session bus that CTest starts. */
class FakeScreenSaver : public QObject
{
    Q_OBJECT
    Q_CLASSINFO("D-Bus Interface", "org.freedesktop.ScreenSaver")

public:
    QHash<uint, QString> holds;
    int requests = 0;

public slots:
    uint Inhibit(const QString &application, const QString &)
    {
        holds.insert(++requests, application);
        return requests;
    }

    void UnInhibit(uint cookie) { holds.remove(cookie); }
};

class SystemIntegrationTest : public QObject
{
    Q_OBJECT

private slots:
    void initTestCase()
    {
        QVERIFY2(bus_.isConnected(), "CTest runs this under dbus-run-session.");
        QVERIFY(bus_.registerObject(u"/org/freedesktop/ScreenSaver"_s, &screenSaver_, QDBusConnection::ExportAllSlots));
        QVERIFY(bus_.registerService(u"org.freedesktop.ScreenSaver"_s));
        QVERIFY(bus_.registerService(u"org.freedesktop.login1"_s));
        QPixmap icon(16, 16);
        icon.fill(Qt::red);
        QApplication::setWindowIcon(icon);
    }

    void init()
    {
        directory_ = std::make_unique<QTemporaryDir>();
        server_ = std::make_unique<FakePlaybackServer>();
        desktop_ = std::make_unique<Desktop>(*server_, directory_->path());
        uiMode_ = std::make_unique<UiModeStore>(directory_->filePath(u"desktop.ini"_s), u"desktop"_s, QProcessEnvironment());
        instance_ = std::make_unique<SingleInstance>(directory_->path());
        QCOMPARE(instance_->start(), SingleInstance::Outcome::First);
        system_ = std::make_unique<SystemIntegration>(desktop_->controller.get(), uiMode_.get(), instance_.get());
    }

    void cleanup()
    {
        system_.reset();
        QTRY_VERIFY(screenSaver_.holds.isEmpty());
        instance_.reset();
        uiMode_.reset();
        desktop_.reset();
        server_.reset();
    }

    void theDisplayStaysOnWhileAVideoPlays()
    {
        AppController &controller = *desktop_->controller;
        QVERIFY(desktop_->playAlbum());
        controller.playViewingItem(film());
        QTRY_COMPARE(controller.videoEngine().state(), u"playing"_s);
        QTRY_COMPARE(screenSaver_.holds.values(), QStringList{u"Bånder"_s});
        controller.videoEngine().pause();
        QTRY_VERIFY(screenSaver_.holds.isEmpty());
        controller.videoEngine().resume();
        QTRY_COMPARE(screenSaver_.holds.size(), 1);
        controller.videoEngine().stop();
        QTRY_VERIFY(screenSaver_.holds.isEmpty());
    }

    void theEndOfTheApplicationLetsTheDisplaySleep()
    {
        desktop_->controller->playViewingItem(film());
        QTRY_COMPARE(screenSaver_.holds.size(), 1);
        desktop_->controller->shutdown();
        QTRY_VERIFY(screenSaver_.holds.isEmpty());
    }

    void musicLetsTheDisplaySleep()
    {
        const int before = screenSaver_.requests;
        QVERIFY(desktop_->playAlbum());
        QTest::qWait(100);
        QCOMPARE(screenSaver_.requests, before);
    }

    void aPauseBeforeTheAnswerIsNotLost()
    {
        const int before = screenSaver_.requests;
        SleepInhibitor inhibitor;
        inhibitor.setActive(true);
        inhibitor.setActive(false);
        QTRY_COMPARE(screenSaver_.requests, before + 1);
        QTRY_VERIFY(screenSaver_.holds.isEmpty());
    }

    void theEndOfASleepIsTold()
    {
        WakeMonitor monitor;
        QSignalSpy woke(&monitor, &WakeMonitor::woke);
        const auto prepareForSleep = [this](bool starting) {
            return bus_.send(QDBusMessage::createSignal(u"/org/freedesktop/login1"_s, u"org.freedesktop.login1.Manager"_s, u"PrepareForSleep"_s)
                             << starting);
        };
        QVERIFY(prepareForSleep(true));
        QVERIFY(prepareForSleep(false));
        QTRY_COMPARE(woke.size(), 1);
        QTest::qWait(50);
        QCOMPARE(woke.size(), 1);
    }

    void aLaterStartAndALinkShowTheWindow()
    {
        QSignalSpy shows(system_->menu(), &ApplicationMenu::showRequested);
        emit instance_->showRequested("token-1");
        QCOMPARE(shows.size(), 1);
        QCOMPARE(qgetenv("XDG_ACTIVATION_TOKEN"), "token-1"_ba);
        qunsetenv("XDG_ACTIVATION_TOKEN");
        QFileOpenEvent link(QUrl(u"baander://settings"_s));
        QCoreApplication::sendEvent(qApp, &link);
        QCOMPARE(shows.size(), 2);
    }

    void aStartAfterTheEndBeganWaitsForIt()
    {
        desktop_->controller->shutdown();
        SingleInstance next(directory_->path());
        QCOMPARE(next.start({}, 0), SingleInstance::Outcome::Unanswered);
    }

private:
    /** The private bus is the system's as well, with this test as its logind. libdbus reads the address with its first connection. */
    const bool systemBus_ = qputenv("DBUS_SYSTEM_BUS_ADDRESS", qgetenv("DBUS_SESSION_BUS_ADDRESS"));
    QDBusConnection bus_ = QDBusConnection::connectToBus(QDBusConnection::SessionBus, u"screen-saver"_s);
    FakeScreenSaver screenSaver_;
    std::unique_ptr<QTemporaryDir> directory_;
    std::unique_ptr<FakePlaybackServer> server_;
    std::unique_ptr<Desktop> desktop_;
    std::unique_ptr<UiModeStore> uiMode_;
    std::unique_ptr<SingleInstance> instance_;
    std::unique_ptr<SystemIntegration> system_;
};

QTEST_MAIN(SystemIntegrationTest)
#include "tst_system_integration.moc"
