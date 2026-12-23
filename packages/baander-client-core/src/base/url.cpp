#include "baander/client/base/url.h"

#include "baander/client/base/text.h"

#include <charconv>
#include <cstdint>
#include <vector>

namespace baander::client {

namespace {

constexpr std::string_view kHex = "0123456789ABCDEF";

constexpr bool isAlpha(char c)
{
    return (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z');
}

constexpr bool isDigit(char c)
{
    return c >= '0' && c <= '9';
}

constexpr bool isUnreserved(char c)
{
    return isAlpha(c) || isDigit(c) || c == '-' || c == '.' || c == '_' || c == '~';
}

void appendEncoded(std::string &out, char c)
{
    out += '%';
    out += kHex[static_cast<std::uint8_t>(c) >> 4];
    out += kHex[static_cast<std::uint8_t>(c) & 0xF];
}

int hexValue(char c)
{
    if (isDigit(c)) return c - '0';
    if (c >= 'a' && c <= 'f') return c - 'a' + 10;
    if (c >= 'A' && c <= 'F') return c - 'A' + 10;
    return -1;
}

bool isEscape(std::string_view text, std::size_t index)
{
    return index + 2 < text.size() && hexValue(text[index + 1]) >= 0 && hexValue(text[index + 2]) >= 0;
}

/** Encodes what an address may not hold and keeps delimiters and escapes. */
std::string sanitized(std::string_view text)
{
    constexpr std::string_view kDelimiters = ":/?#[]@!$&'()*+,;=";
    std::string out;
    out.reserve(text.size());
    for (std::size_t i = 0; i < text.size(); ++i) {
        const char c = text[i];
        if (isUnreserved(c) || kDelimiters.contains(c) || (c == '%' && isEscape(text, i))) {
            out += c;
        } else {
            appendEncoded(out, c);
        }
    }
    return out;
}

std::optional<int> defaultPort(std::string_view scheme)
{
    if (scheme == "http" || scheme == "ws") return 80;
    if (scheme == "https" || scheme == "wss") return 443;
    return std::nullopt;
}

/** The length of the scheme before the first colon, 0 when the text has none. */
std::size_t schemeLength(std::string_view text)
{
    if (text.empty() || !isAlpha(text.front())) return 0;
    const std::size_t end = text.find_first_not_of("abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789+-.");
    return end != std::string_view::npos && text[end] == ':' ? end : 0;
}

/** RFC 3986, section 5.2.4. */
std::string withoutDotSegments(std::string_view path)
{
    std::vector<std::string_view> kept;
    const bool rooted = path.starts_with('/');
    std::vector<std::string_view> parts = split(rooted ? path.substr(1) : path, '/');
    for (std::size_t i = 0; i < parts.size(); ++i) {
        const bool last = i + 1 == parts.size();
        if (parts[i] == "." || parts[i] == "..") {
            if (parts[i] == ".." && !kept.empty()) kept.pop_back();
            if (last) kept.emplace_back();
        } else {
            kept.push_back(parts[i]);
        }
    }
    std::string out = rooted ? "/" : "";
    for (std::size_t i = 0; i < kept.size(); ++i) {
        if (i > 0) out += '/';
        out += kept[i];
    }
    return out;
}

} // namespace

std::string percentEncoded(std::string_view text)
{
    std::string out;
    out.reserve(text.size());
    for (const char c : text) {
        if (isUnreserved(c)) {
            out += c;
        } else {
            appendEncoded(out, c);
        }
    }
    return out;
}

std::string percentDecoded(std::string_view text)
{
    std::string out;
    out.reserve(text.size());
    for (std::size_t i = 0; i < text.size(); ++i) {
        if (text[i] == '%' && isEscape(text, i)) {
            out += static_cast<char>(hexValue(text[i + 1]) * 16 + hexValue(text[i + 2]));
            i += 2;
        } else {
            out += text[i];
        }
    }
    return out;
}

Query::Query(std::initializer_list<std::pair<std::string_view, std::string_view>> parameters)
{
    for (const auto &[name, value] : parameters) add(name, value);
}

Query &Query::add(std::string_view name, std::string_view value)
{
    if (!text_.empty()) text_ += '&';
    text_ += percentEncoded(name) + '=' + percentEncoded(value);
    return *this;
}

Query &Query::addPresent(std::string_view name, std::string_view value)
{
    return value.empty() ? *this : add(name, value);
}

std::string Query::appendedTo(std::string_view path) const
{
    std::string out(path);
    if (empty()) return out;
    out += path.contains('?') ? '&' : '?';
    return out + text_;
}

std::optional<Url> Url::parse(std::string_view text)
{
    Url url;
    text = trimmed(text);
    if (const std::size_t hash = text.find('#'); hash != std::string_view::npos) {
        url.fragment_ = sanitized(text.substr(hash + 1));
        text = text.substr(0, hash);
    }
    if (const std::size_t mark = text.find('?'); mark != std::string_view::npos) {
        url.query_ = sanitized(text.substr(mark + 1));
        text = text.substr(0, mark);
    }
    if (const std::size_t length = schemeLength(text); length > 0) {
        url.scheme_ = lowered(text.substr(0, length));
        text.remove_prefix(length + 1);
    }
    if (text.starts_with("//")) {
        text.remove_prefix(2);
        std::string_view authority = text.substr(0, text.find('/'));
        text.remove_prefix(authority.size());
        url.hasAuthority_ = true;
        if (const std::size_t at = authority.rfind('@'); at != std::string_view::npos) {
            url.userInfo_ = sanitized(authority.substr(0, at));
            authority.remove_prefix(at + 1);
        }
        const std::size_t closing = authority.find(']');
        if (authority.starts_with('[') != (closing != std::string_view::npos)) return std::nullopt;
        const std::size_t colon = authority.find(':', closing == std::string_view::npos ? 0 : closing);
        const std::string_view port = colon == std::string_view::npos ? std::string_view() : authority.substr(colon + 1);
        url.host_ = lowered(sanitized(authority.substr(0, colon)));
        if (closing != std::string_view::npos && closing + 1 != url.host_.size()) return std::nullopt;
        if (!port.empty()) {
            int value = 0;
            const auto [end, error] = std::from_chars(port.data(), port.data() + port.size(), value);
            if (error != std::errc() || end != port.data() + port.size() || value < 0 || value > 65535) return std::nullopt;
            if (defaultPort(url.scheme_) != value) url.port_ = value;
        }
        if (url.host_.empty() && url.isHttp()) return std::nullopt;
    }
    url.path_ = sanitized(text);
    return url;
}

std::string Url::origin() const
{
    if (host_.empty()) return {};
    std::string out = scheme_ + "://" + host_;
    if (port_) out += ':' + std::to_string(*port_);
    return out;
}

Url Url::resolved(const Url &reference) const
{
    Url target = reference;
    if (!reference.scheme_.empty()) {
        target.path_ = withoutDotSegments(target.path_);
        return target;
    }
    target.scheme_ = scheme_;
    if (reference.hasAuthority_) {
        target.path_ = withoutDotSegments(target.path_);
        return target;
    }
    target.userInfo_ = userInfo_;
    target.host_ = host_;
    target.hasAuthority_ = hasAuthority_;
    target.port_ = port_;
    if (reference.path_.empty()) {
        target.path_ = path_;
        if (!reference.query_) target.query_ = query_;
    } else if (reference.path_.starts_with('/')) {
        target.path_ = withoutDotSegments(reference.path_);
    } else {
        const std::size_t slash = path_.rfind('/');
        const std::string folder = slash != std::string::npos ? path_.substr(0, slash + 1) : hasAuthority_ ? "/" : "";
        target.path_ = withoutDotSegments(folder + reference.path_);
    }
    return target;
}

Url Url::withPath(std::string path) const
{
    Url url = *this;
    url.path_ = sanitized(path);
    return url;
}

Url Url::withQuery(const Query &query) const
{
    Url url = *this;
    url.query_ = query.empty() ? std::nullopt : std::optional(query.text());
    return url;
}

Url Url::withoutQueryAndFragment() const
{
    Url url = *this;
    url.query_.reset();
    url.fragment_.reset();
    return url;
}

Url Url::withoutUserInfo() const
{
    Url url = *this;
    url.userInfo_.reset();
    return url;
}

Url Url::withScheme(std::string scheme) const
{
    Url url = *this;
    url.scheme_ = std::move(scheme);
    if (url.port_ && defaultPort(url.scheme_) == url.port_) url.port_.reset();
    return url;
}

std::string Url::text() const
{
    std::string out;
    if (!scheme_.empty()) out += scheme_ + ':';
    if (hasAuthority_) {
        out += "//";
        if (userInfo_) out += *userInfo_ + '@';
        out += host_;
        if (port_) out += ':' + std::to_string(*port_);
    }
    out += path_;
    if (query_) out += '?' + *query_;
    if (fragment_) out += '#' + *fragment_;
    return out;
}

bool isWebAddress(std::string_view text)
{
    const auto address = Url::parse(text);
    return address && address->isHttp() && !address->host().empty();
}

} // namespace baander::client
