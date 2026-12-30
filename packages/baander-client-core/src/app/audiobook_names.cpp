#include "baander/client/app/audiobook_names.h"

#include "baander/client/app/named_changes.h"
#include "baander/client/app/search_names.h"
#include "baander/client/library/audiobooks.h"
#include "baander/client/library/named_routes.h"
#include "baander/client/library/own_changes.h"
#include "baander/client/library/search.h"

#include <functional>
#include <initializer_list>
#include <memory>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

constexpr int kRows = 50;
constexpr const char *kBook = "/api/audiobooks/{audiobookId}";
constexpr const char *kAdministered = "/api/admin/audiobooks/{audiobookId}";

/** What the names of one account share. */
struct Books
{
    Books(Loop &loop, ApiClient &api) : changes(loop, api) {}

    OwnChanges changes;
    /** An upload is no change of its own kind, so what shows the book hears of it here. */
    Signal<> coverSaved;
};

using Shared = std::shared_ptr<Books>;

ReadRules rulesFor(const Shared &books, const char *gone = nullptr)
{
    ReadRules rules;
    rules.follow = [books](const Json &, Resource &resource, Scope &scope) {
        books->changes.follow(resource, scope);
        scope.connect(books->coverSaved, [&resource] { resource.expire(); });
    };
    if (gone != nullptr) {
        rules.refused = [gone](Failure &failure) {
            if (failure.status == 404) failure.message = gone;
        };
    }
    return rules;
}

/** A search without words is the whole list. */
void dropEmptySearch(Json &parameters)
{
    if (parameters["q"].string().empty()) parameters.remove("q");
}

/** The rows without the one that a choice is about. */
std::function<Json::Array(const Json::Array &)> without(std::string publicId)
{
    if (publicId.empty()) return {};
    return [publicId = std::move(publicId)](const Json::Array &rows) {
        Json::Array others = rows;
        std::erase_if(others, [&publicId](const Json &row) { return row["publicId"].string() == publicId; });
        return others;
    };
}

void addReads(NamedRoutes &routes, const Shared &books)
{
    const auto list = [](const char *path, const char *family, void (*describe)(Json &), const char *failure) -> ResourceRequest {
        return {.path = path, .parts = Parts::Page, .size = kRows, .families = {family}, .describeRow = describe, .failure = failure};
    };
    // The books have the member's place and mark. A change of the catalog reaches this family too.
    routes.read("audiobooks.continueListening",
                list("/api/user/continue-listening", "activity", describeAudiobook, "The audiobooks you started could not be loaded."), rulesFor(books));
    routes.read("audiobooks.books", [list](Json &parameters) {
        dropEmptySearch(parameters);
        // The server puts the books of a series into their order by itself.
        if (!parameters["author"].isNull() && parameters["sort"].isNull()) parameters.set("sort", "author_asc");
        ResourceRequest request = list("/api/audiobooks", "activity", describeAudiobook, "Audiobooks could not be loaded.");
        request.arrange = without(parameters.take("except").string());
        return request;
    }, rulesFor(books));
    const auto groups = [&](const char *name, const char *path, const char *failure) {
        routes.read(name, [request = list(path, "catalog", describeAudiobookGroup, failure)](Json &parameters) {
            dropEmptySearch(parameters);
            return request;
        }, rulesFor(books));
    };
    groups("audiobooks.authors", "/api/audiobooks/authors", "The authors could not be loaded.");
    groups("audiobooks.series", "/api/audiobooks/series", "The series could not be loaded.");

    const auto book = [&](const char *name, const char *path, const char *family) {
        routes.read(name, {.path = path, .families = {family}, .describeValue = describeAudiobook, .failure = "The audiobook could not be loaded."},
                    rulesFor(books, "This audiobook is no longer in your libraries."));
    };
    book("audiobooks.book", kBook, "activity");
    book("audiobooks.administered", kAdministered, "catalog");
    routes.read("audiobooks.review", list("/api/admin/audiobooks/review", "catalog", describeAudiobookReview, "Audiobook reviews could not be loaded."),
                rulesFor(books));
}

using BodyOf = std::function<std::expected<Json, Failure>(const Json &given)>;

/** A change of a book, whose failure without a reason of the server is the sentence for what it was given. */
void add(Registry &names, const Shared &books, const char *name, std::initializer_list<const char *> needed, const char *method, std::string path,
         BodyOf bodyOf, std::function<std::string(const Json &given)> sentence)
{
    addChange(names, name, needed, [books, method, path = std::move(path), bodyOf = std::move(bodyOf), sentence = std::move(sentence)](
                                       const Json &given, const OwnChanges::Report &report) {
        auto request = filledRequest(method, path, given, [&](const Json &) { return bodyOf(given); });
        if (!request) return report(std::unexpected(std::move(request.error())));
        books->changes.send(std::move(*request), sentence(given), report);
    });
}

void addCorrections(Registry &names, NamedRoutes &routes, const Shared &books)
{
    const std::string path = kAdministered;
    const auto correct = [&](const char *name, std::initializer_list<const char *> needed, const char *method, const std::string &to, BodyOf bodyOf) {
        add(names, books, name, needed, method, to, std::move(bodyOf), [](const Json &) { return "The correction could not be saved. Try again."; });
    };
    correct("audiobooks.correct", {"audiobookId", "fields"}, "PATCH", path, [](const Json &given) { return audiobookChanges(given["book"], given["fields"]); });
    correct("audiobooks.leaveWithoutAuthor", {"audiobookId"}, "PATCH", path, [](const Json &) { return Json::object({{"authors", Json::array()}}); });
    correct("audiobooks.join", {"audiobookId", "audiobook"}, "POST", path + "/join", [](const Json &given) { return Json::object({{"audiobook", given["audiobook"]}}); });
    correct("audiobooks.split", {"audiobookId", "files"}, "POST", path + "/split", [](const Json &given) { return Json::object({{"files", given["files"]}}); });
    routes.upload("audiobooks.setCover", path + "/cover", "cover", [books](const Json &, const Json &saved) {
        books->coverSaved();
        return saved;
    });
    names.addAction("audiobooks.form", [](const NamedCall &call) {
        return NamedReply{.value = audiobookForm(call.parameters["book"], call.parameters["fields"])};
    });
    names.addAction("audiobooks.splitForm", [](const NamedCall &call) {
        return NamedReply{.value = audiobookSplit(call.parameters["files"], call.parameters["chosen"])};
    });
}

void addFinishedMark(Registry &names, const Shared &books)
{
    add(names, books, "audiobooks.setFinished", {"audiobookId", "finished"}, "PUT", std::string(kBook) + "/finished",
        [](const Json &given) { return Json::object({{"finished", given["finished"].boolean()}}); },
        [](const Json &given) {
            return given["finished"].boolean() ? "Could not mark the audiobook as finished. Try again." : "Could not remove the mark. Try again.";
        });
}

} // namespace

void addAudiobookNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    const auto books = std::make_shared<Books>(loop, api);
    NamedRoutes routes(names, loop, api, live);
    addReads(routes, books);
    addSearch(names, loop, api, live, "search.audiobooks", {.lists = audiobookSearch, .follow = rulesFor(books).follow});
    addFinishedMark(names, books);
    addCorrections(names, routes, books);
}

} // namespace baander::client
