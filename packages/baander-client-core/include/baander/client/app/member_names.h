#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/auth/device_flow.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/signal.h"
#include "baander/client/members/active_member.h"
#include "baander/client/members/household_playback.h"
#include "baander/client/members/member_done.h"
#include "baander/client/members/member_live_sessions.h"
#include "baander/client/members/member_manager.h"
#include "baander/client/members/member_picker.h"
#include "baander/client/members/pin_service.h"
#include "baander/client/members/pin_store.h"
#include "baander/client/members/send_arbitrator.h"

#include <optional>
#include <string>

namespace baander::client {

/** The rules of a shared device that the names of its members use. All of them have to outlive the names. */
struct MemberRules
{
    Loop &loop;
    /** The client of the device's own sign-ins, which has its server. */
    ApiClient &signIns;
    MemberLiveSessions &sessions;
    ActiveMember &active;
    PinStore &pins;
    MemberPicker &picker;
    DeviceFlow &flow;
    PinService &pinService;
    MemberManager &manager;
    Signal<> &serverChanged;
    /** The platform can hash a PIN. */
    bool hasPins = false;
    /** Both are null in an app that plays nothing. */
    HouseholdPlayback *playback = nullptr;
    SendArbitrator *sends = nullptr;
};

/** The failure of every name that is for the member who uses the device while nobody does. */
Failure noActiveMember();
/** The failure of what a member with a PIN can only do once it is entered. */
Failure pinNeeded();
/** Why a PIN was not accepted. */
std::optional<Failure> failureOf(const PinResult &result);
/** Whether this member has to enter their PIN before they use the device from here. */
bool asksPin(const MemberRules &rules, const std::string &member);
/** Why the member has no session on this device, after another try to begin one. */
std::optional<Failure> sessionRefusal(const MemberRules &rules, const std::string &member);
/** Gives the outcome of an operation about a member to whoever asked. */
MemberDone answering(Registry::Report report);

/**
 * The state `members`: the `server`, whether the device can keep `pins`, and the `members` with `id`, the
 * public id of their `account`, `name`, `avatar`, `active`, `hasPin` and `lockedForSeconds` as they are at
 * the report, which follows when a PIN locks and when it may be tried again. `asks` says what comes before
 * a member can use the device: `nothing`, `pin` or `approval`, where they have to approve the device again.
 *
 * The state `members.pair` signs a member in, who approves a code on another device. It does so while it is
 * watched and shown: a watch joins the sign-in that is under way or begins one, an expired code is replaced,
 * and the end of the last watch is the end of the sign-in. With `member` that member approves the device
 * again, and with `forgetPin` too they lose their PIN by it. A watch with other parameters takes the place
 * of those before, which fail with `abandoned`. The value has:
 * - `state`: `idle`, `requesting`, `waiting`, `unreachable`, where the server is asked again by itself,
 *   `otherAccount`, `failed` or `completed`;
 * - `code` with `userCode`, `address`, `addressWithCode` and `qr`, the rows of modules of the QR code of
 *   that address: true for a dark one, with the light border;
 * - `member`, the id of who has signed in; `otherAccount`, the name of the account that approved in place of
 *   the expected one; `error` and `notice`.
 *
 * The command `retry` asks a server that could not be reached at once, and begins again after a failure.
 *
 * `members.choose` with `member` lets them use the device. It fails with `pin_needed` for one with a PIN, also
 * for one who already uses it but came in by a send. `members.unlock` with `member` and `pin` does the same for
 * them. Both release the member before.
 * `members.leave` releases the member who uses the device, and nobody does then.
 * `members.setPin` with `pin`, and `current` when there is one, is for the member who uses the device.
 * `members.signOut` with `member` ends their sign-in at the server and removes them from the device.
 *
 * A PIN that is not accepted fails with `pin_wrong`, `pin_locked`, where `retryAfterSeconds` says for how
 * long, `pin_invalid` for one that is no PIN, or `pin_failed`.
 */
void addMemberNames(Registry &names, const MemberRules &rules);

} // namespace baander::client
