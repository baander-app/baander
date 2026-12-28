#pragma once

#include "baander/client/base/text.h"
#include "baander/client/base/time.h"
#include "baander/client/base/url.h"

#include <cstddef>
#include <functional>
#include <memory>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace baander::client {

using HttpHeaders = std::vector<std::pair<std::string, std::string>>;

/** The first header of this name in any case, empty when there is none. */
inline std::string_view headerValue(const HttpHeaders &headers, std::string_view name)
{
    for (const auto &[key, value] : headers) {
        if (equalsIgnoringCase(key, name)) return value;
    }
    return {};
}

/**
 * A place of the app's that takes a body as it arrives, such as a file or a player's buffer. The core
 * only passes it on: the app knows what it is, and its bytes never come through the core. A place that
 * is slower than the server holds the server back: the app reads at most one block ahead of it.
 */
class HttpSink
{
public:
    virtual ~HttpSink() = default;
};

/** Far above every answer of the server that is kept in memory. */
inline constexpr std::size_t kMaximumBody = 64 * 1024 * 1024;

struct HttpRequest
{
    std::string method = "GET";
    Url url;
    HttpHeaders headers;
    std::string body;
    /** Without it a 3xx answer is delivered like any other. */
    bool followRedirects = false;
    /** Fails the request when nothing is transferred for this long; 0 waits as long as the system does. */
    milliseconds inactivityTimeout{0};
    /** Fails the request when more bytes than this are kept in memory; 0 for no limit. */
    std::size_t maximumBody = kMaximumBody;
    std::shared_ptr<HttpSink> sink;
};

struct HttpHead
{
    int status = 0;
    HttpHeaders headers;
};

enum class HttpError {
    None,
    /** No answer: no network, no such host, nobody listening, a certificate that is not trusted. */
    Unreachable,
    TimedOut,
    /** The connection ended inside the answer. */
    Interrupted,
    TooLarge,
    /** The answer breaks its protocol. */
    Invalid,
    /** The sink did not take the body, as a file on a full disk. */
    NotStored,
};

struct HttpResult
{
    HttpError error = HttpError::None;
    /** The system's words for the error. */
    std::string detail;
    /** Empty when a sink took it. */
    std::string body;
};

struct HttpHandlers
{
    /** Once, when the server has answered, before any byte of the body is delivered. */
    std::function<void(const HttpHead &)> head;
    /** Each time a sink has taken a part of the body, with the bytes of that part. */
    std::function<void(std::size_t bytes)> stored = nullptr;
    /** The last call, without a call of `head` before it when no answer came. */
    std::function<void(HttpResult)> done;
};

enum class HttpBody { Memory, Sink };

/** One request on its way. Destroying it cancels the request, and no handler runs after that. */
class HttpCall
{
public:
    virtual ~HttpCall() = default;

    /** Says where the body of a request with a sink goes. It waits after the head until then. */
    virtual void receive(HttpBody place) = 0;
};

/**
 * The app's HTTP client. Handlers run on the loop's thread and never inside start(). A handler may
 * destroy its own call.
 */
class Http
{
public:
    virtual ~Http() = default;

    virtual std::unique_ptr<HttpCall> start(HttpRequest request, HttpHandlers handlers) = 0;
    /** How many requests to one server can be on their way at once. The next ones wait until one of them has ended. */
    virtual std::size_t connections() const { return 6; }
};

} // namespace baander::client
