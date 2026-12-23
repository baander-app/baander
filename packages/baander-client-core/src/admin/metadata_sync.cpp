#include "baander/client/admin/metadata_sync.h"

#include "baander/client/admin/figures.h"

#include <string>
#include <string_view>
#include <utility>

namespace baander::client {

namespace {

constexpr const char *kAvailable = "Available";

std::string countOf(const Json &from, std::string_view name)
{
    return std::to_string(from[name].integer());
}

std::string reasonText(const std::string &reason)
{
    if (reason == "no_candidates") return "No candidates found";
    if (reason == "low_score") return "Best score too low";
    if (reason == "close_runner_up") return "Runner-up scores too close";
    if (reason == "track_count_differs") return "Track count differs";
    if (reason == "track_lengths_differ") return "Track lengths differ";
    return reason;
}

const char *waitText(const std::string &provider)
{
    if (provider == "musicbrainz") return "Automatic album matching waits while MusicBrainz is off.";
    if (provider == "tvdb" || provider == "tmdb" || provider == "local") return "Refreshes for titles matched with this provider wait while it is off.";
    return "Metadata updates from this provider wait while it is off.";
}

std::string videoProviderLabel(const std::string &provider)
{
    if (provider == "tmdb") return "TMDB";
    if (provider == "tvdb") return "TheTVDB";
    if (provider == "local") return "Local files";
    return provider;
}

} // namespace

void describeMetadataSync(Json &status)
{
    if (!status.isObject()) return;
    const double total = status["totalTracks"].number();
    status.set("coverageText", percentageText(total > 0 ? status["syncedTracks"].number() / total * 100 : 0) + " coverage");
}

void describeProvider(Json &provider)
{
    const char *status = !provider["enabled"].boolean() ? "Disabled on this server"
        : !provider["configured"].boolean()             ? "Key not configured"
                                                        : kAvailable;
    provider.set("statusText", status);
    provider.set("waitText", waitText(provider["id"].string()));
}

void describeAlbumReview(Json &review)
{
    const Json &score = review["bestScore"];
    std::string text = reasonText(review["reason"].string()) + " · Score " + (score.isNull() ? "—" : score.dump());
    review.set("detailText", std::move(text));
}

void describeProviderOrder(Json &order)
{
    if (!order.isObject()) return;
    Json details = Json::object();
    for (const Json &provider : order["providers"].items()) {
        const std::string id = provider.string();
        details.set(id, Json::object({{"label", videoProviderLabel(id)}, {"statusText", id == "local" ? kAvailable : ""}}));
    }
    order.set("details", std::move(details));
}

void describeRematchPreview(Json &preview)
{
    if (!preview.isObject()) return;
    std::string titles = countOf(preview, "totalTitles") + " titles, including " + countOf(preview, "handMatchedTitles") + " manually matched titles.";
    std::string files = countOf(preview, "handAssignedFiles") + " files have manual assignments. Re-matched titles return their file assignments to review.";
    preview.set("titlesText", std::move(titles));
    preview.set("filesText", std::move(files));
}

void describeRematch(Json &rematch)
{
    std::string message = "Re-match queued for " + countOf(rematch, "queued") + " titles; " + countOf(rematch, "skipped") + " titles kept.";
    rematch.set("message", std::move(message));
}

} // namespace baander::client
