#include "baander/client/library/audiobooks.h"

#include "baander/client/base/text.h"
#include "baander/client/library/correction_form.h"
#include "baander/client/library/listening.h"
#include "baander/client/library/media_facts.h"

#include <algorithm>
#include <array>
#include <cstddef>
#include <cstdint>

namespace baander::client {

namespace {

std::string namesOf(const Json &names)
{
    return join(textsOf(names), ", ");
}

std::string filesText(std::size_t count)
{
    return countText(static_cast<std::int64_t>(count), "file", "files");
}

/** The files that an administrator sees; those of a member say only where they lie in the book. */
void describeFiles(Json &book)
{
    if (!book["files"].isArray() || book["files"].at(0)["path"].isNull()) return;
    Json &files = book.member("files");
    for (Json &file : files.mutableItems()) {
        describeSpokenFile(file);
        file.set("factsText", dotted({file["plays"].string(), file["sizeText"].string(), file["folder"].string()}));
    }
    book.set("filesText", filesText(files.size()));
}

constexpr auto kFields = std::to_array<CorrectionField>({
    {"title"},
    {"subtitle"},
    {"authors", CorrectionField::Kind::Names},
    {"narrators", CorrectionField::Kind::Names},
    {"series"},
    {"seriesPlace"},
    {"year", CorrectionField::Kind::Number},
    {"publisher"},
    {"description"},
});

bool isYear(const std::string &text)
{
    return text.size() == 4 && text.front() != '0' && wholeNumber(text);
}

} // namespace

void describeAudiobook(Json &book)
{
    describeListening(book);
    const std::string authors = namesOf(book["authors"]);
    const std::string series = book["series"].string();
    const std::string place = book["seriesPlace"].string();
    book.set("authorsText", authors);
    book.set("narratorsText", namesOf(book["narrators"]));
    book.set("fullName", authors.empty() ? book["title"].string() : book["title"].string() + " by " + authors);
    book.set("placeText", place.empty() ? std::string() : "Book " + place);
    book.set("seriesText", series.empty() || place.empty() ? series : series + ", book " + place);
    book.set("factsText", dotted({book["lengthText"].string(), asText(book["year"]), book["publisher"].string(), book["leftText"].string()}));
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
    review.set("reasonText", reason == "no_author" ? "Nothing names the author" : spokenFileReason(reason));
    review.set("lacksAuthor", reason == "no_author");
}

Json audiobookForm(const Json &stored, const Json &entered)
{
    return correctionForm(kFields, stored, entered, [](const CorrectionEntry &entry, Json &problems, Json &changes) {
        if (entry("title").empty()) problems.set("title", "A book needs a title.");
        if (entry("series").empty()) {
            // The server drops the place of a book that leaves its series.
            changes.remove("seriesPlace");
            if (!entry("seriesPlace").empty()) problems.set("seriesPlace", "A place needs a series.");
        }
        if (!entry("year").empty() && !isYear(entry("year"))) problems.set("year", "Write the year in four digits.");
    });
}

std::expected<Json, Failure> audiobookChanges(const Json &stored, const Json &entered)
{
    return correctionChanges(kFields, audiobookForm(stored, entered));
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
