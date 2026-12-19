#pragma once

#include "input/key_mapping.h"

#include <atomic>
#include <functional>
#include <optional>
#include <thread>

namespace baander::input {

/** The gamepad controls the client uses, named after the standard Xbox labels. */
enum class GamepadButton
{
    A,
    B,
    Start,
    Back,
    DpadUp,
    DpadDown,
    DpadLeft,
    DpadRight,
};

/** Maps a gamepad button to the normalized key it triggers; released buttons have none. */
std::optional<InputKey> keyForGamepadButton(GamepadButton button);

/** Translates an SDL3 SDL_GamepadButton value; returns nullopt for unmapped buttons. */
std::optional<GamepadButton> gamepadButtonForSdl(int sdlButton);

/** A source of gamepad button transitions, with a fake implementation for tests. */
class GamepadSource
{
public:
    using ButtonCallback = std::function<void(GamepadButton button, bool pressed)>;

    virtual ~GamepadSource() = default;
    virtual bool start(ButtonCallback onButton) = 0;
    virtual void stop() = 0;
};

/**
 * Polls SDL3's gamepad subsystem on a worker thread without opening a window.
 * SDL is initialized and shut down on the calling thread and the worker owns only
 * event polling, so the source works under Wayland without an SDL video surface.
 */
class SdlGamepadSource : public GamepadSource
{
public:
    SdlGamepadSource() = default;
    ~SdlGamepadSource() override;

    bool start(ButtonCallback onButton) override;
    void stop() override;

    bool initialized() const { return initialized_.load(); }

private:
    ButtonCallback onButton_;
    std::thread thread_;
    std::atomic<bool> running_{false};
    std::atomic<bool> initialized_{false};
};

} // namespace baander::input
