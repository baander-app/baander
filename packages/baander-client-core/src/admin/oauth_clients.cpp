#include "baander/client/admin/oauth_clients.h"

#include "baander/client/base/encoding.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"

#include <algorithm>
#include <initializer_list>
#include <set>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

constexpr std::size_t kMostAddresses = 10;
constexpr std::size_t kLongestAddress = 2000;
constexpr std::size_t kMostKeys = 10;
constexpr std::size_t kLargestKeySet = 65536;
/** 4096 bits. */
constexpr std::size_t kLongestModulus = 512;
/** 65537, the only one that the server verifies with. */
constexpr std::string_view kPublicExponent("\x01\x00\x01", 3);

std::unexpected<Failure> refused(const char *reason, std::string message)
{
    Failure refusal = failure(reason, std::move(message));
    refusal.reason = reason;
    return std::unexpected(std::move(refusal));
}

bool hasSpaceOrControl(std::string_view text)
{
    return std::ranges::any_of(text, [](char c) { return static_cast<unsigned char>(c) <= 0x20 || c == 0x7F; });
}

/** At most this many bytes, without a part of a character. */
std::string beginning(std::string_view text, std::size_t length)
{
    while (length > 0 && length < text.size() && (static_cast<unsigned char>(text[length]) & 0xC0) == 0x80) --length;
    return std::string(text.substr(0, length));
}

/** Empty for an address that the server accepts. */
std::string redirectProblem(const std::string &address)
{
    if (address.size() > kLongestAddress) return "Use at most 2000 characters: " + beginning(address, 40) + "…";
    if (address.contains('#')) return "Remove the fragment: " + address;
    if (hasSpaceOrControl(address)) return "The redirect URI \"" + address + "\" is not valid.";
    // A browser ends the host at a backslash, so the parser below would see another host.
    if (address.contains('\\')) return "The redirect URI \"" + address + "\" must be absolute, without a backslash, credentials or a fragment.";
    const auto url = Url::parse(address);
    if (!url || !url->isAbsolute() || (url->isHttp() && url->host().empty())) return "Not an absolute URI: " + address;
    if (url->withoutUserInfo() != *url) return "Remove the credentials: " + address;
    if (url->scheme() == "https") return {};
    if (url->scheme() == "http") {
        const bool loopback = url->host() == "localhost" || url->host() == "127.0.0.1" || url->host() == "[::1]";
        return loopback ? std::string() : "Use https, or http only on a loopback host: " + address;
    }
    if (url->scheme().contains('.')) return {};
    return "Use https, or a private-use scheme in reverse domain form such as app.baander.tv: " + address;
}

/** A name with dots that DNS can hold, and no IP address. */
bool isPublicName(std::string_view host)
{
    const auto labels = split(host, '.');
    const auto isNumber = [](std::string_view label) { return label.find_first_not_of("0123456789") == label.npos; };
    return host.size() <= 253 && labels.size() > 1 && !(labels.size() == 4 && std::ranges::all_of(labels, isNumber))
        && std::ranges::all_of(labels, [](std::string_view label) {
               return !label.empty() && label.size() <= 63 && !label.starts_with('-') && !label.ends_with('-')
                   && label.find_first_not_of("abcdefghijklmnopqrstuvwxyz0123456789-") == label.npos;
           });
}

std::string keyAddressProblem(const std::string &address)
{
    if (!lowered(address).starts_with("https://")) return "Use an https URL on the default port: " + address;
    const auto url = Url::parse(address);
    if (!url) return "Not an absolute URL: " + address;
    if (url->withoutUserInfo() != *url) return "Remove the credentials: " + address;
    if (url->port()) return "Use an https URL on the default port: " + address;
    if (address.contains('#') || address.contains('\\') || hasSpaceOrControl(address) || !isPublicName(url->host())) {
        return "The jwks_uri \"" + address + "\" must be an https URI on port 443 naming a dotted DNS host, without credentials or fragment.";
    }
    return {};
}

/** The bytes of a number in a key, without leading zeros. As on the server, characters that are no base64 are skipped. */
std::string unsignedInteger(const Json &member)
{
    std::string digits;
    for (const char c : member.string()) {
        const bool isDigit = (c >= 'A' && c <= 'Z') || (c >= 'a' && c <= 'z') || (c >= '0' && c <= '9') || c == '-' || c == '_';
        if (c == '+') digits += '-';
        else if (c == '/') digits += '_';
        else if (isDigit) digits += c;
    }
    if (digits.size() % 4 == 1) digits.pop_back();
    const std::string bytes = base64UrlDecode(digits).value_or("");
    return bytes.substr(std::min(bytes.find_first_not_of('\0'), bytes.size()));
}

