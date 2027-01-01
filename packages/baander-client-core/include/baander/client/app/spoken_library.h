#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/named_routes.h"
#include "baander/client/library/own_changes.h"

#include <expected>
#include <functional>
#include <initializer_list>
#include <memory>
#include <string>

namespace baander::client {

/** What the names of one account's audiobooks share, or those of its podcasts: whatever they change is read again. */
class SpokenLibrary
{
public:
    /** Both have to outlive it. */
    SpokenLibrary(Loop &loop, ApiClient &api) : changes_(loop, api) {}

    using Shared = std::shared_ptr<SpokenLibrary>;
    using BodyOf = std::function<std::expected<Json, Failure>(const Json &given)>;
    /** What to say when the server gives no reason. */
    using Sentence = std::function<std::string(const Json &given)>;

    /** `gone` is the sentence for a value that the server no longer has. */
    static ReadRules rules(const Shared &library, const char *gone = nullptr);
    /** An operation that changes something and has the lists read again. `accepted` is called with what the server saved. */
    static void addChange(Registry &names, const Shared &library, const char *name, std::initializer_list<const char *> needed, const char *method,
                          std::string path, BodyOf bodyOf, Sentence sentence, std::function<void(const Json &given)> accepted = {});
    /** An operation that posts a cover. */
    static void addCover(NamedRoutes &routes, const Shared &library, std::string name, std::string path);
    /** An operation that posts a file. `valueOf` makes its value of the data of the answer. */
    static void addFile(NamedRoutes &routes, const Shared &library, std::string name, std::string path, const FileRules &rules,
                        std::function<Json(const Json &saved)> valueOf);

private:
    OwnChanges changes_;
    /** An upload does not go through the changes, so what shows the data hears of it here. */
    Signal<> uploaded_;
};

/** The sentence for a correction that failed without a reason. */
std::string correctionFailure(const Json &given);
/** The same for a finished mark on an `item` such as "audiobook". */
SpokenLibrary::Sentence markFailure(std::string item);

/** A list without its first part, in parts of 50 rows. */
ResourceRequest spokenList(const char *path, const char *family, std::function<void(Json &row)> describe, const char *failure);
/** A search without words is the whole list. */
void dropEmptySearch(Json &parameters);

} // namespace baander::client
