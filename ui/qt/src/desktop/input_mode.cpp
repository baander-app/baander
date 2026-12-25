#include "desktop/input_mode.h"

#include <QCoreApplication>
#include <QJSEngine>
#include <QKeyEvent>
#include <QPointer>

namespace baander::desktop {

InputMode::InputMode(QObject *parent)
    : QObject(parent)
{
    parent->installEventFilter(this);
}

InputMode *InputMode::instance()
{
    static QPointer<InputMode> mode;
    if (!mode) mode = new InputMode(QCoreApplication::instance());
    return mode;
}

InputMode *InputMode::create(QQmlEngine *, QJSEngine *)
{
    QJSEngine::setObjectOwnership(instance(), QJSEngine::CppOwnership);
    return instance();
}

void InputMode::setKeyboard(bool keyboard)
{
    if (keyboard_ == keyboard) return;
    keyboard_ = keyboard;
    emit keyboardChanged();
}

bool InputMode::eventFilter(QObject *watched, QEvent *event)
{
    switch (event->type()) {
    case QEvent::MouseButtonPress:
    case QEvent::TouchBegin:
    case QEvent::TabletPress:
        if (watched->isWindowType()) setKeyboard(false);
        break;
    // A shortcut such as F6 takes the key press, but not the question before it whether the focused control wants the key.
    case QEvent::ShortcutOverride:
    case QEvent::KeyPress: {
        const int key = static_cast<QKeyEvent *>(event)->key();
        // A modifier is also held for a click.
        const bool modifier = key == Qt::Key_Shift || key == Qt::Key_Control || key == Qt::Key_Alt || key == Qt::Key_AltGr || key == Qt::Key_Meta;
        if (watched->isWindowType() && !modifier) setKeyboard(true);
        break;
    }
    default: break;
    }
    return false;
}

} // namespace baander::desktop
