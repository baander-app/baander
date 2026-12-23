#include "baander/client/members/watch_together.h"

#include <algorithm>
#include <utility>

namespace baander::client {

WatchTogether::WatchTogether(MemberStore &store)
    : store_(store)
{
    scope_.connect(store_.changed, [this] {
        std::vector<std::string> present = members_;
        std::erase_if(present, [this](const std::string &member) { return !isPresent(member); });
        if (present != members_) keep(std::move(present));
    });
}

bool WatchTogether::isWatchedByAll(std::string_view mediaKind)
{
    return mediaKind == "movie" || mediaKind == "episode" || mediaKind == "video";
}

bool WatchTogether::contains(std::string_view member) const
{
    return std::ranges::contains(members_, member);
}

bool WatchTogether::isPresent(std::string_view member) const
{
    const std::optional<Member> found = store_.find(member);
    return found && !found->needsApproval;
}

std::expected<void, std::string> WatchTogether::start(const std::vector<std::string> &members, std::string_view starter)
{
    std::vector<std::string> chosen;
    for (const std::string &member : members) {
        if (isPresent(member) && !std::ranges::contains(chosen, member)) chosen.push_back(member);
    }
    if (chosen.size() < 2) return std::unexpected("Select at least two members to watch together.");
    std::string first(std::ranges::contains(chosen, starter) ? starter : std::string_view(chosen.front()));

    const WatchTogetherChange change{.members = chosen != members_, .starter = first != starter_, .playing = playing_};
    members_ = std::move(chosen);
    starter_ = std::move(first);
    playing_ = false;
    if (change != WatchTogetherChange{}) changed(change);
    return {};
}

void WatchTogether::setStarter(std::string_view member)
{
    if (!contains(member) || starter_ == member) return;
    starter_ = member;
    changed({.starter = true});
}

void WatchTogether::end()
{
    const WatchTogetherChange change{.members = isActive(), .starter = isActive(), .playing = playing_};
    members_.clear();
    starter_.clear();
    playing_ = false;
    if (change != WatchTogetherChange{}) changed(change);
}

bool WatchTogether::canLeave(std::string_view member) const
{
    return contains(member) && !(playing_ && member == starter_);
}

std::expected<void, std::string> WatchTogether::leave(std::string_view member)
{
    if (!contains(member)) return {};
    if (!canLeave(member)) return std::unexpected("The starter cannot leave while something is playing.");
    std::vector<std::string> others = members_;
    std::erase(others, member);
    keep(std::move(others));
    return {};
}

void WatchTogether::keep(std::vector<std::string> members)
{
    if (members.size() < 2) return end();
    members_ = std::move(members);
    const bool starterLeft = !contains(starter_);
    if (starterLeft) starter_ = members_.front();
    changed({.members = true, .starter = starterLeft});
}

void WatchTogether::setPlaying(bool playing)
{
    if (playing_ == playing) return;
    playing_ = playing;
    changed({.playing = true});
}

std::vector<std::string> WatchTogether::credited(std::string_view mediaKind) const
{
    if (!isActive() || isWatchedByAll(mediaKind)) return members_;
    return {starter_};
}

} // namespace baander::client
