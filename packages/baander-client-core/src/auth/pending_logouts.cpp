#include "baander/client/auth/pending_logouts.h"

#include "baander/client/api/failure.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

constexpr std::string_view kFolder = "logouts/";
constexpr std::string_view kSuffix = ".json";
constexpr std::size_t kLimit = 20;
constexpr seconds kRequestTimeout{10};
constexpr milliseconds kFirstDelay{2'000};
constexpr milliseconds kMaxDelay{300'000};

} // namespace

PendingLogouts::PendingLogouts(Loop &loop, Http &http, Storage &storage, KeyStorage &keys, Log &log)
    : loop_(loop), http_(http), storage_(storage), keys_(keys), log_(log), retry_(loop, [this] { startPass(); })
{
}

void PendingLogouts::add(PendingLogout logout)
{
    if (!save(logout)) unsaved_.push_back(std::move(logout));
    deliver();
}

void PendingLogouts::deliver()
{
    delay_ = kFirstDelay;
    if (client_) passRequested_ = true;
    else startPass();
}

std::string PendingLogouts::entryName(const PendingLogout &logout)
{
    return std::string(kFolder) + logout.key.id + std::string(kSuffix);
}

bool PendingLogouts::save(const PendingLogout &logout)
{
    const auto written = storage_.write(entryName(logout), Json::object({
                                                               {"createdAt", isoTime(logout.createdAt)},
                                                               {"server", logout.server.text()},
                                                               {"keyId", logout.key.id},
                                                               {"keyBackend", logout.key.store},
                                                               {"tokens", tokensToJson(logout.tokens)},
                                                           }).dump());
    if (!written) log_.warning("Could not store a pending logout: " + written.error());
    return written.has_value();
}

std::vector<PendingLogouts::Entry> PendingLogouts::load()
{
    std::vector<Entry> entries;
    for (const std::string &name : storage_.list(kFolder)) {
        if (!name.ends_with(kSuffix)) continue;
        const auto bytes = storage_.read(name);
        const Json json = bytes && *bytes ? Json::parse(**bytes).value_or(Json()) : Json();
        PendingLogout logout{
            .createdAt = parseIsoTime(json["createdAt"].string()).value_or(WallTime()),
            .server = Url::parse(json["server"].string()).value_or(Url()),
            .key = {.id = json["keyId"].string(), .store = json["keyBackend"].string()},
            .tokens = tokensFromJson(json["tokens"]),
        };
        if (entryName(logout) != name || logout.server.host().empty()) {
            log_.warning("Skipping an unreadable pending logout: " + (bytes ? name : bytes.error()));
            continue;
        }
        entries.push_back({.logout = std::move(logout)});
    }
    std::ranges::stable_sort(entries, {}, [](const Entry &entry) { return entry.logout.createdAt; });
    return entries;
}

void PendingLogouts::remove(const PendingLogout &logout)
{
    if (const auto removed = storage_.remove(entryName(logout)); !removed) {
        log_.warning("Could not remove a pending logout: " + removed.error());
        return;
    }
    if (const auto removed = keys_.remove(logout.key); !removed) {
        log_.warning("Could not remove the key of an ended session: " + removed.error());
    }
}

void PendingLogouts::startPass()
{
    retry_.stop();
    passRequested_ = false;
    kept_ = false;
    retryAfter_ = milliseconds(0);
    std::vector<Entry> stored = load();
    for (std::size_t i = 0; i + kLimit < stored.size(); ++i) stored[i].lastAttempt = true;
    queue_.assign(std::make_move_iterator(stored.begin()), std::make_move_iterator(stored.end()));
    for (PendingLogout &logout : std::exchange(unsaved_, {})) queue_.push_back({std::move(logout), true});
    sendNext();
}

void PendingLogouts::sendNext()
{
    while (!queue_.empty()) {
        current_ = std::move(queue_.front());
        queue_.pop_front();
        auto key = keys_.load(current_.logout.key);
        // A request with a key that cannot sign fails like one without a connection, and would be kept.
        if (!key || !(*key)->sign("logout")) {
            remove(current_.logout);
            continue;
        }

        refused_ = false;
        client_ = std::make_unique<ApiClient>(loop_, http_);
        client_->setTokenShape(TokenShape::FirstParty);
        client_->setServer(current_.logout.server);
        client_->setKey(std::move(*key));
        client_->setTokens(current_.logout.tokens);
        client_->setInactivityTimeout(kRequestTimeout);
        // This comes before the logout is sent, so a lost answer cannot leave a used refresh token stored.
        tokensChanged_ = client_->tokensChanged.connect([this] {
            current_.logout.tokens = client_->tokens();
            save(current_.logout);
        });
        refreshRejected_ = client_->refreshRejected.connect([this](const auto &, const auto &) { refused_ = true; });

        ApiRequest request;
        request.method = "POST";
        request.path = "/api/auth/logout";
        client_->send(std::move(request), [this](const ApiAnswer &answer) { answered(answer); });
        return;
    }

    if (passRequested_) {
        startPass();
    } else if (kept_) {
        const milliseconds delay = std::min(kMaxDelay, delay_ + loop_.randomBelow(delay_));
        delay_ = std::min(kMaxDelay, delay_ * 2);
        retry_.start(std::max(delay, retryAfter_));
    }
}

void PendingLogouts::answered(const ApiAnswer &answer)
{
    if (answer.ok() || refused_ || current_.lastAttempt) {
        remove(current_.logout);
    } else {
        kept_ = true;
        const milliseconds asked = failureOf(answer, loop_.wallNow()).retryAfter;
        retryAfter_ = std::max(retryAfter_, std::min(kMaxDelay, asked));
    }
    client_.reset();
    sendNext();
}

} // namespace baander::client
