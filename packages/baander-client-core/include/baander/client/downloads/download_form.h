#pragma once

#include "baander/client/base/json.h"

namespace baander::client {

/**
 * What a person chooses for one download: `original`, `resolution`, `videoCodec`, `rateMode`,
 * `qualityLevel`, `bitrateText` in Mbps, `sizeText` in GB, `keepHdr`, `audioStreams`, the keys of the
 * `subtitles` that the file carries, the key of the `burnInSubtitle` in its picture or nothing, and the
 * `presetId` they come from while nobody has changed them. The first of several tracks is the one that
 * plays by itself. `choices` is the server's answer to `POST /api/downloads/choices` for the video.
 */
Json newDownloadForm(const Json &choices);
/** The form with other values for the members of the change, and with what follows from them. */
Json changedDownloadForm(const Json &choices, Json form, const Json &change);
/**
 * The form with what the server makes of a preset for this video: one track per language and a resolution
 * the source and the member's limit allow. HDR stays only of a source that has it. An image subtitle is
 * taken only by a preset that burns subtitles in.
 */
Json presetDownloadForm(const Json &choices, Json form, const Json &preset);

/**
 * The options with a `value`, a `label` and whether they are `available`, and what the choices come to: the
 * `selection` to send, or the `problem` that is in its way, and the `presetChoices` to save. The package's
 * README lists the members.
 */
Json describeDownloadForm(const Json &choices, const Json &form);

} // namespace baander::client
