#include "baander/client/app/playback_names.h"

#include "baander/client/library/music.h"
#include "baander/client/media/queue_navigation.h"

#include <algorithm>
#include <cmath>
#include <expected>
#include <functional>
#include <optional>
#include <set>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

constexpr const char *kNothingToPlay = "There is nothing to play.";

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
            {"plays", Json::Array(device.plays.begin(), device.plays.end())},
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
        {"failures", session.failures()},
        {"recovery", session.recoveryMessage()},
        {"recoveryRetryable", session.isRecoveryRetryable()},
        {"awaitsSpoken", session.awaitsSpoken()},
    });
}

Json queueOf(const DevicePlayers &players, const NowPlaying &playing)
{
    const QueueState &queue = players.queue.state();
    return Json::object({
        {"tracks", queue.tracks},
        {"index", queue.currentIndex},
        {"sourceId", queue.sourceId},
        {"name", queue.sourceTitle},
        {"shuffled", players.music.isShuffled()},
        {"repeat", repeatModeName(players.music.repeat())},
        {"canUndoClear", playing.canUndoClear()},
    });
}

template<class Track>
Json trackOf(const Track &track, std::string label)
{
    return Json::object({{"key", track.key}, {"label", std::move(label)}, {"language", track.language}});
}

Json openVideoOf(const DevicePlayers &players, const PlaybackCoordinator &coordinator)
{
    const VideoSession &session = players.videoSession;
    const VideoPlayback &video = players.video;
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
    const VideoRequest shown = coordinator.isVideoOpen() ? session.request() : VideoRequest{};
    return Json::object({
        {"open", coordinator.isVideoOpen()},
        {"videoId", shown.videoId},
        {"titleKind", shown.titleKind},
        {"titleId", shown.titleId},
        {"title", coordinator.videoTitle()},
        {"error", coordinator.videoError()},
        {"state", videoStateName(video.state())},
        {"waiting", video.waiting().has_value()},
        {"reconnecting", video.isReconnecting()},
        {"bufferedUntil", std::floor(video.bufferedUntil())},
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
        {"question", session.question()},
    });
}

Json gettingOf(const std::optional<AwaitedEpisode> &episode)
{
    if (!episode) return {};
    return Json::object({
        {"item", episode->publicId},
        {"title", episode->title},
        {"show", episode->show},
        {"coverUrl", episode->coverUrl},
        {"percent", episode->percent},
        {"failed", episode->hasFailed()},
        {"message", episode->message()},
        {"text", episode->text()},
    });
}

