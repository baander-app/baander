#pragma once

#include <QPointer>
#include <QQuickItem>
#include <QtQmlIntegration/qqmlintegration.h>

namespace baander::desktop {

/**
 * Scrolls `view` to the item in it that Tab has moved the keyboard focus to. A click or a returning window
 * focuses an item where the user scrolled to, so neither scrolls.
 */
class FocusReveal : public QObject
{
    Q_OBJECT
    QML_ELEMENT
    /** A Flickable or an item view. */
    Q_PROPERTY(QQuickItem *view READ view WRITE setView NOTIFY viewChanged)
    /** The room around the item that also comes into view, for its focus ring. */
    Q_PROPERTY(qreal margin READ margin WRITE setMargin NOTIFY marginChanged)

public:
    using QObject::QObject;

    QQuickItem *view() const { return view_; }
    void setView(QQuickItem *view);
    qreal margin() const { return margin_; }
    void setMargin(qreal margin);

    /** Focuses `item` as Tab does, for another key or an event filter that keeps the key press from the others. */
    Q_INVOKABLE static void focusByTab(QQuickItem *item, Qt::FocusReason reason);
    /** While `focusByTab` runs. */
    static bool focusing() { return focusing_; }

    bool eventFilter(QObject *watched, QEvent *event) override;

signals:
    void viewChanged();
    void marginChanged();

private:
    void watchWindow(QQuickWindow *window);
    void follow();
    void scroll(const char *position, const char *origin, qreal size, qreal contentSize, qreal from, qreal to);

    QPointer<QQuickItem> view_;
    QPointer<QQuickWindow> window_;
    qreal margin_ = 0;
    bool tabbed_ = false;
    static inline bool focusing_ = false;
};

} // namespace baander::desktop
