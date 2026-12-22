#pragma once

#include "baander/client/base/url.h"

#include <expected>
#include <string>
#include <string_view>

namespace baander::client {

/**
 * The origin of the server whose address a person entered, or a sentence that says what is wrong with
 * it. An international host name has to be in its ASCII form: the tables for it are the app's.
 */
std::expected<Url, std::string> serverAddress(std::string_view text);

} // namespace baander::client
