#pragma once

#include "baander/client/app/registry.h"
#include "baander/client/library/own_changes.h"

#include <functional>
#include <initializer_list>
#include <string>

namespace baander::client {

/** Makes the change that the parameters of an operation describe. */
using NamedChange = std::function<void(const Json &parameters, OwnChanges::Report report)>;

/**
 * An operation that changes the server's data. It is carried out also when its screen has gone by then.
 * Without one of the `needed` parameters it fails with `missing_parameter`.
 */
void addChange(Registry &names, std::string name, std::initializer_list<const char *> needed, NamedChange change);

} // namespace baander::client
