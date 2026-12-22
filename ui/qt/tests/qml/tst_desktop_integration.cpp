#include "app_test_fixture.h"

#include "app/playback_overlay.h"
#include "app/ui_mode_store.h"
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
using baander::platform::ApplicationMenu;

namespace {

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

signals:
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
    Q_PROPERTY(QString keyStorageSummary READ emptyString CONSTANT)
    Q_PROPERTY(QVariantList shellMembers READ emptyList CONSTANT)
    Q_PROPERTY(bool boxRefreshRateMatching READ trueValue CONSTANT)
    Q_PROPERTY(QString boxKeyStorageSummary READ emptyString CONSTANT)
    Q_PROPERTY(QString boxKeyStorageBackend READ fileBackend CONSTANT)
    Q_PROPERTY(QString boxServerUrl READ serverBaseUrl CONSTANT)
    Q_PROPERTY(QString boxConfigPath READ emptyString CONSTANT)
    Q_PROPERTY(QString boxSettingsStatusMessage READ emptyString CONSTANT)
    Q_PROPERTY(QVariantMap settingsMember READ emptyMap CONSTANT)
    Q_PROPERTY(bool settingsHasPin READ falseValue CONSTANT)
    Q_PROPERTY(QString settingsKeyStorageSummary READ emptyString CONSTANT)
    Q_PROPERTY(QString settingsKeyStorageBackend READ fileBackend CONSTANT)
    Q_PROPERTY(QString settingsErrorMessage READ emptyString CONSTANT)
    Q_PROPERTY(QString settingsStatusMessage READ emptyString CONSTANT)
    Q_PROPERTY(bool settingsClearingPin READ falseValue CONSTANT)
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
    QString fileBackend() const { return u"file"_s; }
    bool trueValue() const { return true; }
    bool falseValue() const { return false; }
    int zeroValue() const { return 0; }
    bool shutdownComplete() const { return shutdownComplete_; }
    bool shuttingDown() const { return shuttingDown_; }
    bool playerOpen() const { return playerOpen_; }

    void setPlayerOpen(bool open)
    {
        if (playerOpen_ == open) return;
        playerOpen_ = open;
        emit playerOpenChanged();
    }

    Q_INVOKABLE void shutdown()
    {
        if (shuttingDown_) return;
        shuttingDown_ = true;
        ++shutdownCalls;
        emit stateChanged();
    }

    int shutdownCalls = 0;
    QObject *engine = nullptr;
    QObject *menu = nullptr;

signals:
    void stateChanged();
    void playerOpenChanged();

private:
    bool shuttingDown_ = false;
    bool shutdownComplete_ = false;
    bool playerOpen_ = false;
};

