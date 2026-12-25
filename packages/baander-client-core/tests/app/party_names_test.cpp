#include "baander/client/app/party_names.h"

#include "baander/client/auth/account_session.h"
#include "baander/client/auth/session_store.h"
#include "baander/client/live/live_socket.h"

#include "support/fake_http.h"
#include "support/fake_keys.h"
#include "support/fake_storage.h"
#include "support/fake_web_socket.h"
#include "support/live_fixture.h"
#include "support/manual_host.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

constexpr std::string_view kSessions = "/api/party/sessions/";

Json json(const char *text) { return *Json::parse(text); }
Json data(Json value) { return Json::object({{"data", std::move(value)}}); }
Json refusal(const char *reason, const char *message = "No.")
{
    return Json::object({{"error", Json::object({
        {"code", "forbidden"}, {"message", message}, {"details", Json::object({{"reason", reason}})},
    })}});
}

/** Anna's jam with Bo, and Cy, who is away. */
Json jam(int revision = 4)
{
    Json party = json(R"({
        "publicId": "friday", "kind": "jam", "hostUserId": "anna", "controlShared": false, "playbackState": "playing",
        "currentItem": {"publicId": "one", "state": "queued"},
        "members": [
            {"userId": "anna", "displayName": "Anna", "role": "host", "state": "following"},
            {"userId": "bo", "displayName": "Bo", "role": "member", "state": "following"},
            {"userId": "cy", "displayName": "Cy", "role": "member", "state": "away"}
        ],
        "queue": [{"publicId": "one", "state": "queued"}, {"publicId": "two", "state": "queued"}, {"publicId": "three", "state": "queued"}]
    })");
    return party.set("revision", revision);
}

/** What one call or watch reported. */
struct Heard
{
    std::vector<NamedOutcome> outcomes;
    std::shared_ptr<Signal<WatchCommand>> commands = std::make_shared<Signal<WatchCommand>>();
    Connection connection;

    const Json &value() const
    {
        REQUIRE_FALSE(outcomes.empty());
        REQUIRE(outcomes.back());
        return outcomes.back()->value;
    }
    std::string failure() const
    {
        REQUIRE_FALSE(outcomes.empty());
        REQUIRE_FALSE(outcomes.back());
        return outcomes.back().error().message;
    }
};

/** A signed-in client whose server answers when the test says so. */
struct Client
{
    explicit Client(const char *user = "anna", bool guest = false, bool follows = false)
    {
        REQUIRE(files.create("key"));
        const Json profile = Json::object({{"publicId", user}, {"name", user}, {"guest", guest}, {"roles", Json::array({"ROLE_USER"})}});
        REQUIRE(SessionStore(storage).save({.key = {.id = "key", .store = "file"},
                                            .tokens = {.accessToken = "access", .refreshToken = {}, .expiresAt = {}, .scope = {}},
                                            .profile = profile,
                                            .nonce = {},
                                            .server = "https://music.baander.app"}));
        session.start(*Url::parse("https://music.baander.app"));
        clock.settle();
        if (const auto me = open("GET", "/api/auth/me")) me->answer(200, data(profile));
        if (follows) party.attach(session.api(), user, socket);
        addPartyNames(names, clock.loop, session, live, follows ? &party : nullptr);
    }
    ~Client()
    {
        // The connections of a watch end before the names do.
        heard.clear();
    }

    std::shared_ptr<Heard> call(std::string_view name, Json parameters = Json::object())
    {
        const auto listener = heard.emplace_back(std::make_shared<Heard>());
        listener->connection = names.call(name, {.parameters = std::move(parameters)},
                                          [to = listener.get()](NamedOutcome outcome) { to->outcomes.push_back(std::move(outcome)); });
        clock.settle();
        return listener;
    }
    std::shared_ptr<Heard> watch(std::string_view name, Json parameters = Json::object())
    {
        const auto listener = heard.emplace_back(std::make_shared<Heard>());
        listener->connection = names.watch(name, {.parameters = std::move(parameters), .commands = listener->commands},
                                           [to = listener.get()](NamedOutcome outcome) { to->outcomes.push_back(std::move(outcome)); });
        clock.settle();
        return listener;
    }

    /** The newest request that waits for its answer, or null. */
    test::FakeHttp::Exchange *open(std::string_view method, std::string_view path)
    {
        for (std::size_t i = http.count(); i-- > 0;) {
            const HttpRequest &request = http.at(i).request;
            if (http.at(i).isOpen() && request.method == method && request.url.path() == path) return &http.at(i);
        }
        return nullptr;
    }
    test::FakeHttp::Exchange &asked(std::string_view method, std::string path)
    {
        clock.settle();
        auto *exchange = open(method, path);
        REQUIRE_MESSAGE(exchange != nullptr, "No open request ", method, " ", path);
        return *exchange;
    }
    test::FakeHttp::Exchange &askedOfParty(std::string_view method, std::string_view rest = {})
    {
        return asked(method, std::string(kSessions) + "friday" + std::string(rest));
    }
    int requests(std::string_view method, std::string_view path)
    {
        clock.settle();
        int count = 0;
        for (std::size_t i = 0; i < http.count(); ++i) {
            count += http.at(i).request.method == method && http.at(i).request.url.path() == path;
        }
        return count;
    }

