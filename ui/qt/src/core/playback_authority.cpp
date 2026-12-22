#include "core/playback_authority.h"

#include <algorithm>
#include <array>
#include <utility>

namespace baander::core {

PlaybackAuthority::Driver::Driver(PlaybackAuthority *authority)
    : authority_(authority)
{
    if (authority_) ++authority_->drivers_;
}

PlaybackAuthority::Driver::~Driver()
{
    if (authority_) --authority_->drivers_;
}

PlaybackAuthority::PlaybackAuthority(QObject *parent)
    : QObject(parent)
{
}

PlaybackAuthority::Owner PlaybackAuthority::owner() const
{
    if (party_) return Owner::Party;
    return remote_ ? Owner::Remote : Owner::Local;
}

void PlaybackAuthority::take(Owner owner, Handler handler)
{
    if (owner == Owner::Remote) set(remote_, std::move(handler));
    else if (owner == Owner::Party) set(party_, std::move(handler));
}

void PlaybackAuthority::release(Owner owner)
{
    take(owner, {});
}

bool PlaybackAuthority::offer(const PlaybackIntent &intent)
{
    if (drivers_ > 0) return false;
    // Copies, because a handler may release its owner.
    const std::array handlers{watcher_, party_, remote_};
    return std::ranges::any_of(handlers, [&](const Handler &handler) { return handler && handler(intent); });
}

void PlaybackAuthority::setPartyControl(bool granted)
{
    if (partyControl_ == granted) return;
    partyControl_ = granted;
    emit partyControlChanged();
}

void PlaybackAuthority::set(Handler &slot, Handler handler)
{
    const Owner before = owner();
    slot = std::move(handler);
    if (owner() != before) emit ownerChanged();
}

} // namespace baander::core
