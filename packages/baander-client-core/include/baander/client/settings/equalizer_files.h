#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"

#include <expected>
#include <string>
#include <string_view>

namespace baander::client {

/** The name without white space around it, or why the server would refuse it. */
std::expected<std::string, Failure> equalizerProfileName(std::string_view text);
/** The icon, or the one for a profile without any when it is none of the server's. */
std::string equalizerProfileIcon(std::string_view name);

/**
 * A profile's file in Bånder's own form, which carries every setting. The profile is the server's:
 * `name`, `icon` and `payload`.
 */
std::expected<std::string, Failure> baanderProfileFile(const Json &profile);
/** The preamp and the parametric filters as Equalizer APO reads them. */
std::expected<std::string, Failure> apoProfileFile(const Json &profile);

struct EqualizerProfileFile
{
    std::string name;
    std::string icon;
    /** As the file has them. Those without `schemaVersion` are from before the present settings. */
    Json settings;
};

/**
 * Reads either form. Equalizer APO's has no name of its own. A failure names the line of a text that
 * cannot be read.
 */
std::expected<EqualizerProfileFile, Failure> readProfileFile(std::string_view text, std::string_view nameWithoutOne);

} // namespace baander::client
