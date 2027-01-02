#include "app_test_fixture.h"

#include "app/playback_overlay.h"
#include "app/system_quit.h"
#include "app/termination_signals.h"
#include "app/ui_mode_store.h"
#include "desktop/desktop_settings.h"
#include "platform/application_menu.h"

#include "../platform/fake_media_player.h"

#include <QDateTime>
#include <QQmlComponent>
#include <QQmlContext>
#include <QQmlEngine>
#include <QQmlEngineExtensionPlugin>
#include <QQmlProperty>
#include <QQuickItem>
#include <QQuickWindow>
#include <QScopedPointer>
#include <QTemporaryDir>
#include <QTest>

#include <functional>
#include <utility>

#ifdef Q_OS_UNIX
#include <csignal>
#endif

Q_IMPORT_QML_PLUGIN(Baander_ThemePlugin)
Q_IMPORT_QML_PLUGIN(Baander_ComponentsPlugin)
Q_IMPORT_QML_PLUGIN(Baander_ScreensPlugin)
Q_IMPORT_QML_PLUGIN(Baander_DesktopThemePlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_ComponentsPlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_ScreensPlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_ShellPlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_AuthPlugin)
Q_IMPORT_QML_PLUGIN(Baander_TypographyPlugin)

using namespace Qt::StringLiterals;
using baander::app::AppController;
using baander::app::AppOptions;
using baander::app::UiModeStore;
using baander::desktop::DesktopSettings;
using baander::platform::ApplicationMenu;

namespace {

#ifdef Q_OS_MACOS
constexpr bool kOwnTitleBar = false;
#else
constexpr bool kOwnTitleBar = true;
#endif
constexpr int kTitleBarHeight = kOwnTitleBar ? 32 : 0;

class OverlayStub : public QObject
{
    Q_OBJECT
    Q_PROPERTY(bool promptVisible READ promptVisible WRITE setPromptVisible NOTIFY promptVisibleChanged)
public:
    explicit OverlayStub(QObject *parent = nullptr) : QObject(parent) {}
    bool promptVisible() const { return promptVisible_; }
    void setPromptVisible(bool visible)
    {
        if (promptVisible_ == visible) return;
        promptVisible_ = visible;
        emit promptVisibleChanged();
    }
signals:
    void promptVisibleChanged();

private:
    bool promptVisible_ = false;
};

class AuthStub : public QObject
{
    Q_OBJECT
    Q_PROPERTY(bool authenticated READ authenticated CONSTANT)
    Q_PROPERTY(bool isAdmin READ isAdmin CONSTANT)
    Q_PROPERTY(QVariantList roles READ roles CONSTANT)
public:
    explicit AuthStub(QObject *parent = nullptr) : QObject(parent) {}
    bool authenticated() const { return true; }
    bool isAdmin() const { return false; }
    QVariantList roles() const { return {}; }
};

/** The engine both shells listen to: mpv's forwarded keys and the end of a title. */
class EngineStub : public QObject
{
    Q_OBJECT
    Q_PROPERTY(bool paused READ paused NOTIFY pausedChanged)
    Q_PROPERTY(bool nativeWindowPossible MEMBER nativeWindowPossible CONSTANT)
    Q_PROPERTY(bool usesRenderContext MEMBER usesRenderContext NOTIFY renderModeChanged)
    Q_PROPERTY(bool fillsScreen MEMBER fillsScreen)
    Q_PROPERTY(bool releasing MEMBER releasing NOTIFY released)
public:
    explicit EngineStub(QObject *parent = nullptr) : QObject(parent) {}
    bool paused() const { return paused_; }
    Q_INVOKABLE void togglePause()
    {
        ++toggles;
        paused_ = !paused_;
        emit pausedChanged();
    }

    int toggles = 0;
    bool nativeWindowPossible = true;
    bool usesRenderContext = false;
    bool fillsScreen = false;
    bool releasing = false;

signals:
    void renderModeChanged();
    void released();
    void pausedChanged();
    void finished();
    void clientMessage(const QString &name, const QStringList &args);

private:
    bool paused_ = false;
};

/** The disc menu a finished title returns to. */
class DiscMenuStub : public QObject
{
    Q_OBJECT
public:
    explicit DiscMenuStub(QObject *parent = nullptr) : QObject(parent) {}
    Q_INVOKABLE void titleEnded() { ++endedTitles; }

    int endedTitles = 0;
};

/** Minimal AppController surface for the window tests. */
class ShutdownControllerStub : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QString route READ route CONSTANT)
    Q_PROPERTY(QString serverBaseUrl READ serverBaseUrl CONSTANT)
    Q_PROPERTY(QString signInState READ signInState CONSTANT)
    Q_PROPERTY(QString userCode READ userCode CONSTANT)
    Q_PROPERTY(QString verificationUri READ verificationUri CONSTANT)
    Q_PROPERTY(QString verificationUriComplete READ verificationUriComplete CONSTANT)
    Q_PROPERTY(QVariantList qrMatrix READ qrMatrix CONSTANT)
    Q_PROPERTY(QString signInErrorMessage READ signInErrorMessage CONSTANT)
    Q_PROPERTY(QString noticeMessage READ noticeMessage CONSTANT)
    Q_PROPERTY(QString mismatchDisplayName READ mismatchDisplayName CONSTANT)
    Q_PROPERTY(QVariantList pickerEntries READ emptyList CONSTANT)
    Q_PROPERTY(QString activeMemberId READ emptyString CONSTANT)
    Q_PROPERTY(bool boxRefreshRateMatching READ trueValue CONSTANT)
    Q_PROPERTY(QString boxKeyStorageSummary READ emptyString CONSTANT)
    Q_PROPERTY(QString boxServerUrl READ serverBaseUrl CONSTANT)
    Q_PROPERTY(QString boxConfigPath READ emptyString CONSTANT)
    Q_PROPERTY(QString boxSettingsStatusMessage READ emptyString CONSTANT)
    Q_PROPERTY(QVariantMap settingsMember READ emptyMap CONSTANT)
    Q_PROPERTY(bool settingsHasPin READ falseValue CONSTANT)
    Q_PROPERTY(bool pinApprovalActive READ falseValue CONSTANT)
    Q_PROPERTY(QObject *videoEngine READ videoEngine CONSTANT)
    Q_PROPERTY(QObject *videoSession READ nullObject CONSTANT)
    Q_PROPERTY(QObject *discMenu READ discMenu CONSTANT)
    Q_PROPERTY(QObject *sendArbitrator READ nullObject CONSTANT)
    Q_PROPERTY(bool playerOpen READ playerOpen NOTIFY playerOpenChanged)
    Q_PROPERTY(QString playerTitle READ emptyString CONSTANT)
    Q_PROPERTY(QString videoError READ emptyString CONSTANT)
    Q_PROPERTY(QString playbackCreditWarning READ emptyString CONSTANT)
    Q_PROPERTY(bool railPinPromptOpen READ falseValue CONSTANT)
    Q_PROPERTY(QString railPinMemberName READ emptyString CONSTANT)
    Q_PROPERTY(QString railPinErrorMessage READ emptyString CONSTANT)
    Q_PROPERTY(int railPinLockedForSeconds READ zeroValue CONSTANT)
    Q_PROPERTY(bool shutdownComplete READ shutdownComplete NOTIFY stateChanged)
    Q_PROPERTY(bool shuttingDown READ shuttingDown NOTIFY stateChanged)
    Q_PROPERTY(QVariantMap nowPlaying READ nowPlaying NOTIFY nowPlayingChanged)

