#include "baander/client/app/household_client.h"

#include "baander/client/app/live_names.h"
#include "baander/client/app/member_names.h"
#include "baander/client/app/server_names.h"
#include "baander/client/auth/signed_in_account.h"
#include "baander/client/live/live_socket.h"
#include "baander/client/live/live_updates.h"

#include <map>
#include <utility>

namespace baander::client {

namespace {

/** The public client that every server has for devices without a keyboard, and what its members approve. */
constexpr const char *kDeviceClient = "baander_tv_device_001";
constexpr const char *kDeviceScopes = "profile library playlist preferences live";

class NoPinHasher final : public PinHasher
{
public:
    std::expected<std::string, std::string> argon2id(std::string_view, std::string_view, const Argon2Cost &, std::size_t) override
    {
        return std::unexpected("This device cannot check a PIN.");
    }
};

/** The hasher of the platform, or one that accepts no PIN where there is none. */
PinHasher &hasherOf(const HouseholdDevice &device)
{
    static NoPinHasher none;
    return device.pinHasher == nullptr ? none : *device.pinHasher;
}

class MemberAccount final : public SignedInAccount
{
public:
    MemberAccount(ApiClient &api, const Member &member) : api_(api)
    {
        account_.id = member.subject;
        account_.name = member.displayName;
    }

    ApiClient &api() override { return api_; }
    bool isAuthenticated() const override { return true; }
    const Account &account() const override { return account_; }
    /** The server lets no shared device change an account, so there is nothing new to read. */
    void refreshProfile() override {}

private:
    ApiClient &api_;
    Account account_;
};

/** The names that belong to a member. */
void addNamesOf(SignedInAccount &account, LiveUpdates &updates, Loop &loop, Registry &names)
{
    addServerNames(names, loop, account, updates);
    addLiveStates(names, loop, updates);
}

} // namespace

/** The time in which one member uses the device: their data, and every call and watch of it. */
class HouseholdClient::Turn
{
public:
    Turn(Loop &loop, std::shared_ptr<MemberLiveSession> session)
        : session_(std::move(session))
        , account_(session_->api(), session_->member())
        , updates_(loop, session_->api(), session_->socket())
    {
        addNamesOf(account_, updates_, loop, names_);
    }

    const std::shared_ptr<MemberLiveSession> &session() const { return session_; }
    LiveUpdates &updates() { return updates_; }

    Connection start(const std::string &name, const NamedCall &call, const Registry::Report &report)
    {
        const int id = ++lastId_;
        running_.emplace(id, Running{.report = report, .work = {}});
        Connection work = call.commands ? names_.watch(name, call, report) : names_.call(name, call, report);
        // The turn can end inside that call.
        if (const auto running = running_.find(id); running != running_.end()) running->second.work = std::move(work);
        // What the end of the work calls finds the entry gone.
        return Connection(scope_.callback([this, id] { const auto ended = running_.extract(id); }));
    }

    void end()
    {
        updates_.stop();
        auto ended = std::exchange(running_, {});
        // Nothing of this member may follow the first failure that somebody hears.
        for (auto &[id, running] : ended) running.work.disconnect();
        for (const auto &[id, running] : ended) {
            running.report(std::unexpected(failure("member_changed", "The member who asked no longer uses the device.")));
        }
    }

private:
    struct Running
    {
        Registry::Report report;
        Connection work;
    };

