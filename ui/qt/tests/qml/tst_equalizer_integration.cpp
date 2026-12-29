#include "playback/music_engine.h"

#include "../playback/music_fixture.h"
#include "scripted_client.h"

#include <QQmlComponent>
#include <QQmlContext>
#include <QQmlEngine>
#include <QQmlEngineExtensionPlugin>
#include <QQuickItem>
#include <QQuickWindow>
#include <QTest>

Q_IMPORT_QML_PLUGIN(Baander_DesktopThemePlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_ComponentsPlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_ScreensPlugin)
Q_IMPORT_QML_PLUGIN(Baander_TypographyPlugin)

using namespace Qt::StringLiterals;
using namespace baander::playback;

class EqualizerController : public QObject
{
    Q_OBJECT
    Q_PROPERTY(baander::playback::MusicEngine *musicEngine MEMBER musicEngine CONSTANT)
    Q_PROPERTY(baander::core::PlaybackQueue *playbackQueue MEMBER playbackQueue CONSTANT)

public:
    MusicEngine *musicEngine = nullptr;
    baander::core::PlaybackQueue *playbackQueue = nullptr;
};

class EqualizerIntegrationTest : public QObject
{
    Q_OBJECT

private slots:
    void thePageDrivesTheEngine()
    {
        MusicFixture fixture;
        fixture.engine.setLocalPlayback(true);
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        const auto filters = [&fixture] { return fixture.mainBackend->properties.value(u"af"_s).toString(); };
        const QString equalizer = filters();
        QVERIFY(equalizer.startsWith(u"@baander:"_s));

        EqualizerController controller;
        controller.musicEngine = &fixture.engine;
        controller.playbackQueue = &fixture.queue;
        QQmlEngine qml;
        qml.rootContext()->setContextProperty(u"testController"_s, &controller);
        qmlRegisterType<baander::desktop::test::ScriptedClient>("Baander.Test", 1, 0, "ScriptedClient");
        QQmlComponent component(&qml);
        component.setData(R"(
            import QtQuick
            import Baander.Desktop.Screens
            import Baander.Test
            Window {
                width: 1200; height: 900; visible: true
                ScriptedClient {
                    id: nothingSaved
                    server: ({ request: (method, path, body, query, callback) => callback({ ok: true, status: 204, data: null }) })
                }
                EqualizerPage { objectName: "page"; controller: testController; client: nothingSaved }
            }
        )", QUrl());
        const std::unique_ptr<QObject> window(component.create());
        QVERIFY2(window, qPrintable(component.errorString()));
        auto *page = window->findChild<QQuickItem *>(u"page"_s);
        QVERIFY(page != nullptr);
        auto *model = page->property("model").value<QObject *>();
        QVERIFY(model != nullptr);
        QTRY_VERIFY(model->property("prefsLoaded").toBool());

        // The visualizer is on screen, so the signal is measured, and mpv's filter stays as it is.
        QTRY_VERIFY(fixture.engine.audioAnalysis()->isWatched());
        QCOMPARE(filters(), equalizer);

        const QStringList before = fixture.engine.soundStages();
        QVERIFY(QMetaObject::invokeMethod(model, "setBandGain", Q_ARG(QVariant, 5), Q_ARG(QVariant, 6.0)));
        QCOMPARE(fixture.engine.audioPreferences().bands.at(5).gain, 6.0);
        // It is heard at once. The preamp is stage 0, so band 5 is stage 6.
        const QStringList edited = fixture.engine.soundStages();
        QCOMPARE(edited.size(), before.size());
        QVERIFY(edited.at(6) != before.at(6));
        QVERIFY(QMetaObject::invokeMethod(page, "discardEdits"));
        QCOMPARE(fixture.engine.audioPreferences().bands.at(5).gain, 0.0);
        QCOMPARE(model->property("dirty").toBool(), false);

        const QVariantList devices{QVariantMap{{u"name"_s, u"pipewire/usb"_s}, {u"description"_s, u"Headphones"_s}}};
        emit fixture.mainBackend->propertyChanged(u"audio-device-list"_s, devices);
        auto *outputs = page->findChild<QObject *>(u"equalizerAudioOutputBox"_s);
        QVERIFY(outputs != nullptr);
        QCOMPARE(outputs->property("optionCount").toInt(), 2);
        QVERIFY(QMetaObject::invokeMethod(outputs, "optionSelected", Q_ARG(QString, u"pipewire/usb"_s)));
        QCOMPARE(fixture.mainBackend->properties.value(u"audio-device"_s).toString(), u"pipewire/usb"_s);

        page->setVisible(false);
        QVERIFY(!fixture.engine.audioAnalysis()->isWatched());
        fixture.engine.stop();
    }
};

QTEST_MAIN(EqualizerIntegrationTest)
#include "tst_equalizer_integration.moc"
