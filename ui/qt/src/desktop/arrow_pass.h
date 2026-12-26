#pragma once

#include <QPointer>
#include <QQuickItem>
#include <QtQmlIntegration/qqmlintegration.h>

namespace baander::desktop {

/**
 * Lets the arrow keys, Home and End pass `control` on their way up. Qt's ScrollView takes them with every modifier, and
 * then neither a shortcut with an arrow key nor the scrolling of `DesktopKeys` gets them.
 */
class ArrowPass : public QObject
{
    Q_OBJECT
    QML_ELEMENT
    Q_PROPERTY(QQuickItem *control READ control WRITE setControl NOTIFY controlChanged)

public:
    using QObject::QObject;

    QQuickItem *control() const { return control_; }
    void setControl(QQuickItem *control);

    bool eventFilter(QObject *watched, QEvent *event) override;

signals:
    void controlChanged();

private:
    QPointer<QQuickItem> control_;
};

} // namespace baander::desktop
