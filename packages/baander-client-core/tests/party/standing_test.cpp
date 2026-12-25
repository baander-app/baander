#include "baander/client/party/standing.h"

#include "baander/client/party/recap.h"

#include "support/print.h"

#include <doctest/doctest.h>

#include <string>
#include <vector>

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

/** A jam of Anna, Bo and Cy that stands on its first item. */
Json jam()
{
    return json(R"({
        "publicId": "party", "kind": "jam", "hostUserId": "anna", "controlShared": false, "revision": 4,
        "playbackState": "playing", "stateDeadlineKind": null, "currentItem": {"publicId": "one", "state": "queued"},
        "members": [
            {"userId": "anna", "displayName": "Anna", "role": "host", "state": "following", "syncHealth": "in_sync", "loaded": true},
            {"userId": "bo", "displayName": "Bo", "role": "member", "state": "following", "syncHealth": "buffering", "loaded": false},
            {"userId": "cy", "displayName": "Cy", "role": "member", "state": "away", "syncHealth": "in_sync", "loaded": false}
        ],
        "queue": [
            {"publicId": "zero", "state": "played"}, {"publicId": "one", "state": "queued"},
            {"publicId": "two", "state": "queued"}, {"publicId": "three", "state": "skipped"}, {"publicId": "four", "state": "queued"}
        ]
    })");
}

Json seenBy(const char *user, Json party = jam(), bool guest = false)
{
    Account account;
    account.id = user;
    account.guest = guest;
    describeParty(party, account);
    return party;
}

std::vector<std::string> texts(const Json &list, const char *name)
{
    std::vector<std::string> found;
    for (const Json &item : list.items()) found.push_back(item[name].string());
    return found;
}

using Texts = std::vector<std::string>;

} // namespace

TEST_CASE("a party says what each member may do in it")
{
    const Json hosted = seenBy("anna");
    CHECK(hosted["isHost"] == Json(true));
    CHECK(hosted["hasControl"] == Json(true));
    CHECK(hosted["hostName"] == Json("Anna"));
    CHECK(hosted["kindLabel"] == Json("Jam"));
    // The host manages everybody but themself, and an away member cannot take over.
    const Json &members = hosted["members"];
    CHECK(members.at(0)["isSelf"] == Json(true));
    CHECK(members.at(0)["mayBeRemoved"] == Json(false));
    CHECK(members.at(1)["mayBeRemoved"] == Json(true));
    CHECK(members.at(1)["mayBecomeHost"] == Json(true));
    CHECK(members.at(2)["mayBeRemoved"] == Json(true));
    CHECK(members.at(2)["mayBecomeHost"] == Json(false));

    const Json joined = seenBy("bo");
    CHECK(joined["isHost"] == Json(false));
    CHECK(joined["hasControl"] == Json(false));
    CHECK(joined["me"]["displayName"] == Json("Bo"));
    for (const Json &member : joined["members"].items()) {
        CHECK(member["mayBeRemoved"] == Json(false));
        CHECK(member["mayBecomeHost"] == Json(false));
    }
    CHECK(seenBy("bo", jam().set("controlShared", true))["hasControl"] == Json(true));
    CHECK(seenBy("anna", jam(), true)["isHost"] == Json(false));
    CHECK(seenBy("bo", jam().set("hostUserId", {}).set("controlShared", true))["hasControl"] == Json(false));
}

TEST_CASE("each member has a label for how they follow")
{
    CHECK(texts(seenBy("anna")["members"], "stateLabel") == Texts{"In sync", "Buffering", "Away"});
    Json party = jam();
    Json::Array &members = party.member("members").mutableItems();
    members[0].set("syncHealth", {});
    members[1].set("state", "stepped_out");
    members[2].set("state", "following").set("syncHealth", "no_stream");
    const Json seen = seenBy("bo", party);
    CHECK(texts(seen["members"], "stateLabel") == Texts{"Host", "Stepped out", "No stream"});
    CHECK(seen["steppedOut"] == Json(true));
    members[1].set("state", "following").set("syncHealth", "catching_up");
    members[2].set("syncHealth", {});
    CHECK(texts(seenBy("bo", party)["members"], "stateLabel") == Texts{"Host", "Catching up", ""});
}

