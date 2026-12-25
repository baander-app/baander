#include "baander/client/party/reasons.h"

#include "support/print.h"

#include <doctest/doctest.h>

#include <string>

using namespace baander::client;

TEST_CASE("every refusal of the party rules has a sentence, and an unknown code the general one")
{
    // The cases of the server's PartyRefusal.
    for (const char *reason : {"party_ended", "party_full", "party_join_declined", "party_removed_by_host",
                               "party_removed_by_administrator", "parties_switched_off", "party_concurrent_limit",
                               "party_no_stream_free", "party_may_not_host", "party_queue_full", "party_in_another_party",
                               "party_not_invited", "party_invitee_removed_by_administrator", "party_room_busy",
                               "party_invitations_full", "party_invitee_joined"}) {
        CAPTURE(reason);
        const std::string sentence(partySentence(reason));
        CHECK(partyRefusal(reason).has_value());
        CHECK(sentence != kPartyFailure);
        CHECK(sentence.ends_with('.'));
        CHECK(sentence.find('_') == std::string::npos);
    }
    CHECK_FALSE(partyRefusal("party_on_the_moon"));
    CHECK(partySentence("party_on_the_moon") == kPartyFailure);
    CHECK(partySentence("") == kPartyFailure);
}

TEST_CASE("a failure without a refusal keeps the server's words")
{
    const auto told = [](std::string message, std::string reason, bool explained) {
        Failure failure;
        failure.message = std::move(message);
        failure.reason = std::move(reason);
        failure.explained = explained;
        explainPartyFailure(failure);
        return failure.message;
    };
    CHECK(told("Party partyFriday is full.", "party_full", true) == "The party is full. Try again when someone leaves.");
    CHECK(told("The item is no longer waiting.", "", true) == "The item is no longer waiting.");
    CHECK(told("The moon is closed.", "party_on_the_moon", true) == "The moon is closed.");
    CHECK(told("The server answered with status 500.", "", false) == kPartyFailure);
}
