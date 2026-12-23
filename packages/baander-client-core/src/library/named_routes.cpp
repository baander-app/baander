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

/** One watch of a document that every watch shares. It is read again while one of them is shown. */
struct Looking
{
    Looking(std::shared_ptr<VersionedDocument> looked, std::shared_ptr<int> count) : document(std::move(looked)), shown(std::move(count)) { show(true); }
    ~Looking() { show(false); }

    void show(bool show)
    {
        if (isShown == show) return;
        isShown = show;
        *shown += show ? 1 : -1;
        document->setShown(*shown > 0);
    }

    std::shared_ptr<VersionedDocument> document;
    std::shared_ptr<int> shown;
    bool isShown = false;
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

std::string textOf(const Json &value)
{
    return value.isString() ? value.string() : value.isNull() ? std::string() : value.dump();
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
        const std::string value = textOf(parameters[name]);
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

void NamedRoutes::read(std::string name, ResourceRequest request)
{
    read(std::move(name), [request = std::move(request)](Json &) { return request; });
}

void NamedRoutes::read(std::string name, RequestOf requestOf, Follow follow)
{
    names_.addState(std::move(name), [this_ = *this, requestOf = std::move(requestOf), follow = std::move(follow)](
                                         const NamedCall &call, const Registry::Report &report) {
        Json parameters = call.parameters;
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
        reading->scope.connect(reading->resource.changed, [&resource = reading->resource, report, once] {
            const ResourceState &state = resource.state();
            if (once && state.loading) return;
            if (once && state.failure) return report(std::unexpected(*state.failure));
            report(NamedReply{.value = toJson(state)});
        });
        if (!once) {
            reading->scope.connect(*call.commands, [&resource = reading->resource](WatchCommand command) { tell(resource, command); });
        }
        if (follow) follow(call.parameters, reading->resource, reading->scope);
        reading->resource.setShown(true);
        reading->resource.open(std::move(request), page);
        return Connection([reading]() mutable { reading.reset(); });
    });
}

void NamedRoutes::write(std::string name, std::string method, std::string path, EntryCheck check)
{
    names_.addOperation(std::move(name), [this_ = *this, method = std::move(method), path = std::move(path), check = std::move(check)](const NamedCall &call, const Registry::Report &report) mutable {
        auto request = filledRequest(method, path, call.parameters, check);
        if (request) return this_.send(std::move(*request), report);
        report(std::unexpected(std::move(request.error())));
        return Connection();
    });
}

void NamedRoutes::upload(std::string name, std::string path, std::string field)
{
    names_.addOperation(std::move(name), [this_ = *this, path = std::move(path), field = std::move(field)](const NamedCall &call, const Registry::Report &report) mutable {
        Json parameters = call.parameters;
        auto filled = filledPath(path, parameters);
        std::optional<Failure> refusal;
        if (!filled) {
            refusal = std::move(filled.error());
        } else if (call.bodyType != "image/jpeg" && call.bodyType != "image/png" && call.bodyType != "image/webp") {
            refusal = failure("image_type_unsupported", "Only JPEG, PNG and WebP images are supported.");
        } else if (call.body.size() > kLargestPicture) {
            refusal = failure("image_too_large", "The image must be 10 MB or smaller.");
        }
        if (refusal) {
            report(std::unexpected(std::move(*refusal)));
            return Connection();
        }
        return this_.send(pictureForm(std::move(*filled), field, call, "baander-" + this_.loop_.uuid()), report);
    });
}

std::shared_ptr<VersionedDocument> NamedRoutes::document(const std::string &name, std::string path, std::vector<std::string> families)
{
    auto document = std::make_shared<VersionedDocument>(loop_, api_, live_, std::move(path), std::move(families));
    names_.addState(name, [document, shown = std::make_shared<int>(0)](const NamedCall &call, const Registry::Report &report) {
        auto looking = std::make_shared<Looking>(document, shown);
        const bool once = !call.commands;
        const auto tell = [document = document.get(), report, once] {
            const DocumentState &state = document->state();
            if (once && !state.loaded && !state.failure) return;
            if (once && !state.loaded) return report(std::unexpected(*state.failure));
            report(NamedReply{.value = toJson(state)});
        };
        looking->scope.connect(document->changed, tell);
        if (!once) {
            looking->scope.connect(*call.commands, [looking = looking.get()](WatchCommand command) {
                if (command == WatchCommand::Show || command == WatchCommand::Hide) looking->show(command == WatchCommand::Show);
                if (command == WatchCommand::Refresh || command == WatchCommand::Retry) looking->document->load();
            });
        }
        if (document->state().loaded || document->state().loading) tell();
        else document->load();
        return Connection([looking]() mutable { looking.reset(); });
    });
    names_.addAction(name + ".save", [document](const NamedCall &call) -> NamedOutcome {
        const Json &payload = call.parameters["payload"];
        if (!payload.isObject()) return std::unexpected(failure("missing_parameter", "The parameter payload is missing."));
        document->save(payload);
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

Connection NamedRoutes::send(ApiRequest request, Registry::Report report)
{
    const auto id = api_.send(std::move(request), [&loop = loop_, report = std::move(report)](const ApiAnswer &answer) {
        if (!answer.ok()) return report(std::unexpected(failureOf(answer, loop.wallNow())));
        const Json &body = answer.json();
        report(NamedReply{.value = body.contains("data") ? body["data"] : body});
    });
    return Connection([&api = api_, id] { api.cancel(id); });
}

} // namespace baander::client
