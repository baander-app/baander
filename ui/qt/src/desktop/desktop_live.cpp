#include "desktop/desktop_live.h"

#include "core/api_client.h"
#include "desktop/desktop_auth_controller.h"

#include <QHash>
#include <QJsonArray>
#include <QJsonValue>
#include <QPointer>
#include <QRandomGenerator>
#include <QRegularExpression>
#include <QVariantMap>

#include <algorithm>
#include <cmath>

namespace baander::desktop {

namespace {

constexpr double maxSafeInteger = 9007199254740991.0;

std::optional<bool> parseHealthy(const QJsonValue &value)
{
    const QJsonObject health = value.toObject();
    const QString state = health.value(QStringLiteral("state")).toString();
    const QJsonValue age = health.value(QStringLiteral("oldestPendingAgeMs"));
    const double milliseconds = age.toDouble(-1);
    const bool validAge = age.isNull()
        || (milliseconds >= 0 && milliseconds <= maxSafeInteger && std::floor(milliseconds) == milliseconds);
    if (health.size() != 2 || !validAge) return std::nullopt;
    if (state == QStringLiteral("current")) return true;
    if (state == QStringLiteral("degraded")) return false;
    return std::nullopt;
}

std::optional<QStringList> parseFamilies(const QJsonValue &value)
{
    if (!value.isArray()) return std::nullopt;
    QStringList families;
    const QJsonArray names = value.toArray();
    for (const QJsonValue &name : names) {
        const QString family = name.toString();
        if (!liveFamilies().contains(family) || families.contains(family)) return std::nullopt;
        families.append(family);
    }
    return families;
}

/** The recovery answer carries a live message's authority without its subscription. */
std::optional<LiveAuthority> parseRecovery(const core::ApiResponse &response)
{
    QJsonObject answer = response.json.object();
    if (!response.ok || answer.size() != 4) return std::nullopt;
    answer.insert(QStringLiteral("type"), QStringLiteral("live.ready"));
    answer.insert(QStringLiteral("subscriptionId"), QString(32, QLatin1Char('0')));
    answer.insert(QStringLiteral("authorizationGeneration"), QStringLiteral("1"));
    const std::optional<LiveMessage> message = parseLiveMessage(answer);
    if (!message) return std::nullopt;
    return message->authority;
}

} // namespace

const QStringList &liveFamilies()
{
    static const QStringList families{
        QStringLiteral("catalog"),
        QStringLiteral("activity"),
        QStringLiteral("playlists"),
        QStringLiteral("libraries"),
        QStringLiteral("notifications"),
        QStringLiteral("account"),
        QStringLiteral("preferences"),
        QStringLiteral("devices"),
        QStringLiteral("downloads"),
        QStringLiteral("sessions"),
        QStringLiteral("radio"),
        QStringLiteral("lyrics"),
        QStringLiteral("recommendations"),
        QStringLiteral("admin-users"),
        QStringLiteral("admin-settings"),
        QStringLiteral("admin-jobs"),
        QStringLiteral("admin-runtime"),
        QStringLiteral("admin-alerts"),
        QStringLiteral("admin-security"),
        QStringLiteral("admin-metadata"),
        QStringLiteral("admin-media"),
        QStringLiteral("deployment-definitions"),
    };
    return families;
}

QStringList expandLiveFamilies(const QStringList &families)
{
    static const QHash<QString, QStringList> dependents{
        {QStringLiteral("admin-users"), {QStringLiteral("account"), QStringLiteral("libraries")}},
        {QStringLiteral("admin-alerts"), {QStringLiteral("notifications")}},
        {QStringLiteral("account"), {QStringLiteral("admin-users")}},
        {QStringLiteral("catalog"),
         {QStringLiteral("activity"), QStringLiteral("playlists"), QStringLiteral("libraries"),
          QStringLiteral("recommendations"), QStringLiteral("lyrics")}},
        {QStringLiteral("activity"), {QStringLiteral("recommendations")}},
        {QStringLiteral("libraries"),
         {QStringLiteral("catalog"), QStringLiteral("activity"), QStringLiteral("recommendations")}},
        {QStringLiteral("notifications"), {QStringLiteral("admin-alerts")}},
    };
    // The list grows while it is walked, so the dependents of a dependent are reached and a cycle ends.
    QStringList reached = families;
    for (qsizetype i = 0; i < reached.size(); ++i) {
        const QStringList next = dependents.value(reached.at(i));
        for (const QString &family : next) {
            if (!reached.contains(family)) reached.append(family);
        }
    }
    QStringList ordered;
    for (const QString &family : liveFamilies()) {
        if (reached.contains(family)) ordered.append(family);
    }
    return ordered;
}

std::optional<LiveMessage> parseLiveMessage(const QJsonObject &message)
{
    static const QStringList types{QStringLiteral("live.ready"), QStringLiteral("live.changed"),
                                   QStringLiteral("live.reset"), QStringLiteral("live.health")};
    static const QRegularExpression subscriptionPattern(QStringLiteral("\\A[0-9a-f]{32}\\z"));
    static const QRegularExpression fingerprintPattern(QStringLiteral("\\A[0-9a-f]{16}\\z"));
    static const QRegularExpression generationPattern(QStringLiteral("\\A[1-9][0-9]{0,18}\\z"));

    LiveMessage parsed;
    parsed.type = message.value(QStringLiteral("type")).toString();
    parsed.subscriptionId = message.value(QStringLiteral("subscriptionId")).toString();
    parsed.authority.fingerprint = message.value(QStringLiteral("authorizationFingerprint")).toString();
    const QString generation = message.value(QStringLiteral("authorizationGeneration")).toString();
    bool fits = false;
    parsed.generation = generation.toLongLong(&fits);
    const std::optional<QStringList> families = parseFamilies(message.value(QStringLiteral("families")));
    const std::optional<bool> healthy = parseHealthy(message.value(QStringLiteral("health")));
    if (message.size() != 7 || message.value(QStringLiteral("version")).toDouble() != 1
        || !types.contains(parsed.type)
        || !subscriptionPattern.match(parsed.subscriptionId).hasMatch()
        || !fingerprintPattern.match(parsed.authority.fingerprint).hasMatch()
        || !generationPattern.match(generation).hasMatch() || !fits || !families || !healthy) {
        return std::nullopt;
    }
    parsed.authority.families = *families;
    parsed.authority.healthy = *healthy;
    return parsed;
}

DesktopLive::DesktopLive(DesktopAuthController *auth, const DesktopLiveTimings &timings, QObject *parent)
    : QObject(parent)
    , auth_(auth)
    , socket_(auth->apiClient())
    , timings_(timings)
    , retryDelayMs_(timings.retryMs)
{
    deadline_.setSingleShot(true);
    retry_.setSingleShot(true);
    fallback_.setInterval(timings_.fallbackMs);
    // An open socket can outlive its server worker's subscription; only a new ticket restores it.
    connect(&deadline_, &QTimer::timeout, &socket_, &core::LiveSocket::reconnectNow);
    connect(&retry_, &QTimer::timeout, this, &DesktopLive::recover);
    connect(&fallback_, &QTimer::timeout, this, [this] {
        if (published_.state == QStringLiteral("current")) return;
        degraded_ = true;
        recover();
    });
    connect(&socket_, &core::LiveSocket::connected, this, &DesktopLive::handleSocketConnected);
    connect(&socket_, &core::LiveSocket::disconnected, this, &DesktopLive::handleSocketLost);
    connect(&socket_, &core::LiveSocket::errorOccurred, this, [this] {
        if (!socket_.isConnected()) handleSocketLost();
    });
    connect(&socket_, &core::LiveSocket::messageReceived, this, &DesktopLive::handleMessage);

    connect(auth_, &DesktopAuthController::authenticatedChanged, this, [this] {
        // A sign-in that replaces another account reports the change without a sign-out between.
        stop();
        follow();
    });
    connect(auth_, &DesktopAuthController::profileChanged, this, &DesktopLive::follow);
    follow();
}

DesktopLive::~DesktopLive() = default;

bool DesktopLive::isFamily(const QString &name) const
{
    return liveFamilies().contains(name);
}

void DesktopLive::follow()
{
    // The server refuses tickets and recovery to an account that has yet to verify its address.
    const QVariantMap profile = auth_->profile();
    const auto verifiedAt = profile.constFind(QStringLiteral("emailVerifiedAt"));
    const bool unverified = verifiedAt != profile.constEnd() && verifiedAt->isNull();
    if (auth_->isAuthenticated() && !unverified) start();
    else stop();
}

void DesktopLive::start()
{
    if (running_) return;
    running_ = true;
    fallback_.start();
    socket_.start();
    publish();
}

void DesktopLive::stop()
{
    if (!running_) return;
    running_ = false;
    cancelRecovery();
    deadline_.stop();
    fallback_.stop();
    socket_.stop();
    delivering_ = false;
    ready_ = false;
    healthy_ = false;
    degraded_ = false;
    retryDelayMs_ = timings_.retryMs;
    subscriptionId_.clear();
    fingerprint_.clear();
    families_.clear();
    pending_.clear();
    publish();
    emit sessionEnded();
}

void DesktopLive::handleSocketConnected()
{
    cancelRecovery();
    subscriptionId_.clear();
    delivering_ = false;
    ready_ = false;
    publish();
    socket_.send(QJsonObject{{QStringLiteral("type"), QStringLiteral("live.subscribe")},
                             {QStringLiteral("version"), 1}});
    deadline_.start(timings_.readyDeadlineMs);
}

void DesktopLive::handleSocketLost()
{
    if (!running_) return;
    const bool subscribed = !subscriptionId_.isEmpty();
    deadline_.stop();
    subscriptionId_.clear();
    delivering_ = false;
    degraded_ = true;
    // A failed reconnect changes nothing about an authority that HTTP has already established.
    if (subscribed || (!ready_ && !recovering_ && !retry_.isActive())) recover();
    else publish();
}

void DesktopLive::handleMessage(const QJsonObject &message)
{
    if (!running_ || !message.value(QStringLiteral("type")).toString().startsWith(QStringLiteral("live."))) return;
    const std::optional<LiveMessage> live = parseLiveMessage(message);
    if (!live) return;

    if (live->type == QStringLiteral("live.ready")) {
        if (!subscriptionId_.isEmpty()) return;
        cancelRecovery();
        subscriptionId_ = live->subscriptionId;
        generation_ = live->generation;
        delivering_ = true;
        deadline_.start(timings_.healthDeadlineMs);
        acceptAuthority(live->authority);
        return;
    }
    if (subscriptionId_.isEmpty() || live->subscriptionId != subscriptionId_) return;
    if (live->type == QStringLiteral("live.reset")) {
        if (live->generation <= generation_) return;
        generation_ = live->generation;
        deadline_.start(timings_.healthDeadlineMs);
        // The reset also names families the account has lost, so their pages read again and are refused.
        pending_.append(live->authority.families);
        recover();
        return;
    }
    if (live->generation != generation_) return;
    deadline_.start(timings_.healthDeadlineMs);
    healthy_ = live->authority.healthy;
    if (!healthy_) degraded_ = true;
    if (!ready_) pending_.append(live->authority.families);
    publish();
    if (ready_ && !live->authority.families.isEmpty()) emit changed(expandLiveFamilies(live->authority.families));
}

void DesktopLive::recover()
{
    cancelRecovery();
    recovering_ = true;
    ready_ = false;
    publish();
    const int serial = recoverySerial_;
    QPointer<DesktopLive> self(this);
    auth_->apiClient()->get(QStringLiteral("/api/live/recovery"), [self, serial](const core::ApiResponse &response) {
        if (!self || serial != self->recoverySerial_) return;
        self->recovering_ = false;
        if (const std::optional<LiveAuthority> authority = parseRecovery(response)) {
            self->acceptAuthority(*authority);
            return;
        }
        self->degraded_ = true;
        const int delay = self->retryDelayMs_;
        self->retryDelayMs_ = std::min(self->timings_.maxRetryMs, delay * 2);
        self->retry_.start(std::min(self->timings_.maxRetryMs, delay + QRandomGenerator::global()->bounded(delay)));
        self->publish();
    });
}

void DesktopLive::cancelRecovery()
{
    ++recoverySerial_;
    recovering_ = false;
    retry_.stop();
}

void DesktopLive::acceptAuthority(const LiveAuthority &authority)
{
    QStringList affected = pending_ + authority.families;
    if (!fingerprint_.isEmpty() && fingerprint_ != authority.fingerprint) affected.append(families_);
    pending_.clear();
    fingerprint_ = authority.fingerprint;
    families_ = authority.families;
    healthy_ = authority.healthy;
    if (!healthy_) degraded_ = true;
    ready_ = true;
    retryDelayMs_ = timings_.retryMs;
    publish();
    emit changed(expandLiveFamilies(affected));
}

void DesktopLive::publish()
{
    Snapshot next;
    if (running_) {
        const bool current = ready_ && delivering_ && healthy_;
        if (current) degraded_ = false;
        next.state = current ? QStringLiteral("current")
            : degraded_ ? QStringLiteral("degraded") : QStringLiteral("connecting");
        next.connected = socket_.isConnected();
        next.ready = ready_;
        next.families = families_;
    }
    if (next == published_) return;
    published_ = next;
    emit stateChanged();
}

} // namespace baander::desktop
