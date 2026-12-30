#pragma once

#include "baander/client/live/live_socket.h"
#include "baander/client/party/party_client.h"
#include "baander/client/party/party_playback.h"
#include "baander/client/playback/device_party_player.h"
#include "baander/client/playback/device_players.h"
#include "baander/client/playback/playback_commands.h"
#include "baander/client/playback/playback_coordinator.h"
#include "baander/client/playback/recovery_store.h"
#include "baander/client/playback/session_client.h"

#include "support/fake_keys.h"
#include "support/fake_media.h"
#include "support/fake_party_server.h"
#include "support/fake_playback_server.h"
#include "support/fake_player.h"
#include "support/fake_storage.h"
#include "support/manual_host.h"
#include "support/print.h"

#include <algorithm>
#include <functional>
#include <map>
#include <memory>
#include <optional>
#include <string>
#include <utility>
#include <vector>

namespace baander::client::test {

/** A device that plays music and videos, beside a server that keeps its account's playback session and a party. */
struct DeviceFixture : FakeMedia
{
    explicit DeviceFixture(std::string partyKind = "jam")
        : party(clock.loop, server, std::move(partyKind))
    {
        party.takesPart = false;
        api.setServer(*Url::parse("https://music.baander.app"));
        api.setKey(std::make_shared<FakeKey>());
        api.setTokens({.accessToken = "access", .refreshToken = {}, .expiresAt = {}, .scope = {}});
        server.other = [this](const FakePlaybackServer::Request &request) { return answer(clock.loop.wallNow(), request); };
        music.setQueue(&queue);
        music.setAuthority(&authority);
        video.setAuthority(&authority);
    }

    /** Uses the account on a device of its own, or on a box that plays what it is sent. */
    void use(bool local)
    {
        music.setLocalPlayback(local, local ? "desktop" : "tv");
        commands.setLocalPlayback(local);
        commands.setApiClient(&api);
        songs.setApiClient(&api);
        music.setApiClient(&api);
        radio.setApiClient(&api);
        spoken.setApiClient(&api);
        video.setApiClient(&api);
        videoSession.setApiClient(&api);
    }

    template<class Condition>
    bool until(Condition holds)
    {
        return clock.advanceUntil(std::move(holds));
    }
    bool musicIs(MusicState state)
    {
        return until([&] { return music.state() == state; });
    }
    bool videoIs(VideoState state)
    {
        return until([&] { return video.state() == state; });
    }

    bool playSongs(const std::vector<std::string> &ids, int index = 0)
    {
        queue.start("album", "Album", tracks(ids), index);
        return musicIs(MusicState::Playing);
    }

    static Json::Array tracks(const std::vector<std::string> &ids)
    {
        Json::Array result;
        for (const std::string &id : ids) {
            result.push_back(Json::object({{"publicId", id}, {"title", "The " + id}, {"artistName", "ABBA"}, {"albumName", "Arrival"},
                                           {"length", 200}, {"albumId", "album-1"}}));
        }
        return result;
    }

    static Json station(const std::string &id = "station-1")
    {
        return Json::object({{"publicId", id}, {"name", "Radio Eins"}, {"countryCode", "DE"}, {"logo", "https://radio.baander.app/logo.png"},
                             {"streams", Json::array({Json::object({{"url", "https://radio.baander.app/" + id}})})}});
    }

    static VideoRequest film(const std::string &id = "video-1")
    {
        VideoRequest request;
        request.videoId = id;
        request.title = "Arrival";
        request.titleKind = "movie";
        request.titleId = "movie-1";
        return request;
    }

    std::vector<std::string> queued() const
    {
        std::vector<std::string> ids;
        for (const Json &track : queue.state().tracks) ids.push_back(track["publicId"].string());
        return ids;
    }
    /** What a player's item was opened for. */
    static std::string opened(const FakePlayer &player)
    {
        if (player.items.empty()) return {};
        const std::string &address = player.current().url;
        return address.substr(address.rfind('/') + 1);
    }

