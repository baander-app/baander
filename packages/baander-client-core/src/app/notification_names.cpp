#include "baander/client/app/notification_names.h"

#include "baander/client/app/named_changes.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/time.h"
#include "baander/client/base/url.h"
#include "baander/client/library/named_routes.h"
#include "baander/client/library/own_changes.h"
#include "baander/client/library/resource.h"

#include <algorithm>
#include <cstdint>
#include <memory>
#include <optional>
#include <set>
#include <string>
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
}

} // namespace baander::client
