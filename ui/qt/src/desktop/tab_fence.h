#pragma once

#include <QPointer>
#include <QQuickItem>
#include <QtQmlIntegration/qqmlintegration.h>

namespace baander::desktop {

/** Keeps Tab inside `scope` while `active`, for a layer that covers a page but is no Popup, which does this itself. */
class TabFence : public QObject
{
    Q_OBJECT
    QML_ELEMENT
    Q_PROPERTY(QQuickItem *scope READ scope WRITE setScope NOTIFY scopeChanged)
    Q_PROPERTY(bool active MEMBER active_ NOTIFY activeChanged)

public:
    explicit TabFence(QObject *parent = nullptr);
    ~TabFence() override;

    /** Whether a fence that is active around `from` leaves `to` outside, for what moves the focus on by itself. */
    static bool parts(const QQuickItem *from, const QQuickItem *to);

    QQuickItem *scope() const { return scope_; }
    void setScope(QQuickItem *scope);

    bool eventFilter(QObject *watched, QEvent *event) override;

signals:
    void scopeChanged();
    void activeChanged();

private:
    void watchWindow(QQuickWindow *window);

    QPointer<QQuickItem> scope_;
    QPointer<QQuickWindow> window_;
    bool active_ = false;
    static inline QList<const TabFence *> fences_;
};

} // namespace baander::desktop
