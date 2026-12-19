#include "typography/fonts.h"

#include <QQmlEngineExtensionPlugin>
#include <QtQuickTest>

Q_IMPORT_QML_PLUGIN(Baander_ThemePlugin)
Q_IMPORT_QML_PLUGIN(Baander_TypographyPlugin)
Q_IMPORT_QML_PLUGIN(Baander_ComponentsPlugin)
Q_IMPORT_QML_PLUGIN(Baander_ScreensPlugin)
Q_IMPORT_QML_PLUGIN(Baander_DesktopThemePlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_ComponentsPlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_ShellPlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_ScreensPlugin)

class BundledFontSetup : public QObject
{
    Q_OBJECT

public slots:
    void applicationAvailable()
    {
        QString error;
        if (!baander::typography::registerBundledFonts(&error)) {
            qWarning().noquote() << error;
        }
    }
};

QUICK_TEST_MAIN_WITH_SETUP(baander, BundledFontSetup)

#include "tst_qml.moc"
