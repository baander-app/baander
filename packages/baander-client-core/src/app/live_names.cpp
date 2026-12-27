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

void addPauseNames(Registry &names, std::function<void(bool standby, std::function<void()> done)> pause, std::function<void()> resume)
{
    names.addOperation("live.pause", [pause = std::move(pause)](const NamedCall &call, Registry::Report report) {
        pause(call.parameters["standby"].boolean(), [report = std::move(report)] { report(NamedReply{}); });
        return Connection();
    });
    names.addAction("live.resume", [resume = std::move(resume)](const NamedCall &) {
        resume();
        return NamedReply{};
    });
}

void addPictureName(Registry &names, std::function<void(bool shown)> show)
{
    names.addAction("live.picture", [show = std::move(show)](const NamedCall &call) {
        show(call.parameters["shown"].boolean(true));
        return NamedReply{};
    });
}

void addDeviceName(Registry &names, std::function<void(DestinationCapabilities video)> changed)
{
    names.addAction("device.changed", [changed = std::move(changed)](const NamedCall &call) {
        if (call.parameters["video"].isObject()) changed(destinationCapabilitiesOf(call.parameters["video"]));
        return NamedReply{};
    });
}

void addNetworkName(Registry &names, std::function<void(bool metered)> changed)
{
    names.addAction("network.changed", [changed = std::move(changed)](const NamedCall &call) {
        changed(call.parameters["metered"].boolean());
        return NamedReply{};
    });
}

} // namespace baander::client
