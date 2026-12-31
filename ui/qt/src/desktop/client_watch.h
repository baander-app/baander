#pragma once

#include "desktop/client_names.h"

#include <QJSValue>
#include <QPointer>
#include <QQuickItem>
#include <QtQmlIntegration/qqmlintegration.h>
#include <QVariantMap>

#include <memory>

namespace baander::desktop {

/**
 * A state of the client core by its name, for as long as the element is active. A page declares it as a
 * direct child, because the core takes it as shown while the element is visible in a window that is: it
 * reads nothing again for a page nobody sees.
 */
class ClientWatch : public QQuickItem
{
    Q_OBJECT
    QML_ELEMENT
    /** The `desktopClient` of the context when a page sets none. */
    Q_PROPERTY(QObject *client READ client WRITE setClient NOTIFY clientChanged)
    /** Empty while there is nothing to watch. */
    Q_PROPERTY(QString name READ name WRITE setName NOTIFY nameChanged)
    /** Other parameters watch anew. A page assigns them when they apply, so a draft stays out of them. */
    Q_PROPERTY(QVariantMap parameters READ parameters WRITE setParameters NOTIFY parametersChanged)
    Q_PROPERTY(bool active READ isActive WRITE setActive NOTIFY activeChanged)
    /** Set during unsaved edits and the page's own writes: nothing is read under them. */
    Q_PROPERTY(bool held READ isHeld WRITE setHeld NOTIFY heldChanged)
    /** The whole value, or null before the first one. */
    Q_PROPERTY(QJSValue state READ state NOTIFY stateChanged)

public:
    explicit ClientWatch(QQuickItem *parent = nullptr);
    ~ClientWatch() override;

    QObject *client() const { return client_; }
    void setClient(QObject *client);
    QString name() const { return name_; }
    void setName(const QString &name);
    QVariantMap parameters() const { return parameters_; }
    void setParameters(const QVariantMap &parameters);
    bool isActive() const { return active_; }
    void setActive(bool active);
    bool isHeld() const { return held_; }
    void setHeld(bool held);
    QJSValue state() const;

    /** Reads what is shown again and keeps it until the answer is there. */
    Q_INVOKABLE void refresh() { tell(client::WatchCommand::Refresh); }
    /** Reads again and shows that it does, as after a failure. */
    Q_INVOKABLE void retry() { tell(client::WatchCommand::Retry); }
    /** Reads the position the player has left behind, unless the live session will tell of it. */
    Q_INVOKABLE void playerClosed() { tell(client::WatchCommand::PlayerClosed); }

signals:
    void clientChanged();
    void nameChanged();
    void parametersChanged();
    void activeChanged();
    void heldChanged();
    void stateChanged();
    /** The core has begun to watch for these parameters, and can be spoken to about them. */
    void watchBegan();

protected:
    void componentComplete() override;
    void itemChange(ItemChange change, const ItemChangeData &data) override;

    const client::Json &value() const { return value_; }
    /** The parameters of the next watch. */
    virtual client::Json coreParameters() const;
    /** A new watch will begin, or there is none any more. */
    virtual void opening(bool watches);
    /** There is another `value()`. */
    virtual void received();
    /** The watch has ended, as for a name that does not exist. */
    virtual void failed(const client::Json &failure);
    void tell(client::WatchCommand command);
    /** Watches anew in the next turn of the event loop, so that several changes are one. */
    void reopen();

private:
    void open();
    void updateShown();
    void report(client::NamedOutcome outcome);

    QPointer<QObject> client_;
    QString name_;
    QVariantMap parameters_;
    bool active_ = true;
    bool held_ = false;
    bool shown_ = false;
    bool opening_ = false;
    client::Json value_;
    mutable std::optional<QJSValue> state_;
    std::shared_ptr<client::Signal<client::WatchCommand>> commands_;
    QMetaObject::Connection visibility_;
    client::Connection watch_;
};

} // namespace baander::desktop
