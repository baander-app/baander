#include "c/platform_services.h"

#include "c/platform_player.h"

#include <optional>
#include <utility>

namespace baander::client::c {

namespace {

constexpr const char *kEnded = "The client has ended.";

/** What a callback with an output answered. */
struct Answer
{
    std::int32_t status = BAANDER_FAILED;
    std::string text;
};

template<class... Parameters, class... Arguments>
Answer ask(Platform &platform, std::int32_t (*function)(void *, Parameters...), Arguments... arguments)
{
    if (platform.ended) return {.status = BAANDER_FAILED, .text = kEnded};
    baander_output output;
    const std::int32_t status = function(platform.table.context, arguments..., &output);
    return {.status = status, .text = std::move(output.text)};
}

std::expected<void, std::string> doneOrMissing(Answer answer)
{
    if (answer.status == BAANDER_DONE || answer.status == BAANDER_MISSING) return {};
    return std::unexpected(std::move(answer.text));
}

/** A key the app keeps ready under an id of the core. */
class PlatformKey final : public DpopKey
{
public:
    PlatformKey(Platform &platform, std::int64_t id, const Json &description)
        : platform_(platform), id_(id), algorithm_(description["algorithm"].string()), jwk_(description["jwk"]) {}
    ~PlatformKey() override { platform_.closeKey(id_); }
    PlatformKey(const PlatformKey &) = delete;
    PlatformKey &operator=(const PlatformKey &) = delete;

    std::string algorithm() const override { return algorithm_; }
    Json publicJwk() const override { return jwk_; }
    std::expected<std::string, std::string> sign(std::string_view input) override
    {
        Answer answer = ask(platform_, platform_.table.key_sign, id_, bytesOf(input));
        if (answer.status == BAANDER_DONE) return std::move(answer.text);
        return std::unexpected(std::move(answer.text));
    }

private:
    Platform &platform_;
    std::int64_t id_;
    std::string algorithm_;
    Json jwk_;
};

} // namespace

bool isComplete(const baander_player &player)
{
    if (player.size < sizeof(baander_player)) return false;
    const auto has = [&player](std::int32_t ability, auto... functions) {
        return (player.abilities & ability) == 0 || (... && (functions != nullptr));
    };
    return player.open && player.close && player.set_paused && player.seek && player.position && player.set_level
        && player.set_volume && player.set_muted && player.set_speed && player.end_buffer && player.drop_buffer
        && has(BAANDER_PLAYER_FOLLOWING_ITEMS, player.append, player.drop_following)
        && has(BAANDER_PLAYER_SECOND_ITEM, player.open_beside)
        && has(BAANDER_PLAYER_PROCESSING, player.set_sound)
        && has(BAANDER_PLAYER_EXCLUSIVE_OUTPUT, player.set_exclusive, player.is_exact)
        && has(BAANDER_PLAYER_AUDIO_DELAY, player.set_audio_delay)
        && has(BAANDER_PLAYER_OUTPUTS, player.follow_outputs, player.set_output)
        && has(BAANDER_PLAYER_TRACK_SELECTION, player.select_track)
        && has(BAANDER_PLAYER_SUBTITLES, player.select_track, player.show_subtitle_file, player.hide_subtitle_file,
               player.set_subtitle_delay);
}

std::unique_ptr<Platform> copyOf(const baander_platform *table)
{
    if (table == nullptr || table->size < sizeof(baander_platform)) return nullptr;
    auto platform = std::make_unique<Platform>();
    platform->table = *table;
    const baander_platform &t = platform->table;
    const bool complete = t.event && t.monotonic_ms && t.wall_ms && t.random_bytes && t.wake_at && t.http_start
        && t.http_cancel && t.socket_open && t.socket_send && t.socket_close && t.storage_read && t.storage_write
        && t.storage_remove && t.storage_list && t.key_store_count > 0 && t.key_store_state && t.key_create && t.key_load
        && t.key_sign && t.key_close && t.key_remove;
    if (!complete) return nullptr;
    if (t.player != nullptr) {
        if (!t.http_receive || !isComplete(*t.player)) return nullptr;
        platform->player = *t.player;
    }
    if (t.device.size > 0) {
        const auto described = Json::parse(textOf(t.device));
        if (!described || !described->isObject()) return nullptr;
        platform->device = appDeviceOf(*described);
    }
    // The bytes are the app's again after this.
    platform->table.device = {};
    return platform;
}

void Platform::closeKey(std::int64_t key)
{
    if (openKeys.erase(key) != 0) table.key_close(table.context, key);
}

void Platform::closeKeys()
{
    while (!openKeys.empty()) closeKey(*openKeys.begin());
}

MonotonicTime PlatformHost::monotonicNow()
{
    if (!platform_.ended) monotonic_ = MonotonicTime(milliseconds(platform_.table.monotonic_ms(platform_.table.context)));
    return monotonic_;
}

WallTime PlatformHost::wallNow()
{
    if (!platform_.ended) wall_ = WallTime(milliseconds(platform_.table.wall_ms(platform_.table.context)));
    return wall_;
}

std::string PlatformHost::randomBytes(std::size_t count)
{
    std::string bytes(count, '\0');
    if (!platform_.ended) platform_.table.random_bytes(platform_.table.context, bytes.data(), bytes.size());
    return bytes;
}

void PlatformHost::wakeAt(std::optional<MonotonicTime> time)
{
    if (platform_.ended) return;
    platform_.table.wake_at(platform_.table.context, time ? time->time_since_epoch().count() : BAANDER_NEVER);
}

void PlatformLog::warning(std::string_view line)
{
    if (!platform_.ended && platform_.table.log) platform_.table.log(platform_.table.context, bytesOf(line));
}

struct PlatformHttp::Open
{
    HttpHandlers handlers;
    std::size_t maximumBody = 0;
    std::string body;
    /** What still comes of it is refused until the loop has cancelled the request. */
    bool tooLarge = false;
};

class PlatformHttp::Call final : public HttpCall
{
public:
    Call(PlatformHttp &http, std::int64_t id, std::shared_ptr<Open> open, bool takesBuffer)
        : http_(http), id_(id), open_(std::move(open)), takesBuffer_(takesBuffer) {}
    ~Call() override { http_.cancel(id_); }

