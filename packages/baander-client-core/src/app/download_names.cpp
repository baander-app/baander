#include "baander/client/app/download_names.h"

#include "baander/client/downloads/download_estimate.h"
#include "baander/client/downloads/download_form.h"
#include "baander/client/downloads/download_list.h"
#include "baander/client/downloads/download_text.h"
#include "baander/client/downloads/presets.h"
#include "baander/client/library/resource.h"

#include <functional>
#include <memory>
#include <utility>

namespace baander::client {

namespace {

/** What every screen of the app shares. */
struct Downloads
{
    Downloads(Loop &loop, ApiClient &api, LiveUpdates &live, LocalDownloads &local, DownloadDevice device)
        : requests(loop, api, local, std::move(device)), list(loop, api, live, local, requests) {}

    DownloadRequests requests;
    DownloadList list;
};

/** One screen that watches the list. */
class ListWatch
{
public:
    explicit ListWatch(DownloadList &list) : list_(list) {}
    ~ListWatch()
    {
        setShown(false);
        setHeld(false);
        list_.close();
    }
    ListWatch(const ListWatch &) = delete;
    ListWatch &operator=(const ListWatch &) = delete;

    void open()
    {
        setShown(true);
        list_.open();
    }

    void tell(WatchCommand command)
    {
        switch (command) {
        case WatchCommand::Show: return setShown(true);
        case WatchCommand::Hide: return setShown(false);
        case WatchCommand::Hold: return setHeld(true);
        case WatchCommand::Release: return setHeld(false);
        case WatchCommand::Refresh: return list_.refresh();
        case WatchCommand::Retry: return list_.retry();
        case WatchCommand::More:
        case WatchCommand::PlayerClosed: return;
        }
    }

private:
    void setShown(bool shown)
    {
        if (std::exchange(shown_, shown) != shown) list_.setShown(shown);
    }
    void setHeld(bool held)
    {
        if (std::exchange(held_, held) != held) list_.setHeld(held);
    }

