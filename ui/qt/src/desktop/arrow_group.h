#pragma once

#include <QPointer>
#include <QQmlParserStatus>
#include <QQuickItem>
#include <QtQmlIntegration/qqmlintegration.h>

namespace baander::desktop {

/**
 * Makes the controls in the item that declares it one Tab stop. The arrow keys go to the nearest control above, below or
 * beside the focused one, Home and End to the first and the last. Tab leaves the group, and comes back to the control
 * that had the focus last. A control that uses an arrow key itself, such as a slider, keeps it.
 */
class ArrowGroup : public QObject, public QQmlParserStatus
{
    Q_OBJECT
    Q_INTERFACES(QQmlParserStatus)
    QML_ELEMENT

public:
    using QObject::QObject;

    void classBegin() override {}
    void componentComplete() override;

    bool eventFilter(QObject *watched, QEvent *event) override;

private:
    void watchWindow(QQuickWindow *window);
    void follow();
    void returnToPlace();
    bool leave(bool back);
    bool move(int key);
    QQuickItem *beside(const QList<QQuickItem *> &stops, QQuickItem *from, int key) const;
    void makeWay(int key);
    QQuickItem *delegateAt(int index) const;

    QPointer<QQuickItem> scope_;
    QPointer<QQuickWindow> window_;
    QPointer<QQuickItem> last_;
    /** In a view: the delegate of `last_`, and which of its controls that is. */
    int index_ = 0;
    int order_ = 0;
    /** A ListView or GridView, which has only the delegates near what it shows. */
    bool view_ = false;
    bool tabbed_ = false;
    bool inside_ = false;
};

} // namespace baander::desktop