    /** Opens the live connection of a client that follows the party. */
    void followLive(const Json &state)
    {
        socket.start();
        clock.settle();
        asked("POST", "/api/ws/tickets").answer(201, test::LiveFixture::ticketAnswer());
        webSocket.last().open();
        asked("GET", std::string(kSessions)).answer(200, data(json(R"([{"publicId": "friday"}])")));
        askedOfParty("GET").answer(200, data(state));
        REQUIRE_FALSE(party.state().isNull());
    }
    void push(const Json &state)
    {
        webSocket.last().receive(Json::object({{"type", "party.state"}, {"sessionId", "friday"}, {"party", state}}));
    }
    void notice(const char *notice)
    {
        webSocket.last().receive(Json::object({{"type", "party.notice"}, {"sessionId", "friday"}, {"notice", notice}}));
    }

    /** Watches the party until its state is known. */
    std::shared_ptr<Heard> see(const Json &state)
    {
        auto seen = watch("party.session", id());
        askedOfParty("GET").answer(200, data(state));
        return seen;
    }

    static Json id() { return Json::object({{"publicId", "friday"}}); }
    static Json with(const char *more)
    {
        Json parameters = id();
        const Json changes = json(more);
        for (const auto &[name, value] : changes.members()) parameters.set(name, value);
        return parameters;
    }

    test::ManualLoop clock;
    test::FakeHttp http;
    test::FakeWebSocket webSocket;
    test::FakeStorage storage;
    test::FakeKeyStore files{"file"};
    test::FakeLog log;
    KeyStorage keys{{&files}};
    AccountSession session{clock.loop, http, http, storage, keys, log};
    LiveSocket socket{clock.loop, session.api(), webSocket};
    LiveUpdates live{clock.loop, session.api(), socket};
    PartyClient party{clock.loop};
    Registry names;
    std::vector<std::shared_ptr<Heard>> heard;
};

} // namespace

TEST_CASE("a party that is not followed live is read every five seconds while it is shown")
{
    Client client;
    const auto seen = client.watch("party.session", Client::id());
    CHECK(seen->value()["loading"] == Json(true));
    client.askedOfParty("GET").answer(200, data(jam()));
    CHECK(seen->value()["loading"] == Json(false));
    CHECK(seen->value()["value"]["isHost"] == Json(true));
    CHECK(seen->value()["value"]["kindLabel"] == Json("Jam"));
    CHECK(client.requests("GET", "/api/party/sessions/friday") == 1);
    client.clock.advance(5s + 100ms);
    client.askedOfParty("GET").answer(200, data(jam(5)));
    CHECK(seen->value()["value"]["revision"] == Json(5));

    (*seen->commands)(WatchCommand::Hide);
    client.clock.advance(1min);
    CHECK(client.requests("GET", "/api/party/sessions/friday") == 2);
    (*seen->commands)(WatchCommand::Show);
    client.clock.advance(100ms);
    CHECK(client.requests("GET", "/api/party/sessions/friday") == 3);
    // An answer that was overtaken by a newer state changes nothing.
    client.askedOfParty("GET").answer(200, data(jam(3)));
    CHECK(seen->value()["value"]["revision"] == Json(5));

    client.clock.advance(5s + 100ms);
    client.askedOfParty("GET").answer(404, refusal("", "Party not found."));
    CHECK(seen->value()["value"].isNull());
    CHECK(seen->value()["failure"]["message"] == Json("Party not found."));
    CHECK(seen->value()["failure"]["status"] == Json(404));

    const auto once = client.call("party.session", Client::id());
    client.askedOfParty("GET").answer(403, refusal("party_removed_by_host"));
    CHECK(once->failure() == "The host removed you from the party. Ask the host to invite you again.");
    CHECK(client.watch("party.session")->failure() == "The parameter publicId is missing.");
}

TEST_CASE("a party that the client follows comes from the live connection")
{
    Client client("anna", false, true);
    client.followLive(jam());

    const auto seen = client.watch("party.session", Client::id());
    CHECK(seen->value()["value"]["revision"] == Json(4));
    client.clock.advance(20s);
    CHECK(client.requests("GET", "/api/party/sessions/friday") == 1);
    client.push(jam(5));
    CHECK(seen->value()["value"]["revision"] == Json(5));

    // What is not live is read, at once when the live connection has gone.
    const auto requests = client.watch("party.joinRequests", Client::id());
    client.askedOfParty("GET", "/requests/").answer(200, data(Json::array()));
    client.notice("join_request");
    client.clock.advance(500ms);
    client.askedOfParty("GET", "/requests/").answer(200, data(json(R"([{"userId": "dee", "displayName": "Dee"}])")));
    CHECK(requests->value()["rows"].size() == 1);
    client.webSocket.last().close();
    client.clock.advance(100ms);
    client.askedOfParty("GET").answer(200, data(jam(6)));
    CHECK(seen->value()["value"]["revision"] == Json(6));
}

