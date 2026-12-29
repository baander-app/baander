#include "baander/client/party/party_playback.h"

#include "baander/client/base/url.h"
#include "baander/client/party/reasons.h"
#include "baander/client/party/standing.h"

#include <algorithm>
#include <chrono>
#include <cmath>
#include <limits>
#include <utility>

namespace baander::client {

namespace {

constexpr milliseconds kSyncInterval{250};
constexpr milliseconds kReportInterval{2'000};
constexpr milliseconds kLoadRetry{5'000};

/** A drift up to this many seconds is left alone. */
constexpr double kTolerance = 0.1;
/** A drift beyond these is closed with a seek. */
constexpr double kSongSeekBoundary = 0.65;
constexpr double kVideoSeekBoundary = 0.75;
/** How much the speed changes to close a smaller one. */
constexpr double kSongNudge = 0.03;
constexpr double kVideoNudge = 0.05;
/** How long a seek is assumed to take before one has been measured, in seconds. */
constexpr double kFirstSeekLead = 0.25;
/** A seek that takes longer has stalled, and the next one is not expected to. */
constexpr double kLongestSeekLead = 3;
/** The file can be a little shorter than the item says. */
constexpr double kEndTolerance = 0.1;

constexpr std::string_view kNoStreamFree = "party_no_stream_free";
constexpr const char *kNotLoaded = "This party item could not be loaded here.";
constexpr const char *kMayNotSkip = "Only the host can skip while shared control is off.";

double secondsOf(milliseconds time)
{
    return std::chrono::duration<double>(time).count();
}

bool isPlaying(const Json &party)
{
    return party["playbackState"].string() == "playing";
}

PartyMediaKind mediaKind(const Json &party)
{
    return party["kind"].string() == "jam" ? PartyMediaKind::Song : PartyMediaKind::Video;
}

std::string_view kindName(PartyMediaKind kind)
{
    return kind == PartyMediaKind::Song ? "song" : "video";
}

} // namespace

std::optional<double> partySpeed(PartyMediaKind kind, double drift)
{
    const bool song = kind == PartyMediaKind::Song;
    const double distance = std::abs(drift);
    if (distance <= kTolerance) return 1;
    if (distance > (song ? kSongSeekBoundary : kVideoSeekBoundary)) return std::nullopt;
    const double nudge = song ? kSongNudge : kVideoNudge;
    return drift > 0 ? 1 - nudge : 1 + nudge;
}

std::string_view partyModeName(PartyMode mode)
{
    switch (mode) {
    case PartyMode::Idle: return "idle";
    case PartyMode::Standby: return "standby";
    case PartyMode::Elsewhere: return "elsewhere";
    case PartyMode::Following: return "following";
    case PartyMode::SteppedOut: return "stepped-out";
    }
    return "idle";
}

PartyPlayback::PartyPlayback(Loop &loop, PartyClient &client, PartyPlayer &player, PlaybackAuthority &authority, std::string device)
    : loop_(loop)
    , client_(client)
    , player_(player)
    , authority_(authority)
    , device_(std::move(device))
    , syncTimer_(loop, [this] { tick(); })
    , playerChanged_(loop, [this] { tick(); })
    , seekLead_(kFirstSeekLead)
{
    scope_.connect(player_.changed, [this] { playerChanged_.start(milliseconds(0)); });
    scope_.connect(client_.changed, [this] { evaluate(); });
}

PartyPlayback::~PartyPlayback()
{
    release();
    authority_.watch({});
}

std::string PartyPlayback::artworkPath() const
{
    const std::string item = client_.state()["currentItem"]["publicId"].string();
    if (!playsHere() || item.empty()) return {};
    return partyPath(client_.sessionId(), "/items/" + percentEncoded(item) + "/artwork");
}

// Whether the party plays here

void PartyPlayback::evaluate()
{
    authority_.setPartyControl(client_.hasControl());
    bool dropped = false;
    if (client_.sessionId().empty()) {
        localStep_.reset();
        release();
        setMode(PartyMode::Idle);
        dropped = std::exchange(pendingStart_, std::nullopt).has_value();
    } else if (const Json &party = client_.state(); !party.isNull()) {
        const Json &member = client_.ownMember();
        const std::string device = member["followDevice"].string();
        if (device != device_) {
            localStep_.reset();
            release();
            setMode(device.empty() ? PartyMode::Standby : PartyMode::Elsewhere);
        } else {
            const PartyMode told = member["state"].string() == "stepped_out" ? PartyMode::SteppedOut : PartyMode::Following;
            if (localStep_ == told) localStep_.reset();
            const PartyMode next = localStep_.value_or(told);
            if (next == PartyMode::Following && mode_ != PartyMode::Following) seekNow_ = true;
            setMode(next);
            take(party);
        }
    }
    auto tell = scope_.callback([this] { changed(); });
    auto follow = scope_.callback([this] { tick(); });
    if (dropped) pendingStartChanged();
    tell();
    follow();
}

void PartyPlayback::setMode(PartyMode mode)
{
    if (std::exchange(mode_, mode) == mode) return;
    const bool besideParty = mode == PartyMode::Standby || mode == PartyMode::Elsewhere;
    authority_.watch(besideParty ? router() : PlaybackAuthority::Handler());
}

PlaybackAuthority::Handler PartyPlayback::router()
{
    return [ask = scope_.callback([this](const PlaybackIntent &intent, bool &dealt) { dealt = route(intent); })](
               const PlaybackIntent &intent) mutable {
        bool dealt = false;
        ask(intent, dealt);
        return dealt;
    };
}

void PartyPlayback::take(const Json &party)
{
    Taken taken;
    taken.party = party["publicId"].string();
    taken.kind = mediaKind(party);
    if (taken_ && taken_->party == taken.party) return;
    release();
    player_.silence();
    authority_.take(PlaybackOwner::Party, router());
    taken_ = std::move(taken);
    seekNow_ = true;
    syncTimer_.repeat(kSyncInterval);
}

void PartyPlayback::release()
{
    syncTimer_.stop();
    if (!taken_) return;
    taken_.reset();
    player_.release();
    authority_.release(PlaybackOwner::Party);
}

void PartyPlayback::enter(const std::string &session)
{
    auto play = scope_.callback([this] { playHere(); });
    client_.follow(session);
    play();
}

bool PartyPlayback::playHere()
{
    seekNow_ = true;
    return client_.playHere(device_);
}

void PartyPlayback::stepOut()
{
    if (playsHere() && goAlone()) changed();
}

bool PartyPlayback::goAlone()
{
    const bool followed = mode_ == PartyMode::Following;
    if (followed) {
        localStep_ = PartyMode::SteppedOut;
        client_.stepOut();
        setMode(PartyMode::SteppedOut);
    }
    player_.setSpeed(1);
    player_.pause();
    return followed;
}

void PartyPlayback::backToParty()
{
    if (mode_ != PartyMode::SteppedOut) return;
    localStep_ = PartyMode::Following;
    client_.returnToParty();
    seekNow_ = true;
    setMode(PartyMode::Following);
    auto follow = scope_.callback([this] { tick(); });
    changed();
    follow();
}

void PartyPlayback::leave()
{
    client_.leave(scope_.callback([this](const std::optional<Failure> &failure) {
        if (failure) message(failure->message, PartyMessageKind::Error);
    }));
}

// Keeping to the party's position

void PartyPlayback::tick()
{
    // The state of another party can be here before that of its member.
    if (!taken_ || client_.state()["publicId"].string() != taken_->party) return;
    auto report = scope_.callback([this] {
        if (taken_) reportDue();
    });
    step();
    report();
}

void PartyPlayback::step()
{
    const Json &party = client_.state();
    const Json &item = party["currentItem"];
    const std::string itemId = item["publicId"].string();
    if (item["mediaId"].string().empty()) {
        taken_->loadedItem.clear();
        if (!std::exchange(taken_->requestedItem, {}).empty()) player_.pause();
        return;
    }
    const std::optional<double> target = targetPosition();
    const auto loadItem = [&] { load(item, target.value_or(party["anchorPosition"].number())); };
    if (taken_->requestedItem != itemId) return loadItem();

    const PartyPlayerState player = player_.state();
    if (player.load == PartyPlayerState::Load::Failed) {
        taken_->loadedItem.clear();
        if (!taken_->retryAt) loadFailed(itemId, player);
        else if (loop_.now() >= *taken_->retryAt) loadItem();
        return;
    }
    if (player.load != PartyPlayerState::Load::Loaded) return;
    if (taken_->loadedItem != itemId) {
        taken_->loadedItem = itemId;
        taken_->failedItem.clear();
        taken_->noStream = false;
        seekNow_ = true;
    }
    if (player.settling) return;
    if (const auto started = std::exchange(taken_->seekStartedAt, std::nullopt)) {
        seekLead_ = std::min(kLongestSeekLead, secondsOf(loop_.now() - *started));
    }
    if (!target || mode_ == PartyMode::SteppedOut) return;

    const std::optional<double> duration = item["duration"].maybeNumber();
    const double drift = player.position - *target;
    const bool atEnd = (duration && *target >= *duration - kEndTolerance) || (player.ended && drift <= 0);
    const bool seeks = std::exchange(seekNow_, false);
    if (!isPlaying(party) || atEnd) {
        player_.setSpeed(1);
        if (!player.paused) player_.pause();
        // The file can end before the target, and another seek would leave the player there too.
        const bool moves = std::abs(drift) > kTolerance && taken_->restsAt != target;
        if ((!seeks && !moves) || (player.ended && atEnd)) return;
        taken_->restsAt = target;
        player_.seek(*target);
        return;
    }
    taken_->restsAt.reset();
    const std::optional<double> speed = seeks ? std::nullopt : partySpeed(taken_->kind, drift);
    player_.setSpeed(speed.value_or(1));
    if (!speed) catchUp(*target, duration);
    // Play starts a title that has ended again from its beginning.
    else if (player.paused && !player.ended) player_.play();
}

void PartyPlayback::catchUp(double target, std::optional<double> duration)
{
    const double rest = duration ? std::max(0.0, *duration - kEndTolerance - target) : seekLead_;
    taken_->seekStartedAt = loop_.now();
    player_.seek(target + std::min(seekLead_, rest));
    player_.play();
}

void PartyPlayback::load(const Json &item, double position)
{
    const std::string itemId = item["publicId"].string();
    PartyMedia media;
    media.party = taken_->party;
    media.kind = taken_->kind;
    media.mediaId = item["mediaId"].string();
    media.duration = item["duration"].number();
    const Json::Array &queue = client_.state()["queue"].items();
    const auto entry = std::ranges::find_if(queue, [&](const Json &queued) { return queued["publicId"].string() == itemId; });
    if (entry != queue.end()) {
        media.title = (*entry)["title"].string();
        media.subtitle = (*entry)["subtitle"].string();
    }
    taken_->requestedItem = itemId;
    taken_->loadedItem.clear();
    taken_->retryAt.reset();
    taken_->seekStartedAt.reset();
    player_.load(media, std::max(0.0, position));
}

void PartyPlayback::loadFailed(const std::string &item, const PartyPlayerState &player)
{
    taken_->retryAt = loop_.now() + kLoadRetry;
    const bool noStream = player.refusal == kNoStreamFree;
    const bool told = taken_->failedItem == item && taken_->noStream == noStream;
    // The party learns at once that this member waits for a stream, or no longer does.
    if (taken_->noStream != noStream) taken_->reportedAt.reset();
    taken_->noStream = noStream;
    taken_->failedItem = item;
    if (told) return;
    if (noStream) message(std::string(partySentence(kNoStreamFree)), PartyMessageKind::Error);
    else message(player.error.empty() ? kNotLoaded : player.error, PartyMessageKind::Error);
}

void PartyPlayback::retry()
{
    if (!taken_ || !taken_->retryAt) return;
    taken_->retryAt = loop_.now();
    tick();
}

std::optional<double> PartyPlayback::targetPosition() const
{
    const Json &party = client_.state();
    const double anchor = party["anchorPosition"].number();
    if (!isPlaying(party)) return anchor;
    const auto now = client_.serverNow();
    const auto since = parseIsoTime(party["anchorAt"].string(party["serverTime"].string()));
    if (!now || !since) return std::nullopt;
    // An estimate a few milliseconds before the anchor would put the start of an item below 0, and the party
    // stays at the end of an item until the server goes on to the next one.
    const double end = party["currentItem"]["duration"].number(std::numeric_limits<double>::infinity());
    return std::clamp(anchor + secondsOf(*now - *since), 0.0, std::max(0.0, end));
}

void PartyPlayback::reportDue()
{
    // The start of an item waits for its members' loads, so a new one is reported at once.
    const MonotonicTime now = loop_.now();
    if (taken_->reportedAt && taken_->loadedItem == taken_->reportedItem && now - *taken_->reportedAt < kReportInterval) return;

    const std::string itemId = client_.state()["currentItem"]["publicId"].string();
    const bool loaded = !itemId.empty() && taken_->loadedItem == itemId;
    Json report = Json::object({{"deviceId", device_}, {"loaded", loaded}, {"ended", false}});
    if (!itemId.empty()) report.set("itemId", itemId);
    std::string_view health = taken_->noStream ? "no_stream" : "buffering";
    if (loaded) {
        const PartyPlayerState player = player_.state();
        report.set("ended", player.ended);
        report.set("position", std::max(0.0, player.position));
        // A member who stepped out plays on their own, so their distance from the party is no drift.
        const std::optional<double> target = mode_ == PartyMode::SteppedOut ? std::nullopt : targetPosition();
        const double drift = target ? player.position - *target : 0;
        if (target) report.set("drift", drift);
        if (!player.buffering) health = std::abs(drift) > kTolerance ? "catching_up" : "in_sync";
    }
    report.set("health", health);
    if (!client_.report(std::move(report))) return;
    taken_->reportedAt = now;
    taken_->reportedItem = taken_->loadedItem;
}

// What the listener asks of playback

bool PartyPlayback::route(const PlaybackIntent &intent)
{
    using Action = PlaybackIntent::Action;
    // An edit of the listener's own queue, as when its current track is removed.
    if (intent.keepState) return false;
    const bool starts = intent.action == Action::Load || intent.action == Action::Play;
    if (!taken_) {
        if (!starts || intent.comesBack) return false;
        holdStart(intent);
        return true;
    }
    if (taken_->kind == PartyMediaKind::Video && !intent.tracks.empty()) {
        // This is about the listener's own music, which stands paused behind the party's video.
        const bool startsMusic = starts || intent.action == Action::TogglePause || intent.action == Action::Next
                                 || intent.action == Action::Previous;
        if (startsMusic) holdStart(intent);
        return startsMusic;
    }
    switch (intent.action) {
    case Action::Load: holdStart(intent); return true;
    case Action::Play: play(); return true;
    case Action::Pause: pause(); return true;
    case Action::TogglePause:
        if (mode_ == PartyMode::Following ? isPlaying(client_.state()) : !player_.state().paused) pause();
        else play();
        return true;
    case Action::Seek: seekFor(intent.value); return true;
    case Action::Previous: seekFor(0); return true;
    case Action::Next: skip(); return true;
    case Action::Volume: player_.setVolume(intent.value); return true;
    // The listener's own queue, which the party's items are no part of, and a rate, which they do not have.
    case Action::Queue:
    case Action::Rate: return false;
    }
    return false;
}

void PartyPlayback::play()
{
    if (steers()) {
        client_.command("play");
        return;
    }
    const bool leaves = mode_ == PartyMode::Following && goAlone();
    player_.play();
    if (leaves) changed();
}

void PartyPlayback::pause()
{
    if (steers()) client_.command("pause");
    else stepOut();
}

void PartyPlayback::seekFor(double position)
{
    if (!std::isfinite(position)) return;
    position = std::max(0.0, position);
    if (steers()) {
        client_.command("seek", position);
        return;
    }
    const bool leaves = mode_ == PartyMode::Following && goAlone();
    player_.seek(position);
    if (leaves) changed();
}

void PartyPlayback::skip()
{
    if (steers()) client_.command("skip");
    else message(kMayNotSkip, PartyMessageKind::Info);
}

// Starting something else

std::optional<PartyPendingStart> PartyPlayback::pendingStart() const
{
    if (!pendingStart_) return std::nullopt;
    const PlaybackIntent &intent = *pendingStart_;
    PartyPendingStart start{.title = intent.title, .kind = intent.media["kind"].string()};
    if (start.title.empty() && intent.index >= 0 && std::cmp_less(intent.index, intent.tracks.size())) {
        start.title = intent.tracks[static_cast<std::size_t>(intent.index)]["title"].string();
    }
    const Json &party = client_.state();
    start.addable = intent.action == PlaybackIntent::Action::Load && !party.isNull() && start.kind == kindName(mediaKind(party));
    return start;
}

void PartyPlayback::holdStart(const PlaybackIntent &intent)
{
    pendingStart_ = intent;
    pendingStartChanged();
}

void PartyPlayback::resolvePendingStart(PartyStartChoice choice)
{
    if (!pendingStart_) return;
    const bool addable = pendingStart()->addable;
    const PlaybackIntent intent = *std::exchange(pendingStart_, std::nullopt);
    auto resolve = scope_.callback([this, choice, addable, intent] {
        if (choice == PartyStartChoice::Add && addable) return addToParty(intent);
        if (choice != PartyStartChoice::Leave) return;
        client_.leave(scope_.callback([this, intent](const std::optional<Failure> &failure) {
            if (failure) message(failure->message, PartyMessageKind::Error);
            else playRequested(intent);
        }));
    });
    pendingStartChanged();
    resolve();
}

void PartyPlayback::addToParty(const PlaybackIntent &intent)
{
    std::vector<std::string> ids;
    const auto first = static_cast<std::size_t>(std::max(0, intent.index));
    for (std::size_t index = first; index < intent.tracks.size(); ++index) ids.push_back(intent.tracks[index]["publicId"].string());
    if (ids.empty()) ids.push_back(intent.media["publicId"].string());
    const std::size_t count = ids.size();
    client_.addToQueue(intent.media["kind"].string(), std::move(ids), scope_.callback([this, count](const std::optional<Failure> &failure) {
        if (failure) message(failure->message, PartyMessageKind::Error);
        else if (count == 1) message("Added to the party", PartyMessageKind::Info);
        else message("Added " + std::to_string(count) + " songs to the party", PartyMessageKind::Info);
    }));
}

} // namespace baander::client
