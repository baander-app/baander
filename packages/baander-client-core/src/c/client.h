#pragma once

#include "c/household.h"
#include "c/platform_player.h"
#include "c/platform_services.h"

#include "baander/client/app/app_client.h"
#include "baander/client/app/registry.h"

#include <cstdint>
#include <map>
#include <memory>
#include <optional>
#include <vector>

/**
 * A client of the C interface. It lives until its last function has returned, because a callback may
 * end it while the core's own functions are still on the stack.
 */
struct baander_client
{
public:
    /** Without a household it is the client of one person. */
    baander_client(std::unique_ptr<baander::client::c::Platform> platform, std::optional<baander::client::c::Household> household);
    ~baander_client();
    baander_client(const baander_client &) = delete;
    baander_client &operator=(const baander_client &) = delete;

    /** The first work of a client: it asks the app for its key stores and the stored session. */
    void setUp();
    std::int64_t start(std::string name, std::string parameters, baander::client::NamedCall call, bool watch);
    /** The file that the call gets goes to the app under the id of the call. */
    std::int64_t startForFile(std::string name, std::string parameters);
    void tell(std::int64_t id, baander::client::WatchCommand command);
    void cancel(std::int64_t id);
    void run();
    /** Ends everything the app does for the client. Nothing is called after it but the release. */
    void end();
    void fault(std::int64_t id, std::string_view reason) noexcept;

    baander::client::c::PlatformHttp &http() { return http_; }
    baander::client::c::PlatformWebSocket &webSocket() { return webSocket_; }
    baander::client::Storage &storage() { return storage_; }
    /** Null for an app that plays nothing. */
    baander::client::c::PlatformPlayer *player() { return player_ ? &*player_ : nullptr; }
    /** Null for an app that measures nothing. */
    baander::client::c::PlatformLoudnessMeter *loudnessMeter() { return loudnessMeter_ ? &*loudnessMeter_ : nullptr; }
    const std::vector<std::unique_ptr<baander::client::c::PlatformKeyStore>> &keyStores() const { return keyStores_; }
    baander::client::Registry &registry() { return registry_; }
    baander::client::Loop &loop() { return loop_; }

    /** Held by every function of the interface. The last one deletes a client that has ended. */
    class Use
    {
    public:
        explicit Use(baander_client &client) : client_(client) { ++client_.uses_; }
        ~Use();
        Use(const Use &) = delete;
        Use &operator=(const Use &) = delete;

    private:
        baander_client &client_;
    };

private:
    std::unique_ptr<baander::client::AppClient> makeClient();
    std::int64_t start(std::int64_t id, std::string name, std::string parameters, baander::client::NamedCall call, bool watch);
    void dispatch(std::int64_t id, const std::string &name, const std::string &parameters, baander::client::NamedCall call, bool watch);
    void report(std::int64_t id, bool last, const baander::client::NamedOutcome &outcome);
    void emit(std::int64_t id, bool failed, const baander::client::Json &json, std::string_view body = {}, std::string_view bodyType = {});

    std::unique_ptr<baander::client::c::Platform> platform_;
    int uses_ = 0;
    baander::client::c::PlatformHost host_;
    baander::client::Loop loop_;
    baander::client::c::PlatformLog log_;
    baander::client::c::PlatformHttp http_;
    baander::client::c::PlatformWebSocket webSocket_;
    baander::client::c::PlatformStorage storage_;
    std::optional<baander::client::c::PlatformPlayer> player_;
    std::optional<baander::client::c::PlatformLoudnessMeter> loudnessMeter_;
    std::vector<std::unique_ptr<baander::client::c::PlatformKeyStore>> keyStores_;
    std::optional<baander::client::c::Household> household_;
    std::optional<baander::client::c::PlatformPinHasher> pinHasher_;
    /** Made by the first run. It goes after the names, which refer to it. */
    std::unique_ptr<baander::client::AppClient> app_;
    baander::client::Registry registry_;
    /** A call or a watch that has more to report. */
    struct Running
    {
        baander::client::Connection connection;
        /** Null for a call. */
        std::shared_ptr<baander::client::Signal<baander::client::WatchCommand>> commands;
    };
    std::map<std::int64_t, Running> running_;
};
