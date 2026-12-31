#pragma once

#include "baander/client/auth/signed_in_account.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"

#include <string>
#include <vector>

namespace baander::client {

/**
 * Tells the server where a member stands in an issue or a book, once the pages rest or the reader closes. A position that
 * the server has not taken waits here with the time it was observed at and is sent again later, the oldest first. The
 * server keeps the newest one of each, so one for each is enough. Those of another account are forgotten.
 */
class ReadingPositions
{
public:
    /** A position goes out when no other page was turned to for this long. */
    static constexpr milliseconds kRest{1000};
    /** What could not be sent is tried again after this time. */
    static constexpr milliseconds kAgain{30'000};

    /** Both have to outlive it. */
    ReadingPositions(Loop &loop, SignedInAccount &account);

    /** `path` is the address that takes the positions of the issue or the book, and `place` has the members that it takes. */
    void stand(const std::string &path, const Json &place);
    /** The reader closes or goes out of sight, so nothing waits for the pages to rest. */
    void leave();

    /** The server has taken a position, so what it says of the issues or books is another. */
    Signal<> saved;
    /** A place was counted in a text that has changed since. It is gone, and its address is told. */
    Signal<const std::string &> outdated;

private:
    struct Position
    {
        std::string path;
        Json place;
        WallTime observedAt{};

        friend bool operator==(const Position &, const Position &) = default;
    };

    void forgetOthers();
    void send();

    Loop &loop_;
    SignedInAccount &account_;
    /** Whose positions wait: a server and a user of it. */
    std::string owner_;
    /** In the order of time, one for each path. */
    std::vector<Position> waiting_;
    bool sending_ = false;
    Timer timer_;
    Scope scope_;
};

} // namespace baander::client
