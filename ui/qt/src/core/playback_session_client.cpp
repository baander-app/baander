#include "core/playback_session_client.h"

#include "core/catalog_util.h"
#include "core/device_identity.h"
#include "core/live_socket.h"
#include "core/video_title.h"

#include <QDebug>
#include <QDir>
#include <QJsonArray>
#include <QSysInfo>
#include <QUuid>

#include <algorithm>
#include <cmath>
#include <utility>

namespace baander::core {

namespace {

const QString kConnectionLost = QStringLiteral("Connection lost. Remote playback may still be active.");
const QString kUncertain = QStringLiteral(
    "Playback at the destination is uncertain. Confirm it stopped before resuming here.");
const QString kUnconfirmed = QStringLiteral(
    "Previous playback is unconfirmed. Stop it on its original device, or choose Play here anyway in the "
    "playback destination menu.");
const QString kMoving = QStringLiteral("Playback is moving to another device. Try again in a moment.");
const QString kUnanswered = QStringLiteral(
    "The destination did not answer the playback request. Nothing changed there; try again.");

const QString kRefused = QStringLiteral("The playback request was refused.");

constexpr int kMaxRebuilds = 3;
constexpr int kMaxRecoveryAttempts = 3;
/** How long a request refused because of an unconfirmed device is started once that hold ends. */
constexpr int kRememberSeconds = 120;
constexpr int kRefusedPublicationMs = 30000;
/** Going back restarts a track that has played for longer. */
constexpr double kRestartAfterSeconds = 3.0;
/** A position further from the reported one than playing explains is a seek. */
constexpr double kPositionJumpSeconds = 2.5;

QString uuidString()
{
    return QUuid::createUuid().toString(QUuid::WithoutBraces);
}

QJsonArray queueIds(const QVariantList &tracks)
{
    QJsonArray ids;
    for (const QVariant &track : tracks) ids.append(track.toMap().value(QStringLiteral("publicId")).toString());
    return ids;
}

bool sameMedia(const QJsonObject &a, const QJsonObject &b)
{
    return a.value(QStringLiteral("kind")) == b.value(QStringLiteral("kind"))
           && a.value(QStringLiteral("publicId")) == b.value(QStringLiteral("publicId"));
}

bool isSong(const QJsonObject &media)
{
    return media.value(QStringLiteral("kind")).toString() == QStringLiteral("song");
}

/** Whether the destination is one the server lets go on the listener's word. */
bool isBrowserOrTv(const QJsonObject &destination)
{
    const QString kind = destination.value(QStringLiteral("kind")).toString(QStringLiteral("browser"));
    return kind == QStringLiteral("browser") || kind == QStringLiteral("tv");
}

QString controlFailure(const QString &outcome)
{
    if (outcome == QStringLiteral("superseded")) return QStringLiteral("The playback request was superseded.");
    if (outcome == QStringLiteral("never_effective")) return kUnanswered;
    return QStringLiteral("The destination rejected the playback request.");
}

QString transferFailure(const QString &reason)
{
    if (reason == QStringLiteral("declined_at_destination")) return QStringLiteral("The TV declined.");
    if (reason == QStringLiteral("destination_busy")) return QStringLiteral("The destination is busy.");
    if (reason == QStringLiteral("media_unavailable")) {
        return QStringLiteral("The destination cannot reach this title.");
    }
    return QStringLiteral("The playback transfer failed or was superseded.");
}

bool isUnanswered(const ApiResponse &response)
{
    return response.status == 0 || response.status == 408 || response.status == 425 || response.status == 429
           || response.status >= 500;
}

} // namespace

/**
 * The engines as the session's endpoint sees them. Commands that only confirm a publication find
 * their effect already there, and nothing of the session reaches the engines while a party leads.
 */
class PlaybackSessionClient::Player : public PlaybackAdapter
{
public:
    explicit Player(PlaybackSessionClient *client)
        : client_(client)
    {
    }

    void prepare(const PlaybackCommand &command, PlaybackAdapterCallback done) override
    {
        if (partyLeads()) done(refusal(QStringLiteral("destination_busy"), QStringLiteral("A party plays here.")));
        else if (client_->isPublication(command)) done(alreadyDone(command));
        else client_->engines_->prepare(command, std::move(done));
    }

    void quiesce(PlaybackAdapterCallback done) override
    {
        const PlaybackContent content = client_->engines_->content();
        if (partyLeads() || !content.loaded) {
            PlaybackAdapterResult result;
            result.observation = stoppedAt(client_->snapshot().value(QStringLiteral("position")).toDouble());
            done(result);
        } else if (!client_->sessionHolds(content)) {
            // The destination has prepared something else than what plays here now.
            done(refusal(QStringLiteral("unknown"), QStringLiteral("Playback here changed while it was moving.")));
        } else {
            client_->engines_->quiesce(std::move(done));
        }
    }

    void execute(const PlaybackCommand &command, PlaybackAdapterCallback done) override
    {
        if (partyLeads()) {
            if (command.type == QStringLiteral("stop") || command.type == QStringLiteral("observe")) {
                PlaybackAdapterResult result;
                result.observation = observe();
                done(result);
            } else {
                done(refusal(QStringLiteral("destination_busy"), QStringLiteral("A party plays here.")));
            }
        } else if (client_->isPublication(command)) {
            done(alreadyDone(command));
        } else {
            client_->engines_->execute(command, std::move(done));
        }
    }

    void stop(PlaybackAdapterCallback done) override { client_->engines_->stop(std::move(done)); }

    PlaybackObservation observe() override
    {
        return partyLeads() ? stoppedAt(client_->lastPosition_) : client_->engines_->observe();
    }

    PlaybackContent content() override { return client_->engines_->content(); }
    void dropPreparation() override { client_->engines_->dropPreparation(); }

    void silenceLostPlayback() override
    {
        // Something started here since the session last named this device is not the session's.
        if (!partyLeads() && client_->sessionPlaysHere_) client_->engines_->silenceLostPlayback();
    }

private:
    bool partyLeads() const { return client_->authority_->owner() == PlaybackAuthority::Owner::Party; }

    static PlaybackObservation stoppedAt(double position)
    {
        PlaybackObservation observation;
        observation.position = position;
        return observation;
    }

    static PlaybackAdapterResult refusal(const QString &reason, const QString &error)
    {
        PlaybackAdapterResult result;
        result.ok = false;
        result.rejectionReason = reason;
        result.error = error;
        return result;
    }

