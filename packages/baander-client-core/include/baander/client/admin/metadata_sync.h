#pragma once

#include "baander/client/base/json.h"

namespace baander::client {

/** Adds `coverageText`, the share of the tracks that have their metadata. */
void describeMetadataSync(Json &status);
/** Adds `statusText`, whether metadata can come from the provider, and `waitText`, what waits while it is off. */
void describeProvider(Json &provider);
/** Adds `detailText` with why the album needs a review and the best score. */
void describeAlbumReview(Json &review);

/**
 * Adds to the order in which a library asks its video providers a `details` object with the `label` of
 * each, and its `statusText` where that does not depend on the server's settings.
 */
void describeProviderOrder(Json &order);
/** Adds `titlesText` and `filesText` about what matching a library again would change. */
void describeRematchPreview(Json &preview);
/** Adds a `message` with how many titles are matched again. */
void describeRematch(Json &rematch);

} // namespace baander::client
