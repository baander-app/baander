#include "baander/client/library/books.h"

#include "baander/client/admin/figures.h"
#include "baander/client/api/fetch.h"
#include "baander/client/base/text.h"
#include "baander/client/library/book_outline.h"
#include "baander/client/library/correction_form.h"
#include "baander/client/library/issue_label.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/library/page_search.h"

#include <algorithm>
#include <array>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

/** The contents stand further in down to this level. */
constexpr int kDeepestLevel = 3;
/** At most this many characters stand between two words of a phrase: a space, or a comma with one. */
constexpr int kBetweenWords = 2;

constexpr auto kProblems = std::to_array<Label>({
    {"damaged", "Damaged file"},
    {"protected", "Protected against copying"},
    {"unsupported", "Not readable on this server"},
    {"unavailable", "File not available"},
});
constexpr auto kReasons = std::to_array<Label>({
    {"damaged", "File is damaged. Replace it and scan again"},
    {"protected", "File is protected against copying"},
    {"unsupported", "This server cannot open files of this kind"},
    {"no_author", "Nothing names the author"},
    {"same_edition", "Names the same edition as another book, with other text"},
});

std::string namesOf(const Json &names)
{
    return join(textsOf(names), ", ");
}

/** A book in progress can be marked both ways: as read, or as one that was not begun, which forgets the place. */
Json readMarks(bool isRead, bool isBegun)
{
    const auto mark = [](const char *label, bool read) { return Json::object({{"label", label}, {"read", read}}); };
    Json marks = Json::array();
    if (isBegun || !isRead) marks.append(mark("Mark as read", true));
    if (isBegun || isRead) marks.append(mark(isRead ? "Mark as unread" : "Mark as not started", false));
    return marks;
}

/** The files that an administrator sees. */
void describeFiles(Json &book)
{
    if (!book["files"].isArray()) return;
    Json &files = book.member("files");
    for (Json &file : files.mutableItems()) {
        const std::string problem = file["available"].boolean(true) ? bookProblem(file["state"].string()) : "Not available";
        file.set("factsText", dotted({bytesText(file["size"].number()),
                                      problem.empty() ? groupedText(file["characterCount"].integer()) + " characters" : problem}));
        file.set("separable", files.size() > 1);
    }
    book.set("filesTitle", files.size() > 1 ? "Files" : "File");
}

void describeChapters(Json &book)
{
    if (!book["chapters"].isArray()) return;
    const BookOutline outline(book);
    const auto place = readBookPlace(book["reading"]["place"]);
    const auto current = place ? outline.chapterAt(*place) : std::nullopt;
    std::size_t index = 0;
    bool tellsShares = false;
    for (Json &chapter : book.member("chapters").mutableItems()) {
        const auto begin = readBookPlace(chapter["place"]);
        // What stands before the text, such as a cover, would only say 0 %.
        const std::string share = percentText(begin ? outline.shareOf(*begin) : 0);
        const bool tells = share != percentText(0);
        tellsShares = tellsShares || tells;
        chapter.set("index", static_cast<std::int64_t>(index));
        chapter.set("level", std::min(kDeepestLevel, intOf(chapter["depth"])));
        chapter.set("shareText", tells ? share : std::string());
        chapter.set("current", current == index);
        ++index;
    }
    book.set("sharesText", tellsShares ? "Begins at" : "");
}

constexpr auto kFields = std::to_array<CorrectionField>({
    {"title"},
    {"authors", CorrectionField::Kind::Names},
    {"series"},
    {"seriesNumber"},
});

} // namespace

std::string bookProblem(std::string_view state)
{
    return state == "readable" ? std::string() : labelIn(kProblems, state, "This book cannot be opened.");
}

void describeBook(Json &book)
{
    const Json reading = book["reading"];
    const std::string title = book["title"].string();
    const std::string authors = namesOf(book["authors"]);
    const std::string series = book["series"].string();
    const std::string number = book["seriesNumber"].string();
    const std::string problem = bookProblem(book["state"].string("readable"));
    const bool isRead = !reading["readAt"].isNull();
    // One that is read again is both. At its end the server forgets the place.
    const bool isBegun = !reading["progress"].isNull();
    const std::string progress = isBegun ? percentText(reading["progress"].number()) + " read" : std::string();
    book.set("authorsText", authors);
    book.set("fullName", authors.empty() ? title : title + " by " + authors);
    book.set("numberText", number.empty() ? std::string() : "Book " + number);
    book.set("seriesText", series.empty() || number.empty() ? series : series + ", book " + number);
    book.set("problemText", problem);
    book.set("isReadable", problem.empty());
    book.set("isRead", isRead);
    book.set("isBegun", isBegun);
    book.set("progress", reading["progress"].number());
    book.set("progressText", progress);
    book.set("factsText", dotted({asText(book["year"]), book["publisher"].string(), progress}));
    book.set("stateText", !problem.empty() ? problem : isRead && !isBegun ? "Read" : progress);
    book.set("openText", isBegun ? "Continue" : isRead ? "Read again" : "Read");
    book.set("readMarks", problem.empty() ? readMarks(isRead, isBegun) : Json::array());
    // A love that was changed here comes as `favorite` alone, as for a song or a movie.
    const bool isLoved = book["favorite"].boolean(book["loved"].boolean());
    book.set("favorite", isLoved).set("loved", isLoved);
    const std::string first = book["authors"].at(0).string();
    book.set("fileName", issueFileName(first.empty() ? title : first + " - " + title, "epub"));
    describeChapters(book);
    describeFiles(book);
}

