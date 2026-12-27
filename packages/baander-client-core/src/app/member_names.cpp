#include "baander/client/app/member_names.h"

#include "baander/client/api/failure.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/timer.h"

#include <algorithm>
#include <map>
#include <memory>
#include <optional>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

// The members

const char *nameOf(PickAction action)
{
    switch (action) {
    case PickAction::AskPin: return "pin";
    case PickAction::ApproveAgain: return "approval";
    case PickAction::Select:
    case PickAction::Missing: break;
    }
    return "nothing";
}

/** Tells when the next lock of a PIN has ended. */
struct LockEnd
{
    explicit LockEnd(Loop &loop) : timer(loop, [this] { passed(); }) {}

    void follow(const std::vector<PickerEntry> &entries)
    {
        seconds next{0};
        for (const PickerEntry &entry : entries) {
            if (entry.lockedFor > seconds(0) && (next == seconds(0) || entry.lockedFor < next)) next = entry.lockedFor;
        }
        if (next > seconds(0)) timer.start(next);
        else timer.stop();
    }

    Timer timer;
    Signal<> passed;
};

Json membersOf(const MemberRules &rules, const std::vector<PickerEntry> &entries)
{
    Json members = Json::array();
    for (const PickerEntry &entry : entries) {
        members.append(Json::object({
            {"id", entry.member.id},
            {"account", entry.member.subject},
            {"name", entry.member.shownName()},
            {"avatar", entry.member.avatar},
            {"active", entry.isActive},
            {"hasPin", entry.hasPin},
            {"lockedForSeconds", entry.lockedFor.count()},
            {"asks", nameOf(rules.picker.actionFor(entry.member.id))},
        }));
    }
    return Json::object({
        {"server", rules.signIns.server().origin()},
        {"pins", rules.hasPins},
        {"members", std::move(members)},
    });
}

// Signing in

const char *nameOf(DeviceFlow::State state)
{
    using enum DeviceFlow::State;
    switch (state) {
    case Idle: break;
    case RequestingCode: return "requesting";
    case WaitingForApproval: return "waiting";
    case ServerUnreachable: return "unreachable";
    case SubjectMismatch: return "otherAccount";
    case Failed: return "failed";
    case Completed: return "completed";
    }
    return "idle";
}

Json rowsOf(const QrCode &qr)
{
    Json rows = Json::array();
    for (const std::vector<bool> &modules : qr) {
        Json row = Json::array();
        for (const bool dark : modules) row.append(dark);
        rows.append(std::move(row));
    }
    return rows;
}

Json codeOf(const DeviceFlow &flow)
{
    const auto &code = flow.code();
    if (!code) return {};
    return Json::object({
        {"userCode", code->userCode},
        {"address", code->verificationUri},
        {"addressWithCode", code->verificationUriComplete},
        {"qr", rowsOf(code->qr)},
    });
}

/** The device's one sign-in, which goes on while somebody watches it. */
class Pairing
{
public:
    explicit Pairing(const MemberRules &rules) : flow_(rules.flow), pins_(rules.pinService)
    {
        value_.addState("value", rules.loop, [this] { return value(); }, flow_.stateChanged, flow_.codeChanged, flow_.errorChanged,
                        flow_.noticeChanged, flow_.mismatchChanged);
        scope_.connect(flow_.memberSignedIn, [this](const std::string &memberId) { signedIn_ = memberId; });
        scope_.connect(rules.serverChanged, [this] {
            if (!watches_.empty()) begin();
        });
    }

    Connection watch(const NamedCall &call, Registry::Report report)
    {
        // A call only looks, and nobody would be there to see the code.
        if (!call.commands) return value_.call("value", {}, std::move(report));
        const Wanted wanted{.member = call.parameters["member"].string(), .forgetPin = call.parameters["forgetPin"].boolean()};
        if (wanted != wanted_) end(failure("abandoned", "Something newer has taken the place of this."));
        // An app may open the next watch before the end of the one that has shown a member's arrival.
        const bool begins = watches_.empty() || !isUnderWay();
        if (begins && wanted.forgetPin) {
            if (const auto refused = pins_.refusal(wanted.member)) {
                report(std::unexpected(*refused));
                return {};
            }
        }
        wanted_ = wanted;
        const int id = ++lastId_;
        const auto watch = std::make_shared<Watch>();
        watch->report = report;
        watch->commands = call.commands->connect([this, id](WatchCommand command) { tell(id, command); });
        watches_.emplace(id, watch);
        flow_.setActive(true);
        if (begins) begin();
        watch->value = value_.watch("value", {}, std::move(report));
        return Connection(scope_.callback([this, id] { leave(id); }));
    }

private:
    struct Wanted
    {
        /** Empty for a new one. */
        std::string member;
        bool forgetPin = false;

