#pragma once

#include "baander/client/app/registry.h"
#include "baander/client/base/scope.h"
#include "baander/client/library/resource.h"
#include "baander/client/library/versioned_document.h"

#include <cstddef>
#include <expected>
#include <functional>
#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <utility>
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

/** What a state knows beside its answer. */
struct ReadRules
{
    /** Connects one watch with what changes it besides the server. The scope ends with the watch. */
    std::function<void(const Json &parameters, Resource &resource, Scope &scope)> follow{};
    /**
     * Completes the ResourceState of every report, for facts that need the whole list, something else
     * than the answer, or no answer at all. It gets the parameters of the watch.
     */
    std::function<void(Json &state, const Json &parameters)> complete{};
    /** Each of them reports the state again. They have to outlive the names. */
    std::vector<Signal<> *> dependsOn{};
    /** After each of them the data is read again, for data whose changes the server does not announce. They have to outlive the names. */
    std::vector<Signal<> *> readsAfter{};
    /** Says a refusal of the server in other words. */
    std::function<void(Failure &failure)> refused{};
    /** Checks and completes the parameters. A failure is the last report, and the server is not asked. */
    std::function<std::optional<Failure>(Json &parameters)> prepare{};
};

/** What an operation does beside sending its parameters. */
struct WriteRules
{
    /** Checks and completes the parameters. A failure is the answer, and the server is not asked. */
    std::function<std::optional<Failure>(Json &parameters)> prepare{};
    /** The check of a filledRequest(), which gets what `prepare` leaves and the path does not take. */
    EntryCheck body{};
    /** Completes the value when the server has accepted. It gets the parameters of the call. */
    std::function<void(Json &value, const Json &parameters)> accepted{};
    /**
     * What the change made of an item, from the parameters of the call and the data of the answer: the
     * `publicId` and the new members. Every state of the same NamedRoutes that shows the item has them at once.
     */
    std::function<Json(const Json &parameters, const Json &answer)> saved{};
    /** What to say when the server gives no reason. */
    std::string failure{};
    /** Says a refusal of the server in other words. */
    std::function<void(Failure &failure)> refused{};
};

/** What an operation that posts a file says when it cannot. */
struct FileRules
{
    /** In bytes. */
    std::size_t largest = 0;
    std::string tooLarge{};
    /** Of no bytes, which an app also gives in place of a file that it cannot read. */
    std::string unreadable{};
    /** What to say when the server gives no reason. */
    std::string failure{};
};

struct DocumentRules
{
    /**
     * A payload with every value that the document can have; null is one that nobody has saved. With it
     * the state has the whole payload and `empty`, which says that nothing is saved.
     */
    std::function<Json(const Json &payload)> complete{};
    DocumentSentences sentences{};
};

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
    void read(std::string name, ResourceRequest request, ReadRules rules = {});
    /** What to read, by the parameters. It takes those out that are not for the server. */
    using RequestOf = std::function<ResourceRequest(Json &parameters)>;
    void read(std::string name, RequestOf requestOf, ReadRules rules = {});
    /** An operation that sends a filledRequest(). Its value is the data of the answer. */
    void write(std::string name, std::string method, std::string path, WriteRules rules = {});
    void write(std::string name, std::string method, std::string path, EntryCheck body);
    /** Makes the value of an operation of the parameters of the call and the data of the answer, or refuses the answer. */
    using Read = std::function<std::expected<Json, Failure>(const Json &parameters, const Json &data)>;
    /** An operation that posts the picture it was given under the name of a form's field. Its value is the data of the answer. */
    void upload(std::string name, std::string path, std::string field, Read read = {});
    /** An operation that posts the bytes it was given as the whole body. Its value is the data of the answer. */
    void uploadFile(std::string name, std::string path, const FileRules &rules, Read read = {});
    /**
     * A state for preferences that clients save over each other. Its value is a DocumentState, and every
     * watch of it reads them again. The operations `<name>.save` with a `payload`, `<name>.keep` and
     * `<name>.adopt` answer before the server does; what follows is in the state. `<name>.change` saves
     * the present payload with other values for the members it is given. The owner resets the document
     * for another account.
     */
    std::shared_ptr<VersionedDocument> document(const std::string &name, std::string path, std::vector<std::string> families,
                                                DocumentRules rules = {});

private:
    /** Makes the request with the bytes of a call, or refuses them. It gets the filled path. */
    using RequestWith = std::function<std::expected<ApiRequest, Failure>(std::string path, const NamedCall &call)>;
    void addUpload(std::string name, std::string path, RequestWith requestWith, Read read, std::string failure = {});
    /** The accepted parameters are those of the call. */
    Connection send(ApiRequest request, Registry::Report report, const WriteRules &rules = {}, Json parameters = {});

    Registry &names_;
    Loop &loop_;
    ApiClient &api_;
    LiveUpdates &live_;
    std::shared_ptr<Signal<const Json &>> saved_ = std::make_shared<Signal<const Json &>>();
};

} // namespace baander::client