Json spokenOf(const SpokenControls &spoken)
{
    Json chapters = Json::array();
    if (const SpokenItem *item = spoken.item()) {
        for (int index = 0; std::cmp_less(index, item->chapters.size()); ++index) {
            const SpokenItem::Span chapter = item->chapter(index);
            chapters.append(Json::object({{"name", chapter.name}, {"start", chapter.start}, {"length", chapter.length()}}));
        }
    }
    Json sleep;
    if (const auto &timer = spoken.sleepTimer()) {
        sleep = Json::object({{"minutes", timer->minutes}, {"minutesLeft", timer->minutes ? Json(timer->minutesLeft) : Json()}});
    }
    return Json::object({
        {"open", spoken.item() != nullptr},
        {"chapters", std::move(chapters)},
        {"rate", spoken.rate()},
        {"slowest", kSlowestSpeech},
        {"fastest", kFastestSpeech},
        {"skipBack", kSkipBackSeconds},
        {"skipForward", kSkipForwardSeconds},
        {"sleep", std::move(sleep)},
        {"sleepMinutes", Json::Array(SpokenControls::kSleepMinutes.begin(), SpokenControls::kSleepMinutes.end())},
        {"canReturnToMusic", spoken.canReturnToMusic()},
        {"getting", gettingOf(spoken.getting())},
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

/** What `queue.start` is given. False when there is nothing to play. */
bool startQueue(PlaybackQueue &queue, const Json &given)
{
    return queue.start(given["sourceId"].string(), given["name"].string(), given["tracks"].items(), static_cast<int>(given["index"].integer()));
}

/** What `video.open` is given. */
std::optional<VideoRequest> videoFrom(const Json &given)
{
    const std::string video = given["videoId"].string();
    if (video.empty()) return std::nullopt;
    return videoOf(video, given["titleKind"].string(), given["titleId"].string(), given["title"].string(), given["position"].number());
}

/** The start of what either of them is given, for another device. */
std::optional<PlaybackIntent> startOf(const Json &given)
{
    PlaybackIntent start;
    start.action = PlaybackIntent::Action::Load;
    if (const auto video = videoFrom(given)) {
        start.media = videoMedia(video->videoId, video->titleKind, video->titleId);
        start.value = video->startPosition;
        return start;
    }
    start.tracks = given["tracks"].items();
    if (start.tracks.empty()) return std::nullopt;
    start.index = std::clamp(static_cast<int>(given["index"].integer()), 0, static_cast<int>(start.tracks.size()) - 1);
    start.media = Json::object({{"kind", "song"}, {"publicId", start.tracks[static_cast<std::size_t>(start.index)]["publicId"]}});
    return start;
}

int indexOf(const Json &parameters, std::string_view name)
{
    return static_cast<int>(parameters[name].integer(-1));
}

void addControls(const Wishes &wishes, DevicePlayer &player)
{
    NowPlaying &playing = player.nowPlaying();
    MusicPlayback &music = player.players().music;
    wishes.add("playback.play", [&playing] { playing.play(); });
    wishes.add("playback.pause", [&playing] { playing.pause(); });
    wishes.add("playback.toggle", [&playing] { playing.togglePause(); });
    wishes.add("playback.next", [&playing] { playing.next(); });
    wishes.add("playback.previous", [&playing] { playing.previous(); });
    wishes.add("playback.seek", [&playing](const Json &given) { playing.seek(given["position"].number(std::nan(""))); });
    wishes.add("playback.seekBy", [&playing](const Json &given) { playing.seekBy(given["seconds"].number(std::nan(""))); });
    wishes.add("playback.seekControls", [&playing](const Json &given) { playing.seekControls(given["position"].number(std::nan(""))); });
    wishes.addRefusable("playback.setVolume", "The volume goes from 0 to 1.", [&playing](const Json &given) {
        const double volume = given["volume"].number(-1);
        if (volume < 0 || volume > 1) return false;
        playing.setVolume(volume);
        return true;
    });
    wishes.add("queue.playAt", [&music](const Json &given) { music.playAt(indexOf(given, "index")); });
}

void addMusic(const Wishes &wishes, const DevicePlayers &players, NowPlaying &playing)
{
    constexpr const char *kNotNow = "The queue cannot be changed now.";
    MusicPlayback &music = players.music;
    // A start that another device or a party takes over leaves the queue of this device as it is.
    wishes.addRefusable("queue.start", kNothingToPlay, [&queue = players.queue](const Json &given) { return startQueue(queue, given); });
    wishes.names.addAction("queue.add", [&music](const NamedCall &call) -> NamedOutcome {
        const Json::Array &tracks = call.parameters["tracks"].items();
        std::size_t wanted = tracks.size();
        std::optional<int> added;
        if (call.parameters["next"].boolean()) {
            if (music.insertAfterCurrent(tracks)) added = static_cast<int>(wanted);
        } else {
            // The end of the queue takes each song once.
            std::set<std::string> songs;
            for (const Json &track : tracks) songs.insert(track["publicId"].string());
            wanted = songs.size();
            added = music.addToQueue(tracks);
        }
        if (!added) return std::unexpected(failure("not_possible", kNotNow));
        return NamedReply{.value = Json::object({{"message", addedText(static_cast<std::size_t>(*added), wanted, "the queue")}})};
    });
    wishes.addRefusable("queue.remove", kNotNow, [&music](const Json &given) { return music.removeFromQueue(indexOf(given, "index")); });
    wishes.addRefusable("queue.move", kNotNow, [&music](const Json &given) { return music.moveInQueue(indexOf(given, "from"), indexOf(given, "to")); });
    wishes.add("queue.clear", [&playing] { playing.clearQueue(); });
    wishes.addRefusable("queue.undoClear", "There is no cleared queue to put back.", [&playing](const Json &) { return playing.undoClearQueue(); });
    wishes.add("queue.toggleShuffle", [&music] { music.toggleShuffle(); });
    wishes.add("queue.toggleRepeat", [&music] { music.toggleRepeat(); });

    wishes.names.addAction("radio.play", [&radio = players.radio](const NamedCall &call) -> NamedOutcome {
        if (const auto started = radio.play(call.parameters["station"]); !started) return std::unexpected(failure("not_possible", started.error()));
        return NamedReply{};
    });
    wishes.add("radio.stop", [&radio = players.radio] { radio.stop(); });
}

/** Does what a listener can do with the book or the episode that is open here or on another device. */
void addSpoken(const Wishes &wishes, Loop &loop, NowPlaying &playing, PlaybackQueue &queue, bool plays)
{
    SpokenControls &spoken = playing.spoken();
    wishes.names.addState("spoken", loop, [&spoken] { return spokenOf(spoken); }, spoken.changed, queue.changed, playing.changed);
    const auto addStart = [&names = wishes.names](const char *name, auto start) {
        names.addOperation(name, [start](const NamedCall &call, Registry::Report report) {
            const std::string item = call.parameters["item"].string();
            if (item.empty()) {
                report(std::unexpected(failure("not_possible", kNothingToPlay)));
                return Connection();
            }
            start(call.parameters, item, [report](const std::expected<void, Failure> &started) {
                if (started) report(NamedReply{});
                else report(std::unexpected(withFallback(started.error(), "Playback could not be started.")));
            });
            return Connection();
        });
    };
    if (plays) {
        addStart("spoken.start", [&spoken](const Json &given, const std::string &item, SpokenControls::Done done) {
            spoken.start(item, given["position"].maybeNumber(), std::move(done));
        });
    }
    addStart("spoken.startOn", [&spoken](const Json &given, const std::string &item, SpokenControls::Done done) {
        spoken.startOn(given["device"].string(), item, given["position"].maybeNumber(), std::move(done));
    });
    wishes.add("spoken.skipBack", [&spoken] { spoken.skipBack(); });
    wishes.add("spoken.skipForward", [&spoken] { spoken.skipForward(); });
    wishes.add("spoken.playChapter", [&spoken](const Json &given) { spoken.playChapter(indexOf(given, "chapter")); });
    wishes.addRefusable("spoken.setRate", "The speed goes from 0.5 to 3.", [&spoken](const Json &given) {
        const double rate = given["rate"].number();
        if (rate < kSlowestSpeech || rate > kFastestSpeech) return false;
        spoken.setRate(rate);
        return true;
    });
    wishes.add("spoken.followShow", [&spoken](const Json &given) { spoken.followShow(given["show"].string()); });
    wishes.addRefusable("spoken.sleepAfter", "This time is not one of the choices.", [&spoken](const Json &given) {
        const int minutes = indexOf(given, "minutes");
        if (!std::ranges::contains(SpokenControls::kSleepMinutes, minutes)) return false;
        spoken.sleepAfter(minutes);
        return true;
    });
    wishes.add("spoken.sleepAtChapterEnd", [&spoken] { spoken.sleepAtChapterEnd(); });
    wishes.add("spoken.stayAwake", [&spoken] { spoken.stayAwake(); });
    wishes.add("spoken.returnToMusic", [&spoken] { spoken.returnToMusic(); });
    wishes.add("spoken.stopGetting", [&spoken] { spoken.stopGetting(); });
    wishes.addRefusable("podcasts.tryAgain", "No episode waits for another try.", [&spoken](const Json &) { return spoken.tryAgain(); });
}

void addVideo(const Wishes &wishes, DevicePlayer &player, const VideoDoor &door)
{
    PlaybackCoordinator &coordinator = player.coordinator();
    wishes.addRefusable("video.open", "The video to play is missing.", [open = door.open](const Json &given) {
        const auto video = videoFrom(given);
        if (video) open(*video);
        return video.has_value();
    });
    wishes.names.addAction("video.close", [close = door.close](const NamedCall &) -> NamedOutcome {
        if (const auto refused = close()) return std::unexpected(*refused);
        return NamedReply{};
    });
    wishes.add("video.retry", [&coordinator] { coordinator.retryVideo(); });
    VideoSession &video = player.players().videoSession;
    constexpr const char *kNoTrack = "This video has no such track.";
    wishes.addRefusable("video.selectAudio", kNoTrack, [&video](const Json &given) { return video.selectAudio(given["key"].string()); });
    wishes.addRefusable("video.selectSubtitle", kNoTrack, [&video](const Json &given) { return video.selectSubtitle(given["key"].string()); });
    wishes.addRefusable("video.selectQuality", "This video has no such quality.", [&video](const Json &given) {
        return video.selectQuality(given["quality"].string(VideoSession::kAutomaticQuality));
    });
    wishes.addRefusable("video.playAnyway", "This video does not wait for an answer.", [&video](const Json &) { return video.playAnyway(); });
    wishes.add("video.skipIntro", [&video] { video.skipIntro(); });
    wishes.add("video.cancelCountdown", [&video] { video.cancelCountdown(); });
}

void addSession(const Wishes &wishes, Loop &loop, DevicePlayer &player)
{
    PlaybackSessionClient &session = player.session();
    wishes.names.addState("playback.devices", loop, [&session] { return devicesOf(session); }, session.changed);
    wishes.add("playback.moveTo", [&session](const Json &given) { session.transferTo(given["device"].string()); });
    wishes.addRefusable("playback.startOn", kNothingToPlay, [&session, &player](const Json &given) {
        const auto start = startOf(given);
        const std::string device = given["device"].string();
        if (!start) return false;
        if (!player.plays() || !session.isThisDevice(device)) {
            session.startOn(device, *start);
            return true;
        }
        session.startHere([&] {
            if (const auto video = videoFrom(given)) player.coordinator().playVideo(*video);
            else startQueue(player.players().queue, given);
        });
        return true;
    });
    wishes.add("playback.checkDevice", [&session] { session.checkDestination(); });
    if (!player.plays()) return;
    wishes.add("playback.playHere", [&session] { session.playHere(); });
    wishes.add("playback.playHereAnyway", [&session] { session.playHereAnyway(); });
    wishes.add("playback.retryRecovery", [&session] { session.retryRecovery(); });
}

void addQualityLimit(const Wishes &wishes, Loop &loop, QualityLimit &limit)
{
    wishes.names.addState("playback.qualityLimit", loop, [&limit] { return toJson(limit); }, limit.changed);
    wishes.addRefusable("playback.setQualityLimit", "This limit is not one of the choices.", [&limit](const Json &given) { return limit.choose(given); });
}

void addPartyPlaying(const Wishes &wishes, Loop &loop, PartyPlayback &party)
{
    wishes.names.addState("party.playback", loop, [&party] { return partyOf(party); }, party.changed, party.pendingStartChanged);
    wishes.names.addState("party.messages", [&party](const NamedCall &, Registry::Report report) {
        return party.message.connect([report = std::move(report)](const std::string &text, PartyMessageKind kind) {
            report(NamedReply{.value = Json::object({{"text", text}, {"error", kind == PartyMessageKind::Error}})});
        });
    });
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

void addPlayingStates(Registry &names, Loop &loop, DevicePlayer &player)
{
    NowPlaying &playing = player.nowPlaying();
    PlaybackCoordinator &coordinator = player.coordinator();
    const DevicePlayers &players = player.players();
    names.addState("playback", loop, [&playing] { return toJson(playing.item()); }, playing.changed);
    names.addState("playback.position", loop, [&playing] { return Json::object({{"position", playing.position()}}); },
                   playing.positionChanged, playing.changed);
    // The system counts the time on by itself, and hears of it where that would be wrong.
    names.addState("playback.controls", loop, [&playing] { return toJson(playing.controlsItem()).set("position", playing.controlsPosition()); },
                   playing.changed, playing.jumped);
    names.addState("queue", loop, [&players, &playing] { return queueOf(players, playing); }, players.queue.changed,
                   players.music.changed, playing.changed);
    if (!player.plays()) return;
    names.addState("playback.unavailableSettings", loop, [&players] {
        const std::vector<std::string> unavailable = players.music.unavailableSettings();
        return Json::object({{"settings", Json::Array(unavailable.begin(), unavailable.end())}});
    });
    names.addState("video", loop, [&players, &coordinator] { return openVideoOf(players, coordinator); }, coordinator.changed,
                   players.video.changed, players.videoSession.changed);
}

void addPlayingOperations(Registry &names, DevicePlayer &player, const VideoDoor &door)
{
    const Wishes wishes{names};
    addControls(wishes, player);
    if (!player.plays()) return;
    addMusic(wishes, player.players(), player.nowPlaying());
    addVideo(wishes, player, door);
}

void addSpokenNames(Registry &names, Loop &loop, NowPlaying &playing, const DevicePlayers &players)
{
    addSpoken({names}, loop, playing, players.queue, true);
}

void addPlaybackNames(Registry &names, Loop &loop, DevicePlayer &player)
{
    PlaybackCoordinator &coordinator = player.coordinator();
    addPlayingStates(names, loop, player);
    addPlayingOperations(names, player, {
        .open = [&coordinator](const VideoRequest &video) { coordinator.playVideo(video); },
        .close = [&coordinator]() -> std::optional<Failure> {
            coordinator.leaveVideo();
            return std::nullopt;
        },
    });
    const Wishes wishes{names};
    addSession(wishes, loop, player);
    addSpoken(wishes, loop, player.nowPlaying(), player.players().queue, player.plays());
    if (player.plays()) addPartyPlaying(wishes, loop, player.party());
    if (QualityLimit *const limit = player.qualityLimit()) addQualityLimit(wishes, loop, *limit);
}

} // namespace baander::client
