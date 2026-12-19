#include "app_test_fixture.h"

#include <QQmlComponent>
#include <QQmlContext>
#include <QQmlEngine>
#include <QQmlEngineExtensionPlugin>
#include <QQmlProperty>
#include <QQuickItem>
#include <QQuickWindow>
#include <QSignalSpy>
#include <QTest>
#include <QTimer>

Q_IMPORT_QML_PLUGIN(Baander_ThemePlugin)
Q_IMPORT_QML_PLUGIN(Baander_ComponentsPlugin)
Q_IMPORT_QML_PLUGIN(Baander_ScreensPlugin)
Q_IMPORT_QML_PLUGIN(Baander_TypographyPlugin)

using namespace Qt::StringLiterals;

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

struct LoadedQml
{
    QQmlComponent *component = nullptr;
    QQuickWindow *window = nullptr;
    QObject *root = nullptr;

    QObject *child(const QString &name) const
    {
        return root ? root->findChild<QObject *>(name) : nullptr;
    }
};

bool loadApp(QQmlEngine &engine, AppController &controller, OverlayStub &overlay, LoadedQml &loaded)
{
    engine.rootContext()->setContextProperty(QStringLiteral("testController"), &controller);
    engine.rootContext()->setContextProperty(QStringLiteral("testOverlay"), &overlay);
    auto *component = new QQmlComponent(&engine);
    component->setData(QByteArrayLiteral(R"(
        import QtQuick
        import Baander.Screens
        AppRoot {
            anchors.fill: parent
            controller: testController
            playbackOverlay: testOverlay
        }
    )"), QUrl(QStringLiteral("qrc:/test/AppRootIntegration.qml")));
    if (!component->isReady()) {
        qWarning("%s", qPrintable(component->errorString()));
        return false;
    }
    auto *window = new QQuickWindow();
    window->resize(1920, 1080);
    auto *root = component->create();
    if (root == nullptr) return false;
    if (auto *item = qobject_cast<QQuickItem *>(root)) item->setParentItem(window->contentItem());
    window->show();
    QTest::qWait(0);
    loaded.component = component;
    loaded.window = window;
    loaded.root = root;
    return true;
}

void cleanupApp(QQmlEngine &engine, LoadedQml &loaded)
{
    if (loaded.window != nullptr) loaded.window->hide();
    if (loaded.root != nullptr) {
        delete loaded.root;
        loaded.root = nullptr;
    }
    if (loaded.window != nullptr) {
        delete loaded.window;
        loaded.window = nullptr;
    }
    if (loaded.component != nullptr) {
        delete loaded.component;
        loaded.component = nullptr;
    }
    QTest::qWait(0);
    Q_UNUSED(engine);
}

bool isVisible(QObject *object)
{
    return object != nullptr && object->property("visible").toBool();
}

QVariant read(QObject *object, const char *name)
{
    return QQmlProperty::read(object, QString::fromLatin1(name));
}

} // namespace

