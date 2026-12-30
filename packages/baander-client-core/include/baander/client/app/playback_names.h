#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/app/device_player.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"

#include <functional>
#include <optional>

namespace baander::client {

/** Opens and closes the video player for a client that has rules of its own about it. */
struct VideoDoor
{
    std::function<void(const VideoRequest &)> open;
    /** The failure when the player stays open. */
    std::function<std::optional<Failure>()> close;
};

/**
 * What plays, as states: `playback` is a PlayingItem, `playback.position` has its `position`, `queue` the
 * music, and `video` what the video player shows, in an app that has a player.
 */
void addPlayingStates(Registry &names, Loop &loop, DevicePlayer &player);

/** The wishes about what plays on this device or elsewhere, as operations. Without a player those that start something are missing. */
void addPlayingOperations(Registry &names, DevicePlayer &player, const VideoDoor &door);

/** `spoken` and the operations that begin with it, for an app that builds its players itself. */
void addSpokenNames(Registry &names, Loop &loop, NowPlaying &playing, const DevicePlayers &players);

/**
 * The names above for the client of one person, and what follows the account's playback session and parties.
 * An operation answers at once; what comes of it shows in the states. `playback.devices` has where the
 * account can play, and `party.playback` how a party that it follows plays on this device.
 *
 * An app without a player gets the names of a remote control: those that need something here to play are
 * missing.
 */
void addPlaybackNames(Registry &names, Loop &loop, DevicePlayer &player);

} // namespace baander::client
