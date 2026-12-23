#include "baander/client/library/viewing.h"

#include "baander/client/library/media_facts.h"

namespace baander::client {

void describeViewingItem(Json &json)
{
    const auto item = readViewingItem(json);
    if (!item) return;
    const std::string label = item->seasonNumber && item->episodeNumber ? episodeLabel(item->seasonNumber, item->episodeNumber) : std::string();
    const std::string position = item->positionSeconds > 0 ? lengthText(item->positionSeconds) : std::string();
    json.set("label", label);
    json.set("positionText", position);
    json.set("resumes", item->positionSeconds > 0);
    json.set("resumeLine", dotted({label, item->seriesTitle, position.empty() ? position : "Resume at " + position}));
    json.set("nextLine", dotted({label, item->seriesTitle, item->title == item->seriesTitle ? std::string() : item->title}));
    json.set("fileName", dotted({item->seriesTitle, label, item->title}));
}

namespace {

ResourceRequest viewingRequest(std::string path)
{
    return {
        .path = std::move(path),
        .parts = Parts::Offset,
        .size = 20,
        .rowsIn = "items",
        .rowsExpire = true,
        .families = {"activity"},
        .describeRow = describeViewingItem,
        .sampleEvery = seconds(5),
        .failure = "Try again.",
        .moreFailure = "Try again.",
    };
}

} // namespace

ResourceRequest continueWatchingRequest() { return viewingRequest("/api/user/continue-watching"); }
ResourceRequest upNextRequest() { return viewingRequest("/api/user/up-next"); }

} // namespace baander::client
