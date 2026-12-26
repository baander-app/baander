#include "../qml/held_key.h"
#include "../qml/screen_reader.h"

#include <QQmlEngineExtensionPlugin>
#include <QtQuickTest>
#include <qqml.h>

Q_IMPORT_QML_PLUGIN(Baander_ThemePlugin)
Q_IMPORT_QML_PLUGIN(Baander_DesktopThemePlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_ComponentsPlugin)
Q_IMPORT_QML_PLUGIN(Baander_TypographyPlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_AuthPlugin)

class TestTypes : public QObject
{
    Q_OBJECT

public slots:
    void applicationAvailable()
    {
        qmlRegisterType<baander::desktop::test::ScreenReader>("Baander.Test", 1, 0, "ScreenReader");
        qmlRegisterType<baander::desktop::test::HeldKey>("Baander.Test", 1, 0, "HeldKey");
    }
};

QUICK_TEST_MAIN_WITH_SETUP(desktopAuth, TestTypes)

#include "tst_desktop_auth_qml.moc"
