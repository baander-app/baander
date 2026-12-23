#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"

#include <expected>
#include <string>
#include <string_view>

namespace baander::client {

/**
 * The request that brings a movie from its present values to the texts of a form: the changed fields, with
 * those that were emptied under `clearFields`. A field that the form does not have stays. Empty when nothing
 * is different, and a failure with the first text that is no value of its field.
 */
std::expected<Json, Failure> movieChanges(const Json &movie, const Json &edited);

/** The movie with another `poster` or `backdrop`, or with none: the server protects a picture that a person chose or removed. */
Json withArtwork(Json movie, std::string_view kind, Json url);

} // namespace baander::client
