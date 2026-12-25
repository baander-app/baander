#include "baander/client/party/reasons.h"

#include <algorithm>
#include <array>
#include <utility>

namespace baander::client {

namespace {

constexpr auto kSentences = std::to_array<std::pair<std::string_view, std::string_view>>({
    {"party_ended", "The party has ended. Ask the host to start a new one."},
    {"party_full", "The party is full. Try again when someone leaves."},
    {"party_join_declined", "The host declined your request to join. Ask the host to invite you by name."},
    {"party_removed_by_host", "The host removed you from the party. Ask the host to invite you again."},
    {"party_removed_by_administrator", "An administrator removed you from the party. Ask an administrator before you join again."},
    {"parties_switched_off", "Parties are switched off on this server. Ask an administrator to switch them on."},
    {"party_concurrent_limit", "As many parties as this server allows are running. Try again when one ends."},
    {"party_no_stream_free", "No stream is free for this party. Try again when another member stops playing."},
    {"party_may_not_host", "You may not host parties. Ask an administrator for permission, or join a party someone else hosts."},
    {"party_queue_full", "The party’s queue is full. Ask the host to remove items before you add more."},
    {"party_in_another_party", "You are in another party. Leave it first, then try again."},
    {"party_not_invited", "You are not invited to this party. Ask to join, and the host can let you in."},
    {"party_invitee_removed_by_administrator", "An administrator removed this person from the party, so they cannot be invited back. Ask an administrator."},
    {"party_room_busy", "A party is already running in this room. End it before you start another."},
    {"party_invitations_full", "The party holds as many invitations as it can. Withdraw one, then invite again."},
    {"party_invitee_joined", "They have just joined the party. To take them out, remove them under People."},
});

} // namespace

std::optional<std::string_view> partyRefusal(std::string_view reason)
{
    const auto found = std::ranges::find(kSentences, reason, &std::pair<std::string_view, std::string_view>::first);
    return found == kSentences.end() ? std::nullopt : std::optional(found->second);
}

std::string_view partySentence(std::string_view reason)
{
    return partyRefusal(reason).value_or(kPartyFailure);
}

void explainPartyFailure(Failure &failure)
{
    if (const auto sentence = partyRefusal(failure.reason)) failure.message = *sentence;
    else failure = withFallback(std::move(failure), kPartyFailure);
}

Failure partyFailureOf(const ApiAnswer &answer, WallTime now)
{
    Failure failure = failureOf(answer, now);
    explainPartyFailure(failure);
    return failure;
}

} // namespace baander::client
