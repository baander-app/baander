#include "baander/client/playback/spoken_controls.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/url.h"

#include <algorithm>
#include <chrono>
#include <cmath>
#include <memory>
#include <utility>

namespace baander::client {

namespace {

using std::chrono::minutes;

/** After a shorter pause play goes on at once, without a look at what other apps have reported. */
constexpr minutes kShortPause{1};
/** This device dates its last report when play stops, up to about this long after the last position that it heard. */
constexpr seconds kSameMoment{1};
/** Play begins with what this device knows when the server takes longer. */
constexpr seconds kResumePatience{3};
/** Positions come at least twice in a second, at a speed of up to 3. A larger step is a jump. */
constexpr double kLargestStep = 5;
/** The end of a chapter that is closer than this is awaited exactly. */
constexpr double kNearSeconds = 1;
constexpr double kNormalSpeed = 1;

} // namespace

SpokenControls::SpokenControls(Loop &loop, const DevicePlayers &players, const PlaybackCoordinator::Parts &parts,
                               const PlaybackCoordinator &coordinator)
    : loop_(loop)
    , players_(players)
    , parts_(parts)
    , coordinator_(coordinator)
    , sleepTimer_(loop, [this] { tickSleep(); })
    , chapterEnd_(loop, [this] { fallAsleep(); })
{
    scope_.connect(players_.spoken.changed, [this] { follow(); });
    scope_.connect(players_.spoken.positionChanged, [this] { followPosition(); });
    scope_.connect(parts_.session.changed, [this] { follow(); });
    scope_.connect(parts_.session.positionChanged, [this] { followPosition(); });
    scope_.connect(parts_.session.failed, [this](const std::string &) {
        if (std::exchange(requestedRate_, std::nullopt)) changed();
    });
    scope_.connect(players_.authority.steered, [this] {
        if (!keepsStart_) dropStart();
    });
    scope_.connect(players_.authority.ownerChanged, [this] {
        if (players_.authority.owner() == PlaybackOwner::Party) dropStart();
    });
}

// What is open

bool SpokenControls::isRemote() const
{
    return parts_.session.isRemote() && !parts_.party.playsHere() && !players_.music.radio();
}

const SpokenItem *SpokenControls::item() const
{
    const std::optional<SpokenItem> &open = isRemote() ? parts_.session.spokenItem() : players_.spoken.item();
    return open ? &*open : nullptr;
}

double SpokenControls::position() const
{
    return std::max(0.0, isRemote() ? parts_.session.position() : players_.spoken.position());
}

double SpokenControls::rate() const
{
    return requestedRate_.value_or(isRemote() ? parts_.session.rate() : players_.spoken.rate());
}

bool SpokenControls::isPlaying() const
{
    return resumes_ || isUnderWay();
}

bool SpokenControls::isUnderWay() const
{
    if (isRemote()) return parts_.session.isPlaying();
    const MusicState state = players_.spoken.state();
    return state == MusicState::Playing || state == MusicState::Loading;
}

bool SpokenControls::isHeard() const
{
    return isRemote() ? parts_.session.isPlaying() : players_.spoken.state() == MusicState::Playing && !players_.music.isSettling();
}

void SpokenControls::follow()
{
    const SpokenItem *open = item();
    const PlaybackSessionClient &session = parts_.session;
    // Another device plays already, or the listener has moved the playback, and nothing is left to begin.
    if (resumes_ && (!session.awaitsPlayback() || (isRemote() && session.isPlaying()))) endResuming();
    // It moves between two devices, or the other one has yet to say what it is called.
    if (open == nullptr && (!session.transferState().empty() || (isRemote() && session.remoteKind() == "spoken"))) return;
    const std::string id = open == nullptr ? std::string() : open->publicId;
    if (std::exchange(shown_, id) != id) {
        heardAt_.reset();
        if (!id.empty() && std::exchange(placed_, {}) == id) heardAt_ = loop_.wallNow();
        requestedRate_.reset();
        sleep_.reset();
        sleepTimer_.stop();
        endResuming();
        rating_.restart();
    }
    if (requestedRate_ && parts_.session.rate() == *requestedRate_) requestedRate_.reset();
    // Without a chapter to come, the timer would wait for one of the next listening.
    if (open != nullptr && sleep_ && !sleep_->minutes && !isPlaying() && position() >= open->duration) sleep_.reset();
    auto tell = scope_.callback([this] { changed(); });
    followPosition();
    tell();
}

void SpokenControls::followPosition()
{
    if (item() == nullptr) return chapterEnd_.stop();
    const double before = std::exchange(heardTo_, position());
    if (isHeard()) heardAt_ = loop_.wallNow();
    awaitChapterEnd(before);
}

// Starting an item

void SpokenControls::readHeard(const SpokenItem &item, milliseconds patience, std::function<void(const std::expected<Heard, Failure> &)> done)
{
    ApiClient *api = coordinator_.account().api;
    if (api == nullptr) return done(refused("no_client", kNoClient));
    ApiRequest request = getRequest(listenedItemPath(item));
    request.inactivityTimeout = patience;
    auto note = scope_.callback([this, id = item.publicId](const Heard &heard) { show_ = {.episodeId = id, .showId = heard.showId}; });
    fetch(loop_, *api, std::move(request), [](const Json &answer) -> std::optional<Heard> {
        const Json &data = answer["data"];
        const Json &listening = data["listening"];
        if (!listening.isObject()) return std::nullopt;
        const auto time = listening["position"]["timeMs"].maybeNumber();
        return Heard{
            .title = data["title"].string(),
            .showId = data["show"]["publicId"].string(),
            .seconds = time ? std::optional(*time / 1000) : std::nullopt,
            .at = parseIsoTime(listening["updatedAt"].string()),
            .speed = listening["speed"].maybeNumber(),
        };
    }, [note = std::move(note), done = std::move(done)](const std::expected<Heard, Failure> &heard) mutable {
        if (heard) note(*heard);
        done(heard);
    });
}

void SpokenControls::readDefaultSpeed(std::function<void(double)> done)
{
    ApiClient *api = coordinator_.account().api;
    if (api == nullptr) return done(kNormalSpeed);
    api->send(getRequest("/api/user/settings"), [done = std::move(done)](const ApiAnswer &answer) {
        done(answer.ok() ? defaultSpeechSpeed(answer.json()["data"]) : kNormalSpeed);
    });
}

double SpokenControls::resumeTime(const Heard &heard) const
{
    if (!heard.seconds) return 0;
    return heard.at ? timeAfterPause(*heard.seconds, loop_.wallNow() - *heard.at) : *heard.seconds;
}

void SpokenControls::dropStart()
{
    starting_.restart();
    placed_.clear();
    endStart(overtaken());
}

void SpokenControls::endStart(const std::expected<void, Failure> &outcome)
{
    if (const auto start = std::exchange(waiting_, std::nullopt); start && start->done) start->done(outcome);
}

void SpokenControls::pauseStart(const std::function<void()> &pausePresent)
{
    waiting_->paused = true;
    auto end = scope_.callback([this, before = std::exchange(keepsStart_, true)] { keepsStart_ = before; });
    pausePresent();
    end();
}

void SpokenControls::prepareStart(const std::string &publicId, std::optional<double> seconds, Done done, Start start)
{
    players_.authority.steer();
    dropStart();
    if (endResuming()) changed();
    waiting_ = WaitingStart{.done = std::move(done)};
    const auto go = [this, start = std::move(start)](PlaybackIntent intent) {
        const auto waited = std::exchange(waiting_, std::nullopt);
        intent.paused = waited->paused;
        start(intent, waited->done);
    };
    const auto fail = [this](const Failure &failure) { endStart(std::unexpected(failure)); };
    const auto resume = [this, publicId, seconds, go, fail](const std::expected<Heard, Failure> &heard) {
        // Play from the beginning would overwrite a position that the server could not tell.
        if (!heard) return fail(heard.error());
        PlaybackIntent intent;
        intent.action = PlaybackIntent::Action::Load;
        intent.media = spokenMedia(publicId);
        intent.title = heard->title;
        intent.value = seconds.value_or(resumeTime(*heard));
        intent.rate = heard->speed;
        if (seconds) placed_ = publicId;
        if (intent.rate) return go(intent);
        readDefaultSpeed(starting_.callback([intent, go](double speed) mutable {
            intent.rate = speechSpeed(speed);
            go(intent);
        }));
    };
    // Only the item tells whether it is a book or an episode, for which the server keeps the places apart.
    players_.spoken.read(publicId, starting_.callback([this, resume, fail](const std::expected<SpokenItem, Failure> &item) {
        if (!item) return fail(item.error());
        readHeard(*item, {}, starting_.callback(resume));
    }));
}

void SpokenControls::start(const std::string &publicId, std::optional<double> seconds, Done done)
{
    const SpokenItem *open = item();
    if (open != nullptr && open->publicId == publicId && !(isRemote() && parts_.session.playsChoicesHere())) {
        players_.authority.steer();
        if (seconds) playAt(std::clamp(*seconds, 0.0, open->duration));
        else if (!isPlaying()) play();
        if (done) done({});
        return;
    }
    prepareStart(publicId, seconds, std::move(done), [this](const PlaybackIntent &start, const Done &loaded) { load(start, loaded); });
}

void SpokenControls::startOn(const std::string &incarnationId, const std::string &publicId, std::optional<double> seconds, Done done)
{
    prepareStart(publicId, seconds, std::move(done), [this, incarnationId](const PlaybackIntent &start, const Done &loaded) {
        PlaybackSessionClient &session = parts_.session;
        if (session.isThisDevice(incarnationId)) return session.startHere([&] { load(start, loaded); });
        session.startOn(incarnationId, start);
        if (loaded) loaded({});
    });
}

void SpokenControls::load(const PlaybackIntent &start, const Done &done)
{
    if (!players_.authority.offer(start)) {
        return players_.spoken.start(start.media["publicId"].string(), start.value, start.rate.value_or(kNormalSpeed), start.paused, done);
    }
    if (done) done({});
}

// The open item

bool SpokenControls::offered(PlaybackIntent::Action action, double value) const
{
    PlaybackIntent intent;
    intent.action = action;
    intent.value = value;
    return players_.authority.offer(intent);
}

void SpokenControls::play()
{
    players_.authority.steer();
    const SpokenItem *open = item();
    if (open == nullptr || resumes_) return;
    const double time = position();
    const auto pause = heardAt_.transform([this](WallTime heard) { return loop_.wallNow() - heard; });
    // One that has ended begins again by itself.
    if (time >= open->duration || (pause && *pause < kShortPause)) return playFrom(time);
    resumes_ = true;
    parts_.session.setPlaybackAwaited(true);
    auto tell = scope_.callback([this] { changed(); });
    readHeard(*open, kResumePatience, resuming_.callback([this, time, heardAt = heardAt_](const std::expected<Heard, Failure> &heard) {
        // The report of this device is no news, also when the server took it as the end of the item.
        const std::optional<WallTime> known = isRemote() ? heardAt : std::max(heardAt, players_.spoken.reportedAt());
        const bool isNewer = heard && heard->at && (!heardAt || *heard->at > *known + kSameMoment);
        const double stopped = isNewer ? heard->seconds.value_or(0) : time;
        double from = isNewer ? resumeTime(*heard) : heardAt ? timeAfterPause(time, loop_.wallNow() - *heardAt) : time;
        double wayBack = stopped - from;
        if (const SpokenItem *present = item()) {
            for (const Move &move : std::exchange(moves_, {})) {
                const auto place = move(*present, from, std::exchange(wayBack, 0));
                from = std::clamp(place.value_or(from), 0.0, present->duration);
            }
        }
        playFrom(from);
    }));
    tell();
}

bool SpokenControls::endResuming()
{
    resuming_.restart();
    moves_.clear();
    parts_.session.setPlaybackAwaited(false);
    return std::exchange(resumes_, false);
}

void SpokenControls::playFrom(double seconds)
{
    endResuming();
    const SpokenItem *open = item();
    if (open == nullptr) return;
    heardAt_ = loop_.wallNow();
    if (seconds == position()) {
        if (!offered(PlaybackIntent::Action::Play)) players_.spoken.play();
        return;
    }
    PlaybackIntent start;
    start.action = PlaybackIntent::Action::Load;
    start.media = spokenMedia(open->publicId);
    start.title = open->title;
    start.value = seconds;
    start.rate = rate();
    start.goesOn = true;
    if (!players_.authority.offer(start)) players_.spoken.open(SpokenItem(*open), seconds, *start.rate, false);
}

void SpokenControls::playAt(double seconds)
{
    if (isPlaying()) seek(seconds);
    else playFrom(seconds);
}

void SpokenControls::pause()
{
    players_.authority.steer();
    auto tell = scope_.callback([this, waited = endResuming()] {
        if (waited) changed();
    });
    if (!offered(PlaybackIntent::Action::Pause)) players_.spoken.pause();
    tell();
}

void SpokenControls::togglePause()
{
    if (isPlaying()) pause();
    else play();
}

void SpokenControls::seek(double seconds)
{
    players_.authority.steer();
    const SpokenItem *open = item();
    if (open == nullptr || !std::isfinite(seconds)) return;
    const double target = std::clamp(seconds, 0.0, open->duration);
    // Play waited only to hear from where.
    if (resumes_) return playFrom(target);
    heardAt_ = loop_.wallNow();
    if (!offered(PlaybackIntent::Action::Seek, target)) players_.spoken.seek(target);
}

void SpokenControls::go(Move move)
{
    const SpokenItem *open = item();
    if (open == nullptr) return;
    if (!resumes_) {
        if (const auto place = move(*open, position(), 0)) seek(*place);
        return;
    }
    players_.authority.steer();
    // Another app may have led the listener far from the place that is shown.
    moves_.push_back(std::move(move));
}

void SpokenControls::skip(double seconds)
{
    if (std::isfinite(seconds)) go([seconds](const SpokenItem &, double from, double) { return from + seconds; });
}

void SpokenControls::previousChapter()
{
    go([](const SpokenItem &open, double from, double wayBack) { return open.previousChapter(from + wayBack); });
}

void SpokenControls::nextChapter()
{
    go([](const SpokenItem &open, double from, double wayBack) { return open.nextChapter(from + wayBack); });
}

void SpokenControls::playChapter(int index)
{
    players_.authority.steer();
    const SpokenItem *open = item();
    if (open == nullptr || index < 0 || std::cmp_greater_equal(index, open->chapters.size())) return;
    playAt(open->chapter(index).start);
}

void SpokenControls::returnToMusic()
{
    players_.authority.steer();
    if (item() != nullptr || (isRemote() && parts_.session.remoteKind() == "spoken")) players_.music.returnToQueue();
}

void SpokenControls::setRate(double rate)
{
    const SpokenItem *open = item();
    if (open == nullptr || !std::isfinite(rate)) return;
    const double chosen = speechSpeed(rate);
    rating_.restart();
    const auto saveAtShow = [this, chosen](const std::string &showId) {
        if (!showId.empty()) saveSpeed("/api/podcasts/shows/" + percentEncoded(showId), chosen);
    };
    if (!open->isEpisode()) {
        saveSpeed(listenedItemPath(*open), chosen);
    } else if (show_.episodeId == open->publicId) {
        saveAtShow(show_.showId);
    } else {
        readHeard(*open, {}, rating_.callback([saveAtShow](const std::expected<Heard, Failure> &heard) {
            if (heard) saveAtShow(heard->showId);
        }));
    }
    changeRate(chosen);
}

void SpokenControls::changeRate(double rate)
{
    chapterEnd_.stop();
    if (offered(PlaybackIntent::Action::Rate, rate)) requestedRate_ = rate;
    else players_.spoken.setRate(rate);
    changed();
}

void SpokenControls::saveSpeed(std::string path, double speed)
{
    QueuedReport report{.path = std::move(path) + "/speed", .body = Json::object({{"speed", speed}}), .method = "PUT"};
    const PlaybackAccount &account = coordinator_.account();
    if (account.reports != nullptr) account.reports->add(std::move(report));
    else if (account.api != nullptr) account.api->send(jsonRequest(report.method, report.path, report.body), [](const ApiAnswer &) {});
}

void SpokenControls::followShow(const std::string &showId)
{
    const SpokenItem *open = item();
    if (open == nullptr || !open->isEpisode()) return;
    rating_.restart();
    readHeard(*open, {}, rating_.callback([this, showId](const std::expected<Heard, Failure> &heard) {
        if (!heard || heard->showId != showId) return;
        if (heard->speed) return changeRate(*heard->speed);
        readDefaultSpeed(rating_.callback([this](double speed) { changeRate(speechSpeed(speed)); }));
    }));
}

// The sleep timer

void SpokenControls::sleepAfter(int length)
{
    if (item() == nullptr || !std::ranges::contains(kSleepMinutes, length)) return;
    sleep_ = SleepTimer{.minutes = length};
    sleepsAt_ = loop_.now() + minutes(length);
    chapterEnd_.stop();
    tickSleep();
}

void SpokenControls::sleepAtChapterEnd()
{
    if (item() == nullptr) return;
    sleep_ = SleepTimer{.minutes = std::nullopt};
    sleepTimer_.stop();
    awaitChapterEnd(heardTo_);
    changed();
}

void SpokenControls::stayAwake()
{
    sleepTimer_.stop();
    chapterEnd_.stop();
    if (std::exchange(sleep_, std::nullopt)) changed();
}

void SpokenControls::tickSleep()
{
    const milliseconds left = sleepsAt_ - loop_.now();
    if (left <= milliseconds(0)) return fallAsleep();
    const auto begun = std::chrono::ceil<minutes>(left);
    sleep_->minutesLeft = static_cast<int>(begun.count());
    sleepTimer_.start(left - (begun - minutes(1)));
    changed();
}

void SpokenControls::awaitChapterEnd(double before)
{
    // A position holds for the moment at which it came.
    if (chapterEnd_.isActive() && before == heardTo_ && isUnderWay()) return;
    chapterEnd_.stop();
    const SpokenItem *open = item();
    if (open == nullptr || !sleep_ || sleep_->minutes || !isUnderWay()) return;
    const bool isJump = heardTo_ < before || heardTo_ - before > kLargestStep;
    const double end = open->chapterAt(isJump ? heardTo_ : before).end;
    // The last chapter ends with the item, where play stops by itself.
    if (end >= open->duration) return;
    const double left = (end - heardTo_) / rate();
    if (left <= 0) fallAsleep();
    else if (left < kNearSeconds) chapterEnd_.start(milliseconds(std::llround(std::ceil(left * 1000))));
}

void SpokenControls::fallAsleep()
{
    const bool stops = isPlaying();
    auto pauses = scope_.callback([this] { pause(); });
    stayAwake();
    if (stops) pauses();
}

} // namespace baander::client
