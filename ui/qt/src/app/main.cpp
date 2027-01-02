#include "app/app_controller.h"
#include "app/desktop_image_provider.h"
#include "app/display_identifier.h"
#include "app/page_picture_provider.h"
#include "app/playback_overlay.h"
#include "app/start_check.h"
#include "app/system_integration.h"
#include "app/system_quit.h"
#include "app/termination_signals.h"
#include "app/ui_mode_store.h"
#include "core/box_config.h"
#include "core/identity.h"
#include "desktop/desktop_auth_controller.h"
#include "desktop/desktop_files.h"
#include "desktop/desktop_client.h"
#include "desktop/desktop_downloads.h"
#include "desktop/desktop_live.h"
#include "desktop/desktop_appearance.h"
#include "desktop/desktop_settings.h"
#include "desktop/window_placement.h"
#include "desktop/server_discovery.h"
#include "platform/library_path.h"
#include "platform/single_instance.h"
#include "platform/window_buttons.h"
#include "playback/output_capabilities.h"
#include "playback/video_playback_engine.h"
#include "typography/fonts.h"

#include <QApplication>
#include <QFileInfo>
#include <QIcon>
#include <QQmlApplicationEngine>
#include <QQmlContext>
#include <QQmlEngineExtensionPlugin>
#include <QQuickWindow>
#include <QScreen>
#include <QSGRendererInterface>
#include <QStandardPaths>
#include <QStyleHints>
#include <QWindow>

#include <algorithm>
#include <cstdio>
#include <cstdlib>
#include <memory>
#include <optional>

#ifdef Q_OS_WIN
#ifndef NOMINMAX
#define NOMINMAX
#endif
#include <windows.h>
#endif

Q_IMPORT_QML_PLUGIN(Baander_ThemePlugin)
Q_IMPORT_QML_PLUGIN(Baander_TypographyPlugin)
Q_IMPORT_QML_PLUGIN(Baander_DesktopThemePlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_ComponentsPlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_ScreensPlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_ShellPlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_AuthPlugin)

namespace identity = baander::core::identity;

namespace {

void writeStandardOutput(const QByteArray &text)
{
#ifdef Q_OS_WIN
    if (AttachConsole(ATTACH_PARENT_PROCESS)) {
        HANDLE output = CreateFileW(L"CONOUT$", GENERIC_WRITE, FILE_SHARE_WRITE, nullptr,
                                    OPEN_EXISTING, 0, nullptr);
        if (output != INVALID_HANDLE_VALUE) {
            DWORD written = 0;
            WriteFile(output, text.constData(), static_cast<DWORD>(text.size()), &written, nullptr);
            CloseHandle(output);
            return;
        }
    }
#endif
    std::fwrite(text.constData(), 1, static_cast<size_t>(text.size()), stdout);
    std::fflush(stdout);
}

bool handleInformationalOption(int argc, char *argv[])
{
    for (int i = 1; i < argc; ++i) {
        const QByteArray argument(argv[i]);
        if (argument == "--") break;
        if (argument == "--help" || argument == "-h") {
            writeStandardOutput(QByteArrayLiteral(
                "Bånder Qt client\n"
                "Usage: baander [--mode tv|desktop] [--check-start FILE] [--help] [--version]\n\n"
                "Options:\n"
                "  --mode tv|desktop   Start in the TV or desktop shell for this launch\n"
                "  --check-start FILE  Start without your settings, write to FILE which parts work, and exit\n"
                "  -h, --help          Show this help and exit\n"
                "  -V, --version       Show the application version and exit\n"));
            return true;
        }
        if (argument == "--version" || argument == "-V") {
            writeStandardOutput(QByteArrayLiteral("Bånder ") + QByteArrayLiteral(BAANDER_QT_VERSION)
                                + QByteArrayLiteral("\n"));
            return true;
        }
    }
    return false;
}

/**
 * Drops every argument when one is a `baander://` link. Links come from web pages and only bring the
 * application to the front, while an option beside one could make Qt load a plugin.
 */
void ignoreLinkArguments(int &argc, char *argv[])
{
    if (std::none_of(argv + 1, argv + argc, [](const char *argument) { return qstrnicmp(argument, "baander:", 8) == 0; })) {
        return;
    }
    argc = 1;
    argv[1] = nullptr;
}

/**
 * Whether another process already shows the application, with the exit code for this one. A TV box
 * session starts its only client itself and may share the user with a desktop session, whose window
 * it cannot show.
 */
std::optional<int> handOver(baander::platform::SingleInstance &instance, const QByteArray &activationToken)
{
    using Outcome = baander::platform::SingleInstance::Outcome;
    using baander::app::UiModeStore;
    if (UiModeStore::defaultModeForEnvironment(QProcessEnvironment::systemEnvironment()) == QLatin1String(UiModeStore::kTv)) {
        return std::nullopt;
    }
    switch (instance.start(activationToken)) {
    case Outcome::First: return std::nullopt;
    case Outcome::Handed: return EXIT_SUCCESS;
    case Outcome::Unanswered: break;
    }
    qCritical("Bånder is already running, but does not answer.");
    return EXIT_FAILURE;
}

} // namespace

