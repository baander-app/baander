#include "baander/client/app/search_names.h"

#include "baander/client/library/named_routes.h"

#include <memory>
#include <utility>

namespace baander::client {

namespace {

struct Searching
{
    Searching(Loop &loop, ApiClient &api, LiveUpdates &live, std::vector<SearchedList> searched) : lists(loop, api, live, std::move(searched)) {}

    SearchedLists lists;
    Scope scope;
};

} // namespace

void addSearch(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live, std::string name, NamedSearch search)
{
    names.addState(std::move(name), [&loop, &api, &live, search = std::move(search)](const NamedCall &call, const Registry::Report &report) {
        auto searching = std::make_shared<Searching>(loop, api, live, search.lists(call.parameters));
        const bool once = !call.commands;
        const auto tell = [&lists = searching->lists, report, once, complete = search.complete, given = call.parameters] {
            ResourceState state = lists.state();
            if (once && state.loading) return;
            if (once && state.failure) return report(std::unexpected(*state.failure));
            if (complete) complete(state, given);
            report(NamedReply{.value = toJson(state)});
        };
        if (!once) {
            searching->scope.connect(*call.commands, [&lists = searching->lists](WatchCommand command) { lists.tell(command); });
        }
        if (search.follow) {
            searching->lists.each([&](Resource &list) { search.follow(call.parameters, list, searching->scope); });
        }
        searching->scope.connect(searching->lists.changed, tell);
        tell();
        return Connection([searching]() mutable { searching.reset(); });
    });
}

void addSearchNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    NamedRoutes(names, loop, api, live).read("search.movies", movieSearch());
    addSearch(names, loop, api, live, "search.music", {.lists = musicSearch});
}

} // namespace baander::client
