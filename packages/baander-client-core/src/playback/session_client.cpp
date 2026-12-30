#include "baander/client/playback/session_client.h"

#include "baander/client/api/failure.h"
#include "baander/client/api/fetch.h"

#include <algorithm>
#include <array>
#include <cmath>
#include <functional>
#include <iterator>
#include <utility>

namespace baander::client {

namespace {

constexpr std::string_view kMayStillPlay =
    " does not answer, and it may still be playing. Stop it there, or choose Play here anyway.";
constexpr const char *kConnectionLost = "Connection lost. Remote playback may still be active.";
constexpr const char *kUncertain = "Playback at the destination is uncertain. Confirm it stopped before resuming here.";
constexpr const char *kOtherPlays = "Another device is playing too. Stop playback on one of them first.";
constexpr const char *kMoving = "Playback is moving to another device. Try again in a moment.";
constexpr const char *kUnanswered = "The destination did not answer the playback request. Nothing changed there; try again.";

/** Of media. A device declares them among its other capabilities. */
constexpr std::array<std::string_view, 3> kKinds{"song", "video", "spoken"};
constexpr int kMaxRebuilds = 3;
constexpr int kMaxRecoveryAttempts = 3;
/** How long a request refused because of an unconfirmed device is started once that hold ends. */
constexpr seconds kRemember{120};
constexpr seconds kRefusedPublication{30};
/** Going back restarts a track that has played for longer. */
constexpr double kRestartAfterSeconds = 3;
/** A position further from the reported one than playing explains is a seek. */
constexpr double kPositionJumpSeconds = 2.5;
constexpr milliseconds kClockStep{500};
/** Every device reports its place each ten seconds, so one that plays is somewhere else after this time. */
constexpr seconds kNewsDue{12};

double secondsOf(MonotonicTime::duration time)
{
    return std::chrono::duration<double>(time).count();
}

Json named(const char *action)
{
    return Json::object({{"action", action}});
}

Json idsOf(const std::vector<std::string> &songs)
{
    Json ids = Json::array();
    for (const std::string &id : songs) ids.append(id);
    return ids;
}

Json idsOf(const Json::Array &tracks)
{
    Json ids = Json::array();
    for (const Json &track : tracks) ids.append(track["publicId"].string());
    return ids;
}

bool sameMedia(const Json &a, const Json &b)
{
    return a["kind"] == b["kind"] && a["publicId"] == b["publicId"];
}

bool isSong(const Json &media)
{
    return media["kind"].string() == "song";
}

/** A video, a book or an episode, which the music queue waits for. */
bool isBesideQueue(const Json &media)
{
    return media.isObject() && !isSong(media);
}

bool isSpoken(const Json &media)
{
    return media["kind"].string() == "spoken";
}

/** The server leaves both out at their defaults. */
std::pair<std::string, std::int64_t> subtitlesOf(const Json &video)
{
    return {video["selectedSubtitleKey"].string("off"), video["subtitleOffsetMs"].integer()};
}

/** Whether the listener picked something new, unlike what goes on or comes back. */
bool isChoice(const PlaybackIntent &intent)
{
    return intent.action == PlaybackIntent::Action::Load && !intent.keepState && !intent.comesBack && !intent.goesOn;
}

/** Whether the destination is one the server lets go on the listener's word. */
bool answersForItsPlayer(const Json &destination)
{
    const std::string kind = destination["kind"].string("browser");
    return kind == "browser" || kind == "tv" || kind == "mobile";
}

/** Why a destination refused, or `otherwise` for a reason that has no sentence of its own. */
std::string refusalText(std::string_view reason, const char *otherwise)
{
    if (reason == "declined_at_destination") return "The destination declined.";
    if (reason == "destination_busy") return "The destination is busy.";
    if (reason == "media_unavailable") return "The destination cannot reach this title.";
    return otherwise;
}

std::string controlFailure(std::string_view outcome, std::string_view reason)
{
    if (outcome == "superseded") return "The playback request was superseded.";
    if (outcome == "never_effective") return kUnanswered;
    return refusalText(reason, "The destination rejected the playback request.");
}

/** Adds the title of an intent to a request that starts it. */
Json withTitle(Json body, const PlaybackIntent &intent, const Json &media, double position, const char *state)
{
    body.set("media", media).set("position", position).set("desiredState", state);
    if (!intent.tracks.empty()) body.set("queue", idsOf(intent.tracks)).set("currentTrackIndex", intent.index);
    body.setPresent("rate", intent.rate);
    return body;
}

/** Whether the server may have carried out the request without this client hearing how. */
bool isUnanswered(const ApiAnswer &answer)
{
    return answer.error != HttpError::None || answer.status == 425 || isTransientStatus(answer.status);
}

Json withoutPosition(Json body)
{
    body.remove("position");
    return body;
}

} // namespace

/**
 * The player as the session's endpoint sees it. Commands that only confirm a publication find their
 * effect already there, and nothing of the session reaches the player while a party leads.
 */
class PlaybackSessionClient::SessionPlayer final : public PlaybackAdapter
{
public:
    explicit SessionPlayer(PlaybackSessionClient &client) : client_(client) {}

    void prepare(const PlaybackCommand &command, Done done) override
    {
        if (partyLeads()) done(std::unexpected("destination_busy"));
        else if (client_.isPublication(command)) done(alreadyDone(command));
        else client_.player_.prepare(command, std::move(done));
    }

    void quiesce(Done done) override
    {
        const PlaybackContent content = client_.player_.content();
        if (partyLeads() || !content.loaded) return done(stoppedAt(client_.session()["position"].number()));
        // Otherwise the destination has prepared something else than what plays here now.
        if (!client_.sessionHolds(content)) return done(std::unexpected("unknown"));
        client_.player_.quiesce(std::move(done));
    }

    void execute(const PlaybackCommand &command, Done done) override
    {
        if (partyLeads()) {
            if (command.type == "stop" || command.type == "observe") done(observe());
            else done(std::unexpected("destination_busy"));
        } else if (client_.isPublication(command)) {
            done(alreadyDone(command));
        } else {
            client_.player_.execute(command, std::move(done));
        }
    }

    void stop(Done done) override { client_.player_.stop(std::move(done)); }
    PlaybackObservation observe() override { return partyLeads() ? stoppedAt(client_.lastPosition_) : client_.player_.observe(); }
    PlaybackContent content() override { return client_.player_.content(); }
    void dropPreparation() override { client_.player_.dropPreparation(); }

    void silenceLostPlayback() override
    {
        // Something started here since the session last named this device is not the session's.
        if (client_.playsOnBySession()) client_.player_.silenceLostPlayback();
    }

private:
    bool partyLeads() const { return client_.authority_.owner() == PlaybackOwner::Party; }

    static PlaybackObservation stoppedAt(double position)
    {
        return {.state = "stopped", .position = position, .volume = {}};
    }

    PlaybackObservation alreadyDone(const PlaybackCommand &command) const
    {
        PlaybackObservation observation = client_.player_.observe();
        // A track that is still loading reaches the published state by itself.
        if (observation.state == "unknown") observation.state = command.payload["desiredState"].string();
        return observation;
    }

