#include "baander/client/api/failure.h"

#include <algorithm>
#include <charconv>
#include <utility>

namespace baander::client {

namespace {

/** The reasons of a refused proof, at sign-in and after it. */
constexpr std::string_view kForeignAddress = "dpop_foreign_address";
constexpr std::string_view kWrongTime = "dpop_wrong_time";

struct Described
{
    const char *code;
    const char *sentence;
};

Described describe(NotSent reason)
{
    switch (reason) {
    case NotSent::NoServer: return {"no_server", "No server is set up."};
    case NotSent::SignedOut: return {"signed_out", "You are not signed in."};
    case NotSent::AccountChanged: return {"account_changed", "The signed-in account changed before the server answered."};
    case NotSent::KeyFailed: return {"key_failed", "The key of this sign-in cannot be used."};
    case NotSent::None: break;
    }
    return {"", ""};
}

Described describe(HttpError error)
{
    switch (error) {
    case HttpError::Unreachable: return {"server_unreachable", "The server cannot be reached."};
    case HttpError::TimedOut: return {"server_timeout", "The server did not answer in time."};
    case HttpError::Interrupted: return {"connection_lost", "The connection to the server was lost."};
    case HttpError::TooLarge: return {"answer_too_large", "The server's answer is too large."};
    case HttpError::Invalid: return {"answer_invalid", "The server's answer cannot be read."};
    case HttpError::NotStored: return {"answer_not_stored", "The server's answer cannot be stored."};
    case HttpError::None: break;
    }
    return {"", ""};
}

bool isUnanswered(const Failure &failure)
{
    return failure.code == "server_unreachable" || failure.code == "server_timeout" || failure.code == "connection_lost";
}

void explain(Failure &failure, std::string message)
{
    failure.message = std::move(message);
    failure.explained = true;
}

/** `The server cannot be reached: Connection refused` */
void explain(Failure &failure, const Described &described, const std::string &detail)
{
    failure.code = described.code;
    std::string sentence = described.sentence;
    if (!detail.empty()) {
        sentence.pop_back();
        sentence += ": " + detail;
    }
    explain(failure, std::move(sentence));
}

std::string violations(const Json &details)
{
    std::string all;
    const auto add = [&all](const Json &violation) {
        const std::string text = violation.string();
        if (!text.empty()) all += (all.empty() ? "" : " ") + text;
    };
    for (const auto &[field, value] : details.members()) {
        add(value);
        for (const Json &item : value.items()) add(item);
    }
    return all;
}

void readServerError(Failure &failure, const Json &answer)
{
    const Json &error = answer["error"];
    if (error.isString()) {
        failure.code = error.string();
        failure.reason = answer["reason"].string();
        const std::string description = answer["error_description"].string();
        return explain(failure, description.empty() ? failure.code : description);
    }
    const Json &code = error["code"];
    failure.code = code.isInteger() ? std::to_string(code.integer()) : code.string();
    failure.reason = error["details"]["reason"].string();
    std::string message = error["message"].string();
    if (message.empty() || message == "Validation failed") {
        std::string fields = violations(error["details"]);
        if (!fields.empty()) message = std::move(fields);
    }
    if (message.empty()) message = failure.code;
    if (message.empty()) message = answer["message"].string();
    if (!message.empty()) explain(failure, std::move(message));
}

} // namespace

seconds retryAfterOf(const HttpHeaders &headers, WallTime now)
{
    const std::string_view text = trimmed(headerValue(headers, "Retry-After"));
    int count = 0;
    const auto [end, error] = std::from_chars(text.data(), text.data() + text.size(), count);
    if (!text.empty() && error == std::errc() && end == text.data() + text.size()) return seconds(std::max(0, count));
    const auto date = parseHttpTime(text);
    if (!date) return seconds(0);
    // A date that has passed still means the server asked to wait.
    return std::max(seconds(1), std::chrono::floor<seconds>(*date - now));
}

Failure failure(std::string code, std::string message)
{
    Failure failure;
    failure.message = std::move(message);
    failure.code = std::move(code);
    failure.explained = true;
    return failure;
}

Failure withFallback(Failure failure, std::string_view fallback)
{
    if (!failure.explained) failure.message = fallback;
    return failure;
}

bool isUnreachable(const Failure &failure)
{
    return (failure.status == 503 && failure.reason != kQueryTimeLimit) || isUnanswered(failure);
}

bool isOutage(const Failure &failure)
{
    return isUnanswered(failure) || (failure.status >= 502 && failure.status <= 504 && failure.reason.empty());
}

std::string sentence(const Failure &failure)
{
    const auto wait = failure.retryAfter.count();
    if (wait <= 0) return failure.message;
    return failure.message + " Try again in " + std::to_string(wait) + (wait == 1 ? " second." : " seconds.");
}

Json toJson(const Failure &failure)
{
    Json json = Json::object({{"message", failure.message}, {"code", failure.code}});
    if (failure.status != 0) json.set("status", failure.status);
    if (!failure.reason.empty()) json.set("reason", failure.reason);
    if (failure.retryAfter.count() > 0) json.set("retryAfterSeconds", failure.retryAfter.count());
    return json;
}

bool refusesProof(const ApiAnswer &answer)
{
    Failure failure;
    readServerError(failure, answer.json());
    return failure.reason == kForeignAddress || failure.reason == kWrongTime;
}

Failure failureOf(const ApiAnswer &answer, WallTime now)
{
    Failure failure;
    failure.status = answer.status;
    failure.retryAfter = retryAfterOf(answer.headers, now);
    if (answer.notSent != NotSent::None) {
        explain(failure, describe(answer.notSent), answer.detail);
    } else if (answer.error != HttpError::None) {
        explain(failure, describe(answer.error), answer.detail);
    } else if (!answer.movedTo.empty()) {
        failure.code = "server_moved";
        explain(failure, "The server is at another address: " + answer.movedTo);
    } else {
        readServerError(failure, answer.json());
        if (failure.reason == kForeignAddress) {
            failure.message = "This server does not accept the address " + answer.server + ". Its administrator has to set it as the server's address.";
        } else if (failure.reason == kWrongTime) {
            failure.message = "The clocks of this device and the server do not agree. Check the date and time of this device.";
        }
    }
    if (!failure.explained) failure.message = "The server answered with status " + std::to_string(answer.status) + '.';
    return failure;
}

} // namespace baander::client
