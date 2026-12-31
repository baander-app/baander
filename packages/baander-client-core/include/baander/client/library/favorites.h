#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/resource.h"

#include <expected>
#include <functional>
#include <memory>
#include <string>
#include <vector>

namespace baander::client {

/**
 * The songs, albums, artists, movies, titles of magazines and books the member likes. What watches one of them, or a list of them,
 * takes no answer of the server while a change is being saved, and shows the change once the server has
 * it. A refusal leaves everything as it was.
 */
class Favorites
{
public:
    using Report = std::function<void(std::expected<bool, Failure>)>;

    /** Both have to outlive it. */
    Favorites(Loop &loop, ApiClient &api) : loop_(loop), api_(api) {}

    /** The state of one item: `publicId` and `favorite`, which is null when the server does not say. A title and a book say it themselves. */
    static ResourceRequest one(const std::string &kind, const std::string &publicId);
    /** The list of one kind. There is none of titles and books. */
    static ResourceRequest all(const std::string &kind);

    /** `kind` is `song`, `album`, `artist`, `movie`, `publication` or `book`. It is saved also when the one who asked has gone by then. */
    void set(const std::string &kind, const std::string &publicId, bool favorite, Report report);

    /**
     * Sets items of one kind one after the other and stops at the first one that is refused; the failure then says how
     * many went before it. The value has a `message` for the member.
     */
    void setAll(const std::string &kind, std::vector<std::string> publicIds, bool favorite,
                std::function<void(std::expected<Json, Failure>)> report);

    /** Tells the resource of one item, or of the whole list when `publicId` is empty, of changes made here. */
    void follow(const std::string &kind, const std::string &publicId, Resource &resource, Scope &scope);

private:
    struct Batch;
    void next(const std::shared_ptr<Batch> &batch);

    struct Change
    {
        std::string kind;
        std::string publicId;
        bool favorite = false;
    };

    Loop &loop_;
    ApiClient &api_;
    Signal<const Change &> saving_;
    /** The change, and whether the server took it. */
    Signal<const Change &, bool> saved_;
    Scope scope_;
};

} // namespace baander::client
