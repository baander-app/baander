#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/resource.h"
#include "baander/client/live/live_updates.h"
#include "baander/client/party/parties.h"
#include "baander/client/party/party_client.h"

#include <map>
#include <optional>
#include <set>
#include <string>
#include <string_view>

namespace baander::client {

/**
 * The account's part in the party it follows, for an app that shows something else: the party in brief,
 * and what happens in it. A host also hears of the requests to join, which the state of the party leaves out.
 */
class PartyAttendance
{
public:
    /** All of them have to outlive it. */
    PartyAttendance(Loop &loop, ApiClient &api, LiveUpdates &live, Parties &parties, PartyClient &followed);

    /** `publicId`, `kind`, `roomId`, the number of `members` and of `requests`, and both as a `label`. Null without a party. */
    Json brief() const;

    /** Comes also when brief() stays the same. */
    Signal<> changed;
    /**
     * Something to tell the person: `text`, the `publicId` of its party, and `kind`. An `event` is a small
     * change, a `request` waits for the host, a `notice` concerns everybody, after a `farewell` the account
     * has no part in the party any more, and a party that has `ended`, which can be `byAdministrator`, has a recap.
     */
    Signal<const Json &> happened;

private:
    void look();
    void compare(const Json &before, const Json &now);
    void requestsRead();
    void memberLeft(const std::string &user, const std::string &reason);
    void noticed(const std::string &party, const std::string &notice);
    void ended(std::string text, const std::string &party, bool byAdministrator);
    void tell(std::string_view kind, std::string text, const std::string &party);
    /** In the next turn of the loop, because a listener may destroy this. */
    void tell(Json news);

    Loop &loop_;
    Parties &parties_;
    PartyClient &followed_;
    Resource requests_;
    /** Whose requests to join are read; empty for none. */
    std::string hosted_;
    /** Who had asked by the last answer; nothing before the first one, which tells of no news. */
    std::optional<std::set<std::string>> asking_;
    Json shown_;
    /** Of everybody who was seen in the party. A message that a member has left comes without the name. */
    std::map<std::string, std::string> names_;
    bool connected_ = false;
    Scope scope_;
};

} // namespace baander::client
