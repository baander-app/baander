#include "baander/client/library/search.h"

#include "baander/client/admin/figures.h"
#include "baander/client/base/text.h"
#include "baander/client/library/audiobooks.h"
#include "baander/client/library/books.h"
#include "baander/client/library/movies.h"
#include "baander/client/library/music.h"
#include "baander/client/library/named_routes.h"
#include "baander/client/library/page_search.h"
#include "baander/client/library/people.h"
#include "baander/client/library/podcasts.h"
#include "baander/client/library/reading.h"

#include <algorithm>
#include <string>

namespace baander::client {

SearchedLists::SearchedLists(Loop &loop, ApiClient &api, LiveUpdates &live, std::vector<SearchedList> lists)
{
    for (SearchedList &list : lists) {
        Resource &resource = parts_.emplace_back(std::move(list.name), loop, api, live).resource;
        scope_.connect(resource.changed, [this] { changed(); });
        resource.setShown(true);
        resource.open(std::move(list.request));
    }
}

void SearchedLists::tell(WatchCommand command)
{
    each([command](Resource &list) { client::tell(list, command); });
}

void SearchedLists::each(const std::function<void(Resource &list)> &call)
{
    for (Part &part : parts_) call(part.resource);
}

ResourceState SearchedLists::state() const
{
    ResourceState state{.value = Json::object()};
    for (const auto &[name, resource] : parts_) {
        const ResourceState &part = resource.state();
        state.loading = state.loading || part.loading;
        state.outdated = state.outdated || part.outdated;
        state.newerHeld = state.newerHeld || part.newerHeld;
        if (!state.failure) state.failure = part.failure;
        state.total += static_cast<std::int64_t>(part.rows.size());
        state.value.set(name, part.rows).set(name + "Total", part.total);
    }
    return state;
}

std::vector<SearchedList> musicSearch(const Json &parameters)
{
    const std::string words(trimmed(parameters["q"].string()));
    const auto list = [&](const char *name, const char *path, void (*describe)(Json &)) -> SearchedList {
        return {name, {
            .path = words.empty() ? "" : path,
            .parameters = Json::object({{"q", words}, {"limit", parameters[name].integer(20)}}),
            .families = {"catalog"},
            .describeRow = describe,
            .failure = "Could not search music. Try again.",
        }};
    };
    return {list("artists", "/api/artists/", describeArtist), list("albums", "/api/albums/", describeAlbum), list("songs", "/api/songs/", describeSong)};
}

std::vector<SearchedList> readingSearch(const Json &parameters)
{
    const std::string words = searchedWords(parameters["q"].string());
    const auto list = [&](const char *name, const char *path, void (*describe)(Json &, const DateWords &)) -> SearchedList {
        return {name, {
            .path = words.empty() ? "" : path,
            .parameters = Json::object({{"q", words}, {"limit", parameters[name].integer(12)}}),
            // The rows have the member's positions. A change of the catalog reaches this family too.
            .families = {"activity"},
            .describeRow = [describe, dates = dateWordsOf(parameters["dates"])](Json &row) { describe(row, dates); },
            .failure = "Titles and issues could not be searched.",
        }};
    };
    return {list("titles", "/api/reading/publications", describePublication), list("issues", "/api/reading/issues", describeIssue)};
}

std::string readingSearchMessage(const ResourceState &state, const Json &parameters)
{
    const std::string words = searchedWords(parameters["q"].string());
    if (words.empty() || state.loading || state.failure || !state.value["issues"].empty()) return {};
    return state.value["titles"].empty() ? "No titles or issues for “" + words + "”." : "Add a date, a week, a number or the name of a story to find an issue.";
}

std::vector<SearchedList> audiobookSearch(const Json &parameters)
{
    const std::string words = searchedWords(parameters["q"].string());
    const auto list = [&](const char *name, const char *path, const char *family, void (*describe)(Json &)) -> SearchedList {
        return {name, {
            .path = words.empty() ? "" : path,
            .parameters = Json::object({{"q", words}, {"limit", parameters[name].integer(12)}}),
            .families = {family},
            .describeRow = describe,
            .failure = "Audiobooks could not be searched.",
        }};
    };
    return {
        // The books have the member's place. A change of the catalog reaches this family too.
        list("books", "/api/audiobooks", "activity", describeAudiobook),
        list("authors", "/api/audiobooks/authors", "catalog", describeAudiobookGroup),
        list("series", "/api/audiobooks/series", "catalog", describeAudiobookGroup),
    };
}

std::vector<SearchedList> bookSearch(const Json &parameters)
{
    const std::string words = searchedWords(parameters["q"].string());
    const auto list = [&](const char *name, const char *path, const char *family, void (*describe)(Json &)) -> SearchedList {
        return {name, {
            .path = words.empty() ? "" : path,
            .parameters = Json::object({{"q", words}, {"limit", parameters[name].integer(12)}}),
            .families = {family},
            .describeRow = describe,
            .failure = "Books could not be searched.",
        }};
    };
    return {
        // The books have the member's place. A change of the catalog reaches this family too.
        list("books", "/api/books", "activity", describeBook),
        list("authors", "/api/books/authors", "catalog", describeBookGroup),
        list("series", "/api/books/series", "catalog", describeBookGroup),
    };
}

std::vector<SearchedList> podcastSearch(const Json &parameters)
{
    const std::string words = searchedWords(parameters["q"].string());
    const auto list = [&](const char *name, int most, const char *path, const char *family, std::function<void(Json &)> describe) -> SearchedList {
        return {name, {
            .path = words.empty() ? "" : path,
            .parameters = Json::object({{"q", words}, {"limit", parameters[name].integer(most)}}),
            .families = {family},
            .describeRow = std::move(describe),
            .failure = "Podcasts could not be searched.",
        }};
    };
    return {
        list("shows", 12, "/api/podcasts/shows", "catalog", describePodcastShow),
        // The episodes have the member's place. A change of the catalog reaches this family too.
        list("episodes", 50, "/api/podcasts/episodes", "activity",
             [dates = dateWordsOf(parameters["dates"])](Json &episode) { describePodcastEpisode(episode, dates); }),
    };
}

std::string podcastSearchMessage(const ResourceState &state)
{
    const auto shown = static_cast<std::int64_t>(state.value["episodes"].size());
    const std::int64_t total = state.value["episodesTotal"].integer();
    if (total <= shown) return {};
    return "These are the newest " + groupedText(shown) + " of " + groupedText(total) + " episodes. Add a word to find fewer.";
}

ResourceRequest movieSearch()
{
    return {
        .path = "/api/movies/search",
        .families = {"catalog"},
        .describeValue = [](Json &found) {
            const auto describe = [&found](const char *name, void (*describeRow)(Json &)) {
                if (!found[name].isArray()) found.set(name, Json::array());
                std::ranges::for_each(found.member(name).mutableItems(), describeRow);
            };
            describe("movies", describeMovie);
            describe("people", describePerson);
            describe("franchises", describeMovieGroup);
            describe("collections", describeMovieGroup);
        },
        .sampleEvery = seconds(30),
        .failure = "Could not search movies. Try again.",
    };
}

} // namespace baander::client
