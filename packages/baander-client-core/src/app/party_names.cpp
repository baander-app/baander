#include "baander/client/app/party_names.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/library/named_routes.h"
#include "baander/client/party/parties.h"
#include "baander/client/party/party_attendance.h"
#include "baander/client/party/party_countdown.h"
#include "baander/client/party/party_entry.h"
#include "baander/client/party/party_view.h"
#include "baander/client/party/reasons.h"
#include "baander/client/party/recap.h"
#include "baander/client/party/standing.h"

#include <algorithm>
#include <expected>
#include <functional>
#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <utility>

namespace baander::client {

namespace {

using Refusal = std::optional<Failure>;
/** Refuses an operation, or makes its parameters what the server takes. */
using Check = std::function<Refusal(Json &parameters)>;

/** What the server takes of a queue that a party starts from. */
constexpr std::size_t kLongestQueue = 500;
/** The server finds nobody for a shorter one. */
constexpr std::size_t kShortestSearch = 2;

struct Services
{
    Registry &names;
    Loop &loop;
    ApiClient &api;
    LiveUpdates &live;
    NamedRoutes routes;
    std::shared_ptr<Parties> parties;
    /** The party that the account takes part in; null for a client that follows none. */
    PartyClient *followed;

    /** A read whose refusals have their sentence. `gone` replaces the one for data that does not exist, where it is given. */
    void read(std::string name, ResourceRequest request, std::string gone = {}, ReadRules rules = {})
    {
        request.failure = kPartyFailure;
        rules.readsAfter = {&parties->touched};
        rules.refused = [gone = std::move(gone), parties = parties](Failure &failure) {
            explainPartyFailure(failure);
            if (failure.status == 404 && !gone.empty()) failure.message = gone;
        };
        routes.read(std::move(name), std::move(request), std::move(rules));
    }

    /** `message` is empty for a change that the party shows by itself. */
    void write(std::string name, std::string method, std::string path, std::string message, Check check = {},
               std::function<void(Failure &)> refused = explainPartyFailure)
    {
        routes.write(std::move(name), std::move(method), std::move(path), {
            .prepare = std::move(check),
            .accepted = [parties = parties, message = std::move(message)](Json &value, const Json &) {
                parties->take(value["party"]);
                value.remove("party");
                value.set("message", message);
                parties->touched();
            },
            .failure = kPartyFailure,
            .refused = std::move(refused),
        });
    }
};

std::string partyOf(const Json &parameters)
{
    return parameters["publicId"].string();
}

/** The name of a room or a playlist without the white space around it. */
Check named(const char *missing)
{
    return [missing](Json &parameters) -> Refusal {
        std::string name(trimmed(parameters["name"].string()));
        if (name.empty()) return failure("name_missing", missing);
        parameters.set("name", std::move(name));
        return std::nullopt;
    };
}

/** What a queue takes: an `item` of a type, and for an episode the file to play. */
void nameItem(Json &parameters)
{
    Json item = Json::object({{"type", parameters["type"]}, {"id", parameters["id"]}});
    item.setPresent("videoId", parameters["videoId"].maybeString());
    parameters.remove("type");
    parameters.remove("id");
    parameters.remove("videoId");
    parameters.set("item", std::move(item));
}

void addReads(Services &services, SignedInAccount &session)
{
    const auto labelKind = [](Json &party) { party.set("kindLabel", partyKindLabel(party["kind"].string())); };
    services.read("party.invitations", {
        .path = "/api/party/sessions/invitations",
        .describeRow = describePartyInvitation,
        .sampleEvery = kPartyRefresh,
    });
    services.read("party.preview", {
        .path = "/api/party/sessions/{publicId}/preview",
        .describeValue = describePartyPreview,
        .sampleEvery = kPartyRefresh,
    }, "This party link does not work. Ask the host to send it again.");
    services.read("party.joinRequests", {.path = "/api/party/sessions/{publicId}/requests/", .sampleEvery = kPartyRefresh});
    services.read("party.sentInvitations", {
        .path = "/api/party/sessions/{publicId}/invitations/",
        .describeRow = describeSentInvitation,
        .sampleEvery = kPartyRefresh,
    }, {}, {
        .follow = [parties = services.parties](const Json &parameters, Resource &resource, Scope &scope) {
            scope.connect(resource.changed, [parties, &resource, party = partyOf(parameters)] {
                const ResourceState &state = resource.state();
                if (!state.loading && !state.failure) parties->takeInvitations(party, Json(state.rows));
            });
        },
        // The people the host waits for. The party tells of somebody who joins before the list is read again.
        .complete = [parties = services.parties](Json &state, const Json &parameters) {
            const Json &party = parties->state(partyOf(parameters));
            std::erase_if(state.member("rows").mutableItems(), [&party](const Json &invitation) {
                return invitation["inParty"].boolean() || partyMember(party, invitation["userId"].string()) != nullptr;
            });
        },
        .dependsOn = {&services.parties->changed},
    });
    services.read("party.recap", {
        .path = "/api/party/sessions/{publicId}/recap",
        .rowsIn = "items",
        .describeRow = describePartyItem,
        .describeValue = labelKind,
    }, {}, {.complete = [](Json &state, const Json &) {
        const bool canSave = state["value"]["kind"].string() == "jam" && !state["rows"].empty();
        if (state["value"].isObject()) state.member("value").set("canSave", canSave);
    }});

    services.read("party.rooms", {.path = "/api/party/rooms", .describeRow = describePartyRoom, .sampleEvery = kPartyRefresh});
    services.read("party.room", {
        .path = "/api/party/rooms/{publicId}/preview",
        .describeValue = describePartyRoom,
        .sampleEvery = kPartyRefresh,
    }, "This room link does not work. Ask the room’s owner to send it again.");
    services.read("party.roomMembers", {.path = "/api/party/rooms/{publicId}/members"});
    services.read("party.roomRecaps", {.path = "/api/party/rooms/{publicId}/recaps", .describeRow = labelKind, .sampleEvery = kPartyRefresh});

    services.read("party.hosting", {.path = "/api/user/settings", .families = {"preferences"}}, {}, {
        .complete = [&session](Json &state, const Json &) {
            const bool answered = !state["loading"].boolean() && state["failure"].isNull();
            if (!answered && !session.account().guest) return;
            const std::string refusal = hostingRefusal(session.account(), state["rows"].items());
            state.set("loading", false).set("failure", {}).set("rows", Json::array());
            state.set("value", Json::object({{"mayHost", refusal.empty()}, {"guest", session.account().guest}, {"refusal", refusal}}));
        },
        .dependsOn = {&session.profileChanged},
    });
}

NamedOutcome partyMissing()
{
    return std::unexpected(failure("missing_parameter", "The parameter publicId is missing."));
}

/** One watch of a party. It tells each state once. */
struct PartyWatch
{
    PartyWatch(const Services &services, const std::string &party)
        : parties(services.parties), view(services.loop, services.api, services.live, *parties, party) {}

