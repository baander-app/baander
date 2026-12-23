#include "core/active_member.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

#include <QPointer>

namespace baander::core {

ActiveMember::ActiveMember(MemberStore &store, MemberLiveSessions *sessions, QObject *parent)
    : QObject(parent)
    , active_(appLoop(), store.core(), sessions != nullptr ? &sessions->core() : nullptr)
{
    scope_.connect(active_.changed, [this] { emit activeMemberChanged(); });
}

QString ActiveMember::memberId() const
{
    return toQt(active_.id());
}

QString ActiveMember::displayName() const
{
    const auto member = active_.member();
    return member ? toQt(member->shownName()) : QString();
}

void ActiveMember::switchTo(const QString &memberId, DoneCallback callback)
{
    const std::string id = toCore(memberId);
    const client::MemberDone done = memberDoneToCore(std::move(callback));
    if (const auto refused = active_.refusal(id)) return done(refused);
    const QPointer self(this);
    active_.switchTo(id, done);
    if (self && !active_.isSwitching()) done(std::nullopt);
}

} // namespace baander::core
