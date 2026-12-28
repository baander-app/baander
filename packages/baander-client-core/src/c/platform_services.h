#pragma once

#include "baander_client.h"

#include "baander/client/app/device_player.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/platform/http.h"
#include "baander/client/platform/keys.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/loudness_meter.h"
#include "baander/client/platform/storage.h"
#include "baander/client/platform/web_socket.h"

#include <cstdint>
#include <map>
#include <memory>
#include <optional>
#include <set>
#include <string>
#include <string_view>
#include <vector>

struct baander_output
{
    std::string text;
};

namespace baander::client::c {

inline baander_bytes bytesOf(std::string_view text)
{
    return {text.data(), text.size()};
}

inline std::string_view textOf(baander_bytes bytes)
{
    return bytes.size == 0 ? std::string_view() : std::string_view(static_cast<const char *>(bytes.data), bytes.size);
}

/** The app's tables. Once `ended` is set, only the end of the client itself calls them. */
struct Platform
{
    baander_platform table{};
    std::optional<baander_player> player;
    AppDevice device;
    bool ended = false;
    std::int64_t lastId = 0;
    std::set<std::int64_t> openKeys;

    void closeKey(std::int64_t key);
    void closeKeys();
};

/** Nothing when a function is missing, a table is smaller than the core's or the device is not described in JSON. */
std::unique_ptr<Platform> copyOf(const baander_platform *table);

class PlatformHost final : public LoopHost
{
public:
    explicit PlatformHost(Platform &platform) : platform_(platform) {}

    MonotonicTime monotonicNow() override;
    WallTime wallNow() override;
    std::string randomBytes(std::size_t count) override;
    void wakeAt(std::optional<MonotonicTime> time) override;

private:
    Platform &platform_;
    MonotonicTime monotonic_;
    WallTime wall_;
};

class PlatformLog final : public Log
{
public:
    explicit PlatformLog(Platform &platform) : platform_(platform) {}

    void warning(std::string_view line) override;

private:
    Platform &platform_;
};

/**
 * What the app reports is delivered in the loop's next run. The app has no more to report once it has
 * ended a request or the core has cancelled it.
 */
class PlatformHttp final : public Http
{
public:
    PlatformHttp(Platform &platform, Loop &loop) : platform_(platform), loop_(loop) {}

    std::unique_ptr<HttpCall> start(HttpRequest request, HttpHandlers handlers) override;
    /** What baander_client.h asks of the app. */
    std::size_t connections() const override { return 20; }

    /** These return false for a request that has ended. */
    bool head(std::int64_t id, HttpHead head);
    bool body(std::int64_t id, std::string_view bytes);
    bool done(std::int64_t id, HttpError error, std::string detail);

    void cancelAll();

private:
    struct Open;
    class Call;

    std::shared_ptr<Open> find(std::int64_t id) const;
    void cancel(std::int64_t id);

    Platform &platform_;
    Loop &loop_;
    std::map<std::int64_t, std::shared_ptr<Open>> open_;
};

class PlatformWebSocket final : public WebSocket
{
public:
    PlatformWebSocket(Platform &platform, Loop &loop) : platform_(platform), loop_(loop) {}

    std::unique_ptr<WebSocketConnection> open(WebSocketRequest request, WebSocketHandlers handlers) override;

    /** These return false for a connection that has ended. */
    bool opened(std::int64_t id);
    bool received(std::int64_t id, std::string text);
    bool ended(std::int64_t id, WebSocketEnd end);

    void closeAll();

private:
    struct Open;
    class Connection;

    std::shared_ptr<Open> find(std::int64_t id) const;
    void report(const std::shared_ptr<Open> &open, WebSocketEnd end);
    void close(std::int64_t id);

    Platform &platform_;
    Loop &loop_;
    std::map<std::int64_t, std::shared_ptr<Open>> open_;
};

class PlatformStorage final : public Storage
{
public:
    explicit PlatformStorage(Platform &platform) : platform_(platform) {}

    std::expected<std::optional<std::string>, std::string> read(std::string_view name) override;
    std::expected<void, std::string> write(std::string_view name, std::string_view bytes) override;
    std::expected<void, std::string> remove(std::string_view name) override;
    std::vector<std::string> list(std::string_view folder) override;

private:
    Platform &platform_;
};

class PlatformLoudnessMeter final : public LoudnessMeter
{
public:
    /** The platform has a `measure_loudness`. */
    PlatformLoudnessMeter(Platform &platform, Loop &loop) : platform_(platform), loop_(loop) {}

    void measure(std::string url, Callback done) override;
    /** False for a measurement that has ended. Its callback comes in the loop's next run. */
    bool measured(std::int64_t id, const std::optional<Loudness> &loudness);

private:
    Platform &platform_;
    Loop &loop_;
    std::map<std::int64_t, Callback> open_;
    Scope scope_;
};

class PlatformKeyStore final : public KeyStore
{
public:
    PlatformKeyStore(Platform &platform, std::int32_t store);

    std::string name() const override { return name_; }
    KeyStoreState probe() override;
    std::expected<std::shared_ptr<DpopKey>, std::string> create(std::string_view id) override;
    std::expected<std::shared_ptr<DpopKey>, std::string> load(std::string_view id) override;
    std::expected<void, std::string> remove(std::string_view id) override;

private:
    using OpenKey = std::int32_t (*)(void *, std::int32_t, baander_bytes, std::int64_t, baander_output *);

    Json state();
    std::expected<std::shared_ptr<DpopKey>, std::string> open(OpenKey function, std::string_view id);

    Platform &platform_;
    std::int32_t store_;
    std::string name_;
};

} // namespace baander::client::c