    std::shared_ptr<Parties> parties;
    PartyView view;
    std::optional<Json> told;
    Scope scope;
};

void addSession(const Services &services)
{
    services.names.addState("party.session", [services](const NamedCall &call, const Registry::Report &report) {
        const std::string party = partyOf(call.parameters);
        if (party.empty()) {
            report(partyMissing());
            return Connection();
        }
        auto watch = std::make_shared<PartyWatch>(services, party);
        const auto tell = [watch = watch.get(), report, once = !call.commands] {
            Json state = watch->view.state();
            if (once && state["loading"].boolean()) return;
            if (auto refusal = once ? watch->view.failure() : std::nullopt) return report(std::unexpected(std::move(*refusal)));
            if (watch->told == state) return;
            watch->told = state;
            report(NamedReply{.value = std::move(state)});
        };
        watch->scope.connect(watch->view.changed, tell);
        if (call.commands) watch->scope.connect(*call.commands, [watch = watch.get()](WatchCommand command) { watch->view.tell(command); });
        Connection connection([watch]() mutable { watch.reset(); });
        tell();
        return connection;
    });
}

/** One watch of what the account takes part in. */
struct AttendanceWatch
{
    AttendanceWatch(const Services &services, PartyClient &followed)
        : parties(services.parties), attendance(services.loop, services.api, services.live, *parties, followed) {}

    std::shared_ptr<Parties> parties;
    PartyAttendance attendance;
    std::optional<Json> told;
    Scope scope;
};

void addAttendance(const Services &services)
{
    services.names.addState("party.current", [services](const NamedCall &, const Registry::Report &report) {
        if (services.followed == nullptr) {
            report(NamedReply{});
            return Connection();
        }
        auto watch = std::make_shared<AttendanceWatch>(services, *services.followed);
        const auto tell = [watch = watch.get(), report] {
            Json brief = watch->attendance.brief();
            if (watch->told == brief) return;
            watch->told = brief;
            report(NamedReply{.value = std::move(brief)});
        };
        watch->scope.connect(watch->attendance.changed, tell);
        Connection connection([watch]() mutable { watch.reset(); });
        tell();
        return connection;
    });
    services.names.addState("party.news", [services](const NamedCall &, const Registry::Report &report) {
        if (services.followed == nullptr) return Connection();
        auto watch = std::make_shared<AttendanceWatch>(services, *services.followed);
        watch->scope.connect(watch->attendance.happened, [report](const Json &news) { report(NamedReply{.value = news}); });
        return Connection([watch]() mutable { watch.reset(); });
    });
}

/** One watch of a countdown. */
struct CountdownWatch
{
    CountdownWatch(const Services &services, std::string party)
        : parties(services.parties), countdown(services.loop, *parties, std::move(party)) {}

