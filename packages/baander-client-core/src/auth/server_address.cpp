#include "baander/client/auth/server_address.h"

#include "baander/client/base/json.h"
#include "baander/client/base/text.h"

#include <algorithm>
#include <charconv>
#include <cstdint>
#include <optional>
#include <vector>

namespace baander::client {

namespace {

constexpr std::string_view kEntry = "server.json";

bool isHostName(std::string_view host)
{
    if (host.starts_with('[')) return host.find_first_not_of("0123456789abcdef:.", 1) == host.size() - 1;
    if (host.ends_with('.')) host.remove_suffix(1);
    return std::ranges::all_of(split(host, '.'), [](std::string_view label) {
        return !label.empty() && !label.starts_with('-') && label.find_first_not_of("abcdefghijklmnopqrstuvwxyz0123456789-_") == label.npos;
    });
}

std::optional<std::uint32_t> ipv4Address(std::string_view text)
{
    const std::vector<std::string_view> parts = split(text, '.');
    if (parts.size() != 4) return std::nullopt;
    std::uint32_t address = 0;
    for (const std::string_view part : parts) {
        const auto byte = wholeNumber(part);
        // Some systems read a leading zero as octal.
        if (!byte || *byte > 255 || (part.size() > 1 && part.starts_with('0'))) return std::nullopt;
        address = address << 8 | static_cast<std::uint32_t>(*byte);
    }
    return address;
}

/** The eight groups of an address in any form of RFC 4291, section 2.2; empty for another text. */
std::vector<std::uint16_t> ipv6Groups(std::string_view text)
{
    std::vector<std::uint16_t> groups;
    const auto add = [&groups](std::string_view side) {
        if (side.empty()) return true;
        for (const std::string_view part : split(side, ':')) {
            if (const auto embedded = ipv4Address(part)) {
                groups.push_back(static_cast<std::uint16_t>(*embedded >> 16));
                groups.push_back(static_cast<std::uint16_t>(*embedded & 0xffff));
                continue;
            }
            std::uint16_t group = 0;
            const auto [end, error] = std::from_chars(part.data(), part.data() + part.size(), group, 16);
            if (error != std::errc() || end != part.data() + part.size()) return false;
            groups.push_back(group);
        }
        return true;
    };
    const std::size_t gap = text.find("::");
    if (!add(text.substr(0, gap))) return {};
    if (gap != text.npos) {
        const auto left = static_cast<std::ptrdiff_t>(groups.size());
        if (!add(text.substr(gap + 2)) || groups.size() > 7) return {};
        groups.insert(groups.begin() + left, 8 - groups.size(), 0);
    }
    return groups.size() == 8 ? groups : std::vector<std::uint16_t>();
}

/** 127.0.0.0/8 and the networks of RFC 1918. */
bool isLocalIpv4(std::uint32_t address)
{
    return address >> 24 == 127 || address >> 24 == 10 || address >> 20 == 0xac1 || address >> 16 == 0xc0a8;
}

} // namespace

std::expected<Url, std::string> serverAddress(std::string_view text)
{
    text = trimmed(text);
    if (text.empty()) return std::unexpected("Enter the server address.");
    const auto url = Url::parse(text);
    if (url && !url->isHttp()) return std::unexpected("The server address must use http or https.");
    const std::size_t slashes = text.find("//");
    if (slashes == text.npos || slashes + 2 == text.size() || text[slashes + 2] == '/') {
        return std::unexpected("The server address needs a host name.");
    }
    if (!url || !isHostName(url->host())) return std::unexpected("Enter a valid server address.");
    if (url->query() || url->fragment() || url->withoutUserInfo() != *url) {
        return std::unexpected("The server address cannot carry a query, fragment or credentials.");
    }
    if (!url->path().empty() && url->path() != "/") return std::unexpected("The server address cannot carry a path.");
    return url->withPath("");
}

bool isLocalHost(std::string_view host)
{
    constexpr std::string_view kMdns = ".local";
    if (host.size() > kMdns.size() && host.ends_with(kMdns)) return true;
    if (const auto address = ipv4Address(host)) return isLocalIpv4(*address);
    if (!host.starts_with('[') || !host.ends_with(']')) return false;
    const std::vector<std::uint16_t> groups = ipv6Groups(host.substr(1, host.size() - 2));
    if (groups.empty()) return false;
    const bool uniqueLocal = (groups[0] & 0xfe00) == 0xfc00;
    if (uniqueLocal || groups == std::vector<std::uint16_t>{0, 0, 0, 0, 0, 0, 0, 1}) return true;
    const bool mapped = groups[5] == 0xffff && std::all_of(groups.begin(), groups.begin() + 5, [](std::uint16_t group) { return group == 0; });
    return mapped && isLocalIpv4(static_cast<std::uint32_t>(groups[6]) << 16 | groups[7]);
}

bool isLocalAddress(std::string_view address)
{
    return isLocalHost(address.contains(':') ? '[' + std::string(address) + ']' : std::string(address));
}

AddressNotice addressNotice(const Url &address, bool leadsHere)
{
    if (isLocalHost(address.host()) || address.host() == "localhost") {
        return {"network", "This address works only in your home network. For use on the way, enter the server's public address or use a VPN."};
    }
    if (address.scheme() != "https") {
        return {"encryption", "The connection to this address is not encrypted, so others can read your password on its way. "
                              "Use an address that begins with https if the server has one."};
    }
    if (!leadsHere) return {};
    return {"network", "This address leads to your home network now. It works on the way only if it also leads to your server from outside."};
}

std::string savedSentence(const Url &address)
{
    return address.origin().empty() ? "Server address cleared." : "Server address saved.";
}

std::expected<Url, std::string> StoredServerAddress::load()
{
    const auto bytes = storage_.read(kEntry);
    if (!bytes) return std::unexpected(bytes.error());
    if (!*bytes) return Url();
    return serverAddress(Json::parse(**bytes).value_or(Json())["address"].string()).value_or(Url());
}

std::expected<Url, std::string> StoredServerAddress::save(std::string_view text)
{
    const bool none = trimmed(text).empty();
    auto address = none ? std::expected<Url, std::string>(Url()) : serverAddress(text);
    if (!address) return address;
    const Json entry = Json::object({{"version", 1}, {"address", address->text()}});
    const auto stored = none ? storage_.remove(kEntry) : storage_.write(kEntry, entry.dump());
    if (!stored) return std::unexpected("The server address could not be saved: " + stored.error());
    return address;
}

} // namespace baander::client
