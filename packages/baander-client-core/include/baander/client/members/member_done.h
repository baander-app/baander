#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/scope.h"

#include <functional>
#include <optional>
#include <utility>

namespace baander::client {

/** Gets the failure, or nothing after a success. */
using MemberDone = std::function<void(const std::optional<Failure> &failure)>;

/** Answers in a later turn of the loop, unless the scope has ended by then. Nobody has to wait for the answer. */
inline void answerLater(Loop &loop, const Scope &scope, MemberDone done, std::optional<Failure> failure = {})
{
    if (done) scope.post(loop, [done = std::move(done), failure = std::move(failure)] { done(failure); });
}

} // namespace baander::client
