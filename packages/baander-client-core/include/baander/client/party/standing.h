#pragma once

#include "baander/client/auth/account_session.h"
#include "baander/client/base/json.h"

#include <string>
#include <string_view>

namespace baander::client {

/** The kind of party that plays media of this type, `jam` or `watch_party`. */
std::string_view partyKindFor(std::string_view mediaType);
/** `Jam` or `Watch party`. */
std::string_view partyKindLabel(std::string_view kind);

/** Why this account may not host a party, by its settings as the server lists them; empty when it may. */
std::string hostingRefusal(const Account &account, const Json::Array &settings);

/**
 * Adds to the server's state of a party what it means to this account: `kindLabel`, `hostName`,
 * `isHost`, `hasControl`, `me` and `steppedOut`; the `current` item of the queue and those that are
 * `waiting`; `canStart` and `canCancelCountdown`. While the party waits for its members before an item,
 * `readyCheck` counts the `ready` ones `of` those who follow, and says whether it is `starting`.
 * Every member has `isSelf`, a `stateLabel`, and `mayBecomeHost` and `mayBeRemoved` by this account.
 */
void describeParty(Json &party, const Account &account);

/** Adds `kindLabel`, `hostLine` and, for every status that has one, a `message` to a party's preview. */
void describePartyPreview(Json &preview);
/** Adds `kindLabel` and `hostLine` to an invitation to a party. */
void describePartyInvitation(Json &invitation);
/** Adds `running` and a `statusLabel` to one of the account's rooms or a room's preview, whose party it describes. */
void describePartyRoom(Json &room);

} // namespace baander::client
