#include "baander/client/app/book_names.h"

#include "baander/client/api/fetch.h"
#include "baander/client/app/named_changes.h"
#include "baander/client/app/saved_file.h"
#include "baander/client/app/search_names.h"
#include "baander/client/app/shared_marks.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/library/book_files.h"
#include "baander/client/library/book_marks.h"
#include "baander/client/library/book_reader.h"
#include "baander/client/library/book_view.h"
#include "baander/client/library/books.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/library/named_routes.h"
#include "baander/client/library/own_changes.h"
#include "baander/client/library/page_search.h"
#include "baander/client/library/reading_positions.h"
#include "baander/client/library/search.h"

#include <algorithm>
#include <cmath>
#include <expected>
#include <functional>
#include <initializer_list>
#include <optional>
#include <set>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

constexpr int kRows = 50;
constexpr const char *kAdministered = "/api/admin/books/{bookId}";

/** What the names of one account share. */
struct Books
{
    Books(Loop &loop, SignedInAccount &account, LiveUpdates &live, Storage &storage, Log &log, std::shared_ptr<Favorites> loves, std::shared_ptr<ReaderHabits> ofReaders)
        : api(account.api())
        , changes(loop, api)
        , marks(loop, api, live)
        , positions(loop, storage, log, account, "book-positions")
        , habits(std::move(ofReaders))
        , views(habits->bookViews)
        , favorites(std::move(loves))
    {
        scope.connect(marks.changed, [this] { sightChanged(); });
    }

    /** The reader of this book, if it is the one that was opened last. */
    std::shared_ptr<BookReader> readerOf(const std::string &bookId) const
    {
        const auto open = reader.lock();
        return open && open->bookId() == bookId ? open : nullptr;
    }

    /** The mark that is meant, by its id if it has one yet. A key from the list of all marks says too little while the marks of its book are not loaded. */
    std::string markOf(const Json &given, const BookMarks &ofBook) const
    {
        if (const std::string id = given["markId"].string(); !id.empty()) return id;
        const std::string key = given["key"].string();
        if (!ofBook.find(key).isNull()) return key;
        const auto row = std::ranges::find_if(listedMarks, [&key](const Json &mark) { return mark["key"].string() == key; });
        return row == listedMarks.end() ? key : (*row)["markId"].string();
    }

    /** The removal takes the mark out of the list of all marks at once, by its id: another one at its place has a new id. */
    void removeMark(const Json &given, const OwnChanges::Report &report)
    {
        const auto ofBook = marks.of(given["bookId"].string());
        const std::string which = markOf(given, *ofBook);
        const Json known = ofBook->find(which);
        const std::string id = known.isNull() ? which : known["markId"].string();
        if (!id.empty()) removedMarks.insert(id);
        ofBook->remove({which}, listedMarks, marks.whileKept(ofBook, [this, id, report](std::expected<Json, Failure> outcome) {
            if (!outcome && removedMarks.erase(id) > 0) listChanged();
            report(std::move(outcome));
        }));
        listChanged();
    }

    void changeMark(const Json &given, const OwnChanges::Report &report)
    {
        const auto ofBook = marks.of(given["bookId"].string());
        const auto color = given["color"].maybeString();
        const auto note = given.contains("note") ? std::optional(given["note"].string()) : std::nullopt;
        ofBook->edit(markOf(given, *ofBook), color, note,
                     marks.whileKept(ofBook, [this, color, note, report](std::expected<Json, Failure> outcome) {
            if (const auto open = reader.lock(); open && outcome && color && !note) open->say("Highlighted in " + *color);
            report(std::move(outcome));
        }));
    }

    ApiClient &api;
    OwnChanges changes;
    SharedMarks<BookMarks> marks;
    ReadingPositions positions;
    std::shared_ptr<ReaderHabits> habits;
    BookViews &views;
    std::shared_ptr<Favorites> favorites;
    /** The rows that the list of all marks showed last. */
    Json::Array listedMarks;
    /** The ids of those that were removed here and may stand in an earlier answer. */
    std::set<std::string> removedMarks;
    /** The reader that was opened last, which the operations act on. */
    std::weak_ptr<BookReader> reader;
    /** The chapters of that reader, the one in sight, or the reader itself are others. */
    Signal<> contentsChanged;
    /** The same of its search, and of what is in sight. */
    Signal<> sightChanged;
    /** A mark leaves the list of all marks or comes back to it. */
    Signal<> listChanged;
    Scope scope;
};

