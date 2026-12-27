#include "baander/client/app/household_client.h"

#include "baander/client/app/device_player.h"
#include "baander/client/app/household_playback_names.h"
#include "baander/client/app/live_names.h"
#include "baander/client/app/member_names.h"
#include "baander/client/app/playback_names.h"
#include "baander/client/app/server_names.h"
#include "baander/client/app/server_search_names.h"
#include "baander/client/auth/signed_in_account.h"
#include "baander/client/live/live_socket.h"
#include "baander/client/live/live_updates.h"
#include "baander/client/members/household_playback.h"
#include "baander/client/members/send_arbitrator.h"
#include "baander/client/members/watch_together.h"
#include "baander/client/members/watch_together_access.h"
#include "baander/client/members/watch_together_reporter.h"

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
PinHasher &hasherOr(PinHasher *hasher)
{
    static NoPinHasher none;
    return hasher == nullptr ? none : *hasher;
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

/** What plays here, told what the device is: a shared one is a `tv` to the other devices, whatever the app calls it. */
DevicePlayer::Services playerServices(const ClientServices &services)
{
    AppDevice device = services.device;
    device.kind = "tv";
    return {.loop = services.loop, .storage = services.storage, .log = services.log, .player = services.player,
            .loudnessMeter = services.loudnessMeter, .device = std::move(device)};
}

} // namespace

/** What plays on the device, for whoever uses it. */
struct HouseholdClient::Playback
{
    Playback(const ClientServices &services, HouseholdClient &client)
        : player(playerServices(services))
        , group(client.members_)
        , sends(services.loop, client.members_, client.active_, client.sessions_, client.pins_, group)
        , reporter(group, [&sessions = client.sessions_](const std::string &member, const std::string &path, const Json &body) {
            if (const auto session = sessions.find(member)) session->reports().add({.path = path, .body = body});
        })
        , access(services.loop, client.members_, client.sessions_, group, reporter)
        , household({
              .loop = services.loop, .sessions = client.sessions_, .active = client.active_, .sends = sends, .group = group,
              .reporter = reporter, .access = access, .players = player.players(), .commands = player.commands(),
              .coordinator = player.coordinator(),
          })
    {
    }

    VideoDoor door()
    {
        return {
            .open = [this](const VideoRequest &video) { household.playVideo(video); },
            .close = [this]() -> std::optional<Failure> {
                if (!household.leavePlayer()) return pinNeeded();
                return std::nullopt;
            },
        };
    }

    DevicePlayer player;
    WatchTogether group;
    SendArbitrator sends;
    WatchTogetherReporter reporter;
    WatchTogetherAccess access;
    HouseholdPlayback household;
};

/** The time in which one member uses the device: their data, and every call and watch of it. */
class HouseholdClient::Turn
{
public:
    Turn(Loop &loop, std::shared_ptr<MemberLiveSession> session, Playback *playback)
        : session_(std::move(session)), account_(session_->api(), session_->member())
    {
        addNames(names_, loop, account_, session_->updates(), playback);
    }

    /** The names that belong to a member. */
    static void addNames(Registry &names, Loop &loop, SignedInAccount &account, LiveUpdates &updates, Playback *playback)
    {
        addServerNames(names, loop, account, updates);
        addLiveStates(names, loop, updates);
        if (playback != nullptr) addPlayingOperations(names, playback->player, playback->door());
    }

    const std::shared_ptr<MemberLiveSession> &session() const { return session_; }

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
        session_->setListening(false);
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
    Registry names_;
    int lastId_ = 0;
    std::map<int, Running> running_;
    Scope scope_;
};

HouseholdClient::HouseholdClient(const ClientServices &services, PinHasher *pinHasher, Registry &names)
    : loop_(services.loop)
    , keys_(services.keyStores)
    , server_(services.storage)
    , members_(services.storage, services.log)
    , pins_(services.storage, hasherOr(pinHasher), services.loop)
    , signIns_(services.loop, services.http)
    , flow_(services.loop, signIns_, keys_, members_, {.id = kDeviceClient, .scopes = kDeviceScopes, .deviceName = services.device.name})
    , pinService_(services.loop, pins_, flow_)
    , sessions_(MemberAccess{services.loop, services.http, members_, keys_, services.log, kDeviceClient}, services.webSocket,
                services.player == nullptr ? PlaybackDevice{} : DevicePlayer::endpointOf(playerServices(services)), true)
    , active_(services.loop, members_, &sessions_)
    , picker_(members_, pins_, active_)
    , manager_(MemberAccess{services.loop, services.http, members_, keys_, services.log, kDeviceClient})
    , playback_(services.player == nullptr ? nullptr : std::make_unique<Playback>(services, *this))
{
    manager_.setPinStore(&pins_);
    scope_.connect(active_.changed, [this] { followMember(); });
    scope_.connect(sessions_.ended, [this](const std::string &) { followMember(); });

    addDataNames(services, names);
    addServerSearchNames(names, services.loop, services.http);
    addPauseNames(names, [this](bool standby, std::function<void()> done) { pause(standby, std::move(done)); }, [this] { resume(); });
    addNetworkName(names, [this](bool) {
        sessions_.networkChanged();
        if (playback_) playback_->player.networkChanged();
    });
    names.addAction("server.set", [this](const NamedCall &call) -> NamedOutcome {
        const auto saved = server_.save(call.parameters["address"].string());
        if (!saved) return std::unexpected(failure("server_address", saved.error()));
        setServer(*saved);
        return NamedReply{.value = Json::object({{"message", savedSentence(*saved)}})};
    });
    const MemberRules rules{
        .loop = loop_, .signIns = signIns_, .sessions = sessions_, .active = active_, .pins = pins_, .picker = picker_,
        .flow = flow_, .pinService = pinService_, .manager = manager_, .serverChanged = serverChanged_,
        .hasPins = pinHasher != nullptr,
        .playback = playback_ ? &playback_->household : nullptr,
        .sends = playback_ ? &playback_->sends : nullptr,
    };
    addMemberNames(names, rules);
    if (playback_) {
        addPictureName(names, [this](bool shown) {
            playback_->player.commands().setShowsPicture(shown);
            playback_->household.setShowsPicture(shown);
        });
        addDeviceName(names, [this](DestinationCapabilities video) { playback_->player.setVideoCapabilities(std::move(video)); });
        addPlayingStates(names, loop_, playback_->player);
        addHouseholdPlaybackNames(names, rules, {
            .playback = playback_->household, .sends = playback_->sends, .group = playback_->group, .access = playback_->access,
        });
    }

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
    Turn::addNames(data, services.loop, nobody, updates, playback_.get());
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
        turn_ = std::make_shared<Turn>(loop_, session, playback_.get());
        if (!paused_) session->setListening(true);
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

void HouseholdClient::pause(bool standby, std::function<void()> done)
{
    paused_ = true;
    auto step = scope_.callback([](const auto &work) { work(); });
    if (turn_) turn_->session()->setListening(false);
    const bool plays = playback_ != nullptr;
    if (plays) step([this, &done] { playback_->household.suspend(std::move(done)); });
    // The reports about the member are on their way by now. Whoever switches the device on again before the last answer
    // must not find the member's pages.
    step([this, standby] {
        if (standby && asksWhoIsNext()) active_.vacate();
    });
    if (!plays) step(done);
}

bool HouseholdClient::asksWhoIsNext() const
{
    return members_.members().size() > 1 || pins_.has(active_.id());
}

void HouseholdClient::resume()
{
    paused_ = false;
    if (playback_) playback_->household.resume();
    if (turn_) turn_->session()->setListening(true);
}

} // namespace baander::client
