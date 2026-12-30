#pragma once

#include "app_test_fixture.h"

#include "app/desktop_image_provider.h"
#include "desktop/desktop_image_source.h"
#include "typography/fonts.h"

#include <QQmlComponent>
#include <QQmlContext>
#include <QQmlEngine>
#include <QQmlProperty>
#include <QQuickItem>
#include <QQuickWindow>
#include <QTest>

using namespace Qt::StringLiterals;

/** The TV mode's real pages on a real AppController. */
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

inline bool loadApp(QQmlEngine &engine, AppController &controller, OverlayStub &overlay, LoadedQml &loaded)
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

inline bool isVisible(QObject *object)
{
    return object != nullptr && object->property("visible").toBool();
}

inline QVariant read(QObject *object, const char *name)
{
    return QQmlProperty::read(object, QString::fromLatin1(name));
}