using Shared = std::shared_ptr<Books>;

std::function<Json::Array(const Json::Array &)> without(std::string publicId)
{
    if (publicId.empty()) return {};
    return [publicId = std::move(publicId)](const Json::Array &rows) {
        Json::Array others = rows;
        std::erase_if(others, [&publicId](const Json &row) { return row["publicId"].string() == publicId; });
        return others;
    };
}

/** The member's own places, corrections and loves change what these reads show, and the server tells other devices only. */
ReadRules rulesFor(const Shared &books, const char *gone = nullptr)
{
    ReadRules rules;
    rules.follow = [books](const Json &parameters, Resource &resource, Scope &scope) {
        books->changes.follow(resource, scope);
        books->favorites->follow("book", parameters["bookId"].string(), resource, scope);
        scope.connect(books->positions.saved, [&resource] { resource.expire(); });
    };
    if (gone != nullptr) {
        rules.refused = [gone](Failure &failure) {
            if (failure.status == 404) failure.message = gone;
        };
    }
    return rules;
}

ResourceRequest listOf(const char *path, const char *family, std::function<void(Json &row)> describe, const char *failure)
{
    return {.path = path, .parts = Parts::Page, .size = kRows, .families = {family}, .describeRow = std::move(describe), .failure = failure};
}

/** Whether there is an answer without rows. */
bool isEmpty(const Json &state)
{
    return state["rows"].empty() && !state["loading"].boolean() && state["failure"].isNull();
}

void addReads(NamedRoutes &routes, const Shared &books)
{
    // The books have the member's places. A change of the catalog reaches this family too.
    routes.read("books.continueReading", listOf("/api/user/continue-reading/books", "activity", describeBook, "The books you are reading could not be loaded."),
                rulesFor(books));
    ReadRules lists = rulesFor(books);
    lists.complete = [](Json &state, const Json &given) { state.member("value").set("message", noBooksText(state, given)); };
    routes.read("books.books", [](Json &parameters) {
        if (parameters["q"].string().empty()) parameters.remove("q");
        ResourceRequest request = listOf("/api/books", "activity", describeBook, "Books could not be loaded.");
        request.arrange = without(parameters.take("except").string());
        return request;
    }, std::move(lists));
    const auto groups = [&](const char *name, const char *path, const char *failure, const char *none, const char *notNamed) {
        ReadRules rules = rulesFor(books);
        rules.complete = [none, notNamed](Json &state, const Json &given) {
            state.member("value").set("message", !isEmpty(state) ? "" : given["q"].string().empty() ? none : notNamed);
        };
        routes.read(name, [path, failure](Json &parameters) {
            if (parameters["q"].string().empty()) parameters.remove("q");
            return listOf(path, "catalog", describeBookGroup, failure);
        }, std::move(rules));
    };
    groups("books.authors", "/api/books/authors", "The authors could not be loaded.",
           "No authors yet. They appear here with their books after a library scan.", "No authors have this name.");
    groups("books.series", "/api/books/series", "The series could not be loaded.",
           "No series yet. A book belongs to one when its file names it.", "No series have this name.");

    const auto book = [&](const char *name, const char *path, const char *family) {
        routes.read(name, {.path = path, .families = {family}, .describeValue = describeBook, .failure = "The book could not be loaded."},
                    rulesFor(books, "This book is no longer in your libraries."));
    };
    book("books.book", "/api/books/{bookId}", "activity");
    book("books.administered", kAdministered, "catalog");
    routes.read("books.review", listOf("/api/admin/books/review", "catalog", describeBookReview, "Book reviews could not be loaded."), rulesFor(books));

    ReadRules searches = rulesFor(books);
    searches.complete = [](Json &state, const Json &) {
        // Asking again would not help, but another word does.
        const std::string reason = state["failure"]["reason"].string();
        if (reason == "words_too_common" || reason == kQueryTimeLimit) {
            const std::string advice = reason == kQueryTimeLimit ? "This search takes too long. Add a rarer word." : state["failure"]["message"].string();
            state.set("failure", nullptr).set("value", Json::object({{"message", advice}})).set("rows", Json::array()).set("total", 0);
            return;
        }
        const bool isKnown = !state["loading"].boolean() && state["failure"].isNull();
        state.member("value").set("message", !isKnown ? "" : isEmpty(state) ? "No book has these words." : countText(state["total"].integer(), "book", "books"));
    };
    routes.read("books.search", [](Json &parameters) {
        const std::string words = searchedWords(parameters["q"].string());
        parameters.set("q", words);
        ResourceRequest request = listOf(words.empty() ? "" : "/api/books/search", "activity",
                                         [words](Json &found) { describeFoundBook(found, words); }, "The books could not be searched.");
        request.size = 20;
        return request;
    }, std::move(searches));
}