    PlaybackSessionClient &client_;
};

PlaybackSessionClient::PlaybackSessionClient(Loop &loop, Log &log, PlaybackAuthority &authority, PlaybackAdapter &player,
                                             SongLookup &songs, RecoveryStore &store, PlaybackDevice device,
                                             PlaybackSessionTimings timings)
    : loop_(loop)
    , log_(log)
    , authority_(authority)
    , player_(player)
    , songs_(songs)
    , store_(store)
    , timings_(timings)
    , isCarried_(device.kind == "mobile")
    , sessionPlayer_(std::make_unique<SessionPlayer>(*this))
    , endpoint_(loop)
    , retryTimer_(loop, [this] { act([this] { pollRunning(); }); })
    , publishTimer_(loop, [this] { act([this] { publish(); }); })
    , leavingTimer_(loop, [this] {
        act([this] {
            if (leaving_ == Leaving::Telling) reportLeaving();
            endLeaving();
        });
    })
    , clockTimer_(loop, [this] { positionChanged(); })
    , recoveryTimer_(loop, [this] { act([this] { startRecovery(); }); })
{
    endpoint_.configure(std::move(device), store_.tabId());
    if (store_.isPersistent()) endpoint_.setRecoveryTab(store_.tabId());
    endpoint_.setAdapter(sessionPlayer_.get());

    scope_.connect(endpoint_.snapshotChanged, [this] { act([this] { handleSnapshot(); }); });
    scope_.connect(endpoint_.registered, [this] { act([this] { handleRegistered(); }); });
    scope_.connect(endpoint_.socketClosed, [this] { act([this] { handleSocketClosed(); }); });
    scope_.connect(endpoint_.failed, [this](const std::string &message) {
        log_.warning("Playback session: " + message);
        if (!endpoint_.kindRefusal().empty()) act([this] { changed_ = true; });
    });
    scope_.connect(authority_.ownerChanged, [this] {
        if (authority_.owner() != PlaybackOwner::Party) return publishTimer_.start(timings_.publish);
        // The party took the player, so the session is told that its own playback has ended.
        sessionPlaysHere_ = false;
        endpoint_.sendObserve();
    });
}

PlaybackSessionClient::~PlaybackSessionClient()
{
    // The authority may still have a handler that a notice was to take back.
    authority_.release(PlaybackOwner::Remote);
}

void PlaybackSessionClient::act(const std::function<void()> &step)
{
    if (std::exchange(acting_, true)) return step();
    bool more = true;
    auto next = scope_.callback([this, &more] {
        if (notices_.empty() && std::exchange(changed_, false)) notify([this] { changed(); });
        acting_ = more = !notices_.empty();
        if (!more) return;
        const std::function<void()> notice = std::move(notices_.front());
        notices_.pop_front();
        notice();
    });
    step();
    // A listener that destroys the client leaves `more` as it was set here.
    while (std::exchange(more, false)) next();
}

// Joining and leaving

void PlaybackSessionClient::attach(ApiClient &api, const std::string &account, LiveSocket &socket)
{
    if (api_ == &api && account_ == account && socket_ == &socket) return;
    act([&] {
        leave();
        api_ = &api;
        account_ = account;
        socket_ = &socket;
        changed_ = true;
        const Json record = store_.load(account);
        if (!record["checkpoint"]["media"].isObject()) {
            endpointAttached_ = true;
            return endpoint_.attach(api, socket);
        }
        recoveryRecord_ = record;
        recovery_ = Recovery::Waiting;
        awaitsSpoken_ = isSpoken(record["checkpoint"]["media"]);
        attachment_.connect(socket.connected, [this] { act([this] { recoverOverNewConnection(); }); });
        if (socket.isConnected()) startRecovery();
    });
}

void PlaybackSessionClient::leave(std::function<void()> done)
{
    if (api_ == nullptr) {
        if (done) scope_.post(loop_, std::move(done));
        return;
    }
    act([&] {
        endpoint_.close(positionHere(), scope_.callback([this, account = account_, incarnation = ownIncarnation(), done](bool ok) {
            if (ok) store_.remove(account, incarnation);
            if (done) done();
        }));
        reset();
    });
}

void PlaybackSessionClient::detach()
{
    if (api_ != nullptr) act([this] { reset(); });
}

void PlaybackSessionClient::reset()
{
    attachment_.restart();
    recovering_.restart();
    endpoint_.detach();
    api_ = nullptr;
    socket_ = nullptr;
    account_.clear();
    endpointAttached_ = false;
    operations_.clear();
    running_.reset();
    requests_.restart();
    retryTimer_.stop();
    publishTimer_.stop();
    recoveryTimer_.stop();
    recovery_ = Recovery::None;
    recoveryRecord_ = {};
    recoveryAttempts_ = 0;
    awaitsSpoken_ = false;
    refusedPublication_ = {};
    remembered_.reset();
    pendingVolume_.reset();
    message_.clear();
    sessionPlaysHere_ = false;
    startedAgain_ = false;
    sharedQueue_ = {};
    releasing_ = false;
    savedRevision_ = -1;
    leaving_ = Leaving::No;
    leavingReport_.restart();
    endLeaving();
    update();
}

void PlaybackSessionClient::handleSessionEnded()
{
    if (!endpoint_.isRegistered()) return;
    act([this] {
        endpoint_.handleSocketClosed();
        handleSocketClosed();
    });
}

void PlaybackSessionClient::handleSocketClosed()
{
    const bool waited = std::ranges::any_of(operations_, [](const Operation &operation) { return !operation.silent; });
    operations_.clear();
    pendingVolume_.reset();
    changed_ = true;
    if (waited) fail(kConnectionLost);
}

void PlaybackSessionClient::handleRegistered()
{
    refusedPublication_ = {};
    saveRecord();
    if (!endpoint_.isNamed() && playsOnBySession()) player_.silenceLostPlayback();
    const Json &media = session()["media"];
    // A song, a book or an episode comes back as it was, paused. A video would open the player unasked.
    if (recovery_ == Recovery::Recovered && isResumable() && (isSong(media) || isSpoken(media))
        && sameMedia(media, recoveryRecord_["checkpoint"]["media"])) {
        enqueueTransfer({}, true, [this](bool ok) {
            // After a connection that broke meanwhile the next registration asks again.
            if (ok || isConnected()) awaitsSpoken_ = false;
        });
    } else {
        awaitsSpoken_ = false;
    }
    startNext();
    publishTimer_.start(timings_.publish);
    changed_ = true;
}

// Reading the session

std::string PlaybackSessionClient::activeIncarnation() const
{
    return session()["activeIncarnationId"].string();
}

const Json &PlaybackSessionClient::destination(std::string_view incarnationId) const
{
    static const Json none;
    const Json::Array &destinations = session()["destinations"].items();
    const auto found = std::ranges::find_if(destinations, [&](const Json &destination) {
        return !incarnationId.empty() && destination["incarnationId"].string() == incarnationId;
    });
    return found == destinations.end() ? none : *found;
}

bool PlaybackSessionClient::activeIsOurs() const
{
    return endpoint_.ownsIncarnation(activeIncarnation());
}

bool PlaybackSessionClient::activeIsOther() const
{
    return !activeIncarnation().empty() && !activeIsOurs();
}

bool PlaybackSessionClient::playsOnBySession() const
{
    const std::string observed = player_.observe().state;
    return sessionPlaysHere_ && !startedAgain_ && authority_.owner() != PlaybackOwner::Party && observed != "paused" && observed != "stopped";
}

bool PlaybackSessionClient::activePlays(const Json &media) const
{
    return std::ranges::contains(destination(activeIncarnation())["capabilities"].items(), media["kind"]);
}

bool PlaybackSessionClient::sessionHolds(const PlaybackContent &content) const
{
    if (content.media.empty() || !sameMedia(content.media, session()["media"])) return false;
    return !isSong(content.media)
           || (content.index == intOf(session()["currentTrackIndex"]) && idsOf(content.queue) == session()["queue"]);
}

std::vector<PlaybackDestination> PlaybackSessionClient::destinations() const
{
    std::vector<PlaybackDestination> result;
    const std::string kind = session()["media"]["kind"].string();
    for (const Json &destination : session()["destinations"].items()) {
        if (!destination["available"].boolean()) continue;
        const std::string incarnation = destination["incarnationId"].string();
        const bool local = incarnation == ownIncarnation();
        std::vector<std::string> plays;
        for (const std::string_view known : kKinds) {
            if (std::ranges::contains(destination["capabilities"].items(), Json(known))) plays.emplace_back(known);
        }
        const bool compatible = kind.empty() || std::ranges::contains(plays, kind);
        result.insert(local ? result.begin() : result.end(), {
            .incarnationId = incarnation,
            .name = destination["name"].string(),
            .kind = destination["kind"].string(),
            .local = local,
            .active = local ? !remote_ : incarnation == activeIncarnation(),
            .compatible = compatible,
            .plays = std::move(plays),
        });
    }
    return result;
}

std::string PlaybackSessionClient::activeName() const
{
    return remote_ ? destination(activeIncarnation())["name"].string() : std::string();
}

std::string PlaybackSessionClient::remoteKind() const
{
    return remote_ ? session()["media"]["kind"].string() : std::string();
}

bool PlaybackSessionClient::isPlaying() const
{
    return remote_ && otherPlays();
}

bool PlaybackSessionClient::otherPlays() const
{
    if (!activeIsOther()) return false;
    const Json &active = destination(activeIncarnation());
    if (!active["available"].boolean()) return false;
    const std::string observed = active["observedState"].string();
    return observed == "playing" || (observed == "unknown" && session()["desiredState"].string() == "playing");
}

bool PlaybackSessionClient::mayTakeOver() const
{
    // The person has a phone with them, and may be far from a device that is only paused.
    return isCarried_ && activeIsOther() && !isUnconfirmed() && !otherPlays();
}

const Json &PlaybackSessionClient::requestedTitle() const
{
    static const Json none;
    return running_ && running_->operation.kind == Operation::Kind::Transfer ? running_->body["media"] : none;
}

double PlaybackSessionClient::position() const
{
    if (!remote_) return 0;
    const double at = clockPosition_ + (isPlaying() && !clockStands_ ? secondsOf(loop_.now() - clockStart_) * clockRate_ : 0);
    const double end = duration();
    return end > 0 ? std::min(at, end) : at;
}

double PlaybackSessionClient::duration() const
{
    if (!remote_) return 0;
    const Json &media = session()["media"];
    if (isSong(media)) return songs_.durationOf(media["publicId"].string());
    return isSpoken(media) ? (spoken_ ? spoken_->duration : 0) : video_.duration;
}

double PlaybackSessionClient::rate() const
{
    return remote_ ? session()["rate"].number(1) : 1;
}

std::optional<double> PlaybackSessionClient::volume() const
{
    if (!remote_) return std::nullopt;
    return pendingVolume_ ? pendingVolume_ : destination(activeIncarnation())["observedVolume"].maybeNumber();
}

std::string PlaybackSessionClient::transferState() const
{
    return transfer()["state"].string();
}

bool PlaybackSessionClient::transferTargetGone() const
{
    const std::string target = transfer()["targetIncarnationId"].string();
    return !target.empty() && !destination(target)["available"].boolean();
}

bool PlaybackSessionClient::isUnconfirmed() const
{
    return activeIsOther() && !destination(activeIncarnation())["available"].boolean();
}

std::string PlaybackSessionClient::unansweredMessage() const
{
    std::string message = destination(activeIncarnation())["name"].string();
    if (message.empty()) message = "The other device";
    return message.append(kMayStillPlay);
}

bool PlaybackSessionClient::isOverridable() const
{
    if (transfer().empty()) return isUnconfirmed() && answersForItsPlayer(destination(activeIncarnation()));
    return transferState() == "uncertain" && transferTargetGone()
           && answersForItsPlayer(destination(transfer()["targetIncarnationId"].string()));
}

bool PlaybackSessionClient::isResumable() const
{
    return isConnected() && activeIncarnation().empty() && transfer().empty() && session()["media"].isObject()
           && session()["position"].number() > 0 && !player_.content().busy;
}

bool PlaybackSessionClient::isBusy() const
{
    const std::string state = transferState();
    return (!state.empty() && state != "uncertain") || (running_ && !running_->operation.silent)
           || std::ranges::any_of(operations_, [](const Operation &operation) { return !operation.silent; });
}

PlaybackContent PlaybackSessionClient::content() const
{
    return authority_.owner() == PlaybackOwner::Party ? PlaybackContent() : player_.content();
}

// Following the session

void PlaybackSessionClient::handleSnapshot()
{
    update();
    if (activeIsOurs() && endpoint_.revision() != savedRevision_) saveRecord();
    giveUpUnanswered();
    // The override itself ends the hold, and then starts what was wished for.
    if (!running_ || running_->operation.kind != Operation::Kind::Override) forgetAnswered();
    pollRunning();
    publishTimer_.start(timings_.publish);
}

void PlaybackSessionClient::update()
{
    updateSharedQueue();
    updateOwner();
    updateClock();
    updateTitle();
    changed_ = true;
}

void PlaybackSessionClient::updateSharedQueue()
{
    const Json &queue = session()["queue"];
    const std::optional<QueuedSongs> songs = content().songs;
    if (activeIsOther() || mirroring_) sharedQueue_ = {};
    else if (songs && !songs->ids.empty() && idsOf(songs->ids) == queue) sharedQueue_ = queue;
    else if (queue != sharedQueue_) sharedQueue_ = {};
}

void PlaybackSessionClient::updateOwner()
{
    if (releasing_) return;
    const PlaybackContent here = content();
    // It is back, or something else has taken its place.
    if (here.busy) awaitsSpoken_ = false;
    if (!here.busy) sessionPlaysHere_ = false;
    else if (activeIsOurs() && sessionHolds(here)) sessionPlaysHere_ = true;
    // Without a connection the session is the one of before.
    if (isConnected() && activeIsOurs()) startedAgain_ = false;

    const Json &open = transfer();
    if (activeIsOther() && open.empty() && here.busy && sessionPlaysHere_) {
        sessionPlaysHere_ = false;
        const std::string state = player_.observe().state;
        // The other device took over while this phone had no connection. What the person has started again on the phone
        // goes on, and publish() takes it into the session.
        const bool goesOn = mayTakeOver() && (awaitsPlayback_ || (startedAgain_ && state != "paused" && state != "stopped"));
        if (!goesOn) {
            // The rest follows once the listeners have let go. The player reports its stop before it is complete.
            releasing_ = true;
            notify([this] { releaseRequested(); });
            return notify([this] {
                releasing_ = false;
                update();
            });
        }
    }

    // Playback that never was the session's, as when it began without a connection, stays here.
    const bool ownPlayback = here.busy && !sessionPlaysHere_;
    const bool committing = !open.empty() && transferState() != "preparing";
    const bool toHere = endpoint_.ownsIncarnation(open["targetIncarnationId"].string());
    const bool arriving = committing && toHere;
    const bool leaving = committing && !toHere;
    remote_ = !ownPlayback && !arriving && (activeIsOther() || (leaving && !here.busy));
    holdAuthority(remote_ || (leaving && !ownPlayback));

    if (remote_) {
        showMirror(false);
    } else if (std::exchange(mirroring_, false)) {
        // A title that was asked for here is the session's only once it plays.
        const Json &asked = requestedTitle();
        const bool arrived = (arriving || activeIsOurs()) && isSong(asked.isObject() ? asked : session()["media"]);
        notify([this, keep = arrived || (here.loaded && isSong(here.media))] { mirrorEnded(keep); });
    }
}

void PlaybackSessionClient::holdAuthority(bool holds)
{
    if (std::exchange(holding_, holds) == holds) return;
    if (!holds) return notify([this] { authority_.release(PlaybackOwner::Remote); });
    notify([this] {
        authority_.take(PlaybackOwner::Remote, [ask = scope_.callback([this](const PlaybackIntent &intent, bool &taken) {
            taken = take(intent);
        })](const PlaybackIntent &intent) mutable {
            bool taken = false;
            ask(intent, taken);
            return taken;
        });
    });
}

void PlaybackSessionClient::showMirror(bool force)
{
    const Json &media = session()["media"];
    std::vector<std::string> queue = textsOf(session()["queue"]);
    // A session keeps its song when it stops, also when its queue was cleared.
    if (queue.empty() && isSong(media) && !isStopped()) queue.push_back(media["publicId"].string());
    const int index = std::clamp(intOf(session()["currentTrackIndex"]), 0, std::max(0, static_cast<int>(queue.size()) - 1));
    if (!force && mirroring_ && queue == mirroredQueue_ && index == mirroredIndex_ && isPlaying() == mirroredPlaying_) return;

    mirroring_ = true;
    mirroredQueue_ = queue;
    mirroredIndex_ = index;
    mirroredPlaying_ = isPlaying();
    const auto show = [this, queue, index] {
        notify([this, tracks = songs_.tracks(queue), index, playing = mirroredPlaying_] { mirrorRequested(tracks, index, playing); });
        changed_ = true;
    };
    const bool known = std::ranges::all_of(queue, [this](const std::string &id) { return songs_.isKnown(id); });
    // What the listener did to the shown queue has to go at once, so it does not wait for the titles.
    if (known || force) show();
    if (known) return;
    songs_.resolve(queue, attachment_.callback([this, show, queue, index](bool) {
        if (mirroring_ && mirroredQueue_ == queue && mirroredIndex_ == index) act(show);
    }));
}

void PlaybackSessionClient::updateClock()
{
    if (!remote_) {
        clockTimer_.stop();
        clockSource_ = {};
        return;
    }
    // The other device has not carried out the seek yet, so its report is about the old position.
    const auto isSeek = [](const Operation &operation) { return operation.action == "seek"; };
    if ((running_ && isSeek(running_->operation)) || std::ranges::any_of(operations_, isSeek)) return;

    const Json &active = destination(activeIncarnation());
    const std::string observed = active["observedState"].string();
    const bool reports = observed == "playing" || observed == "paused";
    const Json source = Json::object({
        {"incarnation", activeIncarnation()},
        {"state", observed},
        {"position", (reports ? active : session())["position"]},
        {"media", session()["media"]},
        {"index", session()["currentTrackIndex"]},
    });
    const bool isNews = source != clockSource_;
    if (isNews) clockNewsAt_ = loop_.now();
    clockStands_ = !isNews && observed == "playing" && loop_.now() - clockNewsAt_ > kNewsDue;
    if (isNews || clockStands_ || rate() != clockRate_) {
        // What has played until now has played at the earlier rate.
        clockPosition_ = isNews || clockStands_ ? source["position"].number() : position();
        clockStart_ = loop_.now();
        clockRate_ = rate();
        clockSource_ = source;
        notify([this] { positionChanged(); });
    }
    if (!isPlaying() || clockStands_) clockTimer_.stop();
    else if (!clockTimer_.isActive()) clockTimer_.repeat(kClockStep);
}

void PlaybackSessionClient::updateTitle()
{
    const Json media = remote_ && isBesideQueue(session()["media"]) ? session()["media"] : Json();
    if (sameMedia(media, titledMedia_) && media.empty() == titledMedia_.empty()) return;
    titledMedia_ = media;
    video_ = {};
    spoken_.reset();
    if (media.empty()) return;
    // The next snapshot asks again after a failure that passes. The other device reports every few seconds.
    const auto hasFailed = [this](const ApiAnswer &answer) {
        if (!answer.ok() && mayPass(failureOf(answer, loop_.wallNow()))) titledMedia_ = {};
        return !answer.ok();
    };
    if (isSpoken(media)) {
        api_->send(getRequest(spokenItemPath(media["publicId"].string())), attachment_.callback([this, media, hasFailed](const ApiAnswer &answer) {
            if (titledMedia_ != media || hasFailed(answer)) return;
            act([this, item = spokenItemFrom(answer.json())] {
                spoken_ = item;
                changed_ = true;
            });
        }));
        return;
    }
    video_.name = "Video";
    const std::string path = videoTitlePath(media);
    if (path.empty()) return;
    api_->send(getRequest(path), attachment_.callback([this, media, hasFailed](const ApiAnswer &answer) {
        if (titledMedia_ != media || hasFailed(answer)) return;
        act([this, title = videoTitleFrom(media, answer.json())] {
            const std::string name = title.name.empty() ? video_.name : title.name;
            video_ = title;
            video_.name = name;
            changed_ = true;
        });
    }));
}

// Controlling another device

void PlaybackSessionClient::fail(const std::string &message)
{
    message_ = message;
    ++failures_;
    changed_ = true;
    notify([this, message] { failed(message); });
}

std::optional<PlaybackIntent> PlaybackSessionClient::wishOf(const PlaybackIntent &intent) const
{
    const bool plays = intent.action == Action::Play || (intent.action == Action::TogglePause && !isPlaying());
    if (plays || (intent.action == Action::Load && !intent.keepState)) return intent;
    const bool moves = intent.action == Action::Next || intent.action == Action::Previous || intent.action == Action::Seek;
    if (moves && session()["desiredState"].string() == "playing") return PlaybackIntent();
    return std::nullopt;
}

bool PlaybackSessionClient::isSilencing(const PlaybackIntent &intent) const
{
    return intent.action == Action::Pause || (intent.action == Action::TogglePause && isPlaying())
           || (intent.action == Action::Queue && intent.tracks.empty() && !isBesideQueue(session()["media"]));
}

void PlaybackSessionClient::remember(const PlaybackIntent &wish)
{
    remembered_ = wish;
    rememberedAt_ = loop_.wallNow();
}

void PlaybackSessionClient::forgetAnswered()
{
    if (isUnconfirmed() || transferState() == "uncertain") return;
    remembered_.reset();
    if (!message_.ends_with(kMayStillPlay)) return;
    message_.clear();
    changed_ = true;
}

void PlaybackSessionClient::refuse(const PlaybackIntent &intent, const std::string &message)
{
    const std::optional<PlaybackIntent> wish = wishOf(intent);
    if (wish && (isUnconfirmed() || transferState() == "uncertain")) remember(*wish);
    else if (isSilencing(intent)) remembered_.reset();
    // The listener's queue is already shown. The session's comes back before the listener hears why.
    if (intent.action == Action::Load && !intent.tracks.empty()) {
        showMirror(true);
        updateOwner();
    }
    fail(message);
}

bool PlaybackSessionClient::take(const PlaybackIntent &intent)
{
    if (isChoice(intent) && playsChoicesHere()) {
        act([&] {
            message_.clear();
            changed_ = true;
        });
        return false;
    }
    // Only this device can play it, so it starts here and the other device pauses.
    if (intent.start) {
        PlaybackIntent pause;
        pause.action = Action::Pause;
        if (isPlaying()) act([&] { control(pause); });
        return false;
    }
    act([&] { control(intent); });
    return true;
}

void PlaybackSessionClient::control(const PlaybackIntent &intent)
{
    if (!isConnected()) return refuse(intent, kConnectionLost);
    if (transferState() == "uncertain") return refuse(intent, kUncertain);
    if (!transfer().empty()) return refuse(intent, kMoving);
    if (isUnconfirmed()) return refuse(intent, unansweredMessage());

    message_.clear();
    // The server refuses a title for a device that cannot play it.
    if (isChoice(intent) && (choosesHere_ || !activePlays(intent.media))) return enqueueStart({}, intent);
    songs_.remember(intent.tracks);
    // What stands beside the queue goes on without it.
    if (intent.action == Action::Queue && intent.tracks.empty() && !isBesideQueue(session()["media"])) sendControl(named("stop"));
    const Json body = controlBody(intent);
    if (body.empty()) return;
    if (intent.action == Action::Volume) pendingVolume_ = body["volume"].number();
    sendControl(body, wishOf(intent));
    if (body["action"].string() != "seek") return;
    clockPosition_ = body["position"].number();
    clockStart_ = loop_.now();
    notify([this] { positionChanged(); });
}

void PlaybackSessionClient::sendControl(const Json &body, std::optional<PlaybackIntent> wish)
{
    const std::string action = body["action"].string();
    enqueue({
        .body = [body] { return body; },
        .done = [this, action](bool ok) {
            if (action == "volume") pendingVolume_.reset();
            if (action == "load" || (!ok && action == "queue")) showMirror(true);
            clockSource_ = {};
            updateClock();
        },
        .action = action,
        .wish = std::move(wish),
    });
}

Json PlaybackSessionClient::controlBody(const PlaybackIntent &intent) const
{
    const auto load = [&intent](const Json &media, double position, const char *state) {
        return withTitle(named("load"), intent, media, position, state);
    };
    const auto seek = [](double position) { return named("seek").set("position", std::max(0.0, position)); };

    switch (intent.action) {
    case Action::Load: {
        const bool isPaused = intent.paused || (intent.keepState && session()["desiredState"].string() != "playing");
        return load(intent.media, intent.value, isPaused ? "paused" : "playing");
    }
    case Action::Play:
        return named("play");
    case Action::Pause:
        return named("pause");
    case Action::TogglePause:
        return named(isPlaying() ? "pause" : "play");
    case Action::Next:
    case Action::Previous: {
        if (intent.action == Action::Previous && position() > kRestartAfterSeconds) return seek(0);
        if (intent.index < 0 || std::cmp_greater_equal(intent.index, intent.tracks.size())) {
            return intent.action == Action::Next ? named("stop") : Json();
        }
        const std::string id = intent.tracks[static_cast<std::size_t>(intent.index)]["publicId"].string();
        return load(Json::object({{"kind", "song"}, {"publicId", id}}), 0, "playing");
    }
    case Action::Seek:
        return seek(intent.value);
    case Action::Volume:
        return named("volume").set("volume", std::clamp(intent.value, 0.0, 1.0));
    case Action::Rate:
        return named("rate").set("rate", intent.value);
    case Action::Queue:
        return named("queue").set("queue", idsOf(intent.tracks)).set("currentTrackIndex", intent.tracks.empty() ? 0 : intent.index);
    }
    return {};
}

// The destination menu

bool PlaybackSessionClient::mayMove()
{
    message_.clear();
    changed_ = true;
    // While the session hears what plays here instead of on an idle device, the next request waits for that.
    const bool publishes = requestedTitle().isObject() && running_->operation.publication && transferState() != "uncertain";
    if (!isConnected()) fail(kConnectionLost);
    else if (!transfer().empty() && !publishes) fail(transferState() == "uncertain" ? kUncertain : kMoving);
    else return true;
    return false;
}

void PlaybackSessionClient::transferTo(const std::string &incarnationId)
{
    if (incarnationId == ownIncarnation()) return playHere();
    act([this, incarnationId] {
        if (!mayMove()) return;
        const PlaybackContent here = content();
        const auto move = [this, incarnationId] { enqueueTransfer(incarnationId, false); };
        const bool isBesideOther = here.loaded && activeIsOther() && !remote_;
        if (isBesideOther && !mayTakeOver()) return fail(kOtherPlays);
        if (const auto title = awaitedTitle()) return enqueueStart(incarnationId, *title);
        if (isBesideOther) return publishTakeover(false, move);
        if (remote_ || here.media.empty() || (activeIsOurs() && sessionHolds(here))) return move();
        // The session has to know what is loaded here before it can move it.
        if (here.loaded && !activeIsOurs()) return publishStart(false, move);
        enqueue({
            .publication = here.loaded,
            .body = [this] {
                const PlaybackContent now = content();
                return now.media.empty() ? Json() : loadBody(now);
            },
            .done = [move](bool ok) {
                if (ok) move();
            },
        });
    });
}

void PlaybackSessionClient::startOn(const std::string &incarnationId, const PlaybackIntent &title)
{
    act([&] {
        if (!mayMove()) return;
        // The device that may still be playing would be asked to stop and could not answer.
        if (isUnconfirmed()) return fail(unansweredMessage());
        enqueueStart(incarnationId, title);
    });
}

void PlaybackSessionClient::startHere(const std::function<void()> &start)
{
    auto end = scope_.callback([this, before = std::exchange(choosesHere_, true)] { choosesHere_ = before; });
    start();
    end();
}

void PlaybackSessionClient::playHere()
{
    act([this] {
        if (!mayMove() || activeIsOurs()) return;
        if (const auto title = awaitedTitle()) return enqueueStart({}, *title);
        enqueueTransfer({}, false);
    });
}

void PlaybackSessionClient::checkDestination()
{
    act([this] {
        message_.clear();
        changed_ = true;
        if (!isConnected()) return fail(kConnectionLost);
        enqueue({
            .kind = Operation::Kind::Reconcile,
            // The revision is all this request says, and the request gets it when it goes out.
            .body = [this] {
                if (transferState() != "uncertain") return Json();
                return Json::object({{"expectedRevision", endpoint_.revision()}});
            },
        });
    });
}

void PlaybackSessionClient::playHereAnyway()
{
    act([this] {
        message_.clear();
        changed_ = true;
        if (!isConnected()) return fail(kConnectionLost);
        enqueue({
            .kind = Operation::Kind::Override,
            .body = [this] {
                if (!isOverridable()) return Json();
                return Json::object({{"incarnationId", ownIncarnation()}});
            },
            .done = [this](bool ok) {
                // The wish waits for the next press.
                if (!ok) return;
                const std::optional<PlaybackIntent> wanted = std::exchange(remembered_, std::nullopt);
                if (!wanted || !activeIncarnation().empty() || !transfer().empty()
                    || loop_.wallNow() - rememberedAt_ > kRemember) {
                    return;
                }
                if (wanted->action == Action::Load) return notify([this, intent = *wanted] { playRequested(intent); });
                enqueue({
                    .body = [] { return named("play"); },
                    .done = [this](bool retained) {
                        if (retained) enqueueTransfer({}, false);
                    },
                    .action = "play",
                });
            },
        });
    });
}

// Telling the session what plays here

void PlaybackSessionClient::localPlaybackChanged()
{
    act([this] {
        const PlaybackObservation here = player_.observe();
        const std::string &observed = here.state;
        const bool isSilent = observed == "paused" || observed == "stopped";
        // The session takes the rate of a book or an episode from what its player reports.
        if (here.rate && isConnected() && activeIsOurs() && *here.rate != session()["rate"].number(1)) endpoint_.sendObserve();
        if (std::exchange(wasSilent_, isSilent) && !isSilent && (!isConnected() || !activeIsOurs())) startedAgain_ = true;
        update();
        publishTimer_.start(timings_.publish);
    });
}

void PlaybackSessionClient::localQueueChanged()
{
    publishTimer_.start(timings_.publish);
}

void PlaybackSessionClient::localPositionChanged()
{
    if (!sessionPlaysHere_ || !activeIsOurs()) return;
    const PlaybackObservation observation = player_.observe();
    if (observation.state == "unknown") return;
    lastPosition_ = observation.position;
    const double rate = observation.rate.value_or(1);
    const double played = reportedAt_ && observation.state == "playing" ? secondsOf(loop_.now() - *reportedAt_) * reportedRate_ : 0;
    const bool jumped = !reportedAt_ || std::abs(observation.position - reportedPosition_ - played) > kPositionJumpSeconds;
    if (jumped || rate != reportedRate_) {
        // What follows plays at the new rate, so it counts from here.
        reportedPosition_ = observation.position;
        reportedAt_ = loop_.now();
        reportedRate_ = rate;
    }
    if (jumped && transfer().empty() && !running_) endpoint_.sendObserve();
    if (jumped || loop_.now() - savedAt_ > timings_.checkpoint) saveRecord();
}

Json PlaybackSessionClient::loadBody(const PlaybackContent &content) const
{
    const PlaybackObservation observation = player_.observe();
    Json body = named("load");
    body.set("media", content.media)
        .set("position", content.loaded ? std::max(0.0, observation.position) : 0.0)
        .set("desiredState", content.loaded && observation.state != "paused" ? "playing" : "paused");
    if (isSong(content.media)) body.set("queue", idsOf(content.queue)).set("currentTrackIndex", content.index);
    body.setPresent("rate", observation.rate);
    return body;
}

void PlaybackSessionClient::stepAside(std::function<void()> done)
{
    act([&] {
        waitForLeaving_.push_back(std::move(done));
        if (leaving_ == Leaving::Gone) return endLeaving();
        leavingTimer_.start(timings_.leaving);
        if (leaving_ == Leaving::No) leaving_ = Leaving::Telling;
        publish();
    });
}

void PlaybackSessionClient::comeBack()
{
    act([this] {
        const bool hasLeft = leaving_ == Leaving::Reporting || leaving_ == Leaving::Gone;
        leaving_ = Leaving::No;
        leavingReport_.restart();
        endLeaving();
        if (hasLeft) endpoint_.registerAgain();
    });
}

bool PlaybackSessionClient::mayLeave() const
{
    const auto isTransfer = [](const Operation &operation) { return operation.kind == Operation::Kind::Transfer; };
    const bool moves = !transfer().empty() || (running_ && isTransfer(running_->operation)) || std::ranges::any_of(operations_, isTransfer);
    const PlaybackContent here = player_.content();
    const std::string observed = player_.observe().state;
    // A station and a file of this device are not the session's, and the player reports a stop for them.
    const bool isSilent = observed == "paused" || (observed == "stopped" && (here.loaded || !here.busy));
    return endpoint_.endpoint().isValid() && !moves && isSilent;
}

void PlaybackSessionClient::reportLeaving()
{
    if (!mayLeave()) return endLeaving();
    leaving_ = Leaving::Reporting;
    endpoint_.withdraw(positionHere(), leavingReport_.callback([this](bool) {
        act([this] {
            leaving_ = Leaving::Gone;
            endLeaving();
        });
    }));
    // Built anew for the session of then, a pause would reach another device that has started meanwhile.
    dropPublication();
    handleSocketClosed();
}

void PlaybackSessionClient::dropPublication()
{
    if (!running_ || !running_->operation.publication) return;
    running_.reset();
    requests_.restart();
    retryTimer_.stop();
}

void PlaybackSessionClient::endLeaving()
{
    if (leaving_ == Leaving::Telling) leaving_ = Leaving::No;
    leavingTimer_.stop();
    for (std::function<void()> &done : std::exchange(waitForLeaving_, {})) notify(std::move(done));
}

std::optional<double> PlaybackSessionClient::positionHere() const
{
    if (!activeIsOurs() || !sessionHolds(content())) return {};
    return player_.observe().position;
}

void PlaybackSessionClient::publish()
{
    if (!publishNext() && leaving_ == Leaving::Telling) reportLeaving();
}

bool PlaybackSessionClient::publishNext()
{
    // The report that this device goes needs no connection, and the next one tells the rest.
    if (!isConnected()) return false;
    if (running_ || !operations_.empty() || !session()["commands"].empty()) return true;
    if (authority_.owner() != PlaybackOwner::Local || !transfer().empty()) return false;
    const PlaybackContent here = player_.content();
    const std::string observed = player_.observe().state;
    // A song that plays takes its queue along.
    const bool takesQueue = here.loaded && isSong(here.media) && observed != "paused" && observed != "stopped";
    if (!takesQueue && publishQueue()) return true;
    if (!here.loaded || observed == "stopped") {
        if (!activeIsOurs() || session()["observedState"].string() == "stopped") return false;
        // The report releases the session, which keeps its position for another device.
        endpoint_.sendObserve();
        return true;
    }
    const bool playing = observed == "playing";
    if (playing && mayTakeOver() && !wasJustRefused(loadBody(here))) {
        publishTakeover(true);
        return true;
    }
    if (observed == "unknown") return activeIsOurs();
    if (activeIsOther()) return false;
    if (!activeIsOurs()) {
        if (!playing || wasJustRefused(loadBody(here))) return false;
        publishStart(true);
        return true;
    }

    const Json &media = session()["media"];
    if (!sameMedia(here.media, media)) return enqueuePublication(loadBody(here));
    if (isSong(media) && idsOf(here.queue) != session()["queue"]) {
        return enqueuePublication(named("queue").set("queue", idsOf(here.queue)).set("currentTrackIndex", here.index));
    }
    if (!sessionHolds(here)) return enqueuePublication(loadBody(here));
    if (!isSong(media) && subtitlesOf(here.media) != subtitlesOf(media)) {
        return enqueuePublication(named("subtitle").set("media", here.media).set("persistSubtitlePreference", false));
    }
    return playing != (session()["desiredState"].string() == "playing") && enqueuePublication(named(playing ? "play" : "pause"));
}

void PlaybackSessionClient::rememberRefusal(Json body)
{
    refusedPublication_ = withoutPosition(std::move(body));
    refusedAt_ = loop_.now();
}

bool PlaybackSessionClient::wasJustRefused(Json body) const
{
    return withoutPosition(std::move(body)) == refusedPublication_ && loop_.now() - refusedAt_ < kRefusedPublication;
}

bool PlaybackSessionClient::enqueuePublication(const Json &body)
{
    if (wasJustRefused(body)) return false;
    enqueue({
        .publication = true,
        .silent = true,
        // Built again after a conflict, it would reach whichever device has the session then.
        .body = [this, body] { return activeIsOurs() ? body : Json(); },
        .done = [this, body](bool ok) {
            if (!ok) rememberRefusal(body);
        },
    });
    return true;
}

Json PlaybackSessionClient::queueBody() const
{
    const PlaybackContent here = content();
    const std::optional<QueuedSongs> &songs = here.songs;
    if (sharedQueue_.isNull() || !songs || songs->ids.empty() == sharedQueue_.empty()) return {};
    // The session forgot the place in the song when the queue was cleared.
    if (here.loaded && isSong(here.media)) return loadBody(here);
    return named("queue").set("queue", idsOf(songs->ids)).set("currentTrackIndex", songs->ids.empty() ? 0 : songs->index);
}

bool PlaybackSessionClient::publishQueue()
{
    const Json told = queueBody();
    if (told.empty() || wasJustRefused(told)) return false;
    enqueue({
        .publication = true,
        .silent = true,
        // Another device may have chosen a queue by the time this is sent.
        .body = [this] { return queueBody(); },
        .done = [this, told](bool ok) {
            if (!ok) return rememberRefusal(told);
            if (!activeIsOther() && session()["queue"] == told["queue"]) sharedQueue_ = told["queue"];
        },
    });
    return true;
}

void PlaybackSessionClient::publishStart(bool silent, std::function<void()> then)
{
    const Json body = loadBody(content());
    enqueue({
        .publication = true,
        .silent = silent,
        // Another device may have the session by the time each of the two is sent, and then it keeps it.
        .body = [this, body] { return activeIsOther() ? Json() : body; },
        .done = [this, silent, body, then = std::move(then)](bool loaded) {
            if (!loaded) return rememberRefusal(body);
            if (activeIsOther()) {
                if (then) fail(kOtherPlays);
                return;
            }
            enqueue({
                .kind = Operation::Kind::Transfer,
                .publication = true,
                .silent = silent,
                .body = [this] { return activeIsOther() ? Json() : Json::object({{"targetIncarnationId", ownIncarnation()}}); },
                .done = [this, body, then](bool committed) {
                    if (!committed) rememberRefusal(body);
                    else if (then && activeIsOther()) fail(kOtherPlays);
                    else if (then) then();
                },
            });
        },
    });
}

void PlaybackSessionClient::publishTakeover(bool silent, std::function<void()> then)
{
    const Json told = loadBody(content());
    enqueue({
        .kind = Operation::Kind::Transfer,
        .publication = true,
        .silent = silent,
        .body = [this] {
            const PlaybackContent now = content();
            // The other device can begin to play while this waits or is refused for an older revision.
            if (!now.loaded || otherPlays() || (activeIsOurs() && sessionHolds(now))) return Json();
            Json body = loadBody(now);
            body.remove("action");
            return body.set("targetIncarnationId", ownIncarnation());
        },
        .done = [this, told, then = std::move(then)](bool committed) {
            if (!committed) rememberRefusal(told);
            else if (then && otherPlays()) fail(kOtherPlays);
            else if (then) then();
        },
    });
}

bool PlaybackSessionClient::isPublication(const PlaybackCommand &command) const
{
    if (!running_ || !running_->operation.publication) return false;
    if (running_->operation.kind == Operation::Kind::Control) return command.attemptId == running_->body["requestId"].string();
    // Without a title of its own a transfer from another device starts what that one played.
    const bool isAboutHere = requestedTitle().isObject() || !transfer()["sourceIncarnationId"].isString();
    return isAboutHere && command.attemptId == transfer()["attemptId"].string()
           && endpoint_.ownsIncarnation(transfer()["targetIncarnationId"].string());
}

// Requests

void PlaybackSessionClient::enqueueTransfer(const std::string &incarnationId, bool silent, std::function<void(bool)> done)
{
    const bool wantsPlayingHere = incarnationId.empty() && !silent && session()["desiredState"].string() == "playing";
    enqueue({
        .kind = Operation::Kind::Transfer,
        .silent = silent,
        .body = [this, incarnationId] {
            return Json::object({{"targetIncarnationId", incarnationId.empty() ? ownIncarnation() : incarnationId}});
        },
        .done = std::move(done),
        .wish = wantsPlayingHere ? std::optional(PlaybackIntent()) : std::nullopt,
    });
}

std::optional<PlaybackIntent> PlaybackSessionClient::awaitedTitle() const
{
    const PlaybackContent here = content();
    if (!awaitsPlayback_ || (!remote_ && here.media.empty())) return std::nullopt;
    const PlaybackObservation observation = player_.observe();
    PlaybackIntent title;
    title.action = Action::Load;
    title.media = remote_ ? session()["media"] : here.media;
    title.value = remote_ ? position() : observation.position;
    title.rate = remote_ ? rate() : observation.rate;
    return title;
}

void PlaybackSessionClient::enqueueStart(const std::string &incarnationId, const PlaybackIntent &title)
{
    awaitsPlayback_ = false;
    songs_.remember(title.tracks);
    enqueue({
        .kind = Operation::Kind::Transfer,
        .body = [this, incarnationId, title] {
            const std::string &target = incarnationId.empty() ? ownIncarnation() : incarnationId;
            return withTitle(Json::object({{"targetIncarnationId", target}}), title, title.media, std::max(0.0, title.value),
                             title.paused ? "paused" : "playing");
        },
        .done = [this](bool ok) {
            // What the listener chose here is still shown in place of the other device's queue.
            if (!ok && remote_) showMirror(true);
            if (!ok || !activeIsOther() || !content().busy) return;
            // Radio is not the session's, so nobody asked it to stop, and it would go on beside the title.
            sessionPlaysHere_ = true;
            update();
        },
        .wish = incarnationId.empty() ? std::optional(title) : std::nullopt,
    });
}

void PlaybackSessionClient::enqueue(Operation operation)
{
    // Only the last of several waiting seeks or changes of the volume or the rate matters.
    const bool replaces = operation.action == "seek" || operation.action == "volume" || operation.action == "rate";
    if (replaces && !operations_.empty() && operations_.back().action == operation.action) operations_.pop_back();
    operations_.push_back(std::move(operation));
    startNext();
    changed_ = true;
}

void PlaybackSessionClient::startNext()
{
    while (!running_ && !operations_.empty() && isConnected()) {
        running_ = Running{.operation = std::move(operations_.front()), .body = {}, .since = loop_.now()};
        operations_.pop_front();
        if (build()) post();
        else finish(true);
    }
}

bool PlaybackSessionClient::build()
{
    Json body = running_->operation.body();
    if (body.empty()) return false;
    body.set("expectedRevision", endpoint_.revision());
    if (running_->operation.kind != Operation::Kind::Reconcile) body.set("requestId", loop_.uuid());
    running_->body = std::move(body);
    return true;
}

void PlaybackSessionClient::pollRunning()
{
    if (running_ && !running_->requesting) post();
}

void PlaybackSessionClient::post()
{
    static constexpr std::array<const char *, 4> kPaths{
        "/api/session/control", "/api/session/transfer", "/api/session/reconcile", "/api/session/override"};
    const Operation::Kind kind = running_->operation.kind;
    const milliseconds limit = kind == Operation::Kind::Transfer ? timings_.transfer : timings_.control;
    if (loop_.now() - running_->since > limit) return finish(false, kUnanswered);
    retryTimer_.stop();
    running_->requesting = true;
    ApiRequest request = jsonRequest("POST", kPaths[static_cast<std::size_t>(kind)], running_->body);
    if (kind == Operation::Kind::Override) {
        request.headers = {{"X-Baander-Playback-Endpoint", endpoint_.endpoint().capability}};
    }
    api_->send(std::move(request), requests_.callback([this](const ApiAnswer &answer) { handleAnswer(answer); }));
}

void PlaybackSessionClient::handleAnswer(const ApiAnswer &answer)
{
    if (isUnanswered(answer)) {
        // The same body again: the server answers a request id it has seen with that request's result.
        running_->requesting = false;
        return retryTimer_.start(timings_.retry);
    }
    if (answer.status == 409) return rebuildAfterConflict(failureOf(answer, loop_.wallNow()).message);
    if (!answer.ok()) {
        return act([this, message = failureOf(answer, loop_.wallNow()).message] { finish(false, message); });
    }
    const Json data = answer.json()["data"];
    // The snapshot is told on its own, before the commands in it reach the player.
    auto goOn = requests_.callback([this, &data] { act([this, &data] { conclude(data); }); });
    endpoint_.acceptSnapshot(data);
    goOn();
}

void PlaybackSessionClient::conclude(const Json &answer)
{
    bool ended = true;
    bool ok = true;
    std::string message;
    if (running_->operation.kind == Operation::Kind::Transfer) {
        const Json &result = answer["transferResult"];
        const std::string state = result["state"].string();
        ok = state == "committed";
        ended = ok || state == "failed" || state == "uncertain";
        message = state == "uncertain" ? kUncertain
                                         : refusalText(result["rejectionReason"].string(), "The playback transfer failed or was superseded.");
    } else if (running_->operation.kind != Operation::Kind::Reconcile) {
        static constexpr std::array<std::string_view, 6> kSuccesses{
            "retained", "applied", "playing", "paused", "stopped", "overridden"};
        const Json &result = answer["requestResult"];
        const std::string outcome = result["outcome"].string();
        ok = std::ranges::contains(kSuccesses, outcome);
        ended = !outcome.empty();
        message = controlFailure(outcome, result["rejectionReason"].string());
    }
    if (ended) return finish(ok, message);
    running_->requesting = false;
    // A snapshot that overtook this answer may have brought the outcome, and no other will follow it.
    const bool overtaken = answer["revision"].integer() < endpoint_.revision();
    retryTimer_.start(overtaken ? milliseconds(0) : timings_.poll);
}

void PlaybackSessionClient::rebuildAfterConflict(const std::string &message)
{
    api_->send(getRequest("/api/session/snapshot"), requests_.callback([this, message](const ApiAnswer &answer) {
        auto goOn = requests_.callback([this, &message, ok = answer.ok()] {
            act([&] {
                const bool moved = running_->body["expectedRevision"].integer() != endpoint_.revision();
                if (!ok || !moved || running_->rebuilds >= kMaxRebuilds) return finish(false, message);
                ++running_->rebuilds;
                if (build()) post();
                else finish(true);
            });
        });
        if (answer.ok()) endpoint_.acceptSnapshot(answer.json()["data"]);
        goOn();
    }));
}

void PlaybackSessionClient::giveUpUnanswered()
{
    // What this device publishes of its own playback does not wait for another one.
    if (!running_ || running_->operation.publication || running_->operation.kind != Operation::Kind::Control || !isUnconfirmed()) return;
    requests_.restart();
    // What waits behind the request would go to the same device.
    std::vector<Operation> dropped;
    std::ranges::copy_if(operations_, std::back_inserter(dropped), std::not_fn(&Operation::silent));
    std::erase_if(operations_, std::not_fn(&Operation::silent));
    finish(false);
    for (const Operation &operation : dropped) {
        settleWish(operation, true);
        if (operation.done) operation.done(false);
    }
}

void PlaybackSessionClient::settleWish(const Operation &operation, bool isLost)
{
    if (isLost && operation.wish) return remember(*operation.wish);
    const bool isAsked = operation.kind == Operation::Kind::Control && !operation.publication && !operation.silent;
    if (isAsked && (!isLost || operation.action == "pause" || operation.action == "stop")) remembered_.reset();
}

void PlaybackSessionClient::finish(bool ok, const std::string &message)
{
    const Operation operation = std::move(running_->operation);
    running_.reset();
    retryTimer_.stop();
    // Why an override was refused is not that the device does not answer.
    const bool isAsked = operation.kind == Operation::Kind::Control || operation.kind == Operation::Kind::Transfer;
    const bool isLost = !ok && isAsked && isUnconfirmed();
    if (ok || isLost) settleWish(operation, isLost);
    if (!ok && operation.silent) log_.warning("Playback here could not be published: " + message);
    else if (!ok) fail(isLost ? unansweredMessage() : message);
    if (operation.done) operation.done(ok);
    forgetAnswered();
    startNext();
    updateClock();
    publishTimer_.start(timings_.publish);
    changed_ = true;
}

// Recovery of playback that a crash left behind

void PlaybackSessionClient::recoverOverNewConnection()
{
    if (awaitsSpoken_ && recovery_ == Recovery::Running) recovery_ = Recovery::Waiting;
    if (awaitsSpoken_ && recovery_ == Recovery::Waiting) {
        recovering_.restart();
        recoveryTimer_.stop();
        recoveryAttempts_ = 0;
    }
    startRecovery();
}

void PlaybackSessionClient::startRecovery()
{
    if (recovery_ != Recovery::Waiting) return;
    const auto expiresAt = parseIsoTime(recoveryRecord_["recoveryExpiresAt"].string());
    if (expiresAt && *expiresAt <= loop_.wallNow()) return finishRecovery(Recovery::Expired);
    recovery_ = Recovery::Running;
    changed_ = true;
    Json body = recoveryRecord_;
    body.remove("recoveryExpiresAt");
    api_->send(jsonRequest("POST", "/api/session/recover-local", body), recovering_.callback([this](const ApiAnswer &answer) {
        act([&] {
            if (answer.ok()) return finishRecovery(Recovery::Recovered);
            if (!isUnanswered(answer) && answer.status != 401) return finishRecovery(Recovery::Refused);
            const bool isLast = ++recoveryAttempts_ >= kMaxRecoveryAttempts;
            // Without a connection the attempts say nothing about the server, and only the next one brings the book. A
            // registration before that would retire what the record names.
            const bool waitsForConnection = awaitsSpoken_ && !socket_->isConnected();
            if (isLast && !waitsForConnection) return finishRecovery(Recovery::Retryable);
            recovery_ = Recovery::Waiting;
            if (!isLast) recoveryTimer_.start(timings_.retry * (1 << recoveryAttempts_));
        });
    }));
}

void PlaybackSessionClient::finishRecovery(Recovery outcome)
{
    recovery_ = outcome;
    changed_ = true;
    if (outcome != Recovery::Recovered) awaitsSpoken_ = false;
    // The registration retires this installation's earlier incarnation, and the server then lets go
    // of its playback at the last position it was told.
    if (!std::exchange(endpointAttached_, true)) endpoint_.attach(*api_, *socket_);
}

void PlaybackSessionClient::retryRecovery()
{
    if (recovery_ != Recovery::Retryable) return;
    act([this] {
        recovery_ = Recovery::Waiting;
        recoveryAttempts_ = 0;
        startRecovery();
    });
}

std::string PlaybackSessionClient::recoveryMessage() const
{
    switch (recovery_) {
    case Recovery::None:
        break;
    case Recovery::Waiting:
    case Recovery::Running:
        return "Checking previous local playback…";
    case Recovery::Recovered:
        if (isResumable()) return "Previous local playback stopped. Resume when ready.";
        break;
    case Recovery::Refused:
        if (isUnconfirmed()) return "The server refused the recovery of previous playback. It remains unconfirmed.";
        break;
    case Recovery::Expired:
        if (isUnconfirmed()) return "The recovery of previous playback has expired. It remains unconfirmed.";
        break;
    case Recovery::Retryable:
        return "The server did not answer the check of previous local playback.";
    }
    return {};
}

void PlaybackSessionClient::saveRecord()
{
    const PlaybackEndpoint &endpoint = endpoint_.endpoint();
    if (endpoint.recoveryCredential.empty()) return;
    // Nobody has the playback of a device that was put away paused, and it is still the one that stands here.
    const bool standsHere = sessionHolds(content()) && (activeIsOurs() || activeIncarnation().empty());
    const bool ours = activeIsOurs() || standsHere;
    const double position = standsHere ? std::max(0.0, player_.observe().position) : session()["position"].number();
    savedRevision_ = endpoint_.revision();
    savedAt_ = loop_.now();
    store_.save(account_, Json::object({
        {"tabId", store_.tabId()},
        {"incarnationId", endpoint.incarnationId},
        {"recoveryCredential", endpoint.recoveryCredential},
        {"recoveryExpiresAt", endpoint.recoveryExpiresAt},
        {"checkpoint", Json::object({
            {"media", ours ? session()["media"] : Json()},
            {"revision", endpoint_.revision()},
            {"currentTrackIndex", session()["currentTrackIndex"].integer()},
            {"position", position},
        })},
    }));
}

} // namespace baander::client
