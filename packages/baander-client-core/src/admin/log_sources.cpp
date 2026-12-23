#include "baander/client/admin/log_sources.h"

#include "baander/client/admin/figures.h"
#include "baander/client/base/text.h"

#include <algorithm>
#include <array>
#include <cctype>
#include <map>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

constexpr auto kServiceTitles = std::to_array<Label>({
    {"execution", "Execution workers"},
    {"control", "Control workers"},
    {"web", "Web application logs"},
    {"app", "Application container"},
    {"gateway", "Gateway"},
    {"postgres", "PostgreSQL"},
    {"redis", "Redis"},
    {"pooler", "Database connection pool"},
    {"pooler-credentials", "Pool credentials"},
    {"vite", "Frontend development server"},
    {"nginx", "Frontend web server"},
    {"docker", "Docker"},
});

constexpr auto kStatusLabels = std::to_array<Label>({
    {"gap", "History incomplete"},
    {"following", "Collecting logs"},
    {"catching_up", "Collecting earlier logs"},
    {"archived", "Retained archive"},
    {"ready", "Ready to collect"},
    {"error", "Collection error"},
});

bool isUnavailable(const Json &source) { return !source["available"].boolean(true); }

bool isFile(const Json &source)
{
    const std::string kind = source["kind"].string();
    return kind == "file" || kind == "archive" || kind == "gzip" || kind == "zip";
}

bool isDockerDaemon(const Json &source)
{
    const std::string kind = source["kind"].string();
    return source["service"].string() == "docker"
        && (kind == "daemon" || (kind == "collector" && source["name"].string().ends_with(":docker")));
}

bool isHexadecimal(std::string_view text, std::size_t shortest)
{
    return text.size() >= shortest && text.size() <= 64
        && std::ranges::all_of(text, [](char c) { return std::isxdigit(static_cast<unsigned char>(c)) != 0; });
}

/** The first digits of the container's id at the end of a collector's name, after `:container:` for example. */
std::string containerIn(std::string_view name, std::string_view marker)
{
    const auto at = name.rfind(marker);
    if (at == std::string_view::npos || !isHexadecimal(name.substr(at + marker.size()), 12)) return {};
    return std::string(name.substr(at + marker.size(), 8));
}

/** The names in a path of a Unix or a Windows computer. */
std::vector<std::string> pathParts(std::string path)
{
    std::ranges::replace(path, '\\', '/');
    std::vector<std::string> parts;
    for (const std::string_view part : split(path, '/')) parts.emplace_back(part);
    return parts;
}

std::string baseName(const std::string &path)
{
    const std::string last = pathParts(path).back();
    return last.empty() ? path : last;
}

std::string lastEight(const std::string &id)
{
    return "ID " + id.substr(id.size() > 8 ? id.size() - 8 : 0);
}

std::string groupOf(const Json &source)
{
    const std::string kind = source["kind"].string();
    if (kind == "collector") return "Log collector";
    const std::string service(trimmed(source["service"].string()));
    if (!service.empty()) return labelIn(kServiceTitles, service);
    if (kind == "container") return "Containers";
    return isFile(source) ? "Log files" : "Other log sources";
}

std::string labelOf(const Json &source)
{
    const std::string kind = source["kind"].string();
    const std::string shortId = lastEight(source["id"].string());
    if (isDockerDaemon(source)) return "Docker daemon";
    if (kind == "collector") return "Final collection check";
    if (kind == "daemon") return "Log daemon";
    if (kind == "container") {
        std::string id = source["container"].string().substr(0, 8);
        if (id.empty()) id = containerIn(source["name"].string(), ":container:");
        if (id.empty()) return "Container log · " + shortId;
        const std::string stream = source["stream"].string();
        return (stream == "stdout" ? "Standard output " : stream == "stderr" ? "Standard error " : "Container ") + id;
    }
    if (!isFile(source)) return "Log source · " + shortId;
    // Rotated files of one name are told apart by the hashed folder that holds them.
    const std::string file = source["archive"].maybeString().value_or(source["name"].string());
    std::vector<std::string> folders = pathParts(file);
    folders.pop_back();
    const auto hashed = std::find_if(folders.rbegin(), folders.rend(), [](const std::string &name) { return isHexadecimal(name, 16); });
    return baseName(source["member"].maybeString().value_or(file)) + " · " + (hashed == folders.rend() ? shortId : "Folder " + hashed->substr(0, 8));
}

