#include "baander/client/app/named_changes.h"

#include "baander/client/api/failure.h"

#include <utility>
#include <vector>

namespace baander::client {

void addChange(Registry &names, std::string name, std::initializer_list<const char *> needed, NamedChange change)
{
    names.addOperation(std::move(name), [needed = std::vector<std::string>(needed.begin(), needed.end()), change = std::move(change)](
                                            const NamedCall &call, const Registry::Report &report) {
        for (const std::string &parameter : needed) {
            const Json &value = call.parameters[parameter];
            if (!value.isNull() && value != Json("")) continue;
            report(std::unexpected(failure("missing_parameter", "The parameter " + parameter + " is missing.")));
            return Connection();
        }
        change(call.parameters, [report](std::expected<Json, Failure> outcome) {
            if (!outcome) return report(std::unexpected(std::move(outcome.error())));
            report(NamedReply{.value = std::move(*outcome)});
        });
        return Connection();
    });
}

} // namespace baander::client
