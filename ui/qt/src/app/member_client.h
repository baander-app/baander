#pragma once

#include "desktop/client_names.h"

#include "baander/client/base/signal.h"
#include "baander/client/members/member_account.h"
#include "baander/client/members/member_live_session.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <QVariant>

#include <functional>
#include <memory>

namespace baander::app {

/**
 * What the member who uses the TV can read and do, by the names of the client core. Their data is followed from the
 * beginning until end().
 */
class MemberClient final : public desktop::ClientNames
{
    Q_OBJECT

public:
    /** `addNames` adds those of what outlives this, such as the players. The storage and the log have to outlive it too. */
    MemberClient(std::shared_ptr<client::MemberLiveSession> session, client::Storage &storage, client::Log &log,
                 const std::function<void(client::Registry &names)> &addNames, QObject *parent = nullptr);
    ~MemberClient() override;

    /** The turn of the member is over. */
    void end();

    const std::shared_ptr<client::MemberLiveSession> &session() const { return session_; }
    /** The kinds of media that this member has something of, by the names of the rail's entries; null until it is known. */
    const QVariant &mediaKinds() const { return mediaKinds_; }

signals:
    void mediaKindsChanged();

private:
    void takeTypes(const client::NamedOutcome &types);

    std::shared_ptr<client::MemberLiveSession> session_;
    client::MemberAccount account_;
    bool ended_ = false;
    QVariant mediaKinds_;
    std::shared_ptr<client::Signal<client::WatchCommand>> commands_ = std::make_shared<client::Signal<client::WatchCommand>>();
    client::Connection types_;
};

} // namespace baander::app
