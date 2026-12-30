#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"

#include <cstdint>
#include <expected>
#include <string>

namespace baander::client {

/** A length in hours and minutes, such as "9 h 42 min", at least one minute. */
std::string hoursText(std::int64_t milliseconds);

/** Each adds what a page says about the row or the value to the server's members; the package's README lists them. */
void describeAudiobook(Json &book);
/** An author or a series. */
void describeAudiobookGroup(Json &group);
void describeAudiobookReview(Json &review);

/**
 * The form that corrects a book, with its fields as text and one name on each line. `entered` has those that a person has
 * changed; the others are as in `stored`. The answer has the texts as `fields`, a sentence for each wrong one in `problems`,
 * in `changes` what differs from what is stored, null or an empty list for a field that was emptied, and whether it is
 * `ready` to be saved.
 */
Json audiobookForm(const Json &stored, const Json &entered);
/** What a correction sends of that form, or what is wrong with it. */
std::expected<Json, Failure> audiobookChanges(const Json &stored, const Json &entered);

/**
 * What a split does with the `files` of a book when those with the ids in `chosen` leave it: `leavingText` and
 * `stayingText` say how many go and stay, and `ready` whether both books get some.
 */
Json audiobookSplit(const Json &files, const Json &chosen);

} // namespace baander::client
