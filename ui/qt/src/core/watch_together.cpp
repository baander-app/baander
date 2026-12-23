#include "core/watch_together.h"

#include "core/bridge/convert.h"

#include <utility>

namespace baander::core {

WatchTogether::WatchTogether(MemberStore &store, QObject *parent)
    : QObject(parent)
    , group_(store.core())
{
    scope_.connect(group_.changed, [this](const client::WatchTogetherChange &change) {
        if (change.playing) emit playbackActiveChanged();
        if (change.members) emit membersChanged();
        if (change.starter) emit starterChanged();
        if (std::exchange(watching_, group_.isActive()) != watching_) emit watchingTogetherChanged();
    });
}

QStringList WatchTogether::memberIds() const
{
    return listToQt(group_.members());
}

QString WatchTogether::starterId() const
{
    return toQt(group_.starter());
}

void WatchTogether::setStarter(const QString &memberId)
{
    group_.setStarter(toCore(memberId));
}

bool WatchTogether::start(const QStringList &memberIds, const QString &starterId)
{
    return accept(group_.start(listToCore(memberIds), toCore(starterId)));
}

bool WatchTogether::memberCanLeave(const QString &memberId) const
{
    return group_.canLeave(toCore(memberId));
}

bool WatchTogether::leaveMember(const QString &memberId)
{
    if (!group_.contains(toCore(memberId))) return false;
    if (accept(group_.leave(toCore(memberId)))) return true;
    emit leaveRejected(memberId);
    return false;
}

QStringList WatchTogether::creditedMemberIds(const QString &mediaKind) const
{
    return listToQt(group_.credited(toCore(mediaKind)));
}

void WatchTogether::setPlaybackActive(bool active)
{
    group_.setPlaying(active);
    if (!active) setLastError({});
}

bool WatchTogether::accept(const std::expected<void, std::string> &result)
{
    setLastError(result ? QString() : toQt(result.error()));
    return result.has_value();
}

void WatchTogether::setLastError(const QString &error)
{
    if (std::exchange(lastError_, error) != error) emit lastErrorChanged();
}

} // namespace baander::core