std::string keyProblem(const Json &key)
{
    const std::string type = key["kty"].string();
    if (type.empty()) return "Every key in a JWK Set needs a \"kty\" member.";
    if (type == "oct") return "A client key must be asymmetric; \"oct\" keys are not accepted.";
    const auto isSecret = [&key](const char *member) { return key.contains(member); };
    if (std::ranges::any_of(std::initializer_list<const char *>{"d", "p", "q", "dp", "dq", "qi", "oth", "k"}, isSecret)) {
        return "A client key must be public; the JWK Set holds private key material.";
    }
    if (type == "OKP" && key["crv"].string() != "Ed25519") return "An OKP client key must name the Ed25519 curve.";
    if (type == "RSA" && unsignedInteger(key["n"]).size() > kLongestModulus) return "An RSA client key may have a modulus of at most 4096 bits.";
    if (type == "RSA" && unsignedInteger(key["e"]) != kPublicExponent) return "An RSA client key must use the public exponent 65537.";
    return {};
}

/** The checks of the server in its order, so that a set with several faults gives the same reason. */
std::string keySetProblem(const Json &set)
{
    const Json::Array &keys = set["keys"].items();
    if (!set["keys"].isArray() || keys.empty()) return "The key set must be a JSON object with a \"keys\" list.";
    if (keys.size() > kMostKeys) return "A JWK Set may hold at most 10 keys.";
    if (set.dump().size() > kLargestKeySet) return "A JWK Set may be at most 65536 bytes.";
    for (const Json &key : keys) {
        if (std::string problem = keyProblem(key); !problem.empty()) return problem;
    }
    std::set<std::string> ids;
    for (const Json &key : keys) ids.insert(key["kid"].string());
    if (keys.size() > 1 && (ids.size() < keys.size() || ids.contains(""))) return "Each key in a JWK Set of several keys needs its own \"kid\".";
    for (const Json &key : keys) {
        const std::string type = key["kty"].string();
        if (type != "EC" && type != "OKP" && type != "RSA") return "A client key must be of type EC, OKP or RSA; \"" + type + "\" keys are not accepted.";
    }
    return {};
}

std::string typeLabel(const std::string &type)
{
    if (type == "device") return "Device";
    if (type == "public") return "Public";
    if (type == "confidential") return "Confidential";
    return type == "first_party" ? "First party" : type;
}

std::string authMethodLabel(const std::string &method)
{
    if (method == "client_secret_post") return "Client secret";
    if (method == "private_key_jwt") return "Signing keys";
    return method == "none" ? "None" : method;
}

} // namespace

std::expected<Json, Failure> clientKeys(const Json &form)
{
    if (!form["jwks"].isNull()) {
        const Json set = Json::parse(form["jwks"].string()).value_or(Json());
        std::string problem = keySetProblem(set);
        if (!problem.empty()) return refused("invalid_keys", std::move(problem));
        return Json::object({{"jwks", set}});
    }
    const std::string address(trimmed(form["jwksUri"].string()));
    std::string problem = address.empty() ? "Enter the URL where the client publishes its keys." : keyAddressProblem(address);
    if (!problem.empty()) return refused("invalid_keys", std::move(problem));
    return Json::object({{"jwksUri", address}});
}

std::expected<Json, Failure> clientRegistration(const Json &form)
{
    constexpr const char *kReason = "invalid_registration";
    const std::string name(trimmed(form["name"].string()));
    const std::string type = form["type"].string();
    if (name.empty()) return refused(kReason, "Enter a client name.");
    Json registration = Json::object({{"name", name}, {"type", type}});
    if (type == "device") return registration;

    Json addresses = Json::array();
    const std::string entered = form["redirectUris"].string();
    for (const std::string_view line : split(entered, '\n')) {
        if (!trimmed(line).empty()) addresses.append(trimmed(line));
    }
    if (addresses.empty()) return refused(kReason, "Add at least one redirect URI.");
    if (addresses.size() > kMostAddresses) return refused(kReason, "Use at most 10 redirect URIs.");
    for (const Json &address : addresses.items()) {
        std::string problem = redirectProblem(address.string());
        if (!problem.empty()) return refused(kReason, std::move(problem));
    }
    registration.set("redirectUris", std::move(addresses));

    if (type == "confidential" && form["authMethod"].string() == "private_key_jwt") {
        const auto keys = clientKeys(form);
        if (!keys) return refused(kReason, keys.error().message);
        registration.set("authMethod", "private_key_jwt");
        for (const auto &[member, value] : keys->members()) registration.set(member, value);
    }
    return registration;
}

void describeOAuthClient(Json &client)
{
    const std::string type = client["type"].string();
    const std::string method = client["authMethod"].string();
    const bool active = !client["revoked"].boolean();
    client.set("typeLabel", typeLabel(type));
    client.set("authMethodLabel", authMethodLabel(method));
    client.set("canRotateSecret", active && method == "client_secret_post");
    client.set("canReplaceKeys", active && method == "private_key_jwt");
    client.set("canRevoke", active && type != "first_party");
}

} // namespace baander::client
