#include "baander/client/app/notification_names.h"

#include "baander/client/app/named_changes.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/time.h"
#include "baander/client/base/url.h"
#include "baander/client/library/named_routes.h"
#include "baander/client/library/own_changes.h"
#include "baander/client/library/resource.h"

#include <algorithm>
#include <array>
#include <cstdint>
#include <iterator>
#include <list>
#include <memory>
#include <optional>
#include <ranges>
#include <set>
#include <string>
#include <string_view>
#include <utility>

namespace baander::client {

namespace {

/** One that arrives while the list is read moves the others into the next part, which then has some of them again. */
Json::Array eachOnce(const Json::Array &rows)
{
    Json::Array kept;
    std::set<std::string> seen;
    std::ranges::copy_if(rows, std::back_inserter(kept), [&seen](const Json &row) { return seen.insert(row["publicId"].string()).second; });
    return kept;
}

/** Shows the notifications as read at once; the server's list and number follow. */
OwnChanges::Show asRead(std::string only)
{
    return [only = std::move(only)](Resource &shown, const Json &) {
        const Json::Array rows = shown.state().rows;
        for (const Json &row : rows) {
            const std::string id = row["publicId"].string();
            if (only.empty() || id == only) shown.merge(Json::object({{"publicId", id}, {"isRead", true}}));
        }
        shown.refresh();
    };
}

std::string pathOf(const Json &given)
{
    return "/api/notifications/" + percentEncoded(given["publicId"].string());
}

/** What a message leads to. One about several new episodes leads to their show. */
void describeSubject(Json &notification)
{
    const std::string party = notification["party"].string();
    const std::string show = notification["podcast"]["show"].string();
    const std::string episode = notification["podcast"]["episode"].string();
    notification.set("openKind", !party.empty() ? "party" : !episode.empty() ? "podcastEpisode" : !show.empty() ? "podcastShow" : "");
    notification.set("openId", !party.empty() ? party : !episode.empty() ? episode : show);
}

ResourceRequest listRequest()
{
    return {.path = "/api/notifications/", .parts = Parts::Cursor, .size = 50, .families = {"notifications"}, .describeRow = describeSubject,
            .arrange = eachOnce, .failure = "Could not load notifications.", .moreFailure = "Could not load more notifications."};
}

/** One message about notifications that came together. */
Json messageAbout(const Json::Array &arrived)
{
    if (arrived.size() == 1) return Json::object({{"count", 1}, {"title", arrived.front()["title"]}, {"text", arrived.front()["body"]}});
    std::string titles;
    for (const Json &row : arrived) titles += (titles.empty() ? "" : "\n") + row["title"].string();
    const auto count = static_cast<std::int64_t>(arrived.size());
    return Json::object({{"count", count}, {"title", std::to_string(count) + " new notifications"}, {"text", titles}});
}

/** Watches for unread notifications that are not in the first answer. */
class Arrivals
{
public:
    Arrivals(Loop &loop, ApiClient &api, LiveUpdates &live, Registry::Report report) : list_(loop, api, live), report_(std::move(report))
    {
        scope_.connect(list_.changed, [this] { look(); });
        list_.setShown(true);
        list_.open(listRequest());
    }

private:
    void look()
    {
        const ResourceState &state = list_.state();
        if (state.loading || state.failure) return;
        Json::Array arrived;
        Seen seen;
        for (const Json &row : state.rows) {
            const std::string id = row["publicId"].string();
            const WallTime created = parseIsoTime(row["createdAt"].string()).value_or(WallTime());
            // A deletion moves an older one into the part that is read. The newest need not be the last to come.
            const bool older = seen_ && seen_->oldest && created <= *seen_->oldest;
            if (seen_ && !older && !seen_->ids.contains(id) && !row["isRead"].boolean()) arrived.push_back(row);
            if (!state.complete) seen.oldest = std::min(seen.oldest.value_or(created), created);
            seen.ids.insert(id);
        }
        seen_ = std::move(seen);
        // The receiver may end the watch, and this with it.
        if (!arrived.empty()) report_(NamedReply{.value = messageAbout(arrived)});
    }

    struct Seen
    {
        std::set<std::string> ids{};
        /** Of the part that is read. Empty when that is the whole list. */
        std::optional<WallTime> oldest{};
    };

    Resource list_;
    Registry::Report report_;
    /** Empty until the first answer. */
    std::optional<Seen> seen_;
    Scope scope_;
};

constexpr const char *kPreferences = "/api/notifications/preferences/";

struct Kind
{
    /** The server's category. */
    std::string_view name;
    const char *title;
    const char *about;
};

/** The kinds that a member chooses, in the order of the page. The server has others, which are not the member's to choose. */
constexpr auto kKinds = std::to_array<Kind>({
    {"podcasts", "New episodes", "Of the podcasts where you turned on “Tell me about new episodes”."},
    {"party", "Invitations", "When somebody invites you to a party or lets you in."},
    {"background_jobs", "Library scans", "When Bånder has finished reading a library."},
    {"security", "Security", "Changes to your password, passkeys and signed-in devices. They always appear in the app."},
});

struct Channel
{
    std::string_view name;
    const char *label;
};

constexpr auto kChannels = std::to_array<Channel>({{"in_app", "In the app"}, {"push", "Push"}, {"email", "Email"}});

std::string choiceId(std::string_view kind, std::string_view channel)
{
    return std::string(kind) + '.' + std::string(channel);
}

/** The server's row for each pair of a kind and a channel as one row for each kind, with the channels that do something for this member. */
Json::Array kindsOf(const Json::Array &choices)
{
    Json::Array kinds;
    for (const Kind &kind : kKinds) {
        Json::Array channels;
        for (const Channel &channel : kChannels) {
            const auto choice = std::ranges::find(choices, choiceId(kind.name, channel.name), [](const Json &row) { return row["publicId"].string(); });
            if (choice == choices.end() || !(*choice)["isOffered"].boolean()) continue;
            channels.push_back(Json::object({{"channel", std::string(channel.name)}, {"label", channel.label}, {"isOn", (*choice)["enabled"].boolean()}}));
        }
        if (channels.empty()) continue;
        kinds.push_back(Json::object({{"kind", std::string(kind.name)}, {"title", kind.title}, {"about", kind.about}, {"channels", std::move(channels)}}));
    }
    return kinds;
}

ResourceRequest kindsRequest()
{
    return {.path = kPreferences, .families = {"notifications"},
            // What merge() finds a row by.
            .describeRow = [](Json &row) { row.set("publicId", choiceId(row["category"].string(), row["channel"].string())); },
            .arrange = kindsOf, .failure = "Could not load the kinds of notifications."};
}

/** The choices of kinds on their way to the server. Every watch shows them as made, and a refused one no longer. */
class KindChoices
{
public:
    KindChoices(Loop &loop, ApiClient &api) : changes_(loop, api) {}