    DownloadList &list_;
    bool shown_ = false;
    bool held_ = false;
};

/** Reports a state with every change, and for a call only when it has been read. */
template<class Subject>
std::function<void()> reporter(const Subject &subject, const NamedCall &call, const Registry::Report &report)
{
    return [&subject, report, once = !call.commands] {
        const ResourceState state = subject.state();
        if (once && state.loading) return;
        if (once && state.failure) return report(std::unexpected(*state.failure));
        report(NamedReply{.value = toJson(state)});
    };
}

/** For a state that nothing but a screen reads again. */
template<class Subject>
void obey(Subject &subject, Scope &scope, const NamedCall &call)
{
    if (!call.commands) return;
    scope.connect(*call.commands, [&subject](WatchCommand command) {
        if (command == WatchCommand::Retry || command == WatchCommand::Refresh) subject.retry();
    });
}

void addListNames(Registry &names, const std::shared_ptr<Downloads> &downloads)
{
    names.addState("downloads.list", [downloads](const NamedCall &call, const Registry::Report &report) {
        struct Watching
        {
            explicit Watching(DownloadList &list) : watch(list) {}

            ListWatch watch;
            Scope scope;
        };
        auto watching = std::make_shared<Watching>(downloads->list);
        watching->scope.connect(downloads->list.changed, reporter(downloads->list, call, report));
        if (call.commands) {
            watching->scope.connect(*call.commands, [&watch = watching->watch](WatchCommand command) { watch.tell(command); });
        }
        watching->watch.open();
        return Connection([downloads, watching]() mutable { watching.reset(); });
    });
    names.addAction("downloads.fetch", [downloads](const NamedCall &call) -> NamedOutcome {
        if (auto fetched = downloads->list.fetch(call.parameters["downloadId"].string()); !fetched) return std::unexpected(std::move(fetched.error()));
        return NamedReply{};
    });
    names.addAction("downloads.hide", [downloads](const NamedCall &call) {
        downloads->list.hide(call.parameters["downloadId"].string());
        return NamedReply{};
    });
}

void addRequestNames(Registry &names, const std::shared_ptr<Downloads> &downloads)
{
    using Act = std::function<void(const Json &parameters, DownloadRequests::Done done)>;
    const auto add = [&names](const char *name, Act act) {
        names.addOperation(name, [act = std::move(act)](const NamedCall &call, const Registry::Report &report) {
            act(call.parameters, [report](std::expected<Json, Failure> outcome) {
                if (!outcome) return report(std::unexpected(std::move(outcome.error())));
                report(NamedReply{.value = std::move(*outcome)});
            });
            return Connection();
        });
    };
    add("downloads.choices", [downloads](const Json &parameters, auto done) { downloads->requests.readChoices(parameters, std::move(done)); });
    add("downloads.create", [downloads](const Json &parameters, auto done) { downloads->requests.create(parameters, std::move(done)); });
    add("downloads.retry", [downloads](const Json &parameters, auto done) { downloads->list.prepareAgain(parameters["downloadId"].string(), std::move(done)); });
    add("downloads.delete", [downloads](const Json &parameters, auto done) { downloads->list.remove(parameters["downloadId"].string(), std::move(done)); });
    add("downloads.savePreset", [downloads](const Json &parameters, auto done) { downloads->requests.savePreset(parameters, std::move(done)); });
    add("downloads.changePreset", [downloads](const Json &parameters, auto done) { downloads->requests.changePreset(parameters, std::move(done)); });
    add("downloads.deletePreset", [downloads](const Json &parameters, auto done) { downloads->requests.deletePreset(parameters, std::move(done)); });
}

NamedOutcome formOf(const NamedCall &call)
{
    const Json &choices = call.parameters["choices"];
    Json form = call.parameters["form"].isObject() ? call.parameters["form"] : newDownloadForm(choices);
    if (const Json &preset = call.parameters["preset"]; preset.isObject()) form = presetDownloadForm(choices, std::move(form), preset);
    if (const Json &change = call.parameters["change"]; change.isObject()) form = changedDownloadForm(choices, std::move(form), change);
    return NamedReply{.value = describeDownloadForm(choices, form)};
}

} // namespace

void addDownloadNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live, LocalDownloads &local, DownloadDevice device)
{
    const auto downloads = std::make_shared<Downloads>(loop, api, live, local, std::move(device));
    addListNames(names, downloads);
    addRequestNames(names, downloads);
    names.addState("downloads.storage", loop, [&local] {
        return Json::object({{"folder", local.folder()}, {"storedText", bytesText(local.storedBytes())}, {"freeText", bytesText(local.freeBytes())}});
    }, local.folderChanged, local.storageChanged);
    names.addState("downloads.presets", [downloads, &api](const NamedCall &call, const Registry::Report &report) {
        struct Watching
        {
            Watching(ApiClient &api, DownloadRequests &requests) : presets(api, requests) {}

            DownloadPresets presets;
            Scope scope;
        };
        auto watching = std::make_shared<Watching>(api, downloads->requests);
        watching->scope.connect(watching->presets.changed, reporter(watching->presets, call, report));
        obey(watching->presets, watching->scope, call);
        watching->presets.open(call.parameters["deviceId"].string(), !call.commands);
        return Connection([downloads, watching]() mutable { watching.reset(); });
    });
    names.addAction("downloads.form", formOf);
    names.addState("downloads.estimate", [downloads, &loop, &api, &local](const NamedCall &call, const Registry::Report &report) {
        struct Watching
        {
            Watching(Loop &loop, ApiClient &api, const LocalDownloads &local, Json body) : estimate(loop, api, local, std::move(body)) {}

            DownloadEstimate estimate;
            Scope scope;
        };
        const Json body = downloads->requests.withCapabilities(
            Json::object({{"video", call.parameters["video"]}, {"selection", call.parameters["selection"]}}));
        auto watching = std::make_shared<Watching>(loop, api, local, body);
        const auto tell = reporter(watching->estimate, call, report);
        watching->scope.connect(watching->estimate.changed, tell);
        obey(watching->estimate, watching->scope, call);
        watching->estimate.open();
        tell();
        return Connection([watching]() mutable { watching.reset(); });
    });
}

} // namespace baander::client
