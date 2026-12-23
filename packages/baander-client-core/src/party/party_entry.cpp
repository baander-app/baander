#include "baander/client/party/party_entry.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/url.h"

#include <utility>

namespace baander::client {

PartyEntry::PartyEntry(ApiClient &api, ApiRequest entry, Done done)
    : api_(api)
    , entry_(std::move(entry))
    , done_(std::move(done))
{
}

void PartyEntry::enter()
{
    send(std::move(entry_), done_);
}

void PartyEntry::leaveOthersAndEnter(const std::string &joined)
{
    send(getRequest("/api/party/sessions/"), [this, joined](const ApiAnswer &answer) {
        if (!answer.ok()) return fail(answer);
        for (const Json &party : answer.json()["data"].items()) {
            const std::string id = party["publicId"].string();
            if (!id.empty() && id != joined) others_.push_back(id);
        }
        leaveNext();
    });
}

void PartyEntry::leaveNext()
{
    if (others_.empty()) return enter();
    const std::string path = "/api/party/sessions/" + percentEncoded(others_.back()) + "/leave";
    others_.pop_back();
    send(jsonRequest("POST", path, Json::object()), [this](const ApiAnswer &answer) {
        // Somebody who is not a member any more has nothing to leave.
        if (!answer.ok() && answer.status != 404) return fail(answer);
        leaveNext();
    });
}

void PartyEntry::fail(const ApiAnswer &answer)
{
    // The receiver may end this entry, and done_ with it.
    const Done done = done_;
    done(answer);
}

void PartyEntry::send(ApiRequest request, std::function<void(const ApiAnswer &)> next)
{
    const ApiClient::RequestId id = api_.send(std::move(request), scope_.callback(std::move(next)));
    asked_ = api_.cancelAtEnd(id);
}

} // namespace baander::client
