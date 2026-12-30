#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/library/issue_label.h"

#include <expected>
#include <string>
#include <string_view>

namespace baander::client {

/** Each adds what a page says about the row or the value to the server's members; the package's README lists them. */
void describePodcastShow(Json &show);
void describePodcastEpisode(Json &episode, const DateWords &words);
void describePodcastReview(Json &review, const DateWords &words);

/**
 * The episodes under their seasons, `[{key, season, label, episodes}]`, parted where the season changes in the order they
 * came. One without a season, such as a trailer, stays with those around it.
 */
Json::Array episodesBySeason(const Json::Array &episodes);

/**
 * What a feed or a file says of a show or an episode, as `[{text, address}]`. Its text is no markup. A part that is a web
 * address has it as `address` too, and all others null.
 */
Json noteParts(std::string_view notes);

/** The forms that correct a show and an episode, as correctionForm() makes them. */
Json podcastShowForm(const Json &stored, const Json &entered);
Json podcastEpisodeForm(const Json &stored, const Json &entered);
/** What a correction sends of these forms, or what is wrong with them. */
std::expected<Json, Failure> podcastShowChanges(const Json &stored, const Json &entered);
std::expected<Json, Failure> podcastEpisodeChanges(const Json &stored, const Json &entered);

} // namespace baander::client