    void receive(HttpBody place) override
    {
        if (takesBuffer_ && http_.open_.contains(id_)) {
            http_.platform_.table.http_receive(http_.platform_.table.context, id_, place == HttpBody::Sink ? 1 : 0);
        }
    }

private:
    PlatformHttp &http_;
    std::int64_t id_;
    /** The tasks of the loop hold it weakly, so none runs a handler after this has gone. */
    std::shared_ptr<Open> open_;
    bool takesBuffer_;
};

std::unique_ptr<HttpCall> PlatformHttp::start(HttpRequest request, HttpHandlers handlers)
{
    const std::int64_t id = ++platform_.lastId;
    auto open = std::make_shared<Open>(std::move(handlers), request.maximumBody);
    const auto buffer = std::dynamic_pointer_cast<PlatformBuffer>(request.sink);
    auto call = std::make_unique<Call>(*this, id, open, buffer != nullptr);
    if (platform_.ended) return call;
    // The app may answer inside http_start.
    open_.emplace(id, std::move(open));

    const std::string url = request.url.text();
    std::vector<baander_header> headers;
    for (const auto &[name, value] : request.headers) headers.push_back({bytesOf(name), bytesOf(value)});
    const baander_http_request details{
        .size = sizeof(baander_http_request),
        .method = bytesOf(request.method),
        .url = bytesOf(url),
        .headers = headers.data(),
        .header_count = headers.size(),
        .body = bytesOf(request.body),
        .follow_redirects = request.followRedirects ? 1 : 0,
        .inactivity_timeout_ms = request.inactivityTimeout.count(),
        .buffer = buffer ? static_cast<std::int64_t>(buffer->id) : 0,
    };
    platform_.table.http_start(platform_.table.context, id, &details);
    return call;
}

std::shared_ptr<PlatformHttp::Open> PlatformHttp::find(std::int64_t id) const
{
    const auto found = open_.find(id);
    return found == open_.end() || found->second->tooLarge ? nullptr : found->second;
}

bool PlatformHttp::head(std::int64_t id, HttpHead head)
{
    const auto open = find(id);
    if (!open) return false;
    loop_.post([open = std::weak_ptr(open), head = std::move(head)] {
        if (const auto alive = open.lock()) alive->handlers.head(head);
    });
    return true;
}

bool PlatformHttp::body(std::int64_t id, std::string_view bytes)
{
    const auto open = find(id);
    if (!open) return false;
    if (open->maximumBody == 0 || bytes.size() <= open->maximumBody - open->body.size()) {
        open->body.append(bytes);
        return true;
    }
    open->tooLarge = true;
    loop_.post([this, id, open = std::weak_ptr(open)] {
        const auto alive = open.lock();
        if (!alive) return;
        cancel(id);
        alive->handlers.done({.error = HttpError::TooLarge, .detail = "The answer is larger than expected.", .body = {}});
    });
    return false;
}

bool PlatformHttp::done(std::int64_t id, HttpError error, std::string detail)
{
    const auto open = find(id);
    if (!open) return false;
    open_.erase(id);
    loop_.post([open = std::weak_ptr(open), error, detail = std::move(detail)]() mutable {
        const auto alive = open.lock();
        if (alive) alive->handlers.done({.error = error, .detail = std::move(detail), .body = std::move(alive->body)});
    });
    return true;
}

void PlatformHttp::cancel(std::int64_t id)
{
    if (open_.erase(id) != 0) platform_.table.http_cancel(platform_.table.context, id);
}

void PlatformHttp::cancelAll()
{
    while (!open_.empty()) cancel(open_.begin()->first);
}

struct PlatformWebSocket::Open
{
    WebSocketHandlers handlers;
    std::size_t maximumMessage = 0;
    bool isOpen = false;
};

class PlatformWebSocket::Connection final : public WebSocketConnection
{
public:
    Connection(PlatformWebSocket &socket, std::int64_t id, std::shared_ptr<Open> open)
        : socket_(socket), id_(id), open_(std::move(open)) {}
    ~Connection() override { socket_.close(id_); }

