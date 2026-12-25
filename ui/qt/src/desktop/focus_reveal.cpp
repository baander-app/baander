#include "desktop/focus_reveal.h"

#include "desktop/arrow_group.h"

#include <QKeyEvent>
#include <QQuickWindow>
#include <QScopedValueRollback>

#include <algorithm>

namespace baander::desktop {

void FocusReveal::setView(QQuickItem *view)
{
    if (view_ == view) return;
    if (view_) view_->disconnect(this);
    view_ = view;
    if (view) connect(view, &QQuickItem::windowChanged, this, &FocusReveal::watchWindow);
    watchWindow(view ? view->window() : nullptr);
    emit viewChanged();
}

void FocusReveal::setMargin(qreal margin)
{
    if (qFuzzyCompare(margin_ + 1, margin + 1)) return;
    margin_ = margin;
    emit marginChanged();
}

void FocusReveal::watchWindow(QQuickWindow *window)
{
    if (window_ == window) return;
    if (window_) {
        window_->removeEventFilter(this);
        window_->disconnect(this);
    }
    window_ = window;
    tabbed_ = false;
    if (!window) return;
    window->installEventFilter(this);
    connect(window, &QQuickWindow::activeFocusItemChanged, this, &FocusReveal::follow);
}

void FocusReveal::focusByTab(QQuickItem *item, Qt::FocusReason reason)
{
    const QScopedValueRollback focusing(focusing_, true);
    item->forceActiveFocus(reason);
}

bool FocusReveal::eventFilter(QObject *, QEvent *event)
{
    if (event->type() == QEvent::KeyPress) {
        const int key = static_cast<QKeyEvent *>(event)->key();
        tabbed_ = key == Qt::Key_Tab || key == Qt::Key_Backtab;
    } else if (event->type() == QEvent::KeyRelease || event->type() == QEvent::MouseButtonPress || event->type() == QEvent::FocusOut) {
        tabbed_ = false;
    }
    return false;
}

void FocusReveal::follow()
{
    QQuickItem *item = window_->activeFocusItem();
    if ((!tabbed_ && !focusing_) || !item || !view_ || ArrowGroup::passesOn(item)) return;
    auto *content = view_->property("contentItem").value<QQuickItem *>();
    if (!content || !content->isAncestorOf(item)) return;
    const QRectF area = item->mapRectToItem(content, item->boundingRect()).adjusted(-margin_, -margin_, margin_, margin_);
    scroll("contentX", "originX", view_->width(), content->width(), area.left(), area.right());
    scroll("contentY", "originY", view_->height(), content->height(), area.top(), area.bottom());
}

void FocusReveal::scroll(const char *position, const char *origin, qreal size, qreal contentSize, qreal from, qreal to)
{
    const qreal first = view_->property(origin).toReal();
    const qreal last = std::max(first, first + contentSize - size);
    const qreal shown = view_->property(position).toReal();
    // The start of an item larger than the view.
    const qreal target = std::min(from, std::max(to - size, shown));
    const qreal next = std::clamp(target, first, last);
    if (next != shown) view_->setProperty(position, next);
}

} // namespace baander::desktop
