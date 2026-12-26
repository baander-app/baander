#pragma once

#include <QCoreApplication>
#include <QKeyEvent>
#include <QObject>
#include <QQuickItem>
#include <QQuickWindow>

namespace baander::desktop::test {

/** The repeats that the system sends while a key stays down, which QtTest cannot send. */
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
};

} // namespace baander::desktop::test
