#include "baander/client/app/registry.h"

#include <memory>
#include <utility>

namespace baander::client {

void Registry::addOperation(std::string name, Start start)
{
    entries_.insert_or_assign(std::move(name), Entry{.start = std::move(start), .isState = false});
}

void Registry::addAction(std::string name, std::function<NamedOutcome(const NamedCall &)> action)
{
    addOperation(std::move(name), [action = std::move(action)](const NamedCall &call, const Report &report) {
        report(action(call));
        return Connection();
    });
}

void Registry::addState(std::string name, Start follow)
{
    entries_.insert_or_assign(std::move(name), Entry{.start = std::move(follow), .isState = true});
}

void Registry::addNamesOf(const Registry &other, std::function<Connection(const std::string &name, const NamedCall &, Report)> start)
{
    for (const auto &[name, entry] : other.entries_) {
        entries_.insert_or_assign(name, Entry{
            .start = [name, start](const NamedCall &call, Report report) { return start(name, call, std::move(report)); },
            .isState = entry.isState,
        });
    }
}

void Registry::Follower::look()
{
    if (std::exchange(looking, true)) return;
    scope.post(loop, [this] {
        looking = false;
        tell();
    });
}

void Registry::Follower::tell()
{
    Json present = value();
    if (told == present) return;
    told = present;
    // The receiver may end the watch, and this with it.
    const Report receiver = report;
    receiver(NamedReply{.value = std::move(present)});
}

Connection Registry::call(std::string_view name, const NamedCall &call, Report report) const
{
    const auto entry = entries_.find(name);
    if (entry != entries_.end()) {
        NamedCall once = call;
        once.commands = nullptr;
        return run(entry->second.start, once, std::move(report), true);
    }
    report(std::unexpected(failure("unknown_name", "The client core has no operation " + std::string(name) + ".")));
    return {};
}

Connection Registry::watch(std::string_view name, const NamedCall &call, Report report) const
{
    const auto entry = entries_.find(name);
    if (entry != entries_.end() && entry->second.isState) {
        NamedCall watched = call;
        if (!watched.commands) watched.commands = std::make_shared<Signal<WatchCommand>>();
        return run(entry->second.start, watched, std::move(report), false);
    }
    report(std::unexpected(failure("unknown_name", "The client core has no state " + std::string(name) + ".")));
    return {};
}

Connection Registry::run(const Start &start, const NamedCall &call, Report report, bool once)
{
    struct Running
    {
        Report report;
        Connection work;
        bool ended = false;
    };
    auto running = std::make_shared<Running>(std::move(report));
    Connection work = start(call, [weak = std::weak_ptr(running), once](NamedOutcome outcome) {
        const auto alive = weak.lock();
        if (!alive || alive->ended) return;
        alive->ended = once || !outcome;
        // The receiver may drop the connection, so what it is made of has to outlast the report.
        const Report receiver = alive->report;
        const Connection finished = alive->ended ? std::move(alive->work) : Connection();
        receiver(std::move(outcome));
    });
    // An outcome that came inside the start leaves nothing to end.
    if (!running->ended) running->work = std::move(work);
    return Connection([running]() mutable {
        running->ended = true;
        running.reset();
    });
}

} // namespace baander::client
