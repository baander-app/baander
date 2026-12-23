#pragma once

#include "core/bridge/member_done.h"
#include "core/bridge/qt_http.h"
#include "core/bridge/qt_web_socket.h"
#include "core/key_storage.h"
#include "core/member_live_session.h"
#include "core/member_store.h"

#include "baander/client/base/scope.h"
#include "baander/client/members/member_live_sessions.h"

#include <QHash>
#include <QList>
#include <QNetworkAccessManager>
#include <QObject>
#include <QString>
#include <QUrl>

namespace baander::core {

/** The client core's MemberLiveSessions for this TV, in Qt's types. */
class MemberLiveSessions : public QObject
{
    Q_OBJECT

public:
    /** Without an ID the device gets one for this run, and without a name that of a TV. */
    MemberLiveSessions(MemberStore &store, KeyStorage &keys, const QUrl &serverBaseUrl, const QString &deviceId = {},
                       const QString &deviceName = {}, QObject *parent = nullptr);
    ~MemberLiveSessions() override;

    client::MemberLiveSessions &core() { return sessions_; }

    void setServerBaseUrl(const QUrl &url);
    /** Connects to this address instead of the server's. */
    void setWebSocketUrl(const QUrl &url);

    void start() { sessions_.start(); }
    MemberLiveSession *session(const QString &memberId) const { return shown_.value(memberId); }
    QList<MemberLiveSession *> sessions() const { return shown_.values(); }
    void leaveMember(const QString &memberId, MemberDone callback = {});
    void shutdown(MemberDone callback = {});

signals:
    void sessionStarted(const QString &memberId);
    void memberError(const QString &memberId, const QString &message);

private:
    client::PlaybackDevice device_;
    QNetworkAccessManager network_;
    QtHttp http_{&network_};
    QtWebSocket webSocket_;
    client::MemberLiveSessions sessions_;
    QHash<QString, MemberLiveSession *> shown_;
    client::Scope scope_;
};

} // namespace baander::core
