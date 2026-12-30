#include "baander/client/app/search_names.h"

#include "baander/client/library/named_routes.h"
#include "baander/client/library/page_search.h"
#include "baander/client/library/search_kinds.h"

#include <algorithm>
#include <memory>
#include <string>
#include <utility>

namespace baander::client {

namespace {

struct Searching
{
    Searching(Loop &loop, ApiClient &api, LiveUpdates &live, std::vector<SearchedList> searched) : lists(loop, api, live, std::move(searched)) {}

    SearchedLists lists;
    Scope scope;
};

/** Watches another state for a watch, and calls it once for a call. */
Connection follow(const Registry &names, const char *name, NamedCall call, Registry::Report report)
{
    return call.commands ? names.watch(name, call, std::move(report)) : names.call(name, call, std::move(report));
}

void addKinds(Registry &names)
{
    names.addState("search.kinds", [&names](const NamedCall &call, const Registry::Report &report) {
        return follow(names, "library.libraries", {.commands = call.commands}, [report, told = std::make_shared<Json>()](const NamedOutcome &answer) {
            const Json libraries = answer ? answer->value : Json();
            ResourceState state{.loading = libraries["loading"].boolean()};
            // With libraries that could not be read, each kind says itself whether it can be.
            const bool isKnown = answer && libraries["failure"].isNull();
            if (!state.loading) state.rows = searchedKinds(isKnown ? libraries["rows"] : Json());
            Json value = toJson(state);
            if (value == *told) return;
            *told = value;
            report(NamedReply{.value = std::move(value)});
        });
    });
    names.addState("search.found", [&names](const NamedCall &call, const Registry::Report &report) {
        const SearchedKind *const kind = searchedKind(call.parameters["kind"].string());
        const std::string words = searchedWords(call.parameters["q"].string());
        if (kind == nullptr || words.empty()) {
            if (kind != nullptr) report(NamedReply{.value = toJson(ResourceState())});
            else report(std::unexpected(failure("missing_parameter", "The parameter kind is missing.")));
            return Connection();
        }
        return follow(names, kind->list, {.parameters = searchedList(*kind, words), .commands = call.commands}, [report, describe = kind->describe](NamedOutcome answer) {
            if (answer && describe != nullptr) std::ranges::for_each(answer->value.member("rows").mutableItems(), describe);
            report(std::move(answer));
        });
    });
}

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
    addKinds(names);
}

} // namespace baander::client
