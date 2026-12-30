#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/media/play_progress.h"

#include <functional>
#include <string>
#include <string_view>

namespace baander::client {

struct ProgressReport
{
    std::string videoId;
    Json body;

    friend bool operator==(const ProgressReport &, const ProgressReport &) = default;
};

/** What a member watches, as the server's history names it. */
struct WatchedTitle
{
    using Report = ProgressReport;

    std::string videoId;
    /** `movie`, `episode` or `extra` */
    std::string titleKind;
    std::string titleId;
    std::string sourceGeneration;

    bool isReported() const { return !videoId.empty(); }
    /** The place a member was at, observed at this time. The action is `progress`, `pause`, `seek` or `end`. */
    ProgressReport report(std::string_view action, double positionSeconds, WallTime at) const;
};

/** Where the reports about a video go. */
std::string progressPath(std::string_view videoId);
/** The request that sends a report for its member. */
ApiRequest progressRequest(const ProgressReport &report);
/**
 * Whether the server has taken a report or refused it for good. A refused one would never succeed later and would
 * hold back every report after it, unless the reason lies in the sign-in, in the clock or the address of this
 * device, or in a server that is busy or away. An answer that is not the server's own says nothing about the report.
 */
bool settlesReport(const ApiAnswer &answer);
/** Sends a report for the member of this client. `done` hears whether it is settled. */
void sendProgress(ApiClient *api, const ProgressReport &report, std::function<void(bool taken)> done);

/** Reports how far a member watched. Without a video nothing is reported. */
using ViewingProgress = PlayProgress<WatchedTitle>;

} // namespace baander::client