public:
    explicit ShutdownControllerStub(QObject *parent = nullptr) : QObject(parent) {}

    QString route() const { return u"signIn"_s; }
    QString serverBaseUrl() const { return u"https://baander.app"_s; }
    QString signInState() const { return u"waiting"_s; }
    QString userCode() const { return u"BCDF-GHJK"_s; }
    QString verificationUri() const { return u"https://baander.app/device"_s; }
    QString verificationUriComplete() const { return u"https://baander.app/device?code=BCDF-GHJK"_s; }
    QVariantList qrMatrix() const { return {}; }
    QString signInErrorMessage() const { return {}; }
    QString noticeMessage() const { return {}; }
    QString mismatchDisplayName() const { return {}; }
    QVariantList emptyList() const { return {}; }
    QVariantMap emptyMap() const { return {}; }
    QObject *nullObject() const { return nullptr; }
    QObject *videoEngine() const { return engine; }
    QObject *discMenu() const { return menu; }
    QString emptyString() const { return {}; }
    bool trueValue() const { return true; }
    bool falseValue() const { return false; }
    int zeroValue() const { return 0; }
    bool shutdownComplete() const { return shutdownComplete_; }
    bool shuttingDown() const { return shuttingDown_; }
    bool playerOpen() const { return playerOpen_; }
    QVariantMap nowPlaying() const { return nowPlaying_; }

    void play(const QString &kind, bool playing = true, bool remote = false)
    {
        nowPlaying_ = {{u"kind"_s, kind}, {u"id"_s, u"one"_s}, {u"playing"_s, playing}, {u"remote"_s, remote}};
        emit nowPlayingChanged();
    }

    void setPlayerOpen(bool open)
    {
        if (playerOpen_ == open) return;
        playerOpen_ = open;
        emit playerOpenChanged();
    }

    Q_INVOKABLE void requestLeavePlayer()
    {
        ++leaveCalls;
        setPlayerOpen(false);
    }

    void finishShutdown()
    {
        shutdownComplete_ = true;
        emit stateChanged();
        emit shutdownFinished();
    }

    Q_INVOKABLE void shutdown()
    {
        if (shuttingDown_) return;
        shuttingDown_ = true;
        ++shutdownCalls;
        emit stateChanged();
    }

    int shutdownCalls = 0;
    int leaveCalls = 0;
    QObject *engine = nullptr;
    QObject *menu = nullptr;

signals:
    void stateChanged();
    void playerOpenChanged();
    void shutdownFinished();
    void nowPlayingChanged();

private:
    bool shuttingDown_ = false;
    bool shutdownComplete_ = false;
    bool playerOpen_ = false;
    QVariantMap nowPlaying_;
};

/** The tray of a desktop that has one, unless a test takes it away. */
class TrayStub : public QObject
{
    Q_OBJECT
public:
    Q_INVOKABLE bool isShown() const { return shown; }
    Q_INVOKABLE void showMessage(const QString &purpose, const QString &title, const QString &) { messages.append(purpose + u": "_s + title); }

    bool shown = true;
    QStringList messages;

signals:
    void messageClicked(const QString &purpose);
};

bool isVisible(QObject *object)
{
    return object != nullptr && object->property("visible").toBool();
}

/** The windows of Main.qml over an AppController or its stand-in. */
struct ClientWindows
{
    explicit ClientWindows(QObject *controller)
    {
        engine.rootContext()->setContextProperty(u"appController"_s, controller);
        engine.rootContext()->setContextProperty(u"playbackOverlay"_s, &overlay);
        engine.rootContext()->setContextProperty(u"uiModeController"_s, &uiMode);
        engine.rootContext()->setContextProperty(u"desktopAuth"_s, &auth);
        engine.rootContext()->setContextProperty(u"applicationMenu"_s, &menu);
        engine.rootContext()->setContextProperty(u"trayIcon"_s, &tray);
        engine.rootContext()->setContextProperty(u"desktopSettings"_s, &settings);
        engine.rootContext()->setContextProperty(u"windowButtons"_s, QVariantMap{{u"left"_s, QStringList{u"close"_s}}, {u"right"_s, QStringList{u"minimize"_s}}});
        QObject::connect(&engine, &QQmlEngine::quit, qApp, &QCoreApplication::quit, Qt::QueuedConnection);
        QQmlComponent component(&engine, QUrl::fromLocalFile(QStringLiteral(BAANDER_QT_MAIN_QML_PATH)));
        root.reset(component.create());
        if (root == nullptr) qFatal("%s", qPrintable(component.errorString()));
        tv = window("tvWindow");
        desktop = window("desktopWindow");
        player = window("desktopPlayerWindow");
        controls = desktop->findChild<QQuickItem *>(u"desktopVideoPlayer"_s);
        if (controls == nullptr) qFatal("The desktop window has no player.");
    }

    QQuickWindow *window(const char *name) const { return qobject_cast<QQuickWindow *>(root->property(name).value<QObject *>()); }
    /** Opens the player and waits for the keyboard to be its own. */
    bool openPlayer(ShutdownControllerStub &controller)
    {
        controller.setPlayerOpen(true);
        desktop->requestActivate();
        return QTest::qWaitFor([this] { return controls->hasActiveFocus(); });
    }
    QObject *shell() const { return root->findChild<QObject *>(u"desktopRoot"_s)->property("shell").value<QObject *>(); }
    QObject *notificationCenter() const { return shell()->property("notificationCenter").value<QObject *>(); }
    void arrive() const { QMetaObject::invokeMethod(notificationCenter(), "arrived", u"New sign-in"_s, u"From Kitchen"_s); }

    QTemporaryDir directory;
    AuthStub auth;
    OverlayStub overlay;
    FakeMediaPlayer media;
    ApplicationMenu menu{&media};
    TrayStub tray;
    DesktopSettings settings{QDir(directory.path()).filePath(u"settings.ini"_s)};
    UiModeStore uiMode{QDir(directory.path()).filePath(u"desktop.ini"_s), QString(), QProcessEnvironment()};
    QQmlEngine engine;
    QScopedPointer<QObject> root;
    QQuickWindow *tv = nullptr;
    QQuickWindow *desktop = nullptr;
    QQuickWindow *player = nullptr;
    QQuickItem *controls = nullptr;
};

} // namespace

