#include "baander/client/app/device_player.h"

#include "baander/client/auth/device_identity.h"

#include <functional>
#include <utility>

namespace baander::client {

namespace {

/** How long music and films wait for the network before playback stops. */
constexpr milliseconds kPatience = std::chrono::minutes(10);

} // namespace

PlaybackDevice DevicePlayer::endpointOf(const Services &services)
{
    PlaybackDevice endpoint;
    endpoint.id = deviceId(services.storage, services.loop, services.log);
    endpoint.name = services.device.name;
    endpoint.kind = services.device.kind;
    if (services.player != nullptr) {
        endpoint.capabilities = {"song", "video"};
        // The Android app has no controls for books and episodes on a television. The Qt app has, and declares its TV mode itself.
        if (endpoint.kind != "tv") endpoint.capabilities.emplace_back("spoken");
        // Its own volume is not one that another device can change.
        if (endpoint.kind != "mobile") endpoint.capabilities.emplace_back("volume");
        if (services.player->abilities().subtitles) endpoint.capabilities.emplace_back("subtitle-rendering");
    }
    endpoint.pageId = services.loop.uuid();
    return endpoint;
}

DevicePlayer::DevicePlayer(const Services &services)
    : plays_(services.player != nullptr)
    , endpoint_(endpointOf(services))
    , shared_(services.player)
    , outputs_(settings_)
    , progress_(services.loop, [this](const ProgressReport &report, std::function<void(bool)> done) {
        sendProgress(coordinator_.account(), report, std::move(done));
    })
    , music_(services.loop, shared_.music(), services.storage, services.log, settings_, outputs_,
             {.player = "baander", .capabilities = services.device.music, .skipsRefused = true, .patience = kPatience,
              .alwaysReconnects = true})
    , radio_(services.loop, music_)
    , spoken_(services.loop, music_, authority_)
    , video_(services.loop, shared_.video(), progress_, services.device.video, kPatience)
    , videoSession_(services.loop, video_, progress_)
    , songs_(services.loop)
    , players_{.authority = authority_, .queue = queue_, .music = music_, .radio = radio_, .spoken = spoken_, .video = video_,
               .videoSession = videoSession_, .progress = progress_, .songs = songs_}
    , commands_(services.loop, players_)
    , store_(services.loop, services.storage, services.log, lock_, endpoint_.id)
    , session_(services.loop, services.log, authority_, commands_, songs_, store_, endpoint_)
    , parties_(services.loop)
    , partyPlayer_(players_, session_)
    , party_(services.loop, parties_, partyPlayer_, authority_, endpoint_.id)
    , parts_{.commands = commands_, .session = session_, .parties = parties_, .partyPlayer = partyPlayer_, .party = party_}
    , coordinator_(services.loop, players_, parts_)
    , nowPlaying_(services.loop, players_, parts_, coordinator_)
{
    music_.setQueue(&queue_);
    music_.setAuthority(&authority_);
    music_.setLoudnessMeter(services.loudnessMeter);
    video_.setAuthority(&authority_);
    music_.setLocalPlayback(plays_, services.device.kind);
    commands_.setLocalPlayback(true);
    outputs_.setDeviceId(endpoint_.id);
    if (!plays_ || endpoint_.kind != "mobile") return;
    limit_.emplace(services.storage, services.log);
    scope_.connect(limit_->changed, [this] {
        music_.setQualityLimit(limit_->music());
        videoSession_.setQualityLimit(limit_->video());
    });
}

void DevicePlayer::networkChanged()
{
    music_.networkChanged();
    video_.networkChanged();
}

} // namespace baander::client
