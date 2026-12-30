#pragma once

#include <QPointer>
#include <QQmlParserStatus>
#include <QQuickItem>
#include <QtQmlIntegration/qqmlintegration.h>

namespace baander::desktop {

/**
 * Makes the controls in the item that declares it one Tab stop. The arrow keys go to the nearest control above, below or
 * beside the focused one, Home and End to the first and the last. Tab leaves the group, and comes back to the control
 * that had the focus last. A control that uses an arrow key itself, such as a slider, keeps it. When the focused control
 * goes or hides, as with a row that is removed, the one nearest to its place gets the focus, also when a dialog had it
 * meanwhile. When none is left, the stop before the group gets it.
 */
class ArrowGroup : public QObject, public QQmlParserStatus
{
    Q_OBJECT
    Q_INTERFACES(QQmlParserStatus)
    QML_ELEMENT
    /**
     * The Flickable around controls that exist only near its visible part, as in a `DesktopCardGrid`. A key first shows
     * the part of it with the control that it goes to, which makes that control.
     */
    Q_PROPERTY(QQuickItem *page MEMBER page_)
    /** The control that Tab goes to before any had the focus, such as the row where a person has stopped. */
    Q_PROPERTY(QQuickItem *first MEMBER first_)

public:
    using QObject::QObject;

    void classBegin() override {}
    void componentComplete() override;

    bool eventFilter(QObject *watched, QEvent *event) override;

    /** Whether the group around `item`, which Tab has just focused, will focus another control instead. */
    static bool passesOn(QQuickItem *item);

private:
    void watchWindow(QQuickWindow *window);
    void follow();
    void returnToPlace();
    void fillPlace();
    QQuickItem *entrance() const;
    bool leave(bool back);
    bool move(int key);
    QQuickItem *beside(const QList<QQuickItem *> &stops, QQuickItem *from, int key) const;
    void turnPage(int key);
    void makeWay(int key);
    QQuickItem *delegateAt(int index) const;

    QPointer<QQuickItem> scope_;
    QPointer<QQuickItem> page_;
    QPointer<QQuickItem> first_;
    QPointer<QQuickWindow> window_;
    QPointer<QQuickItem> last_;
    /** The middle of `last_` in the scope when it lost the focus. */
    QPointF place_;
    /** In a view: the delegate of `last_`, and which of its controls that is. */
    int index_ = 0;
    int order_ = 0;
    /** A ListView or GridView, which has only the delegates near what it shows. */
    bool view_ = false;
    bool tabbed_ = false;
    bool inside_ = false;
    /** `last_` gets the focus back when what has it now, such as a dialog, closes. */
    bool awaited_ = false;
};

} // namespace baander::desktop