class AppQmlIntegrationTest : public QObject
{
    Q_OBJECT

private slots:
    void signInFlowRoutesThroughPickerToShell()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        FakeSessionServer server({});
        bool approved = false;
        server.extraHandler = [&](const LocalHttpServer::Request &request) {
            return mediaFixtureHandler(request, &approved);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        QSet<QString> registered;
        connect(&controller.memberStore(), &MemberStore::membersChanged, this, [&] {
            for (const Member &member : controller.memberStore().members()) {
                if (registered.contains(member.id)) continue;
                registered.insert(member.id);
                server.addMember(member.id, u"access-new"_s);
            }
        });

        QQmlEngine engine;
        OverlayStub overlay;
        LoadedQml loaded;
        QVERIFY(loadApp(engine, controller, overlay, loaded));
        QObject *signInScreen = loaded.child(u"rootSignInScreen"_s);
        QObject *pickerScreen = loaded.child(u"rootPickerScreen"_s);
        QObject *shell = loaded.child(u"rootAppShell"_s);
        QVERIFY(signInScreen && pickerScreen && shell);
        QVERIFY(isVisible(signInScreen));
        QTRY_VERIFY_WITH_TIMEOUT(controller.deviceFlow().stateName() == u"waiting"_s, 5000);
        QTRY_COMPARE_WITH_TIMEOUT(read(signInScreen, "userCode").toString(), u"BCDF-GHJK"_s, 5000);

        QTimer::singleShot(30, this, [&approved] { approved = true; });
        QTRY_VERIFY_WITH_TIMEOUT(controller.memberStore().count() == 1, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.route() == u"picker"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(isVisible(pickerScreen), 5000);
        QVERIFY(!isVisible(signInScreen));
        QTest::keyClick(loaded.window, Qt::Key_Return);
        QTRY_VERIFY_WITH_TIMEOUT(controller.route() == u"shell"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(isVisible(shell), 5000);
        QVERIFY(controller.activeMemberId() == controller.memberStore().members().first().id);
        QTest::qWait(50);
        cleanupApp(engine, loaded);
    }

    void musicCatalogNavigationAndNowPlaying()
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
        QTRY_VERIFY_WITH_TIMEOUT(controller.route() == u"shell"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.homeModel().state() == u"ready"_s, 5000);

        QQmlEngine engine;
        OverlayStub overlay;
        LoadedQml loaded;
        QVERIFY(loadApp(engine, controller, overlay, loaded));
        QObject *shell = loaded.child(u"rootAppShell"_s);
        QObject *workspace = loaded.child(u"appWorkspace"_s);
        QVERIFY(shell && workspace);
        QTRY_VERIFY_WITH_TIMEOUT(isVisible(shell) && workspace != nullptr, 5000);
        QTest::qWait(50);

        QObject *libraryRoot = read(workspace, "libraryRoot").value<QObject *>();
        QVERIFY(libraryRoot != nullptr);
        QTRY_COMPARE_WITH_TIMEOUT(
            QQmlProperty::read(libraryRoot, QStringLiteral("currentScreen"))
                .value<QObject *>()->objectName(),
            u"musicHomeScreen"_s, 5000);

        // Right enters the content from the rail; Up reaches the header, Right twice selects
        // Playlists A-Z and OK opens the grid.
        QTest::keyClick(loaded.window, Qt::Key_Right);
        QTest::keyClick(loaded.window, Qt::Key_Up);
        QTest::keyClick(loaded.window, Qt::Key_Right);
        QTest::keyClick(loaded.window, Qt::Key_Right);
        QTest::keyClick(loaded.window, Qt::Key_Return);
        QTRY_COMPARE_WITH_TIMEOUT(controller.gridModel().kind(), u"playlists"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.gridModel().state() == u"ready"_s, 5000);
        QTRY_COMPARE_WITH_TIMEOUT(
            QQmlProperty::read(libraryRoot, QStringLiteral("currentScreen"))
                .value<QObject *>()->objectName(),
            u"catalogGridScreen"_s, 5000);
        QTest::qWait(50);
        QTest::keyClick(loaded.window, Qt::Key_Return);
        QTRY_VERIFY_WITH_TIMEOUT(controller.detailModel().state() == u"ready"_s, 5000);
        QTRY_COMPARE_WITH_TIMEOUT(controller.detailModel().publicId(), u"playlist-1"_s, 5000);
        QTest::qWait(100);
        QTest::keyClick(loaded.window, Qt::Key_Return);
        QTRY_VERIFY_WITH_TIMEOUT(controller.musicPlaying(), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.musicEngine().state() == u"playing"_s, 5000);
        QTRY_COMPARE_WITH_TIMEOUT(
            QQmlProperty::read(libraryRoot, QStringLiteral("currentScreen"))
                .value<QObject *>()->objectName(),
            u"nowPlayingScreen"_s, 5000);

        // Back leaves playback running and restores the detail screen.
        QTest::keyClick(loaded.window, Qt::Key_Escape);
        QTRY_VERIFY_WITH_TIMEOUT(controller.musicPlaying(), 5000);
        QTRY_COMPARE_WITH_TIMEOUT(
            QQmlProperty::read(libraryRoot, QStringLiteral("currentScreen"))
                .value<QObject *>()->objectName(),
            u"catalogDetailScreen"_s, 5000);
        cleanupApp(engine, loaded);
    }

    void videoDetailPlayerBackAndPromptOverlay()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        seedMember(directory.path(), {u"member-b"_s, u"access-b"_s, u"Bob"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}, {u"member-b"_s, u"access-b"_s}});
        server.extraHandler = [](const LocalHttpServer::Request &request) {
            return mediaFixtureHandler(request);
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        controller.activateMember(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.route() == u"shell"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.liveSessions().session(u"member-a"_s) != nullptr
                                 && controller.liveSessions().session(u"member-b"_s) != nullptr, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.liveSessions().session(u"member-a"_s)->isRegistered()
                                 && controller.liveSessions().session(u"member-b"_s)->isRegistered(), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(!controller.movieContinueWatching().isEmpty(), 5000);

        QQmlEngine engine;
        OverlayStub overlay;
        LoadedQml loaded;
        QVERIFY(loadApp(engine, controller, overlay, loaded));
        QObject *shell = loaded.child(u"rootAppShell"_s);
        QObject *workspace = loaded.child(u"appWorkspace"_s);
        QObject *player = loaded.child(u"rootPlayerScreen"_s);
        QObject *promptOverlay = loaded.child(u"tvPromptOverlay"_s);
        QVERIFY(shell && workspace && player && promptOverlay);
        QTRY_VERIFY_WITH_TIMEOUT(isVisible(shell), 5000);
        QTest::qWait(50);

        QTest::keyClick(loaded.window, Qt::Key_Down);
        QTest::keyClick(loaded.window, Qt::Key_Return);
        QTRY_COMPARE_WITH_TIMEOUT(
            QQmlProperty::read(workspace, QStringLiteral("section")).toString(), u"viewing"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(!controller.movieContinueWatching().isEmpty()
                                 && !controller.moviesLoading(), 5000);
        QTest::qWait(50);

        QTest::qWait(100);
        QTest::keyClick(loaded.window, Qt::Key_Right);
        QTest::qWait(20);
        QTest::keyClick(loaded.window, Qt::Key_Return);
        QTRY_VERIFY_WITH_TIMEOUT(!controller.movieDetail().isEmpty(), 5000);
        QTRY_COMPARE_WITH_TIMEOUT(controller.movieDetail().value(u"title"_s).toString(), u"Arrival"_s, 5000);
        QTest::qWait(50);
        QTest::keyClick(loaded.window, Qt::Key_Return);
        QTRY_VERIFY_WITH_TIMEOUT(controller.playerOpen(), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(isVisible(player), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.videoEngine().state() == u"playing"_s, 5000);
        QTRY_COMPARE_WITH_TIMEOUT(controller.playerTitle(), u"Arrival"_s, 5000);

        // A prompt from another member overlays the playing video; Back declines it and keeps
        // the movie playing.
        const QJsonObject song{{u"kind"_s, u"song"_s}, {u"publicId"_s, u"song-remote"_s}};
        server.sendTransferPrepare(u"member-b"_s, song);
        QTRY_VERIFY_WITH_TIMEOUT(controller.sendArbitrator().promptOpen(), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(isVisible(promptOverlay), 5000);
        QCOMPARE(overlay.promptVisible(), true);
        QTRY_VERIFY_WITH_TIMEOUT(
            read(promptOverlay, "prompt").value<QObject *>() != nullptr, 1000);
        QTest::qWait(30);
        QTest::keyClick(loaded.window, Qt::Key_Escape);
        QTRY_VERIFY_WITH_TIMEOUT(hasAck(server, u"member-b"_s, u"prepare"_s, u"rejected"_s,
                                        u"declined_at_destination"_s), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(!isVisible(promptOverlay), 5000);
        QCOMPARE(overlay.promptVisible(), false);
        QVERIFY(controller.playerOpen());
        QCOMPARE(controller.activeMemberId(), u"member-a"_s);

        // Back hides the chrome and the second Back leaves the player and stops it.
        QTRY_VERIFY_WITH_TIMEOUT(read(player, "backButton").value<QObject *>() != nullptr, 1000);
        QTest::keyClick(loaded.window, Qt::Key_Escape);
        QTest::keyClick(loaded.window, Qt::Key_Escape);
        QTRY_VERIFY_WITH_TIMEOUT(!controller.playerOpen(), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(!isVisible(player), 5000);
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().state(), u"idle"_s, 5000);

        // Accepting another member's send switches to them and opens their playback screen.
        server.sendTransferPrepare(u"member-b"_s, song);
        QTRY_VERIFY_WITH_TIMEOUT(controller.sendArbitrator().promptOpen(), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(isVisible(promptOverlay), 5000);
        QTest::qWait(30);
        QTest::keyClick(loaded.window, Qt::Key_Right);
        QTest::keyClick(loaded.window, Qt::Key_Return);
        QTRY_VERIFY_WITH_TIMEOUT(controller.activeMemberId() == u"member-b"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(controller.musicPlaying(), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(!isVisible(promptOverlay), 5000);
        QObject *switchedWorkspace = loaded.root->property("workspaceScreen").value<QObject *>();
        QVERIFY(switchedWorkspace != nullptr);
        QObject *libraryRoot = read(switchedWorkspace, "libraryRoot").value<QObject *>();
        QVERIFY(libraryRoot != nullptr);
        QTRY_COMPARE_WITH_TIMEOUT(
            QQmlProperty::read(libraryRoot, QStringLiteral("currentScreen"))
                .value<QObject *>()->objectName(),
            u"nowPlayingScreen"_s, 5000);
        cleanupApp(engine, loaded);
    }
};

QTEST_MAIN(AppQmlIntegrationTest)
#include "tst_app_integration.moc"
