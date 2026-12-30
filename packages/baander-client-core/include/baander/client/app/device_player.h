#pragma once

#include "baander/client/app/app_client.h"
#include "baander/client/base/scope.h"
#include "baander/client/media/audio_outputs.h"
#include "baander/client/media/audio_settings.h"
#include "baander/client/media/delivery.h"
#include "baander/client/media/viewing_progress.h"
#include "baander/client/party/party_client.h"
#include "baander/client/party/party_playback.h"
#include "baander/client/platform/installation_lock.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/loudness_meter.h"
#include "baander/client/platform/player.h"
#include "baander/client/platform/storage.h"
#include "baander/client/playback/device_party_player.h"
#include "baander/client/playback/now_playing.h"
#include "baander/client/playback/playback_commands.h"
#include "baander/client/playback/playback_coordinator.h"
#include "baander/client/playback/recovery_store.h"
#include "baander/client/playback/session_client.h"
#include "baander/client/playback/shared_player.h"
#include "baander/client/settings/quality_limit.h"

#include <optional>
#include <utility>

namespace baander::client {

/**
 * Everything that plays in an app, on the one player that it has. It plays for the account that its coordinator
 * is told. In an app without a player it is a remote control only: the account's other devices see that it plays
 * nothing.
 */
class DevicePlayer
{
public:
    struct Services
    {
        Loop &loop;
        Storage &storage;
        Log &log;
        /** Null for an app that plays nothing. */
        Player *player;
        /** Null for an app that cannot measure. */
        LoudnessMeter *loudnessMeter;
        AppDevice device;
    };

    explicit DevicePlayer(const Services &services);

    /** The device as other devices see it, which plays nothing without a player. */
    static PlaybackDevice endpointOf(const Services &services);

    /** The app has a player. */
    bool plays() const { return plays_; }
    const DevicePlayers &players() const { return players_; }
    PlaybackCommands &commands() { return commands_; }
    PlaybackSessionClient &session() { return session_; }
    PartyClient &parties() { return parties_; }
    PartyPlayback &party() { return party_; }
    PlaybackCoordinator &coordinator() { return coordinator_; }
    NowPlaying &nowPlaying() { return nowPlaying_; }
    /** The device has another connection, so that what plays asks again at once where it waits. */
    void networkChanged();
    /** The next title is asked for with these. One that plays stays as it is. */
    void setVideoCapabilities(DestinationCapabilities capabilities) { video_.setCapabilities(std::move(capabilities)); }
    /** Null in an app without a player, and on any device but a telephone or a tablet. */
    QualityLimit *qualityLimit() { return limit_ ? &*limit_ : nullptr; }

private:
    /** An app of the C interface runs once. */
    struct OnlyProcess final : InstallationLock
    {
        bool hold() override { return true; }
    };

    const bool plays_;
    const PlaybackDevice endpoint_;
    SharedPlayer shared_;
    AudioSettings settings_;
    AudioOutputs outputs_;
    ViewingProgress progress_;
    PlaybackAuthority authority_;
    PlaybackQueue queue_;
    MusicPlayback music_;
    RadioPlayer radio_;
    SpokenPlayer spoken_;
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
    std::optional<QualityLimit> limit_;
    Scope scope_;
};

} // namespace baander::client
