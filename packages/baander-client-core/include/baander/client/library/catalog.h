#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"

#include <functional>
#include <optional>
#include <string_view>

namespace baander::client {

/** What an app that is operated from across the room shows on a page, and why a part of it is missing. */
struct CatalogPage
{
    Json value{};
    std::optional<Failure> failure{};
};

/** Whether the server does not answer or is not ready. */
inline bool isUnreachable(const Failure &failure) { return failure.status == 0 || failure.status == 503; }

/**
 * Reads the catalog as tiles and tracks: objects with a `kind`, a `publicId`, a `title` and a `subtitle`. A
 * track also has the members a play queue takes. A row of tiles has an `id`, a `title` and its `items`; rows
 * without any are left out.
 */
class Catalog
{
public:
    using Done = std::function<void(CatalogPage)>;

    /** Both have to outlive the answers. */
    Catalog(Loop &loop, ApiClient &api) : loop_(loop), api_(api) {}

    /** The rows of music on the start page. */
    void home(Done done);
    /** The tiles of `albums`, `artists` or `playlists` in the order of their names. */
    void grid(std::string_view kind, Done done);
    /** A row for each kind of item that the words are found in. */
    void search(std::string_view words, Done done);
    /** An `album`, `artist`, `playlist` or `song`: its `title`, `subtitle`, `description`, `tracks` and `albums`. */
    void item(std::string_view kind, std::string_view publicId, Done done);

private:
    Loop &loop_;
    ApiClient &api_;
};

} // namespace baander::client
