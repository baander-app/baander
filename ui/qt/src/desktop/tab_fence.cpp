#include "desktop/tab_fence.h"

#include "desktop/focus_reveal.h"

#include <QKeyEvent>
#include <QQuickWindow>
#include <QSet>

namespace baander::desktop {

void TabFence::setScope(QQuickItem *scope)
{
    if (scope_ == scope) return;
    if (scope_) scope_->disconnect(this);
    scope_ = scope;
    if (scope) connect(scope, &QQuickItem::windowChanged, this, &TabFence::watchWindow);
    watchWindow(scope ? scope->window() : nullptr);
    emit scopeChanged();
}

void TabFence::watchWindow(QQuickWindow *window)
{
    if (window_ == window) return;
    if (window_) window_->removeEventFilter(this);
    window_ = window;
    if (window) window->installEventFilter(this);
}

bool TabFence::eventFilter(QObject *, QEvent *event)
{
    if (!active_ || !scope_ || event->type() != QEvent::KeyPress) return false;
    const auto *press = static_cast<QKeyEvent *>(event);
    const bool back = press->key() == Qt::Key_Backtab || (press->key() == Qt::Key_Tab && press->modifiers() & Qt::ShiftModifier);
    if ((!back && press->key() != Qt::Key_Tab) || press->modifiers() & Qt::ControlModifier) return false;

    // A popup above the scope has the focus and keeps Tab to itself.
    QQuickItem *from = window_->activeFocusItem();
    if (!from || (from != scope_ && !scope_->isAncestorOf(from))) return false;
    // Tab leaves the stop that holds the focused item, such as the list around a row.
    for (QQuickItem *item = from; item != scope_; item = item->parentItem()) {
        if (!item->activeFocusOnTab()) continue;
        from = item;
        break;
    }
    // The chain need not come back to where it started, because the focused item can be outside it.
    QSet<QQuickItem *> passed{from};
    for (QQuickItem *next = from->nextItemInFocusChain(!back); next && !passed.contains(next); next = next->nextItemInFocusChain(!back)) {
        passed.insert(next);
        if (next == scope_ || !scope_->isAncestorOf(next)) continue;
        FocusReveal::focusByTab(next, back ? Qt::BacktabFocusReason : Qt::TabFocusReason);
        break;
    }
    return true;
}

} // namespace baander::desktop