    int asked(std::string_view path) const
    {
        return static_cast<int>(std::ranges::count(server.requests, path, &FakePlaybackServer::Request::path));
    }

    ManualLoop clock;
    FakePlaybackServer server{clock.loop};
    FakePartyServer party;
    ApiClient api{clock.loop, server};
    LiveSocket socket{clock.loop, api, server};
    FakeStorage storage;
    FakeLog log;
    FakePlayer musicPlayer{clock.loop};
    FakePlayer videoPlayer{clock.loop};
    AudioSettings settings;
    AudioOutputs outputs{settings};
    std::vector<ProgressReport> reported;
    ViewingProgress progress{clock.loop, [this](const ProgressReport &report, const std::function<void(bool)> &done) {
        reported.push_back(report);
        done(true);
    }};

    PlaybackAuthority authority;
    PlaybackQueue queue;
    MusicPlayback music{clock.loop, musicPlayer, storage, log, settings, outputs, {.player = "baander-test", .capabilities = {}}};
    RadioPlayer radio{clock.loop, music};
    SpokenPlayer spoken{clock.loop, music, authority};
    VideoPlayback video{clock.loop, videoPlayer, progress, DestinationCapabilities()};
    VideoSession videoSession{clock.loop, video, progress};
    SongLookup songs{clock.loop};
    DevicePlayers players{authority, queue, music, radio, spoken, video, videoSession, progress, songs};
    PlaybackCommands commands{clock.loop, players};
};

/** The device with its account's session and party, and what decides between them. */
struct WholeDevice : DeviceFixture
{
    static constexpr const char *kDevice = "618f6691-9cdc-42b9-952a-ade227b8b697";

    explicit WholeDevice(std::string partyKind = "jam", std::string kind = "browser") : DeviceFixture(std::move(partyKind)), deviceKind(std::move(kind))
    {
        party.setItem(party.kind == "jam" ? FakePartyServer::Item{.id = "item-1", .mediaId = "song-9", .title = "Waterloo", .duration = 180}
                                          : FakePartyServer::Item{.id = "item-1", .mediaId = "video-1", .title = "Arrival", .duration = 240});
    }

    PlaybackAccount account()
    {
        return {.api = &api, .socket = &socket, .name = "https://music.baander.app anna", .user = FakePartyServer::kUser, .local = true};
    }

    /** Signs in and waits until the session knows this device. */
    bool join()
    {
        socket.start();
        coordinator.setAccount(account());
        return until([this] { return session.isConnected() && parties.isConnected(); });
    }

    bool followParty()
    {
        party.takesPart = true;
        parties.follow(party.id);
        if (!until([this] { return !parties.state().isNull() && parties.serverNow(); }) || !partyPlayback.playHere()) return false;
        return until([this] { return partyPlayback.mode() == PartyMode::Following && party.last("party.report")["loaded"].boolean(); });
    }

    std::string deviceKind;
    struct Lock final : InstallationLock
    {
        bool hold() override { return true; }
    } lock;
    RecoveryStore store{clock.loop, storage, log, lock, kDevice};
    PlaybackSessionClient session{clock.loop, log, authority, commands, songs, store,
                                  {.id = kDevice, .name = "Study", .kind = deviceKind, .capabilities = {"song", "video", "spoken", "volume"}, .pageId = clock.loop.uuid()}};
    PartyClient parties{clock.loop};
    DevicePartyPlayer partyPlayer{players, session};
    PartyPlayback partyPlayback{clock.loop, parties, partyPlayer, authority, kDevice};
    std::vector<std::string> discs;
    PlaybackCoordinator coordinator{clock.loop, players,
                                    {.commands = commands, .session = session, .parties = parties, .partyPlayer = partyPlayer, .party = partyPlayback},
                                    {.open = [this](const std::string &video, const std::string &) { discs.push_back(video); },
                                     .close = [this] { discs.emplace_back("close"); }}};
};

} // namespace baander::client::test
