#include "baander/client/app/radio_names.h"

#include "baander/client/app/named_changes.h"
#include "baander/client/library/named_routes.h"
#include "baander/client/library/radio.h"

#include <functional>
#include <memory>
#include <string>
#include <utility>

namespace baander::client {

namespace {

/** One watch of what takes several reads. */
template<class Reads>
struct Watching
{
    template<class... Arguments>
    explicit Watching(Arguments &...arguments) : reads(arguments...) {}

    Reads reads;
    Scope scope;
};

template<class Reads>
void addReads(Registry &names, const char *name, std::function<std::shared_ptr<Watching<Reads>>()> make)
{
    names.addState(name, [make = std::move(make)](const NamedCall &call, const Registry::Report &report) {
        std::shared_ptr<Watching<Reads>> watching = make();
        Reads &reads = watching->reads;
        const bool once = !call.commands;
        watching->scope.connect(reads.changed, [&reads, report, once] {
            const ResourceState state = reads.state();
            if (once && state.loading) return;
            if (once && state.failure) return report(std::unexpected(*state.failure));
            report(NamedReply{.value = toJson(state)});
        });
        if (!once) watching->scope.connect(*call.commands, [&reads](WatchCommand command) { reads.tell(command); });
        reads.tell(WatchCommand::Show);
        reads.open();
        return Connection([watching]() mutable { watching.reset(); });
    });
}

} // namespace

void addRadioNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    const auto radio = std::make_shared<RadioChanges>(loop, api);
    NamedRoutes routes(names, loop, api, live);
    addReads<RadioCountries>(names, "radio.countries", [&loop, &api, &live, radio] {
        return std::make_shared<Watching<RadioCountries>>(loop, api, live, radio->subscriptions);
    });
    addReads<StarredStations>(names, "radio.starredStations", [&loop, &api, &live, radio] {
        return std::make_shared<Watching<StarredStations>>(loop, api, live, radio->stars);
    });
    routes.read("radio.starred", {.path = "/api/radio/starred", .families = {"radio"}, .failure = "Your starred stations could not be loaded."},
                {.follow = [radio](const Json &, Resource &resource, Scope &scope) { radio->stars.follow(resource, scope); }});
    routes.read("radio.stations", {.path = "/api/radio/stations", .parts = Parts::Offset, .size = 200, .families = {"radio"},
                                   .describeRow = describeStation, .failure = "The stations could not be loaded.", .moreFailure = "Could not load more stations."});

    addChange(names, "radio.subscribe", {"countryCode"}, [radio](const Json &given, OwnChanges::Report report) {
        radio->subscribe(given["countryCode"].string(), std::move(report));
    });
    addChange(names, "radio.unsubscribe", {"countryCode", "sourceId"}, [radio](const Json &given, OwnChanges::Report report) {
        radio->unsubscribe(given["countryCode"].string(), given["sourceId"].string(), std::move(report));
    });
    addChange(names, "radio.updateStations", {"countryCode"}, [radio](const Json &given, OwnChanges::Report report) {
        const std::string country = given["countryCode"].string();
        radio->updateStations(country, given["name"].string(country), std::move(report));
    });
    addChange(names, "radio.star", {"stationId"}, [radio](const Json &given, OwnChanges::Report report) {
        radio->star(given["stationId"].string(), true, std::move(report));
    });
    addChange(names, "radio.unstar", {"stationId"}, [radio](const Json &given, OwnChanges::Report report) {
        radio->star(given["stationId"].string(), false, std::move(report));
    });
}

} // namespace baander::client
