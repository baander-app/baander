#include "baander/client/library/reading_positions.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/time.h"
#include "baander/client/library/member_marks.h"
#include "baander/client/media/viewing_progress.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

constexpr int kTellsAfterFailures = 3;

} // namespace

ReadingPositions::ReadingPositions(Loop &loop, Storage &storage, Log &log, SignedInAccount &account, std::string folder)
    : loop_(loop)
    , account_(account)
    , entry_(storage, log, account, std::move(folder), "The places that the server has yet to hear of")
    , timer_(loop, [this] { send(); })
{
    scope_.connect(account_.authenticatedChanged, [this] { recall(); });
    recall();
}

void ReadingPositions::recall()
{
    const auto kept = entry_.another();
    if (!kept) return;
    countFailures(0);
    waiting_.clear();
    for (const Json &one : kept->items()) {
        const auto observedAt = parseIsoTime(one["observedAt"].string());
        if (observedAt && !one["path"].string().empty()) waiting_.push_back({.path = one["path"].string(), .place = one["place"], .observedAt = *observedAt});
    }
    kept_ = waiting_;
    if (!waiting_.empty()) timer_.start(kRest);
}

void ReadingPositions::keep()
{
    if (waiting_ == kept_) return;
    kept_ = waiting_;
    Json entry = Json::array();
    for (const Position &one : kept_) {
        entry.append(Json::object({{"path", one.path}, {"place", one.place}, {"observedAt", isoTime(one.observedAt)}}));
    }
    entry_.keep(entry);
}

Json ReadingPositions::unheard(const std::string &path, const Json &reading)
{
    recall();
    const auto position = std::ranges::find(waiting_, path, &Position::path);
    if (position == waiting_.end()) return {};
    const auto heard = parseIsoTime(reading["updatedAt"].string());
    return heard && *heard >= position->observedAt ? Json() : position->place;
}

bool ReadingPositions::isLost(const std::string &path) const
{
    return failures_ >= kTellsAfterFailures && std::ranges::contains(waiting_, path, &Position::path);
}

void ReadingPositions::countFailures(int failures)
{
    const bool wasLost = failures_ >= kTellsAfterFailures;
    failures_ = failures;
    if (wasLost != (failures_ >= kTellsAfterFailures)) lostChanged();
}

void ReadingPositions::stand(const std::string &path, const Json &place)
{
    recall();
    std::erase_if(waiting_, [&path](const Position &position) { return position.path == path; });
    waiting_.push_back({.path = path, .place = place, .observedAt = loop_.wallNow()});
    timer_.start(kRest);
}

void ReadingPositions::leave()
{
    if (waiting_.empty()) return;
    timer_.stop();
    // The system can end the app before the server has answered.
    keep();
    send();
}

void ReadingPositions::send()
{
    recall();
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
        if (!settled || !kept_.empty()) keep();
        if (answer.ok()) countFailures(0);
        else if (!settled) countFailures(failures_ + 1);
        if (answer.ok()) saved();
        else if (settled && hasChanged(failureOf(answer, loop_.wallNow()))) outdated(first.path);
        if (waiting_.empty() || timer_.isActive()) return;
        if (settled) send();
        else timer_.start(kAgain);
    }));
}

} // namespace baander::client
