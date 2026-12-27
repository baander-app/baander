#include "baander/client/library/radio.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/library/named_routes.h"

#include <algorithm>
#include <cmath>
#include <map>
#include <ranges>
#include <set>
#include <string_view>
#include <tuple>
#include <utility>

namespace baander::client {

namespace {

constexpr std::size_t kStationsPerRequest = 100;

std::string genresOf(const Json &station, std::size_t most)
{
    std::vector<std::string> genres;
    for (const Json &genre : station["genres"].items() | std::views::take(most)) genres.push_back(genre.string());
    return join(genres, ", ");
}

std::string bitrateOf(double kilobits)
{
    if (!std::isfinite(kilobits) || kilobits <= 0) return {};
    if (kilobits < 1000) return std::to_string(std::lround(kilobits)) + " kbps";
    const long tenths = std::lround(kilobits / 100);
    return std::to_string(tenths / 10) + '.' + std::to_string(tenths % 10) + " Mbps";
}

std::string codeOf(const Json &row, const char *name)
{
    return uppered(row[name].string());
}

std::string subscriptionPath(const std::string &country)
{
    return "/api/radio/subscriptions/" + percentEncoded(uppered(country));
}

} // namespace

void describeStation(Json &station)
{
    const Json &stream = station["streams"].at(0);
    const std::string format = uppered(stream["format"].string());
    const std::string bitrate = bitrateOf(stream["bitrate"].number());
    station.set("streamText", dotted({station["language"].string(), format, bitrate, genresOf(station, 3)}));
    const std::string known = format == "UNKNOWN" ? std::string() : format;
    station.set("formatText", known.empty() || bitrate.empty() ? known + bitrate : known + ' ' + bitrate);
    station.set("placeText", dotted({station["country"].string(), genresOf(station, 2)}));
}

RadioCountries::RadioCountries(Loop &loop, ApiClient &api, LiveUpdates &live, OwnChanges &changes)
    : countries_(loop, api, live), subscriptions_(loop, api, live)
{
    changes.follow(subscriptions_, scope_);
    for (Resource *part : {&countries_, &subscriptions_}) scope_.connect(part->changed, [this] { changed(); });
}

void RadioCountries::open()
{
    countries_.open({.path = "/api/radio/countries", .families = {"radio"}, .failure = "The countries could not be loaded."});
    subscriptions_.open({.path = "/api/radio/subscriptions", .families = {"radio"}, .failure = "Your subscriptions could not be loaded."});
}

void RadioCountries::tell(WatchCommand command)
{
    const bool onlySome = command == WatchCommand::Retry && (countries_.state().failure || subscriptions_.state().failure);
    for (Resource *part : {&countries_, &subscriptions_}) {
        if (!onlySome || part->state().failure) client::tell(*part, command);
    }
}

ResourceState RadioCountries::state() const
{
    const ResourceState &subscriptions = subscriptions_.state();
    std::map<std::string, Json> sources;
    std::set<std::string> fetched;
    for (const Json &subscription : subscriptions.rows) {
        const std::string code = codeOf(subscription, "countryCode");
        if (!subscription["lastSyncedAt"].string().empty()) fetched.insert(code);
    }
    Json codes = Json::array();
    Json awaited = Json::array();
    for (const Json &subscription : subscriptions.rows) {
        const std::string code = codeOf(subscription, "countryCode");
        if (code.empty() || !sources.emplace(code, subscription["sourceId"]).second) continue;
        codes.append(code);
        if (!fetched.contains(code)) awaited.append(code);
    }

    ResourceState state = countries_.state();
    state.loading = state.loading || subscriptions.loading;
    state.outdated = state.outdated || subscriptions.outdated;
    state.newerHeld = state.newerHeld || subscriptions.newerHeld;
    for (Json &country : state.rows) {
        const std::string code = codeOf(country, "code");
        const auto source = sources.find(code);
        country.set("code", code);
        country.set("stationsText", countText(country["station_count"].integer(), "station", "stations"));
        country.set("subscribed", source != sources.end());
        country.set("sourceId", source != sources.end() ? source->second : Json());
    }
    std::ranges::stable_sort(state.rows, {}, [](const Json &country) {
        return std::tuple(!country["subscribed"].boolean(), -country["station_count"].integer(), lowered(country["name"].string()));
    });
    state.value = Json::object({
        {"subscribed", std::move(codes)},
        {"awaited", std::move(awaited)},
        {"subscriptionsKnown", !subscriptions.loading && !subscriptions.failure},
        {"subscriptionsFailure", subscriptions.failure ? subscriptions.failure->message : ""},
    });
    return state;
}

StarredStations::StarredStations(Loop &loop, ApiClient &api, LiveUpdates &live, OwnChanges &changes)
    : loop_(loop), api_(api), live_(live), starred_(loop, api, live)
{
    changes.follow(starred_, scope_);
    scope_.connect(starred_.changed, [this] {
        if (!starred_.state().loading) readStations();
        changed();
    });
}

void StarredStations::open()
{
    starred_.open({.path = "/api/radio/starred", .families = {"radio"}, .failure = "Your starred stations could not be loaded."});
}

void StarredStations::tell(WatchCommand command)
{
    if (command == WatchCommand::Show || command == WatchCommand::Hide) shown_ = command == WatchCommand::Show;
    const bool onlySome = command == WatchCommand::Retry && state().failure;
    client::tell(starred_, onlySome && !starred_.state().failure ? WatchCommand::Show : command);
    for (const auto &part : stations_) {
        if (!onlySome || part->state().failure) client::tell(*part, command);
    }
}

void StarredStations::readStations()
{
    std::vector<std::string> ids;
    for (const Json &star : starred_.state().rows) ids.push_back(star["stationId"].string());
    if (starred_.state().failure || asked_ == ids) return;
    asked_ = std::move(ids);

    const std::size_t parts = (asked_.size() + kStationsPerRequest - 1) / kStationsPerRequest;
    stations_.resize(std::min(parts, stations_.size()));
    for (std::size_t part = 0; part < parts; ++part) {
        if (part == stations_.size()) {
            auto &added = stations_.emplace_back(std::make_unique<Resource>(loop_, api_, live_));
            added->setShown(shown_);
            scope_.connect(added->changed, [this] { changed(); });
        }
        std::vector<std::string> some;
        for (const std::string &id : asked_ | std::views::drop(part * kStationsPerRequest) | std::views::take(kStationsPerRequest)) some.push_back(id);
        stations_[part]->open({
            .path = "/api/radio/stations",
            .parameters = Json::object({{"publicIds", join(some, ",")}, {"limit", some.size()}, {"offset", 0}}),
            .families = {"radio"},
            .describeRow = describeStation,
            .failure = "The stations could not be loaded.",
        });
    }
}

ResourceState StarredStations::state() const
{
    ResourceState state;
    state.failure = starred_.state().failure;
    state.outdated = starred_.state().outdated;
    std::map<std::string, const Json *> known;
    bool reads = false;
    for (const auto &part : stations_) {
        reads = reads || part->state().loading;
        state.outdated = state.outdated || part->state().outdated;
        if (!state.failure) state.failure = part->state().failure;
        for (const Json &station : part->state().rows) known.emplace(station["publicId"].string(), &station);
    }
    if (!state.failure) {
        for (const std::string &id : asked_) {
            if (const auto station = known.find(id); station != known.end()) state.rows.push_back(*station->second);
        }
    }
    state.total = static_cast<std::int64_t>(state.rows.size());
    state.loading = starred_.state().loading || (reads && state.rows.empty());
    return state;
}

void RadioChanges::subscribe(const std::string &country, Report report)
{
    subscriptions.send(jsonRequest("POST", "/api/radio/subscriptions", Json::object({{"countryCode", uppered(country)}})),
                       "The subscription could not be changed.", std::move(report));
}

void RadioChanges::unsubscribe(const std::string &country, const std::string &source, Report report)
{
    ApiRequest request = jsonRequest("DELETE", subscriptionPath(country), Json::object({{"sourceId", source}}));
    subscriptions.send(std::move(request), "The subscription could not be changed.", std::move(report));
}

void RadioChanges::updateStations(const std::string &country, const std::string &name, Report report)
{
    // The server says by a live change when the stations are there.
    subscriptions.send(jsonRequest("POST", subscriptionPath(country) + "/refresh", Json::object()), "The stations could not be updated.",
                       [name, report = std::move(report)](std::expected<Json, Failure> outcome) {
        if (!outcome) return report(std::move(outcome));
        report(Json::object({{"message", "The stations of " + name + " are being updated."}}));
    }, [](Resource &, const Json &) {});
}

void RadioChanges::star(const std::string &station, bool starred, Report report)
{
    ApiRequest request = deleteRequest("/api/radio/starred/" + percentEncoded(station));
    if (starred) request = jsonRequest("POST", "/api/radio/starred", Json::object({{"stationId", station}}));
    stars.send(std::move(request), "The starred stations could not be changed.", std::move(report));
}

} // namespace baander::client