TEST_CASE("the queue is told apart into what plays and what waits")
{
    const Json party = seenBy("bo");
    CHECK(party["current"]["publicId"] == Json("one"));
    CHECK(texts(party["waiting"], "publicId") == Texts{"two", "four"});
    const Json idle = seenBy("bo", jam().set("currentItem", {}));
    CHECK(idle["current"].isNull());
    CHECK(texts(idle["waiting"], "publicId") == Texts{"one", "two", "four"});

    Json added = jam();
    Json::Array &queue = added.member("queue").mutableItems();
    queue[1].set("mediaId", "song").set("addedBy", "bo").set("addedByName", "Bo");
    queue[2].set("mediaId", {}).set("addedBy", {}).set("addedByName", "Di");
    const Json seen = seenBy("bo", added);
    CHECK(seen["current"]["addedByLine"] == Json("Added by Bo"));
    CHECK(seen["waiting"].at(0)["addedByLine"] == Json("Added by Di, a former member"));
    CHECK(seen["waiting"].at(0)["mark"] == Json("Unavailable"));
}

TEST_CASE("the ready check counts the members who have loaded the item that has not begun")
{
    CHECK(seenBy("anna")["readyCheck"].isNull());
    CHECK(seenBy("anna")["canStart"] == Json(false));

    const Json waiting = seenBy("anna", jam().set("playbackState", "stopped"));
    CHECK(waiting["canStart"] == Json(true));
    CHECK(waiting["readyCheck"] == json(R"({"ready": 1, "of": 2, "everyoneReady": false, "starting": false, "text": "1 of 2 ready"})"));
    CHECK(texts(waiting["members"], "stateLabel") == Texts{"Ready", "Loading…", "Away"});
    const Json starting = seenBy("anna", jam().set("playbackState", "stopped").set("stateDeadlineKind", "item_start"));
    CHECK(starting["readyCheck"]["starting"] == Json(true));
    CHECK(starting["readyCheck"]["text"] == Json("Starting once everyone has loaded…"));
    Json loaded = jam().set("playbackState", "stopped");
    loaded.member("members").mutableItems()[1].set("loaded", true);
    CHECK(seenBy("anna", loaded)["readyCheck"]["everyoneReady"] == Json(true));

    // Between two episodes the party counts down instead.
    const Json countdown = seenBy("anna", jam().set("playbackState", "stopped").set("stateDeadlineKind", "countdown"));
    CHECK(countdown["readyCheck"].isNull());
    CHECK(countdown["canCancelCountdown"] == Json(true));
    const Json over = seenBy("anna", jam().set("playbackState", "stopped").set("currentItem", json(R"({"publicId": "one", "state": "played"})")));
    CHECK(over["canStart"] == Json(false));
    CHECK(over["readyCheck"].isNull());
}

TEST_CASE("the preview of a party tells a person where they stand")
{
    const auto told = [](const char *text) {
        Json preview = json(text);
        describePartyPreview(preview);
        return preview["message"].string();
    };
    CHECK(told(R"({"status": "invited"})") == "You are invited. Join to play along from where the party is now.");
    CHECK(told(R"({"status": "invited", "invitation": "declined"})") == "You declined this invitation. You can still join while the party runs.");
    CHECK(told(R"({"status": "can_ask"})") == "Ask the host to let you in.");
    CHECK(told(R"({"status": "requested", "hostDisplayName": "Anna"})") == "Waiting for Anna…");
    CHECK(told(R"({"status": "requested", "hostDisplayName": null})") == "Waiting for the host…");
    CHECK(told(R"({"status": "barred", "barSource": "declined_by_host"})") == "The host declined your request to join. Ask the host to invite you by name.");
    CHECK(told(R"({"status": "barred", "barSource": "removed_by_host"})") == "The host removed you from the party. Ask the host to invite you again.");
    CHECK(told(R"({"status": "barred", "barSource": "removed_by_administrator"})") == "An administrator removed you from the party. Ask an administrator before you join again.");
    CHECK(told(R"({"status": "ended"})") == "This party has ended.");
    CHECK(told(R"({"status": "ended", "endedByAdministrator": true})") == "An administrator ended this party.");
    CHECK(told(R"({"status": "member"})").empty());
    Json requested = json(R"({"status": "requested"})");
    describePartyPreview(requested);
    CHECK(requested["hint"].string().starts_with("The host sees your request"));

    Json preview = json(R"({"status": "invited", "kind": "watch_party", "hostDisplayName": "Anna"})");
    describePartyPreview(preview);
    CHECK(preview["kindLabel"] == Json("Watch party"));
    CHECK(preview["hostLine"] == Json("Hosted by Anna"));
    describePartyPreview(preview.set("hostDisplayName", {}));
    CHECK(preview["hostLine"] == Json("Nobody hosts this party right now."));
    Json invitation = json(R"({"kind": "jam", "hostDisplayName": null})");
    describePartyInvitation(invitation);
    CHECK(invitation["hostLine"] == Json("Nobody hosts it right now"));
}

