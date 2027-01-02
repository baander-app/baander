#include "baander/client/settings/sidebar.h"

#include "baander/client/base/text.h"
#include "baander/client/base/url.h"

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
            page("music-browse", "Browse", "compass", "/music/browse"),
        }),
        section("music-library", "Library", "navigation", {
            page("music-albums", "Albums", "disc", "/music/albums"),
            page("music-artists", "Artists", "user-round", "/music/artists"),
            page("music-songs", "Songs", "audio-lines", "/music/songs"),
            page("music-genres", "Genres", "tag", "/music/genres"),
        }),
        section("music-collections", "Collections", "navigation", {
            page("music-playlists", "Playlists", "list-music", "/music/playlists"),
            page("music-favorites", "Favorites", "star", "/music/favorites"),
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
            page("movies-browse", "Browse", "compass", "/movies/browse"),
        }),
        section("movies-library", "Library", "navigation", {
            page("movies-items", "All Movies", "layout-grid", "/movies/browse"),
            page("movies-people", "People", "user-round", "/movies/people"),
            page("movies-directors", "Directors", "clapperboard", "/movies/directors"),
            page("movies-genres", "Genres", "tag", "/movies/genres"),
        }),
        section("movies-collections", "Collections", "navigation", {
            page("movies-collections-page", "Collections", "library", "/movies/collections"),
            page("movies-favorites", "Favorites", "star", "/movies/favorites"),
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
            page("tv-browse", "Browse", "compass", "/tv/browse"),
        }),
        section("tv-library", "Library", "navigation", {
            page("tv-shows", "Shows", "layout-grid", "/tv/shows"),
        }),
    });
}

Json readingSidebar()
{
    return Json::array({
        section("ebooks-quick-jump", "Quick Jump", "navigation", {
            page("ebooks-home", "Home", "home", "/reading"),
        }),
        section("ebooks-library", "Library", "navigation", {
            page("ebooks-publications", "All Titles", "layout-grid", "/reading/publications"),
            page("ebooks-books", "Books", "book", "/reading/books"),
            page("ebooks-bookmarks", "Bookmarks", "bookmark", "/reading/bookmarks"),
        }),
    });
}

Json audiobooksSidebar()
{
    return Json::array({
        section("audiobooks-quick-jump", "Quick Jump", "navigation", {
            page("audiobooks-home", "Home", "home", "/audiobooks"),
        }),
        section("audiobooks-library", "Library", "navigation", {
            page("audiobooks-books", "All Audiobooks", "layout-grid", "/audiobooks/books"),
            page("audiobooks-authors", "Authors", "user-round", "/audiobooks/authors"),
            page("audiobooks-series", "Series", "layers", "/audiobooks/series"),
        }),
    });
}

Json podcastsSidebar()
{
    return Json::array({
        section("podcasts-quick-jump", "Quick Jump", "navigation", {
            page("podcasts-home", "Home", "home", "/podcasts"),
        }),
        section("podcasts-library", "Library", "navigation", {
            page("podcasts-shows", "All Shows", "layout-grid", "/podcasts/shows"),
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

constexpr std::string_view kYours = "-yours";

/** The last section of every medium. */
Json yoursSection(const std::string &mediaType)
{
    return section((mediaType + std::string(kYours)).c_str(), "Yours", "navigation", {
        page((mediaType + "-parties").c_str(), "Party rooms", "users", "/party/rooms"),
        page((mediaType + "-downloads").c_str(), "Downloads", "download", "/downloads"),
    });
}

Json librariesSection(const Json &libraries)
{
    Json items = Json::array();
    for (const Json &library : libraries.items()) {
        const std::string id = library["publicId"].string();
        Json item = page(id.c_str(), library["name"].string().c_str(), "folder", ("/tv/shows?library=" + percentEncoded(id)).c_str());
        item.member("config").set("library", id);
        items.append(std::move(item));
    }
    return Json::object({{"id", "tv-member-libraries"}, {"label", "TV libraries"}, {"type", "navigation"}, {"items", std::move(items)}});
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
    if (hasLibrary(libraries, "audiobook")) types.append("audiobooks");
    if (hasLibrary(libraries, "publication") || hasLibrary(libraries, "book")) types.append("ebooks");
    return types;
}

Json filledMediaTypes(const Json &libraries)
{
    static constexpr auto kLibraries = std::to_array<std::pair<std::string_view, std::string_view>>(
        {{"music", "music"}, {"movies", "movie"}, {"tv", "tv_show"}, {"podcasts", "podcast"}, {"audiobooks", "audiobook"}});
    Json types = Json::array();
    for (const auto &[type, library] : kLibraries) {
        if (hasLibrary(libraries, library)) types.append(type);
    }
    if (hasLibrary(libraries, "publication") || hasLibrary(libraries, "book")) types.append("ebooks");
    return types;
}

Json readingKinds(const Json &libraries)
{
    const bool books = hasLibrary(libraries, "book");
    return Json::object({{"issues", !books || hasLibrary(libraries, "publication")}, {"books", books}});
}

Json defaultSidebar(std::string_view mediaType)
{
    const auto with = [](Json sections, std::string_view medium) {
        sections.append(yoursSection(std::string(medium)));
        return sections;
    };
    if (mediaType == "movies") return with(moviesSidebar(), mediaType);
    if (mediaType == "tv") return with(tvSidebar(), mediaType);
    if (mediaType == "audiobooks") return with(audiobooksSidebar(), mediaType);
    if (mediaType == "ebooks") return with(readingSidebar(), mediaType);
    if (mediaType == "podcasts") return with(podcastsSidebar(), mediaType);
    if (mediaType == "concerts") return with(homeSidebar(std::string(mediaType)), mediaType);
    return with(musicSidebar(), "music");
}

Json sidebarOf(const Json &saved, std::string_view mediaType)
{
    const Json &sections = saved["sections"];
    return sections.items().empty() ? defaultSidebar(mediaType) : sections;
}

Json shownSidebar(Json sections, bool guest, const Json &tvLibraries)
{
    Json::Array &list = sections.mutableItems();
    if (guest) {
        for (Json &section : list) {
            for (Json &item : section.member("items").mutableItems()) {
                if (item["config"]["route"].string() != "/party/rooms") continue;
                item.set("label", "Party invitations").member("config").set("route", "/party/invitations");
            }
        }
    }
    if (!tvLibraries.empty()) {
        const auto yours = std::ranges::find_if(list, [](const Json &section) { return section["id"].string().ends_with(kYours); });
        list.insert(yours, librariesSection(tvLibraries));
    }
    return sections;
}

std::string sidebarPlace(std::string_view path)
{
    constexpr std::string_view kIssues = "/reading/issues/";
    return path.starts_with(kIssues) ? "/reading/publications/" + std::string(path.substr(kIssues.size())) : std::string(path);
}

Json pinnedLinks(bool admin)
{
    const auto link = [](const char *key, const char *label, const char *route) {
        return Json::object({{"key", key}, {"label", label}, {"icon", key}, {"route", route}});
    };
    Json links = Json::array({link("settings", "Settings", "/settings")});
    if (admin) links.append(link("admin", "Admin", "/admin"));
    return links;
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
