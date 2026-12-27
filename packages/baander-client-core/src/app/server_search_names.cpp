#include "baander/client/app/server_search_names.h"

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/auth/server_address.h"
#include "baander/client/live/server_announcements.h"

#include <algorithm>
#include <memory>
#include <optional>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

Json serversOf(const ServerAnnouncements &nearby)
{
    Json servers = Json::array();
    for (const AnnouncedServer &server : nearby.servers()) {
        servers.append(Json::object({
            {"name", server.name},
            {"url", server.url},
            {"version", server.version},
            {"address", server.sender},
            {"encrypted", server.isEncrypted()},
        }));
    }
    return Json::object({{"servers", std::move(servers)}});
}

/** `resolved` has the addresses that the app has found for the name, because only it can ask for them. */
bool isInLocalNetwork(const Url &address, const Json &resolved)
{
    return isLocalHost(address.host()) || address.host() == "localhost"
        || std::ranges::any_of(resolved.items(), [](const Json &found) { return isLocalAddress(found.string()); });
}

Json checkedAddress(const Url &address, const Json &resolved, const ServerAnnouncements &nearby)
{
    const std::vector<AnnouncedServer> servers = nearby.servers();
    const auto announced = std::ranges::find(servers, address.origin(), &AnnouncedServer::url);
    const bool localNetwork = isInLocalNetwork(address, resolved);
    const AddressNotice notice = addressNotice(address, localNetwork);
    return Json::object({
        {"address", address.origin()},
        {"name", announced == servers.end() ? std::string() : announced->name},
        {"localNetwork", localNetwork},
        {"encrypted", address.scheme() == "https"},
        {"notice", notice.text},
        {"noticeAbout", notice.about},
    });
}

} // namespace

void addServerSearchNames(Registry &names, Loop &loop, Http &http)
{
    const auto nearby = std::make_shared<ServerAnnouncements>(loop);
    names.addState("servers.nearby", loop, [nearby] { return serversOf(*nearby); }, nearby->changed);
    names.addAction("servers.receive", [nearby](const NamedCall &call) {
        nearby->receive(call.body, call.parameters["sender"].string());
        return NamedReply{};
    });
    names.addOperation("server.check", [nearby, &loop, &http](const NamedCall &call, Registry::Report report) {
        const auto address = serverAddress(call.parameters["address"].string());
        if (!address) {
            report(std::unexpected(failure("server_address", address.error())));
            return Connection();
        }
        // It knows no account, so there is nothing that it could show the server.
        auto api = std::make_shared<ApiClient>(loop, http);
        api->setServer(*address);
        api->checkServer([nearby, address = *address, resolved = call.parameters["resolved"], report = std::move(report)](const std::optional<Failure> &problem) {
            if (problem) report(std::unexpected(*problem));
            else report(NamedReply{.value = checkedAddress(address, resolved, *nearby)});
        });
        return Connection([api]() mutable { api.reset(); });
    });
}

} // namespace baander::client
