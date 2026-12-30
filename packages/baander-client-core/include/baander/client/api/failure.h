#pragma once

#include "baander/client/api/answer.h"
#include "baander/client/base/time.h"

#include <expected>
#include <string>
#include <string_view>
#include <utility>

namespace baander::client {

/** Why a request failed, in the server's words where it gave any. */
struct Failure
{
    /** One or more sentences to show. */
    std::string message;
    /**
     * The server's code. Without its answer: `server_unreachable`, `server_timeout`,
     * `connection_lost`, `answer_too_large`, `answer_invalid`, `answer_not_stored`, `server_moved`,
     * `no_server`, `signed_out`, `account_changed` or `key_failed`.
     */
    std::string code;
    std::string reason;
    int status = 0;
    seconds retryAfter{0};
    /** Whether the message says more than the status, so that a screen's own sentence is no better. */
    bool explained = false;

    friend bool operator==(const Failure &, const Failure &) = default;
};

/** What a viewer or a listener reads where nobody is signed in to ask the server for. */
inline constexpr const char *kNoClient = "No authenticated API client is available.";

/** A failure of the client's own. */
Failure failure(std::string code, std::string message);

/** The same as the outcome of what the client refuses to do. */
inline std::unexpected<Failure> refused(std::string code, std::string message)
{
    return std::unexpected(failure(std::move(code), std::move(message)));
}

/** Of a start that something else has ended before it played. An app says nothing of it. */
inline std::unexpected<Failure> overtaken()
{
    return refused("overtaken", "Something else was played.");
}

/** The failure with a screen's own sentence, unless its message says more than the status. */
Failure withFallback(Failure failure, std::string_view fallback);

/** The reason of a query that the database cancelled at its time limit: it would run as long again. */
inline constexpr std::string_view kQueryTimeLimit = "query_time_limit";

/** Whether asking again can bring another answer. A status below 400 is that of an answer that could not be used. */
inline bool mayPass(const Failure &failure)
{
    return failure.reason != kQueryTimeLimit && (failure.status < 400 || isTransientStatus(failure.status));
}

/** Whether the server is away or starting, so that the same request may succeed once it is back. */
bool isUnreachable(const Failure &failure);

/**
 * Whether the server has gone for now, so that whoever plays waits for it: no answer came, or it or a proxy
 * before it says that it is away. A server that is only too busy for this request names a reason.
 */
bool isOutage(const Failure &failure);

/** The message, and how long to wait before another try when the server asked for that. */
std::string sentence(const Failure &failure);

/** `message` and `code`, and what is known of `status`, `reason` and `retryAfterSeconds`. */
Json toJson(const Failure &failure);

/**
 * Whether the server refused the proof of this device's key because its time or its address is wrong, which the
 * request itself is not to blame for. failureOf() says who can mend it.
 */
bool refusesProof(const ApiAnswer &answer);

/** The failure in an answer that is not ok(). */
Failure failureOf(const ApiAnswer &answer, WallTime now);

/** The time a `Retry-After` header asks to wait, as seconds or as a date; 0 without one. */
seconds retryAfterOf(const HttpHeaders &headers, WallTime now);

} // namespace baander::client
