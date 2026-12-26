#pragma once

#include <QCoreApplication>
#include <QKeyEvent>
#include <QMouseEvent>
#include <QObject>
#include <QQuickItem>
#include <QQuickWindow>

namespace baander::desktop::test {

/** Input that QtTest cannot send: the repeats of a key that stays down, and a second button of the mouse. */
class HeldKey : public QObject
{
    Q_OBJECT

public:
    using QObject::QObject;

    Q_INVOKABLE static void repeat(const QQuickItem *item, int key)
    {
        QKeyEvent press(QEvent::KeyPress, key, Qt::NoModifier, QString(), true);
        QCoreApplication::sendEvent(item->window(), &press);
    }

    /** Presses or releases the right button at a place of `item`, while the left one stays down. */
    Q_INVOKABLE static void secondButton(const QQuickItem *item, qreal x, qreal y, bool down)
    {
        const QPointF place = item->mapToScene({x, y});
        QMouseEvent event(down ? QEvent::MouseButtonPress : QEvent::MouseButtonRelease, place, item->window()->mapToGlobal(place),
                          Qt::RightButton, down ? Qt::LeftButton | Qt::RightButton : Qt::MouseButtons(Qt::LeftButton), Qt::NoModifier);
        QCoreApplication::sendEvent(item->window(), &event);
    }
};

} // namespace baander::desktop::test
