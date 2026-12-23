#include "baander/client/app/notification_names.h"

#include "baander/client/app/named_changes.h"
#include "baander/client/base/url.h"
#include "baander/client/library/named_routes.h"
#include "baander/client/library/own_changes.h"

#include <algorithm>
#include <memory>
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

} // namespace

void addNotificationNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    const auto changes = std::make_shared<OwnChanges>(loop, api);
    const ReadRules rules{.follow = [changes](const Json &, Resource &resource, Scope &scope) { changes->follow(resource, scope); }};
    NamedRoutes routes(names, loop, api, live);
    routes.read("notifications.list", [](Json &) -> ResourceRequest {
        return {.path = "/api/notifications/", .parts = Parts::Cursor, .size = 50, .families = {"notifications"}, .arrange = eachOnce,
                .failure = "Could not load notifications.", .moreFailure = "Could not load more notifications."};
    }, rules);
    routes.read("notifications.unreadCount", [](Json &) -> ResourceRequest {
        return {.path = "/api/notifications/unread-count", .families = {"notifications"},
                .describeValue = [](Json &unread) { unread.set("count", std::max<std::int64_t>(0, unread["count"].integer())); }};
    }, rules);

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