    std::shared_ptr<Parties> parties;
    PartyCountdown countdown;
    Scope scope;
};

void addCountdown(const Services &services)
{
    services.names.addState("party.countdown", [services](const NamedCall &call, const Registry::Report &report) {
        const std::string party = partyOf(call.parameters);
        if (party.empty()) {
            report(partyMissing());
            return Connection();
        }
        auto watch = std::make_shared<CountdownWatch>(services, party);
        const auto tell = [watch = watch.get(), report] { report(NamedReply{.value = watch->countdown.state()}); };
        watch->scope.connect(watch->countdown.changed, tell);
        Connection connection([watch]() mutable { watch.reset(); });
        tell();
        return connection;
    });
}

/** What the menu of a song, an album, a movie or an episode offers. A part that cannot be read offers nothing. */
struct Choices
{
    Json value;
    int open = 0;
    std::vector<Connection> asked;
    Scope scope;
};

void addChoices(const Services &services)
{
    services.names.addOperation("party.choices", [services](const NamedCall &call, const Registry::Report &report) {
        const std::string kind(partyKindFor(call.parameters["type"].string()));
        auto choices = std::make_shared<Choices>();
        choices->value = Json::object({{"kind", kind}, {"kindLabel", partyKindLabel(kind)}, {"mayHost", false}, {"rooms", Json::array()}, {"addTo", ""}});
        const auto ask = [&](std::string path, std::function<void(Json &value, const Json &data)> read) {
            ++choices->open;
            const auto id = services.api.send(getRequest(std::move(path)), choices->scope.callback(
                [choices = choices.get(), read = std::move(read), report](const ApiAnswer &answer) {
                if (answer.ok()) read(choices->value, answer.json()["data"]);
                if (--choices->open > 0) return;
                if (!choices->value["mayHost"].boolean()) choices->value.set("rooms", Json::array());
                report(NamedReply{.value = choices->value});
            }));
            choices->asked.push_back(services.api.cancelAtEnd(id));
        };
        ask("/api/party/sessions/", [kind](Json &value, const Json &parties) {
            const auto active = std::ranges::find_if(parties.items(), [&](const Json &party) { return party["kind"].string() == kind; });
            if (active != parties.items().end()) value.set("addTo", (*active)["publicId"].string());
        });
        if (!services.parties->account().guest) {
            ask("/api/user/settings", [parties = services.parties](Json &value, const Json &settings) {
                value.set("mayHost", hostingRefusal(parties->account(), settings.items()).empty());
            });
            ask("/api/party/rooms", [](Json &value, const Json &rooms) { value.set("rooms", rooms); });
        }
        return Connection([choices]() mutable { choices.reset(); });
    });
}

/** Joins or starts a party, and leaves the present one first when `leaveOther` says so. */
void addEntry(const Services &services, std::string name, std::string message, std::function<std::expected<ApiRequest, Failure>(Json &)> requestOf)
{
    services.names.addOperation(std::move(name), [services, message = std::move(message), requestOf = std::move(requestOf)](const NamedCall &call, const Registry::Report &report) {
        Json parameters = call.parameters.isObject() ? call.parameters : Json::object();
        const bool leaves = parameters["leaveOther"].boolean();
        const std::string joined = partyOf(parameters);
        parameters.remove("leaveOther");
        auto request = requestOf(parameters);
        if (!request) {
            report(std::unexpected(std::move(request.error())));
            return Connection();
        }
        auto entry = std::make_shared<PartyEntry>(services.api, std::move(*request), [services, message, joined, report](const ApiAnswer &answer) {
            if (!answer.ok()) return report(std::unexpected(partyFailureOf(answer, services.loop.wallNow())));
            const Json &party = answer.json()["data"];
            const std::string id = joined.empty() ? party["publicId"].string() : joined;
            if (id.empty()) return report(std::unexpected(unreadable(answer, services.loop.wallNow())));
            services.parties->take(party);
            services.parties->touched();
            report(NamedReply{.value = Json::object({{"publicId", id}, {"message", message}})});
        });
        if (leaves) entry->leaveOthersAndEnter(joined);
        else entry->enter();
        return Connection([entry]() mutable { entry.reset(); });
    });
}

void addEntries(const Services &services)
{
    addEntry(services, "party.join", "Joined the party.", [](Json &parameters) -> std::expected<ApiRequest, Failure> {
        return filledPath("/api/party/sessions/{publicId}/join", parameters).transform([&](std::string path) {
            return jsonRequest("POST", std::move(path), parameters);
        });
    });
    addEntry(services, "party.start", "Party started.", [parties = services.parties](Json &parameters) -> std::expected<ApiRequest, Failure> {
        if (parties->account().guest) return std::unexpected(failure("guest_account", hostingRefusal(parties->account(), {})));
        const Json &playing = parameters["playback"]["current"]["type"];
        parameters.set("kind", partyKindFor((playing.isString() ? playing : parameters["type"]).string()));
        if (!playing.isString()) nameItem(parameters);
        else if (parameters["playback"]["queue"].size() > kLongestQueue) parameters.member("playback").member("queue").mutableItems().resize(kLongestQueue);
        return jsonRequest("POST", "/api/party/sessions/", parameters);
    });
}

void addMemberOperations(Services &services)
{
    const std::shared_ptr<Parties> &parties = services.parties;
    const auto hostOnly = [&parties](const char *deed) -> Check {
        return [parties, deed](Json &parameters) { return parties->hostOnly(partyOf(parameters), deed); };
    };
    const std::string party = "/api/party/sessions/{publicId}";
    services.write("party.end", "DELETE", party, "Party ended.", hostOnly("end the party"));
    services.write("party.leave", "POST", party + "/leave", "Left the party.");
    services.write("party.askToJoin", "POST", party + "/requests/", "The host has been asked to let you in.");
    services.write("party.cancelRequest", "DELETE", party + "/requests/me", "Join request cancelled.");
    services.write("party.admit", "POST", party + "/requests/{userId}/admit", "Join request admitted.", hostOnly("admit join requests"));
    services.write("party.decline", "POST", party + "/requests/{userId}/decline", "Join request declined.", hostOnly("decline join requests"));
    services.write("party.invite", "PUT", party + "/invitations/{userId}", "Invitation sent.", hostOnly("invite people"));
    // Without the condition the server also removes a person who has joined meanwhile.
    services.write("party.withdrawInvitation", "DELETE", party + "/invitations/{userId}?unlessJoined=true", "Invitation withdrawn.",
                   hostOnly("withdraw invitations"));
    services.write("party.declineInvitation", "DELETE", "/api/party/sessions/invitations/{publicId}", "Invitation declined.");
    services.write("party.removeMember", "DELETE", party + "/members/{userId}", "Member removed.", [parties](Json &parameters) {
        return parties->mayRemove(partyOf(parameters), parameters["userId"].string());
    });
    services.write("party.transferHost", "POST", party + "/members/transfer-host", "Host role transferred.", [parties](Json &parameters) -> Refusal {
        std::string user = parameters["userId"].string();
        if (auto refusal = parties->mayMakeHost(partyOf(parameters), user)) return refusal;
        parameters.remove("userId");
        parameters.set("newHostUserId", std::move(user));
        return std::nullopt;
    }, [](Failure &failure) {
        explainPartyFailure(failure);
        // The refusal is about the other member here.
        if (failure.reason == "party_may_not_host") failure.message = "This member may not host parties. Choose another member.";
    });
    services.routes.read("party.people", {.path = "/api/party/people", .failure = "The search did not work. Try again."}, {
        .complete = [parties](Json &state, const Json &parameters) {
            const std::string partyId = partyOf(parameters);
            for (Json &person : state.member("rows").mutableItems()) {
                person.set("inParty", partyMember(parties->state(partyId), person["userId"].string()) != nullptr);
                person.set("invited", holdsOpenInvitation(parties->invitations(partyId), person["userId"]));
            }
        },
        .dependsOn = {&parties->changed},
        .refused = explainPartyFailure,
        .prepare = [](Json &parameters) -> Refusal {
            std::string search(trimmed(parameters["q"].string()));
            if (characterCount(search) < kShortestSearch) return failure("search_too_short", "Type at least 2 characters of a name.");
            parameters.set("q", std::move(search)).remove("publicId");
            return std::nullopt;
        },
    });
}

/** Operations on the timeline and the queue, which the server knows by a `requestId` when one arrives twice. */
void addTimelineOperations(Services &services)
{
    const std::shared_ptr<Parties> &parties = services.parties;
    const auto once = [&loop = services.loop](Check check) -> Check {
        return [&loop, check = std::move(check)](Json &parameters) -> Refusal {
            if (auto refusal = check(parameters)) return refusal;
            parameters.set("requestId", loop.uuid());
            return std::nullopt;
        };
    };
    const std::string party = "/api/party/sessions/{publicId}";
    const auto steer = [&](std::string name, const char *action, Check check) {
        services.write(std::move(name), "POST", party + "/commands", "", once([action, check = std::move(check)](Json &parameters) {
            parameters.set("action", action);
            return check(parameters);
        }));
    };
    const Check control = [parties](Json &parameters) { return parties->controlOnly(partyOf(parameters)); };
    steer("party.startItem", "start", control);
    steer("party.skipItem", "skip", control);
    steer("party.cancelCountdown", "cancel_countdown", control);
    steer("party.shareControl", "set_shared_control", [parties](Json &parameters) { return parties->hostOnly(partyOf(parameters), "change shared control"); });
    steer("party.waitForEveryone", "set_wait_for_everyone", [parties](Json &parameters) { return parties->hostOnly(partyOf(parameters), "change wait for everyone"); });

    services.write("party.stepOut", "POST", party + "/step-out", "Stepped out of the party.",
                   once([parties](Json &parameters) { return parties->mayStepOut(partyOf(parameters)); }));
    services.write("party.return", "POST", party + "/return", "Following the party again.",
                   once([parties](Json &parameters) { return parties->mayReturn(partyOf(parameters)); }));
    services.write("party.addItem", "POST", party + "/queue", "Added to the party.", once([](Json &parameters) -> Refusal {
        nameItem(parameters);
        return std::nullopt;
    }));
    services.write("party.moveItem", "POST", party + "/queue/{itemId}/move", "Queue reordered.",
                   once([parties](Json &parameters) { return parties->mayMove(partyOf(parameters), parameters["index"].integer(-1)); }));
    services.write("party.removeItem", "POST", party + "/queue/{itemId}/remove", "Removed from the queue.",
                   once([parties](Json &parameters) { return parties->hostOnly(partyOf(parameters), "remove queue items"); }));
}

void addRoomOperations(Services &services)
{
    const Check roomNamed = named("Enter a room name.");
    services.write("party.createRoom", "POST", "/api/party/rooms", "Room created.", [parties = services.parties, roomNamed](Json &parameters) -> Refusal {
        if (parties->account().guest) return failure("guest_account", hostingRefusal(parties->account(), {}));
        return roomNamed(parameters);
    });
    services.write("party.renameRoom", "PATCH", "/api/party/rooms/{publicId}", "Room renamed.", roomNamed);
    services.write("party.deleteRoom", "DELETE", "/api/party/rooms/{publicId}", "Room deleted.");
    services.write("party.forgetPerson", "DELETE", "/api/party/rooms/{publicId}/members/{userId}", "Person forgotten.");

    services.routes.write("party.saveRecap", "POST", "/api/party/sessions/{publicId}/recap/playlist", {
        .prepare = named("Enter a playlist name."),
        .accepted = [](Json &value, const Json &) { value.set("message", savedRecapMessage(value)); },
        .failure = kPartyFailure,
        .refused = [](Failure &failure) {
            explainPartyFailure(failure);
            if (failure.reason == "playlist_limit") failure.message = "You already own as many playlists as you may keep.";
        },
    });
    services.names.addAction("party.link", [&api = services.api](const NamedCall &call) -> NamedOutcome {
        Json parameters = call.parameters;
        const bool isRoom = parameters.contains("roomId");
        return filledPath(isRoom ? "/party/rooms/{roomId}" : "/party/{publicId}", parameters).transform([&](const std::string &path) {
            return NamedReply{.value = Json::object({{"address", api.server().origin() + path}})};
        });
    });
}

} // namespace

void addPartyNames(Registry &names, Loop &loop, SignedInAccount &session, LiveUpdates &live, PartyClient *followed)
{
    ApiClient &api = session.api();
    Services services{names, loop, api, live, NamedRoutes(names, loop, api, live), std::make_shared<Parties>(session, followed), followed};
    addReads(services, session);
    addSession(services);
    addAttendance(services);
    addCountdown(services);
    addChoices(services);
    addEntries(services);
    addMemberOperations(services);
    addTimelineOperations(services);
    addRoomOperations(services);
}

} // namespace baander::client
