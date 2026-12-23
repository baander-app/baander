#include "baander/client/party/standing.h"

#include "baander/client/party/reasons.h"

#include <algorithm>
#include <iterator>
#include <utility>

namespace baander::client {

namespace {

/** Nothing for a member of whom there is no more to say than their role. */
std::string_view stateLabel(const Json &member)
{
    const std::string state = member["state"].string();
    if (state == "stepped_out") return "Stepped out";
    if (state == "away") return "Away";
    const std::string health = member["syncHealth"].string();
    if (health == "in_sync") return "In sync";
    if (health == "catching_up") return "Catching up";
    if (health == "buffering") return "Buffering";
    if (health == "no_stream") return "No stream";
    return member["role"].string() == "host" ? "Host" : "";
}

/** The party stands on an item that has not begun. */
bool canStart(const Json &party)
{
    return party["playbackState"].string() == "stopped" && party["currentItem"]["state"].string() == "queued";
}

/** Null while the party waits for no member. `item_start` is the wait for the players to load an item that was started. */
Json readyCheck(const Json &party)
{
    const std::string deadline = party["stateDeadlineKind"].string();
    if (!canStart(party) || (!deadline.empty() && deadline != "item_start")) return {};
    int following = 0;
    int ready = 0;
    for (const Json &member : party["members"].items()) {
        if (member["state"].string() != "following") continue;
        ++following;
        if (member["loaded"].boolean()) ++ready;
    }
    return Json::object({{"ready", ready}, {"of", following}, {"starting", deadline == "item_start"}});
}

std::string hostedBy(const Json &name, const char *nobody)
{
    const std::string host = name.string();
    return host.empty() ? nobody : "Hosted by " + host;
}

/** What a person who follows a party's link is told; empty for a member, who sees the party. */
std::string previewMessage(const Json &preview)
{
    const std::string status = preview["status"].string();
    if (status == "invited") return "You have been invited to this party.";
    if (status == "can_ask") return "This party is running. Ask the host to let you in.";
    if (status == "requested") {
        return "Waiting for " + preview["hostDisplayName"].maybeString().value_or("the host") + " to answer your request.";
    }
    if (status == "ended") return preview["endedByAdministrator"].boolean() ? "An administrator ended this party." : std::string(partySentence("party_ended"));
    if (status != "barred") return {};
    const std::string source = preview["barSource"].string();
    if (source == "removed_by_host") return std::string(partySentence("party_removed_by_host"));
    if (source == "removed_by_administrator") return std::string(partySentence("party_removed_by_administrator"));
    return std::string(partySentence("party_join_declined"));
}

} // namespace

std::string_view partyKindFor(std::string_view mediaType)
{
    return mediaType == "song" || mediaType == "album" ? "jam" : "watch_party";
}

std::string_view partyKindLabel(std::string_view kind)
{
    return kind == "jam" ? "Jam" : "Watch party";
}

std::string hostingRefusal(const Account &account, const Json::Array &settings)
{
    if (account.guest) return "Guest accounts cannot host parties.";
    const auto permission = std::ranges::find_if(settings, [](const Json &setting) { return setting["key"].string() == "party.may_host"; });
    const bool allowed = permission != settings.end() && (*permission)["value"].boolean();
    return allowed ? std::string() : std::string(partySentence("party_may_not_host"));
}

void describeParty(Json &party, const Account &account)
{
    const std::string host = party["hostUserId"].string();
    const bool isHost = !account.guest && !host.empty() && host == account.id;
    const std::string currentId = party["currentItem"]["publicId"].string();
    Json me;
    std::string hostName;
    for (Json &member : party.member("members").mutableItems()) {
        const std::string user = member["userId"].string();
        const bool isSelf = user == account.id;
        const bool mayManage = isHost && !isSelf;
        member.set("isSelf", isSelf).set("stateLabel", stateLabel(member));
        member.set("mayBecomeHost", mayManage && member["state"].string() != "away").set("mayBeRemoved", mayManage);
        if (isSelf) me = member;
        if (user == host) hostName = member["displayName"].string();
    }
    Json current;
    Json waiting = Json::array();
    for (const Json &item : party["queue"].items()) {
        if (!currentId.empty() && item["publicId"].string() == currentId) current = item;
        else if (item["state"].string() == "queued") waiting.append(item);
    }
    party.set("kindLabel", partyKindLabel(party["kind"].string())).set("hostName", std::move(hostName));
    party.set("isHost", isHost).set("hasControl", isHost || (!host.empty() && party["controlShared"].boolean()));
    party.set("steppedOut", me["state"].string() == "stepped_out").set("me", std::move(me));
    party.set("current", std::move(current)).set("waiting", std::move(waiting));
    party.set("canStart", canStart(party)).set("readyCheck", readyCheck(party));
    party.set("canCancelCountdown", party["stateDeadlineKind"].string() == "countdown");
}

void describePartyPreview(Json &preview)
{
    preview.set("kindLabel", partyKindLabel(preview["kind"].string()));
    preview.set("hostLine", hostedBy(preview["hostDisplayName"], "The party has no host"));
    preview.set("message", previewMessage(preview));
}

void describePartyInvitation(Json &invitation)
{
    invitation.set("kindLabel", partyKindLabel(invitation["kind"].string()));
    invitation.set("hostLine", hostedBy(invitation["hostDisplayName"], "Host not named"));
}

void describePartyRoom(Json &room)
{
    const bool running = room["status"].string() == "running" || room["runningPartyId"].isString();
    room.set("running", running).set("statusLabel", running ? "Party running" : "Waiting for the next party");
    if (room["party"].isObject()) describePartyPreview(room.member("party"));
}

} // namespace baander::client
