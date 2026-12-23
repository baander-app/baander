#include "baander/client/party/recap.h"

#include "baander/client/library/media_facts.h"

#include <cstdint>

namespace baander::client {

std::string savedRecapMessage(const Json &saved)
{
    const auto songs = [](const Json &list) { return countText(static_cast<std::int64_t>(list.size()), "song", "songs"); };
    std::string message = "Saved " + songs(saved["saved"]) + " as a playlist.";
    const Json &leftOut = saved["unavailable"];
    if (leftOut.empty()) return message;
    const bool one = leftOut.size() == 1;
    return message + " " + songs(leftOut) + (one ? " is" : " are") + " not in your libraries, so the playlist leaves " + (one ? "it" : "them") + " out.";
}

} // namespace baander::client
