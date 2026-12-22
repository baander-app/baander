#include "baander/client/api/query.h"

#include "baander/client/base/url.h"

namespace baander::client {

namespace {

void add(Query &query, std::string_view name, const Json &value)
{
    if (value.isArray()) {
        for (const Json &item : value.items()) add(query, name, item);
    } else if (value.isString()) {
        query.add(name, value.string());
    } else if (value.isBool() || value.isNumber()) {
        query.add(name, value.dump());
    }
}

} // namespace

std::string withQuery(std::string_view path, const Json &parameters)
{
    Query query;
    for (const auto &[name, value] : parameters.members()) add(query, name, value);
    return query.appendedTo(path);
}

} // namespace baander::client
