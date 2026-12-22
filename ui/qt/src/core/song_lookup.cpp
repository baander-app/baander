#include "core/song_lookup.h"

#include "core/bridge/qt_loop_host.h"

#include <algorithm>
#include <utility>

namespace baander::core {

SongLookup::SongLookup(QObject *parent)
    : QObject(parent)
    , lookup_(appLoop())
{
}

void SongLookup::setApiClient(ApiClient *api)
{
    if (api_ == api) return;
    if (api_) disconnect(api_, nullptr, this, nullptr);
    api_ = api;
    lookup_.setApiClient(api != nullptr ? &api->coreClient() : nullptr);
    if (api != nullptr) connect(api, &QObject::destroyed, this, [this] { lookup_.setApiClient(nullptr); });
}

void SongLookup::remember(const QVariantList &tracks)
{
    lookup_.remember(tracksToCore(tracks));
}

void SongLookup::resolve(const QStringList &ids, std::function<void(bool)> done)
{
    if (std::ranges::all_of(ids, [this](const QString &id) { return id.isEmpty() || isKnown(id); })) return done(true);
    lookup_.resolve(listToCore(ids), std::move(done));
}

QVariantList SongLookup::tracks(const QStringList &ids) const
{
    return tracksToQt(lookup_.tracks(listToCore(ids)));
}

} // namespace baander::core
