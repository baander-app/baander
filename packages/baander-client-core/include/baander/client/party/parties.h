#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/auth/signed_in_account.h"
#include "baander/client/base/json.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/time.h"
#include "baander/client/party/party_client.h"

#include <map>
#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/**
 * The newest state of every party that this client has seen, whether the live connection, a read or the
 * answer to an operation brought it, and what the account may do in each. The server refuses the same
 * things; asking here first keeps a request that cannot succeed from being sent.
 */
class Parties
{
public:
    /** `followed` keeps to the party the account takes part in; null for a client that follows none. Both have to outlive this. */
    Parties(SignedInAccount &session, PartyClient *followed);
    Parties(const Parties &) = delete;
    Parties &operator=(const Parties &) = delete;

    const Account &account() const { return session_.account(); }

    /** The state as the server has it; null for a party that has not been seen. */
    const Json &state(std::string_view party) const;
    /** Changes nothing when a newer state is known. */
    void take(const Json &state);
    /** The invitations to the party as the server lists them for its host; null before they have been read. */
    const Json &invitations(std::string_view party) const;
    void takeInvitations(const std::string &party, Json invitations);
    /** The account has no part in it any more, or it is gone. */
    void forget(const std::string &party);
    /** The live connection keeps the state of this party current. */
    bool isFollowed(std::string_view party) const;
    /** The server's clock, by which a party's times count; nothing before the live connection knows it. */
    std::optional<WallTime> serverNow() const;

    // Why the account may not do this in the party; nothing also for one that has not been seen.
    /** Says that only the host can do it, `end the party` for example. */
    std::optional<Failure> hostOnly(std::string_view party, const std::string &deed) const;
    std::optional<Failure> controlOnly(std::string_view party) const;
    std::optional<Failure> mayMakeHost(std::string_view party, const std::string &user) const;
    std::optional<Failure> mayRemove(std::string_view party, const std::string &user) const;
    /** To another place among the items that wait, from 0 on. */
    std::optional<Failure> mayMove(std::string_view party, std::int64_t index) const;
    std::optional<Failure> mayStepOut(std::string_view party) const;
    std::optional<Failure> mayReturn(std::string_view party) const;

    /** There is another state or other invitations, or another source of the state. */
    Signal<> changed;
    /** The account or somebody it takes part with did something, so data about parties may be old. */
    Signal<> touched;

private:
    Json described(std::string_view party) const;

    SignedInAccount &session_;
    PartyClient *followed_;
    std::map<std::string, Json, std::less<>> states_;
    std::map<std::string, Json, std::less<>> invitations_;
    Scope scope_;
};

} // namespace baander::client
