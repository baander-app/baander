#pragma once

#include "core/live_socket.h"

#include "baander/client/live/live_updates.h"

#include <QObject>
#include <QString>
#include <QStringList>

namespace baander::desktop {

class DesktopAuthController;

/**
 * The desktop account's live session: the client core's LiveUpdates, which run while an account is
 * signed in that may follow changes.
 *
 * Other clients of the account share `socket()`: they connect to its signals and send their own
 * messages on it. It is the same object for the controller's whole life.
 */
class DesktopLive : public QObject
{
    Q_OBJECT
    /** `off` without a signed-in account, else `connecting`, `current` or `degraded`. */
    Q_PROPERTY(QString state READ state NOTIFY stateChanged)
    Q_PROPERTY(bool connected READ isConnected NOTIFY stateChanged)
    /** The server has confirmed what the account may follow, so pages may read. */
    Q_PROPERTY(bool ready READ isReady NOTIFY stateChanged)
    Q_PROPERTY(QStringList families READ families NOTIFY stateChanged)

public:
    explicit DesktopLive(DesktopAuthController *auth, QObject *parent = nullptr);

    QString state() const;
    bool isConnected() const { return updates_.state().connected; }
    bool isReady() const { return updates_.state().ready; }
    QStringList families() const;
    core::LiveSocket *socket() { return &socket_; }

    /** Whether the protocol has a family of this name. */
    Q_INVOKABLE bool isFamily(const QString &name) const;

signals:
    void stateChanged();
    /** Data of these families may have changed; dependent families are included. */
    void changed(const QStringList &families);
    /** The session stopped at sign-out or for another account; `socket()` reports no disconnect for it. */
    void sessionEnded();

private:
    void follow();

    DesktopAuthController *auth_ = nullptr;
    core::LiveSocket socket_;
    client::LiveUpdates updates_;
    client::Scope scope_;
};

} // namespace baander::desktop
