#pragma once

#include "core/key_storage.h"
#include "core/member_live_session.h"
#include "core/member_store.h"

#include <QHash>
#include <QObject>
#include <QString>
#include <QUrl>

#include <functional>

namespace baander::core {

/**
 * The live sockets and `tv` playback endpoints of every signed-in member on the box. Each member
 * has their own API client, socket, endpoint and report queue; all share the process page identity.
 */
class MemberLiveSessions : public QObject
{
    Q_OBJECT

public:
    using DoneCallback = std::function<void(bool ok, const QString &error)>;

    MemberLiveSessions(MemberStore &store, KeyStorage &keys, QUrl serverBaseUrl,
                       QString deviceId = {}, QString deviceName = {},
                       QObject *parent = nullptr);
    ~MemberLiveSessions() override;

    QString deviceId() const { return deviceId_; }
    QString deviceName() const { return deviceName_; }
    QString pageId() const { return processPageIdentity(); }
    void setServerBaseUrl(const QUrl &url) { serverBaseUrl_ = url; }
    void setWebSocketUrl(const QUrl &url);

    void start();
    MemberLiveSession *startMember(const QString &memberId);
    MemberLiveSession *session(const QString &memberId) const;
    QList<MemberLiveSession *> sessions() const;
    void leaveMember(const QString &memberId, DoneCallback callback = {});
    void shutdown(DoneCallback callback = {});

signals:
    void sessionStarted(const QString &memberId);
    void memberLeft(const QString &memberId);
    void memberError(const QString &memberId, const QString &message);
    void shutdownFinished();

private:
    void reconcileMembers();
    void emitShutdownFinished();

    MemberStore &store_;
    KeyStorage &keys_;
    QUrl serverBaseUrl_;
    QString deviceId_;
    QString deviceName_;
    QUrl webSocketUrl_;
    QHash<QString, MemberLiveSession *> sessions_;
};

} // namespace baander::core
