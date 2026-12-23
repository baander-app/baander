#include "baander/client/admin/media.h"

#include "baander/client/admin/figures.h"
#include "baander/client/base/text.h"

#include <algorithm>
#include <array>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

constexpr auto kDownloadStates = std::to_array<Label>({
    {"queued", "Queued"},
    {"preparing", "Preparing"},
    {"paused", "Paused"},
    {"ready", "Ready"},
    {"fetched", "Fetched"},
    {"expired", "Expired"},
    {"failed", "Failed"},
    {"cancelled", "Cancelled"},
    {"released", "Released"},
});

constexpr auto kDownloadReasons = std::to_array<Label>({
    {"slot", "Waiting for a slot"},
    {"storage", "Waiting for storage"},
    {"live_playback", "Paused for live playback"},
    {"estimate", "Paused for an estimate"},
    {"source_unavailable", "Source unavailable"},
    {"source_changed", "Source changed"},
    {"encoder_unavailable", "Encoder unavailable"},
    {"server_storage_full", "Download storage full"},
    {"encode_failed", "Encode failed"},
    {"run_time_exceeded", "Run time exceeded"},
    {"target_exceeded", "Target size exceeded"},
    {"member", "Cancelled by member"},
    {"permission_revoked", "Permission revoked"},
    {"access_revoked", "Access revoked"},
    {"account_departed", "Account ended"},
    {"admin", "Discarded by administrator"},
});

constexpr std::array<std::string_view, 5> kDiscardable{"queued", "preparing", "paused", "ready", "fetched"};
constexpr std::array<std::string_view, 3> kTranscoding{"pending", "preparing", "active"};
constexpr std::array<std::string_view, 3> kTranscoded{"completed", "failed", "cancelled"};

constexpr auto kPartyKinds = std::to_array<Label>({{"watch_party", "Watch party"}, {"jam", "Jam"}});
constexpr auto kPlaybackStates = std::to_array<Label>({{"playing", "Playing"}, {"paused", "Paused"}, {"stopped", "Stopped"}});
constexpr auto kMemberStates = std::to_array<Label>({{"following", "Following"}, {"stepped_out", "Stepped out"}, {"away", "Away"}});

bool isOneOf(const auto &names, std::string_view name) { return std::ranges::find(names, name) != names.end(); }

/** The parts that have a text, with a dot between them. */
std::string dotted(std::vector<std::string> parts)
{
    std::erase(parts, std::string());
    return join(parts, " · ");
}

std::string elapsedText(const Json &start, WallTime now)
{
    const auto started = parseIsoTime(start.string());
    return started ? secondsText(std::chrono::duration<double>(std::max(now, *started) - *started).count()) : "—";
}

} // namespace

void describeStorage(Json &storage)
{
    std::vector<std::string> types;
    for (Json &type : storage.member("byType").mutableItems()) {
        types.push_back(type["type"].string() + ": " + figureText(type["count"]));
        type.set("countText", figureText(type["count"]) + " images");
        type.set("sizeText", bytesText(type["size"].number()));
    }
    storage.set("countText", std::to_string(storage["totalImages"].integer()));
    storage.set("sizeText", bytesText(storage["totalSize"].number()));
    storage.set("typesText", join(types, ", "));
}

void describeMissingImages(Json &check)
{
    const std::int64_t missing = check["missingCount"].integer();
    const std::string total = std::to_string(check["totalImages"].integer());
    check.set("anyMissing", missing > 0);
    check.set("text", missing > 0 ? std::to_string(missing) + " of " + total + " images have missing files"
                                  : "All image files are present (" + total + " images)");
}

void describeDownloadStorage(Json &storage)
{
    storage.set("usedText", bytesText(storage["storageInUseBytes"].number()));
    storage.set("limitText", bytesText(storage["storageLimitBytes"].number()));
}

void describeDownload(Json &download)
{
    const std::string state = download["state"].string();
    download.set("ownerText", dotted({download["userName"].maybeString().value_or("—"), download["userId"].string(), "device " + download["device"].string()}));
    download.set("stateText", dotted({labelIn(kDownloadStates, state), labelIn(kDownloadReasons, download["reason"].string()),
                                      bytesText(download["sizeBytes"].number()), secondsText(download["ageSeconds"].number()) + " old"}));
    download.set("canDiscard", isOneOf(kDiscardable, state));
}

void describeTranscode(Json &session, WallTime now)
{
    const std::string state = session["state"].string();
    const Json segment = session["currentSegmentIndex"];
    const bool active = isOneOf(kTranscoding, state);
    session.set("group", active ? "active" : isOneOf(kTranscoded, state) ? "history" : "");
    session.set("stateText", state.empty() ? "Unknown" : capitalized(state));
    session.set("title", session["priority"].maybeString().value_or("normal") + " · video " + session["videoId"].string().substr(0, 8));
    session.set("subtitle", "Session " + session["publicId"].string().substr(0, 12)
        + (active && !segment.isNull() ? " · seg " + figureText(segment) : std::string()));
    session.set("elapsedText", elapsedText(session["createdAt"], now));
}

void describeParty(Json &party)
{
    for (Json &member : party.member("members").mutableItems()) {
        member.set("text", (member["role"].string() == "host" ? "Host · " : "Member · ") + labelIn(kMemberStates, member["state"].string()));
    }
    party.set("kindText", labelIn(kPartyKinds, party["kind"].string()));
    party.set("playbackText", labelIn(kPlaybackStates, party["playbackState"].string()));
    party.set("runningText", secondsText(party["runningSeconds"].number()));
    party.set("membersText", std::to_string(party["members"].size()) + " / " + figureText(party["maxMembers"]));
}

void describeStation(Json &station)
{
    std::vector<std::string> genres;
    for (const Json &genre : station["genres"].items()) {
        if (genres.size() < 2) genres.push_back(genre.string());
    }
    const Json streams = station["streams"];
    const Json bitrate = streams.at(0)["bitrate"];
    station.set("countryText", station["country"].maybeString().value_or("—"));
    station.set("genreText", genres.empty() ? "—" : join(genres, ", "));
    station.set("bitrateText", bitrate.number() > 0 ? figureText(bitrate) + 'k' : "—");
    station.set("streamCount", streams.size());
}

void describeCountry(Json &country)
{
    const auto name = country["name"].maybeString();
    const std::string code = country["code"].string();
    country.set("label", name ? *name + " (" + code + ')' : code);
}

} // namespace baander::client
