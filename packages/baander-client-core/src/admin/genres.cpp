#include "baander/client/admin/genres.h"

#include "baander/client/base/text.h"

#include <cstddef>
#include <map>
#include <optional>
#include <ranges>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

std::optional<std::string> entered(const Json &form, std::string_view field)
{
    return Json(trimmed(form[field].string())).maybeString();
}

/** `rock · 12345678... · Music` */
std::string detailOf(const Json &genre, const std::string &parent)
{
    const std::string slug = genre["slug"].string();
    const auto mbid = genre["mbid"].maybeString();
    return (slug.empty() ? "" : slug + " · ") + (mbid ? mbid->substr(0, 8) + "..." : "-") + " · " + (parent.empty() ? "-" : parent);
}

} // namespace

std::expected<Json, Failure> genreEntry(const Json &form)
{
    const auto name = entered(form, "name");
    const auto slug = entered(form, "slug");
    if (!name || !slug) return std::unexpected(failure("missing_parameter", "Name and slug are required."));
    return Json::object({{"name", *name}, {"slug", *slug}, {"parentId", entered(form, "parentId")}, {"mbid", entered(form, "mbid")}});
}

Json::Array describeGenres(const Json::Array &genres)
{
    std::map<std::string, std::size_t> places;
    for (std::size_t i = 0; i < genres.size(); ++i) places.emplace(genres[i]["publicId"].string(), i);
    Json::Array described = genres;
    std::vector<std::vector<std::size_t>> children(genres.size());
    std::vector<std::size_t> first;
    for (std::size_t i = 0; i < genres.size(); ++i) {
        const auto parent = places.find(genres[i]["parentId"].string());
        const bool known = parent != places.end();
        (known ? children[parent->second] : first).push_back(i);
        described[i].set("detailText", detailOf(genres[i], known ? genres[parent->second]["name"].string() : std::string()));
    }
    // After the genres without a parent all others follow, of which those with a place already are left out.
    for (std::size_t i = 0; i < genres.size(); ++i) first.push_back(i);

    int placed = 0;
    std::vector<std::pair<std::size_t, int>> next;
    for (const std::size_t top : first) {
        next.emplace_back(top, 0);
        while (!next.empty()) {
            const auto [genre, depth] = next.back();
            next.pop_back();
            if (described[genre].contains("treePlace")) continue;
            described[genre].set("depth", depth);
            described[genre].set("treePlace", placed++);
            for (const std::size_t child : std::views::reverse(children[genre])) next.emplace_back(child, depth + 1);
        }
    }
    return described;
}

} // namespace baander::client