void addAllMarks(NamedRoutes &routes, const Shared &books)
{
    routes.read("books.allMarks", [](Json &parameters) {
        const std::string words(trimmed(parameters.take("q").string()));
        if (!words.empty()) parameters.set("q", words);
        parameters.take("keys");
        return listOf("/api/user/book-marks", "marks", describeListedBookMark, "The bookmarks could not be loaded.");
    }, {
        .follow = [books](const Json &, Resource &resource, Scope &scope) { books->marks.changes().follow(resource, scope); },
        .complete = [books](Json &state, const Json &given) {
            dropMarks(state, books->removedMarks);
            books->listedMarks = state["rows"].items();
            state.member("value").set("message", isEmpty(state) ? noMarksText(given["q"].string(), given["keys"].boolean()) : std::string());
        },
        .dependsOn = {&books->listChanged},
    });
}

void addChanges(Registry &names, const Shared &books)
{
    addChange(names, "books.setRead", {"bookId", "read"}, [books](const Json &given, const OwnChanges::Report &report) {
        const bool read = given["read"].boolean();
        books->changes.send(jsonRequest("PUT", "/api/books/" + percentEncoded(given["bookId"].string()) + "/read", Json::object({{"read", read}})),
                            std::string("Could not mark the book as ") + (read ? "read" : "unread") + ". Try again.", report);
    });
    const auto correct = [&](const char *name, std::initializer_list<const char *> needed, const char *method, const std::string &path,
                             std::function<std::expected<Json, Failure>(const Json &given)> bodyOf) {
        addChange(names, name, needed, [books, method, path, bodyOf = std::move(bodyOf)](const Json &given, const OwnChanges::Report &report) {
            auto request = filledRequest(method, path, given, [&](const Json &) { return bodyOf(given); });
            if (!request) return report(std::unexpected(std::move(request.error())));
            books->changes.send(std::move(*request), "The correction could not be saved. Try again.", report);
        });
    };
    const std::string path = kAdministered;
    correct("books.correct", {"bookId", "fields"}, "PATCH", path, [](const Json &given) { return bookChanges(given["book"], given["fields"]); });
    correct("books.leaveWithoutAuthor", {"bookId"}, "PATCH", path, [](const Json &) { return Json::object({{"authors", Json::array()}}); });
    // The title that it has is confirmed by that, which takes the book off the list.
    correct("books.keepApart", {"bookId", "title"}, "PATCH", path, [](const Json &given) { return Json::object({{"title", given["title"]}}); });
    correct("books.join", {"bookId", "book"}, "POST", path + "/join", [](const Json &given) { return Json::object({{"book", given["book"]}}); });
    correct("books.separate", {"bookId", "file"}, "POST", path + "/separate", [](const Json &given) { return Json::object({{"file", given["file"]}}); });
    names.addAction("books.form", [](const NamedCall &call) {
        return NamedReply{.value = bookForm(call.parameters["book"], call.parameters["fields"])};
    });
}

