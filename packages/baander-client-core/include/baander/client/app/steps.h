#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/named_routes.h"

#include <expected>
#include <functional>
#include <memory>
#include <string>
#include <utility>

namespace baander::client {

/** An operation of several requests, one after another. It ends the one that is on its way when it goes. */
class Steps
{
public:
    using Answer = std::expected<Json, Failure>;

    Steps(Loop &loop, ApiClient &api, Registry::Report report) : loop_(loop), api_(api), report_(std::move(report)) {}

    /** `then` gets the data of the answer, and may ask for the next step or end the operation. */
    void ask(std::expected<ApiRequest, Failure> request, std::function<void(Answer)> then)
    {
        if (!request) return end(std::unexpected(std::move(request.error())));
        request_ = api_.cancelAtEnd(api_.send(std::move(*request), [this, then = std::move(then)](const ApiAnswer &answer) {
            if (answer.ok()) then(answer.json()["data"]);
            else then(std::unexpected(failureOf(answer, loop_.wallNow())));
        }));
    }

    /** Nothing may follow, because the receiver may end the operation. */
    void end(Answer answer)
    {
        const Registry::Report report = report_;
        NamedOutcome outcome;
        if (answer) outcome->value = std::move(*answer);
        else outcome = std::unexpected(std::move(answer.error()));
        report(std::move(outcome));
    }

private:
    Loop &loop_;
    ApiClient &api_;
    Registry::Report report_;
    Connection request_;
};

/** Adds an operation whose parameters `begin` gets with the steps to take. */
void addSteps(Registry &names, Loop &loop, ApiClient &api, std::string name, std::function<void(Steps &, const Json &)> begin);

/** Adds an operation that sends a filledRequest() and makes its value of the answer. */
void addStep(Registry &names, Loop &loop, ApiClient &api, std::string name, std::string method, std::string path, EntryCheck check, NamedRoutes::Read read);

} // namespace baander::client
