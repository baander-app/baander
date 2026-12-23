#pragma once

#include "baander/client/app/app_client.h"
#include "baander/client/auth/account_session.h"
#include "baander/client/base/json.h"
#include "baander/client/live/live_socket.h"
#include "baander/client/live/live_updates.h"
#include "baander/client/media/audio_outputs.h"
#include "baander/client/media/audio_settings.h"
#include "baander/client/media/delivery.h"
#include "baander/client/media/viewing_progress.h"
#include "baander/client/party/party_client.h"
#include "baander/client/party/party_playback.h"
#include "baander/client/platform/installation_lock.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/player.h"
#include "baander/client/platform/storage.h"
#include "baander/client/playback/device_party_player.h"
#include "baander/client/playback/now_playing.h"
#include "baander/client/playback/playback_commands.h"
#include "baander/client/playback/playback_coordinator.h"
#include "baander/client/playback/recovery_store.h"
#include "baander/client/playback/session_client.h"
#include "baander/client/playback/shared_player.h"

#include <string>

namespace baander::client {

/**
 * Plays for the person of a PersonalClient on this device, and controls what they play on another one. In an
 * app without a player it is a remote control only: the account's other devices see that it plays nothing.
 */
class PersonalPlayer
{
public:
    struct Services
    {
        Loop &loop;
        Storage &storage;
        Log &log;
        /** Null for an app that plays nothing. */
        Player *player;
        AppDevice device;
    };

    /** The three outlive it. */
    PersonalPlayer(const Services &services, AccountSession &session, LiveSocket &socket, LiveUpdates &updates);

    /** The app has a player. */
    bool plays() const { return plays_; }
    const DevicePlayers &players() const { return players_; }
    PlaybackSessionClient &session() { return session_; }
    PartyClient &parties() { return parties_; }
    PartyPlayback &party() { return party_; }
    PlaybackCoordinator &coordinator() { return coordinator_; }
    NowPlaying &nowPlaying() { return nowPlaying_; }

private:
    /** An app of the C interface runs once. */
    struct OnlyProcess final : InstallationLock
    {
        bool hold() override { return true; }
    };

    static PlaybackDevice endpointOf(const Services &services, const std::string &id);
    void useAccount();

    AccountSession &account_;
    LiveSocket &socket_;
    const bool plays_;
    const std::string device_;
    SharedPlayer shared_;
    AudioSettings settings_;
    AudioOutputs outputs_;
    ViewingProgress progress_;
    PlaybackAuthority authority_;
    PlaybackQueue queue_;
    MusicPlayback music_;
    RadioPlayer radio_;
    VideoPlayback video_;
    VideoSession videoSession_;
    SongLookup songs_;
    const DevicePlayers players_;
    PlaybackCommands commands_;
    OnlyProcess lock_;
    RecoveryStore store_;
    PlaybackSessionClient session_;
    PartyClient parties_;
    DevicePartyPlayer partyPlayer_;
    PartyPlayback party_;
    const PlaybackCoordinator::Parts parts_;
    PlaybackCoordinator coordinator_;
    NowPlaying nowPlaying_;
    Scope scope_;
};

} // namespace baander::client
