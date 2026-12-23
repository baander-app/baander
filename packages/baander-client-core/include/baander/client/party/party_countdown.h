#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/time.h"
#include "baander/client/base/timer.h"
#include "baander/client/party/parties.h"

#include <cstdint>
#include <string>

namespace baander::client {

/** The whole seconds until a time, rounded up; 0 for one that has passed. */
std::int64_t secondsUntil(WallTime time, WallTime now);
/** `1 second` or `3 seconds` */
std::string spokenSecondsText(std::int64_t seconds);

/** The countdown of a party between two items, by the server's clock as far as the live connection knows it. */
class PartyCountdown
{
public:
    /** Both have to outlive it. It counts for a party that `parties` has seen. */
    PartyCountdown(Loop &loop, Parties &parties, std::string party);

    /** The `title` of the next item, the `seconds` left and a `text`. Null while nothing counts down. */
    const Json &state() const { return state_; }
    Signal<> changed;

private:
    void look();

    Loop &loop_;
    Parties &parties_;
    std::string party_;
    Json state_;
    Timer tick_;
    Scope scope_;
};

} // namespace baander::client
