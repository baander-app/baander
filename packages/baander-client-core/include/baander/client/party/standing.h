#pragma once

#include "baander/client/auth/account_session.h"
#include "baander/client/base/json.h"
#include "baander/client/base/time.h"

#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/** The kind of party that plays media of this type, `jam` or `watch_party`. */
std::string_view partyKindFor(std::string_view mediaType);
/** `Jam` or `Watch party`. */
std::string_view partyKindLabel(std::string_view kind);

/** The address of a party, or of a part of it such as `/queue`. */
std::string partyPath(std::string_view session, std::string_view part = {});

/** The member of the party that this account is; nullptr for one that is none. */
const Json *partyMember(const Json &party, std::string_view user);

/** Why this account may not host a party, by its settings as the server lists them; empty when it may. */
std::string hostingRefusal(const Account &account, const Json::Array &settings);

/** Adds to an item of a party's queue or recap a `mark` for one that was skipped or is gone, and an `addedByLine`. */
void describePartyItem(Json &item);

/** The first item that waits and can be played; null without one. */
const Json &nextPartyItem(const Json &party);
/** When the countdown to that item ends; nothing while none runs. */
std::optional<WallTime> partyCountdownEnd(const Json &party);

/**
 * Adds to the server's state of a party what it means to this account: `kindLabel`, `hostName`,
 * `isHost`, `hasControl`, `me` and `steppedOut`; the `current` item of the queue and those that are
 * `waiting`, as describePartyItem() leaves them; `canStart` and `canCancelCountdown`. While the party waits
 * for its members before an item, `readyCheck` counts the `ready` ones `of` those who follow, and says whether
 * `everyoneReady` is and whether it is `starting`, with a `text`.
 * Every member has `isSelf`, a `stateLabel`, and `mayBecomeHost` and `mayBeRemoved` by this account.
 */
void describeParty(Json &party, const Account &account);

/** Adds `kindLabel`, `hostLine` and, for every status that has one, a `message` and a `hint` to a party's preview, and `mayDecline` for an invitation without an answer. */
void describePartyPreview(Json &preview);
/** Adds `kindLabel` and `hostLine` to an invitation to a party. */
void describePartyInvitation(Json &invitation);
/** Adds `declined` and, as its text, a `mark` to an invitation that the party's host sent. */
void describeSentInvitation(Json &invitation);
/** Whether the user holds one of these invitations and has not declined it. */
bool holdsOpenInvitation(const Json &invitations, const Json &user);
/** Adds `running` and a `statusLabel` to one of the account's rooms or a room's preview, whose party it describes. */
void describePartyRoom(Json &room);

} // namespace baander::client
