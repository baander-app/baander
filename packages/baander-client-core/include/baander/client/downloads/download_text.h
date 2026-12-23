#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"

#include <cstdint>
#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/** `1.5 GB`, in steps of 1024. */
std::string bytesText(std::optional<std::int64_t> bytes);

/**
 * Why the server refuses a choice or a request, and why a download waits or has ended there. A code that
 * is newer than this client is given back in words.
 */
std::string downloadReason(std::string_view code);
/** The failure with the words for its reason, else the server's message, else `otherwise`. */
Failure downloadFailure(Failure failure, std::string_view otherwise);

/** `HEVC` */
std::string codecText(std::string_view codec);
/** What a download was asked for: `1080p · H.264 · quality 3`, or `Original`. */
std::string selectionText(const Json &selection);

} // namespace baander::client
