#pragma once

#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** The families of data a live message can name, in the protocol's order. */
std::vector<std::string> liveFamilies();
bool isLiveFamily(std::string_view name);

/** These families and every family whose answers depend on them, in the protocol's order. */
std::vector<std::string> withDependents(const std::vector<std::string> &families);

} // namespace baander::client
