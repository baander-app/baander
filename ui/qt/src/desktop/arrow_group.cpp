#include "desktop/arrow_group.h"

#include "desktop/focus_reveal.h"
#include "desktop/tab_fence.h"

#include <QKeyEvent>
#include <QQmlInfo>
#include <QQuickWindow>
#include <QSet>

#include <algorithm>

namespace baander::desktop {

namespace {

/** `ListView.Contain` and `GridView.Contain`. */
constexpr int kContain = 4;

/** The Tab stops below `item`, in the order of the chain. */
void collectStops(const QQuickItem *item, QList<QQuickItem *> &stops)
{
    const auto children = item->childItems();
    for (QQuickItem *child : children) {
        if (!child->isVisible() || !child->isEnabled()) continue;
        if (child->activeFocusOnTab()) stops.append(child);
        collectStops(child, stops);
    }
}

QList<QQuickItem *> stopsIn(const QQuickItem *scope)
{
    QList<QQuickItem *> stops;
    collectStops(scope, stops);
    return stops;
}

/** Lays out `item` from the inside out. A positioner that was just made places its children only before the next frame. */
void layOut(QQuickItem *item)
{
    const auto children = item->childItems();
    for (QQuickItem *child : children) layOut(child);
    item->ensurePolished();
}

/** The stops of a delegate, which can be one itself. */
QList<QQuickItem *> stopsOf(QQuickItem *delegate)
{
    QList<QQuickItem *> stops;
    if (!delegate) return stops;
    if (delegate->activeFocusOnTab()) stops.append(delegate);
    collectStops(delegate, stops);
    return stops;
}

/** The stop that `item` is, or is part of, in `scope`. */
QQuickItem *stopAround(const QQuickItem *scope, QQuickItem *item)
{
    while (item && item != scope && !item->activeFocusOnTab()) item = item->parentItem();
    return item == scope ? nullptr : item;
}

/** Focuses `stop` itself. A focus scope would pass the focus on to the stop in it that had it before. */
void focusStop(QQuickItem *stop)
{
    QQuickItem *outer = stop->scopedFocusItem();
    for (QQuickItem *inner = outer; inner; inner = inner->scopedFocusItem()) {
        if (!inner->activeFocusOnTab()) continue;
        // `inner` can lie in a scope of its own, such as a Loader, which would then take the focus.
        outer->setFocus(false);
        break;
    }
    FocusReveal::focusByTab(stop, Qt::TabFocusReason);
}

bool sameRow(const QRectF &a, const QRectF &b)
{
    return a.top() < b.bottom() && b.top() < a.bottom();
}

/**
 * The first or the last stop of `scope` by its place, leaving out a stop in another, as a button in a row. The first one of
 * a view or a positioner that runs from right to left stands at the right.
 */
QQuickItem *edgeOf(const QQuickItem *scope, const QList<QQuickItem *> &stops, bool last)
{
    const bool mirrored = scope->property("effectiveLayoutDirection").value<Qt::LayoutDirection>() == Qt::RightToLeft;
    QQuickItem *edge = nullptr;
    QPointF place;
    for (QQuickItem *stop : stops) {
        const QPointF here = stop->mapToItem(scope, QPointF());
        const bool before = here.y() < place.y() || (here.y() == place.y() && (mirrored ? here.x() > place.x() : here.x() < place.x()));
        if (edge && (edge->isAncestorOf(stop) || before == last)) continue;
        edge = stop;
        place = here;
    }
    return edge;
}

} // namespace

void ArrowGroup::componentComplete()
{
    scope_ = qobject_cast<QQuickItem *>(parent());
    if (!scope_) {
        qmlWarning(this) << "ArrowGroup needs an Item around it";
        return;
    }
    view_ = scope_->inherits("QQuickItemView");
    scope_->installEventFilter(this);
    connect(scope_, &QQuickItem::windowChanged, this, &ArrowGroup::watchWindow);
    watchWindow(scope_->window());
}

void ArrowGroup::watchWindow(QQuickWindow *window)
{
    if (window_ == window) return;
    if (window_) {
        window_->removeEventFilter(this);
        window_->disconnect(this);
    }
    window_ = window;
    inside_ = tabbed_ = false;
    if (!window) return;
    window->installEventFilter(this);
    connect(window, &QQuickWindow::activeFocusItemChanged, this, &ArrowGroup::follow);
}

bool ArrowGroup::eventFilter(QObject *watched, QEvent *event)
{
    if (watched == window_) {
        if (event->type() == QEvent::KeyRelease || event->type() == QEvent::MouseButtonPress || event->type() == QEvent::FocusOut) {
            tabbed_ = false;
        }
        if (event->type() != QEvent::KeyPress) return false;
        const auto *press = static_cast<QKeyEvent *>(event);
        tabbed_ = press->key() == Qt::Key_Tab || press->key() == Qt::Key_Backtab;
        if (!tabbed_ || !inside_ || press->modifiers() & Qt::ControlModifier) return false;
        return leave(press->key() == Qt::Key_Backtab || press->modifiers() & Qt::ShiftModifier);
    }
    // Only a key that the focused control has left comes up to the scope.
    if (event->type() != QEvent::KeyPress) return false;
    const auto *press = static_cast<QKeyEvent *>(event);
    return !(press->modifiers() & ~Qt::KeypadModifier) && press->key() >= Qt::Key_Home && press->key() <= Qt::Key_Down && move(press->key());
}

void ArrowGroup::follow()
{
    QQuickItem *item = window_->activeFocusItem();
    const bool entered = !inside_;
    inside_ = item && scope_ && scope_->isAncestorOf(item);
    if (!inside_) {
        if (!scope_) return;
        if (!entered) {
            if (last_ && scope_->isAncestorOf(last_)) place_ = last_->mapToItem(scope_, last_->boundingRect().center());
            // It keeps the focus of its own scope while a dialog has that of the window, and gets it back afterwards.
            awaited_ = last_ && last_->hasFocus();
        }
        // The focus of a control that goes falls to the focus scope around it, before the control is taken out. That of
        // one that went behind a dialog does so when the dialog closes.
        if ((!entered || awaited_) && item && (item == scope_ || item->isAncestorOf(scope_))) {
            QMetaObject::invokeMethod(this, &ArrowGroup::fillPlace, Qt::QueuedConnection);
        }
        return;
    }
    if (entered && (tabbed_ || FocusReveal::focusing())) {
        QQuickItem *entry = entrance();
        if (entry && entry != item) {
            focusStop(entry);
            return;
        }
    }
    QQuickItem *stop = stopAround(scope_, item);
    if (!stop) {
        // A view gives the focus to a delegate of its own choice when its model is replaced, before it has made the others.
        if (view_) QMetaObject::invokeMethod(this, &ArrowGroup::returnToPlace, Qt::QueuedConnection);
        return;
    }
    if (last_ != item) {
        if (last_) last_->disconnect(this);
        last_ = item;
        connect(item, &QQuickItem::visibleChanged, this, &ArrowGroup::fillPlace, Qt::QueuedConnection);
    }
    if (!view_) return;
    // A view keeps its current delegate when it scrolls away, and with it the focus.
    const auto *content = scope_->property("contentItem").value<QQuickItem *>();
    const QPointF place = item->mapToItem(content, item->boundingRect().center());
    int index = -1;
    QMetaObject::invokeMethod(scope_, "indexAt", qReturnArg(index), place.x(), place.y());
    if (index < 0) return;
    index_ = index;
    order_ = std::max(0, int(stopsOf(delegateAt(index)).indexOf(stop)));
    scope_->setProperty("currentIndex", index);
    // The view has then focused the delegate, not the control in it.
    if (window_->activeFocusItem() != item) item->forceActiveFocus(Qt::OtherFocusReason);
}

bool ArrowGroup::passesOn(QQuickItem *item)
{
    for (QQuickItem *scope = item->parentItem(); scope; scope = scope->parentItem()) {
        const auto *group = scope->findChild<ArrowGroup *>(Qt::FindDirectChildrenOnly);
        if (!group) continue;
        QQuickItem *entry = group->inside_ ? nullptr : group->entrance();
        return entry && entry != item;
    }
    return false;
}

/**
 * The control that Tab goes to from outside, or null for the first in the focus chain. That one can lie above what
 * `page_` shows, in a card made in advance, so the first that is whole in sight takes its place.
 */
QQuickItem *ArrowGroup::entrance() const
{
    for (QQuickItem *stop : {last_.data(), first_.data()}) {
        if (stop && stop->isVisible() && stop->isEnabled()) return stop;
    }
    if (!page_) return nullptr;
    auto stops = stopsIn(scope_);
    stops.removeIf([this](const QQuickItem *stop) {
        const QRectF area = stop->mapRectToItem(page_, QRectF(0, 0, stop->width(), stop->height()));
        return area.top() < 0 || area.bottom() > page_->height();
    });
    return edgeOf(scope_, stops, false);
}

/**
 * Focuses another control if the last one is gone or hidden and the focus went nowhere else: the one nearest to its
 * place, or the stop before the group when none is left.
 */
void ArrowGroup::fillPlace()
{
    const QQuickItem *item = window_ ? window_->activeFocusItem() : nullptr;
    if (!item || !scope_) return;
    const bool there = last_ && scope_->isAncestorOf(last_);
    // A hidden control keeps the focus. A group that is hidden with all of its controls can show them again.
    if (there && (last_->isVisible() || !scope_->isVisible())) return;
    if (item != last_ && item != scope_ && !item->isAncestorOf(scope_)) return;
    layOut(scope_);
    const auto stops = stopsIn(scope_);
    if (stops.isEmpty()) {
        QQuickItem *before = scope_->nextItemInFocusChain(false);
        if (before && before != scope_ && !scope_->isAncestorOf(before)) FocusReveal::focusByTab(before, Qt::BacktabFocusReason);
        return;
    }
    if (there) {
        // In a row that stays, not the control that moves into the gap: the last one of a row often deletes it.
        QQuickItem *before = last_->nextItemInFocusChain(false);
        const auto areaOf = [this](const QQuickItem *stop) { return stop->mapRectToItem(scope_, stop->boundingRect()); };
        if (stops.contains(before) && sameRow(areaOf(before), areaOf(last_))) {
            before->forceActiveFocus(Qt::OtherFocusReason);
            return;
        }
        place_ = areaOf(last_).center();
    }
    const auto distance = [this](const QQuickItem *stop) {
        const QPointF apart = stop->mapToItem(scope_, stop->boundingRect().center()) - place_;
        return QPointF::dotProduct(apart, apart);
    };
    (*std::ranges::min_element(stops, {}, distance))->forceActiveFocus(Qt::OtherFocusReason);
}

/** Focuses the control at the place in the view where the last one was. */
void ArrowGroup::returnToPlace()
{
    QQuickItem *item = window_ ? window_->activeFocusItem() : nullptr;
    if (!item || !scope_ || !scope_->isAncestorOf(item) || stopAround(scope_, item)) return;
    const int count = scope_->property("count").toInt();
    const auto stops = stopsOf(delegateAt(std::clamp(index_, 0, std::max(0, count - 1))));
    if (!stops.isEmpty()) focusStop(stops.at(std::clamp(order_, 0, int(stops.size()) - 1)));
}

/** The delegate of `index`, which the view makes when it does not show it yet. */
QQuickItem *ArrowGroup::delegateAt(int index) const
{
    QQuickItem *delegate = nullptr;
    QMetaObject::invokeMethod(scope_, "itemAtIndex", qReturnArg(delegate), index);
    if (delegate) return delegate;
    QMetaObject::invokeMethod(scope_, "positionViewAtIndex", index, kContain);
    QMetaObject::invokeMethod(scope_, "itemAtIndex", qReturnArg(delegate), index);
    return delegate;
}

bool ArrowGroup::leave(bool back)
{
    QQuickItem *const from = window_->activeFocusItem();
    // The chain need not come back to `from`, so the search ends at the first item it meets twice.
    QSet<QQuickItem *> passed{from};
    QQuickItem *next = from->nextItemInFocusChain(!back);
    while (next && (scope_->isAncestorOf(next) || TabFence::parts(from, next))) {
        if (passed.contains(next)) return false;
        passed.insert(next);
        next = next->nextItemInFocusChain(!back);
    }
    if (!next || next == from) return false;
    FocusReveal::focusByTab(next, back ? Qt::BacktabFocusReason : Qt::TabFocusReason);
    return true;
}

bool ArrowGroup::move(int key)
{
    if (view_) makeWay(key);
    if (page_) turnPage(key);
    const auto stops = stopsIn(scope_);
    QQuickItem *from = window_->activeFocusItem();
    while (from && !stops.contains(from)) from = from->parentItem();
    if (!from) return false;
    QQuickItem *next = key == Qt::Key_Home || key == Qt::Key_End ? edgeOf(scope_, stops, key == Qt::Key_End) : beside(stops, from, key);
    if (next) focusStop(next);
    return next != nullptr;
}

/** Shows the part of `page_` with the control that `key` leads to: an end, or what is around the focused control. */
void ArrowGroup::turnPage(int key)
{
    const qreal shown = page_->property("contentY").toReal();
    qreal wanted = shown;
    if (key == Qt::Key_Home) {
        wanted = 0;
    } else if (key == Qt::Key_End) {
        wanted = std::max(0.0, page_->property("contentHeight").toReal() - page_->height());
    } else {
        const QQuickItem *from = window_->activeFocusItem();
        const QRectF area = from->mapRectToItem(page_, QRectF(0, 0, from->width(), from->height()));
        wanted += std::min(area.top(), std::max(0.0, area.bottom() - page_->height()));
    }
    if (wanted == shown) return;
    page_->setProperty("contentY", wanted);
    layOut(scope_);
}

QQuickItem *ArrowGroup::beside(const QList<QQuickItem *> &stops, QQuickItem *from, int key) const
{
    const auto areaOf = [this](const QQuickItem *stop) { return stop->mapRectToItem(scope_, QRectF(0, 0, stop->width(), stop->height())); };
    const QRectF here = areaOf(from);
    QQuickItem *best = nullptr;
    QRectF bestArea;
    for (QQuickItem *stop : stops) {
        if (stop == from) continue;
        const QRectF area = areaOf(stop);
        const auto better = [&] {
            switch (key) {
            case Qt::Key_Left: return sameRow(area, here) && area.left() < here.left() && (!best || area.left() > bestArea.left());
            case Qt::Key_Right: return sameRow(area, here) && area.left() > here.left() && (!best || area.left() < bestArea.left());
            default: break;
            }
            const bool down = key == Qt::Key_Down;
            if (down ? area.top() < here.bottom() : area.bottom() > here.top()) return false;
            if (!best) return true;
            // In the nearest row, the one under or over the middle of this one.
            if (!sameRow(area, bestArea)) return down ? area.top() < bestArea.top() : area.bottom() > bestArea.bottom();
            return qAbs(area.center().x() - here.center().x()) < qAbs(bestArea.center().x() - here.center().x());
        };
        if (!better()) continue;
        best = stop;
        bestArea = area;
    }
    return best;
}

/** Has the view make the delegates that `key` leads to from the current one, which can be out of sight. */
void ArrowGroup::makeWay(int key)
{
    if (key == Qt::Key_Home || key == Qt::Key_End) {
        const char *position = key == Qt::Key_Home ? "positionViewAtBeginning" : "positionViewAtEnd";
        QMetaObject::invokeMethod(scope_, position);
        // The delegates that this made can get another height once they are laid out.
        layOut(scope_);
        QMetaObject::invokeMethod(scope_, position);
        return;
    }
    const int current = scope_->property("currentIndex").toInt();
    QMetaObject::invokeMethod(scope_, "positionViewAtIndex", current, kContain);
    const bool grid = scope_->inherits("QQuickGridView");
    const bool sideways = key == Qt::Key_Left || key == Qt::Key_Right;
    const auto along = grid ? Qt::Vertical : scope_->property("orientation").value<Qt::Orientation>();
    if (sideways != (along == Qt::Horizontal)) return;
    const int step = grid ? std::max(1, int(scope_->width() / scope_->property("cellWidth").toReal())) : 1;
    const int count = scope_->property("count").toInt();
    const int towards = key == Qt::Key_Right || key == Qt::Key_Down ? step : -step;
    // Past delegates without a control. Below the last row of a grid that is not full, its last one.
    for (int next = current + towards; next >= 0 && next < count + step - 1; next += towards) {
        if (!stopsOf(delegateAt(std::min(next, count - 1))).isEmpty()) return;
    }
    QMetaObject::invokeMethod(scope_, "positionViewAtIndex", current, kContain);
}

} // namespace baander::desktop
