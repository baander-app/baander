#include "baander/client/app/personal_player.h"

#include "baander/client/auth/device_identity.h"

#include <algorithm>
#include <functional>
#include <vector>

namespace baander::client {

PlaybackDevice PersonalPlayer::endpointOf(const Services &services, const std::string &id)
{
    PlaybackDevice endpoint;
    endpoint.id = id;
    endpoint.name = services.device.name;
    endpoint.kind = services.device.kind;
    if (services.player != nullptr) {
        endpoint.capabilities = {"song", "video", "volume"};
        if (services.player->abilities().subtitles) endpoint.capabilities.emplace_back("subtitle-rendering");
    }
    endpoint.pageId = services.loop.uuid();
    return endpoint;
}

PersonalPlayer::PersonalPlayer(const Services &services, AccountSession &session, LiveSocket &socket, LiveUpdates &updates)
    : account_(session)
    , socket_(socket)
    , plays_(services.player != nullptr)
    , device_(deviceId(services.storage, services.loop, services.log))
    , shared_(services.player)
    , outputs_(settings_)
    , progress_(services.loop, [this](const ProgressReport &report, std::function<void(bool)> done) {
        sendProgress(coordinator_.account().api, report, std::move(done));
    })
    , music_(services.loop, shared_.music(), services.storage, services.log, settings_, outputs_,
             {.player = "baander", .capabilities = services.device.music})
    , radio_(services.loop, music_)
    , video_(services.loop, shared_.video(), progress_, services.device.video)
    , videoSession_(services.loop, video_, progress_)
    , songs_(services.loop)
    , players_{.authority = authority_, .queue = queue_, .music = music_, .radio = radio_, .video = video_,
               .videoSession = videoSession_, .progress = progress_, .songs = songs_}
    , commands_(services.loop, players_)
    , store_(services.loop, services.storage, services.log, lock_, device_)
    , session_(services.loop, services.log, authority_, commands_, songs_, store_, endpointOf(services, device_))
    , parties_(services.loop)
    , partyPlayer_(players_, session_)
    , party_(services.loop, parties_, partyPlayer_, authority_, device_)
    , parts_{.commands = commands_, .session = session_, .parties = parties_, .partyPlayer = partyPlayer_, .party = party_}
    , coordinator_(services.loop, players_, parts_)
    , nowPlaying_(services.loop, players_, parts_, coordinator_)
{
    music_.setQueue(&queue_);
    music_.setAuthority(&authority_);
    video_.setAuthority(&authority_);
    music_.setLocalPlayback(plays_, services.device.kind);
    commands_.setLocalPlayback(true);
    outputs_.setDeviceId(device_);

    scope_.connect(account_.profileChanged, [this] { useAccount(); });
    scope_.connect(account_.authenticatedChanged, [this] { useAccount(); });
    // The report that playback here ends needs the session that signing out revokes.
    scope_.connect(account_.signingOut, [this] { session_.leave(); });
    scope_.connect(updates.stopped, [this] { coordinator_.handleSessionEnded(); });
    scope_.connect(updates.changed, [this](const std::vector<std::string> &families) {
        if (std::ranges::contains(families, std::string("preferences"))) music_.refreshPreferences();
    });
    useAccount();
}

void PersonalPlayer::useAccount()
{
    PlaybackAccount account;
    if (account_.isAuthenticated()) {
        account.api = &account_.api();
        account.socket = &socket_;
        account.user = account_.account().id;
        if (!account.user.empty()) account.name = account_.api().server().origin() + " " + account.user;
    }
    coordinator_.setAccount(std::move(account));
}

} // namespace baander::client
