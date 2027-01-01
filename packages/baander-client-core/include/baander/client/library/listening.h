#pragma once

#include "baander/client/base/json.h"

#include <cstdint>
#include <string>

namespace baander::client {

/** A length in hours and minutes, such as "9 h 42 min", at least one minute. */
std::string hoursText(std::int64_t milliseconds);

/**
 * Adds to a book or an episode what every page says of a member's listening to it: `lengthText`, which is empty for an
 * episode whose length nobody states, `leftText`, which is also empty for one that was not begun, `progressText`, `progress`, which is how much was heard from 0 to 1, `isStarted`,
 * `isFinished`, `playText`, `marks`, `chapterIndex`, and the `number`, the `name`, the `start` in seconds and the
 * `startText` of each of its `chapters`.
 */
void describeListening(Json &item);

/**
 * Adds the `name` of a file that an administrator sees, `plays`, which is its length or why nothing plays, `sizeText` and
 * `folder`. All but `plays` are empty while the server has yet to get the file.
 */
void describeSpokenFile(Json &file);

/** Why an administrator should look at a file, for the reasons that books and episodes share, or an empty text. */
std::string spokenFileReason(const std::string &reason);

} // namespace baander::client
