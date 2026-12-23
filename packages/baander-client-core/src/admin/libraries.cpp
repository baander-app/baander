#include "baander/client/admin/libraries.h"

#include "baander/client/admin/figures.h"
#include "baander/client/base/text.h"

#include <cstdint>
#include <optional>
#include <string>
#include <string_view>
#include <utility>

namespace baander::client {

namespace {

std::unexpected<Failure> refused(std::string message)
{
    return std::unexpected(failure("invalid_input", std::move(message)));
}

std::string entered(const Json &form, std::string_view field)
{
    return std::string(trimmed(form[field].string()));
}

/** Why the server would refuse this folder, or nothing. */
std::optional<std::string> problemOf(std::string_view path)
{
    const auto last = path.find_last_not_of("/\\");
    const std::string_view folder = path.substr(0, last == std::string_view::npos ? 0 : last + 1);
    if (folder.empty() || folder == ".") return "Library path cannot be empty.";
    if (!folder.starts_with('/')) return "Library path must be absolute.";
    if (folder.contains("..")) return "Library path cannot contain directory traversal sequences.";
    return {};
}

std::string textOf(const Json &value)
{
    return value.isString() ? value.string() : value.isNull() ? std::string() : value.dump();
}

} // namespace

std::expected<Json, Failure> libraryPath(const Json &form)
{
    std::string path = entered(form, "path");
    if (auto problem = problemOf(path)) return refused(std::move(*problem));
    return Json::object({{"path", std::move(path)}});
}

std::expected<Json, Failure> checkedPath(const Json &check)
{
    if (!check["valid"].boolean()) return std::unexpected(failure("path_invalid", check["error"].string("Invalid path")));
    return check;
}

std::expected<Json, Failure> newLibrary(const Json &form)
{
    const std::string name = entered(form, "name");
    if (name.empty() || entered(form, "path").empty()) return refused("Name and path are required.");
    auto library = libraryPath(form);
    if (!library) return library;
    library->set("name", name);
    library->set("type", form["type"]);
    if (std::string slug = entered(form, "slug"); !slug.empty()) library->set("slug", std::move(slug));
    return library;
}

std::expected<Json, Failure> changedLibrary(const Json &form)
{
    const std::string name = entered(form, "name");
    if (name.empty()) return refused("Name is required.");
    const std::string place = textOf(form["sortOrder"]);
    const auto order = trimmed(place).empty() ? std::optional<std::int64_t>(0) : enteredNumber(place).and_then([](const Json &number) { return number.maybeInteger(); });
    if (!order) return refused("Sort order must be a whole number.");
    return Json::object({{"name", name}, {"sortOrder", *order}});
}

Json libraryDraft(const Json &form)
{
    const Json &library = form["library"];
    const Json &server = form.contains("fresh") ? form["fresh"] : library;
    const auto field = [&](const char *name) {
        const Json &typed = form[name];
        const bool untouched = typed.isNull() || typed.string() == textOf(library[name]);
        return untouched ? textOf(server[name]) : typed.string();
    };
    return Json::object({{"name", field("name")}, {"sortOrder", field("sortOrder")}});
}

void describeLibrary(Json &library)
{
    if (!library.isObject()) return;
    const std::string type = library["type"].string();
    std::string label = type;
    if (const auto gap = label.find('_'); gap != std::string::npos) label[gap] = ' ';
    const std::string scan = library["scanStatus"].string();
    library.set("typeLabel", std::move(label));
    library.set("scanLabel", scan == "scanning" ? "Scanning" : scan == "completed" ? "Completed" : scan == "failed" ? "Failed" : "");
    library.set("scanning", scan == "scanning");
    library.set("matched", type == "movie" || type == "tv_show");
    library.set("hasIntros", type == "tv_show");
}

void describeLibraryStats(Json &stats)
{
    if (!stats.isObject()) return;
    Json facts = Json::array();
    const auto add = [&facts](const char *code, const char *label, std::string value) {
        facts.append(Json::object({{"code", code}, {"label", label}, {"value", std::move(value)}}));
    };
    add("songs", "Songs", groupedText(stats["songs"].integer()));
    add("albums", "Albums", groupedText(stats["albums"].integer()));
    add("artists", "Artists", groupedText(stats["artists"].integer()));
    add("genres", "Genres", groupedText(stats["genres"].integer()));
    add("totalSize", "Total Size", bytesText(stats["totalSize"].number()));
    add("totalDuration", "Duration", playingTimeText(stats["totalDuration"].number()));
    stats.set("facts", std::move(facts));
}

void describeScans(Json &scans)
{
    std::string message = "Scan dispatched for " + std::to_string(scans["dispatched"].integer()) + " libraries";
    const std::int64_t skipped = scans["skipped"].integer();
    if (skipped > 0) message += ", " + std::to_string(skipped) + " skipped (already scanning)";
    scans.set("message", std::move(message));
}

} // namespace baander::client
