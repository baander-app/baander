#pragma once

#include <Qt>

#include <optional>

namespace baander::input {

/** The remote keys the client acts on, independent of the device that produced them. */
enum class InputKey
{
    Left,
    Right,
    Up,
    Down,
    Ok,
    Back,
    PlayPause,
    Play,
    Pause,
    Stop,
    Next,
    Previous,
};

/** Maps a Qt keyboard or media key to a normalized key, or nullopt for keys passed through unchanged. */
std::optional<InputKey> normalizeQtKey(int qtKey);

/** The Qt key delivered as a synthetic key event for a normalized key. */
Qt::Key qtKeyFor(InputKey key);

} // namespace baander::input
