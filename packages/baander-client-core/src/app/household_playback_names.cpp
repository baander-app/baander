#include "baander/client/app/household_playback_names.h"

#include "baander/client/api/failure.h"

#include <string>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

Json sendOf(const SendArbitrator &sends)
{
    Json question;
    if (const auto asked = sends.question()) {
        question = Json::object({
            {"member", asked->member},
            {"name", asked->name},
            {"title", asked->title},
            {"message", asked->message},
            {"secondsLeft", asked->left.count()},
        });
    }
    Json failure;
    if (const auto &failed = sends.failure()) {
        Json interrupted;
        if (const auto &earlier = failed->interrupted) {
            interrupted = Json::object({
                {"member", earlier->member},
                {"name", earlier->name},
                {"position", earlier->playing.position},
                {"resumeText", earlier->resumeText},
            });
        }
        failure = Json::object({{"name", failed->name}, {"message", failed->message}, {"interrupted", std::move(interrupted)}});
    }
    Json pin;
    if (const auto &due = sends.duePin()) pin = Json::object({{"member", due->member}, {"name", due->name}});
    return Json::object({
        {"question", std::move(question)},
        {"failure", std::move(failure)},
        {"playerOnly", sends.showsOnlyPlayer()},
        {"pin", std::move(pin)},
    });
}

void addSendNames(Registry &names, Loop &loop, const HouseholdPlaybackRules &rules)
{
    SendArbitrator &sends = rules.sends;
    HouseholdPlayback &playback = rules.playback;
    names.addState("members.send", loop, [&sends] { return sendOf(sends); }, sends.questionChanged, sends.failureChanged, sends.pinChanged);

    const auto answered = [](bool done, const char *refusal) -> NamedOutcome {
        if (!done) return std::unexpected(failure("not_possible", refusal));
        return NamedReply{};
    };
    constexpr const char *kNobodyAsks = "Nobody waits for an answer any more.";
    names.addAction("members.acceptSend", [&sends, answered](const NamedCall &) { return answered(sends.accept(), kNobodyAsks); });
    names.addAction("members.declineSend", [&sends, answered](const NamedCall &) { return answered(sends.decline(), kNobodyAsks); });
    names.addAction("members.dismissSendFailure", [&sends](const NamedCall &) {
        sends.dismissFailure();
        return NamedReply{};
    });
    names.addAction("members.resumeInterrupted", [&sends, answered](const NamedCall &) {
        return answered(sends.resume(), "There is nothing to go back to.");
    });
    names.addAction("members.cancelPin", [&sends](const NamedCall &) {
        sends.cancelPin();
        return NamedReply{};
    });
    names.addAction("members.leavePlayer", [&playback](const NamedCall &) -> NamedOutcome {
        if (!playback.leavePlayer()) return std::unexpected(pinNeeded());
        return NamedReply{};
    });
}

Json groupOf(const HouseholdPlaybackRules &rules)
{
    Json members = Json::array();
    for (const std::string &member : rules.group.members()) members.append(member);
    Json denied = Json::array();
    for (const Member &member : rules.access.denied()) denied.append(Json::object({{"id", member.id}, {"name", member.shownName()}}));
    return Json::object({
        {"members", std::move(members)},
        {"starter", rules.group.starter()},
        {"playing", rules.group.isPlaying()},
        {"denied", std::move(denied)},
        {"warning", rules.access.warning()},
    });
}

/** Why one of these members cannot take part now. Those with a PIN have to have entered it. */
std::optional<Failure> refusalOf(const MemberRules &rules, const Json::Array &members)
{
    const auto about = [](Failure failure, const std::string &member) {
        failure.reason = member;
        return failure;
    };
    for (const Json &one : members) {
        const std::string member = one["member"].string();
        if (const auto refused = rules.active.refusal(member)) return about(*refused, member);
        if (asksPin(rules, member) && one["pin"].string().empty()) return about(pinNeeded(), member);
    }
    for (const Json &one : members) {
        const std::string member = one["member"].string();
        if (!asksPin(rules, member)) continue;
        if (const auto refused = failureOf(rules.pins.check(member, one["pin"].string()))) return about(*refused, member);
    }
    return std::nullopt;
}

void addGroupNames(Registry &names, const MemberRules &members, const HouseholdPlaybackRules &rules)
{
    names.addState("together", members.loop, [rules] { return groupOf(rules); }, rules.group.changed, rules.access.changed);
    names.addOperation("together.start", [members, rules](const NamedCall &call, Registry::Report report) {
        const Json::Array &given = call.parameters["members"].items();
        std::vector<std::string> ids;
        for (const Json &one : given) ids.push_back(one["member"].string());
        std::string starter = call.parameters["starter"].string();
        if (starter.empty() && !ids.empty()) starter = ids.front();
        auto refused = refusalOf(members, given);
        if (!refused && !ids.empty()) refused = sessionRefusal(members, starter);
        if (refused) {
            report(std::unexpected(*refused));
            return Connection();
        }
        for (const std::string &member : ids) rules.playback.memberPicked(member);
        if (const auto began = rules.group.start(ids, starter)) rules.playback.beginGroup(answering(std::move(report)));
        else report(std::unexpected(failure("not_possible", began.error())));
        return Connection();
    });
    names.addAction("together.leave", [&group = rules.group](const NamedCall &call) -> NamedOutcome {
        if (const auto left = group.leave(call.parameters["member"].string()); !left) return std::unexpected(failure("not_possible", left.error()));
        return NamedReply{};
    });
    names.addAction("together.end", [&group = rules.group](const NamedCall &) {
        group.end();
        return NamedReply{};
    });
    names.addAction("together.look", [&playback = rules.playback](const NamedCall &call) {
        playback.look(call.parameters["titleKind"].string(), call.parameters["titleId"].string());
        return NamedReply{};
    });
}

} // namespace

void addHouseholdPlaybackNames(Registry &names, const MemberRules &members, const HouseholdPlaybackRules &rules)
{
    addSendNames(names, members.loop, rules);
    addGroupNames(names, members, rules);
}

} // namespace baander::client
