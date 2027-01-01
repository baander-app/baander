#include "baander/client/playback/spoken_item.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/url.h"

#include <algorithm>
#include <cmath>
#include <functional>
#include <iterator>
#include <utility>

namespace baander::client {

namespace {

/** Going back restarts a chapter that has played for longer. */
constexpr double kRestartAfterSeconds = 3;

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

std::string chapterName(const std::string &title, int number)
{
    return title.empty() ? "Chapter " + std::to_string(number) : title;
}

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

SpokenItem::Span SpokenItem::chapter(int index) const
{
    if (chapters.empty()) return {.name = {}, .end = duration};
    const auto at = static_cast<std::size_t>(std::clamp(index, 0, static_cast<int>(chapters.size()) - 1));
    return {
        .index = static_cast<int>(at),
        .name = chapterName(static_cast<int>(at)),
        .start = at == 0 ? 0 : chapters[at].start,
        .end = at + 1 < chapters.size() ? chapters[at + 1].start : duration,
    };
}

SpokenItem::Span SpokenItem::chapterAt(double seconds) const
{
    const auto next = std::ranges::upper_bound(chapters, seconds, std::ranges::less(), &Chapter::start);
    return chapter(static_cast<int>(next - chapters.begin()) - 1);
}

std::string SpokenItem::chapterName(int index) const
{
    if (index < 0 || std::cmp_greater_equal(index, chapters.size())) return {};
    return client::chapterName(chapters[static_cast<std::size_t>(index)].title, index + 1);
}

double SpokenItem::previousChapter(double seconds) const
{
    const Span present = chapterAt(seconds);
    return seconds - present.start > kRestartAfterSeconds ? present.start : chapter(present.index - 1).start;
}

std::optional<double> SpokenItem::nextChapter(double seconds) const
{
    const auto next = static_cast<std::size_t>(chapterAt(seconds).index) + 1;
    if (next >= chapters.size()) return std::nullopt;
    return chapters[next].start;
}

double speechSpeed(double wanted)
{
    return std::clamp(std::round(wanted * 20) / 20, kSlowestSpeech, kFastestSpeech);
}

double defaultSpeechSpeed(const Json &settings)
{
    const auto speed = std::ranges::find_if(settings.items(), [](const Json &setting) { return setting["key"].string() == "spoken_audio.speed_percent"; });
    return speed == settings.items().end() ? 1 : speechSpeed((*speed)["value"].number(100) / 100);
}

double timeAfterPause(double seconds, milliseconds paused)
{
    const double back = paused >= std::chrono::hours(24) ? 20 : paused >= std::chrono::hours(1) ? 10 : paused >= std::chrono::minutes(1) ? 3 : 0;
    return std::max(0.0, seconds - back);
}

std::string episodePath(std::string_view publicId)
{
    return "/api/podcasts/episodes/" + percentEncoded(publicId);
}

std::string listenedItemPath(const SpokenItem &item)
{
    return item.isEpisode() ? episodePath(item.publicId) : "/api/audiobooks/" + percentEncoded(item.publicId);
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
