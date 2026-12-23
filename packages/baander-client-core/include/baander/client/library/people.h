#pragma once

#include "baander/client/base/json.h"

namespace baander::client {

/**
 * Each adds what a page says about the row to the server's members; the package's README lists them.
 * A profile has the facts of a person's life and the kinds of work that the person is credited for.
 */
void describePerson(Json &person);
void describeProfile(Json &person);
/** A title with every part a person has in it. */
void describeWork(Json &work);

} // namespace baander::client
