#include "baander/client/app/saved_file.h"

#include "baander/client/api/fetch.h"
#include "baander/client/library/named_routes.h"

#include <memory>
#include <utility>

namespace baander::client {

void addSavedFile(Registry &names, Loop &loop, ApiClient &api, Files &files, std::string name, std::string address, std::string sentence)
{
    names.addOperation(std::move(name), [&loop, &api, &files, address = std::move(address),
                                         sentence = std::move(sentence)](const NamedCall &call, const Registry::Report &report) {
        struct Saving
        {
            std::string path;
            std::unique_ptr<FileWriter> file;
            Connection request;
            bool ended = false;
        };
        const auto saving = std::make_shared<Saving>(Saving{.path = call.parameters["path"].string(), .file = files.writer(), .request = {}});
        Json parameters = call.parameters;
        auto path = filledPath(address, parameters);
        if (!path || saving->path.empty() || !saving->file->open(saving->path, 0)) {
            report(path ? refused("file_not_stored", "The file could not be written there.") : std::unexpected(std::move(path.error())));
            return Connection();
        }
        ApiRequest request = getRequest(std::move(*path));
        request.sink = saving->file->sink();
        request.inactivityTimeout = seconds(60);
        const auto discard = [&files](Saving &one) {
            one.ended = true;
            one.file.reset();
            files.remove(one.path);
        };
        const auto id = api.send(std::move(request), [&loop, report, saving, discard, sentence](const ApiAnswer &answer) {
            if (!answer.ok()) {
                discard(*saving);
                return report(std::unexpected(withFallback(failureOf(answer, loop.wallNow()), sentence)));
            }
            saving->ended = true;
            saving->file.reset();
            report(NamedReply{});
        });
        saving->request = api.cancelAtEnd(id);
        return Connection([saving, discard] {
            saving->request.disconnect();
            if (!saving->ended) discard(*saving);
        });
    });
}

} // namespace baander::client
