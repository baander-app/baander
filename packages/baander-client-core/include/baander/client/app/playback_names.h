#pragma once

#include "baander/client/app/personal_player.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"

namespace baander::client {

/**
 * What plays and what follows it, on this device or on the one that holds the account's playback, as states,
 * and the listener's wishes as operations. Each answers at once; what comes of it shows in the states.
 *
 * `playback` is a PlayingItem, `playback.position` has its `position`, `playback.devices` where it can play,
 * `queue` the music, and `party.playback` how a party that the account follows plays on this device.
 *
 * An app without a player gets the names of a remote control: those that need something here to play are
 * missing.
 */
void addPlaybackNames(Registry &names, Loop &loop, PersonalPlayer &player);

} // namespace baander::client
