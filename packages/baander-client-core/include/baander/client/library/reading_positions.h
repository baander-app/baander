#pragma once

#include "baander/client/auth/signed_in_account.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/library/account_entry.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <string>
#include <vector>

namespace baander::client {

/** What a reader says while ReadingPositions::isLost(). */
inline constexpr const char *kPlaceNotSaved = "Your place could not be saved yet.";

/**
 * Tells the server where a member stands in an issue or a book, once the pages rest or the reader closes. A position that
 * the server has not taken waits here with the time it was observed at and is sent again later, the oldest first. The
 * server keeps the newest one of each, so one for each is enough.
 *
 * Those that wait when a reader closes or a request has failed are also kept in the storage, for the account that they
 * belong to. They are sent once that account is signed in again, also after the app has ended.
 */
class ReadingPositions
{
public:
    /** A position goes out when no other page was turned to for this long. */
    static constexpr milliseconds kRest{1000};
    /** What could not be sent is tried again after this time. */
    static constexpr milliseconds kAgain{30'000};

    /** All but the last have to outlive it. `folder` holds what is kept, and no other one of these may have it. */
    ReadingPositions(Loop &loop, Storage &storage, Log &log, SignedInAccount &account, std::string folder);

    /** `path` is the address that takes the positions of the issue or the book, and `place` has the members that it takes. */
    void stand(const std::string &path, const Json &place);
    /** The reader closes or goes out of sight, so nothing waits for the pages to rest. */
    void leave();
    /**
     * The place that waits for this address, when it is later than `updatedAt` in what the server says of the `reading`, and
     * otherwise null. The member goes on from there.
     */
    Json unheard(const std::string &path, const Json &reading);
    /** Whether the place of this address waits after several reports in a row have failed. One that got lost is nothing to tell. */
    bool isLost(const std::string &path) const;

    /** The server has taken a position, so what it says of the issues or books is another. */
    Signal<> saved;
    /** A place was counted in a text that has changed since. It is gone, and its address is told. */
    Signal<const std::string &> outdated;
    /** Several reports in a row have failed now, or one has come through again. */
    Signal<> lostChanged;

private:
    struct Position
    {
        std::string path;
        Json place;
        WallTime observedAt{};

        friend bool operator==(const Position &, const Position &) = default;
    };

    /** Takes up what is kept for the account that is signed in now, when that is another one. */
    void recall();
    void keep();
    void send();
    /** Takes note of how many reports in a row have failed. */
    void countFailures(int failures);

    Loop &loop_;
    SignedInAccount &account_;
    AccountEntry entry_;
    /** In the order of time, one for each path. */
    std::vector<Position> waiting_;
    /** Those in the storage. */
    std::vector<Position> kept_;
    bool sending_ = false;
    int failures_ = 0;
    Timer timer_;
    Scope scope_;
};

} // namespace baander::client