    std::shared_ptr<MemberLiveSession> session_;
    MemberAccount account_;
    LiveUpdates updates_;
    Registry names_;
    int lastId_ = 0;
    std::map<int, Running> running_;
    Scope scope_;
};

HouseholdClient::HouseholdClient(const ClientServices &services, const HouseholdDevice &device, Registry &names)
    : loop_(services.loop)
    , keys_(services.keyStores)
    , server_(services.storage)
    , members_(services.storage, services.log)
    , pins_(services.storage, hasherOf(device), services.loop)
    , signIns_(services.loop, services.http)
    , flow_(services.loop, signIns_, keys_, members_, {.id = kDeviceClient, .scopes = kDeviceScopes, .deviceName = device.name})
    , pinService_(services.loop, pins_, flow_)
    , sessions_(MemberAccess{services.loop, services.http, members_, keys_, services.log, kDeviceClient}, services.webSocket, PlaybackDevice{})
    , active_(services.loop, members_, &sessions_)
    , picker_(members_, pins_, active_)
    , manager_(MemberAccess{services.loop, services.http, members_, keys_, services.log, kDeviceClient})
{
    manager_.setPinStore(&pins_);
    scope_.connect(active_.changed, [this] { followMember(); });
    scope_.connect(sessions_.ended, [this](const std::string &) { followMember(); });

    addDataNames(services, names);
    addPauseNames(names, [this] { setPaused(true); }, [this] { setPaused(false); });
    names.addAction("server.set", [this](const NamedCall &call) -> NamedOutcome {
        const auto saved = server_.save(call.parameters["address"].string());
        if (!saved) return std::unexpected(failure("server_address", saved.error()));
        setServer(*saved);
        return NamedReply{.value = Json::object({{"message", savedSentence(*saved)}})};
    });
    addMemberNames(names, {
        .loop = loop_, .signIns = signIns_, .sessions = sessions_, .active = active_, .pins = pins_, .picker = picker_,
        .flow = flow_, .pinService = pinService_, .manager = manager_, .serverChanged = serverChanged_,
        .hasPins = device.pinHasher != nullptr,
    });

    keys_.probe();
    const auto server = server_.load();
    if (!server) services.log.warning("The stored server address could not be read: " + server.error());
    setServer(server.value_or(Url()));
    sessions_.start();
}

HouseholdClient::~HouseholdClient() = default;

void HouseholdClient::addDataNames(const ClientServices &services, Registry &names)
{
    // Every member has the same names, so those of an account that nobody has tell which there are.
    ApiClient api(services.loop, services.http);
    LiveSocket socket(services.loop, api, services.webSocket);
    LiveUpdates updates(services.loop, api, socket);
    MemberAccount nobody(api, {});
    Registry data;
    addNamesOf(nobody, updates, services.loop, data);
    names.addNamesOf(data, [this](const std::string &name, const NamedCall &call, const Registry::Report &report) {
        // A report may end the turn.
        if (const auto turn = turn_) return turn->start(name, call, report);
        report(std::unexpected(noActiveMember()));
        return Connection();
    });
}

void HouseholdClient::setServer(const Url &server)
{
    if (server.origin() == signIns_.server().origin()) return;
    signIns_.setServer(server);
    manager_.setServer(server);
    // Ends the sessions with the earlier server before its members go.
    sessions_.setServer(server);
    members_.setServer(server);
    serverChanged_();
}

void HouseholdClient::followMember()
{
    if (turn_ && turn_->session() == sessions_.find(active_.id())) return;
    endTurn();
    // Whoever heard of the end may have changed the member again, which was followed already.
    if (turn_) return;
    if (const auto session = sessions_.find(active_.id())) {
        turn_ = std::make_shared<Turn>(loop_, session);
        if (!paused_) turn_->updates().start();
    } else if (!active_.id().empty()) {
        // Without a session there is nothing of theirs to show, and nothing to release.
        active_.leave({});
    }
}

void HouseholdClient::endTurn()
{
    if (!turn_) return;
    const auto turn = std::exchange(turn_, nullptr);
    // This may run inside a callback of what the turn is made of.
    ended_.push_back(turn);
    scope_.post(loop_, [this] { ended_.clear(); });
    turn->end();
}

void HouseholdClient::setPaused(bool paused)
{
    paused_ = paused;
    if (!turn_) return;
    if (paused) turn_->updates().stop();
    else turn_->updates().start();
}

} // namespace baander::client
