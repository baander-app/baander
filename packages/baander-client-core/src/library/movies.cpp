#include "baander/client/library/movies.h"

#include "baander/client/base/text.h"
#include "baander/client/library/media_facts.h"

#include <algorithm>

namespace baander::client {

void describeMovie(Json &json)
{
    const auto movie = readMovie(json);
    if (!movie) return;
    describeVideos(json);
    describeExtras(json);
    describeDiscMenus(json);

    std::vector<std::string> genres;
    for (const Genre &genre : movie->genres) genres.push_back(genre.name);
    const std::string year = movie->year ? std::to_string(*movie->year) : std::string();
    const std::string rating = movie->rating ? ratingText(*movie->rating) : std::string();
    const std::string rated = rating.empty() ? rating : rating + " rating";
    const int minutes = movie->runtime.value_or(0);
    json.set("runtimeText", runtimeText(minutes));
    json.set("cardLine", dotted({year, rating}));
    json.set("listLine", dotted({year, rating, movie->progress.value_or(0) > 0 ? "In progress" : ""}));
    json.set("detailLine", dotted({year, runtimeText(minutes), rated}));
    json.set("minutesLine", dotted({year, minutes > 0 ? std::to_string(minutes) + " min" : std::string(), rated}));
    json.set("genreLine", dotted(genres));
    json.set("gridLine", dotted({year, join(genres, ", ")}));
}

void describeMovieGroup(Json &group)
{
    group.set("countText", countText(group["count"].integer(), "movie", "movies"));
}

void describeDiscovery(Json &discovery)
{
    if (discovery["featured"].isObject()) describeMovie(discovery.member("featured"));
    std::ranges::for_each(discovery.member("recentlyAdded").mutableItems(), describeMovie);
    std::ranges::for_each(discovery.member("genres").mutableItems(), describeMovieGroup);
    std::ranges::for_each(discovery.member("franchises").mutableItems(), describeMovieGroup);
}

} // namespace baander::client
