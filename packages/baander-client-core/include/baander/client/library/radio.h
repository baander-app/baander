#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/own_changes.h"
#include "baander/client/library/resource.h"
#include "baander/client/live/live_updates.h"

#include <memory>
#include <string>
#include <vector>

namespace baander::client {

/** `streamText`, its language, format, bitrate and genres, and `placeText`, its country and genres. */
void describeStation(Json &station);

/** The countries whose stations the server can bring, and which of them the member has subscribed to. */
class RadioCountries
{
public:
    /** All three have to outlive it. */
    RadioCountries(Loop &loop, ApiClient &api, LiveUpdates &live, OwnChanges &changes);

    void open();
    /** A retry reads what has failed. */
    void tell(WatchCommand command);

    /**
     * The rows have the subscribed countries first and then those with the most stations. Each has its `code`
     * in capitals, `stationsText`, `subscribed`, and the `sourceId` of its subscription.
     *
     * The value has the `subscribed` codes, and as `awaited` those whose stations the server has not fetched yet. When only the subscriptions have failed, `subscriptionsFailure` says
     * why, `subscriptionsKnown` is false and the countries are there all the same.
     */
    ResourceState state() const;
    Signal<> changed;

private:
    Resource countries_;
    Resource subscriptions_;
    Scope scope_;
};

/** The stations that the member has starred, in the order of the stars. One that the server has lost is left out. */
class StarredStations
{
public:
    /** All three have to outlive it. */
    StarredStations(Loop &loop, ApiClient &api, LiveUpdates &live, OwnChanges &changes);

    void open();
    void tell(WatchCommand command);

    /** Shown stations stay until the answer for new stars is there. */
    ResourceState state() const;
    Signal<> changed;

private:
    void readStations();

    Loop &loop_;
    ApiClient &api_;
    LiveUpdates &live_;
    Resource starred_;
    /** The server takes only so many ids in one request. */
    std::vector<std::unique_ptr<Resource>> stations_;
    std::vector<std::string> asked_;
    bool shown_ = false;
    Scope scope_;
};

/** Subscribes to countries and stars stations. */
class RadioChanges
{
public:
    using Report = OwnChanges::Report;

    /** Both have to outlive it. */
    RadioChanges(Loop &loop, ApiClient &api) : subscriptions(loop, api), stars(loop, api) {}

    void subscribe(const std::string &country, Report report);
    /** `source` is the one that the subscription is for. */
    void unsubscribe(const std::string &country, const std::string &source, Report report);
    /** Has the server bring the stations of a country again. `name` is for the `message` of the value. */
    void updateStations(const std::string &country, const std::string &name, Report report);
    void star(const std::string &station, bool starred, Report report);

    /** What shows the subscriptions and what shows the stars follow them. */
    OwnChanges subscriptions;
    OwnChanges stars;
};

} // namespace baander::client
