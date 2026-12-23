#include "core/member_live_session.h"

#include "core/bridge/convert.h"

#include <utility>

namespace baander::core {

MemberLiveSession::MemberLiveSession(std::shared_ptr<client::MemberLiveSession> session, client::PlaybackDevice device, QObject *parent)
    : QObject(parent)
    , session_(std::move(session))
    , device_(std::move(device))
    , api_(session_->api())
    , socket_(session_->socket(), session_->api())
    , endpoint_(session_->endpoint())
{
    scope_.connect(session_->failed, [this](const std::string &message) { emit errorOccurred(toQt(message)); });
}

QString MemberLiveSession::memberId() const { return toQt(session_->member().id); }
QString MemberLiveSession::deviceId() const { return toQt(device_.id); }
QString MemberLiveSession::deviceName() const { return toQt(device_.name); }
QString MemberLiveSession::pageId() const { return toQt(device_.pageId); }

void MemberLiveSession::setPlayer(client::PlaybackAdapter *player)
{
    player_ = player;
    session_->setPlayer(player);
    adapter_.reset();
}

void MemberLiveSession::setAdapter(PlaybackAdapter *adapter)
{
    setPlayer(nullptr);
    if (adapter == nullptr) return;
    player_ = &adapter_.emplace(adapter);
    session_->setPlayer(player_);
}

void MemberLiveSession::queueReport(const QString &path, const QJsonObject &body)
{
    session_->reports().add({.path = toCore(path), .body = jsonToCore(body)});
}

} // namespace baander::core
