#include "baander/client/library/reading_positions.h"

#include "baander/client/base/url.h"
#include "baander/client/media/viewing_progress.h"

#include <algorithm>
#include <utility>

namespace baander::client {

ReadingPositions::ReadingPositions(Loop &loop, SignedInAccount &account) : loop_(loop), account_(account), timer_(loop, [this] { send(); }) {}

void ReadingPositions::forgetOthers()
{
    const std::string &user = account_.account().id;
    if (!account_.isAuthenticated() || user.empty()) return;
    std::string present = account_.api().server().origin() + ' ' + user;
    if (owner_ == present) return;
    owner_ = std::move(present);
    waiting_.clear();
}

void ReadingPositions::stand(const std::string &issueId, int page)
{
    forgetOthers();
    std::erase_if(waiting_, [&issueId](const Position &position) { return position.issueId == issueId; });
    waiting_.push_back({.issueId = issueId, .page = page, .observedAt = loop_.wallNow()});
    timer_.start(kRest);
}

void ReadingPositions::leave()
{
    if (waiting_.empty()) return;
    timer_.stop();
    send();
}

void ReadingPositions::send()
{
    forgetOthers();
    if (sending_ || waiting_.empty()) return;
    if (!account_.isAuthenticated()) return timer_.start(kAgain);
    sending_ = true;
    const Position first = waiting_.front();
    const Json body = Json::object({{"page", first.page}, {"observedAt", isoTime(first.observedAt)}});
    account_.api().send(jsonRequest("PUT", "/api/reading/issues/" + percentEncoded(first.issueId) + "/position", body),
                        scope_.callback([this, first](const ApiAnswer &answer) {
        sending_ = false;
        const bool settled = settlesReport(answer);
        // One that has replaced it since stays.
        if (settled) std::erase(waiting_, first);
        if (answer.ok()) saved();
        if (waiting_.empty() || timer_.isActive()) return;
        if (settled) send();
        else timer_.start(kAgain);
    }));
}

} // namespace baander::client
