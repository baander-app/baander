#include "input/input_manager.h"

#include <QCoreApplication>
#include <QGuiApplication>
#include <QKeyEvent>
#include <QWindow>

namespace baander::input {

namespace {

QString cecDevicePathOrDefault(const QString &path)
{
    return path.isEmpty() ? QStringLiteral("/dev/cec0") : path;
}

QString cecPhysicalAddressOrDefault(const QString &address)
{
    return address.isEmpty() ? QStringLiteral("1.0.0.0") : address;
}

} // namespace

InputManager::InputManager(const InputOptions &options, QObject *parent)
    : QObject(parent)
    , cecWake_(cecPhysicalAddressOrDefault(options.cecPhysicalAddress),
               options.cecDeviceFactory ? options.cecDeviceFactory()
                                        : createLinuxCecDevice(cecDevicePathOrDefault(options.cecDevicePath)))
{
    const bool guiApplication = qobject_cast<QGuiApplication *>(QCoreApplication::instance()) != nullptr;
    if (options.gamepadSourceFactory) {
        gamepad_ = options.gamepadSourceFactory();
    } else if (guiApplication) {
        gamepad_ = std::make_unique<SdlGamepadSource>();
    }
}

InputManager::~InputManager()
{
    stop();
}

void InputManager::start()
{
    if (started_) return;
    started_ = true;
    const bool guiApplication = qobject_cast<QGuiApplication *>(QCoreApplication::instance()) != nullptr;
    if (guiApplication && QCoreApplication::instance() != nullptr) {
        QCoreApplication::instance()->installEventFilter(this);
    }
    if (gamepad_) {
        gamepad_->start([this](GamepadButton button, bool pressed) {
            QMetaObject::invokeMethod(
                this, [this, button, pressed] { handleGamepadButton(button, pressed); },
                Qt::QueuedConnection);
        });
    }
}

void InputManager::stop()
{
    if (started_) {
        if (QCoreApplication::instance() != nullptr) QCoreApplication::instance()->removeEventFilter(this);
        started_ = false;
    }
    if (gamepad_) gamepad_->stop();
}

bool InputManager::sendWake()
{
    return cecWake_.sendWake();
}

QWindow *InputManager::targetWindow(QWindow *preferred) const
{
    if (preferred != nullptr) return preferred;
    auto *application = qobject_cast<QGuiApplication *>(QCoreApplication::instance());
    if (application == nullptr) return nullptr;
    if (QWindow *focused = application->focusWindow()) return focused;
    const QList<QWindow *> windows = application->topLevelWindows();
    for (QWindow *window : windows) {
        if (window->isVisible() && window->isActive()) return window;
    }
    for (QWindow *window : windows) {
        if (window->isVisible()) return window;
    }
    return nullptr;
}

bool InputManager::injectKey(InputKey key, QWindow *window)
{
    QWindow *target = targetWindow(window);
    if (target == nullptr) return false;
    const Qt::Key qtKey = qtKeyFor(key);
    if (qtKey == Qt::Key_unknown) return false;
    QKeyEvent press(QEvent::KeyPress, qtKey, Qt::NoModifier);
    QKeyEvent release(QEvent::KeyRelease, qtKey, Qt::NoModifier);
    injecting_ = true;
    const bool delivered = QCoreApplication::sendEvent(target, &press);
    QCoreApplication::sendEvent(target, &release);
    injecting_ = false;
    return delivered;
}

void InputManager::handleGamepadButton(GamepadButton button, bool pressed)
{
    if (!pressed) return;
    if (const auto key = keyForGamepadButton(button)) injectKey(*key);
}

bool InputManager::eventFilter(QObject *watched, QEvent *event)
{
    if (injecting_) return QObject::eventFilter(watched, event);
    if (event->type() != QEvent::KeyPress && event->type() != QEvent::KeyRelease) {
        return QObject::eventFilter(watched, event);
    }
    auto *keyEvent = static_cast<QKeyEvent *>(event);
    const auto normalized = normalizeQtKey(keyEvent->key());
    if (!normalized.has_value()) return QObject::eventFilter(watched, event);
    const Qt::Key canonical = qtKeyFor(*normalized);
    if (static_cast<int>(canonical) == keyEvent->key()) return QObject::eventFilter(watched, event);
    QWindow *window = qobject_cast<QWindow *>(watched);
    if (window == nullptr) window = targetWindow();
    if (window == nullptr) return QObject::eventFilter(watched, event);
    QKeyEvent remapped(event->type(), canonical, keyEvent->modifiers(), keyEvent->text(),
                       keyEvent->isAutoRepeat(), keyEvent->count());
    injecting_ = true;
    QCoreApplication::sendEvent(window, &remapped);
    injecting_ = false;
    return true;
}

} // namespace baander::input