class DesktopIntegrationTest : public QObject
{
    Q_OBJECT

private slots:
    void liveModeSwitchPreservesControllerPlaybackAndPersistsChoice()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}});
        server.extraHandler = [](const LocalHttpServer::Request &request) {
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        controller.activateMember(u"member-a"_s);
        QTRY_COMPARE_WITH_TIMEOUT(controller.route(), u"shell"_s, 5000);
        QTRY_COMPARE_WITH_TIMEOUT(controller.activeMemberId(), u"member-a"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.liveSessions().session(u"member-a"_s) != nullptr
                                 && controller.liveSessions().session(u"member-a"_s)->isRegistered(), 5000);

        const QVariantList tracks{
            QVariantMap{{u"publicId"_s, u"song-1"_s}, {u"title"_s, u"Song One"_s},
                        {u"artistName"_s, u"ABBA"_s}, {u"albumName"_s, u"Gold"_s},
                        {u"subtitle"_s, u"ABBA"_s}, {u"length"_s, 200}},
            QVariantMap{{u"publicId"_s, u"song-2"_s}, {u"title"_s, u"Song Two"_s},
                        {u"artistName"_s, u"ABBA"_s}, {u"albumName"_s, u"Arrival"_s},
                        {u"subtitle"_s, u"ABBA"_s}, {u"length"_s, 180}},
        };
        QVERIFY(controller.playbackQueue().replaceQueue(tracks, 0));
        controller.musicEngine().setVolume(0.35);
        QCOMPARE(controller.playbackQueue().currentTitle(), u"Song One"_s);
        QCOMPARE(controller.musicEngine().volume(), 0.35);

        const QString settingsPath = QDir(directory.path()).filePath(u"desktop.ini"_s);
        QProcessEnvironment desktopEnv;
        UiModeStore uiMode(settingsPath, QString(), desktopEnv);
        QCOMPARE(uiMode.mode(), u"desktop"_s);

        AuthStub auth;
        OverlayStub overlay;
        QQmlEngine engine;
        engine.rootContext()->setContextProperty(u"appController"_s, &controller);
        engine.rootContext()->setContextProperty(u"playbackOverlay"_s, &overlay);
        engine.rootContext()->setContextProperty(u"uiModeController"_s, &uiMode);
        engine.rootContext()->setContextProperty(u"desktopAuth"_s, &auth);
        QQmlComponent component(&engine, QUrl::fromLocalFile(QStringLiteral(BAANDER_QT_MAIN_QML_PATH)));
        QVERIFY2(component.isReady(), qPrintable(component.errorString()));
        QScopedPointer<QObject> root(component.create());
        QVERIFY2(root != nullptr, qPrintable(component.errorString()));

        auto *tvWindow = qobject_cast<QQuickWindow *>(root->property("tvWindow").value<QObject *>());
        auto *desktopWindow = qobject_cast<QQuickWindow *>(root->property("desktopWindow").value<QObject *>());
        QVERIFY(tvWindow != nullptr);
        QVERIFY(desktopWindow != nullptr);
        QCOMPARE(desktopWindow->minimumWidth(), 800);
        QCOMPARE(desktopWindow->minimumHeight(), 480);
        QCOMPARE(desktopWindow->flags().testFlag(Qt::FramelessWindowHint), kOwnTitleBar);
        QVERIFY(!desktopWindow->flags().testFlag(Qt::WindowTitleHint));
        QTest::qWait(50);
        QVERIFY(desktopWindow->isVisible());
        QVERIFY(!tvWindow->isVisible());
        QVERIFY2(tvWindow->findChild<QObject *>(u"appRoot"_s) == nullptr, "The desktop mode makes nothing of the TV mode.");

        QObject *titleBar = root->findChild<QObject *>(u"desktopTitleBar"_s);
        QVERIFY(titleBar != nullptr);
        QCOMPARE(titleBar->property("visible").toBool(), kOwnTitleBar);
        QCOMPARE(titleBar->property("height").toInt(), kTitleBarHeight);
        QObject *resizeHandles = root->findChild<QObject *>(u"desktopResizeHandles"_s);
        QVERIFY(resizeHandles != nullptr);
        QCOMPARE(resizeHandles->property("visible").toBool(), kOwnTitleBar);
        QObject *desktopRoot = root->findChild<QObject *>(u"desktopRoot"_s);
        QVERIFY(desktopRoot != nullptr);
        auto *desktopRootItem = qobject_cast<QQuickItem *>(desktopRoot);
        QVERIFY(desktopRootItem != nullptr);
        const auto top = [&] { return desktopRootItem->mapToScene(QPointF()).y(); };
        QCOMPARE(top(), double(kTitleBarHeight));
        QObject *shell = desktopRoot->property("shell").value<QObject *>();
        QVERIFY(shell != nullptr);
        QVERIFY(isVisible(shell));
        QObject *nowTitle = shell->findChild<QObject *>(u"nowPlayingTitle"_s);
        QVERIFY(nowTitle != nullptr);
        QCOMPARE(QQmlProperty::read(nowTitle, u"text"_s).toString(), u"Song One"_s);

        QVERIFY(QMetaObject::invokeMethod(shell, "toggleFullScreen"));
        QTRY_COMPARE_WITH_TIMEOUT(desktopWindow->visibility(), QWindow::FullScreen, 2000);
        QTRY_VERIFY_WITH_TIMEOUT(!titleBar->property("visible").toBool(), 2000);
        QCOMPARE(titleBar->property("height").toInt(), 0);
        QTRY_COMPARE_WITH_TIMEOUT(top(), 0.0, 2000);
        QTRY_VERIFY_WITH_TIMEOUT(!resizeHandles->property("visible").toBool(), 2000);
        QVERIFY(QMetaObject::invokeMethod(shell, "toggleFullScreen"));
        QTRY_COMPARE_WITH_TIMEOUT(desktopWindow->visibility(), QWindow::Windowed, 2000);
        QTRY_COMPARE_WITH_TIMEOUT(titleBar->property("visible").toBool(), kOwnTitleBar, 2000);
        QCOMPARE(titleBar->property("height").toInt(), kTitleBarHeight);
        QTRY_COMPARE_WITH_TIMEOUT(top(), double(kTitleBarHeight), 2000);

        const QString memberBefore = controller.activeMemberId();
        const QVariantList queueBefore = controller.playbackQueue().queue();
        const QString titleBefore = controller.playbackQueue().currentTitle();
        const double volumeBefore = controller.musicEngine().volume();
        const QString routeBefore = controller.route();

        QVERIFY(uiMode.switchToTv());
        QTRY_VERIFY_WITH_TIMEOUT(tvWindow->isVisible(), 2000);
        QTRY_VERIFY_WITH_TIMEOUT(!desktopWindow->isVisible(), 2000);
        const QPointer<QObject> tvRoot = tvWindow->findChild<QObject *>(u"appRoot"_s);
        QVERIFY(tvRoot != nullptr);
        const auto hasKeys = [&] {
            const QQuickItem *focused = tvWindow->activeFocusItem();
            return focused != nullptr && qobject_cast<QQuickItem *>(tvRoot)->isAncestorOf(focused);
        };
        QTRY_VERIFY2(hasKeys(), "The remote reaches the TV mode.");
        QCOMPARE(controller.activeMemberId(), memberBefore);
        QCOMPARE(controller.playbackQueue().queue(), queueBefore);
        QCOMPARE(controller.playbackQueue().currentTitle(), titleBefore);
        QCOMPARE(controller.musicEngine().volume(), volumeBefore);
        QCOMPARE(controller.route(), routeBefore);
        QVERIFY(controller.liveSessions().session(u"member-a"_s) != nullptr);
        QVERIFY(controller.liveSessions().session(u"member-a"_s)->isRegistered());
        QCOMPARE(UiModeStore(settingsPath, QString(), desktopEnv).mode(), u"tv"_s);

        QVERIFY(uiMode.switchToDesktop());
        QTRY_VERIFY_WITH_TIMEOUT(desktopWindow->isVisible(), 2000);
        QTRY_VERIFY_WITH_TIMEOUT(!tvWindow->isVisible(), 2000);
        QCOMPARE(tvWindow->findChild<QObject *>(u"appRoot"_s), tvRoot.data());
        QCOMPARE(controller.activeMemberId(), memberBefore);
        QCOMPARE(controller.playbackQueue().queue(), queueBefore);
        QCOMPARE(controller.playbackQueue().currentTitle(), titleBefore);
        QCOMPARE(controller.musicEngine().volume(), volumeBefore);
        QCOMPARE(controller.route(), routeBefore);
        QCOMPARE(UiModeStore(settingsPath, QString(), desktopEnv).mode(), u"desktop"_s);

        shell = desktopRoot->property("shell").value<QObject *>();
        QVERIFY(shell != nullptr);
        nowTitle = shell->findChild<QObject *>(u"nowPlayingTitle"_s);
        QVERIFY(nowTitle != nullptr);
        QCOMPARE(QQmlProperty::read(nowTitle, u"text"_s).toString(), u"Song One"_s);

        // The process still stops through the controller once.
        desktopWindow->hide();
        Q_UNUSED(tvWindow);
    }

    void aFilmOpensInTheWindowAndFillsTheScreenOnRequest()
    {
        EngineStub engine;
        ShutdownControllerStub controller;
        controller.engine = &engine;
        ClientWindows client(&controller);
        QTRY_VERIFY(client.desktop->isVisible());
        QVERIFY(engine.usesRenderContext);
        QVERIFY(client.player->flags().testFlag(Qt::FramelessWindowHint));
        QVERIFY(client.player->flags().testFlag(Qt::WindowStaysOnTopHint));
        QCOMPARE(client.player->color().alpha(), 0);
        auto *place = client.desktop->findChild<QQuickItem *>(u"desktopPlayerPlace"_s);
        QVERIFY(!place->isVisible());

        auto *below = client.root->findChild<QQuickItem *>(u"desktopRoot"_s);
        QCOMPARE(below->opacity(), 1.0);
        QVERIFY(client.openPlayer(controller));
        QVERIFY(place->isVisible());
        QVERIFY2(qFuzzyIsNull(below->opacity()), "Nothing of the shell is drawn below the film.");
        QCOMPARE(client.controls->window(), client.desktop);
        QVERIFY(!client.player->isVisible());
        QVERIFY(engine.usesRenderContext);
        QVERIFY(!engine.fillsScreen);
        auto *surface = client.controls->findChild<QQuickItem *>(u"desktopPlayerVideoSurface"_s);
        QVERIFY(surface != nullptr);
        QVERIFY(surface->isVisible());
        QObject *titleBar = client.root->findChild<QObject *>(u"desktopTitleBar"_s);
        QCOMPARE(titleBar->property("visible").toBool(), kOwnTitleBar);

        // The shell below takes neither the pointer nor the keys, but goes on with what it does.
        QVERIFY(!client.root->findChild<QQuickItem *>(u"desktopRoot"_s)->isEnabled());
        QVERIFY(QMetaObject::invokeMethod(client.shell(), "navigate", Q_ARG(QVariant, u"/movies/browse"_s)));
        QVERIFY(QMetaObject::invokeMethod(client.shell(), "focusInitial"));
        QVERIFY(place->isVisible());
        QTRY_VERIFY(client.controls->hasActiveFocus());

        // mpv's own window fills the screen, below the controls, and the app's window stays as it is.
        const QSize size = client.desktop->size();
        QTest::keyClick(client.desktop, Qt::Key_F);
        QTRY_VERIFY(client.player->isVisible());
        QVERIFY(!engine.usesRenderContext);
        QVERIFY(engine.fillsScreen);
        QCOMPARE(client.controls->window(), client.player);
        QVERIFY(!surface->isVisible());
        QTRY_COMPARE(client.player->size(), client.player->screen()->size());
        QVERIFY(client.desktop->isVisible());
        QCOMPARE(client.desktop->visibility(), QWindow::Windowed);

        // Its keys arrive through mpv.
        emit engine.clientMessage(u"key"_s, {u"escape"_s});
        QTRY_VERIFY(!client.player->isVisible());
        QVERIFY(engine.usesRenderContext);
        QCOMPARE(client.controls->window(), client.desktop);
        QCOMPARE(client.desktop->size(), size);
        QVERIFY(!engine.fillsScreen);
        client.desktop->requestActivate();
        QTRY_VERIFY(client.controls->hasActiveFocus());
        QVERIFY(controller.playerOpen());
        QCOMPARE(controller.leaveCalls, 0);

        QTest::keyClick(client.desktop, Qt::Key_Escape);
        QCOMPARE(controller.leaveCalls, 1);
        QVERIFY(!place->isVisible());
        QVERIFY(below->isEnabled());
        QCOMPARE(below->opacity(), 1.0);

        // A film that ends in full screen leaves nothing of it behind.
        QVERIFY(client.openPlayer(controller));
        QTest::keyClick(client.desktop, Qt::Key_F);
        QTRY_VERIFY(client.player->isVisible());
        controller.setPlayerOpen(false);
        QTRY_VERIFY(!client.player->isVisible());
        QVERIFY(!client.root->property("playerFullscreen").toBool());
        QVERIFY(client.desktop->isVisible());
        QVERIFY(engine.usesRenderContext);
    }

    void aTabInMpvsWindowHandsTheKeyboardToTheControls()
    {
        EngineStub engine;
        ShutdownControllerStub controller;
        controller.engine = &engine;
        ClientWindows client(&controller);
        QVERIFY(client.openPlayer(controller));
        QTest::keyClick(client.desktop, Qt::Key_F);
        QTRY_VERIFY(client.player->isVisible());
        client.desktop->requestActivate();
        QTRY_VERIFY(!client.player->isActive());
        client.controls->setProperty("chromeVisible", false);

        emit engine.clientMessage(u"key"_s, {u"tab"_s});
        QTRY_VERIFY(client.player->isActive());
        QVERIFY(client.controls->property("chromeVisible").toBool());
        QTest::keyClick(client.player, Qt::Key_Tab);
        QTRY_VERIFY(client.controls->property("backButton").value<QQuickItem *>()->hasActiveFocus());
    }

    void theWindowMenuTakesTheKeysOverAFilm()
    {
        if (!kOwnTitleBar) QSKIP("macOS has a title bar and a window menu of its own.");
        EngineStub engine;
        ShutdownControllerStub controller;
        controller.engine = &engine;
        ClientWindows client(&controller);
        QVERIFY(client.openPlayer(controller));
        QObject *titleBar = client.root->findChild<QObject *>(u"desktopTitleBar"_s);
        QObject *menu = titleBar->property("windowMenu").value<QObject *>();
        QTest::mouseClick(client.desktop, Qt::RightButton, Qt::NoModifier, QPoint(400, 10));
        QTRY_VERIFY(menu->property("opened").toBool());
        QTest::qWait(50);
        QTest::keyClick(client.desktop, Qt::Key_Escape);
        QTRY_VERIFY(!menu->property("visible").toBool());
        QCOMPARE(controller.leaveCalls, 0);
        QVERIFY(controller.playerOpen());
        QTRY_VERIFY(client.controls->hasActiveFocus());
        QTest::keyClick(client.desktop, Qt::Key_Escape);
        QCOMPARE(controller.leaveCalls, 1);
    }

    void withoutAWindowOfMpvsTheAppsWindowFillsTheScreen()
    {
        EngineStub engine;
        engine.nativeWindowPossible = false;
        ShutdownControllerStub controller;
        controller.engine = &engine;
        ClientWindows client(&controller);
        QTRY_VERIFY(client.desktop->isVisible());
        QVERIFY(client.openPlayer(controller));
        QTest::keyClick(client.desktop, Qt::Key_F);
        QTRY_COMPARE(client.desktop->visibility(), QWindow::FullScreen);
        QTRY_VERIFY(client.controls->property("fullscreen").toBool());
        QCOMPARE(client.controls->window(), client.desktop);
        QVERIFY(engine.fillsScreen);
        QVERIFY(!client.player->isVisible());

        // A minimized film does not fill the screen, and does so again afterwards.
        client.desktop->showMinimized();
        QTRY_VERIFY(!engine.fillsScreen);
        QVERIFY(client.controls->property("fullscreen").toBool());
        client.desktop->showFullScreen();
        QTRY_VERIFY(engine.fillsScreen);

        // The window manager's own way out counts too.
        client.desktop->showNormal();
        QTRY_VERIFY(!client.controls->property("fullscreen").toBool());
        QVERIFY(!engine.fillsScreen);
        QTest::keyClick(client.desktop, Qt::Key_F);
        QTRY_VERIFY(client.controls->property("fullscreen").toBool());
        QTest::keyClick(client.desktop, Qt::Key_Escape);
        QTRY_COMPARE(client.desktop->visibility(), QWindow::Windowed);
        QCOMPARE(controller.leaveCalls, 0);

        QTest::keyClick(client.desktop, Qt::Key_F);
        QTRY_COMPARE(client.desktop->visibility(), QWindow::FullScreen);
        controller.setPlayerOpen(false);
        QTRY_COMPARE(client.desktop->visibility(), QWindow::Windowed);
        QVERIFY(!client.root->property("playerFullscreen").toBool());

        // A shell that filled the screen before the film does so after it.
        client.desktop->showFullScreen();
        controller.setPlayerOpen(true);
        QTRY_VERIFY(client.controls->property("fullscreen").toBool());
        controller.setPlayerOpen(false);
        QTest::qWait(20);
        QCOMPARE(client.desktop->visibility(), QWindow::FullScreen);
    }

    void aDoubleClickOnThePictureFillsTheScreenAndTheNextOneLeavesIt()
    {
        for (const bool native : {true, false}) {
            EngineStub engine;
            engine.nativeWindowPossible = native;
            ShutdownControllerStub controller;
            controller.engine = &engine;
            ClientWindows client(&controller);
            QVERIFY(client.openPlayer(controller));
            const auto doubleClick = [&client](const char *name = nullptr) {
                const QQuickItem *item = name ? client.controls->findChild<QQuickItem *>(QLatin1String(name)) : client.controls;
                QTest::mouseDClick(item->window(), Qt::LeftButton, {}, item->mapToScene(item->boundingRect().center()).toPoint());
            };
            // Two quick clicks on a button are two clicks, and on a bar none at all.
            QTest::qWait(20);
            doubleClick("desktopPlayerPlayPause");
            QCOMPARE(std::exchange(engine.toggles, 0), 2);
            doubleClick("desktopPlayerTitle");
            QTest::qWait(20);
            QVERIFY(!client.controls->property("fullscreen").toBool());

            doubleClick();
            QTRY_VERIFY(client.controls->property("fullscreen").toBool());
            QTRY_COMPARE(client.controls->window(), native ? client.player : client.desktop);
            QTRY_VERIFY(client.controls->window()->isExposed());
            doubleClick();
            QTRY_VERIFY(!client.controls->property("fullscreen").toBool());
            QCOMPARE(client.controls->window(), client.desktop);
            QCOMPARE(engine.toggles, 0);
            QVERIFY(controller.playerOpen());
        }
    }

    void tabStaysInThePlayer()
    {
        EngineStub engine;
        ShutdownControllerStub controller;
        controller.engine = &engine;
        ClientWindows client(&controller);
        // The title bar has a Tab stop of its own.
        QCOMPARE(client.desktop->findChild<QQuickItem *>(u"desktopTitleBarMenu"_s)->isVisible(), kOwnTitleBar);
        // The first page of the shell takes the focus once it has loaded, also below a player, which takes it back.
        const auto *pages = client.shell()->property("routeView").value<QObject *>();
        QTRY_VERIFY(pages->property("currentScreen").value<QObject *>() != nullptr);
        QTest::qWait(20);
        QVERIFY(client.openPlayer(controller));
        QTest::qWait(20);
        const auto focused = [&client] { return client.desktop->activeFocusItem(); };
        QTest::keyClick(client.desktop, Qt::Key_Tab);
        QCOMPARE(focused(), client.controls->findChild<QQuickItem *>(u"desktopPlayerBackButton"_s));
        QTest::keyClick(client.desktop, Qt::Key_Tab, Qt::ShiftModifier);
        QCOMPARE(focused(), client.controls->findChild<QQuickItem *>(u"desktopPlayerFullscreen"_s));
    }

    void theShortcutsOfACoveredShellRest()
    {
        EngineStub engine;
        ShutdownControllerStub controller;
        controller.engine = &engine;
        ClientWindows client(&controller);
        QTRY_VERIFY(client.desktop->isVisible());
        const auto shortcuts = [&] {
            int enabled = 0;
            for (QObject *object : client.shell()->children()) {
                if (object->inherits("QQuickShortcut") && object->property("enabled").toBool()) ++enabled;
            }
            return enabled;
        };
        const int before = shortcuts();
        QVERIFY(before > 0);
        controller.setPlayerOpen(true);
        QCOMPARE(shortcuts(), 0);
        controller.setPlayerOpen(false);
        QCOMPARE(shortcuts(), before);
    }

    void aSwitchOfTheShellDuringAFilmTakesTheOutputOfThatShell()
    {
        EngineStub engine;
        ShutdownControllerStub controller;
        controller.engine = &engine;
        ClientWindows client(&controller);
        QVERIFY(client.openPlayer(controller));
        QVERIFY(engine.usesRenderContext);
        client.uiMode.switchToTv();
        QTRY_VERIFY(client.tv->isVisible());
        QVERIFY(!engine.usesRenderContext);
        QVERIFY(!client.player->isVisible());
        QVERIFY(engine.fillsScreen);
        client.uiMode.switchToDesktop();
        QTRY_VERIFY(client.desktop->isVisible());
        QVERIFY(engine.usesRenderContext);
        client.desktop->requestActivate();
        QTRY_VERIFY(client.controls->hasActiveFocus());
        QTest::keyClick(client.desktop, Qt::Key_F);
        QTRY_VERIFY(client.player->isVisible());
        client.uiMode.switchToTv();
        QTRY_VERIFY(!client.player->isVisible());
        QVERIFY(!engine.usesRenderContext);
        client.uiMode.switchToDesktop();
        QTRY_VERIFY(client.desktop->isVisible());
        QVERIFY(!client.player->isVisible());
        QVERIFY(engine.usesRenderContext);
        QCOMPARE(controller.leaveCalls, 0);
        QVERIFY(controller.playerOpen());
    }

    void theMenuHidesShowsAndSteersTheWindow()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        EngineStub video;
        ShutdownControllerStub controller;
        controller.engine = &video;
        AuthStub auth;
        OverlayStub overlay;
        FakeMediaPlayer player;
        ApplicationMenu menu(&player);
        UiModeStore uiMode(QDir(directory.path()).filePath(u"desktop.ini"_s), QString(), QProcessEnvironment());
        QQmlEngine engine;
        engine.rootContext()->setContextProperty(u"appController"_s, &controller);
        engine.rootContext()->setContextProperty(u"playbackOverlay"_s, &overlay);
        engine.rootContext()->setContextProperty(u"uiModeController"_s, &uiMode);
        engine.rootContext()->setContextProperty(u"desktopAuth"_s, &auth);
        engine.rootContext()->setContextProperty(u"applicationMenu"_s, &menu);
        QQmlComponent component(&engine, QUrl::fromLocalFile(QStringLiteral(BAANDER_QT_MAIN_QML_PATH)));
        QVERIFY2(component.isReady(), qPrintable(component.errorString()));
        QScopedPointer<QObject> root(component.create());
        QVERIFY2(root != nullptr, qPrintable(component.errorString()));
        auto *desktopWindow = qobject_cast<QQuickWindow *>(root->property("desktopWindow").value<QObject *>());
        QVERIFY(desktopWindow != nullptr);
        QTRY_VERIFY(desktopWindow->isVisible());

        QSignalSpy closed(qGuiApp, &QGuiApplication::lastWindowClosed);
        menu.trigger(u"window"_s);
        QTRY_VERIFY(!desktopWindow->isVisible());
        QCOMPARE(closed.size(), 0);
        menu.trigger(u"window"_s);
        QTRY_VERIFY(desktopWindow->isActive());
        desktopWindow->showMinimized();
        emit menu.showRequested();
        QTRY_VERIFY(desktopWindow->isActive());
        QCOMPARE(desktopWindow->windowStates() & Qt::WindowMinimized, Qt::WindowNoState);

        QObject *shell = root->findChild<QObject *>(u"desktopRoot"_s)->property("shell").value<QObject *>();
        QVERIFY(menu.isShellReachable());
        menu.trigger(u"window"_s);
        menu.trigger(u"settings"_s);
        QTRY_VERIFY(desktopWindow->isVisible());
        QTRY_COMPARE(shell->property("router").value<QObject *>()->property("path").toString(), u"/settings"_s);
        menu.trigger(u"fullScreen"_s);
        QTRY_COMPARE(desktopWindow->visibility(), QWindow::FullScreen);
        menu.trigger(u"fullScreen"_s);
        QTRY_COMPARE(desktopWindow->visibility(), QWindow::Windowed);

        // A film would play on out of view.
        controller.setPlayerOpen(true);
        QVERIFY(!menu.isWindowHideable());
        QVERIFY(!menu.isShellReachable());
        auto *playerWindow = qobject_cast<QQuickWindow *>(root->property("desktopPlayerWindow").value<QObject *>());
        menu.trigger(u"fullScreen"_s);
        QTRY_VERIFY(playerWindow->isVisible());
        QVERIFY(!menu.isWindowHideable());
        QTRY_VERIFY(!playerWindow->isActive());
        emit menu.showRequested();
        QTRY_VERIFY(playerWindow->isActive());
        menu.trigger(u"fullScreen"_s);
        QTRY_VERIFY(!playerWindow->isVisible());
        controller.setPlayerOpen(false);
        QTRY_VERIFY(menu.isWindowHideable());

        // The first time it asks, in the window that the menu brings back.
        auto *question = shell->property("tvModeDialog").value<QObject *>();
        menu.trigger(u"window"_s);
        QTRY_VERIFY(!desktopWindow->isVisible());
        menu.trigger(u"tvMode"_s);
        QTRY_VERIFY(question->property("opened").toBool());
        QVERIFY(desktopWindow->isVisible());
        QVERIFY(uiMode.isDesktop());
        QVERIFY(QMetaObject::invokeMethod(question, "accept"));
        QTRY_VERIFY(!desktopWindow->isVisible());
        QVERIFY(uiMode.isTv());
        QVERIFY(!menu.isShellReachable());
        uiMode.switchToDesktop();
        QTRY_VERIFY(menu.isShellReachable());
        menu.trigger(u"tvMode"_s);
        QVERIFY(uiMode.isTv());
        uiMode.switchToDesktop();

        menu.trigger(u"quit"_s);
        menu.trigger(u"quit"_s);
        QCOMPARE(controller.shutdownCalls, 1);
        QVERIFY(root->property("shutdownInProgress").toBool());
    }

    void theMusicGoesOnInTheTrayAfterTheWindowCloses()
    {
        ShutdownControllerStub controller;
        ClientWindows client(&controller);
        QTRY_VERIFY(client.desktop->isVisible());
        QSignalSpy closed(qGuiApp, &QGuiApplication::lastWindowClosed);
        controller.play(u"song"_s);
        client.desktop->close();
        QTRY_VERIFY(!client.desktop->isVisible());
        QCOMPARE(controller.shutdownCalls, 0);
        QCOMPARE(client.tray.messages, QStringList{u"closing: Bånder keeps playing"_s});
        QVERIFY(client.settings.closingExplained());

        // The end of the queue leaves the application in the tray.
        controller.play(u"song"_s, false);
        QTest::qWait(20);
        QCOMPARE(controller.shutdownCalls, 0);
        QCOMPARE(closed.size(), 0);
        client.menu.trigger(u"window"_s);
        QTRY_VERIFY(client.desktop->isActive());

        // Later, and with a station, nothing is said of it any more.
        controller.play(u"station"_s);
        QTest::keyClick(client.desktop, Qt::Key_W, Qt::ControlModifier);
        QTRY_VERIFY(!client.desktop->isVisible());
        QCOMPARE(client.tray.messages.size(), 1);
        emit client.tray.messageClicked(u"closing"_s);
        QTRY_VERIFY(client.desktop->isActive());
        QVERIFY(!client.notificationCenter()->property("panelOpen").toBool());

        client.desktop->close();
        QTRY_VERIFY(!client.desktop->isVisible());
        client.menu.trigger(u"quit"_s);
        QCOMPARE(controller.shutdownCalls, 1);
    }

    void closingEndsTheApplicationOtherwise_data()
    {
        QTest::addColumn<std::function<void(ShutdownControllerStub &, ClientWindows &)>>("setUp");
        const auto when = [](const char *name, std::function<void(ShutdownControllerStub &, ClientWindows &)> setUp) { QTest::newRow(name) << setUp; };
        when("nothing plays", [](auto &controller, auto &) { controller.play({}, false); });
        when("the music is paused", [](auto &controller, auto &) { controller.play(u"song"_s, false); });
        when("the music plays on another device", [](auto &controller, auto &) { controller.play(u"song"_s, true, true); });
        when("a film plays", [](auto &controller, auto &) { controller.play(u"video"_s); });
        when("the player is open", [](auto &controller, auto &) {
            controller.play(u"song"_s);
            controller.setPlayerOpen(true);
        });
        when("there is no tray", [](auto &controller, auto &client) {
            controller.play(u"song"_s);
            client.tray.shown = false;
        });
        when("the setting is off", [](auto &controller, auto &client) {
            controller.play(u"song"_s);
            client.settings.setKeepPlayingWhenClosed(false);
        });
        when("the application is ending", [](auto &controller, auto &client) {
            controller.play(u"song"_s);
            client.menu.trigger(u"quit"_s);
        });
    }

    void closingEndsTheApplicationOtherwise()
    {
        QFETCH(std::function<void(ShutdownControllerStub &, ClientWindows &)>, setUp);
        ShutdownControllerStub controller;
        ClientWindows client(&controller);
        QTRY_VERIFY(client.desktop->isVisible());
        setUp(controller, client);
        client.desktop->close();
        QCOMPARE(controller.shutdownCalls, 1);
        QVERIFY(!client.root->property("windowHidden").toBool());
        QCOMPARE(client.tray.messages, QStringList{});
    }

    void theCloseKeyLeavesAFilm()
    {
        EngineStub engine;
        ShutdownControllerStub controller;
        controller.engine = &engine;
        ClientWindows client(&controller);
        QTRY_VERIFY(client.desktop->isVisible());
        QObject *titleBar = client.root->findChild<QObject *>(u"desktopTitleBar"_s);
        QCOMPARE(titleBar->property("closeKey").toString(), u"Ctrl+W"_s);
        QVERIFY(client.openPlayer(controller));
        QCOMPARE(titleBar->property("closeKey").toString(), QString());
        QTest::keyClick(client.desktop, Qt::Key_W, Qt::ControlModifier);
        QCOMPARE(controller.leaveCalls, 1);

        // In full screen the keys reach mpv's window or the one above it.
        QVERIFY(client.openPlayer(controller));
        QTest::keyClick(client.desktop, Qt::Key_F);
        QTRY_VERIFY(client.player->isVisible());
        emit engine.clientMessage(u"window"_s, {u"close"_s});
        QCOMPARE(controller.leaveCalls, 2);
        QVERIFY(client.openPlayer(controller));
        QTest::keyClick(client.desktop, Qt::Key_F);
        QTRY_VERIFY(client.player->isVisible());
        client.player->requestActivate();
        QTRY_VERIFY(client.player->isActive());
        QTest::keyClick(client.player, Qt::Key_W, Qt::ControlModifier);
        QCOMPARE(controller.leaveCalls, 3);
        QVERIFY(client.desktop->isVisible());
        QCOMPARE(controller.shutdownCalls, 0);
    }

    void aFilmFromAnotherDeviceBringsTheWindowBack()
    {
        EngineStub engine;
        ShutdownControllerStub controller;
        controller.engine = &engine;
        ClientWindows client(&controller);
        QTRY_VERIFY(client.desktop->isVisible());
        controller.play(u"song"_s);
        client.desktop->close();
        QTRY_VERIFY(!client.desktop->isVisible());
        controller.setPlayerOpen(true);
        QTRY_VERIFY(client.desktop->isVisible());
        QVERIFY(client.controls->isVisible());
    }

    void aNotificationReachesTheDesktopWhileTheWindowIsNotInUse()
    {
        ShutdownControllerStub controller;
        ClientWindows client(&controller);
        client.desktop->requestActivate();
        QTRY_VERIFY(client.desktop->isActive());
        QObject *center = client.notificationCenter();
        QVERIFY(center->property("watchesArrivals").toBool());
        client.arrive();
        QCOMPARE(client.tray.messages, QStringList{});

        const QStringList told{u"notifications: New sign-in"_s};
        QWindow other;
        const std::function<void()> leave[] = {
            [&] { client.desktop->showMinimized(); },
            [&] { client.menu.trigger(u"window"_s); },
            [&] {
                other.show();
                other.requestActivate();
                QVERIFY(QTest::qWaitForWindowActive(&other));
            },
        };
        for (const auto &goElsewhere : leave) {
            goElsewhere();
            client.tray.messages.clear();
            client.arrive();
            QCOMPARE(client.tray.messages, told);
            emit client.tray.messageClicked(u"notifications"_s);
            QTRY_VERIFY(client.desktop->isActive() && client.desktop->isVisible());
            QVERIFY(center->property("panelOpen").toBool());
            QMetaObject::invokeMethod(center, "closePanel");
        }

        // Behind a film the panel would open unseen, and still be there after it.
        controller.setPlayerOpen(true);
        client.desktop->showMinimized();
        emit client.tray.messageClicked(u"notifications"_s);
        QTRY_VERIFY(client.desktop->isActive() && client.desktop->isVisible());
        QVERIFY(!center->property("panelOpen").toBool());
        controller.setPlayerOpen(false);

        client.settings.setDesktopNotifications(false);
        QVERIFY(!center->property("watchesArrivals").toBool());
        client.settings.setDesktopNotifications(true);
        QVERIFY(center->property("watchesArrivals").toBool());
        client.uiMode.switchToTv();
        QVERIFY(!center->property("watchesArrivals").toBool());
    }

    void theMenuBarSteersTheWindowInUse()
    {
        ShutdownControllerStub controller;
        ClientWindows client(&controller);
        QTRY_VERIFY(client.desktop->isVisible());
        client.menu.trigger(u"zoom"_s);
        QTRY_COMPARE(client.desktop->visibility(), QWindow::Maximized);
        client.menu.trigger(u"zoom"_s);
        QTRY_COMPARE(client.desktop->visibility(), QWindow::Windowed);
        client.menu.trigger(u"minimize"_s);
        QTRY_COMPARE(client.desktop->visibility(), QWindow::Minimized);
        client.menu.trigger(u"front"_s);
        QTRY_VERIFY(client.desktop->isActive());
        client.uiMode.switchToTv();
        QTRY_VERIFY(client.tv->isVisible());
        client.menu.trigger(u"minimize"_s);
        QTRY_COMPARE(client.tv->visibility(), QWindow::Minimized);
        QVERIFY(!client.desktop->isVisible());
    }

    void theTitleBarHasTheButtonsAndTheFullScreenOfTheWindow()
    {
        ShutdownControllerStub controller;
        ClientWindows client(&controller);
        QTRY_VERIFY(client.desktop->isVisible());
        const auto button = [&](const char *name) { return client.root->findChild<QQuickItem *>(QString::fromLatin1(name)); };
        QTRY_COMPARE(button("desktopTitleBar")->width(), client.desktop->width());
        QVERIFY(button("desktopTitleBarClose")->x() < client.desktop->width() / 2);
        QVERIFY(button("desktopTitleBarMinimize")->x() > client.desktop->width() / 2);
        QVERIFY(!button("desktopTitleBarMaximize")->isVisible());
        QVERIFY(QMetaObject::invokeMethod(client.root->findChild<QObject *>(u"desktopTitleBar"_s), "fullScreenRequested"));
        QTRY_COMPARE(client.desktop->visibility(), QWindow::FullScreen);
    }

    void onlyTheShellInUseHandlesWhatThePlayerForwards()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        EngineStub player;
        DiscMenuStub menu;
        ShutdownControllerStub controller;
        controller.engine = &player;
        controller.menu = &menu;
        AuthStub auth;
        OverlayStub overlay;
        QProcessEnvironment desktopEnv;
        UiModeStore uiMode(QDir(directory.path()).filePath(u"desktop.ini"_s), QString(), desktopEnv);
        QQmlEngine engine;
        engine.rootContext()->setContextProperty(u"appController"_s, &controller);
        engine.rootContext()->setContextProperty(u"playbackOverlay"_s, &overlay);
        engine.rootContext()->setContextProperty(u"uiModeController"_s, &uiMode);
        engine.rootContext()->setContextProperty(u"desktopAuth"_s, &auth);
        QQmlComponent component(&engine, QUrl::fromLocalFile(QStringLiteral(BAANDER_QT_MAIN_QML_PATH)));
        QVERIFY2(component.isReady(), qPrintable(component.errorString()));
        QScopedPointer<QObject> root(component.create());
        QVERIFY2(root != nullptr, qPrintable(component.errorString()));
        controller.setPlayerOpen(true);

        int expected = 0;
        for (const QString &mode : {u"desktop"_s, u"tv"_s, u"desktop"_s}) {
            uiMode.setMode(mode);
            QCOMPARE(uiMode.mode(), mode);
            QTest::qWait(20);
            ++expected;
            emit player.clientMessage(u"key"_s, {u"space"_s});
            QCOMPARE(player.toggles, expected);
            emit player.finished();
            QCOMPARE(menu.endedTitles, expected);
        }
    }

    void aStartInTheTvModeMakesNothingOfTheDesktopMode()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        ShutdownControllerStub controller;
        OverlayStub overlay;
        UiModeStore uiMode(QDir(directory.path()).filePath(u"desktop.ini"_s), u"tv"_s, QProcessEnvironment());
        QQmlEngine engine;
        engine.rootContext()->setContextProperty(u"appController"_s, &controller);
        engine.rootContext()->setContextProperty(u"playbackOverlay"_s, &overlay);
        engine.rootContext()->setContextProperty(u"uiModeController"_s, &uiMode);
        QQmlComponent component(&engine, QUrl::fromLocalFile(QStringLiteral(BAANDER_QT_MAIN_QML_PATH)));
        QScopedPointer<QObject> root(component.create());
        QVERIFY2(root != nullptr, qPrintable(component.errorString()));
        auto *tvWindow = qobject_cast<QQuickWindow *>(root->property("tvWindow").value<QObject *>());
        auto *desktopWindow = qobject_cast<QQuickWindow *>(root->property("desktopWindow").value<QObject *>());
        QTRY_VERIFY(tvWindow->isVisible());
        QVERIFY(tvWindow->findChild<QObject *>(u"appRoot"_s) != nullptr);
        QVERIFY(root->findChild<QObject *>(u"desktopRoot"_s) == nullptr);

        // Each size of the TV mode fills the window, and a smaller one has more room for the pages.
        auto *canvas = tvWindow->findChild<QQuickItem *>(u"tvCanvas"_s);
        const auto drawn = [canvas] { return (canvas->size() * canvas->scale()).toSize(); };
        QCOMPARE(uiMode.tvSize(), u"normal"_s);
        QTRY_COMPARE(drawn(), tvWindow->size());
        const qreal normal = canvas->width();
        uiMode.changeTvSize();
        QCOMPARE(uiMode.tvSize(), u"large"_s);
        QTRY_COMPARE(drawn(), tvWindow->size());
        QCOMPARE_LT(canvas->width(), normal);
        uiMode.changeTvSize();
        QCOMPARE(uiMode.tvSize(), u"small"_s);
        QTRY_COMPARE(drawn(), tvWindow->size());
        QCOMPARE_GT(canvas->width(), normal);

        QVERIFY(uiMode.switchToDesktop());
        QTRY_VERIFY(desktopWindow->isVisible());
        const QPointer<QObject> desktopRoot = root->findChild<QObject *>(u"desktopRoot"_s);
        QVERIFY(desktopRoot != nullptr);
        QVERIFY(uiMode.switchToTv());
        QTRY_VERIFY(tvWindow->isVisible());
        QVERIFY2(desktopRoot != nullptr, "It is kept.");
    }

    void closingEitherWindowRequestsOneShutdown()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        ShutdownControllerStub controller;
        OverlayStub overlay;
        QProcessEnvironment desktopEnv;
        UiModeStore uiMode(QDir(directory.path()).filePath(u"desktop.ini"_s), QString(), desktopEnv);
        QQmlEngine engine;
        engine.rootContext()->setContextProperty(u"appController"_s, &controller);
        engine.rootContext()->setContextProperty(u"playbackOverlay"_s, &overlay);
        engine.rootContext()->setContextProperty(u"uiModeController"_s, &uiMode);
        QQmlComponent component(&engine, QUrl::fromLocalFile(QStringLiteral(BAANDER_QT_MAIN_QML_PATH)));
        QVERIFY2(component.isReady(), qPrintable(component.errorString()));
        QScopedPointer<QObject> root(component.create());
        QVERIFY2(root != nullptr, qPrintable(component.errorString()));
        auto *tvWindow = qobject_cast<QQuickWindow *>(root->property("tvWindow").value<QObject *>());
        auto *desktopWindow = qobject_cast<QQuickWindow *>(root->property("desktopWindow").value<QObject *>());
        QVERIFY(tvWindow != nullptr);
        QVERIFY(desktopWindow != nullptr);
        QTest::qWait(50);
        QVERIFY(desktopWindow->isVisible());

        desktopWindow->close();
        QTest::qWait(10);
        QCOMPARE(controller.shutdownCalls, 1);
        QVERIFY(root->property("shutdownInProgress").toBool());

        uiMode.switchToTv();
        QTRY_VERIFY_WITH_TIMEOUT(tvWindow->isVisible(), 2000);
        tvWindow->close();
        QTest::qWait(10);
        QCOMPARE(controller.shutdownCalls, 1);
        desktopWindow->close();
        QTest::qWait(10);
        QCOMPARE(controller.shutdownCalls, 1);
    }

    void quittingWaitsForTheServerToHearOfTheEndButNotForLong()
    {
        for (const bool answers : {true, false}) {
            EngineStub engine;
            engine.releasing = true;
            ShutdownControllerStub controller;
            controller.engine = &engine;
            ClientWindows client(&controller);
            QObject *limit = client.root->property("shutdownTimer").value<QObject *>();
            QVERIFY(limit->property("interval").toInt() <= 5000);
            if (!answers) limit->setProperty("interval", 200);
            QTRY_VERIFY(client.desktop->isVisible());
            QSignalSpy quit(&client.engine, &QQmlEngine::quit);

            client.desktop->close();
            QCOMPARE(controller.shutdownCalls, 1);
            controller.finishShutdown();
            QTest::qWait(50);
            QCOMPARE(quit.size(), 0);
            if (answers) {
                engine.releasing = false;
                emit engine.released();
            }
            QTRY_COMPARE(quit.size(), 1);
        }
    }

