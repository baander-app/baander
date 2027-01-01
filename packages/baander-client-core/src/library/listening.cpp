#include "baander/client/library/listening.h"

#include "baander/client/admin/figures.h"
#include "baander/client/base/text.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/playback/spoken_item.h"

#include <algorithm>
#include <cmath>

namespace baander::client {

namespace {

constexpr double kMillisecondsPerMinute = 60'000;

/** A started item can be marked as finished, or as one that was not begun, which forgets the place. */
Json finishedMarks(bool isFinished, bool isStarted)
{
    const auto mark = [](const char *label, bool finished) { return Json::object({{"label", label}, {"finished", finished}}); };
    if (isFinished) return Json::array({mark("Mark as not finished", false)});
    Json marks = Json::array({mark("Mark as finished", true)});
    if (isStarted) marks.append(mark("Mark as not started", false));
    return marks;
}

/** The last chapter that has begun at this time, or null without chapters. */
Json chapterAt(const Json &chapters, std::int64_t time)
{
    if (chapters.items().empty()) return {};
    const auto begun = std::ranges::count_if(chapters.items(), [time](const Json &chapter) { return chapter["startMs"].integer() <= time; });
    return std::max<std::int64_t>(0, begun - 1);
}

void describeChapters(Json &item)
{
    if (!item["chapters"].isArray()) return;
    int number = 0;
    for (Json &chapter : item.member("chapters").mutableItems()) {
        ++number;
        const std::string title = chapter["title"].string();
        const double start = chapter["startMs"].number() / 1000;
        chapter.set("number", number);
        chapter.set("name", chapterName(title, number));
        chapter.set("start", start);
        chapter.set("startText", lengthText(start));
    }
}

} // namespace

std::string hoursText(std::int64_t milliseconds)
{
    const std::int64_t minutes = std::max<std::int64_t>(1, std::llround(static_cast<double>(milliseconds) / kMillisecondsPerMinute));
    const std::string hours = minutes >= 60 ? std::to_string(minutes / 60) + " h" : std::string();
    const std::string rest = minutes % 60 > 0 ? std::to_string(minutes % 60) + " min" : std::string();
    return joinPresent({hours, rest}, " ");
}

void describeListening(Json &item)
{
    const Json listening = item["listening"];
    const auto time = listening["position"]["timeMs"].maybeInteger();
    const bool isFinished = !listening["finishedAt"].isNull();
    const auto duration = item["durationMs"].maybeInteger();
    const std::string length = duration ? hoursText(*duration) : std::string();
    const std::string left = time && duration ? hoursText(*duration - *time) + " left" : std::string();
    item.set("lengthText", length);
    item.set("leftText", left);
    item.set("progressText", isFinished ? "Finished" : left.empty() ? length : left);
    item.set("progress", time && duration > 0 ? std::clamp(static_cast<double>(*time) / static_cast<double>(*duration), 0.0, 1.0) : 0.0);
    item.set("isStarted", time.has_value());
    item.set("isFinished", isFinished);
    item.set("playText", time ? "Continue" : "Play");
    item.set("marks", finishedMarks(isFinished, time.has_value()));
    item.set("chapterIndex", time ? chapterAt(item["chapters"], *time) : Json());
    describeChapters(item);
}

void describeSpokenFile(Json &file)
{
    const std::string path = file["path"].string();
    const auto end = path.rfind('/');
    const std::string condition = file["condition"].string();
    file.set("name", end == std::string::npos ? path : path.substr(end + 1));
    file.set("folder", end == std::string::npos ? std::string() : path.substr(0, end));
    const bool isAwaited = condition == "awaited";
    file.set("sizeText", isAwaited ? std::string() : bytesText(file["size"].number()));
    file.set("plays", isAwaited              ? "Not on the server yet"
        : condition == "damaged"             ? "Damaged"
        : condition == "unsupported"         ? "No audio that can be played"
        : file["available"].boolean(true)    ? hoursText(file["durationMs"].integer())
                                             : "Not available");
}

std::string spokenFileReason(const std::string &reason)
{
    if (reason == "damaged") return "File is damaged. Replace it and scan again";
    if (reason == "unsupported") return "File holds no audio that can be played";
    return {};
}

} // namespace baander::client
