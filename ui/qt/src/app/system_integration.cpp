#include "app/system_integration.h"

#include "app/app_controller.h"
#include "app/ui_mode_store.h"
#include "platform/media_controls.h"
#include "platform/single_instance.h"

#include <QCoreApplication>
#include <QEvent>

namespace baander::app {

SystemIntegration::SystemIntegration(AppController *controller, UiModeStore *uiMode,
                                     platform::SingleInstance *instance, QObject *parent)
    : QObject(parent)
    , player_(controller)
    , mediaControls_(platform::createMediaControls(&player_))
{
    if (mediaControls_) {
        connect(mediaControls_.get(), &platform::MediaControls::showRequested, &menu_, &platform::ApplicationMenu::showRequested);
        connect(mediaControls_.get(), &platform::MediaControls::quitRequested, &menu_, &platform::ApplicationMenu::quitRequested);
    }

    const auto showTray = [this, uiMode] { tray_.setVisible(uiMode->isDesktop()); };
    connect(uiMode, &UiModeStore::modeChanged, this, showTray);
    showTray();

    playback::VideoPlaybackEngine *video = &controller->videoEngine();
    const auto keepDisplayOn = [this, video] {
        // While a playing video waits for the server or for more data the display must not sleep either.
        static const QStringList playing{QStringLiteral("playing"), QStringLiteral("loading"), QStringLiteral("negotiating")};
        sleepInhibitor_.setActive(playing.contains(video->state()) && !video->paused());
    };
    connect(video, &playback::VideoPlaybackEngine::stateChanged, this, keepDisplayOn);
    connect(video, &playback::VideoPlaybackEngine::pausedChanged, this, keepDisplayOn);

    connect(&wakeMonitor_, &platform::WakeMonitor::woke, video, &playback::VideoPlaybackEngine::checkDeliveryExpiry);

    connect(instance, &platform::SingleInstance::showRequested, this, [this](const QByteArray &activationToken) {
        // Qt's Wayland platform hands this variable to the compositor with the next activation.
        if (!activationToken.isEmpty()) qputenv("XDG_ACTIVATION_TOKEN", activationToken);
        emit menu_.showRequested();
    });
    connect(controller, &AppController::shutdownChanged, instance, [controller, instance] {
        if (controller->shuttingDown()) instance->stopAnswering();
    });
    QCoreApplication::instance()->installEventFilter(this);
}

SystemIntegration::~SystemIntegration() = default;

bool SystemIntegration::eventFilter(QObject *watched, QEvent *event)
{
    if (event->type() == QEvent::FileOpen) emit menu_.showRequested();
    return QObject::eventFilter(watched, event);
}

} // namespace baander::app
