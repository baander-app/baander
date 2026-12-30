#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"

#include <expected>

namespace baander::client {

/** Each adds what a page says about the row or the value to the server's members; the package's README lists them. */
void describeAudiobook(Json &book);
/** An author or a series. */
void describeAudiobookGroup(Json &group);
void describeAudiobookReview(Json &review);

/** The form that corrects a book, as correctionForm() makes it. */
Json audiobookForm(const Json &stored, const Json &entered);
/** What a correction sends of that form, or what is wrong with it. */
std::expected<Json, Failure> audiobookChanges(const Json &stored, const Json &entered);

/**
 * What a split does with the `files` of a book when those with the ids in `chosen` leave it: `leavingText` and
 * `stayingText` say how many go and stay, and `ready` whether both books get some.
 */
Json audiobookSplit(const Json &files, const Json &chosen);

} // namespace baander::client
