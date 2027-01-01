#include "baander/client/app/spoken_library.h"

#include "baander/client/app/named_changes.h"

#include <utility>

namespace baander::client {

ReadRules SpokenLibrary::rules(const Shared &library, const char *gone)
{
    ReadRules rules;
    rules.follow = [library](const Json &, Resource &resource, Scope &scope) {
        library->changes_.follow(resource, scope);
        scope.connect(library->uploaded_, [&resource] { resource.expire(); });
    };
    if (gone != nullptr) {
        rules.refused = [gone](Failure &failure) {
            if (failure.status == 404) failure.message = gone;
        };
    }
    return rules;
}

void SpokenLibrary::addChange(Registry &names, const Shared &library, const char *name, std::initializer_list<const char *> needed, const char *method,
                              std::string path, BodyOf bodyOf, Sentence sentence, std::function<void(const Json &given)> accepted)
{
    client::addChange(names, name, needed, [library, method, path = std::move(path), bodyOf = std::move(bodyOf), sentence = std::move(sentence),
                                            accepted = std::move(accepted)](const Json &given, const OwnChanges::Report &report) {
        auto request = filledRequest(method, path, given, [&](const Json &) { return bodyOf(given); });
        if (!request) return report(std::unexpected(std::move(request.error())));
        library->changes_.send(std::move(*request), sentence(given), [accepted, given, report](std::expected<Json, Failure> outcome) {
            if (outcome && accepted) accepted(given);
            report(std::move(outcome));
        });
    });
}

void SpokenLibrary::addCover(NamedRoutes &routes, const Shared &library, std::string name, std::string path)
{
    routes.upload(std::move(name), std::move(path), "cover", [library](const Json &, const Json &saved) {
        library->uploaded_();
        return saved;
    });
}

void SpokenLibrary::addFile(NamedRoutes &routes, const Shared &library, std::string name, std::string path, const FileRules &rules,
                            std::function<Json(const Json &saved)> valueOf)
{
    routes.uploadFile(std::move(name), std::move(path), rules, [library, valueOf = std::move(valueOf)](const Json &, const Json &saved) {
        library->uploaded_();
        return valueOf(saved);
    });
}

std::string correctionFailure(const Json &)
{
    return "The correction could not be saved. Try again.";
}

SpokenLibrary::Sentence markFailure(std::string item)
{
    return [item = std::move(item)](const Json &given) {
        return given["finished"].boolean() ? "Could not mark the " + item + " as finished. Try again." : "Could not remove the mark. Try again.";
    };
}

ResourceRequest spokenList(const char *path, const char *family, std::function<void(Json &row)> describe, const char *failure)
{
    constexpr int kRows = 50;
    return {.path = path, .parts = Parts::Page, .size = kRows, .families = {family}, .describeRow = std::move(describe), .failure = failure};
}

void dropEmptySearch(Json &parameters)
{
    if (parameters["q"].string().empty()) parameters.remove("q");
}

} // namespace baander::client
