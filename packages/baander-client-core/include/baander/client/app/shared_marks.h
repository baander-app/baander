#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/member_marks.h"
#include "baander/client/library/own_changes.h"
#include "baander/client/live/live_updates.h"

#include <cstdint>
#include <expected>
#include <list>
#include <map>
#include <memory>
#include <set>
#include <string>
#include <utility>

namespace baander::client {

/** Takes the marks with these ids out of the state of a list, and out of its total. */
inline void dropMarks(Json &state, const std::set<std::string> &removed)
{
    const auto dropped = std::erase_if(state.member("rows").mutableItems(), [&removed](const Json &row) { return removed.contains(row["markId"].string()); });
    state.set("total", state["total"].integer() - static_cast<std::int64_t>(dropped));
}

/** The marks of each issue or book that somebody shows or changes. All of them share those of one. */
template<class Marks>
class SharedMarks
{
public:
    /** All of them have to outlive it. */
    SharedMarks(Loop &loop, ApiClient &api, LiveUpdates &live) : loop_(loop), api_(api), live_(live), changes_(loop, api) {}

    std::shared_ptr<Marks> of(const std::string &publicationId)
    {
        std::erase_if(open_, [](const auto &one) { return one.second.marks.expired(); });
        if (const auto known = open_.find(publicationId); known != open_.end()) return known->second.marks.lock();
        auto made = std::make_shared<Marks>(loop_, api_, live_, changes_, publicationId);
        open_.insert_or_assign(publicationId, Entry{.marks = made, .changed = made->changed.connect([this] { changed(); })});
        return made;
    }

    /** Keeps the marks until the server has answered, also those of a publication that is not open. */
    MemberMarks::Report whileKept(const std::shared_ptr<Marks> &marks, OwnChanges::Report report)
    {
        const auto kept = busy_.insert(busy_.end(), marks);
        return [this, kept, report = std::move(report)](std::expected<Json, Failure> outcome) {
            // The marks are still at work on this answer.
            scope_.post(loop_, [this, kept] { busy_.erase(kept); });
            report(std::move(outcome));
        };
    }

    /** One watch of the marks of a publication, which are kept current while it is shown. */
    struct Watch
    {
        std::shared_ptr<Marks> marks;
        Connection shown;
        Scope scope;
    };
    std::shared_ptr<Watch> watch(const std::string &publicationId, const NamedCall &call)
    {
        const auto watch = std::make_shared<Watch>();
        watch->marks = of(publicationId);
        watch->shown = watch->marks->show();
        if (!call.commands) return watch;
        watch->scope.connect(*call.commands, [watch = watch.get()](WatchCommand command) {
            if (command == WatchCommand::Retry || command == WatchCommand::Refresh) watch->marks->retry();
            if (command == WatchCommand::Show) watch->shown = watch->marks->show();
            if (command == WatchCommand::Hide) watch->shown = {};
        });
        return watch;
    }

    /** The changes of marks, which the lists of publications need not be read again for. */
    OwnChanges &changes() { return changes_; }

    /** Those of one publication are others. */
    Signal<> changed;

private:
    struct Entry
    {
        std::weak_ptr<Marks> marks;
        Connection changed;
    };

    Loop &loop_;
    ApiClient &api_;
    LiveUpdates &live_;
    OwnChanges changes_;
    std::map<std::string, Entry> open_;
    /** Those that wait for an answer of the server. */
    std::list<std::shared_ptr<Marks>> busy_;
    Scope scope_;
};

} // namespace baander::client
