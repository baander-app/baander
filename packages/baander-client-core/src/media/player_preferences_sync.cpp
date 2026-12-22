#include "baander/client/media/player_preferences_sync.h"

#include <algorithm>
#include <string>

namespace baander::client {

namespace {

constexpr milliseconds kPause{500};
constexpr milliseconds kFirstRetry{1'000};
constexpr milliseconds kLargestRetry{30'000};
constexpr const char *kPath = "/api/user/player-preferences/";

bool mayRetry(const ApiAnswer &answer)
{
    return answer.status == 0 || answer.status == 408 || answer.status == 429 || answer.status >= 500;
}

Json merged(Json base, const Json &changes)
{
    for (const auto &[name, value] : changes.members()) base.set(name, value);
    return base;
}

/** The server stores the whole payload, so fields it has never seen get their default. */
Json complete(const Json &payload)
{
    static const Json defaults = Json::object({
        {"shuffle", false},
        {"repeat", "off"},
        {"volume", 1},
        {"muted", false},
        {"crossfadeEnabled", false},
        {"crossfadeDuration", 5},
        {"replayGainEnabled", false},
        {"replayGainMode", "track"},
        {"replayGainPreAmp", 0},
    });
    return merged(defaults, payload);
}

} // namespace

PlayerPreferencesSync::PlayerPreferencesSync(Loop &loop, ApiClient &api)
    : api_(api)
    , timer_(loop, [this] { send(); })
{
}

Json PlayerPreferencesSync::payload() const
{
    return merged(saved_, pending_);
}

void PlayerPreferencesSync::load()
{
    ApiRequest request;
    request.path = kPath;
    api_.send(std::move(request), scope_.callback([this](const ApiAnswer &answer) {
        if (answer.ok()) {
            const Json &data = answer.json()["data"];
            saved_ = data["payload"].isObject() ? data["payload"] : Json::object();
            version_ = static_cast<int>(data["version"].integer());
            known_ = true;
        }
        auto resend = scope_.callback([this] {
            if (pending_.empty() || saving_ || timer_.isActive()) return;
            if (known_) send();
            else retryLater();
        });
        loaded(payload());
        resend();
    }));
}

void PlayerPreferencesSync::change(const Json &values)
{
    const Json current = complete(payload());
    bool changed = false;
    for (const auto &[name, value] : values.members()) {
        if (current[name] == value) continue;
        pending_.set(name, value);
        changed = true;
    }
    if (changed && !saving_) timer_.start(kPause);
}

void PlayerPreferencesSync::send()
{
    if (pending_.empty() || saving_) return;
    if (!known_) return load();
    const Json payload = complete(this->payload());
    saving_ = true;
    api_.send(jsonRequest("PUT", kPath, Json::object({{"payload", payload}, {"version", version_}})),
              scope_.callback([this, payload](const ApiAnswer &answer) { sent(payload, answer); }));
}

void PlayerPreferencesSync::sent(const Json &payload, const ApiAnswer &answer)
{
    saving_ = false;
    if (answer.status == 409) {
        // Another client saved first: take its version, then send the pending fields on top.
        known_ = false;
        return load();
    }
    if (mayRetry(answer)) return retryLater();
    retry_ = {};
    // A field that changed again while the request ran stays pending; a refused one does not.
    const Json pending = pending_;
    for (const auto &[name, value] : pending.members()) {
        if (payload[name] == value) pending_.remove(name);
    }
    if (answer.ok()) {
        saved_ = payload;
        version_ = static_cast<int>(answer.json()["data"]["version"].integer(version_ + 1));
    }
    if (!pending_.empty()) timer_.start(kPause);
}

void PlayerPreferencesSync::retryLater()
{
    retry_ = std::clamp(retry_ * 2, kFirstRetry, kLargestRetry);
    timer_.start(retry_);
}

} // namespace baander::client