void describeBookGroup(Json &group)
{
    group.set("authorsText", namesOf(group["authors"]));
    group.set("booksText", countText(group["bookCount"].integer(), "book", "books"));
}

void describeBookReview(Json &review)
{
    const std::string reason = review["reason"].string();
    describeBook(review.member("book"));
    if (!review["other"].isNull()) describeBook(review.member("other"));
    review.set("reasonText", labelIn(kReasons, reason));
    review.set("lacksAuthor", reason == "no_author");
    review.set("namesTwo", reason == "same_edition" && !review["other"].isNull());
}

Json soughtParts(const Json &words, std::string_view sought)
{
    struct Run
    {
        Json part;
        std::size_t count = 1;
    };
    const std::size_t terms = searchTerms(sought);
    std::vector<Run> runs;
    for (const Json &word : words.items()) {
        const bool goesOn = terms > 1 && !runs.empty() && word.at(0).integer() - runs.back().part.at(1).integer() <= kBetweenWords;
        if (goesOn) runs.back() = {.part = Json::array({runs.back().part.at(0), word.at(1)}), .count = runs.back().count + 1};
        else runs.push_back({.part = Json::array({word.at(0), word.at(1)})});
    }
    const auto isWhole = [terms](const Run &run) { return run.count >= terms; };
    const bool hasPhrase = std::ranges::any_of(runs, isWhole);
    Json parts = Json::array();
    for (Run &run : runs) {
        if (!hasPhrase || isWhole(run)) parts.append(std::move(run.part));
    }
    return parts;
}

void describeBookFind(Json &find, std::string_view sought)
{
    find.set("words", soughtParts(find["words"], sought));
    const Json first = find["words"].at(0);
    find.set("title", placeName(find["chapter"].string(), find["progress"].number()));
    find.set("place", toJson(BookPlace{.section = intOf(find["section"]), .character = intOf(first.at(0))}));
    find.set("key", std::to_string(find["section"].integer()) + '-' + std::to_string(first.at(0).integer()));
}

void describeFoundBook(Json &found, std::string_view sought)
{
    describeBook(found.member("book"));
    if (!found["finds"].isArray()) found.set("finds", Json::array());
    for (Json &find : found.member("finds").mutableItems()) describeBookFind(find, sought);
    const auto shown = static_cast<std::int64_t>(found["finds"].size());
    found.set("allText", shown > 0 && found["passageCount"].integer() > shown ? "All finds in this book" : "");
}

std::string foundInBookText(std::int64_t total, std::int64_t shown)
{
    if (total > shown) return "The first " + groupedText(shown) + " of " + groupedText(total) + " finds. Add a word to find fewer.";
    return total == 0 ? "The book does not have these words." : countText(total, "find", "finds");
}

std::string noBooksText(const Json &state, const Json &given)
{
    if (!state["rows"].empty() || state["loading"].boolean() || !state["failure"].isNull()) return {};
    if (!given["q"].string().empty()) return "No book has these words in its title, its series or the names of its authors.";
    if (!given["author"].isNull()) return "No book in your libraries is by this author.";
    if (!given["series"].isNull()) return "No book in your libraries belongs to this series.";
    if (given["loved"].boolean()) return "You have no favorite books yet.";
    return "No books yet. They appear here after a library scan.";
}

Json bookForm(const Json &stored, const Json &entered)
{
    return correctionForm(kFields, stored, entered, [](const CorrectionEntry &entry, Json &problems, Json &changes) {
        if (entry("title").empty()) problems.set("title", "A book needs a title.");
        if (!entry("series").empty()) return;
        // The server drops the number of a book that leaves its series.
        changes.remove("seriesNumber");
        if (!entry("seriesNumber").empty()) problems.set("seriesNumber", "A number needs a series.");
    });
}

std::expected<Json, Failure> bookChanges(const Json &stored, const Json &entered)
{
    return correctionChanges(kFields, bookForm(stored, entered));
}

} // namespace baander::client
