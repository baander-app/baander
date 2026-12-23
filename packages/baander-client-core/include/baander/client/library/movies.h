#pragma once

#include "baander/client/base/json.h"

namespace baander::client {

/** Each adds what a page says about the row to the server's members; the package's README lists them. */
void describeMovie(Json &movie);
/** A collection, a franchise or a genre. */
void describeMovieGroup(Json &group);
/** The start page of the movies, with its featured and newest movies and its groups. */
void describeDiscovery(Json &discovery);

} // namespace baander::client
