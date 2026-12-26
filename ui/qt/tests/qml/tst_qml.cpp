#include "desktop/desktop_files.h"
#include "facts.h"
#include "playback/audio_settings.h"
#include "pointer_shape.h"
#include "held_key.h"
#include "screen_reader.h"
#include "scripted_client.h"
#include "typography/fonts.h"

#include <QQmlEngineExtensionPlugin>
#include <QtQuickTest>
#include <qqml.h>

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
        // Pages get these from context properties; tests put the real ones into their fakes.
        qmlRegisterType<baander::playback::AudioSettings>("Baander.Test", 1, 0, "AudioSettings");
        qmlRegisterType<baander::desktop::DesktopFiles>("Baander.Test", 1, 0, "DesktopFiles");
        qmlRegisterType<baander::desktop::test::ScriptedClient>("Baander.Test", 1, 0, "ScriptedClient");
        qmlRegisterType<baander::desktop::test::Facts>("Baander.Test", 1, 0, "Facts");
        qmlRegisterType<baander::desktop::test::ScreenReader>("Baander.Test", 1, 0, "ScreenReader");
        qmlRegisterType<baander::desktop::test::HeldKey>("Baander.Test", 1, 0, "HeldKey");
        qmlRegisterType<baander::desktop::test::PointerShape>("Baander.Test", 1, 0, "PointerShape");
    }
};

QUICK_TEST_MAIN_WITH_SETUP(baander, BundledFontSetup)

#include "tst_qml.moc"
