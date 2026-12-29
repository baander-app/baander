#include "baander/client/playback/spoken_item.h"

#include "baander/client/api/fetch.h"

#include <algorithm>
#include <functional>
#include <iterator>
#include <utility>

namespace baander::client {

namespace {

std::optional<SpokenItem::File> fileFrom(const Json &json)
{
    SpokenItem::File file{.publicId = json["publicId"].string(), .start = json["start"].number(), .duration = json["duration"].number()};
    if (file.publicId.empty()) return std::nullopt;
    return file;
}

std::optional<SpokenItem::Chapter> chapterFrom(const Json &json)
{
    return SpokenItem::Chapter{.title = json["title"].string(), .start = json["start"].number(), .end = json["end"].number()};
}

} // namespace

SpokenItem::Place SpokenItem::placeAt(double seconds) const
{
    const auto next = std::ranges::upper_bound(files, seconds, std::ranges::less(), &File::start);
    const auto file = next == files.begin() ? next : std::prev(next);
    return {.file = static_cast<std::size_t>(file - files.begin()), .offset = std::clamp(seconds - file->start, 0.0, file->duration)};
}

double SpokenItem::timeAt(const Place &place) const
{
    return files[place.file].start + place.offset;
}

std::string spokenItemPath(std::string_view publicId)
{
    return "/api/spoken-items/" + std::string(publicId);
}

std::optional<SpokenItem> spokenItemFrom(const Json &answer)
{
    const Json &data = answer["data"];
    SpokenItem item{
        .publicId = data["publicId"].string(),
        .title = data["title"].string(),
        .byline = data["byline"].string(),
        .coverUrl = data["coverUrl"].string(),
        .duration = data["duration"].number(),
        .files = readItems(data["files"], fileFrom),
        .chapters = readItems(data["chapters"], chapterFrom),
    };
    if (item.files.empty()) return std::nullopt;
    return item;
}

} // namespace baander::client
