#include "baander/client/party/reasons.h"

#include <algorithm>
#include <array>
#include <utility>

namespace baander::client {

namespace {

constexpr auto kSentences = std::to_array<std::pair<std::string_view, std::string_view>>({
    {"party_ended", "This party has ended."},
    {"party_full", "This party is full."},
    {"party_join_declined", "The host declined your request to join this party."},
    {"party_removed_by_host", "The host removed you from this party."},
    {"party_removed_by_administrator", "An administrator removed you from this party."},
    {"parties_switched_off", "Parties are switched off on this server."},
    {"party_concurrent_limit", "The server's party limit has been reached."},
    {"party_no_stream_free", "No stream is free for this party. Try again when another member stops playing."},
    {"party_may_not_host", "You may not host parties."},
    {"party_queue_full", "The party queue is full."},
    {"party_in_another_party", "You already take part in another party."},
    {"party_not_invited", "You need an invitation to join this party."},
    {"party_invitee_removed_by_administrator", "An administrator removed this user from the party."},
    {"party_room_busy", "A party is already running in this room."},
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
    else if (!failure.explained) failure.message = kPartyFailure;
}

Failure partyFailureOf(const ApiAnswer &answer, WallTime now)
{
    Failure failure = failureOf(answer, now);
    explainPartyFailure(failure);
    return failure;
}

} // namespace baander::client
