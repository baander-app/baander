#include "app/page_picture_provider.h"
#include "desktop/desktop_files.h"
#include "facts.h"
#include "playback/audio_settings.h"
#include "pointer_shape.h"
#include "held_key.h"
#include "screen_reader.h"
#include "scripted_book_view.h"
#include "scripted_client.h"
#include "typography/fonts.h"

#include <QLocale>
#include <QQmlEngine>
#include <QQmlEngineExtensionPlugin>
#include <QQuickImageProvider>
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

/** Answers with an image of exactly the size it is asked for, as the server's covers come. */
class SizedImages : public QQuickImageProvider
{
public:
    SizedImages() : QQuickImageProvider(QQuickImageProvider::Image) {}

    QImage requestImage(const QString &, QSize *size, const QSize &requested) override
    {
        QImage image(requested, QImage::Format_RGB32);
        image.fill(Qt::red);
        *size = image.size();
        return image;
    }
};

class BundledFontSetup : public QObject
{
    Q_OBJECT

public slots:
    void qmlEngineAvailable(QQmlEngine *engine)
    {
        engine->addImageProvider(QStringLiteral("sized"), new SizedImages);
        engine->addImageProvider(QStringLiteral("pages"), new baander::app::PagePictureProvider([] { return baander::desktop::test::ScriptedClient::latest(); }));
    }

    void applicationAvailable()
    {
        // The tests name dates as this locale writes them.
        QLocale::setDefault(QLocale::c());
        QString error;
        if (!baander::typography::registerBundledFonts(&error)) {
            qWarning().noquote() << error;
        }
        // Pages get these from context properties; tests put the real ones into their fakes.
        qmlRegisterType<baander::playback::AudioSettings>("Baander.Test", 1, 0, "AudioSettings");
        qmlRegisterType<baander::desktop::DesktopFiles>("Baander.Test", 1, 0, "DesktopFiles");
        qmlRegisterType<baander::desktop::test::ScriptedBookView>("Baander.Test", 1, 0, "ScriptedBookView");
        qmlRegisterType<baander::desktop::test::ScriptedClient>("Baander.Test", 1, 0, "ScriptedClient");
        qmlRegisterType<baander::desktop::test::Facts>("Baander.Test", 1, 0, "Facts");
        qmlRegisterType<baander::desktop::test::ScreenReader>("Baander.Test", 1, 0, "ScreenReader");
        qmlRegisterType<baander::desktop::test::HeldKey>("Baander.Test", 1, 0, "HeldKey");
        qmlRegisterType<baander::desktop::test::PointerShape>("Baander.Test", 1, 0, "PointerShape");
    }
};

QUICK_TEST_MAIN_WITH_SETUP(baander, BundledFontSetup)

#include "tst_qml.moc"
