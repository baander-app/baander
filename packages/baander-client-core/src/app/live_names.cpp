#include "baander/client/app/live_names.h"

#include <string>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

Json listOf(const std::vector<std::string> &texts)
{
    Json list = Json::array();
    for (const std::string &text : texts) list.append(text);
    return list;
}

Json toJson(const LiveState &state)
{
    return Json::object({
        {"status", std::string(nameOf(state.status))},
        {"connected", state.connected},
        {"ready", state.ready},
        {"families", listOf(state.families)},
    });
}

} // namespace

void addLiveStates(Registry &names, Loop &loop, LiveUpdates &updates)
{
    names.addState("live", loop, [&updates] { return toJson(updates.state()); }, updates.stateChanged);
    names.addState("live.changes", [&updates](const NamedCall &, Registry::Report report) {
        return updates.changed.connect([report = std::move(report)](const std::vector<std::string> &families) {
            report(NamedReply{.value = Json::object({{"families", listOf(families)}})});
        });
    });
}

void addPauseNames(Registry &names, std::function<void()> pause, std::function<void()> resume)
{
    names.addAction("live.pause", [pause = std::move(pause)](const NamedCall &) {
        pause();
        return NamedReply{};
    });
    names.addAction("live.resume", [resume = std::move(resume)](const NamedCall &) {
        resume();
        return NamedReply{};
    });
}

} // namespace baander::client
