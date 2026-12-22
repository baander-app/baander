#include "playback/player_preferences_sync.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

namespace baander::playback {

void PlayerPreferencesSync::setApiClient(core::ApiClient *api)
{
    disconnect(apiDestroyed_);
    sync_.reset();
    if (api == nullptr) return;
    apiDestroyed_ = connect(api, &QObject::destroyed, this, [this] { sync_.reset(); });
    sync_.emplace(core::appLoop(), api->coreClient());
    loaded_ = sync_->loaded.connect([this](const client::Json &payload) { emit loaded(core::objectToQt(payload)); });
}

void PlayerPreferencesSync::load()
{
    if (sync_) sync_->load();
}

void PlayerPreferencesSync::change(const QJsonObject &values)
{
    if (sync_) sync_->change(core::jsonToCore(values));
}

QJsonObject PlayerPreferencesSync::payload() const
{
    return sync_ ? core::objectToQt(sync_->payload()) : QJsonObject();
}

} // namespace baander::playback