    bool send(std::string_view text) override
    {
        Platform &platform = socket_.platform_;
        if (!open_->isOpen || !socket_.open_.contains(id_)) return false;
        return platform.table.socket_send(platform.table.context, id_, bytesOf(text)) != 0;
    }

private:
    PlatformWebSocket &socket_;
    std::int64_t id_;
    std::shared_ptr<Open> open_;
};

std::unique_ptr<WebSocketConnection> PlatformWebSocket::open(WebSocketRequest request, WebSocketHandlers handlers)
{
    const std::int64_t id = ++platform_.lastId;
    auto open = std::make_shared<Open>(std::move(handlers), request.maximumMessage);
    auto connection = std::make_unique<Connection>(*this, id, open);
    if (platform_.ended) return connection;
    open_.emplace(id, std::move(open));

    const std::string url = request.url.text();
    const baander_socket_request details{
        .size = sizeof(baander_socket_request),
        .url = bytesOf(url),
        .origin = bytesOf(request.origin),
        .maximum_message = request.maximumMessage,
    };
    platform_.table.socket_open(platform_.table.context, id, &details);
    return connection;
}

std::shared_ptr<PlatformWebSocket::Open> PlatformWebSocket::find(std::int64_t id) const
{
    const auto found = open_.find(id);
    return found == open_.end() ? nullptr : found->second;
}

bool PlatformWebSocket::opened(std::int64_t id)
{
    const auto open = find(id);
    if (!open || open->isOpen) return false;
    open->isOpen = true;
    loop_.post([open = std::weak_ptr(open)] {
        if (const auto alive = open.lock()) alive->handlers.opened();
    });
    return true;
}

bool PlatformWebSocket::received(std::int64_t id, std::string text)
{
    const auto open = find(id);
    if (!open || !open->isOpen) return false;
    if (open->maximumMessage != 0 && text.size() > open->maximumMessage) {
        close(id);
        report(open, {.failed = true, .reason = "A message is larger than expected."});
        return false;
    }
    loop_.post([open = std::weak_ptr(open), text = std::move(text)] {
        if (const auto alive = open.lock()) alive->handlers.received(text);
    });
    return true;
}

bool PlatformWebSocket::ended(std::int64_t id, WebSocketEnd end)
{
    const auto open = find(id);
    if (!open) return false;
    open_.erase(id);
    report(open, std::move(end));
    return true;
}

void PlatformWebSocket::report(const std::shared_ptr<Open> &open, WebSocketEnd end)
{
    loop_.post([open = std::weak_ptr(open), end = std::move(end)] {
        if (const auto alive = open.lock()) alive->handlers.ended(end);
    });
}

void PlatformWebSocket::close(std::int64_t id)
{
    if (open_.erase(id) != 0) platform_.table.socket_close(platform_.table.context, id);
}

void PlatformWebSocket::closeAll()
{
    while (!open_.empty()) close(open_.begin()->first);
}

std::expected<std::optional<std::string>, std::string> PlatformStorage::read(std::string_view name)
{
    Answer answer = ask(platform_, platform_.table.storage_read, bytesOf(name));
    if (answer.status == BAANDER_DONE) return std::move(answer.text);
    if (answer.status == BAANDER_MISSING) return std::nullopt;
    return std::unexpected(std::move(answer.text));
}

std::expected<void, std::string> PlatformStorage::write(std::string_view name, std::string_view bytes)
{
    Answer answer = ask(platform_, platform_.table.storage_write, bytesOf(name), bytesOf(bytes));
    if (answer.status == BAANDER_DONE) return {};
    return std::unexpected(std::move(answer.text));
}

std::expected<void, std::string> PlatformStorage::remove(std::string_view name)
{
    return doneOrMissing(ask(platform_, platform_.table.storage_remove, bytesOf(name)));
}

std::vector<std::string> PlatformStorage::list(std::string_view folder)
{
    if (platform_.ended) return {};
    baander_output output;
    platform_.table.storage_list(platform_.table.context, bytesOf(folder), &output);
    std::vector<std::string> names;
    std::string_view left = output.text;
    for (std::size_t end; (end = left.find('\n')) != std::string_view::npos; left.remove_prefix(end + 1)) {
        if (end > 0) names.emplace_back(left.substr(0, end));
    }
    return names;
}

void PlatformLoudnessMeter::measure(std::string url, Callback done)
{
    if (platform_.ended) return;
    const std::int64_t id = ++platform_.lastId;
    open_.emplace(id, std::move(done));
    platform_.table.measure_loudness(platform_.table.context, id, bytesOf(url));
}

bool PlatformLoudnessMeter::measured(std::int64_t id, const std::optional<Loudness> &loudness)
{
    auto done = open_.extract(id);
    if (!done) return false;
    scope_.post(loop_, [done = std::move(done.mapped()), loudness] { done(loudness); });
    return true;
}

PlatformKeyStore::PlatformKeyStore(Platform &platform, std::int32_t store)
    : platform_(platform), store_(store), name_(state()["name"].string()) {}

Json PlatformKeyStore::state()
{
    if (platform_.ended) return {};
    baander_output output;
    platform_.table.key_store_state(platform_.table.context, store_, &output);
    return Json::parse(output.text).value_or(Json());
}

KeyStoreState PlatformKeyStore::probe()
{
    const Json now = state();
    return {.usable = now["usable"].boolean(), .faulty = now["faulty"].boolean(), .summary = now["summary"].string()};
}

std::expected<std::shared_ptr<DpopKey>, std::string> PlatformKeyStore::open(OpenKey function, std::string_view id)
{
    const std::int64_t key = ++platform_.lastId;
    Answer answer = ask(platform_, function, store_, bytesOf(id), key);
    if (answer.status == BAANDER_MISSING) return std::unexpected("There is no key " + std::string(id) + ".");
    if (answer.status != BAANDER_DONE) return std::unexpected(std::move(answer.text));
    platform_.openKeys.insert(key);
    const Json description = Json::parse(answer.text).value_or(Json());
    auto opened = std::make_shared<PlatformKey>(platform_, key, description);
    if (opened->algorithm().empty() || !opened->publicJwk().isObject()) return std::unexpected("The key store described no key.");
    return opened;
}

std::expected<std::shared_ptr<DpopKey>, std::string> PlatformKeyStore::create(std::string_view id)
{
    return open(platform_.table.key_create, id);
}

std::expected<std::shared_ptr<DpopKey>, std::string> PlatformKeyStore::load(std::string_view id)
{
    return open(platform_.table.key_load, id);
}

std::expected<void, std::string> PlatformKeyStore::remove(std::string_view id)
{
    return doneOrMissing(ask(platform_, platform_.table.key_remove, store_, bytesOf(id)));
}

} // namespace baander::client::c
