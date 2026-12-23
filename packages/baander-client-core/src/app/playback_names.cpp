#include "baander/client/app/playback_names.h"

#include "baander/client/media/queue_navigation.h"

#include <cmath>
#include <functional>
#include <string>
#include <utility>

namespace baander::client {

namespace {

Json devicesOf(const PlaybackSessionClient &session)
{
    Json devices = Json::array();
    for (const PlaybackDestination &device : session.destinations()) {
        devices.append(Json::object({
            {"id", device.incarnationId},
            {"name", device.name},
            {"kind", device.kind},
            {"local", device.local},
            {"active", device.active},
            {"compatible", device.compatible},
        }));
    }
    return Json::object({
        {"connected", session.isConnected()},
        {"devices", std::move(devices)},
        {"remote", session.isRemote()},
        {"activeName", session.activeName()},
        {"transfer", session.transferState()},
        {"targetGone", session.transferTargetGone()},
        {"unconfirmed", session.isUnconfirmed()},
        {"overridable", session.isOverridable()},
        {"resumable", session.isResumable()},
        {"busy", session.isBusy()},
        {"message", session.message()},
        {"recovery", session.recoveryMessage()},
        {"recoveryRetryable", session.isRecoveryRetryable()},
    });
}

Json queueOf(const DevicePlayers &players)
{
    const QueueState &queue = players.queue.state();
    return Json::object({
        {"tracks", queue.tracks},
        {"index", queue.currentIndex},
        {"sourceId", queue.sourceId},
        {"name", queue.sourceTitle},
        {"shuffled", players.music.isShuffled()},
        {"repeat", repeatModeName(players.music.repeat())},
    });
}

template<class Track>
Json trackOf(const Track &track, std::string label)
{
    return Json::object({{"key", track.key}, {"label", std::move(label)}, {"language", track.language}});
}

Json openVideoOf(const PersonalPlayer &player, const PlaybackCoordinator &coordinator)
{
    const VideoSession &session = player.players().videoSession;
    const VideoPlayback &video = player.players().video;
    Json audio = Json::array();
    for (const AudioTrack &track : session.information().audioTracks) audio.append(trackOf(track, audioTrackLabel(track)));
    Json subtitles = Json::array();
    for (const SubtitleTrack &track : session.information().subtitleTracks) subtitles.append(trackOf(track, subtitleTrackLabel(track)));
    Json qualities = Json::array();
    for (const QualityChoice &choice : session.qualityOptions()) qualities.append(Json::object({{"key", choice.id}, {"label", choice.label}}));
    Json next;
    if (const auto &episode = session.nextEpisode()) {
        next = Json::object({{"title", episode->title}, {"seconds", std::chrono::ceil<seconds>(session.countdown()).count()}});
    }
    return Json::object({
        {"open", coordinator.isVideoOpen()},
        {"title", coordinator.videoTitle()},
        {"error", coordinator.videoError()},
        {"state", videoStateName(video.state())},
        {"waiting", video.waiting().has_value()},
        {"audioTracks", std::move(audio)},
        {"audioTrack", session.audioKey()},
        {"subtitleTracks", std::move(subtitles)},
        {"subtitleTrack", session.subtitleKey()},
        {"qualities", std::move(qualities)},
        {"quality", session.quality()},
        {"delivery", session.deliveryLabel()},
        {"canSkipIntro", session.canSkipIntro()},
        {"nextEpisode", std::move(next)},
        {"notice", session.notice()},
    });
}

Json partyOf(const PartyPlayback &party)
{
    Json held;
    if (const auto start = party.pendingStart()) {
        held = Json::object({{"title", start->title}, {"kind", start->kind}, {"addable", start->addable}});
    }
    return Json::object({{"mode", partyModeName(party.mode())}, {"playsHere", party.playsHere()}, {"heldStart", std::move(held)}});
}

/** Adds operations that answer at once, those that can refuse with the reason. */
struct Wishes
{
    Registry &names;