std::string statusOf(const Json &source)
{
    if (isUnavailable(source)) return source["retainedFrom"].maybeString() ? "Unavailable · retained logs" : "Unavailable";
    return labelIn(kStatusLabels, source["status"].string(), "Status unknown");
}

std::string summaryOf(const Json &source)
{
    const std::string status = statusOf(source);
    const std::string kind = source["kind"].string();
    if (isDockerDaemon(source)) return status;
    if (kind == "collector") {
        const std::string container = containerIn(source["name"].string(), ":checkpoint:");
        return container.empty() ? "Collection failed · " + lastEight(source["id"].string()) : "Container " + container + " · Failed";
    }
    if (source["member"].maybeString()) {
        const auto archive = source["archive"].maybeString();
        return status + " · " + (archive ? baseName(*archive) : "Archive member");
    }
    if (kind == "file") return "Log file · " + status;
    return isFile(source) ? "Compressed log · " + status : status;
}

std::string descriptionOf(const Json &source)
{
    std::vector<std::string> lines{
        source["name"].string(),
        "Node: " + source["node"].string(),
        "Kind: " + source["kind"].string(),
        "Format: " + source["format"].string(),
        "Size: " + bytesText(source["size"].number()),
    };
    constexpr std::array<std::pair<const char *, const char *>, 8> kOptional{{
        {"Service", "service"}, {"Stream", "stream"}, {"Container", "container"}, {"Archive", "archive"}, {"Member", "member"},
        {"Collected", "lastCollectedAt"}, {"Retained since", "retainedFrom"}, {"Error", "error"},
    }};
    for (const auto &[label, member] : kOptional) {
        if (const auto text = source[member].maybeString()) lines.push_back(std::string(label) + ": " + *text);
    }
    return withoutTerminalCodes(join(lines, "\n"));
}

/** The sources by the title of their group, without regard to case. */
class Groups
{
public:
    void add(const Json &source, const std::string &title) { groups_[{lowered(title), title}].push_back(source); }

    Json json() const
    {
        Json list = Json::array();
        for (const auto &[key, sources] : groups_) list.append(Json::object({{"title", withoutTerminalCodes(key.second)}, {"sources", sources}}));
        return list;
    }

private:
    std::map<std::pair<std::string, std::string>, Json::Array> groups_;
};

Json cleanReasons(const Json &reasons)
{
    Json::Array clean;
    for (const Json &reason : reasons.items()) {
        Json text = withoutTerminalCodes(reason.string());
        if (std::ranges::find(clean, text) == clean.end()) clean.push_back(std::move(text));
    }
    return clean;
}

Json issue(const std::string &title, const Json &reasons)
{
    return Json::object({{"title", withoutTerminalCodes(title)}, {"reasons", cleanReasons(reasons)}});
}

} // namespace

void describeLogSources(Json &inventory)
{
    const Json &coverage = inventory["coverage"];
    Json issues = Json::array();
    if (!coverage["reasons"].empty()) issues.append(issue("Source inventory", coverage["reasons"]));
    for (const Json &node : inventory["nodes"].items()) {
        if (node["status"].string() != "unreachable") continue;
        issues.append(issue("Collection host: " + node["id"].string(), Json::array({"This host is unreachable."})));
    }
    Groups available;
    Groups unavailable;
    std::int64_t unavailableCount = 0;
    for (Json source : inventory["items"].items()) {
        const std::string label = labelOf(source);
        if (!source["issues"].empty()) {
            issues.append(issue(label + " · " + source["node"].string() + " · " + source["name"].string(), source["issues"]));
        }
        source.set("label", withoutTerminalCodes(label));
        source.set("summary", withoutTerminalCodes(summaryOf(source)));
        source.set("description", descriptionOf(source));
        unavailableCount += isUnavailable(source) ? 1 : 0;
        (isUnavailable(source) ? unavailable : available).add(source, groupOf(source));
    }
    inventory = Json::object({
        {"count", inventory["items"].size()},
        {"unavailableCount", unavailableCount},
        {"available", available.json()},
        {"unavailable", unavailable.json()},
        {"channels", inventory["channels"].isArray() ? inventory["channels"] : Json::array()},
        {"complete", coverage["complete"].boolean(true)},
        {"issues", std::move(issues)},
    });
}

} // namespace baander::client
