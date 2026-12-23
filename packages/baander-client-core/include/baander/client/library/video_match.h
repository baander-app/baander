#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"

#include <expected>
#include <string>
#include <string_view>

namespace baander::client {

/** The `reasons` a title or file waits for a person and the `extraKinds` of a file, each as `value` and `label`. */
Json videoMatchWords();

/** `TheTVDB` for `tvdb`. */
std::string videoProviderLabel(const std::string &provider);

/** Adds to a review its `key`, its `kindLabel` and `reasonLabel`, and the title that owns it, which is the title itself where the server names none. */
void describeVideoReview(Json &review);

/** The providers' answers to a search, each with its `label`, its `problem` as a sentence and the `text` of its candidates. */
std::expected<Json, Failure> videoCandidates(const Json &data);

/** The `orderings` a series can have, the `current` one or an empty text, and the `problem` as a sentence or null. */
std::expected<Json, Failure> videoOrderings(const Json &data);

/** Adds to each of a page of episodes the `label` that tells it from the others. */
void describeEpisodeChoices(Json &data);

/**
 * The request that assigns a file by hand. `assignment` is `episodes` or a kind of extra; `ownerKind` is
 * that of the title, `episodePublicIds` are the chosen episodes and `episodesShown` says that the person
 * has seen the list they are from.
 */
std::expected<Json, Failure> fileAssignment(const Json &chosen);

} // namespace baander::client
