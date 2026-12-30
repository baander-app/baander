#include "baander/client/app/personal_client.h"

#include "baander/client/app/live_names.h"
#include "baander/client/app/playback_names.h"
#include "baander/client/app/server_names.h"
#include "baander/client/app/server_search_names.h"
#include "baander/client/app/session_names.h"

#include <utility>

namespace baander::client {

PersonalClient::PersonalClient(const ClientServices &services, Registry &names)
    : keys_(services.keyStores)
    , server_(services.storage)
    , session_(services.loop, services.http, services.http, services.storage, keys_, services.log)
    , socket_(services.loop, session_.api(), services.webSocket)
    , updates_(services.loop, session_.api(), socket_)
    , live_(session_, updates_)
    , player_({.loop = services.loop, .storage = services.storage, .log = services.log, .player = services.player,
               .loudnessMeter = services.loudnessMeter, .device = services.device})
    , listener_(player_, session_, socket_, updates_, services.storage, services.log)
{
    addServerSearchNames(names, services.loop, services.http);
    addSessionNames(names, services.loop, session_, server_);
    addLiveStates(names, services.loop, updates_);
    addPauseNames(names, [this](bool, std::function<void()> done) { pause(std::move(done)); }, [this] { resume(); });
    if (player_.plays()) {
        addPictureName(names, [this](bool shown) { player_.commands().setShowsPicture(shown); });
        addDeviceName(names, [this](DestinationCapabilities video) { player_.setVideoCapabilities(std::move(video)); });
    }
    addNetworkName(names, [this](bool metered) {
        // First, so that what is asked for again below keeps to it.
        if (QualityLimit *const limit = player_.qualityLimit()) limit->setMetered(metered);
        socket_.networkChanged();
        player_.networkChanged();
        listener_.networkChanged();
    });
    addServerNames(names, services.loop, session_, updates_, services.storage, services.log, &player_.parties());
    addPlaybackNames(names, services.loop, player_);

    keys_.probe();
    const auto server = server_.load();
    if (!server) services.log.warning("The stored server address could not be read: " + server.error());
    session_.start(server.value_or(Url()));
}

void PersonalClient::pause(std::function<void()> done)
{
    paused_ = true;
    player_.session().stepAside(scope_.callback([this, done = std::move(done)] {
        // The app may have come back meanwhile.
        if (paused_) live_.pause();
        done();
    }));
}

void PersonalClient::resume()
{
    paused_ = false;
    player_.session().comeBack();
    live_.resume();
}

} // namespace baander::client
