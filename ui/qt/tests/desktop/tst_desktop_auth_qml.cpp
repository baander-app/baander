#include "../qml/screen_reader.h"

#include <QKeyEvent>
#include <QQmlEngineExtensionPlugin>
#include <QQuickWindow>
#include <QtQuickTest>
#include <qqml.h>

Q_IMPORT_QML_PLUGIN(Baander_ThemePlugin)
Q_IMPORT_QML_PLUGIN(Baander_DesktopThemePlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_ComponentsPlugin)
Q_IMPORT_QML_PLUGIN(Baander_TypographyPlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_AuthPlugin)

/** A key that is held down, which TestCase cannot send. */
class HeldKey : public QObject
{
    Q_OBJECT

public:
    using QObject::QObject;

    Q_INVOKABLE static void repeat(const QQuickItem *item, int key)
    {
        QKeyEvent press(QEvent::KeyPress, key, Qt::NoModifier, QString(), true);
        QCoreApplication::sendEvent(item->window(), &press);
    }
};

class TestTypes : public QObject
{
    Q_OBJECT

public slots:
    void applicationAvailable()
    {
        qmlRegisterType<baander::desktop::test::ScreenReader>("Baander.Test", 1, 0, "ScreenReader");
        qmlRegisterType<HeldKey>("Baander.Test", 1, 0, "HeldKey");
    }
};

QUICK_TEST_MAIN_WITH_SETUP(desktopAuth, TestTypes)

#include "tst_desktop_auth_qml.moc"
