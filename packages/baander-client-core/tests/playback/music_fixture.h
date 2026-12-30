#pragma once

#include "baander/client/playback/music_playback.h"

#include "media/api_fixture.h"
#include "support/fake_player.h"
#include "support/fake_storage.h"

#include <algorithm>
#include <deque>
#include <map>
#include <memory>
#include <set>
#include <string>
#include <vector>

namespace baander::client::test {

inline Json song(const std::string &id, double length = 0, int kilobits = 0)
{
    Json track = Json::object({{"publicId", id}, {"title", "The " + id}});
    if (length > 0) track.set("length", length);
    if (kilobits > 0) track.set("bitrate", kilobits * 1000);
    return track;
}

inline Json::Array songs(std::initializer_list<const char *> ids)
{
    Json::Array tracks;
    for (const char *id : ids) tracks.push_back(song(id));
    return tracks;
}

/** Measures when a test says so. */
class FakeLoudnessMeter final : public LoudnessMeter
{
public:
    void measure(std::string url, Callback done) override { asked.emplace_back(std::move(url), std::move(done)); }

    std::vector<std::pair<std::string, Callback>> asked;
};

/** Music playback on a player in memory, for a member whose server answers as the tests need it. */
struct MusicFixture : ApiFixture
{
    explicit MusicFixture(PlayerAbilities abilities = FakePlayer::allAbilities())
    {
        // The tests that wait for hours are about other things than a refresh.
        Tokens tokens = api.tokens();
        tokens.expiresAt = clock.loop.wallNow() + std::chrono::hours(24);
        api.setTokens(tokens);
        player.has = abilities;
        make();
    }

    /** Starts the app again, with what it stored. */
    void restart()
    {
        playback.reset();
        make();
    }

    /** Answers every request but those for an encode, and runs what waits, until nothing does. */
    void run()
    {
        clock.settle();
        for (bool answered = true; answered;) {
            answered = false;
            for (std::size_t index = 0; index < http.count(); ++index) {
                if (!http.at(index).isOpen() || !answer(index)) continue;
                answered = true;
                clock.settle();
            }
        }
    }

    void advance(milliseconds duration)
    {
        for (milliseconds passed{0}; passed < duration; passed += milliseconds(10)) {
            clock.advance(milliseconds(10));
            run();
        }
    }

    void start(Json::Array tracks, int index = 0)
    {
        queue.start("album", "Album", std::move(tracks), index);
        run();
    }

    /** The track the player's item was opened for. */
    static std::string trackOf(const PlayerItem &item) { return item.url.substr(item.url.rfind('/') + 1); }
    std::string playing() const { return player.items.empty() ? std::string() : trackOf(player.current()); }
    std::string opened() const { return player.opens.empty() ? std::string() : trackOf(player.opens.back()); }
    std::string shown() const { return playback->currentTrack()["publicId"].string(); }

    std::vector<std::string> inPlayer() const
    {
        std::vector<std::string> tracks;
        for (const FakePlayer::Item &item : player.items) tracks.push_back(trackOf(item.opened));
        return tracks;
    }

    std::vector<std::string> playedIds() const
    {
        std::vector<std::string> ids;
        for (const Json &play : plays) ids.push_back(play["songId"].string());
        return ids;
    }

    std::vector<Json> deliveriesOf(const std::string &track) const
    {
        std::vector<Json> found;
        std::ranges::copy_if(deliveries, std::back_inserter(found), [&](const Json &asked) { return asked["id"].string() == track; });
        return found;
    }

    void prefer(auto change)
    {
        PlayerPreferences preferences = playback->playerPreferences();
        change(preferences);
        playback->setPlayerPreferences(preferences);
    }

    /** The kind of this device and whether its app skips refused songs, from the next restart() on. */
    std::string platform = "desktop";
    bool skipsRefused = false;
    /** How long it waits for the server, and whether it does so without local playback too, from then on. */
    milliseconds patience = StreamRecovery::kPatience;
    bool alwaysReconnects = false;
    bool local = true;
    /** Every request is refused with 503. */
    bool down = false;
    /** The server does not answer for these tracks yet. */
    std::set<std::string> silentTracks;
    std::set<std::string> encodedTracks;
    /** The answers of a delivery by track, in place of the original. */
    std::map<std::string, Json> deliveryOf;
    /** What the next requests for a copy get; 206 after the last. The server is still at work on one with 0. */
    std::deque<int> copyStatuses;
    /** Why deliveries are refused, and the status that says so. */
    std::string refusalReason;
    int refusalStatus = 409;
    std::string incompatibility;
    /** The tracks that these two are about; empty for all. */
    std::set<std::string> refusedTracks;
    /** They are only about another version of a file that the player could not play. */
    bool servesOriginals = false;
    /** For how long an address is signed. */
    seconds signedFor{3600};
    /** The answers by path, in place of the usual ones. */
    std::map<std::string, Json> data;

