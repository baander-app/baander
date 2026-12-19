#pragma once

#include "input/cec_wake.h"
#include "input/gamepad.h"
#include "input/key_mapping.h"

#include <QObject>
#include <QString>

#include <functional>
#include <memory>

class QEvent;
class QWindow;

namespace baander::input {

/** Input layer composition seams; production uses SDL3 for gamepads and `/dev/cec0` for wake. */
struct InputOptions
{
    QString cecDevicePath = QStringLiteral("/dev/cec0");
    QString cecPhysicalAddress = QStringLiteral("1.0.0.0");
    std::function<std::unique_ptr<CecDevice>()> cecDeviceFactory;
    std::function<std::unique_ptr<GamepadSource>()> gamepadSourceFactory;
};

/**
 * Normalizes keyboard, media-remote, gamepad and CEC-delivered keys and delivers
 * synthetic Qt key events to the focused window, so QML screens handle one key set.
 * CEC wake messages go through the configured CecDevice.
 */
class InputManager : public QObject
{
    Q_OBJECT

public:
    explicit InputManager(const InputOptions &options = {}, QObject *parent = nullptr);
    ~InputManager() override;

    void start();
    void stop();

    /** Sends <Image View On> then <Active Source>; returns false when no CEC device is usable. */
    bool sendWake();

    /** Delivers a synthetic press/release pair to the focused window or an explicit one. */
    bool injectKey(InputKey key, QWindow *window = nullptr);

    /** Maps a gamepad button transition onto the normalized key set and injects a press. */
    void handleGamepadButton(GamepadButton button, bool pressed);

    CecWakeSender &cecWake() { return cecWake_; }
    const CecWakeSender &cecWake() const { return cecWake_; }
    GamepadSource *gamepadSource() const { return gamepad_.get(); }
    bool isStarted() const { return started_; }

    bool eventFilter(QObject *watched, QEvent *event) override;

private:
    QWindow *targetWindow(QWindow *preferred = nullptr) const;

    CecWakeSender cecWake_;
    std::unique_ptr<GamepadSource> gamepad_;
    bool started_ = false;
    bool injecting_ = false;
};

} // namespace baander::input
