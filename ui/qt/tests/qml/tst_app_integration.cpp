#include "app_test_fixture.h"

#include "app/desktop_image_provider.h"
#include "desktop/desktop_image_source.h"

#include <QBuffer>
#include <QImage>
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
Q_IMPORT_QML_PLUGIN(Baander_Desktop_ComponentsPlugin)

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

/** As DesktopClient names a picture for an Image. */
class PictureNames : public QObject
{
    Q_OBJECT

public:
    Q_INVOKABLE QString imageSource(const QString &address) const { return baander::desktop::desktopImageSource(address); }
};

LocalHttpServer::Response coverResponse()
{
    QImage image(300, 300, QImage::Format_RGB32);
    image.fill(Qt::red);
    QByteArray bytes;
    QBuffer buffer(&bytes);
    buffer.open(QIODevice::WriteOnly);
    image.save(&buffer, "PNG");
    return {200, {}, bytes};
}

/**
 * The scene owns its objects, so an assertion that returns early still deletes them before the
 * engine. ~QQmlEngine deletes the QML singletons, and a binding that outlives them crashes.
 */
struct LoadedQml
{
    QQmlComponent *component = nullptr;
    QQuickWindow *window = nullptr;
    QObject *root = nullptr;

    LoadedQml() = default;
    Q_DISABLE_COPY_MOVE(LoadedQml)
    ~LoadedQml()
    {
        delete root;
        delete window;
        delete component;
    }

    QObject *child(const QString &name) const
    {
        return root ? root->findChild<QObject *>(name) : nullptr;
    }
};

