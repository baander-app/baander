#pragma once

#include <QObject>
#include <QPointer>
#include <QQuickItem>
#include <QtQmlIntegration/qqmlintegration.h>

class QJSEngine;
class QQmlEngine;

namespace baander::desktop {

/**
 * Tells whether the last input came from the keyboard. A focus ring shows only then: a click focuses a control as well,
 * and a ring around it would say nothing new. True until the pointer is used first.
 */
class InputMode : public QObject
{
    Q_OBJECT
    QML_ELEMENT
    QML_SINGLETON
    Q_PROPERTY(bool keyboard READ keyboard NOTIFY keyboardChanged)

public:
    static InputMode *instance();
    static InputMode *create(QQmlEngine *engine, QJSEngine *scriptEngine);

    bool keyboard() const { return keyboard_; }
    void setKeyboard(bool keyboard);

    /** Whether the key that is down now was pressed on the control with the focus. Its repeats go to whatever takes the focus meanwhile. */
    Q_INVOKABLE bool pressBeganHere() const;

    bool eventFilter(QObject *watched, QEvent *event) override;

signals:
    void keyboardChanged();

private:
    explicit InputMode(QObject *parent);

    bool keyboard_ = true;
    QPointer<QQuickItem> pressed_;
};

} // namespace baander::desktop
