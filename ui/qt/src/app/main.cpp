#include "app/app_controller.h"
#include "app/playback_overlay.h"
#include "core/box_config.h"
#include "core/identity.h"

#include <QFileInfo>
#include <QGuiApplication>
#include <QIcon>
#include <QQmlApplicationEngine>
#include <QQmlContext>
#include <QQmlEngineExtensionPlugin>
#include <QQuickWindow>

Q_IMPORT_QML_PLUGIN(Baander_ThemePlugin)

namespace identity = baander::core::identity;

int main(int argc, char *argv[])
{
    identity::apply();
    QGuiApplication::setApplicationDisplayName(identity::displayName.toString());
    QGuiApplication::setDesktopFileName(identity::appId.toString());
    QGuiApplication::setOrganizationDomain(QStringLiteral("baander.app"));
    QGuiApplication::setWindowIcon(QIcon::fromTheme(QStringLiteral("app.baander")));
    // An installed package keeps input.conf in share; a build tree uses the source copy.
    const QString installedInputConf = QStringLiteral("/usr/share/baander-tv/input.conf");
    const QString inputConf = QFileInfo::exists(installedInputConf)
        ? installedInputConf : QStringLiteral(BAANDER_QT_INPUT_CONF_PATH);
    qputenv("BAANDER_QT_INPUT_CONF", inputConf.toLocal8Bit());
    QGuiApplication application(argc, argv);

    QString configError;
    const baander::core::BoxConfig config = baander::core::BoxConfig::load(baander::core::BoxConfig::defaultPath(), &configError);
    if (!configError.isEmpty()) qWarning("%s", qPrintable(configError));
    const baander::app::AppOptions options = baander::app::AppOptions::fromBoxConfig(config);
    baander::app::AppController controller(options);

    baander::app::PlaybackOverlay overlay;
    QQmlApplicationEngine engine;
    engine.rootContext()->setContextProperty(QStringLiteral("appController"), &controller);
    engine.rootContext()->setContextProperty(QStringLiteral("playbackOverlay"), &overlay);
    QObject::connect(
        &engine, &QQmlApplicationEngine::objectCreationFailed, &application,
        [] { QCoreApplication::exit(EXIT_FAILURE); }, Qt::QueuedConnection);
    engine.loadFromModule("Baander.App", "Main");
    if (!engine.rootObjects().isEmpty()) {
        if (auto *window = qobject_cast<QQuickWindow *>(engine.rootObjects().first())) {
            overlay.attach(window);
        }
    }
    return QGuiApplication::exec();
}
