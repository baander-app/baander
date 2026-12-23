#pragma once

#include <initializer_list>
#include <optional>
#include <string>
#include <string_view>
#include <utility>

namespace baander::client {

/** Everything but the unreserved characters of RFC 3986 becomes %XX, `/` included. */
std::string percentEncoded(std::string_view text);
std::string percentDecoded(std::string_view text);

/** The parameters of a query, in the order they were added. */
class Query
{
public:
    Query() = default;
    Query(std::initializer_list<std::pair<std::string_view, std::string_view>> parameters);

    Query &add(std::string_view name, std::string_view value);
    /** Leaves out an empty value. */
    Query &addPresent(std::string_view name, std::string_view value);

    bool empty() const { return text_.empty(); }
    /** Without the question mark. */
    const std::string &text() const { return text_; }
    /** The path with this query, or the path alone when there are no parameters. */
    std::string appendedTo(std::string_view path) const;

private:
    std::string text_;
};

/**
 * An address of RFC 3986, split at its delimiters. The scheme and the host are lower case and the
 * port of the scheme is left out; everything else stays as it was written, except that a character
 * no address may hold is percent encoded.
 */
class Url
{
public:
    Url() = default;
    /** Nothing for a broken port, an unclosed IPv6 host or an HTTP address without a host. */
    static std::optional<Url> parse(std::string_view text);

    const std::string &scheme() const { return scheme_; }
    /** An IPv6 host keeps its brackets. */
    const std::string &host() const { return host_; }
    std::optional<int> port() const { return port_; }
    const std::string &path() const { return path_; }
    const std::optional<std::string> &query() const { return query_; }
    const std::optional<std::string> &fragment() const { return fragment_; }

    bool isAbsolute() const { return !scheme_.empty(); }
    bool isHttp() const { return scheme_ == "http" || scheme_ == "https"; }
    /** Scheme, host and port as one text, empty without a host. */
    std::string origin() const;

    /** The address a reference in a document at this address means (RFC 3986, section 5.2). */
    Url resolved(const Url &reference) const;
    Url withPath(std::string path) const;
    Url withQuery(const Query &query) const;
    Url withoutQueryAndFragment() const;
    Url withoutUserInfo() const;
    Url withScheme(std::string scheme) const;

    std::string text() const;

    friend bool operator==(const Url &, const Url &) = default;

private:
    std::string scheme_;
    std::optional<std::string> userInfo_;
    std::string host_;
    bool hasAuthority_ = false;
    std::optional<int> port_;
    std::string path_;
    std::optional<std::string> query_;
    std::optional<std::string> fragment_;
};

/** Whether this is a whole address on the web. A player opens other ones too, a path or a file of the device among them. */
bool isWebAddress(std::string_view text);

} // namespace baander::client
