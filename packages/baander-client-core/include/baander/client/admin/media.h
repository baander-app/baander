#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/time.h"

namespace baander::client {

/** Adds `countText`, `sizeText` and `typesText`, and `countText` and `sizeText` to each entry of `byType`. */
void describeStorage(Json &storage);

/** Adds `anyMissing` and `text`, how many images have lost their file. */
void describeMissingImages(Json &check);

/** Adds `usedText` and `limitText` to what the downloads of all members take up. */
void describeDownloadStorage(Json &storage);

/** Adds `ownerText`, `stateText` and `canDiscard`. */
void describeDownload(Json &download);

/** Adds `stateText`, `title`, `subtitle` and `elapsedText`; `group` is `active`, `history` or empty. */
void describeTranscode(Json &session, WallTime now);

/** Adds to a party `kindText`, `playbackText`, `runningText` and `membersText`, and to its members `text`. */
void describeParty(Json &party);

/** Adds `countryText`, `genreText`, `bitrateText` and `streamCount`. */
void describeStationReport(Json &station);
/** Adds `label`, as in `Denmark (DK)`. */
void describeCountry(Json &country);

} // namespace baander::client
