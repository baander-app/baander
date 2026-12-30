#include "baander/client/playback/music_playback.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/media/equalizer_chain.h"

#include <algorithm>
#include <cmath>
#include <iterator>
#include <utility>

namespace baander::client {

namespace {

constexpr milliseconds kFadeTick{20};
/** So many tracks behind the current one are ready to start. */
constexpr int kTracksAhead = 2;
constexpr double kRestartAfterSeconds = 3;
/**
 * So many refused songs in a row end playback. They are more than a double album, so that the songs behind one still
 * play, and few enough for a person to read within seconds why nothing of a whole library plays.
 */
constexpr std::size_t kMostRefused = 50;
/** A decoded duration can differ this much from the real one, so ending so close to it is the end. */
constexpr double kEndToleranceSeconds = 3;
/** Playback this far past the held position shows that a reconnected track really plays. */
constexpr double kRecoveredAfterSeconds = 0.5;
constexpr int kDefaultSampleRate = 48'000;
constexpr const char *kLoudnessEntry = "loudness-cache.json";
constexpr const char *kPlays = "/api/activity/play";
constexpr const char *kCannotPlay = "The track could not be played.";
constexpr const char *kFileCannotPlay = "The file could not be played.";
constexpr const char *kAboveLimit = "The server cannot send this song within your quality limit, so its original plays.";
constexpr const char *kRadioCannotPlay = "The radio stream could not be played.";
/** A server that takes the connection and sends nothing keeps the player waiting without an end. */
constexpr seconds kRadioStartsWithin{30};
/** Bytes that arrive prolong an attempt to open a track, but not beyond this time without a sound. */
constexpr std::chrono::minutes kLongestSilence{10};
/** Some stations send a short message, for example that they cannot be heard in this country, and end. */
constexpr double kRadioPlayedAfterSeconds = 30;

std::string idOf(const Json &track)
{
    return track["publicId"].string();
}

double durationOf(const Json &track)
{
    const auto length = track["length"].maybeNumber();
    return std::max(0.0, length ? *length : track["duration"].number());
}

int sizeOf(const Json::Array &tracks)
{
    return static_cast<int>(tracks.size());
}

AvailableAt availableIn(const Json::Array &tracks)
{
    return [&tracks](int index) { return isAvailable(tracks[static_cast<std::size_t>(index)]); };
}

/** The tracks that can play and whose id `seen` does not hold. */
Json::Array playable(const Json::Array &tracks, std::set<std::string> *seen = nullptr)
{
    Json::Array found;
    for (const Json &track : tracks) {
        const std::string id = idOf(track);
        if (id.empty() || !isAvailable(track) || (seen != nullptr && !seen->insert(id).second)) continue;
        found.push_back(track);
    }
    return found;
}

} // namespace

std::string_view musicStateName(MusicState state)
{
    switch (state) {
    case MusicState::Idle: return "idle";
    case MusicState::Loading: return "loading";
    case MusicState::Playing: return "playing";
    case MusicState::Paused: return "paused";
    case MusicState::Error: return "error";
    }
    return "";
}

MusicPlayback::MusicPlayback(Loop &loop, Player &player, Storage &storage, Log &log, AudioSettings &settings,
                             AudioOutputs &outputs, Client client)
    : loop_(loop)
    , player_(player)
    , abilities_(player.abilities())
    , storage_(storage)
    , log_(log)
    , settings_(settings)
    , outputs_(outputs)
    , client_(std::move(client))
    , fadeTimer_(loop, [this] { const Update update(*this); tickFade(); })
    , recovery_(loop, [this](std::function<void(bool)> done) {
        // A station does not depend on this server.
        if (radio_) return scope_.post(loop_, [done = std::move(done)] { done(true); });
        if (api_ == nullptr) return done(false);
        api_->checkLive(std::move(done));
    }, client_.patience)
    , stall_(loop, [this] { stalled(); })
    , sources_(loop, player, client_.capabilities)
    , queueStore_(loop, storage, log)
{
    player_.setHandlers(handlers());

    scope_.connect(recovery_.workingChanged, [this] { const Update update(*this); change_.recovering = true; });
    scope_.connect(recovery_.loadRequested, [this](double position) {
        const Update update(*this);
        if (radio_) reopenRadio();
        else load(position);
    });
    scope_.connect(recovery_.sourceFailed, [this](double position) { const Update update(*this); retrySource(position); });
    scope_.connect(recovery_.gaveUp, [this] {
        const Update update(*this);
        fail("Playback was interrupted and could not reconnect. Press play to try again.");
    });
    scope_.connect(sources_.resolved, [this](const std::string &track) { const Update update(*this); change_.resolvedTrack = track; });
    scope_.connect(sources_.progressed, [this](const std::string &track) {
        if (track == this->track()) progressed();
    });
    scope_.connect(sources_.preparing, [this](const std::string &file) { const Update update(*this); awaitPreparation(file); });

    scope_.connect(settings_.audibleChanged, [this] { setAudioPreferences(AudioPreferences::fromPayload(settings_.audible())); });
    scope_.connect(outputs_.selectedChanged, [this] {
        if (abilities_.outputs) player_.setOutput(outputs_.output());
        queueStore_.saveLater();
    });
    queueStore_.setSettings([this] {
        return Json::object({{"preferences", playerPreferences_.toPayload()}, {"audioOutput", outputs_.state()}});
    });
}

MusicPlayback::~MusicPlayback()
{
    player_.setHandlers({});
}

void MusicPlayback::endUpdate()
{
    if (--updates_ > 0 || change_ == MusicChange()) return;
    const MusicChange change = std::exchange(change_, {});
    changed(change);
}

PlayerHandlers MusicPlayback::handlers()
{
    const auto during = [this](auto handler) {
        return scope_.callback([this, handler](auto... arguments) {
            const Update update(*this);
            (this->*handler)(arguments...);
        });
    };
    return {
        .started = during(&MusicPlayback::started),
        .settled = during(&MusicPlayback::settled),
        .ended = during(&MusicPlayback::ended),
        .position = during(&MusicPlayback::moved),
        .duration = during(&MusicPlayback::durationFound),
        .sampleRate = during(&MusicPlayback::sampleRateFound),
        .pauseChanged = during(&MusicPlayback::pausedByPlayer),
        .waitingChanged = during(&MusicPlayback::waitingChanged),
        .loading = during(&MusicPlayback::loading),
        .exactnessChanged = scope_.callback([this] { const Update update(*this); change_.exactness = true; }),
        .outputsChanged = scope_.callback([this](std::vector<AudioOutput> outputs) { outputs_.setAvailable(std::move(outputs)); }),
        .bufferWanted = during(&MusicPlayback::bufferWanted),
        .bufferGrew = scope_.callback([this](BufferId id) { sources_.announceProgress(id); }),
        .bufferFailed = scope_.callback([this](BufferId id) { sources_.lose(id); }),
    };
}

// The member, the queue and what is kept on this device.

void MusicPlayback::setApiClient(ApiClient *api)
{
    if (api_ == api) return;
    const Update update(*this);
    api_ = api;
    asking_.restart();
    sources_.setApiClient(api);
    toldAboveLimit_ = false;
    preferencesSync_.reset();
    settings_.reset();
    outputs_.setApiClient(api);
    if (api == nullptr) return;
    preferencesSync_.emplace(loop_, *api);
    asking_.connect(preferencesSync_->loaded, [this](const Json &payload) {
        const Update changing(*this);
        if (!payload.empty()) setPlayerPreferences(PlayerPreferences::fromPayload(payload));
        playerPreferencesLoaded_ = true;
        preferencesArrived();
    });
    refreshPreferences();
}

void MusicPlayback::refreshPreferences()
{
    if (api_ == nullptr) return;
    audioPreferencesLoaded_ = false;
    playerPreferencesLoaded_ = false;
    api_->send(getRequest("/api/user/audio-preferences/"), asking_.callback([this](const ApiAnswer &answer) {
        const Update update(*this);
        const Json &data = answer.json()["data"];
        if (answer.status == 200) settings_.setSaved(data["payload"], intOf(data["version"]));
        audioPreferencesLoaded_ = true;
        preferencesArrived();
    }));
    preferencesSync_->load();
}

void MusicPlayback::preferencesArrived()
{
    if (!audioPreferencesLoaded_ || !playerPreferencesLoaded_) return;
    outputs_.refresh();
    change_.preferencesLoaded = true;
}

void MusicPlayback::setQueue(PlaybackQueue *queue)
{
    queue_ = queue == nullptr ? &noQueue_ : queue;
    queueChanges_ = queue_->changed.connect(scope_.callback([this](const QueueChange &change) { queueChanged(change); }));
    queueStarts_ = queue_->started.connect(scope_.callback([this] { queueStarted(); }));
    queueStore_.setQueue(queue);
}

void MusicPlayback::setAuthority(PlaybackAuthority *authority)
{
    authority_ = authority == nullptr ? &nobody_ : authority;
}

void MusicPlayback::setLoudnessMeter(LoudnessMeter *meter)
{
    metering_.restart();
    measuring_.clear();
    meter_ = meter;
}

void MusicPlayback::setLocalPlayback(bool local, std::string platform)
{
    platform_ = std::move(platform);
    if (local_ == local) return;
    const Update update(*this);
    local_ = local;
    sharedMuted_ = false;
    if (local) {
        applyVolume(playerPreferences_.volume);
    } else {
        setAccount({});
        outputs_.restore({});
    }
    reshuffle();
    applyMute();
    change_.modes = true;
}

void MusicPlayback::setQualityLimit(std::optional<int> kilobits)
{
    if (sources_.limit() == kilobits) return;
    const Update update(*this);
    std::set<BufferId> read;
    for (const ItemId id : {current_, fade_ ? fade_->item : 0}) {
        if (const auto item = items_.find(id); item != items_.end()) read.insert(item->second.buffer);
    }
    dropFollowing();
    sources_.setLimit(kilobits, read);
    extendFollowing();
}

void MusicPlayback::networkChanged()
{
    const Update update(*this);
    if (!radio_ && stall_.isActive()) interrupted(StreamRecovery::Cause::Stall, position_);
    else recovery_.networkChanged();
}

void MusicPlayback::setAccount(const std::string &account)
{
    if (queueStore_.account() == account) return;
    const Update update(*this);
    // The queue is saved as it was, not as stop() and the next account leave it.
    queueStore_.flush();
    stop();
    own_.reset();
    changingQueue_ = true;
    const Json stored = queueStore_.open(account);
    changingQueue_ = false;
    mirroring_ = false;
    reshuffle();
    if (!account.empty()) setPlayerPreferences(PlayerPreferences::fromPayload(stored["preferences"]));
    outputs_.restore(stored["audioOutput"]);
    if (!outputs_.selected().name.empty()) followOutputs();
    change_.track = true;
}

void MusicPlayback::followOutputs()
{
    if (local_ && abilities_.outputs) player_.followOutputs();
}

void MusicPlayback::queueChanged(const QueueChange &change)
{
    if (changingQueue_ || isBesideQueue()) return;
    const Update update(*this);
    if (change.tracks) {
        // New tracks play when their start is announced.
        if (queue_->state().tracks.empty()) stop();
        return;
    }
    if (change.current) {
        const QueueState &queue = queue_->state();
        const bool plays = queue.currentIndex == index_ && state_ != MusicState::Idle && state_ != MusicState::Error;
        if (!plays && !offeredQueue(Action::Load, queue.tracks, queue.currentIndex)) startTrack(queue.currentIndex, 0, !queue.playing);
    }
    if (!change.playing) return;
    const bool playing = queue_->state().playing;
    if (offered(playing ? Action::Play : Action::Pause)) return;
    if (!playing) pause();
    else if (state_ == MusicState::Idle || state_ == MusicState::Error || index_ < 0) startTrack(queue_->state().currentIndex);
    else resume();
}

void MusicPlayback::queueStarted()
{
    const Update update(*this);
    const QueueState &queue = queue_->state();
    if (offeredQueue(Action::Load, queue.tracks, queue.currentIndex)) return;
    reshuffle();
    startTrack(queue_->state().currentIndex);
}

void MusicPlayback::showIndex(int index)
{
    if (index < 0 || playsFiles() || queue_->state().currentIndex == index) return;
    changingQueue_ = true;
    queue_->playAt(index);
    changingQueue_ = false;
}

void MusicPlayback::showPlaying(bool playing)
{
    if (queue_->state().playing == playing) return;
    changingQueue_ = true;
    queue_->togglePlaying();
    changingQueue_ = false;
}

void MusicPlayback::showQueue(Json::Array tracks, int index)
{
    if (std::ranges::equal(queue_->state().tracks, tracks, {}, idOf, idOf)) {
        std::vector<int> order = queue_->state().shuffleOrder;
        changingQueue_ = true;
        queue_->replace(std::move(tracks), index);
        changingQueue_ = false;
        // A queue that was started for another device has no order yet.
        if (isShuffled() == order.empty()) reshuffle();
        else queue_->setOrder(std::move(order), repeat());
        return;
    }
    // Another queue did not come from the playlist or album this one is named after.
    changingQueue_ = true;
    queue_->restore({}, {}, std::move(tracks), index);
    changingQueue_ = false;
    reshuffle();
}

void MusicPlayback::reshuffle()
{
    const QueueState &queue = queue_->state();
    queue_->setOrder(isShuffled() ? shuffledOrder(sizeOf(queue.tracks), queue.currentIndex, loop_) : std::vector<int>(), repeat());
}

bool MusicPlayback::startQueue(Json::Array tracks, int index, double position, bool paused)
{
    if (index < 0 || index >= sizeOf(tracks)) return false;
    const Update update(*this);
    showQueue(std::move(tracks), index);
    startTrack(index, position, paused);
    if (paused) showPlaying(false);
    // A track that goes on from another device was recorded there.
    if (position > 0) unrecorded_ = false;
    return true;
}

void MusicPlayback::mirrorQueue(Json::Array tracks, int index, bool playing)
{
    const Update update(*this);
    queueStore_.hold();
    mirroring_ = true;
    showQueue(std::move(tracks), index);
    showPlaying(playing);
    change_.track = true;
}

void MusicPlayback::endMirror(bool keepShown)
{
    const Update update(*this);
    // What ended or failed here was a track of the queue that now goes.
    if (keepShown && showsOtherDevice()) stop();
    mirroring_ = false;
    changingQueue_ = true;
    queueStore_.release(keepShown);
    changingQueue_ = false;
    if (!keepShown) reshuffle();
    if (state_ == MusicState::Idle || state_ == MusicState::Error) showPlaying(false);
    change_.track = true;
}

void MusicPlayback::dropStart()
{
    changingQueue_ = true;
    queue_->undoStart();
    changingQueue_ = false;
}

bool MusicPlayback::insertAfterCurrent(const Json::Array &tracks)
{
    return insertIntoQueue(tracks, queue_->state().currentIndex + 1);
}

bool MusicPlayback::insertIntoQueue(const Json::Array &tracks, int index)
{
    const Json::Array added = playable(tracks);
    if (added.empty()) return false;
    const QueueState &queue = queue_->state();
    if (queue.tracks.empty()) return editQueue(added, 0);
    const int at = std::clamp(index, 0, sizeOf(queue.tracks));
    Json::Array edited = queue.tracks;
    edited.insert(edited.begin() + at, added.begin(), added.end());
    return editQueue(std::move(edited), at <= queue.currentIndex ? queue.currentIndex + sizeOf(added) : queue.currentIndex);
}

std::optional<int> MusicPlayback::addToQueue(const Json::Array &tracks)
{
    const QueueState &queue = queue_->state();
    std::set<std::string> queued;
    for (const Json &track : queue.tracks) queued.insert(idOf(track));
    const Json::Array added = playable(tracks, &queued);
    if (added.empty()) return 0;
    Json::Array edited = queue.tracks;
    edited.insert(edited.end(), added.begin(), added.end());
    if (!editQueue(std::move(edited), queue.currentIndex)) return {};
    return sizeOf(added);
}

bool MusicPlayback::editQueue(Json::Array tracks, int currentIndex)
{
    const Update update(*this);
    if (offeredQueue(Action::Queue, tracks, currentIndex)) return true;
    const std::string playing = isBesideQueue() ? std::string() : trackAt(index_);
    const std::string fadingIn = fade_ ? trackAt(items_[fade_->item].index) : std::string();
    changingQueue_ = true;
    const bool replaced = queue_->replace(std::move(tracks), currentIndex);
    changingQueue_ = false;
    if (!replaced) return false;
    reshuffle();
    change_.track = true;
    if (playing.empty()) return true;

    const Json::Array &queue = queue_->state().tracks;
    const auto found = std::ranges::find(queue, playing, idOf);
    index_ = trackAt(currentIndex) == playing ? currentIndex
        : found == queue.end()                ? -1
                                              : static_cast<int>(found - queue.begin());
    // The other items are numbered after the old queue.
    for (auto &[id, item] : items_) item.index = -1;
    if (current_ != 0) items_[current_].index = index_;
    if (fade_) {
        const int next = following(index_);
        if (trackAt(next) == fadingIn) {
            items_[fade_->item].index = next;
        } else {
            fadeAsked_ = false;
            giveUpFade();
        }
    }
    replanFollowing();
    return true;
}

bool MusicPlayback::removeFromQueue(int index)
{
    const QueueState &queue = queue_->state();
    if (index < 0 || index >= sizeOf(queue.tracks)) return false;
    const Update update(*this);
    Json::Array tracks = queue.tracks;
    tracks.erase(tracks.begin() + index);
    if (tracks.empty()) {
        clearQueue();
        return true;
    }
    const int last = sizeOf(tracks) - 1;
    const int current = queue.currentIndex;
    if (index != current || party_ || playsFiles()) return editQueue(std::move(tracks), std::min(index < current ? current - 1 : current, last));

    const int next = std::min(index, last);
    if (offeredQueue(Action::Load, tracks, next, true)) return true;
    const bool playing = !radio_ && !paused_ && (state_ == MusicState::Playing || state_ == MusicState::Loading);
    if (!radio_) stop();
    if (!editQueue(tracks, next)) return false;
    if (!playing) return true;
    const auto available = availableIn(tracks);
    // The one that took the place, else the first one behind it, else the first of all.
    const int follower = available(next) ? next : nextIndex(sizeOf(tracks), next, RepeatMode::All, {}, available);
    if (follower >= 0) startTrack(follower);
    return true;
}

bool MusicPlayback::moveInQueue(int from, int to)
{
    const QueueState &queue = queue_->state();
    const int length = sizeOf(queue.tracks);
    if (from == to || from < 0 || to < 0 || from >= length || to >= length) return false;
    Json::Array tracks = queue.tracks;
    Json moved = std::move(tracks[static_cast<std::size_t>(from)]);
    tracks.erase(tracks.begin() + from);
    tracks.insert(tracks.begin() + to, std::move(moved));
    const int current = queue.currentIndex;
    const int place = from == current ? to
        : from < current && to >= current ? current - 1
        : from > current && to <= current ? current + 1
                                          : current;
    return editQueue(std::move(tracks), place);
}

void MusicPlayback::clearQueue()
{
    const Update update(*this);
    if (!offeredQueue(Action::Queue, {}, 0)) queue_->clear();
}

QueueSnapshot MusicPlayback::snapshotQueue() const
{
    return {
        .queue = queue_->state(),
        .loaded = !isBesideQueue() && index_ >= 0 && state_ != MusicState::Idle && state_ != MusicState::Error,
        .paused = paused_,
        .position = playhead(),
        .unrecorded = unrecorded_,
    };
}

void MusicPlayback::restoreQueue(const QueueSnapshot &snapshot, bool resume)
{
    const Update update(*this);
    const QueueState &before = snapshot.queue;
    const bool loads = resume && snapshot.loaded;
    if (offeredQueue(loads ? Action::Load : Action::Queue, before.tracks, before.currentIndex, loads && snapshot.paused, snapshot.position)) return;
    changingQueue_ = true;
    queue_->restore(before.sourceId, before.sourceTitle, before.tracks, before.currentIndex);
    changingQueue_ = false;
    // Shuffle may have been turned on or off since.
    if (isShuffled() == before.shuffleOrder.empty()) reshuffle();
    else queue_->setOrder(before.shuffleOrder, repeat());
    change_.track = true;
    if (!loads) return;
    startTrack(before.currentIndex, snapshot.position, snapshot.paused);
    unrecorded_ = snapshot.unrecorded;
}

// What the listener asks for.

bool MusicPlayback::offered(Action action, double value, std::optional<int> index) const
{
    if (action != Action::Volume) authority_->steer();
    if (radio_ || !authority_->isHeard()) return false;
    PlaybackIntent intent;
    intent.action = action;
    intent.value = value;
    intent.tracks = queue_->state().tracks;
    intent.index = index.value_or(queue_->state().currentIndex);
    return authority_->offer(intent);
}

bool MusicPlayback::offeredQueue(Action action, const Json::Array &tracks, int index, bool keepState, std::optional<double> comesBackAt,
                                 bool paused) const
{
    if (action == Action::Load && !keepState && !comesBackAt) authority_->steer();
    if (radio_ || !authority_->isHeard()) return false;
    PlaybackIntent intent;
    intent.action = action;
    intent.tracks = tracks;
    intent.index = index;
    intent.value = comesBackAt.value_or(0);
    intent.keepState = keepState;
    intent.paused = paused;
    intent.comesBack = comesBackAt.has_value();
    if (index >= 0 && index < sizeOf(tracks)) {
        intent.media = Json::object({{"kind", "song"}, {"publicId", idOf(tracks[static_cast<std::size_t>(index)])}});
    }
    return authority_->offer(intent);
}

void MusicPlayback::play()
{
    if (offered(Action::Play)) return;
    if (paused_) return resume();
    if (radio_ || (!playsFiles() && queue_->state().tracks.empty())) return;
    if (state_ != MusicState::Idle && state_ != MusicState::Error) return;
    const Update update(*this);
    if (recovery_.isActive()) recovery_.resume();
    else if (playsFiles()) begin(position_, false);
    else startTrack(queue_->state().currentIndex);
}

void MusicPlayback::playAt(int index)
{
    const Update update(*this);
    if (!offeredQueue(Action::Load, queue_->state().tracks, index)) startTrack(index);
}

void MusicPlayback::pause()
{
    if (offered(Action::Pause)) return;
    if (paused_ || (state_ != MusicState::Playing && state_ != MusicState::Loading)) return;
    const Update update(*this);
    paused_ = true;
    change_.paused = true;
    change_.exactness = true;
    setState(MusicState::Paused);
    if (open_ != 0) player_.setPaused(open_, true);
    pauseFade(true);
    recovery_.pause();
    updateStall();
}

void MusicPlayback::resume()
{
    if (offered(Action::Play)) return;
    if (!paused_) return;
    const Update update(*this);
    paused_ = false;
    change_.paused = true;
    if (recovery_.isActive()) {
        recovery_.resume();
        return;
    }
    if (radio_ && current_ == 0) {
        openRadio();
        return;
    }
    change_.exactness = true;
    setState(started_ ? MusicState::Playing : MusicState::Loading);
    if (current_ != 0) player_.setPaused(current_, false);
    pauseFade(false);
    updateStall();
    if (started_) recordPlay();
}

void MusicPlayback::togglePause()
{
    if (offered(Action::TogglePause)) return;
    if (state_ == MusicState::Playing || state_ == MusicState::Loading) pause();
    else play();
}

void MusicPlayback::next()
{
    if (radio_ || playsFiles() || (queue_->state().tracks.empty() && !party_)) return;
    const int index = following(queue_->state().currentIndex);
    if (offered(Action::Next, 0, index) || party_) return;
    if (index >= 0) startTrack(index);
    else if (local_) pause();
}

void MusicPlayback::previous()
{
    const QueueState &queue = queue_->state();
    if (radio_ || playsFiles() || (queue.tracks.empty() && !party_)) return;
    const int index = previousIndex(sizeOf(queue.tracks), queue.currentIndex, availableIn(queue.tracks));
    if (offered(Action::Previous, 0, index) || party_) return;
    if (local_ && state_ != MusicState::Error && position_ > kRestartAfterSeconds) return seek(0);
    // Only local playback goes from the first track to the last.
    if (index < 0 || (!local_ && queue.currentIndex <= 0)) return;
    startTrack(index);
    skipped_.backwards = true;
}

void MusicPlayback::seek(double seconds)
{
    if (!std::isfinite(seconds) || offered(Action::Seek, seconds)) return;
    const std::string id = track();
    if (id.empty() || state_ == MusicState::Idle || (state_ == MusicState::Error && !recovery_.isActive())) return;
    const Update update(*this);
    const bool hasEnded = fade_ && fade_->currentEnd;
    cancelFade();
    fadeAsked_ = false;
    position_ = duration_ > 0 ? std::clamp(seconds, 0.0, duration_) : std::max(0.0, seconds);
    change_.position = true;
    if (recovery_.moveTo(position_)) return;
    // An encode has no position before the whole of it has arrived, so the item is opened again and waits for it.
    if (hasEnded || !started_ || (playsEncode() && !sources_.isWhole(id)) || sources_.isConverting(id)) return load(position_);
    settling_ = true;
    player_.seek(current_, position_);
}

void MusicPlayback::stop()
{
    const Update update(*this);
    ++load_;
    ++plan_;
    sources_.stopPreparing();
    leaveRadio();
    leaveParty();
    // Another device may take over a book or an episode, and its listener can still come back to the queue.
    if (!playsFiles()) own_.reset();
    leaveFiles();
    recovery_.cancel();
    release();
    index_ = -1;
    paused_ = false;
    position_ = 0;
    duration_ = 0;
    errorMessage_.clear();
    errorReason_.clear();
    setPreparing(false);
    setState(MusicState::Idle);
    updateStall();
    change_.track = change_.position = change_.duration = change_.paused = change_.exactness = true;
    showPlaying(false);
}

void MusicPlayback::setVolume(double volume)
{
    if (!std::isfinite(volume) || offered(Action::Volume, volume)) return;
    const Update update(*this);
    applyVolume(volume);
}

void MusicPlayback::applyVolume(double volume)
{
    if (deviceSetsVolume()) return;
    const double clamped = std::clamp(volume, 0.0, 1.0);
    if (std::abs(volume_ - clamped) < 1e-9) return;
    volume_ = clamped;
    // Whoever turns the volume of a television wants to hear it.
    if (std::exchange(sharedMuted_, false)) {
        applyMute();
        change_.modes = true;
    }
    if (local_ && playerPreferences_.volume != clamped) {
        playerPreferences_.volume = clamped;
        if (preferencesSync_) preferencesSync_->change(playerPreferences_.toPayload());
        queueStore_.saveLater();
    }
    player_.setVolume(volume_);
    change_.volume = change_.exactness = true;
    if (audioPreferences_.loudnessContourEnabled) updateSound();
}

void MusicPlayback::applyMute()
{
    player_.setMuted(isMuted());
    change_.exactness = true;
}

void MusicPlayback::setMuted(bool muted)
{
    if (deviceSetsVolume()) return;
    if (!local_) {
        const Update update(*this);
        sharedMuted_ = muted;
        applyMute();
        change_.modes = true;
        return;
    }
    PlayerPreferences preferences = playerPreferences_;
    preferences.muted = muted;
    changePlayerPreferences(preferences);
}

void MusicPlayback::toggleShuffle()
{
    if (!local_) return;
    PlayerPreferences preferences = playerPreferences_;
    preferences.shuffle = !preferences.shuffle;
    if (preferences.shuffle) preferences.repeat = RepeatMode::Off;
    changePlayerPreferences(preferences);
}

void MusicPlayback::toggleRepeat()
{
    if (!local_) return;
    PlayerPreferences preferences = playerPreferences_;
    preferences.repeat = preferences.repeat == RepeatMode::Off ? RepeatMode::All
        : preferences.repeat == RepeatMode::All                ? RepeatMode::One
                                                               : RepeatMode::Off;
    if (preferences.repeat != RepeatMode::Off) preferences.shuffle = false;
    changePlayerPreferences(preferences);
}

void MusicPlayback::changePlayerPreferences(const PlayerPreferences &preferences)
{
    const Update update(*this);
    setPlayerPreferences(preferences);
    if (!preferencesSync_) return;
    Json payload = preferences.toPayload();
    if (deviceSetsVolume()) {
        // What this device knows of them may be older than what the account has.
        payload.remove("volume");
        payload.remove("muted");
    }
    preferencesSync_->change(payload);
}

void MusicPlayback::setPlayerPreferences(const PlayerPreferences &preferences)
{
    if (playerPreferences_ == preferences) return;
    const Update update(*this);
    const PlayerPreferences previous = std::exchange(playerPreferences_, preferences);
    change_.preferences = change_.modes = true;
    const bool shuffled = local_ && preferences.shuffle != previous.shuffle;
    const bool repeated = local_ && preferences.repeat != previous.repeat;
    if (local_) {
        applyVolume(preferences.volume);
        applyMute();
    }
    if (shuffled) reshuffle();
    else if (repeated) queue_->setOrder(queue_->state().shuffleOrder, repeat());
    if (!fades()) giveUpFade();
    updateSound();
    if (preferences.crossfadeEnabled != previous.crossfadeEnabled || shuffled || repeated) replanFollowing();
    queueStore_.saveLater();
}

// The current track.

const Json &MusicPlayback::songAt(int index) const
{
    static const Json none;
    const Json::Array &tracks = playsFiles() ? files_ : queue_->state().tracks;
    return index < 0 || index >= sizeOf(tracks) ? none : tracks[static_cast<std::size_t>(index)];
}

std::string MusicPlayback::trackAt(int index) const
{
    return idOf(songAt(index));
}

std::string MusicPlayback::track() const
{
    return idOf(song());
}

bool MusicPlayback::playsEncode() const
{
    const auto item = items_.find(current_);
    return item != items_.end() && item->second.buffer != 0;
}

Json MusicPlayback::currentTrack() const
{
    if (radio_) {
        return Json::object({
            {"publicId", radio_->stationId.empty() ? "radio" : "radio:" + radio_->stationId},
            {"title", radio_->title},
            {"artistName", "Radio"},
            {"albumName", "Live radio"},
            {"subtitle", "Radio"},
            {"artworkUrl", radio_->artworkUrl},
            {"isRadio", true},
            {"stationId", radio_->stationId},
        });
    }
    return party_ ? party_->track : songAt(currentIndex());
}

int MusicPlayback::following(int index) const
{
    if (index < 0) return -1;
    if (playsFiles()) return index + 1 < sizeOf(files_) ? index + 1 : -1;
    const QueueState &queue = queue_->state();
    return nextIndex(sizeOf(queue.tracks), index, repeat(), queue.shuffleOrder, availableIn(queue.tracks));
}

double MusicPlayback::playhead() const
{
    return started_ && !settling_ ? std::max(0.0, player_.position(current_)) : position_;
}

bool MusicPlayback::isSettling() const
{
    return state_ != MusicState::Idle && state_ != MusicState::Error && (!started_ || settling_);
}

bool MusicPlayback::isBuffering() const
{
    return !paused_ && (state_ == MusicState::Loading || (state_ == MusicState::Playing && waiting_));
}

void MusicPlayback::setState(MusicState state)
{
    state_ = state;
    change_.state = true;
}

void MusicPlayback::startTrack(int index, double start, bool paused)
{
    if (index < 0 || index >= sizeOf(queue_->state().tracks)) return;
    const Update update(*this);
    cancelFade();
    leaveRadio();
    leaveParty();
    leaveFiles();
    own_.reset();
    index_ = index;
    unrecorded_ = true;
    showIndex(index);
    if (!paused) showPlaying(true);
    begin(start, paused);
}

void MusicPlayback::begin(double start, bool paused)
{
    recovery_.cancel();
    skipped_ = {};
    fadeAsked_ = false;
    retriedAt_.reset();
    earlyEnd_.reset();
    silentSince_.reset();
    isPlaceless_ = false;
    position_ = std::max(0.0, start);
    duration_ = durationOf(song());
    paused_ = paused;
    setPreparing(false);
    change_.track = change_.position = change_.duration = change_.paused = true;
    load(position_);
}

void MusicPlayback::load(double start)
{
    const std::uint64_t number = ++load_;
    ++plan_;
    items_.clear();
    following_.clear();
    current_ = 0;
    started_ = false;
    settling_ = true;
    waiting_ = false;
    errorMessage_.clear();
    errorReason_.clear();
    setState(paused_ ? MusicState::Paused : MusicState::Loading);
    updateStall();

    const std::string id = track();
    if (id.empty()) return fail("The queued track has no public id.");
    sources_.stopPreparing();
    // The previous track would play on under the new one's title until the server answers.
    if (!sources_.isKnown(id, start)) release();
    sources_.resolve(song(), scope_.callback([this, number, id, start](const TrackSources::Address &address) {
        if (number != load_) return;
        const Update update(*this);
        setPreparing(false);
        if (!address) {
            const auto &[message, reason, temporary, outage, ofTrack] = address.error();
            // Whoever sent this here hears of a server that is only busy, and may play it elsewhere.
            if (local_ ? temporary : outage && reconnects()) interrupted(StreamRecovery::Cause::Stall, start);
            else if (ofTrack) refuse(message, reason);
            else fail(message, reason);
            return;
        }
        auto opening = scope_.callback([this, number, id, start, url = *address](const TrackSources::Address &) {
            if (number != load_) return;
            const Update changing(*this);
            openTrack(id, url, start);
        });
        // The next file of a book can take the server minutes, and none is so short that it ends before.
        const int next = fades() || playsFiles() || !abilities_.followingItems ? -1 : following(index_);
        if (next < 0) opening(address);
        else sources_.resolve(songAt(next), opening);
    }), start);
}

PlayerItem MusicPlayback::newItem(const std::string &track, const std::string &address, double start, int index)
{
    const BufferId buffer = address.empty() ? sources_.buffer(track) : 0;
    items_[++lastItem_] = {.index = index, .buffer = buffer};
    return {.id = lastItem_, .url = address, .buffer = buffer, .start = start, .level = levelOf(track), .sound = soundOf(track, sampleRate_)};
}

void MusicPlayback::openTrack(const std::string &track, const std::string &address, double start)
{
    const auto measured = loudness(track);
    sampleRate_ = measured && measured->sampleRate > 0 ? measured->sampleRate : kDefaultSampleRate;
    updateSound();
    // It is held until the next tracks are behind it, because a short one could end before they arrive.
    const PlayerItem item = newItem(track, address, start, index_);
    if (const auto opened = player_.open(item, true); !opened) return fail(opened.error().empty() ? kCannotPlay : opened.error());
    current_ = open_ = item.id;
    // Measuring reads the file once more, which would take a stream of the party.
    if (!isBesideQueue()) measure(track, address);
    prepareNext();
    extendFollowing();
    if (!paused_) player_.setPaused(current_, false);
}

void MusicPlayback::extendFollowing()
{
    if (!abilities_.followingItems || fades() || repeats() == RepeatMode::One || current_ == 0
        || following_.size() >= kTracksAhead) {
        return;
    }
    const auto next = [this] { return following(following_.empty() ? index_ : items_[following_.back()].index); };
    const int index = next();
    if (index < 0) return;
    sources_.resolve(songAt(index), scope_.callback([this, next, index, plan = plan_](const TrackSources::Address &address) {
        // Playback may have moved on by one track while the server answered.
        if (plan != plan_ || !address || index != next()) return;
        const PlayerItem item = newItem(trackAt(index), *address, 0, index);
        if (!player_.append(item)) {
            items_.erase(item.id);
            return;
        }
        following_.push_back(item.id);
        extendFollowing();
    }));
}

void MusicPlayback::dropFollowing()
{
    ++plan_;
    if (following_.empty()) return;
    // They stay in `items_`: the player may have moved on to one a moment ago.
    player_.dropFollowing();
    following_.clear();
}

void MusicPlayback::replanFollowing()
{
    dropFollowing();
    extendFollowing();
}

void MusicPlayback::prepareNext()
{
    int index = index_;
    for (int ahead = 0; ahead < kTracksAhead; ++ahead) {
        index = following(index);
        if (index < 0 || index == index_) return;
        measure(index);
    }
}

void MusicPlayback::adopt(ItemId id)
{
    if (const auto planned = std::ranges::find(following_, id); planned != following_.end()) {
        following_.erase(following_.begin(), std::next(planned));
    } else if (!following_.empty()) {
        // The player moved on just before the tracks behind the former one were planned again.
        player_.dropFollowing();
        following_.clear();
    }
    std::erase_if(items_, [&](const auto &item) { return item.first != id && !std::ranges::contains(following_, item.first); });
    ++plan_;
    current_ = open_ = id;
    started_ = false;
    waiting_ = false;
    index_ = items_[id].index;
    errorMessage_.clear();
    fadeAsked_ = false;
    unrecorded_ = !playsFiles();
    retriedAt_.reset();
    earlyEnd_.reset();
    isPlaceless_ = false;
    recovery_.cancel();
    position_ = 0;
    duration_ = durationOf(song());
    showIndex(index_);
    change_.track = change_.position = change_.duration = true;
    if (const auto measured = loudness(track()); measured && measured->sampleRate > 0) sampleRate_ = measured->sampleRate;
    updateSound();
}

void MusicPlayback::goOn()
{
    const int next = repeats() == RepeatMode::One ? index_ : following(index_);
    if (next < 0) return finish();
    if (!playsFiles()) return startTrack(next, 0, paused_);
    index_ = next;
    begin(0, paused_);
}

void MusicPlayback::release()
{
    cancelFade();
    items_.clear();
    following_.clear();
    current_ = 0;
    started_ = false;
    if (open_ != 0) player_.close(std::exchange(open_, 0));
}

void MusicPlayback::finish()
{
    recovery_.cancel();
    release();
    paused_ = false;
    // The party still stands at the end of its track, and a listener at the end of the book.
    position_ = isBesideQueue() ? duration_ : 0;
    setState(MusicState::Idle);
    updateStall();
    change_.paused = change_.position = change_.exactness = change_.finished = true;
    showPlaying(false);
}

void MusicPlayback::fail(std::string message, std::string reason)
{
    ++load_;
    ++plan_;
    release();
    errorMessage_ = std::move(message);
    errorReason_ = std::move(reason);
    paused_ = false;
    setPreparing(false);
    setState(MusicState::Error);
    // One that gave up keeps the position for the next play().
    if (recovery_.isWorking()) recovery_.cancel();
    updateStall();
    change_.paused = change_.exactness = change_.failed = true;
}

void MusicPlayback::refuse(std::string message, std::string reason)
{
    if (std::exchange(isPlaceless_, false) && !isBesideQueue()) {
        // The server keeps the place in a book, but nobody that in a song.
        sources_.acceptFile(track());
        retriedAt_.reset();
        position_ = 0;
        change_.position = true;
        return load(0);
    }
    if (!client_.skipsRefused || isBesideQueue()) return fail(std::move(message), std::move(reason));
    Skipped skipped = std::move(skipped_);
    skipped.songs.insert(track());
    const auto others = static_cast<std::int64_t>(skipped.songs.size()) - 1;
    skipped.message = "“" + currentTrack()["title"].string() + "” " + (others > 0 ? "and " + countText(others, "more song", "more songs") + " " : "")
        + "cannot be played. " + message;

    const QueueState &queue = queue_->state();
    const auto available = [&](int index) {
        const Json &track = queue.tracks[static_cast<std::size_t>(index)];
        return isAvailable(track) && !skipped.songs.contains(idOf(track));
    };
    const int length = sizeOf(queue.tracks);
    int next = skipped.backwards ? previousIndex(length, index_, available) : -1;
    if (next < 0 || next > index_) next = nextIndex(length, index_, repeat(), queue.shuffleOrder, available);
    if (next < 0 || skipped.songs.size() >= kMostRefused) return fail(std::move(skipped.message), std::move(reason));
    startTrack(next, 0, paused_);
    skipped_ = std::move(skipped);
}

void MusicPlayback::recordPlay()
{
    if (!unrecorded_ || paused_ || api_ == nullptr) return;
    unrecorded_ = false;
    const Json track = currentTrack();
    const std::string album = track.contains("albumId") ? track["albumId"].string() : track["albumPublicId"].string();
    // The id has the server count a play once that is sent again because its answer was lost.
    Json play = Json::object({{"songId", idOf(track)}, {"platform", platform_}, {"player", client_.player},
                              {"playId", loop_.uuid()}, {"playedAt", isoTime(loop_.wallNow())}});
    if (!album.empty()) play.set("albumId", album);
    if (reports_ != nullptr) return reports_->add({.path = kPlays, .body = std::move(play)});
    api_->send(jsonRequest("POST", kPlays, play), scope_.callback([this](const ApiAnswer &answer) {
        if (!answer.ok()) log_.warning("The play could not be recorded: " + failureOf(answer, loop_.wallNow()).message);
    }));
}

// What plays beside the queue.

bool MusicPlayback::playRadio(const RadioStream &stream)
{
    const Update update(*this);
    if (!isWebAddress(stream.url)) {
        fail("The radio station has no stream URL.");
        return false;
    }
    PlaybackIntent intent;
    intent.action = Action::Load;
    intent.title = stream.title;
    intent.start = scope_.callback([this, stream] { playRadio(stream); });
    authority_->steer();
    if (authority_->offer(intent)) return true;

    ++load_;
    ++plan_;
    cancelFade();
    leaveParty();
    leaveFiles();
    setPreparing(false);
    recovery_.cancel();
    radio_ = stream;
    radio_->title = trimmed(stream.title).empty() ? stream.url : std::string(trimmed(stream.title));
    radioPlayed_ = false;
    index_ = -1;
    paused_ = false;
    duration_ = 0;
    change_.track = change_.duration = change_.paused = true;
    const bool opened = openRadio();
    showPlaying(false);
    return opened;
}

bool MusicPlayback::openRadio()
{
    items_.clear();
    following_.clear();
    current_ = 0;
    started_ = false;
    settling_ = true;
    waiting_ = false;
    position_ = 0;
    change_.position = true;
    errorMessage_.clear();
    errorReason_.clear();
    setState(MusicState::Loading);
    stall_.stop();
    updateStall();
    updateSound();
    const PlayerItem item = newItem({}, radio_->url, 0, -1);
    if (const auto opened = player_.open(item, false); !opened) {
        fail(opened.error().empty() ? kRadioCannotPlay : opened.error());
        return false;
    }
    current_ = open_ = item.id;
    return true;
}

void MusicPlayback::reopenRadio()
{
    std::vector<std::string> &others = radio_->others;
    if (std::exchange(radioRetried_, true) && !others.empty()) {
        std::swap(radio_->url, others.front());
        std::ranges::rotate(others, std::next(others.begin()));
        change_.track = true;
    }
    openRadio();
}

void MusicPlayback::radioDropped(const char *message)
{
    if (!reconnects() || !radioPlayed_) return fail(message);
    release();
    setState(MusicState::Loading);
    if (!recovery_.isActive()) radioRetried_ = false;
    recovery_.interrupted(StreamRecovery::Cause::Stall, 0);
}

void MusicPlayback::leaveRadio()
{
    radio_.reset();
}

void MusicPlayback::loadPartyTrack(const std::string &party, Json track, double position)
{
    if (party.empty()) return;
    const Update update(*this);
    if (!party_) own_ = ownTrack();
    cancelFade();
    leaveRadio();
    leaveFiles();
    sources_.setParty(party);
    party_ = Party{.id = party, .track = std::move(track)};
    index_ = -1;
    unrecorded_ = false;
    showPlaying(false);
    begin(position, true);
}

void MusicPlayback::leaveParty()
{
    if (!party_) return;
    party_.reset();
    sources_.setParty({});
    setSpeed(1);
}

void MusicPlayback::endParty(bool restore)
{
    if (!party_) return;
    const Update update(*this);
    const std::optional<OwnTrack> own = std::exchange(own_, std::nullopt);
    stop();
    const int current = queue_->state().currentIndex;
    if (!restore || !own || trackAt(current) != own->id) return;
    startTrack(current, own->position, true);
    unrecorded_ = own->unrecorded;
}

void MusicPlayback::setSpeed(double speed)
{
    if (std::exchange(speed_, speed) == speed) return;
    const Update update(*this);
    player_.setSpeed(speed);
    change_.exactness = true;
}

std::optional<MusicPlayback::OwnTrack> MusicPlayback::ownTrack() const
{
    if (isBesideQueue() || index_ < 0 || state_ == MusicState::Idle || state_ == MusicState::Error) return std::nullopt;
    return OwnTrack{.id = track(), .position = position_, .unrecorded = unrecorded_};
}

void MusicPlayback::playFiles(Json::Array files, int index, double offset, bool paused)
{
    if (index < 0 || index >= sizeOf(files)) return;
    const Update update(*this);
    if (auto own = ownTrack()) own_ = std::move(own);
    cancelFade();
    leaveRadio();
    leaveParty();
    files_ = std::move(files);
    index_ = index;
    unrecorded_ = false;
    showPlaying(false);
    begin(offset, paused);
}

void MusicPlayback::leaveFiles()
{
    if (!playsFiles()) return;
    files_.clear();
    index_ = -1;
    setSpeed(1);
}

void MusicPlayback::returnToQueue()
{
    const Update update(*this);
    const QueueState &queue = queue_->state();
    if (queue.tracks.empty()) return;
    const bool isOwn = own_ && idOf(queue.tracks[static_cast<std::size_t>(queue.currentIndex)]) == own_->id;
    const double position = isOwn ? own_->position : 0;
    const bool unrecorded = !isOwn || own_->unrecorded;
    if (offeredQueue(Action::Load, queue.tracks, queue.currentIndex, false, position, true)) return;
    startTrack(queue.currentIndex, position, true);
    unrecorded_ = unrecorded;
}

void MusicPlayback::awaitPreparation(const std::string &file)
{
    if (file != track() || current_ != 0 || state_ == MusicState::Idle || state_ == MusicState::Error) return;
    setPreparing(true);
    // The server has answered, so nothing is interrupted any more.
    recovery_.cancel();
    updateStall();
}

void MusicPlayback::setPreparing(bool preparing)
{
    if (std::exchange(preparing_, preparing) != preparing) change_.waiting = true;
}

// What the player reports.

void MusicPlayback::started(ItemId id)
{
    if (!items_.contains(id)) return;
    if (fade_ && fade_->item == id) {
        fade_->started = true;
        return;
    }
    if (id != current_) {
        // The track left the queue just as the player moved on to it.
        if (items_[id].index < 0) return goOn();
        adopt(id);
    }
    started_ = true;
    change_.exactness = true;
    setState(paused_ ? MusicState::Paused : MusicState::Playing);
    updateStall();
    if (radio_) return;
    if (const Skipped skipped = std::exchange(skipped_, {}); !skipped.songs.empty()) errorMessage_ = skipped.message;
    else tellAboveLimit();
    recordPlay();
    measure(index_);
    prepareNext();
    extendFollowing();
}

void MusicPlayback::tellAboveLimit()
{
    if (toldAboveLimit_ || !sources_.exceedsLimit(track())) return;
    toldAboveLimit_ = true;
    errorMessage_ = kAboveLimit;
}

void MusicPlayback::settled(ItemId id)
{
    if (id == current_ && started_ && std::exchange(settling_, false)) change_.settled = true;
}

void MusicPlayback::moved(ItemId id, double position)
{
    if (id != current_ || !started_ || !std::isfinite(position)) return;
    position_ = std::max(0.0, position);
    change_.position = true;
    if (radio_ && position_ > kRadioPlayedAfterSeconds) radioPlayed_ = true;
    if (recovery_.isActive() && position_ > recovery_.position() + kRecoveredAfterSeconds) recovery_.cancel();
    maybeFade();
}

void MusicPlayback::durationFound(ItemId id, double duration)
{
    // An encode that is still running has none, so the catalogue's stays.
    if (!std::isfinite(duration) || duration <= 0) return;
    if (fade_ && fade_->item == id) fade_->duration = duration;
    // A player guesses the length of an MP3 file without a header, and the server has measured that of every spoken file.
    if (id != current_ || playsFiles()) return;
    duration_ = duration;
    change_.duration = true;
    maybeFade();
}

void MusicPlayback::sampleRateFound(ItemId id, int rate)
{
    if (fade_ && fade_->item == id) {
        fade_->sampleRate = rate;
        if (abilities_.processing) updateFollowingSound();
    }
    if (id != current_ || rate == sampleRate_ || loudness(track())) return;
    sampleRate_ = rate;
    updateSound();
}

void MusicPlayback::pausedByPlayer(ItemId id, bool paused)
{
    if (id != current_ || !started_ || paused_ == paused) return;
    paused_ = paused;
    change_.paused = change_.exactness = true;
    setState(paused ? MusicState::Paused : MusicState::Playing);
    pauseFade(paused);
    updateStall();
}

void MusicPlayback::waitingChanged(ItemId id, bool waiting)
{
    if (fade_ && fade_->item == id) fade_->waiting = waiting;
    if (id != current_) return;
    waiting_ = waiting;
    change_.waiting = true;
    updateStall();
}

void MusicPlayback::loading(ItemId id)
{
    // A station can send for ever and never play.
    if (id == current_ && !radio_) progressed();
}

void MusicPlayback::bufferWanted(BufferId id)
{
    std::set<BufferId> read;
    for (const auto &[number, item] : items_) read.insert(item.buffer);
    sources_.fill(id, read);
}

void MusicPlayback::ended(ItemId id, PlayerEnd end)
{
    if (!items_.contains(id)) return;
    if (fade_ && fade_->item == id) {
        // The current track plays to its end, and one that failed is tried again after it.
        if (end == PlayerEnd::Finished) fade_->ended = true;
        else giveUpFade();
        return;
    }
    // A paused station makes no sound, and resume() opens it again.
    if (radio_ && paused_) return release();
    // No other version of the track would sound either.
    if (end == PlayerEnd::NoOutput) return fail("No sound output could be opened. Check the audio output, then press play.");
    if (radio_) return radioDropped(end == PlayerEnd::Failed ? kRadioCannotPlay : "The radio stream ended.");
    if (fade_) {
        if (id == current_) fade_->currentEnd = end;
        return;
    }
    if (id != current_) {
        // An item that ends before it became the current one has failed.
        if (items_[id].index < 0) return;
        adopt(id);
    }
    if (end == PlayerEnd::NoPlaces) isPlaceless_ = true;
    if (end != PlayerEnd::Finished) return interrupted(StreamRecovery::Cause::Failure, position_);
    if (endedEarly()) {
        const bool failed = sources_.failure(track()) != nullptr;
        return interrupted(failed ? StreamRecovery::Cause::Failure : StreamRecovery::Cause::Stall, position_);
    }
    if (following_.empty()) goOn();
}

bool MusicPlayback::endedEarly()
{
    const std::string id = track();
    // Without an id the track has left the queue, and nothing can be opened again.
    if (id.empty()) return false;
    if (playsEncode()) return !sources_.isWhole(id);
    if (!reconnects() || duration_ <= 0 || position_ >= duration_ - kEndToleranceSeconds) return false;
    // A track that ends at the same place again is shorter than its duration says.
    const bool sameEnd = earlyEnd_ && std::abs(*earlyEnd_ - position_) < kEndToleranceSeconds;
    earlyEnd_ = position_;
    return !sameEnd;
}

// Interruptions.

void MusicPlayback::interrupted(StreamRecovery::Cause cause, double position)
{
    const std::string id = track();
    // Its original can still play where the server makes no encode within the limit.
    if (sources_.liftLimit(id)) return load(position);
    if (party_) {
        // The server gives the party's streams to its members in turn, so asking again at once does not help.
        const Failure *refusal = sources_.failure(id);
        if (refusal != nullptr && !refusal->reason.empty()) return fail(kCannotPlay, refusal->reason);
    } else if (client_.skipsRefused && sources_.isRefused(id)) {
        const Failure *refusal = sources_.failure(id);
        return refuse(refusal->message, refusal->reason);
    }
    addressExpired_ = sources_.forget(id);
    if (!reconnects()) return retrySource(position);
    const milliseconds prolonged = std::max(milliseconds(0), silence() - StreamRecovery::kStep);
    sources_.dropEncode(id);
    ++load_;
    ++plan_;
    release();
    position_ = position;
    change_.position = true;
    setState(paused_ ? MusicState::Paused : MusicState::Loading);
    recovery_.interrupted(cause, position, prolonged);
    if (paused_) recovery_.pause();
    updateStall();
}

void MusicPlayback::retrySource(double position)
{
    const bool isAgain = retriedAt_ && position <= *retriedAt_ + kRecoveredAfterSeconds;
    retries_ = isAgain ? retries_ + 1 : 0;
    // The address of a spoken file can also fail because the copy that the server made has gone, and the next answer has another.
    const int refusal = playsFiles() ? 1 : 0;
    if (retries_ > refusal) return fail(playsFiles() ? kFileCannotPlay : kCannotPlay);
    retriedAt_ = position;
    const std::string id = track();
    if (!addressExpired_ && retries_ == refusal) sources_.refuseFile(id);
    sources_.dropEncode(id);
    load(position);
}

void MusicPlayback::updateStall()
{
    const bool isSilent = !paused_ && !preparing_ && (state_ == MusicState::Loading || (state_ == MusicState::Playing && waiting_));
    if (!isSilent) silentSince_.reset();
    else if (!silentSince_) silentSince_ = loop_.now();
    const bool waits = radio_ ? state_ == MusicState::Loading : isSilent && reconnects() && !recovery_.isActive();
    if (!waits) stall_.stop();
    else if (!stall_.isActive()) stall_.start(radio_ ? kRadioStartsWithin : StreamRecovery::kStep);
}

void MusicPlayback::stalled()
{
    const Update update(*this);
    if (radio_) radioDropped(kRadioCannotPlay);
    else interrupted(StreamRecovery::Cause::Stall, position_);
}

void MusicPlayback::progressed()
{
    if (silence() >= kLongestSilence) return;
    recovery_.progressed();
    if (stall_.isActive()) stall_.start(StreamRecovery::kStep);
}

// The fade into the next track.

void MusicPlayback::maybeFade()
{
    if (!fades() || fade_ || fadeAsked_ || repeat() == RepeatMode::One || state_ != MusicState::Playing || !started_ || radio_
        || duration_ <= 0) {
        return;
    }
    const double length = std::min(playerPreferences_.crossfadeDuration, duration_);
    if (length <= 0 || duration_ - position_ > length + 1e-6) return;
    const int next = following(index_);
    if (next < 0) return;
    fadeAsked_ = true;
    sources_.resolve(songAt(next), scope_.callback([this, next, number = load_](const TrackSources::Address &address) {
        if (number != load_ || !fadeAsked_ || !address) return;
        const Update update(*this);
        startFade(next, *address);
    }));
}

void MusicPlayback::startFade(int next, const std::string &address)
{
    if (fade_) return;
    if (!fades() || state_ != MusicState::Playing || next != following(index_)) {
        fadeAsked_ = false;
        return;
    }
    PlayerItem item = newItem(trackAt(next), address, 0, next);
    item.level = 0;
    if (!player_.openBeside(item)) {
        items_.erase(item.id);
        fadeAsked_ = false;
        return;
    }
    const double length = std::min(playerPreferences_.crossfadeDuration, duration_ - position_);
    fade_ = Fade{.item = item.id, .length = std::max(milliseconds(1), milliseconds(std::llround(length * 1000))), .since = loop_.now()};
    fadeTimer_.repeat(kFadeTick);
    change_.crossfade = true;
}

void MusicPlayback::tickFade()
{
    const milliseconds passed = fade_->passed + (loop_.now() - fade_->since);
    fade_->progress = std::clamp(static_cast<double>(passed.count()) / static_cast<double>(fade_->length.count()), 0.0, 1.0);
    change_.crossfade = true;
    setFadeLevels();
    if (fade_->progress >= 1) finishFade();
}

void MusicPlayback::setFadeLevels()
{
    player_.setLevel(current_, levelOf(track()) * (1 - fade_->progress));
    player_.setLevel(fade_->item, levelOf(trackAt(items_[fade_->item].index)) * fade_->progress);
}

void MusicPlayback::pauseFade(bool paused)
{
    if (!fade_) return;
    player_.setPaused(fade_->item, paused);
    if (paused) {
        fade_->passed += loop_.now() - fade_->since;
        fadeTimer_.stop();
    } else {
        fade_->since = loop_.now();
        fadeTimer_.repeat(kFadeTick);
    }
}

void MusicPlayback::finishFade()
{
    fadeTimer_.stop();
    const Fade fade = *std::exchange(fade_, std::nullopt);
    player_.close(std::exchange(open_, fade.item));
    current_ = fade.item;
    std::erase_if(items_, [&](const auto &item) { return item.first != fade.item; });
    ++plan_;
    index_ = items_[current_].index;
    errorMessage_.clear();
    fadeAsked_ = false;
    started_ = fade.started;
    settling_ = !fade.started;
    waiting_ = fade.waiting;
    unrecorded_ = true;
    retriedAt_.reset();
    earlyEnd_.reset();
    isPlaceless_ = false;
    recovery_.cancel();
    position_ = std::max(0.0, player_.position(current_));
    duration_ = fade.duration > 0 ? fade.duration : durationOf(currentTrack());
    if (fade.sampleRate > 0) sampleRate_ = fade.sampleRate;
    setState(started_ ? MusicState::Playing : MusicState::Loading);
    updateStall();
    showIndex(index_);
    change_.track = change_.position = change_.duration = change_.crossfade = true;
    player_.setLevel(current_, levelOf(track()));
    updateSound();
    if (!started_) return;
    tellAboveLimit();
    recordPlay();
    measure(index_);
    prepareNext();
    if (fade.ended) goOn();
}

void MusicPlayback::cancelFade()
{
    if (!fade_) return;
    fadeTimer_.stop();
    const ItemId item = std::exchange(fade_, std::nullopt)->item;
    player_.close(item);
    items_.erase(item);
    player_.setLevel(current_, levelOf(track()));
    change_.crossfade = true;
}

void MusicPlayback::giveUpFade()
{
    if (!fade_) return;
    const std::optional<PlayerEnd> end = fade_->currentEnd;
    cancelFade();
    if (end) ended(current_, *end);
}

// The sound.

void MusicPlayback::setAudioPreferences(const AudioPreferences &preferences)
{
    if (audioPreferences_ == preferences) return;
    const Update update(*this);
    const bool normalizesNow = preferences.normalizationEnabled && !audioPreferences_.normalizationEnabled;
    audioPreferences_ = preferences;
    change_.preferences = true;
    updateSound();
    if (!normalizesNow || current_ == 0 || isBesideQueue()) return;
    // An app may have left them unmeasured, because nobody would have heard it.
    measure(index_);
    prepareNext();
}

bool MusicPlayback::isProcessed() const
{
    const AudioPreferences &audio = audioPreferences_;
    return audio.equalizerEnabled || audio.normalizationEnabled || audio.compressionEnabled || audio.stereoEnabled
        || audio.crossfeedEnabled || audio.loudnessContourEnabled || fades() || std::abs(audio.masterGain) > 1e-9;
}

std::vector<SoundStage> MusicPlayback::soundOf(const std::string &track, int sampleRate) const
{
    if (!abilities_.processing || !isProcessed()) return {};
    const auto measured = loudness(track);
    const int rate = measured && measured->sampleRate > 0 ? measured->sampleRate : sampleRate;
    return soundStages(audioPreferences_, measured, rate, volume_ * 100);
}

double MusicPlayback::levelOf(const std::string &track) const
{
    if (abilities_.processing) return 1;
    const double gain = client::normalizationGainDb(audioPreferences_, loudness(track)) + audioPreferences_.masterGain;
    return std::min(1.0, std::pow(10, gain / 20));
}

void MusicPlayback::updateSound()
{
    const std::string id = track();
    normalizationGainDb_ = client::normalizationGainDb(audioPreferences_, loudness(id));
    sound_ = soundOf(id, sampleRate_);
    change_.sound = change_.exactness = true;
    if (abilities_.exclusiveOutput && exclusive_ == isProcessed()) {
        exclusive_ = !exclusive_;
        player_.setExclusive(exclusive_);
        // The player has opened the songs that follow for the other mode.
        if (!following_.empty()) replanFollowing();
    }
    if (current_ == 0) return;
    if (abilities_.processing) {
        player_.setSound(current_, sound_);
        updateFollowingSound();
    } else if (fade_) setFadeLevels();
    else player_.setLevel(current_, levelOf(id));
}

void MusicPlayback::updateFollowingSound()
{
    const auto update = [this](ItemId id, int rate) { player_.setSound(id, soundOf(trackAt(items_[id].index), rate)); };
    for (const ItemId id : following_) update(id, sampleRate_);
    if (fade_) update(fade_->item, fade_->sampleRate > 0 ? fade_->sampleRate : sampleRate_);
}

bool MusicPlayback::isExact() const
{
    return exclusive_ && speed_ == 1 && (state_ == MusicState::Playing || state_ == MusicState::Paused) && player_.isExact(current_);
}

std::vector<std::string> MusicPlayback::unavailableSettings() const
{
    std::vector<std::string> names;
    if (!abilities_.processing) names = {"eq", "compressor", "stereo", "crossfeed", "loudness"};
    // The contour follows the volume, which stays the same here.
    else if (deviceSetsVolume()) names = {"loudness"};
    if (meter_ == nullptr) names.emplace_back("normalization");
    if (!abilities_.secondItem) names.emplace_back("crossfade");
    return names;
}

LoudnessCache &MusicPlayback::measurements() const
{
    if (measurements_) return *measurements_;
    measurements_.emplace();
    const auto stored = storage_.read(kLoudnessEntry);
    if (!stored) log_.warning("The measured loudness could not be read: " + stored.error());
    else if (*stored) measurements_ = LoudnessCache(Json::parse(**stored).value_or(Json()));
    return *measurements_;
}

void MusicPlayback::measure(int index)
{
    const std::string id = trackAt(index);
    if (id.empty() || playsFiles() || loudness(id)) return;
    sources_.resolve(songAt(index), scope_.callback([this, id](const TrackSources::Address &address) {
        if (address) measure(id, *address);
    }));
}

void MusicPlayback::measure(const std::string &track, const std::string &address)
{
    // The meter opens the address itself, and only this client can request an encode.
    if (meter_ == nullptr || address.empty() || loudness(track) || !measuring_.insert(track).second) return;
    meter_->measure(address, metering_.callback([this, track](const std::optional<Loudness> &loudness) {
        const Update update(*this);
        measured(track, loudness);
    }));
}

void MusicPlayback::measured(const std::string &track, const std::optional<Loudness> &loudness)
{
    measuring_.erase(track);
    if (!loudness) return;
    LoudnessCache &all = measurements();
    all.store(track, *loudness);
    if (const auto written = storage_.write(kLoudnessEntry, all.toJson().dump()); !written) {
        log_.warning("The measured loudness could not be saved: " + written.error());
    }
    change_.measuredTrack = track;
    if (track != this->track()) {
        if (abilities_.processing) updateFollowingSound();
        return;
    }
    if (loudness->sampleRate > 0) sampleRate_ = loudness->sampleRate;
    updateSound();
}

} // namespace baander::client