#ifdef Q_OS_UNIX
    void theSystemEndsTheClientOnceItsEncodedSessionIsReleased()
    {
        const auto send = [](int signal) { return [signal] { raise(signal); }; };
        const auto quit = [] {
            QEvent event(QEvent::Quit);
            QCoreApplication::sendEvent(qApp, &event);
        };
        for (const std::function<void()> &end : std::initializer_list<std::function<void()>>{send(SIGTERM), send(SIGINT), quit}) {
            QTemporaryDir directory;
            seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
            FakeSessionServer server({{u"member-a"_s, u"access-a"_s}});
            QStringList released;
            int signs = 0;
            server.extraHandler = [&](const LocalHttpServer::Request &request) {
                const QString requestId = QJsonDocument::fromJson(request.body).object().value(u"requestId"_s).toString();
                if (request.path == u"/api/stream/delivery"_s) {
                    return jsonResponse(200, QJsonObject{
                        {u"kind"_s, u"encoded"_s}, {u"url"_s, QJsonValue::Null}, {u"requestId"_s, requestId}, {u"jobId"_s, u"job-1"_s},
                        {u"selection"_s, QJsonObject{{u"container"_s, u"mp4"_s}, {u"transport"_s, u"hls"_s},
                                                     {u"videoStreamIndex"_s, 0}, {u"audioStreamIndex"_s, 1}}}});
                }
                if (request.path == u"/api/stream/sign"_s) {
                    ++signs;
                    return jsonResponse(200, QJsonObject{
                        {u"url"_s, u"https://media.baander.app/api/transcode/video/master.m3u8?set=job-1.1&exp=4102444800&sig=sig"_s},
                        {u"requestId"_s, requestId}, {u"jobId"_s, u"job-1"_s}, {u"jobIds"_s, QJsonArray{u"job-1"_s}},
                        {u"sessionId"_s, u"session-1"_s}, {u"generation"_s, 1}, {u"revision"_s, 1}, {u"position"_s, 0},
                        {u"startTime"_s, 0}, {u"duration"_s, 3600}, {u"ready"_s, true}, {u"status"_s, u"running"_s},
                        {u"renditionSet"_s, u"job-1.1"_s}, {u"preparationStage"_s, QJsonValue::Null}});
                }
                if (request.method == "DELETE") {
                    released.append(QString::fromUtf8(request.path));
                    return noContent();
                }
                return mediaFixtureHandler(request);
            };
            AppController controller(fixtureOptions(directory.path(), server));
            controller.musicEngine().setLoudnessMeasurer(nullptr);
            controller.activateMember(u"member-a"_s);
            QTRY_COMPARE_WITH_TIMEOUT(controller.route(), u"shell"_s, 5000);
            controller.openMovieDetail(u"movie-arrival"_s);
            QTRY_VERIFY_WITH_TIMEOUT(!controller.movieDetail().isEmpty(), 5000);
            controller.playMovieVideo(u"video-movie-arrival"_s, 0);
            QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().state(), u"playing"_s, 5000);
            QCOMPARE(released, QStringList());
            QCOMPARE(signs, 1);

            ClientWindows client(&controller);
            QTRY_VERIFY(client.desktop->isVisible());
            baander::app::TerminationSignals termination;
            connect(&termination, &baander::app::TerminationSignals::received, &client.menu, &ApplicationMenu::quitRequested);
            baander::app::SystemQuit systemQuit([&controller] { return controller.shuttingDown(); });
            connect(&systemQuit, &baander::app::SystemQuit::requested, &client.menu, &ApplicationMenu::quitRequested);
            QTimer::singleShot(0, qApp, end);
            QElapsedTimer elapsed;
            elapsed.start();
            QCOMPARE(QCoreApplication::exec(), 0);
            QCOMPARE(released, QStringList{u"/api/transcode/sessions/session-1"_s});
            QVERIFY(elapsed.elapsed() < 4000);
            QCOMPARE(controller.videoEngine().state(), u"idle"_s);
        }
    }

    void aSecondSignalIsTheSystemsAgain()
    {
        struct sigaction action = {};
        {
            baander::app::TerminationSignals termination;
            QSignalSpy received(&termination, &baander::app::TerminationSignals::received);
            raise(SIGTERM);
            QCOMPARE(received.size(), 0);
            QTRY_COMPARE(received.size(), 1);
            sigaction(SIGTERM, nullptr, &action);
            QVERIFY(action.sa_handler == SIG_DFL);
            sigaction(SIGINT, nullptr, &action);
            QVERIFY(action.sa_handler != SIG_DFL);
        }
        sigaction(SIGINT, nullptr, &action);
        QVERIFY(action.sa_handler == SIG_DFL);
    }
#endif
};

QTEST_MAIN(DesktopIntegrationTest)
#include "tst_desktop_integration.moc"
