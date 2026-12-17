#include "core/identity.h"

#include <QGuiApplication>
#include <QQmlApplicationEngine>
#include <QQmlEngineExtensionPlugin>

Q_IMPORT_QML_PLUGIN(Baander_ThemePlugin)

namespace identity = baander::core::identity;

int main(int argc, char *argv[])
{
    identity::apply();
    QGuiApplication::setApplicationDisplayName(identity::displayName.toString());
    QGuiApplication::setDesktopFileName(identity::appId.toString());
    QGuiApplication application(argc, argv);

    QQmlApplicationEngine engine;
    QObject::connect(
        &engine, &QQmlApplicationEngine::objectCreationFailed, &application,
        [] { QCoreApplication::exit(EXIT_FAILURE); }, Qt::QueuedConnection);
    engine.loadFromModule("Baander.App", "Main");
    return QGuiApplication::exec();
}
