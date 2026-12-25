#pragma once

#include <QObject>
#include <QQuickItem>
#include <QQuickWindow>

namespace baander::desktop::test {

/** The mouse pointer that a window really shows, whichever of the items below it has set one. */
class PointerShape : public QObject
{
    Q_OBJECT

public:
    using QObject::QObject;

    /** The `Qt.CursorShape` over the window of `item`. */
    Q_INVOKABLE static int over(const QQuickItem *item) { return item->window()->cursor().shape(); }
};

} // namespace baander::desktop::test