void addMarks(Registry &names, const Shared &books, Loop &loop)
{
    names.addState("books.marks", loop, [books](const NamedCall &call) -> std::function<Json()> {
        const std::string bookId = call.parameters["bookId"].string();
        return [books, bookId, namesKey = call.parameters["keys"].boolean(), watch = books->marks.watch(bookId, call)] {
            const auto reader = books->readerOf(bookId);
            return watch->marks->state([&reader](const BookPlace &place) { return reader && reader->isShown(place); },
                                       noMarksYet(!reader || reader->hasWords(), namesKey));
        };
    }, books->sightChanged);
    addChange(names, "books.changeMark", {"bookId"}, [books](const Json &given, const OwnChanges::Report &report) { books->changeMark(given, report); });
    addChange(names, "books.removeMark", {"bookId"}, [books](const Json &given, const OwnChanges::Report &report) { books->removeMark(given, report); });
    addChange(names, "books.restoreMarks", {"bookId", "marks"}, [books](const Json &given, const OwnChanges::Report &report) {
        const auto ofBook = books->marks.of(given["bookId"].string());
        ofBook->restore(given["marks"], books->marks.whileKept(ofBook, report));
    });
}

std::unexpected<Failure> notOpen()
{
    return refused("not_possible", "No book is open.");
}

