#pragma once

#include "baander/client/app/registry.h"
#include "baander/client/base/scope.h"
#include "baander/client/library/resource.h"
#include "baander/client/library/versioned_document.h"

#include <expected>
#include <functional>
#include <memory>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/**
 * Fills the braces of a path with parameters and takes those out, `/api/albums/{albumId}/songs` for
 * example. A failure names the parameter that is missing.
 */
std::expected<std::string, Failure> filledPath(std::string_view path, Json &parameters);

/** Does to the resource what a screen tells the state that it watches. */
void tell(Resource &resource, WatchCommand command);

/** Makes the body to send of what a person entered, or says what is wrong with it. */
using EntryCheck = std::function<std::expected<Json, Failure>(const Json &entered)>;

/**
 * A change that sends the parameters that are not in its path as a JSON body, or what the check makes of
 * them. A DELETE without any has no body.
 */
std::expected<ApiRequest, Failure> filledRequest(std::string method, std::string_view path, Json parameters, const EntryCheck &check = {});

/** Adds a server's data to the names, and the changes a client makes to it. */
class NamedRoutes
{
public:
    /** All of them have to outlive the names. */
    NamedRoutes(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live) : names_(names), loop_(loop), api_(api), live_(live) {}

    /**
     * A state that is read from the server and kept current. Its value is a ResourceState. Parameters
     * that are not in the path go into the address. For a list `limit` is the size of a part and `page`
     * the part to begin with, where parts have numbers. A call instead of a watch gives the first
     * answer, or its failure.
     */
    void read(std::string name, ResourceRequest request);
    /** What to read, by the parameters. It takes those out that are not for the server. */
    using RequestOf = std::function<ResourceRequest(Json &parameters)>;
    /** Connects one watch with what changes it besides the server. The scope ends with the watch. */
    using Follow = std::function<void(const Json &parameters, Resource &resource, Scope &scope)>;
    void read(std::string name, RequestOf requestOf, Follow follow = {});
    /** An operation that sends a filledRequest(), or nothing when the check refuses. Its value is the data of the answer. */
    void write(std::string name, std::string method, std::string path, EntryCheck check = {});
    /** An operation that posts the picture it was given under the name of a form's field. */
    void upload(std::string name, std::string path, std::string field);
    /**
     * A state for preferences that clients save over each other. Its value is a DocumentState. The
     * operations `<name>.save` with a `payload`, `<name>.keep` and `<name>.adopt` answer before the
     * server does; what follows is in the state. The owner resets the document for another account.
     */
    std::shared_ptr<VersionedDocument> document(const std::string &name, std::string path, std::vector<std::string> families);

private:
    Connection send(ApiRequest request, Registry::Report report);

    Registry &names_;
    Loop &loop_;
    ApiClient &api_;
    LiveUpdates &live_;
};

} // namespace baander::client
