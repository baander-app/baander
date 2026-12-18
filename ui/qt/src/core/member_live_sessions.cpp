#include "core/member_live_sessions.h"

#include "core/box_config.h"
#include "core/device_flow.h"

#include <QPointer>
#include <QUuid>

#include <algorithm>
#include <memory>

namespace baander::core {

MemberLiveSessions::MemberLiveSessions(MemberStore &store, KeyStorage &keys, QUrl serverBaseUrl,
                                       QString deviceId, QString deviceName, QObject *parent)
    : QObject(parent)
    , store_(store)
    , keys_(keys)
    , serverBaseUrl_(std::move(serverBaseUrl))
    , deviceId_(deviceId.isEmpty() ? QUuid::createUuid().toString(QUuid::WithoutBraces) : std::move(deviceId))
    , deviceName_(deviceName.isEmpty() ? defaultDeviceName() : std::move(deviceName))
{
    connect(&store_, &MemberStore::membersChanged, this, &MemberLiveSessions::reconcileMembers);
}

MemberLiveSessions::~MemberLiveSessions()
{
    for (MemberLiveSession *session : std::as_const(sessions_)) {
        if (session != nullptr) session->stop();
    }
    sessions_.clear();
}

void MemberLiveSessions::start()
{
    reconcileMembers();
}

MemberLiveSession *MemberLiveSessions::startMember(const QString &memberId)
{
    if (MemberLiveSession *existing = sessions_.value(memberId)) return existing;
    const auto member = store_.find(memberId);
    if (!member || member->needsApproval) return nullptr;
    QString error;
    const auto tokens = store_.loadTokens(memberId, &error);
    if (!tokens || (tokens->accessToken.isEmpty() && tokens->refreshToken.isEmpty())) return nullptr;
    auto *session = new MemberLiveSession(store_, keys_, memberId, serverBaseUrl_, deviceId_, deviceName_, nullptr, this);
    if (webSocketUrl_.isValid()) session->setWebSocketUrl(webSocketUrl_);
    if (!session->error().isEmpty()) {
        const QString message = session->error();
        delete session;
        emit memberError(memberId, message);
        return nullptr;
    }
    sessions_.insert(memberId, session);
    connect(session, &MemberLiveSession::memberLeft, this, [this, memberId] { emit memberLeft(memberId); });
    session->start();
    emit sessionStarted(memberId);
    return session;
}

void MemberLiveSessions::setWebSocketUrl(const QUrl &url)
{
    webSocketUrl_ = url;
    for (MemberLiveSession *session : std::as_const(sessions_)) {
        if (session != nullptr) session->setWebSocketUrl(url);
    }
}

void MemberLiveSessions::reconcileMembers()
{
    const QList<Member> members = store_.members();
    for (auto it = sessions_.begin(); it != sessions_.end();) {
        const auto found = std::find_if(members.begin(), members.end(),
                                        [&](const Member &member) { return member.id == it.key(); });
        if (found == members.end() || found->needsApproval) {
            it.value()->stop();
            it.value()->deleteLater();
            it = sessions_.erase(it);
        } else {
            ++it;
        }
    }
    for (const Member &member : members) {
        if (member.needsApproval || sessions_.contains(member.id)) continue;
        startMember(member.id);
    }
}

MemberLiveSession *MemberLiveSessions::session(const QString &memberId) const
{
    return sessions_.value(memberId);
}

QList<MemberLiveSession *> MemberLiveSessions::sessions() const
{
    return sessions_.values();
}

void MemberLiveSessions::leaveMember(const QString &memberId, DoneCallback callback)
{
    MemberLiveSession *target = sessions_.value(memberId);
    if (target == nullptr) {
        if (callback) callback(false, QStringLiteral("The member has no live session."));
        return;
    }
    target->leaveMember([this, callback](bool ok, const QString &error) {
        if (callback) callback(ok, error);
    });
}

void MemberLiveSessions::shutdown(DoneCallback callback)
{
    const QList<MemberLiveSession *> live = sessions();
    if (live.isEmpty()) {
        emit shutdownFinished();
        if (callback) callback(true, QString());
        return;
    }
    auto remaining = std::make_shared<int>(static_cast<int>(live.size()));
    auto failed = std::make_shared<bool>(false);
    auto firstError = std::make_shared<QString>();
    for (MemberLiveSession *session : live) {
        QPointer<MemberLiveSessions> self(this);
        session->shutdown([self, remaining, failed, firstError, callback](bool ok, const QString &error) {
            if (!ok) {
                *failed = true;
                if (firstError->isEmpty()) *firstError = error;
            }
            if (--(*remaining) != 0) return;
            if (self) self->emitShutdownFinished();
            if (callback) callback(!*failed, *firstError);
        });
    }
}

void MemberLiveSessions::emitShutdownFinished()
{
    emit shutdownFinished();
}

} // namespace baander::core
