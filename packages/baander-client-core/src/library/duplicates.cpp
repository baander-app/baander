#include "baander/client/library/duplicates.h"

#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/library/media_facts.h"

#include <algorithm>
#include <cmath>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

void describeAlbum(Json &album)
{
    std::vector<std::string> artists;
    for (const Json &artist : album["artists"].items()) artists.push_back(artist["name"].string());
    const auto year = album["year"].maybeInteger();
    const std::string cover = album["coverImage"]["publicId"].string();
    album.set("details", dotted({year ? std::to_string(*year) : "", join(artists, ", "), album["label"].string(), album["barcode"].string()}));
    album.set("coverUrl", cover.empty() ? "" : "/api/images/" + percentEncoded(cover) + "/file");
}

std::pair<const char *, const char *> confidenceOf(double confidence)
{
    if (confidence >= 0.95) return {"veryHigh", "Very High"};
    if (confidence >= 0.85) return {"high", "High"};
    if (confidence >= 0.75) return {"medium", "Medium"};
    return {"low", "Low"};
}

std::string quoted(const Json &album)
{
    return "“" + album["title"].string() + "”";
}

} // namespace

void describeDuplicates(Json &group)
{
    const double confidence = group["confidence"].number();
    const auto [level, words] = confidenceOf(confidence);
    group.set("key", join(textsOf(group["albumIds"]), "-"));
    group.set("confidenceLevel", level);
    group.set("confidenceText", std::string(words) + " (" + std::to_string(std::lround(confidence * 100)) + "%)");
    std::ranges::for_each(group.member("albums").mutableItems(), describeAlbum);
}

Json mergeChoice(const Json &albums, std::string_view keptId)
{
    Json described = Json::array();
    for (Json album : albums.items()) {
        describeAlbum(album);
        described.append(std::move(album));
    }
    const auto &all = described.items();
    const auto kept = std::ranges::find(all, Json(keptId), [](const Json &album) { return album["publicId"]; });
    const auto merged = std::ranges::find_if(all, [&](const Json &album) { return kept != all.end() && &album != &*kept; });
    Json choice = Json::object({{"mergedId", {}}, {"outcome", ""}});
    if (merged != all.end()) {
        choice.set("mergedId", (*merged)["publicId"]);
        choice.set("outcome", quoted(*merged) + " is merged into " + quoted(*kept) + " and then deleted."
                                  + (all.size() > 2 ? " The other albums stay as they are." : ""));
    }
    choice.set("albums", std::move(described));
    return choice;
}

} // namespace baander::client
