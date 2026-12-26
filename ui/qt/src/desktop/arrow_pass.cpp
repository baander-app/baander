#include "desktop/arrow_pass.h"

#include <QKeyEvent>

namespace baander::desktop {

void ArrowPass::setControl(QQuickItem *control)
{
    if (control_ == control) return;
    if (control_) control_->removeEventFilter(this);
    control_ = control;
    if (control) control->installEventFilter(this);
    emit controlChanged();
}

bool ArrowPass::eventFilter(QObject *, QEvent *event)
{
    if (event->type() != QEvent::KeyPress) return false;
    switch (static_cast<QKeyEvent *>(event)->key()) {
    case Qt::Key_Left:
    case Qt::Key_Right:
    case Qt::Key_Up:
    case Qt::Key_Down:
    case Qt::Key_Home:
    case Qt::Key_End:
        event->ignore();
        return true;
    default: return false;
    }
}

} // namespace baander::desktop
