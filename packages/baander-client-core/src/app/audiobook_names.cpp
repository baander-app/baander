#include "baander/client/app/audiobook_names.h"

#include "baander/client/app/search_names.h"
#include "baander/client/app/spoken_library.h"
#include "baander/client/library/audiobooks.h"
#include "baander/client/library/named_routes.h"
#include "baander/client/library/search.h"

#include <functional>
#include <initializer_list>
#include <memory>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

constexpr const char *kBook = "/api/audiobooks/{audiobookId}";
constexpr const char *kAdministered = "/api/admin/audiobooks/{audiobookId}";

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

void addReads(NamedRoutes &routes, const SpokenLibrary::Shared &books)
{
    // The books have the member's place and mark. A change of the catalog reaches this family too.
    routes.read("audiobooks.continueListening",
                spokenList("/api/user/continue-listening", "activity", describeAudiobook, "The audiobooks you started could not be loaded."), SpokenLibrary::rules(books));
    routes.read("audiobooks.books", [](Json &parameters) {
        dropEmptySearch(parameters);
        // The server puts the books of a series into their order by itself.
        if (!parameters["author"].isNull() && parameters["sort"].isNull()) parameters.set("sort", "author_asc");
        ResourceRequest request = spokenList("/api/audiobooks", "activity", describeAudiobook, "Audiobooks could not be loaded.");
        request.arrange = without(parameters.take("except").string());
        return request;
    }, SpokenLibrary::rules(books));
    const auto groups = [&](const char *name, const char *path, const char *failure) {
        routes.read(name, [request = spokenList(path, "catalog", describeAudiobookGroup, failure)](Json &parameters) {
            dropEmptySearch(parameters);
            return request;
        }, SpokenLibrary::rules(books));
    };
    groups("audiobooks.authors", "/api/audiobooks/authors", "The authors could not be loaded.");
    groups("audiobooks.series", "/api/audiobooks/series", "The series could not be loaded.");

    const auto book = [&](const char *name, const char *path, const char *family) {
        routes.read(name, {.path = path, .families = {family}, .describeValue = describeAudiobook, .failure = "The audiobook could not be loaded."},
                    SpokenLibrary::rules(books, "This audiobook is no longer in your libraries."));
    };
    book("audiobooks.book", kBook, "activity");
    book("audiobooks.administered", kAdministered, "catalog");
    routes.read("audiobooks.review", spokenList("/api/admin/audiobooks/review", "catalog", describeAudiobookReview, "Audiobook reviews could not be loaded."),
                SpokenLibrary::rules(books));
}

void addCorrections(Registry &names, NamedRoutes &routes, const SpokenLibrary::Shared &books)
{
    const std::string path = kAdministered;
    const auto correct = [&](const char *name, std::initializer_list<const char *> needed, const char *method, const std::string &to, SpokenLibrary::BodyOf bodyOf) {
        SpokenLibrary::addChange(names, books, name, needed, method, to, std::move(bodyOf), correctionFailure);
    };
    correct("audiobooks.correct", {"audiobookId", "fields"}, "PATCH", path, [](const Json &given) { return audiobookChanges(given["book"], given["fields"]); });
    correct("audiobooks.leaveWithoutAuthor", {"audiobookId"}, "PATCH", path, [](const Json &) { return Json::object({{"authors", Json::array()}}); });
    correct("audiobooks.join", {"audiobookId", "audiobook"}, "POST", path + "/join", [](const Json &given) { return Json::object({{"audiobook", given["audiobook"]}}); });
    correct("audiobooks.split", {"audiobookId", "files"}, "POST", path + "/split", [](const Json &given) { return Json::object({{"files", given["files"]}}); });
    SpokenLibrary::addCover(routes, books, "audiobooks.setCover", path + "/cover");
    names.addAction("audiobooks.form", [](const NamedCall &call) {
        return NamedReply{.value = audiobookForm(call.parameters["book"], call.parameters["fields"])};
    });
    names.addAction("audiobooks.splitForm", [](const NamedCall &call) {
        return NamedReply{.value = audiobookSplit(call.parameters["files"], call.parameters["chosen"])};
    });
}

} // namespace

void addAudiobookNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    const auto books = std::make_shared<SpokenLibrary>(loop, api);
    NamedRoutes routes(names, loop, api, live);
    addReads(routes, books);
    addSearch(names, loop, api, live, "search.audiobooks", {.lists = audiobookSearch, .follow = SpokenLibrary::rules(books).follow});
    SpokenLibrary::addChange(names, books, "audiobooks.setFinished", {"audiobookId", "finished"}, "PUT", std::string(kBook) + "/finished",
                             [](const Json &given) { return Json::object({{"finished", given["finished"].boolean()}}); }, markFailure("audiobook"));
    addCorrections(names, routes, books);
}

} // namespace baander::client
