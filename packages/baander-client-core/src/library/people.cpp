#include "baander/client/library/people.h"

#include "baander/client/library/media_facts.h"

namespace baander::client {

namespace {

struct WorkKind
{
    const char *key;
    const char *label;
    const char *count;
};

constexpr WorkKind kWorkKinds[] = {
    {"movie", "Movies", "movieCount"},
    {"series", "TV series", "seriesCount"},
    {"episode", "Episodes", "episodeCount"},
    {"song", "Songs", "songCount"},
    {"album", "Albums", "albumCount"},
};

Json factsOf(const Json &person)
{
    Json facts = Json::array();
    const auto add = [&facts](const char *label, const std::string &value) {
        if (!value.empty()) facts.append(Json::object({{"label", label}, {"value", value}}));
    };
    const bool isDeceased = person["isDeceased"].boolean();
    add("Born", person["birthDate"].string());
    add("Died", person["deathDate"].string(isDeceased ? "Date unknown" : ""));
    if (const auto age = person["age"].maybeInteger()) add(isDeceased ? "Age at death" : "Age", std::to_string(*age));
    add("Birthplace", person["birthplace"].string());
    add("Sex", person["sex"].string());
    add("Gender", person["gender"].string());
    std::string aliases;
    for (const Json &alias : person["aliases"].items()) aliases += (aliases.empty() ? "" : ", ") + alias.string();
    add("Also known as", aliases);
    return facts;
}

} // namespace

void describePerson(Json &person)
{
    if (person["movieCount"].isNumber()) person.set("countText", countText(person["movieCount"].integer(), "movie", "movies"));
}

void describeProfile(Json &person)
{
    describePerson(person);
    Json kinds = Json::array();
    std::string first;
    for (const auto &[key, label, count] : kWorkKinds) {
        const std::int64_t works = person[count].integer();
        if (works > 0 && first.empty()) first = key;
        kinds.append(Json::object({{"key", key}, {"label", std::string(label) + " (" + std::to_string(works) + ")"}}));
    }
    person.set("facts", factsOf(person));
    person.set("creditKinds", std::move(kinds));
    person.set("creditKind", first.empty() ? std::string(kWorkKinds[0].key) : first);
}

void describeWork(Json &work)
{
    std::vector<std::string> roles;
    for (const Json &role : work["roles"].items()) roles.push_back(roleText(role));
    work.set("roleLine", dotted(roles));
}

} // namespace baander::client
