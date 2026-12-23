#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/resource.h"
#include "baander/client/live/live_updates.h"
#include "baander/client/party/parties.h"

#include <optional>
#include <string>

namespace baander::client {

/** How often data about parties is read again, whose changes the server announces to a party's members only. */
constexpr seconds kPartyRefresh{5};

/**
 * One party on a screen. Its state comes from the live connection while this client follows the party, and
 * from reads while it does not. An answer that is older than what is shown is not shown.
 */
class PartyView
{
public:
    /** The services and the parties have to outlive it. */
    PartyView(Loop &loop, ApiClient &api, LiveUpdates &live, Parties &parties, std::string party);

    /** A ResourceState whose value is the party with the facts of describeParty(). */
    Json state() const;
    /** Why there is no party to show. */
    std::optional<Failure> failure() const;
    void tell(WatchCommand command);

    /** Comes also when state() stays the same. */
    Signal<> changed;

private:
    void look();
    void open();
    void answered();

    Parties &parties_;
    std::string party_;
    Resource read_;
    /** The newest answer that parties_ was given. */
    Json answer_;
    bool opened_ = false;
    bool followed_ = false;
    bool shown_ = true;
    Scope scope_;
};

} // namespace baander::client
