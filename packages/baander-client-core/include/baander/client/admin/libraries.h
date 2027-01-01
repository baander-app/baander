#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"

#include <expected>

namespace baander::client {

/** The `path` of a folder on the server, which has to be absolute and without `..`. */
std::expected<Json, Failure> libraryPath(const Json &form);
/** `path` and `resolvedPath` of a folder that the server has checked and can read. */
std::expected<Json, Failure> checkedPath(const Json &check);
/**
 * `name`, `path` and `type` of a new library, and its `slug` when one is entered. One of podcasts that the server keeps
 * itself has `kept` instead of a `path`.
 */
std::expected<Json, Failure> newLibrary(const Json &form);
/** The new `name` and `sortOrder` of a library. No entry puts it at 0. */
std::expected<Json, Failure> changedLibrary(const Json &form);

/**
 * The `name` and `sortOrder` to edit as text: those of the `library`, or what the person has entered for
 * them. With `fresh`, what the server says of the library now, only the fields that still have the value
 * of `library` take the new one.
 */
Json libraryDraft(const Json &form);

/**
 * Adds `typeLabel`, `scanLabel`, `scanning`, `matched` for a library whose titles are matched with video
 * providers, `hasIntros` for one whose episodes are searched for intros, `placeText`, where its files come from,
 * `scanText`, the question before a scan, and `deletionText`, what goes with it.
 */
void describeLibrary(Json &library);
/** Adds `facts`, each with `code`, `label` and `value`. */
void describeLibraryStats(Json &stats);
/** Adds a `message` with what became of a scan of every library. */
void describeScans(Json &scans);

} // namespace baander::client
