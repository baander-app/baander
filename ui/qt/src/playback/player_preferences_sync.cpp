#include "playback/player_preferences_sync.h"

#include <algorithm>

namespace baander::playback {

namespace {

constexpr int kDebounceMs = 500;
constexpr int kFirstRetryMs = 1'000;
constexpr int kLargestRetryMs = 30'000;

const QString kPath = QStringLiteral("/api/user/player-preferences/");

bool mayRetry(const core::ApiResponse &response)
{
    return response.status == 0 || response.status == 408 || response.status == 429 || response.status >= 500;
}

QJsonObject merged(QJsonObject base, const QJsonObject &changes)
{
    for (auto it = changes.begin(); it != changes.end(); ++it) base.insert(it.key(), it.value());
    return base;
}

/** The server stores the whole payload, so fields it has never seen get their default. */
QJsonObject complete(const QJsonObject &payload)
{
    static const QJsonObject defaults{
        {QStringLiteral("shuffle"), false}, {QStringLiteral("repeat"), QStringLiteral("off")},
        {QStringLiteral("volume"), 1.0}, {QStringLiteral("muted"), false},
        {QStringLiteral("crossfadeEnabled"), false}, {QStringLiteral("crossfadeDuration"), 5.0},
        {QStringLiteral("replayGainEnabled"), false}, {QStringLiteral("replayGainMode"), QStringLiteral("track")},
        {QStringLiteral("replayGainPreAmp"), 0},
    };
    return merged(defaults, payload);
}

} // namespace

PlayerPreferencesSync::PlayerPreferencesSync(QObject *parent)
    : QObject(parent)
{
    timer_.setSingleShot(true);
    connect(&timer_, &QTimer::timeout, this, &PlayerPreferencesSync::send);
}

void PlayerPreferencesSync::setApiClient(core::ApiClient *api)
{
    ++generation_;
    timer_.stop();
    api_ = api;
    saved_ = {};
    pending_ = {};
    version_ = 0;
    known_ = false;
    requesting_ = false;
    retryMs_ = 0;
}

QJsonObject PlayerPreferencesSync::payload() const
{
    return merged(saved_, pending_);
}

void PlayerPreferencesSync::load()
{
    if (!api_) return;
    api_->get(kPath, [self = QPointer(this), generation = generation_](const core::ApiResponse &response) {
        if (!self || self->generation_ != generation) return;
        if (response.ok) {
            const QJsonObject data = response.json.object().value(QStringLiteral("data")).toObject();
            self->saved_ = data.value(QStringLiteral("payload")).toObject();
            self->version_ = data.value(QStringLiteral("version")).toInt();
            self->known_ = true;
        }
        emit self->loaded(self->payload());
        if (!self->pending_.isEmpty() && !self->requesting_ && !self->timer_.isActive()) {
            if (self->known_) self->send();
            else self->retryLater();
        }
    });
}

void PlayerPreferencesSync::change(const QJsonObject &values)
{
    const QJsonObject current = complete(payload());
    bool changed = false;
    for (auto it = values.begin(); it != values.end(); ++it) {
        if (current.value(it.key()) == it.value()) continue;
        pending_.insert(it.key(), it.value());
        changed = true;
    }
    if (changed && api_ && !requesting_) timer_.start(kDebounceMs);
}

void PlayerPreferencesSync::send()
{
    if (!api_ || pending_.isEmpty() || requesting_) return;
    if (!known_) {
        load();
        return;
    }
    const QJsonObject sent = complete(payload());
    requesting_ = true;
    api_->putJson(kPath, {{QStringLiteral("payload"), sent}, {QStringLiteral("version"), version_}},
                  [self = QPointer(this), generation = generation_, sent](const core::ApiResponse &response) {
        if (!self || self->generation_ != generation) return;
        self->requesting_ = false;
        if (response.status == 409) {
            // Another client saved first: take its version, then send the pending fields on top.
            self->known_ = false;
            self->load();
            return;
        }
        if (mayRetry(response)) {
            self->retryLater();
            return;
        }
        self->retryMs_ = 0;
        // A field that changed again while the request ran stays pending; a refused one does not.
        for (const QString &key : self->pending_.keys()) {
            if (sent.value(key) == self->pending_.value(key)) self->pending_.remove(key);
        }
        if (response.ok) {
            self->saved_ = sent;
            self->version_ = response.json.object().value(QStringLiteral("data")).toObject()
                                 .value(QStringLiteral("version")).toInt(self->version_ + 1);
        }
        if (!self->pending_.isEmpty()) self->timer_.start(kDebounceMs);
    });
}

void PlayerPreferencesSync::retryLater()
{
    retryMs_ = std::clamp(retryMs_ * 2, kFirstRetryMs, kLargestRetryMs);
    timer_.start(retryMs_);
}

} // namespace baander::playback
