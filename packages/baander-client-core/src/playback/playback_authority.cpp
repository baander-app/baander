#include "baander/client/playback/playback_authority.h"

#include <algorithm>
#include <array>
#include <utility>

namespace baander::client {

std::string_view playbackOwnerName(PlaybackOwner owner)
{
    switch (owner) {
    case PlaybackOwner::Local: return "local";
    case PlaybackOwner::Remote: return "remote";
    case PlaybackOwner::Party: return "party";
    }
    return "local";
}

PlaybackOwner PlaybackAuthority::owner() const
{
    if (party_) return PlaybackOwner::Party;
    return remote_ ? PlaybackOwner::Remote : PlaybackOwner::Local;
}

void PlaybackAuthority::take(PlaybackOwner owner, Handler handler)
{
    if (owner == PlaybackOwner::Local) return;
    const PlaybackOwner before = this->owner();
    (owner == PlaybackOwner::Party ? party_ : remote_) = std::move(handler);
    if (this->owner() != before) ownerChanged();
}

bool PlaybackAuthority::offer(const PlaybackIntent &intent) const
{
    if (!isHeard()) return false;
    // Copies, because a handler may release its owner.
    const std::array handlers{watcher_, party_, remote_};
    return std::ranges::any_of(handlers, [&](const Handler &handler) { return handler && handler(intent); });
}

void PlaybackAuthority::setPartyControl(bool granted)
{
    if (std::exchange(partyControl_, granted) != granted) partyControlChanged();
}

} // namespace baander::client