int main(int argc, char *argv[])
{
    ignoreLinkArguments(argc, argv);
    if (handleInformationalOption(argc, argv)) return 0;
    const std::optional<QString> startReport = baander::app::StartCheck::takeArgument(argc, argv);
    baander::platform::keepLibrariesToThisProcess();
    // Qt removes the variable from the environment.
    const QByteArray activationToken = qgetenv("XDG_ACTIVATION_TOKEN");
    QApplication application(argc, argv);
    identity::apply();
    const auto startCheck = startReport ? std::make_unique<baander::app::StartCheck>(*startReport) : nullptr;
    if (startCheck && !startCheck->isApart()) {
        qCritical() << "The start is not checked: this system gives the check the data folders of the user.";
        return EXIT_FAILURE;
    }
    baander::platform::SingleInstance instance;
    if (!startCheck) {
        if (const auto exitCode = handOver(instance, activationToken)) return *exitCode;
    }
    QCoreApplication::setApplicationVersion(QStringLiteral(BAANDER_QT_VERSION));
    QGuiApplication::setApplicationDisplayName(identity::displayName.toString());
    QGuiApplication::setDesktopFileName(identity::appId.toString());
    QGuiApplication::setOrganizationDomain(QStringLiteral("baander.app"));
    // QIcon loads pixmaps, which require the running application instance.
    QIcon windowIcon = QIcon::fromTheme(QStringLiteral("app.baander"));
    if (windowIcon.isNull()) windowIcon = QIcon(QStringLiteral(":/icons/app.baander.ico"));
    if (windowIcon.isNull()) windowIcon = QIcon(QStringLiteral(":/icons/app.baander.svg"));
    QGuiApplication::setWindowIcon(windowIcon);
    // An installed package keeps input.conf in share; a build tree uses the source copy.
    const QString installedInputConf = QStringLiteral("/usr/share/baander-tv/input.conf");
    const QString inputConf = QFileInfo::exists(installedInputConf)
        ? installedInputConf : QStringLiteral(BAANDER_QT_INPUT_CONF_PATH);
    qputenv("BAANDER_QT_INPUT_CONF", inputConf.toLocal8Bit());
    // Only a layer surface can lie above a window of mpv's own, and libplacebo is built for Vulkan alone.
    const bool nativeVideoWindow = baander::app::PlaybackOverlay::layerShellSupported()
        && baander::playback::detectOutputCapabilities().vulkan;
    // mpv draws a film inside the window into the scene graph, for which its render API needs OpenGL.
    // Qt takes the choice before the first window only.
    QQuickWindow::setGraphicsApi(QSGRendererInterface::OpenGL);
    // It unpacks fonts while the parts below are built.
    baander::typography::BundledFonts fonts;
    baander::desktop::DesktopAuthController authController;
    baander::desktop::DesktopSettings desktopSettings;
    if (desktopSettings.showsEastAsian()) fonts.addEastAsian();
    QObject::connect(&fonts, &baander::typography::BundledFonts::eastAsianNeeded, &desktopSettings, &baander::desktop::DesktopSettings::setShowsEastAsian);
    baander::desktop::DesktopAppearance desktopAppearance(desktopSettings);
    const auto syncSystemTheme = [&desktopAppearance] {
        desktopAppearance.setSystemLight(QGuiApplication::styleHints()->colorScheme() == Qt::ColorScheme::Light);
    };
    syncSystemTheme();
    QObject::connect(QGuiApplication::styleHints(), &QStyleHints::colorSchemeChanged, &desktopAppearance, syncSystemTheme);
    baander::desktop::DesktopFiles desktopFiles;
    baander::desktop::ServerDiscovery serverDiscovery;
    const auto deviceCapabilities = [nativeOutput = nativeVideoWindow] {
        baander::playback::DownloadDisplay display{.nativeOutput = nativeOutput};
        for (const QScreen *screen : QGuiApplication::screens()) {
            const int points = std::max(screen->size().width(), screen->size().height());
            display.longestPoints = std::max(display.longestPoints, points);
            display.longestPixels = std::max(display.longestPixels, qRound(points * screen->devicePixelRatio()));
        }
        return baander::playback::downloadDeviceCapabilities(baander::playback::mpvDecoderCodecs(),
                                                             baander::playback::detectOutputCapabilities(), display);
    };
    baander::desktop::DesktopDownloads desktopDownloads(&authController, {.deviceCapabilities = deviceCapabilities});
    baander::desktop::DesktopLive desktopLive(&authController);

    QString modeError;
    const QString cliMode = startCheck ? QLatin1String(baander::app::UiModeStore::kDesktop)
                                       : baander::app::UiModeStore::parseCliMode(application.arguments(), nullptr, &modeError);
    if (!modeError.isEmpty()) {
        qCritical().noquote() << modeError;
        return EXIT_FAILURE;
    }
    baander::app::UiModeStore uiMode(QString(), cliMode, QProcessEnvironment::systemEnvironment());

    QString configError;
    const baander::core::BoxConfig config = baander::core::BoxConfig::load(baander::core::BoxConfig::defaultPath(), &configError);
    if (!configError.isEmpty()) qWarning().noquote() << configError;
    baander::app::AppOptions options = baander::app::AppOptions::fromBoxConfig(config);
    options.desktopDataDirectory = authController.dataDirectory();
    baander::app::AppController controller(options);
    baander::desktop::DesktopClient desktopClient(&authController, &desktopLive, &desktopDownloads, &controller.partyClient());
    desktopClient.addNames([&controller](baander::client::Registry &names) { controller.addSpokenNames(names); });
    controller.musicEngine().audioOutputs()->setDeviceId(desktopDownloads.deviceId());
    controller.videoEngine().setNativeWindowPossible(nativeVideoWindow);
    const auto syncDesktopSession = [&controller, &authController, &desktopLive] {
        const bool signedIn = authController.isAuthenticated();
        controller.setDesktopSession(signedIn ? authController.apiClient() : nullptr,
                                     signedIn && !authController.publicId().isEmpty()
                                         ? authController.serverUrl() + QLatin1Char(' ') + authController.publicId()
                                         : QString(),
                                     desktopLive.socket(), authController.publicId());
    };
    controller.setDesktopMode(uiMode.isDesktop());
    QObject::connect(&uiMode, &baander::app::UiModeStore::modeChanged, &controller,
                     [&controller, &uiMode] { controller.setDesktopMode(uiMode.isDesktop()); });
    syncDesktopSession();
    QObject::connect(&authController, &baander::desktop::DesktopAuthController::authenticatedChanged,
                     &controller, syncDesktopSession);
    QObject::connect(&authController, &baander::desktop::DesktopAuthController::profileChanged,
                     &controller, syncDesktopSession);

    QObject::connect(&desktopLive, &baander::desktop::DesktopLive::sessionEnded, &controller,
                     &baander::app::AppController::handleDesktopSessionEnded);
    QObject::connect(&authController, &baander::desktop::DesktopAuthController::signingOut, &controller,
                     &baander::app::AppController::handleDesktopSigningOut);

    QObject::connect(&desktopLive, &baander::desktop::DesktopLive::changed, &controller,
                     [&controller, &uiMode](const QStringList &families) {
                         if (uiMode.isDesktop() && families.contains(QStringLiteral("preferences"))) {
                             controller.musicEngine().refreshPreferences();
                         }
                     });

    QObject::connect(&controller.videoEngine(), &baander::playback::VideoPlaybackEngine::fileProgressed,
                     &desktopDownloads, &baander::desktop::DesktopDownloads::reportProgress);

    // The setting belongs to the desktop shell; TV mode keeps hardware decoding.
    const auto syncHardwareDecoding = [&controller, &uiMode, &desktopSettings] {
        controller.videoEngine().setHardwareDecodingEnabled(!uiMode.isDesktop()
                                                            || desktopSettings.hardwareDecoding());
    };
    syncHardwareDecoding();
    QObject::connect(&uiMode, &baander::app::UiModeStore::modeChanged, &controller, syncHardwareDecoding);
    QObject::connect(&desktopSettings, &baander::desktop::DesktopSettings::hardwareDecodingChanged,
                     &controller, syncHardwareDecoding);

    // Each shell has its own switch.
    const auto syncRefreshRateMatching = [&controller, &uiMode, &desktopSettings] {
        controller.setDesktopRefreshRateMatching(uiMode.isDesktop() ? std::optional(desktopSettings.refreshRateMatching())
                                                                    : std::nullopt);
    };
    syncRefreshRateMatching();
    QObject::connect(&uiMode, &baander::app::UiModeStore::modeChanged, &controller, syncRefreshRateMatching);
    QObject::connect(&desktopSettings, &baander::desktop::DesktopSettings::refreshRateMatchingChanged,
                     &controller, syncRefreshRateMatching);

    baander::app::SystemIntegration system(&controller, &uiMode, &instance);

    baander::app::PlaybackOverlay overlay;
    baander::app::PlaybackOverlay desktopPlayerOverlay;
    desktopPlayerOverlay.setScope(QStringLiteral("baander-desktop-player"));
    desktopPlayerOverlay.setKeyboardMode(baander::playback::KeyboardMode::OnDemand);
    QQmlApplicationEngine engine;
    engine.addImageProvider(QStringLiteral("desktop"),
                            new baander::app::DesktopImageProvider([&controller] { return controller.mediaApi(); }));
    engine.addImageProvider(QStringLiteral("pages"), new baander::app::PagePictureProvider([&desktopClient] { return &desktopClient; }));
    engine.rootContext()->setContextProperty(QStringLiteral("appController"), &controller);
    engine.rootContext()->setContextProperty(QStringLiteral("playbackOverlay"), &overlay);
    engine.rootContext()->setContextProperty(QStringLiteral("applicationMenu"), system.menu());
    engine.rootContext()->setContextProperty(QStringLiteral("trayIcon"), system.tray());
    engine.rootContext()->setContextProperty(
        QStringLiteral("windowButtons"),
        baander::platform::windowButtons(qEnvironmentVariable("XDG_CURRENT_DESKTOP"),
                                         QStandardPaths::locateAll(QStandardPaths::GenericConfigLocation, QStringLiteral("kwinrc"))));
    engine.rootContext()->setContextProperty(QStringLiteral("uiModeController"), &uiMode);
    engine.rootContext()->setContextProperty(QStringLiteral("desktopAuth"), &authController);
    engine.rootContext()->setContextProperty(QStringLiteral("desktopSettings"), &desktopSettings);
    engine.rootContext()->setContextProperty(QStringLiteral("desktopAppearance"), &desktopAppearance);
    baander::desktop::WindowPlacement windowPlacement(desktopSettings);
    engine.rootContext()->setContextProperty(QStringLiteral("windowPlacement"), &windowPlacement);
    engine.rootContext()->setContextProperty(QStringLiteral("desktopFiles"), &desktopFiles);
    engine.rootContext()->setContextProperty(QStringLiteral("serverDiscovery"), &serverDiscovery);
    engine.rootContext()->setContextProperty(QStringLiteral("desktopDownloads"), &desktopDownloads);
    engine.rootContext()->setContextProperty(QStringLiteral("desktopLive"), &desktopLive);
    engine.rootContext()->setContextProperty(QStringLiteral("desktopClient"), &desktopClient);
    QObject::connect(
        &engine, &QQmlApplicationEngine::objectCreationFailed, &application,
        [] { QCoreApplication::exit(EXIT_FAILURE); }, Qt::QueuedConnection);
    QObject::connect(engine.singletonInstance<QObject *>("Baander.Typography", "Typography"), SIGNAL(eastAsianShown()),
                     &fonts, SLOT(addEastAsian()));
    // A window takes new fonts when it is drawn, and one that rests is not drawn by itself.
    QObject::connect(&fonts, &baander::typography::BundledFonts::eastAsianAdded, &engine, [] {
        for (QWindow *window : QGuiApplication::topLevelWindows()) {
            if (auto *quickWindow = qobject_cast<QQuickWindow *>(window)) quickWindow->update();
        }
    });
    fonts.finish();
    engine.setInitialProperties({{QStringLiteral("tvWindowHeld"), true}});
    engine.loadFromModule("Baander.App", "Main");
    if (!engine.rootObjects().isEmpty()) {
        QObject *root = engine.rootObjects().first();
        QQuickWindow *tvWindow = nullptr;
        const QVariant tvProperty = root->property("tvWindow");
        if (tvProperty.canConvert<QObject *>()) tvWindow = qobject_cast<QQuickWindow *>(tvProperty.value<QObject *>());
        if (tvWindow == nullptr) tvWindow = root->findChild<QQuickWindow *>(QStringLiteral("tvWindow"));
        if (tvWindow != nullptr) overlay.attach(tvWindow);
        root->setProperty("tvWindowHeld", false);
        QQuickWindow *desktopPlayerWindow = nullptr;
        const QVariant desktopPlayerProperty = root->property("desktopPlayerWindow");
        if (desktopPlayerProperty.canConvert<QObject *>()) {
            desktopPlayerWindow = qobject_cast<QQuickWindow *>(desktopPlayerProperty.value<QObject *>());
        }
        if (desktopPlayerWindow == nullptr) {
            desktopPlayerWindow = root->findChild<QQuickWindow *>(QStringLiteral("desktopPlayerWindow"));
        }
        if (desktopPlayerWindow != nullptr) desktopPlayerOverlay.attach(desktopPlayerWindow);
        QQuickWindow *desktopWindow = nullptr;
        const QVariant desktopProperty = root->property("desktopWindow");
        if (desktopProperty.canConvert<QObject *>()) {
            desktopWindow = qobject_cast<QQuickWindow *>(desktopProperty.value<QObject *>());
        }
        if (desktopWindow == nullptr) desktopWindow = root->findChild<QQuickWindow *>(QStringLiteral("desktopWindow"));
        const auto syncDisplayId = [&controller, &uiMode, tvWindow, desktopWindow, desktopPlayerWindow] {
            QQuickWindow *activeWindow = uiMode.isDesktop()
                ? (desktopWindow != nullptr ? desktopWindow : desktopPlayerWindow)
                : tvWindow;
            if (activeWindow != nullptr && activeWindow->screen() != nullptr) {
                controller.videoEngine().setDisplayId(
                    baander::app::displayIdForScreen(activeWindow->screen()));
            }
        };
        QObject::connect(&uiMode, &baander::app::UiModeStore::modeChanged, &controller, syncDisplayId);
        const QList<QQuickWindow *> windows{tvWindow, desktopWindow, desktopPlayerWindow};
        for (QQuickWindow *window : windows) {
            if (window == nullptr) continue;
            QObject::connect(window, &QWindow::screenChanged, &controller,
                             [syncDisplayId](QScreen *) { syncDisplayId(); });
        }
        syncDisplayId();
    }
    if (startCheck) {
        startCheck->watch(engine.rootObjects().isEmpty()
                              ? nullptr : engine.rootObjects().first()->property("desktopWindow").value<QQuickWindow *>());
    }
    // QApplication::quit() asks no QQuickWindow first, so that playback would not be stopped.
    baander::app::TerminationSignals termination;
    QObject::connect(&termination, &baander::app::TerminationSignals::received,
                     system.menu(), &baander::platform::ApplicationMenu::quitRequested);
    baander::app::SystemQuit systemQuit([&controller] { return controller.shuttingDown(); });
    QObject::connect(&systemQuit, &baander::app::SystemQuit::requested,
                     system.menu(), &baander::platform::ApplicationMenu::quitRequested);
    return application.exec();
}
