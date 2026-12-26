#pragma once

#include "baander/client/base/json.h"
#include "baander/client/media/viewing.h"

#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** `1:05`, or `1:02:05` from one hour on. Empty for a length that nobody knows. */
std::string lengthText(std::optional<double> seconds);
/** The same for a length of the server's, which has 0 for one that it does not know. */
std::string knownLength(double seconds);
/** The length of several things together: `21 min`, or `1h 12m` from one hour on. Empty for one that nobody knows. */
std::string roughLength(double seconds);
/** `1h 50m` */
std::string runtimeText(int minutes);
/** `7.5` */
std::string ratingText(double rating);
/** `1 movie` or `2 movies` */
std::string countText(std::int64_t count, std::string_view one, std::string_view many);
/** The parts that are not empty with a dot between them. */
std::string dotted(const std::vector<std::string> &parts);
/** The names in a list of artists, with commas between them. */
std::string artistNames(const Json &artists);

/** `S01 E02`, or `Episode 14` for one that is only counted through the series. */
std::string episodeLabel(std::optional<int> season, std::optional<int> episode, std::optional<int> absolute = {});

/** The video a movie or an episode plays: its default when it still has it, else its first. */
const VideoFile *defaultVideo(const std::string &defaultPublicId, const std::vector<VideoFile> &videos);
/** Where the default video continues, 0 for its start. */
double resumePosition(const std::string &defaultPublicId, const std::vector<VideoFile> &videos);

/** `Actor as Louise Banks (credited as Amy Lou Adams)` */
std::string roleText(const Json &role);

/**
 * The parts of a movie, an episode or a series that several pages show. Each adds members to the
 * server's, which the table of rows in the package's README describes.
 */
void describeVideos(Json &title);
void describeExtras(Json &title);
/** Gives each version of a movie the disc menus it offers: its own disc's, then those of the discs that only add extras. */
void describeDiscMenus(Json &movie);
void describeCredit(Json &credit);

} // namespace baander::client
