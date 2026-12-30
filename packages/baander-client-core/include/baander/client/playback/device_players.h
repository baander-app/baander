#pragma once

#include "baander/client/media/viewing_progress.h"
#include "baander/client/playback/music_playback.h"
#include "baander/client/playback/playback_authority.h"
#include "baander/client/playback/playback_queue.h"
#include "baander/client/playback/radio_player.h"
#include "baander/client/playback/song_lookup.h"
#include "baander/client/playback/spoken_player.h"
#include "baander/client/playback/video_playback.h"
#include "baander/client/playback/video_session.h"

namespace baander::client {

/** The players of this device and what they share. They outlive whoever is given them. */
struct DevicePlayers
{
    PlaybackAuthority &authority;
    PlaybackQueue &queue;
    MusicPlayback &music;
    RadioPlayer &radio;
    SpokenPlayer &spoken;
    VideoPlayback &video;
    VideoSession &videoSession;
    ViewingProgress &progress;
    SongLookup &songs;
};

} // namespace baander::client
