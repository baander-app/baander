#include "baander/client/app/library_names.h"

#include "baander/client/library/images.h"
#include "baander/client/library/music.h"
#include "baander/client/library/named_routes.h"

#include <utility>

namespace baander::client {

namespace {

constexpr std::size_t kMaximumImage = 20 * 1024 * 1024;

using Read = std::function<NamedReply(const ApiAnswer &)>;

Connection send(Loop &loop, ApiClient &api, ApiRequest request, Registry::Report report, Read read)
{
    const ApiClient::RequestId id = api.send(std::move(request), [&loop, report = std::move(report), read = std::move(read)](const ApiAnswer &answer) {
        if (answer.ok()) report(read(answer));
        else report(std::unexpected(failureOf(answer, loop.wallNow())));
    });
    return Connection([&api, id] { api.cancel(id); });
}

} // namespace

void addLibraryNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    NamedRoutes routes(names, loop, api, live);
    routes.read("library.albums", {.path = "/api/albums/", .parts = Parts::Page, .families = {"catalog"}, .describeRow = describeAlbum,
                                  .failure = "Could not load albums.", .moreFailure = "Could not load more albums."});
    routes.read("library.artists", {.path = "/api/artists/", .parts = Parts::Page, .families = {"catalog"}, .describeRow = describeArtist, .failure = "Could not load artists."});
    routes.read("library.genres", {.path = "/api/genres/", .families = {"catalog"}, .failure = "Could not load genres."});
    names.addOperation("library.image", [&loop, &api](const NamedCall &call, Registry::Report report) {
        const auto address = Url::parse(sizedImage(call.parameters["address"].string(), static_cast<int>(call.parameters["pixels"].integer())));
        const Url &server = api.server();
        if (!address || address->text().empty() || server.resolved(*address).origin() != server.origin()) {
            report(std::unexpected(failure("not_from_server", "The picture is not one of the server's.")));
            return Connection();
        }
        ApiRequest request;
        request.path = server.resolved(*address).text();
        request.headers = {{"Accept", "image/*"}};
        request.maximumBody = kMaximumImage;
        request.canWait = true;
        return send(loop, api, std::move(request), std::move(report), [](const ApiAnswer &answer) {
            return NamedReply{.body = answer.body, .bodyType = std::string(answer.header("Content-Type"))};
        });
    });
}

} // namespace baander::client
