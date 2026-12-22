#pragma once

#include "core/api_client.h"
#include "core/live_socket.h"

#include <QHash>
#include <QJsonObject>
#include <QList>
#include <QObject>
#include <QPointer>
#include <QString>
#include <QStringList>
#include <QTimer>

#include <functional>
#include <optional>

namespace baander::core {

/** Milliseconds on a clock that also runs while the computer sleeps, unlike QElapsedTimer's. */
qint64 continuousMilliseconds();

/**
 * Estimates the server's clock from requests for its time. Of the last samples the one with the
 * shortest round trip counts, because its answer spent the least unknown time on the way.
 */
class PartyClock : public QObject
{
    Q_OBJECT

public:
    struct Timing
    {
        /** Between requests until the estimate is settled, and after that. */
        int warmUpMs = 1000;
        int steadyMs = 30'000;
    };

    using Now = std::function<qint64()>;

    /** `request` asks the server for its time and passes the number on; the answer goes to receive(). */
    explicit PartyClock(std::function<void(qint64 number)> request, QObject *parent = nullptr);

    void setTiming(const Timing &timing) { timing_ = timing; }
    void setNow(Now now) { now_ = std::move(now); }

    /** Drops earlier samples and asks at once. */
    void start();
    /** Stops asking. The estimate stays; answers still on their way are dropped. */
    void stop();
    bool isRunning() const { return timer_.isActive(); }
    void receive(qint64 number, const QString &serverTime);

    /** The server's time in milliseconds since the epoch; nothing before the first sample. */
    std::optional<double> serverNow() const;
    bool isSettled() const;

private:
    struct Sample
    {
        qint64 roundTrip = 0;
        double offset = 0;
    };

    void ask();

    std::function<void(qint64)> request_;
    Now now_ = continuousMilliseconds;
    Timing timing_;
    QTimer timer_;
    qint64 number_ = 0;
    qint64 lastSentAt_ = 0;
    /** When each unanswered request was sent. */
    QHash<qint64, qint64> sentAt_;
    QList<Sample> samples_;
};

/**
 * The account's part in a party, over its live socket and API client. The server holds the party's
 * timeline; this client keeps the newest state of the party the account takes part in and sends what
 * the listener and this device have to say to it.
 *
 * Pushes can be missed while the socket is down. Each time it opens, the client reads which party
 * the account is in and that party's state, and enters the party's room without naming this device:
 * naming one makes it the device that plays for the member, which only playHere() asks for.
 */
class PartyClient : public QObject
{
    Q_OBJECT

public:
    struct Timing
    {
        /** The wait before a failed read runs again; it doubles up to the longest. */
        int retryMs = 1000;
        int longestRetryMs = 30'000;
    };

    explicit PartyClient(QObject *parent = nullptr);

    /** Follows the account's parties on its API client and live socket; without them it follows none. */
    void attach(ApiClient *api, const QString &userId, LiveSocket *socket);
    void setTiming(const Timing &timing);
    /** The account's live session ended without the socket reporting it. */
    void handleSessionEnded();

    bool isConnected() const { return connected_; }
    /** The party the account takes part in; empty for none. */
    QString sessionId() const { return sessionId_; }
    /** The party as the server last described it; empty until it has been read. */
    QJsonObject state() const { return state_; }
    QString userId() const { return userId_; }
    /** The account's own entry in the party's members. */
    QJsonObject ownMember() const;
    PartyClock &clock() { return clock_; }

    /** Follows the party the account has just joined or started. */
    void follow(const QString &sessionId);
    /** Makes this device the one that plays for the member. False when nothing was sent. */
    bool playHere(const QString &deviceId);
    /** Without a connection the party is left here at once and on the server with the next connection. */
    void leave(std::function<void(bool ok, const QString &error)> done = {});
    /** The server answers these with a new state or with refused(). */
    bool command(QJsonObject command);
    bool stepOut();
    bool returnToParty();
    bool report(QJsonObject report);
    /** Adds songs or videos to the end of the party's queue, one after the other. */
    void addToQueue(const QString &type, const QStringList &ids, std::function<void(bool ok, const QString &error)> done);

signals:
    /** The connection, the followed party or its state changed. */
    void changed();
    /** What the server tells this account about a party, such as `removed`, `party_ended` or `join_request`. */
    void noticeReceived(const QString &sessionId, const QString &notice);
    /** Somebody joined or left the followed party; `action` is `join` or `leave`. */
    void memberEvent(const QString &userId, const QString &action, const QString &reason);
    /** A party rule turned a request on the socket down. */
    void refused(const QString &reason, const QString &message);

private:
    static QString path(const QString &sessionId, const QString &rest = {});
    void handleOpened();
    void handleClosed();
    void read();
    void readState();
    void readFailed();
    /** Drops the reads and retries on their way. */
    void stopReading();
    void setFollowed(const QString &sessionId);
    void applyState(const QJsonObject &state);
    void enterRoom();
    void receive(const QJsonObject &message);
    void receiveNotice(const QString &sessionId, const QString &notice);
    void addNext(const QString &type, QStringList ids, std::function<void(bool ok, const QString &error)> done);
    bool sendForParty(const QString &type, QJsonObject message = {}, bool numbered = false);

    QPointer<ApiClient> api_;
    QPointer<LiveSocket> socket_;
    QString userId_;
    PartyClock clock_;
    Timing timing_;
    QTimer retryTimer_;
    int retryMs_ = 0;
    /** Counts the reads, so an answer to an earlier one is dropped. */
    quint64 reads_ = 0;
    bool connected_ = false;
    QString sessionId_;
    QString leaveOnceConnected_;
    QJsonObject state_;
    /** The party whose room the open socket has entered. */
    QString room_;
};

} // namespace baander::core