bool isVisible(QObject *object)
{
    return object != nullptr && object->property("visible").toBool();
}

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
        QCOMPARE(desktopWindow->minimumWidth(), 1024);
        QCOMPARE(desktopWindow->minimumHeight(), 680);
        QVERIFY(desktopWindow->flags().testFlag(Qt::FramelessWindowHint));
        QVERIFY(!desktopWindow->flags().testFlag(Qt::WindowTitleHint));
        QTest::qWait(50);
        QVERIFY(desktopWindow->isVisible());
        QVERIFY(!tvWindow->isVisible());

        QObject *titleBar = root->findChild<QObject *>(u"desktopTitleBar"_s);
        QVERIFY(titleBar != nullptr);
        QVERIFY(titleBar->property("visible").toBool());
        QCOMPARE(titleBar->property("height").toInt(), 32);
        QObject *resizeHandles = root->findChild<QObject *>(u"desktopResizeHandles"_s);
        QVERIFY(resizeHandles != nullptr);
        QVERIFY(resizeHandles->property("visible").toBool());
        QObject *desktopRoot = root->findChild<QObject *>(u"desktopRoot"_s);
        QVERIFY(desktopRoot != nullptr);
        auto *desktopRootItem = qobject_cast<QQuickItem *>(desktopRoot);
        QVERIFY(desktopRootItem != nullptr);
        QCOMPARE(desktopRootItem->y(), 32.0);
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
        QTRY_COMPARE_WITH_TIMEOUT(desktopRootItem->y(), 0.0, 2000);
        QTRY_VERIFY_WITH_TIMEOUT(!resizeHandles->property("visible").toBool(), 2000);
        QVERIFY(QMetaObject::invokeMethod(shell, "toggleFullScreen"));
        QTRY_COMPARE_WITH_TIMEOUT(desktopWindow->visibility(), QWindow::Windowed, 2000);
        QTRY_VERIFY_WITH_TIMEOUT(titleBar->property("visible").toBool(), 2000);
        QCOMPARE(titleBar->property("height").toInt(), 32);
        QTRY_COMPARE_WITH_TIMEOUT(desktopRootItem->y(), 32.0, 2000);

        const QString memberBefore = controller.activeMemberId();
        const QVariantList queueBefore = controller.playbackQueue().queue();
        const QString titleBefore = controller.playbackQueue().currentTitle();
        const double volumeBefore = controller.musicEngine().volume();
        const QString routeBefore = controller.route();

        QVERIFY(uiMode.switchToTv());
        QTRY_VERIFY_WITH_TIMEOUT(tvWindow->isVisible(), 2000);
        QTRY_VERIFY_WITH_TIMEOUT(!desktopWindow->isVisible(), 2000);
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

    void desktopPlayerWindowFollowsPlaybackAboveTheShell()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        ShutdownControllerStub controller;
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
        auto *desktopWindow = qobject_cast<QQuickWindow *>(root->property("desktopWindow").value<QObject *>());
        auto *playerWindow = qobject_cast<QQuickWindow *>(root->property("desktopPlayerWindow").value<QObject *>());
        QVERIFY(desktopWindow != nullptr);
        QVERIFY(playerWindow != nullptr);
        QTest::qWait(50);
        QVERIFY(desktopWindow->isVisible());
        QVERIFY(!playerWindow->isVisible());
        QVERIFY(playerWindow->flags().testFlag(Qt::FramelessWindowHint));
        QVERIFY(playerWindow->flags().testFlag(Qt::WindowStaysOnTopHint));
        QObject *overlayItem = playerWindow->findChild<QObject *>(u"desktopVideoPlayer"_s);
        QVERIFY(overlayItem != nullptr);
        QObject *videoSurface = playerWindow->findChild<QObject *>(u"desktopPlayerVideoSurface"_s);
        QVERIFY(videoSurface != nullptr);
        QVERIFY(videoSurface->property("z").toDouble() < 0);
        QVERIFY(!videoSurface->property("visible").toBool());
        QCOMPARE(playerWindow->color().alpha(), 0);

        controller.setPlayerOpen(true);
        QTRY_VERIFY_WITH_TIMEOUT(playerWindow->isVisible(), 2000);
        QTRY_VERIFY_WITH_TIMEOUT(!desktopWindow->isVisible(), 2000);
        QTRY_COMPARE_WITH_TIMEOUT(playerWindow->width(), playerWindow->screen()->geometry().width(), 2000);
        QTRY_COMPARE_WITH_TIMEOUT(playerWindow->height(), playerWindow->screen()->geometry().height(), 2000);
        QObject *desktopRoot = root->findChild<QObject *>(u"desktopRoot"_s);
        QVERIFY(desktopRoot != nullptr);
        QObject *shell = desktopRoot->property("shell").value<QObject *>();
        QVERIFY(shell != nullptr);
        QVERIFY(QMetaObject::invokeMethod(shell, "navigate",
                                          Q_ARG(QVariant, QVariant(QStringLiteral("/movies/browse")))));
        QTest::qWait(20);
        QVERIFY(playerWindow->isVisible());

        controller.setPlayerOpen(false);
        QTRY_VERIFY_WITH_TIMEOUT(!playerWindow->isVisible(), 2000);
        QVERIFY(desktopWindow->isVisible());
    }

    void playerFullscreenStartsExpandedAndTogglesBackWithoutShellFullScreen()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        ShutdownControllerStub controller;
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
        auto *desktopWindow = qobject_cast<QQuickWindow *>(root->property("desktopWindow").value<QObject *>());
        auto *playerWindow = qobject_cast<QQuickWindow *>(root->property("desktopPlayerWindow").value<QObject *>());
        QVERIFY(desktopWindow != nullptr);
        QVERIFY(playerWindow != nullptr);
        controller.setPlayerOpen(true);
        QTRY_VERIFY_WITH_TIMEOUT(playerWindow->isVisible(), 2000);
        QTRY_VERIFY_WITH_TIMEOUT(root->property("playerFullscreen").toBool(), 2000);
        QTRY_VERIFY_WITH_TIMEOUT(!desktopWindow->isVisible(), 2000);
        QTRY_COMPARE_WITH_TIMEOUT(playerWindow->width(), playerWindow->screen()->geometry().width(), 2000);
        QTRY_COMPARE_WITH_TIMEOUT(playerWindow->height(), playerWindow->screen()->geometry().height(), 2000);
        QVERIFY(desktopWindow->visibility() != QWindow::FullScreen);
        QObject *overlayItem = playerWindow->findChild<QObject *>(u"desktopVideoPlayer"_s);
        QVERIFY(overlayItem != nullptr);

        QVERIFY(QMetaObject::invokeMethod(overlayItem, "toggleFullscreen"));
        QTRY_VERIFY_WITH_TIMEOUT(!root->property("playerFullscreen").toBool(), 2000);
        QTRY_VERIFY_WITH_TIMEOUT(desktopWindow->isVisible(), 2000);
        QTRY_COMPARE_WITH_TIMEOUT(playerWindow->width(), desktopWindow->width(), 2000);
        QVERIFY(desktopWindow->visibility() != QWindow::FullScreen);
        QVERIFY(QMetaObject::invokeMethod(overlayItem, "toggleFullscreen"));
        QTRY_VERIFY_WITH_TIMEOUT(root->property("playerFullscreen").toBool(), 2000);
        QTRY_VERIFY_WITH_TIMEOUT(!desktopWindow->isVisible(), 2000);

        controller.setPlayerOpen(false);
        QTRY_VERIFY_WITH_TIMEOUT(!playerWindow->isVisible(), 2000);
        QTRY_VERIFY_WITH_TIMEOUT(desktopWindow->isVisible(), 2000);
        QVERIFY(!root->property("playerFullscreen").toBool());
    }

    void theMenuHidesShowsAndSteersTheWindow()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        ShutdownControllerStub controller;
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
        QVERIFY(menu.isSettingsReachable());
        menu.trigger(u"window"_s);
        menu.trigger(u"settings"_s);
        QTRY_VERIFY(desktopWindow->isVisible());
        QTRY_COMPARE(shell->property("router").value<QObject *>()->property("path").toString(), u"/settings"_s);
        menu.trigger(u"fullScreen"_s);
        QTRY_COMPARE(desktopWindow->visibility(), QWindow::FullScreen);
        menu.trigger(u"fullScreen"_s);
        QTRY_COMPARE(desktopWindow->visibility(), QWindow::Windowed);

        // The video has a window of its own, which the menu cannot hide with this one.
        controller.setPlayerOpen(true);
        QTRY_VERIFY(!desktopWindow->isVisible());
        QVERIFY(!menu.isWindowHideable());
        QVERIFY(!menu.isSettingsReachable());
        menu.trigger(u"fullScreen"_s);
        QTRY_VERIFY(desktopWindow->isVisible());
        QVERIFY(!menu.isWindowHideable());
        controller.setPlayerOpen(false);
        QTRY_VERIFY(menu.isWindowHideable());

        uiMode.switchToTv();
        QTRY_VERIFY(!desktopWindow->isVisible());
        QVERIFY(!menu.isSettingsReachable());
        uiMode.switchToDesktop();

        menu.trigger(u"quit"_s);
        menu.trigger(u"quit"_s);
        QCOMPARE(controller.shutdownCalls, 1);
        QVERIFY(root->property("shutdownInProgress").toBool());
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
};

QTEST_MAIN(DesktopIntegrationTest)
#include "tst_desktop_integration.moc"
