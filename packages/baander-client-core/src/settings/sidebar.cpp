#include "baander/client/settings/sidebar.h"

#include "baander/client/base/text.h"

#include <algorithm>
#include <array>
#include <initializer_list>
#include <string_view>
#include <utility>

namespace baander::client {

namespace {

Json page(const char *id, const char *label, const char *icon, const char *route)
{
    return Json::object({{"id", id}, {"type", "page_link"}, {"label", label}, {"icon", icon}, {"config", Json::object({{"route", route}})}});
}

Json section(const char *id, const char *label, const char *type, std::initializer_list<Json> items)
{
    return Json::object({{"id", id}, {"label", label}, {"type", type}, {"items", Json::array(items)}});
}

Json musicSidebar()
{
    return Json::array({
        section("music-quick-jump", "Quick Jump", "navigation", {
            page("music-home", "Home", "home", "/music"),
            page("music-browse", "Browse", "browse", "/music/browse"),
        }),
        section("music-library", "Library", "navigation", {
            page("music-albums", "Albums", "albums", "/music/albums"),
            page("music-artists", "Artists", "artists", "/music/artists"),
            page("music-songs", "Songs", "songs", "/music/songs"),
            page("music-genres", "Genres", "genres", "/music/genres"),
        }),
        section("music-collections", "Collections", "navigation", {
            page("music-playlists", "Playlists", "playlists", "/music/playlists"),
            page("music-favorites", "Favorites", "favorites", "/music/favorites"),
        }),
        section("music-discover", "Discover", "navigation", {
            page("music-radio", "Radio", "radio", "/music/radio"),
        }),
    });
}

Json moviesSidebar()
{
    return Json::array({
        section("movies-quick-jump", "Quick Jump", "navigation", {
            page("movies-home", "Home", "home", "/movies"),
            page("movies-browse", "Browse", "browse", "/movies/browse"),
        }),
        section("movies-library", "Library", "navigation", {
            page("movies-items", "All Movies", "browse", "/movies/browse"),
            page("movies-people", "People", "artists", "/movies/people"),
            page("movies-directors", "Directors", "artists", "/movies/directors"),
            page("movies-genres", "Genres", "genres", "/movies/genres"),
        }),
        section("movies-collections", "Collections", "navigation", {
            page("movies-collections-page", "Collections", "playlists", "/movies/collections"),
            page("movies-favorites", "Favorites", "favorites", "/movies/favorites"),
        }),
        section("movies-discover", "Discover", "navigation", {
            page("movies-recently-watched", "Recently Watched", "clock", "/movies/recent"),
        }),
    });
}

Json tvSidebar()
{
    return Json::array({
        section("tv-quick-jump", "Quick Jump", "navigation", {
            page("tv-home", "Home", "home", "/tv"),
            page("tv-browse", "Browse", "browse", "/tv/browse"),
        }),
        section("tv-library", "Library", "navigation", {
            page("tv-shows", "Shows", "browse", "/tv/shows"),
        }),
    });
}

/** A medium without pages beside its home. */
Json homeSidebar(const std::string &mediaType)
{
    return Json::array({section((mediaType + "-quick-jump").c_str(), "Quick Jump", "navigation", {
        page((mediaType + "-home").c_str(), "Home", "home", ('/' + mediaType).c_str()),
    })});
}

bool hasLibrary(const Json &libraries, std::string_view type)
{
    return std::ranges::any_of(libraries.items(), [type](const Json &library) { return library["type"].string() == type; });
}

std::unexpected<Failure> refused(std::string sentence)
{
    return client::refused("sidebar_item_invalid", std::move(sentence));
}

} // namespace

Json offeredMediaTypes(const Json &libraries)
{
    Json types = Json::array({"music", "movies", "tv"});
    if (hasLibrary(libraries, "podcast")) types.append("podcasts");
    return types;
}

Json filledMediaTypes(const Json &libraries)
{
    static constexpr auto kLibraries = std::to_array<std::pair<std::string_view, std::string_view>>(
        {{"music", "music"}, {"movies", "movie"}, {"tv", "tv_show"}, {"podcasts", "podcast"}});
    Json types = Json::array();
    for (const auto &[type, library] : kLibraries) {
        if (hasLibrary(libraries, library)) types.append(type);
    }
    return types;
}

Json defaultSidebar(std::string_view mediaType)
{
    if (mediaType == "movies") return moviesSidebar();
    if (mediaType == "tv") return tvSidebar();
    if (mediaType == "podcasts" || mediaType == "concerts" || mediaType == "ebooks") return homeSidebar(std::string(mediaType));
    return musicSidebar();
}

Json sidebarOf(const Json &saved, std::string_view mediaType)
{
    const Json &sections = saved["sections"];
    return sections.items().empty() ? defaultSidebar(mediaType) : sections;
}

std::expected<Json, Failure> withSidebarItem(Json sections, const std::string &sectionId, const Json &item, const std::string &itemId)
{
    const std::string label(trimmed(item["label"].string()));
    if (label.empty()) return refused("Enter a label for the new sidebar item.");
    const std::string type = item["type"].string("page_link");
    const std::string route(trimmed(item["route"].string()));
    const bool opensPanel = type == "panel_action";
    if (!opensPanel && route.empty()) return refused("Enter a route for the new sidebar item.");
    Json::Array &list = sections.mutableItems();
    const auto target = sectionId.empty() ? list.begin() : std::ranges::find(list, Json(sectionId), [](const Json &section) { return section["id"]; });
    if (target == list.end()) return refused("The sidebar has no section to add the item to.");
    Json config = Json::object();
    if (opensPanel) config.set("tab", item["tab"].string("queue"));
    else config.set("route", route);
    target->member("items").append(Json::object({
        {"id", type + "-custom-" + itemId},
        {"type", type},
        {"label", label},
        {"icon", item["icon"].string("home")},
        {"config", std::move(config)},
    }));
    return sections;
}

} // namespace baander::client
