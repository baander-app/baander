#include "baander/client/library/series.h"

#include "baander/client/base/url.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/library/named_routes.h"
#include "baander/client/library/viewing.h"

#include <algorithm>
#include <iterator>
#include <numeric>
#include <utility>

namespace baander::client {

namespace {

/** `Episode 5`, or the day it was on the air for one without a number. */
std::string numberText(const Episode &episode)
{
    const auto number = episode.episodeNumber ? episode.episodeNumber : episode.absoluteNumber;
    return number ? "Episode " + std::to_string(*number) : episode.airDate;
}

std::string seasonCount(const std::vector<SeasonTab> &tabs)
{
    const auto numbered = std::ranges::count_if(tabs, [](const SeasonTab &tab) { return tab.number > 0; });
    if (numbered > 0) return countText(numbered, "season", "seasons");
    return tabs.empty() ? std::string() : seasonName(0);
}

} // namespace

std::string seasonName(int number, std::string_view name)
{
    if (number == 0) return "Specials";
    return name.empty() ? "Season " + std::to_string(number) : std::string(name);
}

std::vector<SeasonTab> seasonTabs(const Series &series)
{
    std::vector<Season> seasons = series.seasons;
    std::ranges::stable_sort(seasons, {}, &Season::number);
    const auto firstNumbered = std::ranges::find_if(seasons, [](const Season &season) { return season.number > 0; });
    std::ranges::rotate(seasons, firstNumbered);

    std::vector<SeasonTab> tabs;
    const auto addUnseasoned = [&] {
        if (series.unseasonedCount == 0) return;
        tabs.push_back({.key = std::string(kUnseasoned), .label = "Unseasoned", .ownedCount = series.unseasonedCount, .totalCount = series.unseasonedCount});
    };
    bool specials = false;
    for (const Season &season : seasons) {
        if (season.number == 0 && !std::exchange(specials, true)) addUnseasoned();
        tabs.push_back({.key = season.publicId, .label = seasonName(season.number, season.name), .number = season.number,
                        .ownedCount = season.ownedCount, .totalCount = season.totalCount});
    }
    if (!specials) addUnseasoned();
    return tabs;
}

std::string openingSeason(const Series &series, const std::optional<ViewingItem> &nextEpisode)
{
    const std::vector<SeasonTab> tabs = seasonTabs(series);
    if (nextEpisode) {
        const auto next = std::ranges::find_if(tabs, [&season = nextEpisode->seasonNumber](const SeasonTab &tab) {
            return tab.key == kUnseasoned ? !season : season == tab.number;
        });
        if (next != tabs.end()) return next->key;
    }
    return tabs.empty() ? std::string() : tabs.front().key;
}

SeasonsBeside seasonsBeside(const Series &series, std::string_view season)
{
    std::vector<SeasonTab> tabs = seasonTabs(series);
    std::erase_if(tabs, [](const SeasonTab &tab) { return tab.number <= 0; });
    const auto place = std::ranges::find(tabs, season, &SeasonTab::key);
    if (place == tabs.end()) return {};
    const auto after = std::next(place);
    return {.before = place == tabs.begin() ? std::string() : std::prev(place)->key, .after = after == tabs.end() ? std::string() : after->key};
}

std::string seasonOf(const Episode &episode)
{
    return episode.seasonPublicId.empty() ? std::string(kUnseasoned) : episode.seasonPublicId;
}

const Episode *episodeToPlay(const std::vector<Episode> &episodes, std::string_view season, const std::optional<ViewingItem> &nextEpisode)
{
    const Episode *first = nullptr;
    const Episode *unwatched = nullptr;
    for (const Episode &episode : episodes) {
        if (seasonOf(episode) != season) continue;
        if (nextEpisode && nextEpisode->titleId == episode.publicId) return &episode;
        if (first == nullptr) first = &episode;
        if (unwatched == nullptr && !episode.watched) unwatched = &episode;
    }
    return unwatched == nullptr ? first : unwatched;
}

void describeSeries(Json &json)
{
    const auto series = readSeries(json);
    if (!series) return;
    describeExtras(json);
    const std::vector<SeasonTab> tabs = seasonTabs(*series);
    Json rows = Json::array();
    for (const SeasonTab &tab : tabs) {
        rows.append(Json::object({
            {"key", tab.key},
            {"label", tab.label},
            {"number", tab.number},
            {"ownedCount", tab.ownedCount},
            {"countText", std::to_string(tab.ownedCount) + " of " + std::to_string(tab.totalCount) + " episodes"},
        }));
    }
    const int owned = std::accumulate(tabs.begin(), tabs.end(), 0, [](int sum, const SeasonTab &tab) { return sum + tab.ownedCount; });
    json.set("tabs", std::move(rows));
    json.set("episodeCountText", owned > 0 ? countText(owned, "episode", "episodes") : std::string());
    json.set("seasonCountText", seasonCount(tabs));
}

void describeEpisode(Json &json)
{
    const auto episode = readEpisode(json);
    if (!episode) return;
    describeVideos(json);

    const std::string number = numberText(*episode);
    const std::string name = !episode->name.empty() ? episode->name : !number.empty() ? number : "Episode";
    const std::string label = episodeLabel(episode->seasonNumber, episode->episodeNumber, episode->absoluteNumber);
    const double position = resumePosition(episode->defaultVideoPublicId, episode->videos);
    const double progress = episode->progress.value_or(0);
    std::string state = episode->airDate;
    if (position > 0) state = "Resume at " + lengthText(position);
    else if (progress > 0 && progress < 1) state = "In progress";
    else if (episode->watched) state = "Watched";
    json.set("displayName", name);
    json.set("label", label);
    json.set("numberText", number);
    json.set("placeLine", dotted({episode->seasonNumber ? *episode->seasonNumber == 0 ? seasonName(0) : "Season " + std::to_string(*episode->seasonNumber) : std::string(), number}));
    json.set("stateText", state);
    json.set("seasonKey", seasonOf(*episode));
    json.set("fileName", dotted({episode->seriesName, episode->seasonNumber && episode->episodeNumber ? label : std::string(), name}));
}

void describeEpisodesOf(Json &json, const Json::Array &episodeRows, const Json::Array &upNext)
{
    const auto series = readSeries(json);
    if (!series) return;
    std::vector<Episode> episodes;
    for (const Json &row : episodeRows) {
        if (auto episode = readEpisode(row)) episodes.push_back(*std::move(episode));
    }
    const auto inSeries = [&](const Json &row) { return std::ranges::contains(episodes, row["titleId"].string(), &Episode::publicId); };
    const auto row = std::ranges::find_if(upNext, inSeries);
    const auto next = row == upNext.end() ? std::nullopt : readViewingItem(*row);
    json.set("nextEpisode", row == upNext.end() ? Json() : *row);
    json.set("opensAt", openingSeason(*series, next));
    for (Json &tab : json.member("tabs").mutableItems()) {
        const Episode *plays = episodeToPlay(episodes, tab["key"].string(), next);
        tab.set("playsEpisodeId", plays == nullptr ? std::string() : plays->publicId);
    }
}

SeriesPage::SeriesPage(Loop &loop, ApiClient &api, LiveUpdates &live) : series_(loop, api, live), upNext_(loop, api, live)
{
    for (Resource *part : {&series_, &upNext_}) scope_.connect(part->changed, [this] { changed(); });
}

void SeriesPage::open(const std::string &seriesId)
{
    upNext_.open(upNextRequest());
    series_.open({
        .path = seriesId.empty() ? std::string() : "/api/tv/series/" + percentEncoded(seriesId),
        .families = {"catalog"},
        .describeValue = describeSeries,
        .sampleEvery = seconds(30),
        .failure = "Failed to load series.",
    });
}

void SeriesPage::tell(WatchCommand command)
{
    for (Resource *part : {&series_, &upNext_}) client::tell(*part, command);
}

ResourceState SeriesPage::state() const
{
    ResourceState state = series_.state();
    const auto series = readSeries(state.value);
    if (!series) return state;
    std::optional<ViewingItem> next;
    for (const Json &row : upNext_.state().rows) {
        const auto item = readViewingItem(row);
        // The row names its series, but not by an id.
        if (next || !item || item->titleKind != "episode" || item->seriesTitle != series->name) continue;
        next = item;
        state.value.set("nextEpisode", row);
    }
    state.value.set("opensAt", upNext_.state().loading ? Json() : Json(openingSeason(*series, next)));
    return state;
}

} // namespace baander::client
