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
using baander::platform::TrayController;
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

/** Stands in for the desktop's notification service on the same bus. */
class FakeNotifications : public QObject
{
    Q_OBJECT
    Q_CLASSINFO("D-Bus Interface", "org.freedesktop.Notifications")

public:
    struct Shown
    {
        QString title;
        QString text;
        QStringList actions;
    };
    QList<Shown> shown;

public slots:
    uint Notify(const QString &, uint, const QString &, const QString &title, const QString &text, const QStringList &actions,
                const QVariantMap &, int)
    {
        shown.append({title, text, actions});
        return static_cast<uint>(shown.size()) + 40;
    }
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
        QVERIFY(bus_.registerObject(u"/org/freedesktop/Notifications"_s, &notifications_, QDBusConnection::ExportAllSlots));
        QVERIFY(bus_.registerService(u"org.freedesktop.Notifications"_s));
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

    void theDisplayStaysOnWhileTheServerIsAskedForAVideo()
    {
        // A status of 0 leaves the request to the server's own answers.
        server_->intercept = [](const LocalHttpServer::Request &request) {
            const bool isDelivery = request.path == "/api/stream/delivery";
            return LocalHttpServer::Response{.status = isDelivery ? 503 : 0, .headers = {}, .body = {}, .delayMs = isDelivery ? 60'000 : 0};
        };
        baander::playback::VideoPlaybackEngine &video = desktop_->controller->videoEngine();
        desktop_->controller->playViewingItem(film());
        QTRY_COMPARE(video.state(), u"negotiating"_s);
        QTRY_COMPARE(screenSaver_.holds.size(), 1);
        QCOMPARE(video.state(), u"negotiating"_s);
        video.pause();
        QTRY_VERIFY(screenSaver_.holds.isEmpty());
        video.resume();
        QTRY_COMPARE(screenSaver_.holds.size(), 1);
        video.stop();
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

    void aClickOnAMessageTellsWhichOneItWas()
    {
        TrayController &tray = *system_->tray();
        QSignalSpy clicks(&tray, &TrayController::messageClicked);
        tray.showMessage(u"closing"_s, u"Bånder keeps playing"_s, u"Rock & <b>Roll</b>"_s);
        QTRY_COMPARE(notifications_.shown.size(), 1);
        QCOMPARE(notifications_.shown.constFirst().title, u"Bånder keeps playing"_s);
        QCOMPARE(notifications_.shown.constFirst().text, u"Rock &amp; &lt;b&gt;Roll&lt;/b&gt;"_s);
        QVERIFY(notifications_.shown.constFirst().actions.contains(u"default"_s));
        tray.showMessage(u"notifications"_s, u"New sign-in"_s, {});
        QTRY_COMPARE(notifications_.shown.size(), 2);

        // The service tells everybody of the notifications of every application.
        tell(u"ActivationToken"_s, {7U, u"token-of-another"_s});
        tell(u"ActionInvoked"_s, {7U, u"default"_s});
        // A click counts once the answer with the ID is here.
        const auto click = [&](uint id) {
            tell(u"ActivationToken"_s, {id, u"token-2"_s});
            tell(u"ActionInvoked"_s, {id, u"default"_s});
        };
        QVERIFY(QTest::qWaitFor([&] {
            if (clicks.isEmpty()) click(42U);
            return !clicks.isEmpty();
        }));
        QCOMPARE(clicks.constFirst().constFirst().toString(), u"notifications"_s);
        QCOMPARE(qgetenv("XDG_ACTIVATION_TOKEN"), "token-2"_ba);
        qunsetenv("XDG_ACTIVATION_TOKEN");

        // The signals arrive in their order, so the last one tells that the others were heard.
        const auto purposes = [&] {
            QStringList all;
            for (const QList<QVariant> &told : clicks) all += told.constFirst().toString();
            return all;
        };
        tell(u"NotificationClosed"_s, {41U, 1U});
        tell(u"ActionInvoked"_s, {41U, u"default"_s});
        tell(u"NotificationClosed"_s, {7U, 1U});
        const qsizetype heard = clicks.size();
        tell(u"ActionInvoked"_s, {42U, u"default"_s});
        QTRY_COMPARE_GT(clicks.size(), heard);
        QVERIFY(!purposes().contains(u"closing"_s));
        qunsetenv("XDG_ACTIVATION_TOKEN");
    }

    void withoutATrayThereIsNoIcon()
    {
        QVERIFY(!system_->tray()->isShown());
    }

    void aStartAfterTheEndBeganWaitsForIt()
    {
        desktop_->controller->shutdown();
        SingleInstance next(directory_->path());
        QCOMPARE(next.start({}, 0), SingleInstance::Outcome::Unanswered);
    }

private:
    void tell(const QString &signal, const QVariantList &arguments)
    {
        QDBusMessage message = QDBusMessage::createSignal(u"/org/freedesktop/Notifications"_s, u"org.freedesktop.Notifications"_s, signal);
        message.setArguments(arguments);
        QVERIFY(bus_.send(message));
    }

    /** The private bus is the system's as well, with this test as its logind. libdbus reads the address with its first connection. */
    const bool systemBus_ = qputenv("DBUS_SYSTEM_BUS_ADDRESS", qgetenv("DBUS_SESSION_BUS_ADDRESS"));
    QDBusConnection bus_ = QDBusConnection::connectToBus(QDBusConnection::SessionBus, u"screen-saver"_s);
    FakeScreenSaver screenSaver_;
    FakeNotifications notifications_;
    std::unique_ptr<QTemporaryDir> directory_;
    std::unique_ptr<FakePlaybackServer> server_;
    std::unique_ptr<Desktop> desktop_;
    std::unique_ptr<UiModeStore> uiMode_;
    std::unique_ptr<SingleInstance> instance_;
    std::unique_ptr<SystemIntegration> system_;
};

QTEST_MAIN(SystemIntegrationTest)
#include "tst_system_integration.moc"
