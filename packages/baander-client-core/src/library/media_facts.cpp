#include "baander/client/library/media_facts.h"

#include "baander/client/base/text.h"

#include <algorithm>
#include <cmath>
#include <set>

namespace baander::client {

namespace {

std::string twoDigits(std::int64_t number)
{
    return (number >= 0 && number < 10 ? "0" : "") + std::to_string(number);
}

std::string versionLabel(const VideoFile &video, int number)
{
    std::string details;
    if (video.sourceKind == "disc") details = video.discFormat == "bluray" ? "Blu-ray" : "DVD";
    else if (video.width.value_or(0) > 0 && video.height.value_or(0) > 0) details = std::to_string(*video.width) + " × " + std::to_string(*video.height);
    return dotted({"Version " + std::to_string(number), details});
}

std::string unavailableText(const VideoFile &video)
{
    if (video.playable) return {};
    if (video.unavailableReason == "disc_title_requires_encoding") return "This disc needs a server that encodes video.";
    return "This version cannot play on this server.";
}

/** `Deleted scene` for `deleted_scene`; a title of a disc has its number and length instead. */
std::string extraLabel(const Json &extra)
{
    if (const Json &disc = extra["disc"]; disc.isObject()) {
        const std::string title = "Title " + std::to_string(disc["title"].integer());
        const std::string length = extra["duration"].number() > 0 ? lengthText(extra["duration"].number()) : std::string();
        return length.empty() ? title : title + " (" + length + ")";
    }
    std::string kind = extra["kind"].maybeString().value_or("extra");
    std::ranges::replace(kind, '_', ' ');
    return capitalized(kind);
}

} // namespace

std::string lengthText(std::optional<double> seconds)
{
    if (!seconds || !std::isfinite(*seconds) || *seconds < 0) return {};
    const std::int64_t total = std::llround(*seconds);
    const std::string end = ':' + twoDigits(total % 60);
    if (total < 3600) return std::to_string(total / 60) + end;
    return std::to_string(total / 3600) + ':' + twoDigits(total / 60 % 60) + end;
}

std::string knownLength(double seconds)
{
    return seconds > 0 ? lengthText(seconds) : std::string();
}

std::string roughLength(double seconds)
{
    if (seconds <= 0) return {};
    const int minutes = std::max(1, static_cast<int>(std::lround(seconds / 60)));
    return minutes < 60 ? std::to_string(minutes) + " min" : runtimeText(minutes);
}

std::string runtimeText(int minutes)
{
    return minutes > 0 ? std::to_string(minutes / 60) + "h " + std::to_string(minutes % 60) + 'm' : std::string();
}

std::string ratingText(double rating)
{
    const std::int64_t tenths = std::llround(rating * 10);
    return std::to_string(tenths / 10) + '.' + std::to_string(std::abs(tenths % 10));
}

std::string countText(std::int64_t count, std::string_view one, std::string_view many)
{
    return std::to_string(count) + ' ' + std::string(count == 1 ? one : many);
}

std::string dotted(const std::vector<std::string> &parts)
{
    return joinPresent(parts, " · ");
}

std::string artistNames(const Json &artists)
{
    std::vector<std::string> names;
    for (const Json &artist : artists.items()) names.push_back(artist["name"].string());
    return joinPresent(names, ", ");
}

std::string episodeLabel(std::optional<int> season, std::optional<int> episode, std::optional<int> absolute)
{
    if (season && episode) return "S" + twoDigits(*season) + " E" + twoDigits(*episode);
    if (season) return "S" + twoDigits(*season);
    if (episode) return "E" + twoDigits(*episode);
    return absolute ? "Episode " + std::to_string(*absolute) : std::string();
}

const VideoFile *defaultVideo(const std::string &defaultPublicId, const std::vector<VideoFile> &videos)
{
    if (videos.empty()) return nullptr;
    const auto named = std::ranges::find(videos, defaultPublicId, &VideoFile::publicId);
    return named == videos.end() ? &videos.front() : &*named;
}

double resumePosition(const std::string &defaultPublicId, const std::vector<VideoFile> &videos)
{
    const VideoFile *video = defaultVideo(defaultPublicId, videos);
    return video == nullptr ? 0 : video->positionSeconds.value_or(0);
}

std::string roleText(const Json &role)
{
    std::string text = role["job"].string();
    if (text.empty()) text = role["role"].string();
    if (const auto character = role["characterName"].maybeString()) text += (text.empty() ? "" : " as ") + *character;
    if (const auto credited = role["creditedName"].maybeString()) text += " (credited as " + *credited + ")";
    return text;
}

void describeVideos(Json &title)
{
    int number = 0;
    std::vector<VideoFile> videos;
    for (Json &row : title.member("videos").mutableItems()) {
        const VideoFile video = readVideoFile(row);
        const double position = video.positionSeconds.value_or(0);
        row.set("label", versionLabel(video, ++number));
        row.set("lengthText", lengthText(video.duration));
        row.set("positionText", position > 0 ? lengthText(position) : std::string());
        row.set("resumes", position > 0);
        row.set("unavailableText", unavailableText(video));
        videos.push_back(video);
    }
    const std::string byDefault = title["defaultVideoPublicId"].string();
    const VideoFile *plays = defaultVideo(byDefault, videos);
    title.set("playsVideoId", plays == nullptr ? std::string() : plays->publicId);
    title.set("lengthText", plays == nullptr ? std::string() : knownLength(plays->duration.value_or(0)));
    title.set("unavailableText", plays == nullptr ? std::string() : unavailableText(*plays));
    const double position = resumePosition(byDefault, videos);
    title.set("positionSeconds", position);
    title.set("positionText", position > 0 ? lengthText(position) : std::string());
    title.set("resumes", plays != nullptr && (position > 0 || title["progress"].number() > 0));
}

void describeExtras(Json &title)
{
    if (!title["extras"].isArray()) return;
    Json::Array &extras = title.member("extras").mutableItems();
    std::set<std::string> discs;
    for (const Json &extra : extras) {
        if (extra["disc"].isObject()) discs.insert(extra["disc"]["name"].string());
    }
    for (Json &extra : extras) {
        const double position = extra["positionSeconds"].number();
        const double duration = extra["duration"].number();
        const std::string label = extraLabel(extra);
        // The titles of several discs share their numbers.
        const std::string disc = discs.size() > 1 ? extra["disc"]["name"].string() : std::string();
        extra.set("label", label);
        extra.set("discName", disc);
        extra.set("fullName", dotted({label, disc}));
        extra.set("resumes", position > 0);
        extra.set("progress", position > 0 && duration > 0 ? std::min(1.0, position / duration) : 0.0);
    }
}

void describeDiscMenus(Json &movie)
{
    std::set<std::string> listed;
    for (const Json &video : movie["videos"].items()) listed.insert(video["source"]["name"].string());
    Json::Array extraDiscs;
    for (const Json &extra : movie["extras"].items()) {
        const Json &disc = extra["disc"];
        if (!disc.isObject() || !listed.insert(disc["name"].string()).second) continue;
        extraDiscs.push_back(Json::object({{"name", disc["name"]}, {"format", disc["format"]}, {"videoId", extra["videoPublicId"]}}));
    }
    for (Json &video : movie.member("videos").mutableItems()) {
        const Json &source = video["source"];
        Json::Array menus;
        if (source["menu"].boolean() && source["playable"].boolean(true)) {
            menus.push_back(Json::object({{"name", source["name"]}, {"format", source["format"]}, {"videoId", video["publicId"]}}));
        }
        menus.insert(menus.end(), extraDiscs.begin(), extraDiscs.end());
        video.set("discMenus", Json(std::move(menus)));
    }
}

void describeCredit(Json &credit)
{
    const Json &role = credit["role"];
    const std::string character = role["characterName"].string();
    const std::string job = role["job"].string();
    credit.set("castLine", character.empty() && job.empty() ? role["role"].string() : dotted({character, job}));
    credit.set("roleLine", roleText(role));
}

} // namespace baander::client
