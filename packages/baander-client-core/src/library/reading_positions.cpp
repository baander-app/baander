#include "baander/client/library/reading_positions.h"

#include "baander/client/api/fetch.h"
#include "baander/client/library/member_marks.h"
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

void ReadingPositions::stand(const std::string &path, const Json &place)
{
    forgetOthers();
    std::erase_if(waiting_, [&path](const Position &position) { return position.path == path; });
    waiting_.push_back({.path = path, .place = place, .observedAt = loop_.wallNow()});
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
    const Json body = merged(first.place, Json::object({{"observedAt", isoTime(first.observedAt)}}));
    account_.api().send(jsonRequest("PUT", first.path, body),
                        scope_.callback([this, first](const ApiAnswer &answer) {
        sending_ = false;
        const bool settled = settlesReport(answer);
        // One that has replaced it since stays.
        if (settled) std::erase(waiting_, first);
        if (answer.ok()) saved();
        else if (settled && hasChanged(failureOf(answer, loop_.wallNow()))) outdated(first.path);
        if (waiting_.empty() || timer_.isActive()) return;
        if (settled) send();
        else timer_.start(kAgain);
    }));
}

} // namespace baander::client
