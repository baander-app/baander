#include "core/watch_together.h"

#include <algorithm>

namespace baander::core {

WatchTogether::WatchTogether(MemberStore &store, QObject *parent)
    : QObject(parent)
    , store_(store)
{
    connect(&store_, &MemberStore::membersChanged, this, &WatchTogether::pruneMembers);
}

bool WatchTogether::isGroupMediaKind(const QString &mediaKind)
{
    return mediaKind == QStringLiteral("movie") || mediaKind == QStringLiteral("episode")
           || mediaKind == QStringLiteral("video");
}

void WatchTogether::setLastError(const QString &error)
{
    if (lastError_ == error) return;
    lastError_ = error;
    emit lastErrorChanged();
}

void WatchTogether::setStarter(const QString &memberId)
{
    if (!watchingTogether_ || !memberIds_.contains(memberId) || starterId_ == memberId) return;
    starterId_ = memberId;
    emit starterChanged();
}

void WatchTogether::endWatchingTogether()
{
    const bool hadGroup = watchingTogether_ || !memberIds_.isEmpty() || !starterId_.isEmpty();
    watchingTogether_ = false;
    memberIds_.clear();
    starterId_.clear();
    const bool wasPlaying = playbackActive_;
    playbackActive_ = false;
    if (wasPlaying) emit playbackActiveChanged();
    if (hadGroup) {
        emit membersChanged();
        emit starterChanged();
        emit watchingTogetherChanged();
    }
}

bool WatchTogether::start(const QStringList &memberIds, const QString &starterId)
{
    QStringList normalized;
    const QList<Member> members = store_.members();
    for (const QString &id : memberIds) {
        if (id.isEmpty() || normalized.contains(id)) continue;
        const auto found = std::find_if(members.begin(), members.end(),
                                        [&](const Member &member) { return member.id == id; });
        if (found == members.end() || found->needsApproval) continue;
        normalized.append(id);
    }
    if (normalized.size() < 2) {
        setLastError(QStringLiteral("Select at least two members to watch together."));
        return false;
    }

    QString chosenStarter = starterId;
    if (!normalized.contains(chosenStarter)) chosenStarter = normalized.first();

    const bool membersChangedNow = normalized != memberIds_;
    const bool starterChangedNow = chosenStarter != starterId_;
    const bool groupChanged = !watchingTogether_ || membersChangedNow || starterChangedNow;
    const bool wasPlaying = playbackActive_;
    watchingTogether_ = true;
    memberIds_ = normalized;
    starterId_ = chosenStarter;
    playbackActive_ = false;
    setLastError({});
    if (wasPlaying) emit playbackActiveChanged();
    if (membersChangedNow || groupChanged) emit membersChanged();
    if (starterChangedNow || groupChanged) emit starterChanged();
    if (groupChanged) emit watchingTogetherChanged();
    return true;
}

bool WatchTogether::memberCanLeave(const QString &memberId) const
{
    if (!watchingTogether_ || !memberIds_.contains(memberId)) return false;
    return !(memberId == starterId_ && playbackActive_);
}

bool WatchTogether::leaveMember(const QString &memberId)
{
    if (!watchingTogether_ || !memberIds_.contains(memberId)) return false;
    if (memberId == starterId_ && playbackActive_) {
        setLastError(QStringLiteral("The starter cannot leave while something is playing."));
        emit leaveRejected(memberId);
        return false;
    }
    memberIds_.removeAll(memberId);
    if (memberIds_.size() < 2) {
        endWatchingTogether();
        return true;
    }
    if (memberId == starterId_) {
        starterId_ = memberIds_.first();
        emit starterChanged();
    }
    emit membersChanged();
    return true;
}

void WatchTogether::setPlaybackActive(bool active)
{
    if (playbackActive_ == active) return;
    playbackActive_ = active;
    if (!active) setLastError({});
    emit playbackActiveChanged();
}

QStringList WatchTogether::creditedMemberIds(const QString &mediaKind) const
{
    if (!watchingTogether_) return {};
    if (isGroupMediaKind(mediaKind)) return memberIds_;
    if (starterId_.isEmpty()) return {};
    return {starterId_};
}

void WatchTogether::pruneMembers()
{
    if (!watchingTogether_) return;
    const QList<Member> members = store_.members();
    QStringList kept;
    for (const QString &id : memberIds_) {
        const auto found = std::find_if(members.begin(), members.end(),
                                        [&](const Member &member) { return member.id == id; });
        if (found != members.end() && !found->needsApproval) kept.append(id);
    }
    if (kept == memberIds_) return;
    memberIds_ = kept;
    if (memberIds_.size() < 2) {
        endWatchingTogether();
        return;
    }
    if (!memberIds_.contains(starterId_)) {
        starterId_ = memberIds_.first();
        emit starterChanged();
    }
    emit membersChanged();
}

} // namespace baander::core
