#pragma once

#include "baander/client/app/member_names.h"
#include "baander/client/app/registry.h"
#include "baander/client/members/household_playback.h"
#include "baander/client/members/send_arbitrator.h"
#include "baander/client/members/watch_together.h"
#include "baander/client/members/watch_together_access.h"

namespace baander::client {

/** What the names below are about, besides the members. All of it has to outlive them. */
struct HouseholdPlaybackRules
{
    HouseholdPlayback &playback;
    SendArbitrator &sends;
    WatchTogether &group;
    WatchTogetherAccess &access;
};

/**
 * The state `members.send`: what a send of a member to this device asks of the people at it.
 * - `question` with `member`, `name`, `title`, `message` and `secondsLeft` while somebody has to say whether
 *   it may play, or null. `members.acceptSend` and `members.declineSend` answer it.
 * - `failure` with `name` and `message` when a send that was let in did not play, or null. Its `interrupted`
 *   has the `member`, `name`, `position` and `resumeText` of whoever was at something before, or is null.
 *   `members.dismissSendFailure` takes it away. `members.resumeInterrupted` also gives the device back to that
 *   member and goes on with what they were at.
 * - `playerOnly`: whether the member who uses the device came in by a send and has a PIN that nobody has
 *   entered. The app then shows nothing of theirs but the player.
 * - `pin` with `member` and `name` while that PIN is due, or null. `members.unlock` takes it, and
 *   `members.cancelPin` goes back to the player, or ends the member's turn when none is open.
 *
 * `members.leavePlayer` closes the video player and leaves the one of the music, which plays on. It fails with
 * `pin_needed` when the PIN is due first.
 *
 * The state `together`: the `members` who watch together by their ids, none without a group, the `starter`
 * whose account plays, whether something is `playing`, the members who are `denied` the title with `id` and
 * `name`, and the `warning` about them.
 *
 * `together.start` with `members`, each with `member` and `pin`, begins a group, and the `starter` or the first
 * of them uses the device. A failure about a PIN has the id of its member as its `reason`. `together.leave`
 * with `member` takes one out, and `together.end` ends the group. `together.look` with `titleKind` and `titleId`
 * tells which title's page is open, for the warning.
 */
void addHouseholdPlaybackNames(Registry &names, const MemberRules &members, const HouseholdPlaybackRules &rules);

} // namespace baander::client
