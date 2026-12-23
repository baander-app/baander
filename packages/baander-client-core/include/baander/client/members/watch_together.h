#pragma once

#include "baander/client/auth/member_store.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"

#include <expected>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** What one action or event changed about a group. */
struct WatchTogetherChange
{
    bool members = false;
    bool starter = false;
    bool playing = false;

    friend bool operator==(const WatchTogetherChange &, const WatchTogetherChange &) = default;
};

/**
 * The members of a shared device who watch together: at least two, or there is no group. The account of one
 * of them, the starter, plays.
 */
class WatchTogether
{
public:
    explicit WatchTogether(MemberStore &store);

    /** Whether all of them watched a title of this kind. Music counts only for the starter. */
    static bool isWatchedByAll(std::string_view mediaKind);

    /** In the order they were chosen; empty without a group. */
    const std::vector<std::string> &members() const { return members_; }
    bool isActive() const { return !members_.empty(); }
    const std::string &starter() const { return starter_; }
    bool contains(std::string_view member) const;

    /**
     * Begins a group of these members, in place of the one before. Those who have to approve the device
     * again are left out. The first one starts it, unless `starter` names another. The error is for the
     * viewer.
     */
    std::expected<void, std::string> start(const std::vector<std::string> &members, std::string_view starter = {});
    /** Another one of them whose account plays from now on. */
    void setStarter(std::string_view member);
    void end();

    /** The starter cannot leave what plays with their account, but can end the group. */
    bool canLeave(std::string_view member) const;
    /** Ends the group when its starter leaves or one member would be left. The error is for the viewer. */
    std::expected<void, std::string> leave(std::string_view member);

    /** Whether the device plays something now. */
    void setPlaying(bool playing);
    bool isPlaying() const { return playing_; }

    /** Those who watched a title of this kind, such as `movie`, `episode` or `song`. */
    std::vector<std::string> credited(std::string_view mediaKind) const;

    Signal<const WatchTogetherChange &> changed;

private:
    bool isPresent(std::string_view member) const;
    /** Leaves these members in the group, which ends without its starter: the device is theirs. */
    void keep(std::vector<std::string> members);

    MemberStore &store_;
    std::vector<std::string> members_;
    std::string starter_;
    bool playing_ = false;
    Scope scope_;
};

} // namespace baander::client
