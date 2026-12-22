#pragma once

#include "core/live_socket.h"

#include <QJsonObject>
#include <QObject>
#include <QString>
#include <QStringList>
#include <QTimer>

#include <optional>

namespace baander::desktop {

class DesktopAuthController;

/** The data families a live message can name, in the protocol's order. */
const QStringList &liveFamilies();

/** The named families and every family whose answers depend on them, in the protocol's order. */
QStringList expandLiveFamilies(const QStringList &families);

/** What the account may follow, and whether the server's change publication keeps up. */
struct LiveAuthority {
    QStringList families;
    QString fingerprint;
    bool healthy = false;
};

struct LiveMessage {
    QString type;
    QString subscriptionId;
    qint64 generation = 0;
    LiveAuthority authority;
};

/** Reads one `live.*` server message; a message that breaks the contract answers nothing. */
std::optional<LiveMessage> parseLiveMessage(const QJsonObject &message);

struct DesktopLiveTimings {
    /** How long an open socket may take to answer the subscription. */
    int readyDeadlineMs = 10000;
    /** How long a subscription may stay silent; the server sends its health every five seconds. */
    int healthDeadlineMs = 15000;
    /** How often recovery is read over HTTP while the session is not current. */
    int fallbackMs = 30000;
    /** The first delay after a failed recovery read; it doubles up to `maxRetryMs`. */
    int retryMs = 1000;
    int maxRetryMs = 30000;
};

/**
 * The desktop account's live session. It keeps one socket on the signed-in API client, subscribes
 * to change hints and announces the affected data families, so a page reads again only what it
 * shows. Hints carry no data and no ids.
 *
 * After a lost subscription or a changed authorization it establishes what the account may follow,
 * from the subscription's answer or from `GET /api/live/recovery`, before it announces anything.
 * It then names every family, because changes made in between were not announced.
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
    explicit DesktopLive(DesktopAuthController *auth, const DesktopLiveTimings &timings = {},
                         QObject *parent = nullptr);
    ~DesktopLive() override;

    QString state() const { return published_.state; }
    bool isConnected() const { return published_.connected; }
    bool isReady() const { return published_.ready; }
    QStringList families() const { return published_.families; }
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
    struct Snapshot {
        QString state = QStringLiteral("off");
        bool connected = false;
        bool ready = false;
        QStringList families;

        bool operator==(const Snapshot &) const = default;
    };

    void follow();
    void start();
    void stop();
    void handleSocketConnected();
    void handleSocketLost();
    void handleMessage(const QJsonObject &message);
    void recover();
    void cancelRecovery();
    void acceptAuthority(const LiveAuthority &authority);
    void publish();

    DesktopAuthController *auth_ = nullptr;
    core::LiveSocket socket_;
    DesktopLiveTimings timings_;
    QTimer deadline_;
    QTimer fallback_;
    QTimer retry_;

    bool running_ = false;
    /** The subscription answers on the current socket. */
    bool delivering_ = false;
    bool ready_ = false;
    bool healthy_ = false;
    bool degraded_ = false;
    bool recovering_ = false;
    int recoverySerial_ = 0;
    int retryDelayMs_ = 0;
    QString subscriptionId_;
    qint64 generation_ = 0;
    QString fingerprint_;
    QStringList families_;
    /** Families to announce once the authority is known again. */
    QStringList pending_;
    Snapshot published_;
};

} // namespace baander::desktop
