#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/auth/member_store.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/members/member_live_sessions.h"
#include "baander/client/members/watch_together.h"
#include "baander/client/members/watch_together_reporter.h"

#include <functional>
#include <set>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/**
 * Finds out who of the members watching together cannot see a title in their own libraries, by asking the
 * server for it with the account of each. They are named before it plays, and the reporter leaves them out.
 * A member whose account gets no answer counts as one who cannot see it.
 */
class WatchTogetherAccess
{
public:
    WatchTogetherAccess(Loop &loop, const MemberStore &members, MemberLiveSessions &sessions, const WatchTogether &group,
                        WatchTogetherReporter &reporter);

    /** The members look at this `movie`, `series` or `episode`. The server is asked once per title and group. */
    void look(std::string_view titleKind, std::string_view titleId);
    /**
     * Calls `start` when it is known who sees the title, during the call where nobody has to be asked. A later
     * start takes its place.
     */
    void beforeStart(std::string_view titleKind, std::string_view titleId, std::function<void()> start);
    /** Forgets the title, and the start that waits for it. */
    void clear();

    /** In the order of the group. */
    const std::vector<Member> &denied() const { return denied_; }
    /** Names those members to the viewers; empty when there are none. */
    std::string warning() const;

    Signal<> changed;

private:
    void check(std::string path, std::function<void()> start);
    void forget();
    void ask(std::string path);
    void answered(const std::string &memberId, bool sees);
    void finish();

    Loop &loop_;
    const MemberStore &members_;
    MemberLiveSessions &sessions_;
    const WatchTogether &group_;
    WatchTogetherReporter &reporter_;

    /** The route of the title, empty without one. */
    std::string path_;
    std::vector<std::string> asked_;
    std::set<std::string, std::less<>> awaited_;
    std::set<std::string, std::less<>> refused_;
    std::vector<Member> denied_;
    std::function<void()> start_;
    /** The answers about one title. */
    Scope answers_;
    Scope scope_;
};

} // namespace baander::client