TEST_CASE("only an invitation without an answer can be declined")
{
    const auto mayDecline = [](const char *text) {
        Json preview = json(text);
        describePartyPreview(preview);
        return preview["mayDecline"];
    };
    CHECK(mayDecline(R"({"status": "invited", "invitation": "open"})") == Json(true));
    CHECK(mayDecline(R"({"status": "invited", "invitation": "declined"})") == Json(false));
    // The party's room remembers this person, who has no invitation.
    CHECK(mayDecline(R"({"status": "invited", "invitation": null})") == Json(false));
    CHECK(mayDecline(R"({"status": "member", "invitation": "open"})") == Json(false));
}

TEST_CASE("a host sees who declined an invitation")
{
    Json declined = json(R"({"userId": "dee", "declinedAt": "2026-12-25T18:00:00+00:00"})");
    describeSentInvitation(declined);
    CHECK(declined["declined"] == Json(true));
    CHECK(declined["mark"] == Json("Declined"));
    Json open = json(R"({"userId": "eve", "declinedAt": null})");
    describeSentInvitation(open);
    CHECK(open["declined"] == Json(false));
    CHECK(open["mark"] == Json(""));

    const Json both = Json::array({declined, open});
    CHECK(holdsOpenInvitation(both, "eve"));
    CHECK_FALSE(holdsOpenInvitation(both, "dee"));
    CHECK_FALSE(holdsOpenInvitation(both, "fay"));
    CHECK_FALSE(holdsOpenInvitation({}, "eve"));
}

TEST_CASE("a room says whether its party runs")
{
    Json room = json(R"({"status": "running", "party": {"kind": "jam", "hostDisplayName": "Anna", "status": "member"}})");
    describePartyRoom(room);
    CHECK(room["running"] == Json(true));
    CHECK(room["statusLabel"] == Json("A party is on"));
    CHECK(room["party"]["hostLine"] == Json("Hosted by Anna"));
    Json owned = json(R"({"runningPartyId": "party"})");
    describePartyRoom(owned);
    CHECK(owned["statusLabel"] == Json("A party is on"));
    Json idle = json(R"({"runningPartyId": null, "party": null})");
    describePartyRoom(idle);
    CHECK(idle["statusLabel"] == Json("Waiting for a party"));
    CHECK(idle["party"].isNull());
}

TEST_CASE("only an account with the permission may host")
{
    const Json allowed = json(R"([{"key": "other", "value": false}, {"key": "party.may_host", "value": true}])");
    Account account;
    CHECK(hostingRefusal(account, allowed.items()).empty());
    CHECK(hostingRefusal(account, json(R"([{"key": "party.may_host", "value": false}])").items()) == "You may not host parties. Ask an administrator for permission, or join a party someone else hosts.");
    CHECK(hostingRefusal(account, {}) == "You may not host parties. Ask an administrator for permission, or join a party someone else hosts.");
    account.guest = true;
    CHECK(hostingRefusal(account, allowed.items()) == "Guest accounts cannot host parties.");
}

TEST_CASE("the kind of a party follows from what it plays")
{
    CHECK(partyKindFor("song") == "jam");
    CHECK(partyKindFor("album") == "jam");
    CHECK(partyKindFor("video") == "watch_party");
    CHECK(partyKindFor("episode") == "watch_party");
}

TEST_CASE("an item of a party says what became of it and who added it")
{
    const auto line = [](const char *text) {
        Json item = json(text);
        describePartyItem(item);
        return item["mark"].string() + "|" + item["addedByLine"].string();
    };
    CHECK(line(R"({"state": "played", "mediaId": "song", "addedBy": "bo", "addedByName": "Bo"})") == "|Added by Bo");
    CHECK(line(R"({"state": "skipped", "mediaId": "song", "addedBy": null, "addedByName": "Bo"})") == "Skipped|Added by Bo, a former member");
    CHECK(line(R"({"state": "skipped", "mediaId": null, "addedBy": null, "addedByName": null})") == "Unavailable|");

    CHECK(savedRecapMessage(json(R"({"saved": [1], "unavailable": []})")) == "Saved 1 song as a playlist.");
    CHECK(savedRecapMessage(json(R"({"saved": [1], "unavailable": [2, 3]})"))
          == "Saved 1 song as a playlist. 2 songs are not in your libraries, so the playlist leaves them out.");
    CHECK(savedRecapMessage(json(R"({"saved": [1, 2], "unavailable": [3]})")) == "Saved 2 songs as a playlist. 1 song is not in your libraries, so the playlist leaves it out.");
}