void addReader(Registry &names, const Shared &books, Loop &loop)
{
    names.addState("books.reader", [books, &loop](const NamedCall &call, const Registry::Report &report) {
        struct Watch
        {
            /** The reader reports to it when it goes. */
            Shared books;
            std::shared_ptr<BookReader> reader;
            Scope scope;
        };
        auto watch = std::make_shared<Watch>();
        const Json &given = call.parameters;
        watch->books = books;
        if (const auto size = given["systemTextSize"].maybeNumber()) books->views.setSystemSize(static_cast<int>(std::lround(*size)));
        watch->reader = std::make_shared<BookReader>(loop, books->api, books->positions, books->views, books->marks.of(given["bookId"].string()),
                                                     BookReader::Opening{.place = readBookPlace(given["place"]), .searched = given["q"].string(),
                                                                         .address = given["address"].string(), .enlarges = given["enlarges"].boolean(),
                                                                         .stage = {.simpleFont = given["simpleFont"], .typefaces = given["typefaces"]}});
        books->habits->searches.remember(searchedWords(given["q"].string()));
        books->reader = watch->reader;
        watch->scope.connect(watch->reader->contentsChanged, [books = books.get()] { books->contentsChanged(); });
        watch->scope.connect(watch->reader->sightChanged, [books = books.get()] { books->sightChanged(); });
        books->contentsChanged();
        books->sightChanged();
        const bool once = !call.commands;
        const auto tell = [reader = watch->reader.get(), report, once] {
            Json state = reader->state();
            if (!once || state["status"].string() != "opening") report(NamedReply{.value = std::move(state)});
        };
        watch->scope.connect(watch->reader->changed, tell);
        if (!once) {
            watch->scope.connect(*call.commands, [reader = watch->reader.get()](WatchCommand command) {
                if (command == WatchCommand::Retry) reader->retry();
                if (command == WatchCommand::Show) reader->setShown(true);
                if (command == WatchCommand::Hide) reader->setShown(false);
            });
        }
        tell();
        return Connection([watch]() mutable { watch.reset(); });
    });
    names.addAction("books.setSystemTextSize", [books](const NamedCall &call) -> NamedOutcome {
        books->views.setSystemSize(static_cast<int>(std::lround(call.parameters["size"].number(100))));
        return NamedReply{};
    });
    names.addState("books.contents", loop, [books] {
        const auto reader = books->reader.lock();
        return reader ? reader->contents() : Json::object();
    }, books->contentsChanged);
    names.addState("books.readerSearch", loop, [books] {
        const auto reader = books->reader.lock();
        return reader ? reader->searchState() : Json::object();
    }, books->sightChanged);

    const auto ask = [&](const char *name, std::function<Json(BookReader &reader, const Json &given)> answer) {
        names.addAction(name, [books, answer = std::move(answer)](const NamedCall &call) -> NamedOutcome {
            const auto reader = books->reader.lock();
            if (!reader) return notOpen();
            return NamedReply{.value = answer(*reader, call.parameters)};
        });
    };
    using Act = void (*)(BookReader &reader, const Json &given);
    const auto act = [&](const char *name, Act action) {
        ask(name, [action](BookReader &reader, const Json &given) {
            action(reader, given);
            return Json();
        });
    };
    act("books.hear", [](BookReader &reader, const Json &given) { reader.hear(given["event"]); });
    ask("books.takeCommands", [](BookReader &reader, const Json &) { return reader.takeCommands(); });
    act("books.cover", [](BookReader &reader, const Json &given) { reader.setCovered(given["covered"].boolean(true)); });
    act("books.turn", [](BookReader &reader, const Json &given) { reader.turn(given["step"].integer(1) < 0 ? -1 : 1); });
    act("books.goTo", [](BookReader &reader, const Json &given) {
        if (const auto place = readBookPlace(given["place"])) reader.goTo(*place);
        else if (const auto share = given["share"].maybeNumber()) reader.goToShare(*share);
        else if (const auto by = given["by"].maybeNumber()) reader.moveBy(*by);
    });
    act("books.goBack", [](BookReader &reader, const Json &) { reader.goBack(); });
    ask("books.press", [](BookReader &reader, const Json &given) {
        return Json::object({{"taken", reader.press(given["key"].string(), given["extends"].boolean())}});
    });
    act("books.retrySections", [](BookReader &reader, const Json &) { reader.retrySections(); });
    act("books.setStill", [](BookReader &reader, const Json &given) { reader.setStill(given["still"]); });
    act("books.resize", [](BookReader &reader, const Json &given) { reader.resize(given["width"].number(), given["roomBelow"].number()); });
    act("books.shrink", [](BookReader &reader, const Json &) { reader.shrink(); });
    const auto find = [books](BookReader &reader, std::string_view words) {
        reader.find(words);
        books->habits->searches.remember(reader.searched());
    };
    ask("books.find", [find](BookReader &reader, const Json &given) {
        find(reader, given["q"].string());
        return Json();
    });
    ask("books.enterSearch", [find](BookReader &reader, const Json &given) {
        const std::string words = given["q"].string();
        const bool isStep = !reader.searched().empty() && searchedWords(words) == reader.searched() && reader.stepFind(1);
        if (!isStep) find(reader, words);
        return Json::object({{"stepped", isStep}});
    });
    ask("books.findSelected", [find](BookReader &reader, const Json &) {
        const std::string words = searchedPassage(reader.selectedText());
        reader.clearSelection();
        if (!words.empty()) find(reader, words);
        return Json::object({{"words", words}});
    });
    ask("books.stepFind", [](BookReader &reader, const Json &given) {
        return Json::object({{"stepped", reader.stepFind(given["step"].integer(1) < 0 ? -1 : 1)}});
    });
    act("books.goToFind", [](BookReader &reader, const Json &given) { reader.goToFind(intOf(given["index"])); });
    act("books.endNoteOffer", [](BookReader &reader, const Json &) { reader.endNoteOffer(); });
    ask("books.marksText", [](BookReader &reader, const Json &) { return Json::object({{"text", reader.marksText()}, {"message", "Copied"}}); });
    act("books.clearSelection", [](BookReader &reader, const Json &) { reader.clearSelection(); });
    ask("books.selectedText", [](BookReader &reader, const Json &) { return Json::object({{"text", reader.selectedText()}, {"message", "Copied"}}); });
    act("books.closeNote", [](BookReader &reader, const Json &) { reader.closeNote(); });
    act("books.goToNote", [](BookReader &reader, const Json &) { reader.goToNote(); });
    act("books.closeLink", [](BookReader &reader, const Json &) { reader.closeLink(); });
    ask("books.nameShare", [](BookReader &reader, const Json &given) { return Json::object({{"text", reader.nameOfShare(given["share"].number())}}); });
    names.addAction("books.setView", [books](const NamedCall &call) -> NamedOutcome {
        if (!books->views.choose(call.parameters)) return refused("invalid_view", "The reader has no such view.");
        return NamedReply{};
    });
    addChange(names, "books.switchBookmark", {}, [books](const Json &given, const OwnChanges::Report &report) {
        const auto reader = books->reader.lock();
        if (!reader) return report(notOpen());
        reader->switchBookmark(maybeInt(given["page"]), books->marks.whileKept(books->marks.of(reader->bookId()), report));
    });
    addChange(names, "books.highlight", {"color"}, [books](const Json &given, const OwnChanges::Report &report) {
        const auto reader = books->reader.lock();
        if (!reader) return report(notOpen());
        reader->highlight(given["color"].string(), given["note"].string(), books->marks.whileKept(books->marks.of(reader->bookId()), report));
    });
}

