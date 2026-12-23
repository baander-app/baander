#include "baander/client/playback/playback_commands.h"

#include "baander/client/playback/video_title.h"

#include <algorithm>
#include <array>
#include <cmath>
#include <string_view>
#include <utility>

namespace baander::client {

namespace {

/** How long a start may take until the player plays. */
constexpr milliseconds kLongestSongStart{15'000};
constexpr milliseconds kLongestVideoStart{30'000};

constexpr const char *kMediaUnavailable = "media_unavailable";
constexpr const char *kPlaying = "playing";
constexpr const char *kPaused = "paused";
constexpr const char *kStopped = "stopped";
/** The player is on its way to another state. */
constexpr const char *kUnderWay = "unknown";

std::unexpected<std::string> refused(std::string reason = "unknown")
{
    return std::unexpected(std::move(reason));
}

double positionOf(const Json &payload)
{
    return std::max(0.0, payload["position"].number());
}

std::string songOf(const Json &payload)
{
    return payload["media"]["publicId"].string();
}

/** The session keeps an earlier queue when a song is loaded without one, so a queue without the song is only the song. */
std::vector<std::string> queueOf(const Json &payload)
{
    const std::string song = songOf(payload);
    std::vector<std::string> ids;
    for (const Json &id : payload["queue"].items()) ids.push_back(id.string());
    if (!std::ranges::contains(ids, song)) return {song};
    return ids;
}

/** The place of the song in its queue, which can hold it more than once. */
int indexOf(const Json &payload, const std::vector<std::string> &ids)
{
    const std::string song = songOf(payload);
    const std::int64_t index = payload["currentTrackIndex"].integer();
    if (index >= 0 && std::cmp_less(index, ids.size()) && ids[static_cast<std::size_t>(index)] == song) return static_cast<int>(index);
    return static_cast<int>(std::ranges::find(ids, song) - ids.begin());
}

std::string_view observedState(MusicState state)
{
    switch (state) {
    case MusicState::Playing: return kPlaying;
    case MusicState::Paused: return kPaused;
    case MusicState::Loading: return kUnderWay;
    case MusicState::Idle:
    case MusicState::Error: break;
    }
    return kStopped;
}

std::string_view observedState(VideoState state)
{
    switch (state) {
    case VideoState::Playing: return kPlaying;
    case VideoState::Paused:
    case VideoState::Ended: return kPaused;
    case VideoState::Loading:
    case VideoState::Negotiating: return kUnderWay;
    case VideoState::Idle:
    case VideoState::Error: break;
    }
    return kStopped;
}

} // namespace

Json videoMedia(const std::string &videoId, const std::string &titleKind, const std::string &titleId)
{
    static constexpr std::array<std::string_view, 3> kKinds{"movie", "episode", "extra"};
    Json media = Json::object({{"kind", "video"}, {"publicId", videoId}});
    if (std::ranges::contains(kKinds, titleKind) && !titleId.empty()) {
        media.set("viewing", Json::object({{"titleKind", titleKind}, {"titleId", titleId}}));
    }
    return media;
}

PlaybackCommands::PlaybackCommands(Loop &loop, const DevicePlayers &players)
    : loop_(loop)
    , players_(players)
    , longest_(loop, [this] { finish(refused()); })
{
    scope_.connect(players_.music.changed, [this](const MusicChange &change) {
        if (change.state || change.paused) check();
    });
    scope_.connect(players_.video.changed, [this](const VideoChange &change) {
        if (change.state || change.paused) check();
    });
    scope_.connect(players_.videoSession.changed, [this](const VideoSessionChange &change) {
        if (change.state) check();
    });
}

// What the players hold

PlaybackCommands::Kind PlaybackCommands::loadedKind() const
{
    if (!local_) return started_;
    // The session asks the server before the player starts.
    const bool opens = players_.videoSession.state() == VideoSession::State::Loading;
    if (opens || players_.video.state() != VideoState::Idle) {
        const bool onlyHere = !players_.videoSession.request().localFile.empty()
                              || (!opens && (players_.video.isPresentation() || players_.video.request().discTitle));
        return onlyHere ? Kind::Nothing : Kind::Video;
    }
    return players_.music.state() != MusicState::Idle && !players_.music.radio() ? Kind::Song : Kind::Nothing;
}

double PlaybackCommands::volume() const
{
    return loadedKind() == Kind::Video ? players_.video.volume() : players_.music.volume();
}

PlaybackObservation PlaybackCommands::observe()
{
    const Kind kind = loadedKind();
    PlaybackObservation seen{.state = kStopped, .position = 0, .volume = volume()};
    if (kind == Kind::Song) {
        seen.state = observedState(players_.music.state());
        seen.position = std::max(0.0, players_.music.position());
    } else if (kind == Kind::Video) {
        const bool opens = local_ && players_.videoSession.state() == VideoSession::State::Loading;
        seen.state = opens ? kUnderWay : observedState(players_.video.state());
        seen.position = std::max(0.0, players_.video.position());
    }
    return seen;
}

Json PlaybackCommands::heldVideo() const
{
    const VideoSession &session = players_.videoSession;
    const VideoRequest &title = session.request();
    const bool opens = session.state() == VideoSession::State::Loading;
    Json media = videoMedia(opens ? title.videoId : players_.video.request().videoId, title.titleKind, title.titleId);
    media.set("selectedSubtitleKey", session.subtitleKey().empty() ? "off" : session.subtitleKey());
    media.set("subtitleOffsetMs", players_.video.request().subtitleOffsetMs);
    return media;
}

PlaybackContent PlaybackCommands::content()
{
    PlaybackContent held;
    if (!local_) return held;
    const VideoState video = players_.video.state();
    const MusicState music = players_.music.state();
    const Kind kind = loadedKind();
    held.busy = (kind == Kind::Video && video != VideoState::Error) || (video != VideoState::Idle && video != VideoState::Error)
                || (music != MusicState::Idle && music != MusicState::Error);
    if (kind == Kind::Video) {
        held.media = heldVideo();
        held.loaded = held.busy;
        return held;
    }
    if (held.busy && kind == Kind::Nothing) return held;
    const bool loaded = kind == Kind::Song && players_.music.currentIndex() >= 0;
    const QueueState &queue = players_.queue.state();
    const int index = loaded ? players_.music.currentIndex() : queue.currentIndex;
    if (index < 0 || std::cmp_greater_equal(index, queue.tracks.size())) return held;
    for (const Json &track : queue.tracks) held.queue.push_back(track["publicId"].string());
    held.media = Json::object({{"kind", "song"}, {"publicId", held.queue[static_cast<std::size_t>(index)]}});
    held.index = index;
    held.loaded = loaded && held.busy;
    return held;
}

// A start, from the command until the player plays

void PlaybackCommands::begin(Kind kind, bool paused, Done done)
{
    supersede();
    started_ = kind;
    start_ = {.kind = kind, .wanted = paused ? kPaused : kPlaying, .done = std::move(done)};
}

void PlaybackCommands::supersede()
{
    starting_.restart();
    longest_.stop();
    if (!start_) return;
    scope_.post(loop_, [done = std::move(start_->done)] { done(refused()); });
    start_.reset();
}

void PlaybackCommands::finish(const PlaybackOutcome &outcome)
{
    if (!start_) return;
    starting_.restart();
    longest_.stop();
    const Done done = std::move(start_->done);
    start_.reset();
    done(outcome);
}

void PlaybackCommands::await(milliseconds longest)
{
    if (!start_) return;
    longest_.start(longest);
    check();
}

void PlaybackCommands::check()
{
    if (!start_ || !longest_.isActive()) return;
    if (const PlaybackObservation seen = observe(); seen.state == start_->wanted) return finish(seen);
    if (start_->kind == Kind::Song) {
        if (players_.music.state() == MusicState::Error) finish(refused(normalizedRejectionReason(players_.music.errorReason())));
    } else if (players_.video.state() == VideoState::Error) {
        finish(refused(normalizedRejectionReason(players_.video.errorReason())));
    } else if (players_.videoSession.state() == VideoSession::State::Failed) {
        finish(refused());
    }
}

// The steps of a transfer

void PlaybackCommands::prepare(const PlaybackCommand &command, Done done)
{
    const Json &media = command.payload["media"];
    if (media.isNull()) {
        PlaybackObservation nothing = observe();
        nothing.state = kStopped;
        nothing.position = positionOf(command.payload);
        return done(nothing);
    }
    const std::string kind = media["kind"].string();
    if ((kind != "song" && kind != "video") || media["publicId"].string().empty()) return done(refused(kMediaUnavailable));
    if (!local_) {
        if (started_ != Kind::Nothing) return done(observe());
        return done(PlaybackObservation{.state = kStopped, .position = positionOf(command.payload), .volume = {}});
    }
    // What plays here goes on until the start, so nothing is stopped for a transfer that fails.
    if (kind == "video") return done(observe());
    resolveQueue(command.payload, [this, done = std::move(done)](const std::expected<void, std::string> &resolved) {
        done(resolved ? PlaybackOutcome(observe()) : refused(resolved.error()));
    });
}

void PlaybackCommands::quiesce(Done done)
{
    if (!local_) return stop(std::move(done));
    const PlaybackAuthority::Driver driver(players_.authority);
    supersede();
    const Kind kind = loadedKind();
    if (kind == Kind::Song) players_.music.pause();
    else if (kind == Kind::Video) players_.video.pause();
    done(observe());
}

void PlaybackCommands::stop(Done done)
{
    const PlaybackObservation halted = halt();
    auto tell = scope_.callback([this] { stopped(); });
    done(halted);
    tell();
}

PlaybackObservation PlaybackCommands::halt()
{
    const PlaybackAuthority::Driver driver(players_.authority);
    PlaybackObservation left = observe();
    left.state = kStopped;
    supersede();
    players_.music.stop();
    players_.videoSession.close();
    if (!local_) players_.queue.clear();
    started_ = Kind::Nothing;
    return left;
}

void PlaybackCommands::silenceLostPlayback()
{
    if (local_) return stop([](const PlaybackOutcome &) {});
    if (observe().state != kPlaying) return;
    if (started_ == Kind::Song) players_.music.stop();
    else players_.videoSession.close();
}

// Commands

void PlaybackCommands::execute(const PlaybackCommand &command, Done done)
{
    const PlaybackAuthority::Driver driver(players_.authority);
    const std::string &type = command.type;
    const Json &payload = command.payload;
    if (type == "observe") return done(observe());
    if (type == "stop") return stop(std::move(done));
    if (type == "play") return play(payload, std::move(done));
    if (type == "volume") return setVolume(payload["volume"], done);
    if (type == "subtitle") return selectSubtitle(payload, done);
    if (type == "queue") return applyQueue(payload, std::move(done));
    if (type == "start" || type == "load" || type == "advance") return start(payload, std::move(done));

    const Kind kind = loadedKind();
    if (type == "pause") {
        if (kind == Kind::Song) players_.music.pause();
        else if (kind == Kind::Video) players_.video.pause();
        const PlaybackObservation seen = observe();
        return done(seen.state == kPaused ? PlaybackOutcome(seen) : refused());
    }
    if (type == "seek") {
        const double position = positionOf(payload);
        if (kind == Kind::Song) players_.music.seek(position);
        else if (kind == Kind::Video) players_.video.seek(position);
        PlaybackObservation seen = observe();
        // The player reports the position only when it has reached it.
        seen.position = position;
        return done(seen);
    }
    done(refused());
}

void PlaybackCommands::play(const Json &payload, Done done)
{
    const Kind kind = loadedKind();
    if (kind == Kind::Nothing) {
        // It was stopped here since, so there is nothing to resume.
        if (local_ && !payload["media"]["kind"].string().empty()) return startMedia(payload, false, std::move(done));
        return done(refused());
    }
    begin(kind, false, std::move(done));
    if (kind == Kind::Video) {
        if (players_.video.state() == VideoState::Paused) players_.video.resume();
    } else if (players_.music.state() == MusicState::Paused) {
        players_.music.resume();
    } else if (players_.music.state() == MusicState::Idle) {
        players_.music.play();
    }
    await(kLongestSongStart);
}

void PlaybackCommands::start(const Json &payload, Done done)
{
    const std::string wanted = payload["desiredState"].string(kPlaying);
    if (payload["media"].isObject()) {
        if (wanted != kStopped) return startMedia(payload, wanted == kPaused, std::move(done));
        PlaybackObservation halted = halt();
        halted.position = positionOf(payload);
        return done(halted);
    }
    if (!payload["desiredState"].isString() || wanted == kPlaying) return done(refused());
    PlaybackObservation nothing = observe();
    nothing.state = wanted;
    nothing.position = payload["position"].number();
    done(nothing);
}

void PlaybackCommands::startMedia(const Json &payload, bool paused, Done done)
{
    const std::string kind = payload["media"]["kind"].string();
    if ((kind != "song" && kind != "video") || payload["media"]["publicId"].string().empty()) return done(refused(kMediaUnavailable));
    begin(kind == "song" ? Kind::Song : Kind::Video, paused, std::move(done));
    if (kind == "song") startSong(payload);
    else startVideo(payload);
}

void PlaybackCommands::startSong(const Json &payload)
{
    if (!local_) {
        const std::vector<std::string> ids = queueOf(payload);
        return playSong(payload, tracksFor(ids), indexOf(payload, ids));
    }
    resolveQueue(payload, starting_.callback([this, payload](const std::expected<void, std::string> &resolved) {
        if (!resolved) return finish(refused(resolved.error()));
        const std::vector<std::string> ids = queueOf(payload);
        playSong(payload, players_.songs.tracks(ids), indexOf(payload, ids));
    }));
}

void PlaybackCommands::playSong(const Json &payload, Json::Array tracks, int index)
{
    const PlaybackAuthority::Driver driver(players_.authority);
    const bool paused = start_->wanted == kPaused;
    players_.videoSession.close();
    musicStarted();
    players_.music.startQueue(std::move(tracks), index, positionOf(payload), paused);
    await(kLongestSongStart);
}

void PlaybackCommands::startVideo(const Json &payload)
{
    players_.music.stop();
    if (!local_) {
        players_.queue.clear();
        return openVideo(payload, payload["title"].string());
    }
    readVideoTitle(loop_, api_, payload["media"], starting_.callback([this, payload](const VideoTitle &title) {
        openVideo(payload, title.name.empty() ? "Video" : title.name);
    }));
}

void PlaybackCommands::openVideo(const Json &payload, const std::string &title)
{
    const Json &media = payload["media"];
    const Json &viewing = media["viewing"];
    VideoRequest request = videoOf(media["publicId"].string(), viewing["titleKind"].string(), viewing["titleId"].string(), title, positionOf(payload));
    request.sourceGeneration = payload["sourceGeneration"].string();
    request.requestId = payload["requestId"].string();
    request.discTitle = payload["discTitle"].boolean();
    request.startPaused = start_->wanted == kPaused;
    request.subtitle.key = media["selectedSubtitleKey"].string();
    request.subtitle.revision = media["selectedSubtitleRevision"].string();
    request.subtitleOffsetMs = static_cast<int>(media["subtitleOffsetMs"].integer());
    request.subtitleRendererSupported = payload["subtitleRendererSupported"].boolean(true);
    request.party = media["party"].string();
    videoStarted(title);
    players_.videoSession.open(std::move(request));
    await(kLongestVideoStart);
}

void PlaybackCommands::selectSubtitle(const Json &payload, const Done &done)
{
    const Json &media = payload["media"];
    const std::string key = media["selectedSubtitleKey"].string();
    VideoSession &session = players_.videoSession;
    const std::string chosen = key == "off" ? std::string() : key;
    if (key.empty() || (chosen != session.subtitleKey() && !session.selectSubtitle(chosen, payload["persistSubtitlePreference"].boolean(true)))) {
        return done(refused());
    }
    // The server leaves the offset out at zero.
    session.setSubtitleOffset(static_cast<int>(media["subtitleOffsetMs"].integer()));
    done(observe());
}

void PlaybackCommands::setVolume(const Json &volume, const Done &done)
{
    const double asked = volume.number(-1);
    if (asked < 0 || asked > 1) return done(refused());
    players_.music.setVolume(asked);
    players_.video.setVolume(asked);
    done(observe());
}

// The queue

void PlaybackCommands::applyQueue(const Json &payload, Done done)
{
    const Json &queue = payload["queue"];
    const std::int64_t index = payload["currentTrackIndex"].integer(-1);
    std::vector<std::string> ids;
    for (const Json &id : queue.items()) ids.push_back(id.string());
    const bool isPlace = index >= 0 && (ids.empty() ? index == 0 : std::cmp_less(index, ids.size()));
    if (!queue.isArray() || !isPlace || std::ranges::contains(ids, std::string())) return done(refused());
    whenKnown(ids, [this, ids, index, done = std::move(done)](bool known) {
        if (!known) return done(refused());
        const PlaybackAuthority::Driver driver(players_.authority);
        const bool applied = players_.music.editQueue(tracksFor(ids), static_cast<int>(index));
        done(applied ? PlaybackOutcome(observe()) : refused());
    });
}

void PlaybackCommands::resolveQueue(const Json &payload, std::function<void(const std::expected<void, std::string> &)> done)
{
    players_.songs.remember(players_.queue.state().tracks);
    whenKnown(queueOf(payload), [this, song = songOf(payload), done = std::move(done)](bool known) {
        if (!known) return done(refused());
        if (!players_.songs.tracks({song}).front()["available"].boolean(true)) return done(refused(kMediaUnavailable));
        done({});
    });
}

void PlaybackCommands::whenKnown(const std::vector<std::string> &ids, std::function<void(bool)> then)
{
    const auto isKnown = [this](const std::string &id) { return id.empty() || players_.songs.isKnown(id); };
    if (!local_ || std::ranges::all_of(ids, isKnown)) return then(true);
    players_.songs.resolve(ids, scope_.callback(std::move(then)));
}

Json::Array PlaybackCommands::tracksFor(const std::vector<std::string> &ids) const
{
    const Json::Array &queued = players_.queue.state().tracks;
    if (local_) {
        players_.songs.remember(queued);
        return players_.songs.tracks(ids);
    }
    Json::Array tracks;
    for (const std::string &id : ids) {
        const auto known = std::ranges::find_if(queued, [&](const Json &track) { return track["publicId"].string() == id; });
        if (known != queued.end()) {
            tracks.push_back(*known);
            continue;
        }
        tracks.push_back(Json::object({
            {"kind", "song"}, {"publicId", id}, {"title", id}, {"artistName", ""}, {"albumName", ""}, {"subtitle", ""}, {"available", true}}));
    }
    return tracks;
}

} // namespace baander::client
