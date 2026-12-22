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

void addLiveNames(Registry &names, Loop &loop, AccountLive &live)
{
    LiveUpdates &updates = live.updates();
    names.addState("live", loop, [&updates] { return toJson(updates.state()); }, updates.stateChanged);
    names.addState("live.changes", [&updates](const NamedCall &, Registry::Report report) {
        return updates.changed.connect([report = std::move(report)](const std::vector<std::string> &families) {
            report(NamedReply{.value = Json::object({{"families", listOf(families)}})});
        });
    });
    names.addAction("live.pause", [&live](const NamedCall &) {
        live.pause();
        return NamedReply{};
    });
    names.addAction("live.resume", [&live](const NamedCall &) {
        live.resume();
        return NamedReply{};
    });
}

} // namespace baander::client