bool loadApp(QQmlEngine &engine, AppController &controller, OverlayStub &overlay, LoadedQml &loaded)
{
    engine.rootContext()->setContextProperty(QStringLiteral("testController"), &controller);
    engine.rootContext()->setContextProperty(QStringLiteral("testOverlay"), &overlay);
    engine.rootContext()->setContextProperty(QStringLiteral("desktopClient"), new PictureNames);
    engine.addImageProvider(QStringLiteral("desktop"), new DesktopImageProvider([&controller] { return controller.mediaApi(); }));
    loaded.component = new QQmlComponent(&engine);
    loaded.component->setData(QByteArrayLiteral(R"(
        import QtQuick
        import Baander.Screens
        AppRoot {
            anchors.fill: parent
            controller: testController
            playbackOverlay: testOverlay
        }
    )"), QUrl(QStringLiteral("qrc:/test/AppRootIntegration.qml")));
    if (!loaded.component->isReady()) {
        qWarning("%s", qPrintable(loaded.component->errorString()));
        return false;
    }
    loaded.window = new QQuickWindow();
    loaded.window->resize(1920, 1080);
    loaded.root = loaded.component->create();
    if (loaded.root == nullptr) return false;
    if (auto *item = qobject_cast<QQuickItem *>(loaded.root)) item->setParentItem(loaded.window->contentItem());
    loaded.window->show();
    QTest::qWait(0);
    return true;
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
        // AppRoot moves the focus in a deferred call after the route change, and a key goes to the
        // item that has the focus when it arrives.
        const QString memberCard = u"pickerMember-"_s + controller.memberStore().members().first().id;
        QTRY_VERIFY_WITH_TIMEOUT(loaded.window->activeFocusItem() != nullptr
                                 && loaded.window->activeFocusItem()->objectName() == memberCard, 5000);
        QTest::keyClick(loaded.window, Qt::Key_Return);
        QTRY_VERIFY_WITH_TIMEOUT(controller.route() == u"shell"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(isVisible(shell), 5000);
        QVERIFY(controller.activeMemberId() == controller.memberStore().members().first().id);
        QTest::qWait(50);
    }

    void musicCatalogNavigationAndNowPlaying()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}});
        QByteArray coverReader;
        server.extraHandler = [&coverReader](const LocalHttpServer::Request &request) {
            if (request.path != u"/api/albums/album-1/cover"_s) return mediaFixtureHandler(request);
            coverReader = request.headers.value("authorization");
            return coverResponse();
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
        QObject *cover = loaded.child(u"nowPlayingArtwork"_s);
        QVERIFY(cover != nullptr);
        QTRY_VERIFY_WITH_TIMEOUT(isVisible(read(cover, "image").value<QObject *>()), 5000);
        QCOMPARE(coverReader, "DPoP access-a");

        // Back leaves playback running and restores the detail screen.
        QTest::keyClick(loaded.window, Qt::Key_Escape);
        QTRY_VERIFY_WITH_TIMEOUT(controller.musicPlaying(), 5000);
        QTRY_COMPARE_WITH_TIMEOUT(
            QQmlProperty::read(libraryRoot, QStringLiteral("currentScreen"))
                .value<QObject *>()->objectName(),
            u"catalogDetailScreen"_s, 5000);
    }

    void aGridAsksForTheCoversNearItsWindowWithTheMembersCredentials()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        seedMember(directory.path(), {u"member-a"_s, u"access-a"_s, u"Alice"_s});
        FakeSessionServer server({{u"member-a"_s, u"access-a"_s}});
        QSet<QByteArray> asked;
        QSet<QByteArray> readers;
        server.extraHandler = [&](const LocalHttpServer::Request &request) {
            if (request.path.startsWith("/api/images/")) {
                asked.insert(request.target);
                readers.insert(request.headers.value("authorization"));
                return coverResponse();
            }
            if (request.path != u"/api/albums/"_s) return mediaFixtureHandler(request);
            QJsonArray albums;
            for (int i = 0; i < 100; ++i) {
                albums.append(QJsonObject{{u"publicId"_s, u"album-%1"_s.arg(i)}, {u"title"_s, u"Album %1"_s.arg(i)},
                                          {u"coverImage"_s, QJsonObject{{u"url"_s, u"/api/images/cover-%1/file"_s.arg(i)}}}});
            }
            return jsonResponse(200, QJsonObject{{u"data"_s, albums}});
        };
        AppController controller(fixtureOptions(directory.path(), server));
        controller.musicEngine().setLoudnessMeasurer(nullptr);
        controller.activateMember(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(controller.homeModel().state() == u"ready"_s, 5000);

        QQmlEngine engine;
        OverlayStub overlay;
        LoadedQml loaded;
        QVERIFY(loadApp(engine, controller, overlay, loaded));
        QObject *workspace = loaded.child(u"appWorkspace"_s);
        QVERIFY(workspace != nullptr);
        QTest::qWait(50);
        QTest::keyClick(loaded.window, Qt::Key_Right);
        QTest::keyClick(loaded.window, Qt::Key_Up);
        asked.clear();
        QTest::keyClick(loaded.window, Qt::Key_Return);
        QTRY_VERIFY_WITH_TIMEOUT(controller.gridModel().state() == u"ready"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(loaded.child(u"catalogGrid"_s) != nullptr, 5000);
        QObject *tiles = read(loaded.child(u"catalogGrid"_s), "flickable").value<QObject *>();
        QVERIFY(tiles != nullptr);
        const auto tileAt = [tiles](int index) {
            QQuickItem *tile = nullptr;
            QMetaObject::invokeMethod(tiles, "itemAtIndex", Q_RETURN_ARG(QQuickItem *, tile), Q_ARG(int, index));
            return tile;
        };
        const auto pictureOf = [&tileAt](int index) {
            QQuickItem *tile = tileAt(index);
            return tile ? QQmlProperty::read(tile, u"artwork.image.status"_s).toInt() : -1;
        };
        constexpr int ready = 1;
        QTRY_COMPARE_WITH_TIMEOUT(pictureOf(0), ready, 5000);
        QTest::qWait(100);
        QCOMPARE(readers, QSet<QByteArray>{"DPoP access-a"});
        // The tiles are 240 pixels wide, and the window shows less than three rows of five. The first covers were on the home page.
        QVERIFY(!asked.contains("/api/images/cover-0/file?preset=small"));
        QVERIFY(asked.contains("/api/images/cover-14/file?preset=small"));
        QVERIFY2(asked.size() <= 20, qPrintable(QString::number(asked.size())));
        QVERIFY(tileAt(99) == nullptr);

        for (int i = 0; i < 19; ++i) QTest::keyClick(loaded.window, Qt::Key_Down);
        QTRY_COMPARE_WITH_TIMEOUT(pictureOf(95), ready, 5000);
        QVERIFY(tileAt(0) == nullptr);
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

        // A key brings the controls, Back takes them away, and the second Back leaves the player and stops it.
        QTest::keyClick(loaded.window, Qt::Key_Down);
        QTRY_VERIFY_WITH_TIMEOUT(read(player, "controlsShown").toBool(), 1000);
        QTest::keyClick(loaded.window, Qt::Key_Escape);
        QTRY_VERIFY_WITH_TIMEOUT(!read(player, "controlsShown").toBool(), 1000);
        QVERIFY(controller.playerOpen());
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
    }
};

QTEST_MAIN(AppQmlIntegrationTest)
#include "tst_app_integration.moc"
