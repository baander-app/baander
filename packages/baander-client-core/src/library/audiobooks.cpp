#include "baander/client/library/audiobooks.h"

#include "baander/client/admin/figures.h"
#include "baander/client/base/text.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/playback/spoken_item.h"

#include <algorithm>
#include <array>
#include <cmath>
#include <cstddef>
#include <string_view>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

constexpr double kMillisecondsPerMinute = 60'000;

std::string namesOf(const Json &names)
{
    std::vector<std::string> all;
    for (const Json &name : names.items()) all.push_back(name.string());
    return join(all, ", ");
}

std::string filesText(std::size_t count)
{
    return countText(static_cast<std::int64_t>(count), "file", "files");
}

/** A started book can be marked as finished, or as one that was not begun, which forgets the place. */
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

void describeChapters(Json &book)
{
    if (!book["chapters"].isArray()) return;
    int number = 0;
    for (Json &chapter : book.member("chapters").mutableItems()) {
        ++number;
        const std::string title = chapter["title"].string();
        const double start = chapter["startMs"].number() / 1000;
        chapter.set("number", number);
        chapter.set("name", chapterName(title, number));
        chapter.set("start", start);
        chapter.set("startText", lengthText(start));
    }
}

/** The files that an administrator sees; those of a member say only where they lie in the book. */
void describeFiles(Json &book)
{
    if (!book["files"].isArray() || book["files"].at(0)["path"].isNull()) return;
    Json &files = book.member("files");
    for (Json &file : files.mutableItems()) {
        const std::string path = file["path"].string();
        const auto end = path.rfind('/');
        const std::string condition = file["condition"].string();
        const std::string plays = condition == "damaged" ? "Damaged"
            : condition == "unsupported"                 ? "No audio that can be played"
            : file["available"].boolean(true)            ? hoursText(file["durationMs"].integer())
                                                         : "Not available";
        file.set("name", end == std::string::npos ? path : path.substr(end + 1));
        file.set("factsText", dotted({plays, bytesText(file["size"].number()), end == std::string::npos ? std::string() : path.substr(0, end)}));
    }
    book.set("filesText", filesText(files.size()));
}

// The form.

struct FormField
{
    const char *name;
    enum class Kind { Text, Names, Year } kind = Kind::Text;
};

constexpr auto kFields = std::to_array<FormField>({
    {"title"},
    {"subtitle"},
    {"authors", FormField::Kind::Names},
    {"narrators", FormField::Kind::Names},
    {"series"},
    {"seriesPlace"},
    {"year", FormField::Kind::Year},
    {"publisher"},
    {"description"},
});

std::string textOf(const Json &stored, FormField::Kind kind)
{
    if (kind != FormField::Kind::Names) return asText(stored);
    std::vector<std::string> names;
    for (const Json &name : stored.items()) names.push_back(name.string());
    return join(names, "\n");
}

Json valueOf(const std::string &text, FormField::Kind kind)
{
    if (kind == FormField::Kind::Names) {
        Json names = Json::array();
        for (const std::string_view line : split(text, '\n')) {
            if (const std::string_view name = trimmed(line); !name.empty()) names.append(std::string(name));
        }
        return names;
    }
    if (text.empty()) return {};
    return kind == FormField::Kind::Year ? Json(wholeNumber(text)) : Json(text);
}

bool isYear(const std::string &text)
{
    return text.size() == 4 && text.front() != '0' && wholeNumber(text);
}

} // namespace

std::string hoursText(std::int64_t milliseconds)
{
    const std::int64_t minutes = std::max<std::int64_t>(1, std::llround(static_cast<double>(milliseconds) / kMillisecondsPerMinute));
    const std::string hours = minutes >= 60 ? std::to_string(minutes / 60) + " h" : std::string();
    const std::string rest = minutes % 60 > 0 ? std::to_string(minutes % 60) + " min" : std::string();
    return joinPresent({hours, rest}, " ");
}

