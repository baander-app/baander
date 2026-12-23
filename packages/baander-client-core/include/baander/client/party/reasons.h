#pragma once

#include "baander/client/api/failure.h"

#include <optional>
#include <string_view>

namespace baander::client {

/** What to say when a request about a party fails and nobody says why. */
constexpr const char *kPartyFailure = "That did not work. Check your connection and try again.";

/** The sentence for a code by which the server's party rules refuse something; nothing for any other code. */
std::optional<std::string_view> partyRefusal(std::string_view reason);
/** The sentence for a code, which is `kPartyFailure` for an unknown one. */
std::string_view partySentence(std::string_view reason);

/** Gives a refusal of the party rules its sentence. Any other failure keeps the server's words. */
void explainPartyFailure(Failure &failure);
/** The failure in an answer that is not ok(), explained. */
Failure partyFailureOf(const ApiAnswer &answer, WallTime now);

} // namespace baander::client
