#include "app/system_quit.h"

#include <QCoreApplication>
#include <QEvent>
#include <QEventLoop>

#include <utility>

namespace baander::app {

SystemQuit::SystemQuit(std::function<bool()> ending, QObject *parent)
    : QObject(parent)
    , ending_(std::move(ending))
{
    QCoreApplication::instance()->installEventFilter(this);
}

bool SystemQuit::eventFilter(QObject *watched, QEvent *event)
{
    if (event->type() == QEvent::Quit && watched == QCoreApplication::instance() && !ending_()) {
        emit requested();
        if (ending_()) QEventLoop().exec();
    }
    return QObject::eventFilter(watched, event);
}

} // namespace baander::app
