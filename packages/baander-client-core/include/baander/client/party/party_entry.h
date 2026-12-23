#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/scope.h"

#include <functional>
#include <string>
#include <vector>

namespace baander::client {

/**
 * Joins or starts one party. An account takes part in one party at a time, and the server refuses
 * another with `party_in_another_party`, which a person is asked about: with their consent the other
 * party is left first, on all of their devices. It ends when it is destroyed, also between those steps.
 */
class PartyEntry
{
public:
    /** Gets the answer of the entry, or of the step before it that failed. */
    using Done = std::function<void(const ApiAnswer &answer)>;

    /** The API client has to outlive it. */
    PartyEntry(ApiClient &api, ApiRequest entry, Done done);

    void enter();
    /** `joined` is the party to join, or empty to start one. */
    void leaveOthersAndEnter(const std::string &joined);

private:
    void leaveNext();
    void fail(const ApiAnswer &answer);
    void send(ApiRequest request, std::function<void(const ApiAnswer &)> next);

    ApiClient &api_;
    ApiRequest entry_;
    Done done_;
    std::vector<std::string> others_;
    /** The request on its way. */
    Connection asked_;
    Scope scope_;
};

} // namespace baander::client
