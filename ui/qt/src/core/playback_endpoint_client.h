#pragma once

#include "core/playback_adapter.h"

#include <QDateTime>
#include <QHash>
#include <QJsonObject>
#include <QObject>
#include <QSet>
#include <QString>
#include <QStringList>
#include <QTimer>

#include <functional>
#include <memory>

namespace baander::core {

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
 * One member's `tv` playback endpoint over their live socket. It registers with the member's device
 * and the process page identity, binds the incarnation answer, runs commands through the adapter,
 * acknowledges them, renews presence and keeps commands ordered by snapshot revision.
 */
class PlaybackEndpointClient : public QObject
{
    Q_OBJECT

public:
    using SendFunction = std::function<bool(const QJsonObject &)>;
    /**
     * Decides asynchronously whether a prepare may reach the player. The callback answers with
     * an empty string to proceed or a PlaybackRejectionReason to refuse. A gate that never
     * answers leaves the command pending until the session moves to another revision.
     */
    using PrepareGate = std::function<void(const PlaybackCommand &, std::function<void(const QString &)>)>;

    explicit PlaybackEndpointClient(QObject *parent = nullptr);

    void configure(const QString &deviceId, const QString &endpointId, const QString &name,
                   const QStringList &capabilities, const QString &pageId);
    void setSendFunction(SendFunction send);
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
    void handleMessage(const QJsonObject &message);
    void handleSocketClosed();
    void sendObserve();
    QString sendControl(const QString &action, const QJsonObject &extra = {});
    QString sendControlStop();

    PlaybackEndpointInfo endpoint() const { return endpoint_; }
    QJsonObject snapshot() const { return snapshot_; }
    int snapshotRevision() const { return snapshotRevision_; }
    bool isRegistered() const { return bound_; }
    bool registrationPending() const { return registrationPending_; }
    bool isPageNamedBySnapshot() const;
    QByteArray lastAck() const { return lastAck_; }
    int ackCount() const { return ackCount_; }
    PlaybackAdapter *adapter() const { return adapter_; }

signals:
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
    void scheduleObserve();
    QString validState(const QString &state) const;

    QString deviceId_;
    QString endpointId_;
    QString name_;
    QStringList capabilities_;
    QString pageId_;
    SendFunction send_;
    PlaybackAdapter *adapter_ = nullptr;
    std::function<QString(const PlaybackCommand &)> prepareDecision_;
    PrepareGate prepareGate_;

    PlaybackEndpointInfo endpoint_;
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