        friend bool operator==(const Wanted &, const Wanted &) = default;
    };
    struct Watch
    {
        Registry::Report report;
        bool hidden = false;
        Connection commands;
        Connection value;
    };

    bool isUnderWay() const
    {
        using enum DeviceFlow::State;
        const DeviceFlow::State state = flow_.state();
        return state == RequestingCode || state == WaitingForApproval || state == ServerUnreachable;
    }

    void begin()
    {
        signedIn_.clear();
        // An approval that still waits would refuse the next one.
        flow_.cancel();
        if (wanted_.member.empty()) return flow_.startNewMemberSignIn();
        if (!wanted_.forgetPin) return flow_.startReapproval(wanted_.member);
        pins_.clear(wanted_.member, scope_.callback([this](const std::optional<Failure> &failure) {
            // The member has approved, and the PIN is still there. Any other failure is in the state.
            if (failure && flow_.state() == DeviceFlow::State::Completed) end(*failure);
        }));
    }

    void tell(int id, WatchCommand command)
    {
        const auto watch = watches_.find(id);
        if (watch == watches_.end()) return;
        if (command == WatchCommand::Hide || command == WatchCommand::Show) {
            watch->second->hidden = command == WatchCommand::Hide;
            follow();
        } else if (command == WatchCommand::Retry) {
            // Begins with the PIN again, which the flow knows nothing of.
            if (flow_.state() == DeviceFlow::State::Failed || flow_.state() == DeviceFlow::State::SubjectMismatch) begin();
            else flow_.retryNow();
        }
    }

    void follow()
    {
        flow_.setActive(std::ranges::any_of(watches_, [](const auto &watch) { return !watch.second->hidden; }));
    }

    void leave(int id)
    {
        if (watches_.erase(id) == 0) return;
        if (watches_.empty()) flow_.cancel();
        else follow();
    }

    /** Ends every watch, and the sign-in with them. */
    void end(const Failure &why)
    {
        const auto ended = std::exchange(watches_, {});
        if (ended.empty()) return;
        for (const auto &[id, watch] : ended) watch->value.disconnect();
        flow_.cancel();
        for (const auto &[id, watch] : ended) watch->report(std::unexpected(why));
    }

    Json value() const
    {
        return Json::object({
            {"state", nameOf(flow_.state())},
            {"code", codeOf(flow_)},
            {"member", signedIn_},
            {"otherAccount", flow_.mismatchDisplayName()},
            {"error", flow_.error()},
            {"notice", flow_.notice()},
        });
    }

    DeviceFlow &flow_;
    PinService &pins_;
    Wanted wanted_;
    std::string signedIn_;
    int lastId_ = 0;
    Registry value_;
    std::map<int, std::shared_ptr<Watch>> watches_;
    Scope scope_;
};

// Who uses the device

void choose(const MemberRules &rules, const std::string &member, const Registry::Report &report)
{
    if (const auto refused = sessionRefusal(rules, member)) return report(std::unexpected(*refused));
    rules.active.switchTo(member, answering(report));
}

} // namespace

Failure noActiveMember()
{
    return failure("no_active_member", "Choose who uses the device first.");
}

Failure pinNeeded()
{
    return failure("pin_needed", "Enter this member's PIN.");
}

std::optional<Failure> failureOf(const PinResult &result)
{
    const auto because = [&result](const char *code) { return failure(code, result.message); };
    switch (result.status) {
    case PinResult::Status::Ok: return std::nullopt;
    case PinResult::Status::NoPin: return because("no_pin");
    case PinResult::Status::Wrong: return because("pin_wrong");
    case PinResult::Status::Invalid: return because("pin_invalid");
    case PinResult::Status::Failed: return because("pin_failed");
    case PinResult::Status::Locked: break;
    }
    Failure locked = because("pin_locked");
    locked.retryAfter = result.lockedFor;
    return locked;
}

