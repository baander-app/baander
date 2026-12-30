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

/**
 * Searches the catalog for the page of an app that is operated from across the room, and answers with tiles: objects with
 * a `kind`, a `publicId`, a `title`, a `subtitle` and an `artworkUrl`, which is empty where there is no picture. A song also
 * has the members a play queue takes. A row of tiles has an `id`, a `title`, the `shape` of its pictures, `square` or
 * `poster`, and its `items`; rows without any are left out.
 */
class Catalog
{
public:
    using Done = std::function<void(CatalogPage)>;

    /** Both have to outlive the answers. */
    Catalog(Loop &loop, ApiClient &api) : loop_(loop), api_(api) {}

    /** A row for each kind of item that the words are found in. */
    void search(std::string_view words, Done done);

private:
    Loop &loop_;
    ApiClient &api_;
};

} // namespace baander::client
