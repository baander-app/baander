#include "core/party_client.h"

#include "core/catalog_util.h"

#include <QDateTime>
#include <QJsonArray>
#include <QUrl>
#include <QUuid>

#include <algorithm>
#include <cmath>

#ifdef Q_OS_UNIX
#include <time.h>
#else
#include <QElapsedTimer>
#endif

namespace baander::core {

namespace {

constexpr qsizetype kSampleWindow = 8;
constexpr qsizetype kWarmUpSamples = 3;
constexpr qsizetype kUnansweredSamples = 8;

/** The notices after which the account no longer takes part in the party they name. */
const QStringList kDepartures{
    QStringLiteral("left"), QStringLiteral("removed"), QStringLiteral("removed_by_administrator"),
    QStringLiteral("access_ended"), QStringLiteral("party_ended"), QStringLiteral("party_ended_by_administrator"),
};

/** The codes of the party's own refusals; the socket's `error` messages also carry others. */
const QStringList kRefusals{
    QStringLiteral("party_ended"), QStringLiteral("party_full"), QStringLiteral("party_join_declined"),
    QStringLiteral("party_removed_by_host"), QStringLiteral("party_removed_by_administrator"),
    QStringLiteral("parties_switched_off"), QStringLiteral("party_concurrent_limit"),
    QStringLiteral("party_no_stream_free"), QStringLiteral("party_may_not_host"),
    QStringLiteral("party_queue_full"), QStringLiteral("party_in_another_party"),
    QStringLiteral("party_not_invited"), QStringLiteral("party_invitee_removed_by_administrator"),
    QStringLiteral("party_room_busy"),
};

QString text(const QJsonObject &object, const char *key)
{
    return object.value(QLatin1String(key)).toString();
}

QString newRequestId()
{
    return QUuid::createUuid().toString(QUuid::WithoutBraces);
}

} // namespace

qint64 continuousMilliseconds()
{
#ifdef Q_OS_UNIX
#ifdef Q_OS_LINUX
    constexpr clockid_t clock = CLOCK_BOOTTIME;
#else
    constexpr clockid_t clock = CLOCK_MONOTONIC;
#endif
    timespec now{};
    clock_gettime(clock, &now);
    return static_cast<qint64>(now.tv_sec) * 1000 + now.tv_nsec / 1'000'000;
#else
    QElapsedTimer now;
    now.start();
    return now.msecsSinceReference();
#endif
}

PartyClock::PartyClock(std::function<void(qint64)> request, QObject *parent)
    : QObject(parent)
    , request_(std::move(request))
{
    timer_.setSingleShot(true);
    connect(&timer_, &QTimer::timeout, this, &PartyClock::ask);
}

void PartyClock::start()
{
    samples_.clear();
    sentAt_.clear();
    ask();
}

void PartyClock::stop()
{
    timer_.stop();
    sentAt_.clear();
}

void PartyClock::ask()
{
    lastSentAt_ = now_();
    sentAt_.insert(++number_, lastSentAt_);
    sentAt_.remove(number_ - kUnansweredSamples);
    // The next request does not wait for this answer, so a lost one does not end the sampling.
    timer_.start(isSettled() ? timing_.steadyMs : timing_.warmUpMs);
    request_(number_);
}

void PartyClock::receive(qint64 number, const QString &serverTime)
{
    const auto sent = sentAt_.constFind(number);
    if (sent == sentAt_.cend()) return;
    const qint64 sentAt = *sent;
    sentAt_.erase(sent);
    const QDateTime instant = QDateTime::fromString(serverTime, Qt::ISODateWithMs);
    if (!instant.isValid()) return;
    const qint64 receivedAt = now_();
    samples_.append({receivedAt - sentAt,
                     static_cast<double>(instant.toMSecsSinceEpoch()) - static_cast<double>(sentAt + receivedAt) / 2.0});
    if (samples_.size() > kSampleWindow) samples_.removeFirst();
    if (samples_.size() == kWarmUpSamples) {
        timer_.start(static_cast<int>(std::max<qint64>(0, lastSentAt_ + timing_.steadyMs - receivedAt)));
    }
}

std::optional<double> PartyClock::serverNow() const
{
    if (samples_.isEmpty()) return std::nullopt;
    return static_cast<double>(now_()) + std::ranges::min_element(samples_, {}, &Sample::roundTrip)->offset;
}

bool PartyClock::isSettled() const
{
    return samples_.size() >= kWarmUpSamples;
}

PartyClient::PartyClient(QObject *parent)
    : QObject(parent)
    , clock_([this](qint64 number) {
        if (socket_) {
            socket_->send({{QStringLiteral("type"), QStringLiteral("party.time")}, {QStringLiteral("clientTime"), number}});
        }
    })
{
    setTiming({});
    retryTimer_.setSingleShot(true);
    connect(&retryTimer_, &QTimer::timeout, this, &PartyClient::read);
}

void PartyClient::setTiming(const Timing &timing)
{
    timing_ = timing;
    retryMs_ = timing.retryMs;
}

void PartyClient::attach(ApiClient *api, const QString &userId, LiveSocket *socket)
{
    const bool joins = api != nullptr && socket != nullptr && !userId.isEmpty();
    if (joins && api_ == api && socket_ == socket && userId_ == userId) return;
    if (!joins && !api_) return;
    if (socket_) disconnect(socket_, nullptr, this, nullptr);
    handleClosed();
    api_ = joins ? api : nullptr;
    socket_ = joins ? socket : nullptr;
    userId_ = joins ? userId : QString();
    leaveOnceConnected_.clear();
    setFollowed({});
    if (!joins) return;
    connect(socket, &LiveSocket::connected, this, &PartyClient::handleOpened);
    connect(socket, &LiveSocket::disconnected, this, &PartyClient::handleClosed);
    connect(socket, &LiveSocket::messageReceived, this, &PartyClient::receive);
    if (socket->isConnected()) handleOpened();
}

void PartyClient::handleSessionEnded()
{
    handleClosed();
}

void PartyClient::handleOpened()
{
    room_.clear();
    clock_.stop();
    connected_ = true;
    retryMs_ = timing_.retryMs;
    emit changed();
    if (leaveOnceConnected_.isEmpty()) return read();
    // Read only afterwards: the list still names the party until then.
    api_->postJson(path(std::exchange(leaveOnceConnected_, {}), QStringLiteral("/leave")), {},
                   [self = QPointer(this)](const ApiResponse &) {
        if (self) self->read();
    });
}

void PartyClient::handleClosed()
{
    if (!connected_) return;
    room_.clear();
    stopReading();
    clock_.stop();
    connected_ = false;
    emit changed();
}

QString PartyClient::path(const QString &sessionId, const QString &rest)
{
    return QStringLiteral("/api/party/sessions/") + QString::fromLatin1(QUrl::toPercentEncoding(sessionId)) + rest;
}

void PartyClient::stopReading()
{
    ++reads_;
    retryTimer_.stop();
}

void PartyClient::read()
{
    if (!connected_ || !api_) return;
    stopReading();
    api_->get(QStringLiteral("/api/party/sessions/"),
              [self = QPointer(this), number = reads_](const ApiResponse &response) {
        if (!self || number != self->reads_) return;
        if (!response.ok) return self->readFailed();
        // The account takes part in one party at most, so a party that is no longer listed is over for it.
        QStringList listed;
        for (const QJsonValue &party : response.json.object().value(QStringLiteral("data")).toArray()) {
            listed.append(text(party.toObject(), "publicId"));
        }
        self->setFollowed(listed.contains(self->sessionId_) ? self->sessionId_ : listed.value(0));
        if (!self->sessionId_.isEmpty()) self->readState();
    });
}

void PartyClient::readState()
{
    enterRoom();
    if (!clock_.isRunning()) clock_.start();
    api_->get(path(sessionId_), [self = QPointer(this), number = reads_](const ApiResponse &response) {
        if (!self || number != self->reads_) return;
        if (!response.ok) return self->readFailed();
        self->retryMs_ = self->timing_.retryMs;
        self->applyState(response.json.object().value(QStringLiteral("data")).toObject());
    });
}

void PartyClient::readFailed()
{
    retryTimer_.start(retryMs_);
    retryMs_ = std::min(retryMs_ * 2, timing_.longestRetryMs);
}

void PartyClient::setFollowed(const QString &sessionId)
{
    if (sessionId_ == sessionId) return;
    sessionId_ = sessionId;
    state_ = {};
    if (sessionId.isEmpty()) {
        stopReading();
        clock_.stop();
        room_.clear();
    }
    emit changed();
}

void PartyClient::applyState(const QJsonObject &state)
{
    if (sessionId_.isEmpty() || text(state, "publicId") != sessionId_) return;
    // Revisions only grow, and the server may send one more than once.
    const QString revision = QStringLiteral("revision");
    if (!state_.isEmpty() && state.value(revision).toInteger() < state_.value(revision).toInteger()) return;
    if (state == state_) return;
    state_ = state;
    emit changed();
}

QJsonObject PartyClient::ownMember() const
{
    for (const QJsonValue &value : state_.value(QStringLiteral("members")).toArray()) {
        const QJsonObject member = value.toObject();
        if (text(member, "userId") == userId_) return member;
    }
    return {};
}

void PartyClient::enterRoom()
{
    if (room_ == sessionId_) return;
    if (sendForParty(QStringLiteral("party.join"))) room_ = sessionId_;
}

void PartyClient::follow(const QString &sessionId)
{
    if (!api_ || sessionId.isEmpty()) return;
    setFollowed(sessionId);
    read();
}

bool PartyClient::playHere(const QString &deviceId)
{
    if (!sendForParty(QStringLiteral("party.join"), {{QStringLiteral("deviceId"), deviceId}})) return false;
    room_ = sessionId_;
    return true;
}

void PartyClient::leave(std::function<void(bool, const QString &)> done)
{
    const auto left = [done](bool ok, const QString &error) {
        if (done) done(ok, error);
    };
    if (sessionId_.isEmpty()) return left(true, {});
    if (sendForParty(QStringLiteral("party.leave"))) {
        setFollowed({});
        return left(true, {});
    }
    api_->postJson(path(sessionId_, QStringLiteral("/leave")), {},
                   [self = QPointer(this), left, sessionId = sessionId_](const ApiResponse &response) {
        if (!self) return;
        const bool later = response.status == 0 && !self->connected_;
        if (later) self->leaveOnceConnected_ = sessionId;
        const bool ok = response.ok || later;
        if (ok && self->sessionId_ == sessionId) self->setFollowed({});
        left(ok, ok ? QString() : apiErrorMessage(response, QStringLiteral("Leaving the party failed.")));
    });
}

bool PartyClient::command(QJsonObject command)
{
    return sendForParty(QStringLiteral("party.command"), std::move(command), true);
}

bool PartyClient::stepOut()
{
    return sendForParty(QStringLiteral("party.step"), {}, true);
}

bool PartyClient::returnToParty()
{
    return sendForParty(QStringLiteral("party.return"), {}, true);
}

bool PartyClient::report(QJsonObject report)
{
    return sendForParty(QStringLiteral("party.report"), std::move(report));
}

bool PartyClient::sendForParty(const QString &type, QJsonObject message, bool numbered)
{
    if (sessionId_.isEmpty() || !connected_ || !socket_) return false;
    message.insert(QStringLiteral("type"), type);
    message.insert(QStringLiteral("sessionId"), sessionId_);
    if (numbered) message.insert(QStringLiteral("requestId"), newRequestId());
    return socket_->send(message);
}

void PartyClient::addToQueue(const QString &type, const QStringList &ids,
                             std::function<void(bool, const QString &)> done)
{
    if (!api_ || sessionId_.isEmpty()) return done(false, QStringLiteral("You are not in a party."));
    addNext(type, ids, std::move(done));
}

void PartyClient::addNext(const QString &type, QStringList ids, std::function<void(bool, const QString &)> done)
{
    if (ids.isEmpty()) return done(true, {});
    const QJsonObject body{
        {QStringLiteral("requestId"), newRequestId()},
        {QStringLiteral("item"), QJsonObject{{QStringLiteral("type"), type}, {QStringLiteral("id"), ids.takeFirst()}}},
    };
    api_->postJson(path(sessionId_, QStringLiteral("/queue")), body,
                   [self = QPointer(this), type, ids, done = std::move(done), sessionId = sessionId_](const ApiResponse &response) {
        if (!self) return;
        if (!response.ok) {
            done(false, apiErrorMessage(response, QStringLiteral("Adding to the party failed.")));
        } else if (self->sessionId_ == sessionId && self->api_) {
            self->addNext(type, ids, done);
        }
    });
}

void PartyClient::receive(const QJsonObject &message)
{
    const QString type = text(message, "type");
    if (type == QStringLiteral("party.state")) {
        applyState(message.value(QStringLiteral("party")).toObject());
    } else if (type == QStringLiteral("party.time")) {
        clock_.receive(message.value(QStringLiteral("clientTime")).toInteger(), text(message, "serverTime"));
    } else if (type == QStringLiteral("party.notice")) {
        receiveNotice(text(message, "sessionId"), text(message, "notice"));
    } else if (type == QStringLiteral("party.member_event")) {
        if (text(message, "sessionId") == sessionId_) {
            emit memberEvent(text(message, "userId"), text(message, "action"), text(message, "reason"));
        }
    } else if (type == QStringLiteral("error") && kRefusals.contains(text(message, "reason"))) {
        emit refused(text(message, "reason"), text(message, "message"));
    }
}

void PartyClient::receiveNotice(const QString &sessionId, const QString &notice)
{
    if (sessionId.isEmpty() || notice.isEmpty()) return;
    if (sessionId == sessionId_ && kDepartures.contains(notice)) setFollowed({});
    // The account joined or started a party from another of its devices.
    else if (sessionId != sessionId_ && notice == QStringLiteral("joined")) follow(sessionId);
    emit noticeReceived(sessionId, notice);
}

} // namespace baander::core
