#pragma once

#include "core/playback_adapter.h"

#include <QDateTime>
#include <QHash>
#include <QJsonObject>
#include <QObject>
#include <QPointer>
#include <QSet>
#include <QString>
#include <QStringList>
#include <QTimer>

#include <functional>
#include <memory>
#include <optional>

namespace baander::core {

class ApiClient;
class LiveSocket;

/** The playback page identity of this process: created once and shared by every endpoint. */
QString processPageIdentity();

struct PlaybackEndpointInfo
{
    QString destinationId;
    QString incarnationId;
    int epoch = 0;
    QString capability;

    bool isValid() const
    {
        return !destinationId.isEmpty() && !incarnationId.isEmpty() && epoch >= 1 && !capability.isEmpty();
    }
    QJsonObject toJson() const;
};

/**
 * One account's playback endpoint on an authenticated API client and its live socket. It registers
 * the device and the endpoint with the process page identity whenever the socket opens, binds the
 * incarnation answer, runs commands through the adapter, acknowledges them, renews presence and
 * keeps commands ordered by snapshot revision.
 */
class PlaybackEndpointClient : public QObject
{
    Q_OBJECT

public:
    /**
     * Decides asynchronously whether a prepare may reach the player. The callback answers with
     * an empty string to proceed or a PlaybackRejectionReason to refuse. A gate that never
     * answers leaves the command pending until the session moves to another revision.
     */
    using PrepareGate = std::function<void(const PlaybackCommand &, std::function<void(const QString &)>)>;

    explicit PlaybackEndpointClient(QObject *parent = nullptr);

    void configure(const QString &deviceId, const QString &endpointId, const QString &name,
                   const QStringList &capabilities, const QString &pageId);
    /** The destination kind other devices are shown: `tv`, the default, or `browser`. */
    void setKind(const QString &kind) { kind_ = kind; }
    /** Asks for a recovery credential for this tab with every registration. */
    void setRecoveryTab(const QString &tabId) { recoveryTabId_ = tabId; }
    /** Follows the socket and registers whenever it is open, now included; both may be null. */
    void attach(ApiClient *api, LiveSocket *socket);
    /** Stops registering and forgets the session, so another account can attach. */
    void detach();
    void setAdapter(PlaybackAdapter *adapter);
    void setPrepareDecision(std::function<QString(const PlaybackCommand &)> decision);
    void setPrepareGate(PrepareGate gate);
    void setObserveIntervalMs(int milliseconds);
    QString deviceId() const { return deviceId_; }
    QString endpointId() const { return endpointId_; }
    QString pageId() const { return pageId_; }
    QString name() const { return name_; }
    QStringList capabilities() const { return capabilities_; }
    int observeIntervalMs() const { return observeMs_; }

    void sendRegistration();
    /** Keeps a later socket or a refused registration from registering this endpoint again. */
    void stopRegistering();
    void handleSocketClosed();
    /** Takes a snapshot that answered an HTTP request; the socket's own arrive by themselves. */
    void acceptSnapshot(const QJsonObject &snapshot) { applySnapshot(snapshot); }
    void sendObserve();
    /**
     * Reports that this page's players have stopped and it is going away. The checkpoint carries
     * `position`, or the session's own one without it. `done` tells whether the server has it.
     */
    void close(std::optional<double> position, std::function<void(bool ok)> done);
    QString sendControl(const QString &action, const QJsonObject &extra = {});
    QString sendControlStop();

    PlaybackEndpointInfo endpoint() const { return endpoint_; }
    /** The registration answer's endpoint object, which also holds the recovery credential. */
    QJsonObject registration() const { return registration_; }
    QJsonObject snapshot() const { return snapshot_; }
    int snapshotRevision() const { return snapshotRevision_; }
    bool isRegistered() const { return bound_; }
    bool registrationPending() const { return registrationPending_; }
    bool isPageNamedBySnapshot() const;
    /** Whether this process registered the incarnation, now or before a reconnect. */
    bool ownsIncarnation(const QString &incarnationId) const { return incarnations_.contains(incarnationId); }
    QByteArray lastAck() const { return lastAck_; }
    int ackCount() const { return ackCount_; }
    PlaybackAdapter *adapter() const { return adapter_; }

signals:
    void socketClosed();
    void registered(const QJsonObject &snapshot);
    void snapshotChanged(const QJsonObject &snapshot);
    void commandRejected(const QString &commandId, const QString &reason);
    void commandAcknowledged(const QString &commandId, const QJsonObject &ack);
    void errorOccurred(const QString &message);

private:
    struct PendingEffect
    {
        bool done = false;
        PlaybackAdapterResult result;
        QList<std::function<void()>> waiters;
    };

    bool send(const QJsonObject &message);
    void registerDevice();
    void retryRegistration();
    void handleMessage(const QJsonObject &message);
    void applySnapshot(const QJsonObject &snapshot);
    void bindEndpoint(const QJsonObject &endpointJson);
    bool namesPage(const QJsonObject &snapshot) const;
    void letGoUnlessNamed(const QJsonObject &snapshot);
    void dispatchCommands(const QJsonObject &snapshot);
    void acceptCommand(const PlaybackCommand &command, int revision);
    void executeCommand(const PlaybackCommand &command, int generation,
                        std::function<void(const PlaybackAdapterResult &)> done);
    void sendAck(const PlaybackCommand &command, const PlaybackAdapterResult &result);
    PlaybackObservation currentObservation() const;
    QString validState(const QString &state) const;

    QString deviceId_;
    QString endpointId_;
    QString name_;
    QStringList capabilities_;
    QString pageId_;
    QString kind_ = QStringLiteral("tv");
    QString recoveryTabId_;
    QPointer<ApiClient> api_;
    QPointer<LiveSocket> socket_;
    QTimer registrationTimer_;
    /** Counts the attachments, so an answer for an earlier account is dropped. */
    quint64 attachment_ = 0;
    bool registering_ = false;
    bool deviceRequestRunning_ = false;
    PlaybackAdapter *adapter_ = nullptr;
    std::function<QString(const PlaybackCommand &)> prepareDecision_;
    PrepareGate prepareGate_;

    PlaybackEndpointInfo endpoint_;
    QJsonObject registration_;
    QJsonObject snapshot_;
    int snapshotRevision_ = -1;
    QSet<QString> incarnations_;
    QHash<QString, std::shared_ptr<PendingEffect>> pending_;
    int generation_ = 0;
    int runnerRevision_ = -1;
    int observeMs_ = 10000;
    bool bound_ = false;
    bool registrationPending_ = false;
    QTimer observeTimer_;
    QByteArray lastAck_;
    int ackCount_ = 0;
    bool pageNamed_ = false;
};

} // namespace baander::core