void describeAudiobook(Json &book)
{
    const Json listening = book["listening"];
    const auto time = listening["position"]["timeMs"].maybeInteger();
    const bool isFinished = !listening["finishedAt"].isNull();
    const std::int64_t duration = book["durationMs"].integer();
    const std::string authors = namesOf(book["authors"]);
    const std::string series = book["series"].string();
    const std::string place = book["seriesPlace"].string();
    const std::string length = hoursText(duration);
    const std::string left = time ? hoursText(duration - *time) + " left" : std::string();
    book.set("authorsText", authors);
    book.set("narratorsText", namesOf(book["narrators"]));
    book.set("fullName", authors.empty() ? book["title"].string() : book["title"].string() + " by " + authors);
    book.set("placeText", place.empty() ? std::string() : "Book " + place);
    book.set("seriesText", series.empty() || place.empty() ? series : series + ", book " + place);
    book.set("lengthText", length);
    book.set("isStarted", time.has_value());
    book.set("isFinished", isFinished);
    book.set("progressText", isFinished ? "Finished" : left.empty() ? length : left);
    book.set("factsText", dotted({length, asText(book["year"]), book["publisher"].string(), left}));
    book.set("playText", time ? "Continue" : "Play");
    book.set("marks", finishedMarks(isFinished, time.has_value()));
    book.set("chapterIndex", time ? chapterAt(book["chapters"], *time) : Json());
    describeChapters(book);
    describeFiles(book);
}

void describeAudiobookGroup(Json &group)
{
    group.set("authorsText", namesOf(group["authors"]));
    group.set("booksText", countText(group["bookCount"].integer(), "book", "books"));
}

void describeAudiobookReview(Json &review)
{
    const std::string reason = review["reason"].string();
    describeAudiobook(review.member("audiobook"));
    review.set("reasonText", reason == "damaged" ? "File is damaged. Replace it and scan again"
        : reason == "unsupported"                ? "File holds no audio that can be played"
        : reason == "no_author"                  ? "Nothing names the author"
                                                 : "");
    review.set("lacksAuthor", reason == "no_author");
}

Json audiobookForm(const Json &stored, const Json &entered)
{
    Json fields = Json::object();
    Json changes = Json::object();
    for (const auto &[name, kind] : kFields) {
        const std::string before(trimmed(textOf(stored[name], kind)));
        const std::string text = entered.contains(name) ? entered[name].string() : before;
        const std::string value(trimmed(text));
        fields.set(name, text);
        if (value != before) changes.set(name, valueOf(value, kind));
    }
    const auto entry = [&fields](const char *name) { return std::string(trimmed(fields[name].string())); };
    Json problems = Json::object();
    if (entry("title").empty()) problems.set("title", "A book needs a title.");
    if (entry("series").empty()) {
        // The server drops the place of a book that leaves its series.
        changes.remove("seriesPlace");
        if (!entry("seriesPlace").empty()) problems.set("seriesPlace", "A place needs a series.");
    }
    if (!entry("year").empty() && !isYear(entry("year"))) problems.set("year", "Write the year in four digits.");
    const bool ready = problems.empty() && !changes.empty();
    return Json::object({{"fields", std::move(fields)}, {"problems", std::move(problems)}, {"changes", std::move(changes)}, {"ready", ready}});
}

std::expected<Json, Failure> audiobookChanges(const Json &stored, const Json &entered)
{
    const Json form = audiobookForm(stored, entered);
    for (const auto &[name, kind] : kFields) {
        if (const auto problem = form["problems"][name].maybeString()) return refused("invalid_audiobook", *problem);
    }
    return form["changes"];
}

Json audiobookSplit(const Json &files, const Json &chosen)
{
    std::size_t leaving = 0;
    std::int64_t length = 0;
    for (const Json &file : files.items()) {
        if (!std::ranges::contains(chosen.items(), file["publicId"])) continue;
        ++leaving;
        length += file["durationMs"].integer();
    }
    const std::size_t staying = files.size() - leaving;
    return Json::object({
        {"leavingText", leaving == 0 ? std::string() : filesText(leaving) + ", " + hoursText(length)},
        {"stayingText", filesText(staying)},
        {"ready", leaving > 0 && staying > 0},
    });
}

} // namespace baander::client
