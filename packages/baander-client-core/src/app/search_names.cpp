#include "baander/client/app/search_names.h"

#include "baander/client/library/named_routes.h"
#include "baander/client/library/search.h"

#include <memory>

namespace baander::client {

namespace {

struct Searching
{
    Searching(Loop &loop, ApiClient &api, LiveUpdates &live) : search(loop, api, live) {}

    MusicSearch search;
    Scope scope;
};

} // namespace

void addSearchNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    NamedRoutes routes(names, loop, api, live);
    routes.read("search.movies", movieSearch());
    routes.read("movies.movie", {.path = "/api/movies/{movieId}", .families = {"catalog", "activity"}, .failure = "Failed to load movie."});
    names.addState("search.music", [&loop, &api, &live](const NamedCall &call, const Registry::Report &report) {
        auto searching = std::make_shared<Searching>(loop, api, live);
        const bool once = !call.commands;
        const auto tell = [&search = searching->search, report, once] {
            const ResourceState state = search.state();
            if (once && state.loading) return;
            if (once && state.failure) return report(std::unexpected(*state.failure));
            report(NamedReply{.value = toJson(state)});
        };
        if (!once) {
            searching->scope.connect(*call.commands, [&search = searching->search](WatchCommand command) { search.tell(command); });
        }
        searching->search.tell(WatchCommand::Show);
        searching->search.open(call.parameters);
        searching->scope.connect(searching->search.changed, tell);
        tell();
        return Connection([searching]() mutable { searching.reset(); });
    });
}

} // namespace baander::client
