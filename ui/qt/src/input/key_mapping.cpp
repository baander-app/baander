#include "input/key_mapping.h"

namespace baander::input {

std::optional<InputKey> normalizeQtKey(int qtKey)
{
    switch (qtKey) {
    case Qt::Key_Left:
        return InputKey::Left;
    case Qt::Key_Right:
        return InputKey::Right;
    case Qt::Key_Up:
        return InputKey::Up;
    case Qt::Key_Down:
        return InputKey::Down;
    case Qt::Key_Return:
    case Qt::Key_Enter:
    case Qt::Key_Select:
        return InputKey::Ok;
    case Qt::Key_Escape:
    case Qt::Key_Back:
    case Qt::Key_Cancel:
        return InputKey::Back;
    case Qt::Key_MediaTogglePlayPause:
        return InputKey::PlayPause;
    case Qt::Key_MediaPlay:
    case Qt::Key_Play:
        return InputKey::Play;
    case Qt::Key_MediaPause:
    case Qt::Key_Pause:
        return InputKey::Pause;
    case Qt::Key_MediaStop:
    case Qt::Key_Stop:
        return InputKey::Stop;
    case Qt::Key_MediaNext:
        return InputKey::Next;
    case Qt::Key_MediaPrevious:
        return InputKey::Previous;
    default:
        return std::nullopt;
    }
}

Qt::Key qtKeyFor(InputKey key)
{
    switch (key) {
    case InputKey::Left:
        return Qt::Key_Left;
    case InputKey::Right:
        return Qt::Key_Right;
    case InputKey::Up:
        return Qt::Key_Up;
    case InputKey::Down:
        return Qt::Key_Down;
    case InputKey::Ok:
        return Qt::Key_Return;
    case InputKey::Back:
        return Qt::Key_Escape;
    case InputKey::PlayPause:
        return Qt::Key_MediaTogglePlayPause;
    case InputKey::Play:
        return Qt::Key_MediaPlay;
    case InputKey::Pause:
        return Qt::Key_MediaPause;
    case InputKey::Stop:
        return Qt::Key_MediaStop;
    case InputKey::Next:
        return Qt::Key_MediaNext;
    case InputKey::Previous:
        return Qt::Key_MediaPrevious;
    }
    return Qt::Key_unknown;
}

} // namespace baander::input