/** `book/revision/r/1.png` without the book and its revision. */
std::string fileNameIn(const std::string &path)
{
    std::string_view rest = path;
    for (int folder = 0; folder < 2; ++folder) {
        const auto slash = rest.find('/');
        if (slash == std::string_view::npos) return {};
        rest.remove_prefix(slash + 1);
    }
    return std::string(rest);
}

/** The type that a file is answered with. Of the cover only the server knows it, and a browser sees it in the first bytes of a picture. */
std::optional<std::string> typeOfFile(const std::string &path)
{
    const std::string name = fileNameIn(path);
    return name == kBookCover ? std::optional<std::string>("image/jpeg") : bookFileType(name);
}

void addFiles(Registry &names, const Shared &books, Loop &loop)
{
    names.addAction("books.fileHead", [](const NamedCall &call) -> NamedOutcome {
        const auto type = typeOfFile(call.parameters["path"].string());
        if (!type) return refused("not_found", "A book has no such file.");
        return NamedReply{.value = Json::object({
            {"type", *type},
            {"headers", Json::object({{"Content-Security-Policy", kBookFilePolicy}, {"X-Content-Type-Options", "nosniff"}, {"Cache-Control", "no-store"}})}})};
    });
    names.addOperation("books.file", [books, &loop](const NamedCall &call, const Registry::Report &report) {
        const auto reader = books->reader.lock();
        const std::string path = call.parameters["path"].string();
        if (!reader) {
            report(notOpen());
            return Connection();
        }
        return reader->fetch(path, call.sink, [report, path, &loop](const ApiAnswer &answer) {
            if (!answer.ok()) return report(std::unexpected(withFallback(failureOf(answer, loop.wallNow()), "The file could not be loaded.")));
            report(NamedReply{.body = answer.body, .bodyType = typeOfFile(path).value_or(std::string())});
        });
    });
}

} // namespace

void addBookNames(Registry &names, Loop &loop, SignedInAccount &account, LiveUpdates &live, Storage &storage, Log &log,
                  std::shared_ptr<Favorites> favorites, std::shared_ptr<ReaderHabits> habits)
{
    ApiClient &api = account.api();
    const auto books = std::make_shared<Books>(loop, account, live, storage, log, std::move(favorites), std::move(habits));
    NamedRoutes routes(names, loop, api, live);
    addReads(routes, books);
    addAllMarks(routes, books);
    addSearch(names, loop, api, live, "search.books", {
        .lists = bookSearch,
        .follow = rulesFor(books).follow,
        .complete = [](ResourceState &state, const Json &given) {
            const std::string words = searchedWords(given["q"].string());
            const bool isKnown = !words.empty() && !state.loading && !state.failure;
            const bool hasNone = state.value["books"].empty() && state.value["authors"].empty() && state.value["series"].empty();
            state.value.set("message", isKnown && hasNone ? "No books for “" + words + "”." : "");
        },
    });
    addChanges(names, books);
    addMarks(names, books, loop);
    addReader(names, books, loop);
    addFiles(names, books, loop);
}

void addBookFileName(Registry &names, Loop &loop, ApiClient &api, Files &files)
{
    addSavedFile(names, loop, api, files, "books.saveFile", "/api/books/{bookId}/file", "Could not download the book. Try again.");
}

} // namespace baander::client
