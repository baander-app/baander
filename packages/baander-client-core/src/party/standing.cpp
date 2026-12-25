#include "baander/client/party/standing.h"

#include "baander/client/base/url.h"
#include "baander/client/party/reasons.h"

#include <algorithm>
#include <iterator>
#include <utility>

namespace baander::client {

namespace {

/** Nothing for a member of whom there is no more to say than their role. */
std::string_view stateLabel(const Json &member, bool readyCheck)
{
    const std::string state = member["state"].string();
    if (state == "stepped_out") return "Stepped out";
    if (state == "away") return "Away";
    if (readyCheck) return member["loaded"].boolean() ? "Ready" : "Loading…";
    const std::string health = member["syncHealth"].string();
    if (health == "in_sync") return "In sync";
    if (health == "catching_up") return "Catching up";
    if (health == "buffering") return "Buffering";
    if (health == "no_stream") return "No stream";
    return member["role"].string() == "host" ? "Host" : "";
}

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
    const bool starting = deadline == "item_start";
    const std::string count = std::to_string(ready) + " of " + std::to_string(following) + " ready";
    return Json::object({
        {"ready", ready}, {"of", following}, {"everyoneReady", ready == following}, {"starting", starting},
        {"text", starting ? "Starting once everyone has loaded…" : count},
    });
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
    if (status == "invited" && preview["invitation"].string() == "declined") return "You declined this invitation. You can still join while the party runs.";
    if (status == "invited") return "You are invited. Join to play along from where the party is now.";
    if (status == "can_ask") return "Ask the host to let you in.";
    if (status == "requested") return "Waiting for " + preview["hostDisplayName"].maybeString().value_or("the host") + "…";
    if (status == "ended") return preview["endedByAdministrator"].boolean() ? "An administrator ended this party." : "This party has ended.";
    if (status != "barred") return {};
    const std::string source = preview["barSource"].string();
    if (source == "removed_by_host") return std::string(partySentence("party_removed_by_host"));
    if (source == "removed_by_administrator") return std::string(partySentence("party_removed_by_administrator"));
    return std::string(partySentence("party_join_declined"));
}

} // namespace

std::string partyPath(std::string_view session, std::string_view part)
{
    return ("/api/party/sessions/" + percentEncoded(session)).append(part);
}

const Json *partyMember(const Json &party, std::string_view user)
{
    const Json::Array &members = party["members"].items();
    const auto member = std::ranges::find_if(members, [user](const Json &entry) { return entry["userId"].string() == user; });
    return member == members.end() ? nullptr : &*member;
}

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

void describePartyItem(Json &item)
{
    const char *mark = item["state"].string() == "skipped" ? "Skipped" : "";
    item.set("mark", item["mediaId"].isNull() ? "Unavailable" : mark);
    const std::string name = item["addedByName"].string();
    const char *formerly = item["addedBy"].isNull() ? ", a former member" : "";
    item.set("addedByLine", name.empty() ? std::string() : "Added by " + name + formerly);
}

const Json &nextPartyItem(const Json &party)
{
    static const Json kNone;
    const std::string current = party["currentItem"]["publicId"].string();
    const Json::Array &queue = party["queue"].items();
    const auto next = std::ranges::find_if(queue, [&](const Json &item) {
        return item["state"].string() == "queued" && item["publicId"].string() != current && !item["mediaId"].isNull();
    });
    return next == queue.end() ? kNone : *next;
}

std::optional<WallTime> partyCountdownEnd(const Json &party)
{
    if (party["stateDeadlineKind"].string() != "countdown") return std::nullopt;
    return parseIsoTime(party["stateDeadlineAt"].string());
}

void describeParty(Json &party, const Account &account)
{
    const std::string host = party["hostUserId"].string();
    const bool isHost = !account.guest && !host.empty() && host == account.id;
    const std::string currentId = party["currentItem"]["publicId"].string();
    party.set("readyCheck", readyCheck(party));
    const bool checks = !party["readyCheck"].isNull();
    Json me;
    std::string hostName;
    for (Json &member : party.member("members").mutableItems()) {
        const std::string user = member["userId"].string();
        const bool isSelf = user == account.id;
        const bool mayManage = isHost && !isSelf;
        member.set("isSelf", isSelf).set("stateLabel", stateLabel(member, checks));
        member.set("mayBecomeHost", mayManage && member["state"].string() != "away").set("mayBeRemoved", mayManage);
        if (isSelf) me = member;
        if (user == host) hostName = member["displayName"].string();
    }
    Json current;
    Json waiting = Json::array();
    for (Json &item : party.member("queue").mutableItems()) {
        describePartyItem(item);
        if (!currentId.empty() && item["publicId"].string() == currentId) current = item;
        else if (item["state"].string() == "queued") waiting.append(item);
    }
    party.set("kindLabel", partyKindLabel(party["kind"].string())).set("hostName", std::move(hostName));
    party.set("isHost", isHost).set("hasControl", isHost || (!host.empty() && party["controlShared"].boolean()));
    party.set("steppedOut", me["state"].string() == "stepped_out").set("me", std::move(me));
    party.set("current", std::move(current)).set("waiting", std::move(waiting));
    party.set("canStart", canStart(party));
    party.set("canCancelCountdown", party["stateDeadlineKind"].string() == "countdown");
}

void describePartyPreview(Json &preview)
{
    preview.set("kindLabel", partyKindLabel(preview["kind"].string()));
    preview.set("hostLine", hostedBy(preview["hostDisplayName"], "Nobody hosts this party right now."));
    preview.set("message", previewMessage(preview));
    preview.set("mayDecline", preview["status"].string() == "invited" && preview["invitation"].string() == "open");
    const bool requested = preview["status"].string() == "requested";
    preview.set("hint", requested ? "The host sees your request and can let you in. Keep this page open to join as soon as they do." : "");
}

void describePartyInvitation(Json &invitation)
{
    invitation.set("kindLabel", partyKindLabel(invitation["kind"].string()));
    invitation.set("hostLine", hostedBy(invitation["hostDisplayName"], "Nobody hosts it right now"));
}

void describeSentInvitation(Json &invitation)
{
    const bool declined = invitation["declinedAt"].isString();
    invitation.set("declined", declined).set("mark", declined ? "Declined" : "");
}

bool holdsOpenInvitation(const Json &invitations, const Json &user)
{
    return std::ranges::any_of(invitations.items(), [&user](const Json &invitation) {
        return invitation["userId"] == user && !invitation["declinedAt"].isString();
    });
}

void describePartyRoom(Json &room)
{
    const bool running = room["status"].string() == "running" || room["runningPartyId"].isString();
    room.set("running", running).set("statusLabel", running ? "A party is on" : "Waiting for a party");
    if (room["party"].isObject()) describePartyPreview(room.member("party"));
}

} // namespace baander::client
