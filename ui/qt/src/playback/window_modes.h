#pragma once

#include <QString>

namespace baander::playback {

/** How the QML overlay accepts keyboard input above mpv's own video window. */
enum class KeyboardMode {
    Exclusive,
    None,
    OnDemand,
};

inline KeyboardMode keyboardModeForPlayback(bool playing)
{
    return playing ? KeyboardMode::None : KeyboardMode::Exclusive;
}

inline QString keyboardModeName(KeyboardMode mode)
{
    switch (mode) {
    case KeyboardMode::Exclusive: return QStringLiteral("exclusive");
    case KeyboardMode::None: return QStringLiteral("none");
    case KeyboardMode::OnDemand: return QStringLiteral("on-demand");
    }
    return QStringLiteral("none");
}

} // namespace baander::playback