    void follow(Resource &resource, Scope &scope) { changes_.follow(resource, scope); }

    void set(const std::string &kind, const std::string &channel, bool isOn, OwnChanges::Report report)
    {
        const Json body = Json::object({{"preferences", Json::array({Json::object({{"category", kind}, {"channel", channel}, {"enabled", isOn}})})}});
        const auto choice = made_.insert(made_.end(), {.id = choiceId(kind, channel), .isOn = isOn});
        ++underway_;
        changes_.send(jsonRequest("PUT", kPreferences, body), "Could not change this choice. Try again.",
                      [this, choice, report = std::move(report)](std::expected<Json, Failure> outcome) {
            if (!outcome) made_.erase(choice);
            // A saved one stays until the resources have it, which is when none is underway.
            if (--underway_ == 0) made_.clear();
            changed();
            report(std::move(outcome));
        }, [saved = *choice](Resource &shown, const Json &) { shown.merge(Json::object({{"publicId", saved.id}, {"enabled", saved.isOn}})); });
        changed();
    }

    /** Puts them into the rows of a ResourceState. */
    void show(Json &state) const
    {
        bool offersPush = false;
        for (Json &kind : state.member("rows").mutableItems()) {
            for (Json &channel : kind.member("channels").mutableItems()) {
                const std::string name = channel["channel"].string();
                offersPush |= name == "push";
                const auto last = std::ranges::find(made_ | std::views::reverse, choiceId(kind["kind"].string(), name), &Choice::id);
                if (last != made_.rend()) channel.set("isOn", last->isOn);
            }
        }
        state.set("value", Json::object({{"pushNote", offersPush ? "Push notifications come to the browsers in which you turned them on." : ""}}));
    }

    Signal<> changed;

private:
    struct Choice
    {
        std::string id;
        bool isOn;
    };

    OwnChanges changes_;
    /** In the order they were made. */
    std::list<Choice> made_;
    int underway_ = 0;
};

void addKinds(Registry &names, NamedRoutes &routes, Loop &loop, ApiClient &api)
{
    const auto choices = std::make_shared<KindChoices>(loop, api);
    routes.read("notifications.kinds", kindsRequest(), {
        .follow = [choices](const Json &, Resource &resource, Scope &scope) { choices->follow(resource, scope); },
        .complete = [choices](Json &state, const Json &) { choices->show(state); },
        .dependsOn = {&choices->changed},
    });
    addChange(names, "notifications.setKind", {"kind", "channel", "isOn"}, [choices](const Json &given, OwnChanges::Report report) {
        choices->set(given["kind"].string(), given["channel"].string(), given["isOn"].boolean(), std::move(report));
    });
}

} // namespace

void addNotificationNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    const auto changes = std::make_shared<OwnChanges>(loop, api);
    const ReadRules rules{.follow = [changes](const Json &, Resource &resource, Scope &scope) { changes->follow(resource, scope); }};
    NamedRoutes routes(names, loop, api, live);
    routes.read("notifications.list", listRequest(), rules);
    routes.read("notifications.unreadCount", [](Json &) -> ResourceRequest {
        return {.path = "/api/notifications/unread-count", .families = {"notifications"},
                .describeValue = [](Json &unread) { unread.set("count", std::max<std::int64_t>(0, unread["count"].integer())); }};
    }, rules);
    // It hears no commands: what has come is told of because its screen is hidden.
    names.addState("notifications.arrived", [&loop, &api, &live](const NamedCall &, Registry::Report report) {
        auto arrivals = std::make_shared<Arrivals>(loop, api, live, std::move(report));
        return Connection([arrivals]() mutable { arrivals.reset(); });
    });

    addChange(names, "notifications.markRead", {"publicId"}, [changes](const Json &given, OwnChanges::Report report) {
        changes->send(jsonRequest("PATCH", pathOf(given) + "/read", Json::object()), "Could not mark notification as read. Try again.",
                      std::move(report), asRead(given["publicId"].string()));
    });
    addChange(names, "notifications.markAllRead", {}, [changes](const Json &, OwnChanges::Report report) {
        changes->send(jsonRequest("PATCH", "/api/notifications/read-all", Json::object()), "Could not mark notifications as read. Try again.",
                      std::move(report), asRead({}));
    });
    addChange(names, "notifications.delete", {"publicId"}, [changes](const Json &given, OwnChanges::Report report) {
        ApiRequest request;
        request.method = "DELETE";
        request.path = pathOf(given);
        changes->send(std::move(request), "Could not delete the notification.", std::move(report));
    });
    addKinds(names, routes, loop, api);
}

} // namespace baander::client
