#include "baander/client/auth/server_address.h"

#include "baander/client/base/json.h"
#include "baander/client/base/text.h"

#include <algorithm>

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
