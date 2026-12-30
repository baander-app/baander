#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/resource.h"
#include "baander/client/live/live_updates.h"
#include "baander/client/media/viewing.h"

#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** The key of the tab with the episodes that have no season. The others have their season's id. */
inline constexpr std::string_view kUnseasoned = "unseasoned";

/** `Specials` for season 0, else its name or `Season 2`. */
std::string seasonName(int number, std::string_view name = {});

struct SeasonTab
{
    std::string key;
    std::string label;
    int number = 0;
    int ownedCount = 0;
    int totalCount = 0;

    friend bool operator==(const SeasonTab &, const SeasonTab &) = default;
};

/** The numbered seasons in their order, then the episodes without a season, then the specials. */
std::vector<SeasonTab> seasonTabs(const Series &series);
/**
 * The tab a series opens at: the season of the episode to go on with, else the first numbered season,
 * then the episodes without a season, then the specials.
 */
std::string openingSeason(const Series &series, const std::optional<ViewingItem> &nextEpisode);
/** The keys of the numbered seasons before and after one, each empty where there is none. */
struct SeasonsBeside
{
    std::string before;
    std::string after;

    friend bool operator==(const SeasonsBeside &, const SeasonsBeside &) = default;
};

/** The specials and the episodes without a season stand in no order with the numbered seasons, so nothing is beside them. */
SeasonsBeside seasonsBeside(const Series &series, std::string_view season);
/** The tab that lists an episode. */
std::string seasonOf(const Episode &episode);
/** The episode a tab offers to play: the one to go on with, else its first unwatched one, else its first. */
const Episode *episodeToPlay(const std::vector<Episode> &episodes, std::string_view season, const std::optional<ViewingItem> &nextEpisode);

/** Each adds what a page says about the row to the server's members; the package's README lists them. */
void describeSeries(Json &series);
void describeEpisode(Json &episode);
/**
 * Adds what all its episodes and the rows to go on with say about a described series: `nextEpisode` and
 * `opensAt`, as in SeriesPage, `playsEpisodeId`, the episode that the series offers to play, and to each of
 * its tabs the one that the tab offers. The rows of the episodes in progress stand before those to watch
 * next, where the server leaves out every series that has one in progress.
 */
void describeEpisodesOf(Json &series, const Json::Array &episodes, const Json::Array &goOn);

/**
 * One series with the episode that the member goes on with, for the page of a series. The value of its state
 * is the described series with `nextEpisode`, the row of the episode in progress or else of the one to watch
 * next, and `opensAt`, the tab the page opens at, which is null until those have been read.
 */
class SeriesPage
{
public:
    /** All three have to outlive it. */
    SeriesPage(Loop &loop, ApiClient &api, LiveUpdates &live);

    void open(const std::string &seriesId);
    void tell(WatchCommand command);

    ResourceState state() const;
    Signal<> changed;

private:
    std::optional<Json> rowToGoOnWith(const std::string &name) const;

    Resource series_;
    /** The server lists a series with an episode in progress here, and not among those to watch next. */
    Resource begun_;
    Resource upNext_;
    Scope scope_;
};

} // namespace baander::client
