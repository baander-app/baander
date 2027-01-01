#include "baander/client/library/named_routes.h"

#include "baander/client/base/url.h"

#include <algorithm>
#include <memory>
#include <optional>
#include <utility>

namespace baander::client {

namespace {

/** One watch of a resource. */
struct Reading
{
    Reading(Loop &loop, ApiClient &api, LiveUpdates &live) : resource(loop, api, live) {}

    Resource resource;
    Scope scope;
};

struct Lookers
{
    int shown = 0;
    int held = 0;
};

/** One watch of a document that every watch shares. It is read again while one shows it and none holds it. */
struct Looking
{
    Looking(std::shared_ptr<VersionedDocument> looked, std::shared_ptr<Lookers> watches) : document(std::move(looked)), all(std::move(watches)) { show(true); }
    ~Looking()
    {
        hold(false);
        show(false);
    }

    void show(bool show)
    {
        if (std::exchange(isShown, show) == show) return;
        all->shown += show ? 1 : -1;
        document->setShown(all->shown > 0);
    }
    void hold(bool hold)
    {
        if (std::exchange(isHeld, hold) == hold) return;
        all->held += hold ? 1 : -1;
        document->setHeld(all->held > 0);
    }
    void tell(WatchCommand command)
    {
        switch (command) {
        case WatchCommand::Show: return show(true);
        case WatchCommand::Hide: return show(false);
        case WatchCommand::Hold: return hold(true);
        case WatchCommand::Release: return hold(false);
        case WatchCommand::Refresh:
        case WatchCommand::Retry: return document->load();
        case WatchCommand::More:
        case WatchCommand::PlayerClosed: return;
        }
    }