    void add(const char *name, std::function<void(const Json &)> wish) const
    {
        names.addAction(name, [wish = std::move(wish)](const NamedCall &call) -> NamedOutcome {
            wish(call.parameters);
            return NamedReply{};
        });
    }

    void add(const char *name, std::function<void()> wish) const
    {
        add(name, [wish = std::move(wish)](const Json &) { wish(); });
    }

    /** False when it cannot be done now. */
    void addRefusable(const char *name, const char *refusal, std::function<bool(const Json &)> wish) const
    {
        names.addAction(name, [refusal, wish = std::move(wish)](const NamedCall &call) -> NamedOutcome {
            if (wish(call.parameters)) return NamedReply{};
            return std::unexpected(failure("not_possible", refusal));
        });
    }
};

int indexOf(const Json &parameters, std::string_view name)
{
    return static_cast<int>(parameters[name].integer(-1));
}

void addControls(const Wishes &wishes, PersonalPlayer &player)
{
    NowPlaying &playing = player.nowPlaying();
    PlaybackSessionClient &session = player.session();
    MusicPlayback &music = player.players().music;
    wishes.add("playback.play", [&playing] { playing.play(); });
    wishes.add("playback.pause", [&playing] { playing.pause(); });
    wishes.add("playback.toggle", [&playing] { playing.togglePause(); });
    wishes.add("playback.next", [&playing] { playing.next(); });
    wishes.add("playback.previous", [&playing] { playing.previous(); });
    wishes.add("playback.seek", [&playing](const Json &given) { playing.seek(given["position"].number(std::nan(""))); });
    wishes.addRefusable("playback.setVolume", "The volume goes from 0 to 1.", [&playing](const Json &given) {
        const double volume = given["volume"].number(-1);
        if (volume < 0 || volume > 1) return false;
        playing.setVolume(volume);
        return true;
    });
    wishes.add("playback.moveTo", [&session](const Json &given) { session.transferTo(given["device"].string()); });
    wishes.add("playback.checkDevice", [&session] { session.checkDestination(); });
    wishes.add("queue.playAt", [&music](const Json &given) { music.playAt(indexOf(given, "index")); });
}

void addPlaying(const Wishes &wishes, PersonalPlayer &player)
{
    const DevicePlayers &players = player.players();
    PlaybackSessionClient &session = player.session();
    PlaybackCoordinator &coordinator = player.coordinator();
    wishes.add("playback.playHere", [&session] { session.playHere(); });
    wishes.add("playback.playHereAnyway", [&session] { session.playHereAnyway(); });
    wishes.add("playback.retryRecovery", [&session] { session.retryRecovery(); });

    constexpr const char *kNotNow = "The queue cannot be changed now.";
    MusicPlayback &music = players.music;
    // A start that another device or a party takes over leaves the queue of this device as it is.
    wishes.addRefusable("queue.start", "There is nothing to play.", [&queue = players.queue](const Json &given) {
        return queue.start(given["sourceId"].string(), given["name"].string(), given["tracks"].items(),
                           static_cast<int>(given["index"].integer()));
    });
    wishes.addRefusable("queue.add", kNotNow, [&music](const Json &given) {
        const Json::Array &tracks = given["tracks"].items();
        return given["next"].boolean() ? music.insertAfterCurrent(tracks) : music.addToQueue(tracks);
    });
    wishes.addRefusable("queue.remove", kNotNow, [&music](const Json &given) { return music.removeFromQueue(indexOf(given, "index")); });
    wishes.addRefusable("queue.move", kNotNow, [&music](const Json &given) { return music.moveInQueue(indexOf(given, "from"), indexOf(given, "to")); });
    wishes.add("queue.clear", [&music] { music.clearQueue(); });
    wishes.add("queue.toggleShuffle", [&music] { music.toggleShuffle(); });
    wishes.add("queue.toggleRepeat", [&music] { music.toggleRepeat(); });

    wishes.names.addAction("radio.play", [&radio = players.radio](const NamedCall &call) -> NamedOutcome {
        if (const auto started = radio.play(call.parameters["station"]); !started) return std::unexpected(failure("not_possible", started.error()));
        return NamedReply{};
    });
    wishes.add("radio.stop", [&radio = players.radio] { radio.stop(); });

    wishes.addRefusable("video.open", "The video to play is missing.", [&coordinator](const Json &given) {
        const std::string video = given["videoId"].string();
        if (video.empty()) return false;
        coordinator.playVideo(videoOf(video, given["titleKind"].string(), given["titleId"].string(), given["title"].string(), given["position"].number()));
        return true;
    });
    wishes.add("video.close", [&coordinator] { coordinator.leaveVideo(); });
    wishes.add("video.retry", [&coordinator] { coordinator.retryVideo(); });
    VideoSession &video = players.videoSession;
    constexpr const char *kNoTrack = "This video has no such track.";
    wishes.addRefusable("video.selectAudio", kNoTrack, [&video](const Json &given) { return video.selectAudio(given["key"].string()); });
    wishes.addRefusable("video.selectSubtitle", kNoTrack, [&video](const Json &given) { return video.selectSubtitle(given["key"].string()); });
    wishes.addRefusable("video.selectQuality", "This video has no such quality.", [&video](const Json &given) {
        return video.selectQuality(given["quality"].string(VideoSession::kAutomaticQuality));
    });
    wishes.add("video.skipIntro", [&video] { video.skipIntro(); });
    wishes.add("video.cancelCountdown", [&video] { video.cancelCountdown(); });
}

void addPartyPlaying(const Wishes &wishes, PartyPlayback &party)
{
    wishes.addRefusable("party.playHere", "There is no connection to the party now.", [&party](const Json &) { return party.playHere(); });
    wishes.addRefusable("party.resolveStart", "The choice is leave, add or cancel.", [&party](const Json &given) {
        const std::string choice = given["choice"].string();
        if (choice == "leave") party.resolvePendingStart(PartyStartChoice::Leave);
        else if (choice == "add") party.resolvePendingStart(PartyStartChoice::Add);
        else if (choice == "cancel") party.resolvePendingStart(PartyStartChoice::Cancel);
        else return false;
        return true;
    });
}

} // namespace

void addPlaybackNames(Registry &names, Loop &loop, PersonalPlayer &player)
{
    NowPlaying &playing = player.nowPlaying();
    PlaybackSessionClient &session = player.session();
    const DevicePlayers &players = player.players();
    names.addState("playback", loop, [&playing] { return toJson(playing.item()); }, playing.changed);
    names.addState("playback.position", loop, [&playing] { return Json::object({{"position", playing.position()}}); },
                   playing.positionChanged, playing.changed);
    names.addState("playback.devices", loop, [&session] { return devicesOf(session); }, session.changed);
    names.addState("queue", loop, [&players] { return queueOf(players); }, players.queue.changed, players.music.changed);
    const Wishes wishes{names};
    addControls(wishes, player);
    if (!player.plays()) return;

    PlaybackCoordinator &coordinator = player.coordinator();
    PartyPlayback &party = player.party();
    names.addState("video", loop, [&player, &coordinator] { return openVideoOf(player, coordinator); }, coordinator.changed,
                   players.video.changed, players.videoSession.changed);
    names.addState("party.playback", loop, [&party] { return partyOf(party); }, party.changed, party.pendingStartChanged);
    names.addState("party.messages", [&party](const NamedCall &, Registry::Report report) {
        return party.message.connect([report = std::move(report)](const std::string &text, PartyMessageKind kind) {
            report(NamedReply{.value = Json::object({{"text", text}, {"error", kind == PartyMessageKind::Error}})});
        });
    });
    addPlaying(wishes, player);
    addPartyPlaying(wishes, party);
}

} // namespace baander::client
