#include "playback/party_sync.h"

#include <QDateTime>
#include <QJsonArray>
#include <QStringList>

#include <algorithm>
#include <cmath>

namespace baander::playback {

using core::PlaybackAuthority;
using core::PlaybackIntent;

namespace {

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
/** A seek that takes longer has stalled, which says nothing about the next one. */
constexpr double kLongestSeekLead = 3;
/** A position within this many seconds of an item's end counts as its end. */
constexpr double kEndTolerance = 0.1;

QString text(const QJsonObject &object, const char *key)
{
    return object.value(QLatin1String(key)).toString();
}

bool isPlaying(const QJsonObject &party)
{
    return text(party, "playbackState") == QStringLiteral("playing");
}

PartyMediaKind mediaKind(const QJsonObject &party)
{
    return text(party, "kind") == QStringLiteral("jam") ? PartyMediaKind::Song : PartyMediaKind::Video;
}

QString kindName(PartyMediaKind kind)
{
    return kind == PartyMediaKind::Song ? QStringLiteral("song") : QStringLiteral("video");
}

} // namespace

double partyTargetPosition(double anchorPosition, double anchorInstant, bool playing, double serverNow)
{
    if (!playing) return anchorPosition;
    // An estimate a few milliseconds before the anchor would put the start of an item below 0.
    return std::max(0.0, anchorPosition + (serverNow - anchorInstant) / 1000.0);
}

PartySyncDecision decidePartySync(PartyMediaKind kind, double position, double target, bool seekNow)
{
    const bool song = kind == PartyMediaKind::Song;
    const double drift = position - target;
    const double distance = std::abs(drift);
    if (seekNow || distance > (song ? kSongSeekBoundary : kVideoSeekBoundary)) {
        return {PartySyncDecision::Action::Seek, drift, 1};
    }
    if (distance <= kTolerance) return {PartySyncDecision::Action::None, drift, 1};
    const double nudge = song ? kSongNudge : kVideoNudge;
    return {PartySyncDecision::Action::Nudge, drift, drift > 0 ? 1 - nudge : 1 + nudge};
}

PartyPlayback::PartyPlayback(core::PartyClient *client, PartyPlayer *player, core::PlaybackAuthority *authority,
                             const QString &deviceId, QObject *parent)
    : QObject(parent)
    , client_(client)
    , player_(player)
    , authority_(authority)
    , deviceId_(deviceId)
    , seekLead_(kFirstSeekLead)
{
    setTiming({});
    connect(&timer_, &QTimer::timeout, this, &PartyPlayback::tick);
    // The players report in the middle of what they do, and a step may command them again.
    connect(player_, &PartyPlayer::changed, this, &PartyPlayback::tick, Qt::QueuedConnection);
    connect(client_, &core::PartyClient::changed, this, &PartyPlayback::evaluate);
    connect(client_, &core::PartyClient::noticeReceived, this, &PartyPlayback::noticeReceived);
    connect(client_, &core::PartyClient::memberEvent, this, &PartyPlayback::memberEvent);
    connect(client_, &core::PartyClient::refused, this, &PartyPlayback::refused);
}

PartyPlayback::~PartyPlayback()
{
    release();
    authority_->watch({});
}

void PartyPlayback::setTiming(const Timing &timing)
{
    timing_ = timing;
    timer_.setInterval(timing.syncMs);
}

QString PartyPlayback::modeName() const
{
    switch (mode_) {
    case Mode::Idle: return QStringLiteral("idle");
    case Mode::Standby: return QStringLiteral("standby");
    case Mode::Elsewhere: return QStringLiteral("elsewhere");
    case Mode::Following: return QStringLiteral("following");
    case Mode::SteppedOut: return QStringLiteral("stepped-out");
    }
    return {};
}

bool PartyPlayback::hasControl() const
{
    const QJsonObject party = client_->state();
    const QString host = text(party, "hostUserId");
    return !host.isEmpty() && (host == client_->userId() || party.value(QStringLiteral("controlShared")).toBool());
}

QString PartyPlayback::artworkPath() const
{
    const QString item = text(client_->state().value(QStringLiteral("currentItem")).toObject(), "publicId");
    if (!playsHere() || item.isEmpty()) return {};
    return QStringLiteral("/api/party/sessions/%1/items/%2/artwork").arg(client_->sessionId(), item);
}

// Whether the party plays here

void PartyPlayback::evaluate()
{
    authority_->setPartyControl(hasControl());
    if (client_->sessionId().isEmpty()) {
        localStep_.reset();
        release();
        setMode(Mode::Idle);
        dropPendingStart();
    } else if (const QJsonObject party = client_->state(); !party.isEmpty()) {
        const QJsonObject member = client_->ownMember();
        const QString device = text(member, "followDevice");
        if (device != deviceId_) {
            localStep_.reset();
            release();
            setMode(device.isEmpty() ? Mode::Standby : Mode::Elsewhere);
        } else {
            const Mode told = text(member, "state") == QStringLiteral("stepped_out") ? Mode::SteppedOut : Mode::Following;
            if (localStep_ == told) localStep_.reset();
            const Mode next = localStep_.value_or(told);
            if (next == Mode::Following && mode_ != Mode::Following) seekNow_ = true;
            setMode(next);
            take(party);
        }
    }
    emit changed();
    tick();
}

void PartyPlayback::setMode(Mode mode)
{
    if (mode_ == mode) return;
    mode_ = mode;
    const bool besideParty = mode == Mode::Standby || mode == Mode::Elsewhere;
    authority_->watch(besideParty ? PlaybackAuthority::Handler([this](const PlaybackIntent &intent) { return route(intent); })
                                  : PlaybackAuthority::Handler());
}

void PartyPlayback::take(const QJsonObject &party)
{
    const QString id = text(party, "publicId");
    if (taken_ && taken_->party == id) return;
    release();
    player_->silence();
    authority_->take(PlaybackAuthority::Owner::Party, [this](const PlaybackIntent &intent) { return route(intent); });
    taken_ = Taken{id, mediaKind(party)};
    seekNow_ = true;
    timer_.start();
}

void PartyPlayback::release()
{
    timer_.stop();
    requestedItem_.clear();
    loadedItem_.clear();
    reportedItem_.clear();
    reportedAt_.reset();
    retryAt_.reset();
    failedItem_.clear();
    noStream_ = false;
    seekStartedAt_.reset();
    if (!taken_) return;
    taken_.reset();
    player_->release();
    authority_->release(PlaybackAuthority::Owner::Party);
}

void PartyPlayback::enter(const QString &sessionId)
{
    follow(sessionId);
    playHere();
}

bool PartyPlayback::playHere()
{
    seekNow_ = true;
    return client_->playHere(deviceId_);
}

void PartyPlayback::stepOut()
{
    if (!playsHere()) return;
    if (mode_ == Mode::Following) {
        localStep_ = Mode::SteppedOut;
        client_->stepOut();
        setMode(Mode::SteppedOut);
        emit changed();
    }
    player_->setSpeed(1);
    player_->pause();
}

void PartyPlayback::backToParty()
{
    if (mode_ != Mode::SteppedOut) return;
    localStep_ = Mode::Following;
    client_->returnToParty();
    seekNow_ = true;
    setMode(Mode::Following);
    emit changed();
    tick();
}

void PartyPlayback::leave()
{
    client_->leave([self = QPointer(this)](bool ok, const QString &error) {
        if (self && !ok) emit self->message(error, QStringLiteral("error"));
    });
}

// Keeping to the party's position

void PartyPlayback::tick()
{
    if (!taken_ || !playsHere() || text(client_->state(), "publicId") != taken_->party) return;
    step();
    reportDue();
}

void PartyPlayback::step()
{
    const QJsonObject party = client_->state();
    const QJsonObject item = party.value(QStringLiteral("currentItem")).toObject();
    const QString itemId = text(item, "publicId");
    if (text(item, "mediaId").isEmpty()) {
        if (!requestedItem_.isEmpty()) player_->pause();
        requestedItem_.clear();
        loadedItem_.clear();
        return;
    }
    const std::optional<double> target = targetPosition();
    const auto loadItem = [&] { load(item, target.value_or(party.value(QStringLiteral("anchorPosition")).toDouble())); };
    if (requestedItem_ != itemId) return loadItem();

    const PartyPlayerState player = player_->state();
    if (player.load == PartyPlayerState::Load::Failed) {
        loadedItem_.clear();
        if (!retryAt_) loadFailed(itemId, player);
        else if (now_() >= *retryAt_) loadItem();
        return;
    }
    if (player.load != PartyPlayerState::Load::Loaded) return;
    if (loadedItem_ != itemId) {
        loadedItem_ = itemId;
        failedItem_.clear();
        noStream_ = false;
        seekNow_ = true;
    }
    if (player.settling) return;
    if (seekStartedAt_) {
        seekLead_ = std::min(kLongestSeekLead, static_cast<double>(now_() - *seekStartedAt_) / 1000.0);
        seekStartedAt_.reset();
    }
    if (!target || mode_ == Mode::SteppedOut) return;

    const std::optional<double> duration = item.value(QStringLiteral("duration")).isDouble()
        ? std::optional(item.value(QStringLiteral("duration")).toDouble()) : std::nullopt;
    // The file can be a little shorter than the item says.
    const bool atEnd = (duration && *target >= *duration - kEndTolerance) || (player.ended && *target >= player.position);
    if (!isPlaying(party) || atEnd) {
        player_->setSpeed(1);
        if (!player.paused) player_->pause();
        const bool away = std::abs(player.position - *target) > kTolerance;
        if ((std::exchange(seekNow_, false) || away) && !(player.ended && atEnd)) seek(*target, false);
        return;
    }
    const PartySyncDecision decision = decidePartySync(taken_->kind, player.position, *target,
                                                       std::exchange(seekNow_, false));
    player_->setSpeed(decision.speed);
    if (decision.action == PartySyncDecision::Action::Seek) {
        const double lead = duration ? std::min(seekLead_, std::max(0.0, *duration - kEndTolerance - *target)) : seekLead_;
        seek(*target + lead, true);
    } else if (player.paused && !player.ended) {
        // Play starts a title that has ended again from its beginning.
        player_->play();
    }
}

void PartyPlayback::seek(double position, bool play)
{
    if (play) seekStartedAt_ = now_();
    player_->seek(position);
    if (play) player_->play();
}

void PartyPlayback::load(const QJsonObject &item, double position)
{
    requestedItem_ = text(item, "publicId");
    loadedItem_.clear();
    retryAt_.reset();
    seekStartedAt_.reset();
    PartyMedia media;
    media.party = taken_->party;
    media.kind = taken_->kind;
    media.mediaId = text(item, "mediaId");
    media.duration = item.value(QStringLiteral("duration")).toDouble();
    for (const QJsonValue &value : client_->state().value(QStringLiteral("queue")).toArray()) {
        const QJsonObject entry = value.toObject();
        if (text(entry, "publicId") != requestedItem_) continue;
        media.title = text(entry, "title");
        media.subtitle = text(entry, "subtitle");
    }
    player_->load(media, std::max(0.0, position));
}

void PartyPlayback::loadFailed(const QString &itemId, const PartyPlayerState &player)
{
    retryAt_ = now_() + timing_.retryMs;
    const bool noStream = player.refusal == QStringLiteral("party_no_stream_free");
    const bool told = failedItem_ == itemId && noStream_ == noStream;
    if (noStream_ != noStream) reportedAt_.reset();
    noStream_ = noStream;
    failedItem_ = itemId;
    if (told) return;
    emit message(noStream ? QStringLiteral("No stream is free for this party. Try again when another member stops playing.")
                          : QStringLiteral("This party item could not be loaded here."), QStringLiteral("error"));
}

void PartyPlayback::retry()
{
    if (!retryAt_) return;
    retryAt_ = now_();
    tick();
}

std::optional<double> PartyPlayback::targetPosition() const
{
    const QJsonObject party = client_->state();
    const double anchor = party.value(QStringLiteral("anchorPosition")).toDouble();
    if (!isPlaying(party)) return anchor;
    const std::optional<double> serverNow = client_->clock().serverNow();
    const QString anchorAt = text(party, "anchorAt");
    const QDateTime instant = QDateTime::fromString(anchorAt.isEmpty() ? text(party, "serverTime") : anchorAt, Qt::ISODateWithMs);
    if (!serverNow || !instant.isValid()) return std::nullopt;
    return partyTargetPosition(anchor, static_cast<double>(instant.toMSecsSinceEpoch()), true, *serverNow);
}

void PartyPlayback::reportDue()
{
    const qint64 now = now_();
    // The start of an item waits for its members' loads, so a new one is reported at once.
    if (reportedAt_ && loadedItem_ == reportedItem_ && now - *reportedAt_ < timing_.reportMs) return;

    const QString itemId = text(client_->state().value(QStringLiteral("currentItem")).toObject(), "publicId");
    const bool loaded = !itemId.isEmpty() && loadedItem_ == itemId;
    QJsonObject report{{QStringLiteral("deviceId"), deviceId_}, {QStringLiteral("loaded"), loaded}};
    if (!itemId.isEmpty()) report.insert(QStringLiteral("itemId"), itemId);
    QString health = noStream_ ? QStringLiteral("no_stream") : QStringLiteral("buffering");
    bool ended = false;
    if (loaded) {
        const PartyPlayerState player = player_->state();
        ended = player.ended;
        report.insert(QStringLiteral("position"), std::max(0.0, player.position));
        // A member who stepped out plays on their own, so their distance from the party is no drift.
        const std::optional<double> target = mode_ == Mode::SteppedOut ? std::nullopt : targetPosition();
        const double drift = target ? player.position - *target : 0;
        if (target) report.insert(QStringLiteral("drift"), drift);
        if (!player.buffering) {
            health = std::abs(drift) > kTolerance ? QStringLiteral("catching_up") : QStringLiteral("in_sync");
        }
    }
    report.insert(QStringLiteral("health"), health);
    report.insert(QStringLiteral("ended"), ended);
    if (client_->report(report)) {
        reportedAt_ = now;
        reportedItem_ = loadedItem_;
    }
}

// What the listener asks of playback

bool PartyPlayback::route(const PlaybackIntent &intent)
{
    using Action = PlaybackIntent::Action;
    // An edit of the listener's own queue, as when its current track is removed.
    if (intent.keepState) return false;
    const bool starts = intent.action == Action::Load || intent.action == Action::Play;
    if (!taken_) {
        if (starts) holdStart(intent);
        return starts;
    }
    if (taken_->kind == PartyMediaKind::Video && !intent.tracks.isEmpty()) {
        // This is about the listener's own music, which stands paused behind the party's video.
        const bool startsMusic = starts || intent.action == Action::TogglePause || intent.action == Action::Next
                                 || intent.action == Action::Previous;
        if (startsMusic) holdStart(intent);
        return startsMusic;
    }
    switch (intent.action) {
    case Action::Load:
        holdStart(intent);
        return true;
    case Action::Play:
        play();
        return true;
    case Action::Pause:
        pause();
        return true;
    case Action::TogglePause: {
        const bool plays = mode_ == Mode::Following ? isPlaying(client_->state()) : !player_->state().paused;
        if (plays) pause();
        else play();
        return true;
    }
    case Action::Seek:
        seekFor(intent.value);
        return true;
    case Action::Previous:
        seekFor(0);
        return true;
    case Action::Next:
        skip();
        return true;
    case Action::Volume:
        player_->setVolume(intent.value);
        return true;
    case Action::Queue:
        // The listener's own queue, which the party's items are no part of.
        return false;
    }
    return false;
}

void PartyPlayback::play()
{
    if (mode_ == Mode::Following && hasControl()) {
        client_->command({{QStringLiteral("action"), QStringLiteral("play")}});
        return;
    }
    if (mode_ == Mode::Following) stepOut();
    player_->play();
}

void PartyPlayback::pause()
{
    if (mode_ == Mode::Following && hasControl()) client_->command({{QStringLiteral("action"), QStringLiteral("pause")}});
    else stepOut();
}

void PartyPlayback::seekFor(double position)
{
    if (!std::isfinite(position)) return;
    position = std::max(0.0, position);
    if (mode_ == Mode::Following && hasControl()) {
        client_->command({{QStringLiteral("action"), QStringLiteral("seek")}, {QStringLiteral("position"), position}});
        return;
    }
    if (mode_ == Mode::Following) stepOut();
    player_->seek(position);
}

void PartyPlayback::skip()
{
    if (mode_ == Mode::Following && hasControl()) client_->command({{QStringLiteral("action"), QStringLiteral("skip")}});
    else emit message(QStringLiteral("Only the host can skip while shared control is off."), QStringLiteral("info"));
}

// Starting something else

QVariantMap PartyPlayback::pendingStart() const
{
    if (!pendingStart_) return {};
    const QString title = pendingStart_->title.isEmpty()
        ? pendingStart_->tracks.value(pendingStart_->index).toMap().value(QStringLiteral("title")).toString()
        : pendingStart_->title;
    const QString kind = text(pendingStart_->media, "kind");
    const QJsonObject party = client_->state();
    return {
        {QStringLiteral("title"), title},
        {QStringLiteral("kind"), kind},
        {QStringLiteral("addable"), pendingStart_->action == PlaybackIntent::Action::Load && !party.isEmpty()
                                        && kind == kindName(mediaKind(party))},
    };
}

void PartyPlayback::holdStart(const PlaybackIntent &intent)
{
    pendingStart_ = intent;
    emit pendingStartChanged();
}

void PartyPlayback::dropPendingStart()
{
    if (!pendingStart_) return;
    pendingStart_.reset();
    emit pendingStartChanged();
}

void PartyPlayback::resolvePendingStart(const QString &choice)
{
    if (!pendingStart_) return;
    const bool addable = pendingStart().value(QStringLiteral("addable")).toBool();
    const PlaybackIntent intent = *pendingStart_;
    dropPendingStart();
    if (choice == QStringLiteral("add")) {
        if (addable) addToParty(intent);
    } else if (choice == QStringLiteral("leave")) {
        client_->leave([self = QPointer(this), intent](bool ok, const QString &error) {
            if (!self) return;
            if (ok) emit self->playRequested(intent);
            else emit self->message(error, QStringLiteral("error"));
        });
    }
}

void PartyPlayback::addToParty(const PlaybackIntent &intent)
{
    QStringList ids;
    for (const QVariant &track : intent.tracks.mid(std::max(0, intent.index))) {
        ids.append(track.toMap().value(QStringLiteral("publicId")).toString());
    }
    if (ids.isEmpty()) ids = {text(intent.media, "publicId")};
    client_->addToQueue(text(intent.media, "kind"), ids, [self = QPointer(this), count = ids.size()](bool ok, const QString &error) {
        if (!self) return;
        if (!ok) emit self->message(error, QStringLiteral("error"));
        else if (count == 1) emit self->message(QStringLiteral("Added to the party"), QStringLiteral("info"));
        else emit self->message(QStringLiteral("Added %1 songs to the party").arg(count), QStringLiteral("info"));
    });
}

} // namespace baander::playback