    std::shared_ptr<VersionedDocument> document;
    std::shared_ptr<Lookers> all;
    bool isShown = false;
    bool isHeld = false;
    Scope scope;
};

constexpr std::size_t kLargestPicture = 10 * 1024 * 1024;

/** A form with this one file. The boundary is random, so the picture does not contain it. */
ApiRequest pictureForm(std::string path, const std::string &field, const NamedCall &call, const std::string &boundary)
{
    ApiRequest request;
    request.method = "POST";
    request.path = std::move(path);
    request.contentType = "multipart/form-data; boundary=" + boundary;
    request.body = "--" + boundary + "\r\nContent-Disposition: form-data; name=\"" + field + "\"; filename=\"picture."
        + call.bodyType.substr(call.bodyType.find('/') + 1) + "\"\r\nContent-Type: " + call.bodyType + "\r\n\r\n" + call.body
        + "\r\n--" + boundary + "--\r\n";
    return request;
}

} // namespace

std::expected<std::string, Failure> filledPath(std::string_view path, Json &parameters)
{
    std::string filled;
    while (true) {
        const auto open = path.find('{');
        filled += path.substr(0, open);
        if (open == std::string_view::npos) return filled;
        const auto close = path.find('}', open);
        const std::string_view name = path.substr(open + 1, close - open - 1);
        const std::string value = asText(parameters[name]);
        if (value.empty()) return std::unexpected(failure("missing_parameter", "The parameter " + std::string(name) + " is missing."));
        filled += percentEncoded(value);
        parameters.remove(name);
        path.remove_prefix(close + 1);
    }
}

void tell(Resource &resource, WatchCommand command)
{
    switch (command) {
    case WatchCommand::Show: return resource.setShown(true);
    case WatchCommand::Hide: return resource.setShown(false);
    case WatchCommand::Hold: return resource.setHeld(true);
    case WatchCommand::Release: return resource.setHeld(false);
    case WatchCommand::Refresh: return resource.refresh();
    case WatchCommand::More: return resource.more();
    case WatchCommand::Retry: return resource.retry();
    case WatchCommand::PlayerClosed: return resource.playerClosed();
    }
}

std::expected<ApiRequest, Failure> filledRequest(std::string method, std::string_view path, Json parameters, const EntryCheck &check)
{
    if (!parameters.isObject()) parameters = Json::object();
    auto filled = filledPath(path, parameters);
    if (!filled) return std::unexpected(std::move(filled.error()));
    if (check) {
        auto body = check(parameters);
        if (!body) return std::unexpected(std::move(body.error()));
        parameters = std::move(*body);
    }
    if (method != "DELETE" || !parameters.empty()) return jsonRequest(std::move(method), std::move(*filled), parameters);
    ApiRequest request;
    request.method = std::move(method);
    request.path = std::move(*filled);
    return request;
}

void NamedRoutes::read(std::string name, ResourceRequest request, ReadRules rules)
{
    read(std::move(name), [request = std::move(request)](Json &) { return request; }, std::move(rules));
}

void NamedRoutes::read(std::string name, RequestOf requestOf, ReadRules rules)
{
    names_.addState(std::move(name), [this_ = *this, requestOf = std::move(requestOf), rules = std::move(rules)](
                                         const NamedCall &call, const Registry::Report &report) {
        Json parameters = call.parameters;
        if (auto refusal = rules.prepare ? rules.prepare(parameters) : std::nullopt) {
            report(std::unexpected(std::move(*refusal)));
            return Connection();
        }
        ResourceRequest request = requestOf(parameters);
        auto path = filledPath(request.path, parameters);
        if (!path) {
            report(std::unexpected(std::move(path.error())));
            return Connection();
        }
        request.path = std::move(*path);
        const bool numbered = request.parts == Parts::Page || request.parts == Parts::Offset;
        const auto page = numbered ? static_cast<int>(std::max<std::int64_t>(1, parameters["page"].integer(1))) : 1;
        if (numbered) parameters.remove("page");
        if (request.parts != Parts::None) {
            request.size = static_cast<int>(parameters["limit"].integer(request.size));
            parameters.remove("limit");
        }
        for (const auto &[parameter, value] : parameters.members()) request.parameters.set(parameter, value);

        auto reading = std::make_shared<Reading>(this_.loop_, this_.api_, this_.live_);
        const bool once = !call.commands;
        const auto reportState = [&resource = reading->resource, report, once, complete = rules.complete, refused = rules.refused, given = call.parameters] {
            const ResourceState &state = resource.state();
            if (once && state.loading) return;
            std::optional<Failure> failure = state.failure;
            if (failure && refused) refused(*failure);
            if (once && failure) return report(std::unexpected(std::move(*failure)));
            Json value = toJson(state);
            if (failure) value.set("failure", toJson(*failure));
            if (complete) complete(value, given);
            report(NamedReply{.value = std::move(value)});
        };
        reading->scope.connect(reading->resource.changed, reportState);
        for (Signal<> *changed : rules.dependsOn) reading->scope.connect(*changed, reportState);
        for (Signal<> *changed : rules.readsAfter) reading->scope.connect(*changed, [&resource = reading->resource] { resource.expire(); });
        reading->scope.connect(*this_.saved_, [&resource = reading->resource](const Json &item) { resource.merge(item); });
        if (!once) {
            reading->scope.connect(*call.commands, [&resource = reading->resource](WatchCommand command) { tell(resource, command); });
        }
        if (rules.follow) rules.follow(call.parameters, reading->resource, reading->scope);
        reading->resource.setShown(true);
        reading->resource.open(std::move(request), page);
        return Connection([reading]() mutable { reading.reset(); });
    });
}

void NamedRoutes::write(std::string name, std::string method, std::string path, WriteRules rules)
{
    names_.addOperation(std::move(name), [this_ = *this, method = std::move(method), path = std::move(path), rules = std::move(rules)](
                                             const NamedCall &call, const Registry::Report &report) mutable {
        Json parameters = call.parameters.isObject() ? call.parameters : Json::object();
        if (auto refusal = rules.prepare ? rules.prepare(parameters) : std::nullopt) {
            report(std::unexpected(std::move(*refusal)));
            return Connection();
        }
        auto request = filledRequest(method, path, std::move(parameters), rules.body);
        if (request) return this_.send(std::move(*request), report, rules, call.parameters);
        report(std::unexpected(std::move(request.error())));
        return Connection();
    });
}

void NamedRoutes::write(std::string name, std::string method, std::string path, EntryCheck body)
{
    write(std::move(name), std::move(method), std::move(path), WriteRules{.body = std::move(body)});
}

void NamedRoutes::upload(std::string name, std::string path, std::string field, Read read)
{
    addUpload(std::move(name), std::move(path), [&loop = loop_, field = std::move(field)](std::string filled, const NamedCall &call) -> std::expected<ApiRequest, Failure> {
        if (call.bodyType != "image/jpeg" && call.bodyType != "image/png" && call.bodyType != "image/webp") {
            return refused("image_type_unsupported", "Only JPEG, PNG and WebP images are supported.");
        }
        if (call.body.size() > kLargestPicture) return refused("image_too_large", "The image must be 10 MB or smaller.");
        return pictureForm(std::move(filled), field, call, "baander-" + loop.uuid());
    }, std::move(read));
}

void NamedRoutes::uploadFile(std::string name, std::string path, const FileRules &rules, Read read)
{
    addUpload(std::move(name), std::move(path), [rules](std::string filled, const NamedCall &call) -> std::expected<ApiRequest, Failure> {
        if (call.body.empty()) return refused("file_unreadable", rules.unreadable);
        if (call.body.size() > rules.largest) return refused("file_too_large", rules.tooLarge);
        ApiRequest request;
        request.method = "POST";
        request.path = std::move(filled);
        request.contentType = "application/octet-stream";
        request.body = call.body;
        return request;
    }, std::move(read), rules.failure);
}

void NamedRoutes::addUpload(std::string name, std::string path, RequestWith requestWith, Read read, std::string failure)
{
    names_.addOperation(std::move(name), [this_ = *this, path = std::move(path), requestWith = std::move(requestWith), read = std::move(read),
                                          failure = std::move(failure)](const NamedCall &call, const Registry::Report &report) mutable {
        Json parameters = call.parameters;
        auto request = filledPath(path, parameters).and_then([&](std::string filled) { return requestWith(std::move(filled), call); });
        if (!request) {
            report(std::unexpected(std::move(request.error())));
            return Connection();
        }
        Registry::Report done = report;
        if (read) {
            done = [read, parameters = call.parameters, report](NamedOutcome outcome) {
                report(outcome.and_then([&](const NamedReply &reply) {
                    return read(parameters, reply.value).transform([](Json value) { return NamedReply{.value = std::move(value)}; });
                }));
            };
        }
        return this_.send(std::move(*request), std::move(done), {.failure = failure});
    });
}

std::shared_ptr<VersionedDocument> NamedRoutes::document(const std::string &name, std::string path, std::vector<std::string> families, DocumentRules rules)
{
    auto document = std::make_shared<VersionedDocument>(loop_, api_, live_, std::move(path), std::move(families), std::move(rules.sentences));
    names_.addState(name, [document, complete = rules.complete, all = std::make_shared<Lookers>()](const NamedCall &call, const Registry::Report &report) {
        auto looking = std::make_shared<Looking>(document, all);
        const bool once = !call.commands;
        const auto tell = [document = document.get(), report, once, complete] {
            const DocumentState &state = document->state();
            if (once && !state.loaded && !state.failure) return;
            if (once && !state.loaded) return report(std::unexpected(*state.failure));
            Json value = toJson(state);
            if (complete) value.set("payload", complete(state.payload)).set("empty", state.payload.isNull());
            report(NamedReply{.value = std::move(value)});
        };
        looking->scope.connect(document->changed, tell);
        if (!once) {
            looking->scope.connect(*call.commands, [looking = looking.get()](WatchCommand command) { looking->tell(command); });
        }
        // A page that opens reads, unless that would come between a save and its answer.
        const DocumentState &state = document->state();
        const bool settled = !state.loading && !state.saving && !state.conflict;
        if (settled && (!once || !state.loaded)) document->load();
        else tell();
        return Connection([looking]() mutable { looking.reset(); });
    });
    names_.addAction(name + ".save", [document](const NamedCall &call) -> NamedOutcome {
        const Json &payload = call.parameters["payload"];
        if (!payload.isObject()) return std::unexpected(failure("missing_parameter", "The parameter payload is missing."));
        document->save(payload);
        return NamedReply{};
    });
    names_.addAction(name + ".change", [document, complete = std::move(rules.complete)](const NamedCall &call) -> NamedOutcome {
        const DocumentState &state = document->state();
        if (!state.loaded) return std::unexpected(failure("not_loaded", "These settings are not loaded yet. Try again."));
        Json payload = complete ? complete(state.payload) : state.payload;
        for (const auto &[member, value] : call.parameters.members()) payload.set(member, value);
        document->save(std::move(payload));
        return NamedReply{};
    });
    names_.addAction(name + ".keep", [document](const NamedCall &) {
        document->keep();
        return NamedReply{};
    });
    names_.addAction(name + ".adopt", [document](const NamedCall &) {
        document->adopt();
        return NamedReply{};
    });
    return document;
}

Connection NamedRoutes::send(ApiRequest request, Registry::Report report, const WriteRules &rules, Json parameters)
{
    const auto id = api_.send(std::move(request), [&loop = loop_, report = std::move(report), rules, parameters = std::move(parameters), saved = saved_](const ApiAnswer &answer) {
        if (!answer.ok()) {
            Failure failure = failureOf(answer, loop.wallNow());
            if (!failure.explained && !rules.failure.empty()) failure.message = rules.failure;
            if (rules.refused) rules.refused(failure);
            return report(std::unexpected(std::move(failure)));
        }
        const Json &body = answer.json();
        Json value = body.contains("data") ? body["data"] : body;
        if (rules.saved) (*saved)(rules.saved(parameters, value));
        if (rules.accepted) rules.accepted(value, parameters);
        report(NamedReply{.value = std::move(value)});
    });
    return Connection([&api = api_, id] { api.cancel(id); });
}

} // namespace baander::client