std::optional<Failure> sessionRefusal(const MemberRules &rules, const std::string &member)
{
    if (rules.sessions.find(member)) return std::nullopt;
    if (rules.signIns.server().origin().empty()) return failure("no_server", "No server address is configured.");
    std::string reason = "The member's sign-in on this device cannot be read.";
    const Connection heard = rules.sessions.failed.connect([&](const std::string &of, const std::string &why) {
        if (of == member) reason = why;
    });
    // The place of the keys may have been locked before.
    rules.sessions.start();
    if (rules.sessions.find(member)) return std::nullopt;
    return failure("key_failed", reason);
}

MemberDone answering(Registry::Report report)
{
    return [report = std::move(report)](const std::optional<Failure> &failure) {
        if (failure) report(std::unexpected(*failure));
        else report(NamedReply{});
    };
}

bool asksPin(const MemberRules &rules, const std::string &member)
{
    if (!rules.pins.has(member)) return false;
    return member != rules.active.id() || (rules.sends != nullptr && rules.sends->showsOnlyPlayer());
}

void addMemberNames(Registry &names, const MemberRules &rules)
{
    const auto lockEnd = std::make_shared<LockEnd>(rules.loop);
    names.addState("members", rules.loop, [rules, lockEnd] {
        const auto entries = rules.picker.entries();
        lockEnd->follow(entries);
        return membersOf(rules, entries);
    }, rules.picker.changed, rules.serverChanged, lockEnd->passed);

    const auto pairing = std::make_shared<Pairing>(rules);
    names.addState("members.pair", [pairing](const NamedCall &call, Registry::Report report) { return pairing->watch(call, std::move(report)); });

    names.addOperation("members.choose", [rules](const NamedCall &call, const Registry::Report &report) {
        const std::string member = call.parameters["member"].string();
        if (const auto refused = rules.active.refusal(member)) report(std::unexpected(*refused));
        else if (asksPin(rules, member)) report(std::unexpected(pinNeeded()));
        else choose(rules, member, report);
        return Connection();
    });
    names.addOperation("members.unlock", [rules](const NamedCall &call, const Registry::Report &report) {
        const std::string member = call.parameters["member"].string();
        auto refused = rules.active.refusal(member);
        if (!refused) refused = failureOf(rules.pins.check(member, call.parameters["pin"].string()));
        if (refused) {
            report(std::unexpected(*refused));
            return Connection();
        }
        if (rules.playback != nullptr) rules.playback->memberPicked(member);
        choose(rules, member, report);
        return Connection();
    });
    names.addOperation("members.leave", [rules](const NamedCall &, Registry::Report report) {
        rules.active.leave(answering(std::move(report)));
        return Connection();
    });
    names.addAction("members.setPin", [rules](const NamedCall &call) -> NamedOutcome {
        if (!rules.hasPins) return std::unexpected(failure("no_pins", "This device cannot keep a PIN."));
        if (rules.active.id().empty()) return std::unexpected(noActiveMember());
        // Somebody who came by a send without a PIN would owe this first one at once.
        if (rules.sends != nullptr && !rules.pins.has(rules.active.id())) rules.sends->memberPicked(rules.active.id());
        const PinResult changed = rules.pins.change(rules.active.id(), call.parameters["current"].string(), call.parameters["pin"].string());
        if (const auto refused = failureOf(changed)) return std::unexpected(*refused);
        return NamedReply{};
    });
    names.addOperation("members.signOut", [rules](const NamedCall &call, Registry::Report report) {
        const std::string member = call.parameters["member"].string();
        const MemberDone done = answering(std::move(report));
        if (member.empty() || member != rules.active.id()) rules.manager.remove(member, done);
        else rules.active.leave([rules, member, done](const std::optional<Failure> &failure) {
            if (failure) done(failure);
            else rules.manager.remove(member, done);
        });
        return Connection();
    });
}

} // namespace baander::client