    PlaybackAdapterResult alreadyDone(const PlaybackCommand &command) const
    {
        PlaybackAdapterResult result;
        result.observation = client_->engines_->observe();
        // A track that is still loading reaches the published state by itself.
        if (result.observation.observedState == QStringLiteral("unknown")) {
            result.observation.observedState = command.payload.value(QStringLiteral("desiredState")).toString();
        }
        return result;
    }

    PlaybackSessionClient *client_;
};

PlaybackSessionClient::PlaybackSessionClient(PlaybackAuthority *authority, PlaybackAdapter *player,
                                             SongLookup *songs, const QString &directory,
                                             const PlaybackSessionTimings &timings, QObject *parent)
    : QObject(parent)
    , authority_(authority)
    , engines_(player)
    , songs_(songs)
    , timings_(timings)
    , deviceId_(DeviceIdentity(directory).id())
    , store_(QDir(directory).filePath(QStringLiteral("playback-recovery")), deviceId_)
    , player_(std::make_unique<Player>(this))
{
    const QString host = QSysInfo::machineHostName();
    endpoint_.configure(deviceId_, store_.tabId(), host.isEmpty() ? QStringLiteral("Bånder desktop") : host.left(128),
                        {QStringLiteral("song"), QStringLiteral("video"), QStringLiteral("volume"),
                         QStringLiteral("subtitle-rendering")},
                        processPageIdentity());
    endpoint_.setKind(QStringLiteral("browser"));
    if (store_.isPersistent()) endpoint_.setRecoveryTab(store_.tabId());
    endpoint_.setAdapter(player_.get());

    connect(&endpoint_, &PlaybackEndpointClient::snapshotChanged, this, &PlaybackSessionClient::handleSnapshot);
    connect(&endpoint_, &PlaybackEndpointClient::registered, this, &PlaybackSessionClient::handleRegistered);
    connect(&endpoint_, &PlaybackEndpointClient::socketClosed, this, &PlaybackSessionClient::handleSocketClosed);
    connect(&endpoint_, &PlaybackEndpointClient::errorOccurred, this,
            [](const QString &message) { qWarning().noquote() << "Playback session:" << message; });
    connect(authority_, &PlaybackAuthority::ownerChanged, this, [this] {
        if (authority_->owner() == PlaybackAuthority::Owner::Party) {
            // The party took the engines, so the session is told that its own playback has ended.
            sessionPlaysHere_ = false;
            endpoint_.sendObserve();
        } else {
            publishTimer_.start();
        }
    });

    retryTimer_.setSingleShot(true);
    connect(&retryTimer_, &QTimer::timeout, this, &PlaybackSessionClient::pollRunning);
    publishTimer_.setSingleShot(true);
    publishTimer_.setInterval(timings_.publishMs);
    connect(&publishTimer_, &QTimer::timeout, this, &PlaybackSessionClient::publish);
    recoveryTimer_.setSingleShot(true);
    connect(&recoveryTimer_, &QTimer::timeout, this, &PlaybackSessionClient::startRecovery);
    clockTimer_.setInterval(500);
    connect(&clockTimer_, &QTimer::timeout, this, &PlaybackSessionClient::positionChanged);
}

PlaybackSessionClient::~PlaybackSessionClient()
{
    disconnect(authority_, nullptr, this, nullptr);
    endpoint_.disconnect(this);
    endpoint_.setAdapter(nullptr);
    if (holding_) authority_->release(PlaybackAuthority::Owner::Remote);
}

// Joining and leaving

void PlaybackSessionClient::attach(ApiClient *api, const QString &account, LiveSocket *socket)
{
    const bool joins = api != nullptr && socket != nullptr && !account.isEmpty();
    if (joins && api_ == api && account_ == account && socket_ == socket) return;
    leave();
    if (!joins) return;
    api_ = api;
    account_ = account;
    socket_ = socket;
    const auto record = store_.load(account);
    if (record && record->value(QStringLiteral("checkpoint")).toObject().value(QStringLiteral("media")).isObject()) {
        recoveryRecord_ = *record;
        recovery_ = Recovery::Waiting;
        connect(socket, &LiveSocket::connected, this, &PlaybackSessionClient::startRecovery);
        if (socket->isConnected()) startRecovery();
    } else {
        endpointAttached_ = true;
        endpoint_.attach(api, socket);
    }
    emit changed();
}

void PlaybackSessionClient::leave(std::function<void()> done)
{
    if (!api_) {
        if (done) done();
        return;
    }
    std::optional<double> position;
    if (activeIsOurs() && sessionHolds(content())) position = engines_->observe().position;
    QPointer<PlaybackSessionClient> self(this);
    endpoint_.close(position, [self, account = account_, incarnation = ownIncarnation(),
                               done = std::move(done)](bool ok) {
        if (self && ok) self->store_.remove(account, incarnation);
        if (done) done();
    });
    reset();
}

void PlaybackSessionClient::reset()
{
    ++generation_;
    if (socket_) disconnect(socket_, nullptr, this, nullptr);
    api_ = nullptr;
    socket_ = nullptr;
    account_.clear();
    endpoint_.detach();
    endpointAttached_ = false;
    operations_.clear();
    running_.reset();
    retryTimer_.stop();
    publishTimer_.stop();
    recoveryTimer_.stop();
    recovery_ = Recovery::None;
    recoveryRecord_ = {};
    recoveryAttempts_ = 0;
    refusedPublication_ = {};
    remembered_.reset();
    pendingVolume_.reset();
    message_.clear();
    sessionPlaysHere_ = false;
    savedRevision_ = -1;
    updateOwner();
    updateClock();
    updateVideoTitle();
    emit changed();
}

void PlaybackSessionClient::handleSessionEnded()
{
    if (!endpoint_.isRegistered()) return;
    endpoint_.handleSocketClosed();
    handleSocketClosed();
}

void PlaybackSessionClient::handleSocketClosed()
{
    const bool waited = std::ranges::any_of(operations_, [](const Operation &operation) { return !operation.silent; });
    operations_.clear();
    pendingVolume_.reset();
    if (waited) fail(kConnectionLost);
    emit changed();
}

void PlaybackSessionClient::handleRegistered()
{
    refusedPublication_ = {};
    saveRecord();
    const QJsonObject checkpoint = recoveryRecord_.value(QStringLiteral("checkpoint")).toObject();
    const QJsonObject media = snapshot().value(QStringLiteral("media")).toObject();
    // A song comes back as it was, paused. A video would open the player unasked.
    if (recovery_ == Recovery::Recovered && isResumable() && isSong(media)
        && sameMedia(media, checkpoint.value(QStringLiteral("media")).toObject())) {
        enqueueTransfer({}, true);
    }
    startNext();
    publishTimer_.start();
    emit changed();
}

// Reading the session

QString PlaybackSessionClient::activeIncarnation() const
{
    return snapshot().value(QStringLiteral("activeIncarnationId")).toString();
}

QJsonObject PlaybackSessionClient::transfer() const
{
    return snapshot().value(QStringLiteral("transfer")).toObject();
}

QJsonObject PlaybackSessionClient::destination(const QString &incarnationId) const
{
    if (incarnationId.isEmpty()) return {};
    for (const QJsonValue &value : snapshot().value(QStringLiteral("destinations")).toArray()) {
        const QJsonObject destination = value.toObject();
        if (destination.value(QStringLiteral("incarnationId")).toString() == incarnationId) return destination;
    }
    return {};
}

bool PlaybackSessionClient::activeIsOurs() const
{
    return endpoint_.ownsIncarnation(activeIncarnation());
}

bool PlaybackSessionClient::activeIsOther() const
{
    return !activeIncarnation().isEmpty() && !activeIsOurs();
}

bool PlaybackSessionClient::sessionHolds(const PlaybackContent &content) const
{
    const QJsonObject session = snapshot();
    if (content.media.isEmpty() || !sameMedia(content.media, session.value(QStringLiteral("media")).toObject())) {
        return false;
    }
    return !isSong(content.media)
           || (content.index == session.value(QStringLiteral("currentTrackIndex")).toInt()
               && QJsonArray::fromStringList(content.queue) == session.value(QStringLiteral("queue")).toArray());
}

QVariantList PlaybackSessionClient::destinations() const
{
    QVariantList result;
    const QString kind = snapshot().value(QStringLiteral("media")).toObject().value(QStringLiteral("kind")).toString();
    for (const QJsonValue &value : snapshot().value(QStringLiteral("destinations")).toArray()) {
        const QJsonObject destination = value.toObject();
        if (!destination.value(QStringLiteral("available")).toBool()) continue;
        const QString incarnation = destination.value(QStringLiteral("incarnationId")).toString();
        const bool local = incarnation == ownIncarnation();
        const QVariantMap entry{
            {QStringLiteral("incarnationId"), incarnation},
            {QStringLiteral("name"), destination.value(QStringLiteral("name")).toString()},
            {QStringLiteral("kind"), destination.value(QStringLiteral("kind")).toString()},
            {QStringLiteral("local"), local},
            {QStringLiteral("active"), local ? !remote_ : incarnation == activeIncarnation()},
            {QStringLiteral("compatible"),
             kind.isEmpty() || destination.value(QStringLiteral("capabilities")).toArray().contains(kind)},
        };
        if (local) result.prepend(entry);
        else result.append(entry);
    }
    return result;
}

QString PlaybackSessionClient::activeName() const
{
    return remote_ ? destination(activeIncarnation()).value(QStringLiteral("name")).toString() : QString();
}

QString PlaybackSessionClient::remoteKind() const
{
    return remote_ ? snapshot().value(QStringLiteral("media")).toObject().value(QStringLiteral("kind")).toString()
                   : QString();
}

bool PlaybackSessionClient::isPlaying() const
{
    if (!remote_) return false;
    const QJsonObject active = destination(activeIncarnation());
    if (!active.value(QStringLiteral("available")).toBool()) return false;
    const QString observed = active.value(QStringLiteral("observedState")).toString();
    return observed == QStringLiteral("playing")
           || (observed == QStringLiteral("unknown")
               && snapshot().value(QStringLiteral("desiredState")).toString() == QStringLiteral("playing"));
}

double PlaybackSessionClient::position() const
{
    if (!remote_) return 0;
    const double at = clockPosition_ + (isPlaying() && clock_.isValid() ? clock_.elapsed() / 1000.0 : 0.0);
    const double end = duration();
    return end > 0 ? std::min(at, end) : at;
}

double PlaybackSessionClient::duration() const
{
    if (!remote_) return 0;
    const QJsonObject media = snapshot().value(QStringLiteral("media")).toObject();
    if (!isSong(media)) return videoDuration_;
    const QVariantList track = songs_->tracks({media.value(QStringLiteral("publicId")).toString()});
    return track.first().toMap().value(QStringLiteral("duration")).toDouble();
}

double PlaybackSessionClient::volume() const
{
    if (!remote_) return -1;
    return pendingVolume_.value_or(destination(activeIncarnation()).value(QStringLiteral("observedVolume")).toDouble(-1));
}

QString PlaybackSessionClient::transferState() const
{
    return transfer().value(QStringLiteral("state")).toString();
}

bool PlaybackSessionClient::transferTargetGone() const
{
    const QString target = transfer().value(QStringLiteral("targetIncarnationId")).toString();
    return !target.isEmpty() && !destination(target).value(QStringLiteral("available")).toBool();
}

bool PlaybackSessionClient::isUnconfirmed() const
{
    return activeIsOther() && !destination(activeIncarnation()).value(QStringLiteral("available")).toBool();
}

bool PlaybackSessionClient::isOverridable() const
{
    const QJsonObject open = transfer();
    if (open.isEmpty()) return isUnconfirmed() && isBrowserOrTv(destination(activeIncarnation()));
    return transferState() == QStringLiteral("uncertain") && transferTargetGone()
           && isBrowserOrTv(destination(open.value(QStringLiteral("targetIncarnationId")).toString()));
}

bool PlaybackSessionClient::isResumable() const
{
    const QJsonObject session = snapshot();
    return isConnected() && activeIncarnation().isEmpty() && transfer().isEmpty()
           && session.value(QStringLiteral("media")).isObject()
           && session.value(QStringLiteral("position")).toDouble() > 0 && !engines_->content().busy;
}

bool PlaybackSessionClient::isBusy() const
{
    const QString state = transferState();
    return (!state.isEmpty() && state != QStringLiteral("uncertain")) || (running_ && !running_->operation.silent)
           || std::ranges::any_of(operations_, [](const Operation &operation) { return !operation.silent; });
}

PlaybackContent PlaybackSessionClient::content() const
{
    return authority_->owner() == PlaybackAuthority::Owner::Party ? PlaybackContent() : engines_->content();
}

// Following the session

void PlaybackSessionClient::handleSnapshot()
{
    updateOwner();
    updateClock();
    updateVideoTitle();
    if (activeIsOurs() && endpoint_.snapshotRevision() != savedRevision_) saveRecord();
    pollRunning();
    publishTimer_.start();
    emit changed();
}

void PlaybackSessionClient::updateOwner()
{
    PlaybackContent here = content();
    if (!here.busy) sessionPlaysHere_ = false;
    else if (activeIsOurs() && sessionHolds(here)) sessionPlaysHere_ = true;

    const QJsonObject open = transfer();
    if (activeIsOther() && open.isEmpty() && here.busy && sessionPlaysHere_) {
        sessionPlaysHere_ = false;
        releasing_ = true;
        emit releaseRequested();
        releasing_ = false;
        here = content();
    }

    // Playback that never was the session's, as when it began without a connection, stays here.
    const bool ownPlayback = here.busy && !sessionPlaysHere_;
    const bool committing = !open.isEmpty() && transferState() != QStringLiteral("preparing");
    const bool toHere = endpoint_.ownsIncarnation(open.value(QStringLiteral("targetIncarnationId")).toString());
    const bool arriving = committing && toHere;
    const bool leaving = committing && !toHere;
    remote_ = !ownPlayback && !arriving && (activeIsOther() || (leaving && !here.busy));

    const bool holds = remote_ || (leaving && !ownPlayback);
    if (holds != holding_) {
        holding_ = holds;
        if (!holds) authority_->release(PlaybackAuthority::Owner::Remote);
        else authority_->take(PlaybackAuthority::Owner::Remote, [this](const PlaybackIntent &intent) {
            // Only this device can play it, so it starts here and the other device pauses.
            if (intent.start) {
                if (isPlaying()) control({.action = PlaybackIntent::Action::Pause});
                return false;
            }
            control(intent);
            return true;
        });
    }

    if (remote_) {
        showMirror(false);
    } else if (mirroring_) {
        mirroring_ = false;
        const bool arrived = (arriving || activeIsOurs())
                             && isSong(snapshot().value(QStringLiteral("media")).toObject());
        emit mirrorEnded(arrived || (here.loaded && isSong(here.media)));
    }
}

void PlaybackSessionClient::showMirror(bool force)
{
    const QJsonObject session = snapshot();
    const QJsonObject media = session.value(QStringLiteral("media")).toObject();
    QStringList queue;
    for (const QJsonValue &id : session.value(QStringLiteral("queue")).toArray()) queue.append(id.toString());
    if (queue.isEmpty() && isSong(media)) queue.append(media.value(QStringLiteral("publicId")).toString());
    const int index = std::clamp(session.value(QStringLiteral("currentTrackIndex")).toInt(), 0,
                                 std::max(0, static_cast<int>(queue.size()) - 1));
    if (!force && mirroring_ && queue == mirroredQueue_ && index == mirroredIndex_ && isPlaying() == mirroredPlaying_) {
        return;
    }
    mirroring_ = true;
    mirroredQueue_ = queue;
    mirroredIndex_ = index;
    mirroredPlaying_ = isPlaying();
    songs_->resolve(queue, [this, queue, index](bool) {
        if (!mirroring_ || mirroredQueue_ != queue || mirroredIndex_ != index) return;
        emit mirrorRequested(songs_->tracks(queue), index, mirroredPlaying_);
        emit changed();
    });
}

void PlaybackSessionClient::updateClock()
{
    if (!remote_) {
        clockTimer_.stop();
        clockSource_ = {};
        return;
    }
    // The other device has not carried out the seek yet, so its report is about the old position.
    const auto isSeek = [](const Operation &operation) { return operation.action == QStringLiteral("seek"); };
    if ((running_ && isSeek(running_->operation)) || std::ranges::any_of(operations_, isSeek)) return;

    const QJsonObject session = snapshot();
    const QJsonObject active = destination(activeIncarnation());
    const QString observed = active.value(QStringLiteral("observedState")).toString();
    const bool reports = observed == QStringLiteral("playing") || observed == QStringLiteral("paused");
    const QJsonObject source{
        {QStringLiteral("incarnation"), activeIncarnation()},
        {QStringLiteral("state"), observed},
        {QStringLiteral("position"), (reports ? active : session).value(QStringLiteral("position"))},
        {QStringLiteral("media"), session.value(QStringLiteral("media"))},
        {QStringLiteral("index"), session.value(QStringLiteral("currentTrackIndex"))},
    };
    if (source != clockSource_) {
        clockSource_ = source;
        clockPosition_ = source.value(QStringLiteral("position")).toDouble();
        clock_.start();
        emit positionChanged();
    }
    if (isPlaying()) {
        if (!clockTimer_.isActive()) clockTimer_.start();
    } else {
        clockTimer_.stop();
    }
}

void PlaybackSessionClient::updateVideoTitle()
{
    const QJsonObject media = remoteKind() == QStringLiteral("video")
                                  ? snapshot().value(QStringLiteral("media")).toObject() : QJsonObject();
    if (sameMedia(media, videoMedia_) && media.isEmpty() == videoMedia_.isEmpty()) return;
    videoMedia_ = media;
    videoTitle_.clear();
    videoArtworkUrl_.clear();
    videoDuration_ = 0;
    if (media.isEmpty()) return;
    videoTitle_ = QStringLiteral("Video");
    QPointer<PlaybackSessionClient> self(this);
    readVideoTitle(api_, media, [self, media](const VideoTitle &title) {
        if (!self || self->videoMedia_ != media) return;
        if (!title.name.isEmpty()) self->videoTitle_ = title.name;
        self->videoArtworkUrl_ = title.artworkUrl;
        self->videoDuration_ = title.duration;
        emit self->changed();
    });
}

// Controlling another device

void PlaybackSessionClient::fail(const QString &message)
{
    message_ = message;
    emit failed(message);
    emit changed();
}

void PlaybackSessionClient::refuse(const PlaybackIntent &intent, const QString &message)
{
    using Action = PlaybackIntent::Action;
    const bool loads = intent.action == Action::Load;
    const bool plays = intent.action == Action::Play || (intent.action == Action::TogglePause && !isPlaying());
    if ((plays || (loads && !intent.keepState)) && (isUnconfirmed() || transferState() == QStringLiteral("uncertain"))) {
        remembered_ = intent;
        rememberedAt_ = QDateTime::currentDateTimeUtc();
    }
    // The listener's queue is already shown; the session's comes back.
    if (loads && !intent.tracks.isEmpty()) {
        showMirror(true);
        updateOwner();
    }
    fail(message);
}

void PlaybackSessionClient::control(const PlaybackIntent &intent)
{
    using Action = PlaybackIntent::Action;
    if (!isConnected()) return refuse(intent, kConnectionLost);
    if (transferState() == QStringLiteral("uncertain")) return refuse(intent, kUncertain);
    if (!transfer().isEmpty()) return refuse(intent, kMoving);
    if (isUnconfirmed()) return refuse(intent, kUnconfirmed);

    message_.clear();
    songs_->remember(intent.tracks);
    const auto send = [this](const QJsonObject &body) {
        Operation operation;
        operation.action = body.value(QStringLiteral("action")).toString();
        operation.body = [body] { return body; };
        operation.done = [this, action = operation.action](bool ok) {
            if (action == QStringLiteral("volume")) pendingVolume_.reset();
            if (action == QStringLiteral("load") || (!ok && action == QStringLiteral("queue"))) showMirror(true);
            clockSource_ = {};
            updateClock();
        };
        enqueue(std::move(operation));
    };

    if (intent.action == Action::Queue && intent.tracks.isEmpty()) send({{QStringLiteral("action"), QStringLiteral("stop")}});
    const QJsonObject body = controlBody(intent);
    if (body.isEmpty()) return;
    if (body.contains(QStringLiteral("volume"))) pendingVolume_ = intent.value;
    send(body);
    if (body.value(QStringLiteral("action")).toString() == QStringLiteral("seek")) {
        clockPosition_ = body.value(QStringLiteral("position")).toDouble();
        clock_.start();
        emit positionChanged();
    }
}

QJsonObject PlaybackSessionClient::controlBody(const PlaybackIntent &intent) const
{
    using Action = PlaybackIntent::Action;
    const auto named = [](const char *action) {
        return QJsonObject{{QStringLiteral("action"), QString::fromLatin1(action)}};
    };
    const auto load = [&named](const QJsonObject &media, const QVariantList &tracks, int index, double position,
                               const QString &state) {
        QJsonObject body = named("load");
        body.insert(QStringLiteral("media"), media);
        body.insert(QStringLiteral("position"), position);
        body.insert(QStringLiteral("desiredState"), state);
        if (!tracks.isEmpty()) {
            body.insert(QStringLiteral("queue"), queueIds(tracks));
            body.insert(QStringLiteral("currentTrackIndex"), index);
        }
        return body;
    };
    const auto seek = [&named](double position) {
        QJsonObject body = named("seek");
        body.insert(QStringLiteral("position"), std::max(0.0, position));
        return body;
    };
    const QString playing = QStringLiteral("playing");
    const QString desired = snapshot().value(QStringLiteral("desiredState")).toString();

    switch (intent.action) {
    case Action::Load:
        return load(intent.media, intent.tracks, intent.index, intent.value,
                    intent.keepState && desired != playing ? QStringLiteral("paused") : playing);
    case Action::Play:
        return named("play");
    case Action::Pause:
        return named("pause");
    case Action::TogglePause:
        return named(isPlaying() ? "pause" : "play");
    case Action::Next:
    case Action::Previous: {
        if (intent.action == Action::Previous && position() > kRestartAfterSeconds) return seek(0);
        if (intent.index < 0 || intent.index >= intent.tracks.size()) {
            return intent.action == Action::Next ? named("stop") : QJsonObject();
        }
        const QString id = intent.tracks.at(intent.index).toMap().value(QStringLiteral("publicId")).toString();
        return load({{QStringLiteral("kind"), QStringLiteral("song")}, {QStringLiteral("publicId"), id}},
                    intent.tracks, intent.index, 0, playing);
    }
    case Action::Seek:
        return seek(intent.value);
    case Action::Volume: {
        QJsonObject body = named("volume");
        body.insert(QStringLiteral("volume"), std::clamp(intent.value, 0.0, 1.0));
        return body;
    }
    case Action::Queue: {
        QJsonObject body = named("queue");
        body.insert(QStringLiteral("queue"), queueIds(intent.tracks));
        body.insert(QStringLiteral("currentTrackIndex"), intent.tracks.isEmpty() ? 0 : intent.index);
        return body;
    }
    }
    return {};
}

// The destination menu

void PlaybackSessionClient::transferTo(const QString &incarnationId)
{
    if (incarnationId == ownIncarnation()) return playHere();
    message_.clear();
    if (!isConnected()) return fail(kConnectionLost);
    if (!transfer().isEmpty()) return fail(transferState() == QStringLiteral("uncertain") ? kUncertain : kMoving);
    const PlaybackContent here = content();
    const auto move = [this, incarnationId] { enqueueTransfer(incarnationId, false); };
    if (here.loaded && activeIsOther() && !remote_) {
        return fail(QStringLiteral("Another device is playing too. Stop playback on one of them first."));
    }
    if (remote_ || here.media.isEmpty() || (activeIsOurs() && sessionHolds(here))) return move();
    // The session has to know what is loaded here before it can move it.
    if (here.loaded && !activeIsOurs()) return publishStart(false, move);
    Operation load;
    load.publication = here.loaded;
    load.body = [this] {
        const PlaybackContent here = content();
        return here.media.isEmpty() ? QJsonObject() : loadBody(here);
    };
    load.done = [move](bool ok) {
        if (ok) move();
    };
    enqueue(std::move(load));
}

void PlaybackSessionClient::playHere()
{
    message_.clear();
    if (!isConnected()) return fail(kConnectionLost);
    if (!transfer().isEmpty()) return fail(transferState() == QStringLiteral("uncertain") ? kUncertain : kMoving);
    if (!activeIsOurs()) enqueueTransfer({}, false);
}

void PlaybackSessionClient::checkDestination()
{
    message_.clear();
    if (!isConnected()) return fail(kConnectionLost);
    Operation operation;
    operation.kind = Operation::Kind::Reconcile;
    operation.body = [this] {
        return transferState() == QStringLiteral("uncertain")
                   ? QJsonObject{{QStringLiteral("expectedRevision"), endpoint_.snapshotRevision()}} : QJsonObject();
    };
    enqueue(std::move(operation));
}

void PlaybackSessionClient::playHereAnyway()
{
    message_.clear();
    if (!isConnected()) return fail(kConnectionLost);
    Operation operation;
    operation.kind = Operation::Kind::Override;
    operation.body = [this] {
        return isOverridable() ? QJsonObject{{QStringLiteral("incarnationId"), ownIncarnation()}} : QJsonObject();
    };
    operation.done = [this](bool ok) {
        const std::optional<PlaybackIntent> wanted = std::exchange(remembered_, std::nullopt);
        if (!ok || !wanted || !activeIncarnation().isEmpty() || !transfer().isEmpty()
            || rememberedAt_.secsTo(QDateTime::currentDateTimeUtc()) > kRememberSeconds) {
            return;
        }
        if (wanted->action == PlaybackIntent::Action::Load) {
            emit playRequested(*wanted);
            return;
        }
        Operation play;
        play.action = QStringLiteral("play");
        play.body = [] { return QJsonObject{{QStringLiteral("action"), QStringLiteral("play")}}; };
        play.done = [this](bool retained) {
            if (retained) enqueueTransfer({}, false);
        };
        enqueue(std::move(play));
    };
    enqueue(std::move(operation));
}

// Telling the session what plays here

void PlaybackSessionClient::localPlaybackChanged()
{
    // The engines report their stop before it is complete; updateOwner() goes on once it is.
    if (releasing_) return;
    updateOwner();
    updateClock();
    publishTimer_.start();
    emit changed();
}

void PlaybackSessionClient::localPositionChanged()
{
    if (!sessionPlaysHere_ || !activeIsOurs()) return;
    const PlaybackObservation observation = engines_->observe();
    if (observation.observedState == QStringLiteral("unknown")) return;
    lastPosition_ = observation.position;
    const double elapsed = reportedAt_.isValid() && observation.observedState == QStringLiteral("playing")
                               ? reportedAt_.elapsed() / 1000.0 : 0.0;
    const bool jumped = !reportedAt_.isValid()
                        || std::abs(observation.position - reportedPosition_ - elapsed) > kPositionJumpSeconds;
    if (jumped) {
        reportedPosition_ = observation.position;
        reportedAt_.start();
        if (transfer().isEmpty() && !running_) endpoint_.sendObserve();
    }
    if (jumped || !savedAt_.isValid() || savedAt_.elapsed() > timings_.checkpointMs) saveRecord();
}

QJsonObject PlaybackSessionClient::loadBody(const PlaybackContent &content) const
{
    const PlaybackObservation observation = engines_->observe();
    const bool plays = content.loaded && observation.observedState != QStringLiteral("paused");
    QJsonObject body{
        {QStringLiteral("action"), QStringLiteral("load")},
        {QStringLiteral("media"), content.media},
        {QStringLiteral("position"), content.loaded ? std::max(0.0, observation.position) : 0.0},
        {QStringLiteral("desiredState"), plays ? QStringLiteral("playing") : QStringLiteral("paused")},
    };
    if (isSong(content.media)) {
        body.insert(QStringLiteral("queue"), QJsonArray::fromStringList(content.queue));
        body.insert(QStringLiteral("currentTrackIndex"), content.index);
    }
    return body;
}

void PlaybackSessionClient::publish()
{
    if (!isConnected() || authority_->owner() != PlaybackAuthority::Owner::Local || running_ || !operations_.isEmpty()
        || !transfer().isEmpty() || !snapshot().value(QStringLiteral("commands")).toArray().isEmpty()) {
        return;
    }
    const PlaybackContent here = engines_->content();
    const QString observed = engines_->observe().observedState;
    const QJsonObject session = snapshot();
    if (!here.loaded || observed == QStringLiteral("stopped")) {
        // The report releases the session, which keeps its position for another device.
        if (activeIsOurs() && session.value(QStringLiteral("observedState")).toString() != QStringLiteral("stopped")) {
            endpoint_.sendObserve();
        }
        return;
    }
    if (observed == QStringLiteral("unknown") || activeIsOther()) return;
    const bool playing = observed == QStringLiteral("playing");
    if (!activeIsOurs()) {
        if (playing && !wasJustRefused(loadBody(here))) publishStart(true);
        return;
    }

    const QJsonObject media = session.value(QStringLiteral("media")).toObject();
    const QJsonArray queue = QJsonArray::fromStringList(here.queue);
    // The server leaves both fields out at their defaults.
    const auto subtitles = [](const QJsonObject &video) {
        return std::pair(video.value(QStringLiteral("selectedSubtitleKey")).toString(QStringLiteral("off")),
                         video.value(QStringLiteral("subtitleOffsetMs")).toInt());
    };
    if (!sameMedia(here.media, media)) {
        enqueuePublication(loadBody(here));
    } else if (isSong(media) && queue != session.value(QStringLiteral("queue")).toArray()) {
        enqueuePublication({{QStringLiteral("action"), QStringLiteral("queue")},
                            {QStringLiteral("queue"), queue},
                            {QStringLiteral("currentTrackIndex"), here.index}});
    } else if (!sessionHolds(here)) {
        enqueuePublication(loadBody(here));
    } else if (!isSong(media) && subtitles(here.media) != subtitles(media)) {
        enqueuePublication({{QStringLiteral("action"), QStringLiteral("subtitle")},
                            {QStringLiteral("media"), here.media},
                            {QStringLiteral("persistSubtitlePreference"), false}});
    } else if (playing != (session.value(QStringLiteral("desiredState")).toString() == QStringLiteral("playing"))) {
        enqueuePublication({{QStringLiteral("action"), playing ? QStringLiteral("play") : QStringLiteral("pause")}});
    }
}

bool PlaybackSessionClient::wasJustRefused(const QJsonObject &body) const
{
    QJsonObject comparable = body;
    comparable.remove(QStringLiteral("position"));
    return comparable == refusedPublication_ && refusedAt_.isValid() && refusedAt_.elapsed() < kRefusedPublicationMs;
}

void PlaybackSessionClient::enqueuePublication(const QJsonObject &body)
{
    if (wasJustRefused(body)) return;
    Operation operation;
    operation.publication = true;
    operation.silent = true;
    operation.body = [body] { return body; };
    operation.done = [this, body](bool ok) {
        if (ok) return;
        refusedPublication_ = body;
        refusedPublication_.remove(QStringLiteral("position"));
        refusedAt_.start();
    };
    enqueue(std::move(operation));
}

void PlaybackSessionClient::publishStart(bool silent, std::function<void()> then)
{
    const QJsonObject body = loadBody(content());
    const auto refused = [this, body] {
        refusedPublication_ = body;
        refusedPublication_.remove(QStringLiteral("position"));
        refusedAt_.start();
    };
    Operation load;
    load.publication = true;
    load.silent = silent;
    load.body = [body] { return body; };
    load.done = [this, silent, then = std::move(then), refused](bool ok) {
        if (!ok) return refused();
        Operation start;
        start.kind = Operation::Kind::Transfer;
        start.publication = true;
        start.silent = silent;
        start.body = [this] { return QJsonObject{{QStringLiteral("targetIncarnationId"), ownIncarnation()}}; };
        start.done = [then, refused](bool committed) {
            if (!committed) refused();
            else if (then) then();
        };
        enqueue(std::move(start));
    };
    enqueue(std::move(load));
}

bool PlaybackSessionClient::isPublication(const PlaybackCommand &command) const
{
    if (!running_ || !running_->operation.publication) return false;
    if (running_->operation.kind == Operation::Kind::Control) {
        return command.attemptId == running_->body.value(QStringLiteral("requestId")).toString();
    }
    const QJsonObject open = transfer();
    return command.attemptId == open.value(QStringLiteral("attemptId")).toString()
           && endpoint_.ownsIncarnation(open.value(QStringLiteral("targetIncarnationId")).toString())
           && !open.value(QStringLiteral("sourceIncarnationId")).isString();
}

// Requests

void PlaybackSessionClient::enqueueTransfer(const QString &incarnationId, bool silent)
{
    Operation operation;
    operation.kind = Operation::Kind::Transfer;
    operation.silent = silent;
    operation.body = [this, incarnationId] {
        return QJsonObject{{QStringLiteral("targetIncarnationId"),
                            incarnationId.isEmpty() ? ownIncarnation() : incarnationId}};
    };
    enqueue(std::move(operation));
}

void PlaybackSessionClient::enqueue(Operation operation)
{
    // Only the last of several waiting seeks or volume changes matters.
    const bool replaces = operation.action == QStringLiteral("seek") || operation.action == QStringLiteral("volume");
    if (replaces && !operations_.isEmpty() && operations_.last().action == operation.action) operations_.removeLast();
    operations_.append(std::move(operation));
    startNext();
    emit changed();
}

void PlaybackSessionClient::startNext()
{
    while (!running_ && !operations_.isEmpty() && isConnected()) {
        Operation operation = operations_.takeFirst();
        const QJsonObject body = operation.body();
        if (body.isEmpty()) {
            if (operation.done) operation.done(true);
            continue;
        }
        running_.emplace();
        running_->operation = std::move(operation);
        running_->body = body;
        running_->since.start();
        running_->body.insert(QStringLiteral("expectedRevision"), endpoint_.snapshotRevision());
        if (running_->operation.kind != Operation::Kind::Reconcile) {
            running_->body.insert(QStringLiteral("requestId"), uuidString());
        }
        post();
    }
}

void PlaybackSessionClient::pollRunning()
{
    if (running_ && !running_->requesting) post();
}

void PlaybackSessionClient::post()
{
    const Operation::Kind kind = running_->operation.kind;
    if (running_->since.elapsed() > (kind == Operation::Kind::Transfer ? timings_.transferMs : timings_.controlMs)) {
        finish(false, kUnanswered);
        return;
    }
    if (!api_) return;
    retryTimer_.stop();
    running_->requesting = true;
    QString path;
    QList<QPair<QByteArray, QByteArray>> headers;
    switch (kind) {
    case Operation::Kind::Control: path = QStringLiteral("/api/session/control"); break;
    case Operation::Kind::Transfer: path = QStringLiteral("/api/session/transfer"); break;
    case Operation::Kind::Reconcile: path = QStringLiteral("/api/session/reconcile"); break;
    case Operation::Kind::Override:
        path = QStringLiteral("/api/session/override");
        headers.append({QByteArrayLiteral("X-Baander-Playback-Endpoint"), endpoint_.endpoint().capability.toUtf8()});
        break;
    }
    QPointer<PlaybackSessionClient> self(this);
    api_->postJson(path, running_->body, headers, [self, generation = generation_](const ApiResponse &response) {
        if (self && self->generation_ == generation && self->running_) self->handleAnswer(response);
    });
}

void PlaybackSessionClient::handleAnswer(const ApiResponse &response)
{
    if (isUnanswered(response)) {
        // The same body again: the server answers a request id it has seen with that request's result.
        running_->requesting = false;
        retryTimer_.start(timings_.retryMs);
        return;
    }
    if (response.status == 409) {
        rebuildAfterConflict(apiErrorMessage(response, kRefused));
        return;
    }
    if (!response.ok) {
        finish(false, apiErrorMessage(response, kRefused));
        return;
    }
    const QJsonObject answer = response.json.object().value(QStringLiteral("data")).toObject();
    endpoint_.acceptSnapshot(answer);
    if (!running_) return;

    bool ended = true;
    bool ok = true;
    QString message;
    if (running_->operation.kind == Operation::Kind::Transfer) {
        const QJsonObject result = answer.value(QStringLiteral("transferResult")).toObject();
        const QString state = result.value(QStringLiteral("state")).toString();
        ok = state == QStringLiteral("committed");
        ended = ok || state == QStringLiteral("failed") || state == QStringLiteral("uncertain");
        message = state == QStringLiteral("uncertain")
                      ? kUncertain : transferFailure(result.value(QStringLiteral("rejectionReason")).toString());
    } else if (running_->operation.kind != Operation::Kind::Reconcile) {
        const QString outcome = answer.value(QStringLiteral("requestResult")).toObject()
                                    .value(QStringLiteral("outcome")).toString();
        static const QStringList successes{
            QStringLiteral("retained"), QStringLiteral("applied"), QStringLiteral("playing"),
            QStringLiteral("paused"), QStringLiteral("stopped"), QStringLiteral("overridden"),
        };
        ok = successes.contains(outcome);
        ended = !outcome.isEmpty();
        message = controlFailure(outcome);
    }
    if (ended) {
        finish(ok, message);
        return;
    }
    running_->requesting = false;
    // A snapshot that overtook this answer may have brought the outcome, and no other will follow it.
    const bool overtaken = answer.value(QStringLiteral("revision")).toInt() < endpoint_.snapshotRevision();
    retryTimer_.start(overtaken ? 0 : timings_.pollMs);
}

void PlaybackSessionClient::rebuildAfterConflict(const QString &message)
{
    QPointer<PlaybackSessionClient> self(this);
    api_->get(QStringLiteral("/api/session/snapshot"), [self, message, generation = generation_](const ApiResponse &response) {
        if (!self || self->generation_ != generation || !self->running_) return;
        if (response.ok) self->endpoint_.acceptSnapshot(response.json.object().value(QStringLiteral("data")).toObject());
        if (!self->running_) return;
        Running &running = *self->running_;
        const int revision = self->endpoint_.snapshotRevision();
        if (!response.ok || running.rebuilds >= kMaxRebuilds
            || running.body.value(QStringLiteral("expectedRevision")).toInt() == revision) {
            self->finish(false, message);
            return;
        }
        ++running.rebuilds;
        running.body = running.operation.body();
        if (running.body.isEmpty()) {
            self->finish(true);
            return;
        }
        running.body.insert(QStringLiteral("expectedRevision"), revision);
        if (running.operation.kind != Operation::Kind::Reconcile) {
            running.body.insert(QStringLiteral("requestId"), uuidString());
        }
        self->post();
    });
}

void PlaybackSessionClient::finish(bool ok, const QString &message)
{
    const Operation operation = std::move(running_->operation);
    running_.reset();
    retryTimer_.stop();
    if (!ok && operation.silent) qWarning().noquote() << "Playback here could not be published:" << message;
    else if (!ok) fail(message);
    if (operation.done) operation.done(ok);
    startNext();
    updateClock();
    publishTimer_.start();
    emit changed();
}

// Recovery of playback that a crash left behind

void PlaybackSessionClient::startRecovery()
{
    if (recovery_ != Recovery::Waiting || !api_) return;
    const QDateTime expiresAt = QDateTime::fromString(
        recoveryRecord_.value(QStringLiteral("recoveryExpiresAt")).toString(), Qt::ISODate);
    if (expiresAt.isValid() && expiresAt <= QDateTime::currentDateTimeUtc()) {
        finishRecovery(Recovery::Expired);
        return;
    }
    recovery_ = Recovery::Running;
    QJsonObject body = recoveryRecord_;
    body.remove(QStringLiteral("recoveryExpiresAt"));
    QPointer<PlaybackSessionClient> self(this);
    api_->postJson(QStringLiteral("/api/session/recover-local"), body,
                   [self, generation = generation_](const ApiResponse &response) {
        if (!self || self->generation_ != generation) return;
        if (response.ok) {
            self->finishRecovery(Recovery::Recovered);
        } else if (response.status >= 400 && !isUnanswered(response) && response.status != 401) {
            self->finishRecovery(Recovery::Refused);
        } else if (++self->recoveryAttempts_ >= kMaxRecoveryAttempts) {
            self->finishRecovery(Recovery::Retryable);
        } else {
            self->recovery_ = Recovery::Waiting;
            self->recoveryTimer_.start(self->timings_.retryMs << self->recoveryAttempts_);
        }
    });
    emit changed();
}

void PlaybackSessionClient::finishRecovery(Recovery outcome)
{
    recovery_ = outcome;
    // The registration retires this installation's earlier incarnation, and the server then lets go
    // of its playback at the last position it was told.
    if (!endpointAttached_) {
        endpointAttached_ = true;
        endpoint_.attach(api_, socket_);
    }
    emit changed();
}

void PlaybackSessionClient::retryRecovery()
{
    if (recovery_ != Recovery::Retryable) return;
    recovery_ = Recovery::Waiting;
    recoveryAttempts_ = 0;
    startRecovery();
}

QString PlaybackSessionClient::recoveryMessage() const
{
    switch (recovery_) {
    case Recovery::None:
        return {};
    case Recovery::Waiting:
    case Recovery::Running:
        return QStringLiteral("Checking previous local playback…");
    case Recovery::Recovered:
        return isResumable() ? QStringLiteral("Previous local playback stopped. Resume when ready.") : QString();
    case Recovery::Refused:
        return isUnconfirmed() ? QStringLiteral("The server refused the recovery of previous playback. "
                                                "It remains unconfirmed.") : QString();
    case Recovery::Expired:
        return isUnconfirmed() ? QStringLiteral("The recovery of previous playback has expired. "
                                                "It remains unconfirmed.") : QString();
    case Recovery::Retryable:
        return QStringLiteral("The server did not answer the check of previous local playback.");
    }
    return {};
}

void PlaybackSessionClient::saveRecord()
{
    const QJsonObject registration = endpoint_.registration();
    const QString credential = registration.value(QStringLiteral("recoveryCredential")).toString();
    if (credential.isEmpty() || account_.isEmpty()) return;
    const QJsonObject session = snapshot();
    const bool plays = activeIsOurs() && sessionHolds(content());
    savedRevision_ = endpoint_.snapshotRevision();
    savedAt_.start();
    store_.save(account_, {
        {QStringLiteral("tabId"), store_.tabId()},
        {QStringLiteral("incarnationId"), ownIncarnation()},
        {QStringLiteral("recoveryCredential"), credential},
        {QStringLiteral("recoveryExpiresAt"), registration.value(QStringLiteral("recoveryExpiresAt"))},
        {QStringLiteral("checkpoint"), QJsonObject{
            {QStringLiteral("media"), activeIsOurs() ? session.value(QStringLiteral("media")) : QJsonValue::Null},
            {QStringLiteral("revision"), endpoint_.snapshotRevision()},
            {QStringLiteral("currentTrackIndex"), session.value(QStringLiteral("currentTrackIndex")).toInt()},
            {QStringLiteral("position"), plays ? std::max(0.0, engines_->observe().position)
                                               : session.value(QStringLiteral("position")).toDouble()},
        }},
    });
}

} // namespace baander::core
