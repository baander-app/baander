#pragma once

#include "core/api_client.h"
#include "core/key_storage.h"
#include "core/live_socket.h"
#include "core/member_api.h"
#include "core/member_store.h"
#include "core/offline_report_queue.h"
#include "core/playback_endpoint_client.h"

#include <QJsonObject>
#include <QObject>
#include <QString>
#include <QStringList>
#include <QTimer>
#include <QUrl>

#include <functional>

namespace baander::core {

/** The playback page identity of this process: created once and shared by every member's endpoint. */
QString processPageIdentity();

/**
 * One signed-in member's live socket and `tv` playback endpoint. It registers the member's device
 * and endpoint, keeps the endpoint alive across socket loss with the same page identity, queues
 * reports while the socket is down, releases the member on a switch, and sends close reports on
 * app exit.
 */
class MemberLiveSession : public QObject
{
    Q_OBJECT

public:
    using DoneCallback = std::function<void(bool ok, const QString &error)>;

    MemberLiveSession(MemberStore &store, KeyStorage &keys, const QString &memberId,
                      QUrl serverBaseUrl, const QString &deviceId, const QString &deviceName,
                      QNetworkAccessManager *manager = nullptr, QObject *parent = nullptr);
    ~MemberLiveSession() override;

    QString memberId() const { return memberId_; }
    QString endpointId() const { return endpointId_; }
    QString deviceId() const { return deviceId_; }
    QString pageId() const { return processPageIdentity(); }
    QString deviceName() const { return deviceName_; }
    QString error() const { return error_; }
    bool isRegistered() const;
    bool isConnected() const;

    ApiClient *apiClient() const { return api_; }
    MemberApi *memberApi() const { return memberApi_; }
    LiveSocket *socket() const { return socket_; }
    PlaybackEndpointClient *endpoint() const { return endpoint_; }
    OfflineReportQueue *reports() const { return reports_; }
    void setAdapter(PlaybackAdapter *adapter);
    void setPrepareDecision(std::function<QString(const PlaybackCommand &)> decision);
    void setPrepareGate(PlaybackEndpointClient::PrepareGate gate);
    void setCapabilities(const QStringList &capabilities);
    void setObserveIntervalMs(int milliseconds);
    void setReconnectPolicy(int initialDelayMs, int maxDelayMs);
    void setWebSocketUrl(const QUrl &url);

    void start();
    void stop();
    void leaveMember(DoneCallback callback = {});
    void shutdown(DoneCallback callback = {});
    void queueReport(const QString &path, const QJsonObject &body);

signals:
    void registered();
    void disconnected();
    void memberLeft();
    void shutdownFinished();
    void errorOccurred(const QString &message);

private:
    enum class LeavePhase {
        None,
        WaitingStop,
        WaitingFresh,
    };

    void onSocketConnected();
    void onSocketDisconnected();
    void registerDevice();
    void scheduleRegistrationRetry();
    void onEndpointRegistered(const QJsonObject &snapshot);
    void onEndpointError(const QString &message);
    void onSnapshotChanged(const QJsonObject &snapshot);
    void finishStopAndClose();
    void sendCloseReport(std::function<void()> done);
    void registerFreshIncarnation();
    void stopLocalPlayback(std::function<void(const PlaybackObservation &)> done);
    PlaybackObservation currentObservation() const;

    MemberStore &store_;
    KeyStorage &keys_;
    QString memberId_;
    QString endpointId_;
    QString deviceId_;
    QString deviceName_;
    MemberApi *memberApi_ = nullptr;
    ApiClient *api_ = nullptr;
    LiveSocket *socket_ = nullptr;
    PlaybackEndpointClient *endpoint_ = nullptr;
    OfflineReportQueue *reports_ = nullptr;
    QTimer registrationRetryTimer_;
    QTimer leaveTimer_;
    QString error_;
    PlaybackObservation lastObservation_;
    bool hasObservation_ = false;
    bool registeringDevice_ = false;
    bool shuttingDown_ = false;

    LeavePhase leavePhase_ = LeavePhase::None;
    QString leaveRequestId_;
    int leaveStopRevision_ = -1;
    DoneCallback leaveCallback_;
};

} // namespace baander::core
