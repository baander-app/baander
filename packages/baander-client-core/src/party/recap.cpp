#include "baander/client/party/recap.h"

namespace baander::client {

void describeRecapItem(Json &item)
{
    const char *mark = item["state"].string() == "skipped" ? "Skipped" : "";
    item.set("mark", item["mediaId"].isNull() ? "Unavailable" : mark);
    const std::string name = item["addedByName"].string();
    const std::string adder = item["addedBy"].isNull() ? "a former member" : name;
    item.set("addedByLine", name.empty() ? std::string() : "Added by " + adder);
}

std::string savedRecapMessage(const Json &saved)
{
    const std::size_t songs = saved["saved"].size();
    const std::size_t unavailable = saved["unavailable"].size();
    std::string message = "Saved " + std::to_string(songs) + (songs == 1 ? " song" : " songs") + " as a playlist.";
    if (unavailable > 0) message += " " + std::to_string(unavailable) + " unavailable.";
    return message;
}

} // namespace baander::client
