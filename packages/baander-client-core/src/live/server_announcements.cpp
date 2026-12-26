#include "baander/client/live/server_announcements.h"

#include "baander/client/auth/server_address.h"
#include "baander/client/base/json.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

constexpr std::size_t kLongestText = 256;

/** The origin of an announced address, or nothing when it may not be offered. */
std::string announcedOrigin(std::string_view announced)
{
    const auto url = Url::parse(announced);
    if (!url || (url->scheme() != "https" && !(url->scheme() == "http" && isLocalHost(url->host())))) return {};
    const auto address = serverAddress(url->origin());
    return address ? address->origin() : std::string();
}

} // namespace

ServerAnnouncements::ServerAnnouncements(Loop &loop, milliseconds expiry)
    : loop_(loop), expiry_(expiry), timer_(loop, [this] { expire(); })
{
}

void ServerAnnouncements::receive(std::string_view datagram, std::string sender)
{
    const Json answer = Json::parse(datagram).value_or(Json());
    for (const char *field : {"name", "url", "version", "api_version", "timestamp"}) {
        if (!answer[field].isString() || characterCount(answer[field].string()) > kLongestText) return;
    }
    AnnouncedServer server{
        .name = answer["name"].string(),
        .url = announcedOrigin(answer["url"].string()),
        .version = answer["version"].string(),
        .sender = std::move(sender),
    };
    if (server.url.empty()) return;

    if (!timer_.isActive()) timer_.start(expiry_);
    const auto known = std::ranges::find_if(entries_, [&](const Entry &entry) { return entry.server.url == server.url; });
    if (known != entries_.end()) {
        known->heardAt = loop_.now();
        if (std::exchange(known->server, server) != server) changed();
        return;
    }
    if (entries_.size() >= kMaximum) entries_.erase(std::ranges::min_element(entries_, {}, &Entry::heardAt));
    entries_.push_back({.server = std::move(server), .heardAt = loop_.now()});
    changed();
}

void ServerAnnouncements::clear()
{
    timer_.stop();
    if (!std::exchange(entries_, {}).empty()) changed();
}

std::vector<AnnouncedServer> ServerAnnouncements::servers() const
{
    std::vector<AnnouncedServer> servers;
    servers.reserve(entries_.size());
    for (const Entry &entry : entries_) servers.push_back(entry.server);
    return servers;
}

void ServerAnnouncements::expire()
{
    const MonotonicTime latest = loop_.now() - expiry_;
    const bool left = std::erase_if(entries_, [latest](const Entry &entry) { return entry.heardAt <= latest; }) > 0;
    if (!entries_.empty()) timer_.start(std::ranges::min(entries_, {}, &Entry::heardAt).heardAt - latest);
    if (left) changed();
}

} // namespace baander::client
