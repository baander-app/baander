#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"

#include <expected>
#include <optional>
#include <string>
#include <type_traits>
#include <utility>
#include <vector>

namespace baander::client {

inline int intOf(const Json &json) { return static_cast<int>(json.integer()); }

inline std::optional<int> maybeInt(const Json &json)
{
    return json.maybeInteger().transform([](std::int64_t value) { return static_cast<int>(value); });
}

/** The items of a list that `read` finds a value in, in their order. */
template<class Read>
auto readItems(const Json &list, Read read)
{
    std::vector<typename std::invoke_result_t<Read, const Json &>::value_type> values;
    for (const Json &item : list.items()) {
        if (auto value = read(item)) values.push_back(*std::move(value));
    }
    return values;
}

/** Why an answer that is ok() cannot be used. */
inline Failure unreadable(ApiAnswer answer, WallTime now)
{
    answer.error = HttpError::Invalid;
    return failureOf(answer, now);
}

/**
 * Sends a request and calls `done` with what `read` finds in its answer, as `std::expected<Value, Failure>`.
 * `read` returns nothing for an answer it cannot use.
 */
template<class Read, class Done>
ApiClient::RequestId fetch(Loop &loop, ApiClient &api, ApiRequest request, Read read, Done done)
{
    using Value = typename std::invoke_result_t<Read, const Json &>::value_type;
    using Result = std::expected<Value, Failure>;
    return api.send(std::move(request), [&loop, read = std::move(read), done = std::move(done)](const ApiAnswer &answer) mutable {
        if (!answer.ok()) return done(Result(std::unexpected(failureOf(answer, loop.wallNow()))));
        auto value = read(answer.json());
        done(value ? Result(*std::move(value)) : Result(std::unexpected(unreadable(answer, loop.wallNow()))));
    });
}

inline ApiRequest getRequest(std::string path)
{
    ApiRequest request;
    request.path = std::move(path);
    return request;
}

inline ApiRequest deleteRequest(std::string path)
{
    ApiRequest request = getRequest(std::move(path));
    request.method = "DELETE";
    return request;
}

} // namespace baander::client