TEST_CASE("each state about parties is read from its place")
{
    struct Place
    {
        const char *name;
        const char *parameters;
        const char *path;
        const char *answer;
        const char *found;
    };
    const Place places[] = {
        {"party.invitations", "{}", "/api/party/sessions/invitations", R"([{"publicId": "friday", "kind": "jam", "hostDisplayName": "Anna"}])", "Hosted by Anna"},
        {"party.preview", R"({"publicId": "friday"})", "/api/party/sessions/friday/preview", R"({"publicId": "friday", "status": "invited"})", "You are invited. Join to play along from where the party is now."},
        {"party.joinRequests", R"({"publicId": "friday"})", "/api/party/sessions/friday/requests/", R"([{"userId": "dee"}])", "dee"},
        {"party.sentInvitations", R"({"publicId": "friday"})", "/api/party/sessions/friday/invitations/", R"([{"userId": "dee", "declinedAt": "2026-12-25T18:00:00+00:00"}])", "Declined"},
        {"party.recap", R"({"publicId": "friday"})", "/api/party/sessions/friday/recap", R"({"kind": "jam", "items": [{"mediaId": null, "state": "played"}]})", "Unavailable"},
        {"party.rooms", "{}", "/api/party/rooms", R"([{"publicId": "den", "runningPartyId": null}])", "Waiting for a party"},
        {"party.room", R"({"publicId": "den"})", "/api/party/rooms/den/preview", R"({"status": "running", "party": {"kind": "jam"}})", "A party is on"},
        {"party.roomMembers", R"({"publicId": "den"})", "/api/party/rooms/den/members", R"([{"userId": "bo"}])", "bo"},
        {"party.roomRecaps", R"({"publicId": "den"})", "/api/party/rooms/den/recaps", R"([{"kind": "watch_party"}])", "Watch party"},
        {"party.hosting", "{}", "/api/user/settings", R"([{"key": "party.may_host", "value": true}])", R"("mayHost":true)"},
    };
    Client client;
    for (const Place &place : places) {
        CAPTURE(place.name);
        const auto seen = client.watch(place.name, json(place.parameters));
        client.asked("GET", place.path).answer(200, data(json(place.answer)));
        CHECK(seen->value().dump().find(place.found) != std::string::npos);
        CHECK(seen->value()["loading"] == Json(false));
    }
}

