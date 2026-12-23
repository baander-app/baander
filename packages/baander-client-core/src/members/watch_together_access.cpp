#include "baander/client/members/watch_together_access.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"

#include <utility>

namespace baander::client {

namespace {

/** Empty for a title that no route describes by itself, such as an extra. */
std::string pathOf(std::string_view titleKind, std::string_view titleId)
{
    if (titleId.empty()) return {};
    const std::string id = percentEncoded(titleId);
    if (titleKind == "movie") return "/api/movies/" + id;
    if (titleKind == "series") return "/api/tv/series/" + id;
    if (titleKind == "episode") return "/api/tv/episodes/" + id;
    return {};
}

} // namespace

WatchTogetherAccess::WatchTogetherAccess(Loop &loop, const MemberStore &members, MemberLiveSessions &sessions, const WatchTogether &group,
                                         WatchTogetherReporter &reporter)
    : loop_(loop), members_(members), sessions_(sessions), group_(group), reporter_(reporter)
{
    // The requests of a session end with it. The group hears later than this that the member has gone.
    scope_.connect(sessions_.ended, [this](const std::string &memberId) {
        answers_.post(loop_, [this, memberId] { answered(memberId, std::nullopt); });
    });
}

void WatchTogetherAccess::look(std::string_view titleKind, std::string_view titleId)
{
    // A page is read again also while its title, or an episode of it, is about to play.
    if (!start_) check(pathOf(titleKind, titleId), nullptr);
}

void WatchTogetherAccess::beforeStart(std::string_view titleKind, std::string_view titleId, std::function<void()> start)
{
    check(pathOf(titleKind, titleId), std::move(start));
}

void WatchTogetherAccess::playing(std::string_view titleKind, std::string_view titleId)
{
    check(pathOf(titleKind, titleId), nullptr);
}

void WatchTogetherAccess::clear()
{
    forget();
    announce();
}

void WatchTogetherAccess::check(std::string path, std::function<void()> start)
{
    if (path.empty() || !group_.isActive()) {
        forget();
    } else if (path != path_ || group_.members() != asked_) {
        forget();
        path_ = std::move(path);
        asked_ = group_.members();
    }
    start_ = std::move(start);
    ask();
    if (awaited_.empty()) finish();
    // Whoever could not see the title before may see this one.
    else announce();
}

void WatchTogetherAccess::forget()
{
    answers_.restart();
    path_.clear();
    asked_.clear();
    awaited_.clear();
    sees_.clear();
    start_ = nullptr;
}

void WatchTogetherAccess::ask()
{
    for (const std::string &memberId : asked_) {
        const auto session = sessions_.find(memberId);
        if (!session || sees_.contains(memberId) || !awaited_.insert(memberId).second) continue;
        session->api().send(getRequest(path_), answers_.callback([this, memberId](const ApiAnswer &answer) {
            const bool refused = answer.status == 403 || answer.status == 404;
            answered(memberId, answer.ok() || refused ? std::optional(answer.ok()) : std::nullopt);
        }));
    }
}

void WatchTogetherAccess::answered(const std::string &memberId, std::optional<bool> sees)
{
    if (awaited_.erase(memberId) == 0) return;
    if (sees) sees_[memberId] = *sees;
    if (awaited_.empty()) finish();
}

void WatchTogetherAccess::finish()
{
    auto start = scope_.callback([start = std::exchange(start_, nullptr)] {
        if (start) start();
    });
    announce();
    start();
}

void WatchTogetherAccess::announce()
{
    std::vector<Member> denied;
    std::vector<std::string> ids;
    for (const std::string &memberId : asked_) {
        const auto member = members_.find(memberId);
        const auto sees = sees_.find(memberId);
        if (!member || sees == sees_.end() || sees->second || !group_.contains(memberId)) continue;
        denied.push_back(*member);
        ids.push_back(memberId);
    }
    reporter_.setExcluded(std::move(ids));
    change(denied_, std::move(denied), changed);
}

std::string WatchTogetherAccess::warning() const
{
    if (denied_.empty()) return {};
    if (denied_.size() == 1) return denied_.front().shownName() + " cannot see this title in their library and will get no credit.";
    std::vector<std::string> names;
    for (const Member &member : denied_) names.push_back(member.shownName());
    const std::string last = names.back();
    names.pop_back();
    return join(names, ", ") + " and " + last + " cannot see this title in their libraries and will get no credit.";
}

} // namespace baander::client
