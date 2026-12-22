#include "input/gamepad.h"

#include <chrono>

#ifdef BAANDER_QT_HAVE_SDL3
#include <SDL3/SDL.h>
#endif

namespace baander::input {

std::optional<InputKey> keyForGamepadButton(GamepadButton button)
{
    switch (button) {
    case GamepadButton::A:
        return InputKey::Ok;
    case GamepadButton::B:
    case GamepadButton::Back:
        return InputKey::Back;
    case GamepadButton::Start:
        return InputKey::PlayPause;
    case GamepadButton::DpadUp:
        return InputKey::Up;
    case GamepadButton::DpadDown:
        return InputKey::Down;
    case GamepadButton::DpadLeft:
        return InputKey::Left;
    case GamepadButton::DpadRight:
        return InputKey::Right;
    }
    return std::nullopt;
}

std::optional<GamepadButton> gamepadButtonForSdl(int sdlButton)
{
#ifdef BAANDER_QT_HAVE_SDL3
    switch (sdlButton) {
    case SDL_GAMEPAD_BUTTON_SOUTH:
        return GamepadButton::A;
    case SDL_GAMEPAD_BUTTON_EAST:
        return GamepadButton::B;
    case SDL_GAMEPAD_BUTTON_START:
        return GamepadButton::Start;
    case SDL_GAMEPAD_BUTTON_BACK:
        return GamepadButton::Back;
    case SDL_GAMEPAD_BUTTON_DPAD_UP:
        return GamepadButton::DpadUp;
    case SDL_GAMEPAD_BUTTON_DPAD_DOWN:
        return GamepadButton::DpadDown;
    case SDL_GAMEPAD_BUTTON_DPAD_LEFT:
        return GamepadButton::DpadLeft;
    case SDL_GAMEPAD_BUTTON_DPAD_RIGHT:
        return GamepadButton::DpadRight;
    default:
        return std::nullopt;
    }
#else
    Q_UNUSED(sdlButton);
    return std::nullopt;
#endif
}

SdlGamepadSource::~SdlGamepadSource()
{
    stop();
}

bool SdlGamepadSource::start(ButtonCallback onButton)
{
    stop();
#ifdef BAANDER_QT_HAVE_SDL3
    // SDL would turn SIGTERM and SIGINT into a quit event that this event loop has no use for.
    SDL_SetHint(SDL_HINT_NO_SIGNAL_HANDLERS, "1");
    if (!SDL_InitSubSystem(SDL_INIT_GAMEPAD)) return false;
    initialized_.store(true);
    onButton_ = std::move(onButton);
    running_.store(true);
    thread_ = std::thread([this] {
        while (running_.load()) {
            SDL_Event event;
            while (SDL_PollEvent(&event)) {
                if (event.type == SDL_EVENT_GAMEPAD_BUTTON_DOWN
                    || event.type == SDL_EVENT_GAMEPAD_BUTTON_UP) {
                    const bool pressed = event.type == SDL_EVENT_GAMEPAD_BUTTON_DOWN;
                    if (const auto button = gamepadButtonForSdl(static_cast<int>(event.gbutton.button))) {
                        if (onButton_) onButton_(*button, pressed);
                    }
                }
            }
            std::this_thread::sleep_for(std::chrono::milliseconds(8));
        }
    });
    return true;
#else
    Q_UNUSED(onButton);
    return false;
#endif
}

void SdlGamepadSource::stop()
{
    running_.store(false);
    if (thread_.joinable()) thread_.join();
#ifdef BAANDER_QT_HAVE_SDL3
    if (initialized_.exchange(false)) SDL_QuitSubSystem(SDL_INIT_GAMEPAD);
#endif
    onButton_ = {};
}

} // namespace baander::input