TEST_CASE("a host sees the invited people who are not in the party, and may invite the others")
{
    Client client;
    const auto seen = client.see(jam());
    const auto sent = client.watch("party.sentInvitations", Client::id());
    const auto people = client.watch("party.people", Client::with(R"({"q": "ee"})"));
    client.asked("GET", "/api/party/people").answer(200, data(json(R"([{"userId": "dee"}, {"userId": "eve"}, {"userId": "bo"}])")));
    const auto invited = [&people] {
        std::string names;
        for (const Json &person : people->value()["rows"].items()) names += person["invited"].boolean() ? person["userId"].string() + " " : "";
        return names;
    };
    CHECK(invited().empty());

    // The list was read before bo's invitation was used; the party already counts bo.
    client.askedOfParty("GET", "/invitations/").answer(200, data(json(R"([
        {"userId": "anna", "declinedAt": null, "inParty": true},
        {"userId": "bo", "declinedAt": null, "inParty": false},
        {"userId": "dee", "declinedAt": null, "inParty": false},
        {"userId": "eve", "declinedAt": "2026-12-25T18:00:00+00:00", "inParty": false}
    ])")));
    REQUIRE(sent->value()["rows"].size() == 2);
    CHECK(sent->value()["rows"].at(0)["userId"] == Json("dee"));
    CHECK(sent->value()["rows"].at(1)["mark"] == Json("Declined"));
    CHECK(invited() == "dee bo ");

    // dee joins, which the party tells before the list is read again.
    Json grown = jam(5);
    grown.member("members").append(json(R"({"userId": "dee", "displayName": "Dee", "role": "member", "state": "following"})"));
    client.clock.advance(5s + 100ms);
    client.askedOfParty("GET").answer(200, data(grown));
    REQUIRE(sent->value()["rows"].size() == 1);
    CHECK(sent->value()["rows"].at(0)["userId"] == Json("eve"));

    client.askedOfParty("GET", "/invitations/").answer(200, data(Json::array()));
    CHECK(sent->value()["rows"].empty());
    CHECK(invited().empty());
}

TEST_CASE("an invitation is withdrawn only from somebody who has not joined")
{
    Client client;
    const auto sent = client.watch("party.sentInvitations", Client::id());
    client.askedOfParty("GET", "/invitations/").answer(200, data(json(R"([{"userId": "dee", "declinedAt": null, "inParty": false}])")));
    const auto refused = client.call("party.withdrawInvitation", Client::with(R"({"userId": "dee"})"));
    auto &request = client.askedOfParty("DELETE", "/invitations/dee");
    CHECK(request.request.url.text().ends_with("/invitations/dee?unlessJoined=true"));
    request.answer(409, refusal("party_invitee_joined"));
    CHECK(refused->failure() == "They have just joined the party. To take them out, remove them under People.");

    client.call("party.withdrawInvitation", Client::with(R"({"userId": "dee"})"));
    client.askedOfParty("DELETE", "/invitations/dee").answer(204);
    client.clock.advance(500ms);
    client.askedOfParty("GET", "/invitations/").answer(200, data(Json::array()));
    CHECK(sent->value()["rows"].empty());
}

TEST_CASE("only the recap of a jam with songs can be saved")
{
    Client client;
    const auto canSave = [&client](const char *recap) {
        const auto seen = client.watch("party.recap", Client::id());
        client.askedOfParty("GET", "/recap").answer(200, data(json(recap)));
        return seen->value()["value"]["canSave"];
    };
    CHECK(canSave(R"({"kind": "jam", "items": [{"mediaId": "song"}]})") == Json(true));
    CHECK(canSave(R"({"kind": "jam", "items": []})") == Json(false));
    CHECK(canSave(R"({"kind": "watch_party", "items": [{"mediaId": "video"}]})") == Json(false));
}

TEST_CASE("a refused read says why")
{
    Client client;
    const auto preview = client.watch("party.preview", Client::id());
    client.askedOfParty("GET", "/preview").answer(404, refusal("", "Not found."));
    CHECK(preview->value()["failure"]["message"] == Json("This party link does not work. Ask the host to send it again."));
    const auto room = client.watch("party.room", json(R"({"publicId": "den"})"));
    client.asked("GET", "/api/party/rooms/den/preview").answer(404, refusal("", "Not found."));
    CHECK(room->value()["failure"]["message"] == Json("This room link does not work. Ask the room’s owner to send it again."));
    const auto rooms = client.watch("party.rooms");
    client.asked("GET", "/api/party/rooms").answer(403, refusal("parties_switched_off"));
    CHECK(rooms->value()["failure"]["message"] == Json("Parties are switched off on this server. Ask an administrator to switch them on."));
    const auto recap = client.watch("party.recap", Client::id());
    client.askedOfParty("GET", "/recap").answer(500);
    CHECK(recap->value()["failure"]["message"] == Json("That did not work. Check your connection and try again."));
}

TEST_CASE("a person without the hosting permission is offered no party to host")
{
    Client member;
    const auto hosting = member.watch("party.hosting");
    member.asked("GET", "/api/user/settings").answer(200, data(json(R"([{"key": "party.may_host", "value": false}])")));
    CHECK(hosting->value()["value"] == json(R"({"mayHost": false, "guest": false, "refusal": "You may not host parties. Ask an administrator for permission, or join a party someone else hosts."})"));

    const auto choices = member.call("party.choices", json(R"({"type": "song"})"));
    member.asked("GET", std::string(kSessions)).answer(200, data(Json::array()));
    member.asked("GET", "/api/user/settings").answer(200, data(json(R"([{"key": "party.may_host", "value": false}])")));
    member.asked("GET", "/api/party/rooms").answer(200, data(json(R"([{"publicId": "den", "name": "Den"}])")));
    CHECK(choices->value()["mayHost"] == Json(false));
    CHECK(choices->value()["rooms"].empty());
    const auto refused = member.call("party.start", json(R"({"type": "song", "id": "s"})"));
    member.asked("POST", std::string(kSessions)).answer(403, refusal("party_may_not_host"));
    CHECK(refused->failure() == "You may not host parties. Ask an administrator for permission, or join a party someone else hosts.");

    // A guest never may, so nobody is asked.
    Client guest("gus", true);
    const auto known = guest.watch("party.hosting");
    CHECK(known->value()["value"] == json(R"({"mayHost": false, "guest": true, "refusal": "Guest accounts cannot host parties."})"));
    CHECK(guest.call("party.start", json(R"({"type": "song", "id": "s"})"))->failure() == "Guest accounts cannot host parties.");
    CHECK(guest.call("party.createRoom", json(R"({"name": "Den"})"))->failure() == "Guest accounts cannot host parties.");
    CHECK(guest.requests("POST", kSessions) == 0);
    CHECK(guest.requests("POST", "/api/party/rooms") == 0);
}

TEST_CASE("the choices for an item name its kind of party, the rooms and the party to add it to")
{
    Client client;
    const auto choices = client.call("party.choices", json(R"({"type": "episode"})"));
    CHECK(choices->outcomes.empty());
    client.asked("GET", std::string(kSessions)).answer(200, data(json(R"([{"publicId": "jam", "kind": "jam"}, {"publicId": "film", "kind": "watch_party"}])")));
    client.asked("GET", "/api/user/settings").answer(200, data(json(R"([{"key": "party.may_host", "value": true}])")));
    client.asked("GET", "/api/party/rooms").answer(500);
    CHECK(choices->value() == json(R"({"kind": "watch_party", "kindLabel": "Watch party", "mayHost": true, "rooms": [], "addTo": "film"})"));

    Client guest("gus", true);
    const auto offered = guest.call("party.choices", json(R"({"type": "album"})"));
    guest.asked("GET", std::string(kSessions)).answer(200, data(json(R"([{"publicId": "jam", "kind": "jam"}])")));
    CHECK(offered->value()["addTo"] == Json("jam"));
    CHECK(offered->value()["mayHost"] == Json(false));
    CHECK(guest.requests("GET", "/api/party/rooms") == 0);
}

TEST_CASE("joining while in another party reports that first and joins after leaving")
{
    Client client("bo");
    const auto refused = client.call("party.join", Client::id());
    client.askedOfParty("POST", "/join").answer(409, refusal("party_in_another_party"));
    CHECK(refused->failure() == "You are in another party. Leave it first, then try again.");
    CHECK(refused->outcomes.back().error().reason == "party_in_another_party");
    CHECK(client.requests("POST", "/api/party/sessions/old/leave") == 0);

    const auto joined = client.call("party.join", Client::with(R"({"deviceId": "tv", "leaveOther": true})"));
    CHECK(client.requests("POST", "/api/party/sessions/friday/join") == 1);
    client.asked("GET", std::string(kSessions)).answer(200, data(json(R"([{"publicId": "old"}])")));
    client.asked("POST", "/api/party/sessions/old/leave").answer(200, data({}));
    CHECK(joined->outcomes.empty());
    auto &request = client.askedOfParty("POST", "/join");
    CHECK(request.json() == json(R"({"deviceId": "tv"})"));
    request.answer(200, data(Client::id()));
    CHECK(joined->value() == json(R"({"publicId": "friday", "message": "Joined the party."})"));

    // The other party cannot be left, so this one is not joined.
    const auto stuck = client.call("party.join", Client::with(R"({"leaveOther": true})"));
    client.asked("GET", std::string(kSessions)).answer(200, data(json(R"([{"publicId": "old"}, {"publicId": "friday"}])")));
    client.asked("POST", "/api/party/sessions/old/leave").answer(500);
    CHECK(stuck->failure() == "That did not work. Check your connection and try again.");
    CHECK(client.requests("POST", "/api/party/sessions/friday/join") == 2);
}

TEST_CASE("a party starts from an item, in a room, or from what plays")
{
    Client client;
    const auto started = client.call("party.start", json(R"({"type": "episode", "id": "e", "videoId": "v", "roomId": "den", "maxMembers": 4})"));
    auto &request = client.asked("POST", std::string(kSessions));
    CHECK(request.json() == json(R"({"kind": "watch_party", "item": {"type": "episode", "id": "e", "videoId": "v"}, "roomId": "den", "maxMembers": 4})"));
    request.answer(201, data(jam()));
    CHECK(started->value() == json(R"({"publicId": "friday", "message": "Party started."})"));
    // The answer had the whole party, so it is known without a read.
    CHECK(client.watch("party.session", Client::id())->value()["value"]["revision"] == Json(4));

    client.call("party.start", json(R"({"playback": {"current": {"type": "song", "id": "s"}, "position": 12.5, "queue": []}, "leaveOther": true})"));
    client.asked("GET", std::string(kSessions)).answer(200, data(Json::array()));
    CHECK(client.asked("POST", std::string(kSessions)).json()
          == json(R"({"kind": "jam", "playback": {"current": {"type": "song", "id": "s"}, "position": 12.5, "queue": []}})"));
}

TEST_CASE("the party that an account takes part in is known in brief, with who asks to join its own")
{
    Client host("anna", false, true);
    const auto current = host.watch("party.current");
    CHECK(current->value().isNull());
    host.followLive(jam().set("roomId", "den"));
    CHECK(current->value()["label"] == Json("Open the party, 3 members"));
    host.askedOfParty("GET", "/requests/").answer(200, data(json(R"([{"userId": "dee", "displayName": "Dee"}])")));
    CHECK(current->value() == json(R"({
        "publicId": "friday", "kind": "jam", "roomId": "den", "members": 3, "requests": 1,
        "label": "Open the party, 3 members, 1 person asks to join"
    })"));

    // Notices of requests that came while the connection was down were heard by nobody.
    host.webSocket.last().close();
    host.clock.advance(2s);
    host.asked("POST", "/api/ws/tickets").answer(201, test::LiveFixture::ticketAnswer());
    host.webSocket.last().open();
    host.clock.advance(500ms);
    host.askedOfParty("GET", "/requests/").answer(200, data(json(R"([{"userId": "dee"}, {"userId": "eve"}])")));
    CHECK(current->value()["label"] == Json("Open the party, 3 members, 2 people ask to join"));
    host.notice("party_ended");
    host.clock.settle();
    CHECK(current->value().isNull());

    Client member("bo", false, true);
    const auto joined = member.watch("party.current");
    member.followLive(jam());
    CHECK(joined->value()["members"] == Json(3));
    CHECK(member.requests("GET", "/api/party/sessions/friday/requests/") == 0);
    // Nobody can ask for a client that follows no party.
    CHECK(Client().call("party.current")->value().isNull());
}

TEST_CASE("what happens in the party is told as it happens")
{
    Client client("anna", false, true);
    const auto news = client.watch("party.news");
    const auto told = [&client, &news] {
        client.clock.settle();
        std::vector<std::string> texts;
        for (const NamedOutcome &outcome : news->outcomes) texts.push_back(outcome->value["kind"].string() + ": " + outcome->value["text"].string());
        news->outcomes.clear();
        return texts;
    };
    const auto gone = [&client](const char *user, const char *reason) {
        client.webSocket.last().receive(Json::object({
            {"type", "party.member_event"}, {"sessionId", "friday"}, {"userId", user}, {"action", "leave"}, {"reason", reason},
        }));
    };
    using Texts = std::vector<std::string>;
    client.followLive(jam());
    client.askedOfParty("GET", "/requests/").answer(200, data(json(R"([{"userId": "dee", "displayName": "Dee"}])")));
    // Who was there and who had asked before is no news.
    CHECK(told() == Texts{});

    client.notice("join_request");
    client.clock.advance(500ms);
    client.askedOfParty("GET", "/requests/").answer(200, data(json(R"([{"userId": "dee", "displayName": "Dee"}, {"userId": "eve", "displayName": "Eve"}])")));
    CHECK(told() == Texts{"request: Eve asks to join the party."});

    Json party = jam(5);
    party.member("members").append(json(R"({"userId": "eve", "displayName": "Eve", "state": "following"})"));
    party.member("members").mutableItems()[1].set("state", "stepped_out");
    client.push(party);
    CHECK(told() == Texts{"event: Bo stepped out.", "event: Eve joined the party."});
    client.push(party.set("revision", 6));
    CHECK(told() == Texts{});

    gone("eve", "removed");
    gone("bo", "left");
    client.push(jam(7).set("members", Json::array()));
    gone("cy", "removed_by_administrator");
    gone("anna", "left");
    gone("somebody", "left");
    CHECK(told() == Texts{"event: Eve was removed from the party.", "event: Bo left the party.",
                          "notice: An administrator removed Cy from the party."});

    client.notice("removed");
    CHECK(told() == Texts{"farewell: The host removed you from the party. Ask the host to invite you again."});
    client.notice("declined");
    client.notice("access_ended");
    client.notice("invited");
    CHECK(told() == Texts{"farewell: The host declined your request to join. Ask the host to invite you by name.",
                          "farewell: Your account was disabled, so you are no longer in the party. Ask an administrator to enable it."});
}

TEST_CASE("a party that ends is told with its recap")
{
    Client client("bo", false, true);
    const auto news = client.watch("party.news");
    client.followLive(jam());
    client.notice("party_ended_by_administrator");
    client.clock.settle();
    CHECK(news->value() == json(R"({"kind": "ended", "publicId": "friday", "text": "An administrator ended the party.", "byAdministrator": true})"));
    client.notice("party_ended");
    client.clock.settle();
    CHECK(news->value()["text"] == Json("The party has ended."));
    CHECK(news->value()["byAdministrator"] == Json(false));
}

TEST_CASE("a countdown to the next item counts by the server's clock")
{
    Client client("anna", false, true);
    client.followLive(jam());
    // The server is a day ahead.
    const auto serverNow = [&client] { return client.clock.loop.wallNow() + 24h; };
    client.clock.settle();
    const std::vector<Json> &sent = client.webSocket.last().sent;
    const auto asked = std::ranges::find_if(sent, [](const Json &message) { return message["type"].string() == "party.time"; });
    REQUIRE(asked != sent.end());
    client.webSocket.last().receive(Json::object({{"type", "party.time"}, {"clientTime", (*asked)["clientTime"]}, {"serverTime", isoTime(serverNow())}}));

    const auto countdown = client.watch("party.countdown", Client::id());
    CHECK(countdown->value().isNull());
    const auto news = client.watch("party.news");
    Json party = jam(5).set("stateDeadlineKind", "countdown").set("stateDeadlineAt", isoTime(serverNow() + 2500ms));
    party.set("queue", json(R"([
        {"publicId": "one", "state": "queued", "mediaId": "song-1", "title": "One"},
        {"publicId": "two", "state": "queued", "mediaId": null, "title": "Two"},
        {"publicId": "three", "state": "queued", "mediaId": "song-3", "title": "Three"}
    ])"));
    client.push(party);
    client.clock.settle();
    CHECK(countdown->value() == json(R"({"title": "Three", "seconds": 3, "text": "Starts in 3 seconds"})"));
    CHECK(news->value()["text"] == Json("Three starts in 3 seconds."));
    client.clock.advance(499ms);
    CHECK(countdown->value()["seconds"] == Json(3));
    client.clock.advance(1ms);
    CHECK(countdown->value()["seconds"] == Json(2));
    client.clock.advance(1s);
    CHECK(countdown->value()["text"] == Json("Starts in 1 second"));
    client.clock.advance(10s);
    CHECK(countdown->value()["seconds"] == Json(0));
    const auto reports = countdown->outcomes.size();
    client.clock.advance(1min);
    CHECK(countdown->outcomes.size() == reports);

    client.push(jam(6).set("stateDeadlineKind", {}));
    CHECK(countdown->value().isNull());
    CHECK(client.watch("party.countdown")->failure() == "The parameter publicId is missing.");
}

TEST_CASE("a party that starts from the queue takes the 500 items after the present one")
{
    Client client;
    Json queue = Json::array();
    for (int i = 0; i < 600; ++i) queue.append(Json::object({{"type", "song"}, {"id", std::to_string(i)}}));
    client.call("party.start", Json::object({{"playback", Json::object({
        {"current", json(R"({"type": "song", "id": "s"})")}, {"position", 1}, {"queue", std::move(queue)},
    })}}));
    const Json sent = client.asked("POST", std::string(kSessions)).json()["playback"]["queue"];
    REQUIRE(sent.size() == 500);
    CHECK(sent.at(499)["id"] == Json("499"));
}

TEST_CASE("each operation asks the server at its place and has a message")
{
    struct Operation
    {
        const char *name;
        const char *parameters;
        const char *method;
        const char *path;
        const char *body;
        const char *message;
    };
    const Operation operations[] = {
        {"party.end", R"({"publicId": "friday"})", "DELETE", "/api/party/sessions/friday", "", "Party ended."},
        {"party.leave", R"({"publicId": "friday"})", "POST", "/api/party/sessions/friday/leave", "{}", "Left the party."},
        {"party.askToJoin", R"({"publicId": "friday"})", "POST", "/api/party/sessions/friday/requests/", "{}", "The host has been asked to let you in."},
        {"party.cancelRequest", R"({"publicId": "friday"})", "DELETE", "/api/party/sessions/friday/requests/me", "", "Join request cancelled."},
        {"party.admit", R"({"publicId": "friday", "userId": "dee"})", "POST", "/api/party/sessions/friday/requests/dee/admit", "{}", "Join request admitted."},
        {"party.decline", R"({"publicId": "friday", "userId": "dee"})", "POST", "/api/party/sessions/friday/requests/dee/decline", "{}", "Join request declined."},
        {"party.invite", R"({"publicId": "friday", "userId": "dee"})", "PUT", "/api/party/sessions/friday/invitations/dee", "{}", "Invitation sent."},
        {"party.withdrawInvitation", R"({"publicId": "friday", "userId": "dee"})", "DELETE", "/api/party/sessions/friday/invitations/dee", "", "Invitation withdrawn."},
        {"party.declineInvitation", R"({"publicId": "friday"})", "DELETE", "/api/party/sessions/invitations/friday", "", "Invitation declined."},
        {"party.removeMember", R"({"publicId": "friday", "userId": "bo"})", "DELETE", "/api/party/sessions/friday/members/bo", "", "Member removed."},
        {"party.transferHost", R"({"publicId": "friday", "userId": "bo"})", "POST", "/api/party/sessions/friday/members/transfer-host", R"({"newHostUserId": "bo"})", "Host role transferred."},
        {"party.startItem", R"({"publicId": "friday"})", "POST", "/api/party/sessions/friday/commands", R"({"action": "start"})", ""},
        {"party.skipItem", R"({"publicId": "friday"})", "POST", "/api/party/sessions/friday/commands", R"({"action": "skip"})", ""},
        {"party.cancelCountdown", R"({"publicId": "friday"})", "POST", "/api/party/sessions/friday/commands", R"({"action": "cancel_countdown"})", ""},
        {"party.shareControl", R"({"publicId": "friday", "enabled": true})", "POST", "/api/party/sessions/friday/commands", R"({"action": "set_shared_control", "enabled": true})", ""},
        {"party.waitForEveryone", R"({"publicId": "friday", "enabled": false})", "POST", "/api/party/sessions/friday/commands", R"({"action": "set_wait_for_everyone", "enabled": false})", ""},
        {"party.stepOut", R"({"publicId": "friday"})", "POST", "/api/party/sessions/friday/step-out", "{}", "Stepped out of the party."},
        {"party.return", R"({"publicId": "friday"})", "POST", "/api/party/sessions/friday/return", "{}", "Following the party again."},
        {"party.addItem", R"({"publicId": "friday", "type": "song", "id": "s"})", "POST", "/api/party/sessions/friday/queue", R"({"item": {"type": "song", "id": "s"}})", "Added to the party."},
        {"party.moveItem", R"({"publicId": "friday", "itemId": "two", "index": 1})", "POST", "/api/party/sessions/friday/queue/two/move", R"({"index": 1})", "Queue reordered."},
        {"party.removeItem", R"({"publicId": "friday", "itemId": "two"})", "POST", "/api/party/sessions/friday/queue/two/remove", "{}", "Removed from the queue."},
        {"party.createRoom", R"({"name": " Den "})", "POST", "/api/party/rooms", R"({"name": "Den"})", "Room created."},
        {"party.renameRoom", R"({"publicId": "den", "name": "Attic"})", "PATCH", "/api/party/rooms/den", R"({"name": "Attic"})", "Room renamed."},
        {"party.deleteRoom", R"({"publicId": "den"})", "DELETE", "/api/party/rooms/den", "", "Room deleted."},
        {"party.forgetPerson", R"({"publicId": "den", "userId": "bo"})", "DELETE", "/api/party/rooms/den/members/bo", "", "Person forgotten."},
    };
    Client client;
    for (const Operation &operation : operations) {
        CAPTURE(operation.name);
        const auto heard = client.call(operation.name, json(operation.parameters));
        auto &request = client.asked(operation.method, operation.path);
        Json body = request.json();
        // One id for each command, so that the server knows one that arrives twice.
        const std::string path = operation.path;
        const bool isCommand = path.ends_with("/commands") || path.find("/queue") != std::string::npos || path.ends_with("/step-out") || path.ends_with("/return");
        CHECK((body["requestId"].string().size() == 36) == isCommand);
        body.remove("requestId");
        CHECK(body == Json::parse(operation.body).value_or(Json()));
        request.answer(200, data(Json()));
        CHECK(heard->value()["message"] == Json(operation.message));
    }
}

TEST_CASE("the party's state after an operation is shown at once, and other states are read again")
{
    Client client;
    const auto seen = client.see(jam());
    const auto rooms = client.watch("party.rooms");
    client.asked("GET", "/api/party/rooms").answer(200, data(Json::array()));
    const auto moved = client.call("party.moveItem", Client::with(R"({"itemId": "three", "index": 0})"));
    client.askedOfParty("POST", "/queue/three/move").answer(200, data(Json::object({{"requestId", "r"}, {"revision", 9}, {"party", jam(9)}})));
    CHECK_FALSE(moved->value().contains("party"));
    CHECK(seen->value()["value"]["revision"] == Json(9));
    client.clock.advance(500ms);
    CHECK(client.requests("GET", "/api/party/rooms") == 2);
}

TEST_CASE("what only the host may do is refused before the server is asked")
{
    const auto refused = [](const char *user, bool guest, const char *name, const char *parameters, Json state = jam()) {
        Client client(user, guest);
        client.see(state);
        const auto before = client.http.count();
        const auto heard = client.call(name, Client::with(parameters));
        CHECK(client.http.count() == before);
        return heard->failure();
    };
    CHECK(refused("bo", false, "party.end", "{}") == "Only the party host can end the party.");
    CHECK(refused("bo", true, "party.end", "{}") == "Guest accounts cannot end the party.");
    CHECK(refused("bo", false, "party.admit", R"({"userId": "dee"})") == "Only the party host can admit join requests.");
    CHECK(refused("bo", false, "party.decline", R"({"userId": "dee"})") == "Only the party host can decline join requests.");
    CHECK(refused("bo", false, "party.invite", R"({"userId": "dee"})") == "Only the party host can invite people.");
    CHECK(refused("bo", false, "party.withdrawInvitation", R"({"userId": "dee"})") == "Only the party host can withdraw invitations.");
    CHECK(refused("bo", false, "party.removeMember", R"({"userId": "cy"})") == "Only the party host can remove members.");
    CHECK(refused("anna", false, "party.removeMember", R"({"userId": "anna"})") == "The host cannot remove themself; transfer the host role or leave instead.");
    CHECK(refused("bo", false, "party.transferHost", R"({"userId": "cy"})") == "Only the party host can transfer host.");
    CHECK(refused("anna", false, "party.transferHost", R"({"userId": "anna"})") == "Choose another member to become host.");
    CHECK(refused("anna", false, "party.transferHost", R"({"userId": "cy"})") == "An away member cannot become host.");
    CHECK(refused("bo", false, "party.shareControl", R"({"enabled": true})") == "Only the party host can change shared control.");
    CHECK(refused("bo", false, "party.waitForEveryone", R"({"enabled": true})") == "Only the party host can change wait for everyone.");
    CHECK(refused("bo", false, "party.moveItem", R"({"itemId": "two", "index": 1})") == "Only the party host can reorder the queue.");
    CHECK(refused("anna", false, "party.moveItem", R"({"itemId": "two", "index": 2})") == "The queue position is out of range.");
    CHECK(refused("anna", false, "party.moveItem", R"({"itemId": "two"})") == "The queue position is out of range.");
    CHECK(refused("bo", false, "party.removeItem", R"({"itemId": "two"})") == "Only the party host can remove queue items.");
    const std::string steering = "Only the party host can steer playback unless playback control is shared.";
    CHECK(refused("bo", false, "party.startItem", "{}") == steering);
    CHECK(refused("bo", false, "party.skipItem", "{}") == steering);
    CHECK(refused("bo", false, "party.cancelCountdown", "{}") == steering);
    CHECK(refused("bo", false, "party.return", "{}") == "You are not stepped out of the party.");
    Json out = jam();
    out.member("members").mutableItems()[1].set("state", "stepped_out");
    CHECK(refused("bo", false, "party.stepOut", "{}", out) == "You have already stepped out.");

    Client member("bo");
    member.see(jam().set("controlShared", true));
    member.call("party.skipItem", Client::id());
    CHECK(member.requests("POST", "/api/party/sessions/friday/commands") == 1);
}

TEST_CASE("a refusal to make somebody host is about them and not about the host")
{
    Client client;
    const auto heard = client.call("party.transferHost", Client::with(R"({"userId": "bo"})"));
    client.askedOfParty("POST", "/members/transfer-host").answer(403, refusal("party_may_not_host"));
    CHECK(heard->failure() == "This member may not host parties. Choose another member.");
}

TEST_CASE("people are found by their name, and those in the party are marked")
{
    Client client;
    client.see(jam());
    CHECK(client.watch("party.people", Client::with(R"({"q": " å "})"))->failure() == "Type at least 2 characters of a name.");
    const auto found = client.watch("party.people", Client::with(R"({"q": " bo "})"));
    auto &request = client.asked("GET", "/api/party/people");
    CHECK(request.target() == "https://music.baander.app/api/party/people?q=bo");
    request.answer(200, data(json(R"([{"userId": "bo", "displayName": "Bo"}, {"userId": "boris", "displayName": "Boris"}])")));
    CHECK(found->value()["rows"].at(0)["inParty"] == Json(true));
    CHECK(found->value()["rows"].at(1)["inParty"] == Json(false));

    Json joined = jam(5);
    joined.member("members").append(json(R"({"userId": "boris", "displayName": "Boris", "role": "member", "state": "following"})"));
    client.clock.advance(5s + 100ms);
    client.askedOfParty("GET").answer(200, data(joined));
    CHECK(found->value()["rows"].at(1)["inParty"] == Json(true));
}

TEST_CASE("a name is wanted for a room and for a playlist")
{
    Client client;
    CHECK(client.call("party.createRoom", json(R"({"name": "  "})"))->failure() == "Enter a room name.");
    CHECK(client.call("party.renameRoom", json(R"({"publicId": "den"})"))->failure() == "Enter a room name.");
    CHECK(client.call("party.saveRecap", Client::with(R"({"name": ""})"))->failure() == "Enter a playlist name.");
    const auto saved = client.call("party.saveRecap", Client::with(R"({"name": " Friday "})"));
    auto &request = client.askedOfParty("POST", "/recap/playlist");
    CHECK(request.json() == json(R"({"name": "Friday"})"));
    request.answer(201, data(json(R"({"playlistId": "p", "saved": ["one"], "unavailable": ["two"]})")));
    CHECK(saved->value()["message"] == Json("Saved 1 song as a playlist. 1 song is not in your libraries, so the playlist leaves it out."));
    CHECK(saved->value()["playlistId"] == Json("p"));
    const auto full = client.call("party.saveRecap", Client::with(R"({"name": "Friday"})"));
    client.askedOfParty("POST", "/recap/playlist").answer(409, refusal("playlist_limit"));
    CHECK(full->failure() == "You already own as many playlists as you may keep.");
}

TEST_CASE("a party and a room have an address to give to others")
{
    Client client;
    CHECK(client.call("party.link", Client::id())->value()["address"] == Json("https://music.baander.app/party/friday"));
    CHECK(client.call("party.link", json(R"({"roomId": "den"})"))->value()["address"] == Json("https://music.baander.app/party/rooms/den"));
    CHECK(client.call("party.link")->outcomes.back().error().code == "missing_parameter");
}
