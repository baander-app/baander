#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/resource.h"

#include <expected>
#include <functional>
#include <string>

namespace baander::client {

/**
 * The songs, albums, artists and movies the member likes. What watches one of them, or a list of them,
 * takes no answer of the server while a change is being saved, and shows the change once the server has
 * it. A refusal leaves everything as it was.
 */
class Favorites
{
public:
    using Report = std::function<void(std::expected<bool, Failure>)>;

    /** Both have to outlive it. */
    Favorites(Loop &loop, ApiClient &api) : loop_(loop), api_(api) {}

    /** The state of one item: `publicId` and `favorite`, which is null when the server does not say. */
    static ResourceRequest one(const std::string &kind, const std::string &publicId);
    /** The list of one kind. */
    static ResourceRequest all(const std::string &kind);

    /** `kind` is `song`, `album`, `artist` or `movie`. It is saved also when the one who asked has gone by then. */
    void set(const std::string &kind, const std::string &publicId, bool favorite, Report report);

    /** Tells the resource of one item, or of the whole list when `publicId` is empty, of changes made here. */
    void follow(const std::string &kind, const std::string &publicId, Resource &resource, Scope &scope);

private:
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
