#include "c/client.h"

#include "baander/client/app/household_client.h"
#include "baander/client/app/personal_client.h"

#include <exception>
#include <utility>

using namespace baander::client;
using namespace baander::client::c;

namespace {

/** What a person does arrives on the same thread. A third of the time between two pictures at 60 in a second. */
constexpr milliseconds kLongestRun{5};

} // namespace

baander_client::baander_client(std::unique_ptr<Platform> platform, std::optional<Household> household)
    : platform_(std::move(platform))
    , host_(*platform_)
    , loop_(host_)
    , log_(*platform_)
    , http_(*platform_, loop_)
    , webSocket_(*platform_, loop_)
    , storage_(*platform_)
    , household_(std::move(household))
{
    if (platform_->player) player_.emplace(*platform_, loop_);
    if (platform_->table.measure_loudness) loudnessMeter_.emplace(*platform_, loop_);
    if (household_ && household_->pinHasher) pinHasher_.emplace(*platform_, *household_->pinHasher);
}

baander_client::~baander_client() = default;

void baander_client::setUp()
{
    loop_.post([this] {
        for (std::int32_t store = 0; store < platform_->table.key_store_count; ++store) {
            keyStores_.push_back(std::make_unique<PlatformKeyStore>(*platform_, store));
        }
        app_ = makeClient();
    });
}

std::unique_ptr<AppClient> baander_client::makeClient()
{
    std::vector<KeyStore *> stores;
    for (const auto &store : keyStores_) stores.push_back(store.get());
    const ClientServices services{
        .loop = loop_, .http = http_, .webSocket = webSocket_, .storage = storage_, .keyStores = std::move(stores), .log = log_,
        .player = player(), .loudnessMeter = loudnessMeter(), .device = platform_->device,
    };
    if (!household_) return std::make_unique<PersonalClient>(services, registry_);
    return std::make_unique<HouseholdClient>(services, pinHasher_ ? &*pinHasher_ : nullptr, registry_);
}

baander_client::Use::~Use()
{
    if (--client_.uses_ > 0 || !client_.platform_->ended) return;
    const baander_platform table = client_.platform_->table;
    delete &client_;
    if (table.release) table.release(table.context);
}

std::int64_t baander_client::start(std::string name, std::string parameters, NamedCall call, bool watch)
{
    return platform_->ended ? 0 : start(++platform_->lastId, std::move(name), std::move(parameters), std::move(call), watch);
}

std::int64_t baander_client::startForFile(std::string name, std::string parameters)
{
    if (platform_->ended) return 0;
    const std::int64_t id = ++platform_->lastId;
    NamedCall call;
    if (platform_->table.http_receive) call.sink = std::make_shared<PlatformBuffer>(id);
    return start(id, std::move(name), std::move(parameters), std::move(call), false);
}

std::int64_t baander_client::start(std::int64_t id, std::string name, std::string parameters, NamedCall call, bool watch)
{
    if (watch) call.commands = std::make_shared<Signal<WatchCommand>>();
    running_.emplace(id, Running{.connection = {}, .commands = call.commands});
    loop_.post([this, id, name = std::move(name), parameters = std::move(parameters), call = std::move(call), watch]() mutable {
        if (running_.contains(id)) dispatch(id, name, parameters, std::move(call), watch);
    });
    return id;
}

void baander_client::dispatch(std::int64_t id, const std::string &name, const std::string &parameters, NamedCall call, bool watch)
{
    try {
        auto parsed = parameters.empty() ? std::optional(Json::object()) : Json::parse(parameters);
        if (!parsed || !parsed->isObject()) {
            return report(id, true, std::unexpected(failure("invalid_parameters", "The parameters of " + name + " are not a JSON object.")));
        }
        call.parameters = *std::move(parsed);
        auto receive = [this, id, watch](const NamedOutcome &outcome) { report(id, !watch || !outcome, outcome); };
        Connection connection = watch ? registry_.watch(name, call, std::move(receive))
                                      : registry_.call(name, call, std::move(receive));
        if (const auto running = running_.find(id); running != running_.end()) running->second.connection = std::move(connection);
    } catch (const std::exception &exception) {
        running_.erase(id);
        fault(id, exception.what());
    }
}

void baander_client::tell(std::int64_t id, WatchCommand command)
{
    const auto running = running_.find(id);
    if (platform_->ended || running == running_.end() || !running->second.commands) return;
    loop_.post([commands = std::weak_ptr(running->second.commands), command] {
        if (const auto alive = commands.lock()) (*alive)(command);
    });
}

void baander_client::cancel(std::int64_t id)
{
    // Ending an operation cancels requests, which is work for the app.
    if (platform_->ended) return;
    if (auto running = running_.extract(id)) {
        loop_.post([connection = std::make_shared<Connection>(std::move(running.mapped().connection))] { connection->disconnect(); });
    }
}

void baander_client::run()
{
    try {
        loop_.run(kLongestRun);
    } catch (const std::exception &exception) {
        fault(0, exception.what());
    }
}

void baander_client::end()
{
    if (std::exchange(platform_->ended, true)) return;
    http_.cancelAll();
    webSocket_.closeAll();
    platform_->closeKeys();
    platform_->table.wake_at(platform_->table.context, BAANDER_NEVER);
    loop_.stop();
}

void baander_client::report(std::int64_t id, bool last, const NamedOutcome &outcome)
{
    if (!running_.contains(id)) return;
    const auto ended = last ? running_.extract(id) : decltype(running_)::node_type();
    if (outcome) emit(id, false, outcome->value, outcome->body, outcome->bodyType);
    else emit(id, true, toJson(outcome.error()));
}

void baander_client::fault(std::int64_t id, std::string_view reason) noexcept
{
    try {
        emit(id, true, toJson(failure("internal_error", "The client core failed: " + std::string(reason))));
    } catch (...) {
        // Without the memory to describe the fault there is no way to report it either.
    }
}

void baander_client::emit(std::int64_t id, bool failed, const Json &json, std::string_view body, std::string_view bodyType)
{
    if (platform_->ended) return;
    const std::string text = json.dump();
    const baander_event event{
        .size = sizeof(baander_event),
        .id = id,
        .failed = failed ? 1 : 0,
        .json = bytesOf(text),
        .body = bytesOf(body),
        .body_type = bytesOf(bodyType),
    };
    platform_->table.event(platform_->table.context, &event);
}
