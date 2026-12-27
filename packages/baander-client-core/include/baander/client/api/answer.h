#pragma once

#include "baander/client/base/json.h"
#include "baander/client/platform/http.h"

#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/** Why a request never left the client. */
enum class NotSent {
    None,
    NoServer,
    SignedOut,
    /** Another account signed in before the request went out. */
    AccountChanged,
    /** The key is missing or refused to sign. */
    KeyFailed,
};

/** What came of a request. */
struct ApiAnswer
{
    /** 0 when no answer came. */
    int status = 0;
    HttpHeaders headers;
    /** Empty when a sink took it. */
    std::string body;
    HttpError error = HttpError::None;
    NotSent notSent = NotSent::None;
    /** What the system or the key said about the error. */
    std::string detail;
    /** Where a redirect that was not followed leads. */
    std::string movedTo;
    /** The origin of the server that was asked. */
    std::string server;

    bool ok() const { return error == HttpError::None && status >= 200 && status < 300; }
    std::string_view header(std::string_view name) const { return headerValue(headers, name); }
    /** The body, parsed on first use; null when it is not JSON. */
    const Json &json() const;
    /**
     * Whether the body is one that a Bånder server gives: `data`, or an `error` with a message. In another network a
     * router or a login page can have the server's address, and a proxy before the server has refusals of its own.
     * A 204 has no body to tell by, and counts as the server's.
     */
    bool isFromBaander() const;
    /** The code of an OAuth error answer, empty for another one. */
    std::string oauthError() const { return json()["error"].string(); }
    std::string oauthErrorDescription() const { return json()["error_description"].string(); }

private:
    mutable std::optional<Json> json_;
};

/** Whether the same request may succeed a moment later: no answer came, the server was too busy, or it failed. */
constexpr bool isTransientStatus(int status)
{
    return status == 0 || status == 408 || status == 429 || status >= 500;
}

} // namespace baander::client
