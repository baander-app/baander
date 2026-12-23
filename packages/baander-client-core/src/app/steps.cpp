#include "baander/client/app/steps.h"

namespace baander::client {

void addSteps(Registry &names, Loop &loop, ApiClient &api, std::string name, std::function<void(Steps &, const Json &)> begin)
{
    names.addOperation(std::move(name), [&loop, &api, begin = std::move(begin)](const NamedCall &call, Registry::Report report) {
        auto steps = std::make_shared<Steps>(loop, api, std::move(report));
        begin(*steps, call.parameters);
        return Connection([steps]() mutable { steps.reset(); });
    });
}

void addStep(Registry &names, Loop &loop, ApiClient &api, std::string name, std::string method, std::string path, EntryCheck check, NamedRoutes::Read read)
{
    addSteps(names, loop, api, std::move(name), [method = std::move(method), path = std::move(path), check = std::move(check), read = std::move(read)](Steps &steps, const Json &given) {
        steps.ask(filledRequest(method, path, given, check), [&steps, given, read](const Steps::Answer &answer) {
            steps.end(answer.and_then([&](const Json &data) { return read(given, data); }));
        });
    });
}

} // namespace baander::client