    std::vector<Json> deliveries;
    std::vector<Json> plays;
    /** The requests for encodes. */
    std::vector<std::size_t> encodes;

    FakePlayer player{clock.loop};
    FakeStorage storage;
    FakeLog log;
    PlaybackQueue queue;
    AudioSettings settings;
    AudioOutputs outputs{settings};
    PlaybackAuthority authority;
    FakeLoudnessMeter meter;
    std::unique_ptr<MusicPlayback> playback;
    std::vector<MusicChange> changes;
    Scope scope;

    int count(bool MusicChange::*part) const { return static_cast<int>(std::ranges::count(changes, true, part)); }

private:
    void make()
    {
        playback = std::make_unique<MusicPlayback>(clock.loop, player, storage, log, settings, outputs,
                                                   MusicPlayback::Client{.player = "baander-test", .capabilities = {}, .skipsRefused = skipsRefused,
                                                                         .patience = patience, .alwaysReconnects = alwaysReconnects});
        scope.connect(playback->changed, [this](const MusicChange &change) { changes.push_back(change); });
        playback->setQueue(&queue);
        playback->setAuthority(&authority);
        playback->setLoudnessMeter(&meter);
        playback->setLocalPlayback(local, platform);
        AudioPreferences preferences;
        preferences.equalizerEnabled = false;
        playback->setAudioPreferences(preferences);
        playback->setApiClient(&api);
    }

    bool answer(std::size_t index)
    {
        FakeHttp::Exchange &exchange = http.at(index);
        if (!exchange.header("Range").empty()) return answerCopy(exchange);
        const std::string path = target(index);
        if (path.starts_with("/api/stream/track?")) {
            if (!std::ranges::contains(encodes, index)) encodes.push_back(index);
            return false;
        }
        const Json body = exchange.json();
        if (path == "/api/stream/delivery" && silentTracks.contains(body["id"].string())) return false;
        if (down) exchange.answer(503);
        else if (const auto found = data.find(path); found != data.end()) exchange.answer(200, Json::object({{"data", found->second}}));
        else if (path == "/live") exchange.answer(200, Json::object({{"draining", false}}));
        else if (path == "/api/stream/delivery") deliver(exchange, body);
        else if (path == "/api/activity/play") {
            plays.push_back(body);
            exchange.answer(201, Json::object());
        } else exchange.answer(204);
        return true;
    }

    bool answerCopy(FakeHttp::Exchange &exchange)
    {
        const int status = copyStatuses.empty() ? 206 : copyStatuses.front();
        if (status == 0) return false;
        if (!copyStatuses.empty()) copyStatuses.pop_front();
        if (status == 503) exchange.answer(status, refusal("Busy."), {{"Retry-After", "20"}});
        else if (status == 206) exchange.answer(status);
        else exchange.answer(status, refusal("The copy failed.", Json::object({{"reason", "copy_failed"}})));
        return true;
    }

    void deliver(FakeHttp::Exchange &exchange, const Json &body)
    {
        deliveries.push_back(body);
        const std::string id = body["id"].string();
        const bool plays = (!refusedTracks.empty() && !refusedTracks.contains(id)) || (servesOriginals && !body["sourcePlaybackFailed"].boolean());
        if (!refusalReason.empty() && !plays) {
            exchange.answer(refusalStatus, refusal("Refused.", Json::object({{"reason", refusalReason}})));
        } else if (!incompatibility.empty() && !plays) {
            exchange.answer(200, Json::object({{"kind", "incompatible"}, {"reason", incompatibility}}));
        } else if (const auto found = deliveryOf.find(id); found != deliveryOf.end()) {
            exchange.answer(200, found->second);
        } else if (encodedTracks.contains(id)) {
            exchange.answer(200, Json::object({{"kind", "encoded"}}));
        } else {
            const auto expires = std::chrono::duration_cast<seconds>((clock.loop.wallNow() + signedFor).time_since_epoch()).count();
            exchange.answer(200, Json::object({
                {"kind", "original"}, {"url", "https://media.baander.app/original?exp=" + std::to_string(expires) + "&track=/" + id}}));
        }
    }
};

} // namespace baander::client::test
